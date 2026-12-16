<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Support;

use AIArmada\Signals\Features\Ingestion\Api\BrowserProperty;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Closure;

final class BrowserContextCache
{
    /** @var array<string, array{propertyId: string, value: TrackedProperty|null}> */
    private array $trackedProperties = [];

    /** @var array<string, array{propertyId: string, value: BrowserProperty|null}> */
    private array $browserProperties = [];

    /** @var array<string, array{propertyId: string, value: SignalConsent|null}> */
    private array $consents = [];

    /**
     * @param  Closure(): (TrackedProperty|null)  $resolver
     */
    public function rememberTrackedProperty(string $scope, string $propertyId, Closure $resolver): ?TrackedProperty
    {
        $key = $scope . ':' . $propertyId;

        if (array_key_exists($key, $this->trackedProperties)) {
            return $this->trackedProperties[$key]['value'];
        }

        $value = $resolver();
        $this->trackedProperties[$key] = ['propertyId' => $propertyId, 'value' => $value];

        return $value;
    }

    public function putTrackedProperty(string $scope, TrackedProperty $property): void
    {
        $propertyId = (string) $property->getKey();
        $this->trackedProperties[$scope . ':' . $propertyId] = ['propertyId' => $propertyId, 'value' => $property];
    }

    /**
     * @param  Closure(): (BrowserProperty|null)  $resolver
     */
    public function rememberBrowserProperty(string $scope, string $key, Closure $resolver): ?BrowserProperty
    {
        $cacheKey = $scope . ':' . $key;

        if (array_key_exists($cacheKey, $this->browserProperties)) {
            return $this->browserProperties[$cacheKey]['value'];
        }

        $value = $resolver();
        $this->browserProperties[$cacheKey] = [
            'propertyId' => $value instanceof BrowserProperty ? $value->id : '',
            'value' => $value,
        ];

        return $value;
    }

    /**
     * @param  Closure(): (SignalConsent|null)  $resolver
     */
    public function rememberConsent(string $scope, string $propertyId, string $tokenHash, Closure $resolver): ?SignalConsent
    {
        $key = $scope . ':' . $propertyId . ':' . $tokenHash;

        if (array_key_exists($key, $this->consents)) {
            return $this->consents[$key]['value'];
        }

        $value = $resolver();
        $this->consents[$key] = ['propertyId' => $propertyId, 'value' => $value];

        return $value;
    }

    public function forgetProperty(?string $propertyId = null): void
    {
        if ($propertyId === null) {
            $this->browserProperties = [];
            $this->trackedProperties = [];

            return;
        }

        foreach ($this->browserProperties as $key => $entry) {
            if ($entry['propertyId'] === '' || $entry['propertyId'] === $propertyId) {
                unset($this->browserProperties[$key]);
            }
        }

        foreach ($this->trackedProperties as $key => $entry) {
            if ($entry['propertyId'] === $propertyId) {
                unset($this->trackedProperties[$key]);
            }
        }
    }

    public function forgetConsent(?string $propertyId = null): void
    {
        if ($propertyId === null) {
            $this->consents = [];

            return;
        }

        foreach ($this->consents as $key => $entry) {
            if ($entry['propertyId'] === $propertyId) {
                unset($this->consents[$key]);
            }
        }
    }

    public function flush(): void
    {
        $this->trackedProperties = [];
        $this->browserProperties = [];
        $this->consents = [];
    }
}
