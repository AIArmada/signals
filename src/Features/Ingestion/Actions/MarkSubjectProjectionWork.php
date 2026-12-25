<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions;

use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Api\RecordProjectionWork;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

final readonly class MarkSubjectProjectionWork
{
    public function __construct(private RecordProjectionWork $work) {}

    public function handle(TrackedProperty $property, string $consentId, ?string $identityId = null): void
    {
        $events = SignalEvent::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->where('consent_id', $consentId)
            ->where('owner_type', $property->owner_type)->where('owner_id', $property->owner_id)
            ->whereNotIn('event_name', SignalEvent::EXPERIENCE_RECORDING_EVENTS);

        if ($identityId !== null) {
            $events->where('signal_identity_id', $identityId);
        }

        $eventBuckets = $events->selectRaw('MIN(occurred_at) AS representative_at')
            ->groupByRaw("date_trunc('hour', occurred_at AT TIME ZONE 'UTC'), (occurred_at AT TIME ZONE ?)::date", [$property->timezone])
            ->toBase();

        $sessions = SignalSession::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->where('consent_id', $consentId)
            ->where('owner_type', $property->owner_type)->where('owner_id', $property->owner_id);

        if ($identityId !== null) {
            $sessions->where('signal_identity_id', $identityId);
        }

        $sessionBuckets = $sessions->selectRaw('MIN(started_at) AS representative_at')
            ->groupByRaw("date_trunc('hour', started_at AT TIME ZONE 'UTC'), (started_at AT TIME ZONE ?)::date", [$property->timezone])
            ->toBase();

        $items = [];

        foreach ($eventBuckets->union($sessionBuckets)->cursor() as $bucket) {
            $items[] = [
                'eventId' => (string) Str::uuid7(),
                'propertyId' => $property->id,
                'ownerType' => $property->owner_type,
                'ownerId' => $property->owner_id === null ? null : (string) $property->owner_id,
                'occurredAt' => CarbonImmutable::parse((string) $bucket->representative_at),
                'sessionStartedAt' => null,
                'sessionDelta' => 0,
                'bouncedDelta' => 0,
                'workKind' => 'rebuild',
            ];

            if (count($items) >= 1000) {
                $this->work->appendBatch($items);
                $items = [];
            }
        }

        if ($items !== []) {
            $this->work->appendBatch($items);
        }
    }
}
