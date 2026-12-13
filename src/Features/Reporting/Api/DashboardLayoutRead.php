<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Api;

interface DashboardLayoutRead
{
    /** @return array<string, string> */
    public function options(): array;

    /** @return array{name: string, widgets: list<array{report_id: string, width: int, compare: bool}>} */
    public function layout(string $id): array;

    /** @return list<array<string, mixed>> */
    public function render(string $id, string $from, string $until, ?string $propertyId, ?string $segmentId): array;
}
