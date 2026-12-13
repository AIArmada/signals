<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Api;

use Illuminate\Database\Eloquent\Model;

interface ReportScheduleRead
{
    /** @return list<array<string, mixed>> */
    public function recent(Model $requester): array;
}
