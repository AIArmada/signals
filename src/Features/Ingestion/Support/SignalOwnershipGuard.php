<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Support;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Signals\Features\Ingestion\Api\ConsentBasis;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Support\SignalCurrency;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Shared write boundary for Signals child models.
 *
 * Telemetry integrity (referenced rows must exist, tracked_property_id
 * immutability, and same-property membership) always applies. Owner tenant
 * checks additionally apply when owner scoping is enabled; explicit global
 * context may only reference global-only rows.
 */
final class SignalOwnershipGuard
{
    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public static function withVerifiedContext(LockedSignalContext $context, Closure $callback): mixed
    {
        return app(VerifiedSignalContexts::class)->run($context, $callback);
    }

    public static function ownerScopingEnabled(): bool
    {
        return OwnerScopeConfigFactory::fromConfig('signals.owner')->enabled;
    }

    public static function resolveOwnerOrFail(string $operation): ?Model
    {
        $owner = OwnerContext::resolve();

        OwnerContext::assertResolvedOrExplicitGlobal(
            $owner,
            sprintf(
                'Owner context is required to %s. Use OwnerContext::withOwner(null, ...) for explicit global access.',
                $operation,
            ),
        );

        return $owner;
    }

    public static function assertEventWrite(SignalEvent $event): void
    {
        self::assertValidIngestionSource($event);
        self::assertTrackedPropertyImmutable($event);

        $property = self::assertReferences($event, 'save signal events', [
            'signal_session_id' => SignalSession::class,
            'signal_identity_id' => SignalIdentity::class,
        ]);

        self::assertEventCurrency($event, $property);
        self::assertConsentInvariant($event);
    }

    public static function assertSessionWrite(SignalSession $session): void
    {
        self::assertTrackedPropertyImmutable($session);
        self::assertReferences($session, 'save signal sessions', ['signal_identity_id' => SignalIdentity::class]);
        self::assertConsentInvariant($session);
    }

    public static function assertIdentityWrite(SignalIdentity $identity): void
    {
        self::assertTrackedPropertyImmutable($identity);

        if (self::verifiedPropertyFor($identity, 'save signal identities', []) !== null) {
            self::assertConsentInvariant($identity);

            return;
        }

        if (! self::ownerScopingEnabled()) {
            self::findPropertyUnscopedOrFail((string) $identity->tracked_property_id);
            self::assertConsentInvariant($identity);

            return;
        }

        $owner = self::resolveOwnerOrFail('save signal identities');

        self::findPropertyOrFail((string) $identity->tracked_property_id, $owner);
        self::assertConsentInvariant($identity);
    }

    public static function normalizeEventCurrency(
        string $eventCategory,
        int $revenueMinor,
        int $refundedMinor,
        ?string $eventCurrency,
        string $propertyCurrency,
    ): string {
        $normalizedPropertyCurrency = SignalCurrency::code($propertyCurrency);
        $normalizedEventCurrency = SignalCurrency::normalize($eventCurrency);

        if ($refundedMinor < 0 || ($refundedMinor > 0 && ($eventCategory !== 'refund' || $revenueMinor !== 0))) {
            throw new InvalidArgumentException('Refund amounts require a refund event with zero gross revenue.');
        }

        if ($normalizedEventCurrency === null || $normalizedEventCurrency === $normalizedPropertyCurrency || ($revenueMinor === 0 && $refundedMinor === 0)) {
            return $normalizedPropertyCurrency;
        }

        throw new InvalidArgumentException(sprintf(
            'Signal event revenue in [%s] cannot be recorded on a tracked property reporting in [%s].',
            $normalizedEventCurrency,
            $normalizedPropertyCurrency,
        ));
    }

    public static function assertInteractionRuleWrite(?string $trackedPropertyId): void
    {
        if (! self::ownerScopingEnabled()) {
            return;
        }

        $owner = self::resolveOwnerOrFail('save signal interaction rules');

        if ($trackedPropertyId !== null && $trackedPropertyId !== '') {
            self::findPropertyOrFail($trackedPropertyId, $owner);
        }
    }

