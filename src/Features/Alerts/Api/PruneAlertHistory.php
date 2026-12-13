<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Alerts\Api;

use Carbon\CarbonImmutable;

interface PruneAlertHistory
{
    public function prune(?string $propertyId, CarbonImmutable $logsBefore, CarbonImmutable $deliveriesBefore, int $limit): int;
}
