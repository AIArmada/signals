<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Support;

use AIArmada\CommerceSupport\Support\PublicHttpUrlGuard;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class HeatmapPagePolicy
{
    private const string VERSION_PATTERN = '/\A[A-Za-z0-9._-]{1,64}\z/';

    /** @var list<string> */
    private const RESTRICTED_SEGMENTS = [
        'account',
        'accounts',
        'admin',
        'administrator',
        'auth',
        'authentication',
        'billing',
        'checkout',
        'checkouts',
        'consent',
        'login',
        'logout',
        'oauth',
        'password',
        'pay',
        'payment',
        'payments',
        'profile',
        'profiles',
        'register',
        'reset',
        'signin',
        'signout',
        'signup',
        'sso',
        'verify',
        'verification',
    ];

    public function isEnabled(): bool
    {
        return (bool) config('signals.integrations.browser.heatmaps.enabled', false);
    }

    public function assertEnabled(): void
    {
        if (! $this->isEnabled()) {
            throw new InvalidArgumentException('Visual heatmaps are disabled.');
        }
    }

    public function normalizePath(mixed $path): string
    {
        if (! is_string($path) || $path === '' || mb_strlen($path, '8bit') > 255 || preg_match('/[\x00-\x1F\x7F%?#\\\\]/', $path) === 1) {
            throw new InvalidArgumentException('Heatmap path must be a canonical local path.');
        }

        if (! str_starts_with($path, '/')) {
            throw new InvalidArgumentException('Heatmap path must start with a slash.');
        }

        if ($path !== '/' && str_ends_with($path, '/')) {
            throw new InvalidArgumentException('Heatmap path must not end with a slash.');
        }

        if ($path === '/') {
            return '/';
        }

        $segments = explode('/', mb_substr($path, 1));

        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..' || preg_match('/\A[A-Za-z0-9._~!$&\'()+,;=:@-]+\z/', $segment) !== 1) {
                throw new InvalidArgumentException('Heatmap path contains an invalid segment.');
            }
        }

        return $path;
    }

    public function normalizeQueryPath(mixed $path): string
    {
        if (! is_string($path)) {
            throw new InvalidArgumentException('Heatmap path filter must be a string.');
        }

        if ($path === '/*') {
            return '/*';
        }

        if (str_ends_with($path, '/*')) {
            $base = mb_substr($path, 0, -2);

            return $this->normalizePath($base) . '/*';
        }

        return $this->normalizePath($path);
    }

    /**
     * @return array{property: string, origin: string, path: string, page_version: string}
     */
    public function assertApproved(TrackedProperty $property, string $path, string $pageVersion): array
    {
        $this->assertEnabled();
        $this->assertTrackedPropertyAllowed($property);
        $normalized = $this->normalizePath($path);

        if (preg_match(self::VERSION_PATTERN, $pageVersion) !== 1) {
            throw new InvalidArgumentException('Heatmap page version is invalid.');
        }

        foreach ($this->entriesForProperty($property) as $entry) {
            if ($entry['path'] === $normalized && $entry['page_version'] === $pageVersion) {
                return $entry;
            }
        }

        throw new InvalidArgumentException('Heatmap page is not approved.');
    }

    /**
     * @return list<array{property: string, origin: string, path: string, page_version: string}>
     */
    public function entriesForProperty(TrackedProperty $property): array
    {
        return $this->entriesForPropertyReference((string) $property->id, (string) $property->slug);
    }

    /**
     * @return list<array{property: string, origin: string, path: string, page_version: string}>
     */
    public function entriesForPropertyReference(string $propertyId, ?string $propertySlug = null): array
    {
        $entries = [];
        $slugEntries = [];
        $slugUsable = $propertySlug !== null && $propertySlug !== '';

        foreach ($this->configuredPages() as $entry) {
            if ($entry['property'] === $propertyId) {
                $entries[] = $entry;
            } elseif ($slugUsable && $entry['property'] === $propertySlug) {
                $slugEntries[] = $entry;
            }
        }

        if ($slugEntries !== [] && $propertySlug !== null && $propertySlug !== '' && $this->slugResolvesUniquelyTo($propertySlug, $propertyId)) {
            $entries = array_merge($entries, $slugEntries);
        }

        return $entries;
    }

    public function assertRequestOrigin(Request $request, string $approvedOrigin): void
    {
        if (! $this->requestOriginMatchesApprovedOrigin($request, $approvedOrigin)) {
            throw new InvalidArgumentException('Heatmap observation origin does not match the approved origin.');
        }
    }

    public function requestOriginMatchesApprovedOrigin(Request $request, string $approvedOrigin): bool
    {
        $originHeader = $request->headers->get('Origin');

        if (! is_string($originHeader) || mb_trim($originHeader) === '') {
            return false;
        }

        if ($this->normalizeObservedOrigin($originHeader) !== $approvedOrigin) {
            return false;
        }

        if ($this->normalizeObservedOrigin($request->getSchemeAndHttpHost()) !== $approvedOrigin) {
            return false;
        }

        return $this->rawHostMatchesApprovedOrigin($request, $approvedOrigin);
    }

    /**
     * @return list<array{property: string, origin: string, path: string, page_version: string}>
     */
    public function approvedEntriesForQuery(TrackedProperty $property, string $normalizedPattern): array
    {
        return array_values(array_filter(
            $this->entriesForProperty($property),
            fn (array $entry): bool => $this->entryMatchesQuery($entry, $normalizedPattern),
        ));
    }

    /**
     * @return list<array{property: string, origin: string, path: string, page_version: string}>
     */
    public function configuredPages(): array
    {
        $configured = config('signals.integrations.browser.heatmaps.pages', []);

        if (! is_array($configured)) {
            throw new InvalidArgumentException('Heatmap page registry must be a list.');
        }

        $entries = [];

        foreach ($configured as $key => $value) {
            if (! is_array($value)) {
                throw new InvalidArgumentException('Heatmap page registry entries must be objects.');
            }

            $path = $value['path'] ?? (is_string($key) && str_starts_with($key, '/') ? $key : null);
            $property = $value['property'] ?? null;
            $origin = $value['origin'] ?? null;
            $version = $value['page_version'] ?? null;

            if (! is_string($property) || mb_trim($property) === '' || mb_strlen($property, '8bit') > 255) {
                throw new InvalidArgumentException('Heatmap page requires a tracked property reference.');
            }

            if (! is_string($origin)) {
                throw new InvalidArgumentException('Heatmap page requires a trusted origin.');
            }

            if (! is_string($version) || preg_match(self::VERSION_PATTERN, $version) !== 1) {
                throw new InvalidArgumentException('Heatmap page requires a valid layout version.');
            }

            $normalizedPath = $this->normalizePath($path);
            $this->assertPathAllowed($normalizedPath);
            $normalizedOrigin = $this->normalizeOrigin($origin);
            $identity = $property . '|' . $normalizedPath . '|' . $version;

            if (isset($entries[$identity])) {
                throw new InvalidArgumentException('Heatmap page registry contains a duplicate entry.');
            }

            $entries[$identity] = [
                'property' => $property,
                'origin' => $normalizedOrigin,
                'path' => $normalizedPath,
                'page_version' => $version,
            ];
        }

        return array_values($entries);
    }

    public function samplingPercent(): int
    {
        $value = config('signals.integrations.browser.heatmaps.sampling_percent', 20);

        if (! is_int($value) || $value < 1 || $value > 100) {
            throw new InvalidArgumentException('Heatmap sampling percent must be an integer between 1 and 100.');
        }

        return $value;
    }

    public function snapshotDisk(): string
    {
        return $this->requiredSnapshotString('disk');
    }

    public function snapshotQueue(): string
    {
        return $this->requiredSnapshotString('queue');
    }

    public function snapshotNodeBinary(): string
    {
        return $this->requiredSnapshotString('node_binary');
    }

    public function snapshotRendererPath(): string
    {
        $configured = config('signals.integrations.browser.heatmaps.snapshots.renderer_path');
        $path = is_string($configured) && mb_trim($configured) !== ''
            ? mb_trim($configured)
            : dirname(__DIR__, 4) . '/resources/js/render-page-snapshot.mjs';

        if (! is_file($path)) {
            throw new InvalidArgumentException('Heatmap snapshot renderer script is unavailable.');
        }

        return $path;
    }

    public function snapshotTimeoutSeconds(): int
    {
        $value = config('signals.integrations.browser.heatmaps.snapshots.timeout_seconds', 45);

        if (! is_int($value) || $value < 5 || $value > 60) {
            throw new InvalidArgumentException('Heatmap snapshot timeout must be between 5 and 60 seconds.');
        }

        return $value;
    }

    public function snapshotMaxBytes(): int
    {
        $value = config('signals.integrations.browser.heatmaps.snapshots.max_bytes', 8388608);

        if (! is_int($value) || $value < 1024 || $value > 8388608) {
            throw new InvalidArgumentException('Heatmap snapshot byte limit must be between 1024 and 8388608.');
        }

        return $value;
    }

    /**
     * @return array<string, string>
     */
    public function snapshotNodeEnvironment(): array
    {
        $configured = config('signals.integrations.browser.heatmaps.snapshots.node_env', []);
        $allowed = ['PATH', 'HOME', 'NODE_PATH', 'PLAYWRIGHT_BROWSERS_PATH'];
        $environment = [];

        if (is_array($configured)) {
            foreach ($allowed as $key) {
                $value = $configured[$key] ?? null;

                if (is_string($value) && mb_trim($value) !== '') {
                    $environment[$key] = $value;
                }
            }
        }

        $environment['PATH'] ??= '/usr/local/bin:/usr/bin:/bin';

        return $environment;
    }

    private function assertTrackedPropertyAllowed(TrackedProperty $property): void
    {
        $type = $property->type ?? null;

        if ($property->getAttribute('is_active') === false || ($type !== null && $type !== '' && $type !== 'website')) {
            throw new InvalidArgumentException('Heatmap page requires an active website property.');
        }
    }

    /**
     * @param  array{property: string, origin: string, path: string, page_version: string}  $entry
     */
    private function entryMatchesQuery(array $entry, string $normalizedPattern): bool
    {
        if (! str_ends_with($normalizedPattern, '/*')) {
            return $entry['path'] === $normalizedPattern;
        }

        $base = $normalizedPattern === '/*' ? '/' : mb_substr($normalizedPattern, 0, -2);

        if ($base === '/') {
            return $entry['path'] === '/' || str_starts_with($entry['path'], '/');
        }

        return $entry['path'] === $base || str_starts_with($entry['path'], $base . '/');
    }

    private function slugResolvesUniquelyTo(string $slug, string $propertyId): bool
    {
        $ids = TrackedProperty::query()
            ->withoutOwnerScope()
            ->where('slug', $slug)
            ->limit(2)
            ->pluck('id');

        return $ids->count() === 1 && (string) $ids->first() === $propertyId;
    }

    private function normalizeObservedOrigin(string $origin): ?string
    {
        $origin = mb_trim($origin);
        $parts = parse_url($origin);

        if (! is_array($parts)) {
            return null;
        }

        $scheme = mb_strtolower((string) ($parts['scheme'] ?? ''));

        if (! in_array($scheme, ['https', 'http'], true)) {
            return null;
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) || (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/')) {
            return null;
        }

        $host = mb_strtolower(mb_trim((string) ($parts['host'] ?? ''), "[] \t\n\r\0\x0B."));

        if ($host === '') {
            return null;
        }

        $expectedPort = $scheme === 'https' ? 443 : 80;
        $port = isset($parts['port']) ? (int) $parts['port'] : $expectedPort;
        $hostRef = str_contains($host, ':') ? '[' . $host . ']' : $host;

        return $port === $expectedPort
            ? sprintf('%s://%s', $scheme, $hostRef)
            : sprintf('%s://%s:%d', $scheme, $hostRef, $port);
    }

    private function rawHostMatchesApprovedOrigin(Request $request, string $approvedOrigin): bool
    {
        $rawHost = $request->server->get('HTTP_HOST');

        if (! is_string($rawHost) || mb_trim($rawHost) === '') {
            return false;
        }

        $rawHost = mb_trim($rawHost);

        if (str_starts_with($rawHost, '[')) {
            $closing = mb_strpos($rawHost, ']');
            $host = $closing === false ? $rawHost : mb_substr($rawHost, 1, $closing - 1);
        } else {
            $host = explode(':', $rawHost)[0];
        }

        $host = mb_strtolower(mb_trim($host, "[] \t\n\r\0\x0B."));
        $approvedHost = mb_strtolower(mb_trim((string) parse_url($approvedOrigin, PHP_URL_HOST), "[] \t\n\r\0\x0B."));

        return $host !== '' && $host === $approvedHost;
    }

    private function normalizeOrigin(string $origin): string
    {
        $origin = mb_trim($origin);
        $parts = parse_url($origin);

        if (! is_array($parts)) {
            throw new InvalidArgumentException('Heatmap origin must be a valid absolute origin.');
        }

        $scheme = mb_strtolower((string) ($parts['scheme'] ?? ''));

        if (! in_array($scheme, ['https', 'http'], true)) {
            throw new InvalidArgumentException('Heatmap origin must use HTTPS.');
        }

        if ($scheme === 'http' && ! app()->environment(['local', 'testing'])) {
            throw new InvalidArgumentException('Heatmap origin must use HTTPS outside local testing environments.');
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) || (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/')) {
            throw new InvalidArgumentException('Heatmap origin must not include credentials, paths, query strings or fragments.');
        }

        $host = mb_strtolower(mb_trim((string) ($parts['host'] ?? ''), "[] \t\n\r\0\x0B."));

        if ($host === '' || in_array($host, ['localhost', 'localhost.localdomain'], true) || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            throw new InvalidArgumentException('Heatmap origin host must be public.');
        }

        $expectedPort = $scheme === 'https' ? 443 : 80;
        $port = isset($parts['port']) ? (int) $parts['port'] : $expectedPort;

        if ($port !== $expectedPort) {
            throw new InvalidArgumentException('Heatmap origin must use its standard port.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (! PublicHttpUrlGuard::isPublicIpAddress($host)) {
                throw new InvalidArgumentException('Heatmap origin must resolve to a public address.');
            }

            return sprintf('%s://%s', $scheme, str_contains($host, ':') ? '[' . $host . ']' : $host);
        }

        if (filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false || ! str_contains($host, '.')) {
            throw new InvalidArgumentException('Heatmap origin host must be a fully-qualified public hostname.');
        }

        return $scheme . '://' . $host;
    }

    private function assertPathAllowed(string $path): void
    {
        if ($path === '/') {
            return;
        }

        foreach (array_slice(explode('/', $path), 1) as $segment) {
            if (in_array(mb_strtolower($segment), self::RESTRICTED_SEGMENTS, true)) {
                throw new InvalidArgumentException('Heatmap pages must not include account, authentication, checkout, payment, admin or consent routes.');
            }
        }
    }

    private function requiredSnapshotString(string $key): string
    {
        $value = config('signals.integrations.browser.heatmaps.snapshots.' . $key);

        if (! is_string($value) || mb_trim($value) === '') {
            throw new InvalidArgumentException("Heatmap snapshot {$key} is not configured.");
        }

        return mb_trim($value);
    }
}
