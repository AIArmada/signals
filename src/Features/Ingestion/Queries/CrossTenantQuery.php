<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Queries;

use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Exceptions\SignalRetentionExpired;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Support\ProjectionWindow;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Helper for cross-tenant queries that intentionally bypass owner scoping.
 *
 * These queries stay safe by scoping to a resolved tracked property and
 * reapplying that property's owner tuple as defense in depth, so a forged
 * or reassigned property id can never leak rows across tenants.
 */
final class CrossTenantQuery
{
    public static function assertOpenLockedEvent(TrackedProperty $lockedProperty, CarbonImmutable $occurredAt): void
    {
        if (! ProjectionWindow::eventIsOpen($occurredAt, $lockedProperty->timezone, $lockedProperty->raw_pruned_before)) {
            throw new SignalRetentionExpired;
        }
    }

    public static function lockConsentSubject(TrackedProperty $property, string $subjectHash): void
    {
        $key = json_encode(['signals:consent', $property->id, $subjectHash], JSON_THROW_ON_ERROR);
        $property->getConnection()->selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$key]);
    }

    /**
     * @param  list<string>  $consentIds
     * @return Collection<int, SignalConsent>
     */
    public static function lockConsentsForShareSkipLocked(TrackedProperty $property, array $consentIds): Collection
    {
        $consentIds = array_values(array_unique($consentIds));
        sort($consentIds, SORT_STRING);

        if ($consentIds === []) {
            return new Collection;
        }

        return SignalConsent::query()->withoutOwnerScope()
            ->where('tracked_property_id', $property->id)
            ->where('owner_type', $property->owner_type)
            ->where('owner_id', $property->owner_id)
            ->whereIn('id', $consentIds)
            ->orderBy('id')
            ->lock('FOR SHARE SKIP LOCKED')
            ->get();
    }

    public static function lockEventKey(TrackedProperty $property, string $source, string $key, bool $wait = true): bool
    {
        $identity = self::eventLockIdentity($property, $source, $key);
        $connection = $property->getConnection();

        if ($wait) {
            $connection->selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$identity]);

            return true;
        }

        return (bool) $connection->scalar('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 0))', [$identity]);
    }

    /** @param  list<string>  $keys */
    public static function lockEventKeys(TrackedProperty $property, string $source, array $keys): void
    {
        $keys = array_values(array_unique($keys));
        sort($keys, SORT_STRING);
        $identities = array_map(static fn (string $key): string => self::eventLockIdentity($property, $source, $key), $keys);

        if ($identities !== []) {
            $property->getConnection()->select(
                'SELECT pg_advisory_xact_lock(hashtextextended(identity, 0)) FROM jsonb_array_elements_text(CAST(? AS jsonb)) WITH ORDINALITY AS keys(identity, ordinal) ORDER BY ordinal',
                [json_encode($identities, JSON_THROW_ON_ERROR)],
            );
        }
    }

    /**
     * @param  list<string>  $keys
     * @return array{receipts: array<string, SignalInbox>, events: array<string, SignalEvent>}
     */
    public static function inspectExistingEventKeys(TrackedProperty $property, string $source, array $keys): array
    {
        $keys = array_values(array_unique($keys));

        if ($keys === []) {
            return ['receipts' => [], 'events' => []];
        }

        $connection = $property->getConnection();
        $grammar = $connection->getQueryGrammar();
        $inboxTable = $grammar->wrapTable((new SignalInbox)->getTable());
        $eventTable = $grammar->wrapTable((new SignalEvent)->getTable());
        $placeholders = implode(', ', array_fill(0, count($keys), '?'));

        if ($property->owner_type === null || $property->owner_id === null) {
            $ownerClauseInbox = 'i.owner_type IS NULL AND i.owner_id IS NULL';
            $ownerClauseEvent = 'e.owner_type IS NULL AND e.owner_id IS NULL';
            $ownerBindings = [];
        } else {
            $ownerClauseInbox = 'i.owner_type = ? AND i.owner_id = ?';
            $ownerClauseEvent = 'e.owner_type = ? AND e.owner_id = ?';
            $ownerBindings = [$property->owner_type, $property->owner_id];
        }

        $rows = $connection->select(
            "SELECT 'inbox' AS kind, i.id, i.idempotency_key, i.owner_type, i.owner_id, i.consent_id, i.event_id, i.status "
            . "FROM {$inboxTable} i "
            . "WHERE i.tracked_property_id = ? AND i.ingestion_source = ? AND {$ownerClauseInbox} AND i.idempotency_key IN ({$placeholders}) "
            . 'UNION ALL '
            . "SELECT 'event' AS kind, e.id, e.idempotency_key, NULL AS owner_type, NULL AS owner_id, e.consent_id, NULL AS event_id, 'processed' AS status "
            . "FROM {$eventTable} e "
            . "WHERE e.tracked_property_id = ? AND e.ingestion_source = ? AND {$ownerClauseEvent} AND e.idempotency_key IN ({$placeholders})",
            [
                $property->id,
                $source,
                ...$ownerBindings,
                ...$keys,
                $property->id,
                $source,
                ...$ownerBindings,
                ...$keys,
            ],
        );

        $receipts = [];
        $events = [];

        foreach ($rows as $row) {
            $key = (string) $row->idempotency_key;

            if ($row->kind === 'inbox') {
                $receipt = new SignalInbox;
                $receipt->forceFill([
                    'id' => (string) $row->id,
                    'idempotency_key' => $key,
                    'owner_type' => $row->owner_type === null ? null : (string) $row->owner_type,
                    'owner_id' => $row->owner_id === null ? null : (string) $row->owner_id,
                    'consent_id' => $row->consent_id === null ? null : (string) $row->consent_id,
                    'event_id' => $row->event_id === null ? null : (string) $row->event_id,
                    'status' => (string) $row->status,
                ]);
                $receipt->exists = true;
                $receipts[$key] = $receipt;

                continue;
            }

            $event = new SignalEvent;
            $event->forceFill([
                'id' => (string) $row->id,
                'idempotency_key' => $key,
                'consent_id' => $row->consent_id === null ? null : (string) $row->consent_id,
            ]);
            $event->exists = true;
            $events[$key] = $event;
        }

        return ['receipts' => $receipts, 'events' => $events];
    }

    /**
     * @param  list<array{source: string, key: string}>  $items
     * @return array<int, bool>
     */
    public static function tryLockEventKeys(TrackedProperty $property, array $items): array
    {
        if ($items === []) {
            return [];
        }

        $identities = array_map(
            static fn (array $item): string => self::eventLockIdentity($property, $item['source'], $item['key']),
            $items,
        );

        return self::tryLockIdentities($property, $identities);
    }

    /**
     * @param  list<array{consent_id: string|null, anonymous_id: string}>  $items
     * @return array<int, bool>
     */
    public static function tryLockAnonymousIdentities(TrackedProperty $property, array $items): array
    {
        if ($items === []) {
            return [];
        }

        $identities = array_map(
            static fn (array $item): string => self::anonymousLockIdentity($property, $item['consent_id'], $item['anonymous_id']),
            $items,
        );

        return self::tryLockIdentities($property, $identities);
    }

    /**
     * @param  list<string>  $externalIds
     * @return array<int, bool>
     */
    public static function tryLockExternalIdentities(TrackedProperty $property, array $externalIds): array
    {
        if ($externalIds === []) {
            return [];
        }

        $identities = array_map(
            static fn (string $externalId): string => self::externalLockIdentity($property, $externalId),
            $externalIds,
        );

        return self::tryLockIdentities($property, $identities);
    }

    /** @param list<string> $externalIds */
    public static function lockExternalIdentities(TrackedProperty $property, array $externalIds): void
    {
        $externalIds = array_values(array_unique($externalIds));
        sort($externalIds, SORT_STRING);
        $identities = array_map(
            static fn (string $externalId): string => self::externalLockIdentity($property, $externalId),
            $externalIds,
        );

        if ($identities !== []) {
            $property->getConnection()->select(
                'SELECT pg_advisory_xact_lock(hashtextextended(identity, 0)) FROM jsonb_array_elements_text(CAST(? AS jsonb)) WITH ORDINALITY AS keys(identity, ordinal) ORDER BY ordinal',
                [json_encode($identities, JSON_THROW_ON_ERROR)],
            );
        }
    }

    /** @param list<array{consent_id: string|null, session_identifier: string}> $sessions */
    public static function lockSessionIdentities(TrackedProperty $property, array $sessions): void
    {
        $keys = array_values(array_unique(array_map(
            static fn (array $session): string => json_encode(['signals:session', $property->id, $session['consent_id'], $session['session_identifier']], JSON_THROW_ON_ERROR),
            $sessions,
        )));
        sort($keys, SORT_STRING);

        if ($keys !== []) {
            $property->getConnection()->select(
                'SELECT pg_advisory_xact_lock(hashtextextended(identity, 0)) FROM jsonb_array_elements_text(CAST(? AS jsonb)) WITH ORDINALITY AS keys(identity, ordinal) ORDER BY ordinal',
                [json_encode($keys, JSON_THROW_ON_ERROR)],
            );
        }
    }

    /**
     * @param  list<string>  $externalIds
     * @return array<string, array<string, true>>
     */
    public static function externalIdentityClaims(TrackedProperty $property, array $externalIds): array
    {
        $externalIds = array_values(array_unique($externalIds));

        if ($externalIds === []) {
            return [];
        }

        $rows = self::identitiesForProperty($property)
            ->whereIn('external_id', $externalIds)
            ->toBase()
            ->get(['external_id', 'consent_id']);

        $claims = [];

        foreach ($rows as $row) {
            $claims[(string) $row->external_id][$row->consent_id === null ? '' : (string) $row->consent_id] = true;
        }

        return $claims;
    }

    public static function assertExternalIdentityAvailable(TrackedProperty $property, string $consentId, string $externalId): void
    {
        $ownClaim = self::identityQuery($property, $externalId)->where('consent_id', $consentId)->toBase();
        $claimedElsewhere = self::identityQuery($property, $externalId)
            ->where(fn (Builder $scope): Builder => $scope->whereNull('consent_id')->orWhere('consent_id', '!=', $consentId))
            ->whereNotExists($ownClaim)
            ->exists();

        if ($claimedElsewhere) {
            throw new SignalConsentDenied;
        }
    }

    public static function lockAnonymousIdentity(TrackedProperty $property, ?string $consentId, string $anonymousId, bool $wait = true): bool
    {
        $key = self::anonymousLockIdentity($property, $consentId, $anonymousId);

        if ($wait) {
            $property->getConnection()->selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$key]);

            return true;
        }

        return (bool) $property->getConnection()->scalar('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 0))', [$key]);
    }

    /**
     * @param  list<string>  $identities
     * @return array<int, bool>
     */
    private static function tryLockIdentities(TrackedProperty $property, array $identities): array
    {
        $rows = $property->getConnection()->select(
            'SELECT ordinal, pg_try_advisory_xact_lock(hashtextextended(identity, 0)) AS locked FROM jsonb_array_elements_text(CAST(? AS jsonb)) WITH ORDINALITY AS keys(identity, ordinal) ORDER BY ordinal',
            [json_encode($identities, JSON_THROW_ON_ERROR)],
        );

        $results = [];

        foreach ($rows as $row) {
            $results[(int) $row->ordinal - 1] = (bool) $row->locked;
        }

        return $results;
    }

    private static function eventLockIdentity(TrackedProperty $property, string $source, string $key): string
    {
        return json_encode(['signals:event', $property->id, $source, $key], JSON_THROW_ON_ERROR);
    }

    private static function anonymousLockIdentity(TrackedProperty $property, ?string $consentId, string $anonymousId): string
    {
        return json_encode(['signals:anonymous', $property->id, $consentId, $anonymousId], JSON_THROW_ON_ERROR);
    }

    private static function externalLockIdentity(TrackedProperty $property, string $externalId): string
    {
        return json_encode(['signals:external', $property->id, $externalId], JSON_THROW_ON_ERROR);
    }

    /** @return Builder<SignalEvent> */
    private static function eventQuery(TrackedProperty $property, string $source): Builder
    {
        return SignalEvent::query()->withoutOwnerScope()
            ->where('tracked_property_id', $property->id)
            ->where('ingestion_source', $source)
            ->where(function (Builder $query) use ($property): void {
                self::applyPropertyOwnerTuple($query, $property);
            });
    }

    public static function findExistingEvent(TrackedProperty $trackedProperty, string $ingestionSource, string $idempotencyKey): ?SignalEvent
    {
        return self::eventQuery($trackedProperty, $ingestionSource)->where('idempotency_key', $idempotencyKey)->first();
    }

    /**
     * @param  list<string>  $keys
     * @return Collection<int, SignalEvent>
     */
    public static function findExistingEvents(TrackedProperty $property, string $source, array $keys): Collection
    {
        if ($keys === []) {
            return new Collection;
        }

        return self::eventQuery($property, $source)->whereIn('idempotency_key', $keys)->get(['id', 'idempotency_key', 'consent_id']);
    }

    public static function findSession(TrackedProperty $trackedProperty, string $sessionIdentifier): ?SignalSession
    {
        /** @var SignalSession|null */
        return self::sessionQuery($trackedProperty, $sessionIdentifier)->first();
    }

    /**
     * @return Builder<SignalIdentity>
     */
    public static function identityQuery(TrackedProperty $trackedProperty, string $externalId): Builder
    {
        return self::identitiesForProperty($trackedProperty)->where('external_id', $externalId);
    }

    /**
     * @return Builder<SignalIdentity>
     */
    public static function identitiesForProperty(TrackedProperty $trackedProperty): Builder
    {
        return SignalIdentity::query()
            ->withoutOwnerScope()
            ->where('tracked_property_id', $trackedProperty->id)
            ->where(function (Builder $query) use ($trackedProperty): void {
                self::applyPropertyOwnerTuple($query, $trackedProperty);
            });
    }

    /**
     * @return Builder<SignalSession>
     */
    public static function sessionsForProperty(TrackedProperty $trackedProperty): Builder
    {
        return SignalSession::query()
            ->withoutOwnerScope()
            ->where('tracked_property_id', $trackedProperty->id)
            ->where(function (Builder $query) use ($trackedProperty): void {
                self::applyPropertyOwnerTuple($query, $trackedProperty);
            });
    }

    /**
     * @return Builder<SignalSession>
     */
    public static function sessionQuery(TrackedProperty $trackedProperty, string $sessionIdentifier): Builder
    {
        return self::sessionsForProperty($trackedProperty)
            ->where('session_identifier', $sessionIdentifier);
    }

    /**
     * @template TModel of SignalEvent|SignalSession|SignalIdentity|SignalInbox
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function whereConsent(Builder $query, ?string $consentId): Builder
    {
        return $consentId === null
            ? $query->whereNull('consent_id')
            : $query->where('consent_id', $consentId);
    }

    /**
     * @param  Builder<covariant SignalEvent|SignalSession|SignalIdentity>  $query
     */
    private static function applyPropertyOwnerTuple(Builder $query, TrackedProperty $trackedProperty): void
    {
        if ($trackedProperty->owner_type === null || $trackedProperty->owner_id === null) {
            $query->whereNull('owner_type')->whereNull('owner_id');

            return;
        }

        $query->where('owner_type', $trackedProperty->owner_type)
            ->where('owner_id', $trackedProperty->owner_id);
    }
}
