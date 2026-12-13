<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

interface IdentityLinkAdministration
{
    public function link(string $propertyId, string $subject, string $consentToken, string $accountReference, string $anonymousId): string;
}
