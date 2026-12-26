<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

interface ReportDatasetRead
{
    /** @return array{rows: list<array{dimensions: array<string, string|null>, value: string|null}>, truncated: bool, currency: string|null} */
    public function read(string $type, ?string $reportId, AnalyticsQuery $query, bool $export): array;
}
