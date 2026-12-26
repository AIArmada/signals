<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion;

use AIArmada\Signals\Contracts\PrivacyPolicyResolver;
use AIArmada\Signals\Contracts\ReportInterface;
use AIArmada\Signals\Contracts\ReverseGeocoderContract;
use AIArmada\Signals\Contracts\SignalLocationResolverContract;
use AIArmada\Signals\Features\Ingestion\Actions\AcceptSignalInbox;
use AIArmada\Signals\Features\Ingestion\Actions\AdministerInteractionRule;
use AIArmada\Signals\Features\Ingestion\Actions\AdministerTrackedProperty;
use AIArmada\Signals\Features\Ingestion\Actions\CommerceSignalsRecorder;
use AIArmada\Signals\Features\Ingestion\Actions\IngestSignal;
use AIArmada\Signals\Features\Ingestion\Actions\LinkSignalIdentity;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalSubject;
use AIArmada\Signals\Features\Ingestion\Actions\Recorders\AffiliateNetworkSignalRecorder;
use AIArmada\Signals\Features\Ingestion\Actions\RequestPageSnapshot;
use AIArmada\Signals\Features\Ingestion\Actions\ResolveBrowserProperty;
use AIArmada\Signals\Features\Ingestion\Actions\ResolveTrackedProperty;
use AIArmada\Signals\Features\Ingestion\Actions\SignalLocationResolverPipeline;
use AIArmada\Signals\Features\Ingestion\Api\AcquisitionReportRead;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsRead;
use AIArmada\Signals\Features\Ingestion\Api\BrowserInteractionRules;
use AIArmada\Signals\Features\Ingestion\Api\BrowserPropertyResolver;
use AIArmada\Signals\Features\Ingestion\Api\ConsentAdministration;
use AIArmada\Signals\Features\Ingestion\Api\ConsentRead;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Api\ContentPerformanceReportRead;
use AIArmada\Signals\Features\Ingestion\Api\ConversionFunnelReportRead;
use AIArmada\Signals\Features\Ingestion\Api\DailyTelemetryRead;
use AIArmada\Signals\Features\Ingestion\Api\DevicesReportRead;
use AIArmada\Signals\Features\Ingestion\Api\EventMetricQuery;
use AIArmada\Signals\Features\Ingestion\Api\EventPropertyLookup;
use AIArmada\Signals\Features\Ingestion\Api\FirstPathVisitRead;
use AIArmada\Signals\Features\Ingestion\Api\GoalsReportRead;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapRead;
use AIArmada\Signals\Features\Ingestion\Api\IdentityLinkAdministration;
use AIArmada\Signals\Features\Ingestion\Api\IngestionHealthRead;
use AIArmada\Signals\Features\Ingestion\Api\InteractionRuleAdministration;
use AIArmada\Signals\Features\Ingestion\Api\JourneyReportRead;
use AIArmada\Signals\Features\Ingestion\Api\LiveActivityReportRead;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotAdministration;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotRead;
use AIArmada\Signals\Features\Ingestion\Api\PrivacyPostureRead;
use AIArmada\Signals\Features\Ingestion\Api\PropertyAdministration;
use AIArmada\Signals\Features\Ingestion\Api\ReportDatasetRead;
use AIArmada\Signals\Features\Ingestion\Api\RetentionReportRead;
use AIArmada\Signals\Features\Ingestion\Api\SignalIngestion;
use AIArmada\Signals\Features\Ingestion\Api\SubjectAdministration;
use AIArmada\Signals\Features\Ingestion\Api\SubjectExplorerRead;
use AIArmada\Signals\Features\Ingestion\Api\TelemetryRead;
use AIArmada\Signals\Features\Ingestion\Api\TrustedSignalAcceptance;
use AIArmada\Signals\Features\Ingestion\Contracts\PageSnapshotRenderer;
use AIArmada\Signals\Features\Ingestion\Contracts\PageSnapshotStorage;
use AIArmada\Signals\Features\Ingestion\Drivers\ChromiumPageSnapshotRenderer;
use AIArmada\Signals\Features\Ingestion\Drivers\LaravelPageSnapshotStorage;
use AIArmada\Signals\Features\Ingestion\Extensions\AcquisitionReportService;
use AIArmada\Signals\Features\Ingestion\Extensions\ContentPerformanceReportService;
use AIArmada\Signals\Features\Ingestion\Extensions\ConversionFunnelReportService;
use AIArmada\Signals\Features\Ingestion\Extensions\DevicesReportService;
use AIArmada\Signals\Features\Ingestion\Extensions\EventExplorerReport;
use AIArmada\Signals\Features\Ingestion\Extensions\GoalsReportService;
use AIArmada\Signals\Features\Ingestion\Extensions\JourneyReportService;
use AIArmada\Signals\Features\Ingestion\Extensions\LiveActivityReportService;
use AIArmada\Signals\Features\Ingestion\Extensions\PageViewReportService;
use AIArmada\Signals\Features\Ingestion\Extensions\RetentionReportService;
use AIArmada\Signals\Features\Ingestion\Models\SignalInteractionRule;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Queries\ActiveBrowserInteractionRules;
use AIArmada\Signals\Features\Ingestion\Queries\CalculateEventMetric;
use AIArmada\Signals\Features\Ingestion\Queries\FindEventProperty;
use AIArmada\Signals\Features\Ingestion\Queries\ReadAnalytics;
use AIArmada\Signals\Features\Ingestion\Queries\ReadDailyTelemetry;
use AIArmada\Signals\Features\Ingestion\Queries\ReadFirstPathVisit;
use AIArmada\Signals\Features\Ingestion\Queries\ReadHeatmaps;
use AIArmada\Signals\Features\Ingestion\Queries\ReadIngestionHealth;
use AIArmada\Signals\Features\Ingestion\Queries\ReadPageSnapshots;
use AIArmada\Signals\Features\Ingestion\Queries\ReadPrivacyPosture;
use AIArmada\Signals\Features\Ingestion\Queries\ReadReportDataset;
use AIArmada\Signals\Features\Ingestion\Queries\ReadSignalConsent;
use AIArmada\Signals\Features\Ingestion\Queries\ReadSubjectExplorer;
use AIArmada\Signals\Features\Ingestion\Queries\ReadTelemetry;
use AIArmada\Signals\Features\Ingestion\Support\BrowserContextCache;
use AIArmada\Signals\Features\Ingestion\Support\CommerceSignalsIntegrationRegistrar;
use AIArmada\Signals\Features\Ingestion\Support\ConfigPrivacyPolicyResolver;
use AIArmada\Signals\Features\Ingestion\Support\RequestConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Support\VerifiedSignalContexts;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->scoped(VerifiedSignalContexts::class);
        $app->scoped(BrowserContextCache::class);
        $app->bindIf(ConsentTokenResolver::class, RequestConsentTokenResolver::class);
        $app->bind(ConsentRead::class, ReadSignalConsent::class);
        $app->bind(ConsentAdministration::class, ManageSignalConsent::class);
        $app->bind(SubjectAdministration::class, ManageSignalSubject::class);
        $app->bind(IdentityLinkAdministration::class, LinkSignalIdentity::class);
        $app->bind(AnalyticsRead::class, ReadAnalytics::class);
        $app->bind(ReportDatasetRead::class, ReadReportDataset::class);
        $app->bind(FirstPathVisitRead::class, ReadFirstPathVisit::class);
        $app->bind(HeatmapRead::class, ReadHeatmaps::class);
        $app->bind(PageSnapshotRead::class, ReadPageSnapshots::class);
        $app->bind(PageSnapshotAdministration::class, RequestPageSnapshot::class);
        $app->bind(PageSnapshotRenderer::class, ChromiumPageSnapshotRenderer::class);
        $app->bind(PageSnapshotStorage::class, LaravelPageSnapshotStorage::class);
        $app->bind(IngestionHealthRead::class, ReadIngestionHealth::class);
        $app->bind(PrivacyPolicyResolver::class, ConfigPrivacyPolicyResolver::class);
        $app->bind(PrivacyPostureRead::class, ReadPrivacyPosture::class);
        $app->bind(SubjectExplorerRead::class, ReadSubjectExplorer::class);
        $app->bind(TrustedSignalAcceptance::class, IngestSignal::class);

        $app->tag([
            AcquisitionReportService::class,
            ConversionFunnelReportService::class,
            RetentionReportService::class,
            JourneyReportService::class,
            PageViewReportService::class,
            ContentPerformanceReportService::class,
            DevicesReportService::class,
            GoalsReportService::class,
            LiveActivityReportService::class,
            EventExplorerReport::class,
        ], ReportInterface::class);

        $app->bind(GoalsReportRead::class, GoalsReportService::class);
        $app->bind(RetentionReportRead::class, RetentionReportService::class);
        $app->bind(ConversionFunnelReportRead::class, ConversionFunnelReportService::class);
        $app->bind(DevicesReportRead::class, DevicesReportService::class);
        $app->bind(JourneyReportRead::class, JourneyReportService::class);
        $app->bind(LiveActivityReportRead::class, LiveActivityReportService::class);
        $app->bind(AcquisitionReportRead::class, AcquisitionReportService::class);
        $app->bind(ContentPerformanceReportRead::class, ContentPerformanceReportService::class);
        $app->bind(DailyTelemetryRead::class, ReadDailyTelemetry::class);
        $app->bind(TelemetryRead::class, ReadTelemetry::class);
        $app->bind(BrowserInteractionRules::class, ActiveBrowserInteractionRules::class);
        $app->bind(EventPropertyLookup::class, FindEventProperty::class);
        $app->bind(EventMetricQuery::class, CalculateEventMetric::class);
        $app->bind(InteractionRuleAdministration::class, AdministerInteractionRule::class);
        $app->bind(PropertyAdministration::class, AdministerTrackedProperty::class);
        $app->bind(SignalIngestion::class, IngestSignal::class);
        $app->scoped(CommerceSignalsRecorder::class, static fn ($app): CommerceSignalsRecorder => new CommerceSignalsRecorder(
            $app->make(ResolveTrackedProperty::class),
            $app->make(AcceptSignalInbox::class),
            $app->make(ConsentTokenResolver::class),
            static fn (): AffiliateNetworkSignalRecorder => $app->make(AffiliateNetworkSignalRecorder::class),
        ));
        $app->bind(BrowserPropertyResolver::class, ResolveBrowserProperty::class);
        $app->singleton(SignalLocationResolverPipeline::class, function ($app): SignalLocationResolverPipeline {
            $pipeline = new SignalLocationResolverPipeline;
            $pipeline->registerGeocoder($app->make(ReverseGeocoderContract::class));

            if ($app->bound(SignalLocationResolverContract::class)) {
                $pipeline->registerResolver($app->make(SignalLocationResolverContract::class));
            }

            return $pipeline;
        });
    }

    public function boot(): void
    {
        $app = $this->app;

        $app->make(CommerceSignalsIntegrationRegistrar::class)->boot();

        TrackedProperty::saved(function (TrackedProperty $property): void {
            $this->invalidateTrackedProperty($property);
        });

        TrackedProperty::deleted(function (TrackedProperty $property): void {
            $this->invalidateTrackedProperty($property);
        });

        SignalInteractionRule::saved(function (SignalInteractionRule $rule): void {
            $this->invalidateInteractionRule($rule);
        });

        SignalInteractionRule::deleted(function (SignalInteractionRule $rule): void {
            $this->invalidateInteractionRule($rule);
        });
    }

    private function invalidateTrackedProperty(TrackedProperty $property): void
    {
        $propertyId = (string) $property->getKey();
        ResolveBrowserProperty::forgetCached($property->owner_type, $property->owner_id);
        $cache = $this->app->make(BrowserContextCache::class);
        $cache->forgetProperty($propertyId);
        $cache->forgetConsent($propertyId);
    }

    private function invalidateInteractionRule(SignalInteractionRule $rule): void
    {
        ActiveBrowserInteractionRules::forgetCached($rule->owner_type, $rule->owner_id);
    }
}
