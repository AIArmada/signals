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
        'consent_events'      => 'signal_consent_events',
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

Table names can be overridden individually in `database.tables`. All tables default to the `signal_` prefix. The package owns 23 tables, including `signal_consent_events` (append-only consent decision audit log) and `signal_report_export_artifacts`, which durably tracks every report-export file from claim allocation to physical deletion. All database JSON columns use PostgreSQL JSONB.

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
    'batch' => [
        'max_events' => 100,
        'max_bytes' => 262144,
        'chunk_size' => 128,        // clamped 16..256
        'worker_limit' => 1000,     // default for signals:process-inbox --limit
        'max_worker_limit' => 10000,
        'max_seconds' => 0,         // 0 = unlimited for a single run
        'max_attempts' => 8,
    ],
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
        'actor_rate_limit_per_minute' => 240,
        'ip_ceiling_per_minute' => 15000,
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

Browser rate limiting is per-actor: `actor_rate_limit_per_minute` (240) budgets events per property + actor (session, anonymous, or external identifier), `ip_ceiling_per_minute` (15000) is the coarse per-IP backstop that keeps shared carrier-NAT and corporate traffic from being throttled as one actor, and `property_rate_limit_per_minute` (30000/min = 500/s) limits traffic for one tracked property even when requests come from different IP addresses. A single trusted app server keeps its combined 60000/min IP and property budgets (1000/s). Spoofed actor identifiers only split their own bucket; the IP ceiling and property cap remain hard backstops. The tracker script and signed `server-outcome` / `server-batch` routes are not in the public collect throttle. Both trusted routes enforce signature, replay, payload and trusted-ingestion limits; batch collection also enforces per-event and envelope limits.

Browser payloads remain lenient at the parsing boundary because they are untrusted and may be sent by older clients. Trusted server-side commerce recorders use strict required-field extraction and throw when a required upstream field is absent, preventing silent zero-value metrics after an upstream contract changes.

The `write_key` must travel in the JSON request body. Keys sent through the query string are rejected on every collect route. Trusted routes reject all query parameters: signature authentication covers the exact JSON body, not URL input. Clients must never put credentials in URLs, including rejected requests that a host may log.

`signals:process-inbox` drains pending receipts in bounded atomic chunk transactions using `ingestion.batch`:

- `--limit=` — maximum receipts to process (defaults to `ingestion.batch.worker_limit`, clamped `1..max_worker_limit`).
- `--chunk=` — receipts per chunk transaction (defaults to `ingestion.batch.chunk_size`, clamped `16..256`).
- `--max-seconds=` — wall-clock budget in seconds (defaults to `ingestion.batch.max_seconds`; `0` = no deadline). Checked between chunk iterations so in-flight chunks still commit atomically.
- `--retry=<receipt-id>` — requeues an explicitly selected quarantined receipt after consent re-verification.

