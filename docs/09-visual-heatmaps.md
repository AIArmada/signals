---
title: Visual Heatmaps
---

# Visual Heatmaps

Signals visual heatmaps are screenshot-backed visual maps for clicks, rage clicks, dead clicks, scroll reach, and approved elements. They are privacy-first, opt-in, owner-scoped, and deliberately separate from generic analytics.

> [!danger]
> **Breaking contract.** The retired viewport-cell event names, generic heatmap/scroll dimensions, old heatmap query index, legacy click-grid partial and Event Explorer/Livewire grid dispatch are removed. There is no conversion or backfill. Old pending receipts and retired spatial observations are rejected or scrubbed and must be controlled-expired before cutover. Do not merge historical layout versions.

## Event and browser contract

Only two closed browser events are accepted:

| Event | Producer | Source | Purpose |
| --- | --- | --- | --- |
| `custom.engagement.heatmap.point` | `signals` | `browser` | Eligible click point with optional approved element attribution and rage/dead flags |
| `custom.engagement.heatmap.reach` | `signals` | `browser` | Maximum visible scroll reach for a page view |

The entire `custom.engagement.heatmap` namespace is reserved. Undeclared variants are rejected before `custom.*` browser allowlisting and `unknown_event_policy`. Spatial properties are rejected on unrelated events.

Point properties:

- `page_version` matching `[A-Za-z0-9._-]{1,64}`
- `viewport_bucket` (`mobile`, `tablet`, `desktop`, `wide`), `viewport_width`/`viewport_height` 1–8192, `document_width` 1–16384, `document_height` 1–65535, `scroll_x`/`scroll_y` nonnegative and geometry-bounded
- `x_bp`/`y_bp` integer 0–10000 document basis points
- `view_id` random UUID v4 per page view
- optional `element_key` plus `element_x_bp`/`element_y_bp` 0–10000 relative to `getBoundingClientRect()`
- independent `rage` and `dead` booleans

Reach properties use the same geometry and `view_id` plus `reach_bp = round(min(document_height, scroll_y + viewport_height) / document_height * 10000)`.

Viewport buckets use canonical snapshot dimensions: mobile 1–599 → 390×844; tablet 600–1023 → 820×1180; desktop 1024–1599 → 1440×900; wide 1600–8192 → 1920×1080. Geometry is CSS pixels at DPR 1; server validation rejects impossible or inconsistent positions with bounded rounding tolerance.

Client controls are implemented in `resources/js/heatmaps.js` and loaded only after all gates: browser tracking and heatmaps enabled, approved page marker/version, path and exact approved origin (`window.location.origin` must match the configured page origin), resolved privacy policy permits `experience_recording` with analytics eligibility. `signals.features.privacy.purposes.experience_recording = 'exempt'` (and `analytics` `'anonymous'` or `'exempt'`) enables consent-free heatmaps; a `'required'` or `'disabled'` purpose — or a narrowed, expired, or withdrawn grant — applies the live-grant requirements and fails closed. `browser_signals` GPC/DNT modes apply through the policy engine (`'suppress_implicit'` downgrades an implicit exempt/anonymous basis to `'required'` while honoring an explicit grant; `'override_all'` hard-disables listed purposes; `'ignore'` leaves policies unchanged). The server rejects browser observations whose HTTP Origin/Host+scheme does not match the approved configured origin. Behind a reverse proxy or load balancer that terminates TLS (nginx, Cloudflare, an ALB, or Octane/FrankenPHP reached over loopback from nginx), configure Laravel trusted proxies (`$middleware->trustProxies(at: [...])` or `TrustProxies`) for the proxy addresses and preserve the public `Host` header through the proxy (for example `proxy_set_header Host $host;` in nginx). Otherwise forwarded `X-Forwarded-Proto` is ignored so `$request->getSchemeAndHttpHost()` reports `http://` — or raw `HTTP_HOST` mismatches the approved host even when `X-Forwarded-Host` is set — and every heatmap observation is rejected even though the browser loaded the page over HTTPS. `OCTANE_HTTPS=true` alone does not fix this. The browser-signal gate applies only to heatmaps, not to all analytics tracking; on the server-rendered path a signal the resolved policy acts on suppresses the `data-enable-heatmaps` marker instead. `scroll_x`/`scroll_y` are clamped client coordinates used for reach and click placement. Listeners attach to real trusted clicks inside the marked page container and exclude `form,input,textarea,select,option,[contenteditable],[data-signal-private],[data-signal-block],iframe,canvas,video,audio,dialog`. Element keys come only from authored `data-signal-heatmap-id`; never from text, DOM IDs, selectors, URLs or values. Authored identifiers follow `[A-Za-z0-9][A-Za-z0-9._-]{0,63}`; numeric-only identifiers are normalized consistently as strings in snapshot validation, descriptors and aggregation.

