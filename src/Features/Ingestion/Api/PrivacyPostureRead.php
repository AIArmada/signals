<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

interface PrivacyPostureRead
{
    public function current(?string $propertyId = null): PrivacyPosture;
}
