<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

enum CohortSuppressionScope: string
{
    case Sensitive = 'sensitive';
    case Exports = 'exports';
    case AllBreakdowns = 'all_breakdowns';
}
