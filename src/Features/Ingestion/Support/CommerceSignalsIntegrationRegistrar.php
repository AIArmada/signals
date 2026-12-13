<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Support;

use AIArmada\Signals\Features\Ingestion\EntryPoints\Listeners\RecordCommerceSignal;
use Illuminate\Support\Facades\Event;

final class CommerceSignalsIntegrationRegistrar
{
    public function boot(): void
    {
        foreach (SignalEventMap::enabledEvents() as $eventClass) {
            if (class_exists($eventClass)) {
                Event::listen($eventClass, RecordCommerceSignal::class);
            }
        }
    }
}
