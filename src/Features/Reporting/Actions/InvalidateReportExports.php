<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Actions;

use AIArmada\CommerceSupport\Data\OwnerScopeConfig;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Reporting\Api\InvalidatePropertyExports;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExport;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExportArtifact;
use AIArmada\Signals\Features\Reporting\Support\ReportExportArtifactStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Grammars\Grammar;

final class InvalidateReportExports implements InvalidatePropertyExports
{
    private const int BATCH_SIZE = 500;

    private const int STALE_WRITER_GRACE_SECONDS = 60;

    public function invalidate(string $propertyId): void
    {
        $connection = (new SignalReportExport)->getConnection();

        $connection->transaction(function () use ($propertyId, $connection): void {
            $grammar = $connection->getQueryGrammar();
            $exportConfig = SignalReportExport::ownerScopeConfig();
            $artifactConfig = SignalReportExportArtifact::ownerScopeConfig();
            $this->resolveOwner($exportConfig);
            $artifactOwner = $this->resolveOwner($artifactConfig);
            $artifactTable = $grammar->wrapTable((new SignalReportExportArtifact)->getTable());
            $artifactOwnerFilter = $this->ownerFilter($grammar, $artifactConfig, $artifactOwner);
            $allocated = ReportExportArtifactStatus::Allocated;
            $published = ReportExportArtifactStatus::Published;
            $cleanupPending = ReportExportArtifactStatus::CleanupPending;

            while (true) {
                $now = CarbonImmutable::now()->startOfSecond();
                $nowFormatted = $now->utc()->format('Y-m-d H:i:s.uP');

                $ids = SignalReportExport::query()->forOwner()
                    ->where('tracked_property_id', $propertyId)
                    ->orderBy('id')
                    ->limit(self::BATCH_SIZE)
                    ->lockForUpdate()
                    ->pluck('id')
                    ->all();

                if ($ids === []) {
                    break;
                }

                $ids = array_map(static fn (mixed $id): string => (string) $id, $ids);
                $placeholders = implode(', ', array_fill(0, count($ids), '?'));

                $connection->statement(
                    'WITH locked_artifacts AS MATERIALIZED ('
                    . 'SELECT ' . $grammar->wrap('id') . ', ' . $grammar->wrap('status') . ', ' . $grammar->wrap('lease_until')
                    . ' FROM ' . $artifactTable
                    . ' WHERE ' . $artifactOwnerFilter['sql']
                    . ' AND ' . $grammar->wrap('export_id') . ' IN (' . $placeholders . ')'
                    . ' AND ' . $grammar->wrap('status') . ' IN (?, ?)'
                    . ' ORDER BY ' . $grammar->wrap('id')
                    . ' FOR UPDATE'
                    . ') UPDATE ' . $artifactTable . ' AS ' . $grammar->wrap('target')
                    . ' SET ' . $grammar->wrap('status') . ' = ?, '
                    . $grammar->wrap('retired_at') . ' = ?::timestamptz, '
                    . $grammar->wrap('cleanup_available_at') . ' = CASE'
                    . ' WHEN ' . $grammar->wrap('locked_artifacts.status') . ' = ? THEN ?::timestamptz'
                    . ' ELSE GREATEST(?::timestamptz, COALESCE(' . $grammar->wrap('locked_artifacts.lease_until') . ', ?::timestamptz) + (?::integer * INTERVAL \'1 second\'))'
                    . ' END, '
                    . $grammar->wrap('lease_until') . ' = NULL, '
                    . $grammar->wrap('updated_at') . ' = ?::timestamptz'
                    . ' FROM ' . $grammar->wrap('locked_artifacts')
                    . ' WHERE ' . $grammar->wrap('target.id') . ' = ' . $grammar->wrap('locked_artifacts.id'),
                    [
                        ...$artifactOwnerFilter['bindings'],
                        ...$ids,
                        $allocated->value,
                        $published->value,
                        $cleanupPending->value,
                        $nowFormatted,
                        $published->value,
                        $nowFormatted,
                        $nowFormatted,
                        $nowFormatted,
                        self::STALE_WRITER_GRACE_SECONDS,
                        $nowFormatted,
                    ],
                );

                SignalReportExport::query()->forOwner()
                    ->whereKey($ids)
                    ->delete();
            }
        }, attempts: 3);
    }

    private function resolveOwner(OwnerScopeConfig $config): ?Model
    {
        if (! $config->enabled) {
            return null;
        }

        $owner = OwnerContext::resolveConfigured($config);
        OwnerContext::assertResolvedOrExplicitGlobal(
            $owner,
            'Report export invalidation requires an owner context.',
        );

        return $owner;
    }

    /** @return array{sql: string, bindings: list<string>} */
    private function ownerFilter(Grammar $grammar, OwnerScopeConfig $config, ?Model $owner, ?string $alias = null): array
    {
        if (! $config->enabled) {
            return ['sql' => '1 = 1', 'bindings' => []];
        }

        $prefix = $alias === null ? '' : $alias . '.';
        $typeColumn = $grammar->wrap($prefix . $config->ownerTypeColumn);
        $idColumn = $grammar->wrap($prefix . $config->ownerIdColumn);

        if ($owner === null) {
            return ['sql' => $typeColumn . ' IS NULL AND ' . $idColumn . ' IS NULL', 'bindings' => []];
        }

        return [
            'sql' => $typeColumn . ' = ? AND ' . $idColumn . ' = ?',
            'bindings' => [$owner->getMorphClass(), (string) $owner->getKey()],
        ];
    }
}
