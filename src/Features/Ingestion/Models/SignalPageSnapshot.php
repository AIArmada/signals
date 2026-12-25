<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Models;

use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * @property string $id
 * @property string $tracked_property_id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string $path
 * @property string $page_version
 * @property string $viewport_bucket
 * @property int $viewport_width
 * @property int $viewport_height
 * @property int|null $document_width
 * @property int|null $document_height
 * @property int|null $image_width
 * @property int|null $image_height
 * @property array<string, array{x: int, y: int, width: int, height: int}>|null $element_bounds
 * @property PageSnapshotStatus $status
 * @property string|null $disk
 * @property string|null $storage_path
 * @property string|null $checksum
 * @property int|null $size_bytes
 * @property int $attempts
 * @property string|null $claim_token
 * @property string|null $failure_code
 * @property CarbonImmutable $requested_at
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $captured_at
 * @property CarbonImmutable|null $failed_at
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read TrackedProperty $trackedProperty
 */
final class SignalPageSnapshot extends Model
{
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;

    public const int MAX_ATTEMPTS = 3;

    protected static string $ownerScopeConfigKey = 'signals.owner';

    /** @var list<string> */
    protected $fillable = [
        'tracked_property_id',
        'owner_type',
        'owner_id',
        'path',
        'page_version',
        'viewport_bucket',
        'viewport_width',
        'viewport_height',
        'document_width',
        'document_height',
        'image_width',
        'image_height',
        'element_bounds',
        'status',
        'disk',
        'storage_path',
        'checksum',
        'size_bytes',
        'attempts',
        'claim_token',
        'failure_code',
        'requested_at',
        'started_at',
        'captured_at',
        'failed_at',
        'expires_at',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => 'pending',
        'attempts' => 0,
    ];

