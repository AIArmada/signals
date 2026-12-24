<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions\Recorders;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Features\Ingestion\Actions\AcceptSignalInbox;
use AIArmada\Signals\Features\Ingestion\Actions\ResolveTrackedProperty;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Api\SignalPurpose;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Queries\ReadSignalConsent;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Shared boundary operations for trusted commerce sources.
 *
 * Source recorders own the field mapping. This class only provides the
 * explicit conversions and common persistence/enrichment boundary they share.
 */
final class SignalRecorderSupport
{
    public function __construct(
        private readonly ResolveTrackedProperty $trackedPropertyResolver,
        private readonly AcceptSignalInbox $acceptSignalInbox,
        private readonly ConsentTokenResolver $consentTokens,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function ingest(TrackedProperty $trackedProperty, array $payload): ?array
    {
        try {
            return $this->acceptSignalInbox->accept($trackedProperty, $payload, trusted: true);
        } catch (SignalConsentDenied) {
            return null;
        }
    }

    public function hasActiveConsent(TrackedProperty $trackedProperty, ?string $token = null): bool
    {
        $resolvedToken = $token ?? $this->consentTokens->resolve((string) $trackedProperty->id, []);
        $request = app()->bound('request') ? app('request') : null;
        $hasRequestCredential = $request instanceof Request
            && ($request->query->has('consent_token')
                || $request->query->has('consent_revision')
                || $request->attributes->get('signals.consent_token') !== null);
        $reader = app(ReadSignalConsent::class);
        $policy = $reader->policy((string) $trackedProperty->id);

        if ($resolvedToken === null) {
            return ! $hasRequestCredential
                && (bool) $trackedProperty->is_active
                && $reader->evaluatePurpose($policy, SignalPurpose::Analytics, null, CarbonImmutable::now()) !== null;
        }

        if (preg_match('/\A[a-f0-9]{64}\z/', $resolvedToken) !== 1) {
            return false;
        }

        $grant = SignalConsent::query()->withoutOwnerScope()
            ->where('tracked_property_id', $trackedProperty->id)
            ->where('owner_type', $trackedProperty->owner_type)
            ->where('owner_id', $trackedProperty->owner_id)
            ->where('token_hash', hash('sha256', $resolvedToken))
            ->first();

        return $grant !== null
            && $reader->evaluatePurpose($policy, SignalPurpose::Analytics, $grant, CarbonImmutable::now()) !== null;
    }

    /**
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>|null
     */
    public function enrichProperties(Model $source, TrackedProperty $trackedProperty, array $properties): ?array
    {
        $baseProperties = array_filter($properties, static fn (mixed $value): bool => $value !== null);

        if (! app()->bound('growth.signal_event_property_enricher')) {
            return $baseProperties === [] ? null : $baseProperties;
        }

        if (! $this->hasActiveConsent($trackedProperty)) {
            return $baseProperties === [] ? null : $baseProperties;
        }

        $enricher = app('growth.signal_event_property_enricher');

        $handleEnrichment = fn (): mixed => $this->invokeEnricher($enricher, $source, $trackedProperty, $baseProperties);

        $enriched = OwnerContext::hasOverride()
            ? $handleEnrichment()
            : OwnerContext::withOwner(OwnerContext::fromTypeAndId($trackedProperty->owner_type, $trackedProperty->owner_id), $handleEnrichment);

        if (! is_array($enriched)) {
            return $baseProperties === [] ? null : $baseProperties;
        }

        return $enriched === [] ? null : $enriched;
    }

    /** @param array<string, mixed> $properties */
    private function invokeEnricher(mixed $enricher, Model $source, TrackedProperty $trackedProperty, array $properties): mixed
    {
        if (! is_object($enricher) || ! method_exists($enricher, 'handle')) {
            return null;
        }

        return $enricher->handle($source, $trackedProperty, $properties);
    }

    public function resolveTrackedPropertyForCart(object $cart, string $integration): ?TrackedProperty
    {
        $storage = $this->requiredMethod($cart, 'storage');
        $ownerType = $this->requiredMethod($storage, 'getOwnerType');
        $ownerId = $this->requiredMethod($storage, 'getOwnerId');

        return $this->trackedPropertyResolver->resolveForOwnerReference(
            is_string($ownerType) ? $ownerType : null,
            is_string($ownerId) || is_int($ownerId) ? $ownerId : null,
            null,
            $integration,
        );
    }

    public function resolveTrackedPropertyForModel(Model $model, string $integration): ?TrackedProperty
    {
        return $this->trackedPropertyResolver->resolveForModel($model, $integration);
    }

    public function resolveTrackedPropertyForOwnerReference(
        ?string $ownerType,
        string | int | null $ownerId,
        ?string $writeKey = null,
        ?string $source = null,
    ): ?TrackedProperty {
        return $this->trackedPropertyResolver->resolveForOwnerReference($ownerType, $ownerId, $writeKey, $source);
    }

    public function resolveTrackedPropertyForAffiliateOwner(?string $ownerType, string | int | null $ownerId): ?TrackedProperty
    {
        return $this->trackedPropertyResolver->resolveForOwnerReference($ownerType, $ownerId, integration: 'affiliates');
    }

    public function modelAttribute(Model $model, string $attribute): mixed
    {
        if (! array_key_exists($attribute, $model->getAttributes())) {
            return null;
        }

        return $model->getAttribute($attribute);
    }

    public function requiredModelInt(Model $model, string $attribute): int
    {
        $value = $this->modelAttribute($model, $attribute);

        if (! is_int($value) && ! (is_string($value) && is_numeric($value))) {
            throw new InvalidArgumentException(sprintf('Trusted signal source is missing integer attribute [%s].', $attribute));
        }

        return (int) $value;
    }

    /**
     * @param  list<string>  $attributes
     */
    public function requiredModelTimestamp(Model $model, array $attributes): string
    {
        foreach ($attributes as $attribute) {
            $value = $this->timestampValue($this->modelAttribute($model, $attribute));

            if ($value !== null) {
                return $value;
            }
        }

        throw new InvalidArgumentException(sprintf(
            'Trusted signal source is missing timestamp attributes [%s].',
            implode(', ', $attributes),
        ));
    }

    public function requiredMethod(object $object, string $method): mixed
    {
        if (! method_exists($object, $method)) {
            throw new InvalidArgumentException(sprintf(
                'Trusted signal source [%s] is missing method [%s].',
                $object::class,
                $method,
            ));
        }

        return $object->{$method}();
    }

    public function requiredStringMethod(object $object, string $method): string
    {
        $value = $this->stringValue($this->requiredMethod($object, $method));

        if ($value === null || $value === '') {
            throw new InvalidArgumentException(sprintf('Trusted signal source method [%s] returned no string.', $method));
        }

        return $value;
    }

    public function requiredIntMethod(object $object, string $method): int
    {
        $value = $this->requiredMethod($object, $method);

        if (! is_int($value) && ! (is_string($value) && is_numeric($value))) {
            throw new InvalidArgumentException(sprintf('Trusted signal source method [%s] returned no integer.', $method));
        }

        return (int) $value;
    }

    public function requiredPublicScalar(object $object, string $property): string
    {
        if (! property_exists($object, $property)) {
            throw new InvalidArgumentException(sprintf(
                'Trusted signal source [%s] is missing property [%s].',
                $object::class,
                $property,
            ));
        }

        $value = $this->stringValue($object->{$property});

        if ($value === null || $value === '') {
            throw new InvalidArgumentException(sprintf('Trusted signal source property [%s] is empty.', $property));
        }

        return $value;
    }

    public function optionalPublicScalar(object $object, string $property): ?string
    {
        if (! property_exists($object, $property)) {
            return null;
        }

        return $this->stringValue($object->{$property});
    }

    public function requiredPublicInt(object $object, string $property): int
    {
        if (! property_exists($object, $property)) {
            throw new InvalidArgumentException(sprintf(
                'Trusted signal source [%s] is missing property [%s].',
                $object::class,
                $property,
            ));
        }

        $value = $object->{$property};

        if (! is_int($value) && ! (is_string($value) && is_numeric($value))) {
            throw new InvalidArgumentException(sprintf('Trusted signal source property [%s] is not an integer.', $property));
        }

        return (int) $value;
    }

    public function optionalPublicInt(object $object, string $property): ?int
    {
        if (! property_exists($object, $property)) {
            return null;
        }

        $value = $object->{$property};

        return is_int($value) || (is_string($value) && is_numeric($value)) ? (int) $value : null;
    }

    public function stringValue(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return is_scalar($value) ? (string) $value : null;
    }

    public function timestampValue(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::ATOM);
        }

        return is_string($value) ? $value : null;
    }

    public function normalizeStateValue(mixed $value): ?string
    {
        if (is_object($value) && method_exists($value, 'getValue')) {
            $resolved = $value->getValue();

            return is_scalar($resolved) ? (string) $resolved : null;
        }

        return $this->stringValue($value);
    }

    public function buildCartSessionIdentifier(string $cartIdentifier, string $instanceName): string
    {
        return 'cart:' . $instanceName . ':' . $cartIdentifier;
    }

    public function buildAffiliateSessionIdentifier(?string $identifier, string $instanceName): ?string
    {
        if ($identifier === null || $identifier === '') {
            return null;
        }

        return 'affiliate:' . $instanceName . ':' . $identifier;
    }

    public function isEventRecordingEnabled(string $eventName): bool
    {
        $events = config('signals.recording.events', []);

        if (! is_array($events) || ! array_key_exists($eventName, $events)) {
            return true;
        }

        return (bool) $events[$eventName];
    }
}
