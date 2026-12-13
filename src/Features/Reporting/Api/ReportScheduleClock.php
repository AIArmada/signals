<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Api;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

final class ReportScheduleClock
{
    public static function next(CarbonImmutable $now, string $timezone, string $cadence): CarbonImmutable
    {
        $local = $now->setTimezone($timezone)->startOfDay();

        return match ($cadence) {
            'daily' => $local->addDay()->utc(),
            'weekly' => $local->startOfWeek()->addWeek()->utc(),
            default => throw new InvalidArgumentException('Invalid report cadence.'),
        };
    }

    /** @return array{from: string, until: string} */
    public static function range(CarbonImmutable $due, string $timezone, string $cadence): array
    {
        $end = $due->setTimezone($timezone)->startOfDay();
        $days = match ($cadence) {
            'daily' => 1,
            'weekly' => 7,
            default => throw new InvalidArgumentException('Invalid report cadence.'),
        };

        return ['from' => $end->subDays($days)->toDateString(), 'until' => $end->subDay()->toDateString()];
    }
}
