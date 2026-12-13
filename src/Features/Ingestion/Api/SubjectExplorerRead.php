<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

interface SubjectExplorerRead
{
    /** @return array{rows: list<array<string, mixed>>, next: string|null} */
    public function page(AnalyticsQuery $scope, string $kind, ?string $visitorId = null, ?string $after = null, int $limit = 50): array;

    /** @return array{rows: list<array<string, mixed>>, next: string|null} */
    public function timeline(AnalyticsQuery $scope, string $kind, string $actorId, ?string $after = null, int $limit = 50): array;
}
