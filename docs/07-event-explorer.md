---
title: Generic event analytics
---

# Generic event analytics

Use the Ingestion feature's AnalyticsRead contract with an AnalyticsQuery specification. It executes owner-scoped PostgreSQL aggregation over retained observations and shares the existing local calendar ranges, visitor definition and segment condition compiler. No arbitrary SQL or unrestricted dimension identifiers are accepted.

```php
$result = app(AnalyticsRead::class)->query(new AnalyticsQuery(
    from: '2026-10-01',
    until: '2026-10-31',
    propertyId: $propertyId,
    eventNames: ['custom.video.completed'],
    metric: 'percentile',
    field: 'properties.duration',
    dimensions: ['day'],
    percentile: 95,
));
```

Allowed operations include count, distinct values, distinct visitors and observed sessions, conversions, converted-visitor rate, sum, average, minimum, maximum, median and percentile. Numeric JSON aggregates exclude strings and non-numeric values. The result preserves database numeric values as strings and missing aggregates as null. Monetary aggregation requires a single property or a currency breakdown; no conversion is performed. Daily time series require a selected property and use its local calendar. Results contain at most 500 groups and explicitly indicate truncation. A date range spans at most 366 days, event names at most 50 and conditions at most 20. Numeric comparison values must be finite and bounded: integer minor-unit fields require integers; numeric property comparisons accept at most 1024 bytes with decimal exponents between -324 and 324. Invalid values fail before database casting. Historical raw data may already have been pruned; this API is not a replacement for retained daily rollups.

The Filament Event Explorer exposes the same query specification. Use Configure query for ad hoc analysis, or create an Event Explorer saved report with the same settings and select it from the report header. The server validates each specification, and the view indicates truncated result sets. Complete grouped results include a visual breakdown of the first 20 groups in report order; the table retains all returned groups and exact numeric values. Scroll-depth results show the four milestones, with suppressed milestones marked as not shown rather than zero. Truncated results do not produce a chart. Monetary values are minor units; a cross-property monetary query must break down by currency.

## Event governance

The application declares event names in `signals.ingestion.event_definitions`, with a producer, permitted sources (`browser` or `trusted`), and optional top-level property declarations. Properties specify `type` (`string`, `integer`, `number`, `boolean`, `object`, `array`), `sensitivity` (`analytics`, `marketing`, `prohibited`), and optional `required: true` for analytics-only fields. Inspect the catalog through `app(EventCatalog::class)->definitions()`. Required values must survive the existing privacy filter; for browser properties, add safe keys to the existing property allowlist. Prohibited properties are rejected and marketing fields are removed without marketing consent. Both immediate and deferred ingestion use the same catalog. The default unknown-event policy `allow` permits application-defined telemetry subject to the existing source authorization, validation and privacy policy; set `reject` after declaring all producers. Changes to the catalog can quarantine an already accepted event if its declaration is no longer valid; deploy compatible definitions before accepting new events. No per-tenant schema table or additional database dependency is required.

DAU/WAU and DAU/MAU compare visitors on the final property-local calendar day with distinct visitors over exactly seven or 30 inclusive days, respectively. Both can be saved and reopened with the corresponding default calendar range; an explicitly saved date pair must satisfy the same query contract. Event ratio is an event-count ratio (not a distinct-visitor conversion rate). Specify two different event names in numerator/denominator order and omit event-name/category breakdowns; a zero denominator returns null. Compare the preceding equal-length local-calendar period via the Explorer header or `AnalyticsQuery::previousPeriod()`. CSV and JSON exports use the same authorized query, reject truncated results, and are private/no-store. CSV dimensions that could become spreadsheet formulas are escaped. These synchronous exports are limited to the Explorer's 500-group maximum; they are not a large asynchronous export facility.

## Mobile integration

The shared transport is an ES module, composed into the browser asset without a second transport implementation. React Native/Expo hosts can import `resources/js/mobile.ts` and provide secure encrypted queue storage, a cryptographically random event ID generator, fetch and an active host-issued consent token/revision. The same browser-batch endpoint is used for non-authoritative observations. Never persist the bearer token; the adapter injects it only in requests. Use one active client per property, await `revoke()` before logout/account switch or consent change, rotate anonymous/session identifiers, and issue a new consent grant. Invoke foreground/background methods from the app lifecycle, launch once per app start, and screen with a non-sensitive screen name. The host is responsible for secure storage implementation and native platform testing. Queue limit 200, expiry five minutes and six attempts are shared with the browser. Persistent delivery is bounded and best effort, not indefinite offline retention.

