---
title: Overview
---

# Signals Package

## Purpose

The `aiarmada/signals` package is the analytics foundation for Commerce. It owns event ingestion, identity and session tracking, daily rollups, alerting, and reporting services.

## What this package owns

- Tracked events, identities, sessions, daily metrics, reports, goals, segments, and alert rules
- Event ingestion endpoints, browser context bootstrapping, and the tracker script endpoint
- Request metadata enrichment, session stitching, attribution dimensions, and device or bot analysis
- Reporting, alerting, route-aware filter helpers, and cross-package analytics listeners
- Dedicated visual heatmap observations, screenshot baselines, and isolated page-snapshot capture

## What this package does not own

- Domain-specific business state from cart, checkout, orders, vouchers, or affiliates; it listens to those systems rather than owning them
- Filament admin surfaces; those belong to `aiarmada/filament-signals`
- Revenue or commerce outcomes outside the event data those packages emit into Signals

## Related packages

- [`aiarmada/filament-signals`](../../filament-signals/docs/01-overview.md) — Filament analytics UI and management resources
- [`aiarmada/cart`](../../cart/docs/01-overview.md), [`aiarmada/checkout`](../../checkout/docs/01-overview.md), [`aiarmada/orders`](../../orders/docs/01-overview.md), [`aiarmada/vouchers`](../../vouchers/docs/01-overview.md), and [`aiarmada/affiliates`](../../affiliates/docs/01-overview.md) — common event sources
- [`aiarmada/growth`](../../growth/docs/01-overview.md) — experimentation context enrichment built on top of Signals data
- [`aiarmada/commerce-support`](../../commerce-support/docs/01-overview.md) — owner scoping and shared utilities

## Main models services or surfaces

- **Actions** — `IngestSignalEvent`, `ResolveSession`, `EvaluateAlertRules`, `IdentifySignalIdentity`, `CaptureSignalPageView`, `CaptureSignalGeolocation`, `RequestPageSnapshot`, `CapturePageSnapshot`, `CleanUpPageSnapshots`, and alert-read actions
- **Contracts** — `BrowserContextResolverInterface`, `ReportInterface`, `ReverseGeocoderContract`, `SignalLocationResolverContract`, `PageSnapshotRenderer`, `PageSnapshotStorage`
- **Public ingestion API** — `Features\Ingestion\Api\SignalIngestion` returns an immutable `IngestedSignalEvent` receipt; `HeatmapRead`, `PageSnapshotRead`, and `PageSnapshotAdministration` expose visual heatmaps and snapshot descriptors
- **Models and services** — signals domain models, `SignalPageSnapshot`, report services (`PageViewReportService`, `DashboardRead`, funnel/acquisition/journey/retention/content/goals/live/devices), alerting, ingestion helpers, route catalogs, and daily aggregation
- **ReportRegistry** — central registry for `ReportInterface` implementations, used by `DashboardRead` and Filament admin surfaces
- **Integration surface** — `CommerceSignalsRecorder`, `CommerceSignalsIntegrationRegistrar`, and per-event listeners for cart, checkout, orders, vouchers, and affiliates

## Owner scoping and security notes

- Signals data is owner-aware and should follow the `commerce-support` owner-boundary rules
- Analytics filters are not authorization; reporting endpoints and alert actions should still resolve records inside the current owner scope
- Reverse geocoding and enrichment should be treated as analytics context, not identity proof or security validation
- Privacy behavior is governed by a per-purpose policy matrix (`analytics`, `marketing`, `identity_linkage`, `precise_location`, `experience_recording`), each set to `required` (default), `anonymous`, `exempt`, or `disabled`, alongside configurable GPC/DNT signal handling, policy-version re-consent, append-only `signal_consent_events` audit logs, IP treatment modes (`drop`, `truncate`, `keyed_hash`, `raw`), browser identifier strategies (`cookie`, `ephemeral_hash`, `stateless`), recursive PII filtering/redaction, tiered retention, and actor-keyed k-anonymity suppression. Relaxed settings are explicit operator choices and never claim automatic legal compliance.

## Key Features

