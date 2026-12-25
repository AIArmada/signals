<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Support;

use AIArmada\Signals\Contracts\ResolvedPrivacyPolicy;
use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Features\Ingestion\Api\EventCatalog;
use AIArmada\Signals\Features\Ingestion\Api\SignalPurpose;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Support\EngagementTiming;
use AIArmada\Signals\Support\SignalCurrency;
use AIArmada\Signals\Support\SignalIdentifier;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use InvalidArgumentException;

final readonly class PrepareSignalEvent
{
    public function __construct(
        private SignalPropertyFilter $propertyFilter,
        private EventCatalog $catalog,
        private HeatmapPagePolicy $heatmapPagePolicy,
    ) {}

    /** @param array<string, mixed> $payload
     * @return array{payload: array<string,mixed>, ingestionSource: string, sourceEventId: ?string, idempotencyKey: ?string, occurredAt: CarbonImmutable, properties: array<string,mixed>|null, revenueMinor: int, refundedMinor: int, activeDuration: int, currency: string}
     */
    public function prepare(TrackedProperty $trackedProperty, array $payload, bool $trusted): array
    {
        $name = $payload['event_name'] ?? null;

        if (! is_string($name) || SignalIdentifier::normalize($name) !== $name) {
            throw new InvalidArgumentException('A valid event name is required.');
        }

        $ingestionSource = $trusted
            ? SignalEvent::INGESTION_SOURCE_TRUSTED
            : SignalEvent::INGESTION_SOURCE_BROWSER;
        $sourceEventId = $trusted ? $this->stringValue($payload['source_event_id'] ?? null) : null;
        $idempotencyKey = $this->stringValue($payload['idempotency_key'] ?? null)
            ?? ($trusted ? $sourceEventId : null);

        if ($idempotencyKey !== null && SignalIdentifier::normalize($idempotencyKey) !== $idempotencyKey) {
            throw new InvalidArgumentException('Invalid Signals idempotency key.');
        }

        $revenueMinor = $trusted ? $this->normalizeRevenueMinor($payload['revenue_minor'] ?? 0) : 0;
        $refundedMinor = $trusted ? $this->normalizeRevenueMinor($payload['refunded_minor'] ?? 0) : 0;
        if ($refundedMinor > 0 && (($payload['event_category'] ?? null) !== 'refund' || $revenueMinor !== 0)) {
            throw new InvalidArgumentException('Refund amounts require a refund event with zero gross revenue.');
        }

        $experience = HeatmapObservation::isExperienceEvent($name);
        $activeDuration = $experience ? 0 : $this->normalizeActiveDuration($payload['active_duration_milliseconds'] ?? 0, $payload['session_identifier'] ?? null, $idempotencyKey);
        $propertyCurrency = SignalCurrency::code($trackedProperty->currency);
        $payloadCurrency = $trusted ? SignalCurrency::normalize($payload['currency'] ?? null) : null;

        if ($payloadCurrency !== null && $payloadCurrency !== $propertyCurrency && ($revenueMinor > 0 || $refundedMinor > 0)) {
            throw new InvalidArgumentException(sprintf(
                'Cannot record [%s] revenue on a tracked property reporting in [%s].',
                $payloadCurrency,
                $propertyCurrency,
            ));
        }

        $currency = $propertyCurrency;

        $occurredAt = $this->resolveOccurredAt($payload);
        $rawProperties = is_array($payload['properties'] ?? null) ? $payload['properties'] : null;
        $this->catalog->assertPayload($name, $ingestionSource, $rawProperties ?? []);
        $properties = $this->propertyFilter->filter($rawProperties, $trusted);

        if ($properties !== $rawProperties) {
            $this->catalog->assertPayload($name, $ingestionSource, $properties ?? []);
        }

        if ($experience) {
            $path = $payload['path'] ?? null;

            if (! is_string($path)) {
                throw new InvalidArgumentException('Heatmap observations require a canonical path.');
            }

            $path = $this->heatmapPagePolicy->normalizePath($path);
            $properties = $name === HeatmapObservation::POINT_EVENT
                ? HeatmapObservation::pointProperties($properties)
                : HeatmapObservation::reachProperties($properties);
            $this->heatmapPagePolicy->assertApproved($trackedProperty, $path, (string) $properties['page_version']);
            $this->catalog->assertPayload($name, $ingestionSource, $properties);
            $payload['path'] = $path;
            $payload['event_category'] = 'engagement';
        }

        $normalized = $this->performanceProperties($name, $this->mobileProperties($name, $this->engagementProperties($name, $properties), $trusted));

        if ($normalized !== $properties) {
            $this->catalog->assertPayload($name, $ingestionSource, $normalized ?? []);
        }

        $properties = $normalized;

        $payload['path'] = $this->propertyFilter->safePath($payload['path'] ?? null);
        $payload['url'] = $this->propertyFilter->safeUrl($payload['url'] ?? null);
        $payload['referrer'] = $this->propertyFilter->safeUrl($payload['referrer'] ?? null);

        foreach (['source', 'medium', 'campaign', 'content', 'term', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'device_type', 'device_brand', 'device_model', 'browser', 'browser_version', 'os', 'os_version'] as $field) {
            if (isset($payload[$field])) {
                $value = $this->propertyFilter->safeText($payload[$field]);
                $payload[$field] = $value === null ? null : mb_substr($value, 0, 255);
            }
        }

        $payload['occurred_at'] = $occurredAt->toISOString();
        $payload['properties'] = $properties;

        if ($experience) {
            $payload = HeatmapObservation::sanitizePayload($payload);
            $payload['properties'] = $properties;
        }

        return compact('payload', 'ingestionSource', 'sourceEventId', 'idempotencyKey', 'occurredAt', 'properties', 'revenueMinor', 'refundedMinor', 'activeDuration', 'currency');
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $acceptedMarketingKeys
     * @return array<string, mixed>
     */
    public function restrict(array $payload, ?SignalConsent $grant, string $source, array $acceptedMarketingKeys = [], ?CarbonImmutable $now = null, ?ResolvedPrivacyPolicy $policy = null, ?TrackedProperty $trackedProperty = null): array
    {
        $now ??= CarbonImmutable::now();

        $allowsPurpose = static function (SignalPurpose $purpose) use ($grant, $now, $policy): bool {
            if ($policy === null) {
                return $grant !== null && $grant->allows($purpose, $now);
            }

            if ($grant === null) {
                return $policy->evaluate($purpose, hasLiveGrant: false, grantAllowsPurpose: false) !== null;
            }

            if (! $grant->isLive($now, $policy->policyVersion)) {
                return false;
            }

            return $policy->evaluate($purpose, hasLiveGrant: true, grantAllowsPurpose: $grant->allows($purpose, $now, $policy->policyVersion)) !== null;
        };

        $eventName = $payload['event_name'] ?? null;

        if (is_string($eventName) && HeatmapObservation::isExperienceEvent($eventName)) {
            if (! $this->heatmapPagePolicy->isEnabled() || ! $allowsPurpose(SignalPurpose::ExperienceRecording) || ! $trackedProperty instanceof TrackedProperty) {
                throw new SignalConsentDenied;
            }

            try {
                $properties = $eventName === HeatmapObservation::POINT_EVENT
                    ? HeatmapObservation::pointProperties($payload['properties'] ?? null)
                    : HeatmapObservation::reachProperties($payload['properties'] ?? null);
                $path = $this->heatmapPagePolicy->normalizePath($payload['path'] ?? null);
                $this->heatmapPagePolicy->assertApproved($trackedProperty, $path, (string) $properties['page_version']);
            } catch (InvalidArgumentException) {
                throw new SignalConsentDenied;
            }

            $this->catalog->assertPayload($eventName, $source, $properties);
            $payload['properties'] = $properties;
            $payload['path'] = $path;
            $payload['event_category'] = 'engagement';
            $payload = HeatmapObservation::sanitizePayload($payload);
            $payload['properties'] = $properties;

            return $payload;
        }

        if (! $allowsPurpose(SignalPurpose::IdentityLinkage)) {
            unset($payload['external_id'], $payload['email'], $payload['traits']);
        }

        if (! $allowsPurpose(SignalPurpose::Marketing)) {
            foreach (['source', 'medium', 'campaign', 'content', 'term', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'referrer'] as $field) {
                unset($payload[$field]);
            }

            if (is_array($payload['traits'] ?? null)) {
                $payload['traits'] = self::withoutMarketingTraits($payload['traits']);
            }

            if (is_array($payload['properties'] ?? null)) {
                $properties = $payload['properties'];

                if (is_string($payload['event_name'] ?? null)) {
                    $properties = $this->withoutMarketingProperties($payload['event_name'], $properties, $acceptedMarketingKeys);

                    if ($properties !== $payload['properties']) {
                        $this->catalog->assertPayload($payload['event_name'], $source, $properties);
                    }
                }

                $payload['properties'] = $properties;
            }
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $properties
     * @param  list<string>  $acceptedKeys
     * @return list<string>
     */
    public function marketingKeys(string $name, array $properties, array $acceptedKeys = []): array
    {
        if ($properties === []) {
            return [];
        }

        $keys = array_keys(array_diff_key($properties, $this->catalog->withoutMarketing($name, $properties)));

        return array_values(array_unique([...$keys, ...array_intersect($acceptedKeys, array_keys($properties))]));
    }

    /**
     * @param  array<string, mixed>  $properties
     * @param  list<string>  $recordedKeys
     * @return array<string, mixed>
     */
    public function withoutMarketingProperties(string $name, array $properties, array $recordedKeys = []): array
    {
        $properties = array_diff_key($properties, array_fill_keys($this->marketingKeys($name, $properties, $recordedKeys), true));

        return array_filter(self::stripMarketing($properties), 'is_string', ARRAY_FILTER_USE_KEY);
    }

    /**
     * @param  array<string, mixed>  $traits
     * @return array<string, mixed>|null
     */
    public static function withoutMarketingTraits(array $traits): ?array
    {
        $filtered = array_filter(self::stripMarketing($traits), 'is_string', ARRAY_FILTER_USE_KEY);

        return $filtered === [] ? null : $filtered;
    }

    /** @param array<mixed> $values
     * @return array<mixed>
     */
    private static function stripMarketing(array $values): array
    {
        $list = array_is_list($values);
        $extraKeys = self::extraMarketingKeys();
        $result = [];

        foreach ($values as $key => $value) {
            $normalized = is_string($key) ? mb_strtolower(preg_replace('/[^a-z0-9]+/i', '', $key) ?? $key) : '';
            if (in_array($normalized, ['source', 'medium', 'campaign', 'content', 'term', 'referrer', 'referrerurl', 'landingurl', 'affiliatecode', 'affiliateid', 'attributionid'], true)
                || isset($extraKeys[$normalized])
                || str_starts_with($normalized, 'utm')) {
                continue;
            }

            $filtered = is_array($value) ? self::stripMarketing($value) : $value;
            if ($filtered === []) {
                continue;
            }

            $result[$key] = $filtered;
        }

        return $list ? array_values($result) : $result;
    }

    /** @return array<string, true> */
    private static function extraMarketingKeys(): array
    {
        $raw = config('signals.features.privacy.properties.extra_marketing_keys', []);

        if (! is_array($raw)) {
            return [];
        }

        $keys = [];

        foreach ($raw as $key) {
            if (is_string($key) && $key !== '') {
                $keys[mb_strtolower(preg_replace('/[^a-z0-9]+/i', '', $key) ?? $key)] = true;
            }
        }

        return $keys;
    }

    /**
     * @param  array<string, mixed>|null  $properties
     * @return array<string, mixed>|null
     */
    private function engagementProperties(string $name, ?array $properties): ?array
    {
        if (in_array($name, ['custom.engagement.outbound', 'custom.engagement.download'], true)) {
            return null;
        }

        if ($name === 'custom.engagement.scroll') {
            $percent = $properties['depth_percent'] ?? null;

            if (! in_array($percent, [25, 50, 75, 100], true)) {
                throw new InvalidArgumentException('Invalid engagement scroll milestone.');
            }

            return ['depth_percent' => $percent];
        }

        if (in_array($name, ['custom.engagement.search', 'custom.engagement.search_empty'], true)) {
            $count = $properties['result_count'] ?? null;

            if (! is_int($count) || $count < 0 || $count > 1000000 || ($name === 'custom.engagement.search_empty' && $count !== 0)) {
                throw new InvalidArgumentException('Invalid engagement result count.');
            }

            return ['result_count' => $count];
        }

        if (! in_array($name, ['custom.engagement.impression', 'custom.engagement.form_start', 'custom.engagement.form_submit', 'custom.engagement.form_complete', 'custom.engagement.form_abandon', 'custom.engagement.media_progress', 'custom.engagement.rage_click', 'custom.engagement.dead_click'], true)) {
            return $properties;
        }

        $key = $properties['interaction_key'] ?? null;

        if (! is_string($key) || preg_match('/\\A[A-Za-z0-9._-]{1,64}\\z/', $key) !== 1) {
            throw new InvalidArgumentException('Invalid engagement interaction identifier.');
        }

        if ($name === 'custom.engagement.media_progress') {
            $percent = $properties['depth_percent'] ?? null;

            if (! in_array($percent, [25, 50, 75, 100], true)) {
                throw new InvalidArgumentException('Invalid media progress milestone.');
            }

            return ['interaction_key' => $key, 'depth_percent' => $percent];
        }

        return ['interaction_key' => $key];
    }

    /**
     * @param  array<string, mixed>|null  $properties
     * @return array<string, mixed>|null
     */
    private function mobileProperties(string $name, ?array $properties, bool $trusted): ?array
    {
        if (! str_starts_with($name, 'custom.mobile.')) {
            if (! $trusted && $properties !== null && ($properties['client_origin'] ?? null) === 'mobile') {
                return array_replace($properties, EventCatalog::mobileMetadata($properties));
            }

            return $properties;
        }

        $result = EventCatalog::mobileMetadata($properties ?? []);
        $field = match ($name) {
            'custom.mobile.install', 'custom.mobile.launch', 'custom.mobile.foreground', 'custom.mobile.background' => null,
            'custom.mobile.screen' => 'screen',
            'custom.mobile.deep_link', 'custom.mobile.push_opened' => 'interaction_key',
            'custom.mobile.error' => 'error_kind',
            'custom.mobile.network' => 'network_type',
            default => throw new InvalidArgumentException('Unknown reserved mobile event.'),
        };

        if ($field !== null) {
            $value = $properties[$field] ?? null;

            if (! is_string($value) || preg_match('/\\A[A-Za-z0-9._-]{1,64}\\z/', $value) !== 1
                || ($field === 'network_type' && ! in_array($value, ['wifi', 'cellular', 'ethernet', 'other', 'unknown'], true))) {
                throw new InvalidArgumentException('Invalid mobile telemetry property.');
            }

            $result[$field] = $value;
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>|null  $properties
     * @return array<string, mixed>|null
     */
    private function performanceProperties(string $name, ?array $properties): ?array
    {
        if (! str_starts_with($name, 'custom.performance.')) {
            return $properties;
        }

        if ($name === 'custom.performance.metric') {
            $metric = $properties['metric_name'] ?? null;
            $value = $properties['metric_value'] ?? null;
            $unit = $properties['metric_unit'] ?? null;

            if (! in_array($metric, ['TTFB', 'FCP', 'LCP', 'CLS', 'INP', 'DOM_CONTENT_LOADED', 'LOAD'], true)
                || ! is_int($value) || $value < 0 || $value > 600000 || $unit !== ($metric === 'CLS' ? 'cls_milli' : 'ms')) {
                throw new InvalidArgumentException('Invalid browser performance metric.');
            }

            $result = ['metric_name' => $metric, 'metric_value' => $value, 'metric_unit' => $unit];
        } elseif ($name === 'custom.performance.error') {
            $kind = $properties['error_kind'] ?? null;

            if (! in_array($kind, ['error', 'unhandledrejection', 'resource_error'], true)) {
                throw new InvalidArgumentException('Invalid browser error category.');
            }

            $result = ['error_kind' => $kind];
        } else {
            throw new InvalidArgumentException('Unknown reserved browser performance event.');
        }

        $release = $properties['release_version'] ?? null;

        if ($release !== null) {
            if (! is_string($release) || preg_match('/\A[A-Za-z0-9._-]{1,64}\z/', $release) !== 1) {
                throw new InvalidArgumentException('Invalid browser release marker.');
            }

            $result['release_version'] = $release;
        }

        return $result;
    }

    /** @param array<string, mixed> $payload */
    private function resolveOccurredAt(array $payload): CarbonImmutable
    {
        $occurredAt = $payload['occurred_at'] ?? null;

        if (! is_string($occurredAt) || mb_trim($occurredAt) === '') {
            return CarbonImmutable::now()->utc();
        }

        try {
            return CarbonImmutable::parse($occurredAt)->utc();
        } catch (InvalidFormatException) {
            return CarbonImmutable::now()->utc();
        }
    }

    private function stringValue(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return is_scalar($value) ? (string) $value : null;
    }

    private function normalizeActiveDuration(mixed $value, mixed $sessionIdentifier, ?string $idempotencyKey): int
    {
        $maxActiveDurationMs = EngagementTiming::maxActiveDurationMs();

        if (! is_int($value) || $value < 0 || $value > $maxActiveDurationMs) {
            throw new InvalidArgumentException("Active duration must be an integer between 0 and {$maxActiveDurationMs} milliseconds.");
        }

        if ($value > 0 && (SignalIdentifier::normalize($sessionIdentifier) === null || SignalIdentifier::normalize($idempotencyKey) === null)) {
            throw new InvalidArgumentException('Active duration requires a session identifier and idempotency key.');
        }

        return $value;
    }

    private function normalizeRevenueMinor(mixed $value): int
    {
        if (is_int($value)) {
            return max(0, $value);
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException('Revenue must be a base-10 integer minor-unit amount.');
        }

        $normalized = mb_trim($value);

        if ($normalized === '' || preg_match('/\A[+-]?\d+\z/', $normalized) !== 1) {
            throw new InvalidArgumentException('Revenue must be a base-10 integer minor-unit amount.');
        }

        $negative = str_starts_with($normalized, '-');
        $digits = mb_ltrim(mb_ltrim($normalized, '+-'), '0');

        if ($digits === '' || $negative) {
            return 0;
        }

        $max = (string) PHP_INT_MAX;

        if (mb_strlen($digits) > mb_strlen($max) || (mb_strlen($digits) === mb_strlen($max) && strcmp($digits, $max) > 0)) {
            throw new InvalidArgumentException('Revenue exceeds the supported minor-unit range.');
        }

        return (int) $digits;
    }
}
