<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Actions;

use AIArmada\CommerceSupport\Persistence\OwnerFilesystem;
use AIArmada\CommerceSupport\Support\OwnerReference;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExport;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExportArtifact;
use AIArmada\Signals\Features\Reporting\Support\ReportExportArtifactStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

final class CleanupReportExportArtifacts
{
    public function __construct(
        private int $staleWriterGraceSeconds = 60,
        private int $cleanupLeaseSeconds = 300,
        private int $tombstoneRetentionHours = 24,
        private ?int $enforcedMaxWriterLifetimeSeconds = null,
    ) {
        if (
            $staleWriterGraceSeconds < 0
            || $cleanupLeaseSeconds < 1
            || $tombstoneRetentionHours < 1
            || ($enforcedMaxWriterLifetimeSeconds !== null && $enforcedMaxWriterLifetimeSeconds < 1)
        ) {
            throw new InvalidArgumentException('Report export artifact cleanup intervals are invalid.');
        }
    }

    /**
     * @return array{claimed: int, deleted: int, already_absent: int, retry: int, deferred: int, recovered_generation_leases: int, recovered_cleanup_leases: int, pruned_tombstones: int, duration_ms: int}
     */
    public function run(int $limit = 100): array
    {
        $connection = (new SignalReportExportArtifact)->getConnection();

        if ($connection->transactionLevel() > 0 || $connection->getPdo()->inTransaction()) {
            return ['claimed' => 0, 'deleted' => 0, 'already_absent' => 0, 'retry' => 0, 'deferred' => 0, 'recovered_generation_leases' => 0, 'recovered_cleanup_leases' => 0, 'pruned_tombstones' => 0, 'duration_ms' => 0];
        }

        $startedAt = hrtime(true);
        $limit = max(1, min(500, $limit));

        $recoveredGeneration = $this->recoverExpiredGenerationLeases($limit);
        $recoveredCleanup = $this->recoverExpiredCleanupLeases($limit);
        $claimed = $this->claimDueArtifacts($limit);

        $deleted = 0;
        $alreadyAbsent = 0;
        $retry = 0;
        $deferred = 0;

        foreach ($claimed as $artifact) {
            if ($artifact->lease_until === null || ! $artifact->lease_until->greaterThan(CarbonImmutable::now())) {
                $deferred++;

                continue;
            }

            [$outcome, $failureCode, $retainObligation] = $this->deleteClaimedArtifact($artifact);

            if (! $this->acknowledge($artifact, $outcome, $failureCode, $retainObligation)) {
                $deferred++;

                continue;
            }

            if ($outcome === 'deleted') {
                $deleted++;
            } elseif ($outcome === 'already_absent') {
                $alreadyAbsent++;
            } elseif ($outcome === 'retry') {
                $retry++;
            } else {
                $deferred++;
            }
        }

        return [
            'claimed' => $claimed->count(),
            'deleted' => $deleted,
            'already_absent' => $alreadyAbsent,
            'retry' => $retry,
            'deferred' => $deferred,
            'recovered_generation_leases' => $recoveredGeneration,
            'recovered_cleanup_leases' => $recoveredCleanup,
            'pruned_tombstones' => $this->pruneDeletedTombstones($limit),
            'duration_ms' => (int) round((hrtime(true) - $startedAt) / 1_000_000),
        ];
    }

