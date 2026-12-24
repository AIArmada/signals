<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Extensions;

use AIArmada\CommerceSupport\Support\IdentifierExpression;
use AIArmada\Signals\Contracts\ReportInterface;
use AIArmada\Signals\Features\Ingestion\Api\ContentPerformanceReportRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Queries\ReportActor;
use AIArmada\Signals\Features\Ingestion\Queries\ReportDateRange;
use AIArmada\Signals\Features\Ingestion\Queries\SignalSegmentReportFilter;
use AIArmada\Signals\Features\Reporting\Api\ReportConfiguration;
use AIArmada\Signals\Support\ReportingPrivacy;
use AIArmada\Signals\Support\ReportStatementTimeout;
use AIArmada\Signals\Support\SavedSignalReportDefinition;
use AIArmada\Signals\Support\SignalCurrency;
use AIArmada\Signals\Support\SignalReportRevenue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\LazyCollection;

final class ContentPerformanceReportService implements ContentPerformanceReportRead, ReportInterface
{
    public function type(): string
    {
        return 'content_performance';
    }

    public function name(): string
    {
        return 'Content Performance';
    }

    public function __construct(
        private readonly SignalSegmentReportFilter $segmentReportFilter,
        private readonly ReportConfiguration $configuration,
    ) {}

    /**
     * @return array{paths:int,views:int,conversions:int,visitors:int,converted_visitors:int,conversion_rate:float,revenue_minor?:int,currency?:string,revenue?:array<string, int>}
     */
    public function summary(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null, ?string $savedReportId = null): array
    {
        $context = $this->resolveReportContext($trackedPropertyId, $from, $until, $signalSegmentId, $savedReportId);
        $groupColumn = $this->groupByExpression($context['breakdown_dimension']);
        $base = $this->baseQuery($context['tracked_property_id'], $context['from'], $context['until'], $context['signal_segment_id'])->whereNotNull('path');
        $query = SignalReportRevenue::joinReportingCurrency(clone $base);
        $connection = $query->getModel()->getConnection();
        $rows = ReportStatementTimeout::run($connection, fn () => $query->toBase()
            ->select('tracked_property_id')
            ->addSelect(new IdentifierExpression('COUNT(DISTINCT %s) + CASE WHEN BOOL_OR(%s IS NULL) THEN 1 ELSE 0 END as paths', [$groupColumn, $groupColumn]))
            ->selectRaw("SUM(CASE WHEN event_category = 'page_view' THEN 1 ELSE 0 END) as views")
            ->selectRaw("SUM(CASE WHEN event_category = 'conversion' THEN 1 ELSE 0 END) as conversions")
            ->addSelect(SignalReportRevenue::conditionalRevenueSum($query->getModel()->getTable()))
            ->groupBy('tracked_property_id')
            ->get());
        $paths = 0;
        $views = 0;
        $conversions = 0;
        $revenueByProperty = [];

        foreach ($rows as $row) {
            $paths += (int) $row->paths;
            $views += (int) $row->views;
            $conversions += (int) $row->conversions;
            $revenueByProperty[(string) $row->tracked_property_id] = ($revenueByProperty[(string) $row->tracked_property_id] ?? 0) + (int) $row->revenue_minor;
        }

        $actors = ReportStatementTimeout::run($connection, fn () => ReportActor::countGroupedActors(ReportActor::groupedEvents((clone $base)->toBase()))->first());
        $visitors = (int) ($actors->visitors ?? 0);
        $convertedVisitors = (int) ($actors->converted_visitors ?? 0);

        $currencies = TrackedProperty::query()
            ->whereKey(array_keys($revenueByProperty))
            ->pluck('currency', 'id');
        $revenue = [];

        foreach ($revenueByProperty as $propertyId => $amount) {
            $currency = SignalCurrency::code($currencies[$propertyId] ?? null);
            $revenue[$currency] = ($revenue[$currency] ?? 0) + (int) $amount;
        }

        ksort($revenue);

        return [
            'paths' => $paths,
            'views' => $views,
            'conversions' => $conversions,
            'visitors' => $visitors,
            'converted_visitors' => $convertedVisitors,
            'conversion_rate' => ReportActor::conversionRate($convertedVisitors, $visitors),
            ...SignalReportRevenue::shape($this->resolvePropertyId($trackedPropertyId, $savedReportId), $revenue),
        ];
    }

    /**
     * @return Builder<SignalEvent>
     */
    public function getTableQuery(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null, ?string $savedReportId = null): Builder
    {
        $context = $this->resolveReportContext($trackedPropertyId, $from, $until, $signalSegmentId, $savedReportId);
        $dimension = $context['breakdown_dimension'];

        $query = SignalReportRevenue::joinReportingCurrency($this->baseQuery($context['tracked_property_id'], $context['from'], $context['until'], $context['signal_segment_id']));

        $table = $query->getModel()->getTable();
        $result = $query
            ->select('tracked_property_id')
            ->selectRaw('MIN(CAST(id AS text)) as id')
            ->selectRaw('MIN(path) as content_path')
            ->selectRaw('MAX(url) as content_url')
            ->selectRaw('? as content_breakdown_label', [$this->getBreakdownLabel($savedReportId)])
            ->selectRaw($this->breakdownValueExpression($dimension) . ' as content_breakdown_value')
            ->selectRaw("SUM(CASE WHEN event_category = 'page_view' THEN 1 ELSE 0 END) as views")
            ->selectRaw("SUM(CASE WHEN event_category = 'conversion' THEN 1 ELSE 0 END) as conversions")
            ->addSelect(SignalReportRevenue::conditionalRevenueSum($table))
            ->selectRaw('COUNT(DISTINCT (' . ReportActor::EVENT_KEY . ')) as visitors')
            ->selectRaw(ReportActor::CONVERTED_VISITORS . ' as converted_visitors')
            ->selectRaw('MAX(occurred_at) as last_seen_at')
            ->with('trackedProperty')
            ->whereNotNull('path')
            ->groupBy('tracked_property_id')
            ->groupByRaw($this->groupByExpression($dimension));

        if (ReportingPrivacy::appliesToAllBreakdowns()) {
            $result->havingRaw('COUNT(DISTINCT (' . ReportActor::COHORT_ACTOR_KEY . ')) >= ?', [ReportingPrivacy::minCohortSize()]);
        }

        return $result;
    }

