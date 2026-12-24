<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Models;

use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Signals\Features\Ingestion\Api\SignalPurpose;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $tracked_property_id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string $subject_hash
 * @property string|null $token_hash
 * @property string $status
 * @property list<string> $purposes
 * @property string|null $policy_version
 * @property string|null $decision_method
 * @property string|null $locale
 * @property string|null $jurisdiction
 * @property string $legal_basis
 * @property CarbonImmutable $decided_at
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $withdrawn_at
 * @property CarbonImmutable|null $erased_at
 */
final class SignalConsent extends Model
{
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;

    protected $table = 'signal_consents';

    protected static string $ownerScopeConfigKey = 'signals.owner';

    protected $fillable = [
        'tracked_property_id',
        'owner_type',
        'owner_id',
        'subject_hash',
        'token_hash',
        'status',
        'purposes',
        'policy_version',
        'decision_method',
        'locale',
        'jurisdiction',
        'legal_basis',
        'decided_at',
        'expires_at',
        'withdrawn_at',
        'erased_at',
    ];

    protected $hidden = ['subject_hash', 'token_hash'];

    protected $casts = [
        'purposes' => 'array',
        'decided_at' => 'immutable_datetime',
        'expires_at' => 'immutable_datetime',
        'withdrawn_at' => 'immutable_datetime',
        'erased_at' => 'immutable_datetime',
    ];

    private ?string $cachedExpiresAtRaw = null;

    private ?CarbonImmutable $cachedExpiresAt = null;

    private ?string $cachedPurposesRaw = null;

    /** @var list<string>|null */
    private ?array $cachedPurposes = null;

    private ?string $cachedTokenHash = null;

    private ?string $cachedRevision = null;

    public function getTable(): string
    {
        return config('signals.database.tables.consents', config('signals.database.table_prefix', 'signal_') . 'consents');
    }

    public function revision(): ?string
    {
        $tokenHash = $this->token_hash;

        if ($tokenHash === null) {
            return null;
        }

        if ($this->cachedTokenHash !== $tokenHash) {
            $this->cachedTokenHash = $tokenHash;
            $this->cachedRevision = hash('sha256', 'signals-browser-revision:' . $tokenHash);
        }

        return $this->cachedRevision;
    }

    public function isLive(CarbonImmutable $now, ?string $expectedPolicyVersion = null): bool
    {
        if (($this->attributes['status'] ?? null) !== 'granted') {
            return false;
        }

        $expiresAt = $this->resolvedExpiresAt();

        if ($expiresAt === null || ! $expiresAt->greaterThan($now)) {
            return false;
        }

        if ($expectedPolicyVersion !== null && ($this->attributes['policy_version'] ?? null) !== $expectedPolicyVersion) {
            return false;
        }

        return true;
    }

    public function allows(SignalPurpose | string $purpose, CarbonImmutable $now, ?string $expectedPolicyVersion = null): bool
    {
        if (! $this->isLive($now, $expectedPolicyVersion)) {
            return false;
        }

        $purposeValue = $purpose instanceof SignalPurpose ? $purpose->value : $purpose;

        return in_array($purposeValue, $this->resolvedPurposes(), true);
    }

    private function resolvedExpiresAt(): ?CarbonImmutable
    {
        $raw = $this->attributes['expires_at'] ?? null;

        if ($raw === null) {
            return null;
        }

        if (is_string($raw)) {
            if ($this->cachedExpiresAtRaw === $raw && $this->cachedExpiresAt instanceof CarbonImmutable) {
                return $this->cachedExpiresAt;
            }

            $parsed = $this->expires_at;
            $this->cachedExpiresAtRaw = $raw;
            $this->cachedExpiresAt = $parsed;

            return $parsed;
        }

        return $this->expires_at;
    }

    /** @return list<string> */
    private function resolvedPurposes(): array
    {
        $raw = $this->attributes['purposes'] ?? null;

        if (is_string($raw)) {
            if ($this->cachedPurposesRaw === $raw && $this->cachedPurposes !== null) {
                return $this->cachedPurposes;
            }

            $decoded = json_decode($raw, true);
            $purposes = is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
            $this->cachedPurposesRaw = $raw;
            $this->cachedPurposes = $purposes;

            return $purposes;
        }

        $purposes = $this->getAttribute('purposes');

        return is_array($purposes) ? array_values(array_filter($purposes, 'is_string')) : [];
    }
}
