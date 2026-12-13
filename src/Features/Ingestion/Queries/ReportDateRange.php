<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Queries;

use AIArmada\CommerceSupport\Support\IdentifierExpression;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

final class ReportDateRange
{
    /**
     * @template TModel of SignalEvent|SignalIdentity|SignalSession
     *
     * @param  Builder<TModel>  $query
     * @param  'occurred_at'|'started_at'|'last_seen_at'  $timestamp
     * @return Builder<TModel>
     */
    public static function apply(Builder $query, string $timestamp, ?string $from, ?string $until): Builder
    {
        if (! filled($from) && ! filled($until)) {
            return $query;
        }

        $fromDate = filled($from) ? CarbonImmutable::parse($from)->toDateString() : null;
        $untilDate = filled($until) ? CarbonImmutable::parse($until)->toDateString() : null;
        $model = $query->getModel();

        return $query->whereHas('trackedProperty', function (Builder $property) use ($model, $timestamp, $fromDate, $untilDate): void {
            $propertyModel = $property->getModel();
            $column = $model->qualifyColumn($timestamp);
            $timezone = $propertyModel->qualifyColumn('timezone');

            $property->whereRaw(new IdentifierExpression('%s IS NOT DISTINCT FROM %s', [$model->qualifyColumn('owner_type'), $propertyModel->qualifyColumn('owner_type')]))
                ->whereRaw(new IdentifierExpression('%s IS NOT DISTINCT FROM %s', [$model->qualifyColumn('owner_id'), $propertyModel->qualifyColumn('owner_id')]));

            if ($fromDate !== null) {
                $property->whereRaw(new IdentifierExpression('%s >= timezone(%s, ?::date::timestamp)', [$column, $timezone]), [$fromDate]);
            }

            if ($untilDate !== null) {
                $property->whereRaw(new IdentifierExpression('%s < timezone(%s, (?::date + 1)::timestamp)', [$column, $timezone]), [$untilDate]);
            }
        });
    }

    /**
     * @template TModel of SignalEvent|SignalIdentity|SignalSession
     *
     * @param  Builder<TModel>  $query
     * @param  'occurred_at'|'started_at'|'last_seen_at'  $timestamp
     * @return Builder<TModel>
     */
    public static function forProperty(Builder $query, string $timestamp, ?string $from, ?string $until, TrackedProperty $property): Builder
    {
        $query->where('tracked_property_id', $property->id)
            ->where('owner_type', $property->owner_type)->where('owner_id', $property->owner_id);

        if (filled($from)) {
            $query->whereRaw(new IdentifierExpression('%s >= timezone(?, ?::date::timestamp)', [$query->getModel()->qualifyColumn($timestamp)]), [$property->timezone, CarbonImmutable::parse($from)->toDateString()]);
        }

        if (filled($until)) {
            $query->whereRaw(new IdentifierExpression('%s < timezone(?, (?::date + 1)::timestamp)', [$query->getModel()->qualifyColumn($timestamp)]), [$property->timezone, CarbonImmutable::parse($until)->toDateString()]);
        }

        return $query;
    }
}
