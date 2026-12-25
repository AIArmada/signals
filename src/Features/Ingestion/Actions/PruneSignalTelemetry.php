<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Alerts\Api\PruneAlertHistory;
use AIArmada\Signals\Features\Ingestion\Api\ConsentBasis;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsentEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\PrepareSignalEvent;
use AIArmada\Signals\Features\Ingestion\Support\SignalEventPropertyTypeInferrer;
use AIArmada\Signals\Features\Reporting\Api\InvalidatePropertyExports;
use AIArmada\Signals\Features\Reporting\Api\PruneRollups;
use AIArmada\Signals\Support\ProjectionWindow;
use AIArmada\Signals\Support\RetentionPolicy;
use Carbon\CarbonImmutable;
use Closure;
use InvalidArgumentException;

final readonly class PruneSignalTelemetry
{
    /** @var list<string> */
    public const array STAGES = [
        'consents',
        'inbox',
        'identities',
        'geo',
        'ip',
        'consent_audit',
        'anonymize',
        'events',
        'sessions',
        'rollups',
        'alerts',
        'page_snapshots',
    ];

    private const int ANONYMIZE_VALUES_CHUNK_SIZE = 500;

    public function __construct(
        private PruneRollups $rollups,
        private PruneAlertHistory $alerts,
        private InvalidatePropertyExports $exports,
        private PrepareSignalEvent $prepare,
        private SignalEventPropertyTypeInferrer $propertyTypeInferrer,
        private CleanUpPageSnapshots $pageSnapshots,
    ) {}

    /**
     * Drain every enabled stage in bounded batches until no eligible work
     * remains, the batch budget is exhausted, or the deadline passes.
     * $deadlineNs is an absolute hrtime(true) nanosecond deadline (null =
     * unlimited); $maxBatches = 0 means unlimited batches.
     *
     * @param  list<string>|null  $onlyStages
     * @return array{counts: array<string, int>, total: int, batches: int, has_more: bool, elapsed_ms: float}
     */
    public function run(
        int $batchSize = 1000,
        ?int $deadlineNs = null,
        int $maxBatches = 0,
        int $sleepMs = 25,
        ?array $onlyStages = null,
    ): array {
        $startedAt = hrtime(true);
        $batchSize = $this->clampBatchSize($batchSize);
        $maxBatches = max(0, $maxBatches);
        $sleepMs = max(0, $sleepMs);
        $enabledStages = $this->normalizeStages($onlyStages);

        /** @var array<string, int> $counts */
        $counts = [];

        foreach ($enabledStages as $stage) {
            $counts[$stage] = 0;
        }

        $now = CarbonImmutable::now();
        $hasStage = array_fill_keys($enabledStages, true);

        /** @var list<TrackedProperty> $properties */
        $properties = [];

        foreach (TrackedProperty::query()->forOwner()->orderBy('id')->lazyById(100) as $property) {
            $properties[] = $property;
        }

        /** @var array<string, bool> $needsExportInvalidation */
        $needsExportInvalidation = [];
        /** @var array<string, array<string, CarbonImmutable>> $rawCutoffsByProperty */
        $rawCutoffsByProperty = [];
        /** @var array<string, bool> $eventsDrainedByProperty */
        $eventsDrainedByProperty = [];
        /** @var array<string, array<string, bool>> $rawWatermarkAttempted */
        $rawWatermarkAttempted = [];
        /** @var array<string, bool> $propertyDone */
        $propertyDone = [];

        $batches = 0;
        $hasMore = false;
        $unscopedAlertsDone = ! isset($hasStage['alerts']);
        $cursor = 0;

        try {
            while (true) {
                if ($maxBatches > 0 && $batches >= $maxBatches) {
                    $hasMore = $this->hasPendingWork($properties, $propertyDone, $unscopedAlertsDone);

                    break;
                }

                if ($deadlineNs !== null && hrtime(true) >= $deadlineNs) {
                    $hasMore = $this->hasPendingWork($properties, $propertyDone, $unscopedAlertsDone);

                    break;
                }

                $property = $this->nextActiveProperty($properties, $propertyDone, $cursor);

                if ($property === null && $unscopedAlertsDone) {
                    $hasMore = false;

                    break;
                }

                if ($batches > 0 && $sleepMs > 0) {
                    usleep($sleepMs * 1000);
                }

                $batches++;
                $batchChanged = 0;

                if ($property !== null) {
                    $batchCounts = $this->drainPropertyBatch(
                        $property,
                        $now,
                        $batchSize,
                        $hasStage,
                        $rawCutoffsByProperty,
                        $eventsDrainedByProperty,
                        $rawWatermarkAttempted,
                        $needsExportInvalidation,
                    );

                    foreach ($batchCounts as $stage => $delta) {
                        $counts[$stage] = ($counts[$stage] ?? 0) + $delta;
                        $batchChanged += $delta;
                    }

                    if ($batchChanged === 0) {
                        $propertyDone[$property->id] = true;
                    }
                } elseif (! $unscopedAlertsDone) {
                    $owner = OwnerContext::resolve();
                    $deletedAlerts = $this->alerts->prune(
                        null,
                        $now->subDays(RetentionPolicy::days('logs', $owner?->getMorphClass(), $owner === null ? null : (string) $owner->getKey())),
                        $now->subDays(RetentionPolicy::days('deliveries', $owner?->getMorphClass(), $owner === null ? null : (string) $owner->getKey())),
                        $batchSize,
                    );
                    $counts['alerts'] = ($counts['alerts'] ?? 0) + $deletedAlerts;

                    if ($deletedAlerts === 0) {
                        $unscopedAlertsDone = true;
                    }
                }
            }
        } finally {
            foreach (array_keys($needsExportInvalidation) as $propertyId) {
                $this->exports->invalidate($propertyId);
            }
        }

        return [
            'counts' => $counts,
            'total' => array_sum($counts),
            'batches' => $batches,
            'has_more' => $hasMore,
            'elapsed_ms' => round((hrtime(true) - $startedAt) / 1_000_000, 3),
        ];
    }

    /**
     * @return list<string>|null
     */
    public static function parseStages(?string $csv): ?array
    {
        if ($csv === null || mb_trim($csv) === '') {
            return null;
        }

        $stages = array_values(array_filter(
            array_map(static fn (string $part): string => mb_trim($part), explode(',', $csv)),
            static fn (string $part): bool => $part !== '',
        ));

        return $stages === [] ? null : array_values(array_unique($stages));
    }

    private function clampBatchSize(int $value): int
    {
        $configuredMax = config('signals.retention.prune.max_batch_size', 10000);
        $max = is_int($configuredMax) && $configuredMax >= 1 ? $configuredMax : 10000;

        return max(1, min($max, $value));
    }

    /**
     * @param  list<string>|null  $onlyStages
     * @return list<string>
     */
    private function normalizeStages(?array $onlyStages): array
    {
        if ($onlyStages === null) {
            return self::STAGES;
        }

        $unknown = array_values(array_diff($onlyStages, self::STAGES));

        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown Signals prune stage(s): ' . implode(', ', $unknown));
        }

        return array_values(array_filter(
            self::STAGES,
            static fn (string $stage): bool => in_array($stage, $onlyStages, true),
        ));
    }

    /**
     * @param  list<TrackedProperty>  $properties
     * @param  array<string, bool>  $propertyDone
     */
    private function hasPendingWork(array $properties, array $propertyDone, bool $unscopedAlertsDone): bool
    {
        if (! $unscopedAlertsDone) {
            return true;
        }

        foreach ($properties as $property) {
            if (! ($propertyDone[$property->id] ?? false)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<TrackedProperty>  $properties
     * @param  array<string, bool>  $propertyDone
     */
    private function nextActiveProperty(array $properties, array $propertyDone, int &$cursor): ?TrackedProperty
    {
        $total = count($properties);

        if ($total === 0) {
            return null;
        }

        for ($checked = 0; $checked < $total; $checked++) {
            $index = $cursor % $total;
            $cursor = ($cursor + 1) % $total;
            $candidate = $properties[$index];

            if (! ($propertyDone[$candidate->id] ?? false)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param  array<string, true>  $hasStage
     * @param  array<string, array<string, CarbonImmutable>>  $rawCutoffsByProperty
     * @param  array<string, bool>  $eventsDrainedByProperty
     * @param  array<string, array<string, bool>>  $rawWatermarkAttempted
     * @param  array<string, bool>  $needsExportInvalidation
     * @return array<string, int>
     */
    private function drainPropertyBatch(
        TrackedProperty $property,
        CarbonImmutable $now,
        int $limit,
        array $hasStage,
        array &$rawCutoffsByProperty,
        array &$eventsDrainedByProperty,
        array &$rawWatermarkAttempted,
        array &$needsExportInvalidation,
    ): array {
        $cutoff = fn (string $kind): CarbonImmutable => $now->subDays(RetentionPolicy::days($kind, $property->owner_type, $property->owner_id, $property->settings));
        $inboxProcessedCutoff = $now->subDays(RetentionPolicy::inboxProcessedDays($property->owner_type, $property->owner_id, $property->settings));
        $ipDays = RetentionPolicy::nullableDays('ip', $property->owner_type, $property->owner_id, $property->settings);
        $anonymizeRawDays = RetentionPolicy::anonymizeRawDays($property->owner_type, $property->owner_id, $property->settings);
        $counts = [];

        $runMetadataTxn = isset($hasStage['consents'])
            || isset($hasStage['inbox'])
            || isset($hasStage['identities'])
            || isset($hasStage['geo'])
            || (isset($hasStage['ip']) && $ipDays !== null)
            || isset($hasStage['consent_audit'])
            || isset($hasStage['page_snapshots']);

        if ($runMetadataTxn) {
            $metaCounts = $this->runMetadataBatch($property, $cutoff, $inboxProcessedCutoff, $ipDays, $limit, $now, $hasStage);

            foreach ($metaCounts as $stage => $delta) {
                $counts[$stage] = ($counts[$stage] ?? 0) + $delta;
            }

            if (($metaCounts['consents'] ?? 0) > 0) {
                $needsExportInvalidation[$property->id] = true;
            }
        }

        if (isset($hasStage['anonymize']) && $anonymizeRawDays !== null) {
            $anonymized = $this->anonymizeExpiredRaw($property, $now->subDays($anonymizeRawDays), $limit, invalidateExports: false);
            $counts['anonymize'] = $anonymized;

            if ($anonymized > 0) {
                $needsExportInvalidation[$property->id] = true;
            }
        }

        /** @var list<string> $rawKinds */
        $rawKinds = [];

        if (isset($hasStage['events'])) {
            $rawKinds[] = 'events';
        }

        if (isset($hasStage['sessions'])) {
            $rawKinds[] = 'sessions';
        }

        if ($rawKinds !== []) {
            $eligibleCutoffs = $rawCutoffsByProperty[$property->id] ?? [];

            if (! ($eventsDrainedByProperty[$property->id] ?? false)
                && ! ($rawWatermarkAttempted[$property->id]['events'] ?? false)
                && in_array('events', $rawKinds, true)
                && ! isset($eligibleCutoffs['events'])
                && ! SignalEvent::query()->forOwner()
                    ->where('tracked_property_id', $property->id)
                    ->where('occurred_at', '<', $cutoff('events'))
                    ->exists()) {
                $eventsDrainedByProperty[$property->id] = true;
            }

            $attemptKinds = [];

            foreach ($rawKinds as $kind) {
                if (isset($eligibleCutoffs[$kind]) || ($rawWatermarkAttempted[$property->id][$kind] ?? false)) {
                    continue;
                }

                if ($kind === 'sessions'
                    && in_array('events', $rawKinds, true)
                    && ! ($eventsDrainedByProperty[$property->id] ?? false)) {
                    continue;
                }

                $attemptKinds[] = $kind;
            }

            if ($attemptKinds !== []) {
                foreach ($attemptKinds as $kind) {
                    $rawWatermarkAttempted[$property->id][$kind] = true;
                }

                $eligibleCutoffs = [
                    ...$eligibleCutoffs,
                    ...$this->advanceRawWatermark($property, $cutoff, $attemptKinds),
                ];
            }

            if ($eligibleCutoffs !== []) {
                $rawCounts = $this->deleteExpiredRawBatch($property, $eligibleCutoffs, $limit);

                foreach ($rawCounts as $kind => $delta) {
                    $counts[$kind] = $delta;
                }

                if (($rawCounts['events'] ?? null) === 0) {
                    $eventsDrainedByProperty[$property->id] = true;

                    if (in_array('sessions', $rawKinds, true) && ! isset($eligibleCutoffs['sessions']) && ! ($rawWatermarkAttempted[$property->id]['sessions'] ?? false)) {
                        $rawWatermarkAttempted[$property->id]['sessions'] = true;
                        $sessionCutoffs = $this->advanceRawWatermark($property, $cutoff, ['sessions']);

                        if ($sessionCutoffs !== []) {
                            $eligibleCutoffs = [...$eligibleCutoffs, ...$sessionCutoffs];
                            $sessionCounts = $this->deleteExpiredRawBatch($property, $sessionCutoffs, $limit);

                            foreach ($sessionCounts as $kind => $delta) {
                                $counts[$kind] = $delta;
                            }
                        }
                    }
                }
            }

            $rawCutoffsByProperty[$property->id] = $eligibleCutoffs;
        }

        if (isset($hasStage['rollups'])) {
            $counts['rollups'] = $this->rollups->prune($property->id, $cutoff('rollups')->setTimezone($property->timezone), $limit);
        }

        if (isset($hasStage['alerts'])) {
            $counts['alerts'] = $this->alerts->prune($property->id, $cutoff('logs'), $cutoff('deliveries'), $limit);
        }

        return $counts;
    }

    /**
     * @param  Closure(string): CarbonImmutable  $cutoff
     * @param  array<string, true>  $hasStage
     * @return array<string, int>
     */
    private function runMetadataBatch(
        TrackedProperty $property,
        Closure $cutoff,
        CarbonImmutable $inboxProcessedCutoff,
        ?int $ipDays,
        int $limit,
        CarbonImmutable $now,
        array $hasStage,
    ): array {
        return $property->getConnection()->transaction(function () use ($property, $cutoff, $inboxProcessedCutoff, $ipDays, $limit, $now, $hasStage): array {
            $locked = TrackedProperty::query()->forOwner()->whereKey($property->id)->sharedLock()->firstOrFail();

            $counts = [];
            $expiredConsentIds = collect();

            if (isset($hasStage['consents'])) {
                $consents = SignalConsent::query()->forOwner()->where('tracked_property_id', $property->id)
                    ->where('status', 'granted')->where('expires_at', '<=', $now);
                $expiringConsents = (clone $consents)->orderBy('expires_at')->orderBy('id')->limit($limit)->lock('FOR UPDATE SKIP LOCKED')->get();
                $expiredConsentIds = $expiringConsents->pluck('id');

                $counts['consents'] = $expiredConsentIds->isNotEmpty()
                    ? $consents->whereIn('id', $expiredConsentIds)->update(['status' => 'expired', 'token_hash' => null, 'purposes' => '[]', 'decided_at' => $now])
                    : 0;

                foreach ($expiringConsents as $expiringConsent) {
                    SignalConsentEvent::query()->create([
                        'tracked_property_id' => $property->id,
                        'consent_id' => $expiringConsent->id,
                        'owner_type' => $property->owner_type,
                        'owner_id' => $property->owner_id,
                        'subject_hash' => $expiringConsent->subject_hash,
                        'event_type' => 'expired',
                        'previous_status' => $expiringConsent->status,
                        'status' => 'expired',
                        'previous_purposes' => $expiringConsent->purposes ?? [],
                        'purposes' => [],
                        'policy_version' => $expiringConsent->policy_version,
                        'decision_method' => $expiringConsent->decision_method,
                        'locale' => $expiringConsent->locale,
                        'jurisdiction' => $expiringConsent->jurisdiction,
                        'legal_basis' => $expiringConsent->legal_basis,
                        'expires_at' => $expiringConsent->expires_at,
                        'occurred_at' => $now,
                        'created_at' => $now,
                    ]);
                }

                if ($expiredConsentIds->isNotEmpty()) {
                    SignalEvent::query()->forOwner()->where('tracked_property_id', $property->id)
                        ->whereIn('consent_id', $expiredConsentIds)
                        ->where('consent_basis', ConsentBasis::Consent->value)
                        ->whereIn('event_name', SignalEvent::EXPERIENCE_RECORDING_EVENTS)
                        ->update(['properties' => null, 'property_types' => null, 'marketing_property_keys' => null]);
                    SignalInbox::query()->forOwner()->where('tracked_property_id', $property->id)->whereIn('consent_id', $expiredConsentIds)->whereIn('status', ['pending', 'quarantined'])->update([
                        'status' => 'discarded', 'payload' => null, 'failure_code' => 'consent_expired', 'processed_at' => $now,
                    ]);
                }
            }

            if (isset($hasStage['inbox'])) {
                $inboxCount = 0;

                $stale = SignalInbox::query()->forOwner()->where('tracked_property_id', $property->id)->where('status', 'pending')->where('created_at', '<', $cutoff('events'));
                $staleIds = (clone $stale)->orderBy('created_at')->orderBy('id')->limit($limit)->lock('FOR UPDATE SKIP LOCKED')->pluck('id');

                if ($staleIds->isNotEmpty()) {
                    $inboxCount += $stale->whereIn('id', $staleIds)->update(['status' => 'discarded', 'payload' => null, 'processed_at' => $now, 'failure_code' => 'retention_expired']);
                }

                $processedReceipts = SignalInbox::query()->forOwner()
                    ->where('tracked_property_id', $property->id)
                    ->whereIn('status', ['processed', 'discarded'])
                    ->where('processed_at', '<', $inboxProcessedCutoff);
                $processedReceiptIds = (clone $processedReceipts)->orderBy('processed_at')->orderBy('id')->limit($limit)->lock('FOR UPDATE SKIP LOCKED')->pluck('id');

                if ($processedReceiptIds->isNotEmpty()) {
                    $inboxCount += $processedReceipts->whereIn('id', $processedReceiptIds)->delete();
                }

                $quarantinedReceipts = SignalInbox::query()->forOwner()
                    ->where('tracked_property_id', $property->id)
                    ->where('status', 'quarantined')
                    ->where('processed_at', '<', $cutoff('events'));
                $quarantinedReceiptIds = (clone $quarantinedReceipts)->orderBy('processed_at')->orderBy('id')->limit($limit)->lock('FOR UPDATE SKIP LOCKED')->pluck('id');

                if ($quarantinedReceiptIds->isNotEmpty()) {
                    $inboxCount += $quarantinedReceipts->whereIn('id', $quarantinedReceiptIds)->delete();
                }

                $counts['inbox'] = $inboxCount;
            }

            if (isset($hasStage['identities'])) {
                $identities = SignalIdentity::query()->forOwner()->where('tracked_property_id', $property->id);
                $expiredIdentities = (clone $identities)->where('last_seen_at', '<', $cutoff('identities'))
                    ->whereDoesntHave('events')->whereDoesntHave('sessions');
                $identityIds = (clone $expiredIdentities)->orderBy('last_seen_at')->orderBy('id')->limit($limit)->lock('FOR UPDATE SKIP LOCKED')->pluck('id');
                $counts['identities'] = $identityIds->isNotEmpty() ? $expiredIdentities->whereIn('id', $identityIds)->delete() : 0;
            }

            $sessions = SignalSession::query()->forOwner()->where('tracked_property_id', $property->id);

            if (isset($hasStage['geo'])) {
                $geo = (clone $sessions)->whereNotNull('geolocation_captured_at')
                    ->where('geolocation_captured_at', '<', $cutoff('geo'));
                $sessionIds = (clone $geo)->orderBy('geolocation_captured_at')->orderBy('id')->limit($limit)->lock('FOR UPDATE SKIP LOCKED')->pluck('id');
                $counts['geo'] = $sessionIds->isNotEmpty() ? $geo->whereIn('id', $sessionIds)->update([
                    'latitude' => null, 'longitude' => null, 'accuracy_meters' => null,
                    'geolocation_source' => null, 'geolocation_captured_at' => null,
                    'resolved_country_code' => null, 'resolved_country_name' => null,
                    'resolved_state' => null, 'resolved_city' => null, 'resolved_postcode' => null,
                    'resolved_formatted_address' => null, 'reverse_geocode_provider' => null, 'reverse_geocoded_at' => null,
                ]) : 0;
            }

            if (isset($hasStage['ip']) && $ipDays !== null) {
                $ipQuery = (clone $sessions)->whereNotNull('ip_address')
                    ->where('started_at', '<', $now->subDays($ipDays));
                $ipSessionIds = (clone $ipQuery)->orderBy('started_at')->orderBy('id')->limit($limit)->lock('FOR UPDATE SKIP LOCKED')->pluck('id');
                $counts['ip'] = $ipSessionIds->isNotEmpty()
                    ? $ipQuery->whereIn('id', $ipSessionIds)->update(['ip_address' => null])
                    : 0;
            }

            if (isset($hasStage['consent_audit'])) {
                $consentAudit = SignalConsentEvent::query()->forOwner()
                    ->where('tracked_property_id', $property->id)
                    ->where('occurred_at', '<', $cutoff('consent_audit'));
                $auditIds = (clone $consentAudit)->orderBy('occurred_at')->orderBy('id')->limit($limit)->lock('FOR UPDATE SKIP LOCKED')->pluck('id');
                $counts['consent_audit'] = $auditIds->isNotEmpty()
                    ? SignalConsentEvent::query()->forOwner()->whereIn('id', $auditIds)->toBase()->delete()
                    : 0;
            }

            if (isset($hasStage['page_snapshots'])) {
                $counts['page_snapshots'] = $this->pageSnapshots->expireProperty($locked, $cutoff('page_snapshots'), $limit);
            }

            return $counts;
        });
    }

    private function anonymizeExpiredRaw(TrackedProperty $property, CarbonImmutable $cutoff, int $limit, bool $invalidateExports): int
    {
        $boundary = ProjectionWindow::affectedBefore($cutoff, $property->timezone);

        if ($this->hasPendingBefore($property->id, $boundary)) {
            return 0;
        }

        return $property->getConnection()->transaction(function () use ($property, $cutoff, $boundary, $limit, $invalidateExports): int {
            $locked = TrackedProperty::query()->forOwner()->whereKey($property->id)->sharedLock()->firstOrFail();

            if ($this->hasPendingBefore($locked->id, $boundary)) {
                return 0;
            }

            $count = 0;

            $sessionQuery = SignalSession::query()->forOwner()
                ->where('tracked_property_id', $locked->id)
                ->where('started_at', '<', $cutoff)
                ->where(fn ($query) => $query->whereNull('ended_at')->orWhere('ended_at', '<', $cutoff))
                ->where('consent_basis', '!=', ConsentBasis::Anonymized->value);
            $sessionIds = (clone $sessionQuery)->orderBy('started_at')->orderBy('id')->limit($limit)->lock('FOR UPDATE SKIP LOCKED')->pluck('id');

            if ($sessionIds->isNotEmpty()) {
                $count += SignalSession::query()->forOwner()
                    ->where('tracked_property_id', $locked->id)
                    ->whereIn('id', $sessionIds)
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
            }

            $eventQuery = SignalEvent::query()->forOwner()
                ->where('tracked_property_id', $locked->id)
                ->where('occurred_at', '<', $cutoff)
                ->where('consent_basis', '!=', ConsentBasis::Anonymized->value);
            $events = (clone $eventQuery)->orderBy('occurred_at')->orderBy('id')->limit($limit)->lock('FOR UPDATE SKIP LOCKED')->get(['id', 'event_name', 'properties', 'marketing_property_keys']);

            if ($events->isNotEmpty()) {
                /** @var list<string> $experienceIds */
                $experienceIds = [];
                /** @var list<array{id: string, properties: string|null, property_types: string|null}> $mutatedRows */
                $mutatedRows = [];
                /** @var list<string> $unchangedIds */
                $unchangedIds = [];

                foreach ($events as $event) {
                    if (in_array($event->event_name, SignalEvent::EXPERIENCE_RECORDING_EVENTS, true)) {
                        $experienceIds[] = $event->id;

                        continue;
                    }

                    if (! is_array($event->properties)) {
                        $unchangedIds[] = $event->id;

                        continue;
                    }

                    $recordedKeys = is_array($event->marketing_property_keys)
                        ? array_values(array_filter($event->marketing_property_keys, 'is_string'))
                        : [];
                    $cleaned = $this->prepare->withoutMarketingProperties($event->event_name, $event->properties, $recordedKeys);
                    $cleaned = $cleaned === [] ? null : $cleaned;

                    if ($cleaned === $event->properties) {
                        $unchangedIds[] = $event->id;

                        continue;
                    }

                    $types = $this->propertyTypeInferrer->infer($cleaned);
                    $mutatedRows[] = [
                        'id' => $event->id,
                        'properties' => $cleaned === null ? null : json_encode($cleaned, JSON_THROW_ON_ERROR),
                        'property_types' => $types === null ? null : json_encode($types, JSON_THROW_ON_ERROR),
                    ];
                }

                $commonEventUpdates = [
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
                ];

                if ($experienceIds !== []) {
                    $count += SignalEvent::query()->forOwner()
                        ->where('tracked_property_id', $locked->id)
                        ->whereIn('id', $experienceIds)
                        ->toBase()
                        ->update([
                            ...$commonEventUpdates,
                            'properties' => null,
                            'property_types' => null,
                        ]);
                }

                if ($mutatedRows !== []) {
                    $count += $this->updateMutatedEventProperties($locked, $mutatedRows);
                }

                if ($unchangedIds !== []) {
                    $count += SignalEvent::query()->forOwner()
                        ->where('tracked_property_id', $locked->id)
                        ->whereIn('id', $unchangedIds)
                        ->toBase()
                        ->update($commonEventUpdates);
                }
            }

            if ($invalidateExports && $count > 0) {
                $this->exports->invalidate($locked->id);
            }

            return $count;
        });
    }

    /**
     * @param  list<array{id: string, properties: string|null, property_types: string|null}>  $mutatedRows
     */
    private function updateMutatedEventProperties(TrackedProperty $locked, array $mutatedRows): int
    {
        $connection = $locked->getConnection();
        $grammar = $connection->getQueryGrammar();
        $tableName = (new SignalEvent)->getTable();
        $quotedTable = $grammar->wrapTable($tableName);

        $scopeQuery = SignalEvent::query()->forOwner()
            ->where('tracked_property_id', $locked->id)
            ->toBase();
        $scopeSql = preg_replace('/^where\s+/i', '', $grammar->compileWheres($scopeQuery)) ?? '';
        $scopeBindings = $scopeQuery->getBindings();

        $affected = 0;

        foreach (array_chunk($mutatedRows, self::ANONYMIZE_VALUES_CHUNK_SIZE) as $chunk) {
            $placeholders = [];
            /** @var list<mixed> $bindings */
            $bindings = [ConsentBasis::Anonymized->value];

            foreach ($chunk as $row) {
                $placeholders[] = '(?::uuid, ?::text, ?::text)';
                $bindings[] = $row['id'];
                $bindings[] = $row['properties'];
                $bindings[] = $row['property_types'];
            }

            foreach ($scopeBindings as $binding) {
                $bindings[] = $binding;
            }

            $whereClause = "{$quotedTable}.\"id\" = v.id";

            if ($scopeSql !== '') {
                $whereClause .= " AND ({$scopeSql})";
            }

            $sql = "UPDATE {$quotedTable} SET "
                . '"consent_id" = NULL, '
                . '"consent_basis" = ?, '
                . '"signal_identity_id" = NULL, '
                . '"referrer" = NULL, '
                . '"source" = NULL, '
                . '"medium" = NULL, '
                . '"campaign" = NULL, '
                . '"content" = NULL, '
                . '"term" = NULL, '
                . '"marketing_property_keys" = NULL, '
                . '"properties" = v.properties::jsonb, '
                . '"property_types" = v.property_types::jsonb '
                . 'FROM (VALUES ' . implode(', ', $placeholders) . ') AS v(id, properties, property_types) '
                . "WHERE {$whereClause}";

            $affected += $connection->affectingStatement($sql, $bindings);
        }

        return $affected;
    }

    /**
     * @param  Closure(string): CarbonImmutable  $cutoff
     * @param  list<string>  $kinds
     * @return array<string, CarbonImmutable>
     */
    private function advanceRawWatermark(TrackedProperty $property, Closure $cutoff, array $kinds): array
    {
        $events = SignalEvent::query()->forOwner()->where('tracked_property_id', $property->id)
            ->where('occurred_at', '<', $cutoff('events'));
        $sessions = SignalSession::query()->forOwner()->where('tracked_property_id', $property->id);
        $expiredSessions = (clone $sessions)->where('started_at', '<', $cutoff('sessions'))
            ->where(fn ($query) => $query->whereNull('ended_at')->orWhere('ended_at', '<', $cutoff('sessions')))
            ->whereDoesntHave('events');

        $queries = array_intersect_key(
            ['events' => $events, 'sessions' => $expiredSessions],
            array_flip($kinds),
        );

        $eligible = false;

        foreach ($queries as $kind => $query) {
            $boundary = ProjectionWindow::affectedBefore($cutoff($kind), $property->timezone);

            if ((clone $query)->exists() && ! $this->hasPendingBefore($property->id, $boundary)) {
                $eligible = true;

                break;
            }
        }

        if (! $eligible) {
            return [];
        }

        return $property->getConnection()->transaction(function () use ($property, $cutoff, $kinds): array {
            $locked = TrackedProperty::query()->forOwner()->whereKey($property->id)->lockForUpdate()->firstOrFail();
            $events = SignalEvent::query()->forOwner()->where('tracked_property_id', $locked->id)
                ->where('occurred_at', '<', $cutoff('events'));
            $sessions = SignalSession::query()->forOwner()->where('tracked_property_id', $locked->id);
            $expiredSessions = (clone $sessions)->where('started_at', '<', $cutoff('sessions'))
                ->where(fn ($query) => $query->whereNull('ended_at')->orWhere('ended_at', '<', $cutoff('sessions')))
                ->whereDoesntHave('events');

            $queries = array_intersect_key(
                ['events' => $events, 'sessions' => $expiredSessions],
                array_flip($kinds),
            );

            $eligibleCutoffs = [];
            $watermark = $locked->raw_pruned_before;

            foreach ($queries as $kind => $query) {
                $boundary = ProjectionWindow::affectedBefore($cutoff($kind), $locked->timezone);

                if (! $this->hasPendingBefore($locked->id, $boundary) && (clone $query)->exists()) {
                    $eligibleCutoffs[$kind] = $cutoff($kind);

                    if ($watermark === null || $cutoff($kind)->greaterThan($watermark)) {
                        $watermark = $cutoff($kind);
                    }
                }
            }

            if ($eligibleCutoffs === []) {
                return [];
            }

            if ($watermark !== null && ($locked->raw_pruned_before === null || $watermark->greaterThan($locked->raw_pruned_before))) {
                TrackedProperty::query()->forOwner()->whereKey($locked->id)->update(['raw_pruned_before' => $watermark->utc()]);
            }

            return $eligibleCutoffs;
        });
    }

    /**
     * @param  array<string, CarbonImmutable>  $eligibleCutoffs
     * @return array<string, int>
     */
    private function deleteExpiredRawBatch(TrackedProperty $property, array $eligibleCutoffs, int $limit): array
    {
        return $property->getConnection()->transaction(function () use ($property, $eligibleCutoffs, $limit): array {
            $locked = TrackedProperty::query()->forOwner()->whereKey($property->id)->sharedLock()->firstOrFail();
            $counts = [];

            foreach ($eligibleCutoffs as $kind => $kindCutoff) {
                if ($kind === 'events') {
                    $query = SignalEvent::query()->forOwner()->where('tracked_property_id', $locked->id)
                        ->where('occurred_at', '<', $kindCutoff);
                    $order = 'occurred_at';
                } else {
                    $query = SignalSession::query()->forOwner()->where('tracked_property_id', $locked->id)
                        ->where('started_at', '<', $kindCutoff)
                        ->where(fn ($query) => $query->whereNull('ended_at')->orWhere('ended_at', '<', $kindCutoff))
                        ->whereDoesntHave('events');
                    $order = 'started_at';
                }

                $ids = (clone $query)->orderBy($order)->orderBy('id')->limit($limit)->lock('FOR UPDATE SKIP LOCKED')->pluck('id');
                $counts[$kind] = $ids->isNotEmpty() ? $query->whereIn('id', $ids)->delete() : 0;
            }

            return $counts;
        });
    }

    private function hasPendingBefore(string $propertyId, CarbonImmutable $boundary): bool
    {
        $pendingInbox = SignalInbox::query()->forOwner()->where('tracked_property_id', $propertyId)
            ->where('status', 'pending')
            ->where('occurred_at', '<', $boundary)
            ->exists();

        return $pendingInbox || $this->rollups->hasPendingBefore($propertyId, $boundary);
    }
}
