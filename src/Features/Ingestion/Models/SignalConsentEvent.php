<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Models;

use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * @property string $id
 * @property string $tracked_property_id
 * @property string $consent_id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string $subject_hash
 * @property string $event_type
 * @property string|null $previous_status
 * @property string $status
 * @property list<string>|null $previous_purposes
 * @property list<string> $purposes
 * @property string|null $policy_version
 * @property string|null $decision_method
 * @property string|null $locale
 * @property string|null $jurisdiction
 * @property string|null $legal_basis
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable $occurred_at
 * @property CarbonImmutable $created_at
 */
final class SignalConsentEvent extends Model
{
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;

    public const null UPDATED_AT = null;

    protected static string $ownerScopeConfigKey = 'signals.owner';

    /** @var list<string> */
    protected $fillable = [
        'tracked_property_id',
        'consent_id',
        'owner_type',
        'owner_id',
        'subject_hash',
        'event_type',
        'previous_status',
        'status',
        'previous_purposes',
        'purposes',
        'policy_version',
        'decision_method',
        'locale',
        'jurisdiction',
        'legal_basis',
        'expires_at',
        'occurred_at',
        'created_at',
    ];

    /** @var list<string> */
    protected $hidden = ['subject_hash'];

    public function getTable(): string
    {
        return config('signals.database.tables.consent_events', config('signals.database.table_prefix', 'signal_') . 'consent_events');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'previous_purposes' => 'array',
            'purposes' => 'array',
            'expires_at' => 'immutable_datetime',
            'occurred_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('Signal consent events are append-only and cannot be updated.');
        });

        static::deleting(static function (): never {
            throw new LogicException('Signal consent events are append-only and cannot be deleted.');
        });
    }
}
