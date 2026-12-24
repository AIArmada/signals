<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Browser\Support;

use AIArmada\Signals\Contracts\ResolvedPrivacyPolicy;
use AIArmada\Signals\Features\Ingestion\Api\SignalPurpose;
use Closure;
use Illuminate\Http\Request;

final class BrowserConsentConfig
{
    private const string DEFAULT_ROUTE_PREFIX = 'signals/privacy';

    private const string DEFAULT_VIEW = 'signals::browser-consent';

    private const string DEFAULT_RETURN_URL = '/';

    private const string DEFAULT_COOKIE_PATH = '/';

    private const string DEFAULT_SAME_SITE = 'lax';

    private const int DEFAULT_EXPIRY_DAYS = 90;

    private const int DEFAULT_MAX_EXPIRY_DAYS = 365;

    private const int MAX_ALLOWED_EXPIRY_DAYS = 730;

    /** @var list<string> */
    private const array ALLOWED_SAME_SITE = ['lax', 'strict', 'none'];

    public static function routePrefix(): string
    {
        $raw = config('signals.integrations.browser.consent.route_prefix', self::DEFAULT_ROUTE_PREFIX);

        if (! is_string($raw)) {
            return self::DEFAULT_ROUTE_PREFIX;
        }

        $normalized = mb_trim(mb_trim($raw), '/');

        if ($normalized === '' || mb_strlen($normalized, '8bit') > 128) {
            return self::DEFAULT_ROUTE_PREFIX;
        }

        if (preg_match('/\A[A-Za-z0-9._-]+(?:\/[A-Za-z0-9._-]+)*\z/', $normalized) !== 1) {
            return self::DEFAULT_ROUTE_PREFIX;
        }

        foreach (explode('/', $normalized) as $segment) {
            if ($segment === '.' || $segment === '..') {
                return self::DEFAULT_ROUTE_PREFIX;
            }
        }

        return $normalized;
    }

    public static function view(): string
    {
        $raw = config('signals.integrations.browser.consent.view', self::DEFAULT_VIEW);

        if (! is_string($raw) || mb_trim($raw) === '') {
            return self::DEFAULT_VIEW;
        }

        return mb_trim($raw);
    }

    public static function maxExpiryDays(): int
    {
        $raw = config('signals.integrations.browser.consent.max_expiry_days', self::DEFAULT_MAX_EXPIRY_DAYS);

        if (! is_int($raw)) {
            return self::DEFAULT_MAX_EXPIRY_DAYS;
        }

        return min(self::MAX_ALLOWED_EXPIRY_DAYS, max(1, $raw));
    }

    public static function expiryDays(): int
    {
        $max = self::maxExpiryDays();
        $raw = config('signals.integrations.browser.consent.expiry_days', self::DEFAULT_EXPIRY_DAYS);

        if (! is_int($raw)) {
            return min($max, self::DEFAULT_EXPIRY_DAYS);
        }

        return min($max, max(1, $raw));
    }

    /** @return list<string> */
    public static function offeredPurposes(ResolvedPrivacyPolicy $policy): array
    {
        if ($policy->policyVersionInvalid) {
            return [];
        }

        $raw = config('signals.integrations.browser.consent.purposes', [SignalPurpose::Analytics->value]);

        if (! is_array($raw)) {
            return [];
        }

        $offered = [];

        foreach ($raw as $item) {
            if (! is_string($item)) {
                continue;
            }

            $purpose = SignalPurpose::tryFrom($item);

            if ($purpose === null || $policy->isHardDisabled($purpose)) {
                continue;
            }

            $offered[$purpose->value] = $purpose->value;
        }

        return array_values($offered);
    }

    public static function cookiePath(): string
    {
        $raw = config('signals.integrations.browser.consent.cookie.path', self::DEFAULT_COOKIE_PATH);

        if (! is_string($raw) || $raw === '' || ! str_starts_with($raw, '/') || str_starts_with($raw, '//')) {
            return self::DEFAULT_COOKIE_PATH;
        }

        if (preg_match('/[\x00-\x20;\x5c]/', $raw) === 1) {
            return self::DEFAULT_COOKIE_PATH;
        }

        return $raw;
    }

    public static function cookieDomain(): ?string
    {
        $raw = config('signals.integrations.browser.consent.cookie.domain');

        if ($raw === null || $raw === '') {
            return null;
        }

        if (! is_string($raw) || preg_match('/\A\.?[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)*\z/', $raw) !== 1) {
            return null;
        }

        return $raw;
    }

