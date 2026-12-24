<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Extensions;

use AIArmada\Signals\Contracts\ReportInterface;
use AIArmada\Signals\Features\Ingestion\Api\JourneyReportRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Queries\ReportActor;
use AIArmada\Signals\Features\Ingestion\Queries\ReportDateRange;
use AIArmada\Signals\Features\Ingestion\Queries\SignalSegmentReportFilter;
use AIArmada\Signals\Features\Reporting\Api\ReportConfiguration;
use AIArmada\Signals\Support\ReportingPrivacy;
use AIArmada\Signals\Support\SavedSignalReportDefinition;
use Illuminate\Database\Eloquent\Builder;

final class JourneyReportService implements JourneyReportRead, ReportInterface
{
    public function type(): string
    {
        return 'journey';
    }

    public function name(): string
    {
        return 'Journey';
    }

    public function __construct(
        private readonly SignalSegmentReportFilter $segmentReportFilter,
        private readonly ReportConfiguration $configuration,
    ) {}

    /**
     * @return array{sessions:int,unique_entry_paths:int,unique_exit_paths:int,bounced_sessions:int,avg_duration_seconds:float}
     */
    public function summary(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null, ?string $savedReportId = null): array
    {
        $context = $this->resolveReportContext($trackedPropertyId, $from, $until, $signalSegmentId, $savedReportId);
        $query = $this->baseQuery($context['tracked_property_id'], $context['from'], $context['until'], $context['signal_segment_id']);

        $row = $query->toBase()
            ->selectRaw('COUNT(*) as sessions')
            ->selectRaw('COUNT(DISTINCT entry_path) as unique_entry_paths')
            ->selectRaw('COUNT(DISTINCT exit_path) as unique_exit_paths')
            ->selectRaw('COUNT(bounced_at) as bounced_sessions')
            ->selectRaw('AVG(duration_milliseconds) as avg_duration_milliseconds')
            ->first();

        return [
            'sessions' => (int) ($row->sessions ?? 0),
            'unique_entry_paths' => (int) ($row->unique_entry_paths ?? 0),
            'unique_exit_paths' => (int) ($row->unique_exit_paths ?? 0),
            'bounced_sessions' => (int) ($row->bounced_sessions ?? 0),
            'avg_duration_seconds' => round((float) (($row->avg_duration_milliseconds ?? 0) / 1000), 2),
        ];
    }

    /**
     * @return Builder<SignalSession>
     */
    public function getTableQuery(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null, ?string $savedReportId = null): Builder
    {
        $context = $this->resolveReportContext($trackedPropertyId, $from, $until, $signalSegmentId, $savedReportId);
        $dimension = $context['breakdown_dimension'];

        $query = $this->baseQuery($context['tracked_property_id'], $context['from'], $context['until'], $context['signal_segment_id'])
            ->select('tracked_property_id')
            ->selectRaw('MIN(CAST(id AS text)) as id')
            ->selectRaw('MIN(entry_path) as journey_entry_path')
            ->selectRaw('MIN(exit_path) as journey_exit_path')
            ->selectRaw('? as journey_breakdown_label', [$this->getBreakdownLabel($savedReportId)])
            ->selectRaw($this->breakdownValueExpression($dimension) . ' as journey_breakdown_value')
            ->selectRaw('COUNT(*) as sessions')
            ->selectRaw('COUNT(bounced_at) as bounced_sessions')
            ->selectRaw('AVG(duration_milliseconds) / 1000 as avg_duration_seconds')
            ->selectRaw('MAX(started_at) as last_started_at')
            ->with('trackedProperty')
            ->groupBy('tracked_property_id')
            ->groupByRaw($this->groupByExpression($dimension));

        if (ReportingPrivacy::appliesToAllBreakdowns()) {
            $query->havingRaw('COUNT(DISTINCT (' . ReportActor::SESSION_COHORT_ACTOR_KEY . ')) >= ?', [ReportingPrivacy::minCohortSize()]);
        }

        return $query;
    }

    public function getBreakdownLabel(?string $savedReportId = null): string
    {
        $savedReport = $this->configuration->savedReport('journey', $savedReportId);
        $dimension = SavedSignalReportDefinition::journeyBreakdownDimension($savedReport?->settings);

        return SavedSignalReportDefinition::journeyBreakdownDimensionOptions()[$dimension] ?? 'Path Pair';
    }

    /**
     * @return Builder<SignalSession>
     */
    private function baseQuery(?string $trackedPropertyId, ?string $from, ?string $until, ?string $signalSegmentId): Builder
    {
        $query = $this->segmentReportFilter->applyToSessionQuery(SignalSession::query(), $signalSegmentId, $trackedPropertyId);
        ReportDateRange::forPropertyId($query, 'started_at', $from, $until, $trackedPropertyId);

        return $query;
    }

    /**
     * @return array{tracked_property_id:string|null,from:string|null,until:string|null,signal_segment_id:string|null,breakdown_dimension:string}
     */
    private function resolveReportContext(?string $trackedPropertyId, ?string $from, ?string $until, ?string $signalSegmentId, ?string $savedReportId): array
    {
        $savedReport = $this->configuration->savedReport('journey', $savedReportId);
        $filters = $savedReport->filters ?? [];
        $settings = $savedReport->settings ?? [];

        return [
            'tracked_property_id' => $trackedPropertyId ?? $savedReport?->trackedPropertyId,
            'from' => $from ?? ($filters['date_from'] ?? null),
            'until' => $until ?? ($filters['date_to'] ?? null),
            'signal_segment_id' => $signalSegmentId ?? $savedReport?->segmentId,
            'breakdown_dimension' => SavedSignalReportDefinition::journeyBreakdownDimension($settings),
        ];
    }

    /** @return literal-string */
    private function breakdownValueExpression(string $dimension): string
    {
        return match ($dimension) {
            'entry_path' => "COALESCE(entry_path, '(unknown)')",
            'exit_path' => "COALESCE(exit_path, '(unknown)')",
            'country' => "COALESCE(country_code, '(unknown)')",
            'device_type' => "COALESCE(device_type, '(unknown)')",
            'browser' => "COALESCE(browser, '(unknown)')",
            'os' => "COALESCE(os, '(unknown)')",
            'utm_source' => "COALESCE(utm_source, 'direct')",
            'utm_medium' => "COALESCE(utm_medium, 'direct')",
            'utm_campaign' => "COALESCE(utm_campaign, '(none)')",
            default => "COALESCE(entry_path, '(unknown)')",
        };
    }

    /** @return literal-string */
    private function groupByExpression(string $dimension): string
    {
        return match ($dimension) {
            'entry_path' => 'entry_path',
            'exit_path' => 'exit_path',
            'country' => 'country_code',
            'device_type' => 'device_type',
            'browser' => 'browser',
            'os' => 'os',
            'utm_source' => 'utm_source',
            'utm_medium' => 'utm_medium',
            'utm_campaign' => 'utm_campaign',
            default => 'entry_path, exit_path',
        };
    }
}
