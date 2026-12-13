<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

interface IngestionHealthRead
{
    /** @return array<string, mixed> */
    public function snapshot(?string $propertyId = null): array;
}
