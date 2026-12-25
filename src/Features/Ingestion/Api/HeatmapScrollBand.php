<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

final readonly class HeatmapScrollBand
{
    public function __construct(
        public int $startBp,
        public int $endBp,
        public ?int $views,
        public ?int $actors,
        public ?float $reachPercent,
        public bool $suppressed,
    ) {}
}
