---
title: Configuration
---

# Configuration

Signals configuration lives in `config/signals.php`.

## Database

```php
'database' => [
    'table_prefix' => 'signal_',
    'tables' => [
        'tracked_properties'  => 'signal_tracked_properties',
        'consents'            => 'signal_consents',
        'inbox'               => 'signal_inbox',
        'identities'          => 'signal_identities',
        'sessions'            => 'signal_sessions',
        'events'              => 'signal_events',
        'interaction_rules'   => 'signal_interaction_rules',
        'daily_metrics'       => 'signal_daily_metrics',
        'daily_actors'        => 'signal_daily_actors',
        'hourly_metrics'      => 'signal_hourly_metrics',
        'hourly_actors'       => 'signal_hourly_actors',
        'projection_work'     => 'signal_projection_work',
        'goals'               => 'signal_goals',
        'segments'            => 'signal_segments',
        'saved_reports'       => 'signal_saved_reports',
        'dashboards'          => 'signal_dashboards',
        'report_exports'      => 'signal_report_exports',
        'report_export_artifacts' => 'signal_report_export_artifacts',
        'report_schedules'    => 'signal_report_schedules',
        'alert_rules'         => 'signal_alert_rules',
        'alert_logs'          => 'signal_alert_logs',
        'alert_deliveries'    => 'signal_alert_deliveries',
    ],
],
```

Table names can be overridden individually in `database.tables`. All tables default to the `signal_` prefix. The package owns 22 tables, including `signal_report_export_artifacts`, which durably tracks every report-export file from claim allocation to physical deletion. All database JSON columns use PostgreSQL JSONB.

Alert destination columns are the exception: `signal_alert_rules.inline_destinations` and `signal_alert_deliveries.destination` store encrypted payloads, so they use `text` rather than JSONB.

## Defaults

```php
'defaults' => [
    'currency'                     => 'MYR',
    'timezone'                     => 'UTC',
    'property_type'                => 'website',
    'page_view_event_name'         => 'page_view',
    'primary_outcome_event_name'   => env('SIGNALS_PRIMARY_OUTCOME_EVENT_NAME', 'conversion.completed'),
    'starter_funnel' => [
        ['label' => 'Visited',           'event_name' => 'page_view', 'event_category' => 'page_view'],
        ['label' => 'Explored Further',  'event_name' => 'page_view', 'event_category' => 'page_view'],
        ['label' => 'Completed Outcome', 'event_name' => null,        'event_category' => null],
    ],
    'session_duration_seconds' => 1800,
],
```

`primary_outcome_event_name` controls which event is used for primary-outcome goal calculations. `starter_funnel` is the default funnel definition shown before the user configures a custom one.

`currency` is the reporting currency assigned to tracked properties created without an explicit currency and the fallback used when a currency-less value must be interpreted. Money is always stored as integer minor units plus an uppercase ISO currency code; Signals never converts between currencies and never sums across them implicitly.

## Request Context Cookies

```php
'cookie' => [
    'write_key_name' => env('SIGNALS_WRITE_KEY_COOKIE', 'swk'),
    'session_key' => env('SIGNALS_SESSION_COOKIE', 'ssid'),
],
```

These names are used when resolving a write key and session identifier from inbound requests. Headers remain supported as fallbacks.

## Recording

```php
'recording' => [
    'events' => [
        'checkout.started' => true,
        'checkout.completed' => true,
        'order.paid' => true,
        'order.refunded' => true,
    ],
],
```

These toggles let you suppress specific built-in commerce recordings without disabling the entire integration surface. Map keys are literal event names containing dots; they are matched exactly, not as nested config paths.

## Owner

```php
'owner' => [
    'enabled'              => false,
    'include_global'       => false,
    'auto_assign_on_create' => true,
],
```

Owner mode is opt-in for Signals. With the default config, browser/global analytics can run without a resolved owner. Once you enable owner mode, tracked-property resolution, writes, and admin queries follow the configured owner boundary and require either a resolved owner or explicit global context.

