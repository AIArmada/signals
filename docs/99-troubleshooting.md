---
title: Troubleshooting
---

# Troubleshooting

## No Events Are Ingested

- Confirm `write_key` belongs to an existing active `TrackedProperty` in the selected owner context.
- Confirm the effective privacy policy under `signals.features.privacy.purposes.*` allows collection: purposes set to `'required'` need a live property-scoped grant (and token or matching browser grant revision), `'anonymous'` or `'exempt'` permit collection without a grant unless suppressed by GPC/DNT or an explicit invalid credential, and `'disabled'` rejects collection unconditionally. Never issue a grant automatically to resolve missing telemetry.
- An explicit non-null `tracked_property.id` must be a valid UUID of the selected active property; malformed or unavailable IDs fail closed rather than falling back to another property.
- Confirm `signals.http.prefix` and `signals.http.middleware` match your app routing.
- Check request validation errors for required fields (`session_identifier`, `path`, `url` for page views).

## The tracker is not auto-injected into HTML responses

- Ensure `signals.integrations.browser.enabled` is `true`.
- Ensure `signals.integrations.browser.auto_inject` is `true`.
- Auto-injection only runs for successful `GET` HTML responses.
- If your HTML already contains a `data-signals-tracker` script tag, Signals will not inject a second copy.

## Tracker Script Loads But No Data

- Ensure script includes `data-write-key`.
- If you rendered the script manually, include `data-anonymous-id`, `data-session-id` and the current consent revision emitted by the host. The write key alone does not authorize observations.
- Confirm browser can reach `GET /api/signals/tracker.js`.
- Verify CSP rules allow loading script and posting to ingestion endpoint.

## Browser cookies never appear

- Ensure the `signals.browser` middleware ran for the request that rendered the page.
- If you disabled automatic middleware registration, attach `signals.browser` manually to your web routes or middleware group.
- Check identifier strategy and cookie settings under `signals.integrations.browser.identifiers.*` (`strategy = 'cookie'` is required for visitor/session cookies; `'ephemeral_hash'` and `'stateless'` intentionally omit persistent cookies). Check path/domain/secure/SameSite if serving across subdomains or HTTPS-only environments.

## Device / Browser Fields Stay Empty

- Ensure `signals.features.ua_parsing.enabled` is true.
- Confirm requests include a real `User-Agent` header.
- Check whether your app is explicitly sending blank device fields from the client, since client values take precedence over parsed values.

## Geolocation Never Captures

- Ensure `signals.features.geolocation.enabled` is true.
- Confirm the rendered tracker script includes `data-enable-geolocation="true"`.
- Verify the subject granted the separate `precise_location` purpose (or `precise_location` is configured as `exempt`) and the browser granted geolocation permission.
- Check `signals.features.privacy.policy_version` and `ConsentRead::reconsentRequired()` if existing browser grants stopped collecting after a policy bump.
- Inspect the **Privacy posture** section in Filament Data Health (or `PrivacyPostureRead::current()`) for fail-closed configuration errors, relaxed-mode warnings (`exempt`, `raw` IP, `min_cohort_size = 0`), and effective GPC/DNT overrides.
- Confirm `POST /api/signals/collect/geo` is reachable through the configured Signals HTTP prefix.

## Cloudflare IP / Country Headers Are Ignored

- `CF-Connecting-IP` and `CF-IPCountry` are honored only when the request arrives through a trusted proxy. Configure Laravel trusted proxies (`TrustProxies` middleware or `Request::setTrustedProxies()`) so the proxy addresses are trusted; otherwise the headers are ignored and the payload values (if any) are used.

## Reverse-Geocoded Fields Stay Null

- Ensure `signals.features.geolocation.reverse_geocode.enabled` is true.
- If `async` is enabled, confirm your queue worker is running so `ReverseGeocodeSessionJob` can complete.
- Check whether the session already has `reverse_geocoded_at`; resolved sessions are skipped on subsequent attempts.

## Revenue / Monetary Fields Are Hidden

- This is expected when `signals.features.monetary.enabled` is false.
- Event and outcome analytics continue to work; only revenue-focused UI and configuration paths are suppressed.

## Missing Commerce Integration Events