Rage marks the third eligible click within 1000 ms and 30 CSS px on the same target or approved element, with a one-second per-target cooldown. Dead is a bounded 500 ms detector requiring no observed navigation, URL change, focus, target removal, relevant DOM mutation, or dialog; it never serializes DOM state. Delivery may be delayed up to 500 ms only for dead classification. Pending classifications are capped at 16 and points at 100 per view. Reach emits after layout stabilization, each 10 percentage-point increase, and the final unsent maximum on navigation, visibility loss and pagehide, capped at 12 per view. The tracker retains the highest observed reach observation together with its geometry snapshot for the current view, so scrolling 20% → 29% → 20% or navigating to a shorter page still flushes the prior view's 29% geometry rather than current DOM geometry. Sampling is deterministic (default 20%) under the `custom.engagement.heatmap` prefix. State resets on SPA/Livewire navigation, page restore, layout-version change and teardown; withdrawal cancels timers, observers and queued events.

## Approved pages and consent

`signals.integrations.browser.heatmaps.pages` is the authoritative registry. Each entry has `property`, `origin`, `path`, and `page_version`. Property references must be unambiguous: slug references are matched only when they resolve uniquely across all owners, so two owners sharing a slug cannot inherit approval; use property UUIDs when slugs overlap. Origins must be trusted HTTPS public origins in production with no credentials, query, fragment or nonstandard port; restricted routes (auth/account/checkout/payment/admin/consent and similar) are rejected. Paths are canonicalized once: encoded, traversal, control, query, fragment and external inputs fail closed. Wildcards are permitted only in reporting queries, never in the capture registry or observation path.

Visual observations follow the resolved privacy policy for both `analytics` and `experience_recording`: `experience_recording = 'exempt'` (and `analytics` `'anonymous'` or `'exempt'`) enables consent-free observation and query, while `'required'` or `'disabled'` requires a live property-scoped grant carrying both purposes — anonymous or exempt subjects do not satisfy a `'required'` purpose. Expired, withdrawn or narrowed grants and scrubbed properties fail closed whenever a live grant is required. `browser_signals` GPC/DNT modes apply through the policy engine and can downgrade or hard-disable `experience_recording` as configured. Renewing a consent row after it expired/withdrew also scrubs old spatial observations before any replacement live grant can reuse the row, preventing previously collected points from resurfacing. Validation runs at acceptance, in the worker's locked consent/policy context, and again at query time. Withdrawal, narrowing, expiry, erasure and pruning scrub spatial properties. Generic subject export/inbox paths exclude experience-recording spatial payloads, and subject erasure does not create projection rebuild work for spatial-only buckets. Shared page snapshot baselines are independent of visitor grants and are not deleted on withdrawal.

## Page snapshot lifecycle

Page snapshots are isolated Chromium captures of approved public pages stored privately per owner/property/path/version/viewport.

Contracts and drivers live under `Features\Ingestion`:

- `Contracts\PageSnapshotRenderer` / `Drivers\ChromiumPageSnapshotRenderer`
- `Contracts\PageSnapshotStorage` / `Drivers\LaravelPageSnapshotStorage`
- `Api\PageSnapshotAdministration`, `Api\PageSnapshotRead`, `Api\PageSnapshotDescriptor`, `Api\PageSnapshotStatus`
- `Actions\RequestPageSnapshot`, `Actions\CapturePageSnapshot`, `Actions\CleanUpPageSnapshots`
- `EntryPoints\Jobs\CapturePageSnapshotJob`
- `EntryPoints\Console\CapturePageSnapshotsCommand` (`signals:capture-page-snapshots`)
- `EntryPoints\Console\CleanUpPageSnapshotsCommand` (`signals:cleanup-page-snapshots`)

Statuses are `pending → capturing → ready/failed`, and `ready/failed/pending → deleting → deleted`. Claim tokens are required to publish; stale captures are recovered; the active property and page policy are revalidated before capture and publication. A freshly forced refresh or retry resets an existing row while preserving immutable attempt paths; superseded objects are deleted after successful publication or swept by cleanup. Terminal failures (including publish-time property/policy revalidation and exhausted stale claims) clear prior artifact metadata only after successful physical deletion, leaving retryable cleanup metadata if storage deletion fails. One identity row per `(tracked_property_id, path, page_version, viewport_bucket)` is enforced by the database and owner-scoped property lock.

