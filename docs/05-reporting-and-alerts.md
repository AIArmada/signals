---
title: Reporting And Alerts
---

# Reporting And Alerts

Signals owns generic analytics and alerting for the Commerce packages.

## Reporting surfaces

Signals ships dedicated services for:

- page views
- conversion funnels
- acquisition
- journeys
- retention
- content performance
- goals
- live activity
- devices and technology

These services all operate on the same owner-scoped Signals data and can be reused outside Filament.

Funnel stages are calculated in PostgreSQL over the complete matching event set, with identities, sessions and anonymous events distinguished within their tracked property. Each stage admits any valid ordered attempt, including a later attempt after a previous conversion window expires. Each actor counts once per stage; the earliest reachable final event supplies its revenue. Retention aggregates complete cohorts in PostgreSQL. Cohorts begin on the property's local calendar date of first observation. Return activity is measured from persisted events, never a mutable last-seen timestamp, and is bounded by the requested report end (or current time, whichever is earlier). Only identities whose entire evaluation window has elapsed enter the denominator; rates are null when no members are eligible. The overall rate is retained divided by eligible population. Saved retention definitions support rolling (on or after day N), exact day N, interval (N through N + interval length - 1), and daily recurring (activity on every day 1 through N), with an optional named return event. Dates are interpreted in each property's timezone.

## Reporting dates

Calendar report filters are inclusive local dates for each tracked property, implemented as half-open UTC timestamp ranges. A multi-property report applies the same calendar labels separately in each property's IANA timezone. Daylight-saving days may contain 23 or 25 hours. A property's reporting timezone and currency are immutable after creation so that existing daily aggregates and raw reporting retain the same calendar and monetary basis. Saved date filters require exact YYYY-MM-DD values and reject duplicate keys. Text contains, prefix and suffix conditions use case-insensitive matching; equality and membership remain case-sensitive. Raw report reads and daily telemetry use the same range calculation; retention observation windows use local calendar-day boundaries as well.

## Visual heatmap reporting

Visual heatmaps use a dedicated owner-scoped `HeatmapRead` contract instead of generic `AnalyticsQuery` dimensions. A query requires an owner-authorized property UUID, an exact approved path or constrained trailing wildcard, an approved `page_version`, a viewport bucket, a property-local range of at most 90 days, a map type (`click`, `rage`, `dead`, `scroll`, `element`), and an optional compatible cohort segment. Immutable DTOs return bins (16 px CSS resolution, automatically coarsening to 32/64 px and further when over 5000 bins), 5% scroll-reach bands, approved element rows with pagination, the ready snapshot descriptor, and explicit statuses: `ready`, `no_data`, `suppressed`, `background_pending`, `background_missing`, `background_failed`, `version_mismatch`, `outside_retention`, and `unsupported_segment`.

Privacy and accuracy invariants:

- The effective cohort floor is `max(5, signals.reporting.privacy.min_cohort_size)`, non-disableable for heatmaps even when the configured value is `0` (generic reports may disable suppression at `0`). It is enforced independently for whole results, bins, rage/dead bins, elements, scroll bands, segment-filtered results and path/version discovery. Cohort segment queries also suppress when the complement cohort is `1..min-1` (0 or `>= min` is allowed), so a segment cannot be derived by subtraction. Rage/dead counts are enforced in SQL `CASE` with the cohort floor. Small groups are withheld rather than rendered as zero.
- Scroll reach takes one maximum reach per eligible actor and view, includes initial exposures in the denominator, and reverse-aggregates at 5% bands. Scroll bands allow a zero complement and suppress a complement of `1..min-1`.
- Click aggregation maps document basis points onto the ready snapshot image dimensions (bins clamp `x`/`y` at the image bounds; geometry tolerance scales with document dimensions on very tall pages; clamped client `scroll_x`/`scroll_y` drive reach/clicks), preferring approved element rectangles and element-relative positions. Element keys never come from text, selectors, DOM IDs, URLs or values. When the page cohort passes but all approved element cohorts are small, element results return `suppressed`. Retention boundaries use `max(raw_pruned_before, configured events retention cutoff)`.
- Constrained trailing wildcard queries aggregate approved paths under one layout version and use the first ready matching snapshot (sorted by path) for coordinate mapping and the background image; use exact paths for precise background alignment.
- Results follow the resolved privacy policy for `analytics` and `experience_recording` (`experience_recording = 'exempt'` with `analytics` `'anonymous'` or `'exempt'` enables consent-free heatmaps; a `'required'` purpose needs a live grant; `browser_signals` GPC/DNT modes apply through the policy engine), exclude scrubbed/missing properties, and fail closed when heatmaps are disabled. There is no cross-version merging and no raw point export.
- Generic reporting, exports, schedules, dashboards, event explorer and alert evaluations exclude `custom.engagement.heatmap.point` and `custom.engagement.heatmap.reach`; these events never contribute sessions, actors, page views, conversions, revenue or alert metrics.
- Page snapshot baselines are shared property assets independent of visitor grants. Snapshot files are private and served only through authenticated short-lived signed Filament panel routes inside the panel/tenant boundary with live property/policy revalidation and `Cache-Control: private, no-store` and `X-Content-Type-Options: nosniff`; the route also fails closed when the Heatmaps UI or the Signals heatmaps integration is disabled. Withdrawal removes spatial observations, not the shared screenshot baseline.

