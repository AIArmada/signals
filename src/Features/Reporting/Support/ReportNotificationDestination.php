<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Support;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Authorization\SignalPermission;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExport;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

final class ReportNotificationDestination
{
    /** @return array<string, mixed> */
    public static function resolve(Model $requester, string $channel, string $key): array
    {
        $permission = SignalPermission::forChannel($channel);

        if ($permission === null || preg_match('/\\A[a-zA-Z0-9_-]{1,64}\\z/', $key) !== 1
            || ! Gate::forUser($requester)->allows($permission)) {
            throw new InvalidArgumentException('Report notification channel is unavailable.');
        }

        $owner = OwnerContext::resolve();
        OwnerContext::assertResolvedOrExplicitGlobal($owner, 'Report notification requires an owner context.');
        $owner = SignalReportExport::ownerScopeConfig()->enabled ? $owner : null;
        $destination = config('signals.reporting.notifications.destinations.' . $channel . '.' . $key);

        if (! is_array($destination) || ! array_key_exists('owner_type', $destination) || ! array_key_exists('owner_id', $destination)
            || $destination['owner_type'] !== $owner?->getMorphClass()
            || $destination['owner_id'] !== ($owner === null ? null : (string) $owner->getKey())) {
            throw new InvalidArgumentException('Report notification destination is unavailable.');
        }

        return $destination;
    }
}
