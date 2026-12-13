<?php

declare(strict_types=1);

namespace AIArmada\Signals\Support;

use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use InvalidArgumentException;

final class SavedSignalReportDefinition
{
    public const int MAX_UNORDERED_STEPS = 10;

    public const ATTRIBUTION_MODEL_EVENT = 'event';

    public const ATTRIBUTION_MODEL_FIRST_TOUCH = 'first_touch';

    public const ATTRIBUTION_MODEL_LAST_TOUCH = 'last_touch';

    public const ATTRIBUTION_MODEL_LAST_NON_DIRECT = 'last_non_direct';

    public const ATTRIBUTION_MODEL_LINEAR = 'linear';

    public const ATTRIBUTION_MODEL_TIME_DECAY = 'time_decay';

    public const ATTRIBUTION_MODEL_POSITION = 'position';

    /** @var array<string, string> */
    private const REPORT_TYPES = [
        'page_view' => 'Page Views',
        'conversion_funnel' => 'Conversion Funnel',
        'acquisition' => 'Acquisition',
        'journey' => 'Journeys',
        'retention' => 'Retention',
        'content_performance' => 'Content Performance',
        'live_activity' => 'Live Activity',
        'goals' => 'Goals',
        'devices' => 'Devices',
        'event_explorer' => 'Event Explorer',
    ];

    /** @var array<string, string> */
    private const FILTER_FIELDS = [
        'date_from' => 'From Date',
        'date_to' => 'To Date',
    ];

    /** @var array<string, string> */
    private const ATTRIBUTION_MODELS = [
        self::ATTRIBUTION_MODEL_EVENT => 'Event Touch',
        self::ATTRIBUTION_MODEL_FIRST_TOUCH => 'First Touch',
        self::ATTRIBUTION_MODEL_LAST_TOUCH => 'Last Touch',
        self::ATTRIBUTION_MODEL_LAST_NON_DIRECT => 'Last Non-Direct Touch',
        self::ATTRIBUTION_MODEL_LINEAR => 'Linear',
        self::ATTRIBUTION_MODEL_TIME_DECAY => 'Time Decay',
        self::ATTRIBUTION_MODEL_POSITION => 'Position Based',
    ];

    /** @var array<string, string> */
    private const JOURNEY_BREAKDOWN_DIMENSIONS = [
        'path_pair' => 'Path Pair',
        'entry_path' => 'Entry Path',
        'exit_path' => 'Exit Path',
        'country' => 'Country',
        'device_type' => 'Device Type',
        'browser' => 'Browser',
        'os' => 'Operating System',
        'utm_source' => 'Source',
        'utm_medium' => 'Medium',
        'utm_campaign' => 'Campaign',
    ];

    /** @var array<string, string> */
    private const CONTENT_BREAKDOWN_DIMENSIONS = [
        'path' => 'Path',
        'source' => 'Source',
        'medium' => 'Medium',
        'campaign' => 'Campaign',
        'referrer' => 'Referrer',
    ];

    /** @return array<string, string> */
    public static function reportTypeOptions(): array
    {
        return self::REPORT_TYPES;
    }

    /** @return array<string, string> */
    public static function filterFieldOptions(): array
    {
        return self::FILTER_FIELDS;
    }

    public static function isSupportedReportType(string $reportType): bool
    {
        return array_key_exists($reportType, self::REPORT_TYPES);
    }

    /** @return array<string, string> */
    public static function attributionModelOptions(): array
    {
        return self::ATTRIBUTION_MODELS;
    }

    public static function usesWeightedAttribution(string $model): bool
    {
        return in_array($model, [self::ATTRIBUTION_MODEL_LINEAR, self::ATTRIBUTION_MODEL_TIME_DECAY, self::ATTRIBUTION_MODEL_POSITION], true);
    }

    /** @return array<string, string> */
    public static function journeyBreakdownDimensionOptions(): array
    {
        return self::JOURNEY_BREAKDOWN_DIMENSIONS;
    }

