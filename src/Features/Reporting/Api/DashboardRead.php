<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Api;

use Carbon\CarbonImmutable;

interface DashboardRead
{
    /**
     * @return array{tracked_properties:int,identities:int|null,visitors:int|null,converted_visitors:int|null,sessions:int,bounced_sessions:int,engaged_sessions:int,bounce_rate:float,engagement_rate:float,conversion_rate:float|null,active_duration_milliseconds:int,page_views:int,screen_views:int,events:int,conversions:int,active_alert_rules:int,unread_alerts:int,revenue_minor?:int,refunded_minor?:int,net_revenue_minor?:int,currency?:string,revenue?:array<string, int>,refunded?:array<string, int>,net_revenue?:array<string, int>}
     */
    public function summary(?string $trackedPropertyId = null, ?CarbonImmutable $startAt = null, ?CarbonImmutable $endAt = null): array;

    /**
     * @return list<array{date:string,visitors:int,converted_visitors:int,sessions:int,bounced_sessions:int,engaged_sessions:int,bounce_rate:float,engagement_rate:float,conversion_rate:float,active_duration_milliseconds:int,page_views:int,screen_views:int,events:int,conversions:int,revenue_minor?:int,refunded_minor?:int,net_revenue_minor?:int,currency?:string,revenue?:array<string, int>,refunded?:array<string, int>,net_revenue?:array<string, int>}>
     */
    public function trend(?string $trackedPropertyId = null, ?CarbonImmutable $startAt = null, ?CarbonImmutable $endAt = null): array;

    /** @return array<string, string> */
    public function availableReports(): array;

    /** @return array<string, mixed> */
    public function report(string $type, ?string $trackedPropertyId = null, ?string $from = null, ?string $until = null): array;
}
