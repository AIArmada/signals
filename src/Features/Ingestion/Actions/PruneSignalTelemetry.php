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
use Closure;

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
            $locked = TrackedProperty::query()->forOwner()->whereKey($property->id)->sharedLock()->firstOrFail();
            $consents = SignalConsent::query()->forOwner()->where('tracked_property_id', $property->id)
                ->where('status', 'granted')->where('expires_at', '<=', $now);
            $expiredConsentIds = (clone $consents)->orderBy('expires_at')->orderBy('id')->limit($limit)->lock('FOR UPDATE SKIP LOCKED')->pluck('id');

            $expiredConsentsCount = $expiredConsentIds->isNotEmpty()
                ? $consents->whereIn('id', $expiredConsentIds)->update(['status' => 'expired', 'token_hash' => null, 'purposes' => '[]', 'decided_at' => $now])
                : 0;

            if ($expiredConsentIds->isNotEmpty()) {
                SignalInbox::query()->forOwner()->where('tracked_property_id', $property->id)->whereIn('consent_id', $expiredConsentIds)->whereIn('status', ['pending', 'quarantined'])->update([
                    'status' => 'discarded', 'payload' => null, 'failure_code' => 'consent_expired', 'processed_at' => $now,
                ]);
            }

            $stale = SignalInbox::query()->forOwner()->where('tracked_property_id', $property->id)->where('status', 'pending')->where('created_at', '<', $cutoff('events'));
            $staleIds = (clone $stale)->orderBy('created_at')->orderBy('id')->limit($limit)->lock('FOR UPDATE SKIP LOCKED')->pluck('id');

            if ($staleIds->isNotEmpty()) {
                $stale->whereIn('id', $staleIds)->update(['status' => 'discarded', 'payload' => null, 'processed_at' => $now, 'failure_code' => 'retention_expired']);
            }

            $receipts = SignalInbox::query()->forOwner()->where('tracked_property_id', $property->id)->where('status', '!=', 'pending')->where('processed_at', '<', $cutoff('events'));
            $receiptIds = (clone $receipts)->orderBy('processed_at')->orderBy('id')->limit($limit)->lock('FOR UPDATE SKIP LOCKED')->pluck('id');

            if ($receiptIds->isNotEmpty()) {
                $receipts->whereIn('id', $receiptIds)->delete();
            }

            $identities = SignalIdentity::query()->forOwner()->where('tracked_property_id', $property->id);
            $expiredIdentities = (clone $identities)->where('last_seen_at', '<', $cutoff('identities'))
                ->whereDoesntHave('events')->whereDoesntHave('sessions');
            $identityIds = (clone $expiredIdentities)->orderBy('last_seen_at')->orderBy('id')->limit($limit)->lock('FOR UPDATE SKIP LOCKED')->pluck('id');
            $count = $identityIds->isNotEmpty() ? $expiredIdentities->whereIn('id', $identityIds)->delete() : 0;

            $sessions = SignalSession::query()->forOwner()->where('tracked_property_id', $property->id);
            $geo = (clone $sessions)->whereNotNull('geolocation_captured_at')
                ->where('geolocation_captured_at', '<', $cutoff('geo'));
            $sessionIds = (clone $geo)->orderBy('geolocation_captured_at')->orderBy('id')->limit($limit)->lock('FOR UPDATE SKIP LOCKED')->pluck('id');
            $count += $sessionIds->isNotEmpty() ? $geo->whereIn('id', $sessionIds)->update([
                'latitude' => null, 'longitude' => null, 'accuracy_meters' => null,
                'geolocation_source' => null, 'geolocation_captured_at' => null,
                'resolved_country_code' => null, 'resolved_country_name' => null,
                'resolved_state' => null, 'resolved_city' => null, 'resolved_postcode' => null,
                'resolved_formatted_address' => null, 'reverse_geocode_provider' => null, 'reverse_geocoded_at' => null,
            ]) : 0;

            if ($expiredConsentsCount > 0) {
                $this->exports->invalidate($locked->id);
            }

            return $count + $expiredConsentsCount;
        });

        $count += $this->pruneExpiredRaw($property, $cutoff, $limit);

        return $count
            + $this->rollups->prune($property->id, $cutoff('rollups')->setTimezone($property->timezone), $limit)
            + $this->alerts->prune($property->id, $cutoff('logs'), $cutoff('deliveries'), $limit);
    }

    /**
     * @param  Closure(string): CarbonImmutable  $cutoff
     */
    private function pruneExpiredRaw(TrackedProperty $property, Closure $cutoff, int $limit): int
    {
        $events = SignalEvent::query()->forOwner()->where('tracked_property_id', $property->id)
            ->where('occurred_at', '<', $cutoff('events'));
        $sessions = SignalSession::query()->forOwner()->where('tracked_property_id', $property->id);
        $expiredSessions = (clone $sessions)->where('started_at', '<', $cutoff('sessions'))
            ->where(fn ($query) => $query->whereNull('ended_at')->orWhere('ended_at', '<', $cutoff('sessions')))
            ->whereDoesntHave('events');

        $eligible = false;

        foreach (['events' => $events, 'sessions' => $expiredSessions] as $kind => $query) {
            $boundary = ProjectionWindow::affectedBefore($cutoff($kind), $property->timezone);

            if ((clone $query)->exists() && ! $this->hasPendingBefore($property->id, $boundary)) {
                $eligible = true;

                break;
            }
        }

        if (! $eligible) {
            return 0;
        }

        $eligibleCutoffs = $property->getConnection()->transaction(function () use ($property, $cutoff): array {
            $locked = TrackedProperty::query()->forOwner()->whereKey($property->id)->lockForUpdate()->firstOrFail();
            $events = SignalEvent::query()->forOwner()->where('tracked_property_id', $locked->id)
                ->where('occurred_at', '<', $cutoff('events'));
            $sessions = SignalSession::query()->forOwner()->where('tracked_property_id', $locked->id);
            $expiredSessions = (clone $sessions)->where('started_at', '<', $cutoff('sessions'))
                ->where(fn ($query) => $query->whereNull('ended_at')->orWhere('ended_at', '<', $cutoff('sessions')))
                ->whereDoesntHave('events');

            $eligibleCutoffs = [];
            $watermark = $locked->raw_pruned_before;

            foreach (['events' => $events, 'sessions' => $expiredSessions] as $kind => $query) {
                $boundary = ProjectionWindow::affectedBefore($cutoff($kind), $locked->timezone);

                if (! $this->hasPendingBefore($locked->id, $boundary) && (clone $query)->exists()) {
                    $eligibleCutoffs[$kind] = $cutoff($kind);

                    if ($watermark === null || $cutoff($kind)->greaterThan($watermark)) {
                        $watermark = $cutoff($kind);
                    }
                }
            }

            if ($eligibleCutoffs === []) {
                return [];
            }

            if ($watermark !== null && ($locked->raw_pruned_before === null || $watermark->greaterThan($locked->raw_pruned_before))) {
                TrackedProperty::query()->forOwner()->whereKey($locked->id)->update(['raw_pruned_before' => $watermark->utc()]);
            }

            return $eligibleCutoffs;
        });

        if ($eligibleCutoffs === []) {
            return 0;
        }

        return $property->getConnection()->transaction(function () use ($property, $eligibleCutoffs, $limit): int {
            $locked = TrackedProperty::query()->forOwner()->whereKey($property->id)->sharedLock()->firstOrFail();
            $count = 0;

            foreach ($eligibleCutoffs as $kind => $kindCutoff) {
                if ($kind === 'events') {
                    $query = SignalEvent::query()->forOwner()->where('tracked_property_id', $locked->id)
                        ->where('occurred_at', '<', $kindCutoff);
                    $order = 'occurred_at';
                } else {
                    $query = SignalSession::query()->forOwner()->where('tracked_property_id', $locked->id)
                        ->where('started_at', '<', $kindCutoff)
                        ->where(fn ($query) => $query->whereNull('ended_at')->orWhere('ended_at', '<', $kindCutoff))
                        ->whereDoesntHave('events');
                    $order = 'started_at';
                }

                $ids = (clone $query)->orderBy($order)->orderBy('id')->limit($limit)->lock('FOR UPDATE SKIP LOCKED')->pluck('id');

                if ($ids->isNotEmpty()) {
                    $count += $query->whereIn('id', $ids)->delete();
                }
            }

            return $count;
        });
    }

    private function hasPendingBefore(string $propertyId, CarbonImmutable $boundary): bool
    {
        $pendingInbox = SignalInbox::query()->forOwner()->where('tracked_property_id', $propertyId)
            ->where('status', 'pending')
            ->where('occurred_at', '<', $boundary)
            ->exists();

        return $pendingInbox || $this->rollups->hasPendingBefore($propertyId, $boundary);
    }
}
