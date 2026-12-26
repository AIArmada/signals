<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Actions;

use AIArmada\CommerceSupport\Contracts\OwnerScopeIdentifiable;
use AIArmada\CommerceSupport\Persistence\OwnerFilesystem;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerReference;
use AIArmada\Signals\Authorization\SignalPermission;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Ingestion\Api\ReportDatasetRead;
use AIArmada\Signals\Features\Reporting\Api\ReportConfiguration;
use AIArmada\Signals\Features\Reporting\Models\SavedSignalReport;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExport;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExportArtifact;
use AIArmada\Signals\Features\Reporting\Support\ReportExportArtifactStatus;
use AIArmada\Signals\Features\Reporting\Support\ReportRequester;
use AIArmada\Signals\Support\AnalyticsExport;
use AIArmada\Signals\Support\ReportStatementTimeout;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final readonly class ProcessReportExports
{
    private const STALE_WRITER_GRACE_SECONDS = 60;

    public function __construct(private ReportDatasetRead $datasets, private ReportConfiguration $configuration) {}

    /** @return array{ready: int, retry: int, failed: int, expired: int} */
    public function run(int $limit = 10): array
    {
        OwnerContext::assertResolvedOrExplicitGlobal(OwnerContext::resolve(), 'Report export processing requires an owner context.');
        $limit = max(1, min(20, $limit));
        $connection = (new SignalReportExport)->getConnection();

        if ($connection->transactionLevel() > 0 || $connection->getPdo()->inTransaction()) {
            return ['ready' => 0, 'retry' => 0, 'failed' => 0, 'expired' => 0];
        }

        $counts = ['ready' => 0, 'retry' => 0, 'failed' => 0, 'expired' => 0];
        $counts['expired'] = $this->cleanupExpired();

        for ($i = 0; $i < $limit; $i++) {
            if ($this->isInTransaction()) {
                break;
            }

            $claim = $connection->transaction(fn (): ?array => $this->claim(), attempts: 3);

            if ($claim === null) {
                break;
            }

            if ($claim['outcome'] === 'failed') {
                $counts['failed']++;

                continue;
            }

            $recordId = $claim['id'];
            $claimToken = $claim['token'];
            $attempts = $claim['attempts'];
            $claimOwnerType = $claim['owner_type'];
            $claimOwnerId = $claim['owner_id'];
            $relativePath = 'signals/exports/' . $recordId . '/' . $claimToken . '.enc';
            $outcome = null;
            $writeAttempted = false;

            try {
                $record = SignalReportExport::query()->forOwner()->whereKey($recordId)
                    ->firstOrFail(['id', 'owner_type', 'owner_id', 'requester_type', 'requester_id', 'tracked_property_id', 'query_specification', 'format', 'status', 'claim_token', 'expires_at', 'invalidated_at']);
                $requester = ReportRequester::resolve($record->requester_type, $record->requester_id);

                if ($requester === null || ! Gate::forUser($requester)->allows(SignalPermission::ReportView) || ! Gate::forUser($requester)->allows(SignalPermission::ReportExport)) {
                    throw new AuthorizationException('Requester authorization unavailable.');
                }

                $result = ReportStatementTimeout::run($connection, fn (): array => $this->queryResult($record), 30_000);

                if ($result['truncated']) {
                    throw new InvalidArgumentException('The report exceeds the export group limit.');
                }

                $recordOwner = OwnerReference::fromTypeAndId($record->owner_type, $record->owner_id);
                $written = $this->writeEncrypted($recordOwner, $record, $claimToken, $relativePath, $result, $writeAttempted);

                if ($written !== null) {
                    [$rowCount, $bytes] = $written;
                    $published = $this->publishClaim($recordId, $claimToken, $relativePath, $rowCount, $bytes, $record->owner_type ?? $claimOwnerType, $record->owner_id ?? $claimOwnerId);
                    $outcome = $published ? 'ready' : null;
                }
            } catch (AuthorizationException) {
                $outcome = $this->failClaimUnlessInTransaction($recordId, $claimToken, ['status' => 'failed', 'failure_code' => 'scope_or_permission_unavailable'], $relativePath, $claimOwnerType, $claimOwnerId, $writeAttempted, 'failed');

                if ($outcome === 'break') {
                    break;
                }
            } catch (InvalidArgumentException | ModelNotFoundException) {
                $outcome = $this->failClaimUnlessInTransaction($recordId, $claimToken, ['status' => 'failed', 'failure_code' => 'invalid_or_oversize_report'], $relativePath, $claimOwnerType, $claimOwnerId, $writeAttempted, 'failed');

                if ($outcome === 'break') {
                    break;
                }
            } catch (Throwable) {
                $terminal = $attempts >= 3;
                $outcome = $this->failClaimUnlessInTransaction($recordId, $claimToken, [
                    'status' => $terminal ? 'failed' : 'pending',
                    'failure_code' => 'generation_failed',
                    'available_at' => CarbonImmutable::now()->addSeconds(60 * $attempts),
                ], $relativePath, $claimOwnerType, $claimOwnerId, $writeAttempted, $terminal ? 'failed' : 'retry');

                if ($outcome === 'break') {
                    break;
                }
            }

            if ($outcome !== null) {
                $counts[$outcome]++;
            }
        }

        return $counts;
    }

    /** @return array{outcome: string, id: string, token: string, attempts: int, owner_type: string|null, owner_id: int|string|null}|null */
    private function claim(): ?array
    {
        $now = CarbonImmutable::now();
        $record = SignalReportExport::query()->forOwner()->where('status', 'pending')
            ->where('available_at', '<=', $now)->where('expires_at', '>', $now)->whereNull('invalidated_at')
            ->orderBy('available_at')->orderBy('id')->lock('FOR UPDATE SKIP LOCKED')
            ->first(['id', 'owner_type', 'owner_id', 'status', 'attempts', 'available_at', 'expires_at', 'claim_token', 'lease_until', 'invalidated_at']);

        if ($record === null) {
            $record = SignalReportExport::query()->forOwner()->where('status', 'processing')
                ->where('lease_until', '<=', $now)->where('expires_at', '>', $now)->whereNull('invalidated_at')
                ->orderBy('lease_until')->orderBy('id')->lock('FOR UPDATE SKIP LOCKED')
                ->first(['id', 'owner_type', 'owner_id', 'status', 'attempts', 'available_at', 'expires_at', 'claim_token', 'lease_until', 'invalidated_at']);

            if ($record === null) {
                return null;
            }

            $previousToken = $record->claim_token;

            if ($previousToken !== null && $previousToken !== '') {
                $artifact = SignalReportExportArtifact::query()->forOwner()
                    ->where('export_id', $record->id)->where('claim_token', $previousToken)
                    ->where('status', ReportExportArtifactStatus::Allocated)->lockForUpdate()->first();

                if ($artifact !== null) {
                    $artifact->fill([
                        'status' => ReportExportArtifactStatus::CleanupPending,
                        'retired_at' => $now,
                        'cleanup_available_at' => $this->staleWriterDeadline($artifact->lease_until, $now),
                        'lease_until' => null,
                    ])->save();
                }
            }

            if ($record->attempts >= 3) {
                $record->fill(['status' => 'failed', 'failure_code' => 'lease_expired', 'claim_token' => null, 'lease_until' => null])->save();

                return ['outcome' => 'failed', 'id' => $record->id, 'token' => '', 'attempts' => $record->attempts, 'owner_type' => $record->owner_type, 'owner_id' => $record->owner_id];
            }
        }

        $token = (string) Str::uuid7();
        $leaseUntil = $now->addMinutes(5);
        $record->attempts++;
        $record->fill(['status' => 'processing', 'claim_token' => $token, 'lease_until' => $leaseUntil])->save();
        $this->createArtifact($record, $token, $leaseUntil);

        return ['outcome' => 'claimed', 'id' => $record->id, 'token' => $token, 'attempts' => $record->attempts, 'owner_type' => $record->owner_type, 'owner_id' => $record->owner_id];
    }

    private function createArtifact(SignalReportExport $record, string $token, CarbonImmutable $leaseUntil): void
    {
        $artifact = new SignalReportExportArtifact;
        $artifact->forceFill([
            'owner_type' => $record->owner_type,
            'owner_id' => $record->owner_id,
            'export_id' => $record->id,
            'claim_token' => $token,
            'storage_path' => 'signals/exports/' . $record->id . '/' . $token . '.enc',
            'status' => ReportExportArtifactStatus::Allocated,
            'lease_until' => $leaseUntil,
        ]);
        $artifact->save();
    }

    private function staleWriterDeadline(?CarbonImmutable $leaseUntil, CarbonImmutable $now): CarbonImmutable
    {
        $deadline = ($leaseUntil ?? $now)->addSeconds(self::STALE_WRITER_GRACE_SECONDS);

        return $deadline->greaterThan($now) ? $deadline : $now;
    }

    private function publishClaim(string $recordId, string $claimToken, string $relativePath, int $rowCount, int $bytes, ?string $ownerType = null, int | string | null $ownerId = null): bool
    {
        $connection = (new SignalReportExport)->getConnection();

        return $connection->transaction(function () use ($recordId, $claimToken, $relativePath, $rowCount, $bytes, $ownerType, $ownerId): bool {
            $now = CarbonImmutable::now();
            $export = SignalReportExport::query()->forOwner()->whereKey($recordId)->lockForUpdate()->first();
            $artifact = SignalReportExportArtifact::query()->withoutOwnerScope()
                ->where('export_id', $recordId)->where('claim_token', $claimToken)->lockForUpdate()->first();

            $valid = $export !== null
                && $artifact !== null
                && $export->status === 'processing'
                && $export->claim_token === $claimToken
                && $export->invalidated_at === null
                && $export->expires_at->greaterThan($now)
                && $export->lease_until !== null
                && $export->lease_until->greaterThan($now)
                && $artifact->status === ReportExportArtifactStatus::Allocated;

            if ($valid) {
                $artifact->fill([
                    'status' => ReportExportArtifactStatus::Published,
                    'content_bytes' => $bytes,
                    'lease_until' => null,
                    'writer_terminated_at' => $now,
                ])->save();
                $export->fill([
                    'status' => 'ready',
                    'storage_path' => $relativePath,
                    'row_count' => $rowCount,
                    'content_bytes' => $bytes,
                    'failure_code' => null,
                    'lease_until' => null,
                ])->save();

                return true;
            }

            if ($artifact !== null && $artifact->status !== ReportExportArtifactStatus::Published) {
                SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($artifact->id)->update([
                    'status' => ReportExportArtifactStatus::CleanupPending->value,
                    'cleanup_token' => null,
                    'lease_until' => null,
                    'purged_at' => null,
                    'retired_at' => $artifact->retired_at ?? $now,
                    'cleanup_available_at' => $now,
                    'content_bytes' => $bytes,
                    'writer_terminated_at' => $now,
                    'updated_at' => $now,
                ]);
            } elseif ($artifact === null) {
                SignalReportExportArtifact::query()->withoutOwnerScope()->insertOrIgnore([
                    'id' => (string) Str::uuid7(),
                    'owner_type' => $ownerType ?? $export?->owner_type,
                    'owner_id' => $ownerId ?? $export?->owner_id,
                    'export_id' => $recordId,
                    'claim_token' => $claimToken,
                    'storage_path' => $relativePath,
                    'status' => ReportExportArtifactStatus::CleanupPending->value,
                    'content_bytes' => $bytes,
                    'retired_at' => $now,
                    'cleanup_available_at' => $now,
                    'cleanup_attempts' => 0,
                    'write_started_at' => $now,
                    'writer_terminated_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            return false;
        }, attempts: 3);
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  'failed'|'retry'  $successOutcome
     * @return 'break'|'failed'|'retry'|null
     */
    private function failClaimUnlessInTransaction(string $recordId, string $claimToken, array $values, string $relativePath, ?string $ownerType, int | string | null $ownerId, bool $writeAttempted, string $successOutcome): ?string
    {
        if ($this->isInTransaction()) {
            return 'break';
        }

        return $this->failClaimAndRetireArtifact($recordId, $claimToken, $values, $relativePath, $ownerType, $ownerId, $writeAttempted) > 0 ? $successOutcome : null;
    }

    /** @param  array<string, mixed>  $values */
    private function failClaimAndRetireArtifact(string $recordId, string $claimToken, array $values, string $relativePath = '', ?string $ownerType = null, int | string | null $ownerId = null, bool $writeAttempted = false): int
    {
        $connection = (new SignalReportExport)->getConnection();

        return $connection->transaction(function () use ($recordId, $claimToken, $values, $relativePath, $ownerType, $ownerId, $writeAttempted): int {
            $now = CarbonImmutable::now();
            $export = SignalReportExport::query()->forOwner()->whereKey($recordId)->lockForUpdate()->first(['id', 'owner_type', 'owner_id']);
            $artifact = SignalReportExportArtifact::query()->withoutOwnerScope()
                ->where('export_id', $recordId)->where('claim_token', $claimToken)
                ->whereIn('status', [ReportExportArtifactStatus::Allocated, ReportExportArtifactStatus::CleanupPending, ReportExportArtifactStatus::CleanupProcessing, ReportExportArtifactStatus::Deleted])
                ->lockForUpdate()->first();

            $updated = SignalReportExport::query()->forOwner()->whereKey($recordId)
                ->where('status', 'processing')->where('claim_token', $claimToken)->whereNull('invalidated_at')
                ->update([...$values, 'claim_token' => null, 'lease_until' => null, 'updated_at' => $now]);

            if ($artifact !== null && ! $writeAttempted && $artifact->write_started_at === null && $artifact->status === ReportExportArtifactStatus::Deleted) {
                SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($artifact->id)->update([
                    'writer_terminated_at' => $now,
                    'updated_at' => $now,
                ]);
            } elseif ($artifact !== null) {
                SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($artifact->id)->update([
                    'status' => ReportExportArtifactStatus::CleanupPending->value,
                    'cleanup_token' => null,
                    'lease_until' => null,
                    'purged_at' => null,
                    'retired_at' => $artifact->retired_at ?? $now,
                    'cleanup_available_at' => $now,
                    'writer_terminated_at' => $now,
                    'updated_at' => $now,
                ]);
            } elseif ($writeAttempted && $relativePath !== '') {
                SignalReportExportArtifact::query()->withoutOwnerScope()->insertOrIgnore([
                    'id' => (string) Str::uuid7(),
                    'owner_type' => $ownerType ?? $export?->owner_type,
                    'owner_id' => $ownerId ?? $export?->owner_id,
                    'export_id' => $recordId,
                    'claim_token' => $claimToken,
                    'storage_path' => $relativePath,
                    'status' => ReportExportArtifactStatus::CleanupPending->value,
                    'cleanup_attempts' => 0,
                    'retired_at' => $now,
                    'cleanup_available_at' => $now,
                    'write_started_at' => $now,
                    'writer_terminated_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            return $updated;
        }, attempts: 3);
    }

    private function reserveForWrite(string $recordId, string $claimToken, int $bytes): bool
    {
        $connection = (new SignalReportExport)->getConnection();

        return $connection->transaction(function () use ($recordId, $claimToken, $bytes): bool {
            $now = CarbonImmutable::now();
            $export = SignalReportExport::query()->forOwner()->whereKey($recordId)->lockForUpdate()->first();
            $artifact = SignalReportExportArtifact::query()->withoutOwnerScope()
                ->where('export_id', $recordId)->where('claim_token', $claimToken)->lockForUpdate()->first();

            $valid = $export !== null
                && $artifact !== null
                && $export->status === 'processing'
                && $export->claim_token === $claimToken
                && $export->invalidated_at === null
                && $export->expires_at->greaterThan($now)
                && $export->lease_until !== null
                && $export->lease_until->greaterThan($now)
                && $artifact->status === ReportExportArtifactStatus::Allocated;

            if ($valid) {
                $minimumLeaseUntil = $now->addMinutes(2);
                $reservedLeaseUntil = $export->lease_until->greaterThan($minimumLeaseUntil) ? $export->lease_until : $minimumLeaseUntil;
                SignalReportExport::query()->forOwner()->whereKey($recordId)->update([
                    'lease_until' => $reservedLeaseUntil,
                    'updated_at' => $now,
                ]);
                SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($artifact->id)->update([
                    'write_started_at' => $now,
                    'lease_until' => $reservedLeaseUntil,
                    'content_bytes' => $bytes,
                    'updated_at' => $now,
                ]);

                return true;
            }

            if ($artifact !== null && $artifact->status !== ReportExportArtifactStatus::Published) {
                if ($artifact->write_started_at === null && $artifact->status === ReportExportArtifactStatus::Deleted) {
                    SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($artifact->id)->update([
                        'writer_terminated_at' => $now,
                        'updated_at' => $now,
                    ]);
                } else {
                    SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($artifact->id)->update([
                        'status' => ReportExportArtifactStatus::CleanupPending->value,
                        'cleanup_token' => null,
                        'lease_until' => null,
                        'purged_at' => null,
                        'retired_at' => $artifact->retired_at ?? $now,
                        'cleanup_available_at' => $now,
                        'writer_terminated_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }

            return false;
        }, attempts: 3);
    }

    private function isInTransaction(): bool
    {
        $connection = (new SignalReportExport)->getConnection();

        return $connection->transactionLevel() > 0 || $connection->getPdo()->inTransaction();
    }

    private function assertAutocommit(): void
    {
        $connection = (new SignalReportExport)->getConnection();

        if ($connection->transactionLevel() > 0 || $connection->getPdo()->inTransaction()) {
            throw new RuntimeException('Report export storage writes require autocommit outside database transactions.');
        }
    }

    /**
     * @param  array{rows: list<array{dimensions: array<string, string|null>, value: string|null}>, truncated: bool, currency: string|null}  $result
     * @return array{0: int, 1: int}|null
     */
    private function writeEncrypted(Model | OwnerScopeIdentifiable | null $owner, SignalReportExport $record, string $claimToken, string $relativePath, array $result, bool &$writeAttempted): ?array
    {
        $writeAttempted = false;
        $temp = fopen('php://temp', 'r+b');

        if ($temp === false) {
            throw new RuntimeException('Report export temporary stream unavailable.');
        }

        $bytes = 0;

        try {
            foreach (AnalyticsExport::chunks($result, $record->format) as $chunk) {
                $length = mb_strlen($chunk, '8bit');

                for ($offset = 0; $offset < $length; $offset += 65536) {
                    $piece = mb_substr($chunk, $offset, 65536, '8bit');
                    $bytes += mb_strlen($piece, '8bit');

                    if ($bytes > 8388608) {
                        throw new InvalidArgumentException('The report exceeds the export byte limit.');
                    }

                    if (fwrite($temp, Crypt::encryptString($piece) . "\n") === false) {
                        throw new RuntimeException('Report export temporary stream write failed.');
                    }
                }
            }

            rewind($temp);

            $this->assertAutocommit();

            if (! $this->reserveForWrite($record->id, $claimToken, $bytes)) {
                return null;
            }

            $writeAttempted = true;

            $this->assertAutocommit();

            if (! OwnerFilesystem::put($owner, $relativePath, $temp)) {
                throw new RuntimeException('Report export storage write failed.');
            }
        } finally {
            fclose($temp);
        }

        return [count($result['rows']), $bytes];
    }

    /**
     * @return array{rows: list<array{dimensions: array<string, string|null>, value: string|null}>, truncated: bool, currency: string|null}
     */
    private function queryResult(SignalReportExport $record): array
    {
        $specification = $record->query_specification;
        if (! isset($specification['report_type'])) {
            throw new InvalidArgumentException('Missing report definition.');
        }

        $type = $specification['report_type'];
        $id = $specification['report_id'];
        if ($id !== null) {
            $report = SavedSignalReport::query()->forOwner()->whereKey($id)->where('report_type', $type)->where('is_active', true)->firstOrFail();
            $query = $report->queryForPeriod($specification['from'], $specification['until'], $record->tracked_property_id, $specification['segment_id']);
            if ($report->definitionFingerprint() !== $specification['fingerprint'] || $query->segmentId !== $specification['segment_id']) {
                throw new InvalidArgumentException('The saved report changed before generation.');
            }
        } else {
            $query = AnalyticsQuery::fromSettings($specification['from'], $specification['until'], $record->tracked_property_id, $specification['segment_id'], $specification['settings']);
        }

        if ($query->segmentId !== null && $this->configuration->segment($query->segmentId) === null) {
            throw new InvalidArgumentException('Report export segment is unavailable.');
        }

        return $this->datasets->read($type, $id, $query, true);
    }

    private function cleanupExpired(): int
    {
        $connection = (new SignalReportExport)->getConnection();

        return $connection->transaction(function () use ($connection): int {
            $now = CarbonImmutable::now();
            $rows = SignalReportExport::query()->forOwner()
                ->where('expires_at', '<=', $now)
                ->orderBy('expires_at')->orderBy('id')->limit(100)->lock('FOR UPDATE SKIP LOCKED')
                ->get(['id']);

            if ($rows->isEmpty()) {
                return 0;
            }

            $ids = $rows->pluck('id')->all();
            $nowFormatted = $now->utc()->startOfSecond()->format('Y-m-d H:i:s.uP');
            $artifactTable = (new SignalReportExportArtifact)->getTable();
            $quotedArtifactTable = '"' . str_replace('"', '""', $connection->getTablePrefix() . $artifactTable) . '"';
            $idPlaceholders = implode(', ', array_fill(0, \count($ids), '?'));
            $sql = 'WITH locked_artifacts AS ('
                . 'SELECT id, status, lease_until FROM ' . $quotedArtifactTable
                . ' WHERE export_id IN (' . $idPlaceholders . ') AND status IN (?, ?) ORDER BY id FOR UPDATE'
                . ') UPDATE ' . $quotedArtifactTable . ' AS artifacts SET'
                . " status = 'cleanup_pending',"
                . ' retired_at = ?::timestamptz,'
                . " cleanup_available_at = CASE WHEN locked_artifacts.status = 'published' THEN ?::timestamptz ELSE GREATEST(?::timestamptz, COALESCE(locked_artifacts.lease_until, ?::timestamptz) + (?::integer * INTERVAL '1 second')) END,"
                . ' lease_until = NULL,'
                . ' updated_at = ?::timestamptz'
                . ' FROM locked_artifacts WHERE artifacts.id = locked_artifacts.id';
            $connection->update($sql, [
                ...$ids,
                ReportExportArtifactStatus::Published->value,
                ReportExportArtifactStatus::Allocated->value,
                $nowFormatted,
                $nowFormatted,
                $nowFormatted,
                $nowFormatted,
                self::STALE_WRITER_GRACE_SECONDS,
                $nowFormatted,
            ]);

            return SignalReportExport::query()->forOwner()->whereKey($ids)->delete();
        }, attempts: 3);
    }
}
