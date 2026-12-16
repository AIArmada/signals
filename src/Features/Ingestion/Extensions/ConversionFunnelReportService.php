<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Extensions;

use AIArmada\Signals\Contracts\ReportInterface;
use AIArmada\Signals\Features\Ingestion\Api\ConversionFunnelReportRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Queries\ReportDateRange;
use AIArmada\Signals\Features\Ingestion\Queries\SignalEventConditionQueryService;
use AIArmada\Signals\Features\Ingestion\Queries\SignalSegmentReportFilter;
use AIArmada\Signals\Features\Ingestion\Queries\UnorderedFunnelStages;
use AIArmada\Signals\Features\Reporting\Api\GoalDefinition;
use AIArmada\Signals\Features\Reporting\Api\ReportConfiguration;
use AIArmada\Signals\Features\Reporting\Api\SavedReportSnapshot;
use AIArmada\Signals\Support\ReportStatementTimeout;
use AIArmada\Signals\Support\SavedSignalReportDefinition;
use AIArmada\Signals\Support\SignalCurrency;
use AIArmada\Signals\Support\SignalReportRevenue;
use AIArmada\Signals\Support\SignalRouteCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

final class ConversionFunnelReportService implements ConversionFunnelReportRead, ReportInterface
{
    public function type(): string
    {
        return 'conversion_funnel';
    }

    public function name(): string
    {
        return 'Conversion Funnel';
    }

    public function __construct(
        private readonly SignalSegmentReportFilter $segmentReportFilter,
        private readonly SignalEventConditionQueryService $conditionQueryService,
        private readonly ReportConfiguration $configuration,
    ) {}

    /**
     * @return array{started:int,completed:int,paid:int,started_label:string,completed_label:string,paid_label:string,start_to_complete_rate:float,complete_to_paid_rate:float,overall_rate:float,start_drop_off:int,complete_drop_off:int,revenue_minor?:int,currency?:string,revenue?:array<string, int>}
     */
    public function summary(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null, ?string $savedReportId = null): array
    {
        $context = $this->resolveReportContext($trackedPropertyId, $from, $until, $signalSegmentId, $savedReportId);

        return $this->summarize(
            $this->buildStages($context['tracked_property_id'], $context['from'], $context['until'], $context['signal_segment_id'], $context['saved_report']),
            $context['tracked_property_id'],
        );
    }

    /**
     * Build the summary and stage rows from a single funnel query.
     *
     * @return array{
     *     summary: array{started:int,completed:int,paid:int,started_label:string,completed_label:string,paid_label:string,start_to_complete_rate:float,complete_to_paid_rate:float,overall_rate:float,start_drop_off:int,complete_drop_off:int,revenue_minor?:int,currency?:string,revenue?:array<string, int>},
     *     stages: list<array{label:string,event_name:string,count:int,optional:bool,matched_count:int,average_duration_seconds:float|null,rate_from_previous:float,rate_from_start:float,drop_off:int,breakdown_dimension:string,breakdown:list<array{value:string|null,count:int,matched_count:int,average_duration_seconds:float|null,rate_from_previous:float,rate_from_start:float,drop_off:int,revenue:array<string, int>}>,revenue_minor?:int,currency?:string,revenue?:array<string, int>}>
     * }
     */
    public function report(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null, ?string $savedReportId = null): array
    {
        $context = $this->resolveReportContext($trackedPropertyId, $from, $until, $signalSegmentId, $savedReportId);
        $stages = $this->buildStages($context['tracked_property_id'], $context['from'], $context['until'], $context['signal_segment_id'], $context['saved_report']);

        return [
            'summary' => $this->summarize($stages, $context['tracked_property_id']),
            'stages' => $stages,
        ];
    }