`include_global` applies to scoped reads and dashboard metrics: when true, tenant queries include ownerless global rows. Filter option lists, reference guards, and mutations remain tenant-only; global rows still require explicit global context for writes.

Telemetry integrity always applies: referenced properties, sessions, and identities must exist, `tracked_property_id` is immutable once persisted for identities, sessions, and events, and events/sessions reject missing or cross-property session/identity references even when owner scoping is disabled. Disabling owner mode only disables tenant authorization, not dangling-reference protection. When owner mode is enabled, every child-model write is additionally ownership-validated: identities, sessions, events, daily metrics, interaction rules, and alert deliveries reject foreign `tracked_property_id` / `signal_alert_log_id` references with an authorization failure. Explicit global context may only reference global-only rows.

## Ingestion

```php
'ingestion' => [
    'browser' => [
        'event_allowlist' => [
            'page_view',
            'checkout_progressed',
            'product.viewed',
            'cart.*',
            'custom.*',
        ],
        'max_bytes' => 32768,
        'max_depth' => 4,
        'max_keys' => 64,
        'max_string_bytes' => 1024,
        'rate_limit_per_minute' => 1200,
        'property_rate_limit_per_minute' => 30000,
    ],
    'trusted' => [
        'max_bytes' => 32768,
        'max_depth' => 4,
        'max_keys' => 64,
        'max_string_bytes' => 1024,
        'rate_limit_per_minute' => 60000,
        'property_rate_limit_per_minute' => 60000,
        'replay_window_seconds' => 300,
        'secret' => env('SIGNALS_INGESTION_SECRET'),
    ],
],
```

The five public collect routes (`identify`, `browser-batch`, `browser-event`, `pageview`, and `geo`) use the named `signals-collect` throttle. It applies an IP limit and a write-key limit before the controller runs. The request validator adds payload caps, the browser event allowlist, forbidden financial-field checks, and a second IP/property limiter before persistence. Revenue and transaction identifiers belong on the signed trusted-outcome route.

`rate_limit_per_minute` controls the shared IP limit. `property_rate_limit_per_minute` limits traffic for one tracked property even when requests come from different IP addresses. The defaults sustain shared corporate NAT traffic (browser IP 1200/min = 20/s), high-volume properties (browser property 30000/min = 500/s), and a single trusted app server (trusted IP and property 60000/min = 1000/s), covering 10M events/day with 350/s peak and 1000/s short bursts. The tracker script and signed `server-outcome` / `server-batch` routes are not in the public collect throttle. Both trusted routes enforce signature, replay, payload and trusted-ingestion limits; batch collection also enforces per-event and envelope limits.

Browser payloads remain lenient at the parsing boundary because they are untrusted and may be sent by older clients. Trusted server-side commerce recorders use strict required-field extraction and throw when a required upstream field is absent, preventing silent zero-value metrics after an upstream contract changes.

The `write_key` must travel in the JSON request body. Keys sent through the query string are rejected on every collect route. Trusted routes reject all query parameters: signature authentication covers the exact JSON body, not URL input. Clients must never put credentials in URLs, including rejected requests that a host may log.

## Reporting

Funnel and retention reports use a default date window, and interactive report reads can enforce a PostgreSQL statement timeout:

```php
'reporting' => [
    'requester_provider' => env('SIGNALS_REPORT_REQUESTER_PROVIDER'),
    'notifications' => [
        'destinations' => [
            'email' => [],
            'slack' => [],
            'webhook' => [],
        ],
    ],
    'statement_timeout_ms' => 15000,
    'funnel' => [
        'default_window_days' => 90,
    ],
    'retention' => [
        'default_window_days' => 90,
    ],
],
```

When no explicit date range is passed, reports default to the trailing `default_window_days`. Reports calculate over the complete matching dataset using PostgreSQL aggregation. `statement_timeout_ms` (default `15000`) is enforced as a PostgreSQL `statement_timeout` for interactive analytics, dashboard, funnel, and retention reads both outside and inside caller transactions: outside a transaction it runs in its own transaction, while inside a caller transaction it applies through a PostgreSQL savepoint without weakening a stricter caller timeout or leaking after return or failure. A value at or below zero disables it, and background report exports retain their 30-second statement timeout budget. `requester_provider` supplies explicit report requester identity where configured, and `notifications.destinations` lists named email, Slack, and webhook destinations available to report schedules.

