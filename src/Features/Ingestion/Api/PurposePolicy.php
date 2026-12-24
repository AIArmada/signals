<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

enum PurposePolicy: string
{
    case Required = 'required';
    case Anonymous = 'anonymous';
    case Exempt = 'exempt';
    case Disabled = 'disabled';

    public function allowsWithoutCredential(): bool
    {
        return $this === self::Anonymous || $this === self::Exempt;
    }
}
