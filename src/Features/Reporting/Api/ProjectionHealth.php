<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Api;

use Carbon\CarbonImmutable;

interface ProjectionHealth
{
    /**
     * @return array{
     *     pending: int,
     *     event_pending: int,
     *     rebuild_pending: int,
     *     oldest_pending_at: string|null,
     *     oldest_pending_seconds: int|null,
     *     last_daily_refresh_at: string|null,
     *     last_hourly_refresh_at: string|null,
     *     hourly_freshness_seconds: int|null,
     *     daily_freshness_seconds: int|null,
     * }
     */
    public function snapshot(?string $propertyId = null): array;

    public function hasPendingDailyWorkInRange(string $propertyId, CarbonImmutable $fromUtc, CarbonImmutable $untilUtc): bool;
}
