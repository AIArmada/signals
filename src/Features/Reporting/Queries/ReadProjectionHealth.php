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
        $now = CarbonImmutable::now();
        $work = SignalProjectionWork::query()->forOwner();
        $daily = SignalDailyMetric::query()->forOwner();
        $hourly = SignalHourlyMetric::query()->forOwner();

        if ($propertyId !== null) {
            $work->where('tracked_property_id', $propertyId);
            $daily->where('tracked_property_id', $propertyId);
            $hourly->where('tracked_property_id', $propertyId);
        }

        $row = (clone $work)->toBase()->selectRaw(
            'COUNT(*) AS pending, '
            . 'COUNT(*) FILTER (WHERE work_kind = ?) AS event_pending, '
            . 'COUNT(*) FILTER (WHERE work_kind = ?) AS rebuild_pending, '
            . 'MIN(created_at) AS oldest_created_at',
            [SignalProjectionWork::KIND_EVENT, SignalProjectionWork::KIND_REBUILD],
        )->first();

        $oldestValue = $row?->oldest_created_at;
        $oldest = $oldestValue === null ? null : CarbonImmutable::parse((string) $oldestValue);
        $lastDailyValue = $daily->max('updated_at');
        $lastHourlyValue = $hourly->max('updated_at');
        $lastDaily = $lastDailyValue === null ? null : CarbonImmutable::parse((string) $lastDailyValue);
        $lastHourly = $lastHourlyValue === null ? null : CarbonImmutable::parse((string) $lastHourlyValue);

        return [
            'pending' => (int) ($row->pending ?? 0),
            'event_pending' => (int) ($row->event_pending ?? 0),
            'rebuild_pending' => (int) ($row->rebuild_pending ?? 0),
            'oldest_pending_at' => $oldest?->toIso8601String(),
            'oldest_pending_seconds' => $oldest === null ? null : max(0, (int) $oldest->diffInSeconds($now)),
            'last_daily_refresh_at' => $lastDaily?->toIso8601String(),
            'last_hourly_refresh_at' => $lastHourly?->toIso8601String(),
            'hourly_freshness_seconds' => $lastHourly === null ? null : max(0, (int) $lastHourly->diffInSeconds($now)),
            'daily_freshness_seconds' => $lastDaily === null ? null : max(0, (int) $lastDaily->diffInSeconds($now)),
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
