<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions\Recorders;

use AIArmada\AffiliateNetwork\Events\ApplicationApproved;
use AIArmada\AffiliateNetwork\Events\ApplicationSubmitted;
use AIArmada\AffiliateNetwork\Events\NetworkConversionRecorded;
use AIArmada\AffiliateNetwork\Events\OfferCreated;
use AIArmada\AffiliateNetwork\Events\OfferUpdated;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\OfferSignalReader;
use AIArmada\AffiliateNetwork\Features\Enrollment\Api\ApplicationSignalReader;
use AIArmada\AffiliateNetwork\Features\Ledger\Api\ConversionSignalReader;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use Illuminate\Support\Str;

final readonly class AffiliateNetworkSignalRecorder
{
    public function __construct(
        private SignalRecorderSupport $support,
        private ConversionSignalReader $conversions,
        private OfferSignalReader $offers,
        private ApplicationSignalReader $applications,
        private SitesApi $sites,
    ) {}

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordOfferCreated(object $event): ?array
    {
        return $event instanceof OfferCreated ? $this->offer($event, 'offer.created') : null;
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordOfferUpdated(object $event): ?array
    {
        return $event instanceof OfferUpdated ? $this->offer($event, 'offer.updated') : null;
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordApplicationSubmitted(object $event): ?array
    {
        return $event instanceof ApplicationSubmitted ? $this->application($event, 'application.submitted') : null;
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordApplicationApproved(object $event): ?array
    {
        return $event instanceof ApplicationApproved ? $this->application($event, 'application.approved') : null;
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordNetworkConversion(object $event): ?array
    {
        if (! $event instanceof NetworkConversionRecorded || ! Str::isUuid($event->leg->id)) {
            return null;
        }

        $leg = $this->conversions->findSignalConversion($event->leg->id);

        if ($leg === null || $leg['site_id'] === null || $leg['offer_id'] !== $event->leg->offerId
            || $leg['affiliate_id'] !== $event->leg->affiliateId || $leg['site_id'] !== $event->leg->siteId) {
            return null;
        }

        $offer = $this->offers->findSignalOffer($leg['offer_id']);

        if ($offer === null || $offer['site_id'] !== $leg['site_id']) {
            return null;
        }

        $site = $this->sites->findByIdUnscoped($leg['site_id']);

        if ($site === null || (($event->ownerType !== null || $event->ownerId !== null)
            && ($event->ownerType !== $site->ownerType || (string) $event->ownerId !== (string) $site->ownerId))) {
            return null;
        }

        return $this->record('network.conversion.recorded', $event->leg->id, $event->leg->id, $leg['occurred_at'], $leg['status'], $site->ownerType, $site->ownerId);
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    private function offer(OfferCreated | OfferUpdated $event, string $name): ?array
    {
        if (! Str::isUuid($event->offerId)) {
            return null;
        }

        $offer = $this->offers->findSignalOffer($event->offerId);

        if ($offer === null || $offer['site_id'] !== $event->siteId || $offer['status'] !== $event->status) {
            return null;
        }

        $at = $event instanceof OfferCreated ? $offer['created_at'] : $offer['updated_at'];
        $site = $this->sites->findByIdUnscoped($offer['site_id']);

        if ($site === null || $event->occurredAt !== $at || $event->ownerType !== $site->ownerType || (string) $event->ownerId !== (string) $site->ownerId) {
            return null;
        }

        $key = $event instanceof OfferUpdated ? $event->occurrenceId : $event->offerId;

        return $this->record($name, $event->offerId, $key, $at, $offer['status'], $site->ownerType, $site->ownerId);
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    private function application(ApplicationSubmitted | ApplicationApproved $event, string $name): ?array
    {
        if (! Str::isUuid($event->applicationId)) {
            return null;
        }

        $application = $this->applications->findSignalApplication($event->applicationId);

        if ($application === null || $application['offer_id'] !== $event->offerId || $application['affiliate_id'] !== $event->affiliateId
            || $application['status'] !== $event->status || ($event instanceof ApplicationApproved && $application['status'] !== 'approved')) {
            return null;
        }

        $at = $event instanceof ApplicationApproved ? $application['approved_at'] : $application['updated_at'];
        $offer = $this->offers->findSignalOffer($application['offer_id']);

        if ($at === null || $offer === null || $offer['site_id'] !== $event->siteId) {
            return null;
        }

        $site = $this->sites->findByIdUnscoped($offer['site_id']);

        if ($site === null || $event->occurredAt !== $at || $event->ownerType !== $site->ownerType || (string) $event->ownerId !== (string) $site->ownerId) {
            return null;
        }

        $key = $event instanceof ApplicationSubmitted ? $event->occurrenceId : hash('sha256', $event->applicationId . ':' . $at);

        return $this->record($name, $event->applicationId, $key, $at, $application['status'], $site->ownerType, $site->ownerId);
    }

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    private function record(string $name, string $subjectId, string $key, string $at, string $status, ?string $ownerType, string | int | null $ownerId): ?array
    {
        $property = $this->support->resolveTrackedPropertyForOwnerReference($ownerType, $ownerId, source: 'affiliate_network');

        if ($property === null) {
            return null;
        }

        if (! $this->support->hasActiveConsent($property)) {
            return null;
        }

        return $this->support->ingest($property, [
            'event_name' => $name,
            'event_category' => 'affiliate_network',
            'occurred_at' => $at,
            'source_event_id' => $key,
            'idempotency_key' => $name . ':' . $key,
            'revenue_minor' => 0,
            'currency' => $property->currency,
            'properties' => ['subject_id' => $subjectId, 'status' => $status],
        ]);
    }
}
