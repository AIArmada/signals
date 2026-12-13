<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Alerts\Api\PruneAlertHistory;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Api\InvalidatePropertyExports;
use AIArmada\Signals\Features\Reporting\Api\PruneRollups;
use AIArmada\Signals\Support\ProjectionWindow;
use AIArmada\Signals\Support\RetentionPolicy;
use Carbon\CarbonImmutable;

final readonly class PruneSignalTelemetry
{
    public function __construct(
        private PruneRollups $rollups,
        private PruneAlertHistory $alerts,
        private InvalidatePropertyExports $exports,
    ) {}

    public function run(int $limit = 500): int
    {
        $limit = max(1, min(1000, $limit));
        $now = CarbonImmutable::now();
        $count = 0;

        foreach (TrackedProperty::query()->forOwner()->lazyById(100) as $property) {
            $count += $this->pruneProperty($property, $now, $limit);
        }

        $owner = OwnerContext::resolve();

        return $count + $this->alerts->prune(null, $now->subDays(RetentionPolicy::days('logs', $owner?->getMorphClass(), $owner === null ? null : (string) $owner->getKey())), $now->subDays(RetentionPolicy::days('deliveries', $owner?->getMorphClass(), $owner === null ? null : (string) $owner->getKey())), $limit);
    }

    private function pruneProperty(TrackedProperty $property, CarbonImmutable $now, int $limit): int
    {
        $cutoff = fn (string $kind): CarbonImmutable => $now->subDays(RetentionPolicy::days($kind, $property->owner_type, $property->owner_id, $property->settings));

        $count = $property->getConnection()->transaction(function () use ($property, $cutoff, $limit, $now): int {
            $locked = TrackedProperty::query()->forOwner()->whereKey($property->id)->lockForUpdate()->firstOrFail();
            $events = SignalEvent::query()->forOwner()->where('tracked_property_id', $property->id);
            $sessions = SignalSession::query()->forOwner()->where('tracked_property_id', $property->id);
            $identities = SignalIdentity::query()->forOwner()->where('tracked_property_id', $property->id);
            $consents = SignalConsent::query()->forOwner()->where('tracked_property_id', $property->id)
                ->where('status', 'granted')->where('expires_at', '<=', $now);
            $ids = (clone $consents)->orderBy('id')->limit($limit)->lockForUpdate()->pluck('id');
            SignalInbox::query()->forOwner()->where('tracked_property_id', $property->id)->whereIn('consent_id', $ids)->whereIn('status', ['pending', 'quarantined'])->update([
                'status' => 'discarded', 'payload' => null, 'failure_code' => 'consent_expired', 'processed_at' => $now,
            ]);
            $count = $consents->whereIn('id', $ids)->update(['status' => 'expired', 'token_hash' => null, 'purposes' => '[]', 'decided_at' => $now]);

            if ($count > 0) {
                $this->exports->invalidate($locked->id);
            }

            $stale = SignalInbox::query()->forOwner()->where('tracked_property_id', $property->id)->where('status', 'pending')->where('created_at', '<', $cutoff('events'));
            $staleIds = (clone $stale)->orderBy('id')->limit($limit)->lockForUpdate()->pluck('id');
            $stale->whereIn('id', $staleIds)->update(['status' => 'discarded', 'payload' => null, 'processed_at' => $now, 'failure_code' => 'retention_expired']);

            $receipts = SignalInbox::query()->forOwner()->where('tracked_property_id', $property->id)->where('status', '!=', 'pending')->where('processed_at', '<', $cutoff('events'));
            $receiptIds = (clone $receipts)->orderBy('id')->limit($limit)->lockForUpdate()->pluck('id');
            $receipts->whereIn('id', $receiptIds)->delete();

            $geo = (clone $sessions)->whereNotNull('geolocation_captured_at')
                ->where('geolocation_captured_at', '<', $cutoff('geo'));
            $ids = (clone $geo)->orderBy('id')->limit($limit)->lockForUpdate()->pluck('id');
            $count += $geo->whereIn('id', $ids)->update([
                'latitude' => null, 'longitude' => null, 'accuracy_meters' => null,
                'geolocation_source' => null, 'geolocation_captured_at' => null,
                'resolved_country_code' => null, 'resolved_country_name' => null,
                'resolved_state' => null, 'resolved_city' => null, 'resolved_postcode' => null,
                'resolved_formatted_address' => null, 'reverse_geocode_provider' => null, 'reverse_geocoded_at' => null,
            ]);

            $expired = (clone $events)->where('occurred_at', '<', $cutoff('events'));
            $expiredSessions = (clone $sessions)->where('started_at', '<', $cutoff('sessions'))
                ->where(fn ($query) => $query->whereNull('ended_at')->orWhere('ended_at', '<', $cutoff('sessions')))
                ->whereDoesntHave('events');

            $watermark = $locked->raw_pruned_before;

            foreach (['events' => $expired, 'sessions' => $expiredSessions] as $kind => $query) {
                $boundary = ProjectionWindow::affectedBefore($cutoff($kind), $locked->timezone);
                $pendingInbox = SignalInbox::query()->forOwner()->where('tracked_property_id', $locked->id)
                    ->where('status', 'pending')
                    ->whereRaw("CAST(payload->>'occurred_at' AS timestamptz) < ?", [$boundary])->exists();

                if ($pendingInbox || $this->rollups->hasPendingBefore($locked->id, $boundary)) {
                    continue;
                }

                $ids = (clone $query)->orderBy('id')->limit($limit)->lockForUpdate()->pluck('id');
                $removed = $query->whereIn('id', $ids)->delete();
                $count += $removed;

                if ($removed > 0 && ($watermark === null || $cutoff($kind)->greaterThan($watermark))) {
                    $watermark = $cutoff($kind);
                }
            }

            if ($watermark !== null && ($locked->raw_pruned_before === null || $watermark->greaterThan($locked->raw_pruned_before))) {
                TrackedProperty::query()->forOwner()->whereKey($locked->id)->update(['raw_pruned_before' => $watermark->utc()]);
            }

            $expiredIdentities = (clone $identities)->where('last_seen_at', '<', $cutoff('identities'))
                ->whereDoesntHave('events')->whereDoesntHave('sessions');
            $ids = (clone $expiredIdentities)->orderBy('id')->limit($limit)->lockForUpdate()->pluck('id');

            return $count + $expiredIdentities->whereIn('id', $ids)->delete();
        });

        return $count
            + $this->rollups->prune($property->id, $cutoff('rollups')->setTimezone($property->timezone), $limit)
            + $this->alerts->prune($property->id, $cutoff('logs'), $cutoff('deliveries'), $limit);
    }
}
