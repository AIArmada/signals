<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

use AIArmada\Signals\Contracts\ResolvedPrivacyPolicy;

interface ConsentRead
{
    public function policy(?string $propertyId = null): ResolvedPrivacyPolicy;

    public function revision(string $propertyId, ?string $token = null): ?string;

    public function allows(string $propertyId, SignalPurpose | string $purpose = SignalPurpose::Analytics): bool;

    /** @return list<string> */
    public function grantedPurposes(string $propertyId, ?string $token = null): array;

    public function reconsentRequired(string $propertyId, ?string $token = null): bool;
}
