<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Queries;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeKey;
use AIArmada\Signals\Features\Ingestion\Api\TelemetryRead;
use AIArmada\Signals\Features\Reporting\Api\GoalDefinition;
use AIArmada\Signals\Features\Reporting\Api\ReportConfiguration;
use AIArmada\Signals\Features\Reporting\Api\SavedReportSnapshot;
use AIArmada\Signals\Features\Reporting\Api\SegmentDefinition;
use AIArmada\Signals\Features\Reporting\Api\SegmentOptions;
use AIArmada\Signals\Features\Reporting\Models\SavedSignalReport;
use AIArmada\Signals\Features\Reporting\Models\SignalGoal;
use AIArmada\Signals\Features\Reporting\Models\SignalSegment;
use AIArmada\Signals\Support\SavedSignalReportDefinition;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class ReadReportConfiguration implements ReportConfiguration, SegmentOptions
{
    /** @var array<string, SegmentDefinition|null> */
    private array $segments = [];

    /** @var array<string, SavedReportSnapshot|null> */
    private array $savedReports = [];

    public function __construct(private readonly TelemetryRead $telemetry) {}

    public function forgetSegment(?string $id): void
    {
        if ($id === null || $id === '') {
            $this->segments = [];

            return;
        }

        unset($this->segments[$this->memoKey('segment:' . $id)]);
    }

    public function forgetSavedReport(?string $id, ?string $type = null): void
    {
        if ($id === null || $id === '') {
            $this->savedReports = [];

            return;
        }

        foreach (array_keys($this->savedReports) as $key) {
            if ($type === null || str_contains($key, 'saved:' . $type . ':' . $id)) {
                unset($this->savedReports[$key]);
            }
        }
    }

    private function memoKey(string $logical): string
    {
        return OwnerScopeKey::forOwner(OwnerContext::resolve()) . '|' . $logical;
    }

    public function savedReport(string $type, ?string $id): ?SavedReportSnapshot
    {
        if ($id === null || $id === '') {
            return null;
        }

        if (! Str::isUuid($id)) {
            throw (new ModelNotFoundException)->setModel(SavedSignalReport::class, [$id]);
        }

        $key = $this->memoKey('saved:' . $type . ':' . $id);

        if (array_key_exists($key, $this->savedReports)) {
            return $this->savedReports[$key];
        }

        $report = SavedSignalReport::query()->forOwner()
            ->where('report_type', $type)->where('is_active', true)->whereKey($id)->firstOrFail();

        return $this->savedReports[$key] = new SavedReportSnapshot(
            $report->tracked_property_id,
            $report->signal_segment_id,
            $report->normalizedFilters(),
            $report->normalizedSettings(),
        );
    }

    public function savedReportOptions(?string $type = null, bool $requireProperty = false): array
    {
        $types = SavedSignalReportDefinition::reportTypeOptions();
        $reports = SavedSignalReport::query()->forOwner()->where('is_active', true)
            ->whereIn('report_type', $type === null ? array_keys($types) : [$type])
            ->when($requireProperty, fn (Builder $query): Builder => $query->whereNotNull('tracked_property_id'))
            ->orderBy('name')->get(['id', 'name', 'report_type']);

        $options = [];
        foreach ($reports as $report) {
            $options[$report->id] = $type === null ? $report->name . ' · ' . $types[$report->report_type] : $report->name;
        }

        return $options;
    }

    public function getSegmentOptions(): array
    {
        return SignalSegment::query()->forOwner()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all();
    }

    public function segment(?string $id): ?SegmentDefinition
    {
        if ($id === null || ! Str::isUuid($id)) {
            return null;
        }

        $key = $this->memoKey('segment:' . $id);

        if (array_key_exists($key, $this->segments)) {
            return $this->segments[$key];
        }

        $segment = SignalSegment::query()->forOwner()->where('is_active', true)->whereKey($id)->first();

        return $this->segments[$key] = $segment === null ? null : new SegmentDefinition($segment->conditions, $segment->match_type, $segment->membership_type, $segment->lookback_days, $segment->minimum_events);
    }

    public function goals(?string $propertyId): array
    {
        return $this->definitions(SignalGoal::query()->where('is_active', true)
            ->when(filled($propertyId), fn (Builder $query): Builder => $query->where(function (Builder $query) use ($propertyId): void {
                $query->where('tracked_property_id', $propertyId)->orWhereNull('tracked_property_id');
            }))
            ->orderBy('name')->get());
    }

    public function goalsBySlug(?string $propertyId, array $slugs): array
    {
        if ($slugs === []) {
            return [];
        }

        $goals = SignalGoal::query()->where('is_active', true)->whereIn('slug', $slugs)
            ->when(filled($propertyId), fn (Builder $query): Builder => $query->where(function (Builder $query) use ($propertyId): void {
                $query->where('tracked_property_id', $propertyId)->orWhereNull('tracked_property_id');
            }))->orderBy('id')->get()
            ->sortBy(static function (SignalGoal $goal): int {
                if ($goal->owner_type === null && $goal->owner_id === null) {
                    return 0;
                }

                return $goal->tracked_property_id === null ? 1 : 2;
            })
            ->values();

        $result = [];

        foreach ($this->definitions($goals) as $goal) {
            $result[$goal->slug] = $goal;
        }

        return $result;
    }

    /** @param Collection<int, SignalGoal> $goals
     * @return list<GoalDefinition>
     */
    private function definitions(Collection $goals): array
    {
        $ids = $goals->pluck('tracked_property_id')->filter(static fn ($id): bool => is_string($id) && $id !== '')->unique()->values()->all();
        $properties = $this->telemetry->propertyDetails(array_values($ids));
        $result = [];

        foreach ($goals as $goal) {
            $property = $goal->tracked_property_id === null ? null : ($properties[$goal->tracked_property_id] ?? null);

            $result[] = new GoalDefinition(
                $goal->id,
                $goal->name,
                $goal->slug,
                $goal->goal_type,
                $goal->event_name,
                $goal->event_category,
                $goal->tracked_property_id,
                $property?->name,
                $property?->currency,
                $goal->conditions,
            );
        }

        return $result;
    }
}