## Features

`config/signals.php` has a single `features` array. Each snippet below shows **one
sub-array of it** — they are not standalone `features` blocks, and replacing the whole array
with one of them would drop the sibling keys.

### User-Agent Parsing

```php
// inside features
'ua_parsing' => [
    'enabled'   => true,
],
```

### IP Tracking

```php
// inside features
'ip_tracking' => [
    'enabled'   => true,
],
```

### Auth Tracking

```php
// inside features
'auth_tracking' => [
    'enabled' => false, // opt-in: links auth()->user() to SignalIdentity on identify
],
```

When enabled and identity_linkage consent is active, the currently authenticated Laravel user is linked during identity capture. Auth linkage is never accepted from the payload itself.

### Geolocation

```php
// inside features
'geolocation' => [
    'enabled' => false, // opt-in, also requires precise_location consent
    'reverse_geocode' => [
        'enabled'                 => false, // opt-in: resolve coordinates to address fields
        'async'                   => true,  // dispatch ReverseGeocodeSessionJob instead of inline
        'rate_limit_per_second'   => 1,      // max Nominatim requests per second; 0 disables the local limit
    ],
],
```

Geolocation and reverse geocoding are independently opt-in (`enabled: false`) and require active `precise_location` consent. Raw user agents, unmasked IPs and raw geocoder responses are never persisted. When `async` is true, a queued job (`ReverseGeocodeSessionJob`) handles the resolution so the ingest request is not blocked; the job carries only the session ID, never serialized raw coordinates. External coordinate disclosure uses a three-phase authorization boundary that never holds database locks across outbound HTTP calls. The commit of Phase 1's brief locked check (`TrackedProperty` → `SignalConsent` → `SignalSession` `FOR SHARE`), executed immediately before each external provider call, is the exact authorization linearization point: any revocation committed or holding the consent lock before that point blocks external disclosure. An asynchronous revocation committing in the narrow window after Phase 1 commits (before or during the outbound HTTP request) cannot recall the external request, but Phase 3's locked revalidation guarantees the returned address is discarded with zero unauthorized persistence. Transient provider failures (HTTP 429, 5xx, connection errors) propagate so the queued job retries with backoff instead of losing the enrichment, while invalid coordinates, 404 responses and empty addresses complete without a retry. `rate_limit_per_second` caps local Nominatim requests per second (default 1, matching the provider usage policy); no coordinates are stored in rate-limit or cache keys. When ingestion runs inside a caller transaction, reverse-geocode dispatch is deferred synchronously through `afterCommit` so the job is enqueued only after the enclosing transaction commits; dispatch attempted with an active transaction that cannot register that deferral, including a raw PDO transaction outside the connection manager, fails closed instead of running inline. Phase 1's commit remains the exact authorization linearization point for external disclosure.

### Monetary

```php
// inside features
'monetary' => [
    'enabled' => true, // false = hide all revenue UI: stat cards, columns, goal types, alert metrics
],
```

### Privacy — Consent Mode and Property Allowlist