    /** @return array<string, string> */
    public static function contentBreakdownDimensionOptions(): array
    {
        return self::CONTENT_BREAKDOWN_DIMENSIONS;
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $filters
     * @return array<int, array{key:string,value:string}>|null
     */
    public static function normalizeFilters(?array $filters): ?array
    {
        if ($filters === null || $filters === []) {
            return null;
        }

        /** @var array<string, string> $normalized */
        $normalized = [];

        foreach ($filters as $index => $filter) {
            $key = is_string($filter['key'] ?? null) ? mb_trim($filter['key']) : '';
            $value = is_string($filter['value'] ?? null) ? mb_trim($filter['value']) : '';

            if ($key === '' || ! array_key_exists($key, self::FILTER_FIELDS)) {
                throw new InvalidArgumentException("Invalid saved report filter at index {$index}: unsupported key [{$key}].");
            }

            if ($value === '') {
                throw new InvalidArgumentException("Invalid saved report filter at index {$index}: value is required.");
            }

            if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) !== 1 || ! checkdate((int) mb_substr($value, 5, 2), (int) mb_substr($value, 8, 2), (int) mb_substr($value, 0, 4))) {
                throw new InvalidArgumentException("Invalid saved report filter at index {$index}: an exact calendar date is required.");
            }

            if (isset($normalized[$key])) {
                throw new InvalidArgumentException("Invalid saved report filter at index {$index}: duplicate key [{$key}].");
            }

            $normalized[$key] = $value;
        }

        if (isset($normalized['date_from'], $normalized['date_to']) && $normalized['date_from'] > $normalized['date_to']) {
            throw new InvalidArgumentException('Invalid saved report filters: date_from cannot be after date_to.');
        }

        /** @var array<int, array{key:string,value:string}> $normalizedList */
        $normalizedList = [];

        foreach (array_keys(self::FILTER_FIELDS) as $key) {
            if (! array_key_exists($key, $normalized)) {
                continue;
            }

            $normalizedList[] = [
                'key' => $key,
                'value' => $normalized[$key],
            ];
        }

        return $normalizedList === [] ? null : $normalizedList;
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $filters
     * @return array<string, string>
     */
    public static function filtersToMap(?array $filters): array
    {
        $normalizedFilters = self::normalizeFilters($filters);

        if ($normalizedFilters === null) {
            return [];
        }

        $map = [];

        foreach ($normalizedFilters as $filter) {
            $map[$filter['key']] = $filter['value'];
        }

        return $map;
    }

    /**
     * @param  array<array-key, mixed>|null  $settings
     * @return array<string, mixed>|null
     */
    public static function normalizeSettings(string $reportType, ?array $settings): ?array
    {
        if (! self::isSupportedReportType($reportType)) {
            throw new InvalidArgumentException('Unsupported saved report type.');
        }

        if ($settings === null || $settings === []) {
            return null;
        }

        $structuredSettings = self::normalizeSettingsShape($settings);

        return match ($reportType) {
            'conversion_funnel' => self::normalizeFunnelSettings($structuredSettings),
            'acquisition' => self::normalizeAcquisitionSettings($structuredSettings),
            'journey' => self::normalizeJourneySettings($structuredSettings),
            'content_performance' => self::normalizeContentPerformanceSettings($structuredSettings),
            'retention' => self::normalizeRetentionSettings($structuredSettings),
            'event_explorer' => self::normalizeExplorerSettings($structuredSettings),
            default => throw new InvalidArgumentException('This saved report type does not accept settings.'),
        };
    }

