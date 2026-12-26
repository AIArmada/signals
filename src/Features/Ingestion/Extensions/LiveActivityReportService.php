<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Extensions;

use AIArmada\Signals\Contracts\ReportInterface;
use AIArmada\Signals\Features\Ingestion\Api\LiveActivityReportRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Queries\ReportActor;
use AIArmada\Signals\Features\Ingestion\Queries\ReportDateRange;
use AIArmada\Signals\Features\Ingestion\Queries\SignalSegmentReportFilter;
use AIArmada\Signals\Support\ReportingPrivacy;
use AIArmada\Signals\Support\ReportStatementTimeout;
use AIArmada\Signals\Support\SignalReportRevenue;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\Cursor;
use InvalidArgumentException;
use stdClass;

final class LiveActivityReportService implements LiveActivityReportRead, ReportInterface
{
    public function type(): string
    {
        return 'live_activity';
    }

    public function name(): string
    {
        return 'Live Activity';
    }

    public function __construct(private readonly SignalSegmentReportFilter $segmentReportFilter) {}

    /**
     * @return array{events:int,page_views:int,conversions:int,revenue_minor?:int,currency?:string,revenue?:array<string, int>}
     */
    public function summary(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null): array
    {
        $rows = $this->baseQuery($trackedPropertyId, $from, $until, $signalSegmentId)->toBase()
            ->selectRaw('UPPER(currency) as currency')
            ->selectRaw('COUNT(*) as events')
            ->selectRaw("COUNT(*) FILTER (WHERE event_category = 'page_view') as page_views")
            ->selectRaw("COUNT(*) FILTER (WHERE event_category = 'conversion') as conversions")
            ->selectRaw('COALESCE(SUM(revenue_minor), 0) as revenue_minor')
            ->groupByRaw('UPPER(currency)')
            ->get();

        $events = 0;
        $pageViews = 0;
        $conversions = 0;

        foreach ($rows as $row) {
            $events += (int) $row->events;
            $pageViews += (int) $row->page_views;
            $conversions += (int) $row->conversions;
        }

        return [
            'events' => $events,
            'page_views' => $pageViews,
            'conversions' => $conversions,
            ...SignalReportRevenue::shape($trackedPropertyId, SignalReportRevenue::fromCurrencyRows($rows->all())),
        ];
    }

