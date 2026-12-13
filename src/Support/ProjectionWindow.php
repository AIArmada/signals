<?php

declare(strict_types=1);

namespace AIArmada\Signals\Support;

use Carbon\CarbonImmutable;

final class ProjectionWindow
{
    public static function day(CarbonImmutable $at, string $timezone): CarbonImmutable
    {
        return $at->setTimezone($timezone)->startOfDay();
    }

    public static function isOpen(CarbonImmutable $bucketStart, ?CarbonImmutable $prunedBefore): bool
    {
        return $prunedBefore === null || $bucketStart->greaterThanOrEqualTo($prunedBefore);
    }

    public static function eventIsOpen(CarbonImmutable $at, string $timezone, ?CarbonImmutable $prunedBefore): bool
    {
        return self::isOpen(self::day($at, $timezone), $prunedBefore)
            && self::isOpen($at->utc()->startOfHour(), $prunedBefore);
    }

    public static function affectedBefore(CarbonImmutable $cutoff, string $timezone): CarbonImmutable
    {
        $day = self::day($cutoff, $timezone);
        $hour = $cutoff->utc()->startOfHour();
        $day = $day->equalTo($cutoff) ? $day : $day->addDay();
        $hour = $hour->equalTo($cutoff) ? $hour : $hour->addHour();

        return $day->greaterThan($hour) ? $day->utc() : $hour;
    }
}
