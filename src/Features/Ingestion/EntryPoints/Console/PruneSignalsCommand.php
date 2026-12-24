<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\EntryPoints\Console;

use AIArmada\CommerceSupport\Support\OwnerBatchRunner;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Signals\Features\Ingestion\Actions\PruneSignalTelemetry;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Illuminate\Console\Command;

final class PruneSignalsCommand extends Command
{
    protected $signature = 'signals:prune
        {--batch= : Rows per batch (default: signals.retention.prune.batch_size)}
        {--max-seconds= : Wall-clock budget in seconds across owners (default: signals.retention.prune.max_seconds; 0 = unlimited)}
        {--max-batches=0 : Maximum batches in total across owners (0 = unlimited)}
        {--sleep-ms= : Pause between batches in milliseconds (default: signals.retention.prune.sleep_ms)}
        {--only= : Comma-separated stages: consents,inbox,identities,geo,ip,consent_audit,anonymize,events,sessions,rollups,alerts}
        {--json : Emit structured JSON summary}';

    protected $description = 'Drain expired Signals telemetry and history in bounded batches';

    public function handle(PruneSignalTelemetry $pruner): int
    {
        $configuredMax = config('signals.retention.prune.max_batch_size', 10000);
        $ceiling = is_int($configuredMax) && $configuredMax >= 1 ? $configuredMax : 10000;

        $configuredBatch = config('signals.retention.prune.batch_size', 1000);
        $batchOption = $this->option('batch');
        $batchSize = max(1, min($ceiling, (int) ($batchOption === null || $batchOption === '' ? $configuredBatch : $batchOption)));

        $maxSecondsOption = $this->option('max-seconds');
        $maxSeconds = max(0, (int) ($maxSecondsOption === null || $maxSecondsOption === '' ? config('signals.retention.prune.max_seconds', 0) : $maxSecondsOption));
        $maxBatches = max(0, (int) $this->option('max-batches'));
        $sleepOption = $this->option('sleep-ms');
        $sleepMs = max(0, (int) ($sleepOption === null || $sleepOption === '' ? config('signals.retention.prune.sleep_ms', 25) : $sleepOption));

        $onlyCsv = $this->option('only');
        $onlyStages = PruneSignalTelemetry::parseStages(is_string($onlyCsv) ? $onlyCsv : null);

        if ($onlyStages !== null) {
            $unknown = array_values(array_diff($onlyStages, PruneSignalTelemetry::STAGES));

            if ($unknown !== []) {
                $this->error('Unknown Signals prune stage(s): ' . implode(', ', $unknown));

                return self::FAILURE;
            }
        }

        $enabledStages = $onlyStages === null
            ? PruneSignalTelemetry::STAGES
            : array_values(array_filter(
                PruneSignalTelemetry::STAGES,
                static fn (string $stage): bool => in_array($stage, $onlyStages, true),
            ));

        $startedAt = (int) hrtime(true);
        $deadlineNs = $maxSeconds > 0 ? $startedAt + ($maxSeconds * 1_000_000_000) : null;
        $remainingBatches = $maxBatches;
        $ownersRemaining = $this->resolveOwnerCount();

        /** @var array<string, int> $counts */
        $counts = array_fill_keys($enabledStages, 0);
        $totalBatches = 0;
        $hasMore = false;

        $runner = new OwnerBatchRunner(TrackedProperty::class, 'signals.owner');

        $results = $runner->forEach(
            static function () use ($pruner, $batchSize, $deadlineNs, &$remainingBatches, &$ownersRemaining, $maxBatches, $sleepMs, $onlyStages): array {
                $sliceDeadlineNs = null;

                if ($deadlineNs !== null) {
                    $nowNs = (int) hrtime(true);
                    $remainingNs = $deadlineNs - $nowNs;
                    $sliceDeadlineNs = $remainingNs <= 0
                        ? $deadlineNs
                        : $nowNs + intdiv($remainingNs, max(1, $ownersRemaining));
                }

                $sliceBatches = 0;

                if ($maxBatches > 0) {
                    if ($remainingBatches <= 0) {
                        $ownersRemaining = max(1, $ownersRemaining - 1);

                        return ['counts' => [], 'total' => 0, 'batches' => 0, 'has_more' => true, 'elapsed_ms' => 0.0];
                    }

                    $sliceBatches = min(
                        $remainingBatches,
                        max(1, (int) ceil($remainingBatches / max(1, $ownersRemaining))),
                    );
                }

                $result = $pruner->run(
                    batchSize: $batchSize,
                    deadlineNs: $sliceDeadlineNs,
                    maxBatches: $sliceBatches,
                    sleepMs: $sleepMs,
                    onlyStages: $onlyStages,
                );

                if ($maxBatches > 0) {
                    $remainingBatches = max(0, $remainingBatches - $result['batches']);
                }

                $ownersRemaining = max(1, $ownersRemaining - 1);

                return $result;
            },
        );

        foreach ($results as $result) {
            if (! is_array($result)) {
                continue;
            }

            foreach (($result['counts'] ?? []) as $stage => $delta) {
                $counts[$stage] = ($counts[$stage] ?? 0) + (int) $delta;
            }

            $totalBatches += (int) ($result['batches'] ?? 0);
            $hasMore = $hasMore || (bool) ($result['has_more'] ?? false);
        }

        $totalPruned = array_sum($counts);
        $elapsedMs = round((hrtime(true) - $startedAt) / 1_000_000, 3);

        if ((bool) $this->option('json')) {
            $this->line(json_encode([
                'counts' => (object) $counts,
                'total' => $totalPruned,
                'batches' => $totalBatches,
                'has_more' => $hasMore,
                'elapsed_ms' => $elapsedMs,
            ], JSON_THROW_ON_ERROR));
        } else {
            $suffix = $hasMore ? ' (more remaining)' : '';
            $this->info("Pruned {$totalPruned} Signals records in {$totalBatches} batch(es){$suffix}.");
        }

        return self::SUCCESS;
    }

    private function resolveOwnerCount(): int
    {
        if (OwnerContext::isExplicitGlobal() || OwnerContext::resolve() !== null) {
            return 1;
        }

        if (! OwnerScopeConfigFactory::forModelClass(TrackedProperty::class)->enabled) {
            return 1;
        }

        $model = new TrackedProperty;
        $connection = $model->getConnection();

        $distinctOwners = $connection->table($model->getTable())
            ->select(['owner_type', 'owner_id'])
            ->distinct();

        return max(1, (int) $connection->query()
            ->fromSub($distinctOwners, 'signal_prune_owners')
            ->count());
    }
}
