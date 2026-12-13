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

        $row = $work->toBase()->selectRaw('COUNT(*) AS pending, MIN(created_at) AS oldest')->first();
        $oldest = $row?->oldest === null ? null : CarbonImmutable::parse((string) $row->oldest);
        $lastDaily = $daily->max('updated_at');
        $lastHourly = $hourly->max('updated_at');

        return [
            'pending' => (int) ($row->pending ?? 0),
            'oldest_pending_at' => $oldest?->toIso8601String(),
            'oldest_pending_seconds' => $oldest === null ? null : max(0, (int) $oldest->diffInSeconds(CarbonImmutable::now())),
            'last_daily_refresh_at' => $lastDaily === null ? null : CarbonImmutable::parse((string) $lastDaily)->toIso8601String(),
            'last_hourly_refresh_at' => $lastHourly === null ? null : CarbonImmutable::parse((string) $lastHourly)->toIso8601String(),
        ];
    }
}
