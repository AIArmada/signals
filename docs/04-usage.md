---
title: Usage
---

# Usage

## Consent and subject lifecycle

Privacy policy evaluation is governed per purpose under `signals.features.privacy.purposes`:

- `analytics` (default `'required'`)
- `marketing` (default `'required'`)
- `identity_linkage` (default `'required'`)
- `precise_location` (default `'required'`)
- `experience_recording` (default `'required'`)

Each purpose accepts a `PurposePolicy` value: `'required'`, `'anonymous'` (valid only for `analytics`; other purposes fail closed to `'required'`), `'exempt'`, or `'disabled'`. By default, all five purposes require a live property-bound `SignalConsent` grant (`consent_basis = 'consent'`). Write keys and signatures are separate authentication controls, not consent.

When `analytics` is set to `'anonymous'`, or a purpose is set to `'exempt'`, collection is allowed without a `SignalConsent` grant (`consent_basis = 'anonymous'` or `'exempt'`, with `consent_id = null` and `consent_revision = null`). Explicit consent credentials (`consent_token`, `consent_revision`, query parameters, `signals.consent_token` request attribute, or non-null resolver token) never fall back to implicit policy and fail closed if invalid, expired, or revoked. Under GPC (`navigator.globalPrivacyControl` / `Sec-GPC`) or DNT (`DNT: 1`), `suppress_implicit` downgrades configured purposes from `anonymous`/`exempt` to `required` while honoring explicit grants, whereas `override_all` hard-disables them even with a grant.

Setting `signals.features.privacy.policy_version` stamps new grants with that version. When `policy_version` changes, existing grants are flagged by `ConsentRead::reconsentRequired($propertyId, $token)` until the user re-consents. Every grant, rejection, withdrawal, and subject erasure appends an immutable audit row to `signal_consent_events` (retained independently under `signals.retention.days.consent_audit`, default `1095` days).

> **warning**
> Relaxed settings (`anonymous`, `exempt`, `ip_tracking.mode = 'raw'`, `reporting.privacy.min_cohort_size = 0`) are explicit operator choices and never certify automatic legal compliance. No backward-compatibility aliases or historical backfills exist.

The host application owns the consent UI (or enables the built-in configurable gate), subject authentication, authorization and secure session storage. After an explicit user decision, call the owner-scoped actions (or `ConsentAdministration`) from authorized server code:

```php
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Api\ConsentDecisionContext;
use AIArmada\Signals\Features\Ingestion\Api\SignalPurpose;
use Carbon\CarbonImmutable;

$consent = app(ManageSignalConsent::class);
$context = new ConsentDecisionContext(
    policyVersion: config('signals.features.privacy.policy_version'),
    method: 'host_banner',
    locale: app()->getLocale(),
    legalBasis: 'consent',
);

$token = $consent->grant(
    $propertyId,
    $authenticatedOpaqueSubject,
    [SignalPurpose::Analytics],
    CarbonImmutable::now()->addDays(90),
    $context,
);
```

Analytics grants are never forced: callers may grant any subset of enabled non-analytics purposes (for example `['marketing']` alone) without granting `analytics`. The `ConsentRead` API exposes `policy(?string $propertyId = null)`, `revision(string $propertyId, ?string $token = null)`, `allows(string $propertyId, SignalPurpose|string $purpose = SignalPurpose::Analytics)`, `grantedPurposes(string $propertyId, ?string $token = null)`, and `reconsentRequired(string $propertyId, ?string $token = null)`.

The opaque subject identifier is resolved by the host, never accepted blindly from a client. Additional purposes are `identity_linkage`, `marketing`, `precise_location`, and `experience_recording`. Session replay is intentionally excluded. A grant rotates its bearer token; only the token hash and an HMAC of the subject are stored. Reject, withdraw and expire using the corresponding methods with the same property and subject. Keep the HMAC key stable; treat key rotation as a planned security operation.

For browser use, store the token in an authenticated host session and set the request attribute `signals.consent_token` in host middleware before Signals middleware, rendering and the collect routes (including the API routes). Alternatively bind a host implementation of `ConsentTokenResolver` that resolves the current property's token without creating grants. For explicit HTTP and asynchronous ingestion, supply the original grant's `consent_token` in the body, never the query string; never look up a newer grant on retry. Never log tokens, include them in URLs/analytics properties or send them to unrelated origins. Browser markup and identifiers follow the resolved policy and `signals.integrations.browser.identifiers.strategy` (`cookie`, `ephemeral_hash`, or `stateless`). The built-in tracker exposes `window.Signals.updateConsent(detail)` and `window.Signals.withdrawConsent()`, listens for `signals:consent-granted` / `signals:consent-withdrawn`, synchronizes across tabs via `BroadcastChannel` (`signals:consent:<writeKey>`) and `localStorage` ping fallback, and enforces client-side GPC rules matching `data-gpc-mode` and `data-gpc-suppressed-purposes`.

For authenticated subject access, anonymization, and deletion (including cross-property DSAR):

```php
use AIArmada\Signals\Features\Ingestion\Api\SubjectAdministration;

$subjects = app(SubjectAdministration::class);

$page = $subjects->export($propertyId, $authenticatedOpaqueSubject, 'events', after: null, limit: 100);
$auditPage = $subjects->export($propertyId, $authenticatedOpaqueSubject, 'consent_events', after: null, limit: 100);
$allProperties = $subjects->exportSubject($authenticatedOpaqueSubject, 'consent_events', after: null, limit: 100);

$subjects->anonymize($propertyId, $authenticatedOpaqueSubject, $context);
$subjects->anonymizeSubject($authenticatedOpaqueSubject, $context);

$subjects->delete($propertyId, $authenticatedOpaqueSubject, $context);
$subjects->deleteSubject($authenticatedOpaqueSubject, $context);
```

Export supports `events`, `sessions`, `identities`, `inbox`, and `consent_events`, with an opaque next-id cursor and bounded page size (1–1000). `anonymize` / `anonymizeSubject` tombstone the consent row, discard pending/quarantined inbox payloads, and scrub identifying fields while setting `consent_basis = 'anonymized'` so non-identifying historical rows can remain for aggregate reporting until retention expiry. `delete` / `deleteSubject` permanently delete raw subject telemetry across one or all accessible properties. Existing property-level rollups remain until their separate retention deadline; a pseudonymous revoked consent tombstone remains to prevent stale-token recreation. Schedule the pruning command described in configuration (`ip`, `geo`, `anonymize_raw`, `events`, `identities`, `sessions`, `rollups`, `logs`, `deliveries`, `consent_audit`).

## Ingestion Endpoints

Base path is `signals.http.prefix` (default `api/signals`).


### Durable batch ingestion

Use POST /api/signals/collect/browser-batch for browser observations and POST /api/signals/collect/server-batch for signed trusted outcomes. The latter requires the same timestamp and HMAC authentication as the single trusted outcome endpoint. Send JSON without any query parameters. Sign the exact JSON request bytes; use a fresh timestamp/signature for transport retries, but preserve each event's original idempotency key and consent grant. Browser events cannot contribute monetary outcomes.

Example browser body:

```json
{
  "write_key": "property-write-key",
  "events": [
    {
      "event_name": "page_view",
      "event_category": "page_view",
      "idempotency_key": "unique-client-event-1",
      "consent_token": "original-issued-token",
      "occurred_at": "2026-12-01T16:01:00Z",
      "path": "/pricing"
    }
  ]
}
```

