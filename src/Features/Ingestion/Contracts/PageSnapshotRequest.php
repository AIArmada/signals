<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Contracts;

use AIArmada\Signals\Features\Ingestion\Api\HeatmapViewport;
use InvalidArgumentException;

final readonly class PageSnapshotRequest
{
    public function __construct(
        public string $origin,
        public string $url,
        public string $path,
        public string $pageVersion,
        public HeatmapViewport $viewport,
        public int $viewportWidth,
        public int $viewportHeight,
        public string $outputPath,
        public int $timeoutSeconds,
        public int $maxBytes,
    ) {
        if ($viewportWidth < 1 || $viewportWidth > 8192 || $viewportHeight < 1 || $viewportHeight > 8192) {
            throw new InvalidArgumentException('Page snapshot viewport dimensions are invalid.');
        }

        if ($outputPath === '' || ! str_starts_with($outputPath, '/')) {
            throw new InvalidArgumentException('Page snapshot output path must be absolute.');
        }

        if ($timeoutSeconds < 5 || $timeoutSeconds > 120 || $maxBytes < 1024 || $maxBytes > 8388608) {
            throw new InvalidArgumentException('Page snapshot limits are invalid.');
        }
    }
}
