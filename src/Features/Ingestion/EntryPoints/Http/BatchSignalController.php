<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\EntryPoints\Http;

use AIArmada\Signals\Features\Ingestion\Actions\AcceptSignalInbox;
use AIArmada\Signals\Features\Ingestion\Support\HttpRequestSessionMetadata;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final readonly class BatchSignalController
{
    public function __construct(
        private AcceptSignalInbox $acceptance,
        private SignalsIngestionRequestValidator $validator,
        private HttpRequestSessionMetadata $sessionMetadata,
    ) {}

    public function browser(Request $request): JsonResponse
    {
        return $this->collect($request, false);
    }

    public function trusted(Request $request): JsonResponse
    {
        return $this->collect($request, true);
    }

    private function collect(Request $request, bool $trusted): JsonResponse
    {
        $startedAt = hrtime(true);

        if (! $request->isJson()) {
            throw ValidationException::withMessages(['payload' => 'Signals batches require a JSON body.']);
        }

        $maxEvents = max(1, min(1000, (int) config('signals.ingestion.batch.max_events', 100)));
        $envelope = $request->validate([
            'write_key' => ['required', 'string', 'max:255'],
            'events' => ['required', 'array', 'list', 'min:1', 'max:' . $maxEvents],
        ]);
        $key = (string) $envelope['write_key'];
        $events = $envelope['events'];
        $this->validator->assertBatchEnvelope($request, $key, $events, $trusted);
        $property = $trusted ? $this->validator->resolveTrustedProperty($key) : $this->validator->resolveTrackedProperty($request, $key);
        $receipts = [];
        $payloads = [];
        $rejections = [];
        $recordRejection = function (int $index, string $reason) use (&$rejections): void {
            $normalized = $this->normalizeRejectionReason($reason);

            if ($normalized !== null) {
                $rejections[$index] = $normalized;
            }
        };

        foreach ($events as $index => $event) {
            try {
                if (! is_array($event) || array_is_list($event) || array_key_exists('write_key', $event)) {
                    throw new InvalidArgumentException('Invalid event envelope.');
                }

                $event['write_key'] = $key;
                $this->validator->assertBatchEvent($event, $trusted, $request);

                if (! $trusted) {
                    $this->validator->assertHeatmapRequestOrigin($request, $property, $event);
                }
                $payloads[$index] = $trusted
                    ? SignalEventInput::trusted($event)->toEventPayload()
                    : SignalEventInput::browser($event, deferred: true);
            } catch (ValidationException | InvalidArgumentException $exception) {
                $reason = $this->rejectionReason($exception);

                if ($reason !== null) {
                    $rejections[$index] = $reason;
                }

                $receipts[$index] = ['index' => $index, 'status' => 'rejected', 'code' => 'invalid_event'];
            }
        }

        if (! $trusted && $payloads !== []) {
            $captured = $this->sessionMetadata->capture($request, (string) $property->id);

            foreach ($payloads as $index => $payload) {
                $payloads[$index] = $this->sessionMetadata->applyToBrowserPayload($payload, $captured);
            }
        }

        foreach ($this->acceptance->acceptBatch($property, $payloads, $trusted, $recordRejection) as $index => $receipt) {
            $receipts[$index] = ['index' => $index, ...$receipt];
        }

        ksort($receipts);
        ksort($rejections);
        $receipts = array_values($receipts);
        $rejected = count(array_filter($receipts, static fn (array $receipt): bool => $receipt['status'] === 'rejected'));
        $duplicates = count(array_filter($receipts, static fn (array $receipt): bool => ($receipt['duplicate'] ?? false) === true));
        Log::info('signals.ingestion.batch', [
            'property_id' => $property->id, 'source' => $trusted ? 'trusted' : 'browser',
            'accepted' => count($receipts) - $rejected - $duplicates, 'rejected' => $rejected, 'duplicates' => $duplicates,
            'rejection_reasons' => array_slice(array_values(array_unique($rejections)), 0, 5),
            'elapsed_ms' => (hrtime(true) - $startedAt) / 1000000,
        ]);

        return response()->json(['receipts' => $receipts], 202);
    }

    private function rejectionReason(ValidationException | InvalidArgumentException $exception): ?string
    {
        if ($exception instanceof ValidationException) {
            foreach ($exception->validator->failed() as $field => $rules) {
                if (is_array($rules)) {
                    foreach (array_keys($rules) as $rule) {
                        return $this->normalizeRejectionReason(sprintf(
                            'Invalid %s (%s).',
                            (string) $field,
                            mb_strtolower((string) $rule),
                        ));
                    }
                }
            }

            foreach ($exception->errors() as $messages) {
                foreach ((array) $messages as $message) {
                    $normalized = $this->normalizeRejectionReason((string) $message);

                    if ($normalized !== null) {
                        return $normalized;
                    }
                }
            }
        }

        return $this->normalizeRejectionReason($exception->getMessage());
    }

    private function normalizeRejectionReason(string $reason): ?string
    {
        $normalized = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $reason) ?? $reason;
        $normalized = preg_replace('/\s+/u', ' ', $normalized) ?? preg_replace('/\s+/', ' ', $normalized) ?? $normalized;
        $normalized = mb_trim($normalized);

        if ($normalized === '') {
            return null;
        }

        return mb_substr($normalized, 0, 200);
    }
}
