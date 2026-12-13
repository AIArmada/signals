<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Reporting\Api\DetachPropertyReports;
use AIArmada\Signals\Features\Reporting\Api\InvalidatePropertyExports;
use AIArmada\Signals\Features\Reporting\Models\SavedSignalReport;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyActor;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyMetric;
use AIArmada\Signals\Features\Reporting\Models\SignalGoal;
use AIArmada\Signals\Features\Reporting\Models\SignalHourlyActor;
use AIArmada\Signals\Features\Reporting\Models\SignalHourlyMetric;
use AIArmada\Signals\Features\Reporting\Models\SignalProjectionWork;
use AIArmada\Signals\Features\Reporting\Models\SignalReportSchedule;

final readonly class DetachReportsFromProperty implements DetachPropertyReports
{
    public function detach(string $trackedPropertyId): void
    {
        (new SignalGoal)->getConnection()->transaction(function () use ($trackedPropertyId): void {
            $goals = SignalGoal::query()->where('tracked_property_id', $trackedPropertyId);
            $reports = SavedSignalReport::query()->where('tracked_property_id', $trackedPropertyId);
            $metrics = SignalDailyMetric::query()->where('tracked_property_id', $trackedPropertyId);

            if (SignalGoal::ownerScopingEnabled()) {
                $owner = OwnerContext::resolve();
                OwnerContext::assertResolvedOrExplicitGlobal($owner, 'Detaching reports requires owner context.');
                $goals->forOwner($owner, includeGlobal: false);
                $reports->forOwner($owner, includeGlobal: false);
                $metrics->forOwner($owner, includeGlobal: false);
            }

            $goals->update(['tracked_property_id' => null]);
            $reports->update(['tracked_property_id' => null]);
            $metrics->delete();
            SignalDailyActor::query()->forOwner()->where('tracked_property_id', $trackedPropertyId)->delete();
            SignalHourlyMetric::query()->forOwner()->where('tracked_property_id', $trackedPropertyId)->delete();
            SignalHourlyActor::query()->forOwner()->where('tracked_property_id', $trackedPropertyId)->delete();
            SignalProjectionWork::query()->forOwner()->where('tracked_property_id', $trackedPropertyId)->delete();
            SignalReportSchedule::query()->forOwner()->where('tracked_property_id', $trackedPropertyId)->delete();
            app(InvalidatePropertyExports::class)->invalidate($trackedPropertyId);
        });
    }
}
