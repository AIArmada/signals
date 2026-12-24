<?php

declare(strict_types=1);

namespace AIArmada\Signals\Support\Http;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class EphemeralIdentifierGenerator
{
    public const string SALT_CACHE_PREFIX = 'signals:ephemeral-salt:';

    public function rotationHours(): int
    {
        $raw = config('signals.integrations.browser.identifiers.ephemeral_rotation_hours', 24);

        if (! is_int($raw) || $raw < 1 || $raw > 24) {
            return 24;
        }

        return $raw;
    }

    public function currentBucket(?CarbonImmutable $now = null): string
    {
        $now = ($now ?? CarbonImmutable::now())->utc();
        $hours = $this->rotationHours();

        return (string) intdiv($now->getTimestamp(), $hours * 3600);
    }

    /**
     * @return array{visitor_id: string|null, session_id: string|null, session_started_at: string}
     */
    public function derive(string $propertyId, string $clientIp, string $userAgent, ?CarbonImmutable $now = null): array
    {
        $now = ($now ?? CarbonImmutable::now())->utc();
        $bucket = $this->currentBucket($now);
        $salt = $this->saltForBucket($bucket, $now);

        if ($salt === null) {
            return [
                'visitor_id' => null,
                'session_id' => null,
                'session_started_at' => $now->toIso8601String(),
            ];
        }

        $visitorId = 'sige_' . mb_substr(
            hash_hmac('sha256', "{$propertyId}|{$clientIp}|{$userAgent}|{$bucket}", $salt),
            0,
            26,
        );
        $sessionWindow = $this->sessionWindow($now);
        $sessionId = 'siges_' . mb_substr(
            hash_hmac('sha256', "{$visitorId}|{$sessionWindow}", $salt),
            0,
            26,
        );

        return [
            'visitor_id' => $visitorId,
            'session_id' => $sessionId,
            'session_started_at' => $now->toIso8601String(),
        ];
    }

    private function sessionWindow(CarbonImmutable $now): int
    {
        $raw = config(
            'signals.integrations.browser.identifiers.session_cookie_ttl_seconds',
            (int) config('signals.defaults.session_duration_seconds', 1_800),
        );
        $seconds = is_int($raw) && $raw >= 60 ? $raw : 1_800;

        return intdiv($now->getTimestamp(), $seconds);
    }

    private function saltForBucket(string $bucket, CarbonImmutable $now): ?string
    {
        $key = self::SALT_CACHE_PREFIX . $bucket;
        $ttl = $now->addHours($this->rotationHours() + 1);

        try {
            $existing = Cache::get($key);

            if (is_string($existing) && $existing !== '') {
                return $existing;
            }

            $candidate = bin2hex(random_bytes(32));
            Cache::add($key, $candidate, $ttl);

            $resolved = Cache::get($key);

            return is_string($resolved) && $resolved !== '' ? $resolved : null;
        } catch (Throwable) {
            return null;
        }
    }
}
