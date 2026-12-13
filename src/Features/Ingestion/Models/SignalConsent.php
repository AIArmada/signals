<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Models;

use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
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
 * @property CarbonImmutable $decided_at
 * @property CarbonImmutable|null $expires_at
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
        'decided_at',
        'expires_at',
    ];

    protected $hidden = ['subject_hash', 'token_hash'];

    protected $casts = [
        'purposes' => 'array',
        'decided_at' => 'immutable_datetime',
        'expires_at' => 'immutable_datetime',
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

    public function allows(string $purpose, CarbonImmutable $now): bool
    {
        if (($this->attributes['status'] ?? null) !== 'granted') {
            return false;
        }

        $expiresAt = $this->resolvedExpiresAt();

        if ($expiresAt === null || ! $expiresAt->greaterThan($now)) {
            return false;
        }

        $purposes = $this->resolvedPurposes();

        return in_array('analytics', $purposes, true) && in_array($purpose, $purposes, true);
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
