<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions;

use AIArmada\Signals\Features\Ingestion\Api\ConsentAdministration;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Queries\CrossTenantQuery;
use AIArmada\Signals\Features\Ingestion\Support\BrowserContextCache;
use AIArmada\Signals\Features\Ingestion\Support\PrepareSignalEvent;
use AIArmada\Signals\Features\Ingestion\Support\SignalEventPropertyTypeInferrer;
use AIArmada\Signals\Features\Ingestion\Support\SignalOwnershipGuard;
use AIArmada\Signals\Features\Reporting\Api\InvalidatePropertyExports;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

final readonly class ManageSignalConsent implements ConsentAdministration
{
    public const array PURPOSES = ['analytics', 'identity_linkage', 'marketing', 'precise_location', 'experience_recording'];

    public function __construct(
        private PrepareSignalEvent $prepare,
        private SignalEventPropertyTypeInferrer $propertyTypes,
        private InvalidatePropertyExports $exports,
        private BrowserContextCache $cache,
    ) {}

    /** @param list<string> $purposes */
    public function grant(string $propertyId, string $subject, array $purposes, CarbonImmutable $expiresAt): string
    {
        $now = CarbonImmutable::now();

        if ($expiresAt->lessThanOrEqualTo($now) || $expiresAt->greaterThan($now->addYear())
            || ! in_array('analytics', $purposes, true) || array_diff($purposes, self::PURPOSES) !== []) {
            throw new InvalidArgumentException('Invalid Signals consent purposes or expiry.');
        }

        $token = bin2hex(random_bytes(32));
        $this->decide($propertyId, $subject, 'granted', array_values(array_unique($purposes)), $expiresAt, hash('sha256', $token));

        return $token;
    }

    public function reject(string $propertyId, string $subject): void
    {
        $this->decide($propertyId, $subject, 'rejected', [], null, null);
    }

    public function withdraw(string $propertyId, string $subject): bool
    {
        return $this->decide($propertyId, $subject, 'withdrawn', [], null, null);
    }

    public function withdrawSubject(string $subject): int
    {
        $this->assertSubject($subject);
        $owner = SignalOwnershipGuard::resolveOwnerOrFail('withdraw signal consent');
        $properties = TrackedProperty::query()->withoutOwnerScope()
            ->where('owner_type', $owner?->getMorphClass())
            ->where('owner_id', $owner?->getKey());

        return $properties->getModel()->getConnection()->transaction(function () use ($properties, $subject): int {
            $withdrawn = 0;

            foreach ($properties->orderBy('id')->pluck('id') as $propertyId) {
                if ($this->withdraw((string) $propertyId, $subject)) {
                    $withdrawn++;
                }
            }

            return $withdrawn;
        });
    }

    public function expire(string $propertyId, string $subject): void
    {
        $this->decide($propertyId, $subject, 'expired', [], null, null);
    }

    public function subjectHash(string $propertyId, string $subject): string
    {
        $this->assertSubject($subject);

        $key = config('app.key');

        if (! is_string($key) || $key === '') {
            throw new InvalidArgumentException('Signals consent requires an application key.');
        }

        return hash_hmac('sha256', $propertyId . ':' . $subject, $key);
    }

    private function assertSubject(string $subject): void
    {
        if ($subject === '' || mb_strlen($subject, '8bit') > 255) {
            throw new InvalidArgumentException('Signals consent requires a stable opaque subject identifier.');
        }
    }

    /** @param list<string> $purposes */
    private function decide(string $propertyId, string $subject, string $status, array $purposes, ?CarbonImmutable $expiresAt, ?string $tokenHash): bool
    {
        $owner = SignalOwnershipGuard::resolveOwnerOrFail('manage signal consent');
        $property = SignalOwnershipGuard::findPropertyOrFail($propertyId, $owner);

        return $property->getConnection()->transaction(function () use ($property, $subject, $status, $purposes, $expiresAt, $tokenHash): bool {
            $lockedProperty = TrackedProperty::query()->forOwner()->whereKey($property->id)->sharedLock()->firstOrFail();
            $this->cache->forgetConsent((string) $lockedProperty->id);
            $hash = $this->subjectHash((string) $lockedProperty->id, $subject);
            CrossTenantQuery::lockConsentSubject($lockedProperty, $hash);
            $consent = SignalConsent::query()->forOwner()
                ->where('tracked_property_id', $lockedProperty->id)
                ->where('subject_hash', $hash)
                ->lockForUpdate()->first();

            if ($status === 'withdrawn' && ($consent === null || in_array($consent->status, ['withdrawn', 'rejected', 'expired'], true))) {
                return false;
            }

            $consent ??= new SignalConsent;

            $previouslyActive = $consent->exists && $consent->allows('analytics', CarbonImmutable::now());
            $previouslyLinked = $consent->exists && $consent->allows('identity_linkage', CarbonImmutable::now());
            $nextLinked = $status === 'granted' && in_array('identity_linkage', $purposes, true);
            $retireIdentity = $consent->exists && (! $previouslyActive || $status !== 'granted' || $previouslyLinked !== $nextLinked);

            if ($consent->exists) {
                SignalInbox::query()->forOwner()->where('tracked_property_id', $lockedProperty->id)
                    ->where('consent_id', $consent->id)->whereIn('status', ['pending', 'quarantined'])->update([
                        'status' => 'discarded', 'payload' => null, 'failure_code' => 'consent_changed', 'processed_at' => CarbonImmutable::now(),
                    ]);
            }

            if ($retireIdentity) {
                SignalIdentity::query()->forOwner()->where('tracked_property_id', $lockedProperty->id)
                    ->where('consent_id', $consent->id)->update([
                        'external_id' => null, 'anonymous_id' => null, 'anonymous_aliases' => null,
                        'email' => null, 'traits' => null, 'auth_user_type' => null, 'auth_user_id' => null,
                    ]);
            } elseif ($consent->exists && ! $nextLinked) {
                SignalIdentity::query()->forOwner()->where('tracked_property_id', $lockedProperty->id)
                    ->where('consent_id', $consent->id)->update([
                        'external_id' => null, 'email' => null, 'traits' => null, 'anonymous_aliases' => null,
                        'auth_user_type' => null, 'auth_user_id' => null,
                    ]);
            }

            if ($consent->exists && ! in_array('marketing', $purposes, true)) {
                $this->scrubMarketingTraits($lockedProperty, $consent->id);
            }

            if ($retireIdentity) {
                SignalSession::query()->forOwner()->where('tracked_property_id', $lockedProperty->id)
                    ->where('consent_id', $consent->id)->update(['session_identifier' => null]);
            }

            if ($consent->exists && ! in_array('marketing', $purposes, true)) {
                SignalSession::query()->forOwner()->where('tracked_property_id', $lockedProperty->id)
                    ->where('consent_id', $consent->id)->update([
                        'referrer' => null, 'utm_source' => null, 'utm_medium' => null,
                        'utm_campaign' => null, 'utm_content' => null, 'utm_term' => null,
                    ]);
            }

            if ($consent->exists && ! in_array('precise_location', $purposes, true)) {
                SignalSession::query()->forOwner()->where('tracked_property_id', $lockedProperty->id)
                    ->where('consent_id', $consent->id)->update([
                        'latitude' => null, 'longitude' => null, 'accuracy_meters' => null,
                        'geolocation_source' => null, 'geolocation_captured_at' => null,
                        'resolved_country_code' => null, 'resolved_country_name' => null,
                        'resolved_state' => null, 'resolved_city' => null, 'resolved_postcode' => null,
                        'resolved_formatted_address' => null, 'reverse_geocode_provider' => null,
                        'reverse_geocoded_at' => null,
                    ]);
            }

            if ($consent->exists && ! in_array('marketing', $purposes, true)) {
                SignalEvent::query()->forOwner()->where('tracked_property_id', $lockedProperty->id)
                    ->where('consent_id', $consent->id)->update([
                        'referrer' => null, 'source' => null, 'medium' => null,
                        'campaign' => null, 'content' => null, 'term' => null,
                    ]);
            }

            if ($consent->exists && ! in_array('experience_recording', $purposes, true)) {
                SignalEvent::query()->forOwner()->where('tracked_property_id', $lockedProperty->id)
                    ->where('consent_id', $consent->id)
                    ->whereIn('event_name', SignalEvent::EXPERIENCE_RECORDING_EVENTS)
                    ->update(['properties' => null, 'property_types' => null, 'marketing_property_keys' => null]);
            }

            if ($consent->exists && ! in_array('marketing', $purposes, true)) {
                $this->scrubMarketingProperties($lockedProperty, $consent->id);
            }

            if ($consent->exists && ($retireIdentity || $status !== 'granted' || array_diff($consent->purposes ?? [], $purposes) !== [])) {
                $this->exports->invalidate($lockedProperty->id);
            }

            $consent->fill([
                'tracked_property_id' => $lockedProperty->id,
                'owner_type' => $lockedProperty->owner_type,
                'owner_id' => $lockedProperty->owner_id,
                'subject_hash' => $hash,
                'token_hash' => $tokenHash,
                'status' => $status,
                'purposes' => $purposes,
                'decided_at' => CarbonImmutable::now(),
                'expires_at' => $expiresAt,
            ])->save();

            return true;
        });
    }

    private function scrubMarketingTraits(TrackedProperty $property, string $consentId): void
    {
        $model = new SignalIdentity;
        $connection = $model->getConnection();
        $table = $connection->getQueryGrammar()->wrapTable($model->getTable());
        $afterId = null;

        while (true) {
            $query = SignalIdentity::query()->forOwner()->where('tracked_property_id', $property->id)->where('consent_id', $consentId)->whereNotNull('traits');

            if ($afterId !== null) {
                $query->where('id', '>', $afterId);
            }

            $identities = $query->orderBy('id')->limit(200)->get(['id', 'traits']);

            if ($identities->isEmpty()) {
                return;
            }

            $afterId = (string) $identities->last()->getKey();
            $placeholders = [];
            $bindings = [];

            foreach ($identities as $identity) {
                $traits = PrepareSignalEvent::withoutMarketingTraits($identity->traits ?? []);

                if ($traits === $identity->traits) {
                    continue;
                }

                $placeholders[] = '(CAST(? AS uuid), CAST(? AS jsonb))';
                $bindings[] = $identity->id;
                $bindings[] = $traits === null ? null : json_encode($traits, JSON_THROW_ON_ERROR);
            }

            if ($placeholders !== []) {
                $connection->update(
                    "UPDATE {$table} AS t SET traits = v.traits FROM (VALUES " . implode(', ', $placeholders) . ') AS v(id, traits) '
                    . 'WHERE t.id = v.id AND t.tracked_property_id = ? AND t.consent_id = ?',
                    [...$bindings, $property->id, $consentId],
                );
            }
        }
    }

    private function scrubMarketingProperties(TrackedProperty $property, string $consentId): void
    {
        $model = new SignalEvent;
        $connection = $model->getConnection();
        $table = $connection->getQueryGrammar()->wrapTable($model->getTable());
        $afterId = null;

        while (true) {
            $query = SignalEvent::query()->forOwner()->where('tracked_property_id', $property->id)->where('consent_id', $consentId)->whereNotNull('properties');

            if ($afterId !== null) {
                $query->where('id', '>', $afterId);
            }

            $events = $query->orderBy('id')->limit(200)->get(['id', 'event_name', 'properties', 'marketing_property_keys']);

            if ($events->isEmpty()) {
                return;
            }

            $afterId = (string) $events->last()->getKey();
            $placeholders = [];
            $bindings = [];

            foreach ($events as $event) {
                $properties = $this->prepare->withoutMarketingProperties($event->event_name, $event->properties ?? [], $event->marketing_property_keys ?? []);
                $properties = $properties === [] ? null : $properties;

                if ($properties === $event->properties && $event->marketing_property_keys === null) {
                    continue;
                }

                $types = $this->propertyTypes->infer($properties);
                $placeholders[] = '(CAST(? AS uuid), CAST(? AS jsonb), CAST(? AS jsonb))';
                $bindings[] = $event->id;
                $bindings[] = $properties === null ? null : json_encode($properties, JSON_THROW_ON_ERROR);
                $bindings[] = $types === null ? null : json_encode($types, JSON_THROW_ON_ERROR);
            }

            if ($placeholders !== []) {
                $connection->update(
                    "UPDATE {$table} AS t SET properties = v.properties, property_types = v.property_types, marketing_property_keys = NULL "
                    . 'FROM (VALUES ' . implode(', ', $placeholders) . ') AS v(id, properties, property_types) '
                    . 'WHERE t.id = v.id AND t.tracked_property_id = ? AND t.consent_id = ?',
                    [...$bindings, $property->id, $consentId],
                );
            }
        }
    }
}
