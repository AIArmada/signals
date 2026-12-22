<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Support;

enum SignalConsentMode: string
{
    case Required = 'required';
    case AnonymousAnalytics = 'anonymous_analytics';

    public static function current(): self
    {
        if ((bool) config('signals.integrations.browser.consent.enabled', false)) {
            return self::Required;
        }

        $configured = config('signals.features.privacy.consent_mode', self::Required->value);

        return is_string($configured)
            ? (self::tryFrom($configured) ?? self::Required)
            : self::Required;
    }

    public function allowsAnonymousAnalytics(): bool
    {
        return $this === self::AnonymousAnalytics;
    }
}