The Filament Heatmaps page provides property/path/version/viewport/date/segment/map-type/opacity controls, a static screenshot with a Canvas 2D overlay, accessible tabular breakdowns, clear state messaging, and separate `signal-report.heatmap.capture` permission for requesting or retrying snapshots; a retry clears cached page state. See [Visual Heatmaps](09-visual-heatmaps.md).

## Currency-explicit reporting

Revenue is always reported with its currency. Reports never convert or sum across currencies implicitly:

- A single-property scope returns `revenue_minor` plus the property's uppercase `currency` code (for example `['revenue_minor' => 129900, 'currency' => 'MYR']`).
- A multi-property scope returns a `revenue` map keyed by uppercase currency code, with totals sorted by code (for example `['revenue' => ['MYR' => 129900, 'USD' => 5000]]`).

The same shape applies to dashboard summaries and trends, report summaries and rows, funnel stages, and goal rows. Funnel revenue is attributed to the final stage only, using the matched event's own currency. Acquisition and content tables aggregate event revenue only when the event currency matches its property's reporting currency, so rows in a different currency contribute zero.

Custom reports can reuse the shared shaping helpers instead of implementing currency rules themselves:

```php
use AIArmada\Signals\Support\SignalReportRevenue;

$summary = [
    'events' => 42,
    ...SignalReportRevenue::shape($trackedPropertyId, $revenueByCurrency),
];

// Group a filtered event query by uppercase currency.
$revenueByCurrency = SignalReportRevenue::byCurrency($query);
```

## Saved reports and segments

- `SavedSignalReport` stores reusable report state for supported report types
- `SignalSegment` stores reusable filter conditions that can be applied across reports and alerts
- both remain owner-scoped and should be resolved inside the current owner context

## Route-aware report filters

`SignalRouteCatalog` can convert named routes into path conditions that are safe to reuse in reports or segments:

```php
use AIArmada\Signals\Support\SignalRouteCatalog;

// Returns null for unknown or ineligible routes.
$condition = app(SignalRouteCatalog::class)->conditionForRouteName('pricing.show');

// ['field' => 'path', 'operator' => 'equals', 'value' => '/pricing']
```

Routes with path parameters return a `starts_with` condition instead.

## Alert lifecycle

1. `SignalEvent` records event name, category, owner, tracked property, revenue, and allowlisted properties.
2. `SignalAlertRule` defines metric, operator, threshold, timeframe, cooldown, event filters, channels, and destination keys.
3. `SignalAlertEvaluator` evaluates the rule against matching events.
4. `SignalAlertDispatcher` writes `SignalAlertLog` records and dispatches configured channels.
5. `signals:process-alerts` runs scheduled evaluation.
6. `DispatchSignalAlertDelivery` claims each delivery, sends outside any database transaction, then finalizes under a fresh row lock: a terminal `sent`/`dead` row always wins, a stale completion never regresses a newer claim, and `sent_at`/`dead_at` are preserved once set.

## Generic filters

