<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\EntryPoints\Console;

use AIArmada\CommerceSupport\Support\OwnerBatchRunner;
use AIArmada\Signals\Features\Ingestion\Actions\CleanUpPageSnapshots;
use AIArmada\Signals\Features\Ingestion\Models\SignalPageSnapshot;
use Illuminate\Console\Command;

final class CleanUpPageSnapshotsCommand extends Command
{
    protected $signature = 'signals:cleanup-page-snapshots {--limit=100}';

    protected $description = 'Delete retired Signals page snapshots and their private files';

    public function handle(CleanUpPageSnapshots $cleanup): int
    {
        $limit = max(1, min(500, (int) $this->option('limit')));
        $result = (new OwnerBatchRunner(SignalPageSnapshot::class))->run(fn (): array => $cleanup->run($limit));
        $this->line(json_encode($result, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
