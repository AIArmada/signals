<?php

declare(strict_types=1);

namespace AIArmada\Signals\Drivers;

use DeviceDetector\Cache\CacheInterface;
use Illuminate\Contracts\Cache\Repository;

final class LaravelDeviceDetectorCache implements CacheInterface
{
    private const string PREFIX = 'signals:dd:';

    private const int DEFAULT_TTL = 86400;

    public function __construct(private readonly Repository $store) {}

    public function fetch(string $id): mixed
    {
        return $this->store->get(self::PREFIX . $id, false);
    }

    public function contains(string $id): bool
    {
        return $this->store->has(self::PREFIX . $id);
    }

    public function save(string $id, $data, int $lifeTime = 0): bool
    {
        return $this->store->put(self::PREFIX . $id, $data, $lifeTime > 0 ? $lifeTime : self::DEFAULT_TTL);
    }

    public function delete(string $id): bool
    {
        return $this->store->forget(self::PREFIX . $id);
    }

    public function flushAll(): bool
    {
        return false;
    }
}
