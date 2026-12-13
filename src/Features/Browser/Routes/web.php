<?php

declare(strict_types=1);

use AIArmada\Signals\Features\Browser\EntryPoints\Http\BrowserConsentController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'throttle:30,1'])->prefix('signals/privacy')->group(function (): void {
    Route::get('/', [BrowserConsentController::class, 'show'])->name('signals.consent.show');
    Route::post('/', [BrowserConsentController::class, 'update'])->name('signals.consent.update');
});