    public static function findPropertyOrFail(string $propertyId, ?Model $owner): TrackedProperty
    {
        if (! self::ownerScopingEnabled()) {
            $property = Str::isUuid($propertyId)
                ? TrackedProperty::query()->withoutOwnerScope()->whereKey($propertyId)
                    ->where('owner_type', $owner?->getMorphClass())
                    ->where('owner_id', $owner?->getKey())->first()
                : null;

            if (! $property instanceof TrackedProperty) {
                throw new AuthorizationException('Tracked property not found in the requested owner context.');
            }

            return $property;
        }

        /** @var TrackedProperty */
        return self::findOwnedOrFail(TrackedProperty::class, $propertyId, $owner);
    }

    /**
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $modelClass
     * @return TModel
     */
    public static function findOwnedOrFail(string $modelClass, string $id, ?Model $owner): Model
    {
        /** @var TModel */
        return OwnerWriteGuard::findOrFailForOwner($modelClass, $id, $owner, includeGlobal: false);
    }

    private static function assertConsentInvariant(Model $model): void
    {
        $consentId = $model->getAttribute('consent_id');
        $rawBasis = $model->getAttribute('consent_basis');

        if ($rawBasis === null || $rawBasis === '') {
            $rawBasis = ConsentBasis::Consent->value;
            $model->setAttribute('consent_basis', $rawBasis);
        }

        $basis = is_string($rawBasis) ? ConsentBasis::tryFrom($rawBasis) : null;

        if ($basis === null) {
            throw new AuthorizationException('Invalid consent_basis value.');
        }

        if ($basis === ConsentBasis::Consent && ($consentId === null || $consentId === '')) {
            throw new AuthorizationException('consent_basis [consent] requires a non-null consent_id.');
        }

        if ($basis !== ConsentBasis::Consent && $consentId !== null && $consentId !== '') {
            throw new AuthorizationException(sprintf('consent_basis [%s] requires a null consent_id.', $basis->value));
        }
    }

    private static function assertValidIngestionSource(SignalEvent $event): void
    {
        if (! in_array($event->ingestion_source, [SignalEvent::INGESTION_SOURCE_BROWSER, SignalEvent::INGESTION_SOURCE_TRUSTED], true)) {
            throw new AuthorizationException('Invalid ingestion_source: expected browser or trusted.');
        }
    }

    private static function assertTrackedPropertyImmutable(Model $model): void
    {
        if ($model->exists && $model->isDirty('consent_id')) {
            throw new AuthorizationException('consent_id is immutable once persisted.');
        }

        if ($model->exists && $model->isDirty('tracked_property_id')) {
            throw new AuthorizationException('tracked_property_id is immutable once persisted.');
        }
    }