Identity alias prefetch probes `anonymous_aliases` with a single bound `text[]` parameter using the partial `jsonb_ops` GIN index (`signal_identity_aliases_gin`) and skips the alias probe whenever the property's resolved privacy policy hard-disables `identity_linkage`. Prior non-heartbeat session probes are skipped on heartbeat-only chunks.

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
    'privacy' => [
        'min_cohort_size' => 5,
        'suppression_scope' => 'sensitive', // 'sensitive' | 'exports' | 'all_breakdowns'
    ],
    'funnel' => [
        'default_window_days' => 90,
    ],
    'retention' => [
        'default_window_days' => 90,
    ],
    'projections' => [
        'batch_limit' => 5000,      // default for signals:process-projections --limit
        'max_limit' => 20000,
        'actor_batch_size' => 1000, // clamped 100..2000
        'max_seconds' => 0,         // 0 = single pass
    ],
],
```

`reporting.projections` configures the sharded incremental projection worker (`signals:process-projections`). Projection work rows are hashed across 16 fixed shards (`SignalProjectionWork::PROJECTION_SHARDS`) by `(tracked_property_id, session_started_at)` when a session timestamp is present (or `event_id` otherwise). Zero-delta experience-recording events (the `custom.engagement.heatmap` namespace) skip projection-work enqueuing when `session_delta === 0` and `bounced_delta === 0`.

- `--limit=` — maximum work rows to claim across pairs per pass (defaults to `reporting.projections.batch_limit`, clamped `1..max_limit`).
- `--shard=` — optional shard index `0..15` to restrict incremental `event` processing to a single shard (invalid values fail with exit code `1`). Rebuilds remain property-exclusive on Tier-1 `FOR UPDATE` and run when `--shard` is omitted.
- `--max-seconds=` — wall-clock budget in seconds (defaults to `reporting.projections.max_seconds`; `0` = single pass). Repeats passes until the deadline expires or a pass processes `0` rows.

> **Rebuild warning:** `KIND_REBUILD` work only drains on unsharded passes. Keep an unsharded `signals:process-projections` worker scheduled alongside any `--shard=0..15` workers, or rebuild rows (e.g. subject erasure) will starve silently.

Actors are canonically sorted by `(bucket, actor_kind, actor_id)` before chunked upserts (`actor_batch_size`, clamped `100..2000`) to prevent cross-shard deadlocks.

`reporting.privacy` controls actor-keyed k-anonymity suppression across analytics queries and exports:

- `min_cohort_size` (default `5`, integer `>= 0`): minimum distinct actors required to publish a grouped row. Setting `0` disables cohort suppression for generic reports and emits a warning in `PrivacyPostureRead` and the Filament Data Health page; visual heatmaps (`HeatmapRead`) keep a non-disableable floor of `max(5, signals.reporting.privacy.min_cohort_size)`, so `0` must not disable heatmap suppression.
- `suppression_scope` (default `'sensitive'`, enum `CohortSuppressionScope`):
  - `'sensitive'` — suppresses small groups on resolved precise geography queries in generic analytics. Visual heatmaps always enforce their non-disableable `max(5, …)` floor regardless of this scope.
  - `'exports'` — suppresses sensitive queries plus all grouped export breakdowns.
  - `'all_breakdowns'` — suppresses all grouped analytics queries and exports.

Invalid `min_cohort_size` values fail closed to `5`; invalid `suppression_scope` values fail closed to `'all_breakdowns'`.

> **warning**
> Setting `min_cohort_size` to `0` removes small-group suppression for generic reports entirely (visual heatmaps remain suppressed below `max(5, signals.reporting.privacy.min_cohort_size)`). Treat it as an explicit operator choice and verify disclosure risk; k-anonymity suppression is a privacy safeguard, not a guarantee against all inference or legal compliance.

When no explicit date range is passed, reports default to the trailing `default_window_days`. Reports calculate over the complete matching dataset using PostgreSQL aggregation. `reporting.custom_dimensions` (default `[]`) is an opt-in list of low-cardinality top-level event property keys matching `/^[a-z][a-z0-9_]{0,63}$/` (excluding built-in `AnalyticsQuery::DIMENSIONS` names and the reserved `value` CSV export column) that callers may break down by or count via `distinct` through `AnalyticsRead` and `signals:catalog`. Scalar properties return their text value; JSON arrays include only scalar elements (`string`, `number`, `boolean`) as a deterministically sorted comma-joined string (nested objects/arrays/nulls are ignored, and empty results return `null`). Custom dimensions stay subject to `reporting.privacy` k-anonymity suppression. `statement_timeout_ms` (default `15000`) is enforced as a PostgreSQL `statement_timeout` for interactive analytics, dashboard, funnel, and retention reads both outside and inside caller transactions: outside a transaction it runs in its own transaction, while inside a caller transaction it applies through a PostgreSQL savepoint without weakening a stricter caller timeout or leaking after return or failure. A value at or below zero disables it, and background report exports retain their 30-second statement timeout budget. `requester_provider` supplies explicit report requester identity where configured, and `notifications.destinations` lists named email, Slack, and webhook destinations available to report schedules.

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
    'mode'               => 'truncate', // 'drop' | 'truncate' | 'keyed_hash' | 'raw'
    'ipv4_prefix_bits'   => 24,         // 8..32
    'ipv6_prefix_bits'   => 48,         // 16..128
    'hash_rotation_days' => 1,          // 1..30
],
```

