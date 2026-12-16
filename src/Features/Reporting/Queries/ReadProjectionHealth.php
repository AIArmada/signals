<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Queries;

use AIArmada\Signals\Features\Reporting\Api\ProjectionHealth;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyMetric;
use AIArmada\Signals\Features\Reporting\Models\SignalHourlyMetric;
use AIArmada\Signals\Features\Reporting\Models\SignalProjectionWork;
use Carbon\CarbonImmutable;

final readonly class ReadProjectionHealth implements ProjectionHealth
{
    public function snapshot(?string $propertyId = null): array
    {
        $work = SignalProjectionWork::query()->forOwner();
        $daily = SignalDailyMetric::query()->forOwner();
        $hourly = SignalHourlyMetric::query()->forOwner();

        if ($propertyId !== null) {
            $work->where('tracked_property_id', $propertyId);
            $daily->where('tracked_property_id', $propertyId);
            $hourly->where('tracked_property_id', $propertyId);
        }

        $pending = $work->count();
        $oldestValue = (clone $work)->min('created_at');
        $oldest = $oldestValue === null ? null : CarbonImmutable::parse((string) $oldestValue);
        $lastDaily = $daily->max('updated_at');
        $lastHourly = $hourly->max('updated_at');

        return [
            'pending' => $pending,
            'oldest_pending_at' => $oldest?->toIso8601String(),
            'oldest_pending_seconds' => $oldest === null ? null : max(0, (int) $oldest->diffInSeconds(CarbonImmutable::now())),
            'last_daily_refresh_at' => $lastDaily === null ? null : CarbonImmutable::parse((string) $lastDaily)->toIso8601String(),
            'last_hourly_refresh_at' => $lastHourly === null ? null : CarbonImmutable::parse((string) $lastHourly)->toIso8601String(),
        ];
    }

    public function hasPendingDailyWorkInRange(string $propertyId, CarbonImmutable $fromUtc, CarbonImmutable $untilUtc): bool
    {
        return SignalProjectionWork::query()->forOwner()
            ->where('tracked_property_id', $propertyId)
            ->where('daily_pending', true)
            ->where('occurred_at', '>=', $fromUtc->toIso8601String())
            ->where('occurred_at', '<', $untilUtc->toIso8601String())
            ->exists();
    }
}
