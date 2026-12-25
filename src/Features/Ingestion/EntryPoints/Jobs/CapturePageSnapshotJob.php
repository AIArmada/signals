<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\EntryPoints\Jobs;

use AIArmada\CommerceSupport\Contracts\OwnerScopedJob;
use AIArmada\CommerceSupport\Data\OwnerJobContext;
use AIArmada\CommerceSupport\Traits\OwnerContextJob;
use AIArmada\Signals\Features\Ingestion\Actions\CapturePageSnapshot;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotStatus;
use AIArmada\Signals\Features\Ingestion\Models\SignalPageSnapshot;
use AIArmada\Signals\Features\Ingestion\Support\HeatmapPagePolicy;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

final class CapturePageSnapshotJob implements OwnerScopedJob, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use OwnerContextJob;
    use Queueable;

    public int $tries = 3;

    public int $timeout = 75;

    /** @var list<int> */
    public array $backoff = [30, 120, 600];

    public function __construct(
        public string $snapshotId,
        public ?string $ownerType,
        public string | int | null $ownerId,
        public bool $ownerIsGlobal = false,
    ) {}

    public function ownerContext(): OwnerJobContext
    {
        return new OwnerJobContext(
            ownerType: $this->ownerType,
            ownerId: $this->ownerId,
            ownerIsGlobal: $this->ownerIsGlobal,
        );
    }

    protected function performJob(): void
    {
        if (app(CapturePageSnapshot::class)->handle($this->snapshotId)) {
            return;
        }

        $snapshot = SignalPageSnapshot::query()->forOwner()->whereKey($this->snapshotId)->first();

        if (! $snapshot instanceof SignalPageSnapshot || $snapshot->status !== PageSnapshotStatus::Capturing) {
            return;
        }

        $staleSeconds = app(HeatmapPagePolicy::class)->snapshotTimeoutSeconds() + 30;
        $remaining = $snapshot->started_at === null
            ? 30
            : (int) $snapshot->started_at->addSeconds($staleSeconds)->timestamp - (int) CarbonImmutable::now()->timestamp;

        $this->release(max(30, min($staleSeconds, $remaining)));
    }
}
