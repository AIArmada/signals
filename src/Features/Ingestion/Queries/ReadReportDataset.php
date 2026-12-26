<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Queries;

use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsRead;
use AIArmada\Signals\Features\Ingestion\Api\ReportDatasetRead;
use AIArmada\Signals\Features\Ingestion\Api\TelemetryRead;
use AIArmada\Signals\Features\Ingestion\Extensions\AcquisitionReportService;
use AIArmada\Signals\Features\Ingestion\Extensions\ContentPerformanceReportService;
use AIArmada\Signals\Features\Ingestion\Extensions\ConversionFunnelReportService;
use AIArmada\Signals\Features\Ingestion\Extensions\DevicesReportService;
use AIArmada\Signals\Features\Ingestion\Extensions\GoalsReportService;
use AIArmada\Signals\Features\Ingestion\Extensions\JourneyReportService;
use AIArmada\Signals\Features\Ingestion\Extensions\LiveActivityReportService;
use AIArmada\Signals\Features\Ingestion\Extensions\PageViewReportService;
use AIArmada\Signals\Features\Ingestion\Extensions\RetentionReportService;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Reporting\Api\ReportConfiguration;
use AIArmada\Signals\Support\ReportingPrivacy;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

final readonly class ReadReportDataset implements ReportDatasetRead
{
    public function __construct(
        private AnalyticsRead $analytics,
        private TelemetryRead $telemetry,
        private ReportConfiguration $configuration,
    ) {}

    public function read(string $type, ?string $reportId, AnalyticsQuery $query, bool $export): array
    {
        if ($export) {
            $query->assertExportable();
        }

        if ($type === 'event_explorer') {
            return $export ? $this->analytics->queryForExport($query) : $this->analytics->query($query);
        }

        if ($reportId === null || ($query->segmentId !== null && $this->configuration->segment($query->segmentId) === null)) {
            throw new InvalidArgumentException('The report scope is unavailable.');
        }

        $propertyCurrency = $query->propertyId === null ? null : $this->telemetry->requirePropertyCurrency($query->propertyId);
        $currency = config('signals.features.monetary.enabled', true) && in_array($type, ['conversion_funnel', 'goals', 'live_activity', 'acquisition', 'content_performance'], true) ? $propertyCurrency : null;

        $limit = $export ? 10000 : 100;
        $rows = [];
        foreach ($this->records($type, $reportId, $query, $limit, $export, $currency) as [$dimensions, $metrics]) {
            foreach ($metrics as $metric => $value) {
                if (count($rows) === $limit) {
                    return ['rows' => $rows, 'truncated' => true, 'currency' => $currency];
                }
                if ($currency !== null) {
                    $dimensions['currency'] = $metric === 'revenue_minor' ? $currency : null;
                }
                $rows[] = ['dimensions' => [...$dimensions, 'metric' => $metric], 'value' => $value === null ? null : (string) $value];
            }
        }

        return ['rows' => $rows, 'truncated' => false, 'currency' => $currency];
    }

    /** @return Generator<int, array{array<string, string|null>, array<string, numeric|string|null>}> */
    private function records(string $type, string $id, AnalyticsQuery $query, int $limit, bool $export, ?string $currency): Generator
    {
        $money = $currency === null ? [] : ['revenue_minor'];
        $suppress = ReportingPrivacy::appliesToAllBreakdowns() || ($export && ReportingPrivacy::appliesToExports());
        $scope = [$query->propertyId, $query->from, $query->until, $query->segmentId];
        switch ($type) {
            case 'conversion_funnel':
                $report = app(ConversionFunnelReportService::class)->report(...$scope, savedReportId: $id);
                foreach ($report['stages'] as $index => $stage) {
                    $stageDimensions = ['step' => (string) ($index + 1), 'stage' => $stage['label'], 'event' => $stage['event_name'], 'optional' => $stage['optional'] ? 'yes' : 'no'];
                    foreach ([$stage, ...$stage['breakdown']] as $position => $group) {
                        if ($suppress && $position !== 0) {
                            continue;
                        }
                        yield [[...$stageDimensions, 'breakdown' => $position === 0 ? null : $stage['breakdown_dimension'], 'group' => $group['value'] ?? null], [
                            'reached' => $group['count'], 'matched' => $group['matched_count'], 'drop_off' => $group['drop_off'],
                            'rate_from_start' => $group['rate_from_start'], 'rate_from_previous' => $group['rate_from_previous'],
                            'average_duration_seconds' => $group['average_duration_seconds'],
                            ...($currency === null ? [] : ['revenue_minor' => $group['revenue_minor'] ?? $group['revenue'][$currency] ?? 0]),
                        ]];
                    }
                }

                break;
            case 'goals':
                $report = app(GoalsReportService::class)->report(...$scope);
                foreach ([$report['summary'], ...$report['rows']] as $goal) {
                    if ($suppress && isset($goal['name']) && $goal['converted_visitors'] < ReportingPrivacy::minCohortSize()) {
                        continue;
                    }
                    yield [['goal' => $goal['name'] ?? 'All goals', 'event' => $goal['event_name'] ?? null], [
                        'goal_hits' => $goal['goal_hits'], 'converted_visitors' => $goal['converted_visitors'],
                        'eligible_visitors' => $goal['eligible_visitors'], 'goal_rate' => $goal['goal_rate'],
                        ...($currency === null ? [] : ['revenue_minor' => $goal['revenue_minor'] ?? 0]),
                    ]];
                }

                break;
            case 'retention':
                $report = app(RetentionReportService::class)->report(...$scope, savedReportId: $id, export: $export);
                foreach ([$report['summary'], ...$report['rows']] as $cohort) {
                    foreach ($cohort['windows'] as $window) {
                        yield [['cohort' => $cohort['cohort_date'] ?? 'All cohorts', 'days' => (string) $window['days']], [
                            'eligible' => $window['eligible'], 'retained' => $window['retained'], 'retention_rate' => $window['retention_rate'],
                        ]];
                    }
                }

                break;
            case 'page_view':
                $pages = app(PageViewReportService::class);
                $table = $pages->getTableQuery($query->segmentId, $query->propertyId, CarbonImmutable::parse($query->from), CarbonImmutable::parse($query->until));
                yield from $this->groups($table->orderByDesc('views')->orderBy('page_path'), ['tracked_property_id', 'page_path'], ['views', 'visitors'], $limit, $export);

                break;
            case 'journey':
                $journeys = app(JourneyReportService::class);
                $table = $journeys->getTableQuery(...$scope, savedReportId: $id);
                yield from $this->groups($table->orderByDesc('sessions')->orderBy('journey_breakdown_value'), ['tracked_property_id', 'journey_breakdown_label', 'journey_breakdown_value'], ['sessions', 'bounced_sessions', 'avg_duration_seconds'], $limit, $export);

                break;
            case 'content_performance':
                $table = app(ContentPerformanceReportService::class)->getTableQuery(...$scope, savedReportId: $id);
                yield from $this->groups($table->orderByDesc('views')->orderBy('content_breakdown_value'), ['tracked_property_id', 'content_breakdown_label', 'content_breakdown_value'], ['views', 'visitors', 'conversions', 'converted_visitors', ...$money], $limit, $export);

                break;
            case 'acquisition':
                $table = app(AcquisitionReportService::class)->getTableQuery(...$scope, savedReportId: $id);
                yield from $this->groups($table->orderByDesc('visitors')->orderBy('acquisition_source'), ['tracked_property_id', 'acquisition_source', 'acquisition_medium', 'acquisition_campaign', 'acquisition_content', 'acquisition_term', 'acquisition_referrer'], ['events', 'visitors', 'conversions', ...$money], $limit, $export);

                break;
            case 'devices':
                $devices = app(DevicesReportService::class);
                foreach (['device_type' => $devices->getDeviceTypeQuery(...$scope), 'browser' => $devices->getBrowserQuery(...$scope), 'os' => $devices->getOsQuery(...$scope), 'device_brand' => $devices->getBrandModelQuery(...$scope)] as $field => $table) {
                    foreach ($this->groups($table->orderBy($field), [$field], ['sessions', 'visitors'], $limit, $export) as [$dimensions, $metrics]) {
                        yield [['category' => $field, 'name' => $dimensions[$field]], $metrics];
                    }
                }

                break;
            case 'live_activity':
                $summary = app(LiveActivityReportService::class)->summary(...$scope);
                yield [[], ['events' => $summary['events'], 'page_views' => $summary['page_views'], 'conversions' => $summary['conversions'], ...($currency === null ? [] : ['revenue_minor' => $summary['revenue_minor'] ?? 0])]];

                break;
            default:
                throw new InvalidArgumentException('Unsupported saved report.');
        }
    }

    /**
     * @param  list<string>  $dimensions
     * @param  list<string>  $metrics
     * @return Generator<int, array{array<string, string|null>, array<string, string|null>}>
     */
    private function groups(Builder $table, array $dimensions, array $metrics, int $limit, bool $export): Generator
    {
        if ($export && ReportingPrivacy::appliesToExports() && ! ReportingPrivacy::appliesToAllBreakdowns()) {
            $actor = $table->getModel() instanceof SignalSession ? ReportActor::SESSION_COHORT_ACTOR_KEY : ReportActor::COHORT_ACTOR_KEY;
            $table->havingRaw('COUNT(DISTINCT (' . $actor . ')) >= ?', [ReportingPrivacy::minCohortSize()]);
        }

        foreach ($table->limit(intdiv($limit, count($metrics)) + 1)->toBase()->cursor() as $row) {
            $fields = [];
            foreach ([...$dimensions, ...$metrics] as $key) {
                $fields[$key] = $row->{$key} === null ? null : (string) $row->{$key};
            }
            yield [array_intersect_key($fields, array_flip($dimensions)), array_intersect_key($fields, array_flip($metrics))];
        }
    }
}
