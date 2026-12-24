<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Actions;

use AIArmada\Signals\Features\Reporting\Api\RecordProjectionWork;
use AIArmada\Signals\Features\Reporting\Models\SignalProjectionWork;
use Carbon\CarbonImmutable;

final readonly class AppendProjectionWork implements RecordProjectionWork
{
    public function append(
        string $eventId,
        string $propertyId,
        ?string $ownerType,
        ?string $ownerId,
        CarbonImmutable $occurredAt,
        ?CarbonImmutable $sessionStartedAt,
        int $sessionDelta = 0,
        int $bouncedDelta = 0,
        string $workKind = SignalProjectionWork::KIND_EVENT,
    ): void {
        $this->appendBatch([[
            'eventId' => $eventId,
            'propertyId' => $propertyId,
            'ownerType' => $ownerType,
            'ownerId' => $ownerId,
            'occurredAt' => $occurredAt,
            'sessionStartedAt' => $sessionStartedAt,
            'sessionDelta' => $sessionDelta,
            'bouncedDelta' => $bouncedDelta,
            'workKind' => $workKind,
        ]]);
    }

    public function appendBatch(array $items): void
    {
        if ($items === []) {
            return;
        }

        $now = CarbonImmutable::now();
        $rows = [];

        foreach ($items as $item) {
            $workKind = $item['workKind'] ?? SignalProjectionWork::KIND_EVENT;
            $hasSessionDelta = $workKind === SignalProjectionWork::KIND_EVENT
                && $item['sessionStartedAt'] !== null
                && ($item['sessionDelta'] !== 0 || $item['bouncedDelta'] !== 0);

            $sessionStartedAt = $item['sessionStartedAt']?->utc();

            $rows[] = [
                'id' => $item['eventId'],
                'tracked_property_id' => $item['propertyId'],
                'owner_type' => $item['ownerType'],
                'owner_id' => $item['ownerId'],
                'occurred_at' => $item['occurredAt']->utc(),
                'session_started_at' => $sessionStartedAt,
                'work_kind' => $workKind,
                'shard_id' => SignalProjectionWork::shardIdFor($item['propertyId'], $sessionStartedAt, $item['eventId']),
                'session_delta' => $item['sessionDelta'],
                'bounced_delta' => $item['bouncedDelta'],
                'daily_pending' => true,
                'hourly_pending' => true,
                'session_daily_pending' => $hasSessionDelta,
                'session_hourly_pending' => $hasSessionDelta,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 1000) as $chunk) {
            SignalProjectionWork::query()->insertOrIgnore($chunk);
        }
    }
}
