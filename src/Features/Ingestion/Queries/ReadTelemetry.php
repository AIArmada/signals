<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Queries;

use AIArmada\CommerceSupport\Support\LikeSearch;
use AIArmada\Signals\Features\Ingestion\Api\PropertyDetails;
use AIArmada\Signals\Features\Ingestion\Api\TelemetryRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\SignalOwnershipGuard;
use AIArmada\Signals\Support\SignalCurrency;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final readonly class ReadTelemetry implements TelemetryRead
{
    public function propertyOptions(): array
    {
        return TrackedProperty::query()->forOwner()->orderBy('name')->pluck('name', 'id')->all();
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     */
    public function constrainToOwnedProperties(Builder $query, string $propertyColumn): void
    {
        $query->whereIn($propertyColumn, TrackedProperty::query()->forOwner()->select('id')->toBase());
    }

    public function searchPropertyOptions(string $search): array
    {
        $query = TrackedProperty::query()->forOwner();
        LikeSearch::whereLike($query, 'name', LikeSearch::contains($search));

        return $query->orderBy('name')->limit(50)->pluck('name', 'id')->all();
    }

    public function propertyLabel(string $id): ?string
    {
        return TrackedProperty::query()->forOwner()->whereKey($id)->value('name');
    }

    public function propertyDetails(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $details = [];

        foreach (TrackedProperty::query()->whereKey($ids)->get(['id', 'name', 'currency']) as $property) {
            $details[$property->id] = new PropertyDetails($property->id, $property->name, SignalCurrency::code($property->currency));
        }

        return $details;
    }

    public function propertyTimezone(string $id): string
    {
        return TrackedProperty::query()->forOwner()->whereKey($id)->firstOrFail(['timezone'])->timezone;
    }

    public function propertyCurrency(string $id): ?string
    {
        $property = TrackedProperty::query()->forOwner()->whereKey($id)->first(['currency']);

        return $property === null ? null : SignalCurrency::code($property->currency);
    }

    public function requirePropertyCurrency(string $id): string
    {
        $property = TrackedProperty::query()->forOwner()->whereKey($id)->firstOrFail(['currency']);

        return SignalCurrency::code($property->currency);
    }

    public function propertyCurrencyForWrite(string $id): string
    {
        $property = SignalOwnershipGuard::ownerScopingEnabled()
            ? SignalOwnershipGuard::findPropertyOrFail($id, SignalOwnershipGuard::resolveOwnerOrFail('write signal property telemetry'))
            : SignalOwnershipGuard::findPropertyUnscopedOrFail($id);

        return SignalCurrency::code($property->currency);
    }

    public function counts(?string $propertyId, CarbonImmutable $startAt, CarbonImmutable $endAt): array
    {
        $properties = TrackedProperty::query();
        $events = SignalEvent::query()->whereNotIn('event_name', SignalEvent::EXPERIENCE_RECORDING_EVENTS);

        if ($propertyId !== null) {
            $properties->whereKey($propertyId);
            $property = (clone $properties)->firstOrFail();
            $events = ReportDateRange::forProperty($events, 'occurred_at', $startAt->toDateString(), $endAt->toDateString(), $property);
        } else {
            $events = ReportDateRange::apply($events, 'occurred_at', $startAt->toDateString(), $endAt->toDateString());
        }

        $coverage = $properties->selectRaw('COUNT(*) AS tracked_properties')
            ->selectRaw('CASE WHEN COALESCE(BOOL_OR(raw_pruned_before > timezone(timezone, ?::date::timestamp)), false) THEN 1 ELSE 0 END AS raw_incomplete', [$startAt->toDateString()])
            ->toBase();
        $counts = ReportActor::countGroupedActors(ReportActor::groupedEvents($events->toBase()));
        $row = $coverage->newQuery()->fromSub($coverage, 'coverage')->crossJoinSub($counts, 'counts')->firstOrFail();
        $complete = (int) $row->raw_incomplete === 0;

        return [
            'tracked_properties' => (int) $row->tracked_properties,
            'identities' => $complete ? (int) $row->identities : null,
            'visitors' => $complete ? (int) $row->visitors : null,
            'converted_visitors' => $complete ? (int) $row->converted_visitors : null,
        ];
    }

    public function dashboardCoverage(?string $propertyId, CarbonImmutable $startAt): array
    {
        if ($propertyId !== null) {
            $row = TrackedProperty::query()
                ->whereKey($propertyId)
                ->select('currency')
                ->selectRaw('CASE WHEN raw_pruned_before > timezone(timezone, CAST(? AS date)::timestamp) THEN 1 ELSE 0 END AS raw_incomplete', [$startAt->toDateString()])
                ->firstOrFail();

            return [
                'tracked_properties' => 1,
                'raw_incomplete' => (int) $row->getAttribute('raw_incomplete') === 1,
                'currency' => SignalCurrency::code($row->currency),
            ];
        }

        $row = TrackedProperty::query()
            ->selectRaw('COUNT(*) AS tracked_properties')
            ->selectRaw('CASE WHEN COALESCE(BOOL_OR(raw_pruned_before > timezone(timezone, CAST(? AS date)::timestamp)), false) THEN 1 ELSE 0 END AS raw_incomplete', [$startAt->toDateString()])
            ->toBase()
            ->first();

        return [
            'tracked_properties' => (int) ($row->tracked_properties ?? 0),
            'raw_incomplete' => (int) ($row->raw_incomplete ?? 0) === 1,
            'currency' => null,
        ];
    }
}
