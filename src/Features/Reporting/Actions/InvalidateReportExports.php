<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Actions;

use AIArmada\Signals\Features\Reporting\Api\InvalidatePropertyExports;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExport;

final class InvalidateReportExports implements InvalidatePropertyExports
{
    public function invalidate(string $propertyId): void
    {
        SignalReportExport::query()->forOwner()->where('tracked_property_id', $propertyId)->delete();
    }
}