The batch is limited to 100 events and 256 KiB by default (signals.ingestion.batch); individual event size, shape, source and shared ingress rate limits still apply. Each valid item is committed independently before acknowledgment. HTTP 202 returns indexed receipts: pending, processed, discarded, quarantined or rejected. A repeated key returns its original receipt or already recorded event with duplicate=true, not another contribution. Correct a rejected event before resubmission; use the same key after uncertain transport failure. Do not submit a newer consent token to revive an older observation. A grant change invalidates deferred items, including quarantined payloads. No raw bearer token, write key or signature is persisted in inbox JSON. For browser batches, `HttpRequestSessionMetadata` captures server-side UA/bot classification, trusted proxy `CF-IPCountry` (`country_source = 'cloudflare'`), and client IP treated according to `signals.features.ip_tracking.mode` (`drop`, `truncate`, `keyed_hash`, or `raw`) at HTTP ingress after raw payload validation, stripping client-supplied overrides (while preserving validated mobile SDK `os`/`device_type` fallbacks when server UA is generic and not a bot). Deferred workers persist those captured fields and never read a background worker's request IP, UA or authenticated identity.

Run the following commands from the Laravel scheduler or supervised workers:

```sh
php artisan signals:process-inbox --limit=100
php artisan signals:process-projections --limit=1000
php artisan signals:process-alerts
php artisan signals:health
```

Schedule inbox/projection passes frequently according to queue lag (for example, every second and every ten seconds respectively); run the scheduler continuously for sub-minute schedules. Multiple inbox processes may claim distinct rows using PostgreSQL SKIP LOCKED. Event, session/identity effects, projection work and processed receipt are transactional. A worker crash rolls back an incomplete item. Errors retry with bounded exponential delay; exhausted or invalid items enter quarantine. Inspect the failure code and correct the cause before explicitly requeueing an item with signals:process-inbox --retry=<receipt-uuid>; the original consent revision is revalidated. Revoked, expired or erased subjects cannot be revived. Schedule retention pruning separately; terminal receipts and quarantined payloads are subject to retention.

Projections are recomputed for affected UTC hours and property-local dates, including the original session-start bucket for late events. They are not sums of daily distinct identities. Acknowledged ingestion and projected reports have separate freshness: signals:health exposes pending counts, oldest backlog age, processing age, retained event counts, and last rollup refresh. Application logs emit batch acceptance/rejection/duplicate counts and latency without event values or credentials. The dashboard's existing 60-second owner cache can add up to 60 seconds of display delay. Keep the existing alert processor scheduled to evaluate rules even after a missed immediate wakeup. No historical migration backfill is required.

For controlled capacity evaluation, see [Scalable ingestion and capacity verification](06-scalable-ingestion.md).

### Identify

`POST /api/signals/collect/identify`

```json
{
  "write_key": "prop_write_key",
  "consent_token": "<issued-64-character-token>",
  "external_id": "user-123",
  "anonymous_id": "anon-abc",
  "email": "user@example.com",
  "traits": {
    "channel": "web"
  }
}
```

When `auth_tracking` is enabled and identity_linkage consent is active, the currently authenticated Laravel user is linked. Auth linkage is never accepted from the payload itself.

Traits pass through the same property allowlist and PII blocklist as event properties, so only allowlisted, non-blocked keys are persisted. Filtering is recursive: blocked keys are removed from nested maps and from maps inside lists even when their parent key is allowlisted, and traversal stops at 10 levels or 1000 nodes.

### Page View

`POST /api/signals/collect/pageview`

```json
{
  "write_key": "prop_write_key",
  "consent_token": "<issued-64-character-token>",
  "session_identifier": "sig_session_1",
  "path": "/pricing",
  "url": "https://example.com/pricing"
}
```

### Geolocation

`POST /api/signals/collect/geo`

```json
{
  "write_key": "prop_write_key",
  "consent_token": "<issued-64-character-token>",
  "session_identifier": "sig_session_1",
  "latitude": 3.139,
  "longitude": 101.6869,
  "accuracy": 25
}
```

This endpoint is intended for the browser tracker after the browser grants geolocation permission. When reverse geocoding is enabled, the session is enriched with resolved location fields without retaining raw provider payloads. Both geolocation collection and reverse geocoding are opt-in (`enabled: false`) and require active precise_location consent. Raw coordinates are never serialized into queued job payloads (`ReverseGeocodeSessionJob` carries only the session ID), and database locks are never held across outbound HTTP calls. The authorization linearization point for external coordinate disclosure is the commit of Phase 1's brief locked check (`TrackedProperty` → `SignalConsent` → `SignalSession` `FOR SHARE`), executed immediately before each external provider call: any revocation committed or holding the consent lock before that point blocks external disclosure. An asynchronous revocation committing in the narrow window after Phase 1 commits (before or during the outbound HTTP request) cannot recall the external request; Phase 3's locked revalidation guarantees the returned address is discarded with zero unauthorized persistence.

Synchronous reverse geocoding (`reverse_geocode.async: false`) runs outside any transaction. When coordinates are captured inside an outer Laravel transaction, the synchronous job is deferred via `afterCommit` and runs only after the outermost physical commit; if the outer transaction rolls back, the deferred job is discarded and zero provider calls occur. Unmanaged raw PDO transactions are never observable by Laravel's transaction manager, so capture inside one fails closed: no asynchronous job is dispatched and no synchronous job runs. Direct `SignalLocationResolverPipeline::run()` calls inside any active transaction (Laravel or raw PDO) likewise fail closed with zero provider calls. Revocations committed before Phase 1's physical commit prevent dispatch; revocations after it prevent persistence and every subsequent provider call, but cannot recall an already-dispatched request.

Device, browser, OS, bot, country, and IP (treated according to `signals.features.ip_tracking.mode`) fields are captured server-side on public browser endpoints (`browser-batch`, `browser-event`, and `pageview`) after raw payload validation. Client-supplied override values are stripped to prevent spoofing; trusted proxy `CF-IPCountry` headers (excluding `XX` and `T1`) record `country_source = 'cloudflare'`, and validated mobile SDK (`client_origin = 'mobile'`) `os`/`device_type` values act only as fallbacks when server UA parsing leaves them null for non-bot traffic. Programmatic trusted callers may still pass explicit sanitized device/country attributes.

### Browser Event

`POST /api/signals/collect/browser-event`

```json
{
  "write_key": "prop_write_key",
  "consent_token": "<issued-64-character-token>",
  "event_name": "product.viewed",
  "event_category": "interaction",
  "session_identifier": "sig_session_1",
  "properties": {
    "item_name": "Example product"
  }
}
```

The browser route is deliberately non-financial. It enforces a configurable event allowlist, bounded payload size/depth/key counts, and rate limiting by write key plus client address. Revenue, currency, order/conversion/transaction identifiers, and source event IDs are rejected. Browser revenue is always recorded as `0` in the property currency. Retries may pass an optional client `idempotency_key`; repeated submissions with the same key return the original event instead of duplicating it. `Origin`, `Referer`, and the page URL are domain-policy signals only; they are not authentication.