## Aggregate click heatmap observations

Heatmap capture is disabled by default. Enable `signals.integrations.browser.heatmaps.enabled` and grant the separate `experience_recording` purpose. Mark an explicitly approved page container with `data-signals-heatmap-version="release-1"`; only real pointer clicks inside that container outside forms, editable and explicitly private elements are observed. The event stores only a 10×10 viewport cell (0–99), coarse viewport class and explicit page version, not coordinates, DOM content or input values. In Event Explorer select `custom.engagement.heatmap_click`, count and `heatmap_cell`; filter by path, `properties.viewport_class` and `properties.page_version`. Cell 0 is top left; 99 is bottom right. These are viewport-relative aggregate observations, not full-page screenshots or replay. The server requires the same purpose/config and validates cell range, viewport and version. Session replay is excluded: no recording pipeline is introduced until separate privacy/security/performance gates are defined and passed.

Click-cell breakdowns require one tracked property, only the heatmap click event, count metric, a single cell dimension, and exact equality filters for path, viewport class and page version. The Explorer shows a 10×10 grid when the result is not truncated. Cells with fewer than five distinct currently consenting subjects are omitted; repeated anonymous identities under one consent grant cannot satisfy the threshold. Events lacking an identity or live experience-recording and analytics consent are excluded, including after grant expiry. This is a small-group protection, not a formal anonymity guarantee. General analytics permissions still apply.

Customer-created and membership-application-approved telemetry are opt-in via `signals.integrations.customers.enabled` and `signals.integrations.membership.enabled`. Both use explicit source ownership, stable source-derived keys, zero revenue, the existing consent boundary and the existing transaction-safe listener. No customer profile, application justification or other source attributes are copied. Account switches must rotate session identifiers; a session already associated with another identity now rejects the new observation instead of changing ownership.

### Navigation performance and scroll depth

Opt-in browser RUM measures TTFB, FCP, DOM content loaded, load completion, latest LCP, maximum CLS session window and bounded slow-interaction INP estimate when supported by Event Timing and `performance.interactionCount`. Final navigation metrics are emitted at first hide/pagehide, with the original page context. Visible documents with supported layout-shift observation report zero CLS when no qualifying shifts occur; unsupported observations are omitted. INP is an estimate from retained Event Timing entries, and is omitted when the required rank is not observed. Document metrics are not relabelled as SPA route vitals. Durations are integer milliseconds, and CLS is stored as thousandths (`cls_milli`); filter by metric name and unit before aggregating. No DOM entries, error stacks or raw resource URLs are retained. Set `signals.integrations.browser.performance.release` to a deployment-wide non-sensitive marker (1–64 ASCII letters, digits, dots, underscores or hyphens) to group by `release_version`. The canonical ingestion boundary accepts only the documented metric names, matching units and bounded nonnegative integer measurements; errors are limited to script errors, unhandled rejections and resource-load failures. No error messages, resource URLs or stacks are retained. Use `path`, device dimensions and `release_version` for breakdowns. This is a navigation-level observation, not a replacement for a full web-vitals library or SPA navigation performance instrumentation. For approved heatmap containers, scroll depth records 25/50/75/100 milestones under the same experience consent; query `custom.engagement.heatmap_scroll` with the `scroll_depth` dimension and `sessions` metric, exact path/version/viewport filters and no segment. The existing small-group suppression applies to both maps.

For example, query the 95th percentile of LCP in milliseconds by path and release, without combining different metrics or units:

```php
$query = new AnalyticsQuery(
    from: '2026-10-01',
    until: '2026-10-31',
    propertyId: $propertyId,
    eventNames: ['custom.performance.metric'],
    metric: 'percentile',
    field: 'properties.metric_value',
    dimensions: ['path', 'release_version'],
    conditions: [
        ['field' => 'properties.metric_name', 'operator' => 'equals', 'value' => 'LCP'],
        ['field' => 'properties.metric_unit', 'operator' => 'equals', 'value' => 'ms'],
    ],
    percentile: 95,
);
$result = app(AnalyticsRead::class)->query($query);
```

Use the same settings for a saved Event Explorer report, a dashboard widget or the authenticated query API. Substitute `device_type` for `path` to compare devices; the two-dimension limit still applies. A missing group is not a zero-duration sample. For CLS use the corresponding metric name and `cls_milli` unit.

