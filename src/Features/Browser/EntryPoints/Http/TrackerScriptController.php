<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Browser\EntryPoints\Http;

use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class TrackerScriptController
{
    public function __invoke(Request $request): Response
    {
        $trackerScriptPattern = preg_quote('/' . mb_ltrim((string) config('signals.http.tracker_script', 'tracker.js'), '/'), '/');

        $directory = dirname(__DIR__, 5) . '/resources/js/';
        $script = file_get_contents($directory . 'tracker.js');
        $transport = file_get_contents($directory . 'transport.js');
        $performance = file_get_contents($directory . 'performance.js');
        $engagement = file_get_contents($directory . 'engagement.js');

        if ($script === false || $transport === false || $performance === false || $engagement === false) {
            abort(500, 'Signals tracker assets are unavailable.');
        }

        $script = str_replace('__SIGNALS_TRANSPORT__', str_replace('export function createSignalsTransport', 'function createSignalsTransport', $transport), $script);
        $script = str_replace('__SIGNALS_PERFORMANCE__', str_replace('export function createSignalsPerformance', 'function createSignalsPerformance', $performance), $script);
        $script = str_replace('__SIGNALS_ENGAGEMENT__', str_replace('export function createSignalsEngagement', 'function createSignalsEngagement', $engagement), $script);
        $script = str_replace('__SIGNALS_PAGE_VIEW_EVENT__', json_encode((string) config('signals.defaults.page_view_event_name', 'page_view'), JSON_THROW_ON_ERROR), $script);

        $script = str_replace('__TRACKER_SCRIPT_PATTERN__', $trackerScriptPattern, $script);

        return response($script, 200, [
            'Content-Type' => 'application/javascript; charset=UTF-8',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
        ]);
    }
}
