<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Queries;

use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use Illuminate\Database\Query\Builder;

final class ReportActor
{
    public const string EVENT_KIND = "CASE WHEN signal_identity_id IS NOT NULL THEN 'identity' WHEN signal_session_id IS NOT NULL THEN 'session' ELSE 'event' END";

    public const string EVENT_ID = 'COALESCE(signal_identity_id, signal_session_id, id)';

    public const string EVENT_KEY = 'tracked_property_id, ' . self::EVENT_KIND . ', ' . self::EVENT_ID;

    public const string SESSION_KEY = "tracked_property_id, CASE WHEN signal_identity_id IS NOT NULL THEN 'identity' ELSE 'session' END, COALESCE(signal_identity_id, id)";

    public const string CONVERTED_VISITORS = 'COUNT(DISTINCT (' . self::EVENT_KEY . ")) FILTER (WHERE event_category = 'conversion')";

    public const string COHORT_ACTOR_KEY = "CASE WHEN consent_id IS NOT NULL THEN 'c:' || consent_id::text WHEN signal_identity_id IS NOT NULL THEN 'i:' || signal_identity_id::text WHEN signal_session_id IS NOT NULL THEN 's:' || signal_session_id::text ELSE 'e:' || id::text END";

    public const string SESSION_COHORT_ACTOR_KEY = "CASE WHEN consent_id IS NOT NULL THEN 'c:' || consent_id::text WHEN signal_identity_id IS NOT NULL THEN 'i:' || signal_identity_id::text ELSE 's:' || id::text END";

    public static function eventCohortKey(?string $table = null): string
    {
        if ($table === null || $table === '') {
            return self::COHORT_ACTOR_KEY;
        }

        return "CASE WHEN {$table}.consent_id IS NOT NULL THEN 'c:' || {$table}.consent_id::text WHEN {$table}.signal_identity_id IS NOT NULL THEN 'i:' || {$table}.signal_identity_id::text WHEN {$table}.signal_session_id IS NOT NULL THEN 's:' || {$table}.signal_session_id::text ELSE 'e:' || {$table}.id::text END";
    }

    public static function sessionCohortKey(?string $table = null): string
    {
        if ($table === null || $table === '') {
            return self::SESSION_COHORT_ACTOR_KEY;
        }

        return "CASE WHEN {$table}.consent_id IS NOT NULL THEN 'c:' || {$table}.consent_id::text WHEN {$table}.signal_identity_id IS NOT NULL THEN 'i:' || {$table}.signal_identity_id::text ELSE 's:' || {$table}.id::text END";
    }

    public static function groupedEvents(Builder $query): Builder
    {
        // An event without a linked identity or session is itself a unique actor.
        // Count those events in one bucket instead of grouping by millions of unique UUIDs.
        $linkedActor = 'COALESCE(signal_identity_id, signal_session_id)';

        return $query->select('tracked_property_id')
            ->selectRaw(self::EVENT_KIND . ' AS actor_kind')
            ->selectRaw($linkedActor . ' AS actor_id')
            ->selectRaw('COUNT(*) AS actor_events')
            ->selectRaw("COUNT(*) FILTER (WHERE event_category = 'conversion') AS actor_conversions")
            ->groupByRaw('tracked_property_id, ' . self::EVENT_KIND . ', ' . $linkedActor);
    }

    public static function countGroupedActors(Builder $query): Builder
    {
        return $query->newQuery()->fromSub($query, 'actors')
            ->selectRaw("COUNT(*) FILTER (WHERE actor_kind = 'identity') AS identities")
            ->selectRaw("COALESCE(SUM(CASE WHEN actor_kind = 'event' THEN actor_events ELSE 1 END), 0) AS visitors")
            ->selectRaw("COALESCE(SUM(CASE WHEN actor_kind = 'event' THEN actor_conversions WHEN actor_conversions > 0 THEN 1 ELSE 0 END), 0) AS converted_visitors")
            ->selectRaw("COALESCE(SUM(CASE WHEN actor_kind = 'event' THEN actor_events ELSE 0 END), 0) AS unlinked_visitors")
            ->selectRaw("COALESCE(SUM(CASE WHEN actor_kind = 'event' THEN actor_conversions ELSE 0 END), 0) AS unlinked_converted_visitors");
    }

    public static function conversionRate(int $convertedVisitors, int $visitors): float
    {
        return $visitors === 0 ? 0.0 : round($convertedVisitors / $visitors * 100, 2);
    }

    /** @return array{string, string, string} */
    public static function eventKey(SignalEvent $event): array
    {
        return [
            (string) $event->tracked_property_id,
            $event->signal_identity_id !== null ? 'identity' : ($event->signal_session_id !== null ? 'session' : 'event'),
            (string) ($event->signal_identity_id ?? $event->signal_session_id ?? $event->id),
        ];
    }
}
