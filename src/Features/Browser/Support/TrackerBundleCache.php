<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Browser\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

final class TrackerBundleCache
{
    /** @var list<string> */
    public const array ASSET_FILES = ['tracker.js', 'transport.js', 'performance.js', 'engagement.js', 'heatmaps.js'];

    /** @var array<string, array{script: string, etag: string, version: string}> */
    private array $bundles = [];

    private ?string $manifestFingerprint = null;

    public function __construct(
        private string $directory = __DIR__ . '/../../../../resources/js',
    ) {}

    /**
     * @return array{files: array<string, string>, fingerprint: string}
     */
    public static function computeManifest(string $directory): array
    {
        $dir = mb_rtrim($directory, '/') . '/';
        $files = [];

        foreach (self::ASSET_FILES as $file) {
            $hash = @hash_file('sha256', $dir . $file);

            if ($hash === false) {
                abort(500, 'Signals tracker assets are unavailable.');
            }

            $files[$file] = $hash;
        }

        return [
            'files' => $files,
            'fingerprint' => hash('sha256', json_encode($files, JSON_THROW_ON_ERROR)),
        ];
    }

    /**
     * @return array{script: string, etag: string, version: string}
     */
    public function resolve(?string $directory = null): array
    {
        $dir = mb_rtrim($directory ?? $this->directory, '/') . '/';
        $fingerprint = $this->fingerprint($dir, $directory === null);
        $trackerScript = (string) config('signals.http.tracker_script', 'tracker.js');
        $pageViewEvent = (string) config('signals.defaults.page_view_event_name', 'page_view');

        $cacheKey = 'signals.tracker.bundle.' . hash('sha256', serialize([
            'fingerprint' => $fingerprint,
            'tracker_script' => $trackerScript,
            'page_view_event' => $pageViewEvent,
        ]));

        if (isset($this->bundles[$cacheKey])) {
            return $this->bundles[$cacheKey];
        }

        $cached = Cache::get($cacheKey);

        if (is_array($cached)) {
            $script = $cached['script'] ?? null;
            $etag = $cached['etag'] ?? null;
            $version = $cached['version'] ?? null;

            if (is_string($script) && is_string($etag) && is_string($version)) {
                return $this->bundles[$cacheKey] = ['script' => $script, 'etag' => $etag, 'version' => $version];
            }
        }

        $script = file_get_contents($dir . 'tracker.js');
        $transport = file_get_contents($dir . 'transport.js');
        $performance = file_get_contents($dir . 'performance.js');
        $engagement = file_get_contents($dir . 'engagement.js');
        $heatmaps = file_get_contents($dir . 'heatmaps.js');

        if ($script === false || $transport === false || $performance === false || $engagement === false || $heatmaps === false) {
            abort(500, 'Signals tracker assets are unavailable.');
        }

        $trackerScriptPattern = preg_quote('/' . mb_ltrim($trackerScript, '/'), '/');

        $script = str_replace('__SIGNALS_TRANSPORT__', str_replace('export function createSignalsTransport', 'function createSignalsTransport', $transport), $script);
        $script = str_replace('__SIGNALS_PERFORMANCE__', str_replace('export function createSignalsPerformance', 'function createSignalsPerformance', $performance), $script);
        $script = str_replace('__SIGNALS_ENGAGEMENT__', str_replace('export function createSignalsEngagement', 'function createSignalsEngagement', $engagement), $script);
        $script = str_replace('__SIGNALS_HEATMAPS__', str_replace('export function createSignalsHeatmaps', 'function createSignalsHeatmaps', $heatmaps), $script);
        $script = str_replace('__SIGNALS_PAGE_VIEW_EVENT__', json_encode($pageViewEvent, JSON_THROW_ON_ERROR), $script);
        $script = str_replace('__TRACKER_SCRIPT_PATTERN__', $trackerScriptPattern, $script);

        $digest = hash('sha256', $script);
        $bundle = [
            'script' => $script,
            'etag' => '"' . $digest . '"',
            'version' => mb_substr($digest, 0, 16),
        ];

        Cache::put($cacheKey, $bundle, CarbonImmutable::now()->addDay());
        $this->bundles[$cacheKey] = $bundle;

        return $bundle;
    }

    public function flush(): void
    {
        $this->bundles = [];
        $this->manifestFingerprint = null;
    }

    private function fingerprint(string $dir, bool $isDefaultDirectory): string
    {
        if ($isDefaultDirectory && $this->manifestFingerprint !== null) {
            return $this->manifestFingerprint;
        }

        $manifestPath = $dir . 'tracker-manifest.php';

        if (is_file($manifestPath)) {
            $manifest = require $manifestPath;

            if (is_array($manifest) && is_string($manifest['fingerprint'] ?? null) && $manifest['fingerprint'] !== '') {
                if ($isDefaultDirectory) {
                    $this->manifestFingerprint = $manifest['fingerprint'];
                }

                return $manifest['fingerprint'];
            }
        }

        $fingerprint = self::computeManifest($dir)['fingerprint'];

        if ($isDefaultDirectory) {
            $this->manifestFingerprint = $fingerprint;
        }

        return $fingerprint;
    }
}
