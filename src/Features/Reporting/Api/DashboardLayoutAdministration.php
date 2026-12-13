<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Api;

interface DashboardLayoutAdministration
{
    /** @param array<mixed> $widgets */
    public function save(?string $id, string $name, array $widgets): string;

    public function delete(string $id): void;
}
