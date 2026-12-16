<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions\Recorders;

final class CartSignalRecorder
{
    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function __construct(private readonly SignalRecorderSupport $support) {}

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordItemAdded(object $cart, object $item, object $event): ?array
    {
        return $this->recordItem(
            cart: $cart,
            item: $item,
            event: $event,
            eventName: (string) config('signals.integrations.cart.item_added_event_name', 'cart.item.added'),
        );
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordItemRemoved(object $cart, object $item, object $event): ?array
    {
        return $this->recordItem(
            cart: $cart,
            item: $item,
            event: $event,
            eventName: (string) config('signals.integrations.cart.item_removed_event_name', 'cart.item.removed'),
        );
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordCleared(object $cart, object $event): ?array
    {
        return $this->recordCart($cart, $event, (string) config('signals.integrations.cart.cleared_event_name', 'cart.cleared'));
    }

    /**
     * @return array<string, mixed>
     */
    private function itemProperties(object $item): array
    {
        $price = $this->support->requiredPublicInt($item, 'price');
        $quantity = $this->support->requiredPublicInt($item, 'quantity');

        return [
            'item_id' => $this->support->requiredPublicScalar($item, 'id'),
            'item_name' => $this->support->requiredPublicScalar($item, 'name'),
            'quantity' => $quantity,
            'unit_price_minor' => $price,
            'line_total_minor' => $price * $quantity,
        ];
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    private function recordItem(object $cart, object $item, object $event, string $eventName): ?array
    {
        return $this->recordCart($cart, $event, $eventName, $this->itemProperties($item));
    }

    /**
     * @param  array<string, mixed>  $properties
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    private function recordCart(object $cart, object $event, string $eventName, array $properties = []): ?array
    {
        $trackedProperty = $this->support->resolveTrackedPropertyForCart($cart, 'cart');

        if ($trackedProperty === null) {
            return null;
        }

        $cartIdentifier = $this->support->requiredStringMethod($cart, 'getIdentifier');
        $instanceName = $this->support->requiredStringMethod($cart, 'instance');
        $sourceId = $this->support->requiredStringMethod($event, 'getEventId');
        $occurredAt = $this->support->timestampValue($this->support->requiredMethod($event, 'getOccurredAt'));

        return $this->support->ingest($trackedProperty, [
            'event_name' => $eventName,
            'event_category' => (string) config('signals.integrations.cart.event_category', 'cart'),
            'anonymous_id' => $cartIdentifier,
            'session_identifier' => $this->support->buildCartSessionIdentifier($cartIdentifier, $instanceName),
            'occurred_at' => $occurredAt,
            'source_event_id' => $sourceId,
            'idempotency_key' => $eventName . ':' . $sourceId,
            'revenue_minor' => 0,
            'currency' => (string) config('signals.defaults.currency', 'MYR'),
            'properties' => array_filter(array_merge([
                'cart_id' => $this->support->stringValue($this->support->requiredMethod($cart, 'getId')),
                'cart_identifier' => $cartIdentifier,
                'cart_instance' => $instanceName,
                'cart_total_minor' => $this->support->requiredIntMethod($cart, 'getRawTotal'),
                'total_quantity' => $this->support->requiredIntMethod($cart, 'getTotalQuantity'),
                'unique_item_count' => $this->support->requiredIntMethod($cart, 'countItems'),
            ], $properties), static fn (mixed $value): bool => $value !== null),
        ]);
    }
}