The Chromium driver must not be called from HTTP requests or ingestion. It validates the target with `PublicHttpUrlGuard`, pins a single validated public IP through a host resolver (`MAP * ~NOTFOUND`, with bracketed IPv6 literals), preflights HTML for the expected marker/version, launches Node with a genuinely clean environment (only configured `snapshots.node_env` keys), and enables the Chromium sandbox. Chromium traffic is routed through a localhost-only validated egress proxy that tunnels only the approved hostname and standard port to that pinned public IP and rejects every other host, port, protocol and IP literal; responses are inspected through the same proxied request layer so any 3xx redirect is rejected before following, while preflight and subprocess share one deadline that leaves job budget for storage/publication. The Node renderer (`resources/js/render-page-snapshot.mjs`, outside the tracker bundle) receives its process environment only from `signals.integrations.browser.heatmaps.snapshots.node_env` (`PATH`, `HOME`, `NODE_PATH`, `PLAYWRIGHT_BROWSERS_PATH`; see [Configuration](03-configuration.md)) — source code never calls `getenv()` directly. It uses a fresh Playwright context with no cookies or credentials and enforces: only `GET`/`HEAD` requests; `fetch`/XHR only for same-origin `GET`/`HEAD`, except first-party Signals/analytics/collect/tracker paths, which are always blocked; `data:` URLs only for `image`/`font`/`stylesheet`; cross-origin CSS/scripts/images/fonts/frames/fetch and websockets blocked; service workers/downloads/popups/analytics/trackers blocked; animations/transitions disabled; the tracker exits immediately when the snapshot flag is present, and the server renderer suppresses `data-enable-heatmaps` when the resolved `browser_signals` policy denies `experience_recording`. Transient dialogs are removed before collecting element bounds. Masks cover `img`/`picture`/`svg`/`object`/`embed`, private nodes and media while preserving dimensions, clear `background-image`, and clear form values/placeholders behind neutral overlays that preserve dimensions. The renderer verifies the final URL and marker version, collects approved element rectangles, and is bounded by 5s load and 3s font deadlines. PHP validates PNG MIME signature/IHDR dimensions/pixel area, checksum, size (max 8 MiB) and element bounds, then writes the immutable private object via `OwnerFilesystem::path()` and verifies read-back before publishing under the claim token. No HTML, DOM snapshot, console log, request body or customer input value is stored.

Queue and cleanup operations:

- Dedicated queue `signals-snapshots`; `timeout_seconds` (renderer) valid range 5–60s, job 75s, Horizon supervisor timeout 85s, Redis `retry_after >= 100s`, attempts 3, backoff 30/120/600, concurrency 1.
- Run `php artisan signals:capture-page-snapshots --limit=50` on deployment and for refresh near expiry; it counts actual capture dispatches rather than healthy no-op checks, rotates/continues through registry entries, and skips rows awaiting deletion instead of aborting the batch.
- Run `php artisan signals:cleanup-page-snapshots --limit=100` every five minutes. Cleanup marks due ready rows deleting, processes deleting rows by deleting all files before metadata, sweeps superseded files only after revalidating the locked ready row's current status and storage path (so a concurrent refresh publication is never deleted), retries terminal Failed artifacts and handles orphaned property rows by discovering owners from snapshot metadata.
- `signals:prune` and property deletion mark expired or removed-property snapshots for cleanup. `retention.days.page_snapshots` defaults to 90 days with property/owner overrides.

## Dedicated read API

`Features\Ingestion\Api\HeatmapRead` is implemented by `Queries\ReadHeatmaps` and accepts immutable `HeatmapQuery` DTOs. It returns immutable `HeatmapResult`, `HeatmapBin`, `HeatmapScrollBand`, `HeatmapElement`, `HeatmapPageOption`, and `HeatmapResultStatus` values only. Public signatures never expose Eloquent models, builders, requests or collections.

```php
use AIArmada\Signals\Features\Ingestion\Api\HeatmapQuery;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapRead;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapType;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapViewport;

$result = app(HeatmapRead::class)->query(new HeatmapQuery(
    from: '2026-10-01',
    until: '2026-10-30',
    propertyId: $propertyId,
    path: '/partners', // or constrained trailing wildcard such as /products/*
    pageVersion: 'partners-v2',
    viewport: HeatmapViewport::Desktop,
    type: HeatmapType::Click,
    segmentId: null,
));

if ($result->status === \AIArmada\Signals\Features\Ingestion\Api\HeatmapResultStatus::Ready) {
    foreach ($result->bins as $bin) {
        // $bin->centerX, $bin->centerY, $bin->clicks, $bin->actors, $bin->rage, $bin->dead
    }
}
```

