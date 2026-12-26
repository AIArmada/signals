<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Queries;

use AIArmada\CommerceSupport\Persistence\OwnerFilesystem;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerReference;
use AIArmada\Signals\Authorization\SignalPermission;
use AIArmada\Signals\Features\Ingestion\Api\TelemetryRead;
use AIArmada\Signals\Features\Reporting\Api\ReportExportRead;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExport;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExportArtifact;
use AIArmada\Signals\Features\Reporting\Support\ReportExportArtifactStatus;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

final readonly class ReadReportExport implements ReportExportRead
{
    public function __construct(private TelemetryRead $telemetry) {}

    /** @return array{id: string, status: string, format: string, rows: int|null, bytes: int|null, expires_at: string, failure_code: string|null, notification_status: string|null} */
    public function status(string $id, Model $requester): array
    {
        $record = $this->find($id, $requester);

        return ['id' => $record->id, 'status' => $record->status, 'format' => $record->format, 'rows' => $record->row_count, 'bytes' => $record->content_bytes, 'expires_at' => $record->expires_at->toIso8601String(), 'failure_code' => $record->failure_code, 'notification_status' => $record->notification_status];
    }

    /** @return list<array<string, mixed>> */
    public function recent(Model $requester): array
    {
        $this->assertOwnerContext();

        $query = SignalReportExport::query()->forOwner()
            ->where('requester_type', $requester->getMorphClass())->where('requester_id', (string) $requester->getKey())
            ->where('expires_at', '>', CarbonImmutable::now())->whereNull('invalidated_at')->orderByDesc('id')->limit(10);
        $this->telemetry->constrainToOwnedProperties($query, 'tracked_property_id');

        $rows = $query->get(['id', 'tracked_property_id', 'status', 'format', 'row_count', 'content_bytes', 'expires_at', 'failure_code', 'notification_status', 'query_specification->report_name as report_name', 'query_specification->from as date_from', 'query_specification->until as date_to'])
            ->map(static fn (SignalReportExport $row): array => $row->toArray())->all();

        return array_values($rows);
    }

    /**
     * Revalidates requester permissions, owner/property access, export validity, and published artifact identity before opening the storage stream and again immediately after opening the storage handle before the first decryption or output. That post-readStream() checkpoint is the stream authorization linearization point without holding database locks during streaming; a stream authorized at that final checkpoint may finish streaming after a concurrent withdrawal, while any stream invalidated while storage I/O was in flight closes the handle with zero decrypted bytes emitted.
     *
     * @return array{format: string, stream: Closure}
     */
    public function download(string $id, Model $requester): array
    {
        $requesterClass = $requester::class;
        $requesterType = $requester->getMorphClass();
        $requesterId = (string) $requester->getKey();
        $freshRequester = $this->revalidateRequester($requesterClass, $requesterType, $requesterId);
        $record = $this->find($id, $freshRequester);
        $storagePath = $record->storage_path;

        if ($record->status !== 'ready' || $record->invalidated_at !== null || $storagePath === null || $storagePath === '') {
            throw new ModelNotFoundException;
        }

        $artifactQuery = SignalReportExportArtifact::query()->withoutOwnerScope()
            ->where('export_id', $record->id)
            ->where('storage_path', $storagePath)
            ->where('status', ReportExportArtifactStatus::Published);

        if ($record->owner_type === null) {
            $artifactQuery->whereNull('owner_type')->whereNull('owner_id');
        } else {
            $artifactQuery->where('owner_type', $record->owner_type)->where('owner_id', $record->owner_id);
        }

        $artifact = $artifactQuery->first(['id', 'owner_type', 'owner_id', 'storage_path']);

        if ($artifact === null
            || $artifact->owner_type !== $record->owner_type
            || $artifact->owner_id !== $record->owner_id) {
            throw new ModelNotFoundException;
        }

        $owner = OwnerReference::fromTypeAndId($record->owner_type, $record->owner_id);

        if (! OwnerFilesystem::exists($owner, $storagePath)) {
            throw new ModelNotFoundException;
        }

        $exportId = $record->id;
        $expectedArtifactId = $artifact->id;
        $expectedStoragePath = $storagePath;
        $expectedOwnerType = $record->owner_type;
        $expectedOwnerId = $record->owner_id;
        $self = $this;

        $stream = static function () use (
            $exportId,
            $expectedArtifactId,
            $expectedStoragePath,
            $expectedOwnerType,
            $expectedOwnerId,
            $requesterClass,
            $requesterType,
            $requesterId,
            $self,
        ): void {
            $freshRecord = $self->authorizeStream(
                $exportId,
                $expectedArtifactId,
                $expectedStoragePath,
                $expectedOwnerType,
                $expectedOwnerId,
                $requesterClass,
                $requesterType,
                $requesterId,
            );
            $recordOwner = OwnerReference::fromTypeAndId($freshRecord->owner_type, $freshRecord->owner_id);
            $fullPath = OwnerFilesystem::path($recordOwner, $expectedStoragePath);

            try {
                $handle = Storage::disk(config('commerce-support.filesystem.disk'))->readStream($fullPath);
            } catch (Throwable) {
                throw new ModelNotFoundException;
            }

            if (! is_resource($handle)) {
                throw new ModelNotFoundException;
            }

            try {
                $self->authorizeStream(
                    $exportId,
                    $expectedArtifactId,
                    $expectedStoragePath,
                    $expectedOwnerType,
                    $expectedOwnerId,
                    $requesterClass,
                    $requesterType,
                    $requesterId,
                );

                while (($line = fgets($handle)) !== false) {
                    $line = mb_trim($line);

                    if ($line === '') {
                        continue;
                    }

                    echo Crypt::decryptString($line);
                }
            } finally {
                fclose($handle);
            }
        };

        return ['format' => $record->format, 'stream' => $stream];
    }

    private function authorizeStream(
        string $exportId,
        string $expectedArtifactId,
        string $expectedStoragePath,
        ?string $expectedOwnerType,
        int | string | null $expectedOwnerId,
        string $requesterClass,
        string $requesterType,
        string $requesterId,
    ): SignalReportExport {
        $freshRequester = $this->revalidateRequester($requesterClass, $requesterType, $requesterId);
        $freshRecord = $this->find($exportId, $freshRequester);

        if ($freshRecord->status !== 'ready'
            || $freshRecord->invalidated_at !== null
            || $freshRecord->storage_path !== $expectedStoragePath
            || $freshRecord->owner_type !== $expectedOwnerType
            || $freshRecord->owner_id !== $expectedOwnerId) {
            throw new ModelNotFoundException;
        }

        $artifactQuery = SignalReportExportArtifact::query()->withoutOwnerScope()
            ->whereKey($expectedArtifactId)
            ->where('export_id', $exportId)
            ->where('storage_path', $expectedStoragePath)
            ->where('status', ReportExportArtifactStatus::Published);

        if ($expectedOwnerType === null) {
            $artifactQuery->whereNull('owner_type')->whereNull('owner_id');
        } else {
            $artifactQuery->where('owner_type', $expectedOwnerType)->where('owner_id', $expectedOwnerId);
        }

        if (! $artifactQuery->exists()) {
            throw new ModelNotFoundException;
        }

        return $freshRecord;
    }

    private function find(string $id, Model $requester): SignalReportExport
    {
        $this->assertOwnerContext();
        if (! Str::isUuid($id)) {
            throw new ModelNotFoundException;
        }

        try {
            $record = SignalReportExport::query()->forOwner()->whereKey($id)
                ->where('requester_type', $requester->getMorphClass())->where('requester_id', (string) $requester->getKey())
                ->where('expires_at', '>', CarbonImmutable::now())->whereNull('invalidated_at')
                ->firstOrFail(['id', 'owner_type', 'owner_id', 'tracked_property_id', 'status', 'format', 'row_count', 'content_bytes', 'expires_at', 'failure_code', 'notification_status', 'storage_path', 'invalidated_at']);
        } catch (InvalidArgumentException) {
            throw new ModelNotFoundException;
        }

        $this->telemetry->requirePropertyCurrency($record->tracked_property_id);

        return $record;
    }

    private function revalidateRequester(string $requesterClass, string $requesterType, string $requesterId): Model
    {
        if (! is_a($requesterClass, Model::class, true)) {
            throw new AuthorizationException('Report export requester authorization is unavailable.');
        }

        $fresh = $requesterClass::query()->whereKey($requesterId)->first();

        if (! $fresh instanceof Model || $fresh->getMorphClass() !== $requesterType) {
            throw new AuthorizationException('Report export requester authorization is unavailable.');
        }

        if (! Gate::forUser($fresh)->allows(SignalPermission::ReportView)
            || ! Gate::forUser($fresh)->allows(SignalPermission::ReportExport)) {
            throw new AuthorizationException('Report export requester authorization is unavailable.');
        }

        return $fresh;
    }

    private function assertOwnerContext(): void
    {
        if (! SignalReportExport::ownerScopeConfig()->enabled) {
            return;
        }

        OwnerContext::assertResolvedOrExplicitGlobal(OwnerContext::resolve(), 'Report export access requires an owner context.');
    }
}
