<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Queries;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeKey;
use AIArmada\Signals\Contracts\PrivacyPolicyResolver;
use AIArmada\Signals\Contracts\ResolvedPrivacyPolicy;
use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Features\Ingestion\Api\ConsentBasis;
use AIArmada\Signals\Features\Ingestion\Api\ConsentRead;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Api\SignalPurpose;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\BrowserContextCache;
use AIArmada\Signals\Features\Ingestion\Support\ConsentProof;
use AIArmada\Signals\Features\Ingestion\Support\LockedSignalContext;
use AIArmada\Signals\Features\Ingestion\Support\PrivacyContextFactory;
use AIArmada\Signals\Features\Ingestion\Support\SignalOwnershipGuard;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

final readonly class ReadSignalConsent implements ConsentRead
{
    public function __construct(
        private ConsentTokenResolver $tokens,
        private BrowserContextCache $cache,
        private PrivacyPolicyResolver $policies,
    ) {}

    public function policy(?string $propertyId = null): ResolvedPrivacyPolicy
    {
        return $this->policies->resolve(PrivacyContextFactory::fromCurrentRequest($propertyId));
    }

    public function evaluatePurpose(
        ResolvedPrivacyPolicy $policy,
        SignalPurpose $purpose,
        ?SignalConsent $grant,
        ?CarbonImmutable $now = null,
    ): ?ConsentBasis {
        $now ??= CarbonImmutable::now();

        if ($grant === null) {
            return $policy->evaluate($purpose, hasLiveGrant: false, grantAllowsPurpose: false);
        }

        if (! $grant->isLive($now, $policy->policyVersion)) {
            return null;
        }

        return $policy->evaluate(
            $purpose,
            hasLiveGrant: true,
            grantAllowsPurpose: $grant->allows($purpose, $now, $policy->policyVersion),
        );
    }

    public function revision(string $propertyId, ?string $token = null): ?string
    {
        $policy = $this->policy($propertyId);

        if ($policy->policyVersionInvalid) {
            return null;
        }

        $consent = $this->current($propertyId, $token);

        if ($consent === null || ! $consent->isLive(CarbonImmutable::now(), $policy->policyVersion)) {
            return null;
        }

        return $consent->revision();
    }

    /** @return list<string> */
    public function grantedPurposes(string $propertyId, ?string $token = null): array
    {
        $policy = $this->policy($propertyId);

        if ($policy->policyVersionInvalid) {
            return [];
        }

        $consent = $this->current($propertyId, $token);

        if ($consent === null || ! $consent->isLive(CarbonImmutable::now(), $policy->policyVersion)) {
            return [];
        }

        $granted = [];

        foreach ($consent->purposes as $purposeValue) {
            $purpose = SignalPurpose::tryFrom($purposeValue);

            if ($purpose === null || $policy->isHardDisabled($purpose)) {
                continue;
            }

            $granted[$purpose->value] = $purpose->value;
        }

        return array_values($granted);
    }

    public function reconsentRequired(string $propertyId, ?string $token = null): bool
    {
        $policy = $this->policy($propertyId);

        if ($policy->policyVersionInvalid) {
            return false;
        }

        $consent = $this->current($propertyId, $token);

        if ($consent === null || $consent->status !== 'granted') {
            return false;
        }

        if ($consent->expires_at === null || ! $consent->expires_at->greaterThan(CarbonImmutable::now())) {
            return true;
        }

        return $policy->policyVersion !== null && $consent->policy_version !== $policy->policyVersion;
    }

    public function allows(string $propertyId, SignalPurpose | string $purpose = SignalPurpose::Analytics): bool
    {
        $resolvedPurpose = $purpose instanceof SignalPurpose ? $purpose : SignalPurpose::tryFrom($purpose);

        if ($resolvedPurpose === null) {
            return false;
        }

        $policy = $this->policy($propertyId);
        $now = CarbonImmutable::now();

        if (! $this->hasExplicitConsentCredential($propertyId)) {
            if ($this->evaluatePurpose($policy, $resolvedPurpose, null, $now) === null) {
                return false;
            }

            return $this->activeProperty($propertyId) instanceof TrackedProperty;
        }

        $consent = $this->current($propertyId);

        if ($consent === null) {
            return false;
        }

        return $this->evaluatePurpose($policy, $resolvedPurpose, $consent, $now) !== null;
    }

    /** @param  array<string, mixed>  $payload */
    public function hasExplicitConsentCredential(string $propertyId, array $payload = [], ?string $token = null): bool
    {
        if ($token !== null) {
            return true;
        }

        if (array_key_exists('consent_token', $payload) && $payload['consent_token'] !== null) {
            return true;
        }

        if (array_key_exists('consent_revision', $payload) && $payload['consent_revision'] !== null) {
            return true;
        }

        $request = app()->bound('request') ? app('request') : null;

        if ($request instanceof Request && (
            $request->query->has('consent_token')
            || $request->query->has('consent_revision')
            || $request->attributes->get('signals.consent_token') !== null
        )) {
            return true;
        }

        return $this->tokens->resolve($propertyId, $payload) !== null;
    }

    public function current(string $propertyId, ?string $token = null): ?SignalConsent
    {
        $rawToken = $token ?? $this->tokens->resolve($propertyId, []);

        if ($rawToken === null || preg_match('/\\A[a-f0-9]{64}\\z/', $rawToken) !== 1) {
            return null;
        }

        $hash = hash('sha256', $rawToken);
        $scoped = SignalOwnershipGuard::ownerScopingEnabled();
        $scope = $scoped ? OwnerScopeKey::forOwner(OwnerContext::resolve()) : OwnerScopeKey::GLOBAL;

        return $this->cache->rememberConsent($scope, $propertyId, $hash, function () use ($propertyId, $hash): ?SignalConsent {
            $property = $this->activeProperty($propertyId);

            if (! $property instanceof TrackedProperty) {
                return null;
            }

            return $this->propertyGrants($property)->where('token_hash', $hash)->first();
        });
    }

    /** @param  array<string, mixed>  $payload */
    public function lock(TrackedProperty $property, array $payload, SignalPurpose | string $purpose = SignalPurpose::Analytics, ?ConsentProof $proof = null): ?SignalConsent
    {
        return $this->lockEventContext($property, $payload, $purpose, $proof)['grant'];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{property: TrackedProperty, grant: SignalConsent|null, basis: ConsentBasis}
     */
    public function lockEventContext(TrackedProperty $property, array $payload, SignalPurpose | string $purpose = SignalPurpose::Analytics, ?ConsentProof $proof = null): array
    {
        $resolvedPurpose = $purpose instanceof SignalPurpose ? $purpose : SignalPurpose::tryFrom($purpose);

        if ($resolvedPurpose === null) {
            throw new SignalConsentDenied;
        }

        $current = $this->lockProperty($property);
        $policy = $this->policy((string) $current->id);
        $now = CarbonImmutable::now();

        if ($proof !== null) {
            $grant = $this->lockGrantById($current, $proof->consentId, $resolvedPurpose, $policy, $now);
            $revision = $grant->revision();

            if ($revision === null || ! hash_equals($revision, $proof->revision)) {
                throw new SignalConsentDenied;
            }

            return ['property' => $current, 'grant' => $grant, 'basis' => ConsentBasis::Consent];
        }

        if ($this->hasExplicitConsentCredential((string) $current->id, $payload)) {
            $hash = $this->tokenHash($current, $payload);

            if ($hash === null) {
                throw new SignalConsentDenied;
            }

            $grant = $this->propertyGrants($current)->where('token_hash', $hash)->sharedLock()->first();

            if ($grant === null) {
                throw new SignalConsentDenied;
            }

            $basis = $this->evaluatePurpose($policy, $resolvedPurpose, $grant, $now);

            if ($basis === null) {
                throw new SignalConsentDenied;
            }

            return ['property' => $current, 'grant' => $grant, 'basis' => $basis];
        }

        $basis = $this->evaluatePurpose($policy, $resolvedPurpose, null, $now);

        if ($basis === null) {
            throw new SignalConsentDenied;
        }

        return ['property' => $current, 'grant' => null, 'basis' => $basis];
    }

    /**
     * @param  array<int, array<string, mixed>>  $payloads
     * @return array{property: TrackedProperty, grants: array<int, SignalConsent|null>, bases: array<int, ConsentBasis>}
     */
    public function lockBatchEventContexts(TrackedProperty $property, array $payloads): array
    {
        $current = $this->lockProperty($property);
        $policy = $this->policy((string) $current->id);
        $now = CarbonImmutable::now();
        $implicitBasis = $this->evaluatePurpose($policy, SignalPurpose::Analytics, null, $now);
        $hashes = [];
        $grants = [];
        $bases = [];

        foreach ($payloads as $index => $payload) {
            if ($this->hasExplicitConsentCredential((string) $current->id, $payload)) {
                $hash = $this->tokenHash($current, $payload);

                if ($hash !== null) {
                    $hashes[$index] = $hash;
                }

                continue;
            }

            if ($implicitBasis !== null) {
                $grants[$index] = null;
                $bases[$index] = $implicitBasis;
            }
        }

        if ($hashes !== []) {
            $rows = $this->propertyGrants($current)->whereIn('token_hash', array_values(array_unique($hashes)))
                ->orderBy('id')->sharedLock()->get()->keyBy('token_hash');
            $allowedByHash = [];

            foreach ($hashes as $index => $hash) {
                if (! array_key_exists($hash, $allowedByHash)) {
                    $grant = $rows->get($hash);
                    $basis = $grant instanceof SignalConsent
                        ? $this->evaluatePurpose($policy, SignalPurpose::Analytics, $grant, $now)
                        : null;
                    $allowedByHash[$hash] = $basis !== null ? [$grant, $basis] : null;
                }

                if ($allowedByHash[$hash] !== null) {
                    $grants[$index] = $allowedByHash[$hash][0];
                    $bases[$index] = $allowedByHash[$hash][1];
                }
            }
        }

        return ['property' => $current, 'grants' => $grants, 'bases' => $bases];
    }

    /**
     * @param  array<string, ConsentProof|null>  $proofs
     * @return array{property: TrackedProperty, grants: array<string, SignalConsent|null>, bases: array<string, ConsentBasis>}
     */
    public function lockBatchProofContexts(TrackedProperty $property, array $proofs, bool $propertyAlreadyLocked = false): array
    {
        $current = $propertyAlreadyLocked ? $this->assertLockedActiveProperty($property) : $this->lockProperty($property);
        $policy = $this->policy((string) $current->id);
        $now = CarbonImmutable::now();
        $implicitBasis = $this->evaluatePurpose($policy, SignalPurpose::Analytics, null, $now);
        /** @var array<string, ConsentProof> $explicitProofs */
        $explicitProofs = [];
        $grants = [];
        $bases = [];

        foreach ($proofs as $key => $proof) {
            if ($proof === null) {
                if ($implicitBasis !== null) {
                    $grants[$key] = null;
                    $bases[$key] = $implicitBasis;
                }

                continue;
            }

            $explicitProofs[$key] = $proof;
        }

        if ($explicitProofs !== []) {
            $ids = array_values(array_unique(array_map(static fn (ConsentProof $proof): string => $proof->consentId, $explicitProofs)));
            $rows = $this->propertyGrants($current)->whereIn('id', $ids)->orderBy('id')->sharedLock()->get()->keyBy('id');
            $resolvedById = [];

            foreach ($explicitProofs as $key => $proof) {
                if (! array_key_exists($proof->consentId, $resolvedById)) {
                    $grant = $rows->get($proof->consentId);
                    $basis = $grant instanceof SignalConsent
                        ? $this->evaluatePurpose($policy, SignalPurpose::Analytics, $grant, $now)
                        : null;
                    $revision = $grant instanceof SignalConsent && $basis !== null ? $grant->revision() : null;
                    $resolvedById[$proof->consentId] = $revision !== null ? [$grant, $revision, $basis] : null;
                }

                $entry = $resolvedById[$proof->consentId];

                if ($entry !== null && hash_equals($entry[1], $proof->revision)) {
                    $grants[$key] = $entry[0];
                    $bases[$key] = $entry[2];
                }
            }
        }

        return ['property' => $current, 'grants' => $grants, 'bases' => $bases];
    }

    /**
     * @param  array<string, ConsentProof|null>  $proofs
     * @return array{valid: array<string, SignalConsent|null>, bases: array<string, ConsentBasis>, deferred: list<string>, discardable: list<string>}
     */
    public function resolveLockedProofBatch(TrackedProperty $property, array $proofs): array
    {
        $policy = $this->policy((string) $property->id);
        $now = CarbonImmutable::now();
        $implicitBasis = $this->evaluatePurpose($policy, SignalPurpose::Analytics, null, $now);
        /** @var array<string, ConsentProof> $explicitProofs */
        $explicitProofs = [];
        $valid = [];
        $bases = [];
        $deferred = [];
        $discardable = [];

        foreach ($proofs as $receiptId => $proof) {
            if ($proof === null) {
                if ($implicitBasis !== null) {
                    $valid[$receiptId] = null;
                    $bases[$receiptId] = $implicitBasis;
                } else {
                    $discardable[] = $receiptId;
                }

                continue;
            }

            $explicitProofs[$receiptId] = $proof;
        }

        if ($explicitProofs === []) {
            return ['valid' => $valid, 'bases' => $bases, 'deferred' => $deferred, 'discardable' => $discardable];
        }

        $consentIds = array_values(array_unique(array_map(static fn (ConsentProof $proof): string => $proof->consentId, $explicitProofs)));
        $locked = CrossTenantQuery::lockConsentsForShareSkipLocked($property, $consentIds)->keyBy('id');
        $missingIds = array_values(array_diff($consentIds, $locked->keys()->all()));

        /** @var array<string, SignalConsent> $committed */
        $committed = [];

        if ($missingIds !== []) {
            $committed = $this->propertyGrants($property)->whereIn('id', $missingIds)->get()->keyBy('id')->all();
        }

        foreach ($explicitProofs as $receiptId => $proof) {
            $grant = $locked->get($proof->consentId);

            if ($grant instanceof SignalConsent) {
                $basis = $this->evaluatePurpose($policy, SignalPurpose::Analytics, $grant, $now);
                $revision = $basis !== null ? $grant->revision() : null;

                if ($revision !== null && hash_equals($revision, $proof->revision)) {
                    $valid[$receiptId] = $grant;
                    $bases[$receiptId] = $basis;
                } else {
                    $discardable[] = $receiptId;
                }

                continue;
            }

            $committedGrant = $committed[$proof->consentId] ?? null;

            if ($committedGrant instanceof SignalConsent && $this->evaluatePurpose($policy, SignalPurpose::Analytics, $committedGrant, $now) !== null) {
                $deferred[] = $receiptId;
            } else {
                $discardable[] = $receiptId;
            }
        }

        return ['valid' => $valid, 'bases' => $bases, 'deferred' => $deferred, 'discardable' => $discardable];
    }

    private function activeProperty(string $propertyId): ?TrackedProperty
    {
        $scoped = SignalOwnershipGuard::ownerScopingEnabled();
        $scope = $scoped ? OwnerScopeKey::forOwner(OwnerContext::resolve()) : OwnerScopeKey::GLOBAL;

        return $this->cache->rememberTrackedProperty($scope, $propertyId, function () use ($propertyId, $scoped): ?TrackedProperty {
            $query = TrackedProperty::query()->whereKey($propertyId)->where('is_active', true);

            return $scoped
                ? $query->forOwner()->first()
                : $query->withoutOwnerScope()->whereNull('owner_type')->whereNull('owner_id')->first();
        });
    }

    private function assertLockedActiveProperty(TrackedProperty $property): TrackedProperty
    {
        if (! $property->is_active) {
            throw new SignalConsentDenied;
        }

        return $property;
    }

    /** @param array<string, mixed> $payload */
    public function grantFromContext(LockedSignalContext $context, TrackedProperty $property, array $payload, ?ConsentProof $proof): ?SignalConsent
    {
        $grant = $context->grantFor($property);

        if ($proof !== null) {
            if ($grant === null) {
                throw new SignalConsentDenied;
            }

            $revision = $grant->revision();

            if ($grant->id !== $proof->consentId || $revision === null || ! hash_equals($revision, $proof->revision)) {
                throw new SignalConsentDenied;
            }

            return $grant;
        }

        if ($grant === null) {
            $policy = $this->policy((string) $property->id);

            if ($this->evaluatePurpose($policy, SignalPurpose::Analytics, null) === null || $this->hasExplicitConsentCredential((string) $property->id, $payload)) {
                throw new SignalConsentDenied;
            }

            return null;
        }

        $hash = $this->tokenHash($property, $payload);

        if ($hash === null || $grant->token_hash === null || ! hash_equals($grant->token_hash, $hash)) {
            throw new SignalConsentDenied;
        }

        return $grant;
    }

    public function lockById(TrackedProperty $property, string $consentId, SignalPurpose | string $purpose): SignalConsent
    {
        $resolvedPurpose = $purpose instanceof SignalPurpose ? $purpose : SignalPurpose::tryFrom($purpose);

        if ($resolvedPurpose === null) {
            throw new SignalConsentDenied;
        }

        $locked = $this->lockProperty($property);
        $policy = $this->policy((string) $locked->id);

        return $this->lockGrantById($locked, $consentId, $resolvedPurpose, $policy, CarbonImmutable::now());
    }

    private function lockGrantById(
        TrackedProperty $property,
        string $consentId,
        SignalPurpose $purpose,
        ResolvedPrivacyPolicy $policy,
        CarbonImmutable $now,
    ): SignalConsent {
        $consent = SignalConsent::query()->withoutOwnerScope()
            ->where('tracked_property_id', $property->id)
            ->where('owner_type', $property->owner_type)
            ->where('owner_id', $property->owner_id)
            ->whereKey($consentId)->sharedLock()->first();

        if ($consent === null || $this->evaluatePurpose($policy, $purpose, $consent, $now) === null) {
            throw new SignalConsentDenied;
        }

        return $consent;
    }

    private function lockProperty(TrackedProperty $property): TrackedProperty
    {
        $locked = TrackedProperty::query()->withoutOwnerScope()->whereKey($property->id)
            ->where('owner_type', $property->owner_type)->where('owner_id', $property->owner_id)
            ->where('is_active', true)->sharedLock()->first();

        if ($locked === null) {
            throw new SignalConsentDenied;
        }

        return $locked;
    }

    /** @return Builder<SignalConsent> */
    private function propertyGrants(TrackedProperty $property): Builder
    {
        return SignalConsent::query()->withoutOwnerScope()
            ->where('tracked_property_id', $property->id)
            ->where('owner_type', $property->owner_type)
            ->where('owner_id', $property->owner_id);
    }

    /** @param array<string, mixed> $payload */
    private function tokenHash(TrackedProperty $property, array $payload): ?string
    {
        $token = $this->tokens->resolve((string) $property->id, $payload);

        if ($token === null || preg_match('/\\A[a-f0-9]{64}\\z/', $token) !== 1) {
            return null;
        }

        $tokenHash = hash('sha256', $token);
        $revision = $payload['consent_revision'] ?? null;

        if ($revision !== null && (! is_string($revision) || ! hash_equals(hash('sha256', 'signals-browser-revision:' . $tokenHash), $revision))) {
            return null;
        }

        return $tokenHash;
    }
}