Idempotency keys live in per-boundary namespaces. Every event stores an `ingestion_source` of `browser` or `trusted`, derived from the ingestion path (never from browser input), and the uniqueness scope is `(tracked_property_id, ingestion_source, idempotency_key)`. The same raw key submitted on both the browser route and the trusted route (or trusted recorders) therefore creates two distinct events, while retries within one boundary keep deduplicating. Deduplication is checked before identity and session writes, so retries do not create new side effects.

Collect limits live in `signals.ingestion.browser` (full table in `03-configuration.md`): the five public routes (`identify`, `browser-batch`, `browser-event`, `pageview`, `geo`) share the named `throttle:signals-collect` limiter plus per-actor (`actor_rate_limit_per_minute`, 240), per-IP ceiling (`ip_ceiling_per_minute`, 15000), and per-property (`property_rate_limit_per_minute`, 30000) checks, payload caps (`max_bytes` 32768, `max_depth` 4, `max_keys` 64), and the `event_allowlist`.

### Trusted Server Outcome

`POST /api/signals/collect/server-outcome`

Server outcomes require `X-Signals-Timestamp` and `X-Signals-Signature` headers. The signature is lowercase hexadecimal HMAC-SHA256 over `{timestamp}.{raw-json-body}` using `SIGNALS_INGESTION_SECRET` (the env var behind `signals.ingestion.trusted.secret`). Prefixing the signature with `sha256=` is supported. Timestamps outside the configured replay window and repeated signatures are rejected. Both trusted endpoints reject query parameters and non-JSON input before authentication; existing body-size bounds apply before signature hashing and replay reservation.

```json
{
  "write_key": "prop_write_key",
  "consent_token": "<issued-64-character-token>",
  "event_name": "order.paid",
  "event_category": "conversion",
  "idempotency_key": "order-paid-1001",
  "transaction_id": "txn-1001",
  "revenue_minor": 14900,
  "currency": "MYR",
  "properties": {
    "order_reference": "ORD-1001"
  }
}
```

`transaction_id` optionally records the caller's transaction identifier and, when supplied, is stored in the event properties as `transaction_id` and as the source event ID; non-monetary events may omit it. `revenue_minor` optionally records gross receipts in integer minor units and defaults to zero. `refunded_minor` optionally records refund amounts separately on trusted outcomes and defaults to zero. Browser ingestion cannot supply any of these amounts. The trusted ingestion boundary accepts a PHP integer or a base-10 integer string (an optional sign and surrounding whitespace are allowed); negative values clamp to zero, while decimal, scientific, float, boolean, other non-integer representations, and values above `PHP_INT_MAX` are rejected before any cast. The HTTP trusted endpoints report those invalid amounts with validation errors (`422` on single outcomes and `invalid_event` receipts in batches); programmatic ingestion throws `InvalidArgumentException`. A trusted event can only record revenue in the tracked property's reporting currency: a nonzero amount with a `currency` that differs from the property currency is rejected before any identity, session, or event row is written. A zero-value event, or an omitted `currency` (including non-monetary trusted events), adopts the property currency, and stored codes are uppercased. There is no FX conversion.

## Campaign Attribution

Signals supports campaign-style attribution on page views, sessions, and events using common marketing fields:

- `utm_source`
- `utm_medium`
- `utm_campaign`
- `utm_content`
- `utm_term`
- `source`
- `medium`
- `campaign`
- `content`
- `term`
- `referrer`

With marketing consent, the browser tracker captures approved `utm_*` values and the referrer's origin. URL query strings and fragments are not stored. These values are persisted into Signals data so you can group traffic by channel, campaign, creative, or source.

### Recommended URL patterns

- **Google Ads**: `https://example.com/pricing?utm_source=google&utm_medium=cpc&utm_campaign=brand_search`
- **Social ads**: `https://example.com/offer?utm_source=facebook&utm_medium=paid_social&utm_campaign=ramadan_sale&utm_content=carousel_a`
- **Email**: `https://example.com/update?utm_source=newsletter&utm_medium=email&utm_campaign=may_launch`
- **WhatsApp share**: `https://example.com/deal?utm_source=whatsapp&utm_medium=share&utm_campaign=group_forward`

### Attribution guidance

- Prefer `utm_*` values for anything you control, because they are explicit and consistent.
- Treat `referrer` as a fallback signal only; it is often missing or stripped on messaging apps, short links, and some browser flows.
- Use a redirect or short-link service if you need to track WhatsApp or offline QR-code traffic reliably.
- Keep naming conventions stable so reporting can roll up traffic correctly over time.

### Manual event tracking

Trusted server outcomes may include attribution fields in their signed payload so the event remains associated with the originating campaign. Browser events remain non-financial regardless of the configured property allowlist.

## Browser Tracker

Signals serves the tracker script from:

`GET /api/signals/tracker.js`

The script sends automatic page-view payloads and tracks SPA navigation via `pushState`, `replaceState`, and `popstate`. The injected script URL carries a content version query string (`?v=<hash>`), allowing `GET /api/signals/tracker.js` to return a stable SHA-256 `ETag`, `304` conditional responses, and public immutable caching for matching versions while personalized HTML responses remain `private, no-store`. Consent withdrawal immediately disables click and interaction handling, detaches scroll and engagement observers, stops the heartbeat timer, and clears queued events.

### Automatic browser integration

When `signals.integrations.browser.enabled` is `true`, Signals can bootstrap browser tracking for you:

- `signals.browser` middleware resolves or creates `sig_vid` and `sig_sid`
- the middleware queues those cookies onto the response
- successful `GET` HTML responses can receive an injected tracker tag automatically when `signals.integrations.browser.auto_inject` is `true`
- auto-injection skips binary/streamed responses and will not double-inject if you rendered `@signalsTracker(...)` manually

If you keep `auto_register_middleware = true`, the middleware is appended to the configured group automatically.

Application code that needs the resolved context can inject `AIArmada\Signals\Support\Http\SignalsBrowserContextManager` and pass its explicit request to `current()` or `resolveOrCreate()`. The manager never substitutes a different container request, so a request you supply is the request it reads and persists to.

### Explicit tracker rendering

If you want to place the tracker yourself, use the Blade directive:

```blade
@signalsTracker([
  'enableGeolocation' => true,
  'properties' => [
    'page_type' => 'pricing',
  ],
])
```

Supported overrides include:

- `enableGeolocation`
- `externalId`
- `email`
- `properties`

When Growth is installed and an experiment context is active, the renderer also includes the current experiment attribution in `data-page-properties` automatically.

Integrations can add page properties without replacing the renderer. Implement `AIArmada\Signals\Features\Browser\Api\BrowserPagePropertyContributor` and register the instance on `AIArmada\Signals\Features\Browser\Queries\BrowserPagePropertyRegistry` (resolved through `BrowserPageProperties`). Contributors are merged in registration order; Growth registers its contributor only while `growth.integrations.signals.enabled` is on.

### Manual script-tag requirements

If you bypass `@signalsTracker` and render the script tag manually, make sure it includes:

- `data-write-key`
- `data-anonymous-id`
- `data-session-id`

The built-in renderer and auto-injection flow populate those for you.

### What the browser tracker does

The tracker:

- sends an identify payload once per browser session when an external id is present
- records an initial page view immediately
- records additional page views on SPA navigation events
- optionally captures browser geolocation after a short delay when enabled
- posts to the configured page-view, identify, and geo endpoints