    /**
     * @return array{
     *     window_minutes:int,
     *     as_of:string,
     *     since:string,
     *     active_visitors:int,
     *     active_sessions:int,
     *     active_pages:int,
     *     events:int,
     *     page_views:int,
     *     avg_duration_milliseconds:int,
     *     avg_active_duration_milliseconds:int,
     *     pages:list<array{tracked_property_id:string,path:string,visitors:int,sessions:int,avg_duration_milliseconds:int,avg_active_duration_milliseconds:int,last_occurred_at:string|null}>,
     *     flows:list<array{tracked_property_id:string,entry_path:string,current_path:string,visitors:int,avg_duration_milliseconds:int,avg_active_duration_milliseconds:int}>,
     *     suppressed:bool
     * }
     */
    public function liveVisitors(?string $trackedPropertyId = null, int $windowMinutes = 5, ?string $signalSegmentId = null, int $limit = 15): array
    {
        $window = max(1, min(60, $windowMinutes));
        $rowLimit = max(1, min(100, $limit));
        $asOf = CarbonImmutable::now()->utc();
        $since = $asOf->subMinutes($window);

        $base = $this->segmentReportFilter->applyToEventQuery(
            SignalEvent::query()->forOwner(),
            $signalSegmentId,
            $trackedPropertyId,
        );

        if (filled($trackedPropertyId)) {
            $base->where('tracked_property_id', $trackedPropertyId);
        }

        $base->where('occurred_at', '>=', $since->toIso8601String())
            ->where('occurred_at', '<=', $asOf->toIso8601String());

        $model = $base->getModel();
        $connection = $model->getConnection();
        $sessionsTable = $connection->getQueryGrammar()->wrapTable((new SignalSession)->getTable());

        $windowQuery = $base->toBase()->select([
            $model->qualifyColumn('id'),
            $model->qualifyColumn('tracked_property_id'),
            $model->qualifyColumn('consent_id'),
            $model->qualifyColumn('signal_session_id'),
            $model->qualifyColumn('signal_identity_id'),
            $model->qualifyColumn('owner_type'),
            $model->qualifyColumn('owner_id'),
            $model->qualifyColumn('occurred_at'),
            $model->qualifyColumn('event_category'),
            $model->qualifyColumn('path'),
        ]);

        $suppress = ReportingPrivacy::appliesToAllBreakdowns();
        $minCohortSize = ReportingPrivacy::minCohortSize();
        $havingClause = $suppress ? 'HAVING COUNT(DISTINCT cohort_key) >= ?' : '';

        /** @var list<mixed> $bindings */
        $bindings = [...$windowQuery->getBindings()];

        if ($suppress) {
            $bindings[] = $minCohortSize;
        }
        $bindings[] = $rowLimit;

        if ($suppress) {
            $bindings[] = $minCohortSize;
        }
        $bindings[] = $rowLimit;

        if ($suppress) {
            $bindings[] = $minCohortSize;
            $bindings[] = $minCohortSize;
            $suppressedSql = 'EXISTS (SELECT 1 FROM active_actors GROUP BY tracked_property_id, current_path HAVING COUNT(DISTINCT cohort_key) < ?)'
                . ' OR EXISTS (SELECT 1 FROM active_actors GROUP BY tracked_property_id, entry_path, current_path HAVING COUNT(DISTINCT cohort_key) < ?)';
        } else {
            $suppressedSql = 'false';
        }

        $sql = 'WITH windowed AS (' . $windowQuery->toSql() . '), '
            . 'actor_events AS ('
            . 'SELECT tracked_property_id, '
            . ReportActor::EVENT_KIND . ' AS actor_kind, '
            . ReportActor::EVENT_ID . ' AS actor_id, '
            . ReportActor::COHORT_ACTOR_KEY . ' AS cohort_key, '
            . 'signal_session_id, owner_type, owner_id, path, event_category, occurred_at, id '
            . 'FROM windowed'
            . '), '
            . 'latest_actor AS ('
            . 'SELECT DISTINCT ON (tracked_property_id, actor_kind, actor_id) '
            . 'tracked_property_id, actor_kind, actor_id, cohort_key, signal_session_id, owner_type, owner_id, occurred_at AS last_occurred_at '
            . 'FROM actor_events '
            . 'ORDER BY tracked_property_id, actor_kind, actor_id, occurred_at DESC, id DESC'
            . '), '
            . 'latest_actor_path AS ('
            . 'SELECT DISTINCT ON (tracked_property_id, actor_kind, actor_id) '
            . 'tracked_property_id, actor_kind, actor_id, path AS last_non_null_path '
            . 'FROM actor_events '
            . "WHERE path IS NOT NULL AND path <> '' "
            . 'ORDER BY tracked_property_id, actor_kind, actor_id, occurred_at DESC, id DESC'
            . '), '
            . 'active_actors AS ('
            . 'SELECT '
            . 'la.tracked_property_id, la.actor_kind, la.actor_id, la.cohort_key, la.signal_session_id, '
            . "COALESCE(NULLIF(lap.last_non_null_path, ''), NULLIF(live_sessions.exit_path, ''), '(unknown)') AS current_path, "
            . "COALESCE(NULLIF(live_sessions.entry_path, ''), NULLIF(lap.last_non_null_path, ''), '(unknown)') AS entry_path, "
            . 'COALESCE(live_sessions.duration_milliseconds, 0) AS duration_milliseconds, '
            . 'COALESCE(live_sessions.active_duration_milliseconds, 0) AS active_duration_milliseconds, '
            . 'la.last_occurred_at '
            . 'FROM latest_actor la '
            . 'LEFT JOIN latest_actor_path lap ON lap.tracked_property_id = la.tracked_property_id AND lap.actor_kind = la.actor_kind AND lap.actor_id = la.actor_id '
            . 'LEFT JOIN ' . $sessionsTable . ' AS live_sessions '
            . 'ON live_sessions.id = la.signal_session_id '
            . 'AND live_sessions.tracked_property_id = la.tracked_property_id '
            . 'AND live_sessions.owner_type IS NOT DISTINCT FROM la.owner_type '
            . 'AND live_sessions.owner_id IS NOT DISTINCT FROM la.owner_id'
            . '), '
            . 'summary_totals AS ('
            . 'SELECT '
            . 'COUNT(*)::int AS events, '
            . "COUNT(*) FILTER (WHERE event_category = 'page_view')::int AS page_views, "
            . 'COUNT(DISTINCT (tracked_property_id, signal_session_id)) FILTER (WHERE signal_session_id IS NOT NULL)::int AS active_sessions '
            . 'FROM actor_events'
            . '), '
            . 'actor_totals AS ('
            . 'SELECT '
            . 'COUNT(*)::int AS active_visitors, '
            . 'COUNT(DISTINCT (tracked_property_id, current_path))::int AS active_pages, '
            . 'COALESCE(ROUND(AVG(duration_milliseconds) FILTER (WHERE signal_session_id IS NOT NULL)), 0)::bigint AS avg_duration_milliseconds, '
            . 'COALESCE(ROUND(AVG(active_duration_milliseconds) FILTER (WHERE signal_session_id IS NOT NULL)), 0)::bigint AS avg_active_duration_milliseconds '
            . 'FROM active_actors'
            . '), '
            . 'page_groups AS ('
            . 'SELECT '
            . 'tracked_property_id, current_path, '
            . 'COUNT(*)::int AS visitors, '
            . 'COUNT(DISTINCT signal_session_id) FILTER (WHERE signal_session_id IS NOT NULL)::int AS sessions, '
            . 'COALESCE(ROUND(AVG(duration_milliseconds) FILTER (WHERE signal_session_id IS NOT NULL)), 0)::bigint AS avg_duration_milliseconds, '
            . 'COALESCE(ROUND(AVG(active_duration_milliseconds) FILTER (WHERE signal_session_id IS NOT NULL)), 0)::bigint AS avg_active_duration_milliseconds, '
            . 'MAX(last_occurred_at) AS last_occurred_at '
            . 'FROM active_actors '
            . 'GROUP BY tracked_property_id, current_path '
            . $havingClause . ' '
            . 'ORDER BY visitors DESC, last_occurred_at DESC, current_path ASC, tracked_property_id ASC '
            . 'LIMIT ?'
            . '), '
            . 'flow_groups AS ('
            . 'SELECT '
            . 'tracked_property_id, entry_path, current_path, '
            . 'COUNT(*)::int AS visitors, '
            . 'COALESCE(ROUND(AVG(duration_milliseconds) FILTER (WHERE signal_session_id IS NOT NULL)), 0)::bigint AS avg_duration_milliseconds, '
            . 'COALESCE(ROUND(AVG(active_duration_milliseconds) FILTER (WHERE signal_session_id IS NOT NULL)), 0)::bigint AS avg_active_duration_milliseconds '
            . 'FROM active_actors '
            . 'GROUP BY tracked_property_id, entry_path, current_path '
            . $havingClause . ' '
            . 'ORDER BY visitors DESC, entry_path ASC, current_path ASC, tracked_property_id ASC '
            . 'LIMIT ?'
            . ') '
            . 'SELECT '
            . 'at.active_visitors, st.active_sessions, at.active_pages, st.events, st.page_views, '
            . 'at.avg_duration_milliseconds, at.avg_active_duration_milliseconds, '
            . 'COALESCE((SELECT jsonb_agg(jsonb_build_object('
            . "'tracked_property_id', p.tracked_property_id, "
            . "'path', p.current_path, "
            . "'visitors', p.visitors, "
            . "'sessions', p.sessions, "
            . "'avg_duration_milliseconds', p.avg_duration_milliseconds, "
            . "'avg_active_duration_milliseconds', p.avg_active_duration_milliseconds, "
            . "'last_occurred_at', p.last_occurred_at"
            . ") ORDER BY p.visitors DESC, p.last_occurred_at DESC, p.current_path ASC, p.tracked_property_id ASC) FROM page_groups p), '[]'::jsonb) AS pages, "
            . 'COALESCE((SELECT jsonb_agg(jsonb_build_object('
            . "'tracked_property_id', f.tracked_property_id, "
            . "'entry_path', f.entry_path, "
            . "'current_path', f.current_path, "
            . "'visitors', f.visitors, "
            . "'avg_duration_milliseconds', f.avg_duration_milliseconds, "
            . "'avg_active_duration_milliseconds', f.avg_active_duration_milliseconds"
            . ") ORDER BY f.visitors DESC, f.entry_path ASC, f.current_path ASC, f.tracked_property_id ASC) FROM flow_groups f), '[]'::jsonb) AS flows, "
            . '(' . $suppressedSql . ') AS suppressed '
            . 'FROM actor_totals at CROSS JOIN summary_totals st';

        /** @var stdClass|null $row */
        $row = ReportStatementTimeout::run(
            $connection,
            static fn () => $connection->selectOne($sql, $bindings),
        );

        $rawPages = $row !== null ? json_decode((string) ($row->pages ?? '[]'), true) : [];
        $rawFlows = $row !== null ? json_decode((string) ($row->flows ?? '[]'), true) : [];

        $pages = [];
        if (is_array($rawPages)) {
            foreach ($rawPages as $page) {
                if (! is_array($page)) {
                    continue;
                }

                $pages[] = [
                    'tracked_property_id' => (string) ($page['tracked_property_id'] ?? ''),
                    'path' => (string) ($page['path'] ?? '(unknown)'),
                    'visitors' => (int) ($page['visitors'] ?? 0),
                    'sessions' => (int) ($page['sessions'] ?? 0),
                    'avg_duration_milliseconds' => (int) ($page['avg_duration_milliseconds'] ?? 0),
                    'avg_active_duration_milliseconds' => (int) ($page['avg_active_duration_milliseconds'] ?? 0),
                    'last_occurred_at' => is_string($page['last_occurred_at'] ?? null) ? $page['last_occurred_at'] : null,
                ];
            }
        }

        $flows = [];
        if (is_array($rawFlows)) {
            foreach ($rawFlows as $flow) {
                if (! is_array($flow)) {
                    continue;
                }

                $flows[] = [
                    'tracked_property_id' => (string) ($flow['tracked_property_id'] ?? ''),
                    'entry_path' => (string) ($flow['entry_path'] ?? '(unknown)'),
                    'current_path' => (string) ($flow['current_path'] ?? '(unknown)'),
                    'visitors' => (int) ($flow['visitors'] ?? 0),
                    'avg_duration_milliseconds' => (int) ($flow['avg_duration_milliseconds'] ?? 0),
                    'avg_active_duration_milliseconds' => (int) ($flow['avg_active_duration_milliseconds'] ?? 0),
                ];
            }
        }

        return [
            'window_minutes' => $window,
            'as_of' => $asOf->toIso8601String(),
            'since' => $since->toIso8601String(),
            'active_visitors' => (int) ($row->active_visitors ?? 0),
            'active_sessions' => (int) ($row->active_sessions ?? 0),
            'active_pages' => (int) ($row->active_pages ?? 0),
            'events' => (int) ($row->events ?? 0),
            'page_views' => (int) ($row->page_views ?? 0),
            'avg_duration_milliseconds' => (int) ($row->avg_duration_milliseconds ?? 0),
            'avg_active_duration_milliseconds' => (int) ($row->avg_active_duration_milliseconds ?? 0),
            'pages' => $pages,
            'flows' => $flows,
            'suppressed' => (bool) ($row->suppressed ?? false),
        ];
    }

