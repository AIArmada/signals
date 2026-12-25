<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Browser\Queries;

use AIArmada\Signals\Contracts\ResolvedPrivacyPolicy;
use AIArmada\Signals\Features\Browser\Api\BrowserPageProperties;
use AIArmada\Signals\Features\Browser\Api\TrackerMarkup;
use AIArmada\Signals\Features\Browser\EntryPoints\Http\TrackerScriptController;
use AIArmada\Signals\Features\Ingestion\Api\BrowserIdentifierStrategy;
use AIArmada\Signals\Features\Ingestion\Api\BrowserInteractionRules;
use AIArmada\Signals\Features\Ingestion\Api\BrowserProperty;
use AIArmada\Signals\Features\Ingestion\Api\BrowserPropertyResolver;
use AIArmada\Signals\Features\Ingestion\Api\ConsentRead;
use AIArmada\Signals\Features\Ingestion\Api\SignalPurpose;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\HeatmapPagePolicy;
use AIArmada\Signals\Support\EngagementTiming;
use AIArmada\Signals\Support\Http\SignalsBrowserContextManager;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Throwable;

final class SignalsTrackerRenderer implements TrackerMarkup
{
    public function __construct(
        private readonly SignalsBrowserContextManager $browserContextManager,
        private readonly BrowserPropertyResolver $trackedPropertyResolver,
        private readonly BrowserInteractionRules $browserInteractionRules,
        private readonly BrowserPageProperties $browserPageProperties,
        private readonly ConsentRead $consent,
        private readonly HeatmapPagePolicy $heatmapPagePolicy,
    ) {}

