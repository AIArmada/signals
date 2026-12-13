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
            $ids = (clone $query)->orderBy('id')->limit($limit)->lockForUpdate()->pluck('id');

            $daily = $query->whereIn('id', $ids)->delete();

            $dailyActors = SignalDailyActor::query()->forOwner()->where('tracked_property_id', $propertyId)
                ->where('date', '<', $cutoff->toDateString());
            $dailyActorIds = (clone $dailyActors)->orderBy('id')->limit($limit)->lockForUpdate()->pluck('id');
            $dailyActors->whereIn('id', $dailyActorIds)->delete();

            $hourly = SignalHourlyMetric::query()->forOwner()->where('tracked_property_id', $propertyId)->where('hour_start', '<', $cutoff);
            $hourIds = (clone $hourly)->orderBy('id')->limit($limit)->lockForUpdate()->pluck('id');

            $hourlyActors = SignalHourlyActor::query()->forOwner()->where('tracked_property_id', $propertyId)->where('hour_start', '<', $cutoff);
            $hourlyActorIds = (clone $hourlyActors)->orderBy('id')->limit($limit)->lockForUpdate()->pluck('id');
            $hourlyActors->whereIn('id', $hourlyActorIds)->delete();

            return $daily + $hourly->whereIn('id', $hourIds)->delete();
        });
    }
}
