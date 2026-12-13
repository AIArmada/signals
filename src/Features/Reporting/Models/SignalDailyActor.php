<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Models;

use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $tracked_property_id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string $date
 * @property string $actor_kind
 * @property string $actor_id
 * @property bool $converted
 */
final class SignalDailyActor extends Model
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
        'date',
        'actor_kind',
        'actor_id',
        'converted',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'date' => 'date:Y-m-d',
        'converted' => 'boolean',
    ];

    public function getTable(): string
    {
        $tables = config('signals.database.tables', []);
        $prefix = config('signals.database.table_prefix', 'signal_');

        return $tables['daily_actors'] ?? $prefix . 'daily_actors';
    }
}
