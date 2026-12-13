<?php

declare(strict_types=1);

namespace AIArmada\Signals\Support;

use AIArmada\CommerceSupport\Support\IdentifierExpression;
use AIArmada\Signals\Features\Ingestion\Api\TelemetryRead;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use stdClass;

/**
 * Shared currency-explicit revenue helpers for Signals reporting.
 *
 * Revenue is always presented either as a scalar amount together with the
 * reporting currency of a single tracked property, or as a map keyed by
 * currency when the scope spans multiple properties.
 */
final class SignalReportRevenue
{
    /**
     * @param  array<string, int>  $revenueByCurrency
     * @return array{revenue_minor:int, currency:string}|array{revenue:array<string, int>}
     */
    public static function shape(?string $trackedPropertyId, array $revenueByCurrency, ?string $propertyCurrency = null): array
    {
        if ($trackedPropertyId === null || $trackedPropertyId === '') {
            return ['revenue' => $revenueByCurrency];
        }

        $currency = $propertyCurrency ?? self::propertyCurrency($trackedPropertyId);

        return [
            'revenue_minor' => $revenueByCurrency[$currency] ?? 0,
            'currency' => $currency,
        ];
    }

    public static function propertyCurrency(?string $trackedPropertyId): string
    {
        if ($trackedPropertyId === null || $trackedPropertyId === '') {
            return SignalCurrency::default();
        }

        return app(TelemetryRead::class)->propertyCurrency($trackedPropertyId) ?? SignalCurrency::default();
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return array<string, int>
     */
    public static function byCurrency(Builder $query, string $amountColumn = 'revenue_minor'): array
    {
        $rows = $query
            ->selectRaw('UPPER(currency) as currency')
            ->addSelect(new IdentifierExpression('COALESCE(SUM(%s), 0) as revenue_minor', [$amountColumn]))
            ->groupByRaw('UPPER(currency)')
            ->toBase()
            ->get();

        return self::fromCurrencyRows($rows->all());
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     */
    public static function sumForCurrency(Builder $query, string $currency): int
    {
        return (int) $query
            ->whereRaw('UPPER(currency) = ?', [$currency])
            ->sum('revenue_minor');
    }

    /**
     * SQL aggregate summing event revenue only when the event currency
     * matches its tracked property's reporting currency. Unexpected
     * foreign-currency rows contribute zero instead of silently merging
     * into the property total.
     */
    public static function conditionalRevenueExpression(string $amountColumn = 'revenue_minor'): IdentifierExpression
    {
        $tables = config('signals.database.tables', []);
        $prefix = config('signals.database.table_prefix', 'signal_');
        $events = $tables['events'] ?? $prefix . 'events';
        $properties = $tables['tracked_properties'] ?? $prefix . 'tracked_properties';

        return new IdentifierExpression(
            "SUM(CASE WHEN UPPER(%s) = COALESCE((SELECT UPPER(%s) FROM %s WHERE %s = %s), '') THEN %s ELSE 0 END)",
            [$events . '.currency', $properties . '.currency', $properties, $properties . '.id', $events . '.tracked_property_id', $events . '.' . $amountColumn],
            [2],
        );
    }

    /**
     * @param  array<int, stdClass>  $rows
     * @return array<string, int>
     */
    public static function fromCurrencyRows(array $rows): array
    {
        $revenue = [];

        foreach ($rows as $row) {
            $currency = SignalCurrency::normalize($row->currency ?? null);

            if ($currency === null) {
                continue;
            }

            $revenue[$currency] = ($revenue[$currency] ?? 0) + (int) ($row->revenue_minor ?? 0);
        }

        ksort($revenue);

        return $revenue;
    }
}
