<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Support;

use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Features\Ingestion\Api\ConsentBasis;
use AIArmada\Signals\Features\Ingestion\Api\SignalPurpose;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Queries\CrossTenantQuery;
use AIArmada\Signals\Features\Ingestion\Queries\ReadSignalConsent;
use Carbon\CarbonImmutable;
use Closure;
use LogicException;
use PDO;

final class LockedSignalContext
{
    private bool $active = true;

    /** @var array<string, true> */
    private array $eventLocks = [];

    /** @var array<string, true> */
    private array $anonymousLocks = [];

    /** @var array<string, true> */
    private array $verifiedIdentityIds = [];

    /** @var array<string, true> */
    private array $verifiedSessionIds = [];

    private function __construct(
        private readonly TrackedProperty $property,
        private readonly ?SignalConsent $grant,
        private readonly ConsentBasis $consentBasis,
        private readonly SignalPurpose $purpose,
        private readonly int $transactionLevel,
        private readonly PDO $pdo,
    ) {}

    /**
     * @template TResult
     *
     * @param  array<string, mixed>  $payload
     * @param  Closure(self): TResult  $callback
     * @return TResult
     */
    public static function run(
        ReadSignalConsent $reader,
        TrackedProperty $property,
        array $payload,
        ?ConsentProof $proof,
        Closure $callback,
        SignalPurpose $purpose = SignalPurpose::Analytics,
    ): mixed {
        $level = $property->getConnection()->transactionLevel();

        if ($level === 0) {
            throw new LogicException('A locked Signals context requires a transaction.');
        }

        ['property' => $locked, 'grant' => $grant, 'basis' => $basis] = $reader->lockEventContext($property, $payload, $purpose, $proof);
        $context = new self($locked, $grant, $basis, $purpose, $level, $property->getConnection()->getPdo());

        try {
            return $callback($context);
        } finally {
            $context->active = false;
        }
    }

    /**
     * @template TResult
     *
     * @param  array<string, ConsentProof|null>  $proofs
     * @param  Closure(array<string, self>): TResult  $callback
     * @return TResult
     */
    public static function runDeferredBatch(ReadSignalConsent $reader, TrackedProperty $property, array $proofs, Closure $callback, bool $propertyAlreadyLocked = false): mixed
    {
        $connection = $property->getConnection();
        $level = $connection->transactionLevel();

        if ($level === 0) {
            throw new LogicException('A locked Signals context requires a transaction.');
        }

        if ($proofs === []) {
            return $callback([]);
        }

        try {
            ['property' => $locked, 'grants' => $grants, 'bases' => $bases] = $reader->lockBatchProofContexts($property, $proofs, $propertyAlreadyLocked);
        } catch (SignalConsentDenied) {
            return $callback([]);
        }

        $contexts = [];
        $pdo = $connection->getPdo();

        foreach ($grants as $key => $grant) {
            $basis = $bases[$key] ?? ($grant !== null ? ConsentBasis::Consent : ConsentBasis::Anonymous);
            $contexts[$key] = new self($locked, $grant, $basis, SignalPurpose::Analytics, $level, $pdo);
        }

        try {
            return $callback($contexts);
        } finally {
            foreach ($contexts as $context) {
                $context->active = false;
            }
        }
    }

    /**
     * @template TResult
     *
     * @param  Closure(self): TResult  $callback
     * @return TResult
     */
    public static function runLocked(
        TrackedProperty $property,
        ?SignalConsent $grant,
        Closure $callback,
        ?ConsentBasis $consentBasis = null,
        SignalPurpose $purpose = SignalPurpose::Analytics,
    ): mixed {
        $connection = $property->getConnection();
        $level = $connection->transactionLevel();

        if ($level === 0) {
            throw new LogicException('A locked Signals context requires a transaction.');
        }

        $basis = $consentBasis ?? ($grant !== null ? ConsentBasis::Consent : ConsentBasis::Exempt);
        $context = new self($property, $grant, $basis, $purpose, $level, $connection->getPdo());

        try {
            return $callback($context);
        } finally {
            $context->active = false;
        }
    }

    /**
     * @template TResult
     *
     * @param  array<string, SignalConsent|null>  $grants
     * @param  Closure(array<string, self>): TResult  $callback
     * @param  array<string, ConsentBasis>  $bases
     * @return TResult
     */
    public static function runLockedBatch(TrackedProperty $property, array $grants, Closure $callback, array $bases = []): mixed
    {
        $connection = $property->getConnection();
        $level = $connection->transactionLevel();

        if ($level === 0) {
            throw new LogicException('A locked Signals context requires a transaction.');
        }

        $contexts = [];
        $pdo = $connection->getPdo();

        foreach ($grants as $key => $grant) {
            $basis = $bases[$key] ?? ($grant !== null ? ConsentBasis::Consent : ConsentBasis::Anonymous);
            $contexts[$key] = new self($property, $grant, $basis, SignalPurpose::Analytics, $level, $pdo);
        }

        try {
            return $callback($contexts);
        } finally {
            foreach ($contexts as $context) {
                $context->active = false;
            }
        }
    }