    /**
     * @param  array<array-key, mixed>|null  $settings
     * @return list<array{label:string,step_type:string,optional:bool,event_name:string|null,event_category:string|null,goal_slug:string|null,route_name:string|null,condition_match_type:string,conditions:array<int, array<string, mixed>>|null}>
     */
    public static function funnelSteps(?array $settings): array
    {
        $structuredSettings = self::normalizeSettingsShape($settings);
        $steps = $structuredSettings['funnel_steps'] ?? [];

        if (! is_array($steps)) {
            return [];
        }

        /** @var list<array{label:string,step_type:string,optional:bool,event_name:string|null,event_category:string|null,goal_slug:string|null,route_name:string|null,condition_match_type:string,conditions:array<int, array<string, mixed>>|null}> $normalizedSteps */
        $normalizedSteps = [];

        foreach ($steps as $step) {
            if (! is_array($step)) {
                continue;
            }

            if (array_key_exists('path_operator', $step) || array_key_exists('path_value', $step)) {
                throw new InvalidArgumentException('Funnel path matching requires a canonical condition.');
            }

            foreach (['label', 'step_type', 'event_name', 'event_category', 'goal_slug', 'route_name', 'condition_match_type'] as $field) {
                if (isset($step[$field]) && ! is_string($step[$field])) {
                    throw new InvalidArgumentException('Funnel step fields must be strings.');
                }
            }

            $label = mb_trim((string) ($step['label'] ?? ''));
            $stepType = mb_trim((string) ($step['step_type'] ?? ''));
            $eventName = mb_trim((string) ($step['event_name'] ?? ''));
            $goalSlug = mb_trim((string) ($step['goal_slug'] ?? ''));
            $routeName = mb_trim((string) ($step['route_name'] ?? ''));
            $conditionMatchType = mb_trim((string) ($step['condition_match_type'] ?? 'all'));
            $optional = filter_var($step['optional'] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

            if (! in_array($conditionMatchType, ['all', 'any'], true) || $optional === null) {
                throw new InvalidArgumentException('Invalid funnel step condition matching or optional flag.');
            }

            if ($label === '') {
                continue;
            }

            $eventCategory = mb_trim((string) ($step['event_category'] ?? ''));
            $conditions = self::normalizeFunnelConditions($step['conditions'] ?? null);

            if ($stepType === '') {
                $stepType = $goalSlug !== ''
                    ? 'goal'
                    : ($routeName !== ''
                        ? 'route'
                        : ($conditions !== [] && $eventName !== '' ? 'conditions' : 'event'));
            }

            if (! in_array($stepType, ['goal', 'event', 'route', 'conditions'], true)) {
                throw new InvalidArgumentException('Invalid funnel step type.');
            }

            if ($stepType === 'goal' && $goalSlug === '') {
                continue;
            }

            if ($stepType === 'route' && $routeName === '') {
                continue;
            }

            if ($stepType === 'conditions' && $eventName === '') {
                continue;
            }

            if ($goalSlug === '' && $routeName === '' && $eventName === '' && $conditions === []) {
                continue;
            }

            if ($goalSlug === '' && $eventName === '' && $conditions !== []) {
                $eventName = (string) config('signals.defaults.page_view_event_name', 'page_view');

                if ($eventCategory === '') {
                    $eventCategory = 'page_view';
                }
            }

            $normalizedSteps[] = [
                'label' => $label,
                'step_type' => $stepType,
                'optional' => $optional,
                'event_name' => $eventName !== '' ? $eventName : null,
                'event_category' => $eventCategory !== '' ? $eventCategory : null,
                'goal_slug' => $stepType === 'goal' ? $goalSlug : null,
                'route_name' => $stepType === 'route' ? $routeName : null,
                'condition_match_type' => $conditionMatchType,
                'conditions' => $conditions !== [] ? $conditions : null,
            ];
        }

        return $normalizedSteps;
    }

    /**
     * @return list<array{field:string,operator:string,value:string}>
     */
    private static function normalizeFunnelConditions(mixed $conditions): array
    {
        if ($conditions === null) {
            return [];
        }

        if (! is_array($conditions)) {
            throw new InvalidArgumentException('Funnel conditions must be an array.');
        }

        $normalizedConditions = [];

        foreach ($conditions as $index => $condition) {
            if (! is_array($condition)) {
                throw new InvalidArgumentException("Invalid funnel condition at index {$index}: each condition must be an array.");
            }

            $field = is_string($condition['field'] ?? null) ? mb_trim($condition['field']) : '';
            $operator = is_string($condition['operator'] ?? null) ? mb_trim($condition['operator']) : '';
            $value = is_string($condition['value'] ?? null) ? mb_trim($condition['value']) : '';

            if ($field === '' || ! SignalCondition::isSupportedField($field)) {
                throw new InvalidArgumentException("Invalid funnel condition at index {$index}: unsupported field [{$field}].");
            }

            if ($operator === '' || ! SignalCondition::isSupportedOperator($operator)) {
                throw new InvalidArgumentException("Invalid funnel condition at index {$index}: unsupported operator [{$operator}].");
            }

            if ($value === '') {
                throw new InvalidArgumentException("Invalid funnel condition at index {$index}: value is required.");
            }

            if (SignalCondition::operatorRequiresNumericComparison($operator) && ! SignalCondition::fieldSupportsNumericComparison($field)) {
                throw new InvalidArgumentException("Invalid funnel condition at index {$index}: operator [{$operator}] requires a numeric field.");
            }

            if (SignalCondition::operatorRequiresNumericComparison($operator) && ! SignalCondition::numericComparisonValueIsValid($field, $value)) {
                throw new InvalidArgumentException("Invalid funnel condition at index {$index}: invalid numeric comparison value.");
            }

            if ($operator === 'in' && array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $item): bool => $item !== '')) === []) {
                throw new InvalidArgumentException("Invalid funnel condition at index {$index}: in-list conditions require at least one value.");
            }

