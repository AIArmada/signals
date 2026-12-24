<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

use Illuminate\Http\Request;

final readonly class BrowserConsentCookie
{
    public function __construct(
        public string $propertyId,
        public string $subject,
        public string $token,
    ) {}

    /** @return non-empty-string */
    public static function namePrefix(): string
    {
        $prefix = config('signals.integrations.browser.consent.cookie.name_prefix', 'signals_consent_');

        if (! is_string($prefix) || preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $prefix) !== 1) {
            return 'signals_consent_';
        }

        return $prefix;
    }

    /** @return non-empty-string */
    public static function nameFor(string $propertyId): string
    {
        return self::namePrefix() . str_replace('-', '', $propertyId);
    }

    public static function read(Request $request, string $propertyId): ?self
    {
        $value = $request->cookies->get(self::nameFor($propertyId));

        if (! is_string($value) || mb_strlen($value, '8bit') > 512) {
            return null;
        }

        $parts = explode(':', $value);

        if (count($parts) !== 3 || $parts[0] !== $propertyId || preg_match('/\A[0-9a-f-]{36}\z/', $parts[0]) !== 1
            || preg_match('/\A[a-f0-9]{64}\z/', $parts[1]) !== 1 || preg_match('/\A[a-f0-9]{64}\z/', $parts[2]) !== 1) {
            return null;
        }

        return new self($parts[0], $parts[1], $parts[2]);
    }

    public function value(): string
    {
        return $this->propertyId . ':' . $this->subject . ':' . $this->token;
    }
}
