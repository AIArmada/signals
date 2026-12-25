<?php

declare(strict_types=1);

namespace AIArmada\Signals;

use AIArmada\CommerceSupport\Authorization\PermissionCatalog;
use AIArmada\Signals\Authorization\SignalPermission;
use AIArmada\Signals\Contracts\AlertTransport;
use AIArmada\Signals\Contracts\ReportReadyTransport;
use AIArmada\Signals\Contracts\ReverseGeocoderContract;
use AIArmada\Signals\Contracts\UserAgentParser;
use AIArmada\Signals\Drivers\DefaultAlertTransport;
use AIArmada\Signals\Drivers\MatomoUserAgentParser;
use AIArmada\Signals\Drivers\NominatimGeocoder;
use AIArmada\Signals\Features\Alerts\EntryPoints\Console\ProcessSignalAlertsCommand;
use AIArmada\Signals\Features\Alerts\Models\SignalAlertDelivery;
use AIArmada\Signals\Features\Alerts\Models\SignalAlertLog;
use AIArmada\Signals\Features\Alerts\Models\SignalAlertRule;
use AIArmada\Signals\Features\Ingestion\EntryPoints\Console\CapturePageSnapshotsCommand;
use AIArmada\Signals\Features\Ingestion\EntryPoints\Console\CleanUpPageSnapshotsCommand;
use AIArmada\Signals\Features\Ingestion\EntryPoints\Console\DiscoverSignalCatalogCommand;
use AIArmada\Signals\Features\Ingestion\EntryPoints\Console\ProcessSignalInboxCommand;
use AIArmada\Signals\Features\Ingestion\EntryPoints\Console\PruneSignalsCommand;
use AIArmada\Signals\Features\Ingestion\EntryPoints\Console\SignalsHealthCommand;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalInteractionRule;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\EntryPoints\Console\AggregateDailyMetricsCommand;
use AIArmada\Signals\Features\Reporting\EntryPoints\Console\CleanupReportExportArtifactsCommand;
use AIArmada\Signals\Features\Reporting\EntryPoints\Console\ProcessReportExportsCommand;
use AIArmada\Signals\Features\Reporting\EntryPoints\Console\ProcessSignalProjectionsCommand;
use AIArmada\Signals\Features\Reporting\Models\SavedSignalReport;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyMetric;
use AIArmada\Signals\Features\Reporting\Models\SignalGoal;
use AIArmada\Signals\Features\Reporting\Models\SignalSegment;
use AIArmada\Signals\Support\Http\ClientIpResolver;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class SignalsServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('signals')
            ->hasConfigFile()
            ->hasTranslations()
            ->hasViews()
            ->runsMigrations()
            ->hasCommand(AggregateDailyMetricsCommand::class)
            ->hasCommand(ProcessSignalAlertsCommand::class)
            ->hasCommand(PruneSignalsCommand::class)
            ->hasCommand(ProcessSignalInboxCommand::class)
            ->hasCommand(ProcessSignalProjectionsCommand::class)
            ->hasCommand(ProcessReportExportsCommand::class)
            ->hasCommand(CleanupReportExportArtifactsCommand::class)
            ->hasCommand(SignalsHealthCommand::class)
            ->hasCommand(DiscoverSignalCatalogCommand::class)
            ->hasCommand(CapturePageSnapshotsCommand::class)
            ->hasCommand(CleanUpPageSnapshotsCommand::class);

        if ($this->app->runningInConsole()) {
            $package->discoversMigrations();
        }
    }

    public function packageRegistered(): void
    {
        $this->app->bind(AlertTransport::class, DefaultAlertTransport::class);
        $this->app->bind(ReportReadyTransport::class, DefaultAlertTransport::class);
        $this->app->bind(ReverseGeocoderContract::class, NominatimGeocoder::class);
        $this->app->singleton(UserAgentParser::class, MatomoUserAgentParser::class);

        $this->app->register(Features\Alerts\FeatureServiceProvider::class);
        $this->app->register(Features\Browser\FeatureServiceProvider::class);
        $this->app->register(Features\Ingestion\FeatureServiceProvider::class);
        $this->app->register(Features\Reporting\FeatureServiceProvider::class);

    }

    public function packageBooted(): void
    {
        if ($this->app->bound(PermissionCatalog::class)) {
            $this->app->make(PermissionCatalog::class)->registerEnum(SignalPermission::class, 'Signals');
        }

        $this->registerIngestionRateLimiter();
        $this->registerMorphMap();
        $this->loadRoutesFrom(__DIR__ . '/Features/Browser/Routes/api.php');
        $this->loadRoutesFrom(__DIR__ . '/Features/Browser/Routes/web.php');
        $this->loadRoutesFrom(__DIR__ . '/Features/Ingestion/Routes/api.php');
        $this->loadRoutesFrom(__DIR__ . '/Features/Reporting/Routes/api.php');
    }

    private function registerIngestionRateLimiter(): void
    {
        RateLimiter::for('signals-collect', static function (Request $request): array {
            $limit = max(1, (int) config('signals.ingestion.browser.ip_ceiling_per_minute', 15000));
            $propertyLimit = max(1, (int) config('signals.ingestion.browser.property_rate_limit_per_minute', 30000));

            $writeKey = $request->input('write_key');
            $writeKey = is_string($writeKey) ? $writeKey : '';
            $clientIpHash = hash('sha256', ClientIpResolver::fromRequest($request) ?? 'unknown');

            return [
                Limit::perMinute($limit)->by('signals:collect:ip:' . $clientIpHash),
                Limit::perMinute($propertyLimit)->by('signals:collect:write-key:' . hash('sha256', $writeKey)),
            ];
        });
    }

    private function registerMorphMap(): void
    {
        Relation::morphMap([
            'tracked_property' => TrackedProperty::class,
            'signal_session' => SignalSession::class,
            'signal_event' => SignalEvent::class,
            'signal_identity' => SignalIdentity::class,
            'signal_goal' => SignalGoal::class,
            'signal_daily_metric' => SignalDailyMetric::class,
            'signal_interaction_rule' => SignalInteractionRule::class,
            'signal_alert_rule' => SignalAlertRule::class,
            'signal_alert_log' => SignalAlertLog::class,
            'signal_alert_delivery' => SignalAlertDelivery::class,
            'signal_segment' => SignalSegment::class,
            'saved_signal_report' => SavedSignalReport::class,
        ]);
    }
}
