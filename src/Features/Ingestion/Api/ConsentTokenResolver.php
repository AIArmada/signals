<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

interface ConsentTokenResolver
{
    /** @param array<string, mixed> $payload */
    public function resolve(string $propertyId, array $payload): ?string;
}