Alert rules can filter by:

- event names,
- event categories,
- tracked property,
- event property conditions.

This is intentionally package-agnostic: cart, checkout, orders, vouchers, affiliates, and future packages can all use the same rule engine.

Revenue alert rules are currency-explicit. A rule scoped to a tracked property evaluates in that property's reporting currency. A global revenue rule must set `event_filters.currency`; the model rejects a new revenue rule without one. Events whose currency is missing or different never match a revenue rule, and a rule without a resolvable currency evaluates to `0.0` instead of guessing.

## Channels

Supported dispatch channels:

- database,
- email,
- webhook,
- Slack-compatible webhook.

Named destinations from config are preferred. Inline destinations are ignored unless explicitly enabled. With owner scoping enabled, global rules can use named destinations and tenant rules can use inline destinations. Inline rule destinations and queued delivery destinations are encrypted at rest. Inline rule destinations are excluded from audits, activity logs, and model serialization. Each inline entry declares its channel and destination fields.

```php
'inline_destinations' => [
    ['channel' => 'email', 'destination' => ['to' => 'ops@example.com']],
    ['channel' => 'slack', 'destination' => ['webhook_url' => 'https://hooks.slack.com/services/...']],
],
```

Delivery retries retain the specific sanitized failure code (`http_5xx`, `timeout`, `invalid_destination`, `unsafe_destination`, `unsupported_channel`). A worker that finds an active lease releases the queued job until the lease expires instead of acknowledging it, and a delivery whose alert log was already deleted is removed rather than retried.

## Evaluation strategy

- scheduled evaluation via `signals:process-alerts` is the baseline
- on-ingest evaluation can also be enabled through `signals.features.alerts.evaluate_on_ingest.enabled` (with `signals.features.alerts.evaluate_on_ingest.queue` controlling whether evaluation is queued)
- queued evaluation is recommended when alerts or geocoding could slow down ingest requests

## Idempotency

`SignalEvent` deduplicates on `(tracked_property_id, ingestion_source, idempotency_key)`: the same raw key submitted on browser and trusted boundaries creates two distinct events, while retries within one boundary return the original event. Trusted paths fall back to `source_event_id` when no explicit key is given. Use keys for listener retries within one boundary.

## Owner scoping

Report, alert, and command paths are owner-scoped. Global rows require explicit global context for mutation.

## ReportRegistry

Signals uses a `ReportRegistry` to manage pluggable report types. Telemetry-backed reports are tagged by the Ingestion feature service provider and resolved by the Reporting feature's registry. Built-in report classes implement `ReportInterface` directly:

| Report Type | Backing Service |
|---|---|
| `page_view` | `PageViewReportService` |
| `conversion_funnel` | `ConversionFunnelReportService` |
| `acquisition` | `AcquisitionReportService` |
| `journey` | `JourneyReportService` |
| `retention` | `RetentionReportService` |
| `content_performance` | `ContentPerformanceReportService` |
| `devices` | `DevicesReportService` |
| `goals` | `GoalsReportService` |
| `live_activity` | `LiveActivityReportService` |
| `event_explorer` | `EventExplorerReport` (delegates to `AnalyticsRead`) |

The registry is consumed by the Reporting feature's `DashboardRead` implementation. Each report implements `summary(?string $trackedPropertyId, ?string $from, ?string $until): array`, making the same data available outside the admin UI:

```php
use AIArmada\Signals\Features\Reporting\Api\DashboardRead;

$dashboard = app(DashboardRead::class);
$summary = $dashboard->report('page_view', trackedPropertyId: $property->id);

foreach ($dashboard->availableReports() as $type => $name) {
    $data = $dashboard->report($type);
}
```

For specialized report reads, inject the Ingestion `GoalsReportRead`, `RetentionReportRead`, `ConversionFunnelReportRead`, `AcquisitionReportRead`, `ContentPerformanceReportRead`, `DevicesReportRead`, `JourneyReportRead`, or `LiveActivityReportRead` interface. `LiveActivityReportRead::liveVisitors()` returns an owner-scoped, identifier-free real-time snapshot for the last 1–60 minutes: distinct active visitors, active sessions, active pages, event/page-view counts, average elapsed and active durations, visitors grouped by their most recent non-empty page path, and `entry_path` to `current_path` movement flows. Experience-recording heatmap events are excluded, and `all_breakdowns` cohort suppression applies to grouped page and flow rows. Database-backed Filament tables use the owner-scoped report query entry points on `SignalEvent` and `SignalSession`, rather than importing concrete report services.

