<?php

declare(strict_types=1);

namespace AIArmada\Signals\Support;

use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;

final class AnalyticsComparison
{
    /**
     * @param  array{rows: list<array{dimensions: array<string, string|null>, value: string|null}>, truncated: bool, currency: string|null, error?: string}  $current
     * @param  array{rows: list<array{dimensions: array<string, string|null>, value: string|null}>, truncated: bool, currency: string|null, error?: string}  $previous
     * @return array{delta: int, drivers: list<array{dimensions: array<string, string|null>, current: int, previous: int, delta: int}>}|null
     */
    public static function summarize(AnalyticsQuery $query, array $current, array $previous): ?array
    {
        if (isset($current['error']) || isset($previous['error']) || $current['truncated'] || $previous['truncated']
            || $current['currency'] !== $previous['currency']
            || ! in_array($query->metric, ['count', 'conversions', 'sum'], true)
            || array_intersect($query->dimensions, [...AnalyticsQuery::PRECISE_GEOGRAPHY, 'heatmap_cell', 'scroll_depth']) !== []
            || ($query->metric === 'sum' && ! in_array($query->field, AnalyticsQuery::NUMERIC_FIELDS, true))
            || (in_array($query->field, ['revenue_minor', 'refunded_minor', 'net_revenue_minor'], true) && $current['currency'] === null)) {
            return null;
        }

        $groups = [];

        foreach (['current' => $current['rows'], 'previous' => $previous['rows']] as $period => $rows) {
            foreach ($rows as $row) {
                $value = filter_var($row['value'], FILTER_VALIDATE_INT);

                if ($value === false) {
                    return null;
                }

                $dimensions = $row['dimensions'];
                ksort($dimensions);
                $key = json_encode($dimensions, JSON_THROW_ON_ERROR);
                $groups[$key] ??= ['dimensions' => $dimensions, 'current' => 0, 'previous' => 0];
                $groups[$key][$period] = $value;
            }
        }

        $delta = 0;
        $drivers = [];

        foreach ($groups as $key => $group) {
            $change = self::subtract($group['current'], $group['previous']);

            if ($change === null) {
                return null;
            }

            $total = self::add($delta, $change);

            if ($total === null) {
                return null;
            }

            $delta = $total;

            if ($change !== 0) {
                $drivers[$key] = [...$group, 'delta' => $change];
            }
        }

        uksort($drivers, static function (string $left, string $right) use ($drivers): int {
            return abs($drivers[$right]['delta']) <=> abs($drivers[$left]['delta']) ?: strcmp($left, $right);
        });

        return ['delta' => $delta, 'drivers' => array_values(array_slice($drivers, 0, 5))];
    }

    private static function subtract(int $a, int $b): ?int
    {
        if (($b > 0 && $a < PHP_INT_MIN + $b) || ($b < 0 && $a > PHP_INT_MAX + $b)) {
            return null;
        }

        return $a - $b;
    }

    private static function add(int $a, int $b): ?int
    {
        if (($b > 0 && $a > PHP_INT_MAX - $b) || ($b < 0 && $a < PHP_INT_MIN - $b)) {
            return null;
        }

        return $a + $b;
    }
}
