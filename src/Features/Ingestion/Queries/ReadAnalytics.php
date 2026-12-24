<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Queries;

use AIArmada\CommerceSupport\Support\IdentifierExpression;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Contracts\ResolvedPrivacyPolicy;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsRead;
use AIArmada\Signals\Features\Ingestion\Api\ConsentBasis;
use AIArmada\Signals\Features\Ingestion\Api\PurposePolicy;
use AIArmada\Signals\Features\Ingestion\Api\SignalPurpose;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Api\ProjectionHealth;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyMetric;
use AIArmada\Signals\Support\ReportingPrivacy;
use AIArmada\Signals\Support\ReportStatementTimeout;
use AIArmada\Signals\Support\SignalCondition;
use AIArmada\Signals\Support\SignalCurrency;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class ReadAnalytics implements AnalyticsRead
{
    public function __construct(
        private SignalSegmentReportFilter $segments,
        private ProjectionHealth $projections,
        private ReadSignalConsent $consent,
    ) {}

    public function query(AnalyticsQuery $specification): array
    {
        return $this->read($specification, $specification->limit, isExport: false);
    }

    public function queryForExport(AnalyticsQuery $specification): array
    {
        $specification->assertExportable();

        return $this->read($specification, 10000, 30_000, isExport: true);
    }

    /** @return array{rows: list<array{dimensions: array<string, string|null>, value: string|null}>, truncated: bool, currency: string|null} */
    private function read(AnalyticsQuery $specification, int $limit, ?int $timeoutMs = null, bool $isExport = false): array
    {
        return ReportStatementTimeout::run((new SignalEvent)->getConnection(), fn (): array => $this->executeRead($specification, $limit, $isExport), $timeoutMs);
    }

    /** @return array{rows: list<array{dimensions: array<string, string|null>, value: string|null}>, truncated: bool, currency: string|null} */
    private function executeRead(AnalyticsQuery $specification, int $limit, bool $isExport = false): array
    {
        OwnerContext::assertResolvedOrExplicitGlobal(OwnerContext::resolve(), 'Signals analytics requires an owner context or explicit global context.');
        if (! config('signals.features.monetary.enabled', true) && in_array($specification->field, ['revenue_minor', 'refunded_minor', 'net_revenue_minor'], true)) {
            throw new InvalidArgumentException('Monetary reporting is disabled.');
        }

        if ($specification->propertyId !== null && ! Str::isUuid($specification->propertyId)) {
            throw new InvalidArgumentException('Invalid tracked property identifier.');
        }

        $property = $specification->propertyId === null ? null : TrackedProperty::query()->forOwner()->whereKey($specification->propertyId)->firstOrFail();
        $rollup = $this->rollupRead($specification, $property, $limit, $isExport);

        if ($rollup !== null) {
            return $rollup;
        }

        $clickHeatmap = in_array('heatmap_cell', $specification->dimensions, true);
        $scrollDepth = in_array('scroll_depth', $specification->dimensions, true);
        $policy = $this->consent->policy($property?->id);
        $query = SignalEvent::query()->forOwner();

        if (! $clickHeatmap && ! $scrollDepth) {
            $query = $this->segments->applyToEventQuery($query, $specification->segmentId);
        }

        if ($property !== null) {
            $query->where('tracked_property_id', $property->id);
        }

        if ($specification->eventNames !== []) {
            $query->whereIn('event_name', $specification->eventNames);
        }

        $query = $property === null
            ? ReportDateRange::apply($query, 'occurred_at', $specification->from, $specification->until)
            : ReportDateRange::forProperty($query, 'occurred_at', $specification->from, $specification->until, $property);
        $base = SignalCondition::applyToQuery($query, $specification->conditions)->toBase();

        $preciseGeography = array_intersect($specification->dimensions, AnalyticsQuery::PRECISE_GEOGRAPHY) !== [];
        $sessionDimensions = array_intersect([...$specification->dimensions, $specification->field], AnalyticsQuery::SESSION_DIMENSIONS);
        $minCohortSize = ReportingPrivacy::minCohortSize();
        $cohortSuppressionApplied = false;

        if ($sessionDimensions !== []) {
            $this->joinSessions($base, $preciseGeography, $policy);

            if ($preciseGeography) {
                foreach ($specification->dimensions as $dimension) {
                    $base->whereNotNull($this->dimension($dimension));
                }

                if ($minCohortSize > 0) {
                    $base->havingRaw('COUNT(DISTINCT (' . ReportActor::COHORT_ACTOR_KEY . ')) >= ?', [$minCohortSize]);
                    $cohortSuppressionApplied = true;
                }
            }
        }

        foreach ($specification->dimensions as $index => $dimension) {
            $alias = $index === 0 ? 'dimension_0' : 'dimension_1';

            if ($dimension === 'day') {
                $base->selectRaw('timezone(?, occurred_at)::date AS ' . $alias, [$property?->timezone]);
            } else {
                $base->selectRaw($this->dimension($dimension) . ' AS ' . $alias);
            }

            $base->groupByRaw($index === 0 ? '1' : '2');
        }

        [$expression, $bindings] = $this->metric($specification, $property?->timezone);
        $base->selectRaw($expression . ' AS metric_value', $bindings);

        if ($clickHeatmap) {
            $event = new SignalEvent;
            $grants = SignalConsent::query()->forOwner();
            $grant = $grants->getModel();
            $allowConsented = ! $policy->policyVersionInvalid && ! $policy->isHardDisabled(SignalPurpose::ExperienceRecording);
            $allowExempt = ! $policy->policyVersionInvalid && $policy->policyFor(SignalPurpose::ExperienceRecording) === PurposePolicy::Exempt;
            $grants->selectRaw('1')->where('status', 'granted')->where('expires_at', '>', CarbonImmutable::now())
                ->whereColumn($grant->qualifyColumn('id'), $event->qualifyColumn('consent_id'))
                ->whereColumn($grant->qualifyColumn('tracked_property_id'), $event->qualifyColumn('tracked_property_id'))
                ->whereRaw(new IdentifierExpression('%s IS NOT DISTINCT FROM %s', [$grant->qualifyColumn('owner_type'), $event->qualifyColumn('owner_type')]))
                ->whereRaw(new IdentifierExpression('%s IS NOT DISTINCT FROM %s', [$grant->qualifyColumn('owner_id'), $event->qualifyColumn('owner_id')]));

            if (! $allowExempt) {
                $grants->whereJsonContains('purposes', SignalPurpose::ExperienceRecording->value);
            }

            if ($policy->policyVersion !== null) {
                $grants->where($grant->qualifyColumn('policy_version'), $policy->policyVersion);
            }

            $base->where(static function (Builder $branch) use ($event, $grants, $allowConsented, $allowExempt): void {
                if (! $allowConsented && ! $allowExempt) {
                    $branch->whereRaw('1 = 0');

                    return;
                }

                if ($allowConsented) {
                    $branch->where(static function (Builder $consented) use ($event, $grants): void {
                        $consented->where($event->qualifyColumn('consent_basis'), ConsentBasis::Consent->value)
                            ->whereExists($grants->toBase());
                    });
                }

                if ($allowExempt) {
                    $method = $allowConsented ? 'orWhere' : 'where';
                    $branch->{$method}($event->qualifyColumn('consent_basis'), ConsentBasis::Exempt->value);
                }
            })->whereRaw("properties->>'heatmap_cell' IS NOT NULL");

            if ($minCohortSize > 0 && ! $cohortSuppressionApplied) {
                $base->havingRaw('COUNT(DISTINCT (' . ReportActor::COHORT_ACTOR_KEY . ')) >= ?', [$minCohortSize]);
                $cohortSuppressionApplied = true;
            }
        }

        if ($scrollDepth) {
            $base->whereRaw("properties->>'depth_percent' IS NOT NULL");

            if ($minCohortSize > 0 && ! $cohortSuppressionApplied) {
                $base->havingRaw('COUNT(DISTINCT (' . ReportActor::COHORT_ACTOR_KEY . ')) >= ?', [$minCohortSize]);
                $cohortSuppressionApplied = true;
            }
        }

        if (! $cohortSuppressionApplied && $specification->dimensions !== [] && $minCohortSize > 0) {
            $shouldSuppress = ReportingPrivacy::appliesToAllBreakdowns()
                || ($isExport && ReportingPrivacy::appliesToExports());

            if ($shouldSuppress) {
                $base->havingRaw('COUNT(DISTINCT (' . ReportActor::COHORT_ACTOR_KEY . ')) >= ?', [$minCohortSize]);
            }
        }

        if ($specification->dimensions !== []) {
            if (in_array('day', $specification->dimensions, true)) {
                $base->orderBy($specification->dimensions[0] === 'day' ? 'dimension_0' : 'dimension_1');
            } else {
                $base->orderByRaw('metric_value DESC NULLS LAST');
            }

            $base->orderBy('dimension_0');

            if (count($specification->dimensions) === 2) {
                $base->orderBy('dimension_1');
            }
        }

        $results = $base->limit($limit + 1)->get();
        $rows = [];

        foreach ($results->take($limit) as $result) {
            $dimensions = [];

            foreach ($specification->dimensions as $index => $dimension) {
                $value = $index === 0 ? $result->dimension_0 : $result->dimension_1;
                $dimensions[$dimension] = $value === null ? null : (string) $value;
            }

            $rows[] = ['dimensions' => $dimensions, 'value' => $result->metric_value === null ? null : (string) $result->metric_value];
        }

        return ['rows' => $rows, 'truncated' => $results->count() > $limit, 'currency' => $property?->currency];
    }

    /** @return array{rows: list<array{dimensions: array<string, string|null>, value: string|null}>, truncated: bool, currency: string|null}|null */
    private function rollupRead(AnalyticsQuery $specification, ?TrackedProperty $property, int $limit, bool $isExport = false): ?array
    {
        if ($property === null || $specification->segmentId !== null || $specification->eventNames !== [] || $specification->conditions !== []) {
            return null;
        }

        if ($specification->dimensions !== [] && (ReportingPrivacy::appliesToAllBreakdowns() || ($isExport && ReportingPrivacy::appliesToExports()))) {
            return null;
        }

        $byDay = $specification->dimensions === ['day'];
        $noDimensions = $specification->dimensions === [];

        if (! $byDay && ! $noDimensions) {
            return null;
        }

        $singleDay = $specification->from === $specification->until;
        $metricExpression = match ($specification->metric) {
            'count' => 'COALESCE(SUM(events), 0)',
            'conversions' => 'COALESCE(SUM(conversions), 0)',
            'visitors' => $byDay || $singleDay ? 'COALESCE(SUM(unique_visitors), 0)' : null,
            'conversion_rate' => $byDay || $singleDay ? 'COALESCE(ROUND(100.0 * SUM(converted_visitors) / NULLIF(SUM(unique_visitors), 0), 2), 0)' : null,
            'sum' => match ($specification->field) {
                'revenue_minor' => 'SUM(revenue_minor)',
                'refunded_minor' => 'SUM(refunded_minor)',
                'net_revenue_minor' => 'SUM(revenue_minor - refunded_minor)',
                default => null,
            },
            default => null,
        };

        if ($metricExpression === null) {
            return null;
        }

        $timezone = $property->timezone !== '' ? $property->timezone : 'UTC';
        $fromUtc = CarbonImmutable::parse($specification->from, $timezone)->startOfDay()->utc();
        $untilUtc = CarbonImmutable::parse($specification->until, $timezone)->startOfDay()->addDay()->utc();

        if ($property->raw_pruned_before !== null && $fromUtc->lessThan($property->raw_pruned_before)) {
            return null;
        }

        if ($specification->metric === 'sum' && in_array($specification->field, ['revenue_minor', 'refunded_minor', 'net_revenue_minor'], true)) {
            $currency = SignalCurrency::code($property->currency);
            $foreignCurrency = SignalEvent::query()->forOwner()
                ->where('tracked_property_id', $property->id)
                ->where('owner_type', $property->owner_type)->where('owner_id', $property->owner_id)
                ->where('occurred_at', '>=', $fromUtc->toIso8601String())
                ->where('occurred_at', '<', $untilUtc->toIso8601String())
                ->whereRaw('currency IS NULL OR UPPER(BTRIM(currency)) <> ?', [$currency])
                ->exists();

            if ($foreignCurrency) {
                return null;
            }
        }

        if ($this->projections->hasPendingDailyWorkInRange($property->id, $fromUtc, $untilUtc)) {
            return null;
        }

        $experience = SignalEvent::query()->forOwner()
            ->where('tracked_property_id', $property->id)
            ->where('owner_type', $property->owner_type)->where('owner_id', $property->owner_id)
            ->whereIn('event_name', SignalEvent::EXPERIENCE_RECORDING_EVENTS)
            ->where('occurred_at', '>=', $fromUtc->toIso8601String())
            ->where('occurred_at', '<', $untilUtc->toIso8601String())
            ->exists();

        if ($experience) {
            return null;
        }

        $hasDailyRows = SignalDailyMetric::query()->forOwner()
            ->where('tracked_property_id', $property->id)
            ->whereBetween('date', [$specification->from, $specification->until])
            ->exists();

        if (! $hasDailyRows) {
            return null;
        }

        $daily = SignalDailyMetric::query()->forOwner()
            ->where('tracked_property_id', $property->id)
            ->whereBetween('date', [$specification->from, $specification->until]);

        if ($byDay) {
            $daily->where('events', '>', 0);
        }

        $query = $daily->toBase()->selectRaw($metricExpression . ' as metric_value');

        if ($byDay) {
            $query->selectRaw('date as dimension_0')->groupBy('date')->orderBy('date');
        }

        $results = $query->limit($limit + 1)->get();
        $rows = [];

        foreach ($results->take($limit) as $result) {
            $rows[] = [
                'dimensions' => $byDay ? ['day' => (string) $result->dimension_0] : [],
                'value' => $result->metric_value === null ? null : (string) $result->metric_value,
            ];
        }

        return ['rows' => $rows, 'truncated' => $results->count() > $limit, 'currency' => $property->currency];
    }

    private function joinSessions(Builder $query, bool $precise, ResolvedPrivacyPolicy $policy): void
    {
        $sessions = SignalSession::query()->forOwner();
        $session = $sessions->getModel();
        $event = new SignalEvent;
        $sessions->select([
            'id as dimension_session_id', 'tracked_property_id as dimension_property_id',
            'owner_type as dimension_owner_type', 'owner_id as dimension_owner_id',
            'consent_id as dimension_consent_id', 'country_code as approximate_country',
            'country_source as approximate_country_source', 'device_type as session_device_type',
            'browser as session_browser', 'os as session_os',
        ]);

        if ($precise) {
            if (! config('signals.features.geolocation.enabled', false) || ! config('signals.features.geolocation.reverse_geocode.enabled', false)) {
                throw new InvalidArgumentException('Resolved geography is disabled.');
            }

            $grants = SignalConsent::query()->forOwner();
            $grant = $grants->getModel();
            $allowConsented = ! $policy->policyVersionInvalid && ! $policy->isHardDisabled(SignalPurpose::PreciseLocation);
            $allowExempt = ! $policy->policyVersionInvalid && $policy->policyFor(SignalPurpose::PreciseLocation) === PurposePolicy::Exempt;
            $grants->selectRaw('1')->where('status', 'granted')->where('expires_at', '>', CarbonImmutable::now())
                ->whereColumn($grant->qualifyColumn('id'), $session->qualifyColumn('consent_id'))
                ->whereColumn($grant->qualifyColumn('tracked_property_id'), $session->qualifyColumn('tracked_property_id'))
                ->whereRaw(new IdentifierExpression('%s IS NOT DISTINCT FROM %s', [$grant->qualifyColumn('owner_type'), $session->qualifyColumn('owner_type')]))
                ->whereRaw(new IdentifierExpression('%s IS NOT DISTINCT FROM %s', [$grant->qualifyColumn('owner_id'), $session->qualifyColumn('owner_id')]))
                ->whereColumn($session->qualifyColumn('geolocation_captured_at'), '>=', $grant->qualifyColumn('decided_at'));

            if (! $allowExempt) {
                $grants->whereJsonContains('purposes', SignalPurpose::PreciseLocation->value);
            }

            if ($policy->policyVersion !== null) {
                $grants->where($grant->qualifyColumn('policy_version'), $policy->policyVersion);
            }

            $sessions->addSelect(['resolved_country_code as resolved_country', 'resolved_state as resolved_region', 'resolved_city as resolved_city'])
                ->where(static function ($branch) use ($session, $grants, $allowConsented, $allowExempt): void {
                    if (! $allowConsented && ! $allowExempt) {
                        $branch->whereRaw('1 = 0');

                        return;
                    }

                    if ($allowConsented) {
                        $branch->where(static function ($consented) use ($session, $grants): void {
                            $consented->where($session->qualifyColumn('consent_basis'), ConsentBasis::Consent->value)
                                ->whereExists($grants->toBase());
                        });
                    }

                    if ($allowExempt) {
                        $method = $allowConsented ? 'orWhere' : 'where';
                        $branch->{$method}($session->qualifyColumn('consent_basis'), ConsentBasis::Exempt->value);
                    }
                });
        }

        $query->leftJoinSub($sessions->toBase(), 'session_dimensions', function (JoinClause $join) use ($event): void {
            $join->on($event->qualifyColumn('signal_session_id'), '=', 'session_dimensions.dimension_session_id')
                ->on($event->qualifyColumn('tracked_property_id'), '=', 'session_dimensions.dimension_property_id')
                ->whereRaw(new IdentifierExpression('%s IS NOT DISTINCT FROM %s', [$event->qualifyColumn('owner_type'), 'session_dimensions.dimension_owner_type']))
                ->whereRaw(new IdentifierExpression('%s IS NOT DISTINCT FROM %s', [$event->qualifyColumn('owner_id'), 'session_dimensions.dimension_owner_id']))
                ->whereRaw(new IdentifierExpression('%s IS NOT DISTINCT FROM %s', [$event->qualifyColumn('consent_id'), 'session_dimensions.dimension_consent_id']));
        });
    }

    /** @return literal-string */
    private function dimension(string $dimension): string
    {
        return match ($dimension) {
            'event_name' => 'event_name',
            'event_category' => 'event_category',
            'tracked_property_id' => 'tracked_property_id',
            'path' => 'path',
            'source' => 'source',
            'medium' => 'medium',
            'campaign' => 'campaign',
            'currency' => 'currency',
            'heatmap_cell' => "CASE WHEN event_name = 'custom.engagement.heatmap_click' THEN properties->>'heatmap_cell' END",
            'scroll_depth' => "CASE WHEN event_name = 'custom.engagement.scroll' THEN properties->>'depth_percent' END",
            'viewport_class' => "properties->>'viewport_class'",
            'page_version' => "properties->>'page_version'",
            'metric_name' => "properties->>'metric_name'",
            'metric_unit' => "properties->>'metric_unit'",
            'release_version' => "properties->>'release_version'",
            'client_origin' => "CASE WHEN properties->>'client_origin' IN ('web', 'mobile', 'desktop', 'api', 'server', 'other') THEN properties->>'client_origin' END",
            'client_platform' => "properties->>'client_platform'",
            'client_family' => "CASE WHEN properties->>'client_family' IN ('mobile', 'tablet', 'desktop', 'web', 'api', 'server', 'other') THEN properties->>'client_family' END",
            'client_transport' => "CASE WHEN properties->>'client_transport' IN ('web', 'api', 'server') THEN properties->>'client_transport' END",
            'app_version' => "properties->>'app_version'",
            'app_build' => "properties->>'app_build'",
            'screen' => "properties->>'screen'",
            'network_type' => "properties->>'network_type'",
            'interaction_key' => "properties->>'interaction_key'",
            'error_kind' => "properties->>'error_kind'",
            'approximate_country' => 'approximate_country',
            'country_source' => 'approximate_country_source',
            'resolved_country' => 'resolved_country',
            'region' => 'resolved_region',
            'city' => 'resolved_city',
            'device_type' => 'session_device_type',
            'browser' => 'session_browser',
            'os' => 'session_os',
            default => throw new InvalidArgumentException('Unsupported analytics dimension.'),
        };
    }

    /** @return array{literal-string, list<string|float>} */
    private function metric(AnalyticsQuery $specification, ?string $timezone): array
    {
        return match ($specification->metric) {
            'count' => ['COUNT(*)', []],
            'visitors' => ['COUNT(DISTINCT (' . ReportActor::EVENT_KEY . '))', []],
            'sessions' => ['COUNT(DISTINCT (tracked_property_id, signal_session_id)) FILTER (WHERE signal_session_id IS NOT NULL)', []],
            'conversions' => ["COUNT(*) FILTER (WHERE event_category = 'conversion')", []],
            'conversion_rate' => ['COALESCE(ROUND(100.0 * ' . ReportActor::CONVERTED_VISITORS . ' / NULLIF(COUNT(DISTINCT (' . ReportActor::EVENT_KEY . ')), 0), 2), 0)', []],
            'event_ratio' => ['ROUND(COUNT(*) FILTER (WHERE event_name = ?)::numeric / NULLIF(COUNT(*) FILTER (WHERE event_name = ?), 0), 6)', [$specification->eventNames[0] ?? '', $specification->eventNames[1] ?? '']],
            'frequency' => ['ROUND(COUNT(*)::numeric / NULLIF(COUNT(DISTINCT (' . ReportActor::EVENT_KEY . ')), 0), 6)', []],
            'dau_wau', 'dau_mau' => ['ROUND(100.0 * COUNT(DISTINCT (' . ReportActor::EVENT_KEY . ')) FILTER (WHERE occurred_at >= timezone(?, ?::date::timestamp)) / NULLIF(COUNT(DISTINCT (' . ReportActor::EVENT_KEY . ')), 0), 2)', [$timezone ?? 'UTC', $specification->until]],
            'distinct' => ['COUNT(DISTINCT ' . $this->dimension($specification->field ?? '') . ')', []],
            default => $this->numericMetric($specification),
        };
    }

    /** @return array{literal-string, list<string|float>} */
    private function numericMetric(AnalyticsQuery $specification): array
    {
        [$expression, $bindings] = match ($specification->field) {
            'active_duration_milliseconds' => ['active_duration_milliseconds', []],
            'revenue_minor' => ['revenue_minor', []],
            'refunded_minor' => ['refunded_minor', []],
            'net_revenue_minor' => ['(revenue_minor - refunded_minor)', []],
            default => $this->propertyExpression($specification->field ?? ''),
        };

        return match ($specification->metric) {
            'sum' => ['SUM(' . $expression . ')', $bindings],
            'avg' => ['AVG(' . $expression . ')', $bindings],
            'min' => ['MIN(' . $expression . ')', $bindings],
            'max' => ['MAX(' . $expression . ')', $bindings],
            'median' => ['PERCENTILE_CONT(0.5) WITHIN GROUP (ORDER BY ' . $expression . ')', $bindings],
            'percentile' => ['PERCENTILE_CONT(CAST(? AS double precision)) WITHIN GROUP (ORDER BY ' . $expression . ')', [$specification->percentile / 100, ...$bindings]],
            default => throw new InvalidArgumentException('Unsupported analytics metric.'),
        };
    }

    /** @return array{literal-string, list<string>} */
    private function propertyExpression(string $field): array
    {
        $segments = SignalCondition::propertySegments($field);

        if ($segments === null) {
            throw new InvalidArgumentException('Invalid analytics property path.');
        }

        $path = '{' . implode(',', $segments) . '}';

        return ["CASE WHEN jsonb_typeof(properties #> CAST(? AS text[])) = 'number' THEN (properties #>> CAST(? AS text[]))::numeric END", [$path, $path]];
    }
}
