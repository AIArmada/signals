<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Extensions;

use AIArmada\Signals\Contracts\ReportInterface;
use AIArmada\Signals\Features\Ingestion\Api\RetentionReportRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Queries\SignalSegmentReportFilter;
use AIArmada\Signals\Features\Reporting\Api\ReportConfiguration;
use AIArmada\Signals\Support\ReportingPrivacy;
use AIArmada\Signals\Support\ReportStatementTimeout;
use AIArmada\Signals\Support\SavedSignalReportDefinition;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;

final class RetentionReportService implements ReportInterface, RetentionReportRead
{
    public function type(): string
    {
        return 'retention';
    }

    public function name(): string
    {
        return 'Retention';
    }

    public function __construct(
        private readonly SignalSegmentReportFilter $segmentReportFilter,
        private readonly ReportConfiguration $configuration,
    ) {}

    /** @return array{cohorts:int,identities:int,mode:string,return_event_name:string|null,windows:list<array{days:int,eligible:int,retained:int,retention_rate:float|null}>} */
    public function summary(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null, ?string $savedReportId = null): array
    {
        return $this->report($trackedPropertyId, $from, $until, $signalSegmentId, $savedReportId)['summary'];
    }

    /**
     * @return array{summary:array{cohorts:int,identities:int,mode:string,return_event_name:string|null,windows:list<array{days:int,eligible:int,retained:int,retention_rate:float|null}>},rows:list<array{cohort_date:string,cohort_size:int,windows:list<array{days:int,eligible:int,retained:int,retention_rate:float|null}>}>}
     */
    public function report(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null, ?string $savedReportId = null, bool $export = false): array
    {
        $context = $this->resolveReportContext($trackedPropertyId, $from, $until, $signalSegmentId, $savedReportId);
        $cohorts = $this->cohorts($context, $export);

        return [
            'summary' => $this->summarize($cohorts, $context),
            'rows' => $cohorts,
        ];
    }

    /** @return list<array{cohort_date:string,cohort_size:int,windows:list<array{days:int,eligible:int,retained:int,retention_rate:float|null}>}> */
    public function rows(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null, ?string $savedReportId = null): array
    {
        return $this->cohorts($this->resolveReportContext($trackedPropertyId, $from, $until, $signalSegmentId, $savedReportId));
    }

    /**
     * @param  list<array{cohort_date:string,cohort_size:int,windows:list<array{days:int,eligible:int,retained:int,retention_rate:float|null}>}>  $cohorts
     * @param  array{tracked_property_id:string|null,from:string|null,until:string|null,signal_segment_id:string|null,retention_windows:list<int>,retention_mode:string,interval_days:int,return_event_name:string|null}  $context
     * @return array{cohorts:int,identities:int,mode:string,return_event_name:string|null,windows:list<array{days:int,eligible:int,retained:int,retention_rate:float|null}>}
     */
    private function summarize(array $cohorts, array $context): array
    {
        $windows = array_map(function (int $days) use ($cohorts): array {
            $eligible = 0;
            $retained = 0;

            foreach ($cohorts as $cohort) {
                foreach ($cohort['windows'] as $window) {
                    if ($window['days'] === $days) {
                        $eligible += $window['eligible'];
                        $retained += $window['retained'];
                    }
                }
            }

            return [
                'days' => $days,
                'eligible' => $eligible,
                'retained' => $retained,
                'retention_rate' => $this->rate($retained, $eligible),
            ];
        }, $context['retention_windows']);

        return [
            'cohorts' => count($cohorts),
            'identities' => array_sum(array_column($cohorts, 'cohort_size')),
            'mode' => $context['retention_mode'],
            'return_event_name' => $context['return_event_name'],
            'windows' => $windows,
        ];
    }

