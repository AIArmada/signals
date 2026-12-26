<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

use Carbon\CarbonImmutable;

interface FirstPathVisitRead
{
    public function firstVisitedAt(string $trackedPropertyId, string $path, ?string $eventName = null): ?CarbonImmutable;
}
