<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\EntryPoints\Console;

use AIArmada\CommerceSupport\Support\OwnerBatchRunner;
use AIArmada\Signals\Features\Ingestion\Actions\PruneSignalTelemetry;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Illuminate\Console\Command;

final class PruneSignalsCommand extends Command
{
    protected $signature = 'signals:prune {--batch=500}';

    protected $description = 'Prune expired Signals telemetry and history in bounded batches';

    public function handle(PruneSignalTelemetry $pruner): int
    {
        $limit = max(1, min(1000, (int) $this->option('batch')));
        $count = (new OwnerBatchRunner(TrackedProperty::class, 'signals.owner'))->run(fn (): int => $pruner->run($limit));
        $this->info("Pruned {$count} Signals records.");

        return self::SUCCESS;
    }
}
