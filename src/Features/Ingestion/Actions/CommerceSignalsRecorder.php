<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions;

use AIArmada\Affiliates\Features\Fraud\Api\FraudSignalReference;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateLifecycleReference;
use AIArmada\Affiliates\Features\Programs\Api\ProgramJoinReference;
use AIArmada\Signals\Features\Ingestion\Actions\Recorders\AffiliateNetworkSignalRecorder;
use AIArmada\Signals\Features\Ingestion\Actions\Recorders\AffiliateSignalRecorder;
use AIArmada\Signals\Features\Ingestion\Actions\Recorders\CartSignalRecorder;
use AIArmada\Signals\Features\Ingestion\Actions\Recorders\CheckoutSignalRecorder;
use AIArmada\Signals\Features\Ingestion\Actions\Recorders\DomainLifecycleSignalRecorder;
use AIArmada\Signals\Features\Ingestion\Actions\Recorders\FilamentCartSignalRecorder;
use AIArmada\Signals\Features\Ingestion\Actions\Recorders\LinkSignalRecorder;
use AIArmada\Signals\Features\Ingestion\Actions\Recorders\OrderSignalRecorder;
use AIArmada\Signals\Features\Ingestion\Actions\Recorders\SignalRecorderSupport;
use AIArmada\Signals\Features\Ingestion\Actions\Recorders\VoucherSignalRecorder;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Public dispatcher for commerce integrations.
 *
 * The event-specific field mapping lives in source recorders. These methods
 * remain the stable integration surface used by optional package listeners.
 */
final class CommerceSignalsRecorder
{
    private readonly CheckoutSignalRecorder $checkout;

    private readonly OrderSignalRecorder $orders;

    private readonly CartSignalRecorder $cart;

    private readonly FilamentCartSignalRecorder $filamentCart;

    private readonly VoucherSignalRecorder $vouchers;

    private readonly AffiliateSignalRecorder $affiliates;

    private readonly LinkSignalRecorder $links;

    private readonly SignalRecorderSupport $support;

    private readonly DomainLifecycleSignalRecorder $lifecycle;