    /**
     * @return array{pending_cleanup: int, oldest_pending_age_seconds: int, expired_generation_leases: int, expired_cleanup_leases: int, retired_bytes: int}
     */
    public function health(): array
    {
        $row = SignalReportExportArtifact::query()->withoutOwnerScope()
            ->selectRaw("COUNT(*) FILTER (WHERE status = 'cleanup_pending') AS pending_cleanup")
            ->selectRaw("GREATEST(0, COALESCE(EXTRACT(EPOCH FROM (now() - MIN(COALESCE(retired_at, created_at)) FILTER (WHERE status = 'cleanup_pending'))), 0)) AS oldest_pending_age_seconds")
            ->selectRaw("COUNT(*) FILTER (WHERE status = 'allocated' AND lease_until <= now()) AS expired_generation_leases")
            ->selectRaw("COUNT(*) FILTER (WHERE status = 'cleanup_processing' AND lease_until <= now()) AS expired_cleanup_leases")
            ->selectRaw("COALESCE(SUM(content_bytes) FILTER (WHERE status IN ('cleanup_pending', 'cleanup_processing')), 0) AS retired_bytes")
            ->first();

        return [
            'pending_cleanup' => (int) ($row?->getAttribute('pending_cleanup') ?? 0),
            'oldest_pending_age_seconds' => (int) ($row?->getAttribute('oldest_pending_age_seconds') ?? 0),
            'expired_generation_leases' => (int) ($row?->getAttribute('expired_generation_leases') ?? 0),
            'expired_cleanup_leases' => (int) ($row?->getAttribute('expired_cleanup_leases') ?? 0),
            'retired_bytes' => (int) ($row?->getAttribute('retired_bytes') ?? 0),
        ];
    }

    private function recoverExpiredGenerationLeases(int $limit): int
    {
        $now = CarbonImmutable::now();
        $candidates = SignalReportExportArtifact::query()->withoutOwnerScope()
            ->where('status', ReportExportArtifactStatus::Allocated)
            ->where('lease_until', '<=', $now)
            ->orderBy('lease_until')->orderBy('id')->limit($limit)
            ->get(['id', 'export_id']);

        $connection = (new SignalReportExportArtifact)->getConnection();
        $recovered = 0;

        foreach ($candidates as $candidate) {
            $didRecover = $connection->transaction(function () use ($candidate): bool {
                $export = SignalReportExport::query()->withoutOwnerScope()
                    ->whereKey($candidate->export_id)->lockForUpdate()->first();
                $artifact = SignalReportExportArtifact::query()->withoutOwnerScope()
                    ->whereKey($candidate->id)->lockForUpdate()->first();
                $txNow = CarbonImmutable::now();

                if ($artifact === null || $artifact->status !== ReportExportArtifactStatus::Allocated || $artifact->lease_until === null || ! $artifact->lease_until->lessThanOrEqualTo($txNow)) {
                    return false;
                }

                if ($export !== null && $export->status === 'ready' && ($export->storage_path === $artifact->storage_path || $export->claim_token === $artifact->claim_token)) {
                    return false;
                }

                if ($export !== null && $export->status === 'processing' && $export->claim_token === $artifact->claim_token && $export->lease_until !== null && $export->lease_until->greaterThan($txNow)) {
                    return false;
                }

                if (
                    $export !== null
                    && $export->status === 'processing'
                    && $export->claim_token === $artifact->claim_token
                    && $export->lease_until !== null
                    && ! $export->lease_until->greaterThan($txNow)
                ) {
                    SignalReportExport::query()->withoutOwnerScope()->whereKey($export->id)->update(
                        $export->attempts >= 3
                            ? ['status' => 'failed', 'failure_code' => 'lease_expired', 'claim_token' => null, 'lease_until' => null, 'updated_at' => $txNow]
                            : ['status' => 'pending', 'available_at' => $txNow, 'claim_token' => null, 'lease_until' => null, 'updated_at' => $txNow]
                    );
                }

                $cleanupAvailableAt = $artifact->lease_until->addSeconds($this->staleWriterGraceSeconds);

                SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($artifact->id)->update([
                    'status' => ReportExportArtifactStatus::CleanupPending->value,
                    'retired_at' => $txNow,
                    'cleanup_available_at' => $cleanupAvailableAt->greaterThan($txNow) ? $cleanupAvailableAt : $txNow,
                    'lease_until' => null,
                    'updated_at' => $txNow,
                ]);

                return true;
            });

            if ($didRecover) {
                $recovered++;
            }
        }

        return $recovered;
    }

