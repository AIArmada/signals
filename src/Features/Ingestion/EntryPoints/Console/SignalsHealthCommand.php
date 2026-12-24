<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\EntryPoints\Console;

use AIArmada\CommerceSupport\Support\OwnerBatchRunner;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Queries\ReadIngestionHealth;
use Illuminate\Console\Command;

final class SignalsHealthCommand extends Command
{
    protected $signature = 'signals:health
        {--property= : Scope to a tracked property UUID}';

    protected $description = 'Report owner-scoped ingestion, retention and projection freshness metrics';

    public function handle(ReadIngestionHealth $health): int
    {
        $property = $this->option('property');
        $rows = (new OwnerBatchRunner(TrackedProperty::class, 'signals.owner'))->forEach(
            fn (): array => $health->snapshot(is_string($property) && $property !== '' ? $property : null),
        );
        $this->line(json_encode($rows->all(), JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