    /** @param Closure(): AffiliateNetworkSignalRecorder $affiliateNetwork */
    public function __construct(
        ResolveTrackedProperty $trackedPropertyResolver,
        AcceptSignalInbox $acceptSignalInbox,
        ConsentTokenResolver $consentTokens,
        private readonly Closure $affiliateNetwork,
    ) {
        $this->support = new SignalRecorderSupport($trackedPropertyResolver, $acceptSignalInbox, $consentTokens);
        $this->checkout = new CheckoutSignalRecorder($this->support);
        $this->orders = new OrderSignalRecorder($this->support);
        $this->cart = new CartSignalRecorder($this->support);
        $this->filamentCart = new FilamentCartSignalRecorder($this->support);
        $this->vouchers = new VoucherSignalRecorder($this->support);
        $this->affiliates = new AffiliateSignalRecorder($this->support);
        $this->links = new LinkSignalRecorder($this->support);
        $this->lifecycle = new DomainLifecycleSignalRecorder($this->support);
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordCheckoutCompleted(Model $session): ?array
    {
        return $this->checkout->recordCompleted($session);
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordCheckoutStarted(Model $session): ?array
    {
        return $this->checkout->recordStarted($session);
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordOrderPaid(Model $order, string $transactionId, string $gateway, int $amount, string $occurredAt): ?array
    {
        return $this->orders->recordPaid($order, $transactionId, $gateway, $amount, $occurredAt);
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordOrderRefunded(Model $order, string $refundId, int $amount, string $occurredAt, ?string $reason = null): ?array
    {
        return $this->orders->recordRefunded($order, $refundId, $amount, $occurredAt, $reason);
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordCartItemAdded(object $cart, object $item, object $event): ?array
    {
        return $this->cart->recordItemAdded($cart, $item, $event);
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordCartItemRemoved(object $cart, object $item, object $event): ?array
    {
        return $this->cart->recordItemRemoved($cart, $item, $event);
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordCartCleared(object $cart, object $event): ?array
    {
        return $this->cart->recordCleared($cart, $event);
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordCartSnapshotSynced(object $event): ?array
    {
        return $this->filamentCart->record(
            $event,
            (string) config('signals.integrations.filament_cart.snapshot_synced_event_name', 'cart.snapshot.synced'),
        );
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordCartCheckoutStarted(object $event): ?array
    {
        return $this->filamentCart->record(
            $event,
            (string) config('signals.integrations.filament_cart.checkout_started_event_name', 'cart.checkout.started'),
        );
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordCartAbandoned(object $event): ?array
    {
        return $this->filamentCart->record(
            $event,
            (string) config('signals.integrations.filament_cart.abandoned_event_name', 'cart.abandoned'),
        );
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordHighValueCartDetected(object $event): ?array
    {
        return $this->filamentCart->record(
            $event,
            (string) config('signals.integrations.filament_cart.high_value_detected_event_name', 'cart.high_value.detected'),
        );
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordVoucherApplied(object $cart, object $voucher, object $event): ?array
    {
        return $this->vouchers->recordApplied($cart, $voucher, $event);
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordVoucherRemoved(object $cart, object $voucher, object $event): ?array
    {
        return $this->vouchers->recordRemoved($cart, $voucher, $event);
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordAffiliateAttributed(object $attribution): ?array
    {
        return $this->affiliates->recordAttributed($attribution);
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordAffiliateConversionRecorded(object $conversion): ?array
    {
        return $this->affiliates->recordConversion($conversion);
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordAffiliateCreated(AffiliateLifecycleReference $affiliate): ?array
    {
        return $this->affiliates->recordCreated($affiliate);
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordAffiliateProgramJoined(ProgramJoinReference $reference): ?array
    {
        return $this->affiliates->recordProgramJoined($reference);
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordAffiliateFraudSignalDetected(FraudSignalReference $signal): ?array
    {
        return $this->affiliates->recordFraudSignalDetected($signal);
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordOfferCreated(object $event): ?array
    {
        return ($this->affiliateNetwork)()->recordOfferCreated($event);
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordOfferUpdated(object $event): ?array
    {
        return ($this->affiliateNetwork)()->recordOfferUpdated($event);
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordApplicationSubmitted(object $event): ?array
    {
        return ($this->affiliateNetwork)()->recordApplicationSubmitted($event);
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordApplicationApproved(object $event): ?array
    {
        return ($this->affiliateNetwork)()->recordApplicationApproved($event);
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordNetworkConversionRecorded(object $event): ?array
    {
        return ($this->affiliateNetwork)()->recordNetworkConversion($event);
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordLinkClicked(Model $link, Model $click): ?array
    {
        return $this->links->recordClicked($link, $click);
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordDomainLifecycle(object $event): ?array
    {
        return $this->lifecycle->record($event);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordSignal(string $eventName, array $data = []): ?array
    {
        $trackedProperty = $this->support->resolveTrackedPropertyForOwnerReference(
            $data['owner_type'] ?? null,
            $data['owner_id'] ?? null,
        );

        if ($trackedProperty === null) {
            return null;
        }

        return $this->support->ingest($trackedProperty, [
            'consent_token' => $data['consent_token'] ?? null,
            'event_name' => $eventName,
            'event_category' => $data['event_category'] ?? 'commerce',
            'occurred_at' => $this->support->timestampValue($data['occurred_at'] ?? CarbonImmutable::now()),
            'revenue_minor' => $data['revenue_minor'] ?? 0,
            'refunded_minor' => $data['refunded_minor'] ?? 0,
            'source_event_id' => $data['source_event_id'] ?? null,
            'idempotency_key' => is_string($data['idempotency_key'] ?? null) && $data['idempotency_key'] !== ''
                ? $data['idempotency_key']
                : 'signal:' . (string) Str::uuid7(),
            'currency' => (string) ($data['currency'] ?? $trackedProperty->currency),
            'external_id' => $data['external_id'] ?? null,
            'anonymous_id' => $data['anonymous_id'] ?? null,
            'properties' => $data['properties'] ?? array_filter(
                $data,
                static fn (mixed $value, string | int $key): bool => ! in_array($key, [
                    'consent_token',
                    'event_category',
                    'occurred_at',
                    'revenue_minor',
                    'refunded_minor',
                    'source_event_id',
                    'idempotency_key',
                    'currency',
                    'external_id',
                    'anonymous_id',
                    'owner_type',
                    'owner_id',
                    'properties',
                ], true),
                ARRAY_FILTER_USE_BOTH,
            ),
        ]);
    }
}
