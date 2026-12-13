<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Ingestion\Api\TelemetryRead;
use AIArmada\Signals\Features\Reporting\Api\ReportScheduleAdministration;
use AIArmada\Signals\Features\Reporting\Api\ReportScheduleClock;
use AIArmada\Signals\Features\Reporting\Models\SavedSignalReport;
use AIArmada\Signals\Features\Reporting\Models\SignalReportSchedule;
use AIArmada\Signals\Features\Reporting\Support\ReportNotificationDestination;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final readonly class AdministerReportSchedule implements ReportScheduleAdministration
{
    public function __construct(private TelemetryRead $telemetry) {}

    public function create(Model $requester, string $reportId, string $cadence, string $format, ?string $channel = null, ?string $destination = null): string
    {
        $owner = OwnerContext::resolve();
        OwnerContext::assertResolvedOrExplicitGlobal($owner, 'Report scheduling requires an owner context.');

        if (! in_array($cadence, ['daily', 'weekly'], true) || ! in_array($format, ['csv', 'json'], true)) {
            throw new InvalidArgumentException('Invalid schedule cadence or format.');
        }

        if (($channel === null) !== ($destination === null)) {
            throw new InvalidArgumentException('Specify both notification channel and destination.');
        }

        if ($channel !== null && $destination !== null) {
            ReportNotificationDestination::resolve($requester, $channel, $destination);
        }

        $report = SavedSignalReport::query()->forOwner()->where('report_type', 'event_explorer')->where('is_active', true)->whereKey($reportId)->firstOrFail();
        $propertyId = $report->tracked_property_id;

        if ($propertyId === null) {
            throw new InvalidArgumentException('A scheduled report requires one property.');
        }

        $timezone = $this->telemetry->propertyTimezone($propertyId);
        $next = ReportScheduleClock::next(CarbonImmutable::now(), $timezone, $cadence);
        $range = ReportScheduleClock::range($next, $timezone, $cadence);
        AnalyticsQuery::fromSettings($range['from'], $range['until'], $propertyId, $report->signal_segment_id, $report->normalizedSettings())->assertExportable();

        return (new SignalReportSchedule)->getConnection()->transaction(function () use ($owner, $requester, $reportId, $cadence, $format, $next, $propertyId, $channel, $destination): string {
            $type = $requester->getMorphClass();
            $id = (string) $requester->getKey();
            $lock = json_encode(['signals:report-schedule', $owner?->getMorphClass(), $owner?->getKey(), $type, $id], JSON_THROW_ON_ERROR);
            (new SignalReportSchedule)->getConnection()->selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$lock]);

            if (SignalReportSchedule::query()->forOwner()->where('requester_type', $type)->where('requester_id', $id)->count() >= 10) {
                throw new InvalidArgumentException('The maximum number of schedules has been reached.');
            }

            $schedule = new SignalReportSchedule([
                'requester_type' => $type, 'requester_id' => $id, 'saved_report_id' => $reportId,
                'tracked_property_id' => $propertyId, 'cadence' => $cadence, 'format' => $format,
                'notification_channel' => $channel, 'notification_destination' => $destination,
                'next_at' => $next, 'available_at' => $next, 'is_active' => true, 'attempts' => 0,
            ]);

            if ($owner !== null && SignalReportSchedule::ownerScopeConfig()->enabled) {
                $schedule->owner()->associate($owner);
            }

            $schedule->save();

            return $schedule->id;
        }, attempts: 3);
    }

    public function delete(Model $requester, string $id): void
    {
        OwnerContext::assertResolvedOrExplicitGlobal(OwnerContext::resolve(), 'Report scheduling requires an owner context.');
        (new SignalReportSchedule)->getConnection()->transaction(function () use ($requester, $id): void {
            SignalReportSchedule::query()->forOwner()->where('requester_type', $requester->getMorphClass())
                ->where('requester_id', (string) $requester->getKey())->whereKey($id)->lockForUpdate()->firstOrFail()->delete();
        }, attempts: 3);
    }
}
