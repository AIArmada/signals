<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions;

use AIArmada\CommerceSupport\Support\IdentifierExpression;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Contracts\ResolvedPrivacyPolicy;
use AIArmada\Signals\Exceptions\CommerceSignalRecordingFailed;
use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Exceptions\SignalRetentionExpired;
use AIArmada\Signals\Features\Alerts\Api\AlertEventEvaluation;
use AIArmada\Signals\Features\Ingestion\Api\ConsentBasis;
use AIArmada\Signals\Features\Ingestion\Api\SignalPurpose;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Queries\CrossTenantQuery;
use AIArmada\Signals\Features\Ingestion\Queries\ReadSignalConsent;
use AIArmada\Signals\Features\Ingestion\Support\ConsentProof;
use AIArmada\Signals\Features\Ingestion\Support\HeatmapObservation;
use AIArmada\Signals\Features\Ingestion\Support\HttpRequestSessionMetadata;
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
    public function __construct(
        private PrepareSignalEvent $prepare,
        private SignalEventPropertyTypeInferrer $propertyTypeInferrer,
        private SignalPropertyFilter $privacy,
        private ReadSignalConsent $consent,
        private AlertEventEvaluation $alertEvaluation,
        private RecordProjectionWork $projectionWork,
        private HttpRequestSessionMetadata $sessionMetadata,
    ) {}

    /** @return array{processed: int, discarded: int, retried: int, quarantined: int, skipped: int} */
    public function run(int $limit = 1000, ?int $chunkSize = null, ?int $deadlineNs = null): array
    {
        $maxWorkerLimit = max(1, (int) config('signals.ingestion.batch.max_worker_limit', 10000));
        $limit = max(1, min($maxWorkerLimit, $limit));
        $effectiveChunkSize = max(16, min(256, $chunkSize ?? (int) config('signals.ingestion.batch.chunk_size', 128)));
        $counts = ['processed' => 0, 'discarded' => 0, 'retried' => 0, 'quarantined' => 0, 'skipped' => 0];
        /** @var array<string, list<string>> $excludedByProperty */
        $excludedByProperty = [];
        /** @var array<string, array<string, array{consent_id: string|null, anonymous_id: string}>> $excludedActorsByProperty */
        $excludedActorsByProperty = [];
        /** @var array<string, int> $skipPassesByProperty */
        $skipPassesByProperty = [];
        /** @var array<string, bool> $doneByProperty */
        $doneByProperty = [];

        foreach ($this->discoverDuePropertyIds() as $propertyId) {
            $excludedByProperty[$propertyId] = [];
            $excludedActorsByProperty[$propertyId] = [];
            $skipPassesByProperty[$propertyId] = 0;
            $doneByProperty[$propertyId] = false;
        }

        $remaining = $limit;

        while ($remaining > 0 && ($deadlineNs === null || hrtime(true) < $deadlineNs)) {
            $activeIds = array_keys(array_filter($doneByProperty, static fn (bool $done): bool => ! $done));

            if ($activeIds === []) {
                break;
            }

            $progress = false;

            foreach ($activeIds as $propertyId) {
                if ($remaining <= 0 || ($deadlineNs !== null && hrtime(true) >= $deadlineNs)) {
                    break;
                }

                $slice = min($effectiveChunkSize, max(1, (int) floor($remaining / count($activeIds))));
                ['results' => $results, 'contended_actors' => $contendedActors, 'exhausted' => $exhausted] = $this->processChunk(
                    $propertyId,
                    $slice,
                    $excludedByProperty[$propertyId],
                    $excludedActorsByProperty[$propertyId],
                );

                if ($results === []) {
                    $doneByProperty[$propertyId] = true;

                    continue;
                }

                $progress = true;
                $nonSkipped = 0;

                foreach ($results as $result) {
                    $counts[$result['status']]++;

                    if ($result['status'] === 'skipped') {
                        $excludedByProperty[$propertyId][] = $result['receipt_id'];
                    } else {
                        $nonSkipped++;

                        if ($result['status'] === 'retried') {
                            $excludedByProperty[$propertyId][] = $result['receipt_id'];
                        }
                    }
                }

                foreach ($contendedActors as $actorKey => $actor) {
                    $excludedActorsByProperty[$propertyId][$actorKey] = $actor;
                }

                $remaining -= $nonSkipped;

                if ($nonSkipped === 0) {
                    $skipPassesByProperty[$propertyId]++;

                    if ($skipPassesByProperty[$propertyId] >= 4) {
                        $doneByProperty[$propertyId] = true;
                    }
                }

                if ($exhausted && $contendedActors === []) {
                    $doneByProperty[$propertyId] = true;
                }
            }

            if (! $progress) {
                break;
            }
        }

        return $counts;
    }

    /** @return list<string> */
    private function discoverDuePropertyIds(): array
    {
        $propertyModel = new TrackedProperty;
        $inboxTable = (new SignalInbox)->getTable();
        $propertyTable = $propertyModel->getTable();
        $nowIso = CarbonImmutable::now()->utc()->toIso8601String();

        $ids = TrackedProperty::query()->forOwner()
            ->whereExists(static function ($query) use ($inboxTable, $propertyTable, $nowIso): void {
                $query->from($inboxTable)
                    ->whereColumn($inboxTable . '.tracked_property_id', $propertyTable . '.id')
                    ->whereRaw(new IdentifierExpression('%s IS NOT DISTINCT FROM %s', [$inboxTable . '.owner_type', $propertyTable . '.owner_type']))
                    ->whereRaw(new IdentifierExpression('%s IS NOT DISTINCT FROM %s', [$inboxTable . '.owner_id', $propertyTable . '.owner_id']))
                    ->where($inboxTable . '.status', 'pending')
                    ->where($inboxTable . '.available_at', '<=', $nowIso);
            })
            ->orderBy('id')
            ->pluck('id');

        return array_values($ids->map(static fn (mixed $id): string => (string) $id)->all());
    }

    public function requeue(string $receiptId): int
    {
        $candidate = SignalInbox::query()->forOwner()->whereKey($receiptId)->where('status', 'quarantined')->first();

        if ($candidate === null) {
            return 0;
        }

        return $candidate->getConnection()->transaction(function () use ($candidate): int {
            $property = TrackedProperty::query()->forOwner()->whereKey($candidate->tracked_property_id)->sharedLock()->firstOrFail();
            $consentValid = true;
            $hasProof = $candidate->consent_id !== null && $candidate->consent_revision !== null && $candidate->consent_basis === ConsentBasis::Consent->value;
            $isConsentless = $candidate->consent_id === null
                && $candidate->consent_revision === null
                && in_array($candidate->consent_basis, [ConsentBasis::Anonymous->value, ConsentBasis::Exempt->value], true);

            if (! $hasProof && ! $isConsentless) {
                $consentValid = false;
            } else {
                try {
                    $proof = $hasProof ? new ConsentProof((string) $candidate->consent_id, (string) $candidate->consent_revision) : null;
                    $this->consent->lock($property, [], proof: $proof);
                } catch (SignalConsentDenied) {
                    $consentValid = false;
                }
            }

            $row = SignalInbox::query()->forOwner()->whereKey($candidate->id)->where('status', 'quarantined')->lockForUpdate()->first();

            if ($row === null || $row->payload === null) {
                return 0;
            }

            if (! $consentValid) {
                $this->finish($row, 'discarded', null, 'consent_unavailable');

                return 0;
            }

            $row->update(['status' => 'pending', 'attempts' => 0, 'available_at' => CarbonImmutable::now(), 'processed_at' => null, 'failure_code' => null]);

            return 1;
        });
    }

    /**
     * @param  list<string>  $excluded
     * @param  array<string, array{consent_id: string|null, anonymous_id: string}>  $excludedActors
     * @return array{results: list<array{status: 'processed'|'discarded'|'quarantined'|'skipped'|'retried', receipt_id: string}>, contended_actors: array<string, array{consent_id: string|null, anonymous_id: string}>, exhausted: bool}
     */
    private function processChunk(string $propertyId, int $limit, array $excluded, array $excludedActors, ?string $onlyReceiptId = null): array
    {
        $candidate = null;
        $claimedIds = [];
        /** @var list<array{id: string, tracked_property_id: string, owner_type: string|null, owner_id: string|null}> $createdEvents */
        $createdEvents = [];

        try {
            $outcome = (new SignalInbox)->getConnection()->transaction(function () use ($propertyId, $limit, $excluded, $excludedActors, $onlyReceiptId, &$candidate, &$claimedIds, &$createdEvents): array {
                $candidate = null;
                $claimedIds = [];
                $createdEvents = [];
                $property = TrackedProperty::query()->forOwner()->whereKey($propertyId)->sharedLock()->first();

                if ($property === null) {
                    return ['results' => [], 'contended_actors' => [], 'exhausted' => true];
                }

                $query = SignalInbox::query()->forOwner()->where('tracked_property_id', $propertyId)->where('status', 'pending')
                    ->where('available_at', '<=', CarbonImmutable::now());

                if ($onlyReceiptId !== null) {
                    $query->where('id', $onlyReceiptId);
                }

                if ($excluded !== []) {
                    $query->whereNotIn('id', $excluded);
                }

                if ($excludedActors !== []) {
                    $nullConsentAnonIds = [];
                    $consentedActors = [];

                    foreach ($excludedActors as $actor) {
                        if ($actor['consent_id'] === null) {
                            $nullConsentAnonIds[] = $actor['anonymous_id'];
                        } else {
                            $consentedActors[] = $actor;
                        }
                    }

                    if ($nullConsentAnonIds !== []) {
                        $placeholders = implode(', ', array_fill(0, count($nullConsentAnonIds), 'CAST(? AS text)'));
                        $query->whereRaw(
                            "(payload->>'anonymous_id' IS NULL OR NOT (consent_id IS NULL AND payload->>'anonymous_id' IN ({$placeholders})))",
                            $nullConsentAnonIds,
                        );
                    }

                    if ($consentedActors !== []) {
                        $pairs = [];
                        $pairBindings = [];

                        foreach ($consentedActors as $actor) {
                            $pairs[] = '(CAST(? AS uuid), CAST(? AS text))';
                            $pairBindings[] = $actor['consent_id'];
                            $pairBindings[] = $actor['anonymous_id'];
                        }

                        $query->whereRaw(
                            "(payload->>'anonymous_id' IS NULL OR consent_id IS NULL OR (consent_id, payload->>'anonymous_id') NOT IN (" . implode(', ', $pairs) . '))',
                            $pairBindings,
                        );
                    }
                }

                $candidateWindow = min(256, max($limit * 4, 64));

                /** @var Collection<int, SignalInbox> $candidates */
                $candidates = $query->orderBy('available_at')->orderBy('id')->limit($candidateWindow)->get(['id', 'consent_id', 'consent_basis', 'consent_revision']);

                if ($candidates->isEmpty()) {
                    return ['results' => [], 'contended_actors' => [], 'exhausted' => true];
                }

                /** @var array<string, ConsentProof|null> $proofs */
                $proofs = [];
                /** @var list<string> $invalidProofIds */
                $invalidProofIds = [];

                foreach ($candidates as $candidateRow) {
                    if ($candidateRow->consent_id === null
                        && $candidateRow->consent_revision === null
                        && in_array($candidateRow->consent_basis, [ConsentBasis::Anonymous->value, ConsentBasis::Exempt->value], true)) {
                        $proofs[$candidateRow->id] = null;
                    } elseif ($candidateRow->consent_id !== null
                        && $candidateRow->consent_revision !== null
                        && $candidateRow->consent_basis === ConsentBasis::Consent->value) {
                        $proofs[$candidateRow->id] = new ConsentProof($candidateRow->consent_id, $candidateRow->consent_revision);
                    } else {
                        $invalidProofIds[] = (string) $candidateRow->id;
                    }
                }

                if (! $property->is_active) {
                    $resolved = ['valid' => [], 'bases' => [], 'deferred' => [], 'discardable' => [...array_keys($proofs), ...$invalidProofIds]];
                } else {
                    $resolved = $this->consent->resolveLockedProofBatch($property, $proofs);

                    if ($invalidProofIds !== []) {
                        $resolved['discardable'] = [...$resolved['discardable'], ...$invalidProofIds];
                    }
                }

                $skippedResults = [];

                foreach ($resolved['deferred'] as $receiptId) {
                    $skippedResults[] = ['status' => 'skipped', 'receipt_id' => $receiptId];
                }

                $validSet = array_flip(array_keys($resolved['valid']));
                $discardableSet = array_flip($resolved['discardable']);
                $eligibleIds = [];

                foreach ($candidates as $candidateRow) {
                    $candidateId = (string) $candidateRow->id;

                    if (isset($validSet[$candidateId]) || isset($discardableSet[$candidateId])) {
                        $eligibleIds[] = $candidateId;
                    }
                }

                /** @var Collection<int, SignalInbox> $rows */
                $rows = new Collection;

                if ($eligibleIds !== []) {
                    $rows = SignalInbox::query()->forOwner()->where('tracked_property_id', $propertyId)->where('status', 'pending')
                        ->where('available_at', '<=', CarbonImmutable::now())
                        ->whereIn('id', $eligibleIds)
                        ->orderBy('available_at')->orderBy('id')->limit($limit)->lock('FOR UPDATE SKIP LOCKED')->get();
                }

                $claimedIds = array_map(static fn (mixed $id): string => (string) $id, $rows->modelKeys());
                $claimedSet = array_flip($claimedIds);

                if ($rows->count() < $limit) {
                    foreach ($eligibleIds as $receiptId) {
                        if (! isset($claimedSet[$receiptId])) {
                            $skippedResults[] = ['status' => 'skipped', 'receipt_id' => $receiptId];
                        }
                    }
                } else {
                    $lastClaimed = $rows->last();

                    foreach ($eligibleIds as $receiptId) {
                        if ($lastClaimed !== null && $receiptId === (string) $lastClaimed->id) {
                            break;
                        }

                        if (! isset($claimedSet[$receiptId])) {
                            $skippedResults[] = ['status' => 'skipped', 'receipt_id' => $receiptId];
                        }
                    }
                }

                $exhausted = $candidates->count() < $candidateWindow && $rows->count() < $limit;

                if ($rows->isEmpty()) {
                    return ['results' => $skippedResults, 'contended_actors' => [], 'exhausted' => $exhausted];
                }

                $grants = array_intersect_key($resolved['valid'], array_flip($claimedIds));
                $bases = array_intersect_key($resolved['bases'], array_flip($claimedIds));
                $owner = OwnerContext::fromTypeAndId($property->owner_type, $property->owner_id);

                /** @var array{results: list<array{status: 'processed'|'discarded'|'quarantined'|'skipped'|'retried', receipt_id: string}>, contended_actors: array<string, array{consent_id: string|null, anonymous_id: string}>} $batchOutcome */
                $batchOutcome = OwnerContext::withOwner($owner, function () use ($property, $grants, $bases, $rows, &$candidate, &$claimedIds, &$createdEvents): array {
                    return LockedSignalContext::runLockedBatch(
                        $property,
                        $grants,
                        function (array $contexts) use ($property, $rows, &$candidate, &$claimedIds, &$createdEvents): array {
                            return $this->processBatchWithContexts($property, $rows, $contexts, $candidate, $claimedIds, $createdEvents);
                        },
                        $bases,
                    );
                });

                return [
                    'results' => [...$skippedResults, ...$batchOutcome['results']],
                    'contended_actors' => $batchOutcome['contended_actors'],
                    'exhausted' => $exhausted,
                ];
            }, 3);
        } catch (Throwable $exception) {
            if (count($claimedIds) > 1) {
                $results = [];

                foreach ($claimedIds as $claimedId) {
                    $single = $this->processChunk($propertyId, 1, [], [], $claimedId);
                    $results = [...$results, ...$single['results']];
                }

                return ['results' => $results, 'contended_actors' => [], 'exhausted' => false];
            }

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
     * @param  array<int, string>  $claimedIds
     * @param  list<array{id: string, tracked_property_id: string, owner_type: string|null, owner_id: string|null}>  $createdEvents
     * @return array{results: list<array{status: 'processed'|'discarded'|'quarantined'|'skipped'|'retried', receipt_id: string}>, contended_actors: array<string, array{consent_id: string|null, anonymous_id: string}>}
     */
    private function processBatchWithContexts(
        TrackedProperty $property,
        Collection $rows,
        array $contexts,
        ?SignalInbox &$candidate,
        array &$claimedIds,
        array &$createdEvents,
    ): array {
        $claimedIds = array_map(static fn (mixed $id): string => (string) $id, $rows->modelKeys());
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
        $externalItems = [];
        $externalMap = [];
        $externalIndexByRow = [];

        foreach ($rows as $row) {
            $idx = $eventKeyIndexByRow[$row->id];

            if (! ($eventLockResults[$idx] ?? false)) {
                $outcomes[$row->id] = ['status' => 'skipped', 'event_id' => null, 'failure' => null];

                continue;
            }

            $context = $contexts[$row->id] ?? null;

            if ($context !== null) {
                $context->recordEventLock($property, $row->ingestion_source, $row->idempotency_key);
                $payload = $payloadsByRow[$row->id] ?? null;

                if ($payload !== null && $row->owner_type === $property->owner_type && $row->owner_id === $property->owner_id) {
                    $externalId = SignalIdentifier::normalize($payload['external_id'] ?? null);

                    if ($externalId !== null) {
                        if (! isset($externalMap[$externalId])) {
                            $externalMap[$externalId] = count($externalItems);
                            $externalItems[] = $externalId;
                        }

                        $externalIndexByRow[$row->id] = $externalMap[$externalId];
                    }
                }
            }

            $eventLockedRows[$row->id] = $row;
        }

        $externalLockResults = $externalItems === [] ? [] : CrossTenantQuery::tryLockExternalIdentities($property, $externalItems);

        /** @var array<string, SignalInbox> $externalLockedRows */
        $externalLockedRows = [];

        foreach ($eventLockedRows as $row) {
            if (isset($externalIndexByRow[$row->id]) && ! ($externalLockResults[$externalIndexByRow[$row->id]] ?? false)) {
                $outcomes[$row->id] = ['status' => 'skipped', 'event_id' => null, 'failure' => null];

                continue;
            }

            $externalLockedRows[$row->id] = $row;
        }

        $anonItems = [];
        $anonMap = [];
        $anonIndexByRow = [];

        foreach ($externalLockedRows as $row) {
            $context = $contexts[$row->id] ?? null;

            if ($context !== null) {
                $anonymousId = $payloadsByRow[$row->id]['anonymous_id'] ?? null;

                if (is_string($anonymousId)) {
                    $anonKey = ($context->consentId() ?? '') . "\0" . $anonymousId;

                    if (! isset($anonMap[$anonKey])) {
                        $anonMap[$anonKey] = count($anonItems);
                        $anonItems[] = ['consent_id' => $context->consentId(), 'anonymous_id' => $anonymousId];
                    }

                    $anonIndexByRow[$row->id] = $anonMap[$anonKey];
                }
            }
        }

        $anonLockResults = $anonItems === [] ? [] : CrossTenantQuery::tryLockAnonymousIdentities($property, $anonItems);
        $contendedActors = [];
        /** @var list<SignalInbox> $readyRows */
        $readyRows = [];

        foreach ($externalLockedRows as $row) {
            if (isset($anonIndexByRow[$row->id])) {
                $anonIdx = $anonIndexByRow[$row->id];

                if (! ($anonLockResults[$anonIdx] ?? false)) {
                    $outcomes[$row->id] = ['status' => 'skipped', 'event_id' => null, 'failure' => null];
                    $actor = $anonItems[$anonIdx];
                    $contendedActors[($actor['consent_id'] ?? '') . "\0" . $actor['anonymous_id']] = $actor;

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
        $results = [];
        $valueTuples = [];
        $bindings = [];

        foreach ($rows as $row) {
            $outcome = $outcomes[$row->id];
            $results[] = ['status' => $outcome['status'], 'receipt_id' => $row->id];

            if ($outcome['status'] === 'skipped') {
                continue;
            }

            $candidate ??= clone $row;
            $valueTuples[] = '(CAST(? AS uuid), CAST(? AS text), CAST(? AS uuid), CAST(? AS text), CAST(? AS timestamptz), CAST(? AS int), CAST(? AS timestamptz), CAST(? AS boolean))';
            $bindings[] = $row->id;
            $bindings[] = $outcome['status'];
            $bindings[] = $outcome['event_id'];
            $bindings[] = $outcome['failure'];
            $bindings[] = $nowIso;
            $bindings[] = $row->attempts + 1;
            $bindings[] = $nowIso;
            $bindings[] = $outcome['status'] !== 'quarantined';
        }

        if ($valueTuples !== []) {
            $connection->update(
                "update {$quotedInboxTable} as t set \"status\" = v.status, \"event_id\" = v.event_id, \"failure_code\" = v.failure_code, \"processed_at\" = v.processed_at, \"attempts\" = v.attempts, \"updated_at\" = v.updated_at, \"payload\" = case when v.clear_payload then null else t.payload end from (values "
                . implode(', ', $valueTuples)
                . ') as v(id, status, event_id, failure_code, processed_at, attempts, updated_at, clear_payload) where t.id = v.id',
                $bindings,
            );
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
        $policy = $this->consent->policy((string) $property->id);
        /** @var list<array{row: SignalInbox, spatial: bool, grant: SignalConsent|null, consentBasis: ConsentBasis, eventBasis: ConsentBasis, payload: array<string, mixed>, ingestionSource: string, sourceEventId: ?string, idempotencyKey: ?string, occurredAt: CarbonImmutable, properties: array<string, mixed>|null, propertyTypes: array<string, mixed>|null, marketingKeys: list<string>, marketing: bool, linked: bool, revenueMinor: int, refundedMinor: int, activeDuration: int, currency: string, seenAt: CarbonImmutable, traits: array<string, mixed>|null, sessionIdentifier: ?string}> $staged */
        $staged = [];
        $neededConsentIds = [];
        $includeNullConsent = false;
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

                if ($row->consent_id === null
                    && $row->consent_revision === null
                    && in_array($row->consent_basis, [ConsentBasis::Anonymous->value, ConsentBasis::Exempt->value], true)) {
                    $proof = null;
                } elseif ($row->consent_id !== null
                    && $row->consent_revision !== null
                    && $row->consent_basis === ConsentBasis::Consent->value) {
                    $proof = new ConsentProof($row->consent_id, $row->consent_revision);
                } else {
                    throw new SignalConsentDenied;
                }

                $grant = $this->consent->grantFromContext($context, $property, $prepared['payload'], $proof);
                $grantId = $grant?->id;
                $consentBasis = $context->consentBasis();

                $idempotencyKey = $prepared['idempotencyKey'];
                $ingestionSource = $prepared['ingestionSource'];

                if ($idempotencyKey !== null) {
                    $existing = $existingEvents[$ingestionSource . "\0" . $idempotencyKey] ?? null;

                    if ($existing instanceof SignalEvent) {
                        if ($existing->consent_id !== $grantId) {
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
                $restricted = $this->prepare->restrict($prepared['payload'], $grant, $ingestionSource, $acceptedKeys, $now, $policy, $lockedProperty);
                $spatial = HeatmapObservation::isExperienceEvent((string) ($restricted['event_name'] ?? ''));
                $eventBasis = $spatial
                    ? $this->consent->evaluatePurpose($policy, SignalPurpose::ExperienceRecording, $grant, $now)
                    : $consentBasis;

                if ($eventBasis === null) {
                    throw new SignalConsentDenied;
                }

                $properties = is_array($restricted['properties'] ?? null) ? $restricted['properties'] : null;
                $properties = $properties === [] ? null : $properties;
                $propertyTypes = $this->propertyTypeInferrer->infer($properties);
                $marketingKeys = $spatial ? [] : $this->prepare->marketingKeys((string) $restricted['event_name'], $properties ?? [], $acceptedKeys);
                $marketing = $spatial ? false : $this->consent->evaluatePurpose($policy, SignalPurpose::Marketing, $grant, $now) !== null;
                $linked = $spatial ? false : $this->consent->evaluatePurpose($policy, SignalPurpose::IdentityLinkage, $grant, $now) !== null;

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

                if ($grantId === null) {
                    $includeNullConsent = true;
                } else {
                    $neededConsentIds[$grantId] = true;
                }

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
                    'spatial' => $spatial,
                    'grant' => $grant,
                    'consentBasis' => $consentBasis,
                    'eventBasis' => $eventBasis,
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
        $anonymousIds = array_map('strval', array_keys($neededAnonymousIds));
        $externalClaims = CrossTenantQuery::externalIdentityClaims($property, $externalIds);
        $identityPool = $this->prefetchIdentities($property, $consentIds, $includeNullConsent, $externalIds, $anonymousIds, $policy);
        $sessionClaims = [];

        foreach ($staged as $item) {
            if ($item['sessionIdentifier'] !== null) {
                $sessionClaims[] = ['consent_id' => $item['grant']?->id, 'session_identifier' => $item['sessionIdentifier']];
            }
        }

        CrossTenantQuery::lockSessionIdentities($property, $sessionClaims);
        $sessionPool = $this->prefetchSessions($property, $consentIds, $includeNullConsent, array_map('strval', array_keys($neededSessionIds)));
        $sessionsWithStagedNonHeartbeat = [];

        foreach ($staged as $item) {
            if ($item['spatial'] || $item['sessionIdentifier'] === null || ($item['payload']['event_name'] ?? null) === 'custom.engagement.active') {
                continue;
            }

            $consentKey = $item['grant'] === null ? '' : $item['grant']->id;
            $sessionId = $sessionPool['by_key'][$consentKey . "\0" . $item['sessionIdentifier']] ?? null;

            if ($sessionId !== null) {
                $sessionsWithStagedNonHeartbeat[$sessionId] = true;
            }
        }

        $bouncedSessionIds = [];

        foreach ($sessionPool['by_id'] as $sessionId => $sessionState) {
            if ($sessionState['bounced_at'] !== null && isset($sessionsWithStagedNonHeartbeat[$sessionId])) {
                $bouncedSessionIds[] = $sessionId;
            }
        }

        $sessionsWithPriorNonHeartbeat = $this->prefetchSessionsWithPriorNonHeartbeat($property, $bouncedSessionIds);

        /** @var array<string, array<string, true>> $dirtyIdentities */
        $dirtyIdentities = [];
        /** @var array<string, array<string, true>> $dirtySessions */
        $dirtySessions = [];
        /** @var array<string, true> $coldIdentities */
        $coldIdentities = [];
        /** @var array<string, true> $coldSessions */
        $coldSessions = [];
        /** @var array<string, array{payload: array<string, mixed>, is_bot: bool, identity_id: string|null}> $coldSessionMeta */
        $coldSessionMeta = [];
        /** @var array<string, string|null> $identityIdByRow */
        $identityIdByRow = [];
        /** @var array<string, string|null> $sessionIdByRow */
        $sessionIdByRow = [];
        $eventRows = [];
        $projectionItems = [];
        $orderedStaged = [
            ...array_values(array_filter($staged, static fn (array $item): bool => ! $item['spatial'])),
            ...array_values(array_filter($staged, static fn (array $item): bool => $item['spatial'])),
        ];

        foreach ($orderedStaged as $item) {
            $row = $item['row'];
            $grant = $item['grant'];
            $payload = $item['payload'];
            $spatial = $item['spatial'];

            try {
                $consentKey = $grant === null ? '' : $grant->id;
                $eventId = (string) Str::uuid7();
                $eventName = (string) $payload['event_name'];
                $eventCategory = (string) ($payload['event_category'] ?? 'custom');
                $sessionId = null;
                $sessionState = null;
                $sessionCreatedNow = false;
                $sessionWasBounced = false;
                $sessionDelta = 0;
                $bouncedDelta = 0;

                if ($spatial) {
                    $anonymousId = SignalIdentifier::normalize($payload['anonymous_id'] ?? null);
                    $identityId = $anonymousId === null
                        ? null
                        : ($identityPool['by_anonymous'][$consentKey . "\0" . $anonymousId] ?? null);
                    $sessionId = $item['sessionIdentifier'] === null
                        ? null
                        : ($sessionPool['by_key'][$consentKey . "\0" . $item['sessionIdentifier']] ?? null);
                    $sessionIdentity = $sessionId === null ? null : ($sessionPool['by_id'][$sessionId]['signal_identity_id'] ?? null);

                    if (is_string($sessionIdentity) && $sessionIdentity !== '') {
                        if ($identityId !== null && $identityId !== $sessionIdentity) {
                            throw new SignalConsentDenied;
                        }

                        $identityId ??= $sessionIdentity;
                    }

                    $identityIdByRow[$row->id] = $identityId;
                    if ($sessionId !== null) {
                        $sessionIdByRow[$row->id] = $sessionId;
                    }
                    $sessionState = $sessionId === null ? null : $sessionPool['by_id'][$sessionId];
                } else {
                    $existingSession = $item['sessionIdentifier'] === null ? null : ($sessionPool['by_key'][$consentKey . "\0" . $item['sessionIdentifier']] ?? null);
                    $requiredIdentity = $existingSession === null ? null : ($sessionPool['by_id'][$existingSession]['signal_identity_id'] ?? null);
                    $identityId = $this->resolveStagedIdentity(
                        $property,
                        $grant,
                        $item['consentBasis'],
                        $payload,
                        $item['traits'],
                        $item['seenAt'],
                        $item['linked'],
                        $item['marketing'],
                        $now,
                        $identityPool,
                        $externalClaims,
                        $coldIdentities,
                        $dirtyIdentities,
                        is_string($requiredIdentity) ? $requiredIdentity : null,
                    );
                    $identityIdByRow[$row->id] = $identityId;

                    if ($item['sessionIdentifier'] !== null) {
                        [$sessionId, $sessionCreatedNow] = $this->resolveStagedSession(
                            $property,
                            $grant,
                            $item['consentBasis'],
                            $identityId,
                            $payload,
                            $item['sessionIdentifier'],
                            $item['occurredAt'],
                            $eventCategory,
                            $item['activeDuration'],
                            $item['marketing'],
                            $now,
                            $sessionPool,
                            $coldSessions,
                            $coldSessionMeta,
                            $dirtySessions,
                        );
                        $sessionIdByRow[$row->id] = $sessionId;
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
                }

                $eventRows[] = [
                    'id' => $eventId,
                    'tracked_property_id' => $property->id,
                    'consent_id' => $grant?->id,
                    'consent_basis' => $item['eventBasis']->value,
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
                    'active_duration_milliseconds' => $spatial ? 0 : $item['activeDuration'],
                    'currency' => $item['currency'],
                    'properties' => $item['properties'] === null ? null : json_encode($item['properties'], JSON_THROW_ON_ERROR),
                    'property_types' => $item['propertyTypes'] === null ? null : json_encode($item['propertyTypes'], JSON_THROW_ON_ERROR),
                    'marketing_property_keys' => $item['marketingKeys'] === [] ? null : json_encode($item['marketingKeys'], JSON_THROW_ON_ERROR),
                    'created_at' => $nowIso,
                    'updated_at' => $nowIso,
                ];

                if ($spatial) {
                    $projectionItems[] = null;
                } else {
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
                }

                $outcomes[$row->id] = ['status' => 'processed', 'event_id' => $eventId, 'failure' => null];
            } catch (SignalConsentDenied) {
                $outcomes[$row->id] = ['status' => 'discarded', 'event_id' => null, 'failure' => 'consent_unavailable'];
            } catch (SignalRetentionExpired) {
                $outcomes[$row->id] = ['status' => 'discarded', 'event_id' => null, 'failure' => 'retention_expired'];
            } catch (InvalidArgumentException) {
                $outcomes[$row->id] = ['status' => 'quarantined', 'event_id' => null, 'failure' => 'invalid_event'];
            }
        }

        $this->flushColdIdentities($property, $identityPool, $coldIdentities, $coldSessionMeta, $sessionPool, $staged, $identityIdByRow, $eventRows, $dirtyIdentities, $now);
        $this->flushColdSessions($property, $sessionPool, $coldSessions, $coldSessionMeta, $staged, $sessionIdByRow, $eventRows, $projectionItems, $dirtySessions, $now);
        $this->flushDirtyIdentities($identityPool['by_id'], $dirtyIdentities, $nowIso);
        $this->flushDirtySessions($sessionPool['by_id'], $dirtySessions, $nowIso);

        if ($eventRows !== []) {
            (new SignalEvent)->getConnection()->table((new SignalEvent)->getTable())->insert($eventRows);
        }

        $projectionItems = array_values(array_filter($projectionItems, static fn (?array $item): bool => $item !== null));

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
    private function prefetchIdentities(
        TrackedProperty $property,
        array $consentIds,
        bool $includeNullConsent,
        array $externalIds,
        array $anonymousIds,
        ResolvedPrivacyPolicy $policy,
    ): array {
        $pool = ['by_id' => [], 'by_external' => [], 'by_anonymous' => []];

        if (($consentIds === [] && ! $includeNullConsent) || ($externalIds === [] && $anonymousIds === [])) {
            return $pool;
        }

        $skipAliasProbe = $policy->isHardDisabled(SignalPurpose::IdentityLinkage);
        $aliasValues = $skipAliasProbe
            ? []
            : array_values(array_unique(array_filter(
                $anonymousIds,
                static fn (string $id): bool => $id !== '',
            )));
        $aliasArrayLiteral = $aliasValues === [] ? null : $this->postgresTextArrayLiteral($aliasValues);

        $rows = CrossTenantQuery::identitiesForProperty($property)
            ->where(static function ($consentMatch) use ($consentIds, $includeNullConsent): void {
                if ($consentIds !== []) {
                    $consentMatch->whereIn('consent_id', $consentIds);

                    if ($includeNullConsent) {
                        $consentMatch->orWhereNull('consent_id');
                    }
                } else {
                    $consentMatch->whereNull('consent_id');
                }
            })
            ->where(static function ($match) use ($externalIds, $anonymousIds, $aliasArrayLiteral): void {
                if ($externalIds !== []) {
                    $match->whereIn('external_id', $externalIds);
                }

                if ($anonymousIds !== []) {
                    if ($externalIds !== []) {
                        $match->orWhereIn('anonymous_id', $anonymousIds);
                    } else {
                        $match->whereIn('anonymous_id', $anonymousIds);
                    }

                    if ($aliasArrayLiteral !== null) {
                        $match->orWhereRaw('(anonymous_aliases IS NOT NULL AND anonymous_aliases ??| CAST(? AS text[]))', [$aliasArrayLiteral]);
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

    /** @param list<string> $values */
    private function postgresTextArrayLiteral(array $values): string
    {
        $escaped = array_map(
            static fn (string $value): string => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"',
            $values,
        );

        return '{' . implode(',', $escaped) . '}';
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
        $consentKey = $state['consent_id'] === null ? '' : (string) $state['consent_id'];

        if (is_string($state['external_id'])) {
            $pool['by_external'][$state['external_id']][$consentKey] = $id;
        }

        if (is_string($state['anonymous_id'])) {
            $pool['by_anonymous'][$consentKey . "\0" . $state['anonymous_id']] = $id;
        }

        if (is_array($state['anonymous_aliases'])) {
            foreach ($state['anonymous_aliases'] as $alias) {
                $pool['by_anonymous'][$consentKey . "\0" . $alias] = $id;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>|null  $traits
     * @param  array{by_id: array<string, array<string, mixed>>, by_external: array<string, array<string, string>>, by_anonymous: array<string, string>}  $pool
     * @param  array<string, array<string, true>>  $externalClaims
     * @param  array<string, true>  $coldIdentities
     * @param  array<string, array<string, true>>  $dirtyIdentities
     */
    private function resolveStagedIdentity(
        TrackedProperty $property,
        ?SignalConsent $grant,
        ConsentBasis $consentBasis,
        array $payload,
        ?array $traits,
        CarbonImmutable $seenAt,
        bool $linked,
        bool $marketing,
        CarbonImmutable $now,
        array &$pool,
        array $externalClaims,
        array &$coldIdentities,
        array &$dirtyIdentities,
        ?string $requiredIdentity,
    ): ?string {
        $externalId = is_string($payload['external_id'] ?? null) ? $payload['external_id'] : null;
        $anonymousId = is_string($payload['anonymous_id'] ?? null) ? $payload['anonymous_id'] : null;

        if ($externalId === null && $anonymousId === null) {
            return null;
        }

        $grantId = $grant?->id;
        $consentKey = $grantId ?? '';
        $identityId = null;

        if ($externalId !== null) {
            $claims = $externalClaims[$externalId] ?? [];
            $hasOwnClaim = isset($claims[$consentKey]);
            $hasOtherClaim = false;

            foreach (array_keys($claims) as $claimant) {
                if ($claimant !== $consentKey) {
                    $hasOtherClaim = true;

                    break;
                }
            }

            if ($hasOtherClaim && ! $hasOwnClaim) {
                throw new SignalConsentDenied;
            }

            $poolClaims = $pool['by_external'][$externalId] ?? [];
            $identityId = $poolClaims[$consentKey] ?? null;

            if ($identityId === null && $poolClaims !== []) {
                throw new SignalConsentDenied;
            }
        }

        if ($identityId === null && $anonymousId !== null) {
            $identityId = $pool['by_anonymous'][$consentKey . "\0" . $anonymousId] ?? null;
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

        $this->indexIdentityState($pool, [
            'id' => $newId,
            'consent_id' => $grantId,
            'consent_basis' => $consentBasis->value,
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
        $coldIdentities[$newId] = true;

        return $newId;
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
        ?SignalConsent $grant,
        array $payload,
        ?array $traits,
        CarbonImmutable $seenAt,
        bool $linked,
        bool $marketing,
        array &$pool,
        array &$dirtyIdentities,
    ): void {
        $state = $pool['by_id'][$identityId];
        $grantId = $grant?->id;
        $consentKey = $grantId ?? '';

        if ($linked && $state['external_id'] !== null && isset($payload['external_id']) && $state['external_id'] !== $payload['external_id']) {
            throw new SignalConsentDenied;
        }

        /** @var list<string> $aliases */
        $aliases = is_array($state['anonymous_aliases']) ? $state['anonymous_aliases'] : [];
        $anonymousId = $payload['anonymous_id'] ?? null;

        if (is_string($anonymousId) && $state['anonymous_id'] !== $anonymousId) {
            $cachedOtherId = $pool['by_anonymous'][$consentKey . "\0" . $anonymousId] ?? null;

            if ($cachedOtherId !== null && $cachedOtherId !== $identityId) {
                throw new SignalConsentDenied;
            }

            if ($cachedOtherId === null) {
                $otherExists = CrossTenantQuery::whereConsent(CrossTenantQuery::identitiesForProperty($property), $grantId)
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

        $this->setStateField($pool['by_id'][$identityId], $dirtyIdentities, $identityId, 'consent_id', $grantId);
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
    private function prefetchSessions(TrackedProperty $property, array $consentIds, bool $includeNullConsent, array $sessionIdentifiers): array
    {
        $pool = ['by_id' => [], 'by_key' => []];

        if (($consentIds === [] && ! $includeNullConsent) || $sessionIdentifiers === []) {
            return $pool;
        }

        $rows = CrossTenantQuery::sessionsForProperty($property)
            ->where(static function ($consentMatch) use ($consentIds, $includeNullConsent): void {
                if ($consentIds !== []) {
                    $consentMatch->whereIn('consent_id', $consentIds);

                    if ($includeNullConsent) {
                        $consentMatch->orWhereNull('consent_id');
                    }
                } else {
                    $consentMatch->whereNull('consent_id');
                }
            })
            ->whereIn('session_identifier', $sessionIdentifiers)
            ->orderBy('id')
            ->lockForUpdate()
            ->toBase()
            ->get([
                'id', 'consent_id', 'signal_identity_id', 'session_identifier', 'started_at', 'ended_at',
                'duration_milliseconds', 'active_duration_milliseconds', 'entry_path', 'exit_path',
                'country_code', 'country_source', 'device_type', 'device_brand', 'device_model',
                'browser', 'browser_version', 'os', 'os_version', 'ip_address', 'referrer',
                'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term',
                'bounced_at', 'identified_as_bot_at',
            ]);

        foreach ($rows as $row) {
            $state = $this->sessionRowToState($row);
            $id = (string) $state['id'];
            $consentKey = $state['consent_id'] === null ? '' : (string) $state['consent_id'];
            $pool['by_id'][$id] = $state;
            $pool['by_key'][$consentKey . "\0" . $state['session_identifier']] = $id;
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
            'ip_address' => $row->ip_address,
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
     * @param  array<string, true>  $coldSessions
     * @param  array<string, array{payload: array<string, mixed>, is_bot: bool, identity_id: string|null}>  $coldSessionMeta
     * @param  array<string, array<string, true>>  $dirtySessions
     * @return array{0: string, 1: bool}
     */
    private function resolveStagedSession(
        TrackedProperty $property,
        ?SignalConsent $grant,
        ConsentBasis $consentBasis,
        ?string $identityId,
        array $payload,
        string $sessionIdentifier,
        CarbonImmutable $occurredAt,
        string $eventCategory,
        int $activeDuration,
        bool $marketing,
        CarbonImmutable $now,
        array &$pool,
        array &$coldSessions,
        array &$coldSessionMeta,
        array &$dirtySessions,
    ): array {
        $sanitized = $this->sanitizeSessionPayload($payload, $marketing);
        $isBot = is_bool($sanitized['is_bot'] ?? null) ? $sanitized['is_bot'] : false;
        $grantId = $grant?->id;
        $cacheKey = ($grantId ?? '') . "\0" . $sessionIdentifier;
        $existingId = $pool['by_key'][$cacheKey] ?? null;

        if ($existingId !== null) {
            $this->fillStagedSession($existingId, (string) $property->id, $identityId, $sanitized, $isBot, $now, $pool, $dirtySessions);

            return [$existingId, false];
        }

        $startedAt = $this->parseTimestamp($sanitized['session_started_at'] ?? null) ?? $occurredAt;
        $durationMilliseconds = max(0, (int) $startedAt->diffInMilliseconds($occurredAt));
        $exitPath = $payload['path'] ?? ($sanitized['path'] ?? null);
        $initialEngaged = $activeDuration >= 10000 || $eventCategory === 'conversion';
        $bouncedAt = $initialEngaged ? null : $now;
        $countryCode = $this->sessionMetadata->normalizeCountryCode($sanitized['country_code'] ?? null);
        $countrySource = $countryCode === null
            ? null
            : ($this->sessionMetadata->normalizeCountrySource($sanitized['country_source'] ?? null) ?? 'payload');
        $ipAddress = $this->sessionMetadata->normalizePayloadIpAddress($sanitized['ip_address'] ?? null, (string) $property->id);
        $newId = (string) Str::uuid7();

        $pool['by_id'][$newId] = [
            'id' => $newId,
            'consent_id' => $grantId,
            'consent_basis' => $consentBasis->value,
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
            'ip_address' => $ipAddress,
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
        $coldSessions[$newId] = true;
        $coldSessionMeta[$newId] = ['payload' => $sanitized, 'is_bot' => $isBot, 'identity_id' => $identityId];

        return [$newId, true];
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
        string $propertyId,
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

        $countryCode = $this->sessionMetadata->normalizeCountryCode($payload['country_code'] ?? null);
        $countrySource = $countryCode === null
            ? null
            : ($this->sessionMetadata->normalizeCountrySource($payload['country_source'] ?? null) ?? 'payload');
        $ipAddress = $this->sessionMetadata->normalizePayloadIpAddress($payload['ip_address'] ?? null, $propertyId);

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
            'ip_address' => $state['ip_address'] ?? $ipAddress,
            'identified_as_bot_at' => $isBot ? ($state['identified_as_bot_at'] ?? $now) : null,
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
     * @param  array{by_id: array<string, array<string, mixed>>, by_external: array<string, array<string, string>>, by_anonymous: array<string, string>}  $identityPool
     * @param  array<string, true>  $coldIdentities
     * @param  array<string, array{payload: array<string, mixed>, is_bot: bool, identity_id: string|null}>  $coldSessionMeta
     * @param  array{by_id: array<string, array<string, mixed>>, by_key: array<string, string>}  $sessionPool
     * @param  list<array<string, mixed>>  $staged
     * @param  array<string, string|null>  $identityIdByRow
     * @param  list<array<string, mixed>>  $eventRows
     * @param  array<string, array<string, true>>  $dirtyIdentities
     */
    private function flushColdIdentities(
        TrackedProperty $property,
        array &$identityPool,
        array $coldIdentities,
        array &$coldSessionMeta,
        array &$sessionPool,
        array $staged,
        array $identityIdByRow,
        array &$eventRows,
        array &$dirtyIdentities,
        CarbonImmutable $now,
    ): void {
        if ($coldIdentities === []) {
            return;
        }

        $model = new SignalIdentity;
        $connection = $model->getConnection();
        $table = $connection->getQueryGrammar()->wrapTable($model->getTable());
        $nowIso = $now->toIso8601String();
        $tuples = [];
        $bindings = [];

        foreach (array_keys($coldIdentities) as $coldId) {
            $state = $identityPool['by_id'][$coldId];
            $tuples[] = '(CAST(? AS uuid), CAST(? AS uuid), CAST(? AS uuid), CAST(? AS text), CAST(? AS text), CAST(? AS uuid), CAST(? AS text), CAST(? AS text), CAST(? AS jsonb), CAST(? AS text), CAST(? AS jsonb), CAST(? AS timestamptz), CAST(? AS timestamptz), CAST(? AS text), CAST(? AS text), CAST(? AS timestamptz), CAST(? AS timestamptz))';
            $bindings[] = $coldId;
            $bindings[] = $property->id;
            $bindings[] = $state['consent_id'] ?? null;
            $bindings[] = $state['consent_basis'] ?? (($state['consent_id'] ?? null) !== null ? ConsentBasis::Consent->value : ConsentBasis::Anonymous->value);
            $bindings[] = $property->owner_type;
            $bindings[] = $property->owner_id;
            $bindings[] = $state['external_id'] ?? null;
            $bindings[] = $state['anonymous_id'] ?? null;
            $bindings[] = is_array($state['anonymous_aliases'] ?? null) ? json_encode($state['anonymous_aliases'], JSON_THROW_ON_ERROR) : null;
            $bindings[] = $state['email'] ?? null;
            $bindings[] = is_array($state['traits'] ?? null) ? json_encode($state['traits'], JSON_THROW_ON_ERROR) : null;
            $bindings[] = $state['first_seen_at'] instanceof CarbonImmutable ? $state['first_seen_at']->utc()->toIso8601String() : null;
            $bindings[] = $state['last_seen_at'] instanceof CarbonImmutable ? $state['last_seen_at']->utc()->toIso8601String() : null;
            $bindings[] = $state['auth_user_type'] ?? null;
            $bindings[] = $state['auth_user_id'] ?? null;
            $bindings[] = $nowIso;
            $bindings[] = $nowIso;
        }

        $insertedRows = $connection->select(
            "INSERT INTO {$table} (id, tracked_property_id, consent_id, consent_basis, owner_type, owner_id, external_id, anonymous_id, anonymous_aliases, email, traits, first_seen_at, last_seen_at, auth_user_type, auth_user_id, created_at, updated_at) VALUES "
            . implode(', ', $tuples)
            . ' ON CONFLICT DO NOTHING RETURNING id',
            $bindings,
        );
        $insertedIds = [];

        foreach ($insertedRows as $insertedRow) {
            $insertedIds[(string) $insertedRow->id] = true;
        }

        foreach (array_keys($coldIdentities) as $coldId) {
            if (isset($insertedIds[$coldId])) {
                continue;
            }

            $item = null;

            foreach ($staged as $candidateItem) {
                if ($candidateItem['spatial'] ?? false) {
                    continue;
                }

                $candidateRow = $candidateItem['row'] ?? null;

                if ($candidateRow instanceof SignalInbox && ($identityIdByRow[(string) $candidateRow->id] ?? null) === $coldId) {
                    $item = $candidateItem;

                    break;
                }
            }

            if ($item === null || ! is_array($item['payload'] ?? null)) {
                throw new SignalConsentDenied;
            }

            $grant = $item['grant'] ?? null;
            $grantId = $grant instanceof SignalConsent ? $grant->id : null;
            $externalId = is_string($item['payload']['external_id'] ?? null) ? $item['payload']['external_id'] : null;
            $anonymousId = is_string($item['payload']['anonymous_id'] ?? null) ? $item['payload']['anonymous_id'] : null;
            $columns = [
                'id', 'consent_id', 'external_id', 'anonymous_id', 'anonymous_aliases',
                'email', 'traits', 'first_seen_at', 'last_seen_at', 'auth_user_type', 'auth_user_id',
            ];
            $query = CrossTenantQuery::whereConsent(CrossTenantQuery::identitiesForProperty($property), $grantId);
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
            unset($identityPool['by_id'][$coldId]);
            $this->indexIdentityState($identityPool, $winnerState);

            foreach ($staged as $candidateItem) {
                if ($candidateItem['spatial'] ?? false) {
                    continue;
                }

                $candidateRow = $candidateItem['row'] ?? null;

                if (! $candidateRow instanceof SignalInbox
                    || ($identityIdByRow[(string) $candidateRow->id] ?? null) !== $coldId
                    || ! is_array($candidateItem['payload'] ?? null)) {
                    continue;
                }

                $candidateGrant = $candidateItem['grant'] ?? null;

                $this->applyIdentityObservation(
                    $winnerId,
                    $property,
                    $candidateGrant instanceof SignalConsent ? $candidateGrant : null,
                    $candidateItem['payload'],
                    is_array($candidateItem['traits'] ?? null) ? $candidateItem['traits'] : null,
                    $candidateItem['seenAt'] instanceof CarbonImmutable ? $candidateItem['seenAt'] : $now,
                    (bool) ($candidateItem['linked'] ?? false),
                    (bool) ($candidateItem['marketing'] ?? false),
                    $identityPool,
                    $dirtyIdentities,
                );
                $this->indexIdentityState($identityPool, $identityPool['by_id'][$winnerId]);
            }

            foreach ($eventRows as &$eventRow) {
                if (($eventRow['signal_identity_id'] ?? null) === $coldId) {
                    $eventRow['signal_identity_id'] = $winnerId;
                }
            }

            unset($eventRow);

            foreach ($sessionPool['by_id'] as &$sessionState) {
                if (($sessionState['signal_identity_id'] ?? null) === $coldId) {
                    $sessionState['signal_identity_id'] = $winnerId;
                }
            }

            unset($sessionState);

            foreach ($coldSessionMeta as &$sessionMeta) {
                if (($sessionMeta['identity_id'] ?? null) === $coldId) {
                    $sessionMeta['identity_id'] = $winnerId;
                }
            }

            unset($sessionMeta);
        }
    }

    /**
     * @param  array{by_id: array<string, array<string, mixed>>, by_key: array<string, string>}  $sessionPool
     * @param  array<string, true>  $coldSessions
     * @param  array<string, array{payload: array<string, mixed>, is_bot: bool, identity_id: string|null}>  $coldSessionMeta
     * @param  list<array<string, mixed>>  $staged
     * @param  array<string, string|null>  $sessionIdByRow
     * @param  list<array<string, mixed>>  $eventRows
     * @param  list<array{eventId: string, propertyId: string, ownerType: string|null, ownerId: string|null, occurredAt: CarbonImmutable, sessionStartedAt: CarbonImmutable|null, sessionDelta: int, bouncedDelta: int}|null>  $projectionItems
     * @param  array<string, array<string, true>>  $dirtySessions
     */
    private function flushColdSessions(
        TrackedProperty $property,
        array &$sessionPool,
        array $coldSessions,
        array $coldSessionMeta,
        array $staged,
        array $sessionIdByRow,
        array &$eventRows,
        array &$projectionItems,
        array &$dirtySessions,
        CarbonImmutable $now,
    ): void {
        if ($coldSessions === []) {
            return;
        }

        $model = new SignalSession;
        $connection = $model->getConnection();
        $table = $connection->getQueryGrammar()->wrapTable($model->getTable());
        $nowIso = $now->toIso8601String();
        $tuples = [];
        $bindings = [];
        $timestamp = static fn (mixed $value): ?string => $value instanceof CarbonImmutable ? $value->utc()->toIso8601String() : null;

        foreach (array_keys($coldSessions) as $coldId) {
            $state = $sessionPool['by_id'][$coldId];
            $tuples[] = '(CAST(? AS uuid), CAST(? AS uuid), CAST(? AS uuid), CAST(? AS text), CAST(? AS uuid), CAST(? AS text), CAST(? AS text), CAST(? AS uuid), CAST(? AS timestamptz), CAST(? AS timestamptz), CAST(? AS int), CAST(? AS int), CAST(? AS text), CAST(? AS text), CAST(? AS text), CAST(? AS text), CAST(? AS text), CAST(? AS text), CAST(? AS text), CAST(? AS text), CAST(? AS text), CAST(? AS text), CAST(? AS text), CAST(? AS text), CAST(? AS text), CAST(? AS text), CAST(? AS text), CAST(? AS text), CAST(? AS text), CAST(? AS text), CAST(? AS timestamptz), CAST(? AS timestamptz), CAST(? AS timestamptz), CAST(? AS timestamptz))';
            $bindings[] = $coldId;
            $bindings[] = $property->id;
            $bindings[] = $state['consent_id'] ?? null;
            $bindings[] = $state['consent_basis'] ?? (($state['consent_id'] ?? null) !== null ? ConsentBasis::Consent->value : ConsentBasis::Anonymous->value);
            $bindings[] = $state['signal_identity_id'] ?? null;
            $bindings[] = $state['session_identifier'] ?? null;
            $bindings[] = $property->owner_type;
            $bindings[] = $property->owner_id;
            $bindings[] = $timestamp($state['started_at'] ?? null);
            $bindings[] = $timestamp($state['ended_at'] ?? null);
            $bindings[] = (int) ($state['duration_milliseconds'] ?? 0);
            $bindings[] = (int) ($state['active_duration_milliseconds'] ?? 0);
            $bindings[] = $state['entry_path'] ?? null;
            $bindings[] = $state['exit_path'] ?? null;
            $bindings[] = $state['country_code'] ?? null;
            $bindings[] = $state['country_source'] ?? null;
            $bindings[] = $state['device_type'] ?? null;
            $bindings[] = $state['device_brand'] ?? null;
            $bindings[] = $state['device_model'] ?? null;
            $bindings[] = $state['browser'] ?? null;
            $bindings[] = $state['browser_version'] ?? null;
            $bindings[] = $state['os'] ?? null;
            $bindings[] = $state['os_version'] ?? null;
            $bindings[] = $state['ip_address'] ?? null;
            $bindings[] = $state['referrer'] ?? null;
            $bindings[] = $state['utm_source'] ?? null;
            $bindings[] = $state['utm_medium'] ?? null;
            $bindings[] = $state['utm_campaign'] ?? null;
            $bindings[] = $state['utm_content'] ?? null;
            $bindings[] = $state['utm_term'] ?? null;
            $bindings[] = $timestamp($state['bounced_at'] ?? null);
            $bindings[] = $timestamp($state['identified_as_bot_at'] ?? null);
            $bindings[] = $nowIso;
            $bindings[] = $nowIso;
        }

        $insertedRows = $connection->select(
            "INSERT INTO {$table} (id, tracked_property_id, consent_id, consent_basis, signal_identity_id, session_identifier, owner_type, owner_id, started_at, ended_at, duration_milliseconds, active_duration_milliseconds, entry_path, exit_path, country_code, country_source, device_type, device_brand, device_model, browser, browser_version, os, os_version, ip_address, referrer, utm_source, utm_medium, utm_campaign, utm_content, utm_term, bounced_at, identified_as_bot_at, created_at, updated_at) VALUES "
            . implode(', ', $tuples)
            . ' ON CONFLICT DO NOTHING RETURNING id',
            $bindings,
        );
        $insertedIds = [];

        foreach ($insertedRows as $insertedRow) {
            $insertedIds[(string) $insertedRow->id] = true;
        }

        foreach (array_keys($coldSessions) as $coldId) {
            if (isset($insertedIds[$coldId])) {
                continue;
            }

            $provisional = $sessionPool['by_id'][$coldId];
            $matched = false;
            $grant = null;

            foreach ($staged as $candidateItem) {
                if ($candidateItem['spatial'] ?? false) {
                    continue;
                }

                $candidateRow = $candidateItem['row'] ?? null;

                if ($candidateRow instanceof SignalInbox
                    && ($sessionIdByRow[(string) $candidateRow->id] ?? null) === $coldId) {
                    $candidateGrant = $candidateItem['grant'] ?? null;
                    $grant = $candidateGrant instanceof SignalConsent ? $candidateGrant : null;
                    $matched = true;

                    break;
                }
            }

            $sessionIdentifier = is_string($provisional['session_identifier'] ?? null) ? $provisional['session_identifier'] : null;

            if (! $matched || $sessionIdentifier === null) {
                throw new SignalConsentDenied;
            }

            $grantId = $grant?->id;
            $winnerRow = CrossTenantQuery::whereConsent(CrossTenantQuery::sessionQuery($property, $sessionIdentifier), $grantId)
                ->lockForUpdate()
                ->toBase()
                ->first([
                    'id', 'consent_id', 'signal_identity_id', 'session_identifier', 'started_at', 'ended_at',
                    'duration_milliseconds', 'active_duration_milliseconds', 'entry_path', 'exit_path',
                    'country_code', 'country_source', 'device_type', 'device_brand', 'device_model',
                    'browser', 'browser_version', 'os', 'os_version', 'ip_address', 'referrer',
                    'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term',
                    'bounced_at', 'identified_as_bot_at',
                ]);

            if (! $winnerRow instanceof stdClass) {
                throw new SignalConsentDenied;
            }

            $winnerState = $this->sessionRowToState($winnerRow);
            $winnerId = (string) $winnerState['id'];
            $cacheKey = ($grantId ?? '') . "\0" . $sessionIdentifier;
            unset($sessionPool['by_id'][$coldId]);
            $sessionPool['by_id'][$winnerId] = $winnerState;
            $sessionPool['by_key'][$cacheKey] = $winnerId;
            $meta = $coldSessionMeta[$coldId] ?? ['payload' => [], 'is_bot' => false, 'identity_id' => null];
            $this->fillStagedSession($winnerId, (string) $property->id, $meta['identity_id'], $meta['payload'], $meta['is_bot'], $now, $sessionPool, $dirtySessions);

            foreach ($eventRows as $index => &$eventRow) {
                if (($eventRow['signal_session_id'] ?? null) === $coldId) {
                    $eventRow['signal_session_id'] = $winnerId;

                    if (isset($projectionItems[$index])) {
                        $projectionItems[$index]['sessionDelta'] = 0;
                        $projectionItems[$index]['bouncedDelta'] = 0;
                    }
                }
            }

            unset($eventRow);
        }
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
            'ip_address' => 'text',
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

            if ($candidate->consent_id !== null && CrossTenantQuery::lockConsentsForShareSkipLocked($property, [$candidate->consent_id])->isEmpty()) {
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