### Interaction rules

When `signals.integrations.browser.interaction_tracking.enabled` is `true`, the rendered tracker payload also includes active `SignalInteractionRule` definitions for the current tracked property.

- active rules are filtered to the current owner / explicit global context when owner mode is enabled
- rules scoped to a tracked property are included for that tracked property, alongside global rules with no tracked property set
- selector-less rules are omitted by default unless `include_rules_without_selector` is enabled
- `media` trigger rules are still included without a selector so the tracker can observe media events

### Inline attribute tracking

When `signals.integrations.browser.interaction_tracking.inline_attributes.enabled` is `true` (default), the tracker automatically observes `data-signal-*` attributes on HTML elements without needing any `SignalInteractionRule` database records.

Add a tracking attribute directly to any element in your Blade templates:

```blade
{{-- Click tracking --}}
<button data-signal-event="checkout.started"
        data-signal-category="checkout">
    Start Checkout
</button>

{{-- Form submit tracking --}}
<form data-signal-submit-event="search.submitted"
      data-signal-category="search">
    ...
</form>

{{-- Input change tracking --}}
<select data-signal-change-event="filter.changed"
        data-signal-category="discovery">
    <option value="recent">Recent</option>
</select>

{{-- With custom properties --}}
<a href="/events"
   data-signal-event="navigation.feature_clicked"
   data-signal-props='{"feature":"popular_events"}'>
    Popular Events
</a>
```

**Supported attributes:**

| Attribute | Applies to | Description |
|---|---|---|
| `data-signal-event` | any element | Event name fired on click |
| `data-signal-submit-event` | `<form>` | Event name fired on form submit |
| `data-signal-change-event` | `<input>`, `<select>`, `<textarea>` | Event name fired on value change |
| `data-signal-category` | any | Event category (defaults to first segment of event name) |
| `data-signal-component` | any | Component identifier |
| `data-signal-control` | any | Control name (falls back to `name` or `id`) |
| `data-signal-label` | any | Explicit non-sensitive element label |
| `data-signal-entity-type` | any | Entity type (e.g., `event`, `institution`) |
| `data-signal-entity-id` | any | Entity identifier |
| `data-signal-props` | any | JSON object of additional properties to merge |

**Property metadata included automatically:**

- `surface` — from `data-page-properties` (or `"public"`)
- `page` — current pathname
- `client_origin` — `"web"`
- `client_origin_source` — `"browser_tracker"`
- `client_platform` — detected OS (`ios`, `android`, `macos`, `windows`, `linux`, `web`)
- `client_family` — `"mobile"`, `"desktop"`, or `"web"`
- `client_transport` — `"web"`
- `component` — from `data-signal-component` (or nearest ancestor)
- `control` — from `data-signal-control`, `name`, or `id`
- `label` — explicit non-sensitive `data-signal-label`
- `entity_type` — from `data-signal-entity-type`
- `entity_id` — from `data-signal-entity-id`
- `href` — on `<a>` elements (origin and pathname only)

Change events may include `field_name` and `field_type`, but never input values. Rule-based interactions include `interaction_rule_id`, `interaction_rule_slug`, `interaction_rule_name`, `interaction_trigger_type`, `interaction_selector`, `element_tag`, `element_id`, `element_class`, `element_href`, `action`, `accordion_state`, `media_current_time`, and `media_duration`. These tracker-owned metadata keys are included in the default `signals.features.privacy.properties.allowlist`; custom keys supplied via `data-signal-props` remain allowlist-gated and are still subject to recursive PII filtering, value redaction (`block_emails`, `block_secrets`, `extra_blocked_value_patterns`), `extra_blocked_keys`/`extra_blocked_patterns`, `max_depth`/`max_nodes`, and URL/path sanitization. Set `trusted_enforce_allowlist` to `true` to also enforce the top-level allowlist on trusted server events.

## Server-Side Event Recording

Use `CommerceSignalsRecorder` for direct recording from app/domain events.

```php
use AIArmada\Signals\Features\Ingestion\Actions\CommerceSignalsRecorder;

$recorder = app(CommerceSignalsRecorder::class);

$recorder->recordOrderPaid($order, $transactionId, $gateway, $amount, $paymentOccurredAt);
$recorder->recordOrderRefunded($order, $refundId, $amount, $refundOccurredAt, $reason);
$recorder->recordCheckoutCompleted($checkout);
$recorder->recordAffiliateAttributed($attribution);
$recorder->recordAffiliateConversionRecorded($conversion);
$recorder->recordAffiliateCreated($affiliateLifecycleReference);
$recorder->recordAffiliateProgramJoined($programJoinReference);
$recorder->recordAffiliateFraudSignalDetected($fraudSignalReference);
$recorder->recordLinkClicked($link, $click);
```

The `signals.recording.events.*` toggles let you disable selected built-in recorder outputs without removing the surrounding integration. Keys are literal dotted event names (`checkout.started`, `checkout.completed`, `order.paid`, `order.refunded`); set a key to `false` to suppress that transition.

> **warning**
> Recognized revenue semantics changed. Built-in order revenue is recorded by `order.paid` using the actual paid amount from the order event; the full order total stays in the `order_total_minor` property and the actual payment amount stays in the `paid_amount_minor` property. `checkout.started` and `checkout.completed` keep the cart/order value in the `total_minor` property but record `revenue_minor: 0`, so abandoned checkouts no longer inflate revenue. `order.refunded` uses the `refund` event category, not `conversion`, and records `revenue_minor: 0` with the refunded amount in the canonical `refunded_minor` column; affiliate conversions record `revenue_minor: 0` with `value_minor` / `commission_minor` properties; cart snapshot events record `revenue_minor: 0` with `cart_total_minor`. Explicit signed trusted outcomes (`server-outcome`) can still record revenue directly. Revenue remains scoped to the property's reporting currency: a trusted nonzero amount in a different currency is rejected rather than converted. There is no currency conversion, no net-revenue backfill, and no legacy fallback: update any dashboards or alerts that summed checkout or refund `revenue_minor`.

All built-in commerce recorders (`CartSignalRecorder`, `FilamentCartSignalRecorder`, `CheckoutSignalRecorder`, `OrderSignalRecorder`, `VoucherSignalRecorder`, `AffiliateSignalRecorder`, `AffiliateNetworkSignalRecorder`, `LinkSignalRecorder`, and domain lifecycle producers) commit a durable `signal_inbox` receipt through `AcceptSignalInbox` inside the source database transaction on the shared default PostgreSQL connection. Business transactions never write `signal_events`, `signal_sessions`, `signal_identities`, or `signal_projection_work` synchronously. If the outer commerce transaction rolls back, the inbox receipt rolls back with it; when it commits, `signals:process-inbox` and `signals:process-projections` materialize events, identities/sessions, and rollups asynchronously while revalidating the recorded consent revision. Consent-denied recording produces no receipt and no observation.

Checkout observations require the original `created_at` or `completed_at`, never a later update timestamp. Link click observations require persisted source models, an unchanged matching link reference and owner tuple, and the original click occurrence timestamp. Invalid or incomplete source records are rejected before analytics persistence. Automatic link analytics subscribe to `LinkClickRecorded` inside the click and counter transaction, not `LinkClicked`, and commit the inbox receipt on the shared default PostgreSQL connection; existing affiliate/network consumers of `LinkClicked` retain the original publication timing. Separate database connections are rejected; recoverable optional telemetry failures follow the existing savepoint contract.

