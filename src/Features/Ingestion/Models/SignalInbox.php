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
 * @property string|null $consent_id
 * @property string $consent_basis
 * @property string|null $consent_revision
 * @property string $ingestion_source
 * @property string $idempotency_key
 * @property array<string, mixed>|null $payload
 * @property string $status
 * @property int $attempts
 * @property CarbonImmutable $available_at
 * @property CarbonImmutable|null $processed_at
 * @property string|null $event_id
 * @property string|null $failure_code
 * @property CarbonImmutable $occurred_at
 */
final class SignalInbox extends Model
{
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;

    protected static string $ownerScopeConfigKey = 'signals.owner';

    protected $fillable = ['tracked_property_id', 'owner_type', 'owner_id', 'consent_id', 'consent_basis', 'consent_revision', 'ingestion_source', 'idempotency_key', 'payload', 'status', 'attempts', 'available_at', 'processed_at', 'event_id', 'failure_code', 'occurred_at'];

    protected $hidden = ['consent_revision'];

    protected $casts = ['payload' => 'array', 'attempts' => 'integer', 'available_at' => 'immutable_datetime', 'processed_at' => 'immutable_datetime', 'occurred_at' => 'immutable_datetime'];

    public function getTable(): string
    {
        return config('signals.database.tables.inbox', config('signals.database.table_prefix', 'signal_') . 'inbox');
    }
}
