<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

final readonly class HeatmapPageOption
{
    public function __construct(
        public string $propertyId,
        public string $propertyName,
        public string $path,
        public string $pageVersion,
        public bool $approved = true,
        public bool $observed = false,
    ) {}
}
