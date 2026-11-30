<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Extensions;

use AIArmada\CommerceSupport\Support\ConnectionDriver;
use AIArmada\CommerceSupport\Support\IdentifierExpression;
use AIArmada\CommerceSupport\Support\LikeSearch;
use AIArmada\Signals\Contracts\ReportInterface;
use AIArmada\Signals\Features\Ingestion\Api\AcquisitionReportRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Queries\SignalSegmentReportFilter;
use AIArmada\Signals\Features\Reporting\Api\ReportConfiguration;
use AIArmada\Signals\Support\SavedSignalReportDefinition;
use AIArmada\Signals\Support\SignalReportRevenue;
use Illuminate\Database\Eloquent\Builder;

final class AcquisitionReportService implements AcquisitionReportRead, ReportInterface
{
    public function type(): string
    {
        return 'acquisition';
    }

    public function name(): string
    {
        return 'Acquisition';
    }

    public function __construct(
        private readonly SignalSegmentReportFilter $segmentReportFilter,
        private readonly ReportConfiguration $configuration,
    ) {}

    /**
     * @return array{attributed_events:int,visitors:int,conversions:int,campaigns:int,revenue_minor?:int,currency?:string,revenue?:array<string, int>}
     */
    public function summary(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null, ?string $attributionModel = null, ?string $savedReportId = null): array
    {
        $context = $this->resolveReportContext($trackedPropertyId, $from, $until, $signalSegmentId, $attributionModel, $savedReportId);
        $query = $this->baseQuery(
            $context['tracked_property_id'],
            $context['from'],
            $context['until'],
            $context['signal_segment_id'],
            $context['attribution_model'],
            $context['conversion_event_name'],
        );
        $campaignExpression = $this->dimensionExpression($query, 'campaign', $context['attribution_model'], $context['conversion_event_name']);

        return [
            'attributed_events' => (int) (clone $query)->count(),
            'visitors' => $this->distinctActorCount(clone $query),
            'conversions' => (int) (clone $query)->where('event_category', 'conversion')->count(),
            'campaigns' => (int) (clone $query)
                ->whereRaw(new IdentifierExpression('%s IS NOT NULL', [$campaignExpression]))
                ->distinct($campaignExpression)
                ->count($campaignExpression),
            ...SignalReportRevenue::shape($context['tracked_property_id'], SignalReportRevenue::byCurrency(clone $query)),
        ];
    }

    /**
     * @param  Builder<SignalEvent>  $query
     * @return Builder<SignalEvent>
     */
    public function applyCampaignSearch(Builder $query, string $search, ?string $attributionModel = null, ?string $savedReportId = null): Builder
    {
        $context = $this->resolveReportContext(null, null, null, null, $attributionModel, $savedReportId);
        $expression = $this->dimensionExpression($query, 'campaign', $context['attribution_model'], $context['conversion_event_name']);
        $operator = ConnectionDriver::name($query->getConnection()) === 'pgsql' ? 'ILIKE' : 'LIKE';

        return $query->whereRaw(
            new IdentifierExpression("(%s) {$operator} ? " . LikeSearch::escapeClause($query), [$expression]),
            [LikeSearch::contains($search)],
        );
    }

    /**
     * @return Builder<SignalEvent>
     */
    public function getTableQuery(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null, ?string $attributionModel = null, ?string $savedReportId = null): Builder
    {
        $context = $this->resolveReportContext($trackedPropertyId, $from, $until, $signalSegmentId, $attributionModel, $savedReportId);
        $query = $this->baseQuery(
            $context['tracked_property_id'],
            $context['from'],
            $context['until'],
            $context['signal_segment_id'],
            $context['attribution_model'],
            $context['conversion_event_name'],
        );
        $sourceExpression = $this->dimensionExpression($query, 'source', $context['attribution_model'], $context['conversion_event_name']);
        $mediumExpression = $this->dimensionExpression($query, 'medium', $context['attribution_model'], $context['conversion_event_name']);
        $campaignExpression = $this->dimensionExpression($query, 'campaign', $context['attribution_model'], $context['conversion_event_name']);
        $contentExpression = $this->dimensionExpression($query, 'content', $context['attribution_model'], $context['conversion_event_name']);
        $termExpression = $this->dimensionExpression($query, 'term', $context['attribution_model'], $context['conversion_event_name']);
        $referrerExpression = $this->dimensionExpression($query, 'referrer', $context['attribution_model'], $context['conversion_event_name']);

        return $query
            ->select('tracked_property_id')
            ->selectRaw('MIN(CAST(id AS text)) as id')
            ->addSelect(new IdentifierExpression("COALESCE(%s, 'direct') as acquisition_source", [$sourceExpression]))
            ->addSelect(new IdentifierExpression("COALESCE(%s, 'direct') as acquisition_medium", [$mediumExpression]))
            ->addSelect(new IdentifierExpression("COALESCE(%s, '(none)') as acquisition_campaign", [$campaignExpression]))
            ->addSelect(new IdentifierExpression("COALESCE(%s, '(none)') as acquisition_content", [$contentExpression]))
            ->addSelect(new IdentifierExpression("COALESCE(%s, '(none)') as acquisition_term", [$termExpression]))
            ->addSelect(new IdentifierExpression("COALESCE(%s, '(direct)') as acquisition_referrer", [$referrerExpression]))
            ->selectRaw('COUNT(*) as events')
            ->selectRaw('COUNT(DISTINCT COALESCE(signal_identity_id, signal_session_id, id)) as visitors')
            ->selectRaw("SUM(CASE WHEN event_category = 'conversion' THEN 1 ELSE 0 END) as conversions")
            ->addSelect(new IdentifierExpression('%s as revenue_minor', [SignalReportRevenue::conditionalRevenueExpression()]))
            ->selectRaw('MAX(occurred_at) as last_seen_at')
            ->with('trackedProperty')
            ->groupBy('tracked_property_id')
            ->groupBy($sourceExpression)
            ->groupBy($mediumExpression)
            ->groupBy($campaignExpression)
            ->groupBy($contentExpression)
            ->groupBy($termExpression)
            ->groupBy($referrerExpression);
    }