Order payment and refund analytics subscribe to `OrderPaymentRecorded` and `OrderRefundRecorded`, emitted inside the authoritative source transaction. On the shared default PostgreSQL connection, the accepted inbox receipt commits atomically with the payment or refund, and workers materialize the event and projection work asynchronously. The existing `OrderPaid` and `OrderRefunded` events remain after-commit business notifications; Signals does not subscribe to them or replay them. This preserves invoice, fulfillment and notification behavior without a second outbox or stored consent tokens. A denied grant produces no receipt or observation; recoverable optional recording failures are reported and isolated by the existing savepoint contract, not represented as accepted telemetry. Separate source connections are rejected by this automatic recording path rather than claiming cross-database atomicity. Transaction-control failures still propagate as documented below.

Built-in recorders emit stable idempotency keys for one-time lifecycle transitions so listener retries do not duplicate them: checkout keys derive from the session id plus transition (`started` / `completed`); `order.paid` keys are `order-paid:` plus a SHA-256 hash of the JSON-encoded `[order id, gateway, transaction id]` tuple (all required, no timestamp fallback); `order.refunded` keys are `order-refunded:` plus a SHA-256 hash of the JSON-encoded `[order id, refund id]` tuple (required, no amount/reason/date fallback). Hashing keeps keys within the 255-character column for max-length gateway and transaction ids and avoids delimiter collisions; the raw transaction or refund id stays in `source_event_id` and the event properties. Affiliate conversion and link click keys derive from their stable source ids, as do the opt-in affiliate lifecycle outputs (`affiliate-created:`, `affiliate-program-joined:`, and `affiliate-fraud-detected:` plus the affiliate, membership, or fraud signal id). Cart and voucher interactions use producer-generated occurrence IDs; repeated delivery deduplicates without collapsing distinct interactions. Affiliate attribution uses the canonical attribution ID. Affiliate-network offers, applications and conversions resolve the persisted source and merchant site owner before recording; creation and conversion keys use source IDs, updates and submissions use event occurrence IDs, and approval uses the application and approval timestamp. Network conversion telemetry carries zero recognized revenue, because order payment/refund sources own financial totals.

Disabled commerce recordings are no-ops at the public recorder boundary: `order.paid` and `order.refunded` return `null` before reading mandatory source attributes or resolving a tracked property when their `signals.recording.events.*` toggle is `false`.

Field mapping lives in per-source recorders (`AIArmada\Signals\Features\Ingestion\Actions\Recorders\CartSignalRecorder`, `CheckoutSignalRecorder`, `OrderSignalRecorder`, `FilamentCartSignalRecorder`, `VoucherSignalRecorder`, `AffiliateSignalRecorder`, `AffiliateNetworkSignalRecorder`, `LinkSignalRecorder`); `CommerceSignalsRecorder` stays the stable dispatcher. Direct recorder calls are the strict surface and fail loud — `SignalRecorderSupport::requiredModelInt()` and friends throw `InvalidArgumentException` on missing fields. The automatic event listener (`RecordCommerceSignal`) is lenient instead: a recoverable recording failure is reported once as `CommerceSignalRecordingFailed` with bounded diagnostic context and dispatch continues. Inside an outer database transaction the attempt runs in a nested savepoint so a recoverable failure rolls back only its own writes; the savepoint itself is not a recovery guarantee — begin, savepoint, commit, and rollback machinery failures at recording-owned boundaries are marked as transaction-control failures and propagate unreported from both listener branches, because matching bookkeeping cannot make an infrastructure failure recoverable, and a failed rollback can mask the failure beneath it. The listener's own savepoint machinery is not marked: its begin and rollback failures propagate raw, and a failed listener rollback masks the recording failure beneath it. Provenance decides, not recognition: a control-originated failure is marked even when it is a recognized concurrency error or lost connection, while the identical failure raised by the recording callback itself stays callback-originated. Callback-originated concurrency errors, lost connections, and Laravel-generated `DeadlockException` wrappers (unwrapped to the recognized root failure so string-SQLSTATE errors keep their retry classification at the host boundary) propagate from the outer-transaction branch so enclosing transactions can retry or fail honestly; without an outer transaction there is no host recovery to preserve, so the ingestor first exhausts its bounded retries and terminal callback-originated failures are then reported and skipped. Control-originated failures are the exemption: they propagate unreported in both branches, and in the outer-transaction branch a marker whose control cause is recognized contention is unwrapped to that cause so the host keeps its retry classification — lost-connection and unrecognized control causes cross as the marker itself, since they carry no host retry meaning. Before returning normally or swallowing any failure, the listener verifies the connection transaction state is exactly as found (same nesting level, same server-side transaction presence, same underlying connection object — the entry PDO is retained for the whole attempt and compared by instance, so object-ID reuse cannot hide a replacement); a leaked level, vanished transaction, or replaced connection is thrown instead of swallowed, with the original failure preserved as the cause. The retained previous chain is subject to the host application's exception-reporting redaction policy. Alert evaluation is guarded the same way: a failing evaluation is reported and the persisted event plus later commit callbacks are unaffected. Browser ingestion stays lenient: `IngestSignalEvent` (`trusted: false`) defaults missing fields and forces `revenue_minor` and `refunded_minor` to `0`.

> **warning**
> Automatic-listener failure behavior changed. A malformed trusted source dispatched as a domain event no longer throws to the caller; it is reported and skipped. Callers that require synchronous validation must invoke the strict recorder (`CommerceSignalsRecorder`) explicitly instead of relying on listener exceptions.

### Direct application ingestion

Use the public `SignalIngestion` API when an application-owned producer needs to write one event without going through the commerce recorders. Resolve the tracked property ID and its live subject consent grant first. The application must register its event definition and obtain the consent token through its authorized host flow. Pass the same payload shape the ingestion endpoints accept:

```php
use AIArmada\Signals\Features\Ingestion\Api\SignalIngestion;

$event = app(SignalIngestion::class)->handle(
    trackedPropertyId: $trackedProperty->getKey(),
    payload: [
        'consent_token' => $activeConsentToken,
        'event_name' => 'share.committed_share',
        'event_category' => 'shares',
        'source_event_id' => 'committed-share:'.$touchpoint->getKey(),
        'idempotency_key' => 'committed-share:'.$touchpoint->getKey(),
        'occurred_at' => $touchedAt->toIso8601String(),
        'properties' => ['channel' => $channel],
    ],
    trusted: true,
);

$event->id;
$event->idempotencyKey;
```

The API resolves the property inside the current owner scope and rejects inactive properties and missing or invalid event names. When owner scoping is enabled, a global property requires an explicit `OwnerContext::withOwner(null, ...)` around the call; a property owned by another owner throws `AuthorizationException`. `trusted: true` records revenue and idempotency fields. `trusted: false` enforces the browser event-name allowlist, structural payload limits and forbidden financial fields, applies the configured property allowlist, and forces revenue to zero. Application-owned endpoints must still enforce authentication, request byte limits and rate limits before invoking the API.

## Feature boundaries and recording semantics

