<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Api;

interface InvalidatePropertyExports
{
    public function invalidate(string $propertyId): void;
}
