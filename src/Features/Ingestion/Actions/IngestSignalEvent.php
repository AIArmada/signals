<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Exceptions\CommerceSignalRecordingFailed;
use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Features\Alerts\Api\AlertEventEvaluation;
use AIArmada\Signals\Features\Ingestion\Api\SignalPurpose;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Queries\CrossTenantQuery;
use AIArmada\Signals\Features\Ingestion\Queries\ReadSignalConsent;
use AIArmada\Signals\Features\Ingestion\Support\ConsentProof;
use AIArmada\Signals\Features\Ingestion\Support\HeatmapObservation;
use AIArmada\Signals\Features\Ingestion\Support\LockedSignalContext;
use AIArmada\Signals\Features\Ingestion\Support\PrepareSignalEvent;
use AIArmada\Signals\Features\Ingestion\Support\SignalEventPropertyTypeInferrer;
use AIArmada\Signals\Features\Ingestion\Support\SignalOwnershipGuard;
use AIArmada\Signals\Features\Ingestion\Support\SpatialActorReference;
use AIArmada\Signals\Features\Reporting\Api\RecordProjectionWork;
use AIArmada\Signals\Support\DuplicateKeyViolation;
use AIArmada\Signals\Support\RecordingTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

final readonly class IngestSignalEvent
{
    public function __construct(
        private SignalEventPropertyTypeInferrer $propertyTypeInferrer,
        private ResolveSession $resolveSession,
        private PrepareSignalEvent $prepare,
        private AlertEventEvaluation $alertEvaluation,
        private ReadSignalConsent $consent,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function handle(TrackedProperty $trackedProperty, array $payload, bool $trusted, ?ConsentProof $proof = null, ?LockedSignalContext $lockedContext = null): SignalEvent
    {
        [
            'payload' => $payload,
            'ingestionSource' => $ingestionSource,
            'sourceEventId' => $sourceEventId,
            'idempotencyKey' => $idempotencyKey,
            'occurredAt' => $occurredAt,
            'revenueMinor' => $revenueMinor,
            'refundedMinor' => $refundedMinor,
            'activeDuration' => $activeDuration,
            'currency' => $currency,
        ] = $this->prepare->prepare($trackedProperty, $payload, $trusted);

        try {
            $event = $this->withTrackedPropertyOwner($trackedProperty, fn (): SignalEvent => RecordingTransaction::run(function () use (
                $trackedProperty,
                $payload,
                $ingestionSource,
                $sourceEventId,
                $idempotencyKey,
                $occurredAt,
                $revenueMinor,
                $refundedMinor,
                $activeDuration,
                $currency,
                $proof,
                $lockedContext,
            ): SignalEvent {
                $record = function (LockedSignalContext $context) use ($trackedProperty, $payload, $ingestionSource, $sourceEventId, $idempotencyKey, $occurredAt, $revenueMinor, $refundedMinor, $activeDuration, $currency, $proof): SignalEvent {
                    $lockedProperty = $context->property();
                    $grant = $this->consent->grantFromContext($context, $trackedProperty, $payload, $proof);
                    $grantId = $grant?->id;

                    if ($idempotencyKey !== null) {
                        $context->lockEvent($trackedProperty, $ingestionSource, $idempotencyKey);
                        $existing = CrossTenantQuery::findExistingEvent($trackedProperty, $ingestionSource, $idempotencyKey);

                        if ($existing instanceof SignalEvent) {
                            if ($existing->consent_id !== $grantId) {
                                throw new SignalConsentDenied;
                            }

                            return $existing;
                        }

                        if ($proof === null) {
                            $receipt = SignalInbox::query()->forOwner()->where('tracked_property_id', $trackedProperty->id)
                                ->where('ingestion_source', $ingestionSource)->where('idempotency_key', $idempotencyKey)->first();

                            if ($receipt !== null) {
                                if ($receipt->consent_id !== $grantId || $receipt->owner_type !== $trackedProperty->owner_type || $receipt->owner_id !== $trackedProperty->owner_id) {
                                    throw new SignalConsentDenied;
                                }

                                throw new ConflictHttpException('This idempotency key is reserved by a deferred receipt. Retry the batch endpoint.');
                            }
                        }
                    }

                    CrossTenantQuery::assertOpenLockedEvent($lockedProperty, $occurredAt);
                    $policy = $this->consent->policy((string) $lockedProperty->id);
                    $now = CarbonImmutable::now();
                    $acceptedKeys = $proof !== null && is_array($payload['marketing_property_keys'] ?? null)
                        ? array_values(array_filter($payload['marketing_property_keys'], 'is_string'))
                        : [];
                    $payload = $this->prepare->restrict($payload, $grant, $ingestionSource, $acceptedKeys, $now, $policy, $lockedProperty);
                    $spatial = HeatmapObservation::isExperienceEvent((string) ($payload['event_name'] ?? ''));
                    $eventBasis = $spatial
                        ? $this->consent->evaluatePurpose($policy, SignalPurpose::ExperienceRecording, $grant, $now)
                        : $context->consentBasis();

                    if ($eventBasis === null) {
                        throw new SignalConsentDenied;
                    }

                    $properties = is_array($payload['properties'] ?? null) ? $payload['properties'] : null;
                    $properties = $properties === [] ? null : $properties;
                    $propertyTypes = $this->propertyTypeInferrer->infer($properties);
                    $marketingKeys = $spatial ? [] : $this->prepare->marketingKeys((string) $payload['event_name'], $properties ?? [], $acceptedKeys);
                    $marketing = $spatial ? false : $this->consent->evaluatePurpose($policy, SignalPurpose::Marketing, $grant, $now) !== null;

                    return SignalOwnershipGuard::withVerifiedContext($context, function () use (
                        $context,
                        $trackedProperty,
                        $payload,
                        $ingestionSource,
                        $sourceEventId,
                        $idempotencyKey,
                        $occurredAt,
                        $revenueMinor,
                        $refundedMinor,
                        $activeDuration,
                        $currency,
                        $proof,
                        $grant,
                        $grantId,
                        $spatial,
                        $eventBasis,
                        $properties,
                        $propertyTypes,
                        $marketingKeys,
                        $marketing,
                    ): SignalEvent {
                        if ($spatial) {
                            $reference = SpatialActorReference::resolve($trackedProperty, $grant, $payload);
                            $identity = $reference['identity'];
                            $session = $reference['session'];
                        } else {
                            $identity = $this->resolveIdentity($trackedProperty, $payload, $occurredAt, $proof, $context);

                            if ($identity instanceof SignalIdentity) {
                                $context->markVerifiedIdentity($identity->id);
                            }

                            $session = $this->resolveSession->handle($trackedProperty, $identity, $payload, $proof, $context);

                            if ($session instanceof SignalSession) {
                                $context->markVerifiedSession($session->id);
                            }
                        }

                        $event = new SignalEvent([
                            'tracked_property_id' => $trackedProperty->id,
                            'consent_id' => $grantId,
                            'consent_basis' => $eventBasis->value,
                            'signal_session_id' => $session?->id,
                            'signal_identity_id' => $identity?->id,
                            'occurred_at' => $occurredAt,
                            'event_name' => (string) $payload['event_name'],
                            'event_category' => (string) ($payload['event_category'] ?? 'custom'),
                            'ingestion_source' => $ingestionSource,
                            'idempotency_key' => $idempotencyKey,
                            'source_event_id' => $sourceEventId,
                            'path' => $payload['path'] ?? null,
                            'url' => $payload['url'] ?? null,
                            'referrer' => $marketing ? ($payload['referrer'] ?? $session?->referrer) : null,
                            'source' => $marketing ? ($payload['source'] ?? ($payload['utm_source'] ?? $session?->utm_source)) : null,
                            'medium' => $marketing ? ($payload['medium'] ?? ($payload['utm_medium'] ?? $session?->utm_medium)) : null,
                            'campaign' => $marketing ? ($payload['campaign'] ?? ($payload['utm_campaign'] ?? $session?->utm_campaign)) : null,
                            'content' => $marketing ? ($payload['content'] ?? ($payload['utm_content'] ?? $session?->utm_content)) : null,
                            'term' => $marketing ? ($payload['term'] ?? ($payload['utm_term'] ?? $session?->utm_term)) : null,
                            'revenue_minor' => $revenueMinor,
                            'refunded_minor' => $refundedMinor,
                            'active_duration_milliseconds' => $spatial ? 0 : $activeDuration,
                            'currency' => $currency,
                            'properties' => $properties,
                            'property_types' => $propertyTypes,
                            'marketing_property_keys' => $marketingKeys === [] ? null : $marketingKeys,
                        ]);

                        $this->syncOwnerFromProperty($event, $trackedProperty);
                        $event->save();

                        $sessionDelta = 0;
                        $bouncedDelta = 0;

                        if (! $spatial && $session instanceof SignalSession) {
                            $wasBounced = ! $session->wasRecentlyCreated && $session->bounced_at !== null;

                            if ($session->ended_at === null || $occurredAt->greaterThanOrEqualTo($session->ended_at)) {
                                $session->exit_path = $payload['path'] ?? $session->exit_path;
                                $session->ended_at = $occurredAt;
                                $session->duration_milliseconds = max(0, (int) $session->started_at->diffInMilliseconds($occurredAt));
                            }

                            $session->active_duration_milliseconds = (int) $session->active_duration_milliseconds + $activeDuration;
                            $engaged = $session->bounced_at === null
                                || $session->active_duration_milliseconds >= 10000
                                || $event->event_category === 'conversion'
                                || (! $session->wasRecentlyCreated && $event->event_name !== 'custom.engagement.active' && $session->events()->whereKeyNot($event->id)->whereNotIn('event_name', ['custom.engagement.active', ...SignalEvent::EXPERIENCE_RECORDING_EVENTS])->sharedLock()->value('id') !== null);
                            $session->bounced_at = $engaged ? null : $session->bounced_at ?? CarbonImmutable::now();

                            if ($session->isDirty()) {
                                $session->save();
                            }

                            if ($session->wasRecentlyCreated) {
                                $sessionDelta = 1;
                                $bouncedDelta = $session->bounced_at !== null ? 1 : 0;
                            } elseif ($wasBounced && $session->bounced_at === null) {
                                $bouncedDelta = -1;
                            }
                        }

                        if (! $spatial) {
                            app(RecordProjectionWork::class)->append(
                                $event->id,
                                $trackedProperty->id,
                                $trackedProperty->owner_type,
                                $trackedProperty->owner_id === null ? null : (string) $trackedProperty->owner_id,
                                $occurredAt,
                                $session?->started_at,
                                $sessionDelta,
                                $bouncedDelta,
                            );
                        }

                        return $event;
                    });
                };

                return $lockedContext === null
                    ? LockedSignalContext::run($this->consent, $trackedProperty, $payload, $proof, $record)
                    : $record($lockedContext);
            }, 5));
        } catch (QueryException $e) {
            if ($idempotencyKey === null || ! DuplicateKeyViolation::is($e)) {
                throw $e;
            }

            return $this->withTrackedPropertyOwner($trackedProperty, fn (): SignalEvent => RecordingTransaction::run(function () use ($trackedProperty, $payload, $ingestionSource, $idempotencyKey, $e, $proof): SignalEvent {
                $grant = $this->consent->lock($trackedProperty, $payload, proof: $proof);
                $existing = CrossTenantQuery::findExistingEvent($trackedProperty, $ingestionSource, $idempotencyKey);

                if (! $existing instanceof SignalEvent) {
                    throw $e;
                }

                if ($existing->consent_id !== $grant?->id) {
                    throw new SignalConsentDenied;
                }

                return $existing;
            }));
        }

        if (! $event->wasRecentlyCreated || HeatmapObservation::isExperienceEvent((string) $event->event_name) || ! (bool) config('signals.features.alerts.evaluate_on_ingest.enabled', false)) {
            return $event;
        }

        DB::afterCommit(function () use ($event, $trackedProperty): void {
            try {
                $this->evaluateAlertsAfterIngest($event);
            } catch (Throwable $e) {
                CommerceSignalRecordingFailed::reportSafely(
                    CommerceSignalRecordingFailed::forAlertEvaluation(
                        (string) $event->getKey(),
                        (string) $trackedProperty->getKey(),
                        $event->getAttributes()['owner_type'] ?? null,
                        $event->getAttributes()['owner_id'] ?? null,
                        $e,
                    )
                );
            }
        });

        return $event;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function resolveIdentity(TrackedProperty $trackedProperty, array $payload, CarbonImmutable $observedAt, ?ConsentProof $proof, LockedSignalContext $context): ?SignalIdentity
    {
        if (($payload['external_id'] ?? null) === null && ($payload['anonymous_id'] ?? null) === null) {
            return null;
        }

        return app(IdentifySignalIdentity::class)->handle($trackedProperty, $payload, $observedAt, $proof, $context);
    }

    private function syncOwnerFromProperty(SignalEvent $model, TrackedProperty $trackedProperty): void
    {
        $model->owner_type = $trackedProperty->owner_type;
        $model->owner_id = $trackedProperty->owner_id;
    }

    private function withTrackedPropertyOwner(TrackedProperty $trackedProperty, callable $callback): mixed
    {
        $owner = OwnerContext::fromTypeAndId($trackedProperty->owner_type, $trackedProperty->owner_id);

        return OwnerContext::withOwner($owner, $callback);
    }

    private function evaluateAlertsAfterIngest(SignalEvent $event): void
    {
        $this->alertEvaluation->afterIngest((string) $event->getKey(), (string) $event->tracked_property_id, $event->owner_type, $event->owner_id);
    }
}
