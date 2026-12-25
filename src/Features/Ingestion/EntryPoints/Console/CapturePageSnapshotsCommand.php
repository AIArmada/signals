<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\EntryPoints\Console;

use AIArmada\CommerceSupport\Support\OwnerBatchRunner;
use AIArmada\Signals\Features\Ingestion\Actions\RequestPageSnapshot;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapViewport;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotStatus;
use AIArmada\Signals\Features\Ingestion\EntryPoints\Jobs\CapturePageSnapshotJob;
use AIArmada\Signals\Features\Ingestion\Models\SignalPageSnapshot;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\HeatmapPagePolicy;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final class CapturePageSnapshotsCommand extends Command
{
    protected $signature = 'signals:capture-page-snapshots {--limit=50}';

    protected $description = 'Request and refresh approved Signals page snapshot captures';

    public function handle(HeatmapPagePolicy $policy, RequestPageSnapshot $requests): int
    {
        $limit = max(1, min(200, (int) $this->option('limit')));
        $result = (new OwnerBatchRunner(TrackedProperty::class, 'signals.owner'))->run(fn (): array => $this->captureForOwner($policy, $requests, $limit));
        $this->line(json_encode($result, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }

    /**
     * @return array{requested: int, dispatched_pending: int}
     */
    private function captureForOwner(HeatmapPagePolicy $policy, RequestPageSnapshot $requests, int $limit): array
    {
        if (! $policy->isEnabled()) {
            return ['requested' => 0, 'dispatched_pending' => 0];
        }

        $requested = 0;

        foreach ($this->rotatedEntries($policy) as $entry) {
            if ($requested >= $limit) {
                break;
            }

            $propertyQuery = TrackedProperty::query()->forOwner()
                ->where('is_active', true)
                ->where('type', 'website');
            $property = Str::isUuid($entry['property'])
                ? $propertyQuery->whereKey($entry['property'])->first()
                : $propertyQuery->where('slug', $entry['property'])->first();

            if (! $property instanceof TrackedProperty) {
                continue;
            }

            foreach (HeatmapViewport::cases() as $viewport) {
                if ($requested >= $limit) {
                    break;
                }

                try {
                    $result = $requests->requestWithStatus($property->id, $entry['path'], $entry['page_version'], $viewport);

                    if ($result['dispatched']) {
                        $requested++;
                    }
                } catch (InvalidArgumentException) {
                } catch (RuntimeException $exception) {
                    if ($exception->getMessage() !== 'Page snapshot is pending deletion.') {
                        throw $exception;
                    }
                }
            }
        }

        $dispatched = 0;
        $remaining = $limit - $requested;

        if ($remaining > 0) {
            $now = CarbonImmutable::now();
            $pending = SignalPageSnapshot::query()->forOwner()
                ->where('status', PageSnapshotStatus::Pending)
                ->orderBy('updated_at')->orderBy('id')->limit($remaining)->get();

            foreach ($pending as $snapshot) {
                $delay = $snapshot->attempts >= 2 ? 120 : 30;
                $updatedAt = $snapshot->updated_at;

                if ($updatedAt->greaterThan($now->subSeconds($delay))) {
                    continue;
                }

                CapturePageSnapshotJob::dispatch(
                    snapshotId: (string) $snapshot->getKey(),
                    ownerType: $snapshot->owner_type,
                    ownerId: $snapshot->owner_id,
                    ownerIsGlobal: $snapshot->owner_type === null && $snapshot->owner_id === null,
                )->onQueue($policy->snapshotQueue());
                $dispatched++;
            }
        }

        return ['requested' => $requested, 'dispatched_pending' => $dispatched];
    }

    /**
     * @return list<array{property: string, origin: string, path: string, page_version: string}>
     */
    private function rotatedEntries(HeatmapPagePolicy $policy): array
    {
        $entries = $policy->configuredPages();
        $count = count($entries);

        if ($count < 2) {
            return $entries;
        }

        $offset = intdiv((int) CarbonImmutable::now()->timestamp, 86400) % $count;

        if ($offset === 0) {
            return $entries;
        }

        return [...array_slice($entries, $offset), ...array_slice($entries, 0, $offset)];
    }
}
