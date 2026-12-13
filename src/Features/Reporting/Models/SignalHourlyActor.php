<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Models;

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
 * @property CarbonImmutable $hour_start
 * @property string $actor_kind
 * @property string $actor_id
 * @property bool $converted
 */
final class SignalHourlyActor extends Model
{
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;

    protected static string $ownerScopeConfigKey = 'signals.owner';

    /** @var list<string> */
    protected $fillable = [
        'tracked_property_id',
        'owner_type',
        'owner_id',
        'hour_start',
        'actor_kind',
        'actor_id',
        'converted',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'hour_start' => 'immutable_datetime',
        'converted' => 'boolean',
    ];

    public function getTable(): string
    {
        $tables = config('signals.database.tables', []);
        $prefix = config('signals.database.table_prefix', 'signal_');

        return $tables['hourly_actors'] ?? $prefix . 'hourly_actors';
    }
}
