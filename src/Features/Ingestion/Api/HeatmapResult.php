<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

final readonly class HeatmapResult
{
    /**
     * @param  list<HeatmapBin>  $bins
     * @param  list<HeatmapScrollBand>  $bands
     * @param  list<HeatmapElement>  $elements
     */
    public function __construct(
        public HeatmapResultStatus $status,
        public HeatmapType $type,
        public string $propertyId,
        public string $path,
        public string $pageVersion,
        public HeatmapViewport $viewport,
        public string $from,
        public string $until,
        public int $imageWidth,
        public int $imageHeight,
        public int $binSize,
        public array $bins = [],
        public ?int $scrollTotalViews = null,
        public ?int $scrollTotalActors = null,
        public array $bands = [],
        public array $elements = [],
        public int $elementTotal = 0,
        public int $elementPage = 1,
        public int $elementLimit = 25,
        public ?PageSnapshotDescriptor $snapshot = null,
        public int $cohortMinimum = 5,
        public int $samplingPercent = 20,
        public bool $partialCoverage = false,
    ) {}
}