```php
// inside features
'privacy' => [
    'consent_mode' => 'required', // 'required' | 'anonymous_analytics'
    'property_allowlist' => [
        'assignment_id', 'affiliate_code', 'affiliate_id', 'attribution_id',
        'cart_id', 'cart_identifier', 'cart_instance', 'cart_total_minor',
        'channel', 'checkout', 'checkout_session_id',
        'commission_minor', 'conversion_id', 'conversion_type',
        'currency', 'external_reference',
        'depth_percent', 'interaction_key', 'result_count',
        'client_origin', 'client_origin_source', 'client_platform', 'client_family', 'client_transport',
        'surface', 'page', 'component', 'control', 'label',
        'entity_type', 'entity_id', 'href', 'field_name', 'field_type',
        'interaction_rule_id', 'interaction_rule_slug', 'interaction_rule_name',
        'interaction_trigger_type', 'interaction_selector',
        'element_tag', 'element_id', 'element_class', 'element_href',
        'action', 'accordion_state', 'media_current_time', 'media_duration',
        'app_version', 'app_build', 'network_type', 'screen',
        'heatmap_cell', 'viewport_class', 'page_version',
        'metric_name', 'metric_value', 'metric_unit', 'release_version', 'error_kind',
        'experiment_contexts', 'experiment_id', 'experiment_slug',
        'first_order', 'gateway', 'item_count', 'item_id', 'item_name',
        'items_count', 'landing_url', 'line_total_minor', 'medium',
        'module_type',
        'order_id', 'order_number', 'order_reference',
        'payment_gateway', 'quantity', 'referrer_url',
        'shipping_method', 'source_event_id', 'status',
        'subtotal_minor', 'subject_key', 'subject_instance',
        'title', 'total_minor', 'total_quantity', 'transaction_id',
        'unique_item_count', 'unit_price_minor', 'value_minor',
        'voucher_code', 'voucher_id', 'voucher_name', 'voucher_type', 'voucher_value',
        'variant_code', 'variant_id',
    ],
],
```

Raw PII such as email, phone, names, and full metadata is excluded by default. Only the keys listed here are stored on `SignalEvent.properties`. Add operational fields that are safe to store; remove any that are sensitive for your use case.

`consent_mode` defaults to `'required'`, which requires a live property-bound `SignalConsent` grant for all collection. Setting `consent_mode` to `'anonymous_analytics'` permits anonymous first-party analytics (page views, sessions, aggregate events, and anonymous visitor IDs with `consent_id = null` and `consent_revision = null`) only when `integrations.browser.consent.enabled` is `false`. Any invalid value or contradictory `integrations.browser.consent.enabled = true` fails closed to `'required'`. Even in `'anonymous_analytics'` mode, optional purposes (`marketing`, `identity_linkage`, `precise_location`, and `experience_recording`) remain strictly denied without a live `SignalConsent` grant, so UTMs, referrer, marketing properties, `external_id`, `email`, traits, geolocation, and heatmaps are stripped or rejected. Any request carrying an explicit consent credential (`consent_token`, `consent_revision`, query-string credential, `signals.consent_token` request attribute, or resolver-returned token) never falls back to anonymous mode and fails closed if invalid, expired, or revoked. Enabling `anonymous_analytics` removes the consent gate for baseline analytics; host operators are responsible for verifying legal compliance for their jurisdiction and disclosures.

The default allowlist now includes Growth attribution keys such as `experiment_id`, `variant_id`, `assignment_id`, and `experiment_contexts`.

Property filtering is recursive. The blocklist is applied to every nested map and to maps inside lists, so an allowlisted container cannot smuggle a blocked key such as `email`, `phone`, or `metadata`. The allowlist gates top-level keys only; it does not exempt descendants from the blocklist. Traversal is bounded fail-closed at 10 levels and 1000 nodes, and anything past those bounds is dropped instead of persisted. Identity traits use the same filter. Trusted ingestion bypasses the top-level allowlist, not recursive sensitivity filtering, size bounds, or URL minimization. Producers must still send only explicitly approved, non-sensitive properties.

### Alerts

```php
// inside features
'alerts' => [
    'evaluate_on_ingest' => [
        'enabled' => false,
        'queue'   => true,
    ],
    'allow_inline_destinations' => false,
    'default_channels'          => ['database'],
    'destinations' => [
        'email'   => [],
        'webhook' => [],
        'slack'   => [],
    ],
],
```

Scheduled alert evaluation (`signals:process-alerts`) is the baseline. On-ingest evaluation is optional and queued by default. Named destinations in `destinations.*` are referenced by key in alert rules; inline destinations are ignored unless `allow_inline_destinations` is true.

When owner scoping is enabled, named destinations are reserved for global alert rules. Tenant alert rules use inline destinations, which are stored encrypted and excluded from audits, activity logs, and model serialization. Inline destinations are a list of `channel` and `destination` entries:

