<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\EntryPoints\Console;

use AIArmada\CommerceSupport\Support\OwnerBatchRunner;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Illuminate\Console\Command;

final class ProcessSignalInboxCommand extends Command
{
    protected $signature = 'signals:process-inbox {--limit=100} {--retry= : Requeue an explicitly selected quarantined receipt}';

    protected $description = 'Process durable Signals inbox receipts with bounded transactional claims';

    public function handle(ProcessSignalInbox $processor): int
    {
        $retry = $this->option('retry');

        if (is_string($retry) && $retry !== '') {
            $count = (new OwnerBatchRunner(TrackedProperty::class, 'signals.owner'))->run(fn (): int => $processor->requeue($retry));
            $this->line("Requeued {$count} receipt(s).");

            return $count === 1 ? self::SUCCESS : self::FAILURE;
        }

        $counts = (new OwnerBatchRunner(TrackedProperty::class, 'signals.owner'))->run(fn (): array => $processor->run((int) $this->option('limit')));
        $this->line(json_encode($counts, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
