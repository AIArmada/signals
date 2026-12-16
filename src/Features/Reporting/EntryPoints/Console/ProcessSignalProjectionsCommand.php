<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\EntryPoints\Console;

use AIArmada\CommerceSupport\Support\OwnerBatchRunner;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Actions\ProcessSignalProjections;
use Illuminate\Console\Command;

final class ProcessSignalProjectionsCommand extends Command
{
    protected $signature = 'signals:process-projections {--limit=1000}';

    protected $description = 'Refresh only UTC hour and property-local day buckets affected by newly ingested events';

    public function handle(ProcessSignalProjections $processor): int
    {
        $counts = (new OwnerBatchRunner(TrackedProperty::class, 'signals.owner'))->run(fn (): array => $processor->run((int) $this->option('limit')));
        $this->line(json_encode($counts, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
