<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\EntryPoints\Http\Middleware;

use AIArmada\Signals\Features\Ingestion\Persistence\TrustedSignatureReplayStore;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class VerifyTrustedSignalSignature
{
    public function __construct(private readonly TrustedSignatureReplayStore $replayStore) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->query->count() !== 0 || ! $request->isJson()) {
            throw ValidationException::withMessages(['payload' => 'Trusted Signals requests require a signed JSON body without query parameters.']);
        }

        $maxBytes = $request->routeIs('signals.collect.server-batch')
            ? max(1024, min(1048576, (int) config('signals.ingestion.batch.max_bytes', 262144)))
            : max(1024, (int) config('signals.ingestion.trusted.max_bytes', 32768));

        if (mb_strlen($request->getContent(), '8bit') > $maxBytes) {
            throw ValidationException::withMessages(['payload' => 'Trusted Signals payload exceeds its byte limit.']);
        }

        $secret = config('signals.ingestion.trusted.secret');

        if (! is_string($secret) || mb_trim($secret) === '') {
            throw new HttpException(503, 'Trusted Signals ingestion is not configured.');
        }

        $timestamps = $request->headers->all('X-Signals-Timestamp');
        $signatures = $request->headers->all('X-Signals-Signature');

        if (count($timestamps) !== 1 || count($signatures) !== 1) {
            throw new HttpException(401, 'Exactly one Signals timestamp and signature are required.');
        }

        $timestampHeader = $timestamps[0];
        $signatureHeader = $signatures[0];

        if (! is_string($timestampHeader) || preg_match('/^\d{10}$/D', $timestampHeader) !== 1) {
            throw new HttpException(401, 'A valid Signals timestamp is required.');
        }

        if (! is_string($signatureHeader) || mb_trim($signatureHeader) === '') {
            throw new HttpException(401, 'A valid Signals signature is required.');
        }

        $timestamp = (int) $timestampHeader;
        $replayWindowSeconds = max(30, (int) config('signals.ingestion.trusted.replay_window_seconds', 300));

        $now = time();

        if (abs($now - $timestamp) > $replayWindowSeconds) {
            throw new HttpException(401, 'The Signals signature timestamp is outside the replay window.');
        }

        $providedSignature = mb_strtolower(mb_trim($signatureHeader));

        if (str_starts_with($providedSignature, 'sha256=')) {
            $providedSignature = mb_substr($providedSignature, 7);
        }

        if (preg_match('/^[a-f0-9]{64}$/D', $providedSignature) !== 1) {
            throw new HttpException(401, 'The Signals signature format is invalid.');
        }

        $expectedSignature = hash_hmac('sha256', $timestampHeader . '.' . $request->getContent(), $secret);

        if (! hash_equals($expectedSignature, $providedSignature)) {
            throw new HttpException(401, 'The Signals signature is invalid.');
        }

        $remainingSeconds = max(1, $timestamp + $replayWindowSeconds - $now + 1);

        if (! $this->replayStore->reserve($timestampHeader, $providedSignature, $remainingSeconds)) {
            throw new HttpException(409, 'The trusted Signals request has already been processed.');
        }

        return $next($request);
    }
}
