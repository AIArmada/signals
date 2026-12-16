<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Extensions;

use AIArmada\Signals\Contracts\ReportInterface;
use AIArmada\Signals\Features\Ingestion\Api\GoalsReportRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Queries\ReportActor;
use AIArmada\Signals\Features\Ingestion\Queries\ReportDateRange;
use AIArmada\Signals\Features\Ingestion\Queries\SignalEventConditionQueryService;
use AIArmada\Signals\Features\Ingestion\Queries\SignalSegmentReportFilter;
use AIArmada\Signals\Features\Reporting\Api\ReportConfiguration;
use AIArmada\Signals\Support\SignalReportRevenue;
use Illuminate\Database\Eloquent\Builder;

final class GoalsReportService implements GoalsReportRead, ReportInterface
{
    public function type(): string
    {
        return 'goals';
    }

    public function name(): string
    {
        return 'Goals';
    }

    public function __construct(
        private readonly SignalEventConditionQueryService $conditionQueryService,
        private readonly SignalSegmentReportFilter $segmentReportFilter,
        private readonly ReportConfiguration $configuration,
    ) {}

    /** @return array{goals:int,goal_hits:int,eligible_visitors:int,converted_visitors:int,goal_rate:float,revenue_minor?:int,currency?:string,revenue?:array<string, int>} */
    public function summary(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null): array
    {
        return $this->report($trackedPropertyId, $from, $until, $signalSegmentId)['summary'];
    }

