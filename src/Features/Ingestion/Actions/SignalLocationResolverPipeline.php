<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions;

use AIArmada\Signals\Contracts\ReverseGeocoderContract;
use AIArmada\Signals\Contracts\SignalLocationResolverContract;
use AIArmada\Signals\Data\GeocodingResult;
use AIArmada\Signals\Data\SessionLocation;
use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Queries\ReadSignalConsent;
use Carbon\CarbonImmutable;

final class SignalLocationResolverPipeline
{
    /** @var ReverseGeocoderContract[] */
    private array $geocoders = [];

    /** @var SignalLocationResolverContract[] */
    private array $resolvers = [];

    public function registerGeocoder(ReverseGeocoderContract $geocoder): void
    {
        $this->geocoders[] = $geocoder;
    }

    public function registerResolver(SignalLocationResolverContract $resolver): void
    {
        $this->resolvers[] = $resolver;
    }

    /**
     * Run the full location enrichment pipeline on a session.
     *
     * Steps:
     *  1. Try each registered geocoder in order; stop on first success.
     *  2. Persist standard geocoding fields onto the session.
     *  3. Call each registered resolver for app-specific enrichment.
     */
    public function run(SignalSession $session): void
    {
        if (! config('signals.features.geolocation.enabled', false)
            || ! config('signals.features.geolocation.reverse_geocode.enabled', false)
            || $session->consent_id === null) {
            return;
        }

        $consentId = $session->consent_id;

        $session->getConnection()->transaction(function () use ($session, $consentId): void {
            $property = TrackedProperty::query()->forOwner()->find($session->tracked_property_id);

            if ($property === null) {
                return;
            }

            try {
                $grant = app(ReadSignalConsent::class)->lockById($property, $consentId, 'precise_location');
            } catch (SignalConsentDenied) {
                return;
            }

            $locked = SignalSession::query()->forOwner()->whereKey($session->getKey())->lockForUpdate()->first();

            if ($locked === null || $locked->reverse_geocoded_at !== null
                || $locked->latitude === null || $locked->longitude === null
                || $locked->geolocation_captured_at === null
                || $locked->geolocation_captured_at->lessThan($grant->decided_at)) {
                return;
            }

            $geocoderResult = $this->runGeocoders((float) $locked->latitude, (float) $locked->longitude);

            if ($geocoderResult === null) {
                return;
            }

            [$result, $providerName] = $geocoderResult;

            $locked->update([
                'resolved_country_code' => $result->countryCode,
                'resolved_country_name' => $result->countryName,
                'resolved_state' => $result->state,
                'resolved_city' => $result->city,
                'resolved_postcode' => $result->postcode,
                'resolved_formatted_address' => $result->formattedAddress,
                'reverse_geocode_provider' => $providerName,
                'reverse_geocoded_at' => CarbonImmutable::now(),
            ]);

            $location = new SessionLocation(
                sessionId: (string) $locked->getKey(),
                trackedPropertyId: (string) $locked->tracked_property_id,
                ownerType: $locked->owner_type,
                ownerId: $locked->owner_id,
                latitude: (float) $locked->latitude,
                longitude: (float) $locked->longitude,
                provider: $providerName,
                result: $result,
            );

            foreach ($this->resolvers as $resolver) {
                $resolver->resolve($location);
            }
        });
    }

    /**
     * @return array{GeocodingResult, string}|null [result, providerName] or null if all geocoders fail
     */
    private function runGeocoders(float $latitude, float $longitude): ?array
    {
        foreach ($this->geocoders as $geocoder) {
            $result = $geocoder->reverseGeocode($latitude, $longitude);
            if ($result !== null) {
                return [$result, $geocoder->getProviderName()];
            }
        }

        return null;
    }
}
