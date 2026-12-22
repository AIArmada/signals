<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions\Recorders;

use DateTimeImmutable;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final class OrderSignalRecorder
{
    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function __construct(private readonly SignalRecorderSupport $support) {}

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordPaid(Model $order, string $transactionId, string $gateway, int $amount, string $occurredAt): ?array
    {
        if ($transactionId === '' || $gateway === '') {
            throw new InvalidArgumentException('Trusted order paid signal requires a stable transaction id and gateway.');
        }

        if ($amount <= 0) {
            throw new InvalidArgumentException('Trusted order paid signal requires a positive paid amount.');
        }

        if (! $this->support->isEventRecordingEnabled('order.paid')) {
            return null;
        }

        $orderKey = (string) $order->getKey();

        return $this->record(
            order: $order,
            eventName: (string) config('signals.integrations.orders.event_name', 'order.paid'),
            eventKey: 'order.paid',
            occurredAt: $occurredAt,
            idempotencyKey: $this->paidIdempotencyKey($orderKey, $gateway, $transactionId),
            sourceEventId: $transactionId,
            revenueMinor: $amount,
            refundedMinor: 0,
            extraProperties: [
                'gateway' => $gateway,
                'transaction_id' => $transactionId,
                'paid_amount_minor' => $amount,
            ],
        );
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordRefunded(Model $order, string $refundId, int $amount, string $occurredAt, ?string $reason = null): ?array
    {
        if ($refundId === '') {
            throw new InvalidArgumentException('Trusted order refunded signal requires a stable refund id.');
        }

        if ($amount <= 0) {
            throw new InvalidArgumentException('Trusted order refunded signal requires a positive refund amount.');
        }

        if (! $this->support->isEventRecordingEnabled('order.refunded')) {
            return null;
        }

        $orderKey = (string) $order->getKey();

        return $this->record(
            order: $order,
            eventName: (string) config('signals.integrations.orders.refund_event_name', 'order.refunded'),
            eventKey: 'order.refunded',
            occurredAt: $occurredAt,
            idempotencyKey: $this->refundedIdempotencyKey($orderKey, $refundId),
            sourceEventId: $refundId,
            revenueMinor: 0,
            refundedMinor: $amount,
            extraProperties: [
                'refund_id' => $refundId,
                'refund_reason' => $reason,
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $extraProperties
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    private function record(
        Model $order,
        string $eventName,
        string $eventKey,
        string $occurredAt,
        string $idempotencyKey,
        ?string $sourceEventId,
        int $revenueMinor,
        int $refundedMinor,
        array $extraProperties,
    ): ?array {
        if (! $this->support->isEventRecordingEnabled($eventKey)) {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D', $occurredAt) !== 1
            || DateTimeImmutable::createFromFormat(DATE_ATOM, $occurredAt) === false
            || DateTimeImmutable::getLastErrors() !== false) {
            throw new InvalidArgumentException('Trusted order signal requires an explicit ISO 8601 transaction timestamp.');
        }

        $trackedProperty = $this->support->resolveTrackedPropertyForModel($order, 'orders');

        if ($trackedProperty === null) {
            return null;
        }

        $extraProperties['order_total_minor'] = $this->support->requiredModelInt($order, 'grand_total');
        $cartId = $this->cartId($order);
        $anonymousId = $this->growthVisitorId($order) ?? $cartId;

        return $this->support->ingest($trackedProperty, [
            'event_name' => $eventName,
            'event_category' => $eventKey === 'order.refunded'
                ? 'refund'
                : (string) config('signals.integrations.orders.event_category', 'conversion'),
            'external_id' => $this->support->stringValue($this->support->modelAttribute($order, 'customer_id')),
            'anonymous_id' => $anonymousId,
            'occurred_at' => $occurredAt,
            'idempotency_key' => $idempotencyKey,
            'source_event_id' => $sourceEventId,
            'revenue_minor' => $revenueMinor,
            'refunded_minor' => $refundedMinor,
            'currency' => $this->support->stringValue($this->support->modelAttribute($order, 'currency'))
                ?? (string) config('signals.defaults.currency', 'MYR'),
            'properties' => $this->support->enrichProperties($order, $trackedProperty, array_merge([
                'checkout_session_id' => $this->metadataValue($order, 'checkout_session_id'),
                'cart_id' => $cartId,
                'order_id' => $this->support->stringValue($order->getKey()),
                'order_number' => $this->support->stringValue($this->support->modelAttribute($order, 'order_number')),
                'growth_visitor_id' => $anonymousId,
            ], $extraProperties)),
        ]);
    }

    private function paidIdempotencyKey(string $orderKey, string $gateway, string $transactionId): string
    {
        $payload = json_encode(
            ['order' => $orderKey, 'gateway' => $gateway, 'transaction' => $transactionId],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );

        return 'order-paid:' . hash('sha256', $payload);
    }

    private function refundedIdempotencyKey(string $orderKey, string $refundId): string
    {
        $payload = json_encode(
            ['order' => $orderKey, 'refund' => $refundId],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );

        return 'order-refunded:' . hash('sha256', $payload);
    }

    private function cartId(Model $order): ?string
    {
        return $this->support->stringValue($this->support->modelAttribute($order, 'cart_id'))
            ?? $this->metadataValue($order, 'cart_id');
    }

    private function growthVisitorId(Model $order): ?string
    {
        return $this->metadataValue($order, 'payment_data.growth_visitor_id')
            ?? $this->metadataValue($order, 'growth_visitor_id');
    }

    private function metadataValue(Model $order, string $key): ?string
    {
        $metadata = $this->support->modelAttribute($order, 'metadata');

        return is_array($metadata) ? $this->support->stringValue(data_get($metadata, $key)) : null;
    }
}
