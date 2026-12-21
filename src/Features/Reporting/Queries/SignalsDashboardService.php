<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Queries;

use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Alerts\Api\AlertSummary;
use AIArmada\Signals\Features\Ingestion\Api\TelemetryRead;
use AIArmada\Signals\Features\Reporting\Api\DashboardRead;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyActor;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyMetric;
use AIArmada\Signals\Support\ReportStatementTimeout;
use AIArmada\Signals\Support\SignalReportRevenue;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use stdClass;

final class SignalsDashboardService implements DashboardRead
{
    public function __construct(
        private readonly ReportRegistry $reportRegistry,
        private readonly AlertSummary $alertSummary,
        private readonly TelemetryRead $telemetry,
    ) {}

    /**
     * @return array{tracked_properties:int,identities:int|null,visitors:int|null,converted_visitors:int|null,sessions:int,bounced_sessions:int,engaged_sessions:int,bounce_rate:float,engagement_rate:float,conversion_rate:float|null,active_duration_milliseconds:int,page_views:int,screen_views:int,events:int,conversions:int,active_alert_rules:int,unread_alerts:int,revenue_minor?:int,refunded_minor?:int,net_revenue_minor?:int,currency?:string,revenue?:array<string, int>,refunded?:array<string, int>,net_revenue?:array<string, int>}
     */
    public function summary(?string $trackedPropertyId = null, ?CarbonImmutable $startAt = null, ?CarbonImmutable $endAt = null): array
    {
        return $this->withResolvedOwnerOrExplicitGlobal(function () use ($trackedPropertyId, $startAt, $endAt): array {
            [$startAt, $endAt] = $this->resolvePeriod($startAt, $endAt);

            $dailyMetrics = SignalDailyMetric::query()->whereBetween('date', [$startAt->toDateString(), $endAt->toDateString()]);

            if ($trackedPropertyId !== null) {
                $dailyMetrics->where('tracked_property_id', $trackedPropertyId);
            }

            $query = $dailyMetrics
                ->selectRaw('UPPER(currency) as currency')
                ->selectRaw('COALESCE(SUM(unique_identities), 0) as unique_identities')
                ->selectRaw('COALESCE(SUM(unique_visitors), 0) as visitors')
                ->selectRaw('COALESCE(SUM(unlinked_visitors), 0) as unlinked_visitors')
                ->selectRaw('COALESCE(SUM(converted_visitors), 0) as converted_visitors')
                ->selectRaw('COALESCE(SUM(unlinked_converted_visitors), 0) as unlinked_converted_visitors')
                ->selectRaw('COALESCE(SUM(active_duration_milliseconds), 0) as active_duration_milliseconds')
                ->selectRaw('COALESCE(SUM(sessions), 0) as sessions')
                ->selectRaw('COALESCE(SUM(bounced_sessions), 0) as bounced_sessions')
                ->selectRaw('COALESCE(SUM(page_views), 0) as page_views')
                ->selectRaw('COALESCE(SUM(screen_views), 0) as screen_views')
                ->selectRaw('COALESCE(SUM(events), 0) as events')
                ->selectRaw('COALESCE(SUM(conversions), 0) as conversions')
                ->selectRaw('COALESCE(SUM(revenue_minor), 0) as revenue_minor')
                ->selectRaw('COALESCE(SUM(refunded_minor), 0) as refunded_minor')
                ->groupByRaw('UPPER(currency)')
                ->toBase();

            $connection = $query->getConnection();
            $snapshot = function () use ($query, $trackedPropertyId, $startAt, $endAt, $connection): array {
                return ReportStatementTimeout::run($connection, function () use ($query, $trackedPropertyId, $startAt, $endAt): array {
                    $coverage = $this->telemetry->dashboardCoverage($trackedPropertyId, $startAt);
                    $propertyCurrency = $coverage['currency'];
                    $rows = $query->get()->all();
                    $metrics = $this->metrics($rows, $trackedPropertyId, $propertyCurrency);
                    $counts = $this->distinctActorCounts($rows, $metrics, $trackedPropertyId, $startAt, $endAt, $coverage);

                    return [
                        ...$metrics,
                        ...$counts,
                        'conversion_rate' => $counts['converted_visitors'] === null || $counts['visitors'] === null ? null : $this->rate($counts['converted_visitors'], $counts['visitors']),
                        ...$this->alertSummary->counts($trackedPropertyId),
                    ];
                });
            };

            if ($connection instanceof Connection && $connection->transactionLevel() === 0) {
                $key = hash('sha256', serialize([
                    $connection->getName(),
                    $connection->getDatabaseName(),
                    $connection->getTablePrefix(),
                    $query->toSql(),
                    $query->getBindings(),
                    $trackedPropertyId,
                    $startAt->toDateString(),
                    $endAt->toDateString(),
                ]));

                return OwnerCache::remember(OwnerContext::resolve(), 'signals.dashboard.summary.' . $key, 60, $snapshot);
            }

            return $snapshot();
        });
    }

