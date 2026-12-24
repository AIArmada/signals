<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Extensions;

use AIArmada\CommerceSupport\Support\IdentifierExpression;
use AIArmada\CommerceSupport\Support\LikeSearch;
use AIArmada\Signals\Contracts\ReportInterface;
use AIArmada\Signals\Features\Ingestion\Api\AcquisitionReportRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Queries\ReportActor;
use AIArmada\Signals\Features\Ingestion\Queries\ReportDateRange;
use AIArmada\Signals\Features\Ingestion\Queries\SignalSegmentReportFilter;
use AIArmada\Signals\Features\Reporting\Api\ReportConfiguration;
use AIArmada\Signals\Support\ReportingPrivacy;
use AIArmada\Signals\Support\ReportStatementTimeout;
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
            $context['lookback_days'],
        );
        $campaignExpression = $this->dimensionExpression('campaign', $context['attribution_model']);
        $revenueColumn = $this->revenueColumn($context['attribution_model']);
        $connection = $query->getModel()->getConnection();

        if ($context['attribution_model'] === SavedSignalReportDefinition::ATTRIBUTION_MODEL_EVENT) {
            [$rows, $campaigns, $actorTotals] = ReportStatementTimeout::run($connection, static function () use ($query): array {
                $rows = (clone $query)->toBase()
                    ->selectRaw('UPPER(currency) as currency')
                    ->selectRaw('COUNT(*) as attributed_events')
                    ->selectRaw("COUNT(*) FILTER (WHERE event_category = 'conversion') as conversions")
                    ->selectRaw('COALESCE(SUM(revenue_minor), 0) as revenue_minor')
                    ->groupByRaw('UPPER(currency)')
                    ->get();
                $campaignQuery = (clone $query)->toBase()->whereNotNull('campaign')->select('campaign')->distinct();
                $campaigns = $campaignQuery->newQuery()->fromSub($campaignQuery, 'campaigns')->count();
                $actorTotals = ReportActor::countGroupedActors(ReportActor::groupedEvents((clone $query)->toBase()))->first();

                return [$rows, $campaigns, $actorTotals];
            });
            $attributedEvents = 0;
            $conversions = 0;

            foreach ($rows as $row) {
                $attributedEvents += (int) $row->attributed_events;
                $conversions += (int) $row->conversions;
            }

            return [
                'attributed_events' => $attributedEvents,
                'visitors' => (int) ($actorTotals->visitors ?? 0),
                'conversions' => $conversions,
                'campaigns' => (int) $campaigns,
                ...SignalReportRevenue::shape($context['tracked_property_id'], SignalReportRevenue::fromCurrencyRows($rows->all())),
            ];
        }

        [$totals, $revenueByCurrency] = ReportStatementTimeout::run($connection, static function () use ($query, $campaignExpression, $revenueColumn): array {
            $totals = (clone $query)->toBase()
                ->selectRaw('COUNT(DISTINCT id) as attributed_events')
                ->selectRaw('COUNT(DISTINCT (' . ReportActor::EVENT_KEY . ')) as visitors')
                ->selectRaw("COUNT(DISTINCT id) FILTER (WHERE event_category = 'conversion') as conversions")
                ->addSelect(new IdentifierExpression('COUNT(DISTINCT %s) as campaigns', [$campaignExpression]))
                ->first();
            $revenue = SignalReportRevenue::byCurrency(clone $query, $revenueColumn);

            return [$totals, $revenue];
        });

        return [
            'attributed_events' => (int) ($totals->attributed_events ?? 0),
            'visitors' => (int) ($totals->visitors ?? 0),
            'conversions' => (int) ($totals->conversions ?? 0),
            'campaigns' => (int) ($totals->campaigns ?? 0),
            ...SignalReportRevenue::shape($context['tracked_property_id'], $revenueByCurrency),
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

        return $query->whereRaw(
            new IdentifierExpression('(%s) ILIKE ? ' . LikeSearch::escapeClause(), [$expression]),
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
            $context['lookback_days'],
        );
        $sourceExpression = $this->dimensionExpression('source', $context['attribution_model']);
        $mediumExpression = $this->dimensionExpression('medium', $context['attribution_model']);
        $campaignExpression = $this->dimensionExpression('campaign', $context['attribution_model']);
        $contentExpression = $this->dimensionExpression('content', $context['attribution_model']);
        $termExpression = $this->dimensionExpression('term', $context['attribution_model']);
        $referrerExpression = $this->dimensionExpression('referrer', $context['attribution_model']);

        $attributed = $context['attribution_model'] !== SavedSignalReportDefinition::ATTRIBUTION_MODEL_EVENT;
        $query = SignalReportRevenue::joinReportingCurrency($query);

        $table = $query->getModel()->getTable();
        $result = $query
            ->select('tracked_property_id')
            ->selectRaw($attributed ? 'MIN(CAST(attribution_touch_id AS text)) as id' : 'MIN(CAST(id AS text)) as id')
            ->addSelect(new IdentifierExpression("COALESCE(%s, 'direct') as acquisition_source", [$sourceExpression]))
            ->addSelect(new IdentifierExpression("COALESCE(%s, 'direct') as acquisition_medium", [$mediumExpression]))
            ->addSelect(new IdentifierExpression("COALESCE(%s, '(none)') as acquisition_campaign", [$campaignExpression]))
            ->addSelect(new IdentifierExpression("COALESCE(%s, '(none)') as acquisition_content", [$contentExpression]))
            ->addSelect(new IdentifierExpression("COALESCE(%s, '(none)') as acquisition_term", [$termExpression]))
            ->addSelect(new IdentifierExpression("COALESCE(%s, '(direct)') as acquisition_referrer", [$referrerExpression]))
            ->selectRaw($attributed ? 'SUM(attribution_credit) as events' : 'COUNT(*) as events')
            ->selectRaw('COUNT(DISTINCT (' . ReportActor::EVENT_KEY . ')) as visitors')
            ->selectRaw($attributed ? "COALESCE(SUM(attribution_credit) FILTER (WHERE event_category = 'conversion'), 0) as conversions" : "COUNT(*) FILTER (WHERE event_category = 'conversion') as conversions")
            ->addSelect(SignalReportRevenue::conditionalRevenueSum($table, $this->revenueColumn($context['attribution_model'])))
            ->selectRaw('MAX(occurred_at) as last_seen_at')
            ->with('trackedProperty')
            ->groupBy('tracked_property_id')
            ->groupBy($sourceExpression)
            ->groupBy($mediumExpression)
            ->groupBy($campaignExpression)
            ->groupBy($contentExpression)
            ->groupBy($termExpression)
            ->groupBy($referrerExpression);

        if (ReportingPrivacy::appliesToAllBreakdowns()) {
            $result->havingRaw('COUNT(DISTINCT (' . ReportActor::COHORT_ACTOR_KEY . ')) >= ?', [ReportingPrivacy::minCohortSize()]);
        }

        return $result;
    }

    /**
     * @return Builder<SignalEvent>
     */
    private function baseQuery(?string $trackedPropertyId, ?string $from, ?string $until, ?string $signalSegmentId, string $attributionModel, string $conversionEventName, int $lookbackDays): Builder
    {
        $query = SignalEvent::query();

        if ($attributionModel !== SavedSignalReportDefinition::ATTRIBUTION_MODEL_EVENT) {
            $query = $this->withAttributionDimensions($query, $trackedPropertyId, $from, $until, $attributionModel, $conversionEventName, $lookbackDays);
        }

        $query = $this->segmentReportFilter->applyToEventQuery($query, $signalSegmentId, $trackedPropertyId)
            ->when(
                $attributionModel !== SavedSignalReportDefinition::ATTRIBUTION_MODEL_EVENT,
                fn (Builder $query): Builder => $query->where('event_name', $conversionEventName)
            )
            ->when($attributionModel === SavedSignalReportDefinition::ATTRIBUTION_MODEL_EVENT, fn (Builder $query): Builder => $query->where(function (Builder $query): void {
                $query
                    ->whereNotNull('source')
                    ->orWhereNotNull('medium')
                    ->orWhereNotNull('campaign')
                    ->orWhereNotNull('content')
                    ->orWhereNotNull('term')
                    ->orWhereNotNull('referrer')
                    ->orWhereIn('event_category', ['page_view', 'screen_view']);
            }));
        ReportDateRange::forPropertyId($query, 'occurred_at', $from, $until, $trackedPropertyId);

        return $query;
    }

    /**
     * @param  Builder<SignalEvent>  $query
     * @return Builder<SignalEvent>
     */
    private function withAttributionDimensions(Builder $query, ?string $trackedPropertyId, ?string $from, ?string $until, string $attributionModel, string $conversionEventName, int $lookbackDays): Builder
    {
        $table = $query->getModel()->getTable();
        $outcomes = SignalEvent::query()->where('event_name', $conversionEventName)
            ->whereNotIn('event_name', SignalEvent::EXPERIENCE_RECORDING_EVENTS)
            ->when(filled($trackedPropertyId), fn (Builder $history): Builder => $history->where('tracked_property_id', $trackedPropertyId))
            ->tap(fn (Builder $history) => ReportDateRange::forPropertyId($history, 'occurred_at', $from, $until, $trackedPropertyId))
            ->select($table . '.*')
            ->toBase();

        $direction = $attributionModel === SavedSignalReportDefinition::ATTRIBUTION_MODEL_FIRST_TOUCH ? 'asc' : 'desc';
        $makeTouch = function (bool $byIdentity) use ($attributionModel, $direction, $lookbackDays): Builder {
            $touch = SignalEvent::query()->select(['id', 'occurred_at', ...self::DIMENSIONS])
                ->whereNotIn('event_name', SignalEvent::EXPERIENCE_RECORDING_EVENTS)
                ->whereColumn('tracked_property_id', 'outcome.tracked_property_id')
                ->whereRaw('owner_type IS NOT DISTINCT FROM outcome.owner_type')
                ->whereRaw('owner_id IS NOT DISTINCT FROM outcome.owner_id')
                ->whereRaw('consent_id IS NOT DISTINCT FROM outcome.consent_id');

            if ($byIdentity) {
                $touch->whereColumn('signal_identity_id', 'outcome.signal_identity_id');
            } else {
                $touch->whereNull('signal_identity_id')
                    ->whereRaw('outcome.signal_identity_id IS NULL')
                    ->whereColumn('signal_session_id', 'outcome.signal_session_id');
            }

            $touch->whereIn('event_category', ['page_view', 'screen_view'])
                ->whereRaw('(occurred_at, id) < (outcome.occurred_at, outcome.id)')
                ->whereRaw("occurred_at >= outcome.occurred_at - CAST(? AS integer) * INTERVAL '1 day'", [$lookbackDays])
                ->when($attributionModel === SavedSignalReportDefinition::ATTRIBUTION_MODEL_LAST_NON_DIRECT, fn (Builder $touch): Builder => $touch->where(function (Builder $nonDirect): void {
                    $nonDirect->whereRaw("NULLIF(LOWER(source), 'direct') IS NOT NULL AND source <> ''")
                        ->orWhereRaw("LOWER(medium) NOT IN ('direct', '(none)', 'none', '')")
                        ->orWhereNotNull('campaign')
                        ->orWhereNotNull('referrer');
                }))
                ->orderBy('occurred_at', $direction)
                ->orderBy('id', $direction)
                ->when(! SavedSignalReportDefinition::usesWeightedAttribution($attributionModel), fn (Builder $touch): Builder => $touch->limit(1));

            return $touch;
        };
        $identityTouch = $makeTouch(true)->toBase();
        $sessionTouch = $makeTouch(false)->toBase();
        $touch = $identityTouch->newQuery()->fromSub($identityTouch, 'touch_identity')->select('*')
            ->unionAll($sessionTouch->newQuery()->fromSub($sessionTouch, 'touch_session')->select('*'));

        $ranked = $touch->newQuery()->fromSub($touch, 'candidate')->select('candidate.*')
            ->selectRaw('ROW_NUMBER() OVER (ORDER BY occurred_at, id) AS touch_position')
            ->selectRaw('COUNT(*) OVER () AS touch_count');
        $weight = match ($attributionModel) {
            SavedSignalReportDefinition::ATTRIBUTION_MODEL_TIME_DECAY => 'POWER(0.5::numeric, EXTRACT(EPOCH FROM (outcome.occurred_at - ranked.occurred_at)) / 604800)',
            SavedSignalReportDefinition::ATTRIBUTION_MODEL_POSITION => 'CASE WHEN touch_count <= 2 THEN 1::numeric WHEN touch_position IN (1, touch_count) THEN 0.4::numeric ELSE 0.2::numeric / (touch_count - 2) END',
            default => '1::numeric',
        };
        $weighted = $ranked->newQuery()->fromSub($ranked, 'ranked')->select('ranked.*')
            ->selectRaw($weight . ' AS raw_weight');
        $credits = $weighted->newQuery()->fromSub($weighted, 'weighted')->select('weighted.*')
            ->selectRaw('SUM(raw_weight) OVER () AS total_weight')
            ->selectRaw('SUM(raw_weight) OVER (ORDER BY touch_position ROWS UNBOUNDED PRECEDING) AS cumulative_weight');

        $attributed = $outcomes->newQuery()->fromSub($outcomes, 'outcome')
            ->leftJoinLateral($credits, 'touch')
            ->select('outcome.*')
            ->selectRaw('COALESCE(touch.id, outcome.id) AS attribution_touch_id')
            ->selectRaw('CASE WHEN touch.id IS NULL THEN 1::numeric ELSE (CASE WHEN touch.touch_position = touch.touch_count THEN 1::numeric ELSE ROUND(touch.cumulative_weight / touch.total_weight, 6) END) - ROUND((touch.cumulative_weight - touch.raw_weight) / touch.total_weight, 6) END AS attribution_credit')
            ->selectRaw('CASE WHEN touch.id IS NULL THEN outcome.revenue_minor ELSE (CASE WHEN touch.touch_position = touch.touch_count THEN outcome.revenue_minor ELSE FLOOR(outcome.revenue_minor::numeric * touch.cumulative_weight / touch.total_weight) END) - FLOOR(outcome.revenue_minor::numeric * (touch.cumulative_weight - touch.raw_weight) / touch.total_weight) END AS attributed_revenue_minor');

        foreach (self::DIMENSIONS as $field) {
            $attributed->addSelect(new IdentifierExpression('CASE WHEN touch.id IS NOT NULL THEN %s ELSE %s END AS %s', ['touch.' . $field, 'outcome.' . $field, 'attributed_' . $field]));
        }

        return $query->fromSub($attributed, $table);
    }

    private function revenueColumn(string $attributionModel): string
    {
        return $attributionModel === SavedSignalReportDefinition::ATTRIBUTION_MODEL_EVENT ? 'revenue_minor' : 'attributed_revenue_minor';
    }

    private function dimensionExpression(string $field, string $attributionModel): string
    {
        return $attributionModel === SavedSignalReportDefinition::ATTRIBUTION_MODEL_EVENT
            ? $field
            : 'attributed_' . $field;
    }

    /**
     * @return array{tracked_property_id:string|null,from:string|null,until:string|null,signal_segment_id:string|null,attribution_model:string,conversion_event_name:string,lookback_days:int}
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
                ? SavedSignalReportDefinition::attributionModel(['attribution_model' => $attributionModel])
                : SavedSignalReportDefinition::attributionModel($settings),
            'conversion_event_name' => SavedSignalReportDefinition::conversionEventName($settings),
            'lookback_days' => SavedSignalReportDefinition::attributionLookbackDays($settings),
        ];
    }
}
