<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting;

use AIArmada\Signals\Contracts\ReportInterface;
use AIArmada\Signals\Features\Reporting\Actions\AdministerDashboardLayout;
use AIArmada\Signals\Features\Reporting\Actions\AdministerGoal;
use AIArmada\Signals\Features\Reporting\Actions\AdministerReportSchedule;
use AIArmada\Signals\Features\Reporting\Actions\AdministerSavedReport;
use AIArmada\Signals\Features\Reporting\Actions\AdministerSegment;
use AIArmada\Signals\Features\Reporting\Actions\AggregateDailyMetrics;
use AIArmada\Signals\Features\Reporting\Actions\AppendProjectionWork;
use AIArmada\Signals\Features\Reporting\Actions\DetachReportsFromProperty;
use AIArmada\Signals\Features\Reporting\Actions\InvalidateReportExports;
use AIArmada\Signals\Features\Reporting\Actions\PruneDailyMetrics;
use AIArmada\Signals\Features\Reporting\Actions\RequestReportExport;
use AIArmada\Signals\Features\Reporting\Api\DashboardLayoutAdministration;
use AIArmada\Signals\Features\Reporting\Api\DashboardLayoutRead;
use AIArmada\Signals\Features\Reporting\Api\DashboardRead;
use AIArmada\Signals\Features\Reporting\Api\DetachPropertyReports;
use AIArmada\Signals\Features\Reporting\Api\GoalAdministration;
use AIArmada\Signals\Features\Reporting\Api\InvalidatePropertyExports;
use AIArmada\Signals\Features\Reporting\Api\ProjectionHealth;
use AIArmada\Signals\Features\Reporting\Api\PruneRollups;
use AIArmada\Signals\Features\Reporting\Api\RecordProjectionWork;
use AIArmada\Signals\Features\Reporting\Api\ReportConfiguration;
use AIArmada\Signals\Features\Reporting\Api\ReportExportRead;
use AIArmada\Signals\Features\Reporting\Api\ReportExportRequest;
use AIArmada\Signals\Features\Reporting\Api\ReportScheduleAdministration;
use AIArmada\Signals\Features\Reporting\Api\ReportScheduleRead;
use AIArmada\Signals\Features\Reporting\Api\SavedReportAdministration;
use AIArmada\Signals\Features\Reporting\Api\SegmentAdministration;
use AIArmada\Signals\Features\Reporting\Api\SegmentOptions;
use AIArmada\Signals\Features\Reporting\Models\SavedSignalReport;
use AIArmada\Signals\Features\Reporting\Models\SignalSegment;
use AIArmada\Signals\Features\Reporting\Queries\ReadDashboardLayout;
use AIArmada\Signals\Features\Reporting\Queries\ReadProjectionHealth;
use AIArmada\Signals\Features\Reporting\Queries\ReadReportConfiguration;
use AIArmada\Signals\Features\Reporting\Queries\ReadReportExport;
use AIArmada\Signals\Features\Reporting\Queries\ReadReportSchedules;
use AIArmada\Signals\Features\Reporting\Queries\ReportRegistry;
use AIArmada\Signals\Features\Reporting\Queries\SignalsDashboardService;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(DashboardLayoutAdministration::class, AdministerDashboardLayout::class);
        $app->bind(DashboardLayoutRead::class, ReadDashboardLayout::class);
        $app->bind(ProjectionHealth::class, ReadProjectionHealth::class);
        $app->bind(ReportExportRequest::class, RequestReportExport::class);
        $app->bind(ReportExportRead::class, ReadReportExport::class);
        $app->bind(ReportScheduleAdministration::class, AdministerReportSchedule::class);
        $app->bind(ReportScheduleRead::class, ReadReportSchedules::class);
        $app->bind(RecordProjectionWork::class, AppendProjectionWork::class);
        $app->bind(PruneRollups::class, PruneDailyMetrics::class);
        $app->bind(InvalidatePropertyExports::class, InvalidateReportExports::class);

        $app->bind(SavedReportAdministration::class, AdministerSavedReport::class);
        $app->bind(SegmentAdministration::class, AdministerSegment::class);
        $app->bind(GoalAdministration::class, AdministerGoal::class);
        $app->singleton(DashboardRead::class, SignalsDashboardService::class);
        $app->scoped(ReadReportConfiguration::class);
        $app->bind(SegmentOptions::class, fn (Application $app): ReadReportConfiguration => $app->make(ReadReportConfiguration::class));
        $app->bind(ReportConfiguration::class, fn (Application $app): ReadReportConfiguration => $app->make(ReadReportConfiguration::class));
        $app->singleton(AggregateDailyMetrics::class);
        $app->bind(DetachPropertyReports::class, DetachReportsFromProperty::class);
        $app->singleton(ReportRegistry::class, function (Application $app): ReportRegistry {
            $registry = new ReportRegistry;

            foreach ($app->tagged(ReportInterface::class) as $report) {
                if ($report instanceof ReportInterface) {
                    $registry->register($report);
                }
            }

            return $registry;
        });
    }

    public function boot(): void
    {
        $forgetSaved = static function (SavedSignalReport $report): void {
            app(ReadReportConfiguration::class)->forgetSavedReport((string) $report->getKey(), $report->report_type);
        };
        SavedSignalReport::saved($forgetSaved);
        SavedSignalReport::deleted($forgetSaved);

        $forgetSegment = static function (SignalSegment $segment): void {
            app(ReadReportConfiguration::class)->forgetSegment((string) $segment->getKey());
        };
        SignalSegment::saved($forgetSegment);
        SignalSegment::deleted($forgetSegment);
    }
}