```php
'inline_destinations' => [
    ['channel' => 'email', 'destination' => ['to' => 'ops@example.com']],
    ['channel' => 'webhook', 'destination' => ['url' => 'https://example.com/hooks/signals']],
],
```

Webhook and Slack destinations must be public `http` or `https` URLs on standard ports. Credentials in URLs, private/reserved IP addresses, internal hostnames, and redirects are rejected to prevent server-side requests from reaching internal services.

## Integrations

Each integration is independently toggled. `browser`, `cart`, and `filament_cart` default to `enabled: false`; `checkout`, `orders`, `vouchers`, `affiliates`, `affiliate_network`, and `links` default to `enabled: true`. As with `features`, each snippet below is one sub-array of the single `integrations` array.

### Browser

```php
// inside integrations
'browser' => [
    'enabled' => false,
    'auto_register_middleware' => true,
    'middleware_group' => 'web',
    'auto_inject' => true,
    'exclude_paths' => [],
    'exclude_routes' => [],
    'consent' => [
        'enabled' => false,
        'view' => 'signals::browser-consent',
    ],
    'engagement' => [
        'enabled' => true,
    ],
    'heatmaps' => [
        'enabled' => false,
    ],
    'performance' => [
        'enabled' => false,
        'release' => null,
    ],
    'interaction_tracking' => [
        'enabled' => true,
        'include_rules_without_selector' => false,
        'inline_attributes' => [
            'enabled' => true,
        ],
    ],
    'identifiers' => [
        'visitor_cookie_name' => 'sig_vid',
        'session_cookie_name' => 'sig_sid',
        'visitor_cookie_ttl_seconds' => 31_536_000,
        'session_cookie_ttl_seconds' => 1_800,
        'path' => '/',
        'domain' => null,
        'secure' => null,
        'http_only' => true,
        'same_site' => 'lax',
    ],
    'tracked_property' => [
        'auto_create' => true,
        'slug' => 'commerce-browser',
        'name' => 'Commerce Browser',
    ],
    'identify' => [
        'enabled' => false,
    ],
    'geolocation' => [
        'enabled' => false,
    ],
],
```

Browser integration controls:

- middleware bootstrapping for browser cookies and session state
- optional path (`exclude_paths` via `$request->is(...)`) and named route (`exclude_routes` via `$request->routeIs(...)`) exclusions that skip both cookie bootstrapping and tracker injection
- optional automatic tracker injection into successful `GET` HTML responses
- serialization of active `SignalInteractionRule` definitions into the browser tracker payload
- default cookie names and lifetimes
- automatic tracked-property creation for browser analytics
- whether browser identify / geolocation payloads should be emitted
- optional first-party consent UI, engagement, heatmap, and performance observations

`TrackerScriptController` serves the cached tracker bundle with a content-version query string (`?v=<hash>`), a SHA-256 `ETag`, `304` conditional responses, and public immutable caching for matching versions (`Cache-Control: public, max-age=86400, immutable`; unversioned requests revalidate with `public, max-age=3600, must-revalidate`). Personalized HTML responses that inject browser state remain `Cache-Control: private, no-store`. Browser property and interaction-rule metadata use `OwnerCache` with immediate invalidation on model changes, while consent reads use an Octane-safe request-scoped cache that is invalidated immediately on consent or subject mutation.

### Cart

```php
// inside integrations
'cart' => [
    'enabled'                  => false,
    'listen_for_item_added'    => true,
    'listen_for_item_removed'  => true,
    'listen_for_cleared'       => true,
    'item_added_event_name'    => 'cart.item.added',
    'item_removed_event_name'  => 'cart.item.removed',
    'cleared_event_name'       => 'cart.cleared',
    'event_category'           => 'cart',
    'tracked_property' => [
        'auto_create' => true,
        'slug'        => 'commerce-cart',
        'name'        => 'Commerce Cart',
    ],
],
```

### Filament Cart

