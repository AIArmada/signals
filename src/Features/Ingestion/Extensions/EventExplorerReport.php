<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Extensions;

use AIArmada\Signals\Contracts\ReportInterface;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsRead;
use Carbon\CarbonImmutable;

final readonly class EventExplorerReport implements ReportInterface
{
    public function __construct(private AnalyticsRead $analytics) {}

    public function type(): string
    {
        return 'event_explorer';
    }

    public function name(): string
    {
        return 'Event Explorer';
    }

    public function summary(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null): array
    {
        $until ??= CarbonImmutable::now()->toDateString();
        $from ??= CarbonImmutable::parse($until)->subDays(29)->toDateString();

        return $this->analytics->query(new AnalyticsQuery($from, $until, propertyId: $trackedPropertyId, dimensions: ['event_name']));
    }
}
