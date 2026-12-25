<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Contracts;

interface PageSnapshotStorage
{
    public function put(string $disk, string $path, string $contents): bool;

    public function get(string $disk, string $path): ?string;

    public function exists(string $disk, string $path): bool;

    public function delete(string $disk, string $path): bool;

    /** @return list<string> */
    public function files(string $disk, string $directory): array;

    public function deleteDirectory(string $disk, string $directory): bool;
}
