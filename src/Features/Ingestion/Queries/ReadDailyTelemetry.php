<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Queries;

use AIArmada\CommerceSupport\Support\OwnerBatchRunner;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Exceptions\SignalRetentionExpired;
use AIArmada\Signals\Features\Ingestion\Api\DailyTelemetry;
use AIArmada\Signals\Features\Ingestion\Api\DailyTelemetryRead;
use AIArmada\Signals\Features\Ingestion\Api\ProjectionEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Support\ProjectionWindow;
use AIArmada\Signals\Support\RetentionPolicy;
use AIArmada\Signals\Support\SignalCurrency;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use stdClass;

final readonly class ReadDailyTelemetry implements DailyTelemetryRead
{
    private const string BUCKET_KEY = "CASE WHEN GROUPING(local_day) = 0 THEN 'day:' || to_char(local_day, 'YYYY-MM-DD') ELSE 'hour:' || to_char(utc_hour, 'YYYY-MM-DD\"T\"HH24:MI:SS\"+00:00\"') END";

    private const string BUCKET_GROUPS = 'GROUPING SETS ((local_day), (utc_hour))';

    private const string NON_HEATMAP_FILTER = "event_name NOT IN ('custom.engagement.heatmap_click', 'custom.engagement.heatmap_scroll')";

    public function forProperty(CarbonImmutable $date, string $propertyId): DailyTelemetry
    {
        $property = TrackedProperty::query()->forOwner()->whereKey($propertyId)->sharedLock()->firstOrFail();

        if (! ProjectionWindow::isOpen(CarbonImmutable::parse($date->toDateString(), $property->timezone)->startOfDay(), $property->raw_pruned_before)) {
            throw new SignalRetentionExpired;
        }

        return $this->readChunk($date, collect([$property]))[0];
    }

    public function forHour(CarbonImmutable $hour, string $propertyId): DailyTelemetry
    {
        $property = TrackedProperty::query()->forOwner()->whereKey($propertyId)->sharedLock()->firstOrFail();

        if (! ProjectionWindow::isOpen($hour->utc()->startOfHour(), $property->raw_pruned_before)) {
            throw new SignalRetentionExpired;
        }

        return $this->readChunk($hour->utc()->startOfHour(), collect([$property]), hourly: true)[0];
    }

    public function forWindows(string $propertyId, array $days, array $hours, bool $propertyAlreadyLocked = false): array
    {
        $property = TrackedProperty::query()->forOwner()->whereKey($propertyId)->sharedLock()->firstOrFail();
        $properties = collect([$property]);

        if (! $propertyAlreadyLocked) {
            $this->lockProperties($properties);
        }
        $windows = [];
        $result = ['days' => [], 'hours' => []];

        foreach ($days as $date) {
            $day = CarbonImmutable::parse($date->toDateString(), $property->timezone)->startOfDay();
            $windows['day:' . $day->toDateString()] = $day;
        }

        foreach ($hours as $date) {
            $hour = $date->utc()->startOfHour();
            $windows['hour:' . $hour->toIso8601String()] = $hour;
        }

        foreach (array_chunk($windows, 64, true) as $chunk) {
            foreach ($chunk as $date) {
                if (! ProjectionWindow::isOpen($date, $property->raw_pruned_before)) {
                    throw new SignalRetentionExpired;
                }
            }

            $events = SignalEvent::query()->forOwner()->where('tracked_property_id', $propertyId)
                ->where('owner_type', $property->owner_type)->where('owner_id', $property->owner_id)
                ->whereRaw(self::NON_HEATMAP_FILTER)
                ->select(['tracked_property_id', 'signal_identity_id', 'signal_session_id', 'event_category', 'active_duration_milliseconds', 'revenue_minor', 'refunded_minor', 'currency']);
            $sessions = SignalSession::query()->forOwner()->where('tracked_property_id', $propertyId)
                ->where('owner_type', $property->owner_type)->where('owner_id', $property->owner_id)
                ->select(['tracked_property_id', 'bounced_at']);

            $counts = $this->eventCounts($this->windowQuery(clone $events, 'occurred_at', $property, $chunk), $properties, true);
            $sessionCounts = $this->sessionCounts($this->windowQuery($sessions, 'started_at', $property, $chunk), true);

            foreach ($chunk as $key => $date) {
                $row = $this->telemetry($property, $date, $counts->get($key), $sessionCounts->get($key));

                if (str_starts_with($key, 'day:')) {
                    $result['days'][$date->toDateString()] = $row;
                } else {
                    $result['hours'][$date->toIso8601String()] = $row;
                }
            }
        }

        return $result;
    }

    public function lockProjectionProperty(string $propertyId, bool $exclusive = false): array
    {
        $query = TrackedProperty::query()->forOwner()->whereKey($propertyId);
        $property = $exclusive ? $query->lockForUpdate()->firstOrFail() : $query->sharedLock()->firstOrFail();
        $this->lockPropertyId($property->id);

        return $this->projectionLockContext($property);
    }

    public function tryLockProjectionShard(string $propertyId, int $shardId): ?array
    {
        $property = TrackedProperty::query()->forOwner()->whereKey($propertyId)->sharedLock()->first();

        if ($property === null) {
            return null;
        }

        $connection = $property->getConnection();

        if ($connection->transactionLevel() === 0) {
            return $this->projectionLockContext($property);
        }

        $locked = (bool) $connection->scalar(
            "SELECT pg_try_advisory_xact_lock(hashtextextended('signals:projection:' || CAST(? AS text) || ':shard:' || CAST(? AS text), 0))",
            [$property->id, $shardId],
        );

        return $locked ? $this->projectionLockContext($property) : null;
    }

    /**
     * @return array{timezone: string, currency: string, ownerType: string|null, ownerId: string|null, cutoff: CarbonImmutable, prunedBefore: CarbonImmutable|null}
     */
    private function projectionLockContext(TrackedProperty $property): array
    {
        return [
            'timezone' => $property->timezone,
            'currency' => SignalCurrency::code($property->currency),
            'ownerType' => $property->owner_type,
            'ownerId' => $property->owner_id === null ? null : (string) $property->owner_id,
            'cutoff' => CarbonImmutable::now()->subDays(RetentionPolicy::days('rollups', $property->owner_type, $property->owner_id, $property->settings)),
            'prunedBefore' => $property->raw_pruned_before,
        ];
    }

    public function eventsForProjection(string $propertyId, array $eventIds): array
    {
        if ($eventIds === []) {
            return [];
        }

        $rows = SignalEvent::query()->forOwner()
            ->where('tracked_property_id', $propertyId)
            ->whereIn('id', $eventIds)
            ->whereRaw(self::NON_HEATMAP_FILTER)
            ->toBase()
            ->get([
                'id',
                'occurred_at',
                'event_category',
                'signal_identity_id',
                'signal_session_id',
                'active_duration_milliseconds',
                'revenue_minor',
                'refunded_minor',
                'currency',
            ]);

        $events = [];

        foreach ($rows as $row) {
            $id = (string) $row->id;
            $events[$id] = new ProjectionEvent(
                id: $id,
                occurredAt: CarbonImmutable::parse((string) $row->occurred_at)->utc(),
                eventCategory: (string) $row->event_category,
                signalIdentityId: $row->signal_identity_id === null ? null : (string) $row->signal_identity_id,
                signalSessionId: $row->signal_session_id === null ? null : (string) $row->signal_session_id,
                activeDurationMilliseconds: (int) ($row->active_duration_milliseconds ?? 0),
                revenueMinor: (int) ($row->revenue_minor ?? 0),
                refundedMinor: (int) ($row->refunded_minor ?? 0),
                currency: SignalCurrency::code((string) ($row->currency ?? '')),
            );
        }

        return $events;
    }

    public function forRange(CarbonImmutable $from, CarbonImmutable $to, bool $exclusive = false): iterable
    {
        $from = $from->startOfDay();
        $to = $to->startOfDay();

        $query = TrackedProperty::query()->forOwner();
        $query = $exclusive ? $query->lockForUpdate() : $query->sharedLock();

        foreach ($query->lazyById(100)->chunk(100) as $properties) {
            for ($date = $from; $date->lte($to); $date = $date->addDay()) {
                $open = $properties->collect()->filter(static fn (TrackedProperty $property): bool => ProjectionWindow::isOpen(CarbonImmutable::parse($date->toDateString(), $property->timezone)->startOfDay(), $property->raw_pruned_before))->values();

                if ($open->isNotEmpty()) {
                    yield from $this->readChunk($date, $open);
                }
            }
        }
    }

    public function forOwners(Closure $callback): int
    {
        if (OwnerContext::isExplicitGlobal()) {
            return $callback();
        }

        return (int) (new OwnerBatchRunner(TrackedProperty::class, 'signals.owner'))->run($callback);
    }

    /**
     * @param  Builder<SignalEvent>|Builder<SignalSession>  $query
     * @param  'occurred_at'|'started_at'  $timestamp
     * @param  array<string, CarbonImmutable>  $windows
     */
    private function windowQuery(Builder $query, string $timestamp, TrackedProperty $property, array $windows): QueryBuilder
    {
        $query->where(function (Builder $ranges) use ($timestamp, $property, $windows): void {
            foreach ($windows as $key => $date) {
                $ranges->orWhere(function (Builder $range) use ($key, $date, $timestamp, $property): void {
                    if (str_starts_with($key, 'day:')) {
                        $range->whereRaw($timestamp . ' >= timezone(?, ?::date::timestamp)', [$property->timezone, $date->toDateString()])
                            ->whereRaw($timestamp . ' < timezone(?, (?::date + 1)::timestamp)', [$property->timezone, $date->toDateString()]);

                        return;
                    }

                    $range->where($timestamp, '>=', $date)->where($timestamp, '<', $date->addHour());
                });
            }
        });

        $base = $query->selectRaw('timezone(?, ' . $timestamp . ')::date AS local_day', [$property->timezone])
            ->selectRaw("date_trunc('hour', timezone('UTC', " . $timestamp . ')) AS utc_hour')->toBase();

        return $base->newQuery()->fromSub($base, 'window_rows');
    }

    /**
     * @param  Collection<int, TrackedProperty>  $properties
     * @return list<DailyTelemetry>
     */
    private function readChunk(CarbonImmutable $date, Collection $properties, bool $hourly = false): array
    {
        $this->lockProperties($properties);
        $ids = $properties->pluck('id')->all();
        $day = $date->toDateString();

        $events = SignalEvent::query()->forOwner()->whereIn('tracked_property_id', $ids)
            ->whereRaw(self::NON_HEATMAP_FILTER);
        $property = $properties->count() === 1 ? $properties->first() : null;
        $events = $hourly
            ? $events->where('occurred_at', '>=', $date)->where('occurred_at', '<', $date->addHour())
            : ($property === null ? ReportDateRange::apply($events, 'occurred_at', $day, $day) : ReportDateRange::forProperty($events, 'occurred_at', $day, $day, $property));

        $counts = $this->eventCounts((clone $events)->toBase(), $properties);

        $sessionQuery = SignalSession::query()->forOwner()->whereIn('tracked_property_id', $ids);
        $sessionQuery = $hourly
            ? $sessionQuery->where('started_at', '>=', $date)->where('started_at', '<', $date->addHour())
            : ($property === null ? ReportDateRange::apply($sessionQuery, 'started_at', $day, $day) : ReportDateRange::forProperty($sessionQuery, 'started_at', $day, $day, $property));
        $sessions = $this->sessionCounts($sessionQuery->toBase());
        $rows = [];

        foreach ($properties as $property) {
            $rows[] = $this->telemetry($property, $date, $counts->get($property->id), $sessions->get($property->id));
        }

        return $rows;
    }

    /**
     * @param  Collection<int, TrackedProperty>  $properties
     * @return Collection<array-key, stdClass>
     */
    private function eventCounts(QueryBuilder $events, Collection $properties, bool $buckets = false): Collection
    {
        $currencyBindings = [];
        $currencyCases = [];

        foreach ($properties as $trackedProperty) {
            $currencyCases[] = 'WHEN CAST(? AS uuid) THEN CAST(? AS text)';
            $currencyBindings[] = $trackedProperty->id;
            $currencyBindings[] = SignalCurrency::code($trackedProperty->currency);
        }

        $currencyMatch = 'UPPER(BTRIM(currency)) = CASE tracked_property_id ' . implode(' ', $currencyCases) . ' END';

        $actors = ReportActor::groupedEvents($events)
            ->selectRaw('COUNT(*) as events')
            ->selectRaw("COUNT(*) FILTER (WHERE event_category = 'page_view') as page_views")
            ->selectRaw("COUNT(*) FILTER (WHERE event_category = 'screen_view') as screen_views")
            ->selectRaw("SUM(CASE WHEN event_category = 'conversion' THEN 1 ELSE 0 END) as conversions")
            ->selectRaw('COALESCE(SUM(active_duration_milliseconds), 0) as active_duration_milliseconds')
            ->selectRaw("COALESCE(SUM(revenue_minor) FILTER (WHERE {$currencyMatch}), 0) as revenue_minor", $currencyBindings)
            ->selectRaw("COALESCE(SUM(refunded_minor) FILTER (WHERE {$currencyMatch}), 0) as refunded_minor", $currencyBindings);

        if ($buckets) {
            $actors->selectRaw(self::BUCKET_KEY . ' AS bucket_key')->groupByRaw(self::BUCKET_GROUPS);
        }

        $counts = ReportActor::countGroupedActors($actors)
            ->addSelect('tracked_property_id')
            ->selectRaw('SUM(events) AS events')
            ->selectRaw('SUM(page_views) AS page_views')
            ->selectRaw('SUM(screen_views) AS screen_views')
            ->selectRaw('SUM(conversions) AS conversions')
            ->selectRaw('SUM(active_duration_milliseconds) AS active_duration_milliseconds')
            ->selectRaw('SUM(revenue_minor) AS revenue_minor')
            ->selectRaw('SUM(refunded_minor) AS refunded_minor')
            ->groupBy('tracked_property_id');

        if ($buckets) {
            $counts->addSelect('bucket_key')->groupBy('bucket_key');
        }

        return $counts->get()->keyBy($buckets ? 'bucket_key' : 'tracked_property_id');
    }

    /** @return Collection<array-key, stdClass> */
    private function sessionCounts(QueryBuilder $sessions, bool $buckets = false): Collection
    {
        $sessions->select('tracked_property_id')
            ->selectRaw('COUNT(*) as sessions')
            ->selectRaw('SUM(CASE WHEN bounced_at IS NOT NULL THEN 1 ELSE 0 END) as bounced_sessions')
            ->groupBy('tracked_property_id');

        if ($buckets) {
            $sessions->selectRaw(self::BUCKET_KEY . ' AS bucket_key')->groupByRaw(self::BUCKET_GROUPS);
        }

        return $sessions->get()->keyBy($buckets ? 'bucket_key' : 'tracked_property_id');
    }

    private function telemetry(TrackedProperty $property, CarbonImmutable $date, ?stdClass $count, ?stdClass $session): DailyTelemetry
    {
        return new DailyTelemetry(
            propertyId: $property->id,
            date: $date->toDateString(),
            ownerType: $property->owner_type,
            ownerId: $property->owner_id === null ? null : (string) $property->owner_id,
            currency: SignalCurrency::code($property->currency),
            identities: (int) ($count->identities ?? 0),
            visitors: (int) ($count->visitors ?? 0),
            sessions: (int) ($session->sessions ?? 0),
            bouncedSessions: (int) ($session->bounced_sessions ?? 0),
            pageViews: (int) ($count->page_views ?? 0),
            screenViews: (int) ($count->screen_views ?? 0),
            events: (int) ($count->events ?? 0),
            conversions: (int) ($count->conversions ?? 0),
            convertedVisitors: (int) ($count->converted_visitors ?? 0),
            activeDurationMilliseconds: (int) ($count->active_duration_milliseconds ?? 0),
            revenueMinor: (int) ($count->revenue_minor ?? 0),
            refundedMinor: (int) ($count->refunded_minor ?? 0),
            unlinkedVisitors: (int) ($count->unlinked_visitors ?? 0),
            unlinkedConvertedVisitors: (int) ($count->unlinked_converted_visitors ?? 0),
            timezone: $property->timezone,
        );
    }

    private function lockPropertyId(string $propertyId): void
    {
        $connection = (new TrackedProperty)->getConnection();

        if ($connection->transactionLevel() === 0) {
            return;
        }

        $connection->selectOne("SELECT pg_advisory_xact_lock(hashtextextended('signals:projection:' || CAST(? AS text), 0))", [$propertyId]);
    }

    /** @param Collection<int, TrackedProperty> $properties */
    private function lockProperties(Collection $properties): void
    {
        $connection = (new TrackedProperty)->getConnection();

        if ($connection->transactionLevel() === 0 || $properties->isEmpty()) {
            return;
        }

        $ids = $properties->pluck('id')->sort()->values()->all();

        if (count($ids) === 1) {
            $this->lockPropertyId((string) $ids[0]);

            return;
        }

        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $connection->select("SELECT pg_advisory_xact_lock(hashtextextended('signals:projection:' || property_id, 0)) FROM unnest(ARRAY[{$placeholders}]::text[]) AS property_id ORDER BY property_id", $ids);
    }
}
