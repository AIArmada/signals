<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Api;

use Closure;
use Illuminate\Database\Eloquent\Model;

interface ReportExportRead
{
    /** @return array{id: string, status: string, format: string, rows: int|null, bytes: int|null, expires_at: string, failure_code: string|null, notification_status: string|null} */
    public function status(string $id, Model $requester): array;

    /** @return list<array<string, mixed>> */
    public function recent(Model $requester): array;

    /** @return array{format: string, stream: Closure} */
    public function download(string $id, Model $requester): array;
}
