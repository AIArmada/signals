<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Models;

use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Signals\Features\Ingestion\Actions\DetachDeletedTelemetry;
use AIArmada\Signals\Features\Ingestion\Support\SignalOwnershipGuard;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property string $tracked_property_id
 * @property string|null $consent_id
 * @property string $consent_basis
 * @property string|null $external_id
 * @property string|null $anonymous_id
 * @property list<string>|null $anonymous_aliases
 * @property string|null $email
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string|null $auth_user_type
 * @property string|null $auth_user_id
 * @property array<string, mixed>|null $traits
 * @property CarbonImmutable|null $first_seen_at
 * @property CarbonImmutable|null $last_seen_at
 * @property-read TrackedProperty $trackedProperty
 * @property-read Collection<int, SignalSession> $sessions
 * @property-read Collection<int, SignalEvent> $events
 */
final class SignalIdentity extends Model
{
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;

    protected $table = 'signal_identities';

    protected static string $ownerScopeConfigKey = 'signals.owner';

    /** @var list<string> */
    protected $fillable = [
        'tracked_property_id',
        'consent_id',
        'consent_basis',
        'external_id',
        'anonymous_id',
        'anonymous_aliases',
        'email',
        'traits',
        'first_seen_at',
        'last_seen_at',
        'auth_user_type',
        'auth_user_id',
        'owner_type',
        'owner_id',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'traits' => 'array',
        'anonymous_aliases' => 'array',
        'first_seen_at' => 'immutable_datetime',
        'last_seen_at' => 'immutable_datetime',
    ];

    /**
     * @param  Builder<SignalIdentity>  $query
     * @param  list<string>  $identifiers
     * @return Builder<SignalIdentity>
     */
    public function scopeMatchingAnonymousIds(Builder $query, array $identifiers): Builder
    {
        return $query->where(function (Builder $matching) use ($identifiers): void {
            $matching->whereIn('anonymous_id', $identifiers);

            foreach ($identifiers as $identifier) {
                $matching->orWhereJsonContains('anonymous_aliases', $identifier);
            }
        });
    }

    public function getTable(): string
    {
        $tables = config('signals.database.tables', []);
        $prefix = config('signals.database.table_prefix', 'signal_');

        return $tables['identities'] ?? $prefix . 'identities';
    }

    /**
     * @return BelongsTo<TrackedProperty, $this>
     */
    public function trackedProperty(): BelongsTo
    {
        return $this->belongsTo(TrackedProperty::class, 'tracked_property_id');
    }

    /**
     * @return HasMany<SignalSession, $this>
     */
    public function sessions(): HasMany
    {
        return $this->hasMany(SignalSession::class, 'signal_identity_id');
    }

    /**
     * @return HasMany<SignalEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(SignalEvent::class, 'signal_identity_id');
    }

    protected static function booted(): void
    {
        static::saving(function (SignalIdentity $identity): void {
            SignalOwnershipGuard::assertIdentityWrite($identity);
        });

        static::deleting(function (SignalIdentity $identity): void {
            app(DetachDeletedTelemetry::class)->identity((string) $identity->getKey());
        });
    }
}