    /**
     * @param  list<array{label:string,event_name:string,count:int,optional:bool,matched_count:int,average_duration_seconds:float|null,rate_from_previous:float,rate_from_start:float,drop_off:int,breakdown_dimension:string,breakdown:list<array{value:string|null,count:int,matched_count:int,average_duration_seconds:float|null,rate_from_previous:float,rate_from_start:float,drop_off:int,revenue:array<string, int>}>,revenue_minor?:int,currency?:string,revenue?:array<string, int>}>  $stages
     * @return array{started:int,completed:int,paid:int,started_label:string,completed_label:string,paid_label:string,start_to_complete_rate:float,complete_to_paid_rate:float,overall_rate:float,start_drop_off:int,complete_drop_off:int,revenue_minor?:int,currency?:string,revenue?:array<string, int>}
     */
    private function summarize(array $stages, ?string $trackedPropertyId): array
    {
        if ($stages === []) {
            return [
                'started' => 0,
                'completed' => 0,
                'paid' => 0,
                'started_label' => 'Started',
                'completed_label' => 'Completed',
                'paid_label' => 'Completed',
                'start_to_complete_rate' => 0.0,
                'complete_to_paid_rate' => 0.0,
                'overall_rate' => 0.0,
                'start_drop_off' => 0,
                'complete_drop_off' => 0,
                ...SignalReportRevenue::shape($trackedPropertyId, []),
            ];
        }

        $entryStage = $stages[0];
        $middleStage = count($stages) > 1 ? $stages[count($stages) - 2] : $stages[0];
        $finalStage = $stages[count($stages) - 1];
        $secondStage = count($stages) > 1 ? $stages[1] : $stages[0];

        $started = $entryStage['count'];
        $completed = $middleStage['count'];
        $paid = $finalStage['count'];

        return [
            'started' => $started,
            'completed' => $completed,
            'paid' => $paid,
            'started_label' => $entryStage['label'],
            'completed_label' => $middleStage['label'],
            'paid_label' => $finalStage['label'],
            'start_to_complete_rate' => $this->rate($completed, $started),
            'complete_to_paid_rate' => $this->rate($paid, $completed),
            'overall_rate' => $this->rate($paid, $started),
            'start_drop_off' => max($started - $secondStage['count'], 0),
            'complete_drop_off' => max($completed - $paid, 0),
            ...SignalReportRevenue::shape($trackedPropertyId, $this->stageRevenueMap($finalStage), $finalStage['currency'] ?? null),
        ];
    }

    /**
     * @return list<array{label:string,event_name:string,count:int,optional:bool,matched_count:int,average_duration_seconds:float|null,rate_from_previous:float,rate_from_start:float,drop_off:int,breakdown_dimension:string,breakdown:list<array{value:string|null,count:int,matched_count:int,average_duration_seconds:float|null,rate_from_previous:float,rate_from_start:float,drop_off:int,revenue:array<string, int>}>,revenue_minor?:int,currency?:string,revenue?:array<string, int>}>
     */
    public function stages(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null, ?string $savedReportId = null): array
    {
        $context = $this->resolveReportContext($trackedPropertyId, $from, $until, $signalSegmentId, $savedReportId);

        return $this->buildStages($context['tracked_property_id'], $context['from'], $context['until'], $context['signal_segment_id'], $context['saved_report']);
    }

