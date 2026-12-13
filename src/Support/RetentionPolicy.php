<?php

declare(strict_types=1);

namespace AIArmada\Signals\Support;

use InvalidArgumentException;

final class RetentionPolicy
{
    /** @param array<string, mixed>|null $settings */
    public static function days(string $kind, ?string $ownerType, ?string $ownerId, ?array $settings = null): int
    {
        $owners = config('signals.retention.owners', []);
        $owner = is_array($owners) ? ($owners[($ownerType ?? 'global') . ':' . ($ownerId ?? '')] ?? []) : [];
        $property = $settings['retention'] ?? [];
        $days = (is_array($property) ? ($property[$kind] ?? null) : null)
            ?? (is_array($owner) ? ($owner[$kind] ?? null) : null)
            ?? config("signals.retention.days.{$kind}");

        if (! is_int($days) || $days < 1 || $days > 3650) {
            throw new InvalidArgumentException("Invalid Signals retention policy for {$kind}.");
        }

        return $days;
    }
}