Application producers use the public `SignalIngestion` and `TrustedSignalAcceptance` APIs; do not call internal ingestion, identity or session actions directly. Commerce revenue comes from authoritative order payment and refund events, not checkout completion or browser telemetry. Built-in Cashier success/failure, affiliate conversion and affiliate-network events are behavioural observations only. They intentionally add no recognized gross or refunded revenue, even when the gateway is used without Orders. Standalone payment hosts that need monetary analytics must emit an independently authorized trusted financial outcome with a stable source ID and ensure that the same payment is not also recognized by Orders. Affiliate payouts are not gross receipts. No automatic standalone Cashier or affiliate payout revenue is claimed.

- Idempotency keys are scoped to property and ingestion source. An existing receipt or event must belong to the same consent grant. Deferred receipts retain the original consent revision; withdrawal, expiration and revision changes prevent processing.
- Identity linking uses the host-authorized `IdentityLinkAdministration` API described above. Ordinary ingestion cannot establish an external association already claimed under another grant. Explicit host-authorized linking can associate independent consent grants with one account reference without sharing observation identities. Revocation or narrowing retires only that grant's identifiers and does not move historical events to a new subject.
- Session identity and attribution are grant-scoped. Session end time and exit path do not regress on backdated events. Active duration is accumulated through idempotent events; engaged sessions are not converted back to bounces by a late event.
- Optional alert evaluation follows committed ingestion. An outer business transaction must own transaction retry policy; failed or rolled-back source transactions must not emit committed revenue.

Use the operational commands below for aggregation and alert evaluation.

## Aggregation and Alerting

### Aggregate Metrics

```bash
php artisan signals:aggregate-daily --days=7
php artisan signals:aggregate-daily --date=2026-03-10
php artisan signals:aggregate-daily --from=2026-03-01 --to=2026-03-10
```

Daily metrics store a `currency` alongside `revenue_minor` (gross receipts) and `refunded_minor` (refunds) and are stamped with the tracked property's reporting currency. Rollups only sum event revenue whose currency matches the property currency; defensively, rows with a mismatched currency contribute zero instead of being merged into the property total. Single-date and batch aggregation follow the same rule.

### Process Alert Rules

```bash
php artisan signals:process-alerts
php artisan signals:process-alerts --rule=<alert-rule-id>
php artisan signals:process-alerts --dry-run
```

### Account switching and anonymous identity collisions

Anonymous identifiers are unique within a tracked property and consent grant. Concurrent observations converge on the same identity. An already claimed anonymous identifier cannot be reassigned to another external account or authenticated user; the ingestion transaction fails closed. At logout or account switch, the host must rotate anonymous and session identifiers and issue the appropriate consent context before sending new observations. Explicit cross-device alias linking is not implicit in this collision guard.

### Browser transport and engagement

The injected tracker uses the durable `/collect/browser-batch` endpoint for page views, interactions and manual `window.Signals.track(name, properties)` calls. It uses a bounded memory queue with stable per-event idempotency keys, receipt-aware retries, a five-minute expiry, and a maximum of six attempts. Acknowledged or terminally rejected events are removed; unknown or failed receipts retry with bounded exponential delay. Consent withdrawal clears queued data and aborts active requests. Identification and separately consented geolocation retain their purpose-specific endpoints. A pagehide flush is best effort, not a guarantee of delivery after the page is destroyed. The host can disable automatic active-time and scroll tracking via `signals.integrations.browser.engagement.enabled`. Opt into navigation-level TTFB, FCP, LCP, CLS, bounded INP estimates, DOM-content-loaded/load timing and sanitized error-kind observations with `signals.integrations.browser.performance.enabled`. See [Event Explorer](07-event-explorer.md) for metric definitions, supported observations and release breakdowns. No error messages, stacks or form values are captured.

### Privacy-preserving engagement instrumentation

When engagement is enabled, mark impressions with `data-signal-impression="product-card"`, forms with `data-signal-form="registration"`, media with `data-signal-media="intro"`, and noninteractive friction targets with `data-signal-friction="diagram"`. Use stable developer-defined identifiers (1–64 ASCII letters, digits, dots, underscores or hyphens), never user IDs or text. Impressions fire once per page when at least half visible; media emits 25/50/75/100% milestones. Form focus on an enabled field (`input`, `select`, `textarea`, or an ARIA form control, excluding buttons, hidden/disabled controls and non-field elements such as links or status messages) marks start, submission marks an attempt, navigation/pagehide marks unsubmitted forms abandoned, and the host calls `Signals.formCompleted('registration')` only after confirmed success; submitting without prior field focus emits start before submit. `Signals.search(resultCount)` records the count and a separate zero-result event, never the query. Scroll milestones emit one `custom.engagement.scroll` event;. Outbound and download events contain no destination URL or filename. A click already tracked by a `data-signal-event` attribute or matching click interaction rule suppresses the generic `custom.engagement.outbound` event; add `data-signal-ignore-outbound` to an anchor or ancestor to opt out explicitly without suppressing inline events, visual heatmaps or `custom.engagement.download`. Plain cross-origin links still emit `custom.engagement.outbound`. Friction events are opt-in estimates: three clicks within a second on the same marked noninteractive element indicate rage clicking; a click with no observed DOM/navigation change after 500ms indicates a potential dead click. They are not proof of frustration. Private regions marked `data-signal-private`, contenteditable regions and password inputs are excluded. No field values, DOM text, click coordinates, screenshots or replay are collected by this engagement module. Consent withdrawal immediately disconnects its observers and discards pending observations.

### Visual heatmaps

Visual heatmaps are an explicit opt-in extension of the browser tracker. Enable `signals.integrations.browser.heatmaps.enabled`, approve exact public paths/origins/layout versions in `signals.integrations.browser.heatmaps.pages` (use UUIDs when a slug is shared by multiple owners), and configure the resolved privacy policy for `experience_recording` (with `analytics` eligibility): `signals.features.privacy.purposes.experience_recording = 'exempt'` (and `analytics` `'anonymous'` or `'exempt'`) enables consent-free heatmaps, while `'required'` or `'disabled'` — or a narrowed, expired, or withdrawn grant — applies the live-grant requirements and fails closed. The tracker installs spatial listeners only when all gates pass: tracking enabled, heatmaps enabled, approved page marker, route/version and exact `window.location.origin` match, resolved-policy authorization for `experience_recording`, and the configured `browser_signals` Global Privacy Control / Do Not Track modes permit the purpose. The server also rejects browser-signalled requests the resolved policy suppresses, and browser observation requests whose `Origin`, scheme/host or raw `Host` do not match the approved origin, and revalidates the page and privacy policy at acceptance, in worker consent context, and at query time.

Page instrumentation:

