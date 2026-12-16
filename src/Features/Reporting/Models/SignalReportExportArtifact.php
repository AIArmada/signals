<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Models;

use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Signals\Features\Reporting\Support\ReportExportArtifactStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string $export_id
 * @property string $claim_token
 * @property string $storage_path
 * @property ReportExportArtifactStatus $status
 * @property int|null $content_bytes
 * @property CarbonImmutable|null $lease_until
 * @property string|null $cleanup_token
 * @property int $cleanup_attempts
 * @property CarbonImmutable|null $cleanup_available_at
 * @property string|null $last_failure_code
 * @property CarbonImmutable|null $retired_at
 * @property CarbonImmutable|null $purged_at
 * @property CarbonImmutable|null $write_started_at
 * @property CarbonImmutable|null $writer_terminated_at
 */
final class SignalReportExportArtifact extends Model
{
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;

    protected static string $ownerScopeConfigKey = 'signals.owner';

    protected $fillable = [
        'owner_type', 'owner_id', 'export_id', 'claim_token', 'storage_path', 'status',
        'content_bytes', 'lease_until', 'cleanup_token', 'cleanup_attempts',
        'cleanup_available_at', 'last_failure_code', 'retired_at', 'purged_at',
        'write_started_at', 'writer_terminated_at',
    ];

    protected $hidden = ['storage_path', 'cleanup_token'];

    protected $casts = [
        'status' => ReportExportArtifactStatus::class,
        'content_bytes' => 'integer',
        'cleanup_attempts' => 'integer',
        'lease_until' => 'immutable_datetime',
        'cleanup_available_at' => 'immutable_datetime',
        'retired_at' => 'immutable_datetime',
        'purged_at' => 'immutable_datetime',
        'write_started_at' => 'immutable_datetime',
        'writer_terminated_at' => 'immutable_datetime',
    ];

    public function getTable(): string
    {
        return config('signals.database.tables.report_export_artifacts', 'signal_report_export_artifacts');
    }
}
