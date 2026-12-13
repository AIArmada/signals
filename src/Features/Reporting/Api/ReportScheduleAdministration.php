<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Api;

use Illuminate\Database\Eloquent\Model;

interface ReportScheduleAdministration
{
    public function create(Model $requester, string $reportId, string $cadence, string $format, ?string $channel = null, ?string $destination = null): string;

    public function delete(Model $requester, string $id): void;
}
