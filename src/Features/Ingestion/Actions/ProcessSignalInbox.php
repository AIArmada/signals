<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Exceptions\CommerceSignalRecordingFailed;
use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Exceptions\SignalRetentionExpired;
use AIArmada\Signals\Features\Alerts\Api\AlertEventEvaluation;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Queries\CrossTenantQuery;
use AIArmada\Signals\Features\Ingestion\Queries\ReadSignalConsent;
use AIArmada\Signals\Features\Ingestion\Support\ConsentProof;
use AIArmada\Signals\Features\Ingestion\Support\LockedSignalContext;
use AIArmada\Signals\Features\Ingestion\Support\PrepareSignalEvent;
use AIArmada\Signals\Features\Ingestion\Support\SignalEventPropertyTypeInferrer;
use AIArmada\Signals\Features\Ingestion\Support\SignalOwnershipGuard;
use AIArmada\Signals\Features\Ingestion\Support\SignalPropertyFilter;
use AIArmada\Signals\Features\Reporting\Api\RecordProjectionWork;
use AIArmada\Signals\Support\SignalIdentifier;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use stdClass;
use Throwable;

final readonly class ProcessSignalInbox
{
    private const int CHUNK_SIZE = 64;

    public function __construct(
        private PrepareSignalEvent $prepare,
        private SignalEventPropertyTypeInferrer $propertyTypeInferrer,
        private SignalPropertyFilter $privacy,
        private ReadSignalConsent $consent,
        private AlertEventEvaluation $alertEvaluation,
        private RecordProjectionWork $projectionWork,
    ) {}

    /** @return array{processed: int, discarded: int, retried: int, quarantined: int, skipped: int} */
    public function run(int $limit = 100): array
    {
        $limit = max(1, min(1000, $limit));
        $counts = ['processed' => 0, 'discarded' => 0, 'retried' => 0, 'quarantined' => 0, 'skipped' => 0];
        $rows = SignalInbox::query()->forOwner()->where('status', 'pending')
            ->where('available_at', '<=', CarbonImmutable::now())
            ->orderBy('available_at')->orderBy('id')->limit($limit)
            ->get(['id', 'tracked_property_id']);

        foreach ($rows->groupBy('tracked_property_id') as $propertyId => $candidates) {
            $excluded = [];
            $excludedActors = [];
            $remaining = $candidates->count();
            $skipPasses = 0;

            while ($remaining > 0) {
                $chunkLimit = min(self::CHUNK_SIZE, $remaining);
                ['results' => $results, 'contended_actors' => $contendedActors, 'exhausted' => $exhausted] = $this->processChunk(
                    (string) $propertyId,
                    $chunkLimit,
                    $excluded,
                    $excludedActors,
                );

                if ($results === []) {
                    break;
                }

                $nonSkipped = 0;

                foreach ($results as $result) {
                    $counts[$result['status']]++;

                    if ($result['status'] === 'skipped') {
                        $excluded[] = $result['receipt_id'];
                    } else {
                        $nonSkipped++;

                        if ($result['status'] === 'retried') {
                            $excluded[] = $result['receipt_id'];
                        }
                    }
                }

                foreach ($contendedActors as $actorKey => $actor) {
                    $excludedActors[$actorKey] = $actor;
                }

                $remaining -= $nonSkipped;

                if ($nonSkipped === 0) {
                    $skipPasses++;

                    if ($skipPasses >= 4) {
                        break;
                    }
                }

                if ($exhausted && $contendedActors === []) {
                    break;
                }
            }
        }

        return $counts;
    }

    public function requeue(string $receiptId): int
    {
        $candidate = SignalInbox::query()->forOwner()->whereKey($receiptId)->where('status', 'quarantined')->first();

        if ($candidate === null) {
            return 0;
        }

        return $candidate->getConnection()->transaction(function () use ($candidate): int {
            $property = TrackedProperty::query()->forOwner()->whereKey($candidate->tracked_property_id)->sharedLock()->firstOrFail();
            $row = SignalInbox::query()->forOwner()->whereKey($candidate->id)->where('status', 'quarantined')->lockForUpdate()->first();

            if ($row === null || $row->payload === null) {
                return 0;
            }

            try {
                $this->consent->lock($property, [], proof: new ConsentProof($row->consent_id, $row->consent_revision));
            } catch (SignalConsentDenied) {
                $this->finish($row, 'discarded', null, 'consent_unavailable');

                return 0;
            }

            $row->update(['status' => 'pending', 'attempts' => 0, 'available_at' => CarbonImmutable::now(), 'processed_at' => null, 'failure_code' => null]);

            return 1;
        });
    }

    /**
     * @param  list<string>  $excluded
     * @param  array<string, array{consent_id: string, anonymous_id: string}>  $excludedActors
     * @return array{results: list<array{status: 'processed'|'discarded'|'quarantined'|'skipped'|'retried', receipt_id: string}>, contended_actors: array<string, array{consent_id: string, anonymous_id: string}>, exhausted: bool}
     */
    private function processChunk(string $propertyId, int $limit, array $excluded, array $excludedActors): array
    {
        $candidate = null;
        /** @var list<array{id: string, tracked_property_id: string, owner_type: string|null, owner_id: string|null}> $createdEvents */
        $createdEvents = [];

        try {
            $outcome = (new SignalInbox)->getConnection()->transaction(function () use ($propertyId, $limit, $excluded, $excludedActors, &$candidate, &$createdEvents): array {
                $candidate = null;
                $createdEvents = [];
                $property = TrackedProperty::query()->forOwner()->whereKey($propertyId)->sharedLock()->first();

                if ($property === null) {
                    return ['results' => [], 'contended_actors' => [], 'exhausted' => true];
                }

                $query = SignalInbox::query()->forOwner()->where('tracked_property_id', $propertyId)->where('status', 'pending')
                    ->where('available_at', '<=', CarbonImmutable::now());

                if ($excluded !== []) {
                    $query->whereNotIn('id', $excluded);
                }

                if ($excludedActors !== []) {
                    $pairs = [];
                    $pairBindings = [];

                    foreach ($excludedActors as $actor) {
                        $pairs[] = '(CAST(? AS uuid), CAST(? AS text))';
                        $pairBindings[] = $actor['consent_id'];
                        $pairBindings[] = $actor['anonymous_id'];
                    }

                    $query->whereRaw(
                        "(payload->>'anonymous_id' IS NULL OR (consent_id, payload->>'anonymous_id') NOT IN (" . implode(', ', $pairs) . '))',
                        $pairBindings,
                    );
                }

                /** @var Collection<int, SignalInbox> $rows */
                $rows = $query->orderBy('available_at')->orderBy('id')->limit($limit)->lock('FOR UPDATE SKIP LOCKED')->get();

                if ($rows->isEmpty()) {
                    return ['results' => [], 'contended_actors' => [], 'exhausted' => true];
                }

                $proofs = [];

                foreach ($rows as $row) {
                    $proofs[$row->id] = new ConsentProof($row->consent_id, $row->consent_revision);
                }

                $owner = OwnerContext::fromTypeAndId($property->owner_type, $property->owner_id);

                /** @var array{results: list<array{status: 'processed'|'discarded'|'quarantined'|'skipped'|'retried', receipt_id: string}>, contended_actors: array<string, array{consent_id: string, anonymous_id: string}>} $batchOutcome */
                $batchOutcome = OwnerContext::withOwner($owner, function () use ($property, $proofs, $rows, &$candidate, &$createdEvents): array {
                    return LockedSignalContext::runDeferredBatch(
                        $this->consent,
                        $property,
                        $proofs,
                        function (array $contexts) use ($property, $rows, &$candidate, &$createdEvents): array {
                            return $this->processBatchWithContexts($property, $rows, $contexts, $candidate, $createdEvents);
                        },
                        propertyAlreadyLocked: true,
                    );
                });

                return [
                    'results' => $batchOutcome['results'],
                    'contended_actors' => $batchOutcome['contended_actors'],
                    'exhausted' => $rows->count() < $limit,
                ];
            }, 3);
        } catch (Throwable $exception) {
            if (! $candidate instanceof SignalInbox) {
                throw $exception;
            }

            return [
                'results' => [['status' => $this->retry($candidate), 'receipt_id' => $candidate->id]],
                'contended_actors' => [],
                'exhausted' => false,
            ];
        }

        if ($createdEvents !== [] && (bool) config('signals.features.alerts.evaluate_on_ingest.enabled', false)) {
            foreach ($createdEvents as $created) {
                try {
                    $this->alertEvaluation->afterIngest($created['id'], $created['tracked_property_id'], $created['owner_type'], $created['owner_id']);
                } catch (Throwable $e) {
                    CommerceSignalRecordingFailed::reportSafely(
                        CommerceSignalRecordingFailed::forAlertEvaluation(
                            $created['id'],
                            $created['tracked_property_id'],
                            $created['owner_type'],
                            $created['owner_id'],
                            $e,
                        ),
                    );
                }
            }
        }

        return $outcome;
    }

    /**
     * @param  Collection<int, SignalInbox>  $rows
     * @param  array<string, LockedSignalContext>  $contexts
     * @param  list<array{id: string, tracked_property_id: string, owner_type: string|null, owner_id: string|null}>  $createdEvents
     * @return array{results: list<array{status: 'processed'|'discarded'|'quarantined'|'skipped'|'retried', receipt_id: string}>, contended_actors: array<string, array{consent_id: string, anonymous_id: string}>}
     */
    private function processBatchWithContexts(
        TrackedProperty $property,
        Collection $rows,
        array $contexts,
        ?SignalInbox &$candidate,
        array &$createdEvents,
    ): array {
        /** @var array<string, array<string, mixed>|null> $payloadsByRow */
        $payloadsByRow = [];
        $eventKeyItems = [];
        $eventKeyIndexByRow = [];
        $eventKeyMap = [];

        foreach ($rows as $row) {
            $rawPayload = $row->getRawOriginal('payload');
            $decoded = is_string($rawPayload) ? json_decode($rawPayload, true) : null;
            $payloadsByRow[$row->id] = is_array($decoded) ? $decoded : null;

            $dedupKey = $row->ingestion_source . "\0" . $row->idempotency_key;

            if (! isset($eventKeyMap[$dedupKey])) {
                $eventKeyMap[$dedupKey] = count($eventKeyItems);
                $eventKeyItems[] = ['source' => $row->ingestion_source, 'key' => $row->idempotency_key];
            }

            $eventKeyIndexByRow[$row->id] = $eventKeyMap[$dedupKey];
        }

        $eventLockResults = CrossTenantQuery::tryLockEventKeys($property, $eventKeyItems);

        /** @var array<string, SignalInbox> $eventLockedRows */
        $eventLockedRows = [];
        /** @var array<string, array{status: 'processed'|'discarded'|'quarantined'|'skipped', event_id: string|null, failure: string|null}> $outcomes */
        $outcomes = [];
        $anonItems = [];
        $anonMap = [];
        $anonIndexByRow = [];

        foreach ($rows as $row) {
            $idx = $eventKeyIndexByRow[$row->id];

            if (! ($eventLockResults[$idx] ?? false)) {
                $outcomes[$row->id] = ['status' => 'skipped', 'event_id' => null, 'failure' => null];

                continue;
            }

            $context = $contexts[$row->id] ?? null;

            if ($context !== null) {
                $context->recordEventLock($property, $row->ingestion_source, $row->idempotency_key);
                $anonymousId = $payloadsByRow[$row->id]['anonymous_id'] ?? null;

                if (is_string($anonymousId)) {
                    $anonKey = $context->consentId() . "\0" . $anonymousId;

                    if (! isset($anonMap[$anonKey])) {
                        $anonMap[$anonKey] = count($anonItems);
                        $anonItems[] = ['consent_id' => $context->consentId(), 'anonymous_id' => $anonymousId];
                    }

                    $anonIndexByRow[$row->id] = $anonMap[$anonKey];
                }
            }

            $eventLockedRows[$row->id] = $row;
        }

        $anonLockResults = $anonItems === [] ? [] : CrossTenantQuery::tryLockAnonymousIdentities($property, $anonItems);
        $contendedActors = [];
        /** @var list<SignalInbox> $readyRows */
        $readyRows = [];

        foreach ($eventLockedRows as $row) {
            if (isset($anonIndexByRow[$row->id])) {
                $anonIdx = $anonIndexByRow[$row->id];

                if (! ($anonLockResults[$anonIdx] ?? false)) {
                    $outcomes[$row->id] = ['status' => 'skipped', 'event_id' => null, 'failure' => null];
                    $actor = $anonItems[$anonIdx];
                    $contendedActors[$actor['consent_id'] . "\0" . $actor['anonymous_id']] = $actor;

                    continue;
                }

                $context = $contexts[$row->id] ?? null;
                $anonymousId = $payloadsByRow[$row->id]['anonymous_id'] ?? null;

                if ($context !== null && is_string($anonymousId)) {
                    $context->recordAnonymousLock($property, $anonymousId);
                }
            }

            $readyRows[] = $row;
        }

        if ($readyRows !== []) {
            $this->stageReadyRows($property, $readyRows, $payloadsByRow, $contexts, $outcomes, $createdEvents);
        }

        $nowIso = CarbonImmutable::now()->toIso8601String();
        $inboxModel = new SignalInbox;
        $connection = $inboxModel->getConnection();
        $quotedInboxTable = $connection->getQueryGrammar()->wrapTable($inboxModel->getTable());
        $updateClearedSql = "update {$quotedInboxTable} set \"status\" = ?, \"event_id\" = ?, \"failure_code\" = ?, \"processed_at\" = ?, \"attempts\" = ?, \"updated_at\" = ?, \"payload\" = ? where \"id\" = ?";
        $updateQuarantinedSql = "update {$quotedInboxTable} set \"status\" = ?, \"event_id\" = ?, \"failure_code\" = ?, \"processed_at\" = ?, \"attempts\" = ?, \"updated_at\" = ? where \"id\" = ?";
        $results = [];

        foreach ($rows as $row) {
            $outcome = $outcomes[$row->id];
            $results[] = ['status' => $outcome['status'], 'receipt_id' => $row->id];

            if ($outcome['status'] === 'skipped') {
                continue;
            }

            $candidate = clone $row;

            if ($outcome['status'] !== 'quarantined') {
                $connection->update($updateClearedSql, [
                    $outcome['status'],
                    $outcome['event_id'],
                    $outcome['failure'],
                    $nowIso,
                    $row->attempts + 1,
                    $nowIso,
                    null,
                    $row->id,
                ]);
            } else {
                $connection->update($updateQuarantinedSql, [
                    $outcome['status'],
                    $outcome['event_id'],
                    $outcome['failure'],
                    $nowIso,
                    $row->attempts + 1,
                    $nowIso,
                    $row->id,
                ]);
            }
        }

        return ['results' => $results, 'contended_actors' => $contendedActors];
    }

    /**
     * @param  list<SignalInbox>  $readyRows
     * @param  array<string, array<string, mixed>|null>  $payloadsByRow
     * @param  array<string, LockedSignalContext>  $contexts
     * @param  array<string, array{status: 'processed'|'discarded'|'quarantined'|'skipped', event_id: string|null, failure: string|null}>  $outcomes
     * @param  list<array{id: string, tracked_property_id: string, owner_type: string|null, owner_id: string|null}>  $createdEvents
     */
    private function stageReadyRows(
        TrackedProperty $property,
        array $readyRows,
        array $payloadsByRow,
        array $contexts,
        array &$outcomes,
        array &$createdEvents,
    ): void {
        $keysBySource = [];

        foreach ($readyRows as $row) {
            if (($contexts[$row->id] ?? null) !== null && ($payloadsByRow[$row->id] ?? null) !== null) {
                $keysBySource[$row->ingestion_source][] = $row->idempotency_key;
            }
        }

        /** @var array<string, SignalEvent> $existingEvents */
        $existingEvents = [];

        foreach ($keysBySource as $source => $keys) {
            foreach (CrossTenantQuery::findExistingEvents($property, (string) $source, array_values(array_unique($keys))) as $existing) {
                $existingEvents[$source . "\0" . (string) $existing->idempotency_key] = $existing;
            }
        }

        $now = CarbonImmutable::now();
        $nowIso = $now->toIso8601String();
        /** @var list<array{row: SignalInbox, grant: SignalConsent, payload: array<string, mixed>, ingestionSource: string, sourceEventId: ?string, idempotencyKey: ?string, occurredAt: CarbonImmutable, properties: array<string, mixed>|null, propertyTypes: array<string, mixed>|null, marketingKeys: list<string>, marketing: bool, linked: bool, revenueMinor: int, refundedMinor: int, activeDuration: int, currency: string, seenAt: CarbonImmutable, traits: array<string, mixed>|null, sessionIdentifier: ?string}> $staged */
        $staged = [];
        $neededConsentIds = [];
        $neededExternalIds = [];
        $neededAnonymousIds = [];
        $neededSessionIds = [];

        foreach ($readyRows as $row) {
            try {
                $context = $contexts[$row->id] ?? null;
                $rawPayload = $payloadsByRow[$row->id] ?? null;

                if ($context === null || $rawPayload === null || $row->owner_type !== $property->owner_type || $row->owner_id !== $property->owner_id) {
                    throw new SignalConsentDenied;
                }

                $trusted = $row->ingestion_source === SignalEvent::INGESTION_SOURCE_TRUSTED;
                $prepared = $this->prepare->prepare($property, $rawPayload, $trusted);
                $lockedProperty = $context->property();
                $grant = $this->consent->grantFromContext($context, $property, $prepared['payload'], new ConsentProof($row->consent_id, $row->consent_revision));

                $idempotencyKey = $prepared['idempotencyKey'];
                $ingestionSource = $prepared['ingestionSource'];

                if ($idempotencyKey !== null) {
                    $existing = $existingEvents[$ingestionSource . "\0" . $idempotencyKey] ?? null;

                    if ($existing instanceof SignalEvent) {
                        if ($existing->consent_id !== $grant->id) {
                            throw new SignalConsentDenied;
                        }

                        $outcomes[$row->id] = ['status' => 'processed', 'event_id' => $existing->id, 'failure' => null];

                        continue;
                    }
                }

                CrossTenantQuery::assertOpenLockedEvent($lockedProperty, $prepared['occurredAt']);
                $acceptedKeys = is_array($prepared['payload']['marketing_property_keys'] ?? null)
                    ? array_values(array_filter($prepared['payload']['marketing_property_keys'], 'is_string'))
                    : [];
                $restricted = $this->prepare->restrict($prepared['payload'], $grant, $ingestionSource, $acceptedKeys, $now);
                $properties = is_array($restricted['properties'] ?? null) ? $restricted['properties'] : null;
                $properties = $properties === [] ? null : $properties;
                $propertyTypes = $this->propertyTypeInferrer->infer($properties);
                $marketingKeys = $this->prepare->marketingKeys((string) $restricted['event_name'], $properties ?? [], $acceptedKeys);
                $marketing = $grant->allows('marketing', $now);
                $linked = $grant->allows('identity_linkage', $now);

                $eventCategory = (string) ($restricted['event_category'] ?? 'custom');
                $currency = SignalOwnershipGuard::normalizeEventCurrency(
                    $eventCategory,
                    $prepared['revenueMinor'],
                    $prepared['refundedMinor'],
                    $prepared['currency'],
                    $lockedProperty->currency,
                );

                $hasIdentity = ($restricted['external_id'] ?? null) !== null || ($restricted['anonymous_id'] ?? null) !== null;

                if ($hasIdentity) {
                    foreach (['anonymous_id', 'external_id'] as $field) {
                        if (isset($restricted[$field]) && SignalIdentifier::normalize($restricted[$field]) !== $restricted[$field]) {
                            throw new InvalidArgumentException('Invalid Signals identity identifier.');
                        }
                    }

                    if ((isset($restricted['external_id']) || isset($restricted['email']) || isset($restricted['traits'])) && ! $linked) {
                        throw new SignalConsentDenied;
                    }
                }

                $sessionIdentifier = SignalIdentifier::normalize($restricted['session_identifier'] ?? null);
                $seenAt = $this->resolveSeenAt($restricted, $prepared['occurredAt']);
                $traits = $hasIdentity
                    ? $this->privacy->filter(is_array($restricted['traits'] ?? null) ? $restricted['traits'] : null)
                    : null;

                $neededConsentIds[$grant->id] = true;

                if (is_string($restricted['external_id'] ?? null)) {
                    $neededExternalIds[$restricted['external_id']] = true;
                }

                if (is_string($restricted['anonymous_id'] ?? null)) {
                    $neededAnonymousIds[$restricted['anonymous_id']] = true;
                }

                if ($sessionIdentifier !== null) {
                    $neededSessionIds[$sessionIdentifier] = true;
                }

                $staged[] = [
                    'row' => $row,
                    'grant' => $grant,
                    'payload' => $restricted,
                    'ingestionSource' => $ingestionSource,
                    'sourceEventId' => $prepared['sourceEventId'],
                    'idempotencyKey' => $idempotencyKey,
                    'occurredAt' => $prepared['occurredAt'],
                    'properties' => $properties,
                    'propertyTypes' => $propertyTypes,
                    'marketingKeys' => $marketingKeys,
                    'marketing' => $marketing,
                    'linked' => $linked,
                    'revenueMinor' => $prepared['revenueMinor'],
                    'refundedMinor' => $prepared['refundedMinor'],
                    'activeDuration' => $prepared['activeDuration'],
                    'currency' => $currency,
                    'seenAt' => $seenAt,
                    'traits' => $traits,
                    'sessionIdentifier' => $sessionIdentifier,
                ];
            } catch (SignalConsentDenied) {
                $outcomes[$row->id] = ['status' => 'discarded', 'event_id' => null, 'failure' => 'consent_unavailable'];
            } catch (SignalRetentionExpired) {
                $outcomes[$row->id] = ['status' => 'discarded', 'event_id' => null, 'failure' => 'retention_expired'];
            } catch (InvalidArgumentException) {
                $outcomes[$row->id] = ['status' => 'quarantined', 'event_id' => null, 'failure' => 'invalid_event'];
            }
        }

        if ($staged === []) {
            return;
        }

        $consentIds = array_keys($neededConsentIds);
        $externalIds = array_map('strval', array_keys($neededExternalIds));
        CrossTenantQuery::lockExternalIdentities($property, $externalIds);
        $identityPool = $this->prefetchIdentities($property, $consentIds, $externalIds, array_keys($neededAnonymousIds));
        $sessionClaims = [];

        foreach ($staged as $item) {
            if ($item['sessionIdentifier'] !== null) {
                $sessionClaims[] = ['consent_id' => $item['grant']->id, 'session_identifier' => $item['sessionIdentifier']];
            }
        }

        CrossTenantQuery::lockSessionIdentities($property, $sessionClaims);
        $sessionPool = $this->prefetchSessions($property, $consentIds, array_keys($neededSessionIds));
        $bouncedSessionIds = [];

        foreach ($sessionPool['by_id'] as $sessionId => $sessionState) {
            if ($sessionState['bounced_at'] !== null) {
                $bouncedSessionIds[] = $sessionId;
            }
        }

        $sessionsWithPriorNonHeartbeat = $this->prefetchSessionsWithPriorNonHeartbeat($property, $bouncedSessionIds);

        /** @var array<string, array<string, true>> $dirtyIdentities */
        $dirtyIdentities = [];
        /** @var array<string, array<string, true>> $dirtySessions */
        $dirtySessions = [];
        $eventRows = [];
        $projectionItems = [];

        foreach ($staged as $item) {
            $row = $item['row'];
            $grant = $item['grant'];
            $payload = $item['payload'];

            try {
                $existingSession = $item['sessionIdentifier'] === null ? null : ($sessionPool['by_key'][$grant->id . "\0" . $item['sessionIdentifier']] ?? null);
                $requiredIdentity = $existingSession === null ? null : ($sessionPool['by_id'][$existingSession]['signal_identity_id'] ?? null);
                $identityId = $this->resolveStagedIdentity(
                    $property,
                    $grant,
                    $payload,
                    $item['traits'],
                    $item['seenAt'],
                    $item['linked'],
                    $item['marketing'],
                    $now,
                    $identityPool,
                    $dirtyIdentities,
                    is_string($requiredIdentity) ? $requiredIdentity : null,
                );
                $eventId = (string) Str::uuid7();
                $eventName = (string) $payload['event_name'];
                $eventCategory = (string) ($payload['event_category'] ?? 'custom');
                $sessionId = null;
                $sessionState = null;
                $sessionCreatedNow = false;
                $sessionWasBounced = false;
                $sessionDelta = 0;
                $bouncedDelta = 0;

                if ($item['sessionIdentifier'] !== null) {
                    [$sessionId, $sessionCreatedNow] = $this->resolveStagedSession(
                        $property,
                        $grant,
                        $identityId,
                        $payload,
                        $item['sessionIdentifier'],
                        $item['occurredAt'],
                        $eventCategory,
                        $item['activeDuration'],
                        $item['marketing'],
                        $now,
                        $sessionPool,
                        $dirtySessions,
                    );
                    $sessionWasBounced = ! $sessionCreatedNow && $sessionPool['by_id'][$sessionId]['bounced_at'] !== null;
                }

                if ($sessionId !== null) {
                    $sessionState = $sessionPool['by_id'][$sessionId];
                    $isNonHeartbeat = $eventName !== 'custom.engagement.active';

                    if ($sessionCreatedNow) {
                        if ($isNonHeartbeat) {
                            $sessionsWithPriorNonHeartbeat[$sessionId] = true;
                        }

                        $sessionDelta = 1;
                        $bouncedDelta = $sessionState['bounced_at'] !== null ? 1 : 0;
                    } else {
                        /** @var CarbonImmutable $startedAt */
                        $startedAt = $sessionState['started_at'];
                        /** @var CarbonImmutable|null $endedAt */
                        $endedAt = $sessionState['ended_at'];

                        if ($endedAt === null || $item['occurredAt']->greaterThanOrEqualTo($endedAt)) {
                            $newExitPath = $payload['path'] ?? $sessionState['exit_path'];
                            $newDuration = max(0, (int) $startedAt->diffInMilliseconds($item['occurredAt']));
                            $this->setStateField($sessionPool['by_id'][$sessionId], $dirtySessions, $sessionId, 'exit_path', $newExitPath);
                            $this->setStateField($sessionPool['by_id'][$sessionId], $dirtySessions, $sessionId, 'ended_at', $item['occurredAt']);
                            $this->setStateField($sessionPool['by_id'][$sessionId], $dirtySessions, $sessionId, 'duration_milliseconds', $newDuration);
                        }

                        $newActiveDuration = (int) $sessionPool['by_id'][$sessionId]['active_duration_milliseconds'] + $item['activeDuration'];
                        $this->setStateField($sessionPool['by_id'][$sessionId], $dirtySessions, $sessionId, 'active_duration_milliseconds', $newActiveDuration);

                        $currentBounced = $sessionPool['by_id'][$sessionId]['bounced_at'];
                        $engaged = $currentBounced === null
                            || $newActiveDuration >= 10000
                            || $eventCategory === 'conversion'
                            || ($isNonHeartbeat && isset($sessionsWithPriorNonHeartbeat[$sessionId]));
                        $newBounced = $engaged ? null : $currentBounced;
                        $this->setStateField($sessionPool['by_id'][$sessionId], $dirtySessions, $sessionId, 'bounced_at', $newBounced);

                        if ($isNonHeartbeat) {
                            $sessionsWithPriorNonHeartbeat[$sessionId] = true;
                        }

                        if ($sessionWasBounced && $newBounced === null) {
                            $bouncedDelta = -1;
                        }
                    }

                    $sessionState = $sessionPool['by_id'][$sessionId];
                }

                $eventRows[] = [
                    'id' => $eventId,
                    'tracked_property_id' => $property->id,
                    'consent_id' => $grant->id,
                    'signal_session_id' => $sessionId,
                    'signal_identity_id' => $identityId,
                    'owner_type' => $property->owner_type,
                    'owner_id' => $property->owner_id,
                    'occurred_at' => $item['occurredAt']->utc()->toIso8601String(),
                    'event_name' => $eventName,
                    'event_category' => $eventCategory,
                    'ingestion_source' => $item['ingestionSource'],
                    'idempotency_key' => $item['idempotencyKey'],
                    'source_event_id' => $item['sourceEventId'],
                    'path' => $payload['path'] ?? null,
                    'url' => $payload['url'] ?? null,
                    'referrer' => $item['marketing'] ? ($payload['referrer'] ?? ($sessionState['referrer'] ?? null)) : null,
                    'source' => $item['marketing'] ? ($payload['source'] ?? ($payload['utm_source'] ?? ($sessionState['utm_source'] ?? null))) : null,
                    'medium' => $item['marketing'] ? ($payload['medium'] ?? ($payload['utm_medium'] ?? ($sessionState['utm_medium'] ?? null))) : null,
                    'campaign' => $item['marketing'] ? ($payload['campaign'] ?? ($payload['utm_campaign'] ?? ($sessionState['utm_campaign'] ?? null))) : null,
                    'content' => $item['marketing'] ? ($payload['content'] ?? ($payload['utm_content'] ?? ($sessionState['utm_content'] ?? null))) : null,
                    'term' => $item['marketing'] ? ($payload['term'] ?? ($payload['utm_term'] ?? ($sessionState['utm_term'] ?? null))) : null,
                    'revenue_minor' => $item['revenueMinor'],
                    'refunded_minor' => $item['refundedMinor'],
                    'active_duration_milliseconds' => $item['activeDuration'],
                    'currency' => $item['currency'],
                    'properties' => $item['properties'] === null ? null : json_encode($item['properties'], JSON_THROW_ON_ERROR),
                    'property_types' => $item['propertyTypes'] === null ? null : json_encode($item['propertyTypes'], JSON_THROW_ON_ERROR),
                    'marketing_property_keys' => $item['marketingKeys'] === [] ? null : json_encode($item['marketingKeys'], JSON_THROW_ON_ERROR),
                    'created_at' => $nowIso,
                    'updated_at' => $nowIso,
                ];

                $projectionItems[] = [
                    'eventId' => $eventId,
                    'propertyId' => $property->id,
                    'ownerType' => $property->owner_type,
                    'ownerId' => $property->owner_id === null ? null : (string) $property->owner_id,
                    'occurredAt' => $item['occurredAt'],
                    'sessionStartedAt' => $sessionState['started_at'] ?? null,
                    'sessionDelta' => $sessionDelta,
                    'bouncedDelta' => $bouncedDelta,
                ];

                $createdEvents[] = [
                    'id' => $eventId,
                    'tracked_property_id' => $property->id,
                    'owner_type' => $property->owner_type,
                    'owner_id' => $property->owner_id === null ? null : (string) $property->owner_id,
                ];

                $outcomes[$row->id] = ['status' => 'processed', 'event_id' => $eventId, 'failure' => null];
            } catch (SignalConsentDenied) {
                $outcomes[$row->id] = ['status' => 'discarded', 'event_id' => null, 'failure' => 'consent_unavailable'];
            } catch (SignalRetentionExpired) {
                $outcomes[$row->id] = ['status' => 'discarded', 'event_id' => null, 'failure' => 'retention_expired'];
            } catch (InvalidArgumentException) {
                $outcomes[$row->id] = ['status' => 'quarantined', 'event_id' => null, 'failure' => 'invalid_event'];
            }
        }

        $this->flushDirtyIdentities($identityPool['by_id'], $dirtyIdentities, $nowIso);
        $this->flushDirtySessions($sessionPool['by_id'], $dirtySessions, $nowIso);

        if ($eventRows !== []) {
            (new SignalEvent)->getConnection()->table((new SignalEvent)->getTable())->insert($eventRows);
        }

        if ($projectionItems !== []) {
            $this->projectionWork->appendBatch($projectionItems);
        }
    }

    /**
     * @param  list<string>  $consentIds
     * @param  list<string>  $externalIds
     * @param  list<string>  $anonymousIds
     * @return array{by_id: array<string, array<string, mixed>>, by_external: array<string, array<string, string>>, by_anonymous: array<string, string>}
     */
    private function prefetchIdentities(TrackedProperty $property, array $consentIds, array $externalIds, array $anonymousIds): array
    {
        $pool = ['by_id' => [], 'by_external' => [], 'by_anonymous' => []];

        if ($consentIds === [] || ($externalIds === [] && $anonymousIds === [])) {
            return $pool;
        }

        $rows = CrossTenantQuery::identitiesForProperty($property)
            ->whereIn('consent_id', $consentIds)
            ->where(static function ($match) use ($externalIds, $anonymousIds): void {
                if ($externalIds !== []) {
                    $match->whereIn('external_id', $externalIds);
                }

                if ($anonymousIds !== []) {
                    if ($externalIds !== []) {
                        $match->orWhereIn('anonymous_id', $anonymousIds);
                    } else {
                        $match->whereIn('anonymous_id', $anonymousIds);
                    }

                    foreach ($anonymousIds as $identifier) {
                        $match->orWhereRaw('(anonymous_aliases IS NOT NULL AND anonymous_aliases @> CAST(? AS jsonb))', [json_encode([$identifier], JSON_THROW_ON_ERROR)]);
                    }
                }
            })
            ->orderBy('id')
            ->lockForUpdate()
            ->toBase()
            ->get([
                'id', 'consent_id', 'external_id', 'anonymous_id', 'anonymous_aliases',
                'email', 'traits', 'first_seen_at', 'last_seen_at', 'auth_user_type', 'auth_user_id',
            ]);

        foreach ($rows as $row) {
            $this->indexIdentityState($pool, $this->identityRowToState($row));
        }

        return $pool;
    }

    /** @return array<string, mixed> */
    private function identityRowToState(stdClass $row): array
    {
        $aliases = is_string($row->anonymous_aliases) ? json_decode($row->anonymous_aliases, true) : null;
        $traits = is_string($row->traits) ? json_decode($row->traits, true) : null;

        return [
            'id' => (string) $row->id,
            'consent_id' => $row->consent_id === null ? null : (string) $row->consent_id,
            'external_id' => $row->external_id === null ? null : (string) $row->external_id,
            'anonymous_id' => $row->anonymous_id === null ? null : (string) $row->anonymous_id,
            'anonymous_aliases' => is_array($aliases) ? array_values(array_filter($aliases, 'is_string')) : null,
            'email' => $row->email === null ? null : (string) $row->email,
            'traits' => is_array($traits) ? $traits : null,
            'first_seen_at' => $row->first_seen_at === null ? null : CarbonImmutable::parse((string) $row->first_seen_at)->utc(),
            'last_seen_at' => $row->last_seen_at === null ? null : CarbonImmutable::parse((string) $row->last_seen_at)->utc(),
            'auth_user_type' => $row->auth_user_type === null ? null : (string) $row->auth_user_type,
            'auth_user_id' => $row->auth_user_id === null ? null : (string) $row->auth_user_id,
        ];
    }

    /**
     * @param  array{by_id: array<string, array<string, mixed>>, by_external: array<string, array<string, string>>, by_anonymous: array<string, string>}  $pool
     * @param  array<string, mixed>  $state
     */
    private function indexIdentityState(array &$pool, array $state): void
    {
        $id = (string) $state['id'];
        $pool['by_id'][$id] = $state;
        $consentId = (string) $state['consent_id'];

        if (is_string($state['external_id'])) {
            $pool['by_external'][$state['external_id']][$consentId] = $id;
        }

        if (is_string($state['anonymous_id'])) {
            $pool['by_anonymous'][$consentId . "\0" . $state['anonymous_id']] = $id;
        }

        if (is_array($state['anonymous_aliases'])) {
            foreach ($state['anonymous_aliases'] as $alias) {
                $pool['by_anonymous'][$consentId . "\0" . $alias] = $id;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>|null  $traits
     * @param  array{by_id: array<string, array<string, mixed>>, by_external: array<string, array<string, string>>, by_anonymous: array<string, string>}  $pool
     * @param  array<string, array<string, true>>  $dirtyIdentities
     */
    private function resolveStagedIdentity(
        TrackedProperty $property,
        SignalConsent $grant,
        array $payload,
        ?array $traits,
        CarbonImmutable $seenAt,
        bool $linked,
        bool $marketing,
        CarbonImmutable $now,
        array &$pool,
        array &$dirtyIdentities,
        ?string $requiredIdentity,
    ): ?string {
        $externalId = is_string($payload['external_id'] ?? null) ? $payload['external_id'] : null;
        $anonymousId = is_string($payload['anonymous_id'] ?? null) ? $payload['anonymous_id'] : null;

        if ($externalId === null && $anonymousId === null) {
            return null;
        }

        $identityId = null;

        if ($externalId !== null) {
            CrossTenantQuery::assertExternalIdentityAvailable($property, $grant->id, $externalId);
            $claims = $pool['by_external'][$externalId] ?? [];
            $identityId = $claims[$grant->id] ?? null;

            if ($identityId === null && $claims !== []) {
                throw new SignalConsentDenied;
            }
        }

        if ($identityId === null && $anonymousId !== null) {
            $identityId = $pool['by_anonymous'][$grant->id . "\0" . $anonymousId] ?? null;
        }

        if ($requiredIdentity !== null && $identityId !== $requiredIdentity) {
            throw new SignalConsentDenied;
        }

        if ($identityId !== null) {
            $this->applyIdentityObservation($identityId, $property, $grant, $payload, $traits, $seenAt, $linked, $marketing, $pool, $dirtyIdentities);
            $this->indexIdentityState($pool, $pool['by_id'][$identityId]);

            return $identityId;
        }

        $resolvedTraits = $linked ? $traits : null;

        if ($resolvedTraits !== null && ! $marketing) {
            $resolvedTraits = PrepareSignalEvent::withoutMarketingTraits($resolvedTraits);
        }

        $newId = (string) Str::uuid7();
        $model = new SignalIdentity;
        $connection = $model->getConnection();
        $table = $connection->getQueryGrammar()->wrapTable($model->getTable());
        $seenIso = $seenAt->utc()->toIso8601String();
        $nowIso = $now->toIso8601String();

        $inserted = $connection->selectOne(
            "INSERT INTO {$table} (id, tracked_property_id, consent_id, owner_type, owner_id, external_id, anonymous_id, anonymous_aliases, email, traits, first_seen_at, last_seen_at, auth_user_type, auth_user_id, created_at, updated_at) "
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, NULL, ?, CAST(? AS jsonb), CAST(? AS timestamptz), CAST(? AS timestamptz), NULL, NULL, CAST(? AS timestamptz), CAST(? AS timestamptz)) '
            . 'ON CONFLICT DO NOTHING RETURNING id',
            [
                $newId,
                $property->id,
                $grant->id,
                $property->owner_type,
                $property->owner_id,
                $linked ? $externalId : null,
                $anonymousId,
                $linked ? ($payload['email'] ?? null) : null,
                $resolvedTraits === null ? null : json_encode($resolvedTraits, JSON_THROW_ON_ERROR),
                $seenIso,
                $seenIso,
                $nowIso,
                $nowIso,
            ],
        );

        if ($inserted !== null) {
            $this->indexIdentityState($pool, [
                'id' => $newId,
                'consent_id' => $grant->id,
                'external_id' => $linked ? $externalId : null,
                'anonymous_id' => $anonymousId,
                'anonymous_aliases' => null,
                'email' => $linked ? ($payload['email'] ?? null) : null,
                'traits' => $resolvedTraits,
                'first_seen_at' => $seenAt,
                'last_seen_at' => $seenAt,
                'auth_user_type' => null,
                'auth_user_id' => null,
            ]);

            return $newId;
        }

        $columns = [
            'id', 'consent_id', 'external_id', 'anonymous_id', 'anonymous_aliases',
            'email', 'traits', 'first_seen_at', 'last_seen_at', 'auth_user_type', 'auth_user_id',
        ];
        $query = CrossTenantQuery::identitiesForProperty($property)->where('consent_id', $grant->id);
        $winnerRow = null;

        if ($externalId !== null) {
            $winnerRow = (clone $query)->where('external_id', $externalId)->lockForUpdate()->toBase()->first($columns);
        }

        if ($winnerRow === null && $anonymousId !== null) {
            $winnerRow = (clone $query)->matchingAnonymousIds([$anonymousId])->lockForUpdate()->toBase()->first($columns);
        }

        if (! $winnerRow instanceof stdClass) {
            throw new SignalConsentDenied;
        }

        $winnerState = $this->identityRowToState($winnerRow);
        $winnerId = (string) $winnerState['id'];
        $this->indexIdentityState($pool, $winnerState);
        $this->applyIdentityObservation($winnerId, $property, $grant, $payload, $traits, $seenAt, $linked, $marketing, $pool, $dirtyIdentities);
        $this->indexIdentityState($pool, $pool['by_id'][$winnerId]);

        return $winnerId;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>|null  $traits
     * @param  array{by_id: array<string, array<string, mixed>>, by_external: array<string, array<string, string>>, by_anonymous: array<string, string>}  $pool
     * @param  array<string, array<string, true>>  $dirtyIdentities
     */
    private function applyIdentityObservation(
        string $identityId,
        TrackedProperty $property,
        SignalConsent $grant,
        array $payload,
        ?array $traits,
        CarbonImmutable $seenAt,
        bool $linked,
        bool $marketing,
        array &$pool,
        array &$dirtyIdentities,
    ): void {
        $state = $pool['by_id'][$identityId];

        if ($linked && $state['external_id'] !== null && isset($payload['external_id']) && $state['external_id'] !== $payload['external_id']) {
            throw new SignalConsentDenied;
        }

        /** @var list<string> $aliases */
        $aliases = is_array($state['anonymous_aliases']) ? $state['anonymous_aliases'] : [];
        $anonymousId = $payload['anonymous_id'] ?? null;

        if (is_string($anonymousId) && $state['anonymous_id'] !== $anonymousId) {
            $cachedOtherId = $pool['by_anonymous'][$grant->id . "\0" . $anonymousId] ?? null;

            if ($cachedOtherId !== null && $cachedOtherId !== $identityId) {
                throw new SignalConsentDenied;
            }

            if ($cachedOtherId === null) {
                $otherExists = CrossTenantQuery::identitiesForProperty($property)
                    ->where('consent_id', $grant->id)
                    ->matchingAnonymousIds([$anonymousId])
                    ->whereKeyNot($identityId)
                    ->exists();

                if ($otherExists) {
                    throw new SignalConsentDenied;
                }
            }

            if ($state['anonymous_id'] !== null && ! in_array($anonymousId, $aliases, true)) {
                if (! $linked || count($aliases) >= 32) {
                    throw new SignalConsentDenied;
                }

                $aliases[] = $anonymousId;
            }
        }

        $resolvedTraits = $linked ? ($traits ?? $state['traits']) : null;

        if ($resolvedTraits !== null && ! $marketing) {
            $resolvedTraits = PrepareSignalEvent::withoutMarketingTraits($resolvedTraits);
        }

        /** @var CarbonImmutable|null $currentFirst */
        $currentFirst = $state['first_seen_at'];
        /** @var CarbonImmutable|null $currentLast */
        $currentLast = $state['last_seen_at'];
        $firstSeenAt = $currentFirst === null || $seenAt->lessThan($currentFirst) ? $seenAt : $currentFirst;
        $lastSeenAt = $currentLast === null || $seenAt->greaterThan($currentLast) ? $seenAt : $currentLast;

        $this->setStateField($pool['by_id'][$identityId], $dirtyIdentities, $identityId, 'consent_id', $grant->id);
        $this->setStateField($pool['by_id'][$identityId], $dirtyIdentities, $identityId, 'email', $linked ? ($payload['email'] ?? $state['email']) : null);
        $this->setStateField($pool['by_id'][$identityId], $dirtyIdentities, $identityId, 'external_id', $linked ? ($payload['external_id'] ?? $state['external_id']) : null);
        $this->setStateField($pool['by_id'][$identityId], $dirtyIdentities, $identityId, 'anonymous_id', $state['anonymous_id'] ?? $anonymousId);
        $this->setStateField($pool['by_id'][$identityId], $dirtyIdentities, $identityId, 'anonymous_aliases', $linked && $aliases !== [] ? $aliases : null);
        $this->setStateField($pool['by_id'][$identityId], $dirtyIdentities, $identityId, 'traits', $resolvedTraits);
        $this->setStateField($pool['by_id'][$identityId], $dirtyIdentities, $identityId, 'first_seen_at', $firstSeenAt);
        $this->setStateField($pool['by_id'][$identityId], $dirtyIdentities, $identityId, 'last_seen_at', $lastSeenAt);
        $this->setStateField($pool['by_id'][$identityId], $dirtyIdentities, $identityId, 'auth_user_type', $linked ? $state['auth_user_type'] : null);
        $this->setStateField($pool['by_id'][$identityId], $dirtyIdentities, $identityId, 'auth_user_id', $linked ? $state['auth_user_id'] : null);
    }

    /**
     * @param  list<string>  $consentIds
     * @param  list<string>  $sessionIdentifiers
     * @return array{by_id: array<string, array<string, mixed>>, by_key: array<string, string>}
     */
    private function prefetchSessions(TrackedProperty $property, array $consentIds, array $sessionIdentifiers): array
    {
        $pool = ['by_id' => [], 'by_key' => []];

        if ($consentIds === [] || $sessionIdentifiers === []) {
            return $pool;
        }

        $rows = CrossTenantQuery::sessionsForProperty($property)
            ->whereIn('consent_id', $consentIds)
            ->whereIn('session_identifier', $sessionIdentifiers)
            ->orderBy('id')
            ->lockForUpdate()
            ->toBase()
            ->get([
                'id', 'consent_id', 'signal_identity_id', 'session_identifier', 'started_at', 'ended_at',
                'duration_milliseconds', 'active_duration_milliseconds', 'entry_path', 'exit_path',
                'country_code', 'country_source', 'device_type', 'device_brand', 'device_model',
                'browser', 'browser_version', 'os', 'os_version', 'referrer',
                'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term',
                'bounced_at', 'identified_as_bot_at',
            ]);

        foreach ($rows as $row) {
            $state = $this->sessionRowToState($row);
            $id = (string) $state['id'];
            $pool['by_id'][$id] = $state;
            $pool['by_key'][$state['consent_id'] . "\0" . $state['session_identifier']] = $id;
        }

        return $pool;
    }

    /** @return array<string, mixed> */
    private function sessionRowToState(stdClass $row): array
    {
        return [
            'id' => (string) $row->id,
            'consent_id' => $row->consent_id === null ? null : (string) $row->consent_id,
            'signal_identity_id' => $row->signal_identity_id === null ? null : (string) $row->signal_identity_id,
            'session_identifier' => $row->session_identifier === null ? null : (string) $row->session_identifier,
            'started_at' => CarbonImmutable::parse((string) $row->started_at)->utc(),
            'ended_at' => $row->ended_at === null ? null : CarbonImmutable::parse((string) $row->ended_at)->utc(),
            'duration_milliseconds' => (int) $row->duration_milliseconds,
            'active_duration_milliseconds' => (int) $row->active_duration_milliseconds,
            'entry_path' => $row->entry_path,
            'exit_path' => $row->exit_path,
            'country_code' => $row->country_code,
            'country_source' => $row->country_source,
            'device_type' => $row->device_type,
            'device_brand' => $row->device_brand,
            'device_model' => $row->device_model,
            'browser' => $row->browser,
            'browser_version' => $row->browser_version,
            'os' => $row->os,
            'os_version' => $row->os_version,
            'referrer' => $row->referrer,
            'utm_source' => $row->utm_source,
            'utm_medium' => $row->utm_medium,
            'utm_campaign' => $row->utm_campaign,
            'utm_content' => $row->utm_content,
            'utm_term' => $row->utm_term,
            'bounced_at' => $row->bounced_at === null ? null : CarbonImmutable::parse((string) $row->bounced_at)->utc(),
            'identified_as_bot_at' => $row->identified_as_bot_at === null ? null : CarbonImmutable::parse((string) $row->identified_as_bot_at)->utc(),
        ];
    }

    /**
     * @param  list<string>  $sessionIds
     * @return array<string, true>
     */
    private function prefetchSessionsWithPriorNonHeartbeat(TrackedProperty $property, array $sessionIds): array
    {
        if ($sessionIds === []) {
            return [];
        }

        $eventModel = new SignalEvent;
        $connection = $eventModel->getConnection();
        $eventTable = $connection->getQueryGrammar()->wrapTable($eventModel->getTable());
        $placeholders = implode(', ', array_fill(0, count($sessionIds), 'CAST(? AS uuid)'));

        $rows = $connection->select(
            "SELECT sid FROM unnest(ARRAY[{$placeholders}]::uuid[]) AS sid "
            . "WHERE EXISTS (SELECT 1 FROM {$eventTable} e WHERE e.signal_session_id = sid AND e.event_name <> 'custom.engagement.active')",
            $sessionIds,
        );

        $found = [];

        foreach ($rows as $row) {
            $found[(string) $row->sid] = true;
        }

        return $found;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array{by_id: array<string, array<string, mixed>>, by_key: array<string, string>}  $pool
     * @param  array<string, array<string, true>>  $dirtySessions
     * @return array{0: string, 1: bool}
     */
    private function resolveStagedSession(
        TrackedProperty $property,
        SignalConsent $grant,
        ?string $identityId,
        array $payload,
        string $sessionIdentifier,
        CarbonImmutable $occurredAt,
        string $eventCategory,
        int $activeDuration,
        bool $marketing,
        CarbonImmutable $now,
        array &$pool,
        array &$dirtySessions,
    ): array {
        $sanitized = $this->sanitizeSessionPayload($payload, $marketing);
        $isBot = is_bool($sanitized['is_bot'] ?? null) ? $sanitized['is_bot'] : false;
        $cacheKey = $grant->id . "\0" . $sessionIdentifier;
        $existingId = $pool['by_key'][$cacheKey] ?? null;

        if ($existingId !== null) {
            $this->fillStagedSession($existingId, $identityId, $sanitized, $isBot, $now, $pool, $dirtySessions);

            return [$existingId, false];
        }

        $startedAt = $this->parseTimestamp($sanitized['session_started_at'] ?? null) ?? $occurredAt;
        $durationMilliseconds = max(0, (int) $startedAt->diffInMilliseconds($occurredAt));
        $exitPath = $payload['path'] ?? ($sanitized['path'] ?? null);
        $initialEngaged = $activeDuration >= 10000 || $eventCategory === 'conversion';
        $bouncedAt = $initialEngaged ? null : $now;
        $countryCode = $this->normalizeCountryCode($sanitized['country_code'] ?? null);
        $countrySource = $countryCode === null ? null : 'payload';
        $newId = (string) Str::uuid7();
        $model = new SignalSession;
        $connection = $model->getConnection();
        $table = $connection->getQueryGrammar()->wrapTable($model->getTable());
        $nowIso = $now->toIso8601String();

        $inserted = $connection->selectOne(
            "INSERT INTO {$table} (id, tracked_property_id, consent_id, signal_identity_id, session_identifier, owner_type, owner_id, started_at, ended_at, duration_milliseconds, active_duration_milliseconds, entry_path, exit_path, country_code, country_source, device_type, device_brand, device_model, browser, browser_version, os, os_version, referrer, utm_source, utm_medium, utm_campaign, utm_content, utm_term, bounced_at, identified_as_bot_at, created_at, updated_at) "
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, CAST(? AS timestamptz), CAST(? AS timestamptz), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CAST(? AS timestamptz), CAST(? AS timestamptz), CAST(? AS timestamptz), CAST(? AS timestamptz)) '
            . 'ON CONFLICT DO NOTHING RETURNING id',
            [
                $newId,
                $property->id,
                $grant->id,
                $identityId,
                $sessionIdentifier,
                $property->owner_type,
                $property->owner_id,
                $startedAt->utc()->toIso8601String(),
                $occurredAt->utc()->toIso8601String(),
                $durationMilliseconds,
                $activeDuration,
                $sanitized['path'] ?? null,
                $exitPath,
                $countryCode,
                $countrySource,
                $sanitized['device_type'] ?? null,
                $sanitized['device_brand'] ?? null,
                $sanitized['device_model'] ?? null,
                $sanitized['browser'] ?? null,
                $sanitized['browser_version'] ?? null,
                $sanitized['os'] ?? null,
                $sanitized['os_version'] ?? null,
                $sanitized['referrer'] ?? null,
                $sanitized['utm_source'] ?? null,
                $sanitized['utm_medium'] ?? null,
                $sanitized['utm_campaign'] ?? null,
                $sanitized['utm_content'] ?? null,
                $sanitized['utm_term'] ?? null,
                $bouncedAt?->toIso8601String(),
                $isBot ? $nowIso : null,
                $nowIso,
                $nowIso,
            ],
        );

        if ($inserted !== null) {
            $pool['by_id'][$newId] = [
                'id' => $newId,
                'consent_id' => $grant->id,
                'signal_identity_id' => $identityId,
                'session_identifier' => $sessionIdentifier,
                'started_at' => $startedAt,
                'ended_at' => $occurredAt,
                'duration_milliseconds' => $durationMilliseconds,
                'active_duration_milliseconds' => $activeDuration,
                'entry_path' => $sanitized['path'] ?? null,
                'exit_path' => $exitPath,
                'country_code' => $countryCode,
                'country_source' => $countrySource,
                'device_type' => $sanitized['device_type'] ?? null,
                'device_brand' => $sanitized['device_brand'] ?? null,
                'device_model' => $sanitized['device_model'] ?? null,
                'browser' => $sanitized['browser'] ?? null,
                'browser_version' => $sanitized['browser_version'] ?? null,
                'os' => $sanitized['os'] ?? null,
                'os_version' => $sanitized['os_version'] ?? null,
                'referrer' => $sanitized['referrer'] ?? null,
                'utm_source' => $sanitized['utm_source'] ?? null,
                'utm_medium' => $sanitized['utm_medium'] ?? null,
                'utm_campaign' => $sanitized['utm_campaign'] ?? null,
                'utm_content' => $sanitized['utm_content'] ?? null,
                'utm_term' => $sanitized['utm_term'] ?? null,
                'bounced_at' => $bouncedAt,
                'identified_as_bot_at' => $isBot ? $now : null,
            ];
            $pool['by_key'][$cacheKey] = $newId;

            return [$newId, true];
        }

        $winnerRow = CrossTenantQuery::sessionQuery($property, $sessionIdentifier)
            ->where('consent_id', $grant->id)
            ->lockForUpdate()
            ->toBase()
            ->first([
                'id', 'consent_id', 'signal_identity_id', 'session_identifier', 'started_at', 'ended_at',
                'duration_milliseconds', 'active_duration_milliseconds', 'entry_path', 'exit_path',
                'country_code', 'country_source', 'device_type', 'device_brand', 'device_model',
                'browser', 'browser_version', 'os', 'os_version', 'referrer',
                'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term',
                'bounced_at', 'identified_as_bot_at',
            ]);

        if (! $winnerRow instanceof stdClass) {
            throw new SignalConsentDenied;
        }

        $winnerState = $this->sessionRowToState($winnerRow);
        $winnerId = (string) $winnerState['id'];
        $pool['by_id'][$winnerId] = $winnerState;
        $pool['by_key'][$cacheKey] = $winnerId;
        $this->fillStagedSession($winnerId, $identityId, $sanitized, $isBot, $now, $pool, $dirtySessions);

        return [$winnerId, false];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function sanitizeSessionPayload(array $payload, bool $marketing): array
    {
        $payload['path'] = isset($payload['path']) ? $this->privacy->safePath($payload['path']) : null;
        $payload['referrer'] = $marketing && isset($payload['referrer']) ? $this->privacy->safeUrl($payload['referrer']) : null;

        foreach (['utm_source' => 255, 'utm_medium' => 255, 'utm_campaign' => 255, 'utm_content' => 255, 'utm_term' => 255, 'device_type' => 255, 'device_brand' => 100, 'device_model' => 100, 'browser' => 255, 'browser_version' => 50, 'os' => 255, 'os_version' => 50] as $key => $max) {
            if (! isset($payload[$key])) {
                $payload[$key] = null;

                continue;
            }

            $value = $this->privacy->safeText($payload[$key]);
            $payload[$key] = $value !== null && ($marketing || ! str_starts_with($key, 'utm_')) ? mb_substr($value, 0, $max) : null;
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array{by_id: array<string, array<string, mixed>>, by_key: array<string, string>}  $pool
     * @param  array<string, array<string, true>>  $dirtySessions
     */
    private function fillStagedSession(
        string $sessionId,
        ?string $identityId,
        array $payload,
        bool $isBot,
        CarbonImmutable $now,
        array &$pool,
        array &$dirtySessions,
    ): void {
        $state = $pool['by_id'][$sessionId];

        if ($state['signal_identity_id'] !== null && $identityId !== null && $state['signal_identity_id'] !== $identityId) {
            throw new SignalConsentDenied;
        }

        $countryCode = $this->normalizeCountryCode($payload['country_code'] ?? null);
        $countrySource = $countryCode === null ? null : 'payload';

        $updates = [
            'signal_identity_id' => $identityId ?? $state['signal_identity_id'],
            'entry_path' => $state['entry_path'] ?? ($payload['path'] ?? null),
            'country_code' => $state['country_code'] ?? $countryCode,
            'country_source' => $state['country_source'] ?? $countrySource,
            'device_type' => $payload['device_type'] ?? $state['device_type'],
            'device_brand' => $payload['device_brand'] ?? $state['device_brand'],
            'device_model' => $payload['device_model'] ?? $state['device_model'],
            'browser' => $payload['browser'] ?? $state['browser'],
            'browser_version' => $payload['browser_version'] ?? $state['browser_version'],
            'os' => $payload['os'] ?? $state['os'],
            'os_version' => $payload['os_version'] ?? $state['os_version'],
            'identified_as_bot_at' => $isBot ? $now : null,
            'referrer' => $state['referrer'] ?? ($payload['referrer'] ?? null),
            'utm_source' => $payload['utm_source'] ?? $state['utm_source'],
            'utm_medium' => $payload['utm_medium'] ?? $state['utm_medium'],
            'utm_campaign' => $payload['utm_campaign'] ?? $state['utm_campaign'],
            'utm_content' => $payload['utm_content'] ?? $state['utm_content'],
            'utm_term' => $payload['utm_term'] ?? $state['utm_term'],
        ];

        foreach ($updates as $column => $value) {
            $this->setStateField($pool['by_id'][$sessionId], $dirtySessions, $sessionId, $column, $value);
        }
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, array<string, true>>  $dirtyMap
     */
    private function setStateField(array &$state, array &$dirtyMap, string $id, string $column, mixed $value): void
    {
        $current = $state[$column] ?? null;

        if ($current instanceof CarbonImmutable && $value instanceof CarbonImmutable) {
            if ($current->equalTo($value)) {
                return;
            }
        } elseif ($current === $value) {
            return;
        }

        $state[$column] = $value;
        $dirtyMap[$id][$column] = true;
    }

    /**
     * @param  array<string, array<string, mixed>>  $states
     * @param  array<string, array<string, true>>  $dirtyMap
     */
    private function flushDirtyIdentities(array $states, array $dirtyMap, string $nowIso): void
    {
        if ($dirtyMap === []) {
            return;
        }

        $model = new SignalIdentity;
        $connection = $model->getConnection();
        $table = $model->getTable();
        $columnTypes = [
            'consent_id' => 'uuid',
            'email' => 'text',
            'external_id' => 'text',
            'anonymous_id' => 'text',
            'anonymous_aliases' => 'jsonb',
            'traits' => 'jsonb',
            'first_seen_at' => 'timestamptz',
            'last_seen_at' => 'timestamptz',
            'auth_user_type' => 'text',
            'auth_user_id' => 'text',
            'updated_at' => 'timestamptz',
        ];
        $this->batchFlushStates($connection, $table, $states, $dirtyMap, $columnTypes, ['traits', 'anonymous_aliases'], $nowIso);
    }

    /**
     * @param  array<string, array<string, mixed>>  $states
     * @param  array<string, array<string, true>>  $dirtyMap
     */
    private function flushDirtySessions(array $states, array $dirtyMap, string $nowIso): void
    {
        if ($dirtyMap === []) {
            return;
        }

        $model = new SignalSession;
        $connection = $model->getConnection();
        $table = $model->getTable();
        $columnTypes = [
            'signal_identity_id' => 'uuid',
            'entry_path' => 'text',
            'exit_path' => 'text',
            'ended_at' => 'timestamptz',
            'duration_milliseconds' => 'bigint',
            'active_duration_milliseconds' => 'bigint',
            'country_code' => 'text',
            'country_source' => 'text',
            'device_type' => 'text',
            'device_brand' => 'text',
            'device_model' => 'text',
            'browser' => 'text',
            'browser_version' => 'text',
            'os' => 'text',
            'os_version' => 'text',
            'bounced_at' => 'timestamptz',
            'identified_as_bot_at' => 'timestamptz',
            'referrer' => 'text',
            'utm_source' => 'text',
            'utm_medium' => 'text',
            'utm_campaign' => 'text',
            'utm_content' => 'text',
            'utm_term' => 'text',
            'updated_at' => 'timestamptz',
        ];
        $this->batchFlushStates($connection, $table, $states, $dirtyMap, $columnTypes, [], $nowIso);
    }

    /**
     * @param  array<string, array<string, mixed>>  $states
     * @param  array<string, array<string, true>>  $dirtyMap
     * @param  array<string, string>  $columnTypes
     * @param  list<string>  $jsonFields
     */
    private function batchFlushStates(
        ConnectionInterface $connection,
        string $table,
        array $states,
        array $dirtyMap,
        array $columnTypes,
        array $jsonFields,
        string $nowIso,
    ): void {
        $dirtyColumns = [];

        foreach ($dirtyMap as $cols) {
            foreach (array_keys($cols) as $column) {
                $dirtyColumns[$column] = true;
            }
        }

        if ($dirtyColumns === []) {
            return;
        }

        if (count($dirtyMap) === 1) {
            $id = (string) array_key_first($dirtyMap);
            $state = $states[$id];
            $update = [];

            foreach (array_keys($dirtyMap[$id]) as $column) {
                $update[$column] = $this->serializeStateValue($state[$column] ?? null, in_array($column, $jsonFields, true));
            }

            $update['updated_at'] = $nowIso;
            $connection->table($table)->where('id', $id)->update($update);

            return;
        }

        $columns = array_values(array_intersect(array_keys($columnTypes), [...array_keys($dirtyColumns), 'updated_at']));
        $grammar = $connection->table($table)->getGrammar();
        $quotedTable = $grammar->wrapTable($table);
        $valueTuples = [];
        $bindings = [];

        foreach (array_keys($dirtyMap) as $id) {
            $state = $states[$id];
            $casts = ['CAST(? AS uuid)'];
            $bindings[] = $id;

            foreach ($columns as $column) {
                $type = $columnTypes[$column];
                $casts[] = "CAST(? AS {$type})";

                if ($column === 'updated_at') {
                    $bindings[] = $nowIso;

                    continue;
                }

                $bindings[] = $this->serializeStateValue($state[$column] ?? null, in_array($column, $jsonFields, true));
            }

            $valueTuples[] = '(' . implode(', ', $casts) . ')';
        }

        $setClauses = [];
        $valueColumns = ['id'];

        foreach ($columns as $column) {
            $wrapped = $grammar->wrap($column);
            $setClauses[] = "{$wrapped} = v.{$wrapped}";
            $valueColumns[] = $wrapped;
        }

        $connection->update(
            "UPDATE {$quotedTable} AS t SET " . implode(', ', $setClauses)
            . ' FROM (VALUES ' . implode(', ', $valueTuples) . ') AS v(' . implode(', ', $valueColumns) . ')'
            . ' WHERE t.id = v.id',
            $bindings,
        );
    }

    private function serializeStateValue(mixed $value, bool $jsonField): mixed
    {
        if ($value instanceof CarbonImmutable) {
            return $value->utc()->toIso8601String();
        }

        if ($jsonField && is_array($value)) {
            return json_encode($value, JSON_THROW_ON_ERROR);
        }

        return $value;
    }

    /** @param array<string, mixed> $payload */
    private function resolveSeenAt(array $payload, CarbonImmutable $observedAt): CarbonImmutable
    {
        return $this->parseTimestamp($payload['seen_at'] ?? null) ?? $observedAt;
    }

    private function parseTimestamp(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || mb_trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (InvalidFormatException) {
            return null;
        }
    }

    private function normalizeCountryCode(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $countryCode = mb_strtoupper($value);

        return preg_match('/\A[A-Z]{2}\z/', $countryCode) === 1 ? $countryCode : null;
    }

    private function finish(SignalInbox $row, string $status, ?string $eventId, ?string $failure): void
    {
        $row->update([
            'status' => $status, 'event_id' => $eventId, 'payload' => $status === 'quarantined' ? $row->payload : null,
            'failure_code' => $failure, 'processed_at' => CarbonImmutable::now(),
            'attempts' => $row->attempts + 1,
        ]);
    }

    /** @return 'retried'|'quarantined'|'skipped' */
    private function retry(SignalInbox $candidate): string
    {
        return $candidate->getConnection()->transaction(function () use ($candidate): string {
            $property = TrackedProperty::query()->forOwner()->whereKey($candidate->tracked_property_id)->sharedLock()->first();

            if ($property === null) {
                return 'skipped';
            }

            $row = SignalInbox::query()->forOwner()->whereKey($candidate->id)->where('status', 'pending')
                ->where('attempts', $candidate->attempts)->lock('FOR UPDATE SKIP LOCKED')->first();

            if ($row === null) {
                return 'skipped';
            }

            if ($row->attempts + 1 >= max(1, (int) config('signals.ingestion.batch.max_attempts', 8))) {
                $this->finish($row, 'quarantined', null, 'attempts_exhausted');

                return 'quarantined';
            }

            $row->update([
                'attempts' => $row->attempts + 1,
                'available_at' => CarbonImmutable::now()->addSeconds(min(3600, 2 ** min(11, $row->attempts + 1))),
                'failure_code' => 'processing_failed',
            ]);

            return 'retried';
        });
    }
}
