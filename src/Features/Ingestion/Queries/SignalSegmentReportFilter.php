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
use Illuminate\Database\Query\Builder as QueryBuilder;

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
    public function applyToEventQuery(Builder $query, ?string $signalSegmentId, ?string $trackedPropertyId = null, ?string $cohortCteName = null): Builder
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
            return $this->applyCohort($query, $segment, $trackedPropertyId, $cohortCteName);
        }

        return $this->conditionQueryService->apply($query, $segment->conditions, $segment->matchType);
    }

    /**
     * @param  Builder<SignalSession>  $query
     * @return Builder<SignalSession>
     */
    public function applyToSessionQuery(Builder $query, ?string $signalSegmentId, ?string $trackedPropertyId = null, ?string $cohortCteName = null): Builder
    {
        $segment = $this->configuration->segment($signalSegmentId);

        if ($signalSegmentId !== null && $signalSegmentId !== '' && $segment === null) {
            return $query->whereRaw('1 = 0');
        }

        if ($segment === null) {
            return $query;
        }

        if ($segment->membershipType === 'cohort') {
            return $this->applyCohort($query, $segment, $trackedPropertyId, $cohortCteName);
        }

        return $query->whereHas('events', function (Builder $eventQuery) use ($segment): void {
            $this->conditionQueryService->apply($eventQuery->whereNotIn('event_name', SignalEvent::EXPERIENCE_RECORDING_EVENTS), $segment->conditions, $segment->matchType);
        });
    }

    /**
     * @param  Builder<SignalIdentity>  $query
     * @return Builder<SignalIdentity>
     */
    public function applyToIdentityQuery(Builder $query, ?string $signalSegmentId, ?string $trackedPropertyId = null, ?string $cohortCteName = null): Builder
    {
        $segment = $this->configuration->segment($signalSegmentId);

        if ($signalSegmentId !== null && $signalSegmentId !== '' && $segment === null) {
            return $query->whereRaw('1 = 0');
        }

        if ($segment === null) {
            return $query;
        }

        if ($segment->membershipType === 'cohort') {
            return $this->applyCohort($query, $segment, $trackedPropertyId, $cohortCteName);
        }

        return $query->whereHas('events', function (Builder $eventQuery) use ($segment): void {
            $this->conditionQueryService->apply($eventQuery->whereNotIn('event_name', SignalEvent::EXPERIENCE_RECORDING_EVENTS), $segment->conditions, $segment->matchType);
        });
    }

    /**
     * @return array{name:string,sql:string,bindings:list<mixed>}|null
     */
    public function cohortCte(?string $signalSegmentId, ?string $trackedPropertyId = null): ?array
    {
        $segment = $this->configuration->segment($signalSegmentId);

        if ($segment === null || $segment->membershipType !== 'cohort') {
            return null;
        }

        $matching = $this->matchingQuery($segment, $trackedPropertyId);

        return [
            'name' => 'signals_cohort',
            'sql' => 'signals_cohort AS MATERIALIZED (' . $matching->toSql() . ')',
            'bindings' => $matching->getBindings(),
        ];
    }

    public function cohortMembershipQuery(?string $signalSegmentId, ?string $trackedPropertyId = null): ?QueryBuilder
    {
        $segment = $this->configuration->segment($signalSegmentId);

        if ($segment === null || $segment->membershipType !== 'cohort') {
            return null;
        }

        $matching = $this->matchingQuery($segment, $trackedPropertyId);

        return $matching->newQuery()
            ->fromSub($matching, 'cohort_member')
            ->select(['cohort_member.tracked_property_id', 'cohort_member.owner_type', 'cohort_member.owner_id', 'cohort_member.consent_id', 'cohort_member.actor_kind', 'cohort_member.actor_id'])
            ->distinct();
    }

    private function matchingQuery(SegmentDefinition $segment, ?string $trackedPropertyId = null): QueryBuilder
    {
        $now = CarbonImmutable::now()->utc();
        $query = SignalEvent::query()->forOwner()
            ->where('occurred_at', '>=', $now->subDays($segment->lookbackDays)->toIso8601String())
            ->where('occurred_at', '<', $now->toIso8601String())
            ->whereNotIn('event_name', SignalEvent::EXPERIENCE_RECORDING_EVENTS);

        if (filled($trackedPropertyId)) {
            $query->where('tracked_property_id', $trackedPropertyId);
        }

        if ($segment->minimumEvents > 1) {
            $query->where(function (Builder $linked): void {
                $linked->whereNotNull('signal_identity_id')->orWhereNotNull('signal_session_id');
            });
        }

        return $this->conditionQueryService->apply($query, $segment->conditions, $segment->matchType)
            ->select(['tracked_property_id', 'owner_type', 'owner_id', 'consent_id'])
            ->selectRaw(ReportActor::EVENT_KIND . ' AS actor_kind')
            ->selectRaw(ReportActor::EVENT_ID . ' AS actor_id')
            ->groupBy('tracked_property_id', 'owner_type', 'owner_id', 'consent_id', 'actor_kind', 'actor_id')
            ->havingRaw('COUNT(*) >= ?', [$segment->minimumEvents])->toBase();
    }

    /**
     * @template TModel of SignalEvent|SignalSession|SignalIdentity
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function applyCohort(Builder $query, SegmentDefinition $segment, ?string $trackedPropertyId = null, ?string $cohortCteName = null): Builder
    {
        $outer = $query->getModel();
        $matching = $this->matchingQuery($segment, $trackedPropertyId);
        $membership = $cohortCteName !== null
            ? $matching->newQuery()->from($cohortCteName)->selectRaw('1')
            : $matching->newQuery()->fromSub($matching, 'cohort_member')->selectRaw('1');

        $alias = $cohortCteName ?? 'cohort_member';
        $membership
            ->whereColumn($alias . '.tracked_property_id', $outer->qualifyColumn('tracked_property_id'))
            ->whereRaw(new IdentifierExpression('%s IS NOT DISTINCT FROM %s', [$alias . '.owner_type', $outer->qualifyColumn('owner_type')]))
            ->whereRaw(new IdentifierExpression('%s IS NOT DISTINCT FROM %s', [$alias . '.owner_id', $outer->qualifyColumn('owner_id')]))
            ->whereRaw(new IdentifierExpression('%s IS NOT DISTINCT FROM %s', [$alias . '.consent_id', $outer->qualifyColumn('consent_id')]));

        if ($outer instanceof SignalIdentity) {
            $membership->where($alias . '.actor_kind', 'identity')->whereColumn($alias . '.actor_id', $outer->qualifyColumn('id'));
        } elseif ($outer instanceof SignalSession) {
            $membership
                ->whereRaw(new IdentifierExpression("%s.actor_kind = CASE WHEN %s IS NOT NULL THEN 'identity' ELSE 'session' END", [$alias, $outer->qualifyColumn('signal_identity_id')]))
                ->whereRaw(new IdentifierExpression('%s.actor_id = COALESCE(%s, %s)', [$alias, $outer->qualifyColumn('signal_identity_id'), $outer->qualifyColumn('id')]));
        } else {
            $membership
                ->whereRaw(new IdentifierExpression("%s.actor_kind = CASE WHEN %s IS NOT NULL THEN 'identity' WHEN %s IS NOT NULL THEN 'session' ELSE 'event' END", [$alias, $outer->qualifyColumn('signal_identity_id'), $outer->qualifyColumn('signal_session_id')]))
                ->whereRaw(new IdentifierExpression('%s.actor_id = COALESCE(%s, %s, %s)', [$alias, $outer->qualifyColumn('signal_identity_id'), $outer->qualifyColumn('signal_session_id'), $outer->qualifyColumn('id')]));
        }

        return $query->whereExists($membership);
    }
}
