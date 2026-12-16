<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Queries;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Ingestion\Api\TelemetryRead;
use AIArmada\Signals\Features\Reporting\Api\ReportScheduleRead;
use AIArmada\Signals\Features\Reporting\Models\SignalReportSchedule;
use Illuminate\Database\Eloquent\Model;

final readonly class ReadReportSchedules implements ReportScheduleRead
{
    public function __construct(private TelemetryRead $telemetry) {}

    public function recent(Model $requester): array
    {
        OwnerContext::assertResolvedOrExplicitGlobal(OwnerContext::resolve(), 'Report scheduling requires an owner context.');

        $query = SignalReportSchedule::query()->forOwner()
            ->where('requester_type', $requester->getMorphClass())
            ->where('requester_id', (string) $requester->getKey())
            ->orderBy('id')->limit(10);
        $this->telemetry->constrainToOwnedProperties($query, 'tracked_property_id');

        return array_values($query
            ->get(['id', 'saved_report_id', 'tracked_property_id', 'cadence', 'format', 'notification_channel', 'notification_destination', 'next_at', 'is_active', 'last_export_id', 'failure_code'])
            ->map(static fn (SignalReportSchedule $row): array => $row->toArray())->all());
    }
}
