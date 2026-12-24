<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Support;

use AIArmada\Signals\Contracts\UserAgentParser;
use AIArmada\Signals\Features\Ingestion\Api\IpTreatmentMode;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Throwable;

final readonly class HttpRequestSessionMetadata
{
    public const string HASH_SALT_CACHE_PREFIX = 'signals:ip-hash-salt:';

    public const string HASHED_IP_PATTERN = '/\Ah:[0-9a-f]{32}\z/';

    /** @var list<string> */
    public const array CLIENT_OVERRIDE_KEYS = [
        'device_type',
        'device_brand',
        'device_model',
        'browser',
        'browser_version',
        'os',
        'os_version',
        'is_bot',
        'country_code',
        'country_source',
        'ip_address',
    ];

    /** @var list<string> */
    private const array IGNORED_COUNTRY_CODES = ['XX', 'T1'];

    /** @var list<string> */
    private const array MOBILE_PLATFORMS = ['ios', 'ipados', 'android'];

    /** @var list<string> */
    private const array MOBILE_DEVICE_TYPES = ['mobile', 'tablet'];

    /** @var list<string> */
    private const array COUNTRY_SOURCES = ['cloudflare', 'payload'];

    /** @var list<string> */
    private const array DEVICE_FIELDS = [
        'device_type',
        'device_brand',
        'device_model',
        'browser',
        'browser_version',
        'os',
        'os_version',
    ];

    public function __construct(
        private UserAgentParser $userAgentParser,
    ) {}

    /**
     * @return array{
     *     device_type: string|null,
     *     device_brand: string|null,
     *     device_model: string|null,
     *     browser: string|null,
     *     browser_version: string|null,
     *     os: string|null,
     *     os_version: string|null,
     *     is_bot: bool,
     *     country_code: string|null,
     *     country_source: string|null,
     *     ip_address: string|null,
     * }
     */
    public function capture(Request $request, string $propertyId = ''): array
    {
        $parsed = $this->parseUserAgent((string) $request->userAgent());
        $countryCode = null;
        $countrySource = null;

        if ($request->isFromTrustedProxy()) {
            $normalized = $this->normalizeCountryCode($request->header('CF-IPCountry'));

            if ($normalized !== null && ! in_array($normalized, self::IGNORED_COUNTRY_CODES, true)) {
                $countryCode = $normalized;
                $countrySource = 'cloudflare';
            }
        }

        $ipAddress = null;

        if ($this->ipMode() !== IpTreatmentMode::Drop) {
            $clientIp = $this->resolveClientIp($request);

            if ($clientIp !== null) {
                $ipAddress = $this->processIpAddress($clientIp, $propertyId);
            }
        }

        return [
            ...$parsed,
            'country_code' => $countryCode,
            'country_source' => $countrySource,
            'ip_address' => $ipAddress,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array{
     *     device_type: string|null,
     *     device_brand: string|null,
     *     device_model: string|null,
     *     browser: string|null,
     *     browser_version: string|null,
     *     os: string|null,
     *     os_version: string|null,
     *     is_bot: bool,
     *     country_code: string|null,
     *     country_source: string|null,
     *     ip_address: string|null,
     * }  $captured
     * @return array<string, mixed>
     */
    public function applyToBrowserPayload(array $payload, array $captured): array
    {
        $mobileOs = null;
        $mobileDeviceType = null;
        $properties = $payload['properties'] ?? null;

        if (! $captured['is_bot'] && is_array($properties) && ($properties['client_origin'] ?? null) === 'mobile') {
            $rawOs = $payload['os'] ?? null;

            if (is_string($rawOs)) {
                $candidateOs = mb_strtolower($rawOs);

                if (in_array($candidateOs, self::MOBILE_PLATFORMS, true)) {
                    $mobileOs = $candidateOs;
                }
            }

            $rawDeviceType = $payload['device_type'] ?? null;

            if (is_string($rawDeviceType)) {
                $candidateDeviceType = mb_strtolower($rawDeviceType);

                if (in_array($candidateDeviceType, self::MOBILE_DEVICE_TYPES, true)) {
                    $mobileDeviceType = $candidateDeviceType;
                }
            }
        }

        foreach (self::CLIENT_OVERRIDE_KEYS as $key) {
            unset($payload[$key]);
        }

        foreach (self::DEVICE_FIELDS as $field) {
            if ($captured[$field] !== null) {
                $payload[$field] = $captured[$field];
            }
        }

        $payload['is_bot'] = $captured['is_bot'];

        if ($captured['country_code'] !== null) {
            $payload['country_code'] = $captured['country_code'];
            $payload['country_source'] = $captured['country_source'];
        }

        if ($captured['ip_address'] !== null) {
            $payload['ip_address'] = $captured['ip_address'];
        }

        if (! $captured['is_bot']) {
            if (! isset($payload['os']) && $mobileOs !== null) {
                $payload['os'] = $mobileOs;
            }

            if (! isset($payload['device_type']) && $mobileDeviceType !== null) {
                $payload['device_type'] = $mobileDeviceType;
            }
        }

        return $payload;
    }

    /**
     * @return array{
     *     device_type: string|null,
     *     device_brand: string|null,
     *     device_model: string|null,
     *     browser: string|null,
     *     browser_version: string|null,
     *     os: string|null,
     *     os_version: string|null,
     *     is_bot: bool,
     * }
     */
    public function parseUserAgent(string $userAgent): array
    {
        $empty = [
            'device_type' => null,
            'device_brand' => null,
            'device_model' => null,
            'browser' => null,
            'browser_version' => null,
            'os' => null,
            'os_version' => null,
            'is_bot' => false,
        ];

        if (! (bool) config('signals.features.ua_parsing.enabled', true)) {
            return $empty;
        }

        try {
            return $this->userAgentParser->parse($userAgent);
        } catch (Throwable) {
            return $empty;
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{code: string|null, source: string|null}
     */
    public function resolveCountry(?Request $request, array $payload): array
    {
        if ($request !== null && $request->isFromTrustedProxy()) {
            $countryCode = $this->normalizeCountryCode($request->header('CF-IPCountry'));

            if ($countryCode !== null && ! in_array($countryCode, self::IGNORED_COUNTRY_CODES, true)) {
                return ['code' => $countryCode, 'source' => 'cloudflare'];
            }
        }

        $countryCode = $this->normalizeCountryCode($payload['country_code'] ?? null);

        if ($countryCode === null) {
            return ['code' => null, 'source' => null];
        }

        return [
            'code' => $countryCode,
            'source' => $this->normalizeCountrySource($payload['country_source'] ?? null) ?? 'payload',
        ];
    }

    public function normalizeCountryCode(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $countryCode = mb_strtoupper(mb_trim($value, " \t"));

        return preg_match('/\A[A-Z]{2}\z/', $countryCode) === 1 ? $countryCode : null;
    }

    public function normalizeCountrySource(mixed $value): ?string
    {
        return is_string($value) && in_array($value, self::COUNTRY_SOURCES, true) ? $value : null;
    }

    public function normalizePayloadIpAddress(mixed $value, string $propertyId = ''): ?string
    {
        $mode = $this->ipMode();

        if ($mode === IpTreatmentMode::Drop || ! is_string($value)) {
            return null;
        }

        if ($mode === IpTreatmentMode::KeyedHash && preg_match(self::HASHED_IP_PATTERN, $value) === 1) {
            return $value;
        }

        return $this->processIpAddress($value, $propertyId);
    }

    public function resolveClientIp(Request $request): ?string
    {
        if ($request->isFromTrustedProxy()) {
            $cfIp = $request->header('CF-Connecting-IP');

            if ($cfIp !== null && filter_var($cfIp, FILTER_VALIDATE_IP) !== false) {
                return $cfIp;
            }
        }

        return $request->ip();
    }

    public function ipMode(): IpTreatmentMode
    {
        $raw = config('signals.features.ip_tracking.mode', IpTreatmentMode::Truncate->value);

        if (! is_string($raw)) {
            return IpTreatmentMode::Drop;
        }

        return IpTreatmentMode::tryFrom($raw) ?? IpTreatmentMode::Drop;
    }

    public function processIpAddress(string $ip, string $propertyId = ''): ?string
    {
        $mode = $this->ipMode();

        if ($mode === IpTreatmentMode::Drop) {
            return null;
        }

        $isIpv6 = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        $isIpv4 = ! $isIpv6 && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;

        if (! $isIpv4 && ! $isIpv6) {
            return null;
        }

        return match ($mode) {
            IpTreatmentMode::Raw => $ip,
            IpTreatmentMode::Truncate => $this->truncateIp($ip, $isIpv6),
            IpTreatmentMode::KeyedHash => $this->hashIp($ip, $propertyId),
        };
    }

    private function truncateIp(string $ip, bool $isIpv6): ?string
    {
        if ($isIpv6) {
            $prefixBits = config('signals.features.ip_tracking.ipv6_prefix_bits', 48);

            if (! is_int($prefixBits) || $prefixBits < 16 || $prefixBits > 128) {
                return null;
            }

            return $this->applyBitMask($ip, $prefixBits, 16);
        }

        $prefixBits = config('signals.features.ip_tracking.ipv4_prefix_bits', 24);

        if (! is_int($prefixBits) || $prefixBits < 8 || $prefixBits > 32) {
            return null;
        }

        return $this->applyBitMask($ip, $prefixBits, 4);
    }

    private function applyBitMask(string $ip, int $prefixBits, int $byteLength): ?string
    {
        $packed = inet_pton($ip);

        if ($packed === false || mb_strlen($packed, '8bit') !== $byteLength) {
            return null;
        }

        $masked = '';
        $remaining = $prefixBits;

        for ($i = 0; $i < $byteLength; $i++) {
            $byte = ord($packed[$i]);

            if ($remaining >= 8) {
                $masked .= chr($byte);
                $remaining -= 8;
            } elseif ($remaining > 0) {
                $mask = (0xFF << (8 - $remaining)) & 0xFF;
                $masked .= chr($byte & $mask);
                $remaining = 0;
            } else {
                $masked .= "\x00";
            }
        }

        $result = inet_ntop($masked);

        return is_string($result) ? $result : null;
    }

    private function hashIp(string $ip, string $propertyId): ?string
    {
        $rotationDays = config('signals.features.ip_tracking.hash_rotation_days', 1);

        if (! is_int($rotationDays) || $rotationDays < 1 || $rotationDays > 30) {
            return null;
        }

        $now = CarbonImmutable::now()->utc();
        $bucket = (string) intdiv($now->getTimestamp(), $rotationDays * 86400);
        $salt = $this->saltForBucket($bucket, $now, $rotationDays);

        if ($salt === null) {
            return null;
        }

        return 'h:' . mb_substr(hash_hmac('sha256', "{$propertyId}|{$bucket}|{$ip}", $salt), 0, 32);
    }

    private function saltForBucket(string $bucket, CarbonImmutable $now, int $rotationDays): ?string
    {
        $key = self::HASH_SALT_CACHE_PREFIX . $bucket;
        $ttl = $now->addDays($rotationDays + 1);

        try {
            $existing = Cache::get($key);

            if (is_string($existing) && $existing !== '') {
                return $existing;
            }

            $candidate = bin2hex(random_bytes(32));
            Cache::add($key, $candidate, $ttl);

            $resolved = Cache::get($key);

            return is_string($resolved) && $resolved !== '' ? $resolved : null;
        } catch (Throwable) {
            return null;
        }
    }
}
