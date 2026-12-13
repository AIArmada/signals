<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Api;

use Carbon\CarbonImmutable;

interface RecordProjectionWork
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
        string $workKind = 'event',
    ): void;

    /**
     * @param  list<array{eventId: string, propertyId: string, ownerType: string|null, ownerId: string|null, occurredAt: CarbonImmutable, sessionStartedAt: CarbonImmutable|null, sessionDelta: int, bouncedDelta: int, workKind?: string}>  $items
     */
    public function appendBatch(array $items): void;
}
