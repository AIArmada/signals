<?php

declare(strict_types=1);

namespace AIArmada\Signals\Support;

use InvalidArgumentException;

final class RetentionPolicy
{
    /** @param array<string, mixed>|null $settings */
    public static function days(string $kind, ?string $ownerType, ?string $ownerId, ?array $settings = null): int
    {
        $days = self::raw($kind, $ownerType, $ownerId, $settings);

        if (! is_int($days) || $days < 1 || $days > 3650) {
            throw new InvalidArgumentException("Invalid Signals retention policy for {$kind}.");
        }

        return $days;
    }

    /** @param array<string, mixed>|null $settings */
    public static function nullableDays(string $kind, ?string $ownerType, ?string $ownerId, ?array $settings = null): ?int
    {
        $days = self::raw($kind, $ownerType, $ownerId, $settings);

        if ($days === null) {
            return null;
        }

        if (! is_int($days) || $days < 1 || $days > 3650) {
            throw new InvalidArgumentException("Invalid Signals retention policy for {$kind}.");
        }

        return $days;
    }

    /** @param array<string, mixed>|null $settings */
    public static function inboxProcessedDays(?string $ownerType, ?string $ownerId, ?array $settings = null): int
    {
        $inboxDays = self::days('inbox_processed', $ownerType, $ownerId, $settings);
        $eventsDays = self::days('events', $ownerType, $ownerId, $settings);

        if ($inboxDays > $eventsDays) {
            throw new InvalidArgumentException('Signals retention.days.inbox_processed must be less than or equal to events.');
        }

        return $inboxDays;
    }

    /** @param array<string, mixed>|null $settings */
    public static function anonymizeRawDays(?string $ownerType, ?string $ownerId, ?array $settings = null): ?int
    {
        $days = self::nullableDays('anonymize_raw', $ownerType, $ownerId, $settings);

        if ($days === null) {
            return null;
        }

        $eventsDays = self::days('events', $ownerType, $ownerId, $settings);
        $sessionsDays = self::days('sessions', $ownerType, $ownerId, $settings);

        if ($days >= min($eventsDays, $sessionsDays)) {
            throw new InvalidArgumentException('Signals retention.days.anonymize_raw must be less than min(events, sessions).');
        }

        return $days;
    }

    /** @param array<string, mixed>|null $settings */
    private static function raw(string $kind, ?string $ownerType, ?string $ownerId, ?array $settings): mixed
    {
        $owners = config('signals.retention.owners', []);
        $owner = is_array($owners) ? ($owners[($ownerType ?? 'global') . ':' . ($ownerId ?? '')] ?? []) : [];
        $property = $settings['retention'] ?? [];

        if (is_array($property) && array_key_exists($kind, $property)) {
            return $property[$kind];
        }

        if (is_array($owner) && array_key_exists($kind, $owner)) {
            return $owner[$kind];
        }

        return config("signals.retention.days.{$kind}");
    }
}