    private function recoverExpiredCleanupLeases(int $limit): int
    {
        $now = CarbonImmutable::now();
        $connection = (new SignalReportExportArtifact)->getConnection();

        return $connection->transaction(function () use ($limit, $now): int {
            $rows = SignalReportExportArtifact::query()->withoutOwnerScope()
                ->where('status', ReportExportArtifactStatus::CleanupProcessing)
                ->where('lease_until', '<=', $now)
                ->orderBy('lease_until')->orderBy('id')->limit($limit)
                ->lock('FOR UPDATE SKIP LOCKED')->get();

            if ($rows->isEmpty()) {
                return 0;
            }

            return SignalReportExportArtifact::query()->withoutOwnerScope()->whereIn('id', $rows->pluck('id')->all())->update([
                'status' => ReportExportArtifactStatus::CleanupPending->value,
                'cleanup_token' => null,
                'lease_until' => null,
                'cleanup_available_at' => $now,
                'last_failure_code' => 'cleanup_lease_expired',
                'updated_at' => $now,
            ]);
        });
    }

    /** @return Collection<int, SignalReportExportArtifact> */
    private function claimDueArtifacts(int $limit): Collection
    {
        $now = CarbonImmutable::now();
        $connection = (new SignalReportExportArtifact)->getConnection();

        return $connection->transaction(function () use ($limit, $now): Collection {
            $rows = SignalReportExportArtifact::query()->withoutOwnerScope()
                ->where('status', ReportExportArtifactStatus::CleanupPending)
                ->where('cleanup_available_at', '<=', $now)
                ->orderBy('cleanup_available_at')->orderBy('id')->limit($limit)
                ->lock('FOR UPDATE SKIP LOCKED')->get();

            if ($rows->isEmpty()) {
                return $rows;
            }

            $cleanupToken = (string) Str::uuid7();
            $leaseUntil = $now->addSeconds($this->cleanupLeaseSeconds);

            SignalReportExportArtifact::query()->withoutOwnerScope()->whereIn('id', $rows->pluck('id')->all())->update([
                'status' => ReportExportArtifactStatus::CleanupProcessing->value,
                'cleanup_token' => $cleanupToken,
                'lease_until' => $leaseUntil,
                'cleanup_attempts' => DB::raw('cleanup_attempts + 1'),
                'updated_at' => $now,
            ]);

            foreach ($rows as $row) {
                $row->forceFill([
                    'status' => ReportExportArtifactStatus::CleanupProcessing,
                    'cleanup_token' => $cleanupToken,
                    'lease_until' => $leaseUntil,
                    'cleanup_attempts' => $row->cleanup_attempts + 1,
                    'updated_at' => $now,
                ]);
            }

            return $rows;
        });
    }

    private function shouldRetainObligation(SignalReportExportArtifact $artifact, CarbonImmutable $now): bool
    {
        if ($artifact->write_started_at === null || $artifact->writer_terminated_at !== null) {
            return false;
        }

        if ($this->enforcedMaxWriterLifetimeSeconds !== null && $artifact->write_started_at->addSeconds($this->enforcedMaxWriterLifetimeSeconds)->lessThanOrEqualTo($now)) {
            return false;
        }

        return true;
    }

