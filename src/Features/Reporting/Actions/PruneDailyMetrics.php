<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Actions;

use AIArmada\Signals\Features\Reporting\Api\PruneRollups;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyActor;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyMetric;
use AIArmada\Signals\Features\Reporting\Models\SignalHourlyActor;
use AIArmada\Signals\Features\Reporting\Models\SignalHourlyMetric;
use AIArmada\Signals\Features\Reporting\Models\SignalProjectionWork;
use Carbon\CarbonImmutable;

final readonly class PruneDailyMetrics implements PruneRollups
{
    public function hasPendingBefore(string $propertyId, CarbonImmutable $boundary): bool
    {
        return SignalProjectionWork::query()->forOwner()->where('tracked_property_id', $propertyId)
            ->where(fn ($query) => $query->where('occurred_at', '<', $boundary)->orWhere('session_started_at', '<', $boundary))
            ->exists();
    }

    public function prune(string $propertyId, CarbonImmutable $cutoff, int $limit): int
    {
        return (new SignalDailyMetric)->getConnection()->transaction(function () use ($propertyId, $cutoff, $limit): int {
            $query = SignalDailyMetric::query()->forOwner()->where('tracked_property_id', $propertyId)
                ->where('date', '<', $cutoff->toDateString());
            $ids = (clone $query)->orderBy('date')->orderBy('id')->limit($limit)->lock('FOR UPDATE SKIP LOCKED')->pluck('id');

            $daily = $ids->isNotEmpty() ? $query->whereIn('id', $ids)->delete() : 0;

            $dailyActors = SignalDailyActor::query()->forOwner()->where('tracked_property_id', $propertyId)
                ->where('date', '<', $cutoff->toDateString());
            $dailyActorIds = (clone $dailyActors)->orderBy('date')->orderBy('id')->limit($limit)->lock('FOR UPDATE SKIP LOCKED')->pluck('id');
            $dailyActorCount = $dailyActorIds->isNotEmpty() ? $dailyActors->whereIn('id', $dailyActorIds)->delete() : 0;

            $hourly = SignalHourlyMetric::query()->forOwner()->where('tracked_property_id', $propertyId)->where('hour_start', '<', $cutoff);
            $hourIds = (clone $hourly)->orderBy('hour_start')->orderBy('id')->limit($limit)->lock('FOR UPDATE SKIP LOCKED')->pluck('id');
            $hourlyCount = $hourIds->isNotEmpty() ? $hourly->whereIn('id', $hourIds)->delete() : 0;

            $hourlyActors = SignalHourlyActor::query()->forOwner()->where('tracked_property_id', $propertyId)->where('hour_start', '<', $cutoff);
            $hourlyActorIds = (clone $hourlyActors)->orderBy('hour_start')->orderBy('id')->limit($limit)->lock('FOR UPDATE SKIP LOCKED')->pluck('id');
            $hourlyActorCount = $hourlyActorIds->isNotEmpty() ? $hourlyActors->whereIn('id', $hourlyActorIds)->delete() : 0;

            return $daily + $dailyActorCount + $hourlyCount + $hourlyActorCount;
        });
    }
}
