<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Support;

use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Queries\CrossTenantQuery;
use AIArmada\Signals\Support\SignalIdentifier;

final readonly class SpatialActorReference
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array{identity: SignalIdentity|null, session: SignalSession|null}
     */
    public static function resolve(TrackedProperty $property, ?SignalConsent $grant, array $payload): array
    {
        $grantId = $grant?->id;
        $anonymousId = SignalIdentifier::normalize($payload['anonymous_id'] ?? null);
        $sessionIdentifier = SignalIdentifier::normalize($payload['session_identifier'] ?? null);
        $identity = null;

        if ($anonymousId !== null) {
            $identity = CrossTenantQuery::whereConsent(CrossTenantQuery::identitiesForProperty($property), $grantId)
                ->matchingAnonymousIds([$anonymousId])
                ->first();
        }

        $session = $sessionIdentifier === null
            ? null
            : CrossTenantQuery::whereConsent(CrossTenantQuery::sessionQuery($property, $sessionIdentifier), $grantId)->first();

        if ($session instanceof SignalSession && $session->signal_identity_id !== null) {
            $sessionIdentityId = (string) $session->signal_identity_id;

            if ($identity instanceof SignalIdentity && (string) $identity->getKey() !== $sessionIdentityId) {
                throw new SignalConsentDenied;
            }

            if (! $identity instanceof SignalIdentity) {
                $identity = CrossTenantQuery::identitiesForProperty($property)->whereKey($sessionIdentityId)->first();

                if (! $identity instanceof SignalIdentity) {
                    throw new SignalConsentDenied;
                }
            }
        }

        return ['identity' => $identity, 'session' => $session];
    }
}
