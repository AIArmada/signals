<?php

declare(strict_types=1);

namespace AIArmada\Signals\Support\Http;

use AIArmada\Signals\Data\SignalsBrowserContext;
use AIArmada\Signals\Features\Ingestion\Api\BrowserIdentifierStrategy;
use AIArmada\Signals\Support\SignalIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

final class SignalsBrowserContextManager
{
    public const string CONTEXT_ATTRIBUTE = 'signals.browser.context';

    public const string TRACKER_RENDERED_ATTRIBUTE = 'signals.browser.tracker_rendered';

    public const string SUPPRESSED_ATTRIBUTE = 'signals.browser.suppressed';

    public function __construct(
        private readonly EphemeralIdentifierGenerator $ephemeralIdentifiers,
    ) {}

    public function strategy(): BrowserIdentifierStrategy
    {
        $raw = config('signals.integrations.browser.identifiers.strategy', BrowserIdentifierStrategy::Cookie->value);

        if (! is_string($raw)) {
            return BrowserIdentifierStrategy::Stateless;
        }

        return BrowserIdentifierStrategy::tryFrom($raw) ?? BrowserIdentifierStrategy::Stateless;
    }

    public function current(Request $request): ?SignalsBrowserContext
    {
        $context = $request->attributes->get(self::CONTEXT_ATTRIBUTE);

        return $context instanceof SignalsBrowserContext ? $context : null;
    }

    public function resolveOrCreate(Request $request, ?string $propertyId = null): SignalsBrowserContext
    {
        $current = $this->current($request);

        if ($current instanceof SignalsBrowserContext) {
            return $current;
        }

        $strategy = $this->strategy();

        $context = match ($strategy) {
            BrowserIdentifierStrategy::Cookie => $this->resolveCookieContext($request),
            BrowserIdentifierStrategy::EphemeralHash => $this->resolveEphemeralContext($request, $propertyId ?? ''),
            BrowserIdentifierStrategy::Stateless => new SignalsBrowserContext(
                visitorId: null,
                sessionId: null,
                sessionStartedAt: CarbonImmutable::now()->toIso8601String(),
                visitorWasGenerated: false,
                sessionWasGenerated: false,
                strategy: BrowserIdentifierStrategy::Stateless,
            ),
        };

        $this->store($request, $context);

        return $context;
    }

    public function store(Request $request, SignalsBrowserContext $context): void
    {
        $request->attributes->set(self::CONTEXT_ATTRIBUTE, $context);
    }

    public function wasTrackerRendered(Request $request): bool
    {
        return (bool) $request->attributes->get(self::TRACKER_RENDERED_ATTRIBUTE, false);
    }

    public function markTrackerRendered(Request $request): void
    {
        $request->attributes->set(self::TRACKER_RENDERED_ATTRIBUTE, true);
    }

    public function suppress(Request $request): void
    {
        $request->attributes->set(self::SUPPRESSED_ATTRIBUTE, true);
    }

    public function isSuppressed(Request $request): bool
    {
        return (bool) $request->attributes->get(self::SUPPRESSED_ATTRIBUTE, false);
    }

    public function isExcluded(Request $request): bool
    {
        if ($this->isSuppressed($request)) {
            return true;
        }

        $paths = $this->stringListConfig('signals.integrations.browser.exclude_paths');

        if ($paths !== [] && $request->is(...$paths)) {
            return true;
        }

        $routes = $this->stringListConfig('signals.integrations.browser.exclude_routes');

        return $routes !== [] && $request->routeIs(...$routes);
    }

    public function queueCookies(Response $response, SignalsBrowserContext $context): void
    {
        if ($context->strategy !== BrowserIdentifierStrategy::Cookie || $context->visitorId === null || $context->sessionId === null) {
            return;
        }

        $response->headers->setCookie(
            $this->makeCookie(
                name: $this->visitorCookieName(),
                value: $context->visitorId,
                minutes: $this->visitorCookieTtlMinutes(),
            ),
        );

        $response->headers->setCookie(
            $this->makeCookie(
                name: $this->sessionCookieName(),
                value: $context->sessionId,
                minutes: $this->sessionCookieTtlMinutes(),
            ),
        );
    }

    public function forgetCookies(Response $response): void
    {
        foreach ([$this->visitorCookieName(), $this->sessionCookieName()] as $name) {
            $response->headers->clearCookie($name, $this->stringConfig('signals.integrations.browser.identifiers.path', '/'), $this->nullableStringConfig('signals.integrations.browser.identifiers.domain'));
        }
    }

