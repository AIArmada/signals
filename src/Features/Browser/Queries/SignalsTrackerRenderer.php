<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Browser\Queries;

use AIArmada\Signals\Features\Browser\Api\BrowserPageProperties;
use AIArmada\Signals\Features\Browser\Api\TrackerMarkup;
use AIArmada\Signals\Features\Browser\EntryPoints\Http\TrackerScriptController;
use AIArmada\Signals\Features\Ingestion\Api\BrowserInteractionRules;
use AIArmada\Signals\Features\Ingestion\Api\BrowserProperty;
use AIArmada\Signals\Features\Ingestion\Api\BrowserPropertyResolver;
use AIArmada\Signals\Features\Ingestion\Api\ConsentRead;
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

        $context = $this->browserContextManager->current($request)
            ?? $this->browserContextManager->resolveOrCreate($request);

        $pageProperties = $this->pageProperties($overrides);
        $interactionRules = $this->browserInteractionRules->forProperty($trackedProperty->id);
        $release = config('signals.integrations.browser.performance.release');
        $geolocationEnabled = (bool) config('signals.features.geolocation.enabled', false)
            && $this->boolOverride(
                $overrides,
                'enableGeolocation',
                (bool) config('signals.integrations.browser.geolocation.enabled', false),
            );
        $identifyEnabled = (bool) config('signals.integrations.browser.identify.enabled', false);
        $attributes = [
            'defer' => true,
            'src' => $this->trackerScriptUrl(),
            'data-signals-tracker' => '1',
            'data-write-key' => $trackedProperty->writeKey,
            'data-consent-revision' => $revision,
            'data-batch-endpoint' => $this->signalUrl('collect/browser-batch'),
            'data-enable-engagement' => config('signals.integrations.browser.engagement.enabled', true) ? 'true' : 'false',
            'data-enable-heatmaps' => config('signals.integrations.browser.heatmaps.enabled', false) && $this->consent->allows($trackedProperty->id, 'experience_recording') ? 'true' : 'false',
            'data-enable-performance' => config('signals.integrations.browser.performance.enabled', false) ? 'true' : 'false',
            'data-performance-release' => is_string($release) && preg_match('/\A[A-Za-z0-9._-]{1,64}\z/', $release) === 1 ? $release : null,
            'data-identify-endpoint' => $this->signalUrl('collect/identify'),
            'data-geo-endpoint' => $this->signalUrl('collect/geo'),
            'data-anonymous-id' => $context->visitorId,
            'data-session-id' => $context->sessionId,
            'data-session-started-at' => $context->sessionStartedAt,
            'data-enable-marketing' => $this->consent->allows($trackedProperty->id, 'marketing') ? 'true' : 'false',
            'data-enable-geolocation' => $geolocationEnabled && $this->consent->allows($trackedProperty->id, 'precise_location') ? 'true' : 'false',
            'data-external-id' => $identifyEnabled && $this->consent->allows($trackedProperty->id, 'identity_linkage') ? $this->externalId($overrides) : null,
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

    /**
     * @param  array<mixed>  $value
     */
    private function jsonEncode(array $value): string
    {
        $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return is_string($encoded) ? $encoded : '{}';
    }
}
