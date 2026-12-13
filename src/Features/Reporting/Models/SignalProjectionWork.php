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
 * @property CarbonImmutable $occurred_at
 * @property CarbonImmutable|null $session_started_at
 * @property string $work_kind
 * @property int $session_delta
 * @property int $bounced_delta
 * @property bool $daily_pending
 * @property bool $hourly_pending
 * @property bool $session_daily_pending
 * @property bool $session_hourly_pending
 */
final class SignalProjectionWork extends Model
{
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;

    public const string KIND_EVENT = 'event';

    public const string KIND_REBUILD = 'rebuild';

    protected static string $ownerScopeConfigKey = 'signals.owner';

    /** @var list<string> */
    protected $fillable = [
        'id',
        'tracked_property_id',
        'owner_type',
        'owner_id',
        'occurred_at',
        'session_started_at',
        'work_kind',
        'session_delta',
        'bounced_delta',
        'daily_pending',
        'hourly_pending',
        'session_daily_pending',
        'session_hourly_pending',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'occurred_at' => 'immutable_datetime',
        'session_started_at' => 'immutable_datetime',
        'session_delta' => 'integer',
        'bounced_delta' => 'integer',
        'daily_pending' => 'boolean',
        'hourly_pending' => 'boolean',
        'session_daily_pending' => 'boolean',
        'session_hourly_pending' => 'boolean',
    ];

    public function getTable(): string
    {
        return config('signals.database.tables.projection_work', config('signals.database.table_prefix', 'signal_') . 'projection_work');
    }
}
