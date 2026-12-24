<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Extensions;

use AIArmada\Signals\Contracts\ReportInterface;
use AIArmada\Signals\Features\Ingestion\Api\DevicesReportRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Queries\ReportActor;
use AIArmada\Signals\Features\Ingestion\Queries\ReportDateRange;
use AIArmada\Signals\Features\Ingestion\Queries\SignalSegmentReportFilter;
use AIArmada\Signals\Support\ReportingPrivacy;
use Illuminate\Database\Eloquent\Builder;

final class DevicesReportService implements DevicesReportRead, ReportInterface
{
    public function type(): string
    {
        return 'devices';
    }

    public function name(): string
    {
        return 'Devices';
    }

    public function __construct(private readonly SignalSegmentReportFilter $segmentReportFilter) {}

    /**
     * @return Builder<SignalSession>
     */
    public function getDeviceTypeQuery(
        ?string $trackedPropertyId = null,
        ?string $from = null,
        ?string $until = null,
        ?string $signalSegmentId = null,
        bool $excludeBots = true,
    ): Builder {
        $query = $this->baseQuery($trackedPropertyId, $from, $until, $signalSegmentId, $excludeBots)
            ->whereNotNull('device_type')
            ->selectRaw('device_type AS id')
            ->selectRaw('device_type')
            ->selectRaw('COUNT(*) as sessions')
            ->selectRaw('COUNT(DISTINCT (' . ReportActor::SESSION_KEY . ')) as visitors')
            ->groupBy('device_type')
            ->orderByDesc('sessions');

        return $this->applyCohortSuppression($query);
    }

    /**
     * @return Builder<SignalSession>
     */
    public function getBrowserQuery(
        ?string $trackedPropertyId = null,
        ?string $from = null,
        ?string $until = null,
        ?string $signalSegmentId = null,
        bool $excludeBots = true,
    ): Builder {
        $query = $this->baseQuery($trackedPropertyId, $from, $until, $signalSegmentId, $excludeBots)
            ->whereNotNull('browser')
            ->selectRaw('browser AS id')
            ->selectRaw('browser')
            ->selectRaw('COUNT(*) as sessions')
            ->selectRaw('COUNT(DISTINCT (' . ReportActor::SESSION_KEY . ')) as visitors')
            ->groupBy('browser')
            ->orderByDesc('sessions');

        return $this->applyCohortSuppression($query);
    }

    /**
     * @return Builder<SignalSession>
     */
    public function getOsQuery(
        ?string $trackedPropertyId = null,
        ?string $from = null,
        ?string $until = null,
        ?string $signalSegmentId = null,
        bool $excludeBots = true,
    ): Builder {
        $query = $this->baseQuery($trackedPropertyId, $from, $until, $signalSegmentId, $excludeBots)
            ->whereNotNull('os')
            ->selectRaw('os AS id')
            ->selectRaw('os')
            ->selectRaw('COUNT(*) as sessions')
            ->selectRaw('COUNT(DISTINCT (' . ReportActor::SESSION_KEY . ')) as visitors')
            ->groupBy('os')
            ->orderByDesc('sessions');

        return $this->applyCohortSuppression($query);
    }

    /**
     * @return Builder<SignalSession>
     */
    public function getBrandModelQuery(
        ?string $trackedPropertyId = null,
        ?string $from = null,
        ?string $until = null,
        ?string $signalSegmentId = null,
        bool $excludeBots = true,
    ): Builder {
        $query = $this->baseQuery($trackedPropertyId, $from, $until, $signalSegmentId, $excludeBots)
            ->whereNotNull('device_brand')
            ->selectRaw('device_brand AS id')
            ->selectRaw('device_brand')
            ->selectRaw('MAX(device_model) as device_model')
            ->selectRaw('COUNT(*) as sessions')
            ->selectRaw('COUNT(DISTINCT (' . ReportActor::SESSION_KEY . ')) as visitors')
            ->groupBy('device_brand')
            ->orderByDesc('sessions');

        return $this->applyCohortSuppression($query);
    }

    /**
     * @return array{sessions:int,browsers:int,operating_systems:int,brands:int,bots:int}
     */
    public function summary(
        ?string $trackedPropertyId = null,
        ?string $from = null,
        ?string $until = null,
        ?string $signalSegmentId = null,
    ): array {
        $row = $this->baseQuery($trackedPropertyId, $from, $until, $signalSegmentId, false)->toBase()
            ->selectRaw('COUNT(*) as sessions')
            ->selectRaw('COUNT(DISTINCT browser) as browsers')
            ->selectRaw('COUNT(DISTINCT os) as operating_systems')
            ->selectRaw('COUNT(DISTINCT device_brand) as brands')
            ->selectRaw('COUNT(identified_as_bot_at) as bots')
            ->first();

        return [
            'sessions' => (int) ($row->sessions ?? 0),
            'browsers' => (int) ($row->browsers ?? 0),
            'operating_systems' => (int) ($row->operating_systems ?? 0),
            'brands' => (int) ($row->brands ?? 0),
            'bots' => (int) ($row->bots ?? 0),
        ];
    }

    /**
     * @return Builder<SignalSession>
     */
    private function baseQuery(
        ?string $trackedPropertyId,
        ?string $from,
        ?string $until,
        ?string $signalSegmentId,
        bool $excludeBots,
    ): Builder {
        $query = $this->segmentReportFilter->applyToSessionQuery(SignalSession::query(), $signalSegmentId, $trackedPropertyId);
        ReportDateRange::forPropertyId($query, 'started_at', $from, $until, $trackedPropertyId);

        return $query
            ->when(
                $excludeBots,
                fn (Builder $query): Builder => $query->whereNull('identified_as_bot_at')
            );
    }

    /**
     * @param  Builder<SignalSession>  $query
     * @return Builder<SignalSession>
     */
    private function applyCohortSuppression(Builder $query): Builder
    {
        if (ReportingPrivacy::appliesToAllBreakdowns()) {
            $query->havingRaw('COUNT(DISTINCT (' . ReportActor::SESSION_COHORT_ACTOR_KEY . ')) >= ?', [ReportingPrivacy::minCohortSize()]);
        }

        return $query;
    }
}
