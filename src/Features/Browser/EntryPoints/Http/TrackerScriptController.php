<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Browser\EntryPoints\Http;

use AIArmada\Signals\Features\Browser\Support\TrackerBundleCache;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class TrackerScriptController
{
    private const int IMMUTABLE_MAX_AGE_SECONDS = 86400;

    private const int REVALIDATE_MAX_AGE_SECONDS = 3600;

    public function __construct(
        private readonly TrackerBundleCache $bundles,
    ) {}

    public static function version(): string
    {
        return app(TrackerBundleCache::class)->resolve()['version'];
    }

    public function __invoke(Request $request): Response
    {
        $bundle = $this->bundles->resolve();
        $etag = $bundle['etag'];
        $requestedVersion = $request->query('v');
        $immutable = is_string($requestedVersion) && hash_equals($bundle['version'], $requestedVersion);
        $cacheControl = $immutable
            ? 'public, max-age=' . self::IMMUTABLE_MAX_AGE_SECONDS . ', immutable'
            : 'public, max-age=' . self::REVALIDATE_MAX_AGE_SECONDS . ', must-revalidate';

        if (self::etagMatches($request->headers->get('If-None-Match'), $etag)) {
            return response('', 304, [
                'Cache-Control' => $cacheControl,
                'ETag' => $etag,
            ]);
        }

        return response($bundle['script'], 200, [
            'Content-Type' => 'application/javascript; charset=UTF-8',
            'Cache-Control' => $cacheControl,
            'ETag' => $etag,
        ]);
    }

    private static function etagMatches(?string $header, string $etag): bool
    {
        if ($header === null || $header === '') {
            return false;
        }

        foreach (explode(',', $header) as $candidate) {
            $candidate = mb_trim($candidate);

            if ($candidate === '*') {
                return true;
            }

            if (str_starts_with($candidate, 'W/')) {
                $candidate = mb_substr($candidate, 2);
            }

            if (hash_equals($etag, $candidate)) {
                return true;
            }
        }

        return false;
    }
}
