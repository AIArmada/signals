<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions;

use AIArmada\Signals\Contracts\PrivacyPolicyResolver;
use AIArmada\Signals\Contracts\ResolvedPrivacyPolicy;
use AIArmada\Signals\Features\Ingestion\Api\ConsentAdministration;
use AIArmada\Signals\Features\Ingestion\Api\ConsentDecisionContext;
use AIArmada\Signals\Features\Ingestion\Api\PurposePolicy;
use AIArmada\Signals\Features\Ingestion\Api\SignalPurpose;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsentEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Queries\CrossTenantQuery;
use AIArmada\Signals\Features\Ingestion\Support\BrowserContextCache;
use AIArmada\Signals\Features\Ingestion\Support\PrepareSignalEvent;
use AIArmada\Signals\Features\Ingestion\Support\PrivacyContextFactory;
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
        private PrivacyPolicyResolver $policies,
    ) {}

    /** @param list<SignalPurpose|string> $purposes */
    public function grant(
        string $propertyId,
        string $subject,
        array $purposes,
        CarbonImmutable $expiresAt,
        ?ConsentDecisionContext $context = null,
    ): string {
        $now = CarbonImmutable::now();
        $maxExpiryDays = min(730, max(1, (int) config('signals.integrations.browser.consent.max_expiry_days', 365)));

        if ($expiresAt->lessThanOrEqualTo($now) || $expiresAt->greaterThan($now->addDays($maxExpiryDays))) {
            throw new InvalidArgumentException('Invalid Signals consent expiry.');
        }

        $normalizedPurposes = $this->normalizePurposes($purposes);

        if ($normalizedPurposes === []) {
            throw new InvalidArgumentException('Invalid Signals consent purposes.');
        }

        $policy = $this->policies->resolve(PrivacyContextFactory::fromCurrentRequest($propertyId));

        if ($policy->policyVersionInvalid) {
            throw new InvalidArgumentException('Invalid configured Signals privacy policy version.');
        }

        foreach ($normalizedPurposes as $purposeValue) {
            $purpose = SignalPurpose::from($purposeValue);

            if ($policy->basePolicyFor($purpose) === PurposePolicy::Disabled) {
                throw new InvalidArgumentException(sprintf('Cannot grant disabled Signals purpose [%s].', $purposeValue));
            }
        }

        $decision = $this->validateDecisionContext($context, $policy->policyVersion);
        $token = bin2hex(random_bytes(32));
        $this->decide($propertyId, $subject, 'granted', $normalizedPurposes, $expiresAt, hash('sha256', $token), $decision, $policy);

        return $token;
    }

    public function reject(string $propertyId, string $subject, ?ConsentDecisionContext $context = null): void
    {
        $policy = $this->policies->resolve(PrivacyContextFactory::fromCurrentRequest($propertyId));
        $decision = $this->validateDecisionContext($context, $policy->policyVersionInvalid ? null : $policy->policyVersion);
        $this->decide($propertyId, $subject, 'rejected', [], null, null, $decision, $policy);
    }

    public function withdraw(string $propertyId, string $subject, ?ConsentDecisionContext $context = null): bool
    {
        $policy = $this->policies->resolve(PrivacyContextFactory::fromCurrentRequest($propertyId));
        $decision = $this->validateDecisionContext($context, $policy->policyVersionInvalid ? null : $policy->policyVersion);

        return $this->decide($propertyId, $subject, 'withdrawn', [], null, null, $decision, $policy);
    }

    public function withdrawSubject(string $subject, ?ConsentDecisionContext $context = null): int
    {
        $this->assertSubject($subject);
        $owner = SignalOwnershipGuard::resolveOwnerOrFail('withdraw signal consent');
        $properties = TrackedProperty::query()->withoutOwnerScope()
            ->where('owner_type', $owner?->getMorphClass())
            ->where('owner_id', $owner?->getKey());

        return $properties->getModel()->getConnection()->transaction(function () use ($properties, $subject, $context): int {
            $withdrawn = 0;

            foreach ($properties->orderBy('id')->pluck('id') as $propertyId) {
                if ($this->withdraw((string) $propertyId, $subject, $context)) {
                    $withdrawn++;
                }
            }

            return $withdrawn;
        });
    }

    public function expire(string $propertyId, string $subject, ?ConsentDecisionContext $context = null): void
    {
        $policy = $this->policies->resolve(PrivacyContextFactory::fromCurrentRequest($propertyId));
        $decision = $this->validateDecisionContext($context, $policy->policyVersionInvalid ? null : $policy->policyVersion);
        $this->decide($propertyId, $subject, 'expired', [], null, null, $decision, $policy);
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

    /**
     * @param  list<SignalPurpose|string>  $purposes
     * @return list<string>
     */
    private function normalizePurposes(array $purposes): array
    {
        $normalized = [];

        foreach ($purposes as $purpose) {
            $resolved = $purpose instanceof SignalPurpose
                ? $purpose
                : SignalPurpose::tryFrom($purpose);

            if ($resolved === null) {
                throw new InvalidArgumentException('Invalid Signals consent purpose.');
            }

            $normalized[$resolved->value] = $resolved->value;
        }

        return array_values($normalized);
    }

    /**
     * @return array{policy_version: string|null, decision_method: string|null, locale: string|null, jurisdiction: string|null, legal_basis: string}
     */
    public function validateDecisionContext(?ConsentDecisionContext $context, ?string $configuredPolicyVersion): array
    {
        if ($context === null) {
            return [
                'policy_version' => $configuredPolicyVersion,
                'decision_method' => null,
                'locale' => null,
                'jurisdiction' => null,
                'legal_basis' => 'consent',
            ];
        }

        if ($context->policyVersion !== null && $context->policyVersion !== $configuredPolicyVersion) {
            throw new InvalidArgumentException('Consent decision policy_version does not match the configured policy version.');
        }

        if ($context->method !== null && mb_strlen($context->method) > 32) {
            throw new InvalidArgumentException('Consent decision method exceeds 32 characters.');
        }

        if ($context->locale !== null && mb_strlen($context->locale) > 16) {
            throw new InvalidArgumentException('Consent decision locale exceeds 16 characters.');
        }

        if ($context->jurisdiction !== null && mb_strlen($context->jurisdiction) > 32) {
            throw new InvalidArgumentException('Consent decision jurisdiction exceeds 32 characters.');
        }

        if ($context->legalBasis === '' || mb_strlen($context->legalBasis) > 32) {
            throw new InvalidArgumentException('Invalid consent legal basis.');
        }

        return [
            'policy_version' => $configuredPolicyVersion,
            'decision_method' => $context->method,
            'locale' => $context->locale,
            'jurisdiction' => $context->jurisdiction,
            'legal_basis' => $context->legalBasis,
        ];
    }

    private function assertSubject(string $subject): void
    {
        if ($subject === '' || mb_strlen($subject, '8bit') > 255) {
            throw new InvalidArgumentException('Signals consent requires a stable opaque subject identifier.');
        }
    }

    /**
     * @param  list<string>  $purposes
     * @param  array{policy_version: string|null, decision_method: string|null, locale: string|null, jurisdiction: string|null, legal_basis: string}  $decision
     */
    private function decide(
        string $propertyId,
        string $subject,
        string $status,
        array $purposes,
        ?CarbonImmutable $expiresAt,
        ?string $tokenHash,
        array $decision,
        ResolvedPrivacyPolicy $policy,
    ): bool {
        $owner = SignalOwnershipGuard::resolveOwnerOrFail('manage signal consent');
        $property = SignalOwnershipGuard::findPropertyOrFail($propertyId, $owner);

        return $property->getConnection()->transaction(function () use ($property, $subject, $status, $purposes, $expiresAt, $tokenHash, $decision, $policy): bool {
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

            $now = CarbonImmutable::now();
            $existed = $consent !== null;
            $previousStatus = $consent?->status;
            $previousPurposes = $consent !== null ? ($consent->purposes ?? []) : null;
            $consent ??= new SignalConsent;

            $previouslyActive = $consent->exists && $consent->isLive($now);
            $experienceExempt = $policy->policyFor(SignalPurpose::ExperienceRecording) === PurposePolicy::Exempt;
            $previouslyLiveExperience = $consent->exists && $consent->allows(SignalPurpose::ExperienceRecording, $now);
            $identityExempt = $policy->policyFor(SignalPurpose::IdentityLinkage) === PurposePolicy::Exempt;
            $previouslyLinked = $consent->exists && ($consent->allows(SignalPurpose::IdentityLinkage, $now) || $identityExempt);
            $nextLinked = $status === 'granted' && (
                in_array(SignalPurpose::IdentityLinkage->value, $purposes, true)
                || $identityExempt
            );
            $keepMarketing = $status === 'granted' && (
                in_array(SignalPurpose::Marketing->value, $purposes, true)
                || $policy->policyFor(SignalPurpose::Marketing) === PurposePolicy::Exempt
            );
            $keepPreciseLocation = $status === 'granted' && (
                in_array(SignalPurpose::PreciseLocation->value, $purposes, true)
                || $policy->policyFor(SignalPurpose::PreciseLocation) === PurposePolicy::Exempt
            );
            $keepExperienceRecording = $status === 'granted' && (
                in_array(SignalPurpose::ExperienceRecording->value, $purposes, true)
                || $experienceExempt
            );
            $retireIdentity = $consent->exists && (! $previouslyActive || $status !== 'granted' || $previouslyLinked !== $nextLinked);

            if ($consent->exists) {
                SignalInbox::query()->forOwner()->where('tracked_property_id', $lockedProperty->id)
                    ->where('consent_id', $consent->id)->whereIn('status', ['pending', 'quarantined'])->update([
                        'status' => 'discarded', 'payload' => null, 'failure_code' => 'consent_changed', 'processed_at' => $now,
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

            if ($consent->exists && ! $keepMarketing) {
                $this->scrubMarketingTraits($lockedProperty, $consent->id);
            }

            if ($retireIdentity) {
                SignalSession::query()->forOwner()->where('tracked_property_id', $lockedProperty->id)
                    ->where('consent_id', $consent->id)->update(['session_identifier' => null]);
            }

            if ($consent->exists && ! $keepMarketing) {
                SignalSession::query()->forOwner()->where('tracked_property_id', $lockedProperty->id)
                    ->where('consent_id', $consent->id)->update([
                        'referrer' => null, 'utm_source' => null, 'utm_medium' => null,
                        'utm_campaign' => null, 'utm_content' => null, 'utm_term' => null,
                    ]);
            }

            if ($consent->exists && ! $keepPreciseLocation) {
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

            if ($consent->exists && ! $keepMarketing) {
                SignalEvent::query()->forOwner()->where('tracked_property_id', $lockedProperty->id)
                    ->where('consent_id', $consent->id)->update([
                        'referrer' => null, 'source' => null, 'medium' => null,
                        'campaign' => null, 'content' => null, 'term' => null,
                    ]);
            }

            if ($consent->exists && (! $keepExperienceRecording || (! $experienceExempt && ! $previouslyLiveExperience))) {
                SignalEvent::query()->forOwner()->where('tracked_property_id', $lockedProperty->id)
                    ->where('consent_id', $consent->id)
                    ->whereIn('event_name', SignalEvent::EXPERIENCE_RECORDING_EVENTS)
                    ->update(['properties' => null, 'property_types' => null, 'marketing_property_keys' => null]);
            }

            if ($consent->exists && ! $keepMarketing) {
                $this->scrubMarketingProperties($lockedProperty, $consent->id);
            }

            if ($consent->exists && ($retireIdentity || $status !== 'granted' || array_diff($consent->purposes ?? [], $purposes) !== [])) {
                $this->exports->invalidate($lockedProperty->id);
            }

            $withdrawnAt = match ($status) {
                'withdrawn' => $now,
                'granted' => null,
                default => $consent->withdrawn_at,
            };

            $consent->fill([
                'tracked_property_id' => $lockedProperty->id,
                'owner_type' => $lockedProperty->owner_type,
                'owner_id' => $lockedProperty->owner_id,
                'subject_hash' => $hash,
                'token_hash' => $tokenHash,
                'status' => $status,
                'purposes' => $purposes,
                'policy_version' => $decision['policy_version'],
                'decision_method' => $decision['decision_method'],
                'locale' => $decision['locale'],
                'jurisdiction' => $decision['jurisdiction'],
                'legal_basis' => $decision['legal_basis'],
                'decided_at' => $now,
                'expires_at' => $expiresAt,
                'withdrawn_at' => $withdrawnAt,
            ])->save();

            $eventType = $status === 'granted' && $existed && $previousStatus === 'granted'
                ? 'updated'
                : $status;

            SignalConsentEvent::query()->create([
                'tracked_property_id' => $lockedProperty->id,
                'consent_id' => $consent->id,
                'owner_type' => $lockedProperty->owner_type,
                'owner_id' => $lockedProperty->owner_id,
                'subject_hash' => $hash,
                'event_type' => $eventType,
                'previous_status' => $previousStatus,
                'status' => $status,
                'previous_purposes' => $previousPurposes,
                'purposes' => $purposes,
                'policy_version' => $decision['policy_version'],
                'decision_method' => $decision['decision_method'],
                'locale' => $decision['locale'],
                'jurisdiction' => $decision['jurisdiction'],
                'legal_basis' => $decision['legal_basis'],
                'expires_at' => $expiresAt,
                'occurred_at' => $now,
                'created_at' => $now,
            ]);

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
