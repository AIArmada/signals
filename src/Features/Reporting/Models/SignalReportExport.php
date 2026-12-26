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
 * @property string $tracked_property_id
 * @property array{report_name: string, report_type?: string, fingerprint: string|null, report_id: string|null, from: string, until: string, segment_id: string|null, settings: array<string, mixed>} $query_specification
 * @property string $format
 * @property string $status
 * @property int $attempts
 * @property CarbonImmutable $available_at
 * @property CarbonImmutable $expires_at
 * @property int|null $row_count
 * @property int|null $content_bytes
 * @property string|null $claim_token
 * @property CarbonImmutable|null $lease_until
 * @property string|null $storage_path
 * @property CarbonImmutable|null $invalidated_at
 * @property string|null $failure_code
 * @property string|null $notification_channel
 * @property string|null $notification_destination
 * @property string|null $notification_status
 * @property int $notification_attempts
 * @property CarbonImmutable|null $notification_available_at
 * @property CarbonImmutable|null $notification_lease_until
 */
final class SignalReportExport extends Model
{
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasOwnerScopeKey;
    use HasUuids;

    protected static string $ownerScopeConfigKey = 'signals.owner';

    protected $fillable = [
        'requester_type', 'requester_id', 'tracked_property_id', 'query_specification', 'format',
        'status', 'attempts', 'available_at', 'expires_at', 'row_count', 'content_bytes', 'claim_token', 'lease_until',
        'storage_path', 'invalidated_at', 'failure_code',
        'notification_channel', 'notification_destination', 'notification_status', 'notification_attempts',
        'notification_available_at', 'notification_lease_until',
    ];

    protected $hidden = ['query_specification', 'claim_token', 'storage_path'];

    protected $casts = [
        'query_specification' => 'array',
        'attempts' => 'integer',
        'row_count' => 'integer',
        'content_bytes' => 'integer',
        'available_at' => 'immutable_datetime',
        'expires_at' => 'immutable_datetime',
        'lease_until' => 'immutable_datetime',
        'invalidated_at' => 'immutable_datetime',
        'notification_attempts' => 'integer',
        'notification_available_at' => 'immutable_datetime',
        'notification_lease_until' => 'immutable_datetime',
    ];

    public function getTable(): string
    {
        return config('signals.database.tables.report_exports', 'signal_report_exports');
    }
}