    /** @return array{items: list<array<string, mixed>>, next: string|null} */
    public function page(string $trackedPropertyId, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null, ?string $after = null, int $limit = 100): array
    {
        $cursor = $after === null ? null : Cursor::fromEncoded($after);

        if ($after !== null && $cursor === null) {
            throw new InvalidArgumentException('Invalid Signals activity cursor.');
        }

        $query = $this->baseQuery($trackedPropertyId, $from, $until, $signalSegmentId)
            ->orderByDesc('occurred_at')->orderByDesc('id');
        $columns = ['id', 'tracked_property_id', 'occurred_at', 'event_name', 'event_category', 'path', 'source', 'medium', 'campaign', 'active_duration_milliseconds'];

        if (config('signals.features.monetary.enabled', true)) {
            $columns = [...$columns, 'revenue_minor', 'refunded_minor', 'currency'];
        }

        $page = $query->cursorPaginate(max(1, min(1000, $limit)), $columns, 'cursor', $cursor);

        return [
            'items' => array_values(array_map(static fn (SignalEvent $event): array => $event->toArray(), $page->items())),
            'next' => $page->nextCursor()?->encode(),
        ];
    }

    /**
     * @return Builder<SignalEvent>
     */
    public function getTableQuery(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null): Builder
    {
        $columns = ['id', 'tracked_property_id', 'signal_session_id', 'occurred_at', 'event_name', 'event_category', 'path'];

        if (config('signals.features.monetary.enabled', true)) {
            $columns = [...$columns, 'revenue_minor', 'currency'];
        }

        return $this->baseQuery($trackedPropertyId, $from, $until, $signalSegmentId)
            ->select($columns)
            ->with(['trackedProperty:id,name', 'session:id,device_type,browser,browser_version,os,os_version,device_brand,device_model,country_code,country_source'])
            ->orderByDesc('occurred_at')->orderByDesc('id');
    }

    /**
     * @return Builder<SignalEvent>
     */
    private function baseQuery(?string $trackedPropertyId, ?string $from, ?string $until, ?string $signalSegmentId): Builder
    {
        $query = $this->segmentReportFilter->applyToEventQuery(SignalEvent::query()->forOwner(), $signalSegmentId, $trackedPropertyId);
        ReportDateRange::forPropertyId($query, 'occurred_at', $from, $until, $trackedPropertyId);

        return $query;
    }
}
