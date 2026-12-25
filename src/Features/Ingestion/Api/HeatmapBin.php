<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

final readonly class HeatmapBin
{
    public function __construct(
        public int $x,
        public int $y,
        public int $size,
        public int $centerX,
        public int $centerY,
        public int $clicks,
        public int $actors,
        public ?int $rage,
        public ?int $dead,
    ) {}
}
