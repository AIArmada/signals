<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Actions;

use AIArmada\Signals\Features\Ingestion\Api\DailyTelemetryRead;
use AIArmada\Signals\Features\Reporting\Models\SignalProjectionWork;
use AIArmada\Signals\Support\ProjectionWindow;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

final readonly class ProcessSignalProjections
{
    public function __construct(private DailyTelemetryRead $telemetry, private AggregateDailyMetrics $metrics) {}

    /** @return array{processed: int, days: int, hours: int} */
    public function run(int $limit = 1000): array
    {
        $limit = max(1, min(5000, $limit));
        $summary = ['processed' => 0, 'days' => 0, 'hours' => 0];
        $rows = SignalProjectionWork::query()->forOwner()->orderBy('id')->limit($limit)->get(['id', 'tracked_property_id', 'work_kind']);

        foreach ($rows->groupBy('tracked_property_id') as $propertyId => $candidates) {
            $eventCandidates = $candidates->filter(static fn (SignalProjectionWork $row): bool => $row->work_kind === SignalProjectionWork::KIND_EVENT);
            $rebuildCandidates = $candidates->filter(static fn (SignalProjectionWork $row): bool => $row->work_kind === SignalProjectionWork::KIND_REBUILD);

            if ($eventCandidates->isNotEmpty()) {
                $result = (new SignalProjectionWork)->getConnection()->transaction(function () use ($propertyId, $eventCandidates): array {
                    $locked = $this->telemetry->tryLockProjectionProperty((string) $propertyId);

                    if ($locked === null) {
                        return ['processed' => 0, 'days' => 0, 'hours' => 0];
                    }

                    /** @var Collection<int, SignalProjectionWork> $work */
                    $work = SignalProjectionWork::query()->forOwner()->where('tracked_property_id', $propertyId)
                        ->whereKey($eventCandidates->modelKeys())->orderBy('id')->lock('FOR UPDATE SKIP LOCKED')->get();

                    if ($work->isEmpty()) {
                        return ['processed' => 0, 'days' => 0, 'hours' => 0];
                    }

                    $eventIds = [];

                    foreach ($work as $task) {
                        if ($task->daily_pending || $task->hourly_pending) {
                            $eventIds[] = $task->id;
                        }
                    }

                    $events = $eventIds === [] ? [] : $this->telemetry->eventsForProjection((string) $propertyId, $eventIds);
                    $applied = $this->metrics->applyIncrementalBatch((string) $propertyId, $locked, $work, $events);
                    $processed = SignalProjectionWork::query()->forOwner()->where('tracked_property_id', $propertyId)->whereKey($work->modelKeys())->delete();

                    return ['processed' => $processed, 'days' => $applied['days'], 'hours' => $applied['hours']];
                }, 3);

                foreach ($result as $key => $count) {
                    $summary[$key] += $count;
                }
            }

            if ($rebuildCandidates->isNotEmpty()) {
                $result = (new SignalProjectionWork)->getConnection()->transaction(function () use ($propertyId, $rebuildCandidates): array {
                    $locked = $this->telemetry->lockProjectionProperty((string) $propertyId, exclusive: true);
                    /** @var Collection<int, SignalProjectionWork> $work */
                    $work = SignalProjectionWork::query()->forOwner()->where('tracked_property_id', $propertyId)
                        ->whereKey($rebuildCandidates->modelKeys())->orderBy('id')->lock('FOR UPDATE SKIP LOCKED')->get();

                    if ($work->isEmpty()) {
                        return ['processed' => 0, 'days' => 0, 'hours' => 0];
                    }

                    return $this->processRebuildBatch((string) $propertyId, $locked, $work);
                }, 3);

                foreach ($result as $key => $count) {
                    $summary[$key] += $count;
                }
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
