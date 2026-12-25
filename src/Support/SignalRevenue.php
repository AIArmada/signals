<?php

declare(strict_types=1);

namespace AIArmada\Signals\Support;

use InvalidArgumentException;

final class SignalRevenue
{
    public static function normalizeMinor(mixed $value): int
    {
        if ($value === null) {
            return 0;
        }

        if (is_int($value)) {
            return max(0, $value);
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException('Revenue must be a base-10 integer minor-unit amount.');
        }

        $normalized = mb_trim($value);

        if ($normalized === '' || preg_match('/\A[+-]?\d+\z/', $normalized) !== 1) {
            throw new InvalidArgumentException('Revenue must be a base-10 integer minor-unit amount.');
        }

        $negative = str_starts_with($normalized, '-');
        $digits = mb_ltrim(mb_ltrim($normalized, '+-'), '0');

        if ($digits === '' || $negative) {
            return 0;
        }

        $max = (string) PHP_INT_MAX;

        if (mb_strlen($digits) > mb_strlen($max) || (mb_strlen($digits) === mb_strlen($max) && strcmp($digits, $max) > 0)) {
            throw new InvalidArgumentException('Revenue exceeds the supported minor-unit range.');
        }

        return (int) $digits;
    }
}
