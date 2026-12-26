<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Queries;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Ingestion\Api\ReportDatasetRead;
use AIArmada\Signals\Features\Reporting\Api\DashboardLayoutRead;
use AIArmada\Signals\Features\Reporting\Models\SavedSignalReport;
use AIArmada\Signals\Features\Reporting\Models\SignalDashboard;
use AIArmada\Signals\Support\AnalyticsComparison;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class ReadDashboardLayout implements DashboardLayoutRead
{
    public function __construct(private ReportDatasetRead $datasets) {}

    public function options(): array
    {
        OwnerContext::assertResolvedOrExplicitGlobal(OwnerContext::resolve(), 'Dashboard viewing requires an owner context.');

        return SignalDashboard::query()->forOwner()->orderBy('name')->pluck('name', 'id')->all();
    }

    public function layout(string $id): array
    {
        OwnerContext::assertResolvedOrExplicitGlobal(OwnerContext::resolve(), 'Dashboard viewing requires an owner context.');
        if (! Str::isUuid($id)) {
            throw new InvalidArgumentException('Invalid dashboard identifier.');
        }

        $dashboard = SignalDashboard::query()->forOwner()->whereKey($id)->firstOrFail();

        return ['name' => $dashboard->name, 'widgets' => $dashboard->widgets];
    }

    public function render(string $id, string $from, string $until, ?string $propertyId, ?string $segmentId): array
    {
        $widgets = $this->layout($id)['widgets'];
        $reports = SavedSignalReport::query()->forOwner()->where('is_active', true)
            ->whereKey(array_column($widgets, 'report_id'))->get()->keyBy('id');
        $result = [];

        foreach ($widgets as $widget) {
            $report = $reports->get($widget['report_id']);
            $row = [...$widget, 'name' => $report->name ?? 'Unavailable report', 'property_id' => null, 'segment_id' => null];

            if ($report === null) {
                $result[] = [...$row, 'error' => 'The saved report is unavailable.'];

                continue;
            }

            if (($propertyId !== null && $report->tracked_property_id !== null && $propertyId !== $report->tracked_property_id)
                || ($segmentId !== null && $report->signal_segment_id !== null && $segmentId !== $report->signal_segment_id)) {
                $result[] = [...$row, 'error' => 'The dashboard filters conflict with this report scope.'];

                continue;
            }

            $row['property_id'] = $report->tracked_property_id ?? $propertyId;
            $row['segment_id'] = $report->signal_segment_id ?? $segmentId;

            try {
                $query = $report->queryForPeriod($from, $until, $propertyId, $segmentId);
                $current = $this->datasets->read($report->report_type, $report->id, $query, false);
                $previous = $widget['compare'] ? $this->datasets->read($report->report_type, $report->id, $query->previousPeriod(), false) : null;
                $result[] = [
                    ...$row,
                    'report_type' => $report->report_type,
                    'settings' => $report->normalizedSettings(),
                    'current' => $current,
                    'previous' => $previous,
                    'comparison' => $previous === null || $report->report_type !== 'event_explorer' ? null : AnalyticsComparison::summarize($query, $current, $previous),
                ];
            } catch (InvalidArgumentException | ModelNotFoundException) {
                $result[] = [...$row, 'error' => 'This report cannot run with the current filters.'];
            }
        }

        return $result;
    }
}
