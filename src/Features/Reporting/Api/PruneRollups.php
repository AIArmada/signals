<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Api;

use Carbon\CarbonImmutable;

interface PruneRollups
{
    public function hasPendingBefore(string $propertyId, CarbonImmutable $boundary): bool;

    public function prune(string $propertyId, CarbonImmutable $cutoff, int $limit): int;
}