    /**
     * @return array{summary:array{goals:int,goal_hits:int,eligible_visitors:int,converted_visitors:int,goal_rate:float,revenue_minor?:int,currency?:string,revenue?:array<string, int>},rows:list<array{id:string,name:string,goal_type:string,event_name:string,event_category:?string,tracked_property_name:?string,goal_hits:int,eligible_visitors:int,converted_visitors:int,goal_rate:float,last_hit_at:?string,revenue_minor?:int,currency?:string,revenue?:array<string, int>}>}
     */
    public function report(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null): array
    {
        $goals = $this->configuration->goals($trackedPropertyId);
        $cohortCte = $this->segmentReportFilter->cohortCte($signalSegmentId, $trackedPropertyId);
        $base = $this->baseQuery($trackedPropertyId, $from, $until, $signalSegmentId);
        $matchedBase = $cohortCte === null ? $base : $this->baseQuery($trackedPropertyId, $from, $until, $signalSegmentId, $cohortCte['name']);
        $eligibleByProperty = [];
        $byGoal = [];
        $overall = [];

        if ($goals !== []) {
            $propertyIds = [];
            $hasGlobalGoal = false;

            foreach ($goals as $goal) {
                if ($goal->trackedPropertyId === null) {
                    $hasGlobalGoal = true;
                } else {
                    $propertyIds[] = $goal->trackedPropertyId;
                }
            }

            if (! $hasGlobalGoal) {
                $base->whereIn('tracked_property_id', array_values(array_unique($propertyIds)));
            }

            $eligibleByProperty = (clone $base)->toBase()
                ->select('tracked_property_id')
                ->selectRaw('COUNT(DISTINCT (' . ReportActor::EVENT_KEY . ')) AS visitors')
                ->groupBy('tracked_property_id')
                ->pluck('visitors', 'tracked_property_id')
                ->map(static fn (mixed $visitors): int => (int) $visitors)
                ->all();

            $matched = null;

            foreach ($goals as $goal) {
                $query = (clone $matchedBase)->where('event_name', $goal->eventName)
                    ->when(filled($goal->eventCategory), fn (Builder $query): Builder => $query->where('event_category', $goal->eventCategory))
                    ->when(filled($goal->trackedPropertyId), fn (Builder $query): Builder => $query->where('tracked_property_id', $goal->trackedPropertyId));

                $this->conditionQueryService->apply($query, $goal->conditions, 'all');

                $candidate = $query->toBase()
                    ->select(['id', 'tracked_property_id', 'signal_identity_id', 'signal_session_id', 'occurred_at', 'currency', 'revenue_minor'])
                    ->selectRaw('?::uuid AS goal_id', [$goal->id]);

                $matched = $matched === null ? $candidate : $matched->unionAll($candidate);
            }

            $sql = ($cohortCte === null ? 'WITH ' : 'WITH ' . $cohortCte['sql'] . ', ') . 'matched AS (' . $matched->toSql() . '), ranked AS (SELECT matched.*,'
                . ' ROW_NUMBER() OVER (PARTITION BY goal_id, ' . ReportActor::EVENT_KEY . ' ORDER BY id) AS goal_actor_rank,'
                . ' ROW_NUMBER() OVER (PARTITION BY id ORDER BY goal_id) AS event_rank,'
                . ' ROW_NUMBER() OVER (PARTITION BY ' . ReportActor::EVENT_KEY . ' ORDER BY id, goal_id) AS actor_rank FROM matched)'
                . ' SELECT goal_id, UPPER(currency) AS currency, COUNT(*) AS goal_hits,'
                . ' COUNT(*) FILTER (WHERE goal_actor_rank = 1) AS converted_visitors,'
                . ' SUM(revenue_minor) AS revenue_minor, MAX(occurred_at) AS last_hit_at'
                . ' FROM ranked GROUP BY goal_id, UPPER(currency)'
                . ' UNION ALL SELECT NULL::uuid AS goal_id, UPPER(currency) AS currency, COUNT(*) AS goal_hits,'
                . ' COUNT(*) FILTER (WHERE actor_rank = 1) AS converted_visitors,'
                . ' SUM(revenue_minor) AS revenue_minor, MAX(occurred_at) AS last_hit_at'
                . ' FROM ranked WHERE event_rank = 1 GROUP BY UPPER(currency)';

            foreach ($matched->getConnection()->select($sql, [...($cohortCte['bindings'] ?? []), ...$matched->getBindings()]) as $metric) {
                if ($metric->goal_id === null) {
                    $overall[] = $metric;
                } else {
                    $byGoal[(string) $metric->goal_id][] = $metric;
                }
            }
        }

        $eligible = array_sum($eligibleByProperty);
        $rows = [];

        foreach ($goals as $goal) {
            $effectivePropertyId = $trackedPropertyId ?? $goal->trackedPropertyId;
            $goalEligible = $effectivePropertyId === null ? $eligible : ($eligibleByProperty[$effectivePropertyId] ?? 0);
            $metrics = collect($byGoal[$goal->id] ?? []);
            $converted = (int) $metrics->sum('converted_visitors');

            $rows[] = [
                'id' => $goal->id,
                'name' => $goal->name,
                'goal_type' => $goal->goalType,
                'event_name' => $goal->eventName,
                'event_category' => $goal->eventCategory,
                'tracked_property_name' => $goal->trackedPropertyName,
                'goal_hits' => (int) $metrics->sum('goal_hits'),
                'eligible_visitors' => $goalEligible,
                'converted_visitors' => $converted,
                'goal_rate' => $this->rate($converted, $goalEligible),
                'last_hit_at' => $metrics->max('last_hit_at'),
                ...SignalReportRevenue::shape($effectivePropertyId, SignalReportRevenue::fromCurrencyRows($metrics->all()), $goal->currency),
            ];
        }

        $totals = collect($overall);
        $converted = (int) $totals->sum('converted_visitors');

        return [
            'summary' => [
                'goals' => count($goals),
                'goal_hits' => (int) $totals->sum('goal_hits'),
                'eligible_visitors' => $eligible,
                'converted_visitors' => $converted,
                'goal_rate' => $this->rate($converted, $eligible),
                ...SignalReportRevenue::shape($trackedPropertyId, SignalReportRevenue::fromCurrencyRows($overall)),
            ],
            'rows' => $rows,
        ];
    }

    /** @return list<array{id:string,name:string,goal_type:string,event_name:string,event_category:?string,tracked_property_name:?string,goal_hits:int,eligible_visitors:int,converted_visitors:int,goal_rate:float,last_hit_at:?string,revenue_minor?:int,currency?:string,revenue?:array<string, int>}> */
    public function rows(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null): array
    {
        return $this->report($trackedPropertyId, $from, $until, $signalSegmentId)['rows'];
    }

    /** @return Builder<SignalEvent> */
    private function baseQuery(?string $trackedPropertyId, ?string $from, ?string $until, ?string $signalSegmentId, ?string $cohortCteName = null): Builder
    {
        $query = $this->segmentReportFilter->applyToEventQuery(SignalEvent::query(), $signalSegmentId, $trackedPropertyId, $cohortCteName);
        ReportDateRange::forPropertyId($query, 'occurred_at', $from, $until, $trackedPropertyId);

        return $query;
    }

    private function rate(int $converted, int $eligible): float
    {
        return $eligible > 0 ? round($converted * 100 / $eligible, 2) : 0.0;
    }
}
