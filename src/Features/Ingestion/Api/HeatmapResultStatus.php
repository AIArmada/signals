<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

enum HeatmapResultStatus: string
{
    case Ready = 'ready';
    case NoData = 'no_data';
    case Suppressed = 'suppressed';
    case BackgroundPending = 'background_pending';
    case BackgroundMissing = 'background_missing';
    case BackgroundFailed = 'background_failed';
    case VersionMismatch = 'version_mismatch';
    case OutsideRetention = 'outside_retention';
    case UnsupportedSegment = 'unsupported_segment';
}