    /**
     * @param  array{tracked_property_id:string|null,from:string|null,until:string|null,signal_segment_id:string|null,retention_windows:list<int>,retention_mode:string,interval_days:int,return_event_name:string|null}  $context
     * @return list<array{cohort_date:string,cohort_size:int,windows:list<array{days:int,eligible:int,retained:int,retention_rate:float|null}>}>
     */
    private function cohorts(array $context, bool $export = false): array
    {
        [$from, $until] = $this->resolveBounds($context['from'], $context['until']);
        $now = CarbonImmutable::now('UTC')->toIso8601String();
        $mode = $context['retention_mode'];
        $identities = $this->segmentReportFilter->applyToIdentityQuery(SignalIdentity::query(), $context['signal_segment_id'], $context['tracked_property_id'])
            ->whereNotNull('first_seen_at')
            ->when(
                filled($context['tracked_property_id']),
                fn (Builder $query): Builder => $query->where('tracked_property_id', $context['tracked_property_id']),
            )
            ->when(filled($from), fn (Builder $query): Builder => $query->where('first_seen_at', '>=', CarbonImmutable::parse($from)->subHours(14)->toIso8601String()))
            ->when(filled($until), fn (Builder $query): Builder => $query->where('first_seen_at', '<', CarbonImmutable::parse($until)->addDay()->addHours(14)->toIso8601String()))
            ->select(['id', 'tracked_property_id', 'owner_type', 'owner_id', 'consent_id', 'first_seen_at']);
        $connection = $identities->getModel()->getConnection();
        $properties = TrackedProperty::query()->select(['id', 'timezone', 'owner_type', 'owner_id'])->toBase();

        $local = $connection->query()->fromSub($identities->toBase(), 'identity')
            ->joinSub($properties, 'property', function (JoinClause $join): void {
                $join->on('identity.tracked_property_id', '=', 'property.id')
                    ->whereRaw('identity.owner_type IS NOT DISTINCT FROM property.owner_type')
                    ->whereRaw('identity.owner_id IS NOT DISTINCT FROM property.owner_id');
            })
            ->select('identity.*', 'property.timezone')
            ->selectRaw('CAST(timezone(property.timezone, identity.first_seen_at) AS date) AS cohort_date')
            ->selectRaw(
                'LEAST(?::timestamptz, COALESCE(timezone(property.timezone, (?::date + 1)::timestamp), ?::timestamptz)) AS observed_until',
                [$now, $until, $now],
            );

        $members = $connection->query()->fromSub($local, 'local')
            ->whereColumn('first_seen_at', '<', 'observed_until')
            ->when(filled($from), fn ($query) => $query->where('cohort_date', '>=', $from))
            ->when(filled($until), fn ($query) => $query->where('cohort_date', '<=', $until));

        $windows = $connection->query()->selectRaw('unnest(?::integer[]) AS days', ['{' . implode(',', $context['retention_windows']) . '}']);

        $members = $connection->query()->fromSub($members, 'cohort')
            ->crossJoinSub($windows, 'retention_windows')
            ->select('cohort.*', 'retention_windows.days')
            ->selectRaw(
                "timezone(cohort.timezone, (cohort.cohort_date + CASE WHEN ? = 'recurring' THEN 1 ELSE retention_windows.days END)::timestamp) AS window_start",
                [$mode],
            )
            ->selectRaw(
                "timezone(cohort.timezone, (cohort.cohort_date + retention_windows.days + CASE WHEN ? = 'interval' THEN ?::integer ELSE 1 END)::timestamp) AS window_end",
                [$mode, $context['interval_days']],
            );

        $events = SignalEvent::query()
            ->whereNotNull('signal_identity_id')
            ->whereNotIn('event_name', SignalEvent::EXPERIENCE_RECORDING_EVENTS)
            ->when(
                filled($context['tracked_property_id']),
                fn (Builder $query): Builder => $query->where('tracked_property_id', $context['tracked_property_id']),
            )
            ->when(
                $context['return_event_name'] !== null,
                fn (Builder $query): Builder => $query->where('event_name', $context['return_event_name']),
            )
            ->when(
                filled($from),
                fn (Builder $query): Builder => $query->where('occurred_at', '>=', CarbonImmutable::parse($from)->subHours(14)->toIso8601String()),
            )
            ->select(['id', 'signal_identity_id', 'tracked_property_id', 'owner_type', 'owner_id', 'occurred_at', 'event_name'])
            ->toBase();

        $activityJoin = $connection->query()->fromSub($members, 'member')
            ->leftJoinSub($events, 'activity', function (JoinClause $join) use ($mode, $context): void {
                $join->on('activity.signal_identity_id', '=', 'member.id')
                    ->on('activity.tracked_property_id', '=', 'member.tracked_property_id')
                    ->whereRaw('activity.owner_type IS NOT DISTINCT FROM member.owner_type')
                    ->whereRaw('activity.owner_id IS NOT DISTINCT FROM member.owner_id')
                    ->whereRaw('member.window_end <= member.observed_until')
                    ->whereColumn('activity.occurred_at', '>=', 'member.window_start')
                    ->whereColumn('activity.occurred_at', '<', 'member.observed_until');

                if ($mode !== 'rolling') {
                    $join->whereColumn('activity.occurred_at', '<', 'member.window_end');
                }

                if ($context['return_event_name'] !== null) {
                    $join->where('activity.event_name', $context['return_event_name']);
                }
            })
            ->select('member.cohort_date', 'member.days', 'member.window_end', 'member.observed_until', 'member.consent_id')
            ->selectRaw('member.id as member_id');

        if ($mode === 'recurring') {
            $activityJoin->selectRaw('COUNT(DISTINCT CAST(timezone(member.timezone, activity.occurred_at) AS date)) AS return_count');
        } else {
            $activityJoin->selectRaw('COUNT(activity.id) AS return_count');
        }

        $evaluated = $activityJoin->groupBy('member.id', 'member.consent_id', 'member.cohort_date', 'member.days', 'member.window_end', 'member.observed_until', 'member.timezone');

        $rowsQuery = $connection->query()->fromSub($evaluated, 'evaluated')
            ->select('cohort_date', 'days')
            ->selectRaw('COUNT(*) AS cohort_size')
            ->selectRaw('COUNT(*) FILTER (WHERE window_end <= observed_until) AS eligible')
            ->selectRaw(
                "COUNT(*) FILTER (WHERE window_end <= observed_until AND return_count >= CASE WHEN ? = 'recurring' THEN days ELSE 1 END) AS retained",
                [$mode],
            )
            ->groupBy('cohort_date', 'days')
            ->orderByDesc('cohort_date')
            ->orderBy('days');

        if (ReportingPrivacy::appliesToAllBreakdowns() || ($export && ReportingPrivacy::appliesToExports())) {
            $rowsQuery->havingRaw(
                "COUNT(DISTINCT (CASE WHEN consent_id IS NOT NULL THEN 'c:' || consent_id::text ELSE 'i:' || member_id::text END)) >= ?",
                [ReportingPrivacy::minCohortSize()],
            );
        }

        $rows = ReportStatementTimeout::run($connection, fn () => $rowsQuery->get());

        $cohorts = [];

        foreach ($rows as $row) {
            $cohortDate = (string) $row->cohort_date;
            $eligible = (int) $row->eligible;
            $retained = (int) $row->retained;
            $cohorts[$cohortDate] ??= [
                'cohort_date' => $cohortDate,
                'cohort_size' => (int) $row->cohort_size,
                'windows' => [],
            ];
            $cohorts[$cohortDate]['windows'][] = [
                'days' => (int) $row->days,
                'eligible' => $eligible,
                'retained' => $retained,
                'retention_rate' => $this->rate($retained, $eligible),
            ];
        }

        return array_values($cohorts);
    }

