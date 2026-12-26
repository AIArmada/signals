<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Ingestion\Api\TelemetryRead;
use AIArmada\Signals\Features\Reporting\Api\ReportConfiguration;
use AIArmada\Signals\Features\Reporting\Api\ReportExportRequest;
use AIArmada\Signals\Features\Reporting\Models\SavedSignalReport;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExport;
use AIArmada\Signals\Features\Reporting\Support\ReportNotificationDestination;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class RequestReportExport implements ReportExportRequest
{
    public function __construct(private TelemetryRead $telemetry, private ReportConfiguration $configuration) {}

    public function run(AnalyticsQuery $query, string $format, Model $requester, ?string $channel = null, ?string $destination = null): string
    {
        return $this->queue($query, null, $format, $requester, $channel, $destination);
    }

    public function saved(string $reportId, string $from, string $until, ?string $propertyId, ?string $segmentId, string $format, Model $requester, ?string $channel = null, ?string $destination = null): string
    {
        OwnerContext::assertResolvedOrExplicitGlobal(OwnerContext::resolve(), 'Report export requires an owner context.');
        if (! Str::isUuid($reportId) || ($propertyId !== null && ! Str::isUuid($propertyId))) {
            throw new InvalidArgumentException('Select a report and property.');
        }

        $report = SavedSignalReport::query()->forOwner()->where('is_active', true)->whereKey($reportId)->firstOrFail();
        if ($report->tracked_property_id === null) {
            throw new InvalidArgumentException('Save the report for one property before exporting.');
        }

        $query = $report->queryForPeriod($from, $until, $propertyId, $segmentId);

        return $this->queue($query, $report, $format, $requester, $channel, $destination);
    }

    private function queue(AnalyticsQuery $query, ?SavedSignalReport $report, string $format, Model $requester, ?string $channel, ?string $destination): string
    {
        $owner = OwnerContext::resolve();
        OwnerContext::assertResolvedOrExplicitGlobal($owner, 'Report export requires an owner context.');
        $query->assertExportable();

        if (! in_array($format, ['csv', 'json'], true) || $query->propertyId === null) {
            throw new InvalidArgumentException('Invalid report export request.');
        }

        if (($channel === null) !== ($destination === null)) {
            throw new InvalidArgumentException('Specify both notification channel and destination.');
        }

        if ($channel !== null && $destination !== null) {
            ReportNotificationDestination::resolve($requester, $channel, $destination);
        }

        $this->telemetry->requirePropertyCurrency($query->propertyId);

        if ($query->segmentId !== null && $this->configuration->segment($query->segmentId) === null) {
            throw new InvalidArgumentException('Report export segment is unavailable.');
        }

        $type = $requester->getMorphClass();
        $id = (string) $requester->getKey();

        if ($id === '' || mb_strlen($id) > 255 || mb_strlen($type) > 255) {
            throw new InvalidArgumentException('Invalid report export requester.');
        }

        return (new SignalReportExport)->getConnection()->transaction(function () use ($query, $report, $format, $type, $id, $owner, $channel, $destination): string {
            $now = CarbonImmutable::now();
            $lock = json_encode(['signals:report-export', $owner?->getMorphClass(), $owner?->getKey(), $type, $id], JSON_THROW_ON_ERROR);
            (new SignalReportExport)->getConnection()->selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$lock]);

            if (SignalReportExport::query()->forOwner()->where('requester_type', $type)->where('requester_id', $id)
                ->where('expires_at', '>', $now)->count() >= 10) {
                throw new InvalidArgumentException('The maximum number of unexpired exports has been reached.');
            }

            $record = new SignalReportExport([
                'requester_type' => $type, 'requester_id' => $id, 'tracked_property_id' => $query->propertyId,
                'query_specification' => [
                    'report_name' => $report->name ?? 'Event Explorer', 'report_type' => $report->report_type ?? 'event_explorer', 'report_id' => $report?->id,
                    'from' => $query->from, 'until' => $query->until, 'segment_id' => $query->segmentId,
                    'settings' => $report === null ? $query->settings() : [], 'fingerprint' => $report?->definitionFingerprint(),
                ],
                'format' => $format, 'status' => 'pending', 'attempts' => 0,
                'available_at' => $now, 'expires_at' => $now->addDay(),
                'notification_channel' => $channel, 'notification_destination' => $destination,
                'notification_status' => $channel === null ? null : 'pending',
                'notification_available_at' => $channel === null ? null : $now,
            ]);

            if ($owner !== null && SignalReportExport::ownerScopeConfig()->enabled) {
                $record->owner()->associate($owner);
            }

            $record->save();

            return $record->id;
        }, attempts: 3);
    }
}
