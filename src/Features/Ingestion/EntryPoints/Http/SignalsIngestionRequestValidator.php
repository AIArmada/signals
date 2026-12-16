<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\EntryPoints\Http;

use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\BrowserPayloadPolicy;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class SignalsIngestionRequestValidator
{
    public function __construct(
        private readonly RateLimiter $rateLimiter,
        private readonly BrowserPayloadPolicy $payloadPolicy,
    ) {}

    public function resolveTrackedProperty(Request $request, string $writeKey): TrackedProperty
    {
        $trackedProperty = $this->findActiveProperty($writeKey);

        // Domain matching is a browser policy check only. It is intentionally not
        // treated as authentication because Origin and Referer are spoofable.
        $this->assertRequestMatchesTrackedPropertyDomain($request, $trackedProperty);

        return $trackedProperty;
    }

    public function resolveTrustedProperty(string $writeKey): TrackedProperty
    {
        return $this->findActiveProperty($writeKey);
    }

    public function assertBrowserPayload(Request $request, string $writeKey, string $eventName): void
    {
        $this->assertPublicPayload($request, $writeKey, $eventName);
    }

    public function assertPublicPayload(Request $request, string $writeKey, ?string $eventName = null): void
    {
        $this->assertWriteKeyNotInQueryString($request);
        $this->assertPayloadWithinLimits($request, 'browser');
        if ($eventName === null) {
            $this->payloadPolicy->assertNoTrustedFields($request->all());
        } else {
            $this->payloadPolicy->assertEvent($eventName, $request->all());
        }

        $this->assertRateLimit(
            key: 'signals:browser:ip:' . hash('sha256', $request->ip() ?? 'unknown'),
            attempts: max(1, (int) config('signals.ingestion.browser.rate_limit_per_minute', 1200)),
        );
        $this->assertRateLimit(
            key: 'signals:browser:property:' . hash('sha256', $writeKey),
            attempts: max(1, (int) config('signals.ingestion.browser.property_rate_limit_per_minute', 30000)),
        );
    }

    public function assertTrustedPayloadWithinLimits(Request $request, ?string $writeKey = null): void
    {
        $this->assertWriteKeyNotInQueryString($request);
        $this->assertPayloadWithinLimits($request, 'trusted');
        $this->assertRateLimit(
            key: 'signals:trusted:ip:' . hash('sha256', $request->ip() ?? 'unknown'),
            attempts: max(1, (int) config('signals.ingestion.trusted.rate_limit_per_minute', 60000)),
        );

        if ($writeKey !== null && $writeKey !== '') {
            $this->assertRateLimit(
                key: 'signals:trusted:property:' . hash('sha256', $writeKey),
                attempts: max(1, (int) config('signals.ingestion.trusted.property_rate_limit_per_minute', 60000)),
            );
        }
    }

    public function assertBatchEnvelope(Request $request, string $writeKey, int $eventCount, bool $trusted): void
    {
        $this->assertWriteKeyNotInQueryString($request);

        if ($request->query->has('consent_token') || $request->query->has('consent_revision')) {
            throw ValidationException::withMessages(['payload' => 'Consent must not be sent in a query string.']);
        }

        $maxBytes = max(1024, min(1048576, (int) config('signals.ingestion.batch.max_bytes', 262144)));

        if (mb_strlen($request->getContent(), '8bit') > $maxBytes) {
            throw ValidationException::withMessages(['payload' => 'Signals batch exceeds its byte limit.']);
        }

        $boundary = $trusted ? 'trusted' : 'browser';
        $this->assertRateLimit('signals:' . $boundary . ':ip:' . hash('sha256', $request->ip() ?? 'unknown'), max(1, (int) config("signals.ingestion.{$boundary}.rate_limit_per_minute", $trusted ? 60000 : 1200)), $eventCount);
        $this->assertRateLimit('signals:' . $boundary . ':property:' . hash('sha256', $writeKey), max(1, (int) config("signals.ingestion.{$boundary}.property_rate_limit_per_minute", $trusted ? 60000 : 30000)), $eventCount);
    }

    /** @param array<string, mixed> $event */
    public function assertBatchEvent(array $event, bool $trusted): void
    {
        $boundary = $trusted ? 'trusted' : 'browser';
        $this->payloadPolicy->assertStructure($event, $boundary);
        $maxBytes = max(1024, (int) config("signals.ingestion.{$boundary}.max_bytes", 32768));

        if (mb_strlen(json_encode($event, JSON_THROW_ON_ERROR), '8bit') > $maxBytes) {
            throw ValidationException::withMessages(['payload' => 'Signals event exceeds its byte limit.']);
        }

        if (! $trusted) {
            $name = $event['event_name'] ?? null;

            if (! is_string($name)) {
                throw ValidationException::withMessages(['event_name' => 'An event name is required.']);
            }

            $this->payloadPolicy->assertEvent($name, $event);
        }
    }

    private function findActiveProperty(string $writeKey): TrackedProperty
    {
        return TrackedProperty::query()
            ->withoutOwnerScope()
            ->where('write_key', $writeKey)
            ->where('is_active', true)
            ->firstOrFail();
    }

    private function assertWriteKeyNotInQueryString(Request $request): void
    {
        if ($request->query('write_key') !== null) {
            throw ValidationException::withMessages([
                'write_key' => 'The write key must be sent in the request body, not the query string.',
            ]);
        }
    }

    private function assertPayloadWithinLimits(Request $request, string $boundary): void
    {
        $maxBytes = max(1024, (int) config("signals.ingestion.{$boundary}.max_bytes", 32768));

        $content = $request->getContent();

        if (mb_strlen($content, '8bit') > $maxBytes) {
            throw ValidationException::withMessages([
                'payload' => "The {$boundary} Signals payload exceeds {$maxBytes} bytes.",
            ]);
        }

        $this->payloadPolicy->assertStructure($request->all(), $boundary);
    }

    private function assertRateLimit(string $key, int $attempts, int $amount = 1): void
    {
        if ($this->rateLimiter->increment($key, 60, $amount) > $attempts) {
            throw new HttpException(429, 'Signals ingestion rate limit exceeded.');
        }
    }

    private function assertRequestMatchesTrackedPropertyDomain(Request $request, TrackedProperty $trackedProperty): void
    {
        $configuredDomain = $this->normalizeHost($trackedProperty->domain);

        if ($configuredDomain === null) {
            return;
        }

        $observedHosts = $this->extractObservedHosts($request);

        if ($observedHosts === []) {
            throw ValidationException::withMessages([
                'write_key' => 'Signals ingestion requires a request origin or URL that matches the tracked property domain.',
            ]);
        }

        foreach ($observedHosts as $observedHost) {
            if ($this->hostMatchesDomain($observedHost, $configuredDomain)) {
                return;
            }
        }

        throw ValidationException::withMessages([
            'write_key' => 'Signals ingestion origin does not match the tracked property domain.',
        ]);
    }

    /** @return list<string> */
    private function extractObservedHosts(Request $request): array
    {
        $hosts = [];

        foreach ([$request->input('url'), $request->headers->get('Origin'), $request->headers->get('Referer')] as $value) {
            $host = $this->normalizeHost($value);

            if ($host !== null) {
                $hosts[] = $host;
            }
        }

        return array_values(array_unique($hosts));
    }

    private function normalizeHost(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        $host = $value;

        if (str_contains($value, '://')) {
            $parsedHost = parse_url($value, PHP_URL_HOST);

            if (! is_string($parsedHost) || $parsedHost === '') {
                return null;
            }

            $host = $parsedHost;
        }

        return mb_strtolower(mb_trim($host, ". \t\n\r\0\x0B"));
    }

    private function hostMatchesDomain(string $observedHost, string $configuredDomain): bool
    {
        return $observedHost === $configuredDomain
            || str_ends_with($observedHost, '.' . $configuredDomain);
    }
}