    /**
     * @return list<array{label:string,event_name:string,count:int,optional:bool,matched_count:int,average_duration_seconds:float|null,rate_from_previous:float,rate_from_start:float,drop_off:int,breakdown_dimension:string,breakdown:list<array{value:string|null,count:int,matched_count:int,average_duration_seconds:float|null,rate_from_previous:float,rate_from_start:float,drop_off:int,revenue:array<string, int>}>,revenue_minor?:int,currency?:string,revenue?:array<string, int>}>
     */
    private function buildStages(?string $trackedPropertyId, ?string $from, ?string $until, ?string $signalSegmentId, ?SavedReportSnapshot $savedReport): array
    {
        $steps = $this->resolveFunnelSteps($savedReport, $trackedPropertyId);

        if ($steps === []) {
            return [];
        }

        $progress = $this->calculateStageProgress($trackedPropertyId, $from, $until, $signalSegmentId, $steps, $savedReport);
        $dimension = SavedSignalReportDefinition::funnelBreakdown($savedReport?->settings);
        $propertyCurrency = filled($trackedPropertyId) ? SignalReportRevenue::propertyCurrency($trackedPropertyId) : null;

        $entryCount = null;
        $previousCount = null;
        $stages = [];

        foreach ($steps as $index => $step) {
            $count = $progress[$index]['count'] ?? 0;
            $entryCount ??= $count;
            $nextCount = $progress[$index + 1]['count'] ?? null;
            $revenue = $progress[$index]['revenue'] ?? [];
            ksort($revenue);

            $breakdown = [];

            foreach ($progress[0]['breakdown'] ?? [] as $key => $entry) {
                $group = $progress[$index]['breakdown'][$key] ?? null;
                $groupCount = $group['count'] ?? 0;
                $groupMatched = $group['matched_count'] ?? 0;
                $previousGroup = $index === 0 ? $entry['count'] : ($progress[$index - 1]['breakdown'][$key]['count'] ?? 0);
                $nextGroup = $progress[$index + 1]['breakdown'][$key]['count'] ?? 0;
                $groupRevenue = $group['revenue'] ?? [];
                ksort($groupRevenue);

                $breakdown[] = [
                    'value' => $entry['value'],
                    'count' => $groupCount,
                    'matched_count' => $groupMatched,
                    'average_duration_seconds' => $groupMatched > 0 ? round(($group['duration_seconds'] ?? 0.0) / $groupMatched, 2) : null,
                    'rate_from_previous' => $this->rate($groupCount, $previousGroup),
                    'rate_from_start' => $this->rate($groupCount, $entry['count']),
                    'drop_off' => $nextCount === null ? 0 : max($groupCount - $nextGroup, 0),
                    'revenue' => $groupRevenue,
                ];
            }

            $stages[] = [
                'label' => $step['label'],
                'event_name' => $step['event_name'] ?? '(unavailable)',
                'count' => $count,
                'optional' => $step['optional'],
                'matched_count' => $progress[$index]['matched_count'] ?? 0,
                'average_duration_seconds' => $progress[$index]['average_duration_seconds'] ?? null,
                'rate_from_previous' => $previousCount === null ? 100.0 : $this->rate($count, $previousCount),
                'rate_from_start' => $this->rate($count, $entryCount),
                'drop_off' => $nextCount === null ? 0 : max($count - $nextCount, 0),
                'breakdown_dimension' => $dimension,
                'breakdown' => $breakdown,
                ...SignalReportRevenue::shape($trackedPropertyId, $revenue, $propertyCurrency),
            ];

            $previousCount = $count;
        }

        return $stages;
    }

    /**
     * @param  array{revenue_minor?:int,currency?:string,revenue?:array<string, int>}  $stage
     * @return array<string, int>
     */
    private function stageRevenueMap(array $stage): array
    {
        if (is_array($stage['revenue'] ?? null)) {
            return $stage['revenue'];
        }

        $currency = $stage['currency'] ?? SignalCurrency::default();

        return [$currency => (int) ($stage['revenue_minor'] ?? 0)];
    }

    /**
     * @return array{tracked_property_id:string|null,from:string|null,until:string|null,signal_segment_id:string|null,saved_report:SavedReportSnapshot|null}
     */
    private function resolveReportContext(?string $trackedPropertyId, ?string $from, ?string $until, ?string $signalSegmentId, ?string $savedReportId): array
    {
        $savedReport = $this->configuration->savedReport('conversion_funnel', $savedReportId);
        $filters = $savedReport->filters ?? [];

        return [
            'tracked_property_id' => $trackedPropertyId ?? $savedReport?->trackedPropertyId,
            'from' => $from ?? ($filters['date_from'] ?? null),
            'until' => $until ?? ($filters['date_to'] ?? null),
            'signal_segment_id' => $signalSegmentId ?? $savedReport?->segmentId,
            'saved_report' => $savedReport,
        ];
    }

