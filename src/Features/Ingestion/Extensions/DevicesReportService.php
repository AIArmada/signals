<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Extensions;

use AIArmada\Signals\Contracts\ReportInterface;
use AIArmada\Signals\Features\Ingestion\Api\DevicesReportRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Queries\ReportActor;
use AIArmada\Signals\Features\Ingestion\Queries\ReportDateRange;
use AIArmada\Signals\Features\Ingestion\Queries\SignalSegmentReportFilter;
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
        return $this->baseQuery($trackedPropertyId, $from, $until, $signalSegmentId, $excludeBots)
            ->whereNotNull('device_type')
            ->selectRaw('device_type AS id')
            ->selectRaw('device_type')
            ->selectRaw('COUNT(*) as sessions')
            ->selectRaw('COUNT(DISTINCT (' . ReportActor::SESSION_KEY . ')) as visitors')
            ->groupBy('device_type')
            ->orderByDesc('sessions');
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
        return $this->baseQuery($trackedPropertyId, $from, $until, $signalSegmentId, $excludeBots)
            ->whereNotNull('browser')
            ->selectRaw('browser AS id')
            ->selectRaw('browser')
            ->selectRaw('COUNT(*) as sessions')
            ->selectRaw('COUNT(DISTINCT (' . ReportActor::SESSION_KEY . ')) as visitors')
            ->groupBy('browser')
            ->orderByDesc('sessions');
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
        return $this->baseQuery($trackedPropertyId, $from, $until, $signalSegmentId, $excludeBots)
            ->whereNotNull('os')
            ->selectRaw('os AS id')
            ->selectRaw('os')
            ->selectRaw('COUNT(*) as sessions')
            ->selectRaw('COUNT(DISTINCT (' . ReportActor::SESSION_KEY . ')) as visitors')
            ->groupBy('os')
            ->orderByDesc('sessions');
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
        return $this->baseQuery($trackedPropertyId, $from, $until, $signalSegmentId, $excludeBots)
            ->whereNotNull('device_brand')
            ->selectRaw('device_brand AS id')
            ->selectRaw('device_brand')
            ->selectRaw('MAX(device_model) as device_model')
            ->selectRaw('COUNT(*) as sessions')
            ->selectRaw('COUNT(DISTINCT (' . ReportActor::SESSION_KEY . ')) as visitors')
            ->groupBy('device_brand')
            ->orderByDesc('sessions');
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
        $base = $this->baseQuery($trackedPropertyId, $from, $until, $signalSegmentId, false);

        return [
            'sessions' => (int) (clone $base)->count(),
            'browsers' => (int) (clone $base)->whereNotNull('browser')->distinct()->count('browser'),
            'operating_systems' => (int) (clone $base)->whereNotNull('os')->distinct()->count('os'),
            'brands' => (int) (clone $base)->whereNotNull('device_brand')->distinct()->count('device_brand'),
            'bots' => (int) (clone $base)->whereNotNull('identified_as_bot_at')->count(),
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
        return $this->segmentReportFilter->applyToSessionQuery(SignalSession::query(), $signalSegmentId)
            ->when(
                filled($trackedPropertyId),
                fn (Builder $query): Builder => $query->where('tracked_property_id', $trackedPropertyId)
            )
            ->when(
                filled($from) || filled($until),
                fn (Builder $query): Builder => ReportDateRange::apply($query, 'started_at', $from, $until)
            )
            ->when(
                $excludeBots,
                fn (Builder $query): Builder => $query->whereNull('identified_as_bot_at')
            );
    }
}
