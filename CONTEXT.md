---
title: Signals Context
package: signals
status: current
surface: analytics
family: analytics-and-events
keywords:
  - analytics
  - event-tracking
  - funnel
  - session
  - alert
---

# Signals Context

## Snapshot
- Composer: `aiarmada/signals`
- Role: Privacy-first behavioural analytics: ingestion, sessions, rollups, goals, alerts, reports.
- Triggers: analytics, event-tracking, funnel, session, alert
- Search first: `src/Features, src/Support, src/Platform, config, docs`
- Related: `filament-signals`, `growth`, `cart`, `checkout`, `orders`, `affiliates`, `links`
- Paired: `filament-signals` (Filament admin adapter)

## Read next
1. `docs/01-overview.md`
2. `docs/03-configuration.md`
3. `docs/04-usage.md`
4. `docs/99-troubleshooting.md`
5. `../filament-signals/CONTEXT.md` when the change crosses UI/domain
6. `docs/02-installation.md` when setup or publishing changes are involved

## Guardrails
- Owns models, actions, services, events, calculations, and persistence rules.
- If admin UI changes too, audit `filament-signals`.
- Update `docs/*.md` in the same pass when public behavior or config changes.

## Decide fast
- Use when: Tracking or reporting behaviour.
- Skip when: Experiments — see growth; admin UI — see filament-signals.
- Owner/security: Owner-scoped + CrossTenantQuery.

## Key surfaces
- Models: `SavedSignalReport`, `SignalPageSnapshot`, `SignalAlertDelivery`, `SignalAlertLog`, `SignalAlertRule`, `SignalConsent`, `SignalConsentEvent`, `SignalDailyActor`, `SignalDailyMetric`, `SignalDashboard`, `SignalEvent`, `SignalGoal`, `SignalHourlyActor`, `SignalHourlyMetric`, `SignalIdentity`, `SignalInbox`, `SignalInteractionRule`, `SignalProjectionWork`, `SignalReportExport`, `SignalReportExportArtifact`, `SignalReportSchedule`, `SignalSegment`, `SignalSession`, `TrackedProperty`
- Feature boundaries: `Features/Ingestion`, `Features/Reporting`, `Features/Alerts`, `Features/Browser`. Use each feature's `Api` for cross-feature calls; mutations belong in `Actions`.
- Privacy policy & posture APIs: `Contracts/PrivacyPolicyResolver`, `Contracts/PrivacyEvaluationContext`, `Contracts/ResolvedPrivacyPolicy`, `Features/Ingestion/Api/{SignalPurpose,PurposePolicy,BrowserSignalMode,IpTreatmentMode,BrowserIdentifierStrategy,CohortSuppressionScope,ConsentBasis,ConsentDecisionContext,ConsentRead,ConsentAdministration,SubjectAdministration,PrivacyPosture,PrivacyPostureRead}`, `Support/ReportingPrivacy`, `Support/RetentionPolicy`, `Features/Browser/Support/BrowserConsentConfig`.
- Config `signals.php`: `database` (23 tables including `consent_events`), `defaults`, `cookie`, `owner`, `features` (including `ip_tracking.{mode,ipv4_prefix_bits,ipv6_prefix_bits,hash_rotation_days}`, `privacy.{policy_version,purposes,browser_signals,properties}`), `retention` (`days.{ip,geo,anonymize_raw,inbox_processed,events,identities,sessions,rollups,logs,deliveries,consent_audit}`, `prune.{batch_size,max_batch_size,max_seconds,sleep_ms}`), `recording`, `reporting` (including `privacy.{min_cohort_size,suppression_scope}`, `projections.{batch_limit,max_limit,actor_batch_size,max_seconds}`), `ingestion` (including `batch.{max_events,max_bytes,chunk_size,worker_limit,max_worker_limit,max_seconds,max_attempts}`), `integrations` (including `browser.consent`, `browser.identifiers.{strategy,ephemeral_rotation_hours,...}`), `http`.
- Browser/native SDK: `resources/js`; shared consent (`updateConsent`/`withdrawConsent`, `BroadcastChannel`, GPC), batching, retry and mobile adapters; `resources/lang/en/consent.php` localized consent gate copy. Durable inbox and projection workers: Ingestion and Reporting console entry points. Report-export files are tracked by durable `signal_report_export_artifacts` rows allocated at claim time and physically deleted only by the cross-owner `signals:cleanup-report-export-artifacts` worker; no filesystem orphan sweeping remains. Subject lifecycle (`export`/`exportSubject`, `anonymize`/`anonymizeSubject`, `delete`/`deleteSubject`) and trusted identity linking: Ingestion. Generic queries, schedules, exports and dashboards: Reporting and Ingestion APIs.

## Docs map
- Start: `01-overview` → `03-configuration` → `04-usage` → `99-troubleshooting`
- Deep dives: `05-reporting-and-alerts.md`, `06-scalable-ingestion.md`, `07-event-explorer.md`, `08-native-client-platform-design.md`, `09-visual-heatmaps.md`
- Visual heatmaps: `HeatmapRead`, `PageSnapshotRead`, `PageSnapshotAdministration`, `Heatmaps` page in `filament-signals`; snapshots use private owner-scoped storage, `signals-snapshots` queue and bounded cleanup. Generic analytics/Explorer exclude `custom.engagement.heatmap.point` and `custom.engagement.heatmap.reach`; do not add generic heatmap dimensions or point exports.
