<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Queries;

use AIArmada\Signals\Features\Ingestion\Api\HeatmapViewport;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotDescriptor;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotRead;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotStatus;
use AIArmada\Signals\Features\Ingestion\Contracts\PageSnapshotStorage;
use AIArmada\Signals\Features\Ingestion\Models\SignalPageSnapshot;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class ReadPageSnapshots implements PageSnapshotRead
{
    public function __construct(private PageSnapshotStorage $storage) {}

    public function find(string $snapshotId): ?PageSnapshotDescriptor
    {
        if (! Str::isUuid($snapshotId)) {
            return null;
        }

        $snapshot = SignalPageSnapshot::query()->forOwner()->whereKey($snapshotId)->first();

        return $snapshot instanceof SignalPageSnapshot ? $this->descriptor($snapshot) : null;
    }

    public function forPage(string $propertyId, string $path, string $pageVersion, HeatmapViewport $viewport): ?PageSnapshotDescriptor
    {
        $snapshot = SignalPageSnapshot::query()->forOwner()
            ->where('tracked_property_id', $propertyId)
            ->where('path', $path)
            ->where('page_version', $pageVersion)
            ->where('viewport_bucket', $viewport->value)
            ->first();

        return $snapshot instanceof SignalPageSnapshot ? $this->descriptor($snapshot) : null;
    }

    public function image(string $snapshotId): ?string
    {
        $snapshot = Str::isUuid($snapshotId)
            ? SignalPageSnapshot::query()->forOwner()->whereKey($snapshotId)->first()
            : null;

        if (! $snapshot instanceof SignalPageSnapshot || $snapshot->status !== PageSnapshotStatus::Ready || $snapshot->isExpired()) {
            return null;
        }

        if (! is_string($snapshot->disk) || ! is_string($snapshot->storage_path) || $snapshot->storage_path === '') {
            return null;
        }

        $contents = $this->storage->get($snapshot->disk, $snapshot->storage_path);

        if (! is_string($contents) || $contents === '') {
            return null;
        }

        if (is_string($snapshot->checksum) && $snapshot->checksum !== '' && ! hash_equals($snapshot->checksum, hash('sha256', $contents))) {
            return null;
        }

        if ($snapshot->size_bytes !== null && mb_strlen($contents, '8bit') !== (int) $snapshot->size_bytes) {
            return null;
        }

        return $contents;
    }

    private function descriptor(SignalPageSnapshot $snapshot): PageSnapshotDescriptor
    {
        $viewport = HeatmapViewport::tryFrom((string) $snapshot->viewport_bucket);

        if (! $viewport instanceof HeatmapViewport) {
            throw new InvalidArgumentException('Page snapshot has an invalid viewport bucket.');
        }

        return new PageSnapshotDescriptor(
            id: (string) $snapshot->getKey(),
            propertyId: (string) $snapshot->tracked_property_id,
            path: (string) $snapshot->path,
            pageVersion: (string) $snapshot->page_version,
            viewport: $viewport,
            status: $snapshot->status,
            viewportWidth: (int) $snapshot->viewport_width,
            viewportHeight: (int) $snapshot->viewport_height,
            documentWidth: $snapshot->document_width === null ? null : (int) $snapshot->document_width,
            documentHeight: $snapshot->document_height === null ? null : (int) $snapshot->document_height,
            imageWidth: $snapshot->image_width === null ? null : (int) $snapshot->image_width,
            imageHeight: $snapshot->image_height === null ? null : (int) $snapshot->image_height,
            elementBounds: $this->bounds($snapshot->element_bounds),
            requestedAt: CarbonImmutable::parse((string) $snapshot->requested_at)->utc(),
            startedAt: $snapshot->started_at === null ? null : CarbonImmutable::parse((string) $snapshot->started_at)->utc(),
            capturedAt: $snapshot->captured_at === null ? null : CarbonImmutable::parse((string) $snapshot->captured_at)->utc(),
            failedAt: $snapshot->failed_at === null ? null : CarbonImmutable::parse((string) $snapshot->failed_at)->utc(),
            expiresAt: $snapshot->expires_at === null ? null : CarbonImmutable::parse((string) $snapshot->expires_at)->utc(),
            attempts: (int) $snapshot->attempts,
            failureCode: $snapshot->failure_code,
        );
    }

    /**
     * @return array<string, array{x: int, y: int, width: int, height: int}>
     */
    private function bounds(mixed $bounds): array
    {
        if (! is_array($bounds)) {
            return [];
        }

        $normalized = [];

        foreach ($bounds as $key => $rect) {
            if (! is_array($rect)) {
                continue;
            }

            $normalizedKey = (string) $key;

            $x = $rect['x'] ?? null;
            $y = $rect['y'] ?? null;
            $width = $rect['width'] ?? null;
            $height = $rect['height'] ?? null;

            if (! is_int($x) || ! is_int($y) || ! is_int($width) || ! is_int($height) || $x < 0 || $y < 0 || $width < 1 || $height < 1) {
                continue;
            }

            $normalized[$normalizedKey] = ['x' => $x, 'y' => $y, 'width' => $width, 'height' => $height];
        }

        return $normalized;
    }
}
