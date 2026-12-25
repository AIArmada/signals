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

## 6. Schedule commands

```php
use Illuminate\Console\Scheduling\Schedule;

protected function schedule(Schedule $schedule): void
{
    $schedule->command('signals:process-inbox')->everyMinute();
    $schedule->command('signals:process-projections')->everyMinute();
    $schedule->command('signals:process-report-exports')->everyMinute();
    $schedule->command('signals:cleanup-report-export-artifacts')->everyFiveMinutes()->withoutOverlapping();
    $schedule->command('signals:prune')->daily();
    $schedule->command('signals:process-alerts')->everyFifteenMinutes();
}
```

If you enable reverse geocoding with `signals.features.geolocation.reverse_geocode.async = true` or on-ingest alert evaluation with queuing enabled, make sure your queue worker is also running.

## 7. Native SDK distribution

Install the verified npm tarball from the exact Commerce source revision. Do not copy SDK files, recreate the transport or mix source revisions. Expo hosts install `expo-crypto`, `expo-secure-store`, `expo-sqlite`, `expo-application` and `expo-network` using `npx expo install`, enable `useSQLCipher: true` in the `expo-sqlite` config plugin, then rebuild the native application. Use `createExpoSignals` from `@aiarmada/signals/expo` with the HTTPS browser-batch endpoint, property write key, live host-issued token/revision, opaque installation and session IDs, session start time and a non-sensitive error handler. See [usage](04-usage.md) and [generic event analytics](07-event-explorer.md).

### Packaged native SDK

The package in `resources/js` exports the portable client as `@aiarmada/signals`, the optional Expo adapter as `@aiarmada/signals/expo`, and shared transport as `@aiarmada/signals/transport`. Build and pack with TypeScript and the Expo SDK 58 native peer dependencies installed; the native fixture exercises the packed ESM and declaration artifact in an independent application. Install the immutable tarball from the verified source revision; pin its integrity in the application lockfile. No registry publication is implied by building the package. Expo requires a SQLCipher-enabled native build, not Expo Go.

For logout or account switching, create a retirement operation with `createMobileContextRetirement(client, withdraw)`, where the host callback withdraws the old server grant. Persist a host-owned pending-withdrawal marker before attempting retirement and do not restore the old SDK while it exists. Await retirement before authenticating the next context, and retry failures without re-enabling collection. Only a separately authorized new grant and fresh identifiers may initialize the next instance. The SDK does not authenticate, grant consent or persist bearer tokens.

Successful native CI uploads the tested npm tarball, npm pack integrity metadata, fixture lockfile and exact source revision. Consume the verified artifact by immutable revision and integrity, not a mutable branch or an unverified registry version. Publishing to a package registry remains a separate authorized release operation.

The SDK source package includes its own build dependencies. From `packages/signals/resources/js`, run `npm install` followed by `npm pack`; the build clears `dist` before emitting declarations and JavaScript. The native fixture builds from an isolated source directory and publishes both the build dependency lock and the consumer lock alongside the exact-source tarball.
