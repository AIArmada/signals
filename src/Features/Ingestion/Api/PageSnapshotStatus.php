<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

enum PageSnapshotStatus: string
{
    case Pending = 'pending';
    case Capturing = 'capturing';
    case Ready = 'ready';
    case Failed = 'failed';
    case Deleting = 'deleting';
}
