<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Actions;

use AIArmada\Signals\Features\Ingestion\Api\DailyTelemetryRead;
use AIArmada\Signals\Features\Reporting\Models\SignalProjectionWork;
use AIArmada\Signals\Support\ProjectionWindow;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;

final readonly class ProcessSignalProjections
{
    public function __construct(private DailyTelemetryRead $telemetry, private AggregateDailyMetrics $metrics) {}

    /** @return array{processed: int, days: int, hours: int} */
    public function run(int $limit = 5000, ?int $shard = null, ?int $deadlineNs = null): array
    {
        if ($shard !== null && ($shard < 0 || $shard >= SignalProjectionWork::PROJECTION_SHARDS)) {
            throw new InvalidArgumentException('Projection shard must be between 0 and ' . (SignalProjectionWork::PROJECTION_SHARDS - 1) . '.');
        }

        $maxLimit = max(1, (int) config('signals.reporting.projections.max_limit', 20000));
        $remaining = max(1, min($maxLimit, $limit));
        $summary = ['processed' => 0, 'days' => 0, 'hours' => 0];

        $eventPairs = SignalProjectionWork::query()->forOwner()
            ->where('work_kind', SignalProjectionWork::KIND_EVENT)
            ->when($shard !== null, static fn ($query) => $query->where('shard_id', $shard))
            ->select(['tracked_property_id', 'shard_id'])
            ->distinct()
            ->orderBy('tracked_property_id')
            ->orderBy('shard_id')
            ->toBase()
            ->get();

        foreach ($eventPairs as $pair) {
            if ($remaining <= 0 || ($deadlineNs !== null && hrtime(true) >= $deadlineNs)) {
                break;
            }

            $propertyId = (string) $pair->tracked_property_id;
            $shardId = (int) $pair->shard_id;

            $result = (new SignalProjectionWork)->getConnection()->transaction(function () use ($propertyId, $shardId, $remaining): array {
                $locked = $this->telemetry->tryLockProjectionShard($propertyId, $shardId);

                if ($locked === null) {
                    return ['processed' => 0, 'days' => 0, 'hours' => 0];
                }

                /** @var Collection<int, SignalProjectionWork> $work */
                $work = SignalProjectionWork::query()->forOwner()
                    ->where('tracked_property_id', $propertyId)
                    ->where('shard_id', $shardId)
                    ->where('work_kind', SignalProjectionWork::KIND_EVENT)
                    ->orderBy('id')
                    ->limit($remaining)
                    ->lock('FOR UPDATE SKIP LOCKED')
                    ->get();

                if ($work->isEmpty()) {
                    return ['processed' => 0, 'days' => 0, 'hours' => 0];
                }

                $eventIds = [];

                foreach ($work as $task) {
                    if ($task->daily_pending || $task->hourly_pending) {
                        $eventIds[] = $task->id;
                    }
                }

                $events = $eventIds === [] ? [] : $this->telemetry->eventsForProjection($propertyId, $eventIds);
                $applied = $this->metrics->applyIncrementalBatch($propertyId, $locked, $work, $events);
                $processed = SignalProjectionWork::query()->forOwner()->where('tracked_property_id', $propertyId)->whereKey($work->modelKeys())->delete();

                return ['processed' => $processed, 'days' => $applied['days'], 'hours' => $applied['hours']];
            }, 3);

            foreach ($result as $key => $count) {
                $summary[$key] += $count;
            }

            $remaining -= $result['processed'];
        }

        if ($shard === null && $remaining > 0 && ($deadlineNs === null || hrtime(true) < $deadlineNs)) {
            $rebuildProperties = SignalProjectionWork::query()->forOwner()
                ->where('work_kind', SignalProjectionWork::KIND_REBUILD)
                ->select('tracked_property_id')
                ->distinct()
                ->orderBy('tracked_property_id')
                ->toBase()
                ->pluck('tracked_property_id');

            foreach ($rebuildProperties as $propertyId) {
                if ($remaining <= 0 || ($deadlineNs !== null && hrtime(true) >= $deadlineNs)) {
                    break;
                }

                $propertyId = (string) $propertyId;

                $result = (new SignalProjectionWork)->getConnection()->transaction(function () use ($propertyId, $remaining): array {
                    $locked = $this->telemetry->lockProjectionProperty($propertyId, exclusive: true);

                    /** @var Collection<int, SignalProjectionWork> $work */
                    $work = SignalProjectionWork::query()->forOwner()
                        ->where('tracked_property_id', $propertyId)
                        ->where('work_kind', SignalProjectionWork::KIND_REBUILD)
                        ->orderBy('id')
                        ->limit($remaining)
                        ->lock('FOR UPDATE SKIP LOCKED')
                        ->get();

                    if ($work->isEmpty()) {
                        return ['processed' => 0, 'days' => 0, 'hours' => 0];
                    }

                    return $this->processRebuildBatch($propertyId, $locked, $work);
                }, 3);

                foreach ($result as $key => $count) {
                    $summary[$key] += $count;
                }

                $remaining -= $result['processed'];
            }
        }

        return $summary;
    }

    /**
     * @param  array{timezone: string, currency: string, ownerType: string|null, ownerId: string|null, cutoff: CarbonImmutable, prunedBefore: CarbonImmutable|null}  $locked
     * @param  Collection<int, SignalProjectionWork>  $work
     * @return array{processed: int, days: int, hours: int}
     */
    private function processRebuildBatch(string $propertyId, array $locked, Collection $work): array
    {
        $timezone = $locked['timezone'];
        $cutoff = $locked['cutoff'];
        $prunedBefore = $locked['prunedBefore'];
        $cutoffDay = $cutoff->setTimezone($timezone)->toDateString();
        $days = [];
        $hours = [];

        foreach ($work as $task) {
            foreach ([$task->occurred_at, $task->session_started_at] as $at) {
                if ($at === null) {
                    continue;
                }

                $day = ProjectionWindow::day($at, $timezone);
                $hour = $at->utc()->startOfHour();

                if ($day->toDateString() >= $cutoffDay && ProjectionWindow::isOpen($day, $prunedBefore)) {
                    $days[$day->toDateString()] = $day;
                }

                if ($hour->greaterThanOrEqualTo($cutoff) && ProjectionWindow::isOpen($hour, $prunedBefore)) {
                    $hours[$hour->toIso8601String()] = $hour;
                }
            }
        }

        ksort($days);
        ksort($hours);

        $workIds = array_values(array_map('strval', $work->modelKeys()));

        if ($days !== [] || $hours !== []) {
            $this->metrics->aggregateWindows($propertyId, array_values($days), array_values($hours), $workIds, propertyAlreadyLocked: true);
        }

        $processed = SignalProjectionWork::query()->forOwner()->where('tracked_property_id', $propertyId)->whereKey($workIds)->delete();

        return ['processed' => $processed, 'days' => count($days), 'hours' => count($hours)];
    }
}
