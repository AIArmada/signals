<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Reporting\Api\DashboardLayoutAdministration;
use AIArmada\Signals\Features\Reporting\Models\SavedSignalReport;
use AIArmada\Signals\Features\Reporting\Models\SignalDashboard;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class AdministerDashboardLayout implements DashboardLayoutAdministration
{
    public function save(?string $id, string $name, array $widgets): string
    {
        OwnerContext::assertResolvedOrExplicitGlobal(OwnerContext::resolve(), 'Dashboard administration requires an owner context.');
        if ($id !== null && ! Str::isUuid($id)) {
            throw new InvalidArgumentException('Invalid dashboard identifier.');
        }

        $name = mb_trim($name);

        if ($name === '' || mb_strlen($name) > 100 || $widgets === [] || count($widgets) > 12 || ! array_is_list($widgets)) {
            throw new InvalidArgumentException('A dashboard requires a name and one to twelve widgets.');
        }

        return (new SignalDashboard)->getConnection()->transaction(function () use ($id, $name, $widgets): string {
            $normalized = [];
            $reportIds = [];

            foreach ($widgets as $widget) {
                if (! is_array($widget) || ! is_string($widget['report_id'] ?? null) || ! Str::isUuid($widget['report_id'])
                    || ! in_array($widget['width'] ?? null, [1, 2, '1', '2'], true) || ! is_bool($widget['compare'] ?? null)) {
                    throw new InvalidArgumentException('Invalid dashboard widget.');
                }

                $reportIds[] = $widget['report_id'];
                $normalized[] = ['report_id' => $widget['report_id'], 'width' => (int) $widget['width'], 'compare' => $widget['compare']];
            }

            $uniqueReportIds = array_values(array_unique($reportIds));
            $foundReportIds = SavedSignalReport::query()->forOwner()->where('report_type', 'event_explorer')->where('is_active', true)
                ->whereKey($uniqueReportIds)->pluck('id')->all();

            if (count($foundReportIds) !== count($uniqueReportIds)) {
                $missingReportId = array_values(array_diff($uniqueReportIds, $foundReportIds))[0] ?? null;

                if ($missingReportId === null) {
                    throw new ModelNotFoundException;
                }

                throw (new ModelNotFoundException)->setModel(SavedSignalReport::class, $missingReportId);
            }

            $dashboard = $id === null ? new SignalDashboard : SignalDashboard::query()->forOwner()->whereKey($id)->lockForUpdate()->firstOrFail();

            if ($id === null && SignalDashboard::ownerScopeConfig()->enabled) {
                $owner = OwnerContext::resolveConfigured(SignalDashboard::ownerScopeConfig());

                if ($owner !== null) {
                    $dashboard->owner()->associate($owner);
                }
            }

            $dashboard->fill(['name' => $name, 'widgets' => $normalized])->save();

            return $dashboard->id;
        }, attempts: 3);
    }

    public function delete(string $id): void
    {
        OwnerContext::assertResolvedOrExplicitGlobal(OwnerContext::resolve(), 'Dashboard administration requires an owner context.');
        if (! Str::isUuid($id)) {
            throw new InvalidArgumentException('Invalid dashboard identifier.');
        }

        (new SignalDashboard)->getConnection()->transaction(function () use ($id): void {
            SignalDashboard::query()->forOwner()->whereKey($id)->lockForUpdate()->firstOrFail()->delete();
        }, attempts: 3);
    }
}
