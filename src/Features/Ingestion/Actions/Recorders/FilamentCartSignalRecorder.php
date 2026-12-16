<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions\Recorders;

final class FilamentCartSignalRecorder
{
    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function __construct(private readonly SignalRecorderSupport $support) {}

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function record(object $event, string $eventName): ?array
    {
        if (! $this->support->isEventRecordingEnabled($eventName)) {
            return null;
        }

        $ownerType = $this->support->optionalPublicScalar($event, 'ownerType');
        $ownerId = $this->support->optionalPublicScalar($event, 'ownerId');
        $trackedProperty = $this->support->resolveTrackedPropertyForOwnerReference($ownerType, $ownerId, null, 'filament_cart');

        if ($trackedProperty === null) {
            return null;
        }

        $cartIdentifier = $this->support->requiredPublicScalar($event, 'cartIdentifier');
        $cartInstance = $this->support->requiredPublicScalar($event, 'cartInstance');
        $sourceEventId = $this->support->requiredPublicScalar($event, 'sourceEventId');
        $totalMinor = $this->support->requiredPublicInt($event, 'totalMinor');
        $currency = $this->support->requiredPublicScalar($event, 'currency');
        $occurredAt = $this->support->requiredPublicScalar($event, 'occurredAt');

        return $this->support->ingest($trackedProperty, [
            'event_name' => $eventName,
            'event_category' => (string) config('signals.integrations.filament_cart.event_category', 'cart'),
            'anonymous_id' => $cartIdentifier,
            'session_identifier' => $this->support->buildCartSessionIdentifier($cartIdentifier, $cartInstance),
            'occurred_at' => $occurredAt,
            'revenue_minor' => 0,
            'currency' => $currency,
            'source_event_id' => $sourceEventId,
            'idempotency_key' => $eventName . ':' . hash('sha256', $sourceEventId),
            'properties' => array_filter([
                'source_event_id' => $sourceEventId,
                'cart_id' => $this->support->optionalPublicScalar($event, 'cartId'),
                'cart_identifier' => $cartIdentifier,
                'cart_instance' => $cartInstance,
                'cart_total_minor' => $totalMinor,
                'subtotal_minor' => $this->support->requiredPublicInt($event, 'subtotalMinor'),
                'total_quantity' => $this->support->requiredPublicInt($event, 'totalQuantity'),
                'unique_item_count' => $this->support->requiredPublicInt($event, 'uniqueItemCount'),
                'item_count' => $this->support->requiredPublicInt($event, 'itemCount'),
                'currency' => $currency,
            ], static fn (mixed $value): bool => $value !== null),
        ]);
    }
}
