<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\EntryPoints\Http;

use AIArmada\Signals\Data\TrustedSignalOutcomeData;
use AIArmada\Signals\Support\EngagementTiming;
use AIArmada\Signals\Support\SignalRevenue;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class SignalEventInput
{
    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function browser(array $input, bool $deferred = false): array
    {
        $rules = [
            'write_key' => ['required', 'string'],
            'consent_token' => ['nullable', 'string', 'size:64', 'regex:/^[a-f0-9]+$/D'],
            'consent_revision' => ['nullable', 'string', 'size:64', 'regex:/^[a-f0-9]+$/D'],
            'event_name' => ['required', 'string', 'max:255'],
            'event_category' => ['nullable', 'string', 'max:100'],
            'external_id' => ['nullable', 'string', 'max:255'],
            'anonymous_id' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email'],
            'traits' => ['nullable', 'array'],
            'session_identifier' => ['nullable', 'string', 'max:255'],
            'session_started_at' => ['nullable', 'date'],
            'active_duration_milliseconds' => ['sometimes', 'integer', 'min:0', 'max:' . EngagementTiming::maxActiveDurationMs()],
            'occurred_at' => ['nullable', 'date'],
            'path' => ['nullable', 'string', 'max:255'],
            'url' => ['nullable', 'string'],
            'referrer' => ['nullable', 'string'],
            'country_code' => ['nullable', 'string', 'max:2'],
            'device_type' => ['nullable', 'string', 'max:50'],
            'browser' => ['nullable', 'string', 'max:100'],
            'os' => ['nullable', 'string', 'max:100'],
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
            'browser_version' => ['nullable', 'string', 'max:50'],
            'os_version' => ['nullable', 'string', 'max:50'],
            'device_brand' => ['nullable', 'string', 'max:100'],
            'device_model' => ['nullable', 'string', 'max:100'],
            'is_bot' => ['nullable', 'boolean'],
            'idempotency_key' => ['nullable', 'string', 'max:255'],
            'properties' => ['nullable', 'array'],
        ];

        if ($deferred) {
            $rules['idempotency_key'] = ['required', 'string', 'max:255'];
        }

        $payload = Validator::make($input, $rules)->validate();

        if (isset($payload['active_duration_milliseconds'])) {
            $payload['active_duration_milliseconds'] = (int) $payload['active_duration_milliseconds'];
        }

        if (($payload['active_duration_milliseconds'] ?? 0) > 0) {
            Validator::make($input, [
                'session_identifier' => ['required', 'string', 'max:255'],
                'idempotency_key' => ['required', 'string', 'max:255'],
            ])->validate();
        }

        return $payload;
    }

    /** @param array<string, mixed> $input */
    public static function trusted(array $input): TrustedSignalOutcomeData
    {
        $payload = Validator::make($input, [
            'write_key' => ['required', 'string', 'max:255'],
            'consent_token' => ['nullable', 'string', 'size:64', 'regex:/^[a-f0-9]+$/D'],
            'consent_revision' => ['nullable', 'string', 'size:64', 'regex:/^[a-f0-9]+$/D'],
            'event_name' => ['required', 'string', 'max:255'],
            'event_category' => ['required', 'string', 'max:100'],
            'idempotency_key' => ['required', 'string', 'max:255'],
            'transaction_id' => ['nullable', 'string', 'max:255'],
            'revenue_minor' => ['nullable'],
            'refunded_minor' => ['nullable'],
            'currency' => ['nullable', 'string', 'size:3'],
            'external_id' => ['nullable', 'string', 'max:255'],
            'anonymous_id' => ['nullable', 'string', 'max:255'],
            'occurred_at' => ['nullable', 'date'],
            'properties' => ['nullable', 'array'],
        ])->validate();

        foreach (['revenue_minor', 'refunded_minor'] as $field) {
            try {
                $payload[$field] = SignalRevenue::normalizeMinor($payload[$field] ?? null);
            } catch (InvalidArgumentException $exception) {
                throw ValidationException::withMessages([$field => $exception->getMessage()]);
            }
        }

        if ($payload['refunded_minor'] > 0 && ($payload['event_category'] !== 'refund' || $payload['revenue_minor'] !== 0)) {
            throw ValidationException::withMessages(['refunded_minor' => 'Refund amounts require a refund event with zero gross revenue.']);
        }

        return TrustedSignalOutcomeData::fromPayload($payload);
    }
}
