<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Queries;

use AIArmada\Signals\Support\SavedSignalReportDefinition;
use InvalidArgumentException;

final class UnorderedFunnelStages
{
    /**
     * @param  list<bool>  $optional
     * @return array{ctes:list<string>,bindings:list<int>}
     */
    public static function build(array $optional, ?int $windowMinutes): array
    {
        if (count($optional) > SavedSignalReportDefinition::MAX_UNORDERED_STEPS) {
            throw new InvalidArgumentException('Unordered funnels exceed the maximum supported step count.');
        }

        $actors = 'tracked_property_id, actor_kind, actor_id';
        $columns = 'tracked_property_id, id, occurred_at, currency, revenue_minor, actor_kind, actor_id, dimension_value';
        $candidates = [];
        $ctes = [];
        $bindings = [];

        foreach ($optional as $index => $skip) {
            $candidates[] = 'SELECT ' . $columns . ', ' . (1 << $index) . '::bigint AS step_bit FROM candidate_' . $index;
        }

        $ctes[] = 'unordered_events AS (SELECT ' . $columns . ', bit_or(step_bit) AS event_mask FROM ('
            . implode(' UNION ALL ', $candidates) . ') AS candidates GROUP BY ' . $columns . ')';
        $ctes[] = 'stage_0_matched AS (SELECT *, occurred_at AS started_at, occurred_at AS finished_at FROM candidate_0)';
        $ctes[] = 'stage_0 AS (SELECT * FROM stage_0_matched)';
        $requiredMask = 1;

        foreach ($optional as $index => $skip) {
            if ($index === 0) {
                continue;
            }

            $bit = 1 << $index;
            $mask = $requiredMask | $bit;
            $stage = 'stage_' . $index;
            $subsets = $stage . '_subsets';
            $thresholds = $stage . '_thresholds';
            $timeline = $stage . '_timeline';
            $windows = $stage . '_windows';
            $chosen = $stage . '_chosen';
            $counts = $stage . '_counts';
            $matched = $stage . '_matched';

            $ctes[] = $subsets . ' AS (SELECT subset, bit_count(subset::bit(64))::int AS needed'
                . ' FROM generate_series(1::bigint, ' . $mask . '::bigint) AS masks(subset)'
                . ' WHERE (subset & ' . $mask . '::bigint) = subset)';

            $eligible = $stage . '_eligible_actors';
            $priorStage = 'stage_' . ($index - 1);
            $priorJoin = $skip ? '' : ' AND EXISTS (SELECT 1 FROM ' . $priorStage . ' AS prior_stage WHERE prior_stage.tracked_property_id = unordered_events.tracked_property_id AND prior_stage.actor_kind = unordered_events.actor_kind AND prior_stage.actor_id = unordered_events.actor_id)';

            $ctes[] = $eligible . ' AS (SELECT ' . $actors . ' FROM unordered_events WHERE (event_mask & ' . $mask . '::bigint) <> 0' . $priorJoin
                . ' GROUP BY ' . $actors . ' HAVING (bit_or(event_mask) & ' . $mask . '::bigint) = ' . $mask . '::bigint AND COUNT(*) >= bit_count(' . $mask . '::bit(64)))';

            $ctes[] = $thresholds . ' AS (SELECT ' . $actors . ', subset, occurred_at, MAX(needed_at) AS needed_at FROM ('
                . ' SELECT e.tracked_property_id, e.actor_kind, e.actor_id, subset, e.occurred_at, LAG(e.occurred_at, needed - 1)'
                . ' OVER (PARTITION BY e.tracked_property_id, e.actor_kind, e.actor_id, subset ORDER BY e.occurred_at, e.id) AS needed_at'
                . ' FROM unordered_events AS e JOIN ' . $eligible . ' USING (' . $actors . ') CROSS JOIN ' . $subsets . ' WHERE (e.event_mask & subset) <> 0'
                . ' ) AS observations GROUP BY ' . $actors . ', subset, occurred_at)';

            $ctes[] = $timeline . ' AS (SELECT days.*, s.subset, MAX(t.needed_at)'
                . ' OVER (PARTITION BY days.tracked_property_id, days.actor_kind, days.actor_id, s.subset ORDER BY days.occurred_at'
                . ' ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) AS needed_at'
                . ' FROM (SELECT DISTINCT e.tracked_property_id, e.actor_kind, e.actor_id, e.occurred_at FROM unordered_events AS e JOIN ' . $eligible . ' USING (' . $actors . ') WHERE (e.event_mask & ' . $mask . '::bigint) <> 0) AS days'
                . ' CROSS JOIN ' . $subsets . ' AS s LEFT JOIN ' . $thresholds . ' AS t'
                . ' ON t.tracked_property_id = days.tracked_property_id AND t.actor_kind = days.actor_kind'
                . ' AND t.actor_id = days.actor_id AND t.subset = s.subset AND t.occurred_at = days.occurred_at)';

            $ctes[] = $windows . ' AS (SELECT ' . $actors . ', occurred_at AS finished_at, MIN(needed_at) AS started_at'
                . ' FROM ' . $timeline . ' GROUP BY ' . $actors . ', occurred_at HAVING COUNT(needed_at) = COUNT(*))';

            $windowFilter = '';

            if ($windowMinutes !== null) {
                $windowFilter = " WHERE finished_at <= started_at + (? * INTERVAL '1 minute')";
                $bindings[] = $windowMinutes;
            }

            $ctes[] = $chosen . ' AS (SELECT DISTINCT ON (' . $actors . ') * FROM ' . $windows . $windowFilter
                . ' ORDER BY ' . $actors . ', finished_at, started_at DESC)';

            $ctes[] = $counts . ' AS (SELECT w.tracked_property_id, w.actor_kind, w.actor_id, s.subset, s.needed, COUNT(*) AS available'
                . ' FROM ' . $chosen . ' AS w JOIN unordered_events AS e USING (' . $actors . ')'
                . ' JOIN ' . $subsets . ' AS s ON (e.event_mask & s.subset) <> 0'
                . ' WHERE e.occurred_at BETWEEN w.started_at AND w.finished_at AND (s.subset & ' . $requiredMask . '::bigint) = s.subset'
                . ' GROUP BY w.tracked_property_id, w.actor_kind, w.actor_id, s.subset, s.needed)';

            $ctes[] = $matched . ' AS (SELECT DISTINCT ON (e.tracked_property_id, e.actor_kind, e.actor_id)'
                . ' e.tracked_property_id, e.id, e.occurred_at, e.currency, e.revenue_minor, e.actor_kind, e.actor_id, e.dimension_value, w.started_at, w.finished_at'
                . ' FROM ' . $chosen . ' AS w JOIN unordered_events AS e USING (' . $actors . ')'
                . ' WHERE e.occurred_at BETWEEN w.started_at AND w.finished_at AND (e.event_mask & ' . $bit . '::bigint) <> 0'
                . ' AND NOT EXISTS (SELECT 1 FROM ' . $counts . ' AS s WHERE s.tracked_property_id = e.tracked_property_id'
                . ' AND s.actor_kind = e.actor_kind AND s.actor_id = e.actor_id'
                . ' AND s.available < s.needed + CASE WHEN (e.event_mask & s.subset) <> 0 THEN 1 ELSE 0 END)'
                . ' ORDER BY e.tracked_property_id, e.actor_kind, e.actor_id, e.occurred_at, e.id)';

            if ($skip) {
                $ctes[] = $stage . ' AS (SELECT * FROM stage_' . ($index - 1) . ')';
            } else {
                $ctes[] = $stage . ' AS (SELECT * FROM ' . $matched . ')';
                $requiredMask = $mask;
            }
        }

        return ['ctes' => $ctes, 'bindings' => $bindings];
    }
}
