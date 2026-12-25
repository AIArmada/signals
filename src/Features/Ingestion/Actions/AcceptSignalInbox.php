<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Contracts\ResolvedPrivacyPolicy;
use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Exceptions\SignalRetentionExpired;
use AIArmada\Signals\Features\Ingestion\Api\ConsentBasis;
use AIArmada\Signals\Features\Ingestion\Api\SignalPurpose;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Queries\CrossTenantQuery;
use AIArmada\Signals\Features\Ingestion\Queries\ReadSignalConsent;
use AIArmada\Signals\Features\Ingestion\Support\HttpRequestSessionMetadata;
use AIArmada\Signals\Features\Ingestion\Support\PrepareSignalEvent;
use AIArmada\Signals\Features\Ingestion\Support\SignalPropertyFilter;
use AIArmada\Signals\Support\RecordingTransaction;
use AIArmada\Signals\Support\SignalIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final readonly class AcceptSignalInbox
{
    public function __construct(
        private PrepareSignalEvent $prepare,
        private ReadSignalConsent $consent,
        private SignalPropertyFilter $privacy,
        private HttpRequestSessionMetadata $sessionMetadata,
    ) {}

    /**
     * @param  array<int, array<string, mixed>>  $payloads
     * @param  (callable(int, string): void)|null  $onReject
     * @return array<int, array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|array{status: 'rejected', code: string}>
     */
    public function acceptBatch(TrackedProperty $property, array $payloads, bool $trusted, ?callable $onReject = null): array
    {
        $results = [];
        $rejections = [];

        foreach ($payloads as $index => $payload) {
            $key = $payload['idempotency_key'] ?? null;

            if (! is_string($key) || SignalIdentifier::normalize($key) !== $key) {
                $results[$index] = ['status' => 'rejected', 'code' => 'invalid_event'];
                $rejections[$index] = 'Deferred ingestion requires a valid idempotency key.';
                unset($payloads[$index]);
            }
        }

        if ($payloads === []) {
            $this->flushRejections($onReject, $rejections);

            return $results;
        }

        uasort($payloads, static fn (array $left, array $right): int => strcmp((string) $left['idempotency_key'], (string) $right['idempotency_key']));

        $owner = OwnerContext::fromTypeAndId($property->owner_type, $property->owner_id);

        if ($property->hasOwner() && $owner === null) {
            $reason = (new SignalConsentDenied)->getMessage();

            foreach ($payloads as $index => $payload) {
                $results[$index] = ['status' => 'rejected', 'code' => 'consent_denied'];
                $rejections[$index] = $reason;
            }

            ksort($results);
            $this->flushRejections($onReject, $rejections);

            return $results;
        }

        $preparedPayloads = [];

        foreach ($payloads as $index => $payload) {
            try {
                $preparedPayloads[$index] = $this->prepare->prepare($property, $payload, $trusted);
            } catch (InvalidArgumentException $exception) {
                $results[$index] = ['status' => 'rejected', 'code' => 'invalid_event'];
                $rejections[$index] = $exception->getMessage();
                unset($payloads[$index]);
            }
        }

        if ($payloads === []) {
            ksort($results);
            $this->flushRejections($onReject, $rejections);

            return $results;
        }

        /** @var array{results: array<int, array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|array{status: 'rejected', code: string}>, rejections: array<int, string>} $committed */
        $committed = OwnerContext::withOwner($owner, fn (): array => $property->getConnection()->transaction(function () use ($property, $payloads, $preparedPayloads, $trusted, $results): array {
            $txRejections = [];

            try {
                ['property' => $lockedProperty, 'grants' => $grants, 'bases' => $bases] = $this->consent->lockBatchEventContexts($property, $payloads);
            } catch (SignalConsentDenied $exception) {
                foreach ($payloads as $index => $payload) {
                    $results[$index] = ['status' => 'rejected', 'code' => 'consent_denied'];
                    $txRejections[$index] = $exception->getMessage();
                }

                ksort($results);

                return ['results' => $results, 'rejections' => $txRejections];
            }

            $policy = $this->consent->policy((string) $lockedProperty->id);
            $source = $trusted ? SignalEvent::INGESTION_SOURCE_TRUSTED : SignalEvent::INGESTION_SOURCE_BROWSER;
            $keys = array_values(array_map(static fn (array $payload): string => (string) $payload['idempotency_key'], $payloads));
            CrossTenantQuery::lockEventKeys($property, $source, $keys);
            ['receipts' => $receipts, 'events' => $events] = CrossTenantQuery::inspectExistingEventKeys($property, $source, $keys);
            $now = CarbonImmutable::now();
            $rows = [];

            foreach ($payloads as $index => $payload) {
                try {
                    $prepared = $preparedPayloads[$index];

                    if (! array_key_exists($index, $grants)) {
                        throw new SignalConsentDenied;
                    }

                    $grant = $grants[$index];
                    $basis = $bases[$index] ?? $this->consent->evaluatePurpose($policy, SignalPurpose::Analytics, $grant, $now);

                    if ($basis === null) {
                        throw new SignalConsentDenied;
                    }

                    $key = (string) $prepared['idempotencyKey'];
                    $plan = $this->planReceipt($property, $lockedProperty, $grant, $basis, $policy, $prepared, $trusted, $receipts[$key] ?? null, $events[$key] ?? null, $now);
                    $results[$index] = $plan['result'];

                    if ($plan['row'] !== null) {
                        $rows[] = $plan['row'];
                        $receipt = new SignalInbox;
                        $receipt->forceFill(array_intersect_key($plan['row'], array_flip(['id', 'owner_type', 'owner_id', 'consent_id', 'consent_basis', 'status'])));
                        $receipts[$key] = $receipt;
                    }
                } catch (SignalConsentDenied $exception) {
                    $results[$index] = ['status' => 'rejected', 'code' => 'consent_denied'];
                    $txRejections[$index] = $exception->getMessage();
                } catch (SignalRetentionExpired $exception) {
                    $results[$index] = ['status' => 'rejected', 'code' => 'retention_expired'];
                    $txRejections[$index] = $exception->getMessage();
                } catch (InvalidArgumentException $exception) {
                    $results[$index] = ['status' => 'rejected', 'code' => 'invalid_event'];
                    $txRejections[$index] = $exception->getMessage();
                }
            }

            if ($rows !== [] && SignalInbox::query()->insertOrIgnore($rows) !== count($rows)) {
                throw new RuntimeException('A deferred receipt changed outside its locked batch.');
            }

            ksort($results);

            return ['results' => $results, 'rejections' => $txRejections];
        }, 3));

        $this->flushRejections($onReject, $rejections + $committed['rejections']);

        return $committed['results'];
    }

    /**
     * @param  (callable(int, string): void)|null  $onReject
     * @param  array<int, string>  $rejections
     */
    private function flushRejections(?callable $onReject, array $rejections): void
    {
        if ($onReject === null || $rejections === []) {
            return;
        }

        ksort($rejections);

        foreach ($rejections as $index => $reason) {
            $onReject($index, $reason);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}
     */
    public function accept(TrackedProperty $property, array $payload, bool $trusted): array
    {
        $prepared = $this->prepare->prepare($property, $payload, $trusted);
        $key = SignalIdentifier::normalize($prepared['idempotencyKey']);

        if ($key === null || $key !== $prepared['idempotencyKey']) {
            throw new InvalidArgumentException('Deferred ingestion requires a valid idempotency key.');
        }

        $owner = OwnerContext::fromTypeAndId($property->owner_type, $property->owner_id);

        if ($property->hasOwner() && $owner === null) {
            throw new SignalConsentDenied;
        }

        return OwnerContext::withOwner($owner, fn (): array => RecordingTransaction::run(function () use ($property, $prepared, $payload, $trusted): array {
            ['property' => $lockedProperty, 'grant' => $grant, 'basis' => $basis] = $this->consent->lockEventContext($property, $payload);
            $policy = $this->consent->policy((string) $lockedProperty->id);

            return $this->acceptPrepared($property, $lockedProperty, $grant, $basis, $policy, $prepared, $trusted);
        }, attempts: 5, connection: $property->getConnection()));
    }

    /**
     * @param  array{payload: array<string,mixed>, ingestionSource: string, sourceEventId: ?string, idempotencyKey: ?string, occurredAt: CarbonImmutable, properties: array<string,mixed>|null, revenueMinor: int, refundedMinor: int, activeDuration: int, currency: string}  $prepared
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}
     */
    private function acceptPrepared(TrackedProperty $property, TrackedProperty $lockedProperty, ?SignalConsent $grant, ConsentBasis $basis, ResolvedPrivacyPolicy $policy, array $prepared, bool $trusted): array
    {
        $key = SignalIdentifier::normalize($prepared['idempotencyKey']);

        if ($key === null || $key !== $prepared['idempotencyKey']) {
            throw new InvalidArgumentException('Deferred ingestion requires a valid idempotency key.');
        }

        $source = $prepared['ingestionSource'];
        CrossTenantQuery::lockEventKey($property, $source, $key);
        ['receipts' => $receipts, 'events' => $events] = CrossTenantQuery::inspectExistingEventKeys($property, $source, [$key]);
        $receipt = $receipts[$key] ?? null;
        $existing = $receipt === null ? ($events[$key] ?? null) : null;
        $plan = $this->planReceipt($property, $lockedProperty, $grant, $basis, $policy, $prepared, $trusted, $receipt, $existing);

        if ($plan['row'] === null || SignalInbox::query()->insertOrIgnore($plan['row']) === 1) {
            return $plan['result'];
        }

        $row = SignalInbox::query()->forOwner()->where('tracked_property_id', $property->id)
            ->where('ingestion_source', $source)->where('idempotency_key', $key)->firstOrFail();

        return $this->existingReceipt($property, $grant, $row);
    }

    /**
     * @param  array{payload: array<string,mixed>, ingestionSource: string, sourceEventId: ?string, idempotencyKey: ?string, occurredAt: CarbonImmutable, properties: array<string,mixed>|null, revenueMinor: int, refundedMinor: int, activeDuration: int, currency: string}  $prepared
     * @return array{result: array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}, row: array<string, mixed>|null}
     */
    private function planReceipt(TrackedProperty $property, TrackedProperty $lockedProperty, ?SignalConsent $grant, ConsentBasis $basis, ResolvedPrivacyPolicy $policy, array $prepared, bool $trusted, ?SignalInbox $receipt, ?SignalEvent $existing, ?CarbonImmutable $now = null): array
    {
        $key = SignalIdentifier::normalize($prepared['idempotencyKey']);

        if ($key === null || $key !== $prepared['idempotencyKey']) {
            throw new InvalidArgumentException('Deferred ingestion requires a valid idempotency key.');
        }

        $grantId = $grant?->id;
        $revision = $grant === null ? null : $grant->revision();

        if ($grant !== null && $revision === null) {
            throw new SignalConsentDenied;
        }

        $source = $prepared['ingestionSource'];

        if ($receipt !== null) {
            return ['result' => $this->existingReceipt($property, $grant, $receipt), 'row' => null];
        }

        if ($existing !== null) {
            if ($existing->consent_id !== $grantId) {
                throw new SignalConsentDenied;
            }

            return ['result' => ['receipt_id' => null, 'event_id' => $existing->id, 'status' => 'processed', 'duplicate' => true], 'row' => null];
        }

        $now ??= CarbonImmutable::now();
        CrossTenantQuery::assertOpenLockedEvent($lockedProperty, $prepared['occurredAt']);
        $safe = $this->prepare->restrict($prepared['payload'], $grant, $source, now: $now, policy: $policy, trackedProperty: $lockedProperty);
        $receiptBasis = $basis;

        if (in_array($safe['event_name'] ?? null, SignalEvent::EXPERIENCE_RECORDING_EVENTS, true)) {
            $experienceBasis = $this->consent->evaluatePurpose($policy, SignalPurpose::ExperienceRecording, $grant, $now);

            if ($experienceBasis === null) {
                throw new SignalConsentDenied;
            }

            $receiptBasis = $experienceBasis;
        }
        $safe = array_intersect_key($safe, array_flip([
            'event_name', 'event_category', 'external_id', 'anonymous_id', 'email', 'traits',
            'session_identifier', 'session_started_at', 'occurred_at', 'path', 'url', 'referrer',
            'country_code', 'country_source', 'ip_address', 'device_type', 'device_brand', 'device_model', 'browser', 'browser_version',
            'os', 'os_version', 'is_bot', 'source', 'medium', 'campaign', 'content', 'term',
            'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'properties',
        ]));
        $countrySource = $this->sessionMetadata->normalizeCountrySource($safe['country_source'] ?? null);

        if ($countrySource !== null) {
            $safe['country_source'] = $countrySource;
        } else {
            unset($safe['country_source']);
        }

        $ipAddress = $this->sessionMetadata->normalizePayloadIpAddress($safe['ip_address'] ?? null, (string) $property->id);

        if ($ipAddress !== null) {
            $safe['ip_address'] = $ipAddress;
        } else {
            unset($safe['ip_address']);
        }
        $safe['traits'] = $this->privacy->filter(is_array($safe['traits'] ?? null) ? $safe['traits'] : null);
        $marketingKeys = $this->prepare->marketingKeys((string) $safe['event_name'], is_array($safe['properties'] ?? null) ? $safe['properties'] : []);

        if ($marketingKeys !== []) {
            $safe['marketing_property_keys'] = $marketingKeys;
        }

        $safe['idempotency_key'] = $key;
        $safe['active_duration_milliseconds'] = $prepared['activeDuration'];

        if ($trusted) {
            $safe['source_event_id'] = $prepared['sourceEventId'];
            $safe['revenue_minor'] = $prepared['revenueMinor'];
            $safe['refunded_minor'] = $prepared['refundedMinor'];
            $safe['currency'] = $prepared['currency'];
        }

        $nowIso = $now->toIso8601String();
        $id = (string) Str::uuid7();
        $row = [
            'id' => $id, 'tracked_property_id' => $property->id,
            'owner_type' => $property->owner_type, 'owner_id' => $property->owner_id,
            'consent_id' => $grantId, 'consent_basis' => $receiptBasis->value, 'consent_revision' => $revision,
            'ingestion_source' => $source, 'idempotency_key' => $key,
            'payload' => json_encode($safe, JSON_THROW_ON_ERROR),
            'status' => 'pending', 'attempts' => 0, 'available_at' => $nowIso,
            'occurred_at' => $prepared['occurredAt']->utc()->toIso8601String(),
            'created_at' => $nowIso, 'updated_at' => $nowIso,
        ];

        return ['result' => ['receipt_id' => $id, 'event_id' => null, 'status' => 'pending', 'duplicate' => false], 'row' => $row];
    }

    /** @return array{receipt_id: string, event_id: string|null, status: string, duplicate: bool} */
    private function existingReceipt(TrackedProperty $property, ?SignalConsent $grant, SignalInbox $receipt): array
    {
        if ($receipt->consent_id !== $grant?->id || $receipt->owner_type !== $property->owner_type || $receipt->owner_id !== $property->owner_id) {
            throw new SignalConsentDenied;
        }

        return ['receipt_id' => $receipt->id, 'event_id' => $receipt->event_id, 'status' => $receipt->status, 'duplicate' => true];
    }
}