## Agent and authenticated API discovery

Run `php artisan signals:catalog` to discover the configured schema, producer, source, sensitivity, required properties, unknown-event policy, supported analytics metrics, dimensions and operators as JSON. This command does not query observed telemetry or require Laravel Boost. Declare instrumentation in the producer's configuration and call the canonical ingestion API rather than writing analytics tables. Agents must use owner-resolved typed query contracts, not generate SQL. Enable `signals.http.analytics_enabled` only in hosts that define the `signal-report.view` authorization ability and resolve the authenticated user's owner context. POST JSON to `/api/signals/analytics/query` with `from`, `until`, optional UUID `property_id` and `segment_id`, and a `settings` object matching AnalyticsQuery. Authentication, explicit authorization, throttling, 32 KiB request limit, owner scope and existing query bounds apply. Responses are private/no-store and include truncation status. This is a bounded query endpoint, not an asynchronous export service. Monetary feature disabling applies at the shared read boundary. Experience consent removal strips previously stored heatmap coordinates and depth properties; cleared observations do not appear in the heatmap grid.

## Multiple anonymous identifiers

The first observed anonymous identifier is immutable. Additional identifiers, bounded to 32 per identity, are stored separately as a JSONB list on that same identity (not a second identity record or duplicate primary identifier). They require the same live property-scoped consent with identity-linkage permission, and are resolved through one matching scope used by ingestion and Growth. Transaction-scoped advisory locks protect identifier claims; conflicts with a different existing identity are denied rather than silently merged. Narrowing identity linkage clears additional identifiers. Existing identity erasure/pruning removes the list together with the identity; there is no separate device fingerprint or backfill. This is same-grant alias linkage, not a general cross-grant merge mechanism. Authenticated hosts can pre-register another installation with `IdentityLinkAdministration::link()` using the exact property, host-resolved consent subject, current token, opaque account reference and anonymous ID. This supports browser/native observations under the same explicit identity-linkage grant while rejecting unrelated grants and conflicting existing identities. A property-level account reference already claimed under another consent grant is denied, not copied or reassigned. See the usage guide for host authorization and logout requirements.

## Subject explorers

The `SubjectExplorerRead` contract accepts the calendar/property/segment scope from `AnalyticsQuery`; select one property. Visitor lists include identities with matching events, first/last observations and event/outcome/session counts; session lists use session-start dates, optionally filtered by visitor. Lists and timelines use keyset cursors with a maximum of 100 rows per page. Timelines exclude heatmap observations and raw properties, consent identifiers, external/account IDs, emails, traits, IP addresses and precise coordinates. Session records show device, approximate country/source and acquisition context. General live activity, ordinary event reports, segment membership (including session and identity membership), retention return activity and alert metrics also exclude heatmap observations. Only the dedicated consent-gated heatmap query can report experience-recording events. Host callers must authorize subject-level access separately from general report viewing.

General live-activity keyset pages now return only event ID, property, time, category, path, attribution, active duration and enabled monetary amounts; they do not serialize full event models or raw payloads. Use the restricted subject explorer for actor-linked histories.

### Geographic and technology dimensions

The Event Explorer and analytics API use the same session-linked dimensions: `approximate_country`, `country_source`, `device_type`, `browser`, and `os`. Approximate country is never silently replaced with a resolved location. With precise geolocation and reverse geocoding explicitly enabled, `resolved_country`, `region`, and `city` group observations only from currently consenting subjects whose location was captured under their current grant. Resolved geography requires one property, count/sessions/visitors, exclusively geographic dimensions, no segment or extra event/property filters, and at least five distinct consent subjects per published group. Raw coordinates and addresses are never dimensions. Suppression is a privacy safeguard, not a guarantee against all inference.

### Activity frequency and stickiness

The generic metric `frequency` is matching retained event count divided by distinct canonical visitors (null when no visitors). `visitors` over a single day, seven days or 30 days yields DAU, WAU or MAU for that calendar period. `dau_wau` and `dau_mau` calculate last-day distinct visitors divided by the full seven- or 30-day distinct visitor count, expressed as a percentage. Require exactly the corresponding number of calendar days, one property and no dimension breakdown; calendar boundaries are property-local, filters apply equally to numerator and denominator, and empty denominator returns null. No sum of daily distinct counts is used.

### Durable aggregate exports

