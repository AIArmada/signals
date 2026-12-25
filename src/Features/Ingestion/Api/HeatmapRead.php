<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

interface HeatmapRead
{
    public function query(HeatmapQuery $query): HeatmapResult;

    /** @return list<HeatmapPageOption> */
    public function pages(string $propertyId): array;
}