Query behavior:

- Required owner-authorized property UUID, exact or constrained trailing wildcard path, approved page version, viewport, and property-local date range of at most 90 days.
- Map types are `click`, `rage`, `dead`, `scroll`, `element`. `elementPage` defaults to 1 and `elementLimit` to 25 (max 100).
- Optional segments are limited to compatible cohort membership; incompatible segment definitions return `unsupported_segment` instead of calling `SignalSegmentReportFilter::applyToEventQuery()` on spatial rows.
- Base filtering enforces owner tuple, owner-scoped property, approved public paths, right event, non-null properties/consent, resolved-policy eligibility for `analytics` + `experience_recording` (live grant where `'required'`; `anonymous`/`exempt` basis where configured) matching property/owner, segment membership before aggregation, and retention boundaries at `max(raw_pruned_before, configured events retention cutoff)` (including partial coverage when the raw-pruning watermark intersects the range).
- Actor counting uses the qualified `ReadHeatmaps::actorKey()` expression (`consent_id` → `signal_identity_id` → `signal_session_id`, with no event-ID fallback) and `applyStableActorFilter()` excludes observations without a stable actor under the resolved policy; event IDs and `view_id` never inflate cohorts.
- Click aggregation maps document basis points onto snapshot image dimensions (`x_bp * imageWidth / 10000`), preferring a recognized approved snapshot element rectangle plus `element_x_bp`/`element_y_bp` relative coordinates when available (falling back to document basis points for unrecognized keys or missing element coordinates), bins at 16 CSS px, clamps `x`/`y` to the image bounds at the edges, and automatically re-aggregates at 32/64 px and coarser only when more than 5000 bins would be exposed. The effective resolution is returned; bins are never arbitrarily truncated. Geometry tolerance scales with document dimensions on very tall pages.
- Rage/dead counts are enforced in SQL `CASE` expressions with the cohort floor, so a bin's rage/dead count is only exposed when its own actor cohort meets the floor.
- Scroll aggregation deduplicates one maximum reach per `(actor, view_id, path, version, viewport)`, includes initial exposure in the denominator, and reports reverse-cumulative 5% bands. Denominator and band counts are suppressed below the cohort floor. Scroll bands allow a zero complement (0% remainder is safe) and suppress a complement of `1..min-1`.
- Element aggregation includes only keys present in the ready snapshot's approved `element_bounds`, independently suppresses rage/dead counts, applies pagination, and sorts by clicks descending then key ascending. When the page cohort passes but every approved element cohort is below the floor, the result status is `suppressed` rather than an empty ready result.
- The effective cohort floor is `max(5, signals.reporting.privacy.min_cohort_size)` (default `5`) and is enforced inside SQL. This heatmap floor is non-disableable: setting `min_cohort_size` to `0` must not disable heatmap suppression (generic reports may disable suppression at `0`, heatmaps stay at least `5`). It is enforced for whole results, bins, rage/dead bins, elements, scroll bands, segment results and bounded path/version discovery. Cohort segment queries also suppress when the complement cohort is `1..min-1` (a complement of 0 or `>= min` is allowed) independently for each exposed bin, rage/dead classification, element aggregate and scroll band, as well as the whole result, so a segment cannot be derived by subtraction.
- Constrained trailing wildcard path queries aggregate all approved paths matching the pattern under one layout version, and use the first ready matching snapshot (sorted by path) for coordinate mapping and the background image. Exact paths are recommended for precise background alignment.
- Statuses: `ready`, `no_data`, `suppressed`, `background_pending`, `background_missing`, `background_failed`, `version_mismatch`, `outside_retention`, and `unsupported_segment`.
- Aggregate results are not cached, keeping withdrawal/erasure immediate. No raw point export exists.

## Filament adapter

`AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\Heatmaps` is a standalone Filament page (not a saved `ReportPage`) wired into the reporting panel contribution, with `filament-signals.features.heatmaps` and `navigation_sort.heatmaps = 25` defaults. Access requires the feature plus `signal-report.view`. Every submitted property, path, version, viewport, segment, snapshot and element page ID is server-revalidated in the action/query path. Capture and retry require the separate `signal-report.heatmap.capture` permission.

The page renders property/path/version/viewport/date/segment/map-type/opacity controls, summary counts with cohort and sampling notices, a static screenshot paired with a transparent Canvas 2D overlay, accessible bin/element/band tables, clear empty/suppressed/mismatch/retention/background states, and a selected-element outline. Canvas rendering uses a bounded palette, cached radial gradient stamps, visible-section redraws for long pages, ResizeObserver and Livewire lifecycle cleanup without inline scripts, iframes, CDNs or npm bundles. Scroll-reach bands render both as an accessible table/bar breakdown with suppressed bands marked "Not shown" and as screenshot-aligned 5% horizontal band overlays on the canvas (suppressed bands are not drawn and their counts are withheld).

