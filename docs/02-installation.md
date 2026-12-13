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
- resolve or auto-create a `commerce-browser` tracked property when configured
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
    $schedule->command('signals:prune')->daily();
    $schedule->command('signals:process-alerts')->everyFifteenMinutes();
}
```

If you enable reverse geocoding with `signals.features.geolocation.reverse_geocode.async = true` or on-ingest alert evaluation with queuing enabled, make sure your queue worker is also running.

## 7. Native SDK distribution

The package ships its shared TypeScript/JavaScript SDK in `resources/js` as Composer assets, not an independently published npm module. Import `expo.ts` and its sibling files from the installed package (or copy the entire version-pinned SDK directory into the mobile workspace during its build). Do not recreate the transport or mix SDK files from different commits. Expo hosts install `expo-crypto`, `expo-secure-store`, `expo-sqlite`, `expo-application` and `expo-network` using `npx expo install`, enable `useSQLCipher: true` in the `expo-sqlite` config plugin, then rebuild the native application. Expo Go is not the SQLCipher runtime. Use `createExpoSignals` with the HTTPS browser-batch endpoint, property write key, live host-issued token/revision, opaque installation and session IDs, session start time and a non-sensitive error handler. The native fixture in `tests/native/signals-expo` demonstrates the build and lifecycle. For host consent, rotation and privacy requirements see [usage](04-usage.md) and [generic event analytics](07-event-explorer.md).
