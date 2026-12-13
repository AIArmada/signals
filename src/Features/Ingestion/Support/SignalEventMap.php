<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Support;

final class SignalEventMap
{
    /**
     * @return array{method: string, arguments: list<array{property: string|null, type: string}>}|null
     */
    public static function for(string $eventClass): ?array
    {
        if (isset(self::lifecycle()[$eventClass])) {
            return ['method' => 'recordDomainLifecycle', 'arguments' => [['property' => null, 'type' => 'event']]];
        }

        $definition = self::definitions()[$eventClass] ?? null;

        return $definition === null ? null : ['method' => $definition['method'], 'arguments' => $definition['arguments']];
    }

    /** @return array<string, array{integration: string, enabled: bool, flag: string, flag_default: bool, method: string, arguments: list<array{property: string|null, type: string}>}> */
    private static function definitions(): array
    {
        return [
            'AIArmada\\Affiliates\\Events\\AffiliateAttributed' => [
                'integration' => 'affiliates', 'enabled' => true, 'flag' => 'listen_for_attributed', 'flag_default' => true,
                'method' => 'recordAffiliateAttributed',
                'arguments' => [['property' => 'attribution', 'type' => 'object']],
            ],
            'AIArmada\\Affiliates\\Events\\AffiliateConversionRecorded' => [
                'integration' => 'affiliates', 'enabled' => true, 'flag' => 'listen_for_conversion_recorded', 'flag_default' => true,
                'method' => 'recordAffiliateConversionRecorded',
                'arguments' => [['property' => 'conversion', 'type' => 'object']],
            ],
            'AIArmada\\Affiliates\\Events\\AffiliateCreated' => [
                'integration' => 'affiliates', 'enabled' => true, 'flag' => 'listen_for_created', 'flag_default' => false,
                'method' => 'recordAffiliateCreated',
                'arguments' => [['property' => 'affiliate', 'type' => 'object']],
            ],
            'AIArmada\\Affiliates\\Events\\AffiliateProgramJoined' => [
                'integration' => 'affiliates', 'enabled' => true, 'flag' => 'listen_for_program_joined', 'flag_default' => false,
                'method' => 'recordAffiliateProgramJoined',
                'arguments' => [['property' => 'reference', 'type' => 'object']],
            ],
            'AIArmada\\Affiliates\\Events\\FraudSignalDetected' => [
                'integration' => 'affiliates', 'enabled' => true, 'flag' => 'listen_for_fraud_detected', 'flag_default' => false,
                'method' => 'recordAffiliateFraudSignalDetected',
                'arguments' => [['property' => 'signal', 'type' => 'object']],
            ],
            'AIArmada\\AffiliateNetwork\\Events\\OfferCreated' => [
                'integration' => 'affiliate_network', 'enabled' => true, 'flag' => 'listen_for_offer_created', 'flag_default' => true,
                'method' => 'recordOfferCreated',
                'arguments' => [['property' => null, 'type' => 'event']],
            ],
            'AIArmada\\AffiliateNetwork\\Events\\OfferUpdated' => [
                'integration' => 'affiliate_network', 'enabled' => true, 'flag' => 'listen_for_offer_updated', 'flag_default' => true,
                'method' => 'recordOfferUpdated',
                'arguments' => [['property' => null, 'type' => 'event']],
            ],
            'AIArmada\\AffiliateNetwork\\Events\\ApplicationSubmitted' => [
                'integration' => 'affiliate_network', 'enabled' => true, 'flag' => 'listen_for_application_submitted', 'flag_default' => true,
                'method' => 'recordApplicationSubmitted',
                'arguments' => [['property' => null, 'type' => 'event']],
            ],
            'AIArmada\\AffiliateNetwork\\Events\\ApplicationApproved' => [
                'integration' => 'affiliate_network', 'enabled' => true, 'flag' => 'listen_for_application_approved', 'flag_default' => true,
                'method' => 'recordApplicationApproved',
                'arguments' => [['property' => null, 'type' => 'event']],
            ],
            'AIArmada\\AffiliateNetwork\\Events\\NetworkConversionRecorded' => [
                'integration' => 'affiliate_network', 'enabled' => true, 'flag' => 'listen_for_network_conversion_recorded', 'flag_default' => true,
                'method' => 'recordNetworkConversionRecorded',
                'arguments' => [['property' => null, 'type' => 'event']],
            ],
            'AIArmada\\Cart\\Events\\ItemAdded' => [
                'integration' => 'cart', 'enabled' => true, 'flag' => 'listen_for_item_added', 'flag_default' => true,
                'method' => 'recordCartItemAdded',
                'arguments' => [
                    ['property' => 'cart', 'type' => 'object'],
                    ['property' => 'item', 'type' => 'object'],
                    ['property' => null, 'type' => 'event'],
                ],
            ],
            'AIArmada\\Cart\\Events\\ItemRemoved' => [
                'integration' => 'cart', 'enabled' => true, 'flag' => 'listen_for_item_removed', 'flag_default' => true,
                'method' => 'recordCartItemRemoved',
                'arguments' => [
                    ['property' => 'cart', 'type' => 'object'],
                    ['property' => 'item', 'type' => 'object'],
                    ['property' => null, 'type' => 'event'],
                ],
            ],
            'AIArmada\\Cart\\Events\\CartCleared' => [
                'integration' => 'cart', 'enabled' => true, 'flag' => 'listen_for_cleared', 'flag_default' => true,
                'method' => 'recordCartCleared',
                'arguments' => [['property' => 'cart', 'type' => 'object'], ['property' => null, 'type' => 'event']],
            ],
            'AIArmada\\Cart\\Events\\CartSnapshotSynced' => [
                'integration' => 'filament_cart', 'enabled' => false, 'flag' => 'listen_for_snapshot_synced', 'flag_default' => true,
                'method' => 'recordCartSnapshotSynced',
                'arguments' => [['property' => null, 'type' => 'event']],
            ],
            'AIArmada\\Cart\\Events\\CartCheckoutStarted' => [
                'integration' => 'filament_cart', 'enabled' => false, 'flag' => 'listen_for_checkout_started', 'flag_default' => true,
                'method' => 'recordCartCheckoutStarted',
                'arguments' => [['property' => null, 'type' => 'event']],
            ],
            'AIArmada\\Cart\\Events\\CartAbandoned' => [
                'integration' => 'filament_cart', 'enabled' => false, 'flag' => 'listen_for_abandoned', 'flag_default' => true,
                'method' => 'recordCartAbandoned',
                'arguments' => [['property' => null, 'type' => 'event']],
            ],
            'AIArmada\\Cart\\Events\\HighValueCartDetected' => [
                'integration' => 'filament_cart', 'enabled' => false, 'flag' => 'listen_for_high_value_detected', 'flag_default' => true,
                'method' => 'recordHighValueCartDetected',
                'arguments' => [['property' => null, 'type' => 'event']],
            ],
            'AIArmada\\Checkout\\Events\\CheckoutStarted' => [
                'integration' => 'checkout', 'enabled' => true, 'flag' => 'listen_for_started', 'flag_default' => true,
                'method' => 'recordCheckoutStarted',
                'arguments' => [['property' => 'session', 'type' => 'model']],
            ],
            'AIArmada\\Checkout\\Events\\CheckoutCompleted' => [
                'integration' => 'checkout', 'enabled' => true, 'flag' => 'listen_for_completed', 'flag_default' => true,
                'method' => 'recordCheckoutCompleted',
                'arguments' => [['property' => 'session', 'type' => 'model']],
            ],
            'AIArmada\\Orders\\Events\\OrderPaymentRecorded' => [
                'integration' => 'orders', 'enabled' => true, 'flag' => 'listen_for_paid', 'flag_default' => true,
                'method' => 'recordOrderPaid',
                'arguments' => [
                    ['property' => 'order', 'type' => 'owned_model'],
                    ['property' => 'transactionId', 'type' => 'required_scalar'],
                    ['property' => 'gateway', 'type' => 'required_scalar'],
                    ['property' => 'amount', 'type' => 'required_numeric_int'],
                    ['property' => 'occurredAt', 'type' => 'required_scalar'],
                ],
            ],
            'AIArmada\\Orders\\Events\\OrderRefundRecorded' => [
                'integration' => 'orders', 'enabled' => true, 'flag' => 'listen_for_refunded', 'flag_default' => true,
                'method' => 'recordOrderRefunded',
                'arguments' => [
                    ['property' => 'order', 'type' => 'owned_model'],
                    ['property' => 'refundId', 'type' => 'required_scalar'],
                    ['property' => 'amount', 'type' => 'required_numeric_int'],
                    ['property' => 'occurredAt', 'type' => 'required_scalar'],
                    ['property' => 'reason', 'type' => 'scalar'],
                ],
            ],
            'AIArmada\\Vouchers\\Events\\VoucherApplied' => [
                'integration' => 'vouchers', 'enabled' => true, 'flag' => 'listen_for_applied', 'flag_default' => true,
                'method' => 'recordVoucherApplied',
                'arguments' => [
                    ['property' => 'cart', 'type' => 'object'],
                    ['property' => 'voucher', 'type' => 'object'],
                    ['property' => null, 'type' => 'event'],
                ],
            ],
            'AIArmada\\Vouchers\\Events\\VoucherRemoved' => [
                'integration' => 'vouchers', 'enabled' => true, 'flag' => 'listen_for_removed', 'flag_default' => true,
                'method' => 'recordVoucherRemoved',
                'arguments' => [
                    ['property' => 'cart', 'type' => 'object'],
                    ['property' => 'voucher', 'type' => 'object'],
                    ['property' => null, 'type' => 'event'],
                ],
            ],
            'AIArmada\\Links\\Events\\LinkClickRecorded' => [
                'integration' => 'links', 'enabled' => true, 'flag' => 'listen_for_clicked', 'flag_default' => true,
                'method' => 'recordLinkClicked',
                'arguments' => [
                    ['property' => 'link', 'type' => 'model'],
                    ['property' => 'click', 'type' => 'model'],
                ],
            ],
        ];
    }