`mode` (`IpTreatmentMode`) controls how client IP addresses are stored at ingestion:

- `'truncate'` (default) — masks IPv4 addresses to `ipv4_prefix_bits` (default `/24`) and IPv6 addresses to `ipv6_prefix_bits` (default `/48`).
- `'keyed_hash'` — stores a keyed HMAC digest rotated every `hash_rotation_days` (default `1`).
- `'drop'` — discards IP addresses completely (`null`).
- `'raw'` — stores the full IP address without truncation or hashing. Emits a privacy warning in `PrivacyPostureRead` and Filament Data Health.

Invalid `mode` values fail closed to `'drop'`. Invalid prefix bits or rotation days report configuration errors in `PrivacyPostureRead`.

> **warning**
> Setting `ip_tracking.mode` to `'raw'` persists full client IP addresses. Only enable it when explicitly required and legally justified for your jurisdiction. This package never certifies automatic legal compliance.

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

### Privacy — Per-Purpose Policies, Browser Signals, and Property Filtering

```php
// inside features
'privacy' => [
    'policy_version' => null, // optional string version for re-consent tracking
    'purposes' => [
        'analytics' => 'required',            // 'required' | 'anonymous' | 'exempt' | 'disabled'
        'marketing' => 'required',            // 'required' | 'exempt' | 'disabled'
        'identity_linkage' => 'required',     // 'required' | 'exempt' | 'disabled'
        'precise_location' => 'required',     // 'required' | 'exempt' | 'disabled'
        'experience_recording' => 'required', // 'required' | 'exempt' | 'disabled'
    ],
    'browser_signals' => [
        'gpc_mode' => 'suppress_implicit', // 'ignore' | 'suppress_implicit' | 'override_all'
        'gpc_suppressed_purposes' => [
            'marketing',
            'identity_linkage',
            'precise_location',
            'experience_recording',
        ],
        'dnt_mode' => 'ignore', // 'ignore' | 'suppress_implicit' | 'override_all'
        'dnt_suppressed_purposes' => [
            'marketing',
            'identity_linkage',
            'precise_location',
            'experience_recording',
        ],
    ],
    'properties' => [
        'allowlist' => [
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
            'page_version', 'viewport_bucket', 'viewport_width', 'viewport_height',
            'document_width', 'document_height', 'scroll_x', 'scroll_y',
            'x_bp', 'y_bp', 'view_id', 'reach_bp',
            'element_key', 'element_x_bp', 'element_y_bp', 'rage', 'dead',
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
        'trusted_enforce_allowlist' => false,
        'extra_blocked_keys' => [],
        'extra_blocked_patterns' => [],
        'extra_marketing_keys' => [],
        'value_redaction' => [
            'block_emails' => true,
            'block_secrets' => true,
            'extra_blocked_value_patterns' => [],
        ],
        'max_depth' => 10,
        'max_nodes' => 1000,
    ],
],
```

All five purposes (`SignalPurpose`) default to `'required'`, which requires a live property-bound `SignalConsent` grant (`consent_basis = 'consent'`). Each purpose (`analytics`, `marketing`, `identity_linkage`, `precise_location`, `experience_recording`) accepts one `PurposePolicy` value:

- `'required'` — requires a live property-bound `SignalConsent` grant.
- `'anonymous'` — valid **only** for `analytics`; permits collection without a grant (`consent_basis = 'anonymous'`, `consent_id = null`, `consent_revision = null`). Configuring `'anonymous'` on any other purpose fails closed to `'required'` with a configuration error.
- `'exempt'` — explicitly exempts the purpose from consent (`consent_basis = 'exempt'`). Emits a privacy warning in `PrivacyPostureRead` and Filament Data Health.
- `'disabled'` — hard-disables the purpose even when a grant exists.

