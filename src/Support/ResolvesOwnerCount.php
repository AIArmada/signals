<?php

declare(strict_types=1);

namespace AIArmada\Signals\Support;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;

trait ResolvesOwnerCount
{
    private function resolveOwnerCount(): int
    {
        if (OwnerContext::isExplicitGlobal() || OwnerContext::resolve() !== null) {
            return 1;
        }

        if (! OwnerScopeConfigFactory::forModelClass(TrackedProperty::class)->enabled) {
            return 1;
        }

        $model = new TrackedProperty;
        $connection = $model->getConnection();

        $distinctOwners = $connection->table($model->getTable())
            ->select(['owner_type', 'owner_id'])
            ->distinct();

        return max(1, (int) $connection->query()
            ->fromSub($distinctOwners, 'signal_prune_owners')
            ->count());
    }

    private function ownerSliceDeadlineNs(?int $deadlineNs, int $ownersRemaining): ?int
    {
        if ($deadlineNs === null) {
            return null;
        }

        $nowNs = (int) hrtime(true);
        $remainingNs = $deadlineNs - $nowNs;

        return $remainingNs <= 0
            ? $deadlineNs
            : $nowNs + intdiv($remainingNs, max(1, $ownersRemaining));
    }
}