Snapshot images are served inside the authenticated Filament panel and tenant middleware boundary (`filament.{panelId}.filament-signals.heatmap-snapshot`, generated from the current panel) using short-lived signed URLs (`5 minutes`) containing exact snapshot and property IDs; on tenancy panels the signed URL always carries the current tenant route parameter, including path-based and domain-based tenancy. The controller verifies signature and expiry, authenticated panel user, panel access, `signal-report.view`, owner-scoped descriptor lookup, exact owner/property, live active website property and current approved page/version policy, status `ready`, unexpired retention and checksum-valid stored bytes before returning `image/png` with `Cache-Control: private, no-store` and `X-Content-Type-Options: nosniff`. The route also fails closed when the Heatmaps Filament UI or the Signals heatmaps integration is disabled. Raw disk, S3 URLs and storage paths are never exposed. A Filament retry clears cached page state so the retried snapshot status is read fresh.

## Operations and privacy checklist

- Run `signals:capture-page-snapshots` on deployment and schedule `signals:cleanup-page-snapshots --limit=100` every five minutes; ensure a dedicated worker consumes `signals-snapshots`.
- Keep snapshots on a private disk; verify Playwright/Chromium and page fonts are installed only on snapshot workers.
- Use `.github/scripts/check-migration-policy.php` and provider-level `EXPLAIN` against the two event names to confirm `signal_events_visual_map_idx` selection, including prepared statements.
- Do not add session replay, DOM recording, mouse-move maps, authenticated-page captures, manual uploads, cross-version merging or raw point exports.
- Review consent posture, retention and wellness/health-adjacent page content with privacy/legal stakeholders before production activation.

## Existing databases: heatmap index replacement

The partial index on `signal_events` is created by `2001_02_01_000004_create_signals_events_table`. A host database that already ran that migration before the index was replaced will not receive `signal_events_visual_map_idx` by running `php artisan migrate` again, because the migration is recorded as already run (the package edits its creation migrations in place and ships no replacement migration). Fresh installs get the index from the migration. Existing hosts must apply the replacement themselves, once, as operational DDL:

```sql
DROP INDEX IF EXISTS signal_events_heatmap_idx;
CREATE INDEX CONCURRENTLY IF NOT EXISTS signal_events_visual_map_idx ON signal_events (tracked_property_id, path, (properties->>'page_version'), (properties->>'viewport_bucket'), event_name, occurred_at, id) WHERE event_name IN ('custom.engagement.heatmap.point', 'custom.engagement.heatmap.reach') AND properties IS NOT NULL;
```

Run this in `psql` outside a transaction block so `CONCURRENTLY` can take effect (on a small database the plain `CREATE INDEX ...` form without `CONCURRENTLY` is equivalent). If the host customized `signals.database.tables.events`, substitute that table name in the `CREATE INDEX` statement; the retired index name `signal_events_heatmap_idx` is unchanged. No backfill is performed or required: the index build only reorganizes existing rows, and retired spatial observations are not converted (see the breaking-contract note above). Verify afterwards with provider-level `EXPLAIN` against `custom.engagement.heatmap.point` and `custom.engagement.heatmap.reach`.

## Upgrading from the retired grid

1. Remove retired heatmap/scroll dimension and event assumptions from dashboards, saved reports and host config. Saved reports using retired dimensions become invalid on load and are not migrated.
2. Enable `signals.integrations.browser.heatmaps`, publish the new page registry, and resolve the `experience_recording` privacy purpose: set it to `'exempt'` (with `analytics` `'anonymous'` or `'exempt'`) for consent-free heatmaps, or keep it `'required'` and request the separate live `experience_recording` grant; configure `browser_signals` GPC/DNT modes and `policy_version` as needed.
3. Update host layout markers to `data-signals-heatmap-version` revisions and add authored `data-signal-heatmap-id` keys on approved targets; keep forms and private/account regions excluded.
4. Deploy the package, run config clear/assets/migrations for the `signal_page_snapshots` table, apply the operational index replacement in [Existing databases: heatmap index replacement](#existing-databases-heatmap-index-replacement) on hosts that already ran `2001_02_01_000004`, then prewarm snapshots and schedule cleanup.
5. Confirm old spatial observations/receipts cannot surface through the new query contract and expire or dispose of them through the controlled operational process before cutover.
