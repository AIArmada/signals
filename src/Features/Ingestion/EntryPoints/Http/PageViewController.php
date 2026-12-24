<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\EntryPoints\Http;

use AIArmada\Signals\Features\Ingestion\Actions\CaptureSignalPageView;
use AIArmada\Signals\Features\Ingestion\Support\HttpRequestSessionMetadata;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final readonly class PageViewController
{
    public function __construct(
        private CaptureSignalPageView $action,
        private SignalsIngestionRequestValidator $requestValidator,
        private HttpRequestSessionMetadata $sessionMetadata,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $payload = $request->validate([
            'write_key' => ['required', 'string'],
            'consent_token' => ['nullable', 'string', 'size:64', 'regex:/^[a-f0-9]+$/D'],
            'consent_revision' => ['nullable', 'string', 'size:64', 'regex:/^[a-f0-9]+$/D'],
            'external_id' => ['nullable', 'string', 'max:255'],
            'anonymous_id' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email'],
            'traits' => ['nullable', 'array'],
            'session_identifier' => ['required', 'string', 'max:255'],
            'session_started_at' => ['nullable', 'date'],
            'occurred_at' => ['nullable', 'date'],
            'path' => ['required', 'string', 'max:255'],
            'url' => ['required', 'string'],
            'title' => ['nullable', 'string', 'max:255'],
            'referrer' => ['nullable', 'string'],
            'country_code' => ['nullable', 'string', 'max:2'],
            'device_type' => ['nullable', 'string', 'max:50'],
            'device_brand' => ['nullable', 'string', 'max:100'],
            'device_model' => ['nullable', 'string', 'max:100'],
            'browser' => ['nullable', 'string', 'max:100'],
            'browser_version' => ['nullable', 'string', 'max:50'],
            'os' => ['nullable', 'string', 'max:100'],
            'os_version' => ['nullable', 'string', 'max:50'],
            'is_bot' => ['nullable', 'boolean'],
            'utm_source' => ['nullable', 'string', 'max:255'],
            'utm_medium' => ['nullable', 'string', 'max:255'],
            'utm_campaign' => ['nullable', 'string', 'max:255'],
            'utm_content' => ['nullable', 'string', 'max:255'],
            'utm_term' => ['nullable', 'string', 'max:255'],
            'source' => ['nullable', 'string', 'max:255'],
            'medium' => ['nullable', 'string', 'max:255'],
            'campaign' => ['nullable', 'string', 'max:255'],
            'content' => ['nullable', 'string', 'max:255'],
            'term' => ['nullable', 'string', 'max:255'],
            'properties' => ['nullable', 'array'],
        ]);

        $this->requestValidator->assertBrowserPayload(
            request: $request,
            writeKey: (string) $payload['write_key'],
            eventName: (string) config('signals.defaults.page_view_event_name', 'page_view'),
        );
        $trackedProperty = $this->requestValidator->resolveTrackedProperty($request, (string) $payload['write_key']);
        $payload = $this->sessionMetadata->applyToBrowserPayload($payload, $this->sessionMetadata->capture($request, (string) $trackedProperty->id));
        $event = $this->action->handle($trackedProperty, $payload);

        return response()->json([
            'status' => 'ok',
            'data' => [
                'event_id' => $event->id,
                'tracked_property_id' => $trackedProperty->id,
                'identity_id' => $event->signal_identity_id,
                'session_id' => $event->signal_session_id,
            ],
        ], 202);
    }
}
