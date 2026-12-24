<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

enum IpTreatmentMode: string
{
    case Drop = 'drop';
    case Truncate = 'truncate';
    case KeyedHash = 'keyed_hash';
    case Raw = 'raw';
}
