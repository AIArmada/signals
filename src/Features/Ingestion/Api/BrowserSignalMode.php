<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

enum BrowserSignalMode: string
{
    case Ignore = 'ignore';
    case SuppressImplicit = 'suppress_implicit';
    case OverrideAll = 'override_all';
}
