<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Queries;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeKey;
use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Features\Ingestion\Api\ConsentRead;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\BrowserContextCache;
use AIArmada\Signals\Features\Ingestion\Support\ConsentProof;
use AIArmada\Signals\Features\Ingestion\Support\LockedSignalContext;
use AIArmada\Signals\Features\Ingestion\Support\SignalConsentMode;
use AIArmada\Signals\Features\Ingestion\Support\SignalOwnershipGuard;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

final readonly class ReadSignalConsent implements ConsentRead
{
    public function __construct(
        private ConsentTokenResolver $tokens,
        private BrowserContextCache $cache,
    ) {}

    public function revision(string $propertyId, ?string $token = null): ?string
    {
        $consent = $this->current($propertyId, $token);

        return $consent !== null && $consent->allows('analytics', CarbonImmutable::now()) && $consent->revision() !== null
            ? $consent->revision()
            : null;
    }

    public function allows(string $propertyId, string $purpose = 'analytics'): bool
    {
        if ($purpose === 'analytics'
            && SignalConsentMode::current()->allowsAnonymousAnalytics()
            && ! $this->hasExplicitConsentCredential($propertyId)) {
            return $this->activeProperty($propertyId) instanceof TrackedProperty;
        }

        $consent = $this->current($propertyId);

        return $consent !== null && $consent->allows($purpose, CarbonImmutable::now());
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
    public function lock(TrackedProperty $property, array $payload, string $purpose = 'analytics', ?ConsentProof $proof = null): ?SignalConsent
    {
        return $this->lockEventContext($property, $payload, $purpose, $proof)['grant'];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{property: TrackedProperty, grant: SignalConsent|null}
     */
    public function lockEventContext(TrackedProperty $property, array $payload, string $purpose = 'analytics', ?ConsentProof $proof = null): array
    {
        $current = $this->lockProperty($property);

        if ($proof !== null) {
            $grant = $this->lockGrantById($current, $proof->consentId, $purpose);
            $revision = $grant->revision();

            if ($revision === null || ! hash_equals($revision, $proof->revision)) {
                throw new SignalConsentDenied;
            }

            return ['property' => $current, 'grant' => $grant];
        }

        if ($this->hasExplicitConsentCredential((string) $current->id, $payload)) {
            $hash = $this->tokenHash($current, $payload);

            if ($hash === null) {
                throw new SignalConsentDenied;
            }

            $grant = $this->propertyGrants($current)->where('token_hash', $hash)->sharedLock()->first();

            if ($grant === null || ! $grant->allows($purpose, CarbonImmutable::now())) {
                throw new SignalConsentDenied;
            }

            return ['property' => $current, 'grant' => $grant];
        }

        if ($purpose === 'analytics' && SignalConsentMode::current()->allowsAnonymousAnalytics()) {
            return ['property' => $current, 'grant' => null];
        }

        throw new SignalConsentDenied;
    }

    /**
     * Lock a property once and resolve each independently authorized batch member.
     * Only valid grants are returned; the surrounding acceptance transaction owns all locks.
     *
     * @param  array<int, array<string, mixed>>  $payloads
     * @return array{property: TrackedProperty, grants: array<int, SignalConsent|null>}
     */
    public function lockBatchEventContexts(TrackedProperty $property, array $payloads): array
    {
        $current = $this->lockProperty($property);
        $allowsAnonymous = SignalConsentMode::current()->allowsAnonymousAnalytics();
        $hashes = [];
        $grants = [];

        foreach ($payloads as $index => $payload) {
            if ($this->hasExplicitConsentCredential((string) $current->id, $payload)) {
                $hash = $this->tokenHash($current, $payload);

                if ($hash !== null) {
                    $hashes[$index] = $hash;
                }

                continue;
            }

            if ($allowsAnonymous) {
                $grants[$index] = null;
            }
        }

        if ($hashes !== []) {
            $now = CarbonImmutable::now();
            $rows = $this->propertyGrants($current)->whereIn('token_hash', array_values(array_unique($hashes)))
                ->orderBy('id')->sharedLock()->get()->keyBy('token_hash');
            $allowedByHash = [];

            foreach ($hashes as $index => $hash) {
                if (! array_key_exists($hash, $allowedByHash)) {
                    $grant = $rows->get($hash);
                    $allowedByHash[$hash] = $grant instanceof SignalConsent && $grant->allows('analytics', $now) ? $grant : null;
                }

                if ($allowedByHash[$hash] instanceof SignalConsent) {
                    $grants[$index] = $allowedByHash[$hash];
                }
            }
        }

        return ['property' => $current, 'grants' => $grants];
    }

    /**
     * @param  array<string, ConsentProof|null>  $proofs
     * @return array{property: TrackedProperty, grants: array<string, SignalConsent|null>}
     */
    public function lockBatchProofContexts(TrackedProperty $property, array $proofs, bool $propertyAlreadyLocked = false): array
    {
        $current = $propertyAlreadyLocked ? $this->assertLockedActiveProperty($property) : $this->lockProperty($property);
        $allowsAnonymous = SignalConsentMode::current()->allowsAnonymousAnalytics();
        /** @var array<string, ConsentProof> $explicitProofs */
        $explicitProofs = [];
        $grants = [];

        foreach ($proofs as $key => $proof) {
            if ($proof === null) {
                if ($allowsAnonymous) {
                    $grants[$key] = null;
                }

                continue;
            }

            $explicitProofs[$key] = $proof;
        }

        if ($explicitProofs !== []) {
            $ids = array_values(array_unique(array_map(static fn (ConsentProof $proof): string => $proof->consentId, $explicitProofs)));
            $rows = $this->propertyGrants($current)->whereIn('id', $ids)->orderBy('id')->sharedLock()->get()->keyBy('id');
            $now = CarbonImmutable::now();
            $resolvedById = [];

            foreach ($explicitProofs as $key => $proof) {
                if (! array_key_exists($proof->consentId, $resolvedById)) {
                    $grant = $rows->get($proof->consentId);
                    $revision = $grant instanceof SignalConsent && $grant->allows('analytics', $now) ? $grant->revision() : null;
                    $resolvedById[$proof->consentId] = $revision !== null ? [$grant, $revision] : null;
                }

                $entry = $resolvedById[$proof->consentId];

                if ($entry !== null && hash_equals($entry[1], $proof->revision)) {
                    $grants[$key] = $entry[0];
                }
            }
        }

        return ['property' => $current, 'grants' => $grants];
    }

    /**
     * @param  array<string, ConsentProof|null>  $proofs  receipt id => proof
     * @return array{valid: array<string, SignalConsent|null>, deferred: list<string>, discardable: list<string>}
     */
    public function resolveLockedProofBatch(TrackedProperty $property, array $proofs): array
    {
        $allowsAnonymous = SignalConsentMode::current()->allowsAnonymousAnalytics();
        /** @var array<string, ConsentProof> $explicitProofs */
        $explicitProofs = [];
        $valid = [];
        $deferred = [];
        $discardable = [];

        foreach ($proofs as $receiptId => $proof) {
            if ($proof === null) {
                if ($allowsAnonymous) {
                    $valid[$receiptId] = null;
                } else {
                    $discardable[] = $receiptId;
                }

                continue;
            }

            $explicitProofs[$receiptId] = $proof;
        }

        if ($explicitProofs === []) {
            return ['valid' => $valid, 'deferred' => $deferred, 'discardable' => $discardable];
        }

        $consentIds = array_values(array_unique(array_map(static fn (ConsentProof $proof): string => $proof->consentId, $explicitProofs)));
        $locked = CrossTenantQuery::lockConsentsForShareSkipLocked($property, $consentIds)->keyBy('id');
        $now = CarbonImmutable::now();
        $missingIds = array_values(array_diff($consentIds, $locked->keys()->all()));

        /** @var array<string, SignalConsent> $committed */
        $committed = [];

        if ($missingIds !== []) {
            $committed = $this->propertyGrants($property)->whereIn('id', $missingIds)->get()->keyBy('id')->all();
        }

        foreach ($explicitProofs as $receiptId => $proof) {
            $grant = $locked->get($proof->consentId);

            if ($grant instanceof SignalConsent) {
                $revision = $grant->allows('analytics', $now) ? $grant->revision() : null;

                if ($revision !== null && hash_equals($revision, $proof->revision)) {
                    $valid[$receiptId] = $grant;
                } else {
                    $discardable[] = $receiptId;
                }

                continue;
            }

            $committedGrant = $committed[$proof->consentId] ?? null;

            if ($committedGrant instanceof SignalConsent && $committedGrant->allows('analytics', $now)) {
                $deferred[] = $receiptId;
            } else {
                $discardable[] = $receiptId;
            }
        }

        return ['valid' => $valid, 'deferred' => $deferred, 'discardable' => $discardable];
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
            if (! SignalConsentMode::current()->allowsAnonymousAnalytics() || $this->hasExplicitConsentCredential((string) $property->id, $payload)) {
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

    public function lockById(TrackedProperty $property, string $consentId, string $purpose): SignalConsent
    {
        return $this->lockGrantById($this->lockProperty($property), $consentId, $purpose);
    }

    private function lockGrantById(TrackedProperty $property, string $consentId, string $purpose): SignalConsent
    {
        $consent = SignalConsent::query()->withoutOwnerScope()
            ->where('tracked_property_id', $property->id)
            ->where('owner_type', $property->owner_type)
            ->where('owner_id', $property->owner_id)
            ->whereKey($consentId)->sharedLock()->first();

        if ($consent === null || ! $consent->allows($purpose, CarbonImmutable::now())) {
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
