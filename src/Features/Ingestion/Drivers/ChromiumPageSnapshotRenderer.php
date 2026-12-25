<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Drivers;

use AIArmada\CommerceSupport\Drivers\Http\PinnedHttpClient;
use AIArmada\CommerceSupport\Support\PublicHttpUrlGuard;
use AIArmada\CommerceSupport\Support\ValidatedHttpTarget;
use AIArmada\Signals\Features\Ingestion\Contracts\PageSnapshotRenderer;
use AIArmada\Signals\Features\Ingestion\Contracts\PageSnapshotRequest;
use AIArmada\Signals\Features\Ingestion\Contracts\RenderedPageSnapshot;
use AIArmada\Signals\Features\Ingestion\Support\HeatmapPagePolicy;
use AIArmada\Signals\Features\Ingestion\Support\PageSnapshotValidator;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

final readonly class ChromiumPageSnapshotRenderer implements PageSnapshotRenderer
{
    private const int HTML_BYTE_LIMIT = 4194304;

    public function __construct(
        private PublicHttpUrlGuard $guard,
        private PinnedHttpClient $http,
        private HeatmapPagePolicy $policy,
    ) {}

    public function render(PageSnapshotRequest $request): RenderedPageSnapshot
    {
        $deadline = microtime(true) + min(60, $request->timeoutSeconds);
        $target = $this->validatedTarget($request);
        $this->preflight($request, $target, $deadline);

        $outputPath = $request->outputPath;

        if (file_exists($outputPath)) {
            throw new RuntimeException('Page snapshot output path already exists.');
        }

        $remainingSeconds = $deadline - microtime(true);

        if ($remainingSeconds <= 1.0) {
            throw new RuntimeException('Page snapshot deadline exhausted.');
        }

        $nodeTimeoutSeconds = $remainingSeconds - 1.0;

        $payload = json_encode([
            'url' => $target->url,
            'origin' => $request->origin,
            'path' => $request->path,
            'page_version' => $request->pageVersion,
            'viewport' => [
                'width' => $request->viewport->canonicalWidth(),
                'height' => $request->viewport->canonicalHeight(),
            ],
            'resolved_addresses' => $target->addresses,
            'output_path' => $outputPath,
            'max_bytes' => $request->maxBytes,
            'timeout_ms' => max(1, (int) floor($nodeTimeoutSeconds * 1000)),
        ], JSON_THROW_ON_ERROR);

        $nodeBinary = $this->policy->snapshotNodeBinary();
        $rendererPath = $this->policy->snapshotRendererPath();

        $process = new Process([$nodeBinary, $rendererPath], null, $this->cleanEnvironment(), $payload, $nodeTimeoutSeconds);

        try {
            $process->mustRun();
            $metadata = json_decode(mb_trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR);

            if (! is_array($metadata) || ! is_string($metadata['output_path'] ?? null) || $metadata['output_path'] !== $outputPath) {
                throw new RuntimeException('Page snapshot renderer returned invalid metadata.');
            }

            $size = @filesize($outputPath);

            if ($size === false || $size < 1 || $size > $request->maxBytes) {
                throw new RuntimeException('Page snapshot image exceeds its byte limit or is missing.');
            }

            $contents = file_get_contents($outputPath, false, null, 0, $request->maxBytes + 1);

            if ($contents === false) {
                throw new RuntimeException('Page snapshot image could not be read.');
            }

            $png = PageSnapshotValidator::assertPng($contents, $request->maxBytes);
            $bounds = PageSnapshotValidator::assertElementBounds($metadata['element_bounds'] ?? [], $png['width'], $png['height']);

            return new RenderedPageSnapshot(
                contents: $png['contents'],
                width: $png['width'],
                height: $png['height'],
                documentWidth: $png['width'],
                documentHeight: $png['height'],
                checksum: $png['checksum'],
                sizeBytes: $png['size_bytes'],
                elementBounds: $bounds,
            );
        } catch (Throwable $exception) {
            if (str_starts_with($exception->getMessage(), 'Page snapshot render failed')) {
                throw new RuntimeException($exception->getMessage(), previous: $exception);
            }

            throw new RuntimeException('Page snapshot render failed: ' . $exception->getMessage(), previous: $exception);
        } finally {
            if (file_exists($outputPath)) {
                @unlink($outputPath);
            }
        }
    }

    private function validatedTarget(PageSnapshotRequest $request): ValidatedHttpTarget
    {
        $origin = parse_url($request->origin);
        $url = parse_url($request->url);

        if (! is_array($origin) || ! is_array($url)) {
            throw new RuntimeException('Page snapshot target is invalid.');
        }

        $originScheme = mb_strtolower((string) ($origin['scheme'] ?? ''));
        $urlScheme = mb_strtolower((string) ($url['scheme'] ?? ''));
        $originHost = mb_strtolower((string) ($origin['host'] ?? ''));
        $urlHost = mb_strtolower((string) ($url['host'] ?? ''));

        if ($originScheme !== $urlScheme || $originHost === '' || $originHost !== $urlHost
            || ($url['path'] ?? '/') !== $request->path
            || isset($url['query']) || isset($url['fragment']) || isset($url['user']) || isset($url['pass'])) {
            throw new RuntimeException('Page snapshot target must match its approved origin and path.');
        }

        if ($urlScheme !== 'https' && ! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Page snapshot targets must use HTTPS.');
        }

        try {
            $target = $this->guard->validate($request->url);
        } catch (InvalidArgumentException $exception) {
            throw new RuntimeException('Page snapshot target is not a permitted public URL.', previous: $exception);
        }

        foreach ($target->addresses as $address) {
            if (! PublicHttpUrlGuard::isPublicIpAddress($address)) {
                throw new RuntimeException('Page snapshot target resolved to a non-public address.');
            }
        }

        return $target;
    }

    /**
     * @return array<string, string|false>
     */
    private function cleanEnvironment(): array
    {
        $environment = [];

        foreach ([getenv(), $_ENV, $_SERVER] as $source) {
            foreach (array_keys($source) as $key) {
                if (is_string($key) && $key !== '') {
                    $environment[$key] = false;
                }
            }
        }

        $allowed = $this->policy->snapshotNodeEnvironment();
        $allowed['LANG'] = 'C.UTF-8';

        foreach ($allowed as $key => $value) {
            $environment[$key] = $value;
        }

        return $environment;
    }

    private function assertDeadlineRemaining(float $deadline): void
    {
        if ($deadline - microtime(true) <= 0.0) {
            throw new RuntimeException('Page snapshot deadline exhausted.');
        }
    }

    private function preflight(PageSnapshotRequest $request, ValidatedHttpTarget $target, float $deadline): void
    {
        $this->assertDeadlineRemaining($deadline);
        $budgetSeconds = (int) min(
            10,
            max(2, (int) ceil($request->timeoutSeconds * 0.25)),
            (int) floor($deadline - microtime(true)),
        );

        if ($budgetSeconds < 1) {
            throw new RuntimeException('Page snapshot deadline exhausted.');
        }

        try {
            $response = $this->http->send(
                method: 'GET',
                target: $target,
                options: ['allow_redirects' => false],
                headers: ['Accept' => 'text/html', 'User-Agent' => 'AIArmada-Signals-Snapshot/1.0'],
                connectTimeout: min(5, $budgetSeconds),
                timeout: $budgetSeconds,
            );
        } catch (Throwable $exception) {
            throw new RuntimeException('Page snapshot target preflight failed.', previous: $exception);
        }

        $this->assertDeadlineRemaining($deadline);

        if ($response->status() !== 200 || ! str_contains(mb_strtolower((string) $response->header('Content-Type')), 'text/html')) {
            throw new RuntimeException('Page snapshot target did not return a public HTML document.');
        }

        $html = $this->http->readBoundedBody($response, self::HTML_BYTE_LIMIT);

        if ($html === null) {
            throw new RuntimeException('Page snapshot target HTML exceeded its byte limit.');
        }

        $pattern = '/\bdata-signals-heatmap-version\s*=\s*["\']?([^\s"\'>]+)["\']?/i';

        if (preg_match_all($pattern, $html, $matches) < 1) {
            throw new RuntimeException('Page snapshot target HTML is missing the approved layout marker.');
        }

        if (! in_array($request->pageVersion, $matches[1], true)) {
            throw new RuntimeException('Page snapshot target HTML layout version does not match.');
        }
    }
}