- Event ingestion endpoints for identity, page views, and custom events
- Session stitching and attribution dimensions (UTM/source/referrer/device)
- Automatic device, browser, OS, bot, and IP enrichment from request metadata
- Optional authenticated-user linkage during identity capture
- Optional browser geolocation capture with reverse-geocoded location enrichment
- Browser integration with `sig_vid` and `sig_sid` cookies, optional middleware auto-registration, and automatic HTML tracker injection
- Blade `@signalsTracker(...)` helper for explicit tracker placement and per-page overrides
- Daily metrics aggregation for dashboard and trend reporting
- Dedicated report services for page views, funnels, acquisition, journeys, retention, content performance, goals, live activity, and devices
- Saved reports, goals, segments, route-aware filter helpers, and alert rules
- Built-in tracker script endpoint for browser page-view and SPA navigation capture
- Privacy-policy-gated visual heatmaps over approved static page snapshots (clicks, rage, dead, scroll reach, approved elements; consent-free when `experience_recording` is `'exempt'` with `analytics` `'anonymous'` or `'exempt'`, otherwise a live grant is required) with no session replay or DOM recording
- Configurable monetary analytics so outcome-only installs can hide revenue-focused behavior
- Owner-aware multi-tenancy via `commerce-support`
- Automatic integration listeners for cart, checkout, orders, vouchers, and affiliates

Reverse geocoding uses a pipeline-based resolver. The built-in Nominatim geocoder is always registered on the pipeline, and any app-bound custom location resolver is added alongside it — but resolution only runs when `features.geolocation.reverse_geocode.enabled` is `true`, which is opt-in (`false` by default).

## Integrations

The package registers listeners only when related packages/events exist:

- Cart: item added, removed, cleared and snapshot lifecycle events
- Checkout: started, completed
- Orders: paid and refunded, using source transaction timestamps
- Vouchers: applied, removed
- Affiliates: attributed, conversion recorded, plus opt-in lifecycle outputs (created, program joined, fraud detected — all disabled by default)
- Links: clicked (`link.clicked` engagement events with slug, destination host, UTM, and bot flags)

Optional lifecycle integrations also cover affiliate network, Cashier, communications, customers, engagement, events, feedback, growth, inventory, membership, products, promotions, referrals, rewards, shipping and ticketing. Discover the installed event contract with `php artisan signals:catalog`; integration enablement is not consent.

When browser integration is enabled, Signals can also auto-create a browser tracked property per owner/global context and inject tracker markup into eligible successful HTML responses whenever analytics collection is authorized by the effective per-purpose policy (a live property-scoped grant when `required`, or baseline anonymous/exempt policy when configured). Browser and Expo clients share receipt-aware batching; the native adapter uses encrypted offline storage. Session replay is excluded.

## Package Structure

```text
src/
├── Contracts/             # Package-wide integration contracts
├── Data/                  # Immutable data objects
├── Drivers/               # External geocoding, device parsing and alert transport
├── Features/
│   ├── Ingestion/         # Properties, identities, sessions, events and interaction rules
│   ├── Reporting/         # Rollups, reports, goals, segments and saved reports
│   ├── Alerts/            # Alert rules, logs and delivery
│   └── Browser/           # Context middleware and tracker rendering
├── Platform/              # Feature discovery and extension registration
├── Support/               # Shared primitives and the HTTP browser context adapter
└── SignalsServiceProvider.php
```

Each feature owns its tables and write actions in its feature manifest. Use feature APIs for cross-feature reads and mutations. Dashboard reads use `AIArmada\Signals\Features\Reporting\Api\DashboardRead` with a property ID, not a model instance.

## Requirements

- PHP 8.6+
- Laravel 13+
- PostgreSQL 19
- `aiarmada/commerce-support`

## Read next

- [Installation](02-installation.md)
- [Configuration](03-configuration.md)
- [Usage](04-usage.md)
- [Reporting and alerts](05-reporting-and-alerts.md)
- [Scalable ingestion and capacity verification](06-scalable-ingestion.md)
- [Event Explorer and privacy-preserving analytics](07-event-explorer.md)
- [Troubleshooting](99-troubleshooting.md)
- [Filament Signals overview](../../filament-signals/docs/01-overview.md)
