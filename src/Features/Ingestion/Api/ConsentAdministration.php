<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

use Carbon\CarbonImmutable;

interface ConsentAdministration
{
    /** @param list<string> $purposes */
    public function grant(string $propertyId, string $subject, array $purposes, CarbonImmutable $expiresAt): string;

    public function withdraw(string $propertyId, string $subject): bool;

    public function withdrawSubject(string $subject): int;
}
