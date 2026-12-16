<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Alerts\Queries;

use AIArmada\Signals\Features\Alerts\Models\SignalAlertRule;
use AIArmada\Signals\Features\Ingestion\Api\EventMetric;
use AIArmada\Signals\Features\Ingestion\Api\EventMetricQuery;
use Carbon\CarbonImmutable;

final readonly class SignalAlertEvaluator implements AlertEvaluator
{
    public function __construct(private EventMetricQuery $metrics) {}

    /**
     * @return array{matched: bool, metric_value: float, context: array<string, mixed>}
     */
    public function evaluate(SignalAlertRule $rule, ?string $revenueCurrency = null): array
    {
        $now = CarbonImmutable::now();
        $mode = $rule->comparisonMode();
        $current = $mode === 'threshold' ? $this->read($rule, $now, $revenueCurrency) : 0.0;
        $value = $current;
        $available = true;
        $context = [
            'metric_key' => $rule->metric_key,
            'timeframe_minutes' => $rule->timeframe_minutes,
            'tracked_property_id' => $rule->tracked_property_id,
            'evaluated_at' => $now->toIso8601String(),
            'comparison_mode' => $mode,
            'current_value' => $current,
        ];

        if ($mode !== 'threshold') {
            $bucketed = $this->metrics->bucketedValues(new EventMetric(
                metricKey: $rule->metric_key,
                trackedPropertyId: $rule->tracked_property_id,
                timeframeMinutes: $rule->timeframe_minutes,
                eventFilters: $rule->event_filters ?? [],
                revenueCurrency: $rule->metric_key === 'revenue_minor' ? ($revenueCurrency ?? $rule->revenueCurrency()) : null,
                until: $now,
            ), $rule->baselineWindows() + 1);
            $current = $bucketed[0] ?? $current;
            $value = $current;
            $context['current_value'] = $current;
            $samples = array_slice($bucketed, 1);

            $mean = array_sum($samples) / count($samples);
            $delta = $current - $mean;
            $deviation = sqrt(array_sum(array_map(static fn (float $sample): float => ($sample - $mean) ** 2, $samples)) / count($samples));
            $context['baseline_mean'] = $mean;
            $context['baseline_standard_deviation'] = $deviation;
            $context['baseline_windows'] = count($samples);
            $context['absolute_change'] = $delta;

            $available = match ($mode) {
                'percent_change' => $mean !== 0.0,
                'z_score' => $deviation > 0.0,
                default => true,
            };

            $value = match ($mode) {
                'absolute_change' => $delta,
                'percent_change' => $available ? 100 * $delta / abs($mean) : 0.0,
                'z_score' => $available ? $delta / $deviation : 0.0,
                default => $current,
            };
        }

        $available = $available && is_finite($value);
        $context['comparison_available'] = $available;

        return [
            'matched' => $available && $this->compare($value, $rule->operator, $rule->threshold),
            'metric_value' => $available ? $value : 0.0,
            'context' => $context,
        ];
    }

    private function read(SignalAlertRule $rule, CarbonImmutable $until, ?string $currency): float
    {
        return $this->metrics->value(new EventMetric(
            metricKey: $rule->metric_key,
            trackedPropertyId: $rule->tracked_property_id,
            timeframeMinutes: $rule->timeframe_minutes,
            eventFilters: $rule->event_filters ?? [],
            revenueCurrency: $rule->metric_key === 'revenue_minor' ? ($currency ?? $rule->revenueCurrency()) : null,
            until: $until,
        ));
    }

    private function compare(float $actual, string $operator, float $expected): bool
    {
        return match ($operator) {
            '>', 'gt' => $actual > $expected,
            '>=', 'gte' => $actual >= $expected,
            '<', 'lt' => $actual < $expected,
            '<=', 'lte' => $actual <= $expected,
            '!=', '<>', 'not_eq' => $actual !== $expected,
            '=', '==', 'eq' => $actual === $expected,
            default => $actual === $expected,
        };
    }
}
