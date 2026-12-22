<?php

declare(strict_types=1);

namespace AIArmada\Signals\Support\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

final class EnsureSignalsHttpFeatureEnabled
{
    public const string ANALYTICS = 'analytics_enabled';

    public const string EXPORTS = 'exports_enabled';

    private const array SUPPORTED_FEATURES = [
        self::ANALYTICS,
        self::EXPORTS,
    ];

    public static function for(string $feature): string
    {
        self::assertSupportedFeature($feature);

        return self::class . ':' . $feature;
    }

    public function handle(Request $request, Closure $next, string $feature): Response
    {
        self::assertSupportedFeature($feature);

        if (! (bool) config('signals.http.' . $feature, false)) {
            return response()
                ->json(['message' => 'Not Found.'], 404)
                ->header('Cache-Control', 'private, no-store');
        }

        return $next($request);
    }

    private static function assertSupportedFeature(string $feature): void
    {
        if (! in_array($feature, self::SUPPORTED_FEATURES, true)) {
            throw new InvalidArgumentException("Unsupported Signals HTTP feature flag [{$feature}].");
        }
    }
}