- Ensure related packages/events exist.
- Confirm integration toggles are enabled in `signals.integrations.*`. The affiliate lifecycle listeners (`listen_for_created`, `listen_for_program_joined`, `listen_for_fraud_detected`) are opt-in and default to `false`.
- Verify expected event names/categories in config if customized.
- Check exception reports for `CommerceSignalRecordingFailed`: the automatic listener reports recoverable recording failures with bounded context (`source_event_class`, `recorder_method`, `phase`, `integration`) instead of throwing, so a malformed source looks like a missing event. A `phase` of `mapping` means listener argument extraction failed; `recording` means the recorder or ingestion failed; `alert_evaluation` means the event was persisted but an immediate or deferred alert evaluation failed. Inside an outer transaction, callback-originated concurrency errors, lost connections, and deadlocks propagate instead of being reported — look at the dispatching caller for those — and so do transaction-control failures and disturbed transaction state in both branches: control-originated failures always propagate unreported, even without an outer transaction, so the no-outer report-and-skip path only applies to terminal callback-originated failures after the ingestor exhausts its bounded retries. A control-originated failure is marked even when the underlying error is recognized, but in the outer-transaction branch a marker with a recognized contention cause is unwrapped to that cause for host retry; only lost-connection and unrecognized control causes cross as the marker itself. A thrown failure whose context carries entry/exit transaction levels means recording observed a leaked level, vanished transaction, or replaced connection: the state change is thrown, never reported here — any original recording failure was already reported and is preserved as the cause — and the host reports what it catches. The retained previous chain is subject to the host application's exception-reporting redaction policy.
- Confirm the source integration’s configured property ID is valid and belongs to the source owner. Without an explicit ID, the normal selection requires exactly one active default-type property unless the integration explicitly provisions a default. Ambiguous properties are not substituted. Verify the live consent grant too. Lifecycle and fraud outputs resolve the property from the persisted affiliate row, so check the affiliate owner tuple.
- If an outer transaction rolls back, ingestion side effects roll back with it while already-reported recording failures stay reported.

## Metrics Not Updating

- Run aggregation command manually:

```bash
php artisan signals:aggregate-daily --days=2
```

- Ensure the scheduler is running `signals:process-inbox`, `signals:process-projections` and the retention commands; use `signals:health` to inspect lag, quarantined receipts and projection freshness. Reprocess an eligible quarantined receipt only with its original live consent revision. Do not rebuild finalized historical buckets from partially retained raw data.
- Daily metrics are stamped with the tracked property's reporting currency and only sum event revenue in that currency. Rows in another currency contribute zero instead of inflating the property total; fix the source events rather than converting the rollups.

## Trusted Revenue Rejected For A Foreign Currency

- A trusted event with a nonzero `revenue_minor` must use the tracked property's reporting currency. A mismatched `currency` throws `InvalidArgumentException` before identity, session, or event rows are written.
- Zero-value events and payloads without `currency` adopt the property currency, and stored codes are uppercased. There is no FX conversion or cross-currency fallback.

## Child Writes Fail With an Authorization Error

- `tracked_property_id` is immutable once persisted for identities, sessions, and events. Changing it on an existing row is rejected even for properties of the same owner.
- Referenced properties, sessions, and identities must exist. Events, sessions, and identities reject missing references, and events/sessions reject cross-property session/identity references, even when owner scoping is disabled.
- With `signals.owner.enabled`, every `tracked_property_id`, `signal_session_id`, `signal_identity_id`, and `signal_alert_log_id` is additionally ownership-validated on save. A foreign id is rejected.
- Wrap owner work in `OwnerContext::withOwner($owner, ...)` and global work in `OwnerContext::withOwner(null, ...)`. A missing owner is not the same as global access.

## The Same Idempotency Key Created Two Events

- This is expected when the key was submitted on both ingestion boundaries: browser and trusted keys live in separate namespaces scoped by `ingestion_source`.
- Retries within one boundary still deduplicate. Check the `ingestion_source` column on both rows to confirm which path each came from.

## Alert Rules Never Trigger

- Run dry-run processing:

```bash
php artisan signals:process-alerts --dry-run
```

- Check `is_active`, threshold values, and cooldown windows on `SignalAlertRule`.
- Revenue rules are currency-explicit. A property-scoped rule uses the property currency; a global revenue rule must set `event_filters.currency` and is rejected on save without it. Events with a missing or different currency never match; do not substitute a default reporting currency.
- If you expected alerts during ingest, confirm `signals.features.alerts.evaluate_on_ingest.enabled` is turned on. On-ingest alert effects run after the outermost transaction commits; if the outer transaction rolls back, no alert job or log escapes.
- Final delivery failures lock the delivery row inside a transaction and leave `sent` and `dead` rows terminal. Send success and transport-error completion use the same locked reread: a completion that arrives after a terminal transition, or after a newer claim took over, is dropped instead of regressing the row.
- Never mix `sent_at` and `dead_at` on one delivery: exactly one terminal timestamp is ever set. If both appear, investigate the violated delivery invariant; finalization is serialized under a row lock.

## Visual Heatmaps Are Empty or Rejected

