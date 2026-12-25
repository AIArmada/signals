<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

final readonly class HeatmapElement
{
    public function __construct(
        public string $key,
        public int $x,
        public int $y,
        public int $width,
        public int $height,
        public int $clicks,
        public int $actors,
        public ?int $rage,
        public ?int $dead,
        public float $share,
    ) {}
}