To add a custom report, implement `ReportInterface` and register it on the Reporting feature's `ReportRegistry` singleton in your service provider. Built-in telemetry readers implement the interface directly and are discovered through the `signals.reports` extension slot.

Saved reports use the same report type identifiers as the report registry, including `page_view`, `journey`, `goals` and `devices`. The Filament report pages apply saved property, segment and date filters through a shared report-page lifecycle. The dashboard is not a saved report type. Settings are stored as a named JSON object, not a key/value list. Report types without configurable settings accept no settings; use property, segment and calendar filters instead.

Ordered funnels support visitor, identity and session actor scopes, optional intermediate steps, a per-step window and an overall conversion window. The first and final steps must be required. Both windows accept positive whole minutes or an omitted value for no limit. Invalid windows, attribution models and breakdown dimensions are rejected rather than silently substituted. Express path predicates as ordinary funnel conditions with field `path`, an operator and a value. Reached counts include valid optional-step skips; matched counts show actual matching activity. Average elapsed seconds is measured from the latest viable entry to each actor's earliest reachable matched event. An optional skip preserves the last matched event and does not reset either window.

Unordered funnels evaluate every required prefix in any chronological order, assigning a distinct recorded event to every matched step. Optional steps may be skipped. The overall window bounds the span between the earliest and latest events in a valid assignment; per-step windows are not defined for unordered funnels and are rejected. The earliest completion of a prefix determines its matched count and elapsed duration, with the shortest span as the first tie-breaker. Revenue belongs to the event matched to the final configured step. Unordered progress uses exact bipartite matching: for every subset of required steps, PostgreSQL computes the latest start that provides enough distinct matching events (Hall's marriage theorem). This avoids enumerating event assignments, including overlapping predicates. The selected final-stage event must remain feasible after pinning that event to its step. Unordered definitions support up to ten steps, with explicit validation rather than silent truncation; event volume is not capped.

Visitor counts use property-scoped actor identifiers with distinct identity, session and event kinds. Identified activity uses the identity ID, otherwise session ID, otherwise the individual event ID. Session reports use identity or session. A page is a property/path pair. Goal rates measure distinct converted visitors divided by eligible visitors with recorded activity in the applicable property, date and segment scope. Shared goals apply to the selected property as well. Goal summary counts and revenue deduplicate matching events across overlapping goals; per-goal rows can legitimately overlap and must not be added together.

Funnel breakdowns group each actor by the earliest event matching the first configured step within the report range, not the first event of the successful attempt. This stable attribution keeps group counts additive across all stages, including unordered funnels and later attempts; a missing dimension is a separate unknown group. Groups with no subsequent matches remain visible with zero counts. Breakdown revenue is currency-explicit.

A property-specific goal constrains its funnel step to that property. Removed or inactive goals and unavailable routes remain in the configured funnel as unmatched steps, rather than being silently removed or replaced by the starter funnel. Route predicates are mandatory even when additional step conditions use any-match semantics.

Dashboard period identities are exact distinct property/identity pairs with recorded events in the requested local-calendar range. A later return cannot erase historical activity, identify-only records do not count, and daily identity totals cannot be summed across days. Additive totals and trends read daily metric projections; exact distinct identity, visitor and converted-visitor counts use the daily actor membership projection, deduplicated across days. Projection freshness applies to both. If a requested local-calendar range intersects any selected property's raw-pruning watermark, the dashboard summary returns null for identities, visitors, converted_visitors and conversion_rate instead of presenting partial raw counts as exact or summing daily distinct actors. The Filament statistics explicitly show Unavailable. Retained daily trends and additive totals remain available under their own retention policy. A complete period with no matching actors still returns zero.

Daily projections count page views and screen views separately by their persisted `event_category` (`page_view` or `screen_view`); both also count as events. Dashboard summaries and trends expose both counts, sessions started on the property's local date, and sessions whose `bounced_at` marker is present. Engaged sessions are sessions with at least two accepted non-heartbeat events, at least 10,000 milliseconds of measured active duration, or a conversion. Bounced sessions are the complement, measured at aggregation time. New daily projection rows use UUID v7.

Dashboard visitors use the same property-scoped actor key as page views, funnels and goals. An identity is preferred over its session; an event without either identifier is a separate actor. Period visitor totals are exact distinct counts, never a sum of daily distinct counts. Daily trend visitors come from daily projections and represent that individual calendar day only. Converted visitors are distinct visitor actors with at least one event in the `conversion` category; conversion rate is 100 times converted visitors divided by visitors. Repeated conversions increase the event count but not the actor numerator. Empty denominators produce zero. Bounce and engagement rates use sessions started in the selected period. Active duration sums recorded, non-overlapping client activity intervals by event occurrence date; elapsed session duration is a separate metric. A positive active interval requires a session identifier and stable idempotency key, and is bounded to 60,000 milliseconds per event. The browser tracker measures visible activity intervals and sends them with stable idempotency keys. Other consented producers may explicitly record active intervals. No time is inferred from idle gaps.

`revenue_minor` (or the `revenue` currency map) measures gross receipts. `refunded_minor` (or `refunded`) measures separate trusted refund amounts, and `net_revenue_minor` (or `net_revenue`) is gross minus refunded, including negative periods. Refund events use category `refund` and cannot also carry gross receipts. Monetary events must match the property's reporting currency; no currency conversion or historical backfill occurs. Goals, funnels and attribution remain gross-value reports unless explicitly defined otherwise. Dashboard rollups provide additive counts and monetary totals; distinct visitor and converted-visitor totals deduplicate the projected actor membership across days rather than summing daily counts. A rollup may lag newly accepted telemetry; projection freshness and late arrival handling belong to Wave 02.

### Canonical conversion and filter semantics

Dashboard, alert and content conversion rates use distinct property-scoped converted visitors divided by distinct visitors, not event-count or page-view ratios. Content summary actors are deduplicated across paths, and per-row rates use each group’s actor population. A supplied unavailable saved-report identifier fails closed; an absent identifier selects the default report. Page-view rows and summaries share date, property and segment predicates. Event segments filter events directly; session and identity segments select entities having matching observed events (entity membership is not a date-local event predicate). Direct monetary and measured-duration fields accept integer predicates; invalid integer operands and text-pattern operators fail closed. Monetary filter options are hidden when monetary reporting is disabled.

### Change and anomaly alerts

Choose Current value for an ordinary threshold (including missing traffic when events equal zero), Absolute change, Percent change, or Standard deviations from baseline. Baselines consist of 1–24 immediately preceding equal-length, non-overlapping half-open windows (minimum 3 for z-score); comparison windows are at most one day. All windows share the same property, event filters, metric and currency. The current value, baseline mean, population standard deviation, sample count and absolute change are recorded in the existing alert context. Percent change against a zero baseline and z-score against zero variance are unavailable and never trigger an alert. The existing cooldown, delivery and destination policy remain authoritative; no separate alert pipeline is added. Use scheduled evaluation for missing-traffic alerts, since absence cannot trigger an ingestion callback.

### Touch attribution

First-touch, last-touch and last-non-direct attribution choose a single coherent page/screen-view observation before each outcome, within a configurable 1–90 day elapsed-time lookback (default 30). Property, owner, consent and actor must match; the tie-break is occurrence time and event ID. Direct page/screen views remain eligible for first/last touch, but last-non-direct prefers an observed source, medium, campaign or referrer. If no eligible observation exists, use the outcome's own dimensions; do not discard direct conversions. Missing fields stay missing rather than being borrowed from different touches. Each outcome contributes once in its own currency. This intentionally replaces independent per-dimension attribution. Linear credits every eligible observation equally; time decay uses a seven-day half-life; position-based credits first and last 40% each and divides the remaining 20% among interior touches (one or two touches split equally). Weighted tables display fractional outcome credits to six decimal places, with exact one-credit conservation per outcome. PostgreSQL allocates currency minor units using differences of cumulative floored allocations, with the last touch receiving the remaining minor units. Summary outcomes and visitors are distinct; grouped visitors can overlap across channels. No monetary currency conversion or duplicated outcome revenue is introduced.

### Dynamic behavioral cohorts

A segment can select matching events or a dynamic actor cohort. A cohort reuses the same event condition compiler, with a rolling 1–365 elapsed-day lookback ending at query time and a minimum matching-event count of 1–100,000. Membership is computed in PostgreSQL from retained observations, scoped by property, owner, consent and canonical identity/session/event actor. Once qualified, all matching actor observations in the selected reporting date range are included, rather than only the qualification events. Cohorts represent current audience membership applied to the report range, not historical point-in-time membership; results can change as time advances or records are pruned. No membership materialization, cross-property identity joining or historical backfill is performed. Experience-recording observations do not qualify an actor.

### Custom dashboards

Dashboard layouts are owner-scoped collections of one to twelve active saved reports of any supported type, with an ordered widget list, one- or two-column width and optional previous-period comparison. The dashboard page applies one global calendar range to every widget. A global property or segment may narrow an unscoped saved report; a conflict with a saved report's scope fails that widget closed rather than silently changing it. Widgets and exports use `ReportDatasetRead` to run the corresponding report. Each widget links to its source page. Explorer widgets show the selected metric and its change. Other widgets group up to 100 values by stage, cohort or other report dimensions and can show the previous period separately. Deleted or inactive source reports render as unavailable, never as an unfiltered query. No telemetry is copied or materialized in dashboards.

### Interactive reporting timeout

Interactive analytics, dashboard, funnel and retention queries enforce `signals.reporting.statement_timeout_ms` (default 15000, values at or below zero disable it) as a PostgreSQL `statement_timeout` both outside and inside caller transactions. Outside an enclosing transaction it runs in its own transaction; inside a caller transaction it applies through a PostgreSQL savepoint without weakening a stricter caller timeout or leaking after return or failure. Background report exports retain their 30-second statement timeout budget. Alert evaluations read the current window and every baseline window in one bucketed query, and ingestion-triggered alert evaluation coalesces repeated events through a trailing generation gate with the scheduled alert command as the durable backstop.

### Privacy-preserving reporting predicates and k-anonymity

Visual heatmap queries (`experience_recording`, via the dedicated `HeatmapRead` contract) and resolved precise geography (`precise_location`) apply a dual-branch predicate based on the resolved `PrivacyPolicyResolver` policy:

- Consented branch: rows with `consent_basis = 'consent'` backed by a live grant carrying the required purpose and matching `signals.features.privacy.policy_version` (when configured).
- Exempt branch: when the resolved policy for that purpose is explicitly `'exempt'`, rows with `consent_basis = 'exempt'` are also eligible. Hard-disabled purposes and invalid `policy_version` configurations return empty results.

Ordinary `custom.engagement.scroll` milestones retain only `depth_percent`; they are ordinary analytics events with no spatial attribution and no `experience_recording` check. Scroll reach for heatmaps comes only from `custom.engagement.heatmap.reach` through `HeatmapRead`.

Actor-keyed k-anonymity suppression uses `COUNT(DISTINCT (ReportActor::COHORT_ACTOR_KEY)) >= min_cohort_size` from `signals.reporting.privacy`:

- `min_cohort_size` defaults to `5`. Setting `0` disables suppression for generic reports and raises a warning in `PrivacyPostureRead` and Filament Data Health; heatmap cohort enforcement remains non-disableable at a floor of 5.
- `suppression_scope` (`CohortSuppressionScope`) selects `'sensitive'` (default: resolved precise geography in generic analytics), `'exports'` (sensitive queries plus all grouped exports), or `'all_breakdowns'` (all grouped analytics queries and exports). Visual heatmaps are not governed by this scope: `HeatmapRead` always enforces `max(5, signals.reporting.privacy.min_cohort_size)`.

> **warning**
> Disabling cohort suppression (`min_cohort_size = 0`) or marking sensitive purposes `'exempt'` are explicit operator choices. k-anonymity suppression reduces small-group disclosure risk but does not guarantee formal anonymity or automatic legal compliance.
