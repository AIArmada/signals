<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

use Carbon\CarbonImmutable;

interface ConsentAdministration
{
    /** @param list<SignalPurpose|string> $purposes */
    public function grant(string $propertyId, string $subject, array $purposes, CarbonImmutable $expiresAt, ?ConsentDecisionContext $context = null): string;

    public function reject(string $propertyId, string $subject, ?ConsentDecisionContext $context = null): void;

    public function withdraw(string $propertyId, string $subject, ?ConsentDecisionContext $context = null): bool;

    public function withdrawSubject(string $subject, ?ConsentDecisionContext $context = null): int;
}
