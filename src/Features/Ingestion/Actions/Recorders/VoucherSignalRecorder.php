<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions\Recorders;

final class VoucherSignalRecorder
{
    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function __construct(private readonly SignalRecorderSupport $support) {}

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordApplied(object $cart, object $voucher, object $event): ?array
    {
        return $this->record(
            cart: $cart,
            voucher: $voucher,
            event: $event,
            eventName: (string) config('signals.integrations.vouchers.applied_event_name', 'voucher.applied'),
        );
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordRemoved(object $cart, object $voucher, object $event): ?array
    {
        return $this->record(
            cart: $cart,
            voucher: $voucher,
            event: $event,
            eventName: (string) config('signals.integrations.vouchers.removed_event_name', 'voucher.removed'),
        );
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    private function record(object $cart, object $voucher, object $event, string $eventName): ?array
    {
        $trackedProperty = $this->support->resolveTrackedPropertyForCart($cart, 'vouchers');

        if ($trackedProperty === null) {
            return null;
        }

        $cartIdentifier = $this->support->requiredStringMethod($cart, 'getIdentifier');
        $instanceName = $this->support->requiredStringMethod($cart, 'instance');
        $sourceId = $this->support->requiredStringMethod($event, 'getEventId');
        $occurredAt = $this->support->timestampValue($this->support->requiredMethod($event, 'getOccurredAt'));

        $voucherType = $this->support->optionalPublicScalar($voucher, 'type');

        if (property_exists($voucher, 'type') && is_object($voucher->type) && property_exists($voucher->type, 'value')) {
            $voucherType = $this->support->stringValue($voucher->type->value);
        }

        return $this->support->ingest($trackedProperty, [
            'event_name' => $eventName,
            'event_category' => (string) config('signals.integrations.vouchers.event_category', 'promotion'),
            'anonymous_id' => $cartIdentifier,
            'session_identifier' => $this->support->buildCartSessionIdentifier($cartIdentifier, $instanceName),
            'occurred_at' => $occurredAt,
            'source_event_id' => $sourceId,
            'idempotency_key' => $eventName . ':' . $sourceId,
            'revenue_minor' => 0,
            'currency' => $this->support->optionalPublicScalar($voucher, 'currency')
                ?? (string) config('signals.defaults.currency', 'MYR'),
            'properties' => array_filter([
                'cart_id' => $this->support->stringValue($this->support->requiredMethod($cart, 'getId')),
                'cart_identifier' => $cartIdentifier,
                'cart_instance' => $instanceName,
                'cart_total_minor' => $this->support->requiredIntMethod($cart, 'getRawTotal'),
                'voucher_id' => $this->support->requiredPublicScalar($voucher, 'id'),
                'voucher_code' => $this->support->requiredPublicScalar($voucher, 'code'),
                'voucher_name' => $this->support->requiredPublicScalar($voucher, 'name'),
                'voucher_type' => $voucherType,
                'voucher_value' => $this->support->requiredPublicInt($voucher, 'value'),
            ], static fn (mixed $value): bool => $value !== null),
        ]);
    }
}
