<?php

declare(strict_types=1);

use AIArmada\Signals\Features\Reporting\EntryPoints\Http\ReportExportController;
use AIArmada\Signals\Features\Reporting\EntryPoints\Http\ReportScheduleController;
use AIArmada\Signals\Support\Http\Middleware\AuthenticateSignalsAnalytics;
use AIArmada\Signals\Support\Http\Middleware\EnsureSignalsHttpFeatureEnabled;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route;

$analyticsMiddleware = Arr::wrap(config('signals.http.analytics_middleware') ?? config('signals.http.middleware', ['api']));

Route::middleware([
    EnsureSignalsHttpFeatureEnabled::for(EnsureSignalsHttpFeatureEnabled::EXPORTS),
    ...$analyticsMiddleware,
    AuthenticateSignalsAnalytics::class,
    'throttle:60,1',
])
    ->prefix(config('signals.http.prefix', 'api/signals'))
    ->group(function (): void {
        Route::get('/analytics/schedules', [ReportScheduleController::class, 'index'])->name('signals.analytics.schedules.index');
        Route::post('/analytics/schedules', [ReportScheduleController::class, 'create'])->name('signals.analytics.schedules.create');
        Route::delete('/analytics/schedules/{schedule}', [ReportScheduleController::class, 'delete'])->whereUuid('schedule')->name('signals.analytics.schedules.delete');
        Route::get('/analytics/exports', [ReportExportController::class, 'index'])->name('signals.analytics.exports.index');
        Route::post('/analytics/exports', [ReportExportController::class, 'create'])->name('signals.analytics.exports.create');
        Route::get('/analytics/exports/{export}', [ReportExportController::class, 'status'])->whereUuid('export')->name('signals.analytics.exports.status');
        Route::get('/analytics/exports/{export}/download', [ReportExportController::class, 'download'])->whereUuid('export')->name('signals.analytics.exports.download');
    });
