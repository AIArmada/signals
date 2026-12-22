<?php

declare(strict_types=1);

use AIArmada\Signals\Features\Ingestion\EntryPoints\Http\AnalyticsQueryController;
use AIArmada\Signals\Features\Ingestion\EntryPoints\Http\BatchSignalController;
use AIArmada\Signals\Features\Ingestion\EntryPoints\Http\BrowserEventController;
use AIArmada\Signals\Features\Ingestion\EntryPoints\Http\GeolocationController;
use AIArmada\Signals\Features\Ingestion\EntryPoints\Http\IdentifyController;
use AIArmada\Signals\Features\Ingestion\EntryPoints\Http\Middleware\VerifyTrustedSignalSignature;
use AIArmada\Signals\Features\Ingestion\EntryPoints\Http\PageViewController;
use AIArmada\Signals\Features\Ingestion\EntryPoints\Http\TrustedOutcomeController;
use AIArmada\Signals\Support\Http\Middleware\AuthenticateSignalsAnalytics;
use AIArmada\Signals\Support\Http\Middleware\EnsureSignalsHttpFeatureEnabled;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route;

$middleware = Arr::wrap(config('signals.http.middleware', ['api']));
$analyticsMiddleware = Arr::wrap(config('signals.http.analytics_middleware') ?? $middleware);
$prefix = config('signals.http.prefix', 'api/signals');

Route::middleware([
    EnsureSignalsHttpFeatureEnabled::for(EnsureSignalsHttpFeatureEnabled::ANALYTICS),
    ...$analyticsMiddleware,
    AuthenticateSignalsAnalytics::class,
    'throttle:60,1',
])
    ->prefix($prefix)
    ->group(function (): void {
        Route::post('/analytics/query', AnalyticsQueryController::class)
            ->name('signals.analytics.query');
    });

Route::middleware($middleware)
    ->prefix($prefix)
    ->group(function (): void {
        $browserMiddleware = config('signals.integrations.browser.consent.enabled', false)
            ? [EncryptCookies::class, 'throttle:signals-collect']
            : ['throttle:signals-collect'];

        Route::middleware($browserMiddleware)->group(function (): void {
            Route::post('/collect/identify', IdentifyController::class)
                ->name('signals.collect.identify');

            Route::post('/collect/browser-batch', [BatchSignalController::class, 'browser'])
                ->name('signals.collect.browser-batch');

            Route::post('/collect/browser-event', BrowserEventController::class)
                ->name('signals.collect.browser-event');

            Route::post('/collect/pageview', PageViewController::class)
                ->name('signals.collect.pageview');

            Route::post('/collect/geo', GeolocationController::class)
                ->name('signals.collect.geo');
        });

        Route::post('/collect/server-batch', [BatchSignalController::class, 'trusted'])
            ->middleware(VerifyTrustedSignalSignature::class)
            ->name('signals.collect.server-batch');

        Route::post('/collect/server-outcome', TrustedOutcomeController::class)
            ->middleware(VerifyTrustedSignalSignature::class)
            ->name('signals.collect.server-outcome');
    });
