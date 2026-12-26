<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

interface LiveActivityReportRead
{
    /** @return array{items: list<array<string, mixed>>, next: string|null} */
    public function page(string $trackedPropertyId, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null, ?string $after = null, int $limit = 100): array;

    /**
     * @return array{events:int,page_views:int,conversions:int,revenue_minor?:int,currency?:string,revenue?:array<string, int>}
     */
    public function summary(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null): array;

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
    public function liveVisitors(?string $trackedPropertyId = null, int $windowMinutes = 5, ?string $signalSegmentId = null, int $limit = 15): array;
}
