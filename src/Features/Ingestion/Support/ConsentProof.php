<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Support;

final readonly class ConsentProof
{
    public function __construct(public string $consentId, public string $revision) {}
}