- Confirm `signals.integrations.browser.heatmaps.enabled` is true and the current route is an exact entry in `heatmaps.pages` with a matching `data-signals-heatmap-version` marker in the page container. Browser requests also require the page `Origin` header, scheme/host and raw `Host` to match the approved origin, and slug property references must resolve uniquely across all owners; use the property UUID when owners share a slug.
- Behind a TLS-terminating reverse proxy or load balancer (nginx → Octane/FrankenPHP loopback, Cloudflare, ALB), configure Laravel trusted proxies for the proxy addresses and preserve the public `Host` header through the proxy (raw `HTTP_HOST` must still match the approved host; `X-Forwarded-Host` alone is not sufficient). Without trusted proxies the app sees `http://` and the origin check rejects every heatmap event with `invalid_event` although the browser used HTTPS; `OCTANE_HTTPS=true` does not replace trusted proxies. The batch log's `rejection_reasons` field names up to five unique failing checks from both request validation and batch acceptance (for example `Heatmap observation origin does not match the approved origin.`, geometry validation failures, or consent denial), while `invalid_event` receipts themselves intentionally carry no detail.
- Confirm the resolved privacy policy permits collection: `signals.features.privacy.purposes.experience_recording = 'exempt'` (with `analytics` `'anonymous'` or `'exempt'`) enables consent-free heatmaps, while a `'required'` purpose needs a live grant carrying both `analytics` and `experience_recording`; narrowed, expired or withdrawn grants and scrubbed observations fail closed whenever a live grant is required. Check `browser_signals` GPC/DNT modes, which can downgrade or hard-disable a purpose through the policy engine.
- Confirm `Sec-GPC: 1`, `DNT: 1`, `navigator.globalPrivacyControl` and `navigator.doNotTrack` are not suppressing collection in the browser or server.
- Confirm sampling did not exclude the view (deterministic default 20%), the page is not on an excluded/private/form target, and the per-view caps (100 points, 12 reach, 16 pending classifications) were not exceeded.
- Missing background statuses are expected until a snapshot is ready: `background_pending` while queued/capturing, `background_missing` when no approved snapshot exists, and `background_failed` after exhausted attempts. Request/retry requires `signal-report.heatmap.capture`; force refresh resets near-expiry snapshots.
- `version_mismatch` means the requested layout revision is not currently approved; historical versions are not merged. `outside_retention` means the whole requested property-local range is before the raw-pruning watermark.
- `suppressed` means the effective cohort floor `max(5, signals.reporting.privacy.min_cohort_size)` was not met for the whole result, a bin, an element, a scroll band or a complementary remainder. This heatmap floor is non-disableable: setting `min_cohort_size` to `0` disables generic-report suppression only and must not disable heatmap suppression. Small counts are withheld rather than shown as zero.
- `unsupported_segment` means the selected segment is not a compatible cohort-membership segment; generic event segments cannot be applied to spatial rows.

## Page Snapshot Capture Fails

- Verify the snapshot worker has Playwright and Chromium installed, the configured `node_binary`/`renderer_path` are executable, and the queue worker consumes `signals-snapshots` (Horizon concurrency 1, timeout 85 seconds).
- Verify the approved origin is public HTTPS (or local/test HTTP), resolves only to public IPv4/IPv6 addresses, has no credentials, query, fragment or nonstandard port, returns HTML containing the approved marker/version without a login/challenge screen, and serves every resource without a 3xx redirect (redirects are rejected per response through the pinned egress proxy).
- Verify the private disk is writable, `max_bytes` and PNG/document/pixel bounds are within limits, and approved page assets are same-origin and not blocked as third-party analytics, websocket or media requests. Renderer failures are classified by failure code; abandoned claims recover after the renderer timeout.
- Run `php artisan signals:cleanup-page-snapshots --limit=100` if deleting snapshots leave files or metadata behind. Cleanup deletes files before metadata, handles orphaned deleted-property rows, revalidates the locked ready row status/path before sweeping superseded attempt objects, retries terminal failed artifact deletion and leaves metadata retryable when physical deletion fails; `signals:prune` marks expired `page_snapshots` rows for it.
- If rendered pages show missing fonts or animations, install required fonts on the worker and use a deterministic snapshot presentation flag/host stylesheet for approved posters; rendering disables transitions/animations and removes transient dialogs.

## Running the Opt-In PostgreSQL Concurrency Tests

The `tests/src/Signals/Feature/Engine/` suite exercises real PostgreSQL locking (duplicate ingestion, identity/session races, alert commit boundaries, delivery finalization) with genuine multi-process races. It runs only when you point it at a disposable `sigeng_`-prefixed database; otherwise each test skips and names the missing variable. Coverage uses PostgreSQL read committed and repeatable read isolation.

```bash
export SIGNALS_ENGINE_PGSQL_DATABASE=sigeng_example
export SIGNALS_ENGINE_PGSQL_HOST=127.0.0.1
export SIGNALS_ENGINE_PGSQL_PORT=45432
export SIGNALS_ENGINE_PGSQL_USER=share_rewards_test

./vendor/bin/pest --parallel tests/src/Signals/Feature/Engine
```

> [!warning]
> Only `sigeng_`-prefixed database names are accepted, and the suite migrates whatever they point at. Never set this variable to an application or shared database.

Keep `app.timezone` at UTC and set the PostgreSQL session timezone in the connection config, not via process environment or runtime calls:

```php
// config/database.php
'pgsql' => [..., 'timezone' => 'UTC'],
```

Do not use `PGTZ` or `date_default_timezone_set()` for this. The engine suite asserts that the PostgreSQL connection session timezone is UTC.

When you already own an outer transaction around ingestion or identity work, deadlock retry belongs to that outer `DB::transaction(..., attempts: 5)`. Nested savepoints surface deadlocks to the outer level instead of retrying locally.