    public function visitorCookieName(): string
    {
        return $this->stringConfig('signals.integrations.browser.identifiers.visitor_cookie_name', 'sig_vid');
    }

    public function sessionCookieName(): string
    {
        return $this->stringConfig('signals.integrations.browser.identifiers.session_cookie_name', 'sig_sid');
    }

    private function resolveCookieContext(Request $request): SignalsBrowserContext
    {
        $visitorId = SignalIdentifier::normalize($request->cookies->get($this->visitorCookieName()));
        $sessionId = SignalIdentifier::normalize($request->cookies->get($this->sessionCookieName()));
        $visitorWasGenerated = $visitorId === null;
        $sessionWasGenerated = $sessionId === null;

        return new SignalsBrowserContext(
            visitorId: $visitorId ?? $this->generateVisitorId(),
            sessionId: $sessionId ?? $this->generateSessionId(),
            sessionStartedAt: $sessionWasGenerated ? CarbonImmutable::now()->toIso8601String() : null,
            visitorWasGenerated: $visitorWasGenerated,
            sessionWasGenerated: $sessionWasGenerated,
            strategy: BrowserIdentifierStrategy::Cookie,
        );
    }

    private function resolveEphemeralContext(Request $request, string $propertyId): SignalsBrowserContext
    {
        $derived = $this->ephemeralIdentifiers->derive(
            $propertyId,
            $this->resolveClientIp($request),
            (string) $request->userAgent(),
        );

        return new SignalsBrowserContext(
            visitorId: $derived['visitor_id'],
            sessionId: $derived['session_id'],
            sessionStartedAt: $derived['session_started_at'],
            visitorWasGenerated: false,
            sessionWasGenerated: false,
            strategy: BrowserIdentifierStrategy::EphemeralHash,
        );
    }

    private function resolveClientIp(Request $request): string
    {
        if ($request->isFromTrustedProxy()) {
            $cfIp = $request->header('CF-Connecting-IP');

            if ($cfIp !== null && filter_var($cfIp, FILTER_VALIDATE_IP) !== false) {
                return $cfIp;
            }
        }

        return $request->ip() ?? '';
    }

    private function visitorCookieTtlMinutes(): int
    {
        return $this->secondsToMinutes(
            (int) config('signals.integrations.browser.identifiers.visitor_cookie_ttl_seconds', 31_536_000),
        );
    }

    private function sessionCookieTtlMinutes(): int
    {
        return $this->secondsToMinutes(
            (int) config(
                'signals.integrations.browser.identifiers.session_cookie_ttl_seconds',
                (int) config('signals.defaults.session_duration_seconds', 1_800),
            ),
        );
    }

    private function secondsToMinutes(int $seconds): int
    {
        return max(1, (int) ceil(max(1, $seconds) / 60));
    }

    private function makeCookie(string $name, string $value, int $minutes): Cookie
    {
        if ($name === '') {
            throw new InvalidArgumentException('Signals cookie name must not be empty.');
        }

        /** @var Cookie $cookie */
        $cookie = cookie(
            name: $name,
            value: $value,
            minutes: $minutes,
            path: $this->stringConfig('signals.integrations.browser.identifiers.path', '/'),
            domain: $this->nullableStringConfig('signals.integrations.browser.identifiers.domain'),
            secure: config('signals.integrations.browser.identifiers.secure'),
            httpOnly: (bool) config('signals.integrations.browser.identifiers.http_only', true),
            raw: false,
            sameSite: $this->nullableStringConfig('signals.integrations.browser.identifiers.same_site', 'lax'),
        );

        return $cookie;
    }

    private function generateVisitorId(): string
    {
        return 'sigv_' . Str::lower((string) Str::ulid());
    }

    private function generateSessionId(): string
    {
        return 'sigs_' . Str::lower((string) Str::ulid());
    }

    private function stringConfig(string $key, string $default): string
    {
        $value = $this->nullableStringConfig($key, $default);

        return $value ?? $default;
    }

    private function nullableStringConfig(string $key, ?string $default = null): ?string
    {
        $value = config($key, $default);

        if (! is_string($value)) {
            return $default;
        }

        $normalized = mb_trim($value);

        return $normalized === '' ? null : $normalized;
    }

    /** @return list<string> */
    private function stringListConfig(string $key): array
    {
        $value = config($key, []);

        if (! is_array($value)) {
            return [];
        }

        $items = [];

        foreach ($value as $item) {
            if (! is_string($item)) {
                continue;
            }

            $normalized = mb_trim($item);

            if ($normalized !== '') {
                $items[] = $normalized;
            }
        }

        return $items;
    }
}
