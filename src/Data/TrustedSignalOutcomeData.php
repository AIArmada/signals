<?php

declare(strict_types=1);

namespace AIArmada\Signals\Data;

use AIArmada\Signals\Support\SignalCurrency;
use AIArmada\Signals\Support\SignalRevenue;

final readonly class TrustedSignalOutcomeData
{
    /** @param array<string, mixed>|null $properties */
    public function __construct(
        public string $writeKey,
        public ?string $consentToken,
        public ?string $consentRevision,
        public string $eventName,
        public string $eventCategory,
        public string $idempotencyKey,
        public ?string $transactionId,
        public int $revenueMinor,
        public int $refundedMinor,
        public ?string $currency,
        public ?string $externalId,
        public ?string $anonymousId,
        public ?string $occurredAt,
        public ?array $properties,
    ) {}

    /** @param array<string, mixed> $payload */
    public static function fromPayload(array $payload): self
    {

        return new self(
            writeKey: (string) $payload['write_key'],
            consentToken: self::nullableString($payload['consent_token'] ?? null),
            consentRevision: self::nullableString($payload['consent_revision'] ?? null),
            eventName: (string) $payload['event_name'],
            eventCategory: (string) $payload['event_category'],
            idempotencyKey: (string) $payload['idempotency_key'],
            transactionId: self::nullableString($payload['transaction_id'] ?? null),
            revenueMinor: SignalRevenue::normalizeMinor($payload['revenue_minor'] ?? null),
            refundedMinor: SignalRevenue::normalizeMinor($payload['refunded_minor'] ?? null),
            currency: SignalCurrency::normalize($payload['currency'] ?? null),
            externalId: self::nullableString($payload['external_id'] ?? null),
            anonymousId: self::nullableString($payload['anonymous_id'] ?? null),
            occurredAt: self::nullableString($payload['occurred_at'] ?? null),
            properties: is_array($payload['properties'] ?? null) ? $payload['properties'] : null,
        );
    }

    /** @return array<string, mixed> */
    public function toEventPayload(): array
    {
        $properties = $this->properties ?? [];

        if ($this->transactionId !== null) {
            $properties['transaction_id'] = $this->transactionId;
        }

        return [
            'consent_token' => $this->consentToken,
            'consent_revision' => $this->consentRevision,
            'event_name' => $this->eventName,
            'event_category' => $this->eventCategory,
            'idempotency_key' => $this->idempotencyKey,
            'source_event_id' => $this->transactionId,
            'revenue_minor' => $this->revenueMinor,
            'refunded_minor' => $this->refundedMinor,
            'currency' => $this->currency,
            'external_id' => $this->externalId,
            'anonymous_id' => $this->anonymousId,
            'occurred_at' => $this->occurredAt,
            'properties' => $properties,
        ];
    }

    private static function nullableString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
