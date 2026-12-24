<?php

declare(strict_types=1);

namespace AIArmada\Signals\Support;

final class EngagementTiming
{
    public static function heartbeatIntervalMs(): int
    {
        $raw = config('signals.integrations.browser.engagement.heartbeat_interval_ms', 60000);
        $value = is_int($raw) ? $raw : (is_numeric($raw) ? (int) $raw : 60000);

        if ($value === 0) {
            return 0;
        }

        return max(5000, min(300000, $value));
    }

    public static function maxActiveDurationMs(): int
    {
        $raw = config('signals.integrations.browser.engagement.max_active_duration_ms', 60000);
        $configured = is_int($raw) ? $raw : (is_numeric($raw) ? (int) $raw : 60000);
        $heartbeat = self::heartbeatIntervalMs();

        return min(300000, max(60000, $configured, $heartbeat));
    }
}
