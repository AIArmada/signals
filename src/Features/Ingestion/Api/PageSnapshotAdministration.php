<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

interface PageSnapshotAdministration
{
    public function request(string $propertyId, string $path, string $pageVersion, HeatmapViewport $viewport, bool $force = false): PageSnapshotDescriptor;

    public function retry(string $snapshotId): PageSnapshotDescriptor;
}
