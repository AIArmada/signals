---
title: Installation
---

# Installation

## 1. Install the package

```bash
composer require aiarmada/signals
```

## 2. Publish configuration (optional)

```bash
php artisan vendor:publish --tag=signals-config
```

## 3. Run migrations

```bash
php artisan migrate
```

> Requires PHP 8.6+, Laravel 13 and PostgreSQL 19. Use the current owning creation migrations on a clean schema. No legacy aliases, conversion migration, dual-write or historical backfill is supplied. Do not run destructive migrations on a production database. The idempotency scope is `(tracked_property_id, ingestion_source, idempotency_key)`.

#### Existing databases: heatmap index replacement

This package edits its creation migrations in place, so a database that already ran `2001_02_01_000004_create_signals_events_table` before the heatmap index was replaced will not gain `signal_events_visual_map_idx` from `php artisan migrate` (the migration is already recorded as run) and no replacement migration is shipped. Fresh installs receive the index from that migration. Existing hosts apply the replacement once, as operational DDL in `psql` outside a transaction so `CONCURRENTLY` can take effect:

```sql
DROP INDEX IF EXISTS signal_events_heatmap_idx;
CREATE INDEX CONCURRENTLY IF NOT EXISTS signal_events_visual_map_idx ON signal_events (tracked_property_id, path, (properties->>'page_version'), (properties->>'viewport_bucket'), event_name, occurred_at, id) WHERE event_name IN ('custom.engagement.heatmap.point', 'custom.engagement.heatmap.reach') AND properties IS NOT NULL;
```

Substitute the configured `signals.database.tables.events` table name if customized; the retired index name is unchanged. This is an index build only — it does not backfill or convert retired spatial observations. See [Visual Heatmaps](09-visual-heatmaps.md) for the full upgrade notes.

## 4. Configure a tracked property

Create at least one `TrackedProperty` record and keep its `write_key` for ingestion requests.

If you enable integrations such as browser or cart tracking with `tracked_property.auto_create`, Signals can create deterministic tracked properties for the current owner / global context automatically.

## 5. Choose a browser-tracking mode

### Automatic browser integration

Turn on the browser integration if you want Signals to manage browser cookies, tracker injection, and tracked-property lookup for you:

```php
'integrations' => [
    'browser' => [
        'enabled' => true,
    ],
],
```

With the default settings, Signals will:

- register the `signals.browser` middleware alias
- auto-append that middleware to the `web` group
- resolve or auto-create the configured tracked property (default slug `website`, name `Website`) when configured
- only after an explicit live property-scoped analytics grant, queue `sig_vid` and `sig_sid` cookies and inject the tracker into eligible successful `GET` HTML responses
- suppress tracking and clear expired or withdrawn browser identifiers

### Explicit tracker placement

If you prefer to place the tracker manually, enable the browser integration and render it in Blade:

```blade
@signalsTracker()
```

You can also pass overrides:

```blade
@signalsTracker([
    'enableGeolocation' => true,
    'properties' => [
        'page_type' => 'pricing',
    ],
])
```

Signals only renders tracker markup when browser integration is enabled, it resolves a tracked property for the current owner / explicit global context, and the subject has a live analytics grant. Enabling an integration does not grant consent.

## 5a. Visual heatmap snapshots (optional)

Visual heatmaps are disabled by default. Enable `signals.integrations.browser.heatmaps.enabled` and register exact approved public pages in `signals.integrations.browser.heatmaps.pages`. Collection follows the resolved privacy policy: `signals.features.privacy.purposes.experience_recording = 'exempt'` (with `analytics` `'anonymous'` or `'exempt'`) enables consent-free heatmaps; a `'required'` purpose instead needs a live `experience_recording` grant, and `browser_signals` GPC/DNT modes apply through the policy engine (see [Visual Heatmaps](09-visual-heatmaps.md)). Baseline screenshots are optional per page; observations without a ready snapshot still surface as background-pending/missing/failed states.

Snapshot rendering is isolated from PHP and from the tracker bundle:

