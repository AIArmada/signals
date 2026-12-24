<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

enum BrowserIdentifierStrategy: string
{
    case Cookie = 'cookie';
    case EphemeralHash = 'ephemeral_hash';
    case Stateless = 'stateless';
}