    /** @var array<string, string> */
    protected $casts = [
        'viewport_width' => 'integer',
        'viewport_height' => 'integer',
        'document_width' => 'integer',
        'document_height' => 'integer',
        'image_width' => 'integer',
        'image_height' => 'integer',
        'element_bounds' => 'array',
        'status' => PageSnapshotStatus::class,
        'size_bytes' => 'integer',
        'attempts' => 'integer',
        'requested_at' => 'immutable_datetime',
        'started_at' => 'immutable_datetime',
        'captured_at' => 'immutable_datetime',
        'failed_at' => 'immutable_datetime',
        'expires_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function getTable(): string
    {
        $tables = config('signals.database.tables', []);
        $prefix = config('signals.database.table_prefix', 'signal_');

        return is_array($tables) && is_string($tables['page_snapshots'] ?? null)
            ? $tables['page_snapshots']
            : $prefix . 'page_snapshots';
    }

    /**
     * @return BelongsTo<TrackedProperty, $this>
     */
    public function trackedProperty(): BelongsTo
    {
        return $this->belongsTo(TrackedProperty::class, 'tracked_property_id');
    }

    public function beginCaptureCycle(CarbonImmutable $now): void
    {
        if (! in_array($this->status, [PageSnapshotStatus::Pending, PageSnapshotStatus::Ready, PageSnapshotStatus::Failed], true)) {
            throw new InvalidArgumentException('Only pending, ready or failed snapshots can begin a capture cycle.');
        }

        $this->forceFill([
            'status' => PageSnapshotStatus::Pending,
            'attempts' => 0,
            'claim_token' => null,
            'failure_code' => null,
            'requested_at' => $now,
            'started_at' => null,
            'failed_at' => null,
            'expires_at' => null,
        ]);
    }

    public function claim(CarbonImmutable $now): string
    {
        if ($this->status !== PageSnapshotStatus::Pending) {
            throw new InvalidArgumentException('Only pending snapshots can be claimed.');
        }

        if ($this->attempts >= self::MAX_ATTEMPTS) {
            throw new InvalidArgumentException('Page snapshot capture attempts are exhausted.');
        }

        $token = (string) Str::uuid();
        $this->forceFill([
            'status' => PageSnapshotStatus::Capturing,
            'attempts' => $this->attempts + 1,
            'claim_token' => $token,
            'failure_code' => null,
            'started_at' => $now,
            'failed_at' => null,
        ]);

        return $token;
    }

    /**
     * @param  array{disk: string, storage_path: string, checksum: string, size_bytes: int, image_width: int, image_height: int, document_width: int, document_height: int, element_bounds: array<string, array{x: int, y: int, width: int, height: int}>}  $attributes
     */
    public function publish(string $claimToken, array $attributes, int $retentionDays, CarbonImmutable $now): bool
    {
        if ($this->status !== PageSnapshotStatus::Capturing || $this->claim_token === null || ! hash_equals($this->claim_token, $claimToken)) {
            return false;
        }

        $this->forceFill([
            ...$attributes,
            'status' => PageSnapshotStatus::Ready,
            'claim_token' => null,
            'failure_code' => null,
            'captured_at' => $now,
            'expires_at' => $now->addDays($retentionDays),
        ]);

        return true;
    }

    public function fail(string $claimToken, string $failureCode, CarbonImmutable $now): bool
    {
        if ($this->status !== PageSnapshotStatus::Capturing || $this->claim_token === null || ! hash_equals($this->claim_token, $claimToken)) {
            return false;
        }

        if (preg_match('/\A[a-z0-9_.-]{1,64}\z/', $failureCode) !== 1) {
            throw new InvalidArgumentException('Page snapshot failure code is invalid.');
        }

        $this->forceFill([
            'status' => PageSnapshotStatus::Failed,
            'claim_token' => null,
            'failure_code' => $failureCode,
            'failed_at' => $now,
        ]);

        return true;
    }

    public function requeue(string $claimToken): bool
    {
        if ($this->status !== PageSnapshotStatus::Capturing || $this->claim_token === null || ! hash_equals($this->claim_token, $claimToken)) {
            return false;
        }

        $this->forceFill([
            'status' => PageSnapshotStatus::Pending,
            'claim_token' => null,
            'started_at' => null,
            'failure_code' => null,
        ]);

        return true;
    }

    public function recoverStaleClaim(CarbonImmutable $now, int $staleSeconds): bool
    {
        if ($this->status !== PageSnapshotStatus::Capturing || $this->started_at === null || $this->started_at->greaterThan($now->subSeconds(max(1, $staleSeconds)))) {
            return false;
        }

        if ($this->attempts >= self::MAX_ATTEMPTS) {
            $this->forceFill([
                'status' => PageSnapshotStatus::Failed,
                'claim_token' => null,
                'failure_code' => 'capture_abandoned',
                'failed_at' => $now,
            ]);

            return true;
        }

        $this->forceFill([
            'status' => PageSnapshotStatus::Pending,
            'claim_token' => null,
            'started_at' => null,
            'failure_code' => 'capture_abandoned',
        ]);

        return true;
    }

    /**
     * @return array{disk: string, path: string}|null
     */
    public function storedImageArtifact(string $fallbackDisk): ?array
    {
        if (! is_string($this->storage_path) || $this->storage_path === '') {
            return null;
        }

        return [
            'disk' => is_string($this->disk) && $this->disk !== '' ? $this->disk : $fallbackDisk,
            'path' => $this->storage_path,
        ];
    }

    public function clearStoredImageMetadata(): void
    {
        $this->forceFill([
            'disk' => null,
            'storage_path' => null,
            'checksum' => null,
            'size_bytes' => null,
            'image_width' => null,
            'image_height' => null,
            'document_width' => null,
            'document_height' => null,
            'element_bounds' => null,
        ]);
    }

    public function beginDeletion(CarbonImmutable $now): void
    {
        if (! in_array($this->status, [PageSnapshotStatus::Pending, PageSnapshotStatus::Ready, PageSnapshotStatus::Failed], true)) {
            return;
        }

        $this->forceFill([
            'status' => PageSnapshotStatus::Deleting,
            'claim_token' => null,
        ]);
    }

    public function isExpired(?CarbonImmutable $now = null): bool
    {
        return $this->expires_at === null || $this->expires_at->lessThanOrEqualTo($now ?? CarbonImmutable::now());
    }
}
