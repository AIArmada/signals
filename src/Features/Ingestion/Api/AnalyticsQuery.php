<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

use AIArmada\Signals\Support\SignalCondition;
use DateTimeImmutable;
use InvalidArgumentException;

final readonly class AnalyticsQuery
{
    public const array METRICS = ['count', 'visitors', 'sessions', 'conversions', 'conversion_rate', 'event_ratio', 'frequency', 'dau_wau', 'dau_mau', 'distinct', 'sum', 'avg', 'min', 'max', 'median', 'percentile'];

    public const array DIMENSIONS = ['day', 'event_name', 'event_category', 'tracked_property_id', 'path', 'source', 'medium', 'campaign', 'currency', 'heatmap_cell', 'scroll_depth', 'viewport_class', 'page_version', 'metric_name', 'metric_unit', 'release_version', 'client_origin', 'client_platform', 'client_family', 'client_transport', 'app_version', 'app_build', 'screen', 'network_type', 'interaction_key', 'error_kind', 'approximate_country', 'country_source', 'resolved_country', 'region', 'city', 'device_type', 'browser', 'os'];

    public const array PRECISE_GEOGRAPHY = ['resolved_country', 'region', 'city'];

    public const array SESSION_DIMENSIONS = ['approximate_country', 'country_source', 'resolved_country', 'region', 'city', 'device_type', 'browser', 'os'];

    public const array NUMERIC_FIELDS = ['active_duration_milliseconds', 'revenue_minor', 'refunded_minor', 'net_revenue_minor'];

    /** @var list<string> */
    public array $eventNames;

    /** @var list<string> */
    public array $dimensions;

    /** @var list<array{field: string, operator: string, value: string}> */
    public array $conditions;

    /**
     * @param  array<array-key, string>  $eventNames
     * @param  array<array-key, string>  $dimensions
     * @param  array<array-key, array{field: string, operator: string, value: string}>  $conditions
     */
    public function __construct(
        public string $from,
        public string $until,
        public ?string $propertyId = null,
        public ?string $segmentId = null,
        array $eventNames = [],
        public string $metric = 'count',
        public ?string $field = null,
        array $dimensions = [],
        array $conditions = [],
        public float $percentile = 95.0,
        public int $limit = 100,
    ) {
        if (self::validDate($from) === false || self::validDate($until) === false || $from > $until
            || (new DateTimeImmutable($from))->diff(new DateTimeImmutable($until))->days > 365) {
            throw new InvalidArgumentException('Analytics requires an ordered calendar range of at most 366 days.');
        }

        if (in_array($metric, self::METRICS, true) === false || $limit < 1 || $limit > 500
            || is_finite($percentile) === false || $percentile < 0 || $percentile > 100) {
            throw new InvalidArgumentException('Invalid analytics metric, percentile or result limit.');
        }

        if (array_is_list($dimensions) === false || count($dimensions) > 2 || count(array_unique($dimensions)) !== count($dimensions)) {
            throw new InvalidArgumentException('Analytics supports at most two distinct dimensions.');
        }

        foreach ($dimensions as $dimension) {
            if (in_array($dimension, self::DIMENSIONS, true) === false) {
                throw new InvalidArgumentException('Unsupported analytics dimension.');
            }
        }

        if (in_array('day', $dimensions, true) && $propertyId === null) {
            throw new InvalidArgumentException('A daily time series requires a tracked property.');
        }

        if (array_is_list($eventNames) === false || count($eventNames) > 50 || array_is_list($conditions) === false || count($conditions) > 20) {
            throw new InvalidArgumentException('Analytics event and condition limits exceeded.');
        }

        foreach ($eventNames as $name) {
            if ($name === '' || mb_strlen($name, '8bit') > 255 || preg_match('/\p{Cc}/u', $name) !== 0) {
                throw new InvalidArgumentException('Invalid analytics event name.');
            }
        }

        foreach ($conditions as $condition) {
            if (mb_strlen($condition['field'], '8bit') > 255 || mb_substr_count($condition['field'], '.') > 8 || SignalCondition::isSupportedField($condition['field']) === false || SignalCondition::isSupportedOperator($condition['operator']) === false
                || mb_trim($condition['value']) === '' || mb_strlen($condition['value'], '8bit') > 1024
                || (SignalCondition::operatorRequiresNumericComparison($condition['operator']) && SignalCondition::numericComparisonValueIsValid($condition['field'], $condition['value']) === false)) {
                throw new InvalidArgumentException('Unsupported analytics filter.');
            }
        }

        $this->eventNames = $eventNames;
        $this->dimensions = $dimensions;
        $this->conditions = $conditions;

        self::validateHeatmap($propertyId, $segmentId, $metric, $eventNames, $dimensions, $conditions);

        if (array_intersect($dimensions, self::PRECISE_GEOGRAPHY) !== [] && ($propertyId === null || $segmentId !== null || $conditions !== [] || $eventNames !== [] || array_diff($dimensions, self::PRECISE_GEOGRAPHY) !== [] || ! in_array($metric, ['count', 'sessions', 'visitors'], true))) {
            throw new InvalidArgumentException('Resolved geography requires one property, only geographic dimensions, and count, sessions or visitors without additional filters.');
        }

        $requiredDays = self::requiredCalendarDays($metric);

        if ($requiredDays !== null) {
            $days = (int) (new DateTimeImmutable($from))->diff(new DateTimeImmutable($until))->days + 1;

            if ($propertyId === null || $dimensions !== [] || $days !== $requiredDays) {
                throw new InvalidArgumentException('Stickiness requires one property, no breakdown, and exactly seven (DAU/WAU) or 30 (DAU/MAU) calendar days.');
            }
        }

        if ($metric === 'event_ratio' && (count($eventNames) !== 2 || count(array_unique($eventNames)) !== 2 || in_array('event_name', $dimensions, true) || in_array('event_category', $dimensions, true))) {
            throw new InvalidArgumentException('Event ratio requires two distinct ordered event names (numerator, denominator) without an event name or category breakdown.');
        }

        if ($metric === 'distinct') {
            if ($field === null || in_array($field, ['day', 'heatmap_cell', 'scroll_depth', ...self::PRECISE_GEOGRAPHY], true) || in_array($field, self::DIMENSIONS, true) === false) {
                throw new InvalidArgumentException('Distinct requires an allowed event dimension.');
            }
        } elseif (in_array($metric, ['sum', 'avg', 'min', 'max', 'median', 'percentile'], true)) {
            if ($field === null || (in_array($field, self::NUMERIC_FIELDS, true) === false && preg_match('/\Aproperties\.[a-zA-Z0-9_-]+(?:\.[a-zA-Z0-9_-]+){0,7}\z/', $field) !== 1)) {
                throw new InvalidArgumentException('A numeric analytics metric requires an allowed numeric field.');
            }

            if (in_array($field, ['revenue_minor', 'refunded_minor', 'net_revenue_minor'], true)
                && $propertyId === null && in_array('currency', $dimensions, true) === false) {
                throw new InvalidArgumentException('Monetary analytics requires a property or a currency breakdown.');
            }
        } elseif ($field !== null) {
            throw new InvalidArgumentException('This analytics metric does not accept a field.');
        }
    }

    /**
     * @param  list<string>  $eventNames
     * @param  list<string>  $dimensions
     * @param  list<array{field: string, operator: string, value: string}>  $conditions
     */
    private static function validateHeatmap(?string $propertyId, ?string $segmentId, string $metric, array $eventNames, array $dimensions, array $conditions): void
    {
        if (in_array('heatmap_cell', $dimensions, true) || in_array('scroll_depth', $dimensions, true)) {
            $scroll = in_array('scroll_depth', $dimensions, true);
            $required = ['path', 'properties.viewport_class', 'properties.page_version'];

            foreach ($conditions as $condition) {
                if ($condition['operator'] === 'equals') {
                    $required = array_values(array_diff($required, [$condition['field']]));
                }
            }

            if ($propertyId === null || $segmentId !== null || $metric !== ($scroll ? 'sessions' : 'count') || $eventNames !== [$scroll ? 'custom.engagement.heatmap_scroll' : 'custom.engagement.heatmap_click'] || $dimensions !== [$scroll ? 'scroll_depth' : 'heatmap_cell'] || count($conditions) !== 3 || $required !== []) {
                throw new InvalidArgumentException('Heatmaps require one property, the corresponding event and metric, exact path, viewport and page-version filters, and no segment.');
            }
        }
    }

    public function assertExportable(): void
    {
        if ($this->propertyId === null || array_intersect($this->dimensions, [...self::PRECISE_GEOGRAPHY, 'heatmap_cell', 'scroll_depth']) !== []) {
            throw new InvalidArgumentException('Asynchronous exports require one property and exclude experience recording and resolved geography.');
        }
    }

    public function previousPeriod(): self
    {
        $from = new DateTimeImmutable($this->from);
        $until = new DateTimeImmutable($this->until);
        $days = (int) $from->diff($until)->days + 1;

        return self::fromSettings($from->modify(sprintf('-%d days', $days))->format('Y-m-d'), $from->modify('-1 day')->format('Y-m-d'), $this->propertyId, $this->segmentId, $this->settings());
    }

    public static function requiredCalendarDays(string $metric): ?int
    {
        return match ($metric) {
            'dau_wau' => 7,
            'dau_mau' => 30,
            default => null,
        };
    }

    /** @param array<string, mixed> $settings
     * @return array{from: string, until: string}
     */
    public static function templateDateRange(array $settings): array
    {
        $metric = $settings['metric'] ?? 'count';
        $days = is_string($metric) ? (self::requiredCalendarDays($metric) ?? 1) : 1;

        return ['from' => '2000-01-01', 'until' => sprintf('2000-01-%02d', $days)];
    }

    /** @param  array<string, mixed>  $settings */
    public static function fromSettings(string $from, string $until, ?string $propertyId, ?string $segmentId, array $settings): self
    {
        $allowed = ['event_names', 'metric', 'field', 'dimensions', 'conditions', 'percentile', 'limit'];

        if (array_diff(array_keys($settings), $allowed) !== []) {
            throw new InvalidArgumentException('Unsupported analytics setting.');
        }

        $metric = $settings['metric'] ?? 'count';
        $field = $settings['field'] ?? null;
        $percentile = $settings['percentile'] ?? 95;
        $limit = filter_var($settings['limit'] ?? 100, FILTER_VALIDATE_INT);

        if (is_string($metric) === false || ($field !== null && is_string($field) === false) || is_numeric($percentile) === false || $limit === false) {
            throw new InvalidArgumentException('Invalid analytics settings.');
        }

        $conditions = $settings['conditions'] ?? [];
        $validated = [];

        if (is_array($conditions) === false || array_is_list($conditions) === false) {
            throw new InvalidArgumentException('Analytics conditions must be a list.');
        }

        foreach ($conditions as $condition) {
            if (is_array($condition) === false || is_string($condition['field'] ?? null) === false || is_string($condition['operator'] ?? null) === false || is_string($condition['value'] ?? null) === false) {
                throw new InvalidArgumentException('Invalid analytics condition.');
            }

            $validated[] = ['field' => $condition['field'], 'operator' => $condition['operator'], 'value' => $condition['value']];
        }

        return new self(
            $from,
            $until,
            $propertyId,
            $segmentId,
            self::strings($settings['event_names'] ?? []),
            $metric,
            $field === '' ? null : $field,
            self::strings($settings['dimensions'] ?? (self::requiredCalendarDays($metric) !== null || $metric === 'event_ratio' ? [] : ['event_name'])),
            $validated,
            (float) $percentile,
            $limit,
        );
    }

    /** @return array{event_names:list<string>,metric:string,field:string|null,dimensions:list<string>,conditions:list<array{field:string,operator:string,value:string}>,percentile:float,limit:int} */
    public function settings(): array
    {
        return [
            'event_names' => $this->eventNames, 'metric' => $this->metric, 'field' => $this->field,
            'dimensions' => $this->dimensions, 'conditions' => $this->conditions,
            'percentile' => $this->percentile, 'limit' => $this->limit,
        ];
    }

    /** @return list<string> */
    private static function strings(mixed $values): array
    {
        if (is_array($values) === false || array_is_list($values) === false) {
            throw new InvalidArgumentException('Analytics values must be a list.');
        }

        $result = [];

        foreach ($values as $value) {
            if (is_string($value) === false) {
                throw new InvalidArgumentException('Analytics values must be strings.');
            }

            $result[] = $value;
        }

        return $result;
    }

    private static function validDate(string $date): bool
    {
        return preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date) === 1
            && checkdate((int) mb_substr($date, 5, 2), (int) mb_substr($date, 8, 2), (int) mb_substr($date, 0, 4));
    }
}
