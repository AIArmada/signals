<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Alerts\Support;

use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\OwnerScopeKey;
use Illuminate\Support\Facades\Cache;

final class AlertEvaluationGate
{
    public static function increment(?string $ownerType, string | int | null $ownerId, string $trackedPropertyId): int
    {
        $key = self::generationKey($ownerType, $ownerId, $trackedPropertyId);
        Cache::add($key, 0);

        return (int) Cache::increment($key);
    }

    public static function current(?string $ownerType, string | int | null $ownerId, string $trackedPropertyId): int
    {
        return (int) Cache::get(self::generationKey($ownerType, $ownerId, $trackedPropertyId), 0);
    }

    public static function tryAcquire(?string $ownerType, string | int | null $ownerId, string $trackedPropertyId, string $token): bool
    {
        return (bool) Cache::lock(self::pendingKey($ownerType, $ownerId, $trackedPropertyId), 300, $token)->get();
    }

    public static function release(?string $ownerType, string | int | null $ownerId, string $trackedPropertyId, ?string $token): void
    {
        if ($token === null || $token === '') {
            return;
        }

        Cache::restoreLock(self::pendingKey($ownerType, $ownerId, $trackedPropertyId), $token)->release();
    }

    private static function generationKey(?string $ownerType, string | int | null $ownerId, string $trackedPropertyId): string
    {
        return OwnerCache::key(null, 'signals.alerts.gen.' . self::ownerScope($ownerType, $ownerId) . '.' . $trackedPropertyId);
    }

    private static function pendingKey(?string $ownerType, string | int | null $ownerId, string $trackedPropertyId): string
    {
        return OwnerCache::key(null, 'signals.alerts.pending.' . self::ownerScope($ownerType, $ownerId) . '.' . $trackedPropertyId);
    }

    private static function ownerScope(?string $ownerType, string | int | null $ownerId): string
    {
        if ($ownerType === null && $ownerId === null) {
            return OwnerScopeKey::GLOBAL;
        }

        if ($ownerType === null || $ownerId === null || $ownerType === '' || (is_string($ownerId) && $ownerId === '')) {
            return 'partial:' . hash('sha256', ($ownerType ?? '') . '|' . (string) ($ownerId ?? ''));
        }

        return OwnerScopeKey::forTypeAndId($ownerType, $ownerId);
    }
}