For visual heatmaps, `signals.features.privacy.purposes.experience_recording = 'exempt'` (with `analytics` configured as `'anonymous'` or `'exempt'`) enables consent-free observation and query under the resolved policy. `browser_signals` GPC/DNT modes apply through the policy engine: `'suppress_implicit'` downgrades an implicit exempt/anonymous basis to `'required'` while honoring an explicit grant, and `'override_all'` hard-disables the listed purposes even with a grant. When `experience_recording` is `'required'` or `'disabled'`, or a grant is narrowed, expired, or withdrawn, the live-grant requirements in [Visual Heatmaps](09-visual-heatmaps.md) apply and observations fail closed. `'anonymous'` is valid only for `analytics`, never for `experience_recording`.

Invalid policy values fail closed to `'required'`. When `policy_version` is set to a non-empty string, grants record that version; bumping `policy_version` marks older grants as `reconsentRequired` until refreshed. An invalid `policy_version` fails closed and disables offering purposes on the consent gate. Bind a custom `PrivacyPolicyResolver` when you need request-aware policies or named profiles.

`browser_signals` configures Global Privacy Control (`gpc_mode`) and Do Not Track (`dnt_mode`) handling using `BrowserSignalMode`:

- `'ignore'` — does not alter purpose policies when the browser signal is present.
- `'suppress_implicit'` — downgrades listed `*_suppressed_purposes` from `anonymous`/`exempt` to `required` while still honoring an explicit user grant.
- `'override_all'` — hard-disables listed `*_suppressed_purposes` even when a grant exists.

By default, `gpc_mode` is `'suppress_implicit'` and `dnt_mode` is `'ignore'`, both targeting the four non-analytics purposes (`marketing`, `identity_linkage`, `precise_location`, `experience_recording`).

> **warning**
> Configuring purposes as `'anonymous'` or `'exempt'`, setting `ip_tracking.mode` to `'raw'`, or setting `reporting.privacy.min_cohort_size` to `0` are explicit operator choices. Signals does not provide legal advice or certify automatic compliance with any privacy regulation. Clean-break policy changes include no backward-compatibility aliases or historical backfills.

Property filtering under `features.privacy.properties`:

- `allowlist` — top-level keys permitted on untrusted browser payloads. Includes Growth attribution keys (`experiment_id`, `variant_id`, `assignment_id`, `experiment_contexts`) and tracker interaction metadata.
- `trusted_enforce_allowlist` (default `false`) — when `true`, applies the top-level allowlist to trusted server events as well.
- `extra_blocked_keys` — additional key names stripped recursively alongside the built-in PII blocklist.
- `extra_blocked_patterns` — up to 32 PCRE regex patterns (max 256 bytes each) matching blocked key names; invalid patterns fail closed and report errors in `PrivacyPostureRead`.
- `extra_marketing_keys` — additional property keys classified as marketing-sensitive and scrubbed on marketing consent withdrawal or narrowing.
- `value_redaction` — value-level redaction toggles (`block_emails`, `block_secrets`) and `extra_blocked_value_patterns` (same pattern count/byte limits and fail-closed behavior).
- `max_depth` (default `10`, bounded `1..32`) and `max_nodes` (default `1000`, bounded `1..10000`) — fail-closed recursive traversal bounds.

