<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions;

use AIArmada\Signals\Features\Ingestion\Api\HeatmapViewport;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotAdministration;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotDescriptor;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotRead;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotStatus;
use AIArmada\Signals\Features\Ingestion\EntryPoints\Jobs\CapturePageSnapshotJob;
use AIArmada\Signals\Features\Ingestion\Models\SignalPageSnapshot;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\HeatmapPagePolicy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final readonly class RequestPageSnapshot implements PageSnapshotAdministration
{
    private const int REFRESH_BEFORE_DAYS = 7;

    public function __construct(
        private HeatmapPagePolicy $policy,
        private PageSnapshotRead $snapshots,
    ) {}

    public function request(string $propertyId, string $path, string $pageVersion, HeatmapViewport $viewport, bool $force = false): PageSnapshotDescriptor
    {
        return $this->requestWithStatus($propertyId, $path, $pageVersion, $viewport, $force)['descriptor'];
    }

    /**
     * @return array{descriptor: PageSnapshotDescriptor, dispatched: bool}
     */
    public function requestWithStatus(string $propertyId, string $path, string $pageVersion, HeatmapViewport $viewport, bool $force = false): array
    {
        $this->policy->assertEnabled();

        if (! Str::isUuid($propertyId)) {
            throw new InvalidArgumentException('Invalid tracked property identifier.');
        }

        $normalizedPath = $this->policy->normalizePath($path);
        $now = CarbonImmutable::now();
        $properties = new TrackedProperty;

        /**
         * @var array{id: string, dispatched: bool} $result
         */
        $result = $properties->getConnection()->transaction(function () use ($propertyId, $normalizedPath, $pageVersion, $viewport, $force, $now): array {
            $property = TrackedProperty::query()->forOwner()->whereKey($propertyId)->lockForUpdate()->first();

            if (! $property instanceof TrackedProperty) {
                throw new InvalidArgumentException('Tracked property is not available for snapshot capture.');
            }

            $this->policy->assertApproved($property, $normalizedPath, $pageVersion);
            $existing = SignalPageSnapshot::query()->forOwner()
                ->where('tracked_property_id', $property->id)
                ->where('path', $normalizedPath)
                ->where('page_version', $pageVersion)
                ->where('viewport_bucket', $viewport->value)
                ->lockForUpdate()
                ->first();

            $dispatch = false;

            if ($existing instanceof SignalPageSnapshot) {
                if ($existing->status === PageSnapshotStatus::Capturing) {
                    if ($existing->recoverStaleClaim($now, $this->policy->snapshotTimeoutSeconds() + 30)) {
                        $existing->save();
                    }
                }

                if ($existing->status === PageSnapshotStatus::Deleting) {
                    throw new RuntimeException('Page snapshot is pending deletion.');
                }

                if ($existing->status === PageSnapshotStatus::Pending) {
                    if ($force) {
                        $existing->beginCaptureCycle($now);
                        $existing->save();
                        $dispatch = true;
                    }
                } elseif ($existing->status === PageSnapshotStatus::Ready) {
                    $needsRefresh = $force || $existing->isExpired($now)
                        || $existing->expires_at === null
                        || $existing->expires_at->subDays(self::REFRESH_BEFORE_DAYS)->lessThanOrEqualTo($now);

                    if ($needsRefresh) {
                        $existing->beginCaptureCycle($now);
                        $existing->save();
                        $dispatch = true;
                    }
                } elseif ($existing->status === PageSnapshotStatus::Failed && $force) {
                    $existing->beginCaptureCycle($now);
                    $existing->save();
                    $dispatch = true;
                }

                if ($dispatch) {
                    $this->dispatchCapture($existing, $property);
                }

                return ['id' => (string) $existing->getKey(), 'dispatched' => $dispatch];
            }

            $snapshot = new SignalPageSnapshot;
            $snapshot->forceFill([
                'tracked_property_id' => $property->id,
                'owner_type' => $property->owner_type,
                'owner_id' => $property->owner_id,
                'path' => $normalizedPath,
                'page_version' => $pageVersion,
                'viewport_bucket' => $viewport->value,
                'viewport_width' => $viewport->canonicalWidth(),
                'viewport_height' => $viewport->canonicalHeight(),
                'status' => PageSnapshotStatus::Pending,
                'attempts' => 0,
                'requested_at' => $now,
            ]);
            $snapshot->save();
            $this->dispatchCapture($snapshot, $property);

            return ['id' => (string) $snapshot->getKey(), 'dispatched' => true];
        });

        $descriptor = $this->snapshots->find($result['id']);

        if (! $descriptor instanceof PageSnapshotDescriptor) {
            throw new RuntimeException('Requested page snapshot could not be resolved.');
        }

        return ['descriptor' => $descriptor, 'dispatched' => $result['dispatched']];
    }

    public function retry(string $snapshotId): PageSnapshotDescriptor
    {
        $this->policy->assertEnabled();

        if (! Str::isUuid($snapshotId)) {
            throw new InvalidArgumentException('Invalid page snapshot identifier.');
        }

        $now = CarbonImmutable::now();
        $model = new SignalPageSnapshot;

        $model->getConnection()->transaction(function () use ($snapshotId, $now): void {
            $snapshot = SignalPageSnapshot::query()->forOwner()->whereKey($snapshotId)->lockForUpdate()->first();

            if (! $snapshot instanceof SignalPageSnapshot || $snapshot->status !== PageSnapshotStatus::Failed) {
                throw new InvalidArgumentException('Only failed page snapshots can be retried.');
            }

            $property = TrackedProperty::query()->forOwner()->whereKey($snapshot->tracked_property_id)->lockForUpdate()->first();

            if (! $property instanceof TrackedProperty) {
                throw new InvalidArgumentException('Tracked property is not available for snapshot capture.');
            }

            $this->policy->assertApproved($property, (string) $snapshot->path, (string) $snapshot->page_version);
            $snapshot->beginCaptureCycle($now);
            $snapshot->save();
            $this->dispatchCapture($snapshot, $property);
        });

        $descriptor = $this->snapshots->find($snapshotId);

        if (! $descriptor instanceof PageSnapshotDescriptor) {
            throw new RuntimeException('Requested page snapshot could not be resolved.');
        }

        return $descriptor;
    }

    private function dispatchCapture(SignalPageSnapshot $snapshot, TrackedProperty $property): void
    {
        CapturePageSnapshotJob::dispatch(
            snapshotId: (string) $snapshot->getKey(),
            ownerType: $property->owner_type,
            ownerId: $property->owner_id,
            ownerIsGlobal: $property->owner_type === null && $property->owner_id === null,
        )->onQueue($this->policy->snapshotQueue())->afterCommit();
    }
}