    /**
     * @param  list<array{label:string,event_name:string|null,event_category:string|null,optional:bool,condition_match_type:string,conditions:array<int, array<string, mixed>>|null,goal_property_id:string|null,route_condition:array{field:string,operator:string,value:string}|null}>  $steps
     * @return list<array{count:int,matched_count:int,average_duration_seconds:float|null,revenue:array<string, int>,breakdown:array<string, array{value:string|null,count:int,matched_count:int,duration_seconds:float,revenue:array<string, int>}>}>
     */
    private function calculateStageProgress(?string $trackedPropertyId, ?string $from, ?string $until, ?string $signalSegmentId, array $steps, ?SavedReportSnapshot $savedReport): array
    {
        $stepWindow = SavedSignalReportDefinition::stepWindowMinutes($savedReport?->settings);
        $conversionWindow = SavedSignalReportDefinition::conversionWindowMinutes($savedReport?->settings);
        $actor = SavedSignalReportDefinition::funnelActor($savedReport?->settings);
        $unordered = SavedSignalReportDefinition::funnelOrder($savedReport?->settings) === 'unordered';
        $dimension = SavedSignalReportDefinition::funnelBreakdown($savedReport?->settings);
        $counts = array_fill(0, count($steps), 0);
        $matchedCounts = array_fill(0, count($steps), 0);
        $durations = array_fill(0, count($steps), 0.0);
        $revenues = array_fill(0, count($steps), []);
        $breakdowns = array_fill(0, count($steps), []);

        [$from, $until] = $this->resolveBounds($from, $until);
        $cohortCte = $this->segmentReportFilter->cohortCte($signalSegmentId, $trackedPropertyId);
        $base = $this->baseQuery($trackedPropertyId, $from, $until, $signalSegmentId, $cohortCte['name'] ?? null);
        $ctes = $cohortCte === null ? [] : [$cohortCte['sql']];
        $bindings = $cohortCte['bindings'] ?? [];
        $summaries = [];
        $hasUnlinkedEntry = $actor === 'visitor';
        $columns = 'tracked_property_id, id, occurred_at, currency, revenue_minor, actor_kind, actor_id, dimension_value';
        $dimensionExpression = match ($dimension) {
            'property' => 'CAST(tracked_property_id AS text)',
            'source' => "NULLIF(source, '')",
            'medium' => "NULLIF(medium, '')",
            'campaign' => "NULLIF(campaign, '')",
            'path' => "NULLIF(path, '')",
            'referrer' => "NULLIF(referrer, '')",
            default => 'NULL::text',
        };

        foreach ($steps as $index => $step) {
            $query = clone $base;

            if ($step['event_name'] === null) {
                $this->conditionQueryService->failClosed($query);
            } else {
                $query->where('event_name', $step['event_name']);
            }

            if ($step['goal_property_id'] !== null) {
                $query->where('tracked_property_id', $step['goal_property_id']);
            }

            if ($step['route_condition'] !== null) {
                $this->conditionQueryService->apply($query, [$step['route_condition']], 'all');
            }

            if ($step['event_category'] !== null) {
                $query->where('event_category', $step['event_category']);
            }

            $this->conditionQueryService->apply($query, $step['conditions'], $step['condition_match_type']);

            if ($hasUnlinkedEntry && $index === 0) {
                $unlinked = (clone $query)
                    ->whereNull('signal_identity_id')
                    ->whereNull('signal_session_id')
                    ->selectRaw('UPPER(currency) AS currency')
                    ->selectRaw(($dimension === 'none' ? 'NULL::text' : $dimensionExpression) . ' AS breakdown_value')
                    ->selectRaw('COUNT(*) AS event_count')
                    ->selectRaw('COALESCE(SUM(revenue_minor), 0) AS revenue_minor')
                    ->groupByRaw('UPPER(currency)');

                if ($dimension !== 'none') {
                    $unlinked->groupByRaw($dimensionExpression);
                }

                $unlinked = $unlinked->toBase();
                $ctes[] = 'unlinked_entry AS (' . $unlinked->toSql() . ')';
                $bindings = [...$bindings, ...$unlinked->getBindings()];
            }

            $query->select(['tracked_property_id', 'id', 'occurred_at', 'currency', 'revenue_minor']);

            match ($actor) {
                'identity' => $query->whereNotNull('signal_identity_id')->selectRaw("'identity' AS actor_kind, signal_identity_id AS actor_id"),
                'session' => $query->whereNotNull('signal_session_id')->selectRaw("'session' AS actor_kind, signal_session_id AS actor_id"),
                default => $query
                    ->where(static function (Builder $actorQuery): void {
                        $actorQuery->whereNotNull('signal_identity_id')->orWhereNotNull('signal_session_id');
                    })
                    ->selectRaw("CASE WHEN signal_identity_id IS NOT NULL THEN 'identity' ELSE 'session' END AS actor_kind")
                    ->selectRaw('COALESCE(signal_identity_id, signal_session_id) AS actor_id'),
            };

            $candidates = $query->selectRaw($dimensionExpression . ' AS dimension_value')->toBase();
            $ctes[] = 'candidate_' . $index . ' AS (' . $candidates->toSql() . ')';
            $bindings = [...$bindings, ...$candidates->getBindings()];
        }

        if ($unordered) {
            $progress = UnorderedFunnelStages::build(
                array_map(static fn (array $step): bool => $step['optional'], $steps),
                $conversionWindow,
            );
            $ctes = [...$ctes, ...$progress['ctes']];
            $bindings = [...$bindings, ...$progress['bindings']];
        }

        foreach ($steps as $index => $step) {
            $stage = 'stage_' . $index;
            $matched = $stage . '_matched';
            $candidateSql = 'SELECT * FROM candidate_' . $index;

            if (! $unordered && $index === 0) {
                $ctes[] = $matched . ' AS (SELECT candidates.*, occurred_at AS started_at FROM (' . $candidateSql . ') AS candidates)';
            } elseif (! $unordered) {
                $previous = 'stage_' . ($index - 1);

                if ($stepWindow === null) {
                    $reachable = 'SELECT ' . $columns . ', MAX(started_at) OVER (PARTITION BY tracked_property_id, actor_kind, actor_id'
                        . ' ORDER BY occurred_at, id, source_rank ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING) AS started_at, source_rank'
                        . ' FROM (SELECT ' . $columns . ', NULL::timestamptz AS started_at, 0 AS source_rank FROM (' . $candidateSql . ') AS candidate'
                        . ' UNION ALL SELECT ' . $columns . ', started_at, 1 AS source_rank FROM ' . $previous . ') AS timeline';
                    $reachable = 'SELECT ' . $columns . ', started_at FROM (' . $reachable . ') AS ranked WHERE source_rank = 0 AND started_at IS NOT NULL';
                } else {
                    $reachable = 'SELECT candidate.*, prior.started_at FROM (' . $candidateSql . ') AS candidate'
                        . ' CROSS JOIN LATERAL (SELECT MAX(started_at) AS started_at FROM ' . $previous . ' AS prior'
                        . ' WHERE candidate.tracked_property_id = prior.tracked_property_id'
                        . ' AND candidate.actor_kind = prior.actor_kind AND candidate.actor_id = prior.actor_id'
                        . ' AND (candidate.occurred_at, candidate.id) > (prior.occurred_at, prior.id)'
                        . " AND candidate.occurred_at <= prior.occurred_at + (? * INTERVAL '1 minute')) AS prior"
                        . ' WHERE prior.started_at IS NOT NULL';
                    $bindings[] = $stepWindow;
                }

                if ($conversionWindow !== null) {
                    $reachable = 'SELECT * FROM (' . $reachable . ') AS reached'
                        . " WHERE occurred_at <= started_at + (? * INTERVAL '1 minute')";
                    $bindings[] = $conversionWindow;
                }

                $ctes[] = $matched . ' AS (' . $reachable . ')';
            }

            if (! $unordered) {
                if ($index > 0 && $step['optional']) {
                    $previous = 'stage_' . ($index - 1);
                    $ctes[] = $stage . ' AS (SELECT DISTINCT ON (tracked_property_id, actor_kind, actor_id, id) *'
                        . ' FROM (SELECT * FROM ' . $matched . ' UNION ALL SELECT * FROM ' . $previous . ') AS paths'
                        . ' ORDER BY tracked_property_id, actor_kind, actor_id, id, started_at DESC)';
                } else {
                    $ctes[] = $stage . ' AS (SELECT * FROM ' . $matched . ')';
                }
            }

            if ($index === 0 && $dimension !== 'none') {
                $ctes[] = 'entry_dimensions AS (SELECT DISTINCT ON (tracked_property_id, actor_kind, actor_id)'
                    . ' tracked_property_id, actor_kind, actor_id, dimension_value FROM ' . $matched
                    . ' ORDER BY tracked_property_id, actor_kind, actor_id, occurred_at, id)';
            }

            $completion = $unordered ? 'finished_at' : 'occurred_at';
            $selectionOrder = $completion . ', started_at DESC, occurred_at, id';

            $actors = 'tracked_property_id, actor_kind, actor_id';
            $dimensionSelect = $dimension === 'none' ? 'NULL::text' : 'entry_dimensions.dimension_value';
            $dimensionJoin = $dimension === 'none' ? '' : ' JOIN entry_dimensions USING (' . $actors . ')';
            $dimensionGroup = $dimension === 'none' ? '' : ', entry_dimensions.dimension_value';

            if (! $step['optional']) {
                $summaries[] = 'SELECT ' . $index . ' AS stage_index, UPPER(currency) AS currency, ' . $dimensionSelect . ' AS breakdown_value,'
                    . ' COUNT(*) AS event_count, COUNT(*) AS matched_count, SUM(EXTRACT(EPOCH FROM completed_at - started_at)) AS duration_seconds,'
                    . ' SUM(revenue_minor) AS revenue_minor'
                    . ' FROM (SELECT DISTINCT ON (' . $actors . ') ' . $actors . ', currency, revenue_minor, ' . $completion . ' AS completed_at, started_at'
                    . ' FROM ' . $matched . ' ORDER BY ' . $actors . ', ' . $selectionOrder . ') AS reached'
                    . $dimensionJoin . ' GROUP BY UPPER(currency)' . $dimensionGroup;
            } else {
                $summaries[] = 'SELECT ' . $index . ' AS stage_index, UPPER(currency) AS currency, ' . $dimensionSelect . ' AS breakdown_value,'
                    . ' COUNT(*) AS event_count, 0 AS matched_count, 0::numeric AS duration_seconds, 0::numeric AS revenue_minor'
                    . ' FROM (SELECT DISTINCT ON (' . $actors . ') ' . $actors . ', currency'
                    . ' FROM ' . $stage . ' ORDER BY ' . $actors . ', ' . $selectionOrder . ') AS reached'
                    . $dimensionJoin . ' GROUP BY UPPER(currency)' . $dimensionGroup;
                $summaries[] = 'SELECT ' . $index . ' AS stage_index, UPPER(currency) AS currency, ' . $dimensionSelect . ' AS breakdown_value,'
                    . ' 0 AS event_count, COUNT(*) AS matched_count, SUM(EXTRACT(EPOCH FROM completed_at - started_at)) AS duration_seconds,'
                    . ' SUM(revenue_minor) AS revenue_minor'
                    . ' FROM (SELECT DISTINCT ON (' . $actors . ') ' . $actors . ', currency, revenue_minor, ' . $completion . ' AS completed_at, started_at'
                    . ' FROM ' . $matched . ' ORDER BY ' . $actors . ', ' . $selectionOrder . ') AS reached'
                    . $dimensionJoin . ' GROUP BY UPPER(currency)' . $dimensionGroup;
            }
        }

        if ($hasUnlinkedEntry) {
            $summaries[] = 'SELECT 0 AS stage_index, currency, breakdown_value, event_count, event_count AS matched_count,'
                . ' 0::double precision AS duration_seconds, revenue_minor FROM unlinked_entry';

            foreach ($steps as $index => $step) {
                if ($index === 0) {
                    continue;
                }

                if (! $step['optional']) {
                    break;
                }

                $summaries[] = 'SELECT ' . $index . ' AS stage_index, currency, breakdown_value, event_count, 0 AS matched_count,'
                    . ' 0::double precision AS duration_seconds, 0::numeric AS revenue_minor FROM unlinked_entry';
            }
        }

        $sql = 'WITH ' . implode(', ', $ctes) . ' ' . implode(' UNION ALL ', $summaries);
        $rows = ReportStatementTimeout::run($base->getModel()->getConnection(), fn (): array => $base->getModel()->getConnection()->select($sql, $bindings));

        foreach ($rows as $row) {
            $index = (int) $row->stage_index;
            $counts[$index] += (int) $row->event_count;
            $matchedCounts[$index] += (int) $row->matched_count;
            $durations[$index] += (float) $row->duration_seconds;

            if ($index === array_key_last($steps)) {
                $currency = SignalCurrency::code($row->currency);
                $revenues[$index][$currency] = ($revenues[$index][$currency] ?? 0) + (int) $row->revenue_minor;
            }

            if ($dimension !== 'none') {
                $value = $row->breakdown_value === null ? null : (string) $row->breakdown_value;
                $key = $value === null ? 'null' : 'value:' . $value;
                $breakdowns[$index][$key] ??= [
                    'value' => $value,
                    'count' => 0,
                    'matched_count' => 0,
                    'duration_seconds' => 0.0,
                    'revenue' => [],
                ];
                $breakdowns[$index][$key]['count'] += (int) $row->event_count;
                $breakdowns[$index][$key]['matched_count'] += (int) $row->matched_count;
                $breakdowns[$index][$key]['duration_seconds'] += (float) $row->duration_seconds;

                if ($index === array_key_last($steps)) {
                    $currency = SignalCurrency::code($row->currency);
                    $breakdowns[$index][$key]['revenue'][$currency] = ($breakdowns[$index][$key]['revenue'][$currency] ?? 0) + (int) $row->revenue_minor;
                }
            }
        }

        ksort($breakdowns[0]);

        return array_map(
            static fn (int $count, int $matchedCount, float $duration, array $revenue, array $breakdown): array => [
                'count' => $count,
                'matched_count' => $matchedCount,
                'average_duration_seconds' => $matchedCount > 0 ? round($duration / $matchedCount, 2) : null,
                'revenue' => $revenue,
                'breakdown' => $breakdown,
            ],
            $counts,
            $matchedCounts,
            $durations,
            $revenues,
            $breakdowns,
        );
    }