```php
// inside integrations
'filament_cart' => [
    'enabled'                          => false,
    'listen_for_snapshot_synced'       => true,
    'listen_for_checkout_started'      => true,
    'listen_for_abandoned'             => true,
    'listen_for_high_value_detected'   => true,
    'snapshot_synced_event_name'       => 'cart.snapshot.synced',
    'checkout_started_event_name'      => 'cart.checkout.started',
    'abandoned_event_name'             => 'cart.abandoned',
    'high_value_detected_event_name'   => 'cart.high_value.detected',
    'event_category'                   => 'cart',
    'tracked_property' => [
        'auto_create' => true,
        'slug'        => 'commerce-cart',
        'name'        => 'Commerce Cart',
    ],
],
```

### Checkout

```php
// inside integrations
'checkout' => [
    'enabled'               => true,
    'listen_for_started'    => true,
    'listen_for_completed'  => true,
    'started_event_name'    => 'checkout.started',
    'event_name'            => 'checkout.completed',
    'event_category'        => 'checkout',
],
```

### Orders

```php
// inside integrations
'orders' => [
    'enabled'          => true,
    'listen_for_paid'  => true,
    'listen_for_refunded' => true,
    'event_name'       => 'order.paid',
    'event_category'   => 'conversion',
    'refund_event_name' => 'order.refunded',
],
```

### Vouchers

```php
// inside integrations
'vouchers' => [
    'enabled'               => true,
    'listen_for_applied'    => true,
    'listen_for_removed'    => true,
    'applied_event_name'    => 'voucher.applied',
    'removed_event_name'    => 'voucher.removed',
    'event_category'        => 'promotion',
],
```

### Affiliates

```php
// inside integrations
'affiliates' => [
    'enabled'                        => true,
    'listen_for_attributed'          => true,
    'listen_for_conversion_recorded' => true,
    'listen_for_created'             => false,
    'listen_for_program_joined'      => false,
    'listen_for_fraud_detected'      => false,
    'attributed_event_name'          => 'affiliate.attributed',
    'attributed_event_category'      => 'acquisition',
    'conversion_event_name'          => 'affiliate.conversion.recorded',
    'conversion_event_category'      => 'conversion',
    'created_event_name'             => 'affiliate.created',
    'program_joined_event_name'      => 'affiliate.program.joined',
    'lifecycle_event_category'       => 'affiliate_lifecycle',
    'fraud_detected_event_name'      => 'affiliate.fraud.detected',
    'fraud_event_category'           => 'affiliate_risk',
],
```

The three lifecycle listeners are opt-in because they are affiliate recruitment, program adoption, and risk metrics rather than visitor behavior, and they increase generic event counts. `affiliate.created` fires once per affiliate id at the affiliate `created_at` time, `affiliate.program.joined` fires once per successful membership id at the membership `approved_at` time (repeat approvals of the same membership deduplicate; leaving and rejoining mints a new membership id and a new event), and `affiliate.fraud.detected` fires once per fraud signal id at the signal `detected_at` time. All three record `revenue_minor: 0` with the tracked property currency, carry no visitor identity, session, or acquisition fields, and resolve the tracked property from the persisted affiliate row, never from the supplied event payload (program memberships and fraud signals carry derived affiliate ownership). Exact property envelopes: created carries `affiliate_id`, `affiliate_code`, `registration_approval_mode`; program joined carries `membership_id`, `affiliate_id`, `affiliate_code`, `program_id`, and `tier_id` when the membership has one; fraud detected carries `fraud_signal_id`, `affiliate_id`, `rule_code`, `severity`, `risk_points`, and `conversion_id` / `touchpoint_id` when the signal references them. Fraud output is a sanitized whitelist — rule facts only, no description, evidence, or reviewer details — and a detection is recorded as detected, never as confirmed fraud. Supplied affiliate and program ownership plus supplied membership and fraud references (affiliate, program, tier, conversion, touchpoint) that disagree with the canonical rows are rejected instead of recorded.