    /** @param array<string, class-string<SignalIdentity|SignalSession>> $references */
    private static function assertReferences(Model $model, string $operation, array $references): TrackedProperty
    {
        $verified = self::verifiedPropertyFor($model, $operation, $references);

        if ($verified instanceof TrackedProperty) {
            return $verified;
        }

        $scoped = self::ownerScopingEnabled();
        $owner = $scoped ? self::resolveOwnerOrFail($operation) : null;
        $propertyId = (string) $model->getAttribute('tracked_property_id');

        if (! Str::isUuid($propertyId)) {
            throw new AuthorizationException('Invalid tracked_property_id: referenced property does not exist.');
        }

        $query = TrackedProperty::query()->withoutOwnerScope()->whereKey($propertyId);

        if ($scoped) {
            $query->forOwner($owner, includeGlobal: false);
        }

        $propertyQuery = clone $query;
        $referenceQueries = [];

        foreach ($references as $attribute => $class) {
            $id = $model->getAttribute($attribute);

            if ($id === null || $id === '') {
                continue;
            }

            if (! is_string($id) || ! Str::isUuid($id)) {
                throw new AuthorizationException('Invalid telemetry reference: ' . $attribute);
            }

            $consentId = $model->getAttribute('consent_id');
            $reference = $class::query()->withoutOwnerScope()->whereKey($id)->where('tracked_property_id', $propertyId);

            if ($consentId === null) {
                $reference->whereNull('consent_id');
            } else {
                $reference->where('consent_id', $consentId);
            }

            if ($scoped) {
                $reference->forOwner($owner, includeGlobal: false);
            }

            $referenceQueries[$attribute] = $reference;
            $query->whereExists((clone $reference)->selectRaw('1')->toBase());
        }

        $property = $query->first(['id', 'currency']);

        if (! $property instanceof TrackedProperty) {
            if (! $propertyQuery->exists()) {
                throw new AuthorizationException('Invalid tracked_property_id: referenced property does not exist in the requested scope.');
            }

            foreach ($referenceQueries as $attribute => $referenceQuery) {
                if (! $referenceQuery->exists()) {
                    throw new AuthorizationException('Invalid telemetry reference: ' . $attribute);
                }
            }

            throw new AuthorizationException('Telemetry references must exist in the same property, consent and owner scope.');
        }

        return $property;
    }

    public static function findPropertyUnscopedOrFail(string $propertyId): TrackedProperty
    {
        $property = $propertyId !== ''
            ? TrackedProperty::query()->withoutOwnerScope()->whereKey($propertyId)->first()
            : null;

        if (! $property instanceof TrackedProperty) {
            throw new AuthorizationException('Invalid tracked_property_id: referenced property does not exist.');
        }

        return $property;
    }

    /**
     * A property has one reporting currency. Events may only carry a
     * matching nonzero revenue amount; zero-value or missing currencies are
     * normalized onto the property so every persisted event is explicit.
     */
    private static function assertEventCurrency(SignalEvent $event, TrackedProperty $property): void
    {
        $event->currency = self::normalizeEventCurrency(
            (string) $event->event_category,
            (int) ($event->revenue_minor ?? 0),
            (int) ($event->refunded_minor ?? 0),
            $event->currency,
            $property->currency,
        );
    }

    /** @param array<string, class-string<SignalIdentity|SignalSession>> $references */
    private static function verifiedPropertyFor(Model $model, string $operation, array $references): ?TrackedProperty
    {
        $context = app(VerifiedSignalContexts::class)->current();

        if (! $context instanceof LockedSignalContext) {
            return null;
        }

        $propertyId = (string) $model->getAttribute('tracked_property_id');
        $ownerType = $model->getAttribute('owner_type');
        $ownerId = $model->getAttribute('owner_id');
        $consentId = $model->getAttribute('consent_id');
        $normalizedOwnerType = $ownerType === null ? null : (string) $ownerType;
        $normalizedOwnerId = $ownerId === null ? null : (string) $ownerId;
        $normalizedConsentId = $consentId === null ? null : (string) $consentId;

        if (self::ownerScopingEnabled()) {
            $owner = self::resolveOwnerOrFail($operation);
            $expectedOwnerType = $owner?->getMorphClass();
            $expectedOwnerId = $owner === null ? null : (string) $owner->getKey();

            if ($normalizedOwnerType !== $expectedOwnerType || $normalizedOwnerId !== $expectedOwnerId) {
                return null;
            }
        }

        if (! $context->matchesTransactionProperty($propertyId, $normalizedOwnerType, $normalizedOwnerId, $normalizedConsentId)) {
            return null;
        }

        foreach ($references as $attribute => $class) {
            $id = $model->getAttribute($attribute);

            if ($id === null || $id === '') {
                continue;
            }

            if (! is_string($id)) {
                return null;
            }

            if ($class === SignalIdentity::class && ! $context->isVerifiedIdentity($id)) {
                return null;
            }

            if ($class === SignalSession::class && ! $context->isVerifiedSession($id)) {
                return null;
            }
        }

        return $context->property();
    }
}