Raw PII such as email, phone, names, and full metadata is excluded by default. The blocklist and value redaction run recursively on every nested map and list inside allowlisted containers. Identity traits pass through the same filter.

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
        'route_prefix' => 'signals/privacy',
        'view' => 'signals::browser-consent',
        'purposes' => ['analytics'],
        'expiry_days' => 90,
        'max_expiry_days' => 365,
        'policy_url' => null,
        'return_url' => '/',
        'cookie' => [
            'name_prefix' => 'signals_consent_',
            'path' => '/',
            'domain' => null,
            'secure' => null,
            'same_site' => 'lax',
        ],
        'csp_nonce' => null,
        'copy' => [
            'title' => null,
            'intro' => null,
            'baseline_notice' => null,
            'policy_link_label' => null,
            'save_label' => null,
            'accept_all_label' => null,
            'reject_all_label' => null,
            'return_label' => null,
            'purposes' => [],
        ],
    ],
    'engagement' => [
        'enabled' => true,
        'heartbeat_interval_ms' => 60000, // 0 disables the heartbeat; clamped 5000..300000
        'max_active_duration_ms' => 60000, // server/client ceiling, raised to at least the heartbeat interval
        'scroll' => true,
        'scroll_thresholds' => [25, 50, 75, 100],
        'impressions' => true,
        'max_tracked_elements' => 100,
        'forms' => true,
        'media' => true,
        'outbound_and_downloads' => true,
        'friction' => true,
    ],
    'transport' => [
        'flush_interval_ms' => 5000, // 500..30000
        'max_batch_size' => 50, // 1..100, also bounded by ingestion.batch.max_events and the 60KB keepalive cap
    ],
    'sampling' => [
        // Rates keyed by exact event name or dot-namespaced prefix; bucketing is
        // deterministic per visitor identity. Default [] = no sampling.
        'rates' => [],
    ],
    'heatmaps' => [
        'enabled' => false,
        'sampling_percent' => 20,
        'pages' => [
            [
                'property' => 'commerce-browser', // tracked property UUID or uniquely-owned slug
                'origin' => 'https://shop.example',
                'path' => '/',
                'page_version' => 'home-v1',
            ],
        ],
        'snapshots' => [
            'disk' => env('SIGNALS_SNAPSHOT_DISK', 'local'),
            'queue' => 'signals-snapshots',
            'node_binary' => env('SIGNALS_SNAPSHOT_NODE_BINARY', 'node'),
            'renderer_path' => env('SIGNALS_SNAPSHOT_RENDERER_PATH'),
            'timeout_seconds' => 45, // valid range 5-60
            'max_bytes' => 8_388_608,
            'node_env' => [
                'PATH' => env('SIGNALS_SNAPSHOT_PATH', '/usr/local/bin:/usr/bin:/bin'),
                'HOME' => env('SIGNALS_SNAPSHOT_HOME', env('HOME')),
                'NODE_PATH' => env('SIGNALS_SNAPSHOT_NODE_PATH'),
                'PLAYWRIGHT_BROWSERS_PATH' => env('SIGNALS_SNAPSHOT_BROWSERS_PATH', env('PLAYWRIGHT_BROWSERS_PATH')),
            ],
        ],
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
        'strategy' => 'cookie', // 'cookie' | 'ephemeral_hash' | 'stateless'
        'ephemeral_rotation_hours' => 24, // 1..24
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
        'slug' => 'website',
        'name' => 'Website',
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
- optional first-party consent gate (`route_prefix`, `purposes`, `expiry_days` / `max_expiry_days`, `policy_url`, safe same-origin `return_url`, cookie `name_prefix`/`path`/`domain`/`secure`/`same_site`, optional `csp_nonce` string or closure, and localized `copy` overrides backed by `signals::consent.*`). Rebuild Laravel's route cache after changing `route_prefix` because it is bound at route registration.
- browser identifier strategy (`BrowserIdentifierStrategy`): `'cookie'` (default persistent `sig_vid`/`sig_sid` cookies), `'ephemeral_hash'` (cookieless HMAC rotated every `ephemeral_rotation_hours`, `1..24`), or `'stateless'` (no persistent visitor/session cookie). Invalid values fail closed to `'stateless'`. Using `'cookie'` alongside an `'anonymous'` analytics policy emits a warning in `PrivacyPostureRead`.
- optional first-party consent UI, engagement, visual heatmap, and performance observations

Visual heatmap configuration rules:

- `experience_recording` follows the resolved privacy policy: `'exempt'` (with `analytics` `'anonymous'` or `'exempt'`) enables consent-free heatmaps; `'required'` or `'disabled'`, or a narrowed, expired, or withdrawn grant, applies the live-grant requirements and fails closed. `browser_signals` GPC/DNT modes apply through the policy engine.
- `heatmaps.enabled` is opt-in; disabling it rejects new spatial observations, queries, and captures.
- `sampling_percent` is an integer from 1 to 100 (default 20). Sampling is deterministic per page view and event namespace `custom.engagement.heatmap`.
- `pages` is the authoritative registry of exact approved public routes. Each entry requires a tracked property UUID or slug that resolves uniquely across all owners (a slug shared by two owners fails closed), a trusted HTTPS storefront origin (HTTP is allowed only in local/testing environments), an exact normalized path, and a `page_version` matching `data-signals-heatmap-version`. The browser requires `window.location.origin` to match the entry origin and the server rejects browser observations whose HTTP `Origin`, scheme/host and raw `Host` do not match the approved origin. Encoded, traversal, query-bearing, fragment-bearing, external, authentication, account, checkout, payment, admin, consent, and other restricted routes fail closed. Wildcards are accepted only by reporting queries, never by the capture registry.
- The two closed spatial event definitions are `custom.engagement.heatmap.point` and `custom.engagement.heatmap.reach` (producer `signals`, source `browser`, category `engagement`). The entire `custom.engagement.heatmap` namespace is reserved; undeclared variants are rejected before the generic `custom.*` allowlist.
- `snapshots.disk` must be a private filesystem disk; `queue` defaults to `signals-snapshots`. `timeout_seconds` (renderer) valid range is 5–60 seconds (default 45); the job timeout is 75 seconds, the Horizon supervisor timeout 85 seconds, and Redis `retry_after` must be `>= 100` seconds, with attempts 3, backoff 30/120/600 seconds, and concurrency 1. `node_binary` and `renderer_path` locate the isolated Playwright/Chromium renderer; keep the default package renderer unless a verified host override is required.
- `snapshots.node_env` is the only retained Node snapshot renderer environment (`PATH`, `HOME`, `NODE_PATH`, `PLAYWRIGHT_BROWSERS_PATH`, each overridable via `SIGNALS_SNAPSHOT_PATH`/`SIGNALS_SNAPSHOT_HOME`/`SIGNALS_SNAPSHOT_NODE_PATH`/`SIGNALS_SNAPSHOT_BROWSERS_PATH` as shown above). The driver scrubs every inherited worker environment variable and supplies only these keys plus `LANG=C.UTF-8`; renderer secrets from the worker environment never leak to Node.
- Snapshot rendering is hardened: Chromium sandboxing is enabled; only `GET`/`HEAD` requests (same-origin `fetch`/XHR `GET`/`HEAD` except blocked first-party Signals/analytics/collect/tracker paths; `data:` URLs only for image/font/stylesheet), a host resolver pinning one validated public IP (`MAP * ~NOTFOUND`, bracketed IPv6) plus a localhost-only validated egress proxy tunneling only the approved host/standard port to that public IP, response-level `route.fetch({ maxRedirects: 0 })` rejection of every 3xx redirect through that same proxied path, immediate tracker exit when the snapshot flag is present, suppression of `data-enable-heatmaps` in the server renderer when the resolved `browser_signals` GPC/DNT policy denies `experience_recording` (the client gate applies only to heatmaps, not all analytics tracking, and follows the configured `gpc_mode`/`dnt_mode`), masks for `img`/`picture`/`svg`/`object`/`embed` with cleared `background-image` and form values/placeholders, transient-dialog removal before element bounds are collected, one shared preflight+subprocess deadline reserving time for PHP validation/publication within the 75s job budget, bounded 5s load / 3s font deadlines, and PNG MIME validation. See [Visual Heatmaps](09-visual-heatmaps.md).
- `snapshots.max_bytes` is bounded by 8 MiB; file dimensions and pixel area are validated again by PHP. Page snapshot files use owner-scoped immutable paths under `signals/page-snapshots/{snapshot}/{attempt}.png`.
- Snapshot retention uses `retention.days.page_snapshots` (default 90) with property/owner overrides. Run `signals:capture-page-snapshots` for deployment prewarm/refresh (it counts actual capture dispatches, so healthy snapshots cannot starve later entries, and skips rows pending deletion) and `signals:cleanup-page-snapshots` on a schedule for expired, deleted-property, terminal failed and superseded files; cleanup revalidates locked ready rows before orphan deletion.

Spatial properties are accepted only on the two declared heatmap events; sending them on unrelated events is rejected. Ordinary `custom.engagement.scroll` milestones retain only `depth_percent` and carry no spatial attribution.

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

`signals.retention.days` defaults to:

- `ip`: `30` (nullable integer `1..3650`; clears stored IP addresses separately from raw events)
- `geo`: `30` (nullable/integer `1..3650`; clears precise geolocation fields separately)
- `anonymize_raw`: `null` (nullable integer `1..3650`; when set, must be strictly less than `min(events, sessions)` and strips identifying fields from raw rows before hard deletion)
- `inbox_processed`: `7` (integer `1..3650`, must be less than or equal to `events`; applies only to `processed`/`discarded` inbox receipts — `quarantined` receipts keep the `events` horizon)
- `events`: `90`
- `page_snapshots`: `90` (page snapshot retention; see [Visual Heatmaps](09-visual-heatmaps.md))
- `identities`: `180`
- `sessions`: `180`
- `rollups`: `365`
- `logs`: `90`
- `deliveries`: `90`
- `consent_audit`: `1095` (append-only `signal_consent_events` retention)

Session replay storage is excluded and has no retention setting. Override an owner with `signals.retention.owners['<morph-type>:<id>']` and a property with its `settings.retention` map. Property values override owner values, which override the defaults. Values must be integer days in `1..3650` (with `null` allowed for `ip` and `anonymize_raw`).

Schedule `signals:prune` in the host's Laravel scheduler, for example `Schedule::command('signals:prune --max-seconds=300')->hourly()->withoutOverlapping();`. The command drains in bounded batches (batch size from `signals.retention.prune.batch_size`, default 1000, hard ceiling `signals.retention.prune.max_batch_size`, default 10000), round-robin across owner contexts and properties, until no eligible rows remain or the `--max-seconds` / `--max-batches` budget is exhausted (`has_more` in `--json` output). `--only=<stages>` restricts stages (consents, inbox, identities, geo, ip, consent_audit, anonymize, events, sessions, rollups, alerts, page_snapshots) and `--sleep-ms` pauses between batches (default `signals.retention.prune.sleep_ms`). IP and precise location fields are cleared on their own horizons, optional `anonymize_raw` strips identifying fields from raw rows before hard deletion, raw events are deleted before orphan sessions and identities, and `consent_audit` prunes aged `signal_consent_events` rows independently. Terminal alert deliveries are pruned before unreferenced logs. Active delivery work is preserved. Aggregate metrics have a separate retention window. No historical backfill is performed.

### Marketing consent narrowing

The ingestion pipeline records the names of marketing-classified custom properties that survived collection (not their values in a separate record). Deferred receipts retain those names across catalog changes; clients cannot supply the internal classification. When marketing consent is removed, the subject's retained events are scrubbed in bounded ID batches inside the property consent transaction. The scrub combines the recorded classification with the current catalog and recursive attribution-key removal, preserves unrelated analytics properties, and regenerates property types. Other subjects and properties are not modified. Previously generated property exports are invalidated by the existing consent lifecycle.

## Deployment and authorization

Rebuild Laravel's configuration and route caches when changing `signals.integrations.browser.consent.route_prefix` or `signals.http.analytics_middleware` (both are bound at route registration). Collect routes always apply Laravel's `EncryptCookies` middleware unconditionally. Hosts must explicitly grant the documented `signal-report.view`, `signal-report.export`, `signal-report.schedule` and delivery-channel abilities; installation alone does not authorize access. The canonical keys are the `AIArmada\Signals\Authorization\SignalPermission` enum cases, registered under the `Signals` group in `PermissionCatalog`; grant users the enum values and use the enum cases in host authorization checks. Reporting operations require an explicit `OwnerContext::withOwner(null, ...)` when no owner is resolved, including installations that disable owner scoping. This fail-closed reporting requirement prevents treating a missing owner as implicit authorization; browser consent follows its separate property-bound contract.
