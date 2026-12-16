<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Queries;

use AIArmada\Signals\Features\Ingestion\Api\EventMetric;
use AIArmada\Signals\Features\Ingestion\Api\EventMetricQuery;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

final readonly class CalculateEventMetric implements EventMetricQuery
{
    public function value(EventMetric $rule): float
    {
        $query = $this->queryForRule($rule);

        if ($rule->metricKey === 'conversion_rate') {
            $totals = $query
                ->selectRaw('COUNT(DISTINCT (' . ReportActor::EVENT_KEY . ')) as visitors')
                ->selectRaw(ReportActor::CONVERTED_VISITORS . ' as converted_visitors')
                ->toBase()
                ->first();

            return ReportActor::conversionRate((int) ($totals->converted_visitors ?? 0), (int) ($totals->visitors ?? 0));
        }

        return match ($rule->metricKey) {
            'events', 'event_count' => (float) $query->count(),
            'page_views' => (float) (clone $query)->where('event_category', 'page_view')->count(),
            'conversions' => (float) (clone $query)->where('event_category', 'conversion')->count(),
            'revenue_minor' => $this->sumDatabaseRevenue($query, $rule->revenueCurrency),
            default => $this->propertyMetricValue($query, $rule->metricKey),
        };
    }

    /**
     * @return array<int, float>
     */
    public function bucketedValues(EventMetric $rule, int $windowCount): array
    {
        if ($windowCount < 1) {
            return [];
        }

        $until = $rule->until ?? CarbonImmutable::now();
        $from = $until->subMinutes($rule->timeframeMinutes * $windowCount);
        $query = $this->queryForRule($rule, $from, $until);
        $property = $this->parsePropertyMetric($rule->metricKey);
        $bucketSql = '(? - 1 - FLOOR(EXTRACT(EPOCH FROM (occurred_at - ?::timestamptz)) / (? * 60)))::int AS bucket_index';

        $query->selectRaw($bucketSql, [$windowCount, $from->format('Y-m-d H:i:s.uP'), $rule->timeframeMinutes])
            ->selectRaw('COUNT(*) as metric_count')
            ->selectRaw("COUNT(*) FILTER (WHERE event_category = 'page_view') as metric_page_views")
            ->selectRaw("COUNT(*) FILTER (WHERE event_category = 'conversion') as metric_conversions")
            ->selectRaw('COUNT(DISTINCT (' . ReportActor::EVENT_KEY . ')) as metric_visitors')
            ->selectRaw(ReportActor::CONVERTED_VISITORS . ' as metric_converted')
            ->selectRaw('COALESCE(SUM(revenue_minor) FILTER (WHERE UPPER(currency) = ?), 0) as metric_revenue', [$rule->revenueCurrency ?? '']);

        if ($property !== null) {
            [$caseSql, $caseBindings] = $this->propertyCaseExpression($property[1]);
            $query->selectRaw('COALESCE(SUM(' . $caseSql . '), 0) as metric_property_sum', $caseBindings)
                ->selectRaw('COUNT(' . $caseSql . ') as metric_property_count', $caseBindings)
                ->selectRaw('MIN(' . $caseSql . ') as metric_property_min', $caseBindings)
                ->selectRaw('MAX(' . $caseSql . ') as metric_property_max', $caseBindings);
        }

        $rows = $query->toBase()->groupByRaw('bucket_index')->get();
        $byBucket = [];

        foreach ($rows as $row) {
            $byBucket[(int) $row->bucket_index] = $row;
        }

        $values = [];

        for ($index = 0; $index < $windowCount; $index++) {
            $values[$index] = isset($byBucket[$index]) ? $this->bucketMetricValue($rule, $byBucket[$index], $property) : 0.0;
        }

        return $values;
    }

    /** @param array{string, string}|null $property */
    private function bucketMetricValue(EventMetric $rule, object $row, ?array $property): float
    {
        if ($property !== null) {
            $sum = (float) ($row->metric_property_sum ?? 0);
            $count = (int) ($row->metric_property_count ?? 0);

            return match ($property[0]) {
                'property_sum' => $sum,
                'property_avg' => $count > 0 ? $sum / $count : 0.0,
                'property_min' => (float) ($row->metric_property_min ?? 0),
                'property_max' => (float) ($row->metric_property_max ?? 0),
                default => 0.0,
            };
        }

        return match ($rule->metricKey) {
            'events', 'event_count' => (float) ($row->metric_count ?? 0),
            'page_views' => (float) ($row->metric_page_views ?? 0),
            'conversions' => (float) ($row->metric_conversions ?? 0),
            'revenue_minor' => (float) ($row->metric_revenue ?? 0),
            'conversion_rate' => ReportActor::conversionRate((int) ($row->metric_converted ?? 0), (int) ($row->metric_visitors ?? 0)),
            default => 0.0,
        };
    }

    /**
     * @param  Builder<SignalEvent>  $query
     */
    private function sumDatabaseRevenue(Builder $query, ?string $currency): float
    {
        if ($currency === null) {
            return 0.0;
        }

        return (float) $query
            ->whereRaw('UPPER(currency) = ?', [$currency])
            ->sum('revenue_minor');
    }

    /**
     * @param  Builder<SignalEvent>  $query
     */
    private function propertyMetricValue(Builder $query, string $metricKey): float
    {
        $property = $this->parsePropertyMetric($metricKey);

        if ($property === null) {
            return 0.0;
        }

        [$aggregate, $propertyKey] = $property;
        [$caseSql, $caseBindings] = $this->propertyCaseExpression($propertyKey);
        $row = $query->toBase()
            ->selectRaw('COALESCE(SUM(' . $caseSql . '), 0) as metric_sum', $caseBindings)
            ->selectRaw('COUNT(' . $caseSql . ') as metric_count', $caseBindings)
            ->selectRaw('MIN(' . $caseSql . ') as metric_min', $caseBindings)
            ->selectRaw('MAX(' . $caseSql . ') as metric_max', $caseBindings)
            ->first();
        $count = (int) ($row->metric_count ?? 0);
        $sum = (float) ($row->metric_sum ?? 0);

        return match ($aggregate) {
            'property_sum' => $sum,
            'property_avg' => $count > 0 ? $sum / $count : 0.0,
            'property_min' => (float) ($row->metric_min ?? 0),
            'property_max' => (float) ($row->metric_max ?? 0),
            default => 0.0,
        };
    }

    /** @return array{string, string}|null */
    private function parsePropertyMetric(string $metricKey): ?array
    {
        if (! str_contains($metricKey, ':')) {
            return null;
        }

        [$aggregate, $propertyKey] = explode(':', $metricKey, 2);

        return in_array($aggregate, ['property_sum', 'property_avg', 'property_min', 'property_max'], true) ? [$aggregate, $propertyKey] : null;
    }

    /** @return array{literal-string, list<string>} */
    private function propertyCaseExpression(string $propertyKey): array
    {
        return ["CASE WHEN jsonb_typeof(properties -> ?) = 'number' THEN (properties ->> ?)::double precision END", [$propertyKey, $propertyKey]];
    }

    /**
     * @return Builder<SignalEvent>
     */
    private function queryForRule(EventMetric $rule, ?CarbonImmutable $from = null, ?CarbonImmutable $until = null): Builder
    {
        $query = $this->baseQuery($rule, $from, $until);

        foreach ($this->propertyConditions($rule) as $condition) {
            [$sql, $bindings] = $this->conditionFragment($condition['key'], $condition['operator'], $condition['value']);
            $query->whereRaw($sql, $bindings);
        }

        return $query;
    }

    /** @return list<array{key:string,operator:string,value:mixed}> */
    private function propertyConditions(EventMetric $rule): array
    {
        $filters = $this->eventFilters($rule);
        $conditions = $filters['properties'] ?? ($filters['property_conditions'] ?? []);
        $normalized = [];

        if (! is_array($conditions)) {
            return [];
        }

        foreach ($conditions as $key => $condition) {
            if (is_array($condition)) {
                $propertyKey = is_string($condition['key'] ?? null) ? $condition['key'] : null;
                $operator = is_string($condition['operator'] ?? null) ? $condition['operator'] : 'eq';
                $expected = $condition['value'] ?? null;
            } else {
                $propertyKey = is_string($key) ? $key : null;
                $operator = 'eq';
                $expected = $condition;
            }

            if ($propertyKey !== null) {
                $normalized[] = ['key' => $propertyKey, 'operator' => $operator, 'value' => $expected];
            }
        }

        return $normalized;
    }

    /**
     * @return Builder<SignalEvent>
     */
    private function baseQuery(EventMetric $rule, ?CarbonImmutable $from = null, ?CarbonImmutable $until = null): Builder
    {
        $until ??= $rule->until ?? CarbonImmutable::now();
        $from ??= $until->subMinutes($rule->timeframeMinutes);

        return SignalEvent::query()
            ->forOwner()
            ->whereNotIn('event_name', SignalEvent::EXPERIENCE_RECORDING_EVENTS)
            ->when(
                filled($rule->trackedPropertyId),
                fn (Builder $query): Builder => $query->where('tracked_property_id', $rule->trackedPropertyId)
            )
            ->when(
                $this->eventNames($rule) !== [],
                fn (Builder $query): Builder => $query->whereIn('event_name', $this->eventNames($rule)),
            )
            ->when(
                $this->eventCategories($rule) !== [],
                fn (Builder $query): Builder => $query->whereIn('event_category', $this->eventCategories($rule)),
            )
            ->where('occurred_at', '>=', $from->format('Y-m-d H:i:s.uP'))
            ->where('occurred_at', '<', $until->format('Y-m-d H:i:s.uP'));
    }

    /** @return array<string, mixed> */
    private function eventFilters(EventMetric $rule): array
    {
        return $rule->eventFilters;
    }

    /** @return list<string> */
    private function eventNames(EventMetric $rule): array
    {
        $names = $this->eventFilters($rule)['event_names'] ?? [];

        return is_array($names) ? array_values(array_filter($names, 'is_string')) : [];
    }

    /** @return list<string> */
    private function eventCategories(EventMetric $rule): array
    {
        $categories = $this->eventFilters($rule)['event_categories'] ?? [];

        return is_array($categories) ? array_values(array_filter($categories, 'is_string')) : [];
    }

    /** @return array{literal-string, list<mixed>} */
    private function conditionFragment(string $key, string $operator, mixed $expected): array
    {
        if ($operator === 'in') {
            if (! is_array($expected) || $expected === []) {
                return ['1 = 0', []];
            }

            $parts = [];
            $bindings = [];

            foreach ($expected as $element) {
                [$sql, $elementBindings] = $this->typedEquality($key, $element);
                $parts[] = $sql;
                $bindings = [...$bindings, ...$elementBindings];
            }

            return ['(' . implode(' OR ', $parts) . ')', $bindings];
        }

        if ($operator === 'contains') {
            if (! is_string($expected)) {
                return ['1 = 0', []];
            }

            return ["COALESCE(jsonb_typeof(properties -> ?) = 'string' AND strpos(properties ->> ?, ?) > 0, false)", [$key, $key, $expected]];
        }

        if (is_numeric($expected)) {
            [$numericSql, $numericBindings] = $this->numericExpression($key);
            $expectedFloat = (float) $expected;

            $sql = match ($operator) {
                '>', 'gt' => "COALESCE(({$numericSql}) > ?, false)",
                '>=', 'gte' => "COALESCE(({$numericSql}) >= ?, false)",
                '<', 'lt' => "COALESCE(({$numericSql}) < ?, false)",
                '<=', 'lte' => "COALESCE(({$numericSql}) <= ?, false)",
                '!=', '<>', 'not_eq' => "NOT COALESCE(({$numericSql}) = ?, false)",
                default => "COALESCE(({$numericSql}) = ?, false)",
            };

            return [$sql, [...$numericBindings, $expectedFloat]];
        }

        [$equalitySql, $equalityBindings] = $this->typedEquality($key, $expected);

        if (in_array($operator, ['!=', '<>', 'not_eq'], true)) {
            return ['NOT (' . $equalitySql . ')', $equalityBindings];
        }

        return [$equalitySql, $equalityBindings];
    }

    /** @return array{literal-string, list<string>} */
    private function numericExpression(string $key): array
    {
        $pattern = '^\s*[+-]?((\d+(\.\d*)?)|(\.\d+))([eE][+-]?\d+)?\s*$';
        $sql = "CASE WHEN COALESCE(jsonb_typeof(properties -> ?) = 'number', false) THEN (properties ->> ?)::double precision"
            . " WHEN COALESCE(jsonb_typeof(properties -> ?) = 'string', false) AND COALESCE((properties ->> ?) ~ ?, false) THEN (properties ->> ?)::double precision END";

        return [$sql, [$key, $key, $key, $key, $pattern, $key]];
    }

    /** @return array{literal-string, list<mixed>} */
    private function typedEquality(string $key, mixed $expected): array
    {
        if (is_int($expected) || is_float($expected)) {
            return ['COALESCE((properties -> ?) = CAST(? AS jsonb), false)', [$key, json_encode($expected, JSON_THROW_ON_ERROR)]];
        }

        if (is_string($expected)) {
            return ["COALESCE(jsonb_typeof(properties -> ?) = 'string' AND (properties ->> ?) = ?, false)", [$key, $key, $expected]];
        }

        if ($expected === null) {
            return ['((properties -> ?) IS NULL OR COALESCE(jsonb_typeof(properties -> ?) = \'null\', false))', [$key, $key]];
        }

        return ['COALESCE((properties -> ?) = CAST(? AS jsonb), false)', [$key, json_encode($expected, JSON_THROW_ON_ERROR)]];
    }
}
