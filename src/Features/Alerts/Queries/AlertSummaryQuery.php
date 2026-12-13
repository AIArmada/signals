<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Alerts\Queries;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Alerts\Api\AlertSummary;
use AIArmada\Signals\Features\Alerts\Models\SignalAlertLog;
use AIArmada\Signals\Features\Alerts\Models\SignalAlertRule;

final readonly class AlertSummaryQuery implements AlertSummary
{
    public function counts(?string $trackedPropertyId = null): array
    {
        if (SignalAlertRule::ownerScopingEnabled()) {
            OwnerContext::assertResolvedOrExplicitGlobal(
                OwnerContext::resolve(),
                'Alert summary requires owner context.',
            );
        }

        $rules = SignalAlertRule::query()->where('is_active', true);
        $logs = SignalAlertLog::query()->whereNull('read_at');

        if ($trackedPropertyId !== null) {
            $rules->where('tracked_property_id', $trackedPropertyId);
            $logs->where('tracked_property_id', $trackedPropertyId);
        }

        $rulesQuery = $rules->selectRaw('COUNT(*)')->toBase();
        $logsQuery = $logs->selectRaw('COUNT(*)')->toBase();
        $connection = $rulesQuery->getConnection();
        $row = $connection->selectOne(
            'SELECT (' . $rulesQuery->toSql() . ') AS active_alert_rules, (' . $logsQuery->toSql() . ') AS unread_alerts',
            [...$rulesQuery->getBindings(), ...$logsQuery->getBindings()],
        );

        return [
            'active_alert_rules' => (int) ($row->active_alert_rules ?? 0),
            'unread_alerts' => (int) ($row->unread_alerts ?? 0),
        ];
    }
}
