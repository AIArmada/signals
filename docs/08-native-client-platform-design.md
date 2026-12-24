# Native Signals client platform — proposed design

Status: proposed; implementation and release evidence required. Consumer motivating case: [Ilmu360 #31](https://github.com/AIArmada/ilmu360/pull/31). Scope is generic Signals capabilities, not application policy.

## Invariants

- One canonical browser/native batch ingestion protocol, durable receipts and inbox; no duplicate endpoints, transport, legacy adapter, compatibility alias or backfill.
- Authentication, navigation and explicit purpose decisions belong to the host. Neither client metadata nor an authenticated account implies consent.
- All consent, identity, property, owner and revision checks remain fail-closed. Use native Laravel transactions, models and contracts. No changes merely to appease static analysis.
- Any necessary schema change must edit the owning base migration, follow the repository table sequence and use clean-schema tests. Prefer no schema changes when possible; no transition migrations.
- Do not introduce dependencies on Ilmu360, its identifiers, or Expo into the core transport.

## Workstreams and acceptance

### S1 — Versioned SDK distribution

Source: `packages/signals/resources/js/{mobile,expo,transport}.ts` and private package.json. Define one publishable package identity and immutable release version tied to the Commerce source. Export portable core and separate Expo entrypoints; include compiled ESM and declarations, explicit Expo/React Native peer requirements, and a SQLCipher setup contract. The browser entrypoint and native adapter must use the same transport implementation. Test a packed artifact imported from an independent consumer (not workspace-only resolution), bundle/type checks and actual device build. No publishing credentials or release channel assumed: verify registry authority before publishing. Pin artifacts to immutable source/version and integrity.

### S2 — Consent and context lifecycle

Source: ConsentAdministration, ConsentRead, ManageSignalConsent, mobile.ts, expo.ts. Preserve explicit no-create, idempotent withdrawal (`withdraw($propertyId, $subject, $context)` and cross-property `withdrawSubject($subject, $context)`), returning a meaningful outcome without revealing another owner's subject existence; lookup and change occur under the same native lock/transaction with append-only audit rows in `signal_consent_events`. No empty withdrawal records for unconsented sessions. Preserve withdrawal scrubbing, pending receipt discard, export invalidation and stale proof fencing. Keep the browser consent gate semantics (`action=accept_all|reject_all|save` + `purposes[]`, configurable `purposes`, `expiry_days`/`max_expiry_days`, and `policy_version` re-consent) coherent; distinguish an explicit rejection/withdrawal decision from logout cleanup where no grant exists.

Expose a public grant descriptor or token-based revision read so hosts do not need to mutate request attributes just to read the revision. Add generic SDK context retirement/switch coordination: stop admission and delivery, fence in-flight sends server-side, clear encrypted queue, await successful server withdrawal, rotate IDs and initialize a new instance only after a new explicit grant. Host supplies authorized callbacks; never automatically grant consent or store bearer credentials in telemetry payloads. On offline/failure, keep old instance disabled and retry only withdrawal; do not resume collection or silently switch context.

Tests: nonexistent/repeated withdrawal, owner/property isolation, concurrent grant/withdraw/process, expiry and stale revision, queue persistence failure, process death/restart, offline withdrawal, concurrent instance creation and no old-context replay. Include bearer/logout ordering in downstream, not in generic PHP auth policy.

### S3 — Independently consented account/device identity

Source: IdentityLinkAdministration, LinkSignalIdentity, CrossTenantQuery::assertExternalIdentityAvailable and consent-scoped identity/session models. Use the external account reference as an association key, not as the observation identity. Uniqueness is property + consent + external reference; observation IDs and sessions remain grant-local. Only explicit host-authorized linking may establish an association already held by another grant. Ordinary ingestion cannot claim a reference on another grant unless its own association already exists. Durable ingestion indexes external references by consent. Withdrawal, expiry and identity-purpose transitions retire the previous anonymous/session identifiers without reassigning historical observations. The owning identities base migration defines the scoped constraint. Multiple independently authorized devices may associate with one account, but every association and observation remains governed by its own active grant, purpose and property/owner. Explicit host proof and identity_linkage permission are mandatory. Do not relax the existing uniqueness/ownership check without a complete replacement invariant. Define stable reference normalization, locking, authorization, unlinking, re-linking, withdrawal/expiry, projection invalidation and reporting/export behavior before changing persistence. Retain analytics-only as the default.

Tests: two devices for one account, two accounts on one device, forged reference, cross-tenant claim, duplicate/concurrent linking, one-device withdrawal without revoking the other, historical revoked observations never reattached, export/cache invalidation, native PostgreSQL race tests. Any schema redesign stays in owning base migrations.

### S4 — Canonical feature event registration and SDK types

Source: EventCatalog and ingestion property policy. Provide a package-owned public registration boundary for exact event names, producer, permitted sources, typed properties, requiredness and sensitivity; reject conflicting declarations deterministically. Resolve configuration and runtime registration consistently under config cache, queue workers and long-lived processes. Define explicit closed-schema policy for fully declared events, reject undeclared fields there (including trusted paths), and complete canonical declarations rather than silently breaking sparse built-in schemas. Maintain generic reserved transport metadata separately from event-owned properties. Generate SDK types from the same catalog or an immutable schema artifact; public clients can never claim trusted business outcomes. Host definitions stay in host features; no duplicate schema registry.

Tests: duplicate/conflicting definitions, types/requiredness/unknown keys, source spoofing, sensitivity stripping with receipt processing, config-cache/worker parity, deterministic generation, browser/native SDK contract tests.

### S5 — Native lifecycle observability and Filament

Keep current encrypted storage, app-state and network reconnect behavior. Add optional generic installation/launch/network/deep-link hooks and iPadOS classification only where Expo/native APIs can prove the semantics; distinguish install, cold start, foreground and reconnection. Deep-link values are safe route identifiers, not raw sensitive URLs. Never collect device identifiers or pre-consent activity. Normalize dimensions consistently across browser/native; retain native Filament Signals explorer, dashboards, data health, exports and reporting, with explicit platform/dimension coverage if missing.

The native encrypted queue uses per-event rows in `signals_queue_items` (`id`, `revision`, `anonymous_id`, `payload`, `attempts`, `expires_at`, `created_at`) ordered by `(created_at, id)`. This is a clean breaking storage cutover from the deprecated single-row `signals_queue` blob table: the obsolete table is dropped on database open, there is no legacy adapter or backfill, and existing pending rows in the deprecated table are discarded upon upgrading. The connection retains `secure_delete = ON` and `journal_mode = DELETE` (not WAL), clears with `DELETE` followed by `VACUUM`, and serializes single-item inserts, targeted attempt updates and targeted deletes without full-queue rewrites. `discardExpoSignals()` revokes the active lease, clears and vacuums the queue, closes the SQLite handle, deletes the encrypted database file through `SQLite.deleteDatabaseAsync()`, and deletes the SecureStore encryption key through `SecureStore.deleteItemAsync()`, leaving no database or key residue.

Tests: simulator and real-device iOS/Android, iPadOS classification, cold/warm lifecycle, permission withdrawal and no sensitive payloads. Verify dashboards, funnels, event/session counts and exports from actual durable SDK receipts, not synthetic screenshots.

## Delivery order

S1 + S2 first (distribution and safe lifecycle); S4 second (host adoption); S3 follows a reviewed privacy/identity design; S5 completes runtime and reporting coverage. Each workstream requires implementation, tests and exact-head CI. Do not publish or merge on this proposal alone.

## Consumer contract

Ilmu360 #31 removes the custom collector while retaining its host consent adapter. A separate stacked Ilmu360 PR will adopt the new public APIs after the upstream revision is verified. Repin all Commerce packages consistently using the actual release commit; regenerate the Composer lock and verify source integrity. Real mobile application source and device build access are explicit downstream prerequisites. No copied SDK, temporary ingestion path, backfill or automatic identity linkage.
