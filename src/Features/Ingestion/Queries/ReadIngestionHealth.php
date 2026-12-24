<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Queries;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Signals\Features\Ingestion\Api\IngestionHealthRead;
use AIArmada\Signals\Features\Ingestion\Api\PrivacyPostureRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Api\ProjectionHealth;
use AIArmada\Signals\Support\RetentionPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class ReadIngestionHealth implements IngestionHealthRead
{
    private const int RETAINED_COUNT_THRESHOLD = 500_000;

    private const int WINDOW_HOURS = 24;

    /**
     * Cap work on the prune-backlog count with a LIMIT subquery so health checks
     * never stall on millions of unpruned events. Counts above the cap are
     * reported as the cap with expired_events_is_capped = true.
     */
    private const int EXPIRED_EVENTS_COUNT_CAP = 100_000;

    public function __construct(
        private ProjectionHealth $projections,
        private PrivacyPostureRead $privacyPosture,
    ) {}

    /** @return array<string, mixed> */
    public function snapshot(?string $propertyId = null): array
    {
        if (OwnerScopeConfigFactory::forModelClass(SignalInbox::class)->enabled) {
            OwnerContext::assertResolvedOrExplicitGlobal(OwnerContext::resolve(), 'Signals health requires an owner context.');
        }

        if ($propertyId !== null && ! Str::isUuid($propertyId)) {
            throw new InvalidArgumentException('Invalid tracked property identifier.');
        }

        $now = CarbonImmutable::now();
        $receipts = SignalInbox::query()->forOwner();
        $events = SignalEvent::query()->forOwner();

        if ($propertyId !== null) {
            $receipts->where('tracked_property_id', $propertyId);
            $events->where('tracked_property_id', $propertyId);
        }

        $pendingRow = (clone $receipts)->where('status', 'pending')->toBase()->selectRaw(
            'COUNT(*) AS pending, '
            . 'COUNT(*) FILTER (WHERE available_at <= ?) AS ready_count, '
            . 'COUNT(*) FILTER (WHERE available_at > ?) AS backoff_count, '
            . 'MIN(created_at) AS oldest_pending_at, '
            . 'MIN(created_at) FILTER (WHERE available_at <= ?) AS oldest_ready_at, '
            . 'COALESCE(SUM(attempts), 0) AS pending_attempts',
            [$now, $now, $now],
        )->first();

        $windowStart = $now->subHours(self::WINDOW_HOURS);
        $statsRow = (clone $receipts)
            ->whereIn('status', ['processed', 'discarded'])
            ->where('processed_at', '>=', $windowStart)
            ->toBase()
            ->selectRaw(
                "COUNT(*) FILTER (WHERE status = 'processed') AS processed_24h, "
                . "COUNT(*) FILTER (WHERE status = 'discarded') AS discarded_24h, "
                . 'COALESCE(SUM(attempts), 0) AS attempts_24h, '
                . "MAX(EXTRACT(EPOCH FROM (processed_at - created_at))) FILTER (WHERE status = 'processed') AS max_processing_seconds_24h, "
                . 'MAX(processed_at) AS last_processed_at',
            )
            ->first();

        $quarantinedCount = (clone $receipts)->where('status', 'quarantined')->count();

        $oldest = $pendingRow?->oldest_pending_at === null ? null : CarbonImmutable::parse((string) $pendingRow->oldest_pending_at);
        $oldestReady = $pendingRow?->oldest_ready_at === null ? null : CarbonImmutable::parse((string) $pendingRow->oldest_ready_at);
        $lastProcessedValue = $statsRow?->last_processed_at;

        if ($lastProcessedValue === null) {
            $candidates = [];

            $processedValue = (clone $receipts)
                ->whereIn('status', ['processed', 'discarded'])
                ->orderByDesc('processed_at')
                ->limit(1)
                ->value('processed_at');

            if ($processedValue !== null) {
                $candidates[] = (string) $processedValue;
            }

            if ($quarantinedCount > 0) {
                $quarantinedValue = (clone $receipts)
                    ->where('status', 'quarantined')
                    ->orderByDesc('processed_at')
                    ->limit(1)
                    ->value('processed_at');

                if ($quarantinedValue !== null) {
                    $candidates[] = (string) $quarantinedValue;
                }
            }

            $lastProcessedValue = $candidates === [] ? null : max($candidates);
        }

        $retained = $this->resolveRetainedEvents($events, $propertyId);
        $expired = $this->countExpiredEvents($events, $propertyId, $now);
        $projectionSnapshot = $this->projections->snapshot($propertyId);

        return [
            'pending' => (int) ($pendingRow->pending ?? 0),
            'processed_24h' => (int) ($statsRow->processed_24h ?? 0),
            'discarded_24h' => (int) ($statsRow->discarded_24h ?? 0),
            'quarantined' => $quarantinedCount,
            'pending_attempts' => (int) ($pendingRow->pending_attempts ?? 0),
            'attempts_24h' => (int) ($statsRow->attempts_24h ?? 0),
            'oldest_pending_at' => $oldest?->toIso8601String(),
            'oldest_pending_seconds' => $oldest === null ? null : max(0, (int) $oldest->diffInSeconds($now)),
            'last_processed_at' => $lastProcessedValue === null ? null : CarbonImmutable::parse((string) $lastProcessedValue)->toIso8601String(),
            'max_processing_seconds_24h' => $statsRow?->max_processing_seconds_24h === null ? null : (float) $statsRow->max_processing_seconds_24h,
            'retained_events_count' => $retained['count'],
            'retained_events_is_capped' => $retained['is_capped'],
            'retained_events_is_approximate' => $retained['is_approximate'],
            'expired_events_count' => $expired['count'],
            'expired_events_is_capped' => $expired['is_capped'],
            'stage_lag' => [
                'inbox_ready_count' => (int) ($pendingRow->ready_count ?? 0),
                'inbox_backoff_count' => (int) ($pendingRow->backoff_count ?? 0),
                'inbox_oldest_ready_seconds' => $oldestReady === null ? null : max(0, (int) $oldestReady->diffInSeconds($now)),
                'projection_event_pending' => $projectionSnapshot['event_pending'],
                'projection_rebuild_pending' => $projectionSnapshot['rebuild_pending'],
                'projection_oldest_pending_seconds' => $projectionSnapshot['oldest_pending_seconds'],
                'hourly_freshness_seconds' => $projectionSnapshot['hourly_freshness_seconds'],
                'daily_freshness_seconds' => $projectionSnapshot['daily_freshness_seconds'],
            ],
            'projections' => $projectionSnapshot,
            'privacy' => $this->privacyPosture->current($propertyId)->toArray(),
        ];
    }

    /**
     * Table-wide row estimates (pg_class.reltuples) are only ever returned to
     * callers whose scope already covers the whole table: owner scoping
     * disabled, or an explicit-global owner context with no property scope.
     * Owner-scoped callers always get a bounded count over their own rows.
     *
     * @param  Builder<SignalEvent>  $events
     * @return array{count: int, is_capped: bool, is_approximate: bool}
     */
    private function resolveRetainedEvents(Builder $events, ?string $propertyId): array
    {
        if ($propertyId === null && $this->canUseGlobalEstimate()) {
            $reltuples = $this->estimateEventTableRows($events);

            if ($reltuples >= self::RETAINED_COUNT_THRESHOLD) {
                return ['count' => $reltuples, 'is_capped' => false, 'is_approximate' => true];
            }
        }

        $boundedSubquery = (clone $events)
            ->selectRaw('1')
            ->limit(self::RETAINED_COUNT_THRESHOLD + 1);
        $boundedCount = (int) $events->toBase()->newQuery()
            ->fromSub($boundedSubquery->toBase(), 'bounded_events')
            ->count();

        if ($boundedCount > self::RETAINED_COUNT_THRESHOLD) {
            return ['count' => self::RETAINED_COUNT_THRESHOLD, 'is_capped' => true, 'is_approximate' => false];
        }

        return ['count' => $boundedCount, 'is_capped' => false, 'is_approximate' => false];
    }

    private function canUseGlobalEstimate(): bool
    {
        if (! OwnerScopeConfigFactory::forModelClass(SignalEvent::class)->enabled) {
            return true;
        }

        return OwnerContext::isExplicitGlobal();
    }

    /**
     * @param  Builder<SignalEvent>  $events
     */
    private function estimateEventTableRows(Builder $events): int
    {
        $tableName = (new SignalEvent)->getTable();
        $row = $events->getConnection()->selectOne(
            'SELECT GREATEST(COALESCE(reltuples, 0)::bigint, 0) AS estimate FROM pg_class WHERE oid = to_regclass(?)',
            [$tableName],
        );

        return (int) ($row->estimate ?? 0);
    }

    /**
     * @param  Builder<SignalEvent>  $events
     * @return array{count: int, is_capped: bool}
     */
    private function countExpiredEvents(Builder $events, ?string $propertyId, CarbonImmutable $now): array
    {
        $owner = OwnerContext::resolve();
        $ownerType = $owner?->getMorphClass();
        $ownerId = $owner === null ? null : (string) $owner->getKey();
        $settings = null;

        if ($propertyId !== null) {
            $property = TrackedProperty::query()->forOwner()->whereKey($propertyId)->first(['owner_type', 'owner_id', 'settings']);

            if ($property !== null) {
                $ownerType = $property->owner_type;
                $ownerId = $property->owner_id;
                $settings = $property->settings;
            }
        }

        $cutoff = $now->subDays(RetentionPolicy::days('events', $ownerType, $ownerId, $settings));
        $expiredSubquery = (clone $events)
            ->where('occurred_at', '<', $cutoff)
            ->selectRaw('1')
            ->limit(self::EXPIRED_EVENTS_COUNT_CAP + 1);

        $boundedCount = (int) $events->toBase()->newQuery()
            ->fromSub($expiredSubquery->toBase(), 'expired_events')
            ->count();

        if ($boundedCount > self::EXPIRED_EVENTS_COUNT_CAP) {
            return ['count' => self::EXPIRED_EVENTS_COUNT_CAP, 'is_capped' => true];
        }

        return ['count' => $boundedCount, 'is_capped' => false];
    }
}