Browser property resolution selects the configured `tracked_property.id` (when supplied), otherwise the configured `tracked_property.slug`, within the exact owner or explicit global context. If the configured slug is absent and the browser integration and `auto_create` are enabled, the resolver provisions that property even without an HTTP request. It does not substitute an unrelated property or reactivate a disabled one. An explicit non-null ID must be a valid UUID referring to an active property of the configured type in the same owner scope. Invalid, empty, missing-record, or foreign-owner IDs never fall back to a slug, another property, or automatic creation. Omit the ID or set it to null to use the configured slug or the integration's normal property selection. Cart and Filament cart integrations can auto-create deterministic tracked properties per owner / global context when no active property exists.

## HTTP

```php
'http' => [
    'prefix'               => 'api/signals',
    'middleware'           => ['api'],
    'analytics_middleware' => null,
    'analytics_guard'      => null,
    'tracker_script'       => 'tracker.js',
    'analytics_enabled'    => false,
    'exports_enabled'      => false,
],
```

`prefix` is the base path for all ingestion and tracker endpoints. `tracker_script` is the filename served at `{prefix}/{tracker_script}`. Override `middleware` to add rate limiting or custom guards. Set `analytics_middleware` to apply a dedicated middleware stack to `/analytics/*` routes (defaults to `middleware` when `null`) without affecting `tracker.js` or `/collect/*`. Set `analytics_guard` to a guard name string, a list of guard names checked in order, or `null` to use Laravel's default guard; unauthenticated requests return JSON `401` (`{"message":"Unauthenticated."}`) with `Cache-Control: private, no-store` directly instead of redirecting to a `login` route. `analytics_enabled` controls the authenticated analytics query API and `exports_enabled` controls HTTP report export endpoints; both stay disabled unless the host resolves owner context and grants the documented report abilities. Disabled flags return JSON `404` (`{"message":"Not Found."}`) with `Cache-Control: private, no-store` before authentication middleware runs. Rebuild Laravel's route cache after changing `analytics_middleware` (it is bound at route registration); `analytics_guard`, `analytics_enabled`, and `exports_enabled` are evaluated at runtime.

## Retention

`signals.retention.days` defaults to events 90, identities and sessions 180, precise geo 30, daily rollups 365, and alert logs and deliveries 90 days. Session replay storage is excluded and has no retention setting. Override an owner with `signals.retention.owners['<morph-type>:<id>']` and a property with its `settings.retention` map. Property values override owner values, which override the defaults. Values must be integer days in 1–3650.

Schedule `signals:prune --batch=500` in the host's Laravel scheduler, for example `Schedule::command('signals:prune --batch=500')->hourly()->withoutOverlapping();`. The command iterates owner contexts and property batches. Each pass limits each deletion category per property to 1–1000 rows, and later passes continue the work. Raw events are deleted before orphan sessions and identities; precise location fields are cleared separately. Terminal alert deliveries are pruned before unreferenced logs. Active delivery work is preserved. Aggregate metrics have a separate retention window. No historical backfill is performed.

### Marketing consent narrowing

The ingestion pipeline records the names of marketing-classified custom properties that survived collection (not their values in a separate record). Deferred receipts retain those names across catalog changes; clients cannot supply the internal classification. When marketing consent is removed, the subject's retained events are scrubbed in bounded ID batches inside the property consent transaction. The scrub combines the recorded classification with the current catalog and recursive attribution-key removal, preserves unrelated analytics properties, and regenerates property types. Other subjects and properties are not modified. Previously generated property exports are invalidated by the existing consent lifecycle.

## Deployment and authorization

Rebuild Laravel's configuration and route caches when changing browser consent configuration: the collect-route cookie middleware is selected at route registration. Hosts must explicitly grant the documented `signal-report.view`, `signal-report.export`, `signal-report.schedule` and delivery-channel abilities; installation alone does not authorize access. The canonical keys are the `AIArmada\Signals\Authorization\SignalPermission` enum cases, registered under the `Signals` group in `PermissionCatalog`; grant users the enum values and use the enum cases in host authorization checks. Reporting operations require an explicit `OwnerContext::withOwner(null, ...)` when no owner is resolved, including installations that disable owner scoping. This fail-closed reporting requirement prevents treating a missing owner as implicit authorization; browser consent follows its separate property-bound contract.
