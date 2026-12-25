<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

interface PageSnapshotRead
{
    public function find(string $snapshotId): ?PageSnapshotDescriptor;

    public function forPage(string $propertyId, string $path, string $pageVersion, HeatmapViewport $viewport): ?PageSnapshotDescriptor;

    public function image(string $snapshotId): ?string;
}
