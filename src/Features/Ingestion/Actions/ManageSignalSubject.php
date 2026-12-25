<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions;

use AIArmada\Signals\Features\Ingestion\Api\ConsentBasis;
use AIArmada\Signals\Features\Ingestion\Api\ConsentDecisionContext;
use AIArmada\Signals\Features\Ingestion\Api\SubjectAdministration;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsentEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Queries\CrossTenantQuery;
use AIArmada\Signals\Features\Ingestion\Support\BrowserContextCache;
use AIArmada\Signals\Features\Ingestion\Support\PrepareSignalEvent;
use AIArmada\Signals\Features\Ingestion\Support\SignalEventPropertyTypeInferrer;
use AIArmada\Signals\Features\Ingestion\Support\SignalOwnershipGuard;
use AIArmada\Signals\Features\Reporting\Api\InvalidatePropertyExports;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class ManageSignalSubject implements SubjectAdministration
{
    public function __construct(
        private ManageSignalConsent $consents,
        private MarkSubjectProjectionWork $projectionWork,
        private InvalidatePropertyExports $exports,
        private BrowserContextCache $cache,
        private PrepareSignalEvent $prepare,
        private SignalEventPropertyTypeInferrer $propertyTypeInferrer,
    ) {}

    /** @return array{records: list<array<string, mixed>>, next: string|null} */
    public function export(string $propertyId, string $subject, string $kind, ?string $after = null, int $limit = 100): array
    {
        if ($after !== null && ! Str::isUuid($after)) {
            throw new InvalidArgumentException('Invalid pagination cursor.');
        }

        $owner = SignalOwnershipGuard::resolveOwnerOrFail('export signal subject');
        $property = SignalOwnershipGuard::findPropertyOrFail($propertyId, $owner);
        $model = match ($kind) {
            'events' => SignalEvent::class,
            'inbox' => SignalInbox::class,
            'identities' => SignalIdentity::class,
            'sessions' => SignalSession::class,
            'consent_events' => SignalConsentEvent::class,
            default => throw new InvalidArgumentException('Unknown subject record type.'),
        };
        $limit = max(1, min(1000, $limit));

        return $property->getConnection()->transaction(function () use ($property, $subject, $model, $after, $limit): array {
            $consent = SignalConsent::query()->forOwner()->where('tracked_property_id', $property->id)
                ->where('subject_hash', $this->consents->subjectHash($property->id, $subject))->sharedLock()->firstOrFail();
            $query = $model::query()->forOwner()->where('tracked_property_id', $property->id)
                ->where('consent_id', $consent->id)->orderBy('id');

            if ($model === SignalEvent::class) {
                $query->whereNotIn('event_name', SignalEvent::EXPERIENCE_RECORDING_EVENTS);
            }

            if ($model === SignalInbox::class) {
                $placeholders = implode(', ', array_fill(0, count(SignalEvent::EXPERIENCE_RECORDING_EVENTS), '?'));

                $query->whereRaw("COALESCE(payload->>'event_name', '') NOT IN ({$placeholders})", SignalEvent::EXPERIENCE_RECORDING_EVENTS);
            }
            if ($after !== null) {
                $query->where('id', '>', $after);
            }

            $rows = $query->limit($limit + 1)->get();
            $page = $rows->take($limit);

            return [
                'records' => array_values($page->map(fn ($row): array => $row->toArray())->all()),
                'next' => $rows->count() > $limit ? (string) $page->last()?->getKey() : null,
            ];
        });
    }

    /** @return array<string, array{records: list<array<string, mixed>>, next: string|null}> */
    public function exportSubject(string $subject, string $kind, ?string $after = null, int $limit = 100): array
    {
        $owner = SignalOwnershipGuard::resolveOwnerOrFail('export signal subject');
        $propertyIds = $this->matchingPropertyIds($subject, $owner);
        $results = [];

        foreach ($propertyIds as $propertyId) {
            $results[$propertyId] = $this->export($propertyId, $subject, $kind, $after, $limit);
        }

        return $results;
    }

    public function anonymize(string $propertyId, string $subject, ?ConsentDecisionContext $context = null): void
    {
        $owner = SignalOwnershipGuard::resolveOwnerOrFail('anonymize signal subject');
        $property = SignalOwnershipGuard::findPropertyOrFail($propertyId, $owner);

        $property->getConnection()->transaction(function () use ($property, $subject, $context): void {
            [$lockedProperty, $consent, $now] = $this->tombstoneConsent($property, $subject, 'anonymized', $context);

            $this->projectionWork->handle($lockedProperty, $consent->id);

            SignalInbox::query()->forOwner()
                ->where('tracked_property_id', $lockedProperty->id)
                ->where('consent_id', $consent->id)
                ->whereIn('status', ['pending', 'quarantined'])
                ->update([
                    'status' => 'discarded',
                    'payload' => null,
                    'failure_code' => 'subject_anonymized',
                    'processed_at' => $now,
                ]);

            SignalInbox::query()->forOwner()
                ->where('tracked_property_id', $lockedProperty->id)
                ->where('consent_id', $consent->id)
                ->whereNotNull('payload')
                ->update(['payload' => null]);

            SignalSession::query()->forOwner()
                ->where('tracked_property_id', $lockedProperty->id)
                ->where('consent_id', $consent->id)
                ->toBase()
                ->update([
                    'consent_id' => null,
                    'consent_basis' => ConsentBasis::Anonymized->value,
                    'signal_identity_id' => null,
                    'session_identifier' => null,
                    'ip_address' => null,
                    'country_code' => null,
                    'country_source' => null,
                    'latitude' => null,
                    'longitude' => null,
                    'accuracy_meters' => null,
                    'geolocation_source' => null,
                    'geolocation_captured_at' => null,
                    'resolved_country_code' => null,
                    'resolved_country_name' => null,
                    'resolved_state' => null,
                    'resolved_city' => null,
                    'resolved_postcode' => null,
                    'resolved_formatted_address' => null,
                    'reverse_geocode_provider' => null,
                    'reverse_geocoded_at' => null,
                    'referrer' => null,
                    'utm_source' => null,
                    'utm_medium' => null,
                    'utm_campaign' => null,
                    'utm_content' => null,
                    'utm_term' => null,
                ]);

            SignalEvent::query()->forOwner()
                ->where('tracked_property_id', $lockedProperty->id)
                ->where('consent_id', $consent->id)
                ->whereIn('event_name', SignalEvent::EXPERIENCE_RECORDING_EVENTS)
                ->toBase()
                ->update([
                    'properties' => null,
                    'property_types' => null,
                    'marketing_property_keys' => null,
                ]);

            $this->stripEventMarketingProperties($lockedProperty->id, $consent->id);

            SignalEvent::query()->forOwner()
                ->where('tracked_property_id', $lockedProperty->id)
                ->where('consent_id', $consent->id)
                ->toBase()
                ->update([
                    'consent_id' => null,
                    'consent_basis' => ConsentBasis::Anonymized->value,
                    'signal_identity_id' => null,
                    'referrer' => null,
                    'source' => null,
                    'medium' => null,
                    'campaign' => null,
                    'content' => null,
                    'term' => null,
                    'marketing_property_keys' => null,
                ]);

            SignalIdentity::query()->forOwner()
                ->where('tracked_property_id', $lockedProperty->id)
                ->where('consent_id', $consent->id)
                ->delete();

            $this->exports->invalidate($lockedProperty->id);
        });
    }

    public function anonymizeSubject(string $subject, ?ConsentDecisionContext $context = null): int
    {
        $owner = SignalOwnershipGuard::resolveOwnerOrFail('anonymize signal subject');
        $propertyIds = $this->matchingPropertyIds($subject, $owner);

        foreach ($propertyIds as $propertyId) {
            $this->anonymize($propertyId, $subject, $context);
        }

        return count($propertyIds);
    }

    public function delete(string $propertyId, string $subject, ?ConsentDecisionContext $context = null): void
    {
        $owner = SignalOwnershipGuard::resolveOwnerOrFail('erase signal subject');
        $property = SignalOwnershipGuard::findPropertyOrFail($propertyId, $owner);

        $property->getConnection()->transaction(function () use ($property, $subject, $context): void {
            [$lockedProperty, $consent] = $this->tombstoneConsent($property, $subject, 'deleted', $context);

            $this->projectionWork->handle($lockedProperty, $consent->id);

            SignalInbox::query()->forOwner()->where('tracked_property_id', $lockedProperty->id)->where('consent_id', $consent->id)->delete();
            SignalIdentity::query()->forOwner()->where('tracked_property_id', $lockedProperty->id)->where('consent_id', $consent->id)->delete();
            SignalSession::query()->forOwner()->where('tracked_property_id', $lockedProperty->id)->where('consent_id', $consent->id)->delete();
            SignalEvent::query()->forOwner()->where('tracked_property_id', $lockedProperty->id)->where('consent_id', $consent->id)->delete();
            $this->exports->invalidate($lockedProperty->id);
        });
    }

    public function deleteSubject(string $subject, ?ConsentDecisionContext $context = null): int
    {
        $owner = SignalOwnershipGuard::resolveOwnerOrFail('erase signal subject');
        $propertyIds = $this->matchingPropertyIds($subject, $owner);

        foreach ($propertyIds as $propertyId) {
            $this->delete($propertyId, $subject, $context);
        }

        return count($propertyIds);
    }

    /** @return array{0: TrackedProperty, 1: SignalConsent, 2: CarbonImmutable} */
    private function tombstoneConsent(TrackedProperty $property, string $subject, string $status, ?ConsentDecisionContext $context): array
    {
        $lockedProperty = TrackedProperty::query()->forOwner()->whereKey($property->id)->sharedLock()->firstOrFail();
        $this->cache->forgetConsent((string) $lockedProperty->id);
        $hash = $this->consents->subjectHash($lockedProperty->id, $subject);
        CrossTenantQuery::lockConsentSubject($lockedProperty, $hash);
        $consent = SignalConsent::query()->forOwner()->where('tracked_property_id', $lockedProperty->id)
            ->where('subject_hash', $hash)->lockForUpdate()->firstOrFail();

        $now = CarbonImmutable::now();
        $previousStatus = $consent->status;
        $previousPurposes = $consent->purposes ?? [];
        $validated = $context !== null ? $this->consents->validateDecisionContext($context, $consent->policy_version) : null;
        $decisionMethod = $validated !== null ? ($validated['decision_method'] ?? $consent->decision_method) : $consent->decision_method;
        $locale = $validated !== null ? ($validated['locale'] ?? $consent->locale) : $consent->locale;
        $jurisdiction = $validated !== null ? ($validated['jurisdiction'] ?? $consent->jurisdiction) : $consent->jurisdiction;
        $legalBasis = $validated !== null ? $validated['legal_basis'] : $consent->legal_basis;

        $consent->update([
            'status' => $status,
            'token_hash' => null,
            'purposes' => [],
            'decision_method' => $decisionMethod,
            'locale' => $locale,
            'jurisdiction' => $jurisdiction,
            'legal_basis' => $legalBasis,
            'decided_at' => $now,
            'expires_at' => null,
            'erased_at' => $now,
        ]);

        SignalConsentEvent::query()->create([
            'tracked_property_id' => $lockedProperty->id,
            'consent_id' => $consent->id,
            'owner_type' => $lockedProperty->owner_type,
            'owner_id' => $lockedProperty->owner_id,
            'subject_hash' => $hash,
            'event_type' => $status,
            'previous_status' => $previousStatus,
            'status' => $status,
            'previous_purposes' => $previousPurposes,
            'purposes' => [],
            'policy_version' => $consent->policy_version,
            'decision_method' => $decisionMethod,
            'locale' => $locale,
            'jurisdiction' => $jurisdiction,
            'legal_basis' => $legalBasis,
            'expires_at' => null,
            'occurred_at' => $now,
            'created_at' => $now,
        ]);

        return [$lockedProperty, $consent, $now];
    }

    private function stripEventMarketingProperties(string $propertyId, string $consentId): void
    {
        $after = null;

        do {
            $query = SignalEvent::query()->forOwner()
                ->where('tracked_property_id', $propertyId)
                ->where('consent_id', $consentId)
                ->whereNotNull('properties')
                ->whereNotIn('event_name', SignalEvent::EXPERIENCE_RECORDING_EVENTS)
                ->orderBy('id')
                ->limit(200);

            if ($after !== null) {
                $query->where('id', '>', $after);
            }

            $events = $query->get(['id', 'event_name', 'properties', 'marketing_property_keys']);

            foreach ($events as $event) {
                $properties = $event->properties;

                if (! is_array($properties)) {
                    continue;
                }

                $recordedKeys = is_array($event->marketing_property_keys)
                    ? array_values(array_filter($event->marketing_property_keys, 'is_string'))
                    : [];
                $cleaned = $this->prepare->withoutMarketingProperties($event->event_name, $properties, $recordedKeys);
                $cleaned = $cleaned === [] ? null : $cleaned;

                SignalEvent::query()->forOwner()
                    ->whereKey($event->id)
                    ->toBase()
                    ->update([
                        'properties' => $cleaned === null ? null : json_encode($cleaned, JSON_THROW_ON_ERROR),
                        'property_types' => ($types = $this->propertyTypeInferrer->infer($cleaned)) === null ? null : json_encode($types, JSON_THROW_ON_ERROR),
                        'marketing_property_keys' => null,
                    ]);
            }

            $after = $events->count() === 200 ? (string) $events->last()?->id : null;
        } while ($after !== null);
    }

    /** @return list<string> */
    private function matchingPropertyIds(string $subject, ?Model $owner): array
    {
        $properties = TrackedProperty::query()->withoutOwnerScope()
            ->where('owner_type', $owner?->getMorphClass())
            ->where('owner_id', $owner?->getKey())
            ->orderBy('id')
            ->get(['id']);

        $matched = [];

        foreach ($properties as $property) {
            $hash = $this->consents->subjectHash((string) $property->id, $subject);
            $exists = SignalConsent::query()->withoutOwnerScope()
                ->where('owner_type', $owner?->getMorphClass())
                ->where('owner_id', $owner?->getKey())
                ->where('tracked_property_id', $property->id)
                ->where('subject_hash', $hash)
                ->exists();

            if ($exists) {
                $matched[] = (string) $property->id;
            }
        }

        return $matched;
    }
}
