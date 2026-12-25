<?php

declare(strict_types=1);

namespace AIArmada\Signals\Authorization;

use AIArmada\CommerceSupport\Authorization\Contracts\DescribesPermission;

enum SignalPermission: string implements DescribesPermission
{
    case ReportView = 'signal-report.view';
    case ReportExport = 'signal-report.export';
    case ReportSchedule = 'signal-report.schedule';
    case DeliverEmail = 'signal-report.deliver.email';
    case DeliverSlack = 'signal-report.deliver.slack';
    case DeliverWebhook = 'signal-report.deliver.webhook';
    case SubjectView = 'signal-subject.view';
    case DashboardManage = 'signal-dashboard.manage';
    case HeatmapCapture = 'signal-report.heatmap.capture';

    public function label(): string
    {
        return match ($this) {
            self::ReportView => 'View signal reports',
            self::ReportExport => 'Export signal reports',
            self::ReportSchedule => 'Schedule signal reports',
            self::DeliverEmail => 'Deliver signal reports by email',
            self::DeliverSlack => 'Deliver signal reports by Slack',
            self::DeliverWebhook => 'Deliver signal reports by webhook',
            self::SubjectView => 'View signal subjects',
            self::DashboardManage => 'Manage signal dashboards',
            self::HeatmapCapture => 'Capture signal page snapshots',
        };
    }

    public static function forChannel(string $channel): ?self
    {
        return match ($channel) {
            'email' => self::DeliverEmail,
            'slack' => self::DeliverSlack,
            'webhook' => self::DeliverWebhook,
            default => null,
        };
    }
}