    /** @return array{0: string, 1: string|null, 2: bool} */
    private function deleteClaimedArtifact(SignalReportExportArtifact $artifact): array
    {
        $expectedPath = 'signals/exports/' . $artifact->export_id . '/' . $artifact->claim_token . '.enc';

        if ($artifact->storage_path !== $expectedPath) {
            return ['deferred', 'invalid_storage_path', true];
        }

        try {
            $ownerReference = OwnerReference::fromTypeAndId($artifact->owner_type, $artifact->owner_id);
        } catch (InvalidArgumentException) {
            return ['deferred', 'invalid_owner_tuple', true];
        }

        $existsStartedAt = CarbonImmutable::now();

        try {
            $exists = OwnerFilesystem::exists($ownerReference, $artifact->storage_path);
        } catch (Throwable) {
            return ['retry', 'storage_exists_failed', true];
        }

        if (! $exists) {
            if ($this->shouldRetainObligation($artifact, $existsStartedAt)) {
                return ['deferred', 'writer_unacknowledged', true];
            }

            return ['already_absent', null, false];
        }

        $deleteStartedAt = CarbonImmutable::now();

        try {
            $deleted = OwnerFilesystem::delete($ownerReference, $artifact->storage_path);
        } catch (Throwable) {
            return ['retry', 'storage_delete_failed', true];
        }

        if (! $deleted) {
            return ['retry', 'storage_delete_failed', true];
        }

        if ($this->shouldRetainObligation($artifact, $deleteStartedAt)) {
            return ['deleted', 'writer_unacknowledged', true];
        }

        return ['deleted', null, false];
    }

    private function acknowledge(SignalReportExportArtifact $artifact, string $outcome, ?string $failureCode, bool $retainObligation): bool
    {
        $connection = (new SignalReportExportArtifact)->getConnection();

        return $connection->transaction(function () use ($artifact, $outcome, $failureCode, $retainObligation): bool {
            $ackNow = CarbonImmutable::now();
            $query = SignalReportExportArtifact::query()->withoutOwnerScope()
                ->whereKey($artifact->id)
                ->where('status', ReportExportArtifactStatus::CleanupProcessing)
                ->where('cleanup_token', $artifact->cleanup_token)
                ->where('lease_until', '>', $ackNow);

            if (! $retainObligation && ($outcome === 'deleted' || $outcome === 'already_absent')) {
                $updated = $query->update([
                    'status' => ReportExportArtifactStatus::Deleted->value,
                    'cleanup_token' => null,
                    'lease_until' => null,
                    'purged_at' => $ackNow,
                    'last_failure_code' => null,
                    'updated_at' => $ackNow,
                ]);
            } else {
                $backoff = min(3600, 30 * (2 ** min(max(0, $artifact->cleanup_attempts - 1), 7)));
                $updated = $query->update([
                    'status' => ReportExportArtifactStatus::CleanupPending->value,
                    'cleanup_token' => null,
                    'lease_until' => null,
                    'cleanup_available_at' => $ackNow->addSeconds($backoff),
                    'last_failure_code' => $failureCode,
                    'updated_at' => $ackNow,
                ]);
            }

            return $updated > 0;
        });
    }

    private function pruneDeletedTombstones(int $limit): int
    {
        $now = CarbonImmutable::now();
        $connection = (new SignalReportExportArtifact)->getConnection();

        return $connection->transaction(function () use ($limit, $now): int {
            $rows = SignalReportExportArtifact::query()->withoutOwnerScope()
                ->where('status', ReportExportArtifactStatus::Deleted)
                ->where('purged_at', '<=', $now->subHours($this->tombstoneRetentionHours))
                ->where(function (Builder $query) use ($now): void {
                    $query->whereNull('write_started_at')
                        ->orWhereNotNull('writer_terminated_at');

                    if ($this->enforcedMaxWriterLifetimeSeconds !== null) {
                        $query->orWhere('write_started_at', '<=', $now->subSeconds($this->enforcedMaxWriterLifetimeSeconds));
                    }
                })
                ->orderBy('purged_at')->orderBy('id')->limit($limit)
                ->lock('FOR UPDATE SKIP LOCKED')->get(['id']);

            if ($rows->isEmpty()) {
                return 0;
            }

            return SignalReportExportArtifact::query()->withoutOwnerScope()
                ->whereKey($rows->pluck('id')->all())->delete();
        });
    }
}
