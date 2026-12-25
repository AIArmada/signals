<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions;

use AIArmada\CommerceSupport\Persistence\OwnerFilesystem;
use AIArmada\CommerceSupport\Support\OwnerReference;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotStatus;
use AIArmada\Signals\Features\Ingestion\Contracts\PageSnapshotStorage;
use AIArmada\Signals\Features\Ingestion\Models\SignalPageSnapshot;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\HeatmapPagePolicy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Throwable;

final readonly class CleanUpPageSnapshots
{
    public function __construct(
        private PageSnapshotStorage $storage,
        private HeatmapPagePolicy $policy,
    ) {}

    /**
     * @return array{expired: int, deleted: int, retry: int, orphans: int}
     */
    public function run(int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        $now = CarbonImmutable::now();
        $connection = (new SignalPageSnapshot)->getConnection();
        $expired = 0;
        $deleted = 0;
        $retry = 0;
        $orphans = 0;

        $expired = $connection->transaction(function () use ($limit, $now): int {
            $rows = SignalPageSnapshot::query()->forOwner()
                ->where('status', PageSnapshotStatus::Ready)
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '<=', $now))
                ->orderBy('expires_at')->orderBy('id')->limit($limit)
                ->lock('FOR UPDATE SKIP LOCKED')->get();

            foreach ($rows as $row) {
                $row->beginDeletion($now);
                $row->save();
            }

            return $rows->count();
        });

        $orphans = $connection->transaction(function () use ($limit, $now): int {
            $snapshotTable = (new SignalPageSnapshot)->getTable();
            $propertyTable = (new TrackedProperty)->getTable();
            $staleSeconds = $this->policy->snapshotTimeoutSeconds() + 30;
            $missingProperty = static function (QueryBuilder $query) use ($propertyTable, $snapshotTable): void {
                $query->selectRaw('1')->from($propertyTable)
                    ->whereColumn($propertyTable . '.id', $snapshotTable . '.tracked_property_id');
            };
            $transitioned = 0;

            $rows = SignalPageSnapshot::query()->forOwner()
                ->whereIn('status', [PageSnapshotStatus::Pending, PageSnapshotStatus::Ready, PageSnapshotStatus::Failed])
                ->whereNotExists($missingProperty)
                ->orderBy('updated_at')->orderBy('id')->limit($limit)
                ->lock('FOR UPDATE SKIP LOCKED')->get();

            foreach ($rows as $row) {
                $row->beginDeletion($now);
                $row->save();
                $transitioned++;
            }

            $capturing = SignalPageSnapshot::query()->forOwner()
                ->where('status', PageSnapshotStatus::Capturing)
                ->whereNotNull('started_at')
                ->where('started_at', '<=', $now->subSeconds($staleSeconds))
                ->whereNotExists($missingProperty)
                ->orderBy('started_at')->orderBy('id')->limit($limit)
                ->lock('FOR UPDATE SKIP LOCKED')->get();

            foreach ($capturing as $row) {
                if (! $row->recoverStaleClaim($now, $staleSeconds)) {
                    continue;
                }

                $row->beginDeletion($now);
                $row->save();
                $transitioned++;
            }

            return $transitioned;
        });

        $deleting = SignalPageSnapshot::query()->forOwner()
            ->where('status', PageSnapshotStatus::Deleting)
            ->orderBy('updated_at')->orderBy('id')->limit($limit)
            ->get();

        foreach ($deleting as $snapshot) {
            $disk = is_string($snapshot->disk) && $snapshot->disk !== '' ? $snapshot->disk : $this->policy->snapshotDisk();

            try {
                $ownerReference = OwnerReference::fromTypeAndId($snapshot->owner_type, $snapshot->owner_id);
                $directory = OwnerFilesystem::path($ownerReference, 'signals/page-snapshots/' . $snapshot->getKey());
            } catch (Throwable) {
                $retry++;

                continue;
            }

            $paths = $this->storage->files($disk, $directory);

            if (is_string($snapshot->storage_path) && $snapshot->storage_path !== '') {
                $paths[] = $snapshot->storage_path;
            }

            $failed = false;

            foreach (array_values(array_unique($paths)) as $path) {
                try {
                    if ($this->storage->exists($disk, $path) && ! $this->storage->delete($disk, $path)) {
                        $failed = true;
                    }
                } catch (Throwable) {
                    $failed = true;
                }
            }

            try {
                $remaining = $this->storage->files($disk, $directory);

                if ($remaining !== []) {
                    $deletedDirectory = $this->storage->deleteDirectory($disk, $directory);
                    $remaining = $this->storage->files($disk, $directory);
                    $failed = ! $deletedDirectory || $remaining !== [];
                }
            } catch (Throwable) {
                $failed = true;
            }

            if ($failed) {
                $retry++;

                continue;
            }

            $removed = $connection->transaction(function () use ($snapshot): bool {
                $locked = SignalPageSnapshot::query()->forOwner()->whereKey($snapshot->getKey())
                    ->where('status', PageSnapshotStatus::Deleting)->lockForUpdate()->first();

                if (! $locked instanceof SignalPageSnapshot) {
                    return false;
                }

                return (bool) $locked->delete();
            });

            if ($removed) {
                $deleted++;
            } else {
                $retry++;
            }
        }

        $failedRows = SignalPageSnapshot::query()->forOwner()
            ->where('status', PageSnapshotStatus::Failed)
            ->whereNotNull('storage_path')
            ->orderBy('updated_at')->orderBy('id')->limit($limit)
            ->get(['id', 'disk', 'storage_path']);

        foreach ($failedRows as $failedRow) {
            $observedPath = $failedRow->storage_path;
            $observedDisk = is_string($failedRow->disk) && $failedRow->disk !== '' ? $failedRow->disk : $this->policy->snapshotDisk();

            try {
                $stillFailed = $connection->transaction(function () use ($failedRow, $observedPath, $observedDisk): bool {
                    $locked = SignalPageSnapshot::query()->forOwner()->whereKey($failedRow->getKey())
                        ->where('status', PageSnapshotStatus::Failed)->lockForUpdate()->first();

                    if (! $locked instanceof SignalPageSnapshot || $locked->storage_path !== $observedPath) {
                        return false;
                    }

                    $artifact = $locked->storedImageArtifact($this->policy->snapshotDisk());

                    return $artifact !== null && $artifact['disk'] === $observedDisk && $artifact['path'] === $observedPath;
                });

                if (! $stillFailed || ! is_string($observedPath) || $observedPath === '') {
                    continue;
                }

                try {
                    $removedFile = ! $this->storage->exists($observedDisk, $observedPath)
                        || $this->storage->delete($observedDisk, $observedPath);
                } catch (Throwable) {
                    $removedFile = false;
                }

                if (! $removedFile) {
                    $retry++;

                    continue;
                }

                $connection->transaction(function () use ($failedRow, $observedPath, $observedDisk): void {
                    $locked = SignalPageSnapshot::query()->forOwner()->whereKey($failedRow->getKey())
                        ->where('status', PageSnapshotStatus::Failed)->lockForUpdate()->first();

                    if (! $locked instanceof SignalPageSnapshot || $locked->storage_path !== $observedPath) {
                        return;
                    }

                    $artifact = $locked->storedImageArtifact($this->policy->snapshotDisk());

                    if ($artifact === null || $artifact['disk'] !== $observedDisk) {
                        return;
                    }

                    $locked->clearStoredImageMetadata();
                    $locked->save();
                });
            } catch (Throwable) {
                $retry++;

                continue;
            }
        }

        $ready = SignalPageSnapshot::query()->forOwner()
            ->where('status', PageSnapshotStatus::Ready)
            ->whereNotNull('storage_path')
            ->orderByDesc('updated_at')->orderBy('id')->limit($limit)
            ->get(['id', 'owner_type', 'owner_id', 'disk', 'storage_path']);

        foreach ($ready as $snapshot) {
            $observedPath = $snapshot->storage_path;
            $observedDisk = is_string($snapshot->disk) && $snapshot->disk !== '' ? $snapshot->disk : $this->policy->snapshotDisk();

            if (! is_string($observedPath) || $observedPath === '') {
                continue;
            }

            try {
                $ownerReference = OwnerReference::fromTypeAndId($snapshot->owner_type, $snapshot->owner_id);
                $directory = OwnerFilesystem::path($ownerReference, 'signals/page-snapshots/' . $snapshot->getKey());
            } catch (Throwable) {
                continue;
            }

            try {
                $orphanPaths = $this->storage->files($observedDisk, $directory);
            } catch (Throwable) {
                continue;
            }

            foreach (array_values(array_unique($orphanPaths)) as $path) {
                if ($path === $observedPath) {
                    continue;
                }

                try {
                    $stillReady = $connection->transaction(function () use ($snapshot, $observedPath, $observedDisk): bool {
                        $locked = SignalPageSnapshot::query()->forOwner()->whereKey($snapshot->getKey())->lockForUpdate()->first();

                        if (! $locked instanceof SignalPageSnapshot || $locked->status !== PageSnapshotStatus::Ready
                            || $locked->storage_path !== $observedPath) {
                            return false;
                        }

                        $artifact = $locked->storedImageArtifact($this->policy->snapshotDisk());

                        return $artifact !== null && $artifact['disk'] === $observedDisk && $artifact['path'] === $observedPath;
                    });
                } catch (Throwable) {
                    break;
                }

                if (! $stillReady) {
                    break;
                }

                try {
                    if ($this->storage->exists($observedDisk, $path) && $this->storage->delete($observedDisk, $path)) {
                        $orphans++;
                    }
                } catch (Throwable) {
                }
            }
        }

        return ['expired' => $expired, 'deleted' => $deleted, 'retry' => $retry, 'orphans' => $orphans];
    }

    public function expireProperty(TrackedProperty $property, CarbonImmutable $cutoff, int $limit = 500): int
    {
        $now = CarbonImmutable::now();
        $rows = SignalPageSnapshot::query()->forOwner()
            ->where('tracked_property_id', $property->id)
            ->whereIn('status', [PageSnapshotStatus::Pending, PageSnapshotStatus::Ready, PageSnapshotStatus::Failed])
            ->where(function ($query) use ($cutoff): void {
                $query->where(fn ($ready) => $ready->where('status', PageSnapshotStatus::Ready)
                    ->where(fn ($captured) => $captured->where(fn ($capturedAt) => $capturedAt->whereNotNull('captured_at')->where('captured_at', '<', $cutoff))
                        ->orWhere(fn ($requested) => $requested->whereNull('captured_at')->where('requested_at', '<', $cutoff))))
                    ->orWhere(fn ($pending) => $pending->whereIn('status', [PageSnapshotStatus::Pending, PageSnapshotStatus::Failed])->where('requested_at', '<', $cutoff));
            })
            ->orderBy('requested_at')->orderBy('id')->limit(max(1, $limit))
            ->lock('FOR UPDATE SKIP LOCKED')->get();

        foreach ($rows as $row) {
            $row->beginDeletion($now);
            $row->save();
        }

        return $rows->count();
    }

    public function scheduleForProperty(string $propertyId): int
    {
        $now = CarbonImmutable::now();
        $count = 0;

        SignalPageSnapshot::query()->forOwner()
            ->where('tracked_property_id', $propertyId)
            ->whereIn('status', [PageSnapshotStatus::Pending, PageSnapshotStatus::Ready, PageSnapshotStatus::Failed])
            ->orderBy('id')
            ->chunkById(100, function ($snapshots) use ($now, &$count): void {
                foreach ($snapshots as $snapshot) {
                    $snapshot->beginDeletion($now);
                    $snapshot->save();
                    $count++;
                }
            });

        return $count;
    }
}
