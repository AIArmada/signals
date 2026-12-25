<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Ingestion\Api\DailyTelemetry;
use AIArmada\Signals\Features\Ingestion\Api\DailyTelemetryRead;
use AIArmada\Signals\Features\Ingestion\Api\ProjectionEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyActor;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyMetric;
use AIArmada\Signals\Features\Reporting\Models\SignalHourlyActor;
use AIArmada\Signals\Features\Reporting\Models\SignalHourlyMetric;
use AIArmada\Signals\Features\Reporting\Models\SignalProjectionWork;
use AIArmada\Signals\Support\ProjectionWindow;
use AIArmada\Signals\Support\SignalCurrency;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class AggregateDailyMetrics
{
    private const int BATCH_SIZE = 100;

    private const array METRIC_COLUMNS = [
        'unique_identities',
        'unique_visitors',
        'unlinked_visitors',
        'sessions',
        'bounced_sessions',
        'page_views',
        'screen_views',
        'events',
        'conversions',
        'converted_visitors',
        'unlinked_converted_visitors',
        'active_duration_milliseconds',
        'revenue_minor',
        'refunded_minor',
        'currency',
        'updated_at',
    ];

    public function __construct(private DailyTelemetryRead $telemetry) {}

    public function aggregateForDate(CarbonImmutable $date, string $propertyId): SignalDailyMetric
    {
        return (new SignalDailyMetric)->getConnection()->transaction(function () use ($date, $propertyId): SignalDailyMetric {
            $this->telemetry->lockProjectionProperty($propertyId, exclusive: true);
            $row = $this->telemetry->forProperty($date, $propertyId);
            $this->persistBatch([$row]);

            return SignalDailyMetric::query()->forOwner()
                ->where('tracked_property_id', $propertyId)
                ->where('date', $date->toDateString())
                ->firstOrFail();
        });
    }

    public function aggregateForHour(CarbonImmutable $hour, string $propertyId): SignalHourlyMetric
    {
        $hour = $hour->utc()->startOfHour();

        return (new SignalHourlyMetric)->getConnection()->transaction(function () use ($hour, $propertyId): SignalHourlyMetric {
            $this->telemetry->lockProjectionProperty($propertyId, exclusive: true);
            $row = $this->telemetry->forHour($hour, $propertyId);
            $this->persistHours([$hour->toIso8601String() => $row]);

            return SignalHourlyMetric::query()->forOwner()->where('tracked_property_id', $propertyId)->where('hour_start', $hour)->firstOrFail();
        });
    }

    /**
     * @param  list<CarbonImmutable>  $days
     * @param  list<CarbonImmutable>  $hours
     * @param  list<string>  $skipWorkIds
     */
    public function aggregateWindows(string $propertyId, array $days, array $hours, array $skipWorkIds = [], bool $propertyAlreadyLocked = false): void
    {
        $run = function () use ($propertyId, $days, $hours, $skipWorkIds, $propertyAlreadyLocked): void {
            if (! $propertyAlreadyLocked) {
                $this->telemetry->lockProjectionProperty($propertyId, exclusive: true);
            }

            $rows = $this->telemetry->forWindows($propertyId, $days, $hours, $propertyAlreadyLocked);

            foreach (array_chunk(array_values($rows['days']), self::BATCH_SIZE) as $batch) {
                $this->persistBatch($batch, $skipWorkIds);
            }

            $this->persistHours($rows['hours'], $skipWorkIds);
        };

        if ($propertyAlreadyLocked) {
            $run();

            return;
        }

        (new SignalDailyMetric)->getConnection()->transaction($run);
    }

    /**
     * @param  array{timezone: string, currency: string, ownerType: string|null, ownerId: string|null, cutoff: CarbonImmutable, prunedBefore: CarbonImmutable|null}  $locked
     * @param  Collection<int, SignalProjectionWork>  $work
     * @param  array<string, ProjectionEvent>  $events
     * @return array{days: int, hours: int}
     */
    public function applyIncrementalBatch(string $propertyId, array $locked, Collection $work, array $events): array
    {
        $this->assertOwnerTuple($locked['ownerType'], $locked['ownerId']);

        $timezone = $locked['timezone'];
        $currency = SignalCurrency::code($locked['currency']);
        $ownerType = $locked['ownerType'];
        $ownerId = $locked['ownerId'];
        $cutoff = $locked['cutoff'];
        $prunedBefore = $locked['prunedBefore'];
        $cutoffDay = $cutoff->setTimezone($timezone)->toDateString();

        /** @var array<string, array{unique_identities: int, unique_visitors: int, unlinked_visitors: int, sessions: int, bounced_sessions: int, page_views: int, screen_views: int, events: int, conversions: int, converted_visitors: int, unlinked_converted_visitors: int, active_duration_milliseconds: int, revenue_minor: int, refunded_minor: int}> $dailyDeltas */
        $dailyDeltas = [];
        /** @var array<string, array{unique_identities: int, unique_visitors: int, unlinked_visitors: int, sessions: int, bounced_sessions: int, page_views: int, screen_views: int, events: int, conversions: int, converted_visitors: int, unlinked_converted_visitors: int, active_duration_milliseconds: int, revenue_minor: int, refunded_minor: int}> $hourlyDeltas */
        $hourlyDeltas = [];
        /** @var array<string, array{bucket: string, actor_kind: string, actor_id: string, converted: bool}> $dailyActors */
        $dailyActors = [];
        /** @var array<string, array{bucket: string, actor_kind: string, actor_id: string, converted: bool}> $hourlyActors */
        $hourlyActors = [];
        /** @var array<string, true> $touchedDays */
        $touchedDays = [];
        /** @var array<string, true> $touchedHours */
        $touchedHours = [];

        $emptyDelta = static fn (): array => [
            'unique_identities' => 0,
            'unique_visitors' => 0,
            'unlinked_visitors' => 0,
            'sessions' => 0,
            'bounced_sessions' => 0,
            'page_views' => 0,
            'screen_views' => 0,
            'events' => 0,
            'conversions' => 0,
            'converted_visitors' => 0,
            'unlinked_converted_visitors' => 0,
            'active_duration_milliseconds' => 0,
            'revenue_minor' => 0,
            'refunded_minor' => 0,
        ];

        foreach ($work as $task) {
            $eventDay = ProjectionWindow::day($task->occurred_at, $timezone);
            $eventDayKey = $eventDay->toDateString();
            $eventHour = $task->occurred_at->utc()->startOfHour();
            $eventHourKey = $eventHour->toIso8601String();
            $eventDayOpen = $eventDayKey >= $cutoffDay && ProjectionWindow::isOpen($eventDay, $prunedBefore);
            $eventHourOpen = $eventHour->greaterThanOrEqualTo($cutoff) && ProjectionWindow::isOpen($eventHour, $prunedBefore);

            if ($eventDayOpen && $task->daily_pending) {
                $touchedDays[$eventDayKey] = true;
            }

            if ($eventHourOpen && $task->hourly_pending) {
                $touchedHours[$eventHourKey] = true;
            }

            $event = $events[$task->id] ?? null;

            if ($event !== null) {
                $isConversion = $event->eventCategory === 'conversion';
                $isPageView = $event->eventCategory === 'page_view';
                $isScreenView = $event->eventCategory === 'screen_view';
                $currencyMatches = $event->currency === $currency;
                $revenue = $currencyMatches ? $event->revenueMinor : 0;
                $refunded = $currencyMatches ? $event->refundedMinor : 0;
                $actorKind = $event->signalIdentityId !== null ? 'identity' : ($event->signalSessionId !== null ? 'session' : 'event');
                $actorId = $event->signalIdentityId ?? $event->signalSessionId;

                if ($eventDayOpen && $task->daily_pending) {
                    $dailyDeltas[$eventDayKey] ??= $emptyDelta();
                    $dailyDeltas[$eventDayKey]['events']++;
                    $dailyDeltas[$eventDayKey]['page_views'] += $isPageView ? 1 : 0;
                    $dailyDeltas[$eventDayKey]['screen_views'] += $isScreenView ? 1 : 0;
                    $dailyDeltas[$eventDayKey]['conversions'] += $isConversion ? 1 : 0;
                    $dailyDeltas[$eventDayKey]['active_duration_milliseconds'] += $event->activeDurationMilliseconds;
                    $dailyDeltas[$eventDayKey]['revenue_minor'] += $revenue;
                    $dailyDeltas[$eventDayKey]['refunded_minor'] += $refunded;

                    if ($actorKind === 'event') {
                        $dailyDeltas[$eventDayKey]['unlinked_visitors']++;
                        $dailyDeltas[$eventDayKey]['unique_visitors']++;

                        if ($isConversion) {
                            $dailyDeltas[$eventDayKey]['unlinked_converted_visitors']++;
                            $dailyDeltas[$eventDayKey]['converted_visitors']++;
                        }
                    } elseif ($actorId !== null) {
                        $actorKey = $eventDayKey . '|' . $actorKind . '|' . $actorId;

                        if (isset($dailyActors[$actorKey])) {
                            $dailyActors[$actorKey]['converted'] = $dailyActors[$actorKey]['converted'] || $isConversion;
                        } else {
                            $dailyActors[$actorKey] = [
                                'bucket' => $eventDayKey,
                                'actor_kind' => $actorKind,
                                'actor_id' => $actorId,
                                'converted' => $isConversion,
                            ];
                        }
                    }
                }

                if ($eventHourOpen && $task->hourly_pending) {
                    $hourlyDeltas[$eventHourKey] ??= $emptyDelta();
                    $hourlyDeltas[$eventHourKey]['events']++;
                    $hourlyDeltas[$eventHourKey]['page_views'] += $isPageView ? 1 : 0;
                    $hourlyDeltas[$eventHourKey]['screen_views'] += $isScreenView ? 1 : 0;
                    $hourlyDeltas[$eventHourKey]['conversions'] += $isConversion ? 1 : 0;
                    $hourlyDeltas[$eventHourKey]['active_duration_milliseconds'] += $event->activeDurationMilliseconds;
                    $hourlyDeltas[$eventHourKey]['revenue_minor'] += $revenue;
                    $hourlyDeltas[$eventHourKey]['refunded_minor'] += $refunded;

                    if ($actorKind === 'event') {
                        $hourlyDeltas[$eventHourKey]['unlinked_visitors']++;
                        $hourlyDeltas[$eventHourKey]['unique_visitors']++;

                        if ($isConversion) {
                            $hourlyDeltas[$eventHourKey]['unlinked_converted_visitors']++;
                            $hourlyDeltas[$eventHourKey]['converted_visitors']++;
                        }
                    } elseif ($actorId !== null) {
                        $actorKey = $eventHourKey . '|' . $actorKind . '|' . $actorId;

                        if (isset($hourlyActors[$actorKey])) {
                            $hourlyActors[$actorKey]['converted'] = $hourlyActors[$actorKey]['converted'] || $isConversion;
                        } else {
                            $hourlyActors[$actorKey] = [
                                'bucket' => $eventHourKey,
                                'actor_kind' => $actorKind,
                                'actor_id' => $actorId,
                                'converted' => $isConversion,
                            ];
                        }
                    }
                }
            }

            if ($task->session_started_at !== null) {
                $sessionDay = ProjectionWindow::day($task->session_started_at, $timezone);
                $sessionDayKey = $sessionDay->toDateString();
                $sessionHour = $task->session_started_at->utc()->startOfHour();
                $sessionHourKey = $sessionHour->toIso8601String();
                $sessionDayOpen = $sessionDayKey >= $cutoffDay && ProjectionWindow::isOpen($sessionDay, $prunedBefore);
                $sessionHourOpen = $sessionHour->greaterThanOrEqualTo($cutoff) && ProjectionWindow::isOpen($sessionHour, $prunedBefore);

                if ($sessionDayOpen) {
                    $touchedDays[$sessionDayKey] = true;

                    if ($task->session_daily_pending && ($task->session_delta !== 0 || $task->bounced_delta !== 0)) {
                        $dailyDeltas[$sessionDayKey] ??= $emptyDelta();
                        $dailyDeltas[$sessionDayKey]['sessions'] += $task->session_delta;
                        $dailyDeltas[$sessionDayKey]['bounced_sessions'] += $task->bounced_delta;
                    }
                }

                if ($sessionHourOpen) {
                    $touchedHours[$sessionHourKey] = true;

                    if ($task->session_hourly_pending && ($task->session_delta !== 0 || $task->bounced_delta !== 0)) {
                        $hourlyDeltas[$sessionHourKey] ??= $emptyDelta();
                        $hourlyDeltas[$sessionHourKey]['sessions'] += $task->session_delta;
                        $hourlyDeltas[$sessionHourKey]['bounced_sessions'] += $task->bounced_delta;
                    }
                }
            }
        }

        if ($dailyActors !== []) {
            foreach ($this->mergeDailyActors($propertyId, $ownerType, $ownerId, array_values($dailyActors)) as $bucket => $actorDelta) {
                $dailyDeltas[$bucket] ??= $emptyDelta();
                $dailyDeltas[$bucket]['unique_identities'] += $actorDelta['identities'];
                $dailyDeltas[$bucket]['unique_visitors'] += $actorDelta['visitors'];
                $dailyDeltas[$bucket]['converted_visitors'] += $actorDelta['converted_visitors'];
            }
        }

        if ($hourlyActors !== []) {
            foreach ($this->mergeHourlyActors($propertyId, $ownerType, $ownerId, array_values($hourlyActors)) as $bucket => $actorDelta) {
                $hourlyDeltas[$bucket] ??= $emptyDelta();
                $hourlyDeltas[$bucket]['unique_identities'] += $actorDelta['identities'];
                $hourlyDeltas[$bucket]['unique_visitors'] += $actorDelta['visitors'];
                $hourlyDeltas[$bucket]['converted_visitors'] += $actorDelta['converted_visitors'];
            }
        }

        $this->applyDailyMetricDeltas($propertyId, $ownerType, $ownerId, $currency, $dailyDeltas);
        $this->applyHourlyMetricDeltas($propertyId, $ownerType, $ownerId, $currency, $hourlyDeltas);

        return ['days' => count($touchedDays), 'hours' => count($touchedHours)];
    }

    public function aggregateRange(CarbonImmutable $from, CarbonImmutable $to): int
    {
        $count = 0;

        for ($day = $from->startOfDay(); $day->lte($to->startOfDay()); $day = $day->addDay()) {
            $count += (new SignalDailyMetric)->getConnection()->transaction(function () use ($day): int {
                $count = 0;
                $batch = [];

                foreach ($this->telemetry->forRange($day, $day, exclusive: true) as $row) {
                    $batch[] = $row;
                    $count++;

                    if (count($batch) >= self::BATCH_SIZE) {
                        $this->persistBatch($batch);
                        $batch = [];
                    }
                }

                if ($batch !== []) {
                    $this->persistBatch($batch);
                }

                return $count;
            });
        }

        return $count;
    }

    public function aggregateForOwners(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return $this->telemetry->forOwners(fn (): int => $this->aggregateRange($from, $to));
    }

    /**
     * @param  list<array{bucket: string, actor_kind: string, actor_id: string, converted: bool}>  $actors
     * @return array<string, array{identities: int, visitors: int, converted_visitors: int}>
     */
    private function mergeDailyActors(string $propertyId, ?string $ownerType, ?string $ownerId, array $actors): array
    {
        $model = new SignalDailyActor;
        $connection = $model->getConnection();
        $table = $connection->getQueryGrammar()->wrapTable($model->getTable());
        $now = CarbonImmutable::now()->toIso8601String();
        $deltas = [];
        $actors = $this->sortActors($actors);

        foreach (array_chunk($actors, $this->actorBatchSize()) as $chunk) {
            $placeholders = [];
            $bindings = [];

            foreach ($chunk as $actor) {
                $placeholders[] = '(?, ?, ?, ?, CAST(? AS date), ?, ?, CAST(? AS boolean), CAST(? AS timestamptz), CAST(? AS timestamptz))';
                $bindings[] = (string) Str::uuid7();
                $bindings[] = $propertyId;
                $bindings[] = $ownerType;
                $bindings[] = $ownerId;
                $bindings[] = $actor['bucket'];
                $bindings[] = $actor['actor_kind'];
                $bindings[] = $actor['actor_id'];
                $bindings[] = $actor['converted'] ? 'true' : 'false';
                $bindings[] = $now;
                $bindings[] = $now;
            }

            $rows = $connection->select(
                "INSERT INTO {$table} (id, tracked_property_id, owner_type, owner_id, date, actor_kind, actor_id, converted, created_at, updated_at) "
                . 'VALUES ' . implode(', ', $placeholders) . ' '
                . 'ON CONFLICT (tracked_property_id, date, actor_kind, actor_id) '
                . "DO UPDATE SET converted = true, updated_at = EXCLUDED.updated_at WHERE NOT {$table}.converted AND EXCLUDED.converted "
                . 'RETURNING to_char(date, \'YYYY-MM-DD\') AS bucket, actor_kind, (OLD.id IS NULL) AS is_new, (OLD.converted IS NOT TRUE AND NEW.converted) AS newly_converted',
                $bindings,
            );

            foreach ($rows as $row) {
                $bucket = (string) $row->bucket;
                $deltas[$bucket] ??= ['identities' => 0, 'visitors' => 0, 'converted_visitors' => 0];

                if ((bool) $row->is_new) {
                    $deltas[$bucket]['visitors']++;

                    if ((string) $row->actor_kind === 'identity') {
                        $deltas[$bucket]['identities']++;
                    }
                }

                if ((bool) $row->newly_converted) {
                    $deltas[$bucket]['converted_visitors']++;
                }
            }
        }

        return $deltas;
    }

    /**
     * @param  list<array{bucket: string, actor_kind: string, actor_id: string, converted: bool}>  $actors
     * @return array<string, array{identities: int, visitors: int, converted_visitors: int}>
     */
    private function mergeHourlyActors(string $propertyId, ?string $ownerType, ?string $ownerId, array $actors): array
    {
        $model = new SignalHourlyActor;
        $connection = $model->getConnection();
        $table = $connection->getQueryGrammar()->wrapTable($model->getTable());
        $now = CarbonImmutable::now()->toIso8601String();
        $deltas = [];
        $actors = $this->sortActors($actors);

        foreach (array_chunk($actors, $this->actorBatchSize()) as $chunk) {
            $placeholders = [];
            $bindings = [];

            foreach ($chunk as $actor) {
                $placeholders[] = '(?, ?, ?, ?, CAST(? AS timestamptz), ?, ?, CAST(? AS boolean), CAST(? AS timestamptz), CAST(? AS timestamptz))';
                $bindings[] = (string) Str::uuid7();
                $bindings[] = $propertyId;
                $bindings[] = $ownerType;
                $bindings[] = $ownerId;
                $bindings[] = $actor['bucket'];
                $bindings[] = $actor['actor_kind'];
                $bindings[] = $actor['actor_id'];
                $bindings[] = $actor['converted'] ? 'true' : 'false';
                $bindings[] = $now;
                $bindings[] = $now;
            }

            $rows = $connection->select(
                "INSERT INTO {$table} (id, tracked_property_id, owner_type, owner_id, hour_start, actor_kind, actor_id, converted, created_at, updated_at) "
                . 'VALUES ' . implode(', ', $placeholders) . ' '
                . 'ON CONFLICT (tracked_property_id, hour_start, actor_kind, actor_id) '
                . "DO UPDATE SET converted = true, updated_at = EXCLUDED.updated_at WHERE NOT {$table}.converted AND EXCLUDED.converted "
                . 'RETURNING to_char(hour_start AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS"+00:00"\') AS bucket, actor_kind, (OLD.id IS NULL) AS is_new, (OLD.converted IS NOT TRUE AND NEW.converted) AS newly_converted',
                $bindings,
            );

            foreach ($rows as $row) {
                $bucket = (string) $row->bucket;
                $deltas[$bucket] ??= ['identities' => 0, 'visitors' => 0, 'converted_visitors' => 0];

                if ((bool) $row->is_new) {
                    $deltas[$bucket]['visitors']++;

                    if ((string) $row->actor_kind === 'identity') {
                        $deltas[$bucket]['identities']++;
                    }
                }

                if ((bool) $row->newly_converted) {
                    $deltas[$bucket]['converted_visitors']++;
                }
            }
        }

        return $deltas;
    }

    /**
     * @param  list<array{bucket: string, actor_kind: string, actor_id: string, converted: bool}>  $actors
     * @return list<array{bucket: string, actor_kind: string, actor_id: string, converted: bool}>
     */
    private function sortActors(array $actors): array
    {
        usort($actors, static fn (array $left, array $right): int => [$left['bucket'], $left['actor_kind'], $left['actor_id']] <=> [$right['bucket'], $right['actor_kind'], $right['actor_id']]);

        return $actors;
    }

    /** @return int<100, 2000> */
    private function actorBatchSize(): int
    {
        $configured = (int) config('signals.reporting.projections.actor_batch_size', 1000);

        return max(100, min(2000, $configured));
    }

    /**
     * @param  array<string, array{unique_identities: int, unique_visitors: int, unlinked_visitors: int, sessions: int, bounced_sessions: int, page_views: int, screen_views: int, events: int, conversions: int, converted_visitors: int, unlinked_converted_visitors: int, active_duration_milliseconds: int, revenue_minor: int, refunded_minor: int}>  $deltas
     */
    private function applyDailyMetricDeltas(string $propertyId, ?string $ownerType, ?string $ownerId, string $currency, array $deltas): void
    {
        if ($deltas === []) {
            return;
        }

        ksort($deltas);
        $model = new SignalDailyMetric;
        $connection = $model->getConnection();
        $table = $connection->getQueryGrammar()->wrapTable($model->getTable());
        $now = CarbonImmutable::now()->toIso8601String();
        $executeUpsertChunk = function (array $chunk) use ($connection, $table, $now, $propertyId, $ownerType, $ownerId, $currency): void {
            $placeholders = [];
            $bindings = [];

            foreach ($chunk as $date => $delta) {
                $placeholders[] = '(?, ?, ?, ?, CAST(? AS date), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CAST(? AS timestamptz), CAST(? AS timestamptz))';
                $bindings[] = (string) Str::uuid7();
                $bindings[] = $propertyId;
                $bindings[] = $ownerType;
                $bindings[] = $ownerId;
                $bindings[] = $date;
                $bindings[] = $delta['unique_identities'];
                $bindings[] = $delta['unique_visitors'];
                $bindings[] = $delta['unlinked_visitors'];
                $bindings[] = $delta['sessions'];
                $bindings[] = $delta['bounced_sessions'];
                $bindings[] = $delta['page_views'];
                $bindings[] = $delta['screen_views'];
                $bindings[] = $delta['events'];
                $bindings[] = $delta['conversions'];
                $bindings[] = $delta['converted_visitors'];
                $bindings[] = $delta['unlinked_converted_visitors'];
                $bindings[] = $delta['active_duration_milliseconds'];
                $bindings[] = $delta['revenue_minor'];
                $bindings[] = $delta['refunded_minor'];
                $bindings[] = $currency;
                $bindings[] = $now;
                $bindings[] = $now;
            }

            $connection->statement(
                "INSERT INTO {$table} (id, tracked_property_id, owner_type, owner_id, date, unique_identities, unique_visitors, unlinked_visitors, sessions, bounced_sessions, page_views, screen_views, events, conversions, converted_visitors, unlinked_converted_visitors, active_duration_milliseconds, revenue_minor, refunded_minor, currency, created_at, updated_at) "
                . 'VALUES ' . implode(', ', $placeholders) . ' '
                . 'ON CONFLICT (tracked_property_id, date) DO UPDATE SET '
                . "unique_identities = {$table}.unique_identities + EXCLUDED.unique_identities, "
                . "unique_visitors = {$table}.unique_visitors + EXCLUDED.unique_visitors, "
                . "unlinked_visitors = {$table}.unlinked_visitors + EXCLUDED.unlinked_visitors, "
                . "sessions = {$table}.sessions + EXCLUDED.sessions, "
                . "bounced_sessions = GREATEST(0, {$table}.bounced_sessions + EXCLUDED.bounced_sessions), "
                . "page_views = {$table}.page_views + EXCLUDED.page_views, "
                . "screen_views = {$table}.screen_views + EXCLUDED.screen_views, "
                . "events = {$table}.events + EXCLUDED.events, "
                . "conversions = {$table}.conversions + EXCLUDED.conversions, "
                . "converted_visitors = {$table}.converted_visitors + EXCLUDED.converted_visitors, "
                . "unlinked_converted_visitors = {$table}.unlinked_converted_visitors + EXCLUDED.unlinked_converted_visitors, "
                . "active_duration_milliseconds = {$table}.active_duration_milliseconds + EXCLUDED.active_duration_milliseconds, "
                . "revenue_minor = {$table}.revenue_minor + EXCLUDED.revenue_minor, "
                . "refunded_minor = {$table}.refunded_minor + EXCLUDED.refunded_minor, "
                . 'currency = EXCLUDED.currency, '
                . 'updated_at = EXCLUDED.updated_at',
                $bindings,
            );
        };

        $pendingUpserts = [];
        $flushUpserts = function (array $upserts) use ($executeUpsertChunk): void {
            foreach (array_chunk($upserts, self::BATCH_SIZE, true) as $chunk) {
                $executeUpsertChunk($chunk);
            }
        };

        foreach ($deltas as $date => $delta) {
            if ($delta['bounced_sessions'] < 0 && $delta['events'] === 0 && $delta['sessions'] === 0 && $delta['unique_visitors'] === 0 && $delta['unique_identities'] === 0) {
                $flushUpserts($pendingUpserts);
                $pendingUpserts = [];
                $connection->statement(
                    "UPDATE {$table} SET bounced_sessions = GREATEST(0, bounced_sessions + ?), updated_at = CAST(? AS timestamptz) WHERE tracked_property_id = ? AND date = CAST(? AS date)",
                    [$delta['bounced_sessions'], $now, $propertyId, $date],
                );

                continue;
            }

            $pendingUpserts[$date] = $delta;
        }

        $flushUpserts($pendingUpserts);
    }

    /**
     * @param  array<string, array{unique_identities: int, unique_visitors: int, unlinked_visitors: int, sessions: int, bounced_sessions: int, page_views: int, screen_views: int, events: int, conversions: int, converted_visitors: int, unlinked_converted_visitors: int, active_duration_milliseconds: int, revenue_minor: int, refunded_minor: int}>  $deltas
     */
    private function applyHourlyMetricDeltas(string $propertyId, ?string $ownerType, ?string $ownerId, string $currency, array $deltas): void
    {
        if ($deltas === []) {
            return;
        }

        ksort($deltas);
        $model = new SignalHourlyMetric;
        $connection = $model->getConnection();
        $table = $connection->getQueryGrammar()->wrapTable($model->getTable());
        $now = CarbonImmutable::now()->toIso8601String();
        $executeUpsertChunk = function (array $chunk) use ($connection, $table, $now, $propertyId, $ownerType, $ownerId, $currency): void {
            $placeholders = [];
            $bindings = [];

            foreach ($chunk as $hour => $delta) {
                $placeholders[] = '(?, ?, ?, ?, CAST(? AS timestamptz), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CAST(? AS timestamptz), CAST(? AS timestamptz))';
                $bindings[] = (string) Str::uuid7();
                $bindings[] = $propertyId;
                $bindings[] = $ownerType;
                $bindings[] = $ownerId;
                $bindings[] = $hour;
                $bindings[] = $delta['unique_identities'];
                $bindings[] = $delta['unique_visitors'];
                $bindings[] = $delta['unlinked_visitors'];
                $bindings[] = $delta['sessions'];
                $bindings[] = $delta['bounced_sessions'];
                $bindings[] = $delta['page_views'];
                $bindings[] = $delta['screen_views'];
                $bindings[] = $delta['events'];
                $bindings[] = $delta['conversions'];
                $bindings[] = $delta['converted_visitors'];
                $bindings[] = $delta['unlinked_converted_visitors'];
                $bindings[] = $delta['active_duration_milliseconds'];
                $bindings[] = $delta['revenue_minor'];
                $bindings[] = $delta['refunded_minor'];
                $bindings[] = $currency;
                $bindings[] = $now;
                $bindings[] = $now;
            }

            $connection->statement(
                "INSERT INTO {$table} (id, tracked_property_id, owner_type, owner_id, hour_start, unique_identities, unique_visitors, unlinked_visitors, sessions, bounced_sessions, page_views, screen_views, events, conversions, converted_visitors, unlinked_converted_visitors, active_duration_milliseconds, revenue_minor, refunded_minor, currency, created_at, updated_at) "
                . 'VALUES ' . implode(', ', $placeholders) . ' '
                . 'ON CONFLICT (tracked_property_id, hour_start) DO UPDATE SET '
                . "unique_identities = {$table}.unique_identities + EXCLUDED.unique_identities, "
                . "unique_visitors = {$table}.unique_visitors + EXCLUDED.unique_visitors, "
                . "unlinked_visitors = {$table}.unlinked_visitors + EXCLUDED.unlinked_visitors, "
                . "sessions = {$table}.sessions + EXCLUDED.sessions, "
                . "bounced_sessions = GREATEST(0, {$table}.bounced_sessions + EXCLUDED.bounced_sessions), "
                . "page_views = {$table}.page_views + EXCLUDED.page_views, "
                . "screen_views = {$table}.screen_views + EXCLUDED.screen_views, "
                . "events = {$table}.events + EXCLUDED.events, "
                . "conversions = {$table}.conversions + EXCLUDED.conversions, "
                . "converted_visitors = {$table}.converted_visitors + EXCLUDED.converted_visitors, "
                . "unlinked_converted_visitors = {$table}.unlinked_converted_visitors + EXCLUDED.unlinked_converted_visitors, "
                . "active_duration_milliseconds = {$table}.active_duration_milliseconds + EXCLUDED.active_duration_milliseconds, "
                . "revenue_minor = {$table}.revenue_minor + EXCLUDED.revenue_minor, "
                . "refunded_minor = {$table}.refunded_minor + EXCLUDED.refunded_minor, "
                . 'currency = EXCLUDED.currency, '
                . 'updated_at = EXCLUDED.updated_at',
                $bindings,
            );
        };

        $pendingUpserts = [];
        $flushUpserts = function (array $upserts) use ($executeUpsertChunk): void {
            foreach (array_chunk($upserts, self::BATCH_SIZE, true) as $chunk) {
                $executeUpsertChunk($chunk);
            }
        };

        foreach ($deltas as $hour => $delta) {
            if ($delta['bounced_sessions'] < 0 && $delta['events'] === 0 && $delta['sessions'] === 0 && $delta['unique_visitors'] === 0 && $delta['unique_identities'] === 0) {
                $flushUpserts($pendingUpserts);
                $pendingUpserts = [];
                $connection->statement(
                    "UPDATE {$table} SET bounced_sessions = GREATEST(0, bounced_sessions + ?), updated_at = CAST(? AS timestamptz) WHERE tracked_property_id = ? AND hour_start = CAST(? AS timestamptz)",
                    [$delta['bounced_sessions'], $now, $propertyId, $hour],
                );

                continue;
            }

            $pendingUpserts[$hour] = $delta;
        }

        $flushUpserts($pendingUpserts);
    }

    /**
     * @param  array<string, DailyTelemetry>  $rows
     * @param  list<string>  $skipWorkIds
     */
    private function persistHours(array $rows, array $skipWorkIds = []): void
    {
        if ($rows === []) {
            return;
        }

        $this->assertOwnerParity(array_values($rows));
        $now = CarbonImmutable::now();
        $values = [];
        $rebuiltKeys = [];

        foreach ($rows as $hour => $row) {
            $hourStart = CarbonImmutable::parse($hour)->utc()->startOfHour();
            $rebuiltKeys[$row->propertyId . '|' . $hourStart->toIso8601String()] = [$row->propertyId, $hourStart->toIso8601String(), $row->ownerType, $row->ownerId];
            $values[] = [
                'id' => (string) Str::uuid7(),
                'hour_start' => $hourStart,
                ...$this->metricValues($row),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($values, self::BATCH_SIZE) as $batch) {
            SignalHourlyMetric::query()->upsert($batch, ['tracked_property_id', 'hour_start'], self::METRIC_COLUMNS);
        }

        $this->clearHourlyActorsAndWork(array_values(array_map(static fn (array $key): array => [$key[0], $key[1]], $rebuiltKeys)), $skipWorkIds);

        if (array_any($rows, static fn (DailyTelemetry $row): bool => $row->visitors > $row->unlinkedVisitors)) {
            $this->rebuildHourlyActors(array_values($rebuiltKeys), $now);
        }
    }

    /**
     * @param  list<DailyTelemetry>  $rows
     * @param  list<string>  $skipWorkIds
     */
    private function persistBatch(array $rows, array $skipWorkIds = []): void
    {
        if ($rows === []) {
            return;
        }

        $this->assertOwnerParity($rows);
        $byKey = [];
        $rebuiltKeys = [];
        $now = CarbonImmutable::now();

        foreach ($rows as $row) {
            $date = CarbonImmutable::parse($row->date)->toDateString();
            $key = $row->propertyId . '|' . $date;
            $rebuiltKeys[$key] = [$row->propertyId, $date, $row->timezone, $row->ownerType, $row->ownerId];
            $byKey[$key] = ['date' => $date, ...$this->metricValues($row)];
        }

        $values = [];

        foreach ($byKey as $row) {
            $values[] = [
                'id' => (string) Str::uuid7(),
                ...$row,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        SignalDailyMetric::query()->upsert(
            $values,
            ['tracked_property_id', 'date'],
            self::METRIC_COLUMNS,
        );

        $this->clearDailyActorsAndWork(array_values(array_map(static fn (array $key): array => [$key[0], $key[1], $key[2]], $rebuiltKeys)), $skipWorkIds);

        if (array_any($rows, static fn (DailyTelemetry $row): bool => $row->visitors > $row->unlinkedVisitors)) {
            $this->rebuildDailyActors(array_values($rebuiltKeys), $now);
        }
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $rebuiltKeys
     * @param  list<string>  $skipWorkIds
     */
    private function clearDailyActorsAndWork(array $rebuiltKeys, array $skipWorkIds): void
    {
        if ($rebuiltKeys === []) {
            return;
        }

        $actorModel = new SignalDailyActor;
        $workModel = new SignalProjectionWork;
        $connection = $actorModel->getConnection();
        $grammar = $connection->getQueryGrammar();
        $actorTable = $grammar->wrapTable($actorModel->getTable());
        $workTable = $grammar->wrapTable($workModel->getTable());

        $placeholders = [];
        $bindings = [];

        foreach ($rebuiltKeys as [$propertyId, $date, $timezone]) {
            $placeholders[] = '(CAST(? AS uuid), CAST(? AS date), CAST(? AS text))';
            $bindings[] = $propertyId;
            $bindings[] = $date;
            $bindings[] = $timezone;
        }

        [$ownerClause, $ownerBindings] = $this->projectionWorkOwnerScope('w');
        [$skipClause, $skipBindings] = $this->skipWorkClause($skipWorkIds);
        $rebuiltValues = implode(', ', $placeholders);
        $occurredMatch = 'EXISTS (SELECT 1 FROM rebuilt r WHERE r.property_id = w.tracked_property_id AND timezone(r.tz, w.occurred_at)::date = r.day)';
        $sessionMatch = 'EXISTS (SELECT 1 FROM rebuilt r WHERE r.property_id = w.tracked_property_id AND timezone(r.tz, w.session_started_at)::date = r.day)';
        $workBindings = [...$bindings, ...$ownerBindings, ...$skipBindings];

        $connection->statement(
            'WITH rebuilt(property_id, day, tz) AS (VALUES ' . $rebuiltValues . ') '
            . "DELETE FROM {$actorTable} a USING rebuilt r WHERE a.tracked_property_id = r.property_id AND a.date = r.day",
            $bindings,
        );

        $connection->statement(
            'WITH rebuilt(property_id, day, tz) AS (VALUES ' . $rebuiltValues . ') '
            . "DELETE FROM {$workTable} w WHERE w.work_kind = 'event' AND w.tracked_property_id IN (SELECT property_id FROM rebuilt){$ownerClause}{$skipClause} "
            . 'AND NOT w.hourly_pending AND NOT w.session_hourly_pending AND (w.daily_pending OR w.session_daily_pending) '
            . "AND (NOT w.daily_pending OR {$occurredMatch}) "
            . "AND (NOT w.session_daily_pending OR (w.session_started_at IS NOT NULL AND {$sessionMatch}))",
            $workBindings,
        );

        $connection->statement(
            'WITH rebuilt(property_id, day, tz) AS (VALUES ' . $rebuiltValues . ') '
            . "UPDATE {$workTable} w SET "
            . "daily_pending = CASE WHEN w.daily_pending AND {$occurredMatch} THEN false ELSE w.daily_pending END, "
            . "session_daily_pending = CASE WHEN w.session_daily_pending AND w.session_started_at IS NOT NULL AND {$sessionMatch} THEN false ELSE w.session_daily_pending END "
            . "WHERE w.work_kind = 'event' AND w.tracked_property_id IN (SELECT property_id FROM rebuilt){$ownerClause}{$skipClause} "
            . "AND ((w.daily_pending AND {$occurredMatch}) OR (w.session_daily_pending AND w.session_started_at IS NOT NULL AND {$sessionMatch}))",
            $workBindings,
        );
    }

    /**
     * @param  list<array{0: string, 1: string}>  $rebuiltKeys
     * @param  list<string>  $skipWorkIds
     */
    private function clearHourlyActorsAndWork(array $rebuiltKeys, array $skipWorkIds): void
    {
        if ($rebuiltKeys === []) {
            return;
        }

        $actorModel = new SignalHourlyActor;
        $workModel = new SignalProjectionWork;
        $connection = $actorModel->getConnection();
        $grammar = $connection->getQueryGrammar();
        $actorTable = $grammar->wrapTable($actorModel->getTable());
        $workTable = $grammar->wrapTable($workModel->getTable());

        $placeholders = [];
        $bindings = [];

        foreach ($rebuiltKeys as [$propertyId, $hourStart]) {
            $placeholders[] = '(CAST(? AS uuid), CAST(? AS timestamptz))';
            $bindings[] = $propertyId;
            $bindings[] = $hourStart;
        }

        [$ownerClause, $ownerBindings] = $this->projectionWorkOwnerScope('w');
        [$skipClause, $skipBindings] = $this->skipWorkClause($skipWorkIds);
        $rebuiltValues = implode(', ', $placeholders);
        $occurredMatch = "EXISTS (SELECT 1 FROM rebuilt r WHERE r.property_id = w.tracked_property_id AND date_trunc('hour', timezone('UTC', w.occurred_at)) AT TIME ZONE 'UTC' = r.hour_start)";
        $sessionMatch = "EXISTS (SELECT 1 FROM rebuilt r WHERE r.property_id = w.tracked_property_id AND date_trunc('hour', timezone('UTC', w.session_started_at)) AT TIME ZONE 'UTC' = r.hour_start)";
        $workBindings = [...$bindings, ...$ownerBindings, ...$skipBindings];

        $connection->statement(
            'WITH rebuilt(property_id, hour_start) AS (VALUES ' . $rebuiltValues . ') '
            . "DELETE FROM {$actorTable} a USING rebuilt r WHERE a.tracked_property_id = r.property_id AND a.hour_start = r.hour_start",
            $bindings,
        );

        $connection->statement(
            'WITH rebuilt(property_id, hour_start) AS (VALUES ' . $rebuiltValues . ') '
            . "DELETE FROM {$workTable} w WHERE w.work_kind = 'event' AND w.tracked_property_id IN (SELECT property_id FROM rebuilt){$ownerClause}{$skipClause} "
            . 'AND NOT w.daily_pending AND NOT w.session_daily_pending AND (w.hourly_pending OR w.session_hourly_pending) '
            . "AND (NOT w.hourly_pending OR {$occurredMatch}) "
            . "AND (NOT w.session_hourly_pending OR (w.session_started_at IS NOT NULL AND {$sessionMatch}))",
            $workBindings,
        );

        $connection->statement(
            'WITH rebuilt(property_id, hour_start) AS (VALUES ' . $rebuiltValues . ') '
            . "UPDATE {$workTable} w SET "
            . "hourly_pending = CASE WHEN w.hourly_pending AND {$occurredMatch} THEN false ELSE w.hourly_pending END, "
            . "session_hourly_pending = CASE WHEN w.session_hourly_pending AND w.session_started_at IS NOT NULL AND {$sessionMatch} THEN false ELSE w.session_hourly_pending END "
            . "WHERE w.work_kind = 'event' AND w.tracked_property_id IN (SELECT property_id FROM rebuilt){$ownerClause}{$skipClause} "
            . "AND ((w.hourly_pending AND {$occurredMatch}) OR (w.session_hourly_pending AND w.session_started_at IS NOT NULL AND {$sessionMatch}))",
            $workBindings,
        );
    }

    /**
     * @return array{0: string, 1: list<string>}
     */
    private function projectionWorkOwnerScope(string $alias): array
    {
        $config = SignalProjectionWork::ownerScopeConfig();

        if (! $config->enabled) {
            return ['', []];
        }

        $owner = OwnerContext::resolveConfigured($config);
        OwnerContext::assertResolvedOrExplicitGlobal($owner, 'Daily metric aggregation requires owner context.');

        if ($owner === null) {
            return [" AND {$alias}.{$config->ownerTypeColumn} IS NULL AND {$alias}.{$config->ownerIdColumn} IS NULL", []];
        }

        return [" AND {$alias}.{$config->ownerTypeColumn} = ? AND {$alias}.{$config->ownerIdColumn} = ?", [$owner->getMorphClass(), (string) $owner->getKey()]];
    }

    /**
     * @param  list<string>  $skipWorkIds
     * @return array{0: string, 1: list<string>}
     */
    private function skipWorkClause(array $skipWorkIds): array
    {
        if ($skipWorkIds === []) {
            return ['', []];
        }

        return [' AND NOT (w.id = ANY(CAST(? AS uuid[])))', ['{' . implode(',', $skipWorkIds) . '}']];
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string, 3: string|null, 4: string|null}>  $buckets
     */
    private function rebuildDailyActors(array $buckets, CarbonImmutable $now): void
    {
        if ($buckets === []) {
            return;
        }

        $actorModel = new SignalDailyActor;
        $connection = $actorModel->getConnection();
        $grammar = $connection->getQueryGrammar();
        $table = $grammar->wrapTable($actorModel->getTable());
        $eventsTable = $grammar->wrapTable((new SignalEvent)->getTable());
        $nowIso = $now->utc()->toIso8601String();
        $placeholders = [];
        $bindings = [];

        foreach ($buckets as [$propertyId, $date, $timezone, $ownerType, $ownerId]) {
            $timezone = $timezone !== '' ? $timezone : 'UTC';
            $localStart = CarbonImmutable::parse($date, $timezone)->startOfDay();
            $placeholders[] = '(CAST(? AS uuid), CAST(? AS date), CAST(? AS timestamptz), CAST(? AS timestamptz), CAST(? AS text), CAST(? AS uuid))';
            $bindings[] = $propertyId;
            $bindings[] = $date;
            $bindings[] = $localStart->utc()->toIso8601String();
            $bindings[] = $localStart->addDay()->utc()->toIso8601String();
            $bindings[] = $ownerType;
            $bindings[] = $ownerId;
        }

        $experiencePlaceholders = implode(', ', array_fill(0, count(SignalEvent::EXPERIENCE_RECORDING_EVENTS), '?'));

        $connection->statement(
            "INSERT INTO {$table} (id, tracked_property_id, owner_type, owner_id, date, actor_kind, actor_id, converted, created_at, updated_at) "
            . 'SELECT uuidv7(), b.property_id, e.owner_type, e.owner_id, b.day, CASE WHEN e.signal_identity_id IS NOT NULL THEN \'identity\' ELSE \'session\' END, COALESCE(e.signal_identity_id, e.signal_session_id), BOOL_OR(e.event_category = \'conversion\'), CAST(? AS timestamptz), CAST(? AS timestamptz) '
            . 'FROM (VALUES ' . implode(', ', $placeholders) . ') AS b(property_id, day, range_start, range_end, owner_type, owner_id) '
            . "JOIN {$eventsTable} e ON e.tracked_property_id = b.property_id AND e.owner_type IS NOT DISTINCT FROM b.owner_type AND e.owner_id IS NOT DISTINCT FROM b.owner_id "
            . 'AND e.occurred_at >= b.range_start AND e.occurred_at < b.range_end '
            . 'AND e.event_name NOT IN (' . $experiencePlaceholders . ') '
            . 'AND (e.signal_identity_id IS NOT NULL OR e.signal_session_id IS NOT NULL) '
            . "GROUP BY b.property_id, b.day, e.owner_type, e.owner_id, CASE WHEN e.signal_identity_id IS NOT NULL THEN 'identity' ELSE 'session' END, COALESCE(e.signal_identity_id, e.signal_session_id) "
            . "ON CONFLICT (tracked_property_id, date, actor_kind, actor_id) DO UPDATE SET converted = {$table}.converted OR EXCLUDED.converted, updated_at = EXCLUDED.updated_at",
            [$nowIso, $nowIso, ...$bindings, ...SignalEvent::EXPERIENCE_RECORDING_EVENTS],
        );
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string|null, 3: string|null}>  $buckets
     */
    private function rebuildHourlyActors(array $buckets, CarbonImmutable $now): void
    {
        if ($buckets === []) {
            return;
        }

        $actorModel = new SignalHourlyActor;
        $connection = $actorModel->getConnection();
        $grammar = $connection->getQueryGrammar();
        $table = $grammar->wrapTable($actorModel->getTable());
        $eventsTable = $grammar->wrapTable((new SignalEvent)->getTable());
        $nowIso = $now->utc()->toIso8601String();
        $placeholders = [];
        $bindings = [];

        foreach ($buckets as [$propertyId, $hourStart, $ownerType, $ownerId]) {
            $start = CarbonImmutable::parse($hourStart)->utc()->startOfHour();
            $placeholders[] = '(CAST(? AS uuid), CAST(? AS timestamptz), CAST(? AS timestamptz), CAST(? AS text), CAST(? AS uuid))';
            $bindings[] = $propertyId;
            $bindings[] = $start->toIso8601String();
            $bindings[] = $start->addHour()->toIso8601String();
            $bindings[] = $ownerType;
            $bindings[] = $ownerId;
        }

        $experiencePlaceholders = implode(', ', array_fill(0, count(SignalEvent::EXPERIENCE_RECORDING_EVENTS), '?'));

        $connection->statement(
            "INSERT INTO {$table} (id, tracked_property_id, owner_type, owner_id, hour_start, actor_kind, actor_id, converted, created_at, updated_at) "
            . 'SELECT uuidv7(), b.property_id, e.owner_type, e.owner_id, b.hour_start, CASE WHEN e.signal_identity_id IS NOT NULL THEN \'identity\' ELSE \'session\' END, COALESCE(e.signal_identity_id, e.signal_session_id), BOOL_OR(e.event_category = \'conversion\'), CAST(? AS timestamptz), CAST(? AS timestamptz) '
            . 'FROM (VALUES ' . implode(', ', $placeholders) . ') AS b(property_id, hour_start, range_end, owner_type, owner_id) '
            . "JOIN {$eventsTable} e ON e.tracked_property_id = b.property_id AND e.owner_type IS NOT DISTINCT FROM b.owner_type AND e.owner_id IS NOT DISTINCT FROM b.owner_id "
            . 'AND e.occurred_at >= b.hour_start AND e.occurred_at < b.range_end '
            . 'AND e.event_name NOT IN (' . $experiencePlaceholders . ') '
            . 'AND (e.signal_identity_id IS NOT NULL OR e.signal_session_id IS NOT NULL) '
            . "GROUP BY b.property_id, b.hour_start, e.owner_type, e.owner_id, CASE WHEN e.signal_identity_id IS NOT NULL THEN 'identity' ELSE 'session' END, COALESCE(e.signal_identity_id, e.signal_session_id) "
            . "ON CONFLICT (tracked_property_id, hour_start, actor_kind, actor_id) DO UPDATE SET converted = {$table}.converted OR EXCLUDED.converted, updated_at = EXCLUDED.updated_at",
            [$nowIso, $nowIso, ...$bindings, ...SignalEvent::EXPERIENCE_RECORDING_EVENTS],
        );
    }

    /** @return array<string, int|string|null> */
    private function metricValues(DailyTelemetry $row): array
    {
        return [
            'tracked_property_id' => $row->propertyId,
            'owner_type' => $row->ownerType,
            'owner_id' => $row->ownerId,
            'unique_identities' => $row->identities,
            'unique_visitors' => $row->visitors,
            'unlinked_visitors' => $row->unlinkedVisitors,
            'sessions' => $row->sessions,
            'bounced_sessions' => $row->bouncedSessions,
            'page_views' => $row->pageViews,
            'screen_views' => $row->screenViews,
            'events' => $row->events,
            'conversions' => $row->conversions,
            'converted_visitors' => $row->convertedVisitors,
            'unlinked_converted_visitors' => $row->unlinkedConvertedVisitors,
            'active_duration_milliseconds' => $row->activeDurationMilliseconds,
            'revenue_minor' => $row->revenueMinor,
            'refunded_minor' => $row->refundedMinor,
            'currency' => SignalCurrency::code($row->currency),
        ];
    }

    /** @param list<DailyTelemetry> $rows */
    private function assertOwnerParity(array $rows): void
    {
        foreach ($rows as $row) {
            $this->assertOwnerTuple($row->ownerType, $row->ownerId);
        }
    }

    private function assertOwnerTuple(?string $ownerType, ?string $ownerId): void
    {
        if (! SignalDailyMetric::ownerScopeConfig()->enabled) {
            return;
        }

        $owner = OwnerContext::resolve();
        OwnerContext::assertResolvedOrExplicitGlobal($owner, 'Daily metric aggregation requires owner context.');

        if ($owner === null) {
            if ($ownerType !== null || $ownerId !== null) {
                throw new InvalidArgumentException('Global daily metric aggregation cannot persist owner-scoped telemetry.');
            }

            return;
        }

        if ($ownerType !== $owner->getMorphClass() || (string) $ownerId !== (string) $owner->getKey()) {
            throw new InvalidArgumentException('Daily metric aggregation cannot persist telemetry for another owner.');
        }
    }
}
