<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\EntryPoints\Http;

use AIArmada\Signals\Features\Ingestion\Actions\IngestSignalEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final readonly class TrustedOutcomeController
{
    public function __construct(
        private IngestSignalEvent $ingestSignalEvent,
        private SignalsIngestionRequestValidator $requestValidator,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $data = SignalEventInput::trusted($request->all());
        $this->requestValidator->assertTrustedPayloadWithinLimits($request, $data->writeKey);
        $trackedProperty = $this->requestValidator->resolveTrustedProperty($data->writeKey);

        try {
            $event = $this->ingestSignalEvent->handle($trackedProperty, $data->toEventPayload(), trusted: true);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['payload' => $exception->getMessage()]);
        }

        return response()->json([
            'status' => 'ok',
            'data' => [
                'event_id' => $event->id,
                'tracked_property_id' => $trackedProperty->id,
                'idempotency_key' => $data->idempotencyKey,
            ],
        ], 202);
    }
}