    /**
     * Bounded top-N results, capped at 1,000 rows. Use cursor() for full exports.
     *
     * @return list<array{tracked_property_id:string,content_path:string,views:int,conversions:int,revenue_minor:int,currency:string,visitors:int,converted_visitors:int,conversion_rate:float}>
     */
    public function rows(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null, ?string $savedReportId = null, int $limit = 1000): array
    {
        return array_values($this->getTableQuery($trackedPropertyId, $from, $until, $signalSegmentId, $savedReportId)
            ->orderByDesc('views')
            ->orderBy('id')
            ->limit(max(1, min(1000, $limit)))
            ->get()
            ->map($this->mapRow(...))
            ->all());
    }

    /**
     * Stream all grouped rows in a single pass.
     *
     * @return LazyCollection<int, array{tracked_property_id:string,content_path:string,views:int,conversions:int,revenue_minor:int,currency:string,visitors:int,converted_visitors:int,conversion_rate:float}>
     */
    public function cursor(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null, ?string $savedReportId = null): LazyCollection
    {
        return $this->getTableQuery($trackedPropertyId, $from, $until, $signalSegmentId, $savedReportId)
            ->orderByDesc('views')
            ->orderBy('id')
            ->cursor()
            ->map($this->mapRow(...));
    }

    /** @return array{tracked_property_id:string,content_path:string,views:int,conversions:int,revenue_minor:int,currency:string,visitors:int,converted_visitors:int,conversion_rate:float} */
    private function mapRow(SignalEvent $row): array
    {
        $views = (int) ($row->views ?? 0);
        $conversions = (int) ($row->conversions ?? 0);

        $trackedProperty = $row->getRelationValue('trackedProperty');

        return [
            'tracked_property_id' => (string) $row->tracked_property_id,
            'content_path' => (string) ($row->content_path ?? '/'),
            'views' => $views,
            'conversions' => $conversions,
            'revenue_minor' => (int) ($row->revenue_minor ?? 0),
            'currency' => SignalCurrency::code($trackedProperty instanceof TrackedProperty ? $trackedProperty->currency : null),
            'visitors' => (int) ($row->visitors ?? 0),
            'converted_visitors' => (int) ($row->converted_visitors ?? 0),
            'conversion_rate' => ReportActor::conversionRate((int) ($row->converted_visitors ?? 0), (int) ($row->visitors ?? 0)),
        ];
    }

    public function getBreakdownLabel(?string $savedReportId = null): string
    {
        $savedReport = $this->configuration->savedReport('content_performance', $savedReportId);
        $dimension = SavedSignalReportDefinition::contentBreakdownDimension($savedReport?->settings);

        return SavedSignalReportDefinition::contentBreakdownDimensionOptions()[$dimension] ?? 'Path';
    }

    /**
     * @return Builder<SignalEvent>
     */
    private function baseQuery(?string $trackedPropertyId, ?string $from, ?string $until, ?string $signalSegmentId): Builder
    {
        $query = $this->segmentReportFilter->applyToEventQuery(SignalEvent::query(), $signalSegmentId, $trackedPropertyId);
        ReportDateRange::forPropertyId($query, 'occurred_at', $from, $until, $trackedPropertyId);

        return $query;
    }

    /**
     * @return array{tracked_property_id:string|null,from:string|null,until:string|null,signal_segment_id:string|null,breakdown_dimension:string}
     */
    private function resolveReportContext(?string $trackedPropertyId, ?string $from, ?string $until, ?string $signalSegmentId, ?string $savedReportId): array
    {
        $savedReport = $this->configuration->savedReport('content_performance', $savedReportId);
        $filters = $savedReport->filters ?? [];
        $settings = $savedReport->settings ?? [];

        return [
            'tracked_property_id' => $trackedPropertyId ?? $savedReport?->trackedPropertyId,
            'from' => $from ?? ($filters['date_from'] ?? null),
            'until' => $until ?? ($filters['date_to'] ?? null),
            'signal_segment_id' => $signalSegmentId ?? $savedReport?->segmentId,
            'breakdown_dimension' => SavedSignalReportDefinition::contentBreakdownDimension($settings),
        ];
    }

    private function resolvePropertyId(?string $trackedPropertyId, ?string $savedReportId): ?string
    {
        if ($trackedPropertyId !== null && $trackedPropertyId !== '') {
            return $trackedPropertyId;
        }

        return $this->configuration->savedReport('content_performance', $savedReportId)?->trackedPropertyId;
    }

    /** @return literal-string */
    private function breakdownValueExpression(string $dimension): string
    {
        return match ($dimension) {
            'source' => "COALESCE(source, 'direct')",
            'medium' => "COALESCE(medium, 'direct')",
            'campaign' => "COALESCE(campaign, '(none)')",
            'referrer' => "COALESCE(referrer, '(direct)')",
            default => "COALESCE(path, '/')",
        };
    }

    /** @return literal-string */
    private function groupByExpression(string $dimension): string
    {
        return match ($dimension) {
            'source' => 'source',
            'medium' => 'medium',
            'campaign' => 'campaign',
            'referrer' => 'referrer',
            default => 'path',
        };
    }
}
