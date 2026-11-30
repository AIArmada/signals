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
    private const array DIMENSIONS = ['source', 'medium', 'campaign', 'content', 'term', 'referrer'];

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
        $campaignExpression = $this->dimensionExpression('campaign', $context['attribution_model']);

        $totals = (clone $query)->toBase()
            ->selectRaw('COUNT(*) as attributed_events')
            ->selectRaw('COUNT(DISTINCT COALESCE(signal_identity_id, signal_session_id, id)) as visitors')
            ->selectRaw("SUM(CASE WHEN event_category = 'conversion' THEN 1 ELSE 0 END) as conversions")
            ->addSelect(new IdentifierExpression('COUNT(DISTINCT %s) as campaigns', [$campaignExpression]))
            ->first();

        return [
            'attributed_events' => (int) ($totals->attributed_events ?? 0),
            'visitors' => (int) ($totals->visitors ?? 0),
            'conversions' => (int) ($totals->conversions ?? 0),
            'campaigns' => (int) ($totals->campaigns ?? 0),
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
        $expression = $this->dimensionExpression('campaign', $context['attribution_model']);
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
        $sourceExpression = $this->dimensionExpression('source', $context['attribution_model']);
        $mediumExpression = $this->dimensionExpression('medium', $context['attribution_model']);
        $campaignExpression = $this->dimensionExpression('campaign', $context['attribution_model']);
        $contentExpression = $this->dimensionExpression('content', $context['attribution_model']);
        $termExpression = $this->dimensionExpression('term', $context['attribution_model']);
        $referrerExpression = $this->dimensionExpression('referrer', $context['attribution_model']);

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
        $query = SignalEvent::query();

        if ($attributionModel !== SavedSignalReportDefinition::ATTRIBUTION_MODEL_EVENT) {
            $query = $this->withAttributionDimensions($query, $trackedPropertyId, $until, $attributionModel);
        }

        return $this->segmentReportFilter->applyToEventQuery($query, $signalSegmentId)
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

    /**
     * @param  Builder<SignalEvent>  $query
     * @return Builder<SignalEvent>
     */
    private function withAttributionDimensions(Builder $query, ?string $trackedPropertyId, ?string $until, string $attributionModel): Builder
    {
        $table = $query->getModel()->getTable();
        $partition = 'tracked_property_id, owner_type, owner_id, COALESCE(signal_identity_id, signal_session_id, id)';
        $history = SignalEvent::query()
            ->when(filled($trackedPropertyId), fn (Builder $history): Builder => $history->where('tracked_property_id', $trackedPropertyId))
            ->when(filled($until), fn (Builder $history): Builder => $history->whereDate('occurred_at', '<=', (string) $until))
            ->select($table . '.*')
            ->toBase();

        if ($attributionModel === SavedSignalReportDefinition::ATTRIBUTION_MODEL_FIRST_TOUCH) {
            foreach (self::DIMENSIONS as $field) {
                $history->addSelect(new IdentifierExpression(
                    'CASE WHEN MIN(CASE WHEN %1$s IS NOT NULL THEN occurred_at END) OVER (PARTITION BY ' . $partition . ') <= occurred_at THEN FIRST_VALUE(%1$s) OVER (PARTITION BY ' . $partition . ' ORDER BY CASE WHEN %1$s IS NULL THEN 1 ELSE 0 END, occurred_at, id) END AS %2$s',
                    [$field, 'attributed_' . $field],
                ));
            }

            return $query->fromSub($history, $table);
        }

        foreach (self::DIMENSIONS as $field) {
            $history->addSelect(new IdentifierExpression(
                'COUNT(%1$s) OVER (PARTITION BY ' . $partition . ' ORDER BY occurred_at RANGE BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) AS %2$s',
                [$field, 'touch_group_' . $field],
            ));
        }

        $attributed = $history->newQuery()->fromSub($history, 'attribution_history')->select('attribution_history.*');

        foreach (self::DIMENSIONS as $field) {
            $attributed->addSelect(new IdentifierExpression(
                'FIRST_VALUE(%1$s) OVER (PARTITION BY ' . $partition . ', %2$s ORDER BY CASE WHEN %1$s IS NULL THEN 1 ELSE 0 END, occurred_at DESC, id DESC) AS %3$s',
                [$field, 'touch_group_' . $field, 'attributed_' . $field],
            ));
        }

        return $query->fromSub($attributed, $table);
    }

    private function dimensionExpression(string $field, string $attributionModel): string
    {
        return $attributionModel === SavedSignalReportDefinition::ATTRIBUTION_MODEL_EVENT
            ? $field
            : 'attributed_' . $field;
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
}
