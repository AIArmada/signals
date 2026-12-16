<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\EntryPoints\Console;

use AIArmada\CommerceSupport\Support\OwnerBatchRunner;
use AIArmada\Signals\Features\Reporting\Actions\ProcessReportExports;
use AIArmada\Signals\Features\Reporting\Actions\ProcessReportNotifications;
use AIArmada\Signals\Features\Reporting\Actions\ProcessReportSchedules;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExport;
use AIArmada\Signals\Features\Reporting\Models\SignalReportSchedule;
use Illuminate\Console\Command;

final class ProcessReportExportsCommand extends Command
{
    protected $signature = 'signals:process-report-exports {--limit=10}';

    protected $description = 'Generate bounded asynchronous analytics exports and retire expired exports';

    public function handle(ProcessReportExports $processor, ProcessReportSchedules $schedules, ProcessReportNotifications $notifications): int
    {
        $limit = (int) $this->option('limit');

        $counts = (new OwnerBatchRunner([SignalReportExport::class, SignalReportSchedule::class], 'signals.owner'))->run(
            fn (): array => [...$schedules->run($limit), ...$processor->run($limit), ...$notifications->run($limit)]
        );
        $this->line(json_encode($counts, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
