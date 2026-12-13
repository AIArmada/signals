<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsRead;
use AIArmada\Signals\Features\Reporting\Api\ReportConfiguration;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExport;
use AIArmada\Signals\Features\Reporting\Support\ReportRequester;
use AIArmada\Signals\Support\AnalyticsExport;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Throwable;

final readonly class ProcessReportExports
{
    public function __construct(private AnalyticsRead $analytics, private ReportConfiguration $configuration) {}

    /** @return array{ready: int, retry: int, failed: int, expired: int} */
    public function run(int $limit = 10): array
    {
        OwnerContext::assertResolvedOrExplicitGlobal(OwnerContext::resolve(), 'Report export processing requires an owner context.');
        $limit = max(1, min(20, $limit));
        $connection = (new SignalReportExport)->getConnection();
        $counts = ['ready' => 0, 'retry' => 0, 'failed' => 0, 'expired' => 0];
        $counts['expired'] = $connection->transaction(static function (): int {
            $expired = SignalReportExport::query()->forOwner()->where('expires_at', '<=', CarbonImmutable::now());
            $ids = (clone $expired)->orderBy('id')->limit(100)->lock('FOR UPDATE SKIP LOCKED')->pluck('id');

            return $expired->whereKey($ids->all())->delete();
        });

        for ($i = 0; $i < $limit; $i++) {
            $status = $connection->transaction(function () use ($connection): ?string {
                $now = CarbonImmutable::now();
                $record = SignalReportExport::query()->forOwner()->where('status', 'pending')
                    ->where('available_at', '<=', $now)->where('expires_at', '>', $now)
                    ->orderBy('available_at')->orderBy('id')->lock('FOR UPDATE SKIP LOCKED')->first();

                if ($record === null) {
                    return null;
                }

                $record->attempts++;

                try {
                    $result = $connection->transaction(function () use ($record, $connection): array {
                        $connection->statement("SET LOCAL statement_timeout = '30s'");
                        $requester = ReportRequester::resolve($record->requester_type, $record->requester_id);

                        if ($requester === null || ! Gate::forUser($requester)->allows('signal-report.view') || ! Gate::forUser($requester)->allows('signal-report.export')) {
                            throw new AuthorizationException('Requester authorization unavailable.');
                        }

                        return $this->generate($record);
                    });
                    $record->fill([...$result, 'status' => 'ready', 'failure_code' => null])->save();

                    return 'ready';
                } catch (AuthorizationException) {
                    $record->fill(['status' => 'failed', 'failure_code' => 'scope_or_permission_unavailable', 'output' => null])->save();

                    return 'failed';
                } catch (InvalidArgumentException | ModelNotFoundException) {
                    $record->fill(['status' => 'failed', 'failure_code' => 'invalid_or_oversize_report', 'output' => null])->save();

                    return 'failed';
                } catch (Throwable) {
                    $terminal = $record->attempts >= 3;
                    $record->fill([
                        'status' => $terminal ? 'failed' : 'pending', 'failure_code' => 'generation_failed',
                        'available_at' => $now->addSeconds(60 * $record->attempts), 'output' => null,
                    ])->save();

                    return $terminal ? 'failed' : 'retry';
                }
            }, attempts: 3);

            if ($status === null) {
                break;
            }

            $counts[$status]++;
        }

        return $counts;
    }

    /** @return array{output: string, row_count: int, content_bytes: int} */
    private function generate(SignalReportExport $record): array
    {
        $specification = $record->query_specification;
        $query = AnalyticsQuery::fromSettings($specification['from'], $specification['until'], $record->tracked_property_id, $specification['segment_id'], $specification['settings']);

        if ($query->segmentId !== null && $this->configuration->segment($query->segmentId) === null) {
            throw new InvalidArgumentException('Report export segment is unavailable.');
        }

        $result = $this->analytics->queryForExport($query);

        if ($result['truncated']) {
            throw new InvalidArgumentException('The report exceeds the export group limit.');
        }

        $output = '';

        foreach (AnalyticsExport::chunks($result, $record->format) as $chunk) {
            $output .= $chunk;

            if (mb_strlen($output, '8bit') > 8388608) {
                throw new InvalidArgumentException('The report exceeds the export byte limit.');
            }
        }

        $bytes = mb_strlen($output, '8bit');

        return ['output' => $output, 'row_count' => count($result['rows']), 'content_bytes' => $bytes];
    }
}