    private function __clone() {}

    public function property(): TrackedProperty
    {
        $this->assertActive($this->property);

        return clone $this->property;
    }

    public function grantFor(TrackedProperty $property): ?SignalConsent
    {
        $this->assertActive($property);

        $reader = app(ReadSignalConsent::class);
        $policy = $reader->policy((string) $property->id);
        $now = CarbonImmutable::now();

        if ($this->grant === null) {
            $resolved = $policy->evaluate($this->purpose, hasLiveGrant: false, grantAllowsPurpose: false);

            if ($resolved === null) {
                throw new SignalConsentDenied;
            }

            return null;
        }

        if (! $this->grant->isLive($now, $policy->policyVersion)) {
            throw new SignalConsentDenied;
        }

        $resolved = $policy->evaluate($this->purpose, hasLiveGrant: true, grantAllowsPurpose: $this->grant->allows($this->purpose, $now, $policy->policyVersion));

        if ($resolved === null) {
            throw new SignalConsentDenied;
        }

        return clone $this->grant;
    }

    public function consentId(): ?string
    {
        return $this->grant?->id;
    }

    public function consentBasis(): ConsentBasis
    {
        return $this->consentBasis;
    }

    public function recordEventLock(TrackedProperty $property, string $source, string $key): void
    {
        $this->assertClaimLevel($property);
        $this->eventLocks[json_encode([$source, $key], JSON_THROW_ON_ERROR)] = true;
    }

    public function recordAnonymousLock(TrackedProperty $property, string $anonymousId): void
    {
        $this->assertClaimLevel($property);
        $this->anonymousLocks[$anonymousId] = true;
    }

    public function markVerifiedIdentity(string $identityId): void
    {
        $this->verifiedIdentityIds[$identityId] = true;
    }

    public function markVerifiedSession(string $sessionId): void
    {
        $this->verifiedSessionIds[$sessionId] = true;
    }

    public function isVerifiedIdentity(string $identityId): bool
    {
        return isset($this->verifiedIdentityIds[$identityId]);
    }

    public function isVerifiedSession(string $sessionId): bool
    {
        return isset($this->verifiedSessionIds[$sessionId]);
    }

    public function matchesTransactionProperty(string $propertyId, ?string $ownerType, ?string $ownerId, ?string $consentId): bool
    {
        if (! $this->active
            || $this->property->getConnection()->getPdo() !== $this->pdo
            || ! $this->pdo->inTransaction()
            || $this->property->getConnection()->transactionLevel() < $this->transactionLevel
            || $this->property->id !== $propertyId
            || $this->property->owner_type !== $ownerType
            || ($this->property->owner_id === null ? null : (string) $this->property->owner_id) !== $ownerId) {
            return false;
        }

        return $this->grant === null
            ? $consentId === null
            : ($consentId === null || $this->grant->id === $consentId);
    }

    public function tryLockEvent(TrackedProperty $property, string $source, string $key): bool
    {
        $this->assertClaimLevel($property);

        if (! CrossTenantQuery::lockEventKey($property, $source, $key, wait: false)) {
            return false;
        }

        $this->eventLocks[json_encode([$source, $key], JSON_THROW_ON_ERROR)] = true;

        return true;
    }

    public function tryLockAnonymous(TrackedProperty $property, string $anonymousId): bool
    {
        $this->assertClaimLevel($property);

        if (! CrossTenantQuery::lockAnonymousIdentity($property, $this->grant?->id, $anonymousId, wait: false)) {
            return false;
        }

        $this->anonymousLocks[$anonymousId] = true;

        return true;
    }

    public function lockEvent(TrackedProperty $property, string $source, string $key): void
    {
        $this->assertActive($property);

        if (! isset($this->eventLocks[json_encode([$source, $key], JSON_THROW_ON_ERROR)])) {
            CrossTenantQuery::lockEventKey($property, $source, $key);
        }
    }

    public function lockAnonymous(TrackedProperty $property, ?string $consentId, string $anonymousId): void
    {
        $this->assertActive($property);

        if ($consentId !== $this->grant?->id) {
            throw new SignalConsentDenied;
        }

        if (! isset($this->anonymousLocks[$anonymousId])) {
            CrossTenantQuery::lockAnonymousIdentity($property, $consentId, $anonymousId);
        }
    }

    private function assertClaimLevel(TrackedProperty $property): void
    {
        $this->assertActive($property);

        if ($property->getConnection()->transactionLevel() !== $this->transactionLevel) {
            throw new LogicException('Deferred locks must be acquired before entering a nested recording transaction.');
        }
    }

    private function assertActive(TrackedProperty $property): void
    {
        if (! $this->active || $property->getConnection() !== $this->property->getConnection()
            || $property->getConnection()->getPdo() !== $this->pdo
            || ! $this->pdo->inTransaction()
            || $property->getConnection()->transactionLevel() < $this->transactionLevel
            || $property->id !== $this->property->id
            || $property->owner_type !== $this->property->owner_type
            || $property->owner_id !== $this->property->owner_id) {
            throw new SignalConsentDenied;
        }
    }
}