- Mark the approved page container with `data-signals-heatmap-version="home-v1"`. The value is the layout revision captured by the snapshot; changing layout requires a new revision and approved registry entry. Historical versions are not merged.
- Mark stable interactive targets with authored `data-signal-heatmap-id="hero-explore-collection"` (1–64 letters, digits, dots, underscores, hyphens; numeric-only identifiers are normalized as strings across validation and queries). Never derive keys from text, selectors, element IDs, URLs or values.
- Forms, inputs, textareas, selects, options, contenteditable regions, iframes, canvas, video, audio, dialogs, `[data-signal-private]` and `[data-signal-block]` are excluded from markers, click attribution and screenshots. Authentication, account, checkout, payment, admin, consent and unapproved routes are never captured.
- Clicks send `custom.engagement.heatmap.point` with page/viewport/document geometry, scroll position, basis-point document coordinates (`x_bp`, `y_bp` 0–10000), a random UUID v4 `view_id` per page view, optional element key and element-relative basis points, and independent `rage`/`dead` flags. Rage marks the third eligible click within 1000ms and 30 CSS px on the same target with a one-second per-target cooldown; dead is a bounded 500ms response heuristic cancelled by navigation, focus, target removal, relevant DOM mutation or dialogs. Pending classifications are capped at 16 and points at 100 per view. The DOM is never serialized.
- Scroll reach sends `custom.engagement.heatmap.reach` after layout stabilization, on each 10 percentage-point increase, and as a final unsent maximum on navigation, visibility loss or pagehide. The tracker retains the highest observed reach geometry per view, so scrolling back up or navigating to a shorter page still flushes the original view's highest observation. Reach is capped at 12 events per view; the server deduplicates the maximum per actor, view, path, version and viewport.
- Sampling is deterministic at 20% by default with the reserved `custom.engagement.heatmap` namespace. Geometry is CSS pixels at DPR 1; viewport buckets are canonical mobile 390×844, tablet 820×1180, desktop 1440×900 and wide 1920×1080. Server validation rejects malformed or impossible geometry and page routes outside the approved registry.
- State resets on SPA/Livewire navigation, page restore, layout-version change and teardown. Withdrawal cancels timers, listeners and pending classifications and clears queued tracker events. GPC/DNT suppresses collection client and server side.

Ordinary engagement scroll milestones remain `custom.engagement.scroll` with only `depth_percent` (25/50/75/100). Spatial heatmap events are stored with event rows and consent references only: they do not create or mutate sessions, identities, projections, durations or alerts, and generic analytics, dashboards, exports, schedules, alerts, generic subject export/inbox payloads and subject timelines exclude them; subject erasure still deletes them and skips spatial-only projection rebuild work. Use `HeatmapRead` or the Filament Heatmaps page; see [Visual Heatmaps](09-visual-heatmaps.md).

### React Native / Expo lifecycle integration

Import `createMobileSignals` and `attachMobileLifecycle` from the verified `@aiarmada/signals` package using your app's TypeScript bundler. Supply a host-issued active consent token and revision, opaque anonymous/session identifiers, HTTPS endpoint, build/version, cryptographic identifier generator, and an encrypted queue store with capacity for up to 200 bounded observations (use an encrypted database or encrypted file store, not a single small keychain item). The HTTPS endpoint host must match the tracked property domain when one is configured. The native SDK supplies the endpoint origin as an HTTP `Origin` header for the same domain-policy check used by browser ingestion; this is not authentication and does not replace consent. The adapter accepts React Native `AppState` directly; pass an error handler and detach it on teardown. Call `install()` only when your host determines a first install, and `launch()` on cold launch; use `screen`, `deepLink`, `pushOpened` and `error` with stable developer-authored categories, never literal URLs, notification content, stack traces, account IDs or device identifiers. `network` accepts coarse network type only. Supply an `online` function backed by your host network state and call `flush()` on reconnection; offline polling does not consume retry attempts. Sessions rotate after 30 minutes of inactivity by default. Host code must detach the adapter, await `revoke()` (including storage deletion), and issue a new consent/identity context before account switch or logout; only one client per property may own the local queue at a time. A restored queue must match both anonymous subject and consent revision. Generic `track` accepts only custom nonreserved names, explicitly configured safe primitive properties and bounded marker strings. The generated `SignalsClientEvents` declarations describe the browser-source event catalog. `SignalsMobileClientEvents` is a separate projection of closed, nonreserved custom events whose required properties are representable by native `track`; unsupported optional properties are omitted. Hosts still supply the explicit safe property allowlist and obey the 16-property and marker bounds. Mobile metadata is validated separately from closed feature properties, is attached by the SDK, and need not be repeated in a feature declaration. Never put sensitive values into those properties. The host retains responsibility for platform-specific lifecycle, installation detection, consent and network-state wiring; the JavaScript runtime tests are not native Android/iOS certification.

#### Native Expo adapter

For Expo native builds, import `createExpoSignals` from `@aiarmada/signals/expo`. Install the optional native dependencies with `npx expo install expo-sqlite expo-secure-store expo-crypto expo-application expo-network`. Enable the SQLCipher config plugin `["expo-sqlite", {"useSQLCipher": true}]` and configure `expo.autolinking.android.buildFromSource` and `expo.autolinking.ios.buildFromSource` in package.json to include `expo-sqlite`. Rebuild the native application; Expo Go is not sufficient. The adapter rejects a build without SQLCipher rather than storing plaintext. Each property has its own encrypted SQLite database and a random 256-bit key in device secure storage. The queue stores per-event rows in `signals_queue_items`; this is a clean breaking cutover from the deprecated single-row `signals_queue` blob table, which is dropped on database open with no backfill and discards previously pending rows. The SQLCipher connection retains `secure_delete = ON` and `journal_mode = DELETE` (not WAL), and `clear()` compacts with `DELETE` followed by `VACUUM`. Only the bounded queue is persisted, never the consent token. Native application metadata, cryptographic event identifiers, AppState and network reconnection are wired automatically; the host supplies the active consent and identity context. Use `suspend()` to stop local collection while preserving pending events and `revoke()` for withdrawal; withdraw before switching accounts. Do not suspend as a substitute for revoking consent. If withdrawal fails, retry before releasing the client. A failed native database close can be retried; `discardExpoSignals` serializes retirement and persistent deletion before another lease is admitted, including a previously suspended connection, and deletes both the encrypted database file through `SQLite.deleteDatabaseAsync()` and the SecureStore key through `SecureStore.deleteItemAsync()`.

The native runtime workflow builds actual Android and iOS applications with SQLCipher, verifies that an unkeyed connection cannot read the queue, terminates and relaunches the app, checks stable receipt keys, account isolation, native background/foreground observations, and queue deletion on withdrawal. The fixture uses simulated ingestion acknowledgements and a real isolated two-origin HTTP redirect probe. The redirect probe verifies both origins are reachable, a synthetic ambient cookie is seeded, the original 301/302/303/307/308 requests arrive without cookie headers, and the target receives no redirected request. Platforms that do not retain cookies also satisfy the no-cookie requirement. Backend durability is tested separately.

### Optional source lifecycle observations

Explicit opt-in integrations now cover product creation, promotion creation, inventory receipt, shipment delivery, referral qualification, communication delivery, bookmarks, feedback submission, event registration creation, ticket issuance, Cashier payment success/failure and Growth experiment creation. These observations use the existing trusted consent-aware listener and a stable source-event digest; none adds conversion or monetary value, avoiding overlap with order revenue. No recipient details, QR codes, feedback content or payment metadata are stored. Source ownership must be explicit (referrals derive it from the program; Cashier requires a billable owner tuple); events that cannot establish ownership or resolve an unambiguous property are not recorded. Delivery, bookmark and feedback observations carry the original persisted transition timestamp; bookmark reactivation carries a new source occurrence identifier, while redelivery of the same event deduplicates. Cashier success/failure records the original dispatch observation time (not gateway settlement time), preserves it across serialization, and hashes the structured gateway/payment identifier tuple. Growth uses the exact experiment property. Existing after-commit events preserve their source lifecycle; optional nonfinancial observations are best effort after process interruption, not a durable source outbox. Authoritative order payment/refund and link click observations use the source transaction on the same database connection; Signals does not create a redundant producer outbox. The separate accepted-ingestion inbox remains the durable boundary for client delivery. Rewards program-version publication is also supported as a source-owned, nonmonetary observation.