    /**
     * @return list<array{label:string,event_name:string|null,event_category:string|null,optional:bool,condition_match_type:string,conditions:array<int, array<string, mixed>>|null,goal_property_id:string|null,route_condition:array{field:string,operator:string,value:string}|null}>
     */
    private function resolveFunnelSteps(?SavedReportSnapshot $savedReport, ?string $trackedPropertyId): array
    {
        $steps = SavedSignalReportDefinition::funnelSteps($savedReport?->settings);

        if ($steps !== []) {
            return $this->resolveConfiguredSteps($steps, $trackedPropertyId);
        }

        $configuredSteps = config('signals.defaults.starter_funnel', []);

        if (! is_array($configuredSteps)) {
            return $this->defaultFunnelSteps();
        }

        $normalizedSteps = [];
        $configuredSteps = array_values($configuredSteps);
        $finalIndex = array_key_last($configuredSteps);

        foreach ($configuredSteps as $index => $step) {
            if (! is_array($step)) {
                continue;
            }

            $eventName = $step['event_name'] ?? null;

            if (! is_string($eventName) || $eventName === '') {
                $eventName = $index === $finalIndex
                    ? (string) config('signals.defaults.primary_outcome_event_name', 'conversion.completed')
                    : (string) config('signals.defaults.page_view_event_name', 'page_view');
            }

            $eventCategory = $step['event_category'] ?? null;

            $normalizedSteps[] = [
                'label' => is_string($step['label'] ?? null) && $step['label'] !== ''
                    ? $step['label']
                    : $this->defaultFunnelSteps()[$index]['label'] ?? 'Step ' . ($index + 1),
                'event_name' => $eventName,
                'event_category' => is_string($eventCategory) && $eventCategory !== ''
                    ? $eventCategory
                    : null,
                'optional' => false,
                'condition_match_type' => 'all',
                'conditions' => null,
                'goal_property_id' => null,
                'route_condition' => null,
            ];
        }

        if (count($normalizedSteps) >= 2) {
            return $normalizedSteps;
        }

        return $this->defaultFunnelSteps();
    }

