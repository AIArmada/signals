<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions;

use AIArmada\CommerceSupport\Persistence\OwnerFilesystem;
use AIArmada\CommerceSupport\Support\OwnerReference;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapViewport;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotStatus;
use AIArmada\Signals\Features\Ingestion\Contracts\PageSnapshotRenderer;
use AIArmada\Signals\Features\Ingestion\Contracts\PageSnapshotRequest;
use AIArmada\Signals\Features\Ingestion\Contracts\PageSnapshotStorage;
use AIArmada\Signals\Features\Ingestion\Models\SignalPageSnapshot;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\HeatmapPagePolicy;
use AIArmada\Signals\Features\Ingestion\Support\PageSnapshotValidator;
use AIArmada\Signals\Support\RetentionPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final readonly class CapturePageSnapshot
{
    public function __construct(
        private PageSnapshotRenderer $renderer,
        private PageSnapshotStorage $storage,
        private HeatmapPagePolicy $policy,
    ) {}

    public function handle(string $snapshotId): bool
    {
        if (! Str::isUuid($snapshotId)) {
            throw new InvalidArgumentException('Invalid page snapshot identifier.');
        }

        $now = CarbonImmutable::now();
        $claimToken = $this->claim($snapshotId, $now);

        if ($claimToken === null) {
            return false;
        }

        $snapshot = SignalPageSnapshot::query()->forOwner()->whereKey($snapshotId)->first();

        if (! $snapshot instanceof SignalPageSnapshot) {
            return true;
        }

        $property = TrackedProperty::query()->forOwner()->whereKey($snapshot->tracked_property_id)->first();

        if (! $property instanceof TrackedProperty || ! $property->is_active || ($property->type ?? 'website') !== 'website'
            || $property->owner_type !== $snapshot->owner_type
            || ($property->owner_id === null ? null : (string) $property->owner_id) !== ($snapshot->owner_id === null ? null : (string) $snapshot->owner_id)) {
            $this->finishFailure($snapshotId, $claimToken, 'property_unavailable', $now);

            return true;
        }

        try {
            $entry = $this->policy->assertApproved($property, (string) $snapshot->path, (string) $snapshot->page_version);
        } catch (InvalidArgumentException) {
            $this->finishFailure($snapshotId, $claimToken, 'policy_unavailable', $now);

            return true;
        }

        $viewport = HeatmapViewport::tryFrom((string) $snapshot->viewport_bucket);

        if (! $viewport instanceof HeatmapViewport) {
            $this->finishFailure($snapshotId, $claimToken, 'invalid_viewport', $now);

            return true;
        }

        $outputPath = mb_rtrim(sys_get_temp_dir(), '/') . '/signals-snapshot-' . bin2hex(random_bytes(16)) . '.png';
        $storedObject = null;

        try {
            $request = new PageSnapshotRequest(
                origin: $entry['origin'],
                url: $entry['origin'] . (string) $snapshot->path,
                path: (string) $snapshot->path,
                pageVersion: (string) $snapshot->page_version,
                viewport: $viewport,
                viewportWidth: $viewport->canonicalWidth(),
                viewportHeight: $viewport->canonicalHeight(),
                outputPath: $outputPath,
                timeoutSeconds: $this->policy->snapshotTimeoutSeconds(),
                maxBytes: $this->policy->snapshotMaxBytes(),
            );
            $rendered = $this->renderer->render($request);
            $png = PageSnapshotValidator::assertPng($rendered->contents, $request->maxBytes);

            if ($rendered->width !== $png['width'] || $rendered->height !== $png['height']
                || $rendered->checksum !== $png['checksum'] || $rendered->sizeBytes !== $png['size_bytes']) {
                throw new RuntimeException('Page snapshot renderer metadata does not match its image.');
            }

            $bounds = PageSnapshotValidator::assertElementBounds($rendered->elementBounds, $png['width'], $png['height']);
            $documentWidth = max($rendered->documentWidth, $png['width']);
            $documentHeight = max($rendered->documentHeight, $png['height']);

            if ($documentWidth > PageSnapshotValidator::MAX_WIDTH || $documentHeight > PageSnapshotValidator::MAX_HEIGHT
                || $documentWidth * $documentHeight > PageSnapshotValidator::MAX_PIXEL_AREA) {
                throw new RuntimeException('Page snapshot document dimensions are out of bounds.');
            }

            $ownerReference = OwnerReference::fromTypeAndId($snapshot->owner_type, $snapshot->owner_id);
            $captureId = (string) Str::uuid();
            $relativePath = 'signals/page-snapshots/' . $snapshot->getKey() . '/' . $captureId . '.png';
            $storagePath = OwnerFilesystem::path($ownerReference, $relativePath);
            $disk = $this->policy->snapshotDisk();
            $stored = $this->storage->put($disk, $storagePath, $png['contents']);

            if (! $stored || ! $this->storage->exists($disk, $storagePath)) {
                throw new RuntimeException('Page snapshot storage write failed.');
            }

            $storedObject = ['disk' => $disk, 'path' => $storagePath];
            $readBack = $this->storage->get($disk, $storagePath);

            if (! is_string($readBack) || ! hash_equals($png['checksum'], hash('sha256', $readBack))) {
                $this->storage->delete($disk, $storagePath);
                $storedObject = null;

                throw new RuntimeException('Page snapshot storage verification failed.');
            }

            $published = $this->publish($snapshotId, $claimToken, $disk, $storagePath, $png, $documentWidth, $documentHeight, $bounds, $now);

            if (! $published) {
                $this->storage->delete($disk, $storagePath);
                $storedObject = null;
            } else {
                $storedObject = null;
            }
        } catch (Throwable $exception) {
            if (is_array($storedObject)) {
                try {
                    $this->storage->delete($storedObject['disk'], $storedObject['path']);
                } catch (Throwable) {
                }
            }

            $this->recordFailure($snapshotId, $claimToken, $this->failureCode($exception), $now);

            throw new RuntimeException('Page snapshot capture failed.', previous: $exception);
        } finally {
            if (file_exists($outputPath)) {
                @unlink($outputPath);
            }
        }

        return true;
    }

    private function claim(string $snapshotId, CarbonImmutable $now): ?string
    {
        $model = new SignalPageSnapshot;

        return $model->getConnection()->transaction(function () use ($snapshotId, $now): ?string {
            $snapshot = SignalPageSnapshot::query()->forOwner()->whereKey($snapshotId)->lockForUpdate()->first();

            if (! $snapshot instanceof SignalPageSnapshot) {
                return null;
            }

            if ($snapshot->status === PageSnapshotStatus::Capturing) {
                if (! $snapshot->recoverStaleClaim($now, $this->policy->snapshotTimeoutSeconds() + 30)) {
                    return null;
                }

                if ($snapshot->attempts >= SignalPageSnapshot::MAX_ATTEMPTS) {
                    $this->clearTerminalArtifact($snapshot);
                }

                $snapshot->save();
            }

            if ($snapshot->status !== PageSnapshotStatus::Pending) {
                return null;
            }

            if ($snapshot->attempts >= SignalPageSnapshot::MAX_ATTEMPTS) {
                throw new RuntimeException('Page snapshot capture attempts are exhausted.');
            }

            $token = $snapshot->claim($now);
            $snapshot->save();

            return $token;
        });
    }

    /**
     * @param  array{contents: string, width: int, height: int, checksum: string, size_bytes: int}  $png
     * @param  array<string, array{x: int, y: int, width: int, height: int}>  $bounds
     */
    private function publish(
        string $snapshotId,
        string $claimToken,
        string $disk,
        string $storagePath,
        array $png,
        int $documentWidth,
        int $documentHeight,
        array $bounds,
        CarbonImmutable $now,
    ): bool {
        $model = new SignalPageSnapshot;
        $superseded = null;

        $published = $model->getConnection()->transaction(function () use ($snapshotId, $claimToken, $disk, $storagePath, $png, $documentWidth, $documentHeight, $bounds, $now, &$superseded): bool {
            $snapshot = SignalPageSnapshot::query()->forOwner()->whereKey($snapshotId)->lockForUpdate()->first();

            if (! $snapshot instanceof SignalPageSnapshot || $snapshot->status !== PageSnapshotStatus::Capturing
                || $snapshot->claim_token === null || ! hash_equals($snapshot->claim_token, $claimToken)) {
                return false;
            }

            $liveProperty = TrackedProperty::query()->forOwner()->whereKey($snapshot->tracked_property_id)->lockForUpdate()->first();

            if (! $liveProperty instanceof TrackedProperty || ! $liveProperty->is_active || ($liveProperty->type ?? 'website') !== 'website'
                || $liveProperty->owner_type !== $snapshot->owner_type
                || ($liveProperty->owner_id === null ? null : (string) $liveProperty->owner_id) !== ($snapshot->owner_id === null ? null : (string) $snapshot->owner_id)) {
                $this->failTerminal($snapshot, $claimToken, 'property_unavailable', $now);
                $snapshot->save();

                return false;
            }

            try {
                $this->policy->assertApproved($liveProperty, (string) $snapshot->path, (string) $snapshot->page_version);
            } catch (InvalidArgumentException) {
                $this->failTerminal($snapshot, $claimToken, 'policy_unavailable', $now);
                $snapshot->save();

                return false;
            }

            $retentionDays = RetentionPolicy::days(
                'page_snapshots',
                $snapshot->owner_type,
                $snapshot->owner_id === null ? null : (string) $snapshot->owner_id,
                is_array($liveProperty->settings) ? $liveProperty->settings : null,
            );
            $superseded = ['disk' => $snapshot->disk, 'path' => $snapshot->storage_path];
            $published = $snapshot->publish($claimToken, [
                'disk' => $disk,
                'storage_path' => $storagePath,
                'checksum' => $png['checksum'],
                'size_bytes' => $png['size_bytes'],
                'image_width' => $png['width'],
                'image_height' => $png['height'],
                'document_width' => $documentWidth,
                'document_height' => $documentHeight,
                'element_bounds' => $bounds,
            ], $retentionDays, $now);

            if (! $published) {
                return false;
            }

            $snapshot->save();

            return true;
        });

        if ($published) {
            $oldDisk = $superseded['disk'] ?? null;
            $oldPath = $superseded['path'] ?? null;

            if (is_string($oldPath) && $oldPath !== '' && $oldPath !== $storagePath) {
                try {
                    $this->storage->delete(is_string($oldDisk) && $oldDisk !== '' ? $oldDisk : $disk, $oldPath);
                } catch (Throwable) {
                }
            }
        }

        return $published;
    }

    private function recordFailure(string $snapshotId, string $claimToken, string $failureCode, CarbonImmutable $now): void
    {
        $model = new SignalPageSnapshot;

        $model->getConnection()->transaction(function () use ($snapshotId, $claimToken, $failureCode, $now): void {
            $snapshot = SignalPageSnapshot::query()->forOwner()->whereKey($snapshotId)->lockForUpdate()->first();

            if (! $snapshot instanceof SignalPageSnapshot || $snapshot->status !== PageSnapshotStatus::Capturing
                || $snapshot->claim_token === null || ! hash_equals($snapshot->claim_token, $claimToken)) {
                return;
            }

            if ($snapshot->attempts < SignalPageSnapshot::MAX_ATTEMPTS) {
                $snapshot->requeue($claimToken);
            } else {
                $this->failTerminal($snapshot, $claimToken, $failureCode, $now);
            }

            $snapshot->save();
        });
    }

    private function finishFailure(string $snapshotId, string $claimToken, string $failureCode, CarbonImmutable $now): void
    {
        $model = new SignalPageSnapshot;

        $model->getConnection()->transaction(function () use ($snapshotId, $claimToken, $failureCode, $now): void {
            $snapshot = SignalPageSnapshot::query()->forOwner()->whereKey($snapshotId)->lockForUpdate()->first();

            if ($snapshot instanceof SignalPageSnapshot && $snapshot->status === PageSnapshotStatus::Capturing
                && $snapshot->claim_token !== null && hash_equals($snapshot->claim_token, $claimToken)) {
                $this->failTerminal($snapshot, $claimToken, $failureCode, $now);
                $snapshot->save();
            }
        });
    }

    private function failTerminal(SignalPageSnapshot $snapshot, string $claimToken, string $failureCode, CarbonImmutable $now): void
    {
        $this->clearTerminalArtifact($snapshot);
        $snapshot->fail($claimToken, $failureCode, $now);
    }

    private function clearTerminalArtifact(SignalPageSnapshot $snapshot): void
    {
        $artifact = $snapshot->storedImageArtifact($this->policy->snapshotDisk());

        if ($artifact !== null && $this->deleteStoredArtifact($artifact)) {
            $snapshot->clearStoredImageMetadata();
        }
    }

    /**
     * @param  array{disk: string, path: string}  $artifact
     */
    private function deleteStoredArtifact(array $artifact): bool
    {
        try {
            return ! $this->storage->exists($artifact['disk'], $artifact['path'])
                || $this->storage->delete($artifact['disk'], $artifact['path']);
        } catch (Throwable) {
            return false;
        }
    }

    private function failureCode(Throwable $exception): string
    {
        for ($current = $exception; $current instanceof Throwable; $current = $current->getPrevious()) {
            if (preg_match('/\bsnapshot_[a-z0-9_]+\b/', $current->getMessage(), $matches) === 1) {
                return mb_substr($matches[0], 0, 64);
            }
        }

        return 'capture_failed';
    }
}