Opt in with `signals.http.exports_enabled`. `POST /api/signals/analytics/exports` accepts the same validated query settings, one property, date range and `csv` or `json`; returns 202 and an opaque export ID. Poll `GET /api/signals/analytics/exports/{id}` and download the ready result at `/download`. All three endpoints require authentication, report-view and report-export permissions, current owner/property access and the original requester. Run `signals:process-report-exports --limit=10` periodically (also prunes expired exports in bounded batches). PostgreSQL SKIP LOCKED and atomic encrypted-result/state writes recover from worker termination, with at most three attempts on transient failures. The worker rechecks the original requester’s current report-view and report-export permissions before generation; revoked or missing requesters fail closed. Results are generated only from retained observations, never raw event dumps, and expire 24 hours after request; no public storage URL exists. One requester may have at most ten unexpired jobs per owner. The same analytics engine evaluates up to 10,000 groups and 8 MiB output; oversize results fail explicitly, without truncation. Experience recording and resolved geography are excluded from persisted exports because those require live privacy gating. CSV and JSON use the same Signals-owned serializer as immediate Explorer downloads. Filament is an optional presentation adapter; the export engine and scheduled jobs never depend on Filament.
 Each generation has a 30-second database statement timeout; transient failures are retried without exposing SQL or payloads. Status polling does not retrieve or decrypt the output column.


### Deterministic comparison

Previous-period comparison shows the net change and up to five largest absolute group contributions for complete count, conversion-count and integer-valued sum results (one currency/property for money). Groups are joined by their complete dimension tuple; absent groups contribute zero, unknown numeric values suppress the summary. Truncated, non-additive, privacy-sensitive or non-integer/overflowing results have no additive summary. Contributions describe observed differences, never causal explanations. No AI provider is required. Both immediate CSV/JSON export actions require report-export permission.

### Recurring report delivery

The authenticated schedules API (`GET/POST /api/signals/analytics/schedules`, `DELETE /api/signals/analytics/schedules/{id}`) requires report-view, report-export and report-schedule permissions. Create daily or weekly schedules for active property-bound saved Explorer reports. Daily runs cover the previous local day; weekly runs cover Monday–Sunday. The existing export processor atomically creates a single export and advances the schedule, using row locks, current requester authorization, three attempts and bounded batches. The next run is the next future local boundary, not a historical catch-up. `GET /api/signals/analytics/exports` provides the authenticated in-app delivery inbox. Only the requesting user can retrieve results; no report contents are sent to external destinations. Optional notification-only external delivery uses host-registered email, Slack or webhook destination keys, with an exact owner tuple and separate `signal-report.deliver.{channel}` ability. Set `signals.reporting.notifications.destinations.{channel}.{key}` to a configuration array containing `owner_type`, `owner_id` (both null for global), and `to` (email), `webhook_url` (Slack), or `url` (webhook). Pass `notification_channel` and `notification_destination` when creating a schedule. No arbitrary request-supplied addresses, URLs, report contents, or public download links are accepted. The same command claims ready notifications with leases, rechecks permissions and scope, and retries at most three times. External delivery is at-least-once after ambiguous transport outcomes, not an exactly-once claim. Webhook destinations use the existing pinned public-URL transport and receive only an event name and opaque export ID. Deleted or changed-property reports and revoked permissions disable schedules. Use the configured default Laravel user provider for scheduled requester resolution.

Consent withdrawal or narrowing, subject erasure and tracked property deletion remove pending and generated property exports within the same transaction; property deletion also deletes schedules. This conservative invalidation prevents stale aggregate downloads after a privacy change. Exact single-property analytical windows use the canonical local calendar converted to bound UTC timestamps, so PostgreSQL can use property/time indexes without evaluating a correlated property timezone per row. Heatmap observations are excluded from normal dashboard activity totals.

Rewards program publication is optionally observed through `signals.integrations.rewards.enabled`. The canonical program version publication action emits a source-owned version reference, explicit program owner and publication time inside its transaction. The event carries no award amounts, recipient information, rules or terms; only a deduplicated, zero-revenue observation is recorded.

Subject erasure also queues the affected retained local-day/UTC-hour projection windows before deleting raw observations, including session-start windows. The ordinary projection worker rebuilds open buckets from remaining observations; finalized buckets whose raw history has already been pruned retain their previously finalized aggregate totals rather than inventing incomplete historical reconstructions.
