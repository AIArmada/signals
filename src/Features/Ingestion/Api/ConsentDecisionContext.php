<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

final readonly class ConsentDecisionContext
{
    public function __construct(
        public ?string $policyVersion = null,
        public ?string $method = null,
        public ?string $locale = null,
        public ?string $jurisdiction = null,
        public string $legalBasis = 'consent',
    ) {}
}
