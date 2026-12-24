<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\EntryPoints\Console;

use AIArmada\CommerceSupport\Support\OwnerBatchRunner;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Actions\ProcessSignalProjections;
use AIArmada\Signals\Features\Reporting\Models\SignalProjectionWork;
use AIArmada\Signals\Support\ResolvesOwnerCount;
use Illuminate\Console\Command;

final class ProcessSignalProjectionsCommand extends Command
{
    use ResolvesOwnerCount;

    protected $signature = 'signals:process-projections {--limit=} {--shard=} {--max-seconds=}';

    protected $description = 'Refresh only UTC hour and property-local day buckets affected by newly ingested events';

    public function handle(ProcessSignalProjections $processor): int
    {
        $maxLimit = max(1, (int) config('signals.reporting.projections.max_limit', 20000));
        $limitOption = $this->option('limit');
        $limit = max(1, min($maxLimit, (int) ($limitOption === null || $limitOption === '' ? config('signals.reporting.projections.batch_limit', 5000) : $limitOption)));

        $shardOption = $this->option('shard');
        $shard = null;

        if ($shardOption !== null && $shardOption !== '') {
            $shardValue = (string) $shardOption;

            if (! ctype_digit($shardValue) || (int) $shardValue >= SignalProjectionWork::PROJECTION_SHARDS) {
                $this->error('Invalid --shard value; expected integer 0..' . (SignalProjectionWork::PROJECTION_SHARDS - 1) . '.');

                return self::FAILURE;
            }

            $shard = (int) $shardValue;
        }

        $maxSecondsOption = $this->option('max-seconds');
        $maxSeconds = max(0, (int) ($maxSecondsOption === null || $maxSecondsOption === '' ? config('signals.reporting.projections.max_seconds', 0) : $maxSecondsOption));
        $deadlineNs = $maxSeconds > 0 ? (int) hrtime(true) + ($maxSeconds * 1_000_000_000) : null;

        $runner = new OwnerBatchRunner(TrackedProperty::class, 'signals.owner');
        $ownerCount = $this->resolveOwnerCount();
        $totals = ['processed' => 0, 'days' => 0, 'hours' => 0];

        do {
            $processedThisPass = 0;
            $ownersRemaining = $ownerCount;

            $results = $runner->forEach(function () use ($processor, $limit, $shard, $deadlineNs, &$ownersRemaining): array {
                $sliceDeadlineNs = $this->ownerSliceDeadlineNs($deadlineNs, $ownersRemaining);
                $ownersRemaining = max(1, $ownersRemaining - 1);

                return $processor->run($limit, $shard, $sliceDeadlineNs);
            });

            foreach ($results as $counts) {
                if (! is_array($counts)) {
                    continue;
                }

                $processedThisPass += (int) ($counts['processed'] ?? 0);
                $totals['processed'] += (int) ($counts['processed'] ?? 0);
                $totals['days'] += (int) ($counts['days'] ?? 0);
                $totals['hours'] += (int) ($counts['hours'] ?? 0);
            }
        } while ($deadlineNs !== null && $processedThisPass > 0 && hrtime(true) < $deadlineNs);

        $this->line(json_encode($totals, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
