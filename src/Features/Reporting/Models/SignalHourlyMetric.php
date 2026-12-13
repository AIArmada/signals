<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Models;

use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Signals\Features\Ingestion\Api\TelemetryRead;
use AIArmada\Signals\Support\SignalCurrency;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * @property string $id
 * @property string $tracked_property_id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property CarbonImmutable $hour_start
 * @property int $unique_identities
 * @property int $unique_visitors
 * @property int $unlinked_visitors
 * @property int $sessions
 * @property int $bounced_sessions
 * @property int $page_views
 * @property int $screen_views
 * @property int $events
 * @property int $conversions
 * @property int $converted_visitors
 * @property int $unlinked_converted_visitors
 * @property int $active_duration_milliseconds
 * @property int $revenue_minor
 * @property int $refunded_minor
 * @property string $currency
 */
final class SignalHourlyMetric extends Model
{
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;

    protected $table = 'signal_hourly_metrics';

    protected static string $ownerScopeConfigKey = 'signals.owner';

    /** @var list<string> */
    protected $fillable = [
        'tracked_property_id',
        'hour_start',
        'unique_identities',
        'unique_visitors',
        'unlinked_visitors',
        'sessions',
        'bounced_sessions',
        'page_views',
        'screen_views',
        'events',
        'conversions',
        'converted_visitors',
        'unlinked_converted_visitors',
        'active_duration_milliseconds',
        'revenue_minor',
        'refunded_minor',
        'currency',
        'owner_type',
        'owner_id',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'unique_identities' => 'integer',
        'unique_visitors' => 'integer',
        'unlinked_visitors' => 'integer',
        'sessions' => 'integer',
        'bounced_sessions' => 'integer',
        'page_views' => 'integer',
        'screen_views' => 'integer',
        'events' => 'integer',
        'conversions' => 'integer',
        'converted_visitors' => 'integer',
        'unlinked_converted_visitors' => 'integer',
        'active_duration_milliseconds' => 'integer',
        'revenue_minor' => 'integer',
        'refunded_minor' => 'integer',
        'hour_start' => 'immutable_datetime',
    ];

    public function getTable(): string
    {
        $tables = config('signals.database.tables', []);
        $prefix = config('signals.database.table_prefix', 'signal_');

        return $tables['hourly_metrics'] ?? $prefix . 'hourly_metrics';
    }

    protected static function booted(): void
    {
        static::saving(function (SignalHourlyMetric $metric): void {
            $propertyCurrency = app(TelemetryRead::class)->propertyCurrencyForWrite((string) $metric->tracked_property_id);
            $metricCurrency = SignalCurrency::normalize($metric->currency);

            if ($metricCurrency !== null && $metricCurrency !== $propertyCurrency && ((int) $metric->revenue_minor !== 0 || (int) ($metric->refunded_minor ?? 0) !== 0)) {
                throw new InvalidArgumentException(sprintf(
                    'Signal hourly metric revenue in [%s] cannot be recorded on a tracked property reporting in [%s].',
                    $metricCurrency,
                    $propertyCurrency,
                ));
            }

            $metric->currency = $propertyCurrency;
        });
    }
}
