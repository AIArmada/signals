<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

interface ConsentRead
{
    public function revision(string $propertyId, ?string $token = null): ?string;

    public function allows(string $propertyId, string $purpose = 'analytics'): bool;
}