- Install Playwright and a Chromium binary on the snapshot worker hosts (the Signals package does not require Browsershot or a Playwright PHP dependency). Provide fonts used by approved pages; rendering uses locale `en-US`, timezone `UTC`, reduced motion, DPR 1 and canonical viewports mobile 390×844, tablet 820×1180, desktop 1440×900, wide 1920×1080.
- Configure a private filesystem disk in `signals.integrations.browser.heatmaps.snapshots.disk`, plus `node_binary` and optional `renderer_path`. The default renderer is `packages/signals/resources/js/render-page-snapshot.mjs`. The renderer process environment retains only `signals.integrations.browser.heatmaps.snapshots.node_env` — `PATH` (`SIGNALS_SNAPSHOT_PATH`, default `/usr/local/bin:/usr/bin:/bin`), `HOME` (`SIGNALS_SNAPSHOT_HOME`, default `env('HOME')`), `NODE_PATH` (`SIGNALS_SNAPSHOT_NODE_PATH`), and `PLAYWRIGHT_BROWSERS_PATH` (`SIGNALS_SNAPSHOT_BROWSERS_PATH`, default `env('PLAYWRIGHT_BROWSERS_PATH')`), plus `LANG=C.UTF-8`; the driver scrubs inherited worker variables and never exposes their values. See [Configuration](03-configuration.md).
- PHP validates approved HTTPS origins through `PublicHttpUrlGuard`, pins a single validated public IP through a host resolver (`MAP * ~NOTFOUND`, bracketed IPv6), enables the Chromium sandbox, routes Chromium and response-fetching route handlers through a localhost-only validated egress proxy that tunnels only the approved host/standard port to that pinned public IP, rejects every 3xx redirect on every response via `route.fetch({ maxRedirects: 0 })`, shares one preflight/subprocess deadline that reserves job budget for validation and publication, and verifies the rendered marker/version. The renderer allows only `GET`/`HEAD` (same-origin `fetch`/XHR `GET`/`HEAD` except blocked first-party Signals/analytics/collect/tracker paths; `data:` URLs only for image/font/stylesheet), blocks cross-origin assets, service workers, downloads, popups, websockets and sensitive media, uses a fresh ephemeral context without cookies or credentials, exits immediately when the snapshot flag is present (and the server renderer suppresses `data-enable-heatmaps` under GPC/DNT), masks `img`/`picture`/`svg`/`object`/`embed`, private nodes and media while preserving dimensions, clears `background-image` and form values/placeholders, removes transient dialogs before collecting element bounds, works to bounded 5s load / 3s font deadlines, and stores only a PNG-MIME-validated screenshot and numeric approved-element rectangles.
- Run a dedicated queue worker for the `signals-snapshots` queue (`snapshots.timeout_seconds` valid range 5–60 seconds; Horizon supervisor concurrency 1, timeout 85 seconds; job timeout 75 seconds, Redis `retry_after >= 100` seconds, three attempts with backoff 30/120/600 seconds). Do not run Chromium from web requests or ingestion.
- Run `php artisan signals:capture-page-snapshots --limit=50` during deployment to prewarm approved pages and refresh snapshots near expiry; it counts actual capture dispatches and skips rows pending deletion. Run `php artisan signals:cleanup-page-snapshots --limit=100` every five minutes for expired snapshots, deleted-property rows, terminal failed artifacts and superseded attempt files; cleanup revalidates locked ready rows before orphan deletion.
- Snapshot files remain private; the Filament adapter serves them through short-lived signed same-origin URLs inside the authenticated Filament panel and tenant middleware boundary after authentication, `signal-report.view`, owner/property and live property/policy checks, and the route fails closed when the Heatmaps UI or the Signals heatmaps integration is disabled. Capture/retry requires `signal-report.heatmap.capture`; a Filament retry clears cached page state.

```php
// signals.retention.days
'page_snapshots' => 90,
```

## 6. Schedule commands

```php
use Illuminate\Console\Scheduling\Schedule;

protected function schedule(Schedule $schedule): void
{
    $schedule->command('signals:process-inbox')->everyMinute();
    $schedule->command('signals:process-projections')->everyMinute();
    $schedule->command('signals:process-report-exports')->everyMinute();
    $schedule->command('signals:cleanup-report-export-artifacts')->everyFiveMinutes()->withoutOverlapping();
    $schedule->command('signals:cleanup-page-snapshots --limit=100')->everyFiveMinutes()->withoutOverlapping();
    $schedule->command('signals:prune')->daily();
    $schedule->command('signals:process-alerts')->everyFifteenMinutes();
}
```

If you enable reverse geocoding with `signals.features.geolocation.reverse_geocode.async = true`, on-ingest alert evaluation with queuing enabled, or page snapshot capture, make sure the matching queue worker is also running.

## 7. Native SDK distribution

Install the verified npm tarball from the exact Commerce source revision. Do not copy SDK files, recreate the transport or mix source revisions. Expo hosts install `expo-crypto`, `expo-secure-store`, `expo-sqlite`, `expo-application` and `expo-network` using `npx expo install`, enable `useSQLCipher: true` in the `expo-sqlite` config plugin, then rebuild the native application. Use `createExpoSignals` from `@aiarmada/signals/expo` with the HTTPS browser-batch endpoint, property write key, live host-issued token/revision, opaque installation and session IDs, session start time and a non-sensitive error handler. See [usage](04-usage.md) and [generic event analytics](07-event-explorer.md).

### Packaged native SDK

The package in `resources/js` exports the portable client as `@aiarmada/signals`, the optional Expo adapter as `@aiarmada/signals/expo`, and shared transport as `@aiarmada/signals/transport`. Build and pack with TypeScript and the Expo SDK 58 native peer dependencies installed; the native fixture exercises the packed ESM and declaration artifact in an independent application. Install the immutable tarball from the verified source revision; pin its integrity in the application lockfile. No registry publication is implied by building the package. Expo requires a SQLCipher-enabled native build, not Expo Go.

For logout or account switching, create a retirement operation with `createMobileContextRetirement(client, withdraw)`, where the host callback withdraws the old server grant. Persist a host-owned pending-withdrawal marker before attempting retirement and do not restore the old SDK while it exists. Await retirement before authenticating the next context, and retry failures without re-enabling collection. Only a separately authorized new grant and fresh identifiers may initialize the next instance. The SDK does not authenticate, grant consent or persist bearer tokens.

Successful native CI uploads the tested npm tarball, npm pack integrity metadata, fixture lockfile and exact source revision. Consume the verified artifact by immutable revision and integrity, not a mutable branch or an unverified registry version. Publishing to a package registry remains a separate authorized release operation.

The SDK source package includes its own build dependencies. From `packages/signals/resources/js`, run `npm install` followed by `npm pack`; the build clears `dist` before emitting declarations and JavaScript. The native fixture builds from an isolated source directory and publishes both the build dependency lock and the consumer lock alongside the exact-source tarball.
