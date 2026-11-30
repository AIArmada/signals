<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Contracts\UserAgentParser;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Queries\CrossTenantQuery;
use AIArmada\Signals\Support\DuplicateKeyViolation;
use AIArmada\Signals\Support\RecordingTransaction;
use AIArmada\Signals\Support\SignalIdentifier;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;

final readonly class ResolveSession
{
    public function __construct(
        private UserAgentParser $userAgentParser,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function handle(TrackedProperty $trackedProperty, ?SignalIdentity $identity, array $payload): ?SignalSession
    {
        $sessionIdentifier = SignalIdentifier::normalize($payload['session_identifier'] ?? null);

        if ($sessionIdentifier === null) {
            return null;
        }

        $startedAt = $this->parseTimestamp($payload['session_started_at'] ?? null)
            ?? $this->resolveOccurredAt($payload);

        $rawUserAgent = null;
        /** @var array{device_type: string|null, device_brand: string|null, device_model: string|null, browser: string|null, browser_version: string|null, os: string|null, os_version: string|null, is_bot: bool} $parsed */
        $parsed = ['device_type' => null, 'device_brand' => null, 'device_model' => null, 'browser' => null, 'browser_version' => null, 'os' => null, 'os_version' => null, 'is_bot' => false];
        $capturedIp = null;
        $request = null;

        if (! app()->runningInConsole() && app()->bound('request')) {
            $request = request();
            $rawUserAgent = $request->userAgent() ?? '';
            $parsed = $this->userAgentParser->parse($rawUserAgent);

            if (config('signals.features.ip_tracking.enabled', true)) {
                $ip = $this->resolveClientIp($request);
                if ($ip !== null) {
                    $capturedIp = config('signals.features.ip_tracking.anonymize', false)
                        ? $this->anonymizeIpAddress($ip)
                        : $ip;
                }
            }
        }

        $isBot = is_bool($payload['is_bot'] ?? null) ? $payload['is_bot'] : ($parsed['is_bot'] ?? false);
        $storeRaw = (bool) config('signals.features.ua_parsing.store_raw', true);
        $owner = OwnerContext::fromTypeAndId($trackedProperty->owner_type, $trackedProperty->owner_id);

        try {
            return OwnerContext::withOwner($owner, fn (): SignalSession => RecordingTransaction::run(function () use (
                $trackedProperty,
                $identity,
                $payload,
                $sessionIdentifier,
                $startedAt,
                $request,
                $parsed,
                $rawUserAgent,
                $capturedIp,
                $isBot,
                $storeRaw
            ): SignalSession {
                // Non-locking existence probe first: locking a missing row
                // would take a gap lock and deadlock concurrent creators.
                $knownId = CrossTenantQuery::sessionQuery($trackedProperty, $sessionIdentifier)->value('id');

                if ($knownId !== null) {
                    $locked = CrossTenantQuery::sessionQuery($trackedProperty, $sessionIdentifier)
                        ->lockForUpdate()
                        ->first();

                    if ($locked instanceof SignalSession) {
                        $this->fillSession($locked, $identity, $payload, $request, $parsed, $rawUserAgent, $capturedIp, $isBot, $storeRaw);
                        $this->syncOwnerFromProperty($locked, $trackedProperty);
                        $locked->save();

                        return $locked;
                    }
                }

                $session = new SignalSession([
                    'tracked_property_id' => $trackedProperty->id,
                    'session_identifier' => $sessionIdentifier,
                    'started_at' => $startedAt,
                ]);
                $this->fillSession($session, $identity, $payload, $request, $parsed, $rawUserAgent, $capturedIp, $isBot, $storeRaw);
                $session->bounced_at = CarbonImmutable::now();
                $this->syncOwnerFromProperty($session, $trackedProperty);
                $session->save();

                return $session;
            }));
        } catch (QueryException $e) {
            if (! DuplicateKeyViolation::is($e)) {
                throw $e;
            }
        }

        return OwnerContext::withOwner($owner, fn (): SignalSession => RecordingTransaction::run(function () use (
            $trackedProperty,
            $identity,
            $payload,
            $sessionIdentifier,
            $request,
            $parsed,
            $rawUserAgent,
            $capturedIp,
            $isBot,
            $storeRaw
        ): SignalSession {
            $session = CrossTenantQuery::sessionQuery($trackedProperty, $sessionIdentifier)
                ->lockForUpdate()
                ->firstOrFail();

            $this->fillSession($session, $identity, $payload, $request, $parsed, $rawUserAgent, $capturedIp, $isBot, $storeRaw);
            $this->syncOwnerFromProperty($session, $trackedProperty);
            $session->save();

            return $session;
        }));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array{device_type: string|null, device_brand: string|null, device_model: string|null, browser: string|null, browser_version: string|null, os: string|null, os_version: string|null, is_bot: bool}  $parsed
     */
    private function fillSession(
        SignalSession $session,
        ?SignalIdentity $identity,
        array $payload,
        ?Request $request,
        array $parsed,
        ?string $rawUserAgent,
        ?string $capturedIp,
        bool $isBot,
        bool $storeRaw,
    ): void {
        $session->fill([
            'signal_identity_id' => $identity->id ?? $session->signal_identity_id,
            'entry_path' => $session->entry_path ?? ($payload['path'] ?? null),
            'country_code' => $session->country_code ?? $this->resolveCountryCode($request, $payload),
            'country_source' => $session->country_source ?? $this->resolveCountrySource($request, $payload),
            'device_type' => $payload['device_type'] ?? ($parsed['device_type'] ?? $session->device_type),
            'device_brand' => $payload['device_brand'] ?? ($parsed['device_brand'] ?? $session->device_brand),
            'device_model' => $payload['device_model'] ?? ($parsed['device_model'] ?? $session->device_model),
            'browser' => $payload['browser'] ?? ($parsed['browser'] ?? $session->browser),
            'browser_version' => $payload['browser_version'] ?? ($parsed['browser_version'] ?? $session->browser_version),
            'os' => $payload['os'] ?? ($parsed['os'] ?? $session->os),
            'os_version' => $payload['os_version'] ?? ($parsed['os_version'] ?? $session->os_version),
            'identified_as_bot_at' => $isBot ? CarbonImmutable::now() : null,
            'user_agent' => $session->user_agent ?? ($rawUserAgent !== null && $storeRaw ? $rawUserAgent : null),
            'ip_address' => $session->ip_address ?? $capturedIp,
            'referrer' => $session->referrer ?? ($payload['referrer'] ?? null),
            'utm_source' => $payload['utm_source'] ?? $session->utm_source,
            'utm_medium' => $payload['utm_medium'] ?? $session->utm_medium,
            'utm_campaign' => $payload['utm_campaign'] ?? $session->utm_campaign,
            'utm_content' => $payload['utm_content'] ?? $session->utm_content,
            'utm_term' => $payload['utm_term'] ?? $session->utm_term,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function resolveOccurredAt(array $payload): CarbonImmutable
    {
        $occurredAt = $payload['occurred_at'] ?? null;

        return $this->parseTimestamp($occurredAt) ?? CarbonImmutable::now();
    }

    private function parseTimestamp(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || mb_trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (InvalidFormatException) {
            return null;
        }
    }

    private function syncOwnerFromProperty(SignalSession $model, TrackedProperty $trackedProperty): void
    {
        $model->owner_type = $trackedProperty->owner_type;
        $model->owner_id = $trackedProperty->owner_id;
    }

    /** @param array<string, mixed> $payload */
    private function resolveCountryCode(?Request $request, array $payload): ?string
    {
        return $this->resolveCountry($request, $payload)['code'];
    }

    /** @param array<string, mixed> $payload */
    private function resolveCountrySource(?Request $request, array $payload): ?string
    {
        return $this->resolveCountry($request, $payload)['source'];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{code: string|null, source: string|null}
     */
    private function resolveCountry(?Request $request, array $payload): array
    {
        if ($request !== null && $request->isFromTrustedProxy()) {
            $countryCode = $this->normalizeCountryCode($request->header('CF-IPCountry'));

            if ($countryCode !== null && ! in_array($countryCode, ['XX', 'T1'], true)) {
                return ['code' => $countryCode, 'source' => 'cloudflare'];
            }
        }

        $countryCode = $this->normalizeCountryCode($payload['country_code'] ?? null);

        return $countryCode === null
            ? ['code' => null, 'source' => null]
            : ['code' => $countryCode, 'source' => 'payload'];
    }

    private function normalizeCountryCode(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $countryCode = mb_strtoupper($value);

        return preg_match('/\A[A-Z]{2}\z/', $countryCode) === 1 ? $countryCode : null;
    }

    private function resolveClientIp(Request $request): ?string
    {
        if ($request->isFromTrustedProxy()) {
            $cfIp = $request->header('CF-Connecting-IP');
            if ($cfIp !== null && filter_var($cfIp, FILTER_VALIDATE_IP) !== false) {
                return $cfIp;
            }
        }

        return $request->ip();
    }

    private function anonymizeIpAddress(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $packed = inet_pton($ip);
            if ($packed === false) {
                return $ip;
            }
            $anonymized = mb_substr($packed, 0, 6, '8bit') . str_repeat("\x00", 10);

            return inet_ntop($anonymized) ?: $ip;
        }

        $parts = explode('.', $ip);
        if (count($parts) === 4) {
            $parts[3] = '0';

            return implode('.', $parts);
        }

        return $ip;
    }
}
