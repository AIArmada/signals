<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Api;

use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use Illuminate\Database\Eloquent\Model;

interface ReportExportRequest
{
    public function run(AnalyticsQuery $query, string $format, Model $requester, ?string $channel = null, ?string $destination = null): string;
}
