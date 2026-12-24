<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Support;

use AIArmada\Signals\Contracts\PrivacyEvaluationContext;
use Illuminate\Http\Request;

final class PrivacyContextFactory
{
    public static function fromCurrentRequest(?string $propertyId = null): PrivacyEvaluationContext
    {
        $request = app()->bound('request') ? app('request') : null;

        if (! $request instanceof Request) {
            return new PrivacyEvaluationContext(propertyId: $propertyId);
        }

        $host = $request->getHost();
        $path = $request->path();
        $countryCode = null;

        if ($request->isFromTrustedProxy()) {
            $rawCountry = mb_strtoupper(mb_trim((string) $request->header('CF-IPCountry', '')));
            $countryCode = preg_match('/\A[A-Z]{2}\z/', $rawCountry) === 1 && ! in_array($rawCountry, ['XX', 'T1'], true)
                ? $rawCountry
                : null;
        }

        return new PrivacyEvaluationContext(
            propertyId: $propertyId,
            gpcActive: mb_trim((string) $request->header('Sec-GPC', '')) === '1',
            dntActive: mb_trim((string) $request->header('DNT', '')) === '1',
            host: $host !== '' ? $host : null,
            path: $path !== '' ? '/' . mb_ltrim($path, '/') : null,
            locale: app()->getLocale() !== '' ? app()->getLocale() : null,
            countryCode: $countryCode,
        );
    }
}
