<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Queries;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Signals\Features\Ingestion\Api\IngestionHealthRead;
use AIArmada\Signals\Features\Ingestion\Api\PrivacyPostureRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Reporting\Api\ProjectionHealth;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class ReadIngestionHealth implements IngestionHealthRead
{
    public function __construct(
        private ProjectionHealth $projections,
        private PrivacyPostureRead $privacyPosture,
    ) {}

    /** @return array<string, mixed> */
    public function snapshot(?string $propertyId = null): array
    {
        if (OwnerScopeConfigFactory::forModelClass(SignalInbox::class)->enabled) {
            OwnerContext::assertResolvedOrExplicitGlobal(OwnerContext::resolve(), 'Signals health requires an owner context.');
        }

        if ($propertyId !== null && ! Str::isUuid($propertyId)) {
            throw new InvalidArgumentException('Invalid tracked property identifier.');
        }

        $receipts = SignalInbox::query()->forOwner();
        $events = SignalEvent::query()->forOwner();

        if ($propertyId !== null) {
            $receipts->where('tracked_property_id', $propertyId);
            $events->where('tracked_property_id', $propertyId);
        }

        $row = $receipts->toBase()->selectRaw(
            "COUNT(*) FILTER (WHERE status = 'pending') AS pending, COUNT(*) FILTER (WHERE status = 'processed') AS processed, COUNT(*) FILTER (WHERE status = 'discarded') AS discarded, COUNT(*) FILTER (WHERE status = 'quarantined') AS quarantined, COALESCE(SUM(attempts), 0) AS attempts, MAX(EXTRACT(EPOCH FROM (processed_at - created_at))) FILTER (WHERE status = 'processed') AS max_processing_seconds"
        )->first();
        $oldestValue = (clone $receipts)->where('status', 'pending')->min('created_at');
        $oldest = $oldestValue === null ? null : CarbonImmutable::parse((string) $oldestValue);
        $lastProcessedValue = (clone $receipts)->whereIn('status', ['processed', 'discarded', 'quarantined'])->max('processed_at');

        return [
            'pending' => (int) ($row->pending ?? 0),
            'processed' => (int) ($row->processed ?? 0),
            'discarded' => (int) ($row->discarded ?? 0),
            'quarantined' => (int) ($row->quarantined ?? 0),
            'attempts' => (int) ($row->attempts ?? 0),
            'oldest_pending_at' => $oldest?->toIso8601String(),
            'oldest_pending_seconds' => $oldest === null ? null : max(0, (int) $oldest->diffInSeconds(CarbonImmutable::now())),
            'last_processed_at' => $lastProcessedValue === null ? null : CarbonImmutable::parse((string) $lastProcessedValue)->toIso8601String(),
            'max_processing_seconds' => $row?->max_processing_seconds === null ? null : (float) $row->max_processing_seconds,
            'retained_events' => $events->count(),
            'projections' => $this->projections->snapshot($propertyId),
            'privacy' => $this->privacyPosture->current($propertyId)->toArray(),
        ];
    }
}