    /**
     * @return list<array{date:string,visitors:int,converted_visitors:int,sessions:int,bounced_sessions:int,engaged_sessions:int,bounce_rate:float,engagement_rate:float,conversion_rate:float,active_duration_milliseconds:int,page_views:int,screen_views:int,events:int,conversions:int,revenue_minor?:int,refunded_minor?:int,net_revenue_minor?:int,currency?:string,revenue?:array<string, int>,refunded?:array<string, int>,net_revenue?:array<string, int>}>
     */
    public function trend(?string $trackedPropertyId = null, ?CarbonImmutable $startAt = null, ?CarbonImmutable $endAt = null): array
    {
        return $this->withResolvedOwnerOrExplicitGlobal(function () use ($trackedPropertyId, $startAt, $endAt): array {
            [$startAt, $endAt] = $this->resolvePeriod($startAt, $endAt);

            $query = SignalDailyMetric::query()
                ->whereBetween('date', [$startAt->toDateString(), $endAt->toDateString()])
                ->selectRaw('date as period')
                ->selectRaw('UPPER(currency) as currency')
                ->selectRaw('SUM(unique_visitors) as visitors')
                ->selectRaw('SUM(converted_visitors) as converted_visitors')
                ->selectRaw('SUM(active_duration_milliseconds) as active_duration_milliseconds')
                ->selectRaw('SUM(sessions) as sessions')
                ->selectRaw('SUM(bounced_sessions) as bounced_sessions')
                ->selectRaw('SUM(page_views) as page_views')
                ->selectRaw('SUM(screen_views) as screen_views')
                ->selectRaw('SUM(events) as events')
                ->selectRaw('SUM(conversions) as conversions')
                ->selectRaw('COALESCE(SUM(revenue_minor), 0) as revenue_minor')
                ->selectRaw('COALESCE(SUM(refunded_minor), 0) as refunded_minor')
                ->groupBy('date')
                ->groupByRaw('UPPER(currency)')
                ->orderBy('date');

            if ($trackedPropertyId !== null) {
                $query->where('tracked_property_id', $trackedPropertyId);
            }

            $baseQuery = $query->toBase();
            /** @var array{currency: string|null, rows: list<array<string, mixed>>} $cached */
            $cached = OwnerCache::rememberQuery(
                OwnerContext::resolve(),
                'signals.dashboard.trend',
                60,
                $baseQuery,
                fn (): array => ReportStatementTimeout::run($baseQuery->getConnection(), function () use ($baseQuery, $trackedPropertyId): array {
                    return [
                        'currency' => $trackedPropertyId === null ? null : $this->telemetry->requirePropertyCurrency($trackedPropertyId),
                        'rows' => array_map(
                            static fn (object $row): array => (array) $row,
                            $baseQuery->get()->all(),
                        ),
                    ];
                }),
            );
            $propertyCurrency = $cached['currency'] ?? null;
            $rows = array_map(
                static fn (array $row): stdClass => (object) $row,
                $cached['rows'],
            );

            $periods = [];

            foreach ($rows as $row) {
                $periods[(string) $row->period][] = $row;
            }

            $result = [];

            foreach ($periods as $period => $periodRows) {
                $result[] = [
                    'date' => $period,
                    ...$this->metrics($periodRows, $trackedPropertyId, $propertyCurrency),
                ];
            }

            return $result;
        });
    }

