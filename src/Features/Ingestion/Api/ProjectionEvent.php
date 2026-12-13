<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

use Carbon\CarbonImmutable;

final readonly class ProjectionEvent
{
    public function __construct(
        public string $id,
        public CarbonImmutable $occurredAt,
        public string $eventCategory,
        public ?string $signalIdentityId,
        public ?string $signalSessionId,
        public int $activeDurationMilliseconds,
        public int $revenueMinor,
        public int $refundedMinor,
        public string $currency,
    ) {}
}
