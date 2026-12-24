<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Contracts\ResolvedPrivacyPolicy;
use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Features\Ingestion\Api\ConsentBasis;
use AIArmada\Signals\Features\Ingestion\Api\SignalPurpose;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Queries\CrossTenantQuery;
use AIArmada\Signals\Features\Ingestion\Queries\ReadSignalConsent;
use AIArmada\Signals\Features\Ingestion\Support\ConsentProof;
use AIArmada\Signals\Features\Ingestion\Support\LockedSignalContext;
use AIArmada\Signals\Features\Ingestion\Support\PrepareSignalEvent;
use AIArmada\Signals\Features\Ingestion\Support\SignalOwnershipGuard;
use AIArmada\Signals\Features\Ingestion\Support\SignalPropertyFilter;
use AIArmada\Signals\Support\DuplicateKeyViolation;
use AIArmada\Signals\Support\RecordingTransaction;
use AIArmada\Signals\Support\SignalIdentifier;
use AIArmada\Signals\Support\TransactionFailureClassifier;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use RuntimeException;

final readonly class IdentifySignalIdentity
{
    public function __construct(
        private SignalPropertyFilter $propertyFilter,
        private ReadSignalConsent $consent,
    ) {}

    /**
     * Observation time precedence: a valid payload `seen_at` wins, then the
     * caller-provided observation time (event occurrence for ingestion),
     * then the current time.
     *
     * @param  array<string, mixed>  $payload
     */
    public function handle(TrackedProperty $trackedProperty, array $payload, ?CarbonImmutable $observedAt = null, ?ConsentProof $proof = null, ?LockedSignalContext $context = null): SignalIdentity
    {
        return $this->observe($trackedProperty, $payload, $observedAt, $proof, $context, false);
    }

    public function associateAccount(TrackedProperty $property, string $accountReference, string $anonymousId, ConsentProof $proof, ?LockedSignalContext $context = null): SignalIdentity
    {
        return $this->observe($property, ['external_id' => $accountReference, 'anonymous_id' => $anonymousId], null, $proof, $context, true);
    }

    /** @param array<string, mixed> $payload */
    private function observe(TrackedProperty $trackedProperty, array $payload, ?CarbonImmutable $observedAt, ?ConsentProof $proof, ?LockedSignalContext $context, bool $authorizedAssociation): SignalIdentity
    {
        foreach (['anonymous_id', 'external_id'] as $field) {
            if (isset($payload[$field]) && SignalIdentifier::normalize($payload[$field]) !== $payload[$field]) {
                throw new InvalidArgumentException('Invalid Signals identity identifier.');
            }
        }

        $seenAt = $this->resolveSeenAt($payload, $observedAt);

        $traits = $this->propertyFilter->filter(
            is_array($payload['traits'] ?? null) ? $payload['traits'] : null
        );

        [$authUserType, $authUserId] = $proof === null ? $this->resolveAuthUser() : [null, null];
        $owner = OwnerContext::fromTypeAndId($trackedProperty->owner_type, $trackedProperty->owner_id);

        try {
            return OwnerContext::withOwner($owner, fn (): SignalIdentity => RecordingTransaction::run(function () use (
                $trackedProperty,
                $payload,
                $traits,
                $seenAt,
                $authUserType,
                $authUserId,
                $proof,
                $context,
                $authorizedAssociation,
            ): SignalIdentity {
                ['grant' => $grant, 'basis' => $basis, 'policy' => $policy] = $this->requireGrant($trackedProperty, $payload, $proof, $context);
                $this->lockExternalIdentifier($trackedProperty, $payload);
                $this->lockAnonymousIdentifier($trackedProperty, $payload, $grant, $context);
                $identity = $this->resolveIdentity($trackedProperty, $payload, $grant, $authorizedAssociation);

                $this->applyObservation($identity, $trackedProperty, $payload, $traits, $seenAt, $authUserType, $authUserId, $grant, $basis, $policy, $context);

                return $identity;
                // Bounded top-level retries: a repeatable read transaction
                // racing the same identity row surfaces a serialization
                // failure; the retry merges onto the committed winner.
            }, 5));
        } catch (DeadlockException $e) {
            // Nested transaction handling replaces the serialization failure
            // with a wrapper whose code destroys host retry classification;
            // hand the enclosing transaction the recognized root instead.
            throw TransactionFailureClassifier::unwrapForHostRetry($e);
        } catch (QueryException $e) {
            if (! DuplicateKeyViolation::is($e) || (($payload['external_id'] ?? null) === null && ($payload['anonymous_id'] ?? null) === null)) {
                throw $e;
            }

            $duplicate = $e;
        }

        return OwnerContext::withOwner($owner, fn (): SignalIdentity => RecordingTransaction::run(function () use (
            $trackedProperty,
            $payload,
            $duplicate,
            $traits,
            $seenAt,
            $authUserType,
            $authUserId,
            $proof,
            $context,
            $authorizedAssociation,
        ): SignalIdentity {
            ['grant' => $grant, 'basis' => $basis, 'policy' => $policy] = $this->requireGrant($trackedProperty, $payload, $proof, $context);
            $this->lockExternalIdentifier($trackedProperty, $payload);
            $this->lockAnonymousIdentifier($trackedProperty, $payload, $grant, $context);
            $winner = $this->resolveIdentity($trackedProperty, $payload, $grant, $authorizedAssociation);

            if (! $winner->exists) {
                throw $duplicate;
            }

            $this->applyObservation($winner, $trackedProperty, $payload, $traits, $seenAt, $authUserType, $authUserId, $grant, $basis, $policy, $context);

            return $winner;
        }));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>|null  $traits
     */
    private function applyObservation(
        SignalIdentity $identity,
        TrackedProperty $trackedProperty,
        array $payload,
        ?array $traits,
        CarbonImmutable $seenAt,
        ?string $authUserType,
        ?string $authUserId,
        ?SignalConsent $grant,
        ConsentBasis $basis,
        ResolvedPrivacyPolicy $policy,
        ?LockedSignalContext $context = null,
    ): void {
        $grantId = $grant?->id;
        $now = CarbonImmutable::now();
        $linked = $this->consent->evaluatePurpose($policy, SignalPurpose::IdentityLinkage, $grant, $now) !== null;
        $marketing = $this->consent->evaluatePurpose($policy, SignalPurpose::Marketing, $grant, $now) !== null;

        if ($linked && (($identity->external_id !== null && isset($payload['external_id']) && $identity->external_id !== $payload['external_id'])
            || ($identity->auth_user_id !== null && $authUserId !== null && ($identity->auth_user_id !== $authUserId || $identity->auth_user_type !== $authUserType)))) {
            throw new SignalConsentDenied;
        }

        $aliases = $identity->anonymous_aliases ?? [];
        $anonymousId = $payload['anonymous_id'] ?? null;

        if ($identity->exists && is_string($anonymousId) && $identity->anonymous_id !== $anonymousId) {
            $other = CrossTenantQuery::whereConsent(CrossTenantQuery::identitiesForProperty($trackedProperty), $grantId)
                ->matchingAnonymousIds([$anonymousId]);

            if ($other->whereKeyNot($identity->id)->exists()) {
                throw new SignalConsentDenied;
            }

            if ($identity->anonymous_id !== null && ! in_array($anonymousId, $aliases, true)) {
                if (! $linked || count($aliases) >= 32) {
                    throw new SignalConsentDenied;
                }

                $aliases[] = $anonymousId;
            }
        }

        $resolvedTraits = $linked ? ($traits ?? $identity->traits) : null;

        if ($resolvedTraits !== null && ! $marketing) {
            $resolvedTraits = PrepareSignalEvent::withoutMarketingTraits($resolvedTraits);
        }

        $identity->fill([
            'consent_id' => $grantId,
            'consent_basis' => $identity->exists ? $identity->consent_basis : $basis->value,
            'email' => $linked ? ($payload['email'] ?? $identity->email) : null,
            'external_id' => $linked ? ($payload['external_id'] ?? $identity->external_id) : null,
            'anonymous_id' => $identity->anonymous_id ?? $anonymousId,
            'anonymous_aliases' => $linked && $aliases !== [] ? $aliases : null,
            'traits' => $resolvedTraits,
            'first_seen_at' => $this->earliestObservation($identity->first_seen_at, $seenAt),
            'last_seen_at' => $this->latestObservation($identity->last_seen_at, $seenAt),
            'auth_user_type' => $linked ? ($authUserType ?? $identity->auth_user_type) : null,
            'auth_user_id' => $linked ? ($authUserId ?? $identity->auth_user_id) : null,
        ]);

        if (! $identity->exists) {
            $identity->tracked_property_id = $trackedProperty->id;
        }

        $this->syncOwnerFromProperty($identity, $trackedProperty);

        if ($identity->exists && ! $identity->isDirty()) {
            return;
        }

        $save = static fn (): bool => $identity->save();

        $saved = $context === null ? $save() : SignalOwnershipGuard::withVerifiedContext($context, $save);

        if (! $saved) {
            throw new RuntimeException('Signal identity persistence was cancelled.');
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function resolveIdentity(TrackedProperty $trackedProperty, array $payload, ?SignalConsent $grant, bool $authorizedAssociation): SignalIdentity
    {
        $query = CrossTenantQuery::whereConsent(CrossTenantQuery::identitiesForProperty($trackedProperty), $grant?->id);

        if (($payload['external_id'] ?? null) !== null) {
            if (! $authorizedAssociation && $grant !== null) {
                CrossTenantQuery::assertExternalIdentityAvailable($trackedProperty, $grant->id, $payload['external_id']);
            } elseif (! $authorizedAssociation) {
                $claimedElsewhere = CrossTenantQuery::identityQuery($trackedProperty, $payload['external_id'])
                    ->whereNotNull('consent_id')
                    ->exists();

                if ($claimedElsewhere) {
                    throw new SignalConsentDenied;
                }
            }

            $existing = (clone $query)->where('external_id', $payload['external_id'])->lockForUpdate()->first();

            if ($existing instanceof SignalIdentity) {
                return $existing;
            }
        }

        $anonymousId = $payload['anonymous_id'] ?? null;

        if (is_string($anonymousId)) {
            $existing = (clone $query)->matchingAnonymousIds([$anonymousId])->lockForUpdate()->first();

            if ($existing instanceof SignalIdentity) {
                return $existing;
            }
        }

        return new SignalIdentity;
    }

    /** @param  array<string, mixed>  $payload */
    private function lockExternalIdentifier(TrackedProperty $property, array $payload): void
    {
        $externalId = $payload['external_id'] ?? null;

        if (is_string($externalId)) {
            CrossTenantQuery::lockExternalIdentities($property, [$externalId]);
        }
    }

    /** @param  array<string, mixed>  $payload */
    private function lockAnonymousIdentifier(TrackedProperty $property, array $payload, ?SignalConsent $grant, ?LockedSignalContext $context): void
    {
        $anonymousId = $payload['anonymous_id'] ?? null;

        if (is_string($anonymousId)) {
            $grantId = $grant?->id;

            if ($context === null) {
                CrossTenantQuery::lockAnonymousIdentity($property, $grantId, $anonymousId);

                return;
            }

            $context->lockAnonymous($property, $grantId, $anonymousId);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{grant: SignalConsent|null, basis: ConsentBasis, policy: ResolvedPrivacyPolicy}
     */
    private function requireGrant(TrackedProperty $property, array $payload, ?ConsentProof $proof, ?LockedSignalContext $context): array
    {
        $policy = $this->consent->policy((string) $property->id);
        $now = CarbonImmutable::now();

        if ($context === null) {
            $locked = $this->consent->lockEventContext($property, $payload, SignalPurpose::Analytics, $proof);
            $grant = $locked['grant'];
            $basis = $locked['basis'];
        } else {
            $grant = $this->consent->grantFromContext($context, $property, $payload, $proof);
            $basis = $context->consentBasis();
        }

        if ((isset($payload['external_id']) || isset($payload['email']) || isset($payload['traits']))
            && $this->consent->evaluatePurpose($policy, SignalPurpose::IdentityLinkage, $grant, $now) === null) {
            throw new SignalConsentDenied;
        }

        return ['grant' => $grant, 'basis' => $basis, 'policy' => $policy];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function resolveSeenAt(array $payload, ?CarbonImmutable $observedAt): CarbonImmutable
    {
        $seenAt = $payload['seen_at'] ?? null;

        if (is_string($seenAt) && $seenAt !== '') {
            try {
                return CarbonImmutable::parse($seenAt)->utc();
            } catch (InvalidFormatException) {
            }
        }

        return $observedAt ?? CarbonImmutable::now();
    }

    private function earliestObservation(?CarbonImmutable $current, CarbonImmutable $seenAt): CarbonImmutable
    {
        if ($current === null || $seenAt->lessThan($current)) {
            return $seenAt;
        }

        return $current;
    }

    private function latestObservation(?CarbonImmutable $current, CarbonImmutable $seenAt): CarbonImmutable
    {
        if ($current === null || $seenAt->greaterThan($current)) {
            return $seenAt;
        }

        return $current;
    }

    private function syncOwnerFromProperty(SignalIdentity $identity, TrackedProperty $trackedProperty): void
    {
        if (! $trackedProperty->hasOwner()) {
            return;
        }

        $identity->owner_type = $trackedProperty->owner_type;
        $identity->owner_id = $trackedProperty->owner_id;
    }

    /**
     * Resolve auth user type and ID from the currently authenticated Laravel
     * user when auth_tracking is enabled. Payload values are never trusted.
     *
     * @return array{string|null, string|null}
     */
    private function resolveAuthUser(): array
    {
        if (! config('signals.features.auth_tracking.enabled', false)) {
            return [null, null];
        }

        if (! auth()->check()) {
            return [null, null];
        }

        /** @var Authenticatable $user */
        $user = auth()->user();

        $morphMap = Relation::morphMap();
        $userClass = get_class($user);
        $userType = array_search($userClass, $morphMap, true);

        if ($userType === false) {
            $userType = $userClass;
        }

        return [(string) $userType, (string) $user->getAuthIdentifier()];
    }
}
