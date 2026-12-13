<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

final readonly class DailyTelemetry
{
    /**
     * @param  list<ProjectionActor>  $linkedActors
     */
    public function __construct(
        public string $propertyId,
        public string $date,
        public ?string $ownerType,
        public ?string $ownerId,
        public string $currency,
        public int $identities,
        public int $visitors,
        public int $sessions,
        public int $bouncedSessions,
        public int $pageViews,
        public int $screenViews,
        public int $events,
        public int $conversions,
        public int $convertedVisitors,
        public int $activeDurationMilliseconds,
        public int $revenueMinor,
        public int $refundedMinor,
        public int $unlinkedVisitors = 0,
        public int $unlinkedConvertedVisitors = 0,
        public array $linkedActors = [],
        public string $timezone = 'UTC',
    ) {}
}
