<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Authorization\SignalPermission;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Ingestion\Api\TelemetryRead;
use AIArmada\Signals\Features\Reporting\Api\ReportScheduleClock;
use AIArmada\Signals\Features\Reporting\Models\SavedSignalReport;
use AIArmada\Signals\Features\Reporting\Models\SignalReportSchedule;
use AIArmada\Signals\Features\Reporting\Support\ReportRequester;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Throwable;

final readonly class ProcessReportSchedules
{
    public function __construct(private RequestReportExport $exports, private TelemetryRead $telemetry) {}

    /** @return array{scheduled: int, schedule_retry: int, schedule_disabled: int} */
    public function run(int $limit = 10): array
    {
        OwnerContext::assertResolvedOrExplicitGlobal(OwnerContext::resolve(), 'Report scheduling requires an owner context.');
        $connection = (new SignalReportSchedule)->getConnection();
        $counts = ['scheduled' => 0, 'schedule_retry' => 0, 'schedule_disabled' => 0];

        for ($i = 0; $i < max(1, min(20, $limit)); $i++) {
            $status = $connection->transaction(function () use ($connection): ?string {
                $now = CarbonImmutable::now();
                $schedule = SignalReportSchedule::query()->forOwner()->where('is_active', true)
                    ->where('available_at', '<=', $now)->where('next_at', '<=', $now)
                    ->orderBy('available_at')->orderBy('id')->lock('FOR UPDATE SKIP LOCKED')->first();

                if ($schedule === null) {
                    return null;
                }

                try {
                    return $connection->transaction(function () use ($schedule, $now): string {
                        $requester = ReportRequester::resolve($schedule->requester_type, $schedule->requester_id);

                        if (! $requester instanceof Model || $requester->getMorphClass() !== $schedule->requester_type
                            || ! Gate::forUser($requester)->allows(SignalPermission::ReportView) || ! Gate::forUser($requester)->allows(SignalPermission::ReportExport)
                            || ! Gate::forUser($requester)->allows(SignalPermission::ReportSchedule)) {
                            throw new InvalidArgumentException('Requester authorization unavailable.');
                        }

                        $report = SavedSignalReport::query()->forOwner()->where('is_active', true)
                            ->where('report_type', 'event_explorer')->where('tracked_property_id', $schedule->tracked_property_id)
                            ->whereKey($schedule->saved_report_id)->firstOrFail();
                        $timezone = $this->telemetry->propertyTimezone($schedule->tracked_property_id);
                        $range = ReportScheduleClock::range($schedule->next_at, $timezone, $schedule->cadence);
                        $query = AnalyticsQuery::fromSettings($range['from'], $range['until'], $schedule->tracked_property_id, $report->signal_segment_id, $report->normalizedSettings());
                        $id = $this->exports->run($query, $schedule->format, $requester, $schedule->notification_channel, $schedule->notification_destination);
                        $next = ReportScheduleClock::next($now, $timezone, $schedule->cadence);
                        $schedule->fill(['last_export_id' => $id, 'next_at' => $next, 'available_at' => $next, 'attempts' => 0, 'failure_code' => null])->save();

                        return 'scheduled';
                    });
                } catch (InvalidArgumentException | ModelNotFoundException) {
                    $schedule->fill(['is_active' => false, 'failure_code' => 'scope_or_permission_unavailable'])->save();

                    return 'schedule_disabled';
                } catch (Throwable) {
                    $attempts = $schedule->attempts + 1;
                    $schedule->fill([
                        'attempts' => $attempts, 'is_active' => $attempts < 3,
                        'available_at' => $now->addMinutes(5 * $attempts), 'failure_code' => 'schedule_generation_failed',
                    ])->save();

                    return $attempts < 3 ? 'schedule_retry' : 'schedule_disabled';
                }
            }, attempts: 3);

            if ($status === null) {
                break;
            }

            $counts[$status]++;
        }

        return $counts;
    }
}
