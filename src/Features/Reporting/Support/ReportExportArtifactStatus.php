<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Support;

enum ReportExportArtifactStatus: string
{
    case Allocated = 'allocated';
    case Published = 'published';
    case CleanupPending = 'cleanup_pending';
    case CleanupProcessing = 'cleanup_processing';
    case Deleted = 'deleted';
}
