<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\EntryPoints\Console;

use AIArmada\Signals\Features\Reporting\Actions\CleanupReportExportArtifacts;
use Illuminate\Console\Command;

final class CleanupReportExportArtifactsCommand extends Command
{
    protected $signature = 'signals:cleanup-report-export-artifacts {--limit=100} {--health}';

    protected $description = 'Physically delete retired report export artifacts and prune tombstones';

    public function handle(CleanupReportExportArtifacts $cleanup): int
    {
        $result = $this->option('health')
            ? $cleanup->health()
            : $cleanup->run((int) $this->option('limit'));

        $this->line(json_encode($result, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
