<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Extensions;

use AIArmada\Signals\Contracts\ReportInterface;
use AIArmada\Signals\Features\Ingestion\Api\LiveActivityReportRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Queries\ReportDateRange;
use AIArmada\Signals\Features\Ingestion\Queries\SignalSegmentReportFilter;
use AIArmada\Signals\Support\SignalReportRevenue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\Cursor;
use InvalidArgumentException;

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
