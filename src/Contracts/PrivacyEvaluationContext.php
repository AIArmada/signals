<?php

declare(strict_types=1);

namespace AIArmada\Signals\Contracts;

final readonly class PrivacyEvaluationContext
{
    public function __construct(
        public ?string $propertyId = null,
        public bool $gpcActive = false,
        public bool $dntActive = false,
        public ?string $host = null,
        public ?string $path = null,
        public ?string $locale = null,
        public ?string $countryCode = null,
    ) {}
}
