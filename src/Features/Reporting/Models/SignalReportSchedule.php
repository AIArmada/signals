<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Models;

use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeKey;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $requester_type
 * @property string $requester_id
 * @property string $saved_report_id
 * @property string $tracked_property_id
 * @property string $cadence
 * @property string $format
 * @property string|null $notification_channel
 * @property string|null $notification_destination
 * @property CarbonImmutable $next_at
 * @property CarbonImmutable $available_at
 * @property bool $is_active
 * @property int $attempts
 * @property string|null $last_export_id
 * @property string|null $failure_code
 */
final class SignalReportSchedule extends Model
{
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasOwnerScopeKey;
    use HasUuids;

    protected static string $ownerScopeConfigKey = 'signals.owner';

    protected $fillable = [
        'requester_type', 'requester_id', 'saved_report_id', 'tracked_property_id', 'cadence',
        'format', 'next_at', 'available_at', 'is_active', 'attempts', 'last_export_id', 'failure_code',
        'notification_channel', 'notification_destination',
    ];

    protected $casts = [
        'next_at' => 'immutable_datetime',
        'available_at' => 'immutable_datetime',
        'is_active' => 'boolean',
        'attempts' => 'integer',
    ];

    public function getTable(): string
    {
        return config('signals.database.tables.report_schedules', 'signal_report_schedules');
    }
}
