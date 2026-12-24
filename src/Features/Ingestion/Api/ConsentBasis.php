<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

enum ConsentBasis: string
{
    case Consent = 'consent';
    case Anonymous = 'anonymous';
    case Exempt = 'exempt';
    case Anonymized = 'anonymized';
}