    /**
     * @return list<array{label:string,event_name:string|null,event_category:string|null,optional:bool,condition_match_type:string,conditions:array<int, array<string, mixed>>|null,goal_property_id:string|null,route_condition:array{field:string,operator:string,value:string}|null}>
     */
    private function defaultFunnelSteps(): array
    {
        return [
            [
                'label' => 'Visited',
                'event_name' => (string) config('signals.defaults.page_view_event_name', 'page_view'),
                'event_category' => 'page_view',
                'optional' => false,
                'condition_match_type' => 'all',
                'conditions' => null,
                'goal_property_id' => null,
                'route_condition' => null,
            ],
            [
                'label' => 'Explored Further',
                'event_name' => (string) config('signals.defaults.page_view_event_name', 'page_view'),
                'event_category' => 'page_view',
                'optional' => false,
                'condition_match_type' => 'all',
                'conditions' => null,
                'goal_property_id' => null,
                'route_condition' => null,
            ],
            [
                'label' => 'Completed Outcome',
                'event_name' => (string) config('signals.defaults.primary_outcome_event_name', 'conversion.completed'),
                'event_category' => null,
                'optional' => false,
                'condition_match_type' => 'all',
                'conditions' => null,
                'goal_property_id' => null,
                'route_condition' => null,
            ],
        ];
    }