## First-party browser consent preferences

Enable `signals.integrations.browser.consent.enabled` alongside browser tracking when the host needs a configurable first-party preference gate. Link to `route('signals.consent.show')` from the site's privacy settings. The route prefix defaults to `signals/privacy` and is configurable via `signals.integrations.browser.consent.route_prefix` (rebuild route caches after changing it). The form requires an explicit choice, uses Laravel's `web` middleware, throttling (`throttle:30,1`), and CSRF protection, and supports a hybrid baseline notice when `analytics` is configured as `anonymous` or `exempt` alongside optional purpose toggles. It grants analytics only (90 days by default via `expiry_days`). Denying before a grant creates no subject. Withdrawal revokes the grant, discards pending data, and expires the consent cookie. No marketing, account linkage, precise location, or experience-recording purpose is granted automatically unless toggled; visual heatmaps follow the resolved `experience_recording` policy — `'exempt'` (with `analytics` `'anonymous'` or `'exempt'`) enables consent-free heatmaps, otherwise a live experience-recording grant is required (see [Visual Heatmaps](09-visual-heatmaps.md)). Grant expiry is independent of the configured telemetry retention policy.

The POST contract (`route('signals.consent.update')`) requires:

- `action`: `'accept_all'`, `'reject_all'`, or `'save'`
- `purposes[]`: optional distinct list of purposes allowed by `signals.integrations.browser.consent.purposes` (filtered against hard-disabled purposes)

When `action` is `'accept_all'`, all offered purposes are granted; `'reject_all'` withdraws any existing grant and forgets the cookie; `'save'` grants the exact checked `purposes[]` (or withdraws if none are checked). Grants expire after `signals.integrations.browser.consent.expiry_days` (default `90`, capped by `max_expiry_days` default `365`, hard ceiling `730`). Denying before a grant creates no subject. Each submission flashes a sanitized `signals_consent_sync` payload containing `{writeKey, action, consentRevision, purposes}` rendered with optional `csp_nonce` so the browser broadcasts updates across tabs via `BroadcastChannel` and `localStorage` ping fallback.

The five browser collect routes always apply Laravel's `EncryptCookies` middleware unconditionally. Keep the property-specific cookies (`<cookie.name_prefix><property UUID without hyphens>`, default prefix `signals_consent_`) encrypted; configure `path`, `domain`, `secure`, and `same_site` under `signals.integrations.browser.consent.cookie`. Separate cookies preserve independent preferences when multiple tracked properties share one host. Configure `policy_url`, safe same-origin `return_url`, localized `copy` overrides (`signals::consent.*` in `resources/lang/en/consent.php`), or a custom Blade view via `signals.integrations.browser.consent.view`. Tenant-scoped hosts must establish the authorized owner context before using the form.

### Explicit source property selection

Set `signals.integrations.<source>.tracked_property.id` to the intended property UUID when more than one property is available or an explicit source binding is required. Checkout, orders, cart, vouchers, affiliates, affiliate network, links and opted-in lifecycle sources use their own integration key. A configured ID that is missing, inactive, the wrong type or owned by another owner never falls back to another property. Browser selection supports its configured slug; source auto-create slugs describe new default properties, not explicit ID bindings. A trusted model source must carry its persisted owner tuple (including an explicit null/null global tuple). Consent must authorize the selected property independently.

Native Expo wrapper initialization is serialized per property, and replacing a wrapper automatically retires its previous lifecycle/network subscriptions and database connection. The native fixture also checks real application version/build/platform metadata and wrapper account replacement/withdrawal with a deliberately unavailable simulated HTTP endpoint. Android provisioning and boot are separate bounded steps; runner startup errors remain failures rather than skipped runtime tests.

### Host-authorized cross-platform identity

Use `AIArmada\Signals\Features\Ingestion\Api\IdentityLinkAdministration` from authenticated server-side host code before the new installation collects telemetry. The host must verify the account, the opaque consent subject and ownership of the installation; never expose a generic client-controlled linking route. Pass the active property, host-resolved subject, current Signals consent token, stable opaque account reference and installation's anonymous ID to `link()`. The action verifies the exact subject/token/property tuple and the separate identity-linkage purpose under the canonical consent lock, then uses the same identity resolver as event ingestion. Both browser and mobile can subsequently send only their own anonymous IDs; within the same consent subject they resolve to the same identity without putting account identifiers into native telemetry or client storage. Separate consent grants may be associated with the same account reference only through explicit host-authorized linking; they retain distinct identities and sessions. Ordinary ingestion cannot establish an association already claimed by another grant. No cross-grant identity merge or historical reassignment occurs. Revocation or narrowing identity linkage clears the previous claim; a subsequent authorized grant does not inherit the previous identity. Only the explicit host-authorized link operation can merge an independently observed, still-anonymous installation into an existing account identity within the same property and live consent grant. It retains the account identity, original event/session IDs, occurrence times and amounts; reassigns retained event/session references atomically; preserves the earliest/latest observation and bounded anonymous aliases; invalidates exports; and requests the existing projection worker to rebuild affected open reporting buckets. Closed/pruned reporting windows remain frozen. Conflicting account claims, authenticated or profiled source identities, unrelated grants, and alias overflow fail closed. Ordinary event ingestion never merges two established identities. This is a live authorized identity operation, not a deployment backfill. On account switch or logout, revoke the old grant, clear local queues and identifiers, and obtain a new explicit grant for the next context. A host must not share a bearer grant across unrelated subjects or expose it in markup/logs.

### Affiliate acquisition and conversion identity

`affiliate.attributed` represents a canonical attribution record, not each refresh or touch of that record. Repeated delivery deduplicates by the attribution ID. Individual clicks remain link-click observations; do not infer click counts from attribution counts. Affiliate conversion observations deduplicate by conversion ID and carry zero recognized revenue; financial revenue remains owned by the order payment and refund source.

### Host-managed native consent

`ConsentAdministration::withdraw($propertyId, $subject)` returns whether an existing grant was changed. Missing, already-withdrawn, explicitly rejected and explicitly expired subjects are no-ops under the property lock. Invalid subjects are rejected even if the owner has no tracked properties. Explicit rejection remains a distinct decision. `ConsentRead::revision($propertyId, $token)` reads the active grant revision for an explicit token without changing request attributes. Invalid, expired, withdrawn or out-of-property tokens return null. Hosts must authorize the subject and serialize consent renewal with their own session revocation.

Expo automatically classifies iPads as `ipados` and tablets. Set `observeNetwork: true` to record changes to coarse network categories only (no SSID, addresses or connection identifiers). Offline disconnects are classified as `unknown`, never as another connection type. The default does not emit network observations. Install, launch, screen and deep-link events remain explicit host calls, since SDK initialization is not proof of an installation or cold start.
