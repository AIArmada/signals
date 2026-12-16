<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Alerts\Actions;

use AIArmada\Signals\Features\Alerts\Api\PruneAlertHistory;
use AIArmada\Signals\Features\Alerts\Models\SignalAlertDelivery;
use AIArmada\Signals\Features\Alerts\Models\SignalAlertLog;
use Carbon\CarbonImmutable;

final readonly class PruneAlertRecords implements PruneAlertHistory
{
    public function prune(?string $propertyId, CarbonImmutable $logsBefore, CarbonImmutable $deliveriesBefore, int $limit): int
    {
        return (new SignalAlertLog)->getConnection()->transaction(function () use ($propertyId, $logsBefore, $deliveriesBefore, $limit): int {
            $logs = SignalAlertLog::query()->forOwner()->where('tracked_property_id', $propertyId);
            $deliveries = SignalAlertDelivery::query()->forOwner()
                ->whereIn('signal_alert_log_id', (clone $logs)->select('id'))
                ->whereIn('status', ['sent', 'dead'])
                ->where('created_at', '<', $deliveriesBefore);
            $ids = (clone $deliveries)->orderBy('created_at')->orderBy('id')->limit($limit)->lock('FOR UPDATE SKIP LOCKED')->pluck('id');
            $count = $deliveries->whereIn('id', $ids)->delete();

            $expired = $logs->where('created_at', '<', $logsBefore)->whereDoesntHave('deliveries');
            $ids = (clone $expired)->orderBy('created_at')->orderBy('id')->limit($limit)->lock('FOR UPDATE SKIP LOCKED')->pluck('id');

            return $count + $expired->whereIn('id', $ids)->delete();
        });
    }
}
