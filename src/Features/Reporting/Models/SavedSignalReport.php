<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Models;

use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeKey;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Ingestion\Api\TelemetryRead;
use AIArmada\Signals\Support\SavedSignalReportDefinition;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use InvalidArgumentException;
use OwenIt\Auditing\Contracts\Auditable;
use RuntimeException;

/**
 * @property string $id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string|null $tracked_property_id
 * @property string|null $signal_segment_id
 * @property string $name
 * @property string $slug
 * @property string $report_type
 * @property string|null $description
 * @property array<int, array<string, mixed>>|null $filters
 * @property array<string, mixed>|null $settings
 * @property bool $is_shared
 * @property bool $is_active
 * @property-read SignalSegment|null $segment
 */
final class SavedSignalReport extends Model implements Auditable
{
    use HasCommerceAudit;
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasOwnerScopeKey;
    use HasUuids;
    use LogsCommerceActivity;

    protected $table = 'signal_saved_reports';

    protected static string $ownerScopeConfigKey = 'signals.owner';

    /** @var list<string> */
    protected $fillable = [
        'tracked_property_id',
        'signal_segment_id',
        'name',
        'slug',
        'report_type',
        'description',
        'filters',
        'settings',
        'is_shared',
        'is_active',
        'owner_type',
        'owner_id',
    ];

    public function getAuditInclude(): array
    {
        return [
            'tracked_property_id',
            'signal_segment_id',
            'name',
            'slug',
            'report_type',
            'description',
            'filters',
            'settings',
            'is_shared',
            'is_active',
            'owner_type',
            'owner_id',
        ];
    }

    /** @var array<string, string> */
    protected $casts = [
        'filters' => 'array',
        'settings' => 'array',
        'is_shared' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function definitionFingerprint(): string
    {
        return hash('sha256', json_encode([$this->report_type, $this->tracked_property_id, $this->signal_segment_id, $this->normalizedSettings()], JSON_THROW_ON_ERROR));
    }

    public function queryForPeriod(string $from, string $until, ?string $propertyId = null, ?string $segmentId = null): AnalyticsQuery
    {
        if (! $this->is_active || ! SavedSignalReportDefinition::isSupportedReportType($this->report_type)
            || ($propertyId !== null && $this->tracked_property_id !== null && $propertyId !== $this->tracked_property_id)
            || ($segmentId !== null && $this->signal_segment_id !== null && $segmentId !== $this->signal_segment_id)) {
            throw new InvalidArgumentException('The selected filters conflict with the saved report.');
        }

        return AnalyticsQuery::fromSettings(
            $from,
            $until,
            $this->tracked_property_id ?? $propertyId,
            $this->signal_segment_id ?? $segmentId,
            $this->report_type === 'event_explorer' ? $this->normalizedSettings() : []
        );
    }

    public static function ownerScopingEnabled(): bool
    {
        return static::resolveOwnerScopeConfig()->enabled;
    }

    public function getTable(): string
    {
        $tables = config('signals.database.tables', []);
        $prefix = config('signals.database.table_prefix', 'signal_');

        return $tables['saved_reports'] ?? $prefix . 'saved_reports';
    }

    /**
     * @return BelongsTo<SignalSegment, $this>
     */
    public function segment(): BelongsTo
    {
        return $this->belongsTo(SignalSegment::class, 'signal_segment_id');
    }

    protected static function booted(): void
    {
        static::saving(function (SavedSignalReport $report): void {
            if (! SavedSignalReportDefinition::isSupportedReportType($report->report_type)) {
                throw new InvalidArgumentException("Invalid saved signal report type [{$report->report_type}].");
            }

            if ($report->tracked_property_id !== null && ! Str::isUuid($report->tracked_property_id)) {
                throw new InvalidArgumentException('Invalid tracked_property_id: expected a UUID.');
            }

            if ($report->signal_segment_id !== null && ! Str::isUuid($report->signal_segment_id)) {
                throw new InvalidArgumentException('Invalid signal_segment_id: expected a UUID.');
            }

            $report->filters = SavedSignalReportDefinition::normalizeFilters($report->filters);
            $report->settings = SavedSignalReportDefinition::normalizeSettings($report->report_type, $report->settings);

            if ($report->report_type === 'event_explorer') {
                $settings = $report->normalizedSettings();
                $range = AnalyticsQuery::templateDateRange($settings);
                $filters = $report->normalizedFilters();

                if (isset($filters['date_from'], $filters['date_to'])) {
                    $range = ['from' => $filters['date_from'], 'until' => $filters['date_to']];
                }

                AnalyticsQuery::fromSettings($range['from'], $range['until'], $report->tracked_property_id, $report->signal_segment_id, $settings);
            }

            if (! self::ownerScopingEnabled()) {
                return;
            }

            $owner = OwnerContext::resolve();

            if ($owner === null && ! OwnerContext::isExplicitGlobal()) {
                throw new RuntimeException('Owner scoping is enabled but no owner or explicit global context was resolved while saving a saved signal report.');
            }

            if ($report->tracked_property_id !== null) {
                $propertyExists = app(TelemetryRead::class)->propertyCurrency((string) $report->tracked_property_id) !== null;

                if (! $propertyExists) {
                    throw new RuntimeException('Invalid tracked_property_id: does not belong to the current owner scope.');
                }
            }

            if ($report->signal_segment_id !== null) {
                $segmentQuery = SignalSegment::query();
                $segmentExists = ($owner === null
                    ? $segmentQuery->globalOnly()
                    : $segmentQuery->forOwner($owner, includeGlobal: false))
                    ->whereKey($report->signal_segment_id)
                    ->exists();

                if (! $segmentExists) {
                    throw new RuntimeException('Invalid signal_segment_id: does not belong to the current owner scope.');
                }
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function normalizedFilters(): array
    {
        return SavedSignalReportDefinition::filtersToMap($this->filters);
    }

    /**
     * @return array<string, mixed>
     */
    public function normalizedSettings(): array
    {
        return SavedSignalReportDefinition::normalizeSettings($this->report_type, $this->settings) ?? [];
    }

    protected function getActivityLogName(): string
    {
        return 'signals';
    }
}