    public static function cookieSameSite(): string
    {
        $raw = config('signals.integrations.browser.consent.cookie.same_site', self::DEFAULT_SAME_SITE);

        if (! is_string($raw)) {
            return self::DEFAULT_SAME_SITE;
        }

        $normalized = mb_strtolower(mb_trim($raw));

        return in_array($normalized, self::ALLOWED_SAME_SITE, true) ? $normalized : self::DEFAULT_SAME_SITE;
    }

    public static function cookieSecure(Request $request): bool
    {
        if (self::cookieSameSite() === 'none') {
            return true;
        }

        $raw = config('signals.integrations.browser.consent.cookie.secure');

        if (is_bool($raw)) {
            return $raw;
        }

        return $request->isSecure();
    }

    public static function returnUrl(Request $request): string
    {
        $raw = config('signals.integrations.browser.consent.return_url', self::DEFAULT_RETURN_URL);

        if (! is_string($raw) || ! self::isSafeUrlValue($raw)) {
            return self::DEFAULT_RETURN_URL;
        }

        if (self::isSafeRelativePath($raw)) {
            return $raw;
        }

        $parts = parse_url($raw);

        if (! is_array($parts)) {
            return self::DEFAULT_RETURN_URL;
        }

        $scheme = isset($parts['scheme']) ? mb_strtolower($parts['scheme']) : '';
        $host = isset($parts['host']) ? mb_strtolower($parts['host']) : '';

        if (! in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return self::DEFAULT_RETURN_URL;
        }

        if ($host !== mb_strtolower($request->getHost())) {
            return self::DEFAULT_RETURN_URL;
        }

        if (isset($parts['port']) && $parts['port'] !== $request->getPort()) {
            return self::DEFAULT_RETURN_URL;
        }

        return $raw;
    }

    public static function policyUrl(): ?string
    {
        $raw = config('signals.integrations.browser.consent.policy_url');

        if ($raw === null || $raw === '') {
            return null;
        }

        if (! is_string($raw) || ! self::isSafeUrlValue($raw)) {
            return null;
        }

        if (self::isSafeRelativePath($raw)) {
            return $raw;
        }

        $parts = parse_url($raw);

        if (! is_array($parts)) {
            return null;
        }

        $scheme = isset($parts['scheme']) ? mb_strtolower($parts['scheme']) : '';
        $host = isset($parts['host']) ? mb_strtolower($parts['host']) : '';

        if (! in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        return $raw;
    }

    public static function cspNonce(Request $request): ?string
    {
        $raw = config('signals.integrations.browser.consent.csp_nonce');

        if ($raw instanceof Closure) {
            $raw = app()->call($raw, ['request' => $request]);
        }

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        if (preg_match('/\A[A-Za-z0-9+\/_=-]{1,128}\z/', $raw) !== 1) {
            return null;
        }

        return $raw;
    }

    /**
     * @param  array<string, scalar>  $replace
     */
    public static function copy(string $key, array $replace = []): string
    {
        $override = config('signals.integrations.browser.consent.copy.' . $key);

        if (is_string($override) && mb_trim($override) !== '') {
            return $override;
        }

        return __('signals::consent.' . $key, $replace);
    }

    /**
     * @return array{label: string, description: string}
     */
    public static function purposeCopy(SignalPurpose $purpose): array
    {
        $overrides = config('signals.integrations.browser.consent.copy.purposes.' . $purpose->value);
        $label = is_array($overrides) ? ($overrides['label'] ?? null) : null;
        $description = is_array($overrides) ? ($overrides['description'] ?? null) : null;

        return [
            'label' => is_string($label) && mb_trim($label) !== ''
                ? $label
                : __('signals::consent.purposes.' . $purpose->value . '.label'),
            'description' => is_string($description) && mb_trim($description) !== ''
                ? $description
                : __('signals::consent.purposes.' . $purpose->value . '.description'),
        ];
    }

    private static function isSafeUrlValue(string $value): bool
    {
        return $value !== '' && preg_match('/[\x00-\x1f\x7f\x5c]/', $value) !== 1;
    }

    private static function isSafeRelativePath(string $value): bool
    {
        return str_starts_with($value, '/') && ! str_starts_with($value, '//');
    }
}
