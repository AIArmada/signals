<?php

declare(strict_types=1);

namespace AIArmada\Signals\Drivers;

use AIArmada\Signals\Contracts\ReverseGeocoderContract;
use AIArmada\Signals\Data\GeocodingResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;
use Throwable;

final class NominatimGeocoder implements ReverseGeocoderContract
{
    private const ENDPOINT = 'https://nominatim.openstreetmap.org/reverse';

    public function reverseGeocode(float $latitude, float $longitude): ?GeocodingResult
    {
        if (! is_finite($latitude) || ! is_finite($longitude) || abs($latitude) > 90 || abs($longitude) > 180) {
            return null;
        }

        $perSecond = (int) config('signals.features.geolocation.reverse_geocode.rate_limit_per_second', 1);

        if ($perSecond <= 0) {
            return $this->performRequest($latitude, $longitude);
        }

        $response = null;
        $executed = RateLimiter::attempt(
            'signals:nominatim:reverse-geocode',
            $perSecond,
            function () use ($latitude, $longitude, &$response): void {
                $response = $this->performRequest($latitude, $longitude);
            },
            1,
        );

        if (! $executed) {
            throw new RuntimeException('Nominatim reverse-geocode rate limit exceeded.');
        }

        return $response;
    }

    private function performRequest(float $latitude, float $longitude): ?GeocodingResult
    {
        try {
            $appName = config('app.name', 'Signals');
            $userAgent = "{$appName} signals-package/1.0";

            $response = Http::withHeaders(['User-Agent' => $userAgent])
                ->connectTimeout(2)
                ->timeout(5)
                ->get(self::ENDPOINT, [
                    'lat' => $latitude,
                    'lon' => $longitude,
                    'format' => 'json',
                    'addressdetails' => 1,
                ]);
        } catch (ConnectionException | RequestException $exception) {
            throw $exception;
        } catch (Throwable) {
            return null;
        }

        if ($response->status() === 429 || $response->serverError()) {
            throw new RequestException($response);
        }

        if (! $response->successful()) {
            return null;
        }

        $data = $response->json();

        if (! is_array($data) || ! is_array($data['address'] ?? null) || $data['address'] === []) {
            return null;
        }

        $address = $data['address'];

        $displayName = is_string($data['display_name'] ?? null) ? (string) $data['display_name'] : '';

        return GeocodingResult::fromNominatim($address, $displayName, $data);
    }

    public function getProviderName(): string
    {
        return 'nominatim';
    }
}
