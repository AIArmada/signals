<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Drivers;

use AIArmada\Signals\Features\Ingestion\Contracts\PageSnapshotStorage;
use Illuminate\Support\Facades\Storage;

final class LaravelPageSnapshotStorage implements PageSnapshotStorage
{
    public function put(string $disk, string $path, string $contents): bool
    {
        return (bool) Storage::disk($disk)->put($path, $contents);
    }

    public function get(string $disk, string $path): ?string
    {
        $contents = Storage::disk($disk)->get($path);

        return is_string($contents) ? $contents : null;
    }

    public function exists(string $disk, string $path): bool
    {
        return Storage::disk($disk)->exists($path);
    }

    public function delete(string $disk, string $path): bool
    {
        return Storage::disk($disk)->delete($path);
    }

    /** @return list<string> */
    public function files(string $disk, string $directory): array
    {
        return array_values(array_map('strval', Storage::disk($disk)->allFiles($directory)));
    }

    public function deleteDirectory(string $disk, string $directory): bool
    {
        return Storage::disk($disk)->deleteDirectory($directory);
    }
}