    private function rate(int $numerator, int $denominator): ?float
    {
        return $denominator === 0 ? null : round(($numerator / $denominator) * 100, 2);
    }

    /** @return array{tracked_property_id:string|null,from:string|null,until:string|null,signal_segment_id:string|null,retention_windows:list<int>,retention_mode:string,interval_days:int,return_event_name:string|null} */
    private function resolveReportContext(?string $trackedPropertyId, ?string $from, ?string $until, ?string $signalSegmentId, ?string $savedReportId): array
    {
        $savedReport = $this->configuration->savedReport('retention', $savedReportId);
        $filters = $savedReport->filters ?? [];
        $settings = $savedReport->settings ?? [];

        return [
            'tracked_property_id' => $trackedPropertyId ?? $savedReport?->trackedPropertyId,
            'from' => $from ?? ($filters['date_from'] ?? null),
            'until' => $until ?? ($filters['date_to'] ?? null),
            'signal_segment_id' => $signalSegmentId ?? $savedReport?->segmentId,
            'retention_windows' => SavedSignalReportDefinition::retentionWindows($settings),
            'retention_mode' => SavedSignalReportDefinition::retentionMode($settings),
            'interval_days' => SavedSignalReportDefinition::retentionIntervalDays($settings),
            'return_event_name' => SavedSignalReportDefinition::retentionReturnEventName($settings),
        ];
    }

    /** @return array{string|null, string|null} */
    private function resolveBounds(?string $from, ?string $until): array
    {
        if (filled($from) || filled($until)) {
            return [
                filled($from) ? CarbonImmutable::parse($from)->toDateString() : null,
                filled($until) ? CarbonImmutable::parse($until)->toDateString() : null,
            ];
        }

        $windowDays = max(1, (int) config('signals.reporting.retention.default_window_days', 90));

        return [
            CarbonImmutable::now()->subDays($windowDays)->toDateString(),
            CarbonImmutable::now()->toDateString(),
        ];
    }
}