            $normalizedConditions[] = [
                'field' => $field,
                'operator' => $operator,
                'value' => $value,
            ];
        }

        return $normalizedConditions;
    }

    /**
     * @param  array<array-key, mixed>|null  $settings
     */
    public static function attributionModel(?array $settings): string
    {
        $structuredSettings = self::normalizeSettingsShape($settings);
        $model = $structuredSettings['attribution_model'] ?? self::ATTRIBUTION_MODEL_EVENT;

        if (! is_string($model) || ! array_key_exists($model, self::ATTRIBUTION_MODELS)) {
            throw new InvalidArgumentException('Invalid attribution model.');
        }

        return $model;
    }

    /**
     * @param  array<array-key, mixed>|null  $settings
     */
    public static function attributionLookbackDays(?array $settings): int
    {
        $structuredSettings = self::normalizeSettingsShape($settings);
        $days = filter_var($structuredSettings['lookback_days'] ?? 30, FILTER_VALIDATE_INT);

        if ($days === false || $days < 1 || $days > 90) {
            throw new InvalidArgumentException('Attribution lookback must be between one and 90 days.');
        }

        return $days;
    }

    /**
     * @param  array<array-key, mixed>|null  $settings
     */
    public static function conversionEventName(?array $settings): string
    {
        $structuredSettings = self::normalizeSettingsShape($settings);
        $eventName = mb_trim((string) ($structuredSettings['conversion_event_name'] ?? ''));
        $defaultOutcomeEventName = mb_trim((string) config('signals.defaults.primary_outcome_event_name', ''));

        if ($eventName !== '') {
            return $eventName;
        }

        if ($defaultOutcomeEventName !== '') {
            return $defaultOutcomeEventName;
        }

        return (string) config('signals.integrations.orders.event_name', 'order.paid');
    }

    /**
     * @param  array<array-key, mixed>|null  $settings
     */
    public static function funnelActor(?array $settings): string
    {
        $value = self::normalizeSettingsShape($settings)['funnel_actor'] ?? 'visitor';

        if (! in_array($value, ['visitor', 'identity', 'session'], true)) {
            throw new InvalidArgumentException('Invalid funnel actor scope.');
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>|null  $settings
     */
    public static function funnelBreakdown(?array $settings): string
    {
        $value = self::normalizeSettingsShape($settings)['funnel_breakdown'] ?? 'none';

        if (! is_string($value) || ! array_key_exists($value, self::funnelBreakdownOptions())) {
            throw new InvalidArgumentException('Invalid funnel breakdown dimension.');
        }

        return $value;
    }

    /** @return array<string, string> */
    public static function funnelBreakdownOptions(): array
    {
        return [
            'none' => 'None',
            'property' => 'Tracked property',
            'source' => 'Entry source',
            'medium' => 'Entry medium',
            'campaign' => 'Entry campaign',
            'path' => 'Entry path',
            'referrer' => 'Entry referrer',
        ];
    }

    /**
     * @param  array<array-key, mixed>|null  $settings
     */
    public static function funnelOrder(?array $settings): string
    {
        $value = self::normalizeSettingsShape($settings)['funnel_order'] ?? 'ordered';

        if (! in_array($value, ['ordered', 'unordered'], true)) {
            throw new InvalidArgumentException('Invalid funnel ordering.');
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>|null  $settings
     */
    public static function conversionWindowMinutes(?array $settings): ?int
    {
        $value = self::normalizeSettingsShape($settings)['conversion_window_minutes'] ?? null;

        if ($value === null || $value === '') {
            return null;
        }

        $minutes = is_int($value) || is_string($value)
            ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;

        if ($minutes === false) {
            throw new InvalidArgumentException('Invalid funnel conversion window.');
        }

        return $minutes;
    }

    /**
     * @param  array<array-key, mixed>|null  $settings
     */
    public static function stepWindowMinutes(?array $settings): ?int
    {
        $structuredSettings = self::normalizeSettingsShape($settings);
        $value = $structuredSettings['step_window_minutes'] ?? null;

        if ($value === null || $value === '') {
            return null;
        }

        $minutes = is_int($value) || is_string($value)
            ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;

        if ($minutes === false) {
            throw new InvalidArgumentException('Invalid funnel step window.');
        }

        return $minutes;
    }

    /**
     * @param  array<array-key, mixed>|null  $settings
     */
    public static function journeyBreakdownDimension(?array $settings): string
    {
        $structuredSettings = self::normalizeSettingsShape($settings);
        $dimension = $structuredSettings['breakdown_dimension'] ?? 'path_pair';

        if (! is_string($dimension) || ! array_key_exists($dimension, self::JOURNEY_BREAKDOWN_DIMENSIONS)) {
            throw new InvalidArgumentException('Invalid journey breakdown dimension.');
        }

        return $dimension;
    }

    /**
     * @param  array<array-key, mixed>|null  $settings
     */
    public static function contentBreakdownDimension(?array $settings): string
    {
        $structuredSettings = self::normalizeSettingsShape($settings);
        $dimension = $structuredSettings['breakdown_dimension'] ?? 'path';

        if (! is_string($dimension) || ! array_key_exists($dimension, self::CONTENT_BREAKDOWN_DIMENSIONS)) {
            throw new InvalidArgumentException('Invalid content breakdown dimension.');
        }

        return $dimension;
    }

    /**
     * @param  array<array-key, mixed>|null  $settings
     * @return list<int>
     */
    public static function retentionWindows(?array $settings): array
    {
        $structuredSettings = self::normalizeSettingsShape($settings);
        $windows = $structuredSettings['retention_windows'] ?? null;
        $normalizedWindows = self::normalizeRetentionWindowValues($windows);

        return $normalizedWindows !== [] ? $normalizedWindows : [7, 30];
    }

    /** @return array<string, string> */
    public static function retentionModeOptions(): array
    {
        return [
            'rolling' => 'Rolling',
            'exact_day' => 'Exact day',
            'interval' => 'Interval',
            'recurring' => 'Daily recurring',
        ];
    }

    /** @param array<array-key, mixed>|null $settings */
    public static function retentionMode(?array $settings): string
    {
        $mode = self::normalizeSettingsShape($settings)['retention_mode'] ?? 'rolling';

        if (! is_string($mode) || ! array_key_exists($mode, self::retentionModeOptions())) {
            throw new InvalidArgumentException('Invalid retention mode.');
        }

        return $mode;
    }

    /** @param array<array-key, mixed>|null $settings */
    public static function retentionIntervalDays(?array $settings): int
    {
        $value = self::normalizeSettingsShape($settings)['retention_interval_days'] ?? 7;
        $days = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 365]]);

        if ($days === false) {
            throw new InvalidArgumentException('Retention interval must contain between 1 and 365 days.');
        }

        return $days;
    }

    /** @param array<array-key, mixed>|null $settings */
    public static function retentionReturnEventName(?array $settings): ?string
    {
        $value = self::normalizeSettingsShape($settings)['return_event_name'] ?? null;

        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value) || mb_strlen(mb_trim($value)) > 255) {
            throw new InvalidArgumentException('Invalid retention return event name.');
        }

        return mb_trim($value) !== '' ? mb_trim($value) : null;
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private static function normalizeExplorerSettings(array $settings): array
    {
        $range = AnalyticsQuery::templateDateRange($settings);

        return AnalyticsQuery::fromSettings($range['from'], $range['until'], 'validation', null, $settings)->settings();
    }

    /**
     * @param  array<array-key, mixed>|null  $settings
     * @return array<string, mixed>
     */
    private static function normalizeSettingsShape(?array $settings): array
    {
        $named = [];

        foreach ($settings ?? [] as $key => $value) {
            if (! is_string($key)) {
                throw new InvalidArgumentException('Saved report settings must be a named object.');
            }

            $named[$key] = $value;
        }

        return $named;
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private static function normalizeFunnelSettings(array $settings): array
    {
        $steps = $settings['funnel_steps'] ?? [];

        if (! is_array($steps)) {
            throw new InvalidArgumentException('Invalid saved report settings: funnel_steps must be an array.');
        }

        $normalizedSteps = self::funnelSteps($settings);

        if ($steps !== [] && (count($normalizedSteps) < 2 || count($normalizedSteps) !== count($steps))) {
            throw new InvalidArgumentException('Invalid saved report settings: funnel reports require at least two valid steps.');
        }

        $normalized = [];

        if ($normalizedSteps !== []) {
            if ($normalizedSteps[0]['optional'] || $normalizedSteps[array_key_last($normalizedSteps)]['optional']) {
                throw new InvalidArgumentException('The first and final funnel steps must be required.');
            }

            $normalized['funnel_steps'] = self::serializeFunnelSteps($normalizedSteps);
        }

        $normalized['funnel_actor'] = self::funnelActor($settings);
        $order = self::funnelOrder($settings);
        if ($order === 'unordered' && count($normalizedSteps) > self::MAX_UNORDERED_STEPS) {
            throw new InvalidArgumentException('Unordered funnels exceed the maximum supported step count.');
        }

        $normalized['funnel_order'] = $order;
        $normalized['funnel_breakdown'] = self::funnelBreakdown($settings);
        $conversionWindow = self::conversionWindowMinutes($settings);

        if ($conversionWindow !== null) {
            $normalized['conversion_window_minutes'] = $conversionWindow;
        }

        $stepWindowMinutes = self::stepWindowMinutes($settings);

        if ($stepWindowMinutes !== null) {
            if ($order === 'unordered') {
                throw new InvalidArgumentException('Unordered funnels support an overall conversion window, not a per-step window.');
            }

            $normalized['step_window_minutes'] = $stepWindowMinutes;
        }

        return $normalized;
    }

    /**
     * @param  list<array{label:string,step_type:string,optional:bool,event_name:string|null,event_category:string|null,goal_slug:string|null,route_name:string|null,condition_match_type:string,conditions:array<int, array<string, mixed>>|null}>  $steps
     * @return list<array<string, mixed>>
     */
    private static function serializeFunnelSteps(array $steps): array
    {
        $serializedSteps = [];

        foreach ($steps as $step) {
            $serializedStep = [
                'label' => $step['label'],
                'step_type' => $step['step_type'],
                'optional' => $step['optional'],
            ];

            if ($step['event_name'] !== null) {
                $serializedStep['event_name'] = $step['event_name'];
            }

            if ($step['event_category'] !== null) {
                $serializedStep['event_category'] = $step['event_category'];
            }

            if ($step['goal_slug'] !== null) {
                $serializedStep['goal_slug'] = $step['goal_slug'];
            }

            if ($step['route_name'] !== null) {
                $serializedStep['route_name'] = $step['route_name'];
            }

            if ($step['condition_match_type'] !== 'all') {
                $serializedStep['condition_match_type'] = $step['condition_match_type'];
            }

            if ($step['conditions'] !== null) {
                $serializedStep['conditions'] = $step['conditions'];
            }

            $serializedSteps[] = $serializedStep;
        }

        return $serializedSteps;
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private static function normalizeAcquisitionSettings(array $settings): array
    {
        $attributionModel = self::attributionModel($settings);
        $conversionEventName = self::conversionEventName($settings);

        return [
            'attribution_model' => $attributionModel,
            'lookback_days' => self::attributionLookbackDays($settings),
            'conversion_event_name' => $conversionEventName,
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private static function normalizeJourneySettings(array $settings): array
    {
        $dimension = self::journeyBreakdownDimension($settings);

        return [
            'breakdown_dimension' => $dimension,
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private static function normalizeContentPerformanceSettings(array $settings): array
    {
        $dimension = self::contentBreakdownDimension($settings);

        return [
            'breakdown_dimension' => $dimension,
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private static function normalizeRetentionSettings(array $settings): array
    {
        $mode = self::retentionMode($settings);
        $windows = self::retentionWindows($settings);
        $returnEvent = self::retentionReturnEventName($settings);

        return [
            'retention_mode' => $mode,
            'retention_windows' => $windows,
            ...($mode === 'interval' ? ['retention_interval_days' => self::retentionIntervalDays($settings)] : []),
            ...($returnEvent !== null ? ['return_event_name' => $returnEvent] : []),
        ];
    }

    /**
     * @return list<int>
     */
    private static function normalizeRetentionWindowValues(mixed $windows): array
    {
        if ($windows === null || $windows === []) {
            return [];
        }

        if (! is_array($windows)) {
            throw new InvalidArgumentException('Invalid saved report settings: retention_windows must be an array.');
        }

        $normalizedWindows = [];

        foreach ($windows as $index => $window) {
            $rawDays = is_array($window) ? ($window['days'] ?? null) : $window;

            if ($rawDays === null || $rawDays === '') {
                continue;
            }

            $days = filter_var($rawDays, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3650]]);

            if ($days === false) {
                throw new InvalidArgumentException("Invalid saved report settings: retention window at index {$index} must be an integer between 1 and 3650.");
            }

            $normalizedWindows[] = $days;
        }

        $normalizedWindows = array_values(array_unique($normalizedWindows));
        sort($normalizedWindows);

        return $normalizedWindows;
    }
}