    /** @return array<string, string> */
    public function availableReports(): array
    {
        return $this->reportRegistry->options();
    }

    /** @return array<string, mixed> */
    public function report(string $type, ?string $trackedPropertyId = null, ?string $from = null, ?string $until = null): array
    {
        return $this->withResolvedOwnerOrExplicitGlobal(function () use ($type, $trackedPropertyId, $from, $until): array {
            if ($trackedPropertyId !== null) {
                $this->telemetry->requirePropertyCurrency($trackedPropertyId);
            }

            return $this->reportRegistry->get($type)->summary($trackedPropertyId, $from, $until);
        });
    }

    /**
     * @param  array<int, stdClass>  $rows
     * @return array{visitors:int,converted_visitors:int,sessions:int,bounced_sessions:int,engaged_sessions:int,bounce_rate:float,engagement_rate:float,conversion_rate:float,active_duration_milliseconds:int,page_views:int,screen_views:int,events:int,conversions:int,revenue_minor?:int,refunded_minor?:int,net_revenue_minor?:int,currency?:string,revenue?:array<string, int>,refunded?:array<string, int>,net_revenue?:array<string, int>}
     */
    private function metrics(array $rows, ?string $propertyId, ?string $currency): array
    {
        $totals = [
            'visitors' => 0,
            'converted_visitors' => 0,
            'sessions' => 0,
            'bounced_sessions' => 0,
            'active_duration_milliseconds' => 0,
            'page_views' => 0,
            'screen_views' => 0,
            'events' => 0,
            'conversions' => 0,
        ];

        foreach ($rows as $row) {
            foreach (array_keys($totals) as $key) {
                $totals[$key] += (int) $row->{$key};
            }
        }

        $gross = SignalReportRevenue::fromCurrencyRows($rows);
        $refunded = SignalReportRevenue::fromCurrencyRows(array_map(
            static fn (stdClass $row): stdClass => (object) ['currency' => $row->currency, 'revenue_minor' => $row->refunded_minor],
            $rows,
        ));
        $net = [];

        foreach ($gross as $code => $amount) {
            $net[$code] = $amount - ($refunded[$code] ?? 0);
        }

        $engaged = max(0, $totals['sessions'] - $totals['bounced_sessions']);

        return [
            ...$totals,
            'engaged_sessions' => $engaged,
            'bounce_rate' => $this->rate($totals['bounced_sessions'], $totals['sessions']),
            'engagement_rate' => $this->rate($engaged, $totals['sessions']),
            'conversion_rate' => $this->rate($totals['converted_visitors'], $totals['visitors']),
            ...SignalReportRevenue::shape($propertyId, $gross, $currency),
            ...($currency === null
                ? ['refunded' => $refunded, 'net_revenue' => $net]
                : ['refunded_minor' => $refunded[$currency] ?? 0, 'net_revenue_minor' => $net[$currency] ?? 0]),
        ];
    }

