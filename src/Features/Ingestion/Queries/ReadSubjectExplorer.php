<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Queries;

use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Ingestion\Api\SubjectExplorerRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\SignalOwnershipGuard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class ReadSubjectExplorer implements SubjectExplorerRead
{
    public function __construct(private SignalSegmentReportFilter $segments) {}

    public function page(AnalyticsQuery $scope, string $kind, ?string $visitorId = null, ?string $after = null, int $limit = 50): array
    {
        $property = $this->property($scope);

        if ($kind === 'visitor') {
            if ($visitorId !== null) {
                throw new InvalidArgumentException('A visitor filter is only supported for sessions.');
            }

            $query = $this->visitors($property)->select(['id', 'first_seen_at', 'last_seen_at'])
                ->whereNotNull('last_seen_at')
                ->whereHas('events', fn (Builder $events): Builder => $this->events($events, $scope))
                ->withCount([
                    'events as event_count' => fn (Builder $events): Builder => $this->events($events, $scope),
                    'events as outcome_count' => fn (Builder $events): Builder => $this->events($events, $scope)->where('event_category', 'conversion'),
                    'sessions as session_count' => fn (Builder $sessions): Builder => $this->sessionRange($sessions, $scope),
                ])
                ->orderByDesc('last_seen_at')->orderByDesc('id');

            return $this->paginate($query, $after, $limit);
        }

        if ($kind !== 'session') {
            throw new InvalidArgumentException('Unsupported subject explorer kind.');
        }

        $query = ReportDateRange::apply($this->sessions($property), 'started_at', $scope->from, $scope->until)
            ->select(['id', 'signal_identity_id', 'started_at', 'ended_at', 'entry_path', 'exit_path', 'active_duration_milliseconds', 'duration_milliseconds', 'device_type', 'browser', 'os', 'country_code', 'country_source', 'utm_source', 'utm_medium', 'utm_campaign'])
            ->withCount([
                'events as event_count' => fn (Builder $events): Builder => $this->events($events, $scope),
                'events as outcome_count' => fn (Builder $events): Builder => $this->events($events, $scope)->where('event_category', 'conversion'),
            ])
            ->orderByDesc('started_at')->orderByDesc('id');

        if ($visitorId !== null) {
            $this->visitors($property)->whereKey($this->identifier($visitorId))->firstOrFail(['id']);
            $query->where('signal_identity_id', $visitorId);
        }

        if ($scope->segmentId !== null) {
            $query->whereHas('events', fn (Builder $events): Builder => $this->events($events, $scope));
        }

        return $this->paginate($query, $after, $limit);
    }

    public function timeline(AnalyticsQuery $scope, string $kind, string $actorId, ?string $after = null, int $limit = 50): array
    {
        $property = $this->property($scope);
        $id = $this->identifier($actorId);

        $field = match ($kind) {
            'visitor' => 'signal_identity_id',
            'session' => 'signal_session_id',
            default => throw new InvalidArgumentException('Unsupported subject explorer kind.'),
        };

        if ($kind === 'visitor') {
            $this->visitors($property)->whereKey($id)->firstOrFail(['id']);
        } else {
            $this->sessions($property)->whereKey($id)->firstOrFail(['id']);
        }

        $query = SignalEvent::query()->forOwner()
            ->where('tracked_property_id', $property->id)
            ->where('owner_type', $property->owner_type)->where('owner_id', $property->owner_id)
            ->where($field, $id);
        $columns = ['id', 'occurred_at', 'event_name', 'event_category', 'path', 'signal_session_id', 'source', 'medium', 'campaign'];

        if (config('signals.features.monetary.enabled', true)) {
            $columns = [...$columns, 'revenue_minor', 'refunded_minor', 'currency'];
        }

        return $this->paginate($this->events($query, $scope)->select($columns)->orderByDesc('occurred_at')->orderByDesc('id'), $after, $limit);
    }

    /**
     * @param  Builder<SignalSession>  $query
     * @return Builder<SignalSession>
     */
    private function sessionRange(Builder $query, AnalyticsQuery $scope): Builder
    {
        return ReportDateRange::apply($query, 'started_at', $scope->from, $scope->until);
    }

    private function property(AnalyticsQuery $scope): TrackedProperty
    {
        if ($scope->propertyId === null) {
            throw new InvalidArgumentException('A subject explorer requires one tracked property.');
        }

        $id = $this->identifier($scope->propertyId);
        $owner = SignalOwnershipGuard::resolveOwnerOrFail('read subject telemetry');

        return SignalOwnershipGuard::ownerScopingEnabled()
            ? SignalOwnershipGuard::findPropertyOrFail($id, $owner)
            : SignalOwnershipGuard::findPropertyUnscopedOrFail($id);
    }

    private function identifier(string $id): string
    {
        if (Str::isUuid($id) === false) {
            throw new InvalidArgumentException('Invalid subject explorer identifier.');
        }

        return $id;
    }

    /** @return Builder<SignalIdentity> */
    private function visitors(TrackedProperty $property): Builder
    {
        return SignalIdentity::query()->forOwner()->where('tracked_property_id', $property->id)
            ->where('owner_type', $property->owner_type)->where('owner_id', $property->owner_id);
    }

    /** @return Builder<SignalSession> */
    private function sessions(TrackedProperty $property): Builder
    {
        return SignalSession::query()->forOwner()->where('tracked_property_id', $property->id)
            ->where('owner_type', $property->owner_type)->where('owner_id', $property->owner_id);
    }

    /**
     * @param  Builder<SignalEvent>  $query
     * @return Builder<SignalEvent>
     */
    private function events(Builder $query, AnalyticsQuery $scope): Builder
    {
        return $this->segments->applyToEventQuery(ReportDateRange::apply($query, 'occurred_at', $scope->from, $scope->until), $scope->segmentId);
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return array{rows: list<array<string, mixed>>, next: string|null}
     */
    private function paginate(Builder $query, ?string $after, int $limit): array
    {
        $cursor = $after === null ? null : Cursor::fromEncoded($after);

        if ($after !== null && $cursor === null) {
            throw new InvalidArgumentException('Invalid subject explorer cursor.');
        }

        $page = $query->cursorPaginate(max(1, min(100, $limit)), ['*'], 'cursor', $cursor);

        $rows = [];

        foreach ($page->items() as $row) {
            $rows[] = $row->toArray();
        }

        return [
            'rows' => $rows,
            'next' => $page->nextCursor()?->encode(),
        ];
    }
}
