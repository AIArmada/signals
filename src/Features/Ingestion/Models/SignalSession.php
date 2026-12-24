<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Models;

use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Signals\Features\Ingestion\Actions\DetachDeletedTelemetry;
use AIArmada\Signals\Features\Ingestion\Extensions\DevicesReportService;
use AIArmada\Signals\Features\Ingestion\Extensions\JourneyReportService;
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
 * @property string|null $signal_identity_id
 * @property string|null $session_identifier
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable|null $ended_at
 * @property int $duration_milliseconds
 * @property int $active_duration_milliseconds
 * @property string|null $entry_path
 * @property string|null $exit_path
 * @property string|null $country_code
 * @property string|null $country_source
 * @property float|null $latitude
 * @property float|null $longitude
 * @property int|null $accuracy_meters
 * @property string|null $geolocation_source
 * @property CarbonImmutable|null $geolocation_captured_at
 * @property string|null $resolved_country_code
 * @property string|null $resolved_country_name
 * @property string|null $resolved_state
 * @property string|null $resolved_city
 * @property string|null $resolved_postcode
 * @property string|null $resolved_formatted_address
 * @property string|null $reverse_geocode_provider
 * @property CarbonImmutable|null $reverse_geocoded_at
 * @property string|null $device_type
 * @property string|null $device_brand
 * @property string|null $device_model
 * @property string|null $browser
 * @property string|null $browser_version
 * @property string|null $os
 * @property string|null $os_version
 * @property CarbonImmutable|null $identified_as_bot_at
 * @property string|null $ip_address
 * @property string|null $referrer
 * @property string|null $utm_source
 * @property string|null $utm_medium
 * @property string|null $utm_campaign
 * @property string|null $utm_content
 * @property string|null $utm_term
 * @property CarbonImmutable|null $bounced_at
 * @property-read TrackedProperty $trackedProperty
 * @property-read SignalIdentity|null $identity
 * @property-read Collection<int, SignalEvent> $events
 */
final class SignalSession extends Model
{
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;

    protected $table = 'signal_sessions';

    protected static string $ownerScopeConfigKey = 'signals.owner';

    /** @var list<string> */
    protected $fillable = [
        'tracked_property_id',
        'consent_id',
        'consent_basis',
        'signal_identity_id',
        'session_identifier',
        'started_at',
        'ended_at',
        'duration_milliseconds',
        'active_duration_milliseconds',
        'entry_path',
        'exit_path',
        'country_code',
        'country_source',
        'latitude',
        'longitude',
        'accuracy_meters',
        'geolocation_source',
        'geolocation_captured_at',
        'resolved_country_code',
        'resolved_country_name',
        'resolved_state',
        'resolved_city',
        'resolved_postcode',
        'resolved_formatted_address',
        'reverse_geocode_provider',
        'reverse_geocoded_at',
        'device_type',
        'device_brand',
        'device_model',
        'browser',
        'browser_version',
        'os',
        'os_version',
        'identified_as_bot_at',
        'ip_address',
        'referrer',
        'utm_source',
        'utm_medium',
        'utm_campaign',
        'utm_content',
        'utm_term',
        'bounced_at',
        'owner_type',
        'owner_id',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'started_at' => 'immutable_datetime',
        'ended_at' => 'immutable_datetime',
        'duration_milliseconds' => 'integer',
        'active_duration_milliseconds' => 'integer',
        'bounced_at' => 'immutable_datetime',
        'identified_as_bot_at' => 'immutable_datetime',
        'latitude' => 'float',
        'longitude' => 'float',
        'accuracy_meters' => 'integer',
        'geolocation_captured_at' => 'immutable_datetime',
        'reverse_geocoded_at' => 'immutable_datetime',
    ];

    /**
     * @return Builder<SignalSession>
     */
    public static function deviceTypeRows(
        ?string $trackedPropertyId = null,
        ?string $from = null,
        ?string $until = null,
        ?string $signalSegmentId = null,
        bool $excludeBots = true,
    ): Builder {
        return app(DevicesReportService::class)->getDeviceTypeQuery($trackedPropertyId, $from, $until, $signalSegmentId, $excludeBots);
    }

    /**
     * @return Builder<SignalSession>
     */
    public static function browserRows(
        ?string $trackedPropertyId = null,
        ?string $from = null,
        ?string $until = null,
        ?string $signalSegmentId = null,
        bool $excludeBots = true,
    ): Builder {
        return app(DevicesReportService::class)->getBrowserQuery($trackedPropertyId, $from, $until, $signalSegmentId, $excludeBots);
    }

    /**
     * @return Builder<SignalSession>
     */
    public static function operatingSystemRows(
        ?string $trackedPropertyId = null,
        ?string $from = null,
        ?string $until = null,
        ?string $signalSegmentId = null,
        bool $excludeBots = true,
    ): Builder {
        return app(DevicesReportService::class)->getOsQuery($trackedPropertyId, $from, $until, $signalSegmentId, $excludeBots);
    }

    /**
     * @return Builder<SignalSession>
     */
    public static function brandModelRows(
        ?string $trackedPropertyId = null,
        ?string $from = null,
        ?string $until = null,
        ?string $signalSegmentId = null,
        bool $excludeBots = true,
    ): Builder {
        return app(DevicesReportService::class)->getBrandModelQuery($trackedPropertyId, $from, $until, $signalSegmentId, $excludeBots);
    }

    /**
     * @return Builder<SignalSession>
     */
    public static function journeyRows(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null, ?string $savedReportId = null): Builder
    {
        return app(JourneyReportService::class)->getTableQuery($trackedPropertyId, $from, $until, $signalSegmentId, $savedReportId);
    }

    public function getTable(): string
    {
        $tables = config('signals.database.tables', []);
        $prefix = config('signals.database.table_prefix', 'signal_');

        return $tables['sessions'] ?? $prefix . 'sessions';
    }

    /**
     * @return BelongsTo<TrackedProperty, $this>
     */
    public function trackedProperty(): BelongsTo
    {
        return $this->belongsTo(TrackedProperty::class, 'tracked_property_id');
    }

    /**
     * @return BelongsTo<SignalIdentity, $this>
     */
    public function identity(): BelongsTo
    {
        return $this->belongsTo(SignalIdentity::class, 'signal_identity_id');
    }

    /**
     * @return HasMany<SignalEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(SignalEvent::class, 'signal_session_id');
    }

    protected static function booted(): void
    {
        static::saving(function (SignalSession $session): void {
            SignalOwnershipGuard::assertSessionWrite($session);
        });

        static::deleting(function (SignalSession $session): void {
            app(DetachDeletedTelemetry::class)->session((string) $session->getKey());
        });
    }
}