    /**
     * @return Builder<SignalEvent>
     */
    private function baseQuery(?string $trackedPropertyId, ?string $from, ?string $until, ?string $signalSegmentId, string $attributionModel, string $conversionEventName): Builder
    {
        return $this->segmentReportFilter->applyToEventQuery(SignalEvent::query(), $signalSegmentId)
            ->when(
                $attributionModel !== SavedSignalReportDefinition::ATTRIBUTION_MODEL_EVENT,
                fn (Builder $query): Builder => $query->where('event_name', $conversionEventName)
            )
            ->where(function (Builder $query): void {
                $query
                    ->whereNotNull('source')
                    ->orWhereNotNull('medium')
                    ->orWhereNotNull('campaign')
                    ->orWhereNotNull('content')
                    ->orWhereNotNull('term')
                    ->orWhereNotNull('referrer')
                    ->orWhere('event_category', 'page_view');
            })
            ->when(
                filled($trackedPropertyId),
                fn (Builder $query): Builder => $query->where('tracked_property_id', $trackedPropertyId)
            )
            ->when(
                filled($from),
                fn (Builder $query): Builder => $query->whereDate('occurred_at', '>=', (string) $from)
            )
            ->when(
                filled($until),
                fn (Builder $query): Builder => $query->whereDate('occurred_at', '<=', (string) $until)
            );
    }

    private function dimensionExpression(Builder $query, string $field, string $attributionModel, string $conversionEventName): IdentifierExpression
    {
        if ($attributionModel === SavedSignalReportDefinition::ATTRIBUTION_MODEL_EVENT) {
            return new IdentifierExpression('%s', [$field]);
        }

        $table = $query->getModel()->getTable();
        $direction = $attributionModel === SavedSignalReportDefinition::ATTRIBUTION_MODEL_FIRST_TOUCH ? 'asc' : 'desc';

        return new IdentifierExpression(
            '(select %1$s from %2$s where %3$s = %4$s and %5$s = %6$s and %7$s <= %8$s and %1$s is not null order by %7$s ' . $direction . ', %9$s ' . $direction . ' limit 1)',
            [
                'attribution_events.' . $field,
                $table . ' as attribution_events',
                'attribution_events.tracked_property_id',
                $table . '.tracked_property_id',
                $this->actorExpression('attribution_events'),
                $this->actorExpression($table),
                'attribution_events.occurred_at',
                $table . '.occurred_at',
                'attribution_events.id',
            ],
            [1],
        );
    }

    private function actorExpression(string $table): IdentifierExpression
    {
        return new IdentifierExpression('COALESCE(%s, %s, %s)', [$table . '.signal_identity_id', $table . '.signal_session_id', $table . '.id']);
    }

    /**
     * @return array{tracked_property_id:string|null,from:string|null,until:string|null,signal_segment_id:string|null,attribution_model:string,conversion_event_name:string}
     */
    private function resolveReportContext(?string $trackedPropertyId, ?string $from, ?string $until, ?string $signalSegmentId, ?string $attributionModel, ?string $savedReportId): array
    {
        $savedReport = $this->configuration->savedReport('acquisition', $savedReportId);
        $filters = $savedReport->filters ?? [];
        $settings = $savedReport->settings ?? [];

        return [
            'tracked_property_id' => $trackedPropertyId ?? $savedReport?->trackedPropertyId,
            'from' => $from ?? ($filters['date_from'] ?? null),
            'until' => $until ?? ($filters['date_to'] ?? null),
            'signal_segment_id' => $signalSegmentId ?? $savedReport?->segmentId,
            'attribution_model' => filled($attributionModel)
                ? $attributionModel
                : SavedSignalReportDefinition::attributionModel($settings),
            'conversion_event_name' => SavedSignalReportDefinition::conversionEventName($settings),
        ];
    }

    /**
     * @param  Builder<SignalEvent>  $query
     */
    private function distinctActorCount(Builder $query): int
    {
        return (int) $query
            ->selectRaw('COUNT(DISTINCT COALESCE(signal_identity_id, signal_session_id, id)) as aggregate')
            ->value('aggregate');
    }
}