    /** @return list<string> */
    public static function enabledEvents(): array
    {
        $events = [];

        foreach (self::definitions() as $class => $definition) {
            $prefix = 'signals.integrations.' . $definition['integration'] . '.';

            if (config($prefix . 'enabled', $definition['enabled']) && config($prefix . $definition['flag'], $definition['flag_default'])) {
                $events[] = $class;
            }
        }

        foreach (self::lifecycle() as $class => $definition) {
            if (config('signals.integrations.' . $definition['integration'] . '.enabled', false)) {
                $events[] = $class;
            }
        }

        return $events;
    }

    /** @return array<string, array{integration: string, name: string, kind: string, subject: string, timestamp: string}> */
    public static function lifecycle(): array
    {
        return [
            'AIArmada\\Customers\\Events\\CustomerCreated' => ['integration' => 'customers', 'name' => 'customer.created', 'kind' => 'model', 'subject' => 'customer', 'timestamp' => 'created_at'],
            'AIArmada\\Membership\\Events\\MembershipApplicationApproved' => ['integration' => 'membership', 'name' => 'membership.application.approved', 'kind' => 'model', 'subject' => 'application', 'timestamp' => 'reviewed_at'],
            'AIArmada\\Products\\Events\\ProductCreated' => ['integration' => 'products', 'name' => 'product.created', 'kind' => 'model', 'subject' => 'product', 'timestamp' => 'created_at'],
            'AIArmada\\Promotions\\Events\\PromotionCreated' => ['integration' => 'promotions', 'name' => 'promotion.created', 'kind' => 'model', 'subject' => 'promotion', 'timestamp' => 'created_at'],
            'AIArmada\\Inventory\\Features\\Stock\\Events\\InventoryReceived' => ['integration' => 'inventory', 'name' => 'inventory.received', 'kind' => 'model', 'subject' => 'movement', 'timestamp' => 'occurred_at'],
            'AIArmada\\Shipping\\Features\\Shipments\\Events\\ShipmentDelivered' => ['integration' => 'shipping', 'name' => 'shipment.delivered', 'kind' => 'model', 'subject' => 'shipment', 'timestamp' => 'delivered_at'],
            'AIArmada\\Referrals\\Events\\ReferralQualified' => ['integration' => 'referrals', 'name' => 'referral.qualified', 'kind' => 'referral', 'subject' => 'invite', 'timestamp' => 'qualified_at'],
            'AIArmada\\Communications\\Events\\DeliveryDelivered' => ['integration' => 'communications', 'name' => 'communication.delivery.delivered', 'kind' => 'reference', 'subject' => 'deliveryId', 'timestamp' => 'occurredAt'],
            'AIArmada\\Engagement\\Events\\BookmarkCreated' => ['integration' => 'engagement', 'name' => 'engagement.bookmark.created', 'kind' => 'reference', 'subject' => 'occurrenceId', 'timestamp' => 'occurredAt'],
            'AIArmada\\Feedback\\Events\\FeedbackResponseSubmitted' => ['integration' => 'feedback', 'name' => 'feedback.response.submitted', 'kind' => 'reference', 'subject' => 'responseId', 'timestamp' => 'occurredAt'],
            'AIArmada\\Events\\Events\\EventRegistrationCreated' => ['integration' => 'events', 'name' => 'event.registration.created', 'kind' => 'reference', 'subject' => 'registrationId', 'timestamp' => 'occurredAt'],
            'AIArmada\\Ticketing\\Events\\PassIssued' => ['integration' => 'ticketing', 'name' => 'ticket.pass.issued', 'kind' => 'pass', 'subject' => 'pass', 'timestamp' => 'issuedAt'],
            'AIArmada\\Cashier\\Events\\PaymentSucceeded' => ['integration' => 'cashier', 'name' => 'cashier.payment.succeeded', 'kind' => 'payment', 'subject' => 'payment', 'timestamp' => 'occurredAt'],
            'AIArmada\\Cashier\\Events\\PaymentFailed' => ['integration' => 'cashier', 'name' => 'cashier.payment.failed', 'kind' => 'payment', 'subject' => 'payment', 'timestamp' => 'occurredAt'],
            'AIArmada\\Rewards\\Events\\RewardProgramVersionPublished' => ['integration' => 'rewards', 'name' => 'reward.program.version.published', 'kind' => 'reference', 'subject' => 'versionId', 'timestamp' => 'occurredAt'],
            'AIArmada\\Growth\\Events\\ExperimentCreated' => ['integration' => 'growth', 'name' => 'growth.experiment.created', 'kind' => 'reference', 'subject' => 'experimentId', 'timestamp' => 'occurredAt'],
        ];
    }
}
