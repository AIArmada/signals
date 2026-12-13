<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Queries;

use AIArmada\CommerceSupport\Support\IdentifierExpression;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Reporting\Api\ReportConfiguration;
use AIArmada\Signals\Features\Reporting\Api\SegmentDefinition;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

final class SignalSegmentReportFilter
{
    public function __construct(
        private readonly SignalEventConditionQueryService $conditionQueryService,
        private readonly ReportConfiguration $configuration,
    ) {}

    /**
     * @param  Builder<SignalEvent>  $query
     * @return Builder<SignalEvent>
     */
    public function applyToEventQuery(Builder $query, ?string $signalSegmentId): Builder
    {
        $query->whereNotIn('event_name', SignalEvent::EXPERIENCE_RECORDING_EVENTS);
        $segment = $this->configuration->segment($signalSegmentId);

        if ($signalSegmentId !== null && $signalSegmentId !== '' && $segment === null) {
            return $this->conditionQueryService->failClosed($query);
        }

        if ($segment === null) {
            return $query;
        }

        if ($segment->membershipType === 'cohort') {
            return $this->applyCohort($query, $segment);
        }

        return $this->conditionQueryService->apply($query, $segment->conditions, $segment->matchType);
    }

    /**
     * @param  Builder<SignalSession>  $query
     * @return Builder<SignalSession>
     */
    public function applyToSessionQuery(Builder $query, ?string $signalSegmentId): Builder
    {
        $segment = $this->configuration->segment($signalSegmentId);

        if ($signalSegmentId !== null && $signalSegmentId !== '' && $segment === null) {
            return $query->whereRaw('1 = 0');
        }

        if ($segment === null) {
            return $query;
        }

        if ($segment->membershipType === 'cohort') {
            return $this->applyCohort($query, $segment);
        }

        return $query->whereHas('events', function (Builder $eventQuery) use ($segment): void {
            $this->conditionQueryService->apply($eventQuery->whereNotIn('event_name', SignalEvent::EXPERIENCE_RECORDING_EVENTS), $segment->conditions, $segment->matchType);
        });
    }

    /**
     * @param  Builder<SignalIdentity>  $query
     * @return Builder<SignalIdentity>
     */
    public function applyToIdentityQuery(Builder $query, ?string $signalSegmentId): Builder
    {
        $segment = $this->configuration->segment($signalSegmentId);

        if ($signalSegmentId !== null && $signalSegmentId !== '' && $segment === null) {
            return $query->whereRaw('1 = 0');
        }

        if ($segment === null) {
            return $query;
        }

        if ($segment->membershipType === 'cohort') {
            return $this->applyCohort($query, $segment);
        }

        return $query->whereHas('events', function (Builder $eventQuery) use ($segment): void {
            $this->conditionQueryService->apply($eventQuery->whereNotIn('event_name', SignalEvent::EXPERIENCE_RECORDING_EVENTS), $segment->conditions, $segment->matchType);
        });
    }

    /**
     * @template TModel of SignalEvent|SignalSession|SignalIdentity
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function applyCohort(Builder $query, SegmentDefinition $segment): Builder
    {
        $outer = $query->getModel();
        $now = CarbonImmutable::now()->utc();
        $matching = $this->conditionQueryService->apply(
            SignalEvent::query()->forOwner()
                ->where('occurred_at', '>=', $now->subDays($segment->lookbackDays)->toIso8601String())
                ->where('occurred_at', '<', $now->toIso8601String())
                ->whereNotIn('event_name', SignalEvent::EXPERIENCE_RECORDING_EVENTS),
            $segment->conditions,
            $segment->matchType,
        )->select(['tracked_property_id', 'owner_type', 'owner_id', 'consent_id'])
            ->selectRaw(ReportActor::EVENT_KIND . ' AS actor_kind')
            ->selectRaw(ReportActor::EVENT_ID . ' AS actor_id')
            ->groupBy('tracked_property_id', 'owner_type', 'owner_id', 'consent_id', 'actor_kind', 'actor_id')
            ->havingRaw('COUNT(*) >= ?', [$segment->minimumEvents])->toBase();

        $membership = $matching->newQuery()->fromSub($matching, 'cohort_member')
            ->selectRaw('1')
            ->whereColumn('cohort_member.tracked_property_id', $outer->qualifyColumn('tracked_property_id'))
            ->whereRaw(new IdentifierExpression('%s IS NOT DISTINCT FROM %s', ['cohort_member.owner_type', $outer->qualifyColumn('owner_type')]))
            ->whereRaw(new IdentifierExpression('%s IS NOT DISTINCT FROM %s', ['cohort_member.owner_id', $outer->qualifyColumn('owner_id')]))
            ->whereRaw(new IdentifierExpression('%s IS NOT DISTINCT FROM %s', ['cohort_member.consent_id', $outer->qualifyColumn('consent_id')]));

        if ($outer instanceof SignalIdentity) {
            $membership->where('cohort_member.actor_kind', 'identity')->whereColumn('cohort_member.actor_id', $outer->qualifyColumn('id'));
        } elseif ($outer instanceof SignalSession) {
            $membership
                ->whereRaw(new IdentifierExpression("cohort_member.actor_kind = CASE WHEN %s IS NOT NULL THEN 'identity' ELSE 'session' END", [$outer->qualifyColumn('signal_identity_id')]))
                ->whereRaw(new IdentifierExpression('cohort_member.actor_id = COALESCE(%s, %s)', [$outer->qualifyColumn('signal_identity_id'), $outer->qualifyColumn('id')]));
        } else {
            $membership
                ->whereRaw(new IdentifierExpression("cohort_member.actor_kind = CASE WHEN %s IS NOT NULL THEN 'identity' WHEN %s IS NOT NULL THEN 'session' ELSE 'event' END", [$outer->qualifyColumn('signal_identity_id'), $outer->qualifyColumn('signal_session_id')]))
                ->whereRaw(new IdentifierExpression('cohort_member.actor_id = COALESCE(%s, %s, %s)', [$outer->qualifyColumn('signal_identity_id'), $outer->qualifyColumn('signal_session_id'), $outer->qualifyColumn('id')]));
        }

        return $query->whereExists($membership);
    }
}