    /**
     * @param  array<int, stdClass>  $rows
     * @param  array{visitors:int,converted_visitors:int,sessions:int,bounced_sessions:int,engaged_sessions:int,bounce_rate:float,engagement_rate:float,conversion_rate:float,active_duration_milliseconds:int,page_views:int,screen_views:int,events:int,conversions:int,revenue_minor?:int,refunded_minor?:int,net_revenue_minor?:int,currency?:string,revenue?:array<string, int>,refunded?:array<string, int>,net_revenue?:array<string, int>}  $metrics
     * @param  array{tracked_properties:int,raw_incomplete:bool,currency:string|null}  $coverage
     * @return array{tracked_properties:int,identities:int|null,visitors:int|null,converted_visitors:int|null}
     */
    private function distinctActorCounts(
        array $rows,
        array $metrics,
        ?string $trackedPropertyId,
        CarbonImmutable $startAt,
        CarbonImmutable $endAt,
        array $coverage,
    ): array {
        if ($coverage['raw_incomplete']) {
            return [
                'tracked_properties' => $coverage['tracked_properties'],
                'identities' => null,
                'visitors' => null,
                'converted_visitors' => null,
            ];
        }

        $dailyIdentities = 0;
        $unlinkedVisitors = 0;
        $unlinkedConvertedVisitors = 0;

        foreach ($rows as $row) {
            $dailyIdentities += (int) ($row->unique_identities ?? 0);
            $unlinkedVisitors += (int) ($row->unlinked_visitors ?? 0);
            $unlinkedConvertedVisitors += (int) ($row->unlinked_converted_visitors ?? 0);
        }

        if ($metrics['events'] === 0 && $dailyIdentities === 0 && $metrics['visitors'] === 0) {
            return [
                'tracked_properties' => $coverage['tracked_properties'],
                'identities' => 0,
                'visitors' => 0,
                'converted_visitors' => 0,
            ];
        }

        if ($startAt->toDateString() === $endAt->toDateString()) {
            return [
                'tracked_properties' => $coverage['tracked_properties'],
                'identities' => $dailyIdentities,
                'visitors' => $metrics['visitors'],
                'converted_visitors' => $metrics['converted_visitors'],
            ];
        }

        if ($dailyIdentities === 0 && $metrics['visitors'] === $unlinkedVisitors && $metrics['converted_visitors'] === $unlinkedConvertedVisitors) {
            return [
                'tracked_properties' => $coverage['tracked_properties'],
                'identities' => 0,
                'visitors' => $unlinkedVisitors,
                'converted_visitors' => $unlinkedConvertedVisitors,
            ];
        }

        $actors = SignalDailyActor::query()
            ->whereBetween('date', [$startAt->toDateString(), $endAt->toDateString()]);

        if ($trackedPropertyId !== null) {
            $actors->where('tracked_property_id', $trackedPropertyId);
        }

        $grouped = $actors
            ->toBase()
            ->select(['tracked_property_id', 'actor_kind', 'actor_id'])
            ->selectRaw('BOOL_OR(converted) AS converted')
            ->groupBy(['tracked_property_id', 'actor_kind', 'actor_id']);

        $distinct = $grouped->newQuery()
            ->fromSub($grouped, 'distinct_actors')
            ->selectRaw("COUNT(*) FILTER (WHERE actor_kind = 'identity') AS identities")
            ->selectRaw('COUNT(*) AS linked_visitors')
            ->selectRaw('COUNT(*) FILTER (WHERE converted) AS linked_converted_visitors')
            ->first();

        return [
            'tracked_properties' => $coverage['tracked_properties'],
            'identities' => (int) ($distinct->identities ?? 0),
            'visitors' => (int) ($distinct->linked_visitors ?? 0) + $unlinkedVisitors,
            'converted_visitors' => (int) ($distinct->linked_converted_visitors ?? 0) + $unlinkedConvertedVisitors,
        ];
    }

    private function rate(int $numerator, int $denominator): float
    {
        return $denominator > 0 ? round(100 * $numerator / $denominator, 2) : 0.0;
    }

    private function withResolvedOwnerOrExplicitGlobal(callable $callback): mixed
    {
        OwnerContext::assertResolvedOrExplicitGlobal(
            OwnerContext::resolve(),
            'Signals dashboard requires an owner context or explicit global context.',
        );

        return $callback();
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function resolvePeriod(?CarbonImmutable $startAt, ?CarbonImmutable $endAt): array
    {
        $resolvedEndAt = $endAt ?? CarbonImmutable::now()->endOfDay();
        $resolvedStartAt = $startAt ?? $resolvedEndAt->subDays(29)->startOfDay();

        return [$resolvedStartAt, $resolvedEndAt];
    }
}