    /**
     * @param  list<array{label:string,step_type:string,optional:bool,event_name:string|null,event_category:string|null,goal_slug:string|null,route_name:string|null,condition_match_type:string,conditions:array<int, array<string, mixed>>|null}>  $steps
     * @return list<array{label:string,event_name:string|null,event_category:string|null,optional:bool,condition_match_type:string,conditions:array<int, array<string, mixed>>|null,goal_property_id:string|null,route_condition:array{field:string,operator:string,value:string}|null}>
     */
    private function resolveConfiguredSteps(array $steps, ?string $trackedPropertyId): array
    {
        $goalSlugs = array_values(array_unique(array_filter(array_map(
            static fn (array $step): ?string => $step['goal_slug'],
            $steps,
        ))));

        $goalsBySlug = $this->configuration->goalsBySlug($trackedPropertyId, $goalSlugs);

        $resolved = [];

        foreach ($steps as $step) {
            $goal = $step['step_type'] === 'goal' && $step['goal_slug'] !== null
                ? ($goalsBySlug[$step['goal_slug']] ?? null)
                : null;
            $route = $step['step_type'] === 'route' && $step['route_name'] !== null
                ? app(SignalRouteCatalog::class)->conditionForRouteName($step['route_name'])
                : null;

            $resolved[] = [
                'label' => $step['label'],
                'event_name' => match ($step['step_type']) {
                    'goal' => $goal instanceof GoalDefinition ? $goal->eventName : null,
                    'route' => $route !== null ? (string) config('signals.defaults.page_view_event_name', 'page_view') : null,
                    default => $step['event_name'],
                },
                'event_category' => match ($step['step_type']) {
                    'goal' => $goal instanceof GoalDefinition ? $goal->eventCategory : null,
                    'route' => 'page_view',
                    default => $step['event_category'],
                },
                'optional' => $step['optional'],
                'condition_match_type' => $step['step_type'] === 'goal' ? 'all' : $step['condition_match_type'],
                'conditions' => $step['step_type'] === 'goal' ? $goal?->conditions : $step['conditions'],
                'goal_property_id' => $goal?->trackedPropertyId,
                'route_condition' => $route,
            ];
        }

        return $resolved;
    }

    /**
     * @return Builder<SignalEvent>
     */
    private function baseQuery(?string $trackedPropertyId, ?string $from, ?string $until, ?string $signalSegmentId, ?string $cohortCteName = null): Builder
    {
        $query = $this->segmentReportFilter->applyToEventQuery(SignalEvent::query(), $signalSegmentId, $trackedPropertyId, $cohortCteName);
        ReportDateRange::forPropertyId($query, 'occurred_at', $from, $until, $trackedPropertyId);

        return $query;
    }

    private function rate(int $numerator, int $denominator): float
    {
        if ($denominator === 0) {
            return 0.0;
        }

        return round(($numerator / $denominator) * 100, 2);
    }

    /**
     * @return array{string|null, string|null}
     */
    private function resolveBounds(?string $from, ?string $until): array
    {
        if (filled($from) || filled($until)) {
            return [$from, $until];
        }

        $windowDays = max(1, (int) config('signals.reporting.funnel.default_window_days', 90));

        return [
            CarbonImmutable::now()->subDays($windowDays)->toDateString(),
            CarbonImmutable::now()->toDateString(),
        ];
    }
}