    /**
     * @param  array<string, mixed>  $overrides
     */
    public function render(array $overrides = []): string
    {
        if (! (bool) config('signals.integrations.browser.enabled', false)) {
            return '';
        }

        $request = $this->request();

        if (! $request instanceof Request || $request->routeIs('signals.consent.*') || $this->browserContextManager->isExcluded($request)) {
            return '';
        }

        if ($this->browserContextManager->wasTrackerRendered($request)) {
            return '';
        }

        $trackedProperty = $this->trackedPropertyResolver->resolve();

        if (! $trackedProperty instanceof BrowserProperty) {
            return '';
        }

        if (! $this->consent->allows($trackedProperty->id)) {
            return '';
        }

        $revision = $this->consent->revision($trackedProperty->id);
        $policy = $this->consent->policy($trackedProperty->id);
        $grantedPurposes = $revision !== null ? $this->consent->grantedPurposes($trackedProperty->id) : [];

        $context = $this->browserContextManager->current($request)
            ?? $this->browserContextManager->resolveOrCreate($request, $trackedProperty->id);

        $pageProperties = $this->pageProperties($overrides);
        $interactionRules = $this->browserInteractionRules->forProperty($trackedProperty->id);
        $release = config('signals.integrations.browser.performance.release');
        $heatmapsAvailable = (bool) config('signals.integrations.browser.heatmaps.enabled', false)
            && ! $policy->isHardDisabled(SignalPurpose::ExperienceRecording);
        $geolocationAvailable = (bool) config('signals.features.geolocation.enabled', false)
            && ! $policy->isHardDisabled(SignalPurpose::PreciseLocation)
            && $this->boolOverride(
                $overrides,
                'enableGeolocation',
                (bool) config('signals.integrations.browser.geolocation.enabled', false),
            );
        $identifyAvailable = (bool) config('signals.integrations.browser.identify.enabled', false)
            && ! $policy->isHardDisabled(SignalPurpose::IdentityLinkage);
        $analyticsBaseline = $policy->allowsWithoutCredential(SignalPurpose::Analytics);
        $isStateless = $context->strategy === BrowserIdentifierStrategy::Stateless;
        $heartbeatIntervalMs = EngagementTiming::heartbeatIntervalMs();
        $maxActiveDurationMs = EngagementTiming::maxActiveDurationMs();
        $scrollThresholds = $this->resolveScrollThresholds();
        $maxTrackedElements = $this->resolveClampedInt('signals.integrations.browser.engagement.max_tracked_elements', 100, 1, 1000);
        $flushIntervalMs = $this->resolveClampedInt('signals.integrations.browser.transport.flush_interval_ms', 5000, 500, 30000);
        $ingestionMaxEvents = $this->resolveClampedInt('signals.ingestion.batch.max_events', 100, 1, 1000);
        $maxBatchSize = min($this->resolveClampedInt('signals.integrations.browser.transport.max_batch_size', 50, 1, 100), $ingestionMaxEvents);
        $samplingRates = $this->resolveSamplingRates();
        $heatmapAllowed = $this->consent->allows($trackedProperty->id, SignalPurpose::ExperienceRecording);
        $heatmapConfig = $this->heatmapConfig($trackedProperty, $policy);
        $heatmapBaseline = $policy->allowsWithoutCredential(SignalPurpose::ExperienceRecording);
        $attributes = [
            'defer' => true,
            'src' => $this->trackerScriptUrl(),
            'data-signals-tracker' => '1',
            'data-identifier-strategy' => $context->strategy->value,
            'data-gpc-mode' => $policy->gpcMode,
            'data-gpc-suppressed-purposes' => $this->jsonEncode($policy->gpcSuppressedPurposes),
            'data-granted-purposes' => $revision !== null ? $this->jsonEncode($grantedPurposes) : null,
            'data-write-key' => $trackedProperty->writeKey,
            'data-consent-revision' => $revision,
            'data-analytics-baseline' => $analyticsBaseline ? 'true' : 'false',
            'data-heatmaps-available' => $heatmapsAvailable ? 'true' : 'false',
            'data-geolocation-available' => $geolocationAvailable ? 'true' : 'false',
            'data-identify-available' => $identifyAvailable ? 'true' : 'false',
            'data-batch-endpoint' => $this->signalUrl('collect/browser-batch'),
            'data-enable-engagement' => config('signals.integrations.browser.engagement.enabled', true) ? 'true' : 'false',
            'data-engagement-heartbeat-interval-ms' => (string) $heartbeatIntervalMs,
            'data-engagement-max-active-duration-ms' => (string) $maxActiveDurationMs,
            'data-engagement-scroll' => config('signals.integrations.browser.engagement.scroll', true) ? 'true' : 'false',
            'data-engagement-scroll-thresholds' => $this->jsonEncode($scrollThresholds),
            'data-engagement-impressions' => config('signals.integrations.browser.engagement.impressions', true) ? 'true' : 'false',
            'data-engagement-max-tracked-elements' => (string) $maxTrackedElements,
            'data-engagement-forms' => config('signals.integrations.browser.engagement.forms', true) ? 'true' : 'false',
            'data-engagement-media' => config('signals.integrations.browser.engagement.media', true) ? 'true' : 'false',
            'data-engagement-outbound-and-downloads' => config('signals.integrations.browser.engagement.outbound_and_downloads', true) ? 'true' : 'false',
            'data-engagement-friction' => config('signals.integrations.browser.engagement.friction', true) ? 'true' : 'false',
            'data-transport-flush-interval-ms' => (string) $flushIntervalMs,
            'data-transport-max-batch-size' => (string) $maxBatchSize,
            'data-sampling-rates' => $samplingRates === [] ? null : $this->jsonEncode($samplingRates),
            'data-enable-heatmaps' => $heatmapConfig !== null && $heatmapAllowed ? 'true' : 'false',
            'data-heatmap-config' => $heatmapConfig === null ? null : $this->jsonEncode($heatmapConfig),
            'data-heatmap-baseline' => $heatmapBaseline ? 'true' : 'false',
            'data-enable-performance' => config('signals.integrations.browser.performance.enabled', false) ? 'true' : 'false',
            'data-performance-release' => is_string($release) && preg_match('/\A[A-Za-z0-9._-]{1,64}\z/', $release) === 1 ? $release : null,
            'data-identify-endpoint' => $this->signalUrl('collect/identify'),
            'data-geo-endpoint' => $this->signalUrl('collect/geo'),
            'data-anonymous-id' => $isStateless ? null : $context->visitorId,
            'data-session-id' => $isStateless ? null : $context->sessionId,
            'data-session-started-at' => $context->sessionStartedAt,
            'data-enable-marketing' => $this->consent->allows($trackedProperty->id, SignalPurpose::Marketing) ? 'true' : 'false',
            'data-enable-geolocation' => $geolocationAvailable && $this->consent->allows($trackedProperty->id, SignalPurpose::PreciseLocation) ? 'true' : 'false',
            'data-external-id' => $identifyAvailable && $this->consent->allows($trackedProperty->id, SignalPurpose::IdentityLinkage) ? $this->externalId($overrides) : null,
            'data-page-properties' => $pageProperties === [] ? null : $this->jsonEncode($pageProperties),
            'data-interaction-rules' => $interactionRules === [] ? null : $this->jsonEncode($interactionRules),
            'data-inline-tracking' => $this->boolOverride(
                $overrides,
                'enableInlineTracking',
                (bool) config('signals.integrations.browser.interaction_tracking.inline_attributes.enabled', true),
            ) ? 'true' : 'false',
        ];

        $this->browserContextManager->markTrackerRendered($request);

        return $this->scriptTag($attributes);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function heatmapConfig(BrowserProperty $property, ResolvedPrivacyPolicy $policy): ?array
    {
        if (! (bool) config('signals.integrations.browser.heatmaps.enabled', false)
            || $policy->policyVersionInvalid
            || $policy->isHardDisabled(SignalPurpose::ExperienceRecording)) {
            return null;
        }

        try {
            $slug = TrackedProperty::query()->forOwner()->whereKey($property->id)->value('slug');
            $entries = $this->heatmapPagePolicy->entriesForPropertyReference($property->id, is_string($slug) ? $slug : null);

            if ($entries === []) {
                return null;
            }

            return [
                'sampling_percent' => $this->heatmapPagePolicy->samplingPercent(),
                'pages' => array_map(
                    static fn (array $entry): array => ['origin' => $entry['origin'], 'path' => $entry['path'], 'page_version' => $entry['page_version']],
                    $entries,
                ),
            ];
        } catch (Throwable) {
            return null;
        }
    }

    private function signalUrl(string $suffix): string
    {
        $prefix = '/' . mb_trim((string) config('signals.http.prefix', 'api/signals'), '/');

        return url($prefix . '/' . mb_ltrim($suffix, '/'));
    }

    private function trackerScriptUrl(): string
    {
        return $this->signalUrl((string) config('signals.http.tracker_script', 'tracker.js'))
            . '?v=' . rawurlencode(TrackerScriptController::version());
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function pageProperties(array $overrides): array
    {
        $properties = [];
        $contextProperties = $this->browserPageProperties->currentPageProperties();

        if ($contextProperties !== []) {
            $properties = array_merge($properties, $contextProperties);
        }

        $overrideProperties = $overrides['properties'] ?? null;

        if (is_array($overrideProperties)) {
            $properties = array_merge($properties, $overrideProperties);
        }

        return $properties;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function externalId(array $overrides): ?string
    {
        if (! (bool) config('signals.integrations.browser.identify.enabled', false)) {
            return null;
        }

        $override = $this->normalizeString($overrides['externalId'] ?? null);

        if ($override !== null) {
            return $override;
        }

        if (! (bool) config('signals.features.auth_tracking.enabled', false)) {
            return null;
        }

        $user = $this->authenticatedUser();

        if (! $user instanceof Authenticatable) {
            return null;
        }

        $identifier = $user->getAuthIdentifier();

        return is_scalar($identifier) ? (string) $identifier : null;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function boolOverride(array $overrides, string $key, bool $default): bool
    {
        if (! array_key_exists($key, $overrides)) {
            return $default;
        }

        return filter_var($overrides[$key], FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? $default;
    }

    private function authenticatedUser(): ?Authenticatable
    {
        try {
            $user = auth()->user();

            return $user instanceof Authenticatable ? $user : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function request(): ?Request
    {
        try {
            $request = app('request');

            return $request;
        } catch (Throwable) {
            return null;
        }
    }

    private function normalizeString(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $normalized = mb_trim((string) $value);

        return $normalized === '' ? null : $normalized;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function scriptTag(array $attributes): string
    {
        $parts = ['<script'];

        foreach ($attributes as $name => $value) {
            if ($value === null || $value === false) {
                continue;
            }

            if ($value === true) {
                $parts[] = ' ' . $name;

                continue;
            }

            $parts[] = sprintf(' %s="%s"', $name, $this->escapeAttribute((string) $value));
        }

        $parts[] = '></script>';

        return implode('', $parts);
    }

    private function escapeAttribute(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function resolveClampedInt(string $key, int $default, int $min, int $max): int
    {
        $raw = config($key, $default);
        $value = is_int($raw) ? $raw : (is_numeric($raw) ? (int) $raw : $default);

        return max($min, min($max, $value));
    }

    /** @return list<int> */
    private function resolveScrollThresholds(): array
    {
        $raw = config('signals.integrations.browser.engagement.scroll_thresholds', [25, 50, 75, 100]);

        if (! is_array($raw)) {
            return [25, 50, 75, 100];
        }

        $thresholds = [];

        foreach ($raw as $value) {
            if (is_int($value) && $value >= 1 && $value <= 100) {
                $thresholds[] = $value;
            }
        }

        $thresholds = array_values(array_unique($thresholds));
        sort($thresholds);

        return $thresholds === [] ? [25, 50, 75, 100] : $thresholds;
    }

    /** @return array<string, float> */
    private function resolveSamplingRates(): array
    {
        $raw = config('signals.integrations.browser.sampling.rates', []);

        if (! is_array($raw)) {
            return [];
        }

        $rates = [];

        foreach ($raw as $prefix => $rate) {
            if (! is_string($prefix) || $prefix === '' || ! is_numeric($rate)) {
                continue;
            }

            $rates[$prefix] = max(0.0, min(1.0, (float) $rate));
        }

        return $rates;
    }

    /**
     * @param  array<mixed>  $value
     */
    private function jsonEncode(array $value): string
    {
        $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return is_string($encoded) ? $encoded : '{}';
    }
}
