<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions;

use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Features\Ingestion\Api\IdentityLinkAdministration;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Queries\CrossTenantQuery;
use AIArmada\Signals\Features\Ingestion\Queries\ReadSignalConsent;
use AIArmada\Signals\Features\Ingestion\Support\ConsentProof;
use AIArmada\Signals\Features\Ingestion\Support\SignalOwnershipGuard;
use AIArmada\Signals\Features\Reporting\Api\InvalidatePropertyExports;
use AIArmada\Signals\Support\RecordingTransaction;
use AIArmada\Signals\Support\SignalIdentifier;
use InvalidArgumentException;
use RuntimeException;

final readonly class LinkSignalIdentity implements IdentityLinkAdministration
{
    public function __construct(
        private IdentifySignalIdentity $identities,
        private ManageSignalConsent $consents,
        private ReadSignalConsent $grants,
        private MarkSubjectProjectionWork $projectionWork,
        private InvalidatePropertyExports $exports,
    ) {}

    public function link(string $propertyId, string $subject, string $consentToken, string $accountReference, string $anonymousId): string
    {
        if (SignalIdentifier::normalize($accountReference) !== $accountReference || SignalIdentifier::normalize($anonymousId) !== $anonymousId
            || preg_match('/\A[a-f0-9]{64}\z/', $consentToken) !== 1) {
            throw new InvalidArgumentException('Invalid Signals identity link reference.');
        }

        $owner = SignalOwnershipGuard::resolveOwnerOrFail('link signal identity');
        $property = SignalOwnershipGuard::findPropertyOrFail($propertyId, $owner);
        $subjectHash = $this->consents->subjectHash($property->id, $subject);

        return RecordingTransaction::run(function () use ($property, $subjectHash, $consentToken, $accountReference, $anonymousId): string {
            $property = TrackedProperty::query()->withoutOwnerScope()->whereKey($property->id)
                ->where('owner_type', $property->owner_type)->where('owner_id', $property->owner_id)
                ->where('is_active', true)->lockForUpdate()->first();

            if ($property === null) {
                throw new SignalConsentDenied;
            }

            $grant = $this->grants->lock($property, ['consent_token' => $consentToken], 'identity_linkage');
            $revision = $grant->revision();

            if ($grant->token_hash === null || ! hash_equals($grant->token_hash, hash('sha256', $consentToken))
                || ! hash_equals($grant->subject_hash, $subjectHash) || $revision === null) {
                throw new SignalConsentDenied;
            }

            $this->mergeAnonymousIdentity($property, $grant, $accountReference, $anonymousId);

            return $this->identities->handle(
                $property,
                ['external_id' => $accountReference, 'anonymous_id' => $anonymousId],
                proof: new ConsentProof($grant->id, $revision),
            )->id;
        }, attempts: 5, connection: $property->getConnection());
    }

    private function mergeAnonymousIdentity(TrackedProperty $property, SignalConsent $grant, string $accountReference, string $anonymousId): void
    {
        $identities = CrossTenantQuery::identitiesForProperty($property)->where('consent_id', $grant->id);
        $account = (clone $identities)->where('external_id', $accountReference)->lockForUpdate()->first();
        $anonymous = (clone $identities)->matchingAnonymousIds([$anonymousId])->lockForUpdate()->first();

        if ($account === null || $anonymous === null || $account->id === $anonymous->id) {
            return;
        }

        if ($anonymous->external_id !== null || $anonymous->auth_user_type !== null || $anonymous->auth_user_id !== null
            || $anonymous->email !== null || ($anonymous->traits ?? []) !== []) {
            throw new SignalConsentDenied;
        }

        $primary = $account->anonymous_id ?? $anonymous->anonymous_id ?? $anonymousId;
        $aliases = array_values(array_unique(array_filter([
            ...($account->anonymous_aliases ?? []),
            $anonymous->anonymous_id,
            ...($anonymous->anonymous_aliases ?? []),
            $anonymousId,
        ], static fn (?string $id): bool => $id !== null && $id !== $primary)));

        if (count($aliases) > 32 || (clone $identities)->whereKeyNot($account->id)->whereKeyNot($anonymous->id)
            ->matchingAnonymousIds([$primary, ...$aliases])->exists()) {
            throw new SignalConsentDenied;
        }

        $this->projectionWork->handle($property, $grant->id, $anonymous->id);

        SignalEvent::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)
            ->where('owner_type', $property->owner_type)->where('owner_id', $property->owner_id)
            ->where('consent_id', $grant->id)->where('signal_identity_id', $anonymous->id)
            ->update(['signal_identity_id' => $account->id]);
        CrossTenantQuery::sessionsForProperty($property)->where('consent_id', $grant->id)
            ->where('signal_identity_id', $anonymous->id)->update(['signal_identity_id' => $account->id]);

        if ((clone $identities)->whereKey($anonymous->id)->delete() !== 1) {
            throw new RuntimeException('Anonymous identity removal failed.');
        }

        $account->anonymous_id = $primary;
        $account->anonymous_aliases = $aliases === [] ? null : $aliases;

        if ($anonymous->first_seen_at !== null && ($account->first_seen_at === null || $anonymous->first_seen_at->lessThan($account->first_seen_at))) {
            $account->first_seen_at = $anonymous->first_seen_at;
        }

        if ($anonymous->last_seen_at !== null && ($account->last_seen_at === null || $anonymous->last_seen_at->greaterThan($account->last_seen_at))) {
            $account->last_seen_at = $anonymous->last_seen_at;
        }

        if (! $account->save()) {
            throw new RuntimeException('Merged identity persistence was cancelled.');
        }

        $this->exports->invalidate($property->id);
    }
}
