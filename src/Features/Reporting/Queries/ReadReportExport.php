<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Queries;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Ingestion\Api\TelemetryRead;
use AIArmada\Signals\Features\Reporting\Api\ReportExportRead;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExport;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

final readonly class ReadReportExport implements ReportExportRead
{
    public function __construct(private TelemetryRead $telemetry) {}

    /** @return array{id: string, status: string, format: string, rows: int|null, bytes: int|null, expires_at: string, failure_code: string|null, notification_status: string|null} */
    public function status(string $id, Model $requester): array
    {
        $record = $this->find($id, $requester, false);

        return ['id' => $record->id, 'status' => $record->status, 'format' => $record->format, 'rows' => $record->row_count, 'bytes' => $record->content_bytes, 'expires_at' => $record->expires_at->toIso8601String(), 'failure_code' => $record->failure_code, 'notification_status' => $record->notification_status];
    }

    /** @return list<array<string, mixed>> */
    public function recent(Model $requester): array
    {
        OwnerContext::assertResolvedOrExplicitGlobal(OwnerContext::resolve(), 'Report export access requires an owner context.');

        $properties = array_keys($this->telemetry->propertyOptions());

        $rows = SignalReportExport::query()->forOwner()->whereIn('tracked_property_id', $properties)
            ->where('requester_type', $requester->getMorphClass())->where('requester_id', (string) $requester->getKey())
            ->where('expires_at', '>', CarbonImmutable::now())->orderByDesc('id')->limit(10)
            ->get(['id', 'tracked_property_id', 'status', 'format', 'row_count', 'content_bytes', 'expires_at', 'failure_code', 'notification_status'])
            ->map(static fn (SignalReportExport $row): array => $row->toArray())->all();

        return array_values($rows);
    }

    /** @return array{format: string, content: string} */
    public function download(string $id, Model $requester): array
    {
        $record = $this->find($id, $requester, true);

        if ($record->status !== 'ready' || $record->output === null) {
            throw new ModelNotFoundException;
        }

        return ['format' => $record->format, 'content' => $record->output];
    }

    private function find(string $id, Model $requester, bool $includeOutput): SignalReportExport
    {
        OwnerContext::assertResolvedOrExplicitGlobal(OwnerContext::resolve(), 'Report export access requires an owner context.');
        if (! Str::isUuid($id)) {
            throw new ModelNotFoundException;
        }

        $columns = ['id', 'tracked_property_id', 'status', 'format', 'row_count', 'content_bytes', 'expires_at', 'failure_code', 'notification_status'];

        if ($includeOutput) {
            $columns[] = 'output';
        }

        $record = SignalReportExport::query()->forOwner()->whereKey($id)
            ->where('requester_type', $requester->getMorphClass())->where('requester_id', (string) $requester->getKey())
            ->where('expires_at', '>', CarbonImmutable::now())->firstOrFail($columns);

        $this->telemetry->requirePropertyCurrency($record->tracked_property_id);

        return $record;
    }
}
