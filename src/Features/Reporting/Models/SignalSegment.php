<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Models;

use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeKey;
use AIArmada\Signals\Features\Reporting\Actions\DetachDeletedSegment;
use AIArmada\Signals\Support\SignalCondition;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;
use OwenIt\Auditing\Contracts\Auditable;
use RuntimeException;

/**
 * @property string $id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string $name
 * @property string $slug
 * @property string|null $description
 * @property string $match_type
 * @property string $membership_type
 * @property int $lookback_days
 * @property int $minimum_events
 * @property array<int, array<string, mixed>>|null $conditions
 * @property bool $is_active
 * @property-read Collection<int, SavedSignalReport> $savedReports
 */
final class SignalSegment extends Model implements Auditable
{
    /** @var list<string> */
    private const SUPPORTED_MATCH_TYPES = [
        'all',
        'any',
    ];

    use HasCommerceAudit;
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasOwnerScopeKey;
    use HasUuids;
    use LogsCommerceActivity;

    protected $table = 'signal_segments';

    protected static string $ownerScopeConfigKey = 'signals.owner';

    /** @var list<string> */
    protected $fillable = [
        'name',
        'slug',
        'description',
        'match_type',
        'membership_type',
        'lookback_days',
        'minimum_events',
        'conditions',
        'is_active',
        'owner_type',
        'owner_id',
    ];

    public function getAuditInclude(): array
    {
        return [
            'name',
            'slug',
            'description',
            'match_type',
            'membership_type',
            'lookback_days',
            'minimum_events',
            'conditions',
            'is_active',
            'owner_type',
            'owner_id',
        ];
    }

    /** @var array<string, string> */
    protected $casts = [
        'conditions' => 'array',
        'lookback_days' => 'integer',
        'minimum_events' => 'integer',
        'is_active' => 'boolean',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'match_type' => 'all',
        'membership_type' => 'event',
        'lookback_days' => 30,
        'minimum_events' => 1,
        'is_active' => true,
    ];

    public function getTable(): string
    {
        $tables = config('signals.database.tables', []);
        $prefix = config('signals.database.table_prefix', 'signal_');

        return $tables['segments'] ?? $prefix . 'segments';
    }

    /**
     * @return HasMany<SavedSignalReport, $this>
     */
    public function savedReports(): HasMany
    {
        return $this->hasMany(SavedSignalReport::class, 'signal_segment_id');
    }

    protected static function booted(): void
    {
        static::saving(function (SignalSegment $segment): void {
            if (! self::ownerScopingEnabled()) {
                self::assertSegmentDefinitionIsValid($segment);

                return;
            }

            $owner = OwnerContext::resolve();

            if ($owner === null && ! OwnerContext::isExplicitGlobal()) {
                throw new RuntimeException('Owner scoping is enabled but no owner or explicit global context was resolved while saving a signal segment.');
            }

            self::assertSegmentDefinitionIsValid($segment);
        });

        static::deleting(function (SignalSegment $segment): void {
            app(DetachDeletedSegment::class)->handle((string) $segment->getKey());
        });
    }

    public static function ownerScopingEnabled(): bool
    {
        return static::resolveOwnerScopeConfig()->enabled;
    }

    private static function assertSegmentDefinitionIsValid(SignalSegment $segment): void
    {
        if (! in_array($segment->match_type, self::SUPPORTED_MATCH_TYPES, true)) {
            throw new InvalidArgumentException("Invalid signal segment match type [{$segment->match_type}].");
        }

        if (! in_array($segment->membership_type, ['event', 'cohort'], true)
            || $segment->lookback_days < 1 || $segment->lookback_days > 365
            || $segment->minimum_events < 1 || $segment->minimum_events > 100000) {
            throw new InvalidArgumentException('Invalid behavioral cohort definition.');
        }

        $conditions = $segment->getAttribute('conditions');

        if ($segment->membership_type === 'cohort' && ($conditions === null || $conditions === [])) {
            throw new InvalidArgumentException('A behavioral cohort requires at least one event condition.');
        }

        if ($conditions === null) {
            return;
        }

        if (! is_array($conditions)) {
            throw new InvalidArgumentException('Invalid signal segment conditions: expected an array of conditions.');
        }

        foreach ($conditions as $index => $condition) {
            if (! is_array($condition)) {
                throw new InvalidArgumentException("Invalid signal segment condition at index {$index}: each condition must be an array.");
            }

            $field = is_string($condition['field'] ?? null) ? mb_trim($condition['field']) : '';
            $operator = is_string($condition['operator'] ?? null) ? mb_trim($condition['operator']) : '';
            $value = is_string($condition['value'] ?? null) ? mb_trim($condition['value']) : '';

            if ($field === '' || ! self::isSupportedField($field)) {
                throw new InvalidArgumentException("Invalid signal segment condition at index {$index}: unsupported field [{$field}].");
            }

            if ($operator === '' || ! SignalCondition::isSupportedOperator($operator)) {
                throw new InvalidArgumentException("Invalid signal segment condition at index {$index}: unsupported operator [{$operator}].");
            }

            if ($value === '') {
                throw new InvalidArgumentException("Invalid signal segment condition at index {$index}: value is required.");
            }

            if (SignalCondition::operatorRequiresNumericComparison($operator) && ! SignalCondition::fieldSupportsNumericComparison($field)) {
                throw new InvalidArgumentException("Invalid signal segment condition at index {$index}: operator [{$operator}] requires a numeric field.");
            }

            if (SignalCondition::operatorRequiresNumericComparison($operator) && ! SignalCondition::numericComparisonValueIsValid($field, $value)) {
                throw new InvalidArgumentException("Invalid signal segment condition at index {$index}: invalid numeric comparison value.");
            }

            if ($operator === 'in' && array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $item): bool => $item !== '')) === []) {
                throw new InvalidArgumentException("Invalid signal segment condition at index {$index}: in-list conditions require at least one value.");
            }
        }
    }

    private static function isSupportedField(string $field): bool
    {
        return SignalCondition::isSupportedField($field);
    }

    protected function getActivityLogName(): string
    {
        return 'signals';
    }
}
