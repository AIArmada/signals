<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Queries;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Contracts\PrivacyEvaluationContext;
use AIArmada\Signals\Contracts\PrivacyPolicyResolver;
use AIArmada\Signals\Contracts\ResolvedPrivacyPolicy;
use AIArmada\Signals\Features\Ingestion\Api\ConsentBasis;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapBin;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapElement;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapPageOption;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapQuery;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapRead;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapResult;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapResultStatus;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapScrollBand;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapType;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotDescriptor;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotRead;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotStatus;
use AIArmada\Signals\Features\Ingestion\Api\PurposePolicy;
use AIArmada\Signals\Features\Ingestion\Api\SignalPurpose;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\HeatmapObservation;
use AIArmada\Signals\Features\Ingestion\Support\HeatmapPagePolicy;
use AIArmada\Signals\Features\Reporting\Api\ReportConfiguration;
use AIArmada\Signals\Features\Reporting\Api\SegmentDefinition;
use AIArmada\Signals\Support\RetentionPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class ReadHeatmaps implements HeatmapRead
{
    private const array BIN_SIZES = [16, 32, 64, 128, 256, 512];

    private const int MAX_BINS = 5000;

    private const int SCROLL_BANDS = 20;

    private const int DISCOVERY_LIMIT = 100;

    public function __construct(
        private HeatmapPagePolicy $policy,
        private PageSnapshotRead $snapshots,
        private SignalSegmentReportFilter $segments,
        private ReportConfiguration $configuration,
        private PrivacyPolicyResolver $privacyPolicies,
    ) {}

    public function query(HeatmapQuery $query): HeatmapResult
    {
        $this->policy->assertEnabled();
        OwnerContext::assertResolvedOrExplicitGlobal(OwnerContext::resolve(), 'Signals heatmaps require an owner context or explicit global context.');
        $property = TrackedProperty::query()->forOwner()->whereKey($query->propertyId)->first();

        if (! $property instanceof TrackedProperty) {
            throw new InvalidArgumentException('Tracked property is not available for heatmap queries.');
        }

        $minimum = $this->cohortMinimum();
        $sampling = $this->policy->samplingPercent();
        $privacyPolicy = $this->reportingPolicy($property);
        $matchingEntries = $this->policy->approvedEntriesForQuery($property, $query->path);

        if ($matchingEntries === []) {
            throw new InvalidArgumentException('Heatmap path is not approved.');
        }

        $approved = array_values(array_filter($matchingEntries, static fn (array $entry): bool => $entry['page_version'] === $query->pageVersion));

        if ($approved === []) {
            return $this->emptyResult($query, HeatmapResultStatus::VersionMismatch, $minimum, $sampling);
        }

        $approvedPaths = array_values(array_unique(array_map(static fn (array $entry): string => $entry['path'], $approved)));
        sort($approvedPaths, SORT_STRING);

        $segment = null;

        if ($query->segmentId !== null) {
            $definition = $this->configuration->segment($query->segmentId);

            if (! $definition instanceof SegmentDefinition || $definition->membershipType !== 'cohort') {
                return $this->emptyResult($query, HeatmapResultStatus::UnsupportedSegment, $minimum, $sampling);
            }

            $segment = $this->segments->cohortMembershipQuery($query->segmentId, (string) $property->id);

            if ($segment === null) {
                return $this->emptyResult($query, HeatmapResultStatus::UnsupportedSegment, $minimum, $sampling);
            }
        }

        $timezone = $property->timezone !== '' ? $property->timezone : 'UTC';
        $start = CarbonImmutable::parse($query->from, $timezone)->startOfDay()->utc();
        $end = CarbonImmutable::parse($query->until, $timezone)->startOfDay()->addDay()->utc();
        $prunedBefore = $this->retentionCutoff($property);

        if ($prunedBefore->greaterThanOrEqualTo($end)) {
            return $this->emptyResult($query, HeatmapResultStatus::OutsideRetention, $minimum, $sampling);
        }

        $partialCoverage = $prunedBefore->greaterThan($start);
        $effectiveStart = $start->greaterThan($prunedBefore) ? $start : $prunedBefore;

        [$snapshot, $backgroundStatus, $imageWidth, $imageHeight] = $this->resolveBackground($property, $approvedPaths, $query);

        $eventName = $query->type === HeatmapType::Scroll ? HeatmapObservation::REACH_EVENT : HeatmapObservation::POINT_EVENT;
        $base = $this->baseQuery($property, $eventName, $query, $approvedPaths, $effectiveStart, $end, $segment, $privacyPolicy);
        $complementBase = $segment !== null
            ? $this->baseQuery($property, $eventName, $query, $approvedPaths, $effectiveStart, $end, $segment, $privacyPolicy, true)
            : null;

        $cohortKey = $this->actorKey('e');

        if ($query->type === HeatmapType::Scroll) {
            $complementBlocked = $complementBase instanceof QueryBuilder && $this->complementSuppressed($complementBase, $cohortKey, $minimum);

            return $this->scrollResult($query, $base, $complementBase, $minimum, $sampling, $snapshot, $backgroundStatus, $imageWidth, $imageHeight, $partialCoverage, $complementBlocked, $cohortKey);
        }

        $mapBase = clone $base;

        if ($query->type === HeatmapType::Rage) {
            $mapBase->whereRaw("COALESCE((e.properties->>'rage')::boolean, false) = true");
            $complementBase?->whereRaw("COALESCE((e.properties->>'rage')::boolean, false) = true");
        } elseif ($query->type === HeatmapType::Dead) {
            $mapBase->whereRaw("COALESCE((e.properties->>'dead')::boolean, false) = true");
            $complementBase?->whereRaw("COALESCE((e.properties->>'dead')::boolean, false) = true");
        }

        $summary = $this->summary($mapBase, $cohortKey, $minimum);

        if ($summary['state'] !== 'ok') {
            return $this->result($query, $summary['state'] === 'suppressed' ? HeatmapResultStatus::Suppressed : HeatmapResultStatus::NoData, $minimum, $sampling, $snapshot, $partialCoverage, $imageWidth, $imageHeight, 16);
        }

        if ($complementBase instanceof QueryBuilder && $this->complementSuppressed($complementBase, $cohortKey, $minimum)) {
            return $this->result($query, HeatmapResultStatus::Suppressed, $minimum, $sampling, $snapshot, $partialCoverage, $imageWidth, $imageHeight, 16);
        }

        $binSize = 16;
        $bins = [];
        $elementTotal = 0;
        $elements = [];

        if ($query->type !== HeatmapType::Element) {
            [$bins, $binSize] = $this->bins($mapBase, $complementBase, $cohortKey, $minimum, $imageWidth, $imageHeight, $snapshot);
        }

        $elements = $this->elements($mapBase, $complementBase, $query, $cohortKey, $minimum, $snapshot, $summary['observations'], $elementTotal);

        if ($query->type === HeatmapType::Element && $elements === [] && $backgroundStatus === HeatmapResultStatus::Ready) {
            $elementKeys = $snapshot instanceof PageSnapshotDescriptor
                ? array_map(static fn (int | string $key): string => (string) $key, array_keys($snapshot->elementBounds))
                : [];
            $suppressed = $elementKeys !== [] && $this->hasElementObservations($mapBase, $elementKeys);

            return $this->result($query, $suppressed ? HeatmapResultStatus::Suppressed : HeatmapResultStatus::NoData, $minimum, $sampling, $snapshot, $partialCoverage, $imageWidth, $imageHeight, $binSize, $bins, $elements, $elementTotal);
        }

        $status = $backgroundStatus === HeatmapResultStatus::Ready ? HeatmapResultStatus::Ready : $backgroundStatus;

        return $this->result($query, $status, $minimum, $sampling, $snapshot, $partialCoverage, $imageWidth, $imageHeight, $binSize, $bins, $elements, $elementTotal);
    }

    public function pages(string $propertyId): array
    {
        $this->policy->assertEnabled();

        if (! Str::isUuid($propertyId)) {
            throw new InvalidArgumentException('Invalid tracked property identifier.');
        }

        $property = TrackedProperty::query()->forOwner()->whereKey($propertyId)->first();

        if (! $property instanceof TrackedProperty) {
            throw new InvalidArgumentException('Tracked property is not available for heatmap pages.');
        }

        $minimum = $this->cohortMinimum();
        $privacyPolicy = $this->reportingPolicy($property);
        $observed = array_flip($this->observedPages($property, $minimum, $privacyPolicy));
        $options = [];
        $entries = $this->policy->entriesForProperty($property);
        usort($entries, static fn (array $left, array $right): int => strcmp($left['path'], $right['path']) ?: strcmp($left['page_version'], $right['page_version']));

        foreach ($entries as $entry) {
            $key = $entry['path'] . "\0" . $entry['page_version'];
            $options[] = new HeatmapPageOption(
                propertyId: (string) $property->id,
                propertyName: $property->name,
                path: $entry['path'],
                pageVersion: $entry['page_version'],
                approved: true,
                observed: isset($observed[$key]),
            );
        }

        return $options;
    }

    private function retentionCutoff(TrackedProperty $property): CarbonImmutable
    {
        $eventsRetentionCutoff = CarbonImmutable::now()->utc()->subDays(RetentionPolicy::days(
            'events',
            $property->owner_type,
            $property->owner_id === null ? null : (string) $property->owner_id,
            is_array($property->settings) ? $property->settings : null,
        ));
        $watermark = $property->raw_pruned_before !== null
            ? CarbonImmutable::parse((string) $property->raw_pruned_before)->utc()
            : $eventsRetentionCutoff;

        return $watermark->greaterThan($eventsRetentionCutoff) ? $watermark : $eventsRetentionCutoff;
    }

    /**
     * @param  array<string, array{x: int, y: int, width: int, height: int}>  $bounds
     * @return array{0: string, 1: string}
     */
    private function pixelExpressions(array $bounds, int $imageWidth, int $imageHeight): array
    {
        $documentX = "((e.properties->>'x_bp')::double precision * {$imageWidth} / 10000.0)";
        $documentY = "((e.properties->>'y_bp')::double precision * {$imageHeight} / 10000.0)";

        if ($bounds === [] || count($bounds) > 200) {
            return [$documentX, $documentY];
        }

        $xCases = '';
        $yCases = '';

        foreach ($bounds as $key => $rect) {
            $escaped = str_replace("'", "''", (string) $key);
            $condition = "(e.properties->>'element_key') = '{$escaped}' AND (e.properties->>'element_x_bp') IS NOT NULL AND (e.properties->>'element_y_bp') IS NOT NULL";
            $xCases .= "WHEN {$condition} THEN ({$rect['x']} + ((e.properties->>'element_x_bp')::double precision * {$rect['width']} / 10000.0)) ";
            $yCases .= "WHEN {$condition} THEN ({$rect['y']} + ((e.properties->>'element_y_bp')::double precision * {$rect['height']} / 10000.0)) ";
        }

        return ["CASE {$xCases}ELSE {$documentX} END", "CASE {$yCases}ELSE {$documentY} END"];
    }

    /**
     * @param  list<string>  $approvedPaths
     */
    private function baseQuery(
        TrackedProperty $property,
        string $eventName,
        HeatmapQuery $query,
        array $approvedPaths,
        CarbonImmutable $start,
        CarbonImmutable $end,
        ?QueryBuilder $segment,
        ResolvedPrivacyPolicy $privacyPolicy,
        bool $excludeSegment = false,
    ): QueryBuilder {
        $connection = (new SignalEvent)->getConnection();
        $table = (new SignalEvent)->getTable();
        $builder = $connection->query()->from($table . ' as e')
            ->where('e.tracked_property_id', $property->id)
            ->where('e.event_name', $eventName)
            ->whereIn('e.path', $approvedPaths)
            ->where('e.occurred_at', '>=', $start->toIso8601String())
            ->where('e.occurred_at', '<', $end->toIso8601String())
            ->whereNotNull('e.properties')
            ->whereRaw("e.properties->>'page_version' = ?", [$query->pageVersion])
            ->whereRaw("e.properties->>'viewport_bucket' = ?", [$query->viewport->value])
            ->whereRaw("e.properties->>'view_id' IS NOT NULL");

        if ($property->owner_type === null && $property->owner_id === null) {
            $builder->whereNull('e.owner_type')->whereNull('e.owner_id');
        } else {
            $builder->where('e.owner_type', $property->owner_type)->where('e.owner_id', $property->owner_id);
        }

        if ($eventName === HeatmapObservation::POINT_EVENT) {
            $builder->whereRaw("e.properties->>'x_bp' IS NOT NULL")
                ->whereRaw("e.properties->>'y_bp' IS NOT NULL");
        } else {
            $builder->whereRaw("e.properties->>'reach_bp' IS NOT NULL");
        }

        $this->applyConsentAccess($builder, 'e', $privacyPolicy);
        $this->applyStableActorFilter($builder, 'e');

        if ($segment !== null) {
            $membership = function (QueryBuilder $sub) use ($segment, $property): void {
                $sub->selectRaw('1')
                    ->fromSub($segment, 'segment_member')
                    ->where('segment_member.tracked_property_id', $property->id)
                    ->whereRaw('segment_member.owner_type IS NOT DISTINCT FROM ?', [$property->owner_type])
                    ->whereRaw('segment_member.owner_id IS NOT DISTINCT FROM CAST(? AS uuid)', [$property->owner_id])
                    ->where(function (QueryBuilder $actor): void {
                        $actor->where(function (QueryBuilder $consented): void {
                            $consented->whereNotNull('segment_member.consent_id')
                                ->whereColumn('segment_member.consent_id', 'e.consent_id');
                        })->orWhere(function (QueryBuilder $consentless): void {
                            $consentless->whereNull('segment_member.consent_id')
                                ->whereNull('e.consent_id')
                                ->whereRaw(self::raw("segment_member.actor_kind = CASE WHEN e.signal_identity_id IS NOT NULL THEN 'identity' ELSE 'session' END"))
                                ->whereRaw(self::raw('segment_member.actor_id = COALESCE(e.signal_identity_id, e.signal_session_id)'));
                        });
                    });
            };

            if ($excludeSegment) {
                $builder->whereNotExists($membership);
            } else {
                $builder->whereExists($membership);
            }
        }

        return $builder;
    }

    private function complementSuppressed(QueryBuilder $query, string $actorKey, int $minimum): bool
    {
        $aggregate = (clone $query)
            ->selectRaw('COUNT(*) AS observations')
            ->addSelect(self::raw('COUNT(DISTINCT ' . $actorKey . ') AS actors'));
        $blocked = $aggregate->newQuery()->fromSub($aggregate, 'complement_summary')
            ->where('observations', '>', 0)
            ->whereBetween('actors', [1, $minimum - 1])
            ->first();

        return $blocked !== null;
    }

    /**
     * @param  list<string>  $keys
     */
    private function hasElementObservations(QueryBuilder $base, array $keys): bool
    {
        if ($keys === [] || count($keys) > 200) {
            return false;
        }

        $placeholders = implode(', ', array_fill(0, count($keys), '?'));

        return (clone $base)
            ->whereRaw(self::raw("e.properties->>'element_key' IS NOT NULL AND (e.properties->>'element_key') IN ({$placeholders})"), $keys)
            ->selectRaw('1')
            ->limit(1)
            ->first() !== null;
    }

    private function applyConsentAccess(QueryBuilder $query, string $alias, ResolvedPrivacyPolicy $privacyPolicy): void
    {
        if ($privacyPolicy->policyVersionInvalid) {
            $query->whereRaw('1 = 0');

            return;
        }

        $allowConsented = ! $privacyPolicy->isHardDisabled(SignalPurpose::ExperienceRecording);
        $allowExempt = $privacyPolicy->policyFor(SignalPurpose::ExperienceRecording) === PurposePolicy::Exempt;

        if (! $allowConsented && ! $allowExempt) {
            $query->whereRaw('1 = 0');

            return;
        }

        $consentTable = (new SignalConsent)->getTable();
        $nowIso = CarbonImmutable::now()->utc()->toIso8601String();
        $experiencePurposes = json_encode([SignalPurpose::ExperienceRecording->value], JSON_THROW_ON_ERROR);

        $query->where(function (QueryBuilder $branch) use ($alias, $consentTable, $nowIso, $allowConsented, $allowExempt, $privacyPolicy, $experiencePurposes): void {
            if ($allowConsented) {
                $branch->where(function (QueryBuilder $consented) use ($alias, $consentTable, $nowIso, $allowExempt, $privacyPolicy, $experiencePurposes): void {
                    $consented->where($alias . '.consent_basis', ConsentBasis::Consent->value)
                        ->whereExists(function (QueryBuilder $sub) use ($alias, $consentTable, $nowIso, $allowExempt, $privacyPolicy, $experiencePurposes): void {
                            $sub->selectRaw('1')
                                ->from($consentTable . ' as live_consent')
                                ->whereColumn('live_consent.id', $alias . '.consent_id')
                                ->whereColumn('live_consent.tracked_property_id', $alias . '.tracked_property_id')
                                ->where('live_consent.status', 'granted')
                                ->where('live_consent.expires_at', '>', $nowIso)
                                ->whereRaw(self::raw('live_consent.owner_type IS NOT DISTINCT FROM ' . $alias . '.owner_type'))
                                ->whereRaw(self::raw('live_consent.owner_id IS NOT DISTINCT FROM ' . $alias . '.owner_id'));

                            if ($privacyPolicy->policyVersion !== null) {
                                $sub->where('live_consent.policy_version', $privacyPolicy->policyVersion);
                            }

                            if (! $allowExempt) {
                                $sub->whereRaw('live_consent.purposes @> CAST(? AS jsonb)', [$experiencePurposes]);
                            }
                        });
                });
            }

            if ($allowExempt) {
                $method = $allowConsented ? 'orWhere' : 'where';
                $branch->{$method}($alias . '.consent_basis', ConsentBasis::Exempt->value);
            }
        });
    }

    private static function raw(string $sql): Expression
    {
        return new class($sql) implements Expression
        {
            public function __construct(private readonly string $sql) {}

            public function getValue(Grammar $grammar): string
            {
                return $this->sql;
            }
        };
    }

    /**
     * @return array{state: string, observations: int}
     */
    private function summary(QueryBuilder $query, string $actorKey, int $minimum): array
    {
        $aggregate = (clone $query)
            ->selectRaw('COUNT(*) AS observations')
            ->addSelect(self::raw('COUNT(DISTINCT ' . $actorKey . ') AS actors'));
        $row = $aggregate->newQuery()->fromSub($aggregate, 'heatmap_summary')
            ->where('actors', '>=', $minimum)
            ->first();

        if ($row !== null) {
            return ['state' => 'ok', 'observations' => (int) $row->observations];
        }

        $exists = (clone $query)->selectRaw('1')->limit(1)->first() !== null;

        return ['state' => $exists ? 'suppressed' : 'no_data', 'observations' => 0];
    }

    /**
     * @return array{0: list<HeatmapBin>, 1: int}
     */
    private function bins(QueryBuilder $base, ?QueryBuilder $complement, string $actorKey, int $minimum, int $imageWidth, int $imageHeight, ?PageSnapshotDescriptor $snapshot): array
    {
        $rows = collect();
        $size = 16;
        [$pixelX, $pixelY] = $this->pixelExpressions($snapshot instanceof PageSnapshotDescriptor && $snapshot->isReady() ? $snapshot->elementBounds : [], $imageWidth, $imageHeight);
        $complementMax = $minimum - 1;

        foreach (self::BIN_SIZES as $candidate) {
            $size = $candidate;
            $maxBinX = max(0, intdiv($imageWidth - 1, $candidate));
            $maxBinY = max(0, intdiv($imageHeight - 1, $candidate));
            $rageCondition = "COALESCE((e.properties->>'rage')::boolean, false)";
            $deadCondition = "COALESCE((e.properties->>'dead')::boolean, false)";
            $binX = "LEAST(GREATEST(FLOOR(({$pixelX}) / {$candidate})::int, 0), {$maxBinX})";
            $binY = "LEAST(GREATEST(FLOOR(({$pixelY}) / {$candidate})::int, 0), {$maxBinY})";
            $aggregate = (clone $base)
                ->addSelect(self::raw("{$binX} AS bin_x"))
                ->addSelect(self::raw("{$binY} AS bin_y"))
                ->selectRaw('COUNT(*) AS clicks')
                ->addSelect(self::raw('COUNT(DISTINCT ' . $actorKey . ') AS actors'))
                ->addSelect(self::raw("CASE WHEN COUNT(DISTINCT {$actorKey}) FILTER (WHERE {$rageCondition}) >= {$minimum} THEN COUNT(*) FILTER (WHERE {$rageCondition}) ELSE NULL END AS rage"))
                ->addSelect(self::raw("CASE WHEN COUNT(DISTINCT {$actorKey}) FILTER (WHERE {$deadCondition}) >= {$minimum} THEN COUNT(*) FILTER (WHERE {$deadCondition}) ELSE NULL END AS dead"))
                ->groupByRaw('1, 2');

            if ($complement === null) {
                $rows = $aggregate->newQuery()->fromSub($aggregate, 'heatmap_bins')
                    ->where('actors', '>=', $minimum)
                    ->orderByDesc('clicks')
                    ->orderBy('bin_y')
                    ->orderBy('bin_x')
                    ->limit(self::MAX_BINS + 1)
                    ->get();
            } else {
                $complementAggregate = (clone $complement)
                    ->addSelect(self::raw("{$binX} AS bin_x"))
                    ->addSelect(self::raw("{$binY} AS bin_y"))
                    ->selectRaw('COUNT(*) AS c_clicks')
                    ->addSelect(self::raw('COUNT(DISTINCT ' . $actorKey . ') AS c_actors'))
                    ->addSelect(self::raw("COUNT(DISTINCT {$actorKey}) FILTER (WHERE {$rageCondition}) AS c_rage_actors"))
                    ->addSelect(self::raw("COUNT(DISTINCT {$actorKey}) FILTER (WHERE {$deadCondition}) AS c_dead_actors"))
                    ->groupByRaw('1, 2');
                $rows = $aggregate->newQuery()->fromSub($aggregate, 'heatmap_bins')
                    ->leftJoinSub($complementAggregate, 'complement_bins', static function (JoinClause $join): void {
                        $join->on('heatmap_bins.bin_x', '=', 'complement_bins.bin_x')
                            ->on('heatmap_bins.bin_y', '=', 'complement_bins.bin_y');
                    })
                    ->selectRaw('heatmap_bins.bin_x AS bin_x')
                    ->addSelect(self::raw('heatmap_bins.bin_y AS bin_y'))
                    ->addSelect(self::raw('heatmap_bins.clicks AS clicks'))
                    ->addSelect(self::raw('heatmap_bins.actors AS actors'))
                    ->addSelect(self::raw("CASE WHEN heatmap_bins.rage IS NULL OR complement_bins.c_rage_actors BETWEEN 1 AND {$complementMax} THEN NULL ELSE heatmap_bins.rage END AS rage"))
                    ->addSelect(self::raw("CASE WHEN heatmap_bins.dead IS NULL OR complement_bins.c_dead_actors BETWEEN 1 AND {$complementMax} THEN NULL ELSE heatmap_bins.dead END AS dead"))
                    ->where('heatmap_bins.actors', '>=', $minimum)
                    ->whereRaw(self::raw("COALESCE(complement_bins.c_actors BETWEEN 1 AND {$complementMax}, false) = false"))
                    ->orderByDesc('heatmap_bins.clicks')
                    ->orderBy('heatmap_bins.bin_y')
                    ->orderBy('heatmap_bins.bin_x')
                    ->limit(self::MAX_BINS + 1)
                    ->get();
            }

            if ($rows->count() <= self::MAX_BINS) {
                break;
            }
        }

        $bins = [];

        foreach ($rows->take(self::MAX_BINS) as $row) {
            $x = max(0, (int) $row->bin_x) * $size;
            $y = max(0, (int) $row->bin_y) * $size;
            $bins[] = new HeatmapBin(
                x: $x,
                y: $y,
                size: $size,
                centerX: min($imageWidth, $x + intdiv($size, 2)),
                centerY: min($imageHeight, $y + intdiv($size, 2)),
                clicks: (int) $row->clicks,
                actors: (int) $row->actors,
                rage: $row->rage === null ? null : (int) $row->rage,
                dead: $row->dead === null ? null : (int) $row->dead,
            );
        }

        return [$bins, $size];
    }

    /**
     * @return list<HeatmapElement>
     */
    private function elements(
        QueryBuilder $base,
        ?QueryBuilder $complement,
        HeatmapQuery $query,
        string $actorKey,
        int $minimum,
        ?PageSnapshotDescriptor $snapshot,
        int $totalClicks,
        int &$total,
    ): array {
        $total = 0;

        if ($snapshot === null || ! $snapshot->isReady() || $snapshot->elementBounds === []) {
            return [];
        }

        $bounds = $snapshot->elementBounds;
        $keys = array_map(static fn (int | string $key): string => (string) $key, array_keys($bounds));

        if (count($keys) > 200) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($keys), '?'));
        $rageCondition = "COALESCE((e.properties->>'rage')::boolean, false)";
        $deadCondition = "COALESCE((e.properties->>'dead')::boolean, false)";
        $aggregate = (clone $base)
            ->selectRaw("e.properties->>'element_key' AS element_key")
            ->selectRaw('COUNT(*) AS clicks')
            ->addSelect(self::raw('COUNT(DISTINCT ' . $actorKey . ') AS actors'))
            ->addSelect(self::raw("CASE WHEN COUNT(DISTINCT {$actorKey}) FILTER (WHERE {$rageCondition}) >= {$minimum} THEN COUNT(*) FILTER (WHERE {$rageCondition}) ELSE NULL END AS rage"))
            ->addSelect(self::raw("CASE WHEN COUNT(DISTINCT {$actorKey}) FILTER (WHERE {$deadCondition}) >= {$minimum} THEN COUNT(*) FILTER (WHERE {$deadCondition}) ELSE NULL END AS dead"))
            ->whereRaw(self::raw("e.properties->>'element_key' IS NOT NULL AND (e.properties->>'element_key') IN ({$placeholders})"), $keys)
            ->groupByRaw("e.properties->>'element_key'");

        if ($complement === null) {
            $rows = $aggregate->newQuery()->fromSub($aggregate, 'heatmap_elements')
                ->where('actors', '>=', $minimum)
                ->orderByDesc('clicks')
                ->orderBy('element_key')
                ->get();
        } else {
            $complementMax = $minimum - 1;
            $complementAggregate = (clone $complement)
                ->selectRaw("e.properties->>'element_key' AS element_key")
                ->selectRaw('COUNT(*) AS c_clicks')
                ->addSelect(self::raw('COUNT(DISTINCT ' . $actorKey . ') AS c_actors'))
                ->addSelect(self::raw("COUNT(DISTINCT {$actorKey}) FILTER (WHERE {$rageCondition}) AS c_rage_actors"))
                ->addSelect(self::raw("COUNT(DISTINCT {$actorKey}) FILTER (WHERE {$deadCondition}) AS c_dead_actors"))
                ->whereRaw(self::raw("e.properties->>'element_key' IS NOT NULL AND (e.properties->>'element_key') IN ({$placeholders})"), $keys)
                ->groupByRaw("e.properties->>'element_key'");
            $rows = $aggregate->newQuery()->fromSub($aggregate, 'heatmap_elements')
                ->leftJoinSub($complementAggregate, 'complement_elements', static function (JoinClause $join): void {
                    $join->on('heatmap_elements.element_key', '=', 'complement_elements.element_key');
                })
                ->selectRaw('heatmap_elements.element_key AS element_key')
                ->addSelect(self::raw('heatmap_elements.clicks AS clicks'))
                ->addSelect(self::raw('heatmap_elements.actors AS actors'))
                ->addSelect(self::raw("CASE WHEN heatmap_elements.rage IS NULL OR complement_elements.c_rage_actors BETWEEN 1 AND {$complementMax} THEN NULL ELSE heatmap_elements.rage END AS rage"))
                ->addSelect(self::raw("CASE WHEN heatmap_elements.dead IS NULL OR complement_elements.c_dead_actors BETWEEN 1 AND {$complementMax} THEN NULL ELSE heatmap_elements.dead END AS dead"))
                ->where('heatmap_elements.actors', '>=', $minimum)
                ->whereRaw(self::raw("COALESCE(complement_elements.c_actors BETWEEN 1 AND {$complementMax}, false) = false"))
                ->orderByDesc('heatmap_elements.clicks')
                ->orderBy('heatmap_elements.element_key')
                ->get();
        }

        $total = $rows->count();
        $offset = ($query->elementPage - 1) * $query->elementLimit;
        $page = $rows->slice($offset, $query->elementLimit);
        $elements = [];

        foreach ($page as $row) {
            $key = (string) $row->element_key;
            $rect = $bounds[$key] ?? null;

            if ($rect === null) {
                continue;
            }

            $clicks = (int) $row->clicks;
            $elements[] = new HeatmapElement(
                key: $key,
                x: $rect['x'],
                y: $rect['y'],
                width: $rect['width'],
                height: $rect['height'],
                clicks: $clicks,
                actors: (int) $row->actors,
                rage: $row->rage === null ? null : (int) $row->rage,
                dead: $row->dead === null ? null : (int) $row->dead,
                share: $totalClicks > 0 ? round($clicks / $totalClicks * 100, 2) : 0.0,
            );
        }

        return $elements;
    }

    private function scrollResult(
        HeatmapQuery $query,
        QueryBuilder $base,
        ?QueryBuilder $complementBase,
        int $minimum,
        int $sampling,
        ?PageSnapshotDescriptor $snapshot,
        HeatmapResultStatus $backgroundStatus,
        int $imageWidth,
        int $imageHeight,
        bool $partialCoverage,
        bool $complementBlocked,
        string $actorKey,
    ): HeatmapResult {
        $connection = (new SignalEvent)->getConnection();
        $viewsFor = function (QueryBuilder $source) use ($actorKey): QueryBuilder {
            return (clone $source)
                ->addSelect(self::raw($actorKey . ' AS actor_id'))
                ->selectRaw("e.properties->>'view_id' AS view_id")
                ->selectRaw('e.path AS path')
                ->selectRaw("MAX((e.properties->>'reach_bp')::int) AS max_reach")
                ->groupByRaw('1, 2, 3');
        };
        $views = $viewsFor($base);
        $observed = $connection->query()->fromSub($views, 'observed_views');
        $summaryAggregate = (clone $observed)
            ->selectRaw('COUNT(*) AS views')
            ->addSelect(self::raw('COUNT(DISTINCT actor_id) AS actors'));
        $summaryRow = $summaryAggregate->newQuery()->fromSub($summaryAggregate, 'scroll_summary')
            ->where('actors', '>=', $minimum)
            ->first();

        if ($summaryRow === null) {
            $exists = (clone $observed)->selectRaw('1')->limit(1)->first() !== null;

            return $this->result($query, $exists ? HeatmapResultStatus::Suppressed : HeatmapResultStatus::NoData, $minimum, $sampling, $snapshot, $partialCoverage, $imageWidth, $imageHeight, 16);
        }

        if ($complementBlocked) {
            return $this->result($query, HeatmapResultStatus::Suppressed, $minimum, $sampling, $snapshot, $partialCoverage, $imageWidth, $imageHeight, 16);
        }

        $bandAggregate = (clone $observed)
            ->selectRaw('COUNT(*) AS views')
            ->addSelect(self::raw('COUNT(DISTINCT actor_id) AS actors'));

        for ($band = 1; $band <= self::SCROLL_BANDS; $band++) {
            $threshold = $band * 500;
            $eligible = "(COUNT(DISTINCT actor_id) FILTER (WHERE max_reach >= {$threshold}) >= {$minimum} AND (COUNT(DISTINCT actor_id) FILTER (WHERE max_reach < {$threshold}) = 0 OR COUNT(DISTINCT actor_id) FILTER (WHERE max_reach < {$threshold}) >= {$minimum}))";
            $bandAggregate->addSelect(self::raw("CASE WHEN {$eligible} THEN COUNT(*) FILTER (WHERE max_reach >= {$threshold}) ELSE NULL END AS band_{$band}_views"));
            $bandAggregate->addSelect(self::raw("CASE WHEN {$eligible} THEN COUNT(DISTINCT actor_id) FILTER (WHERE max_reach >= {$threshold}) ELSE NULL END AS band_{$band}_actors"));
        }

        $bandQuery = $bandAggregate->newQuery()->fromSub($bandAggregate, 'scroll_bands')
            ->where('scroll_bands.actors', '>=', $minimum);

        if ($complementBase !== null) {
            $complementMax = $minimum - 1;
            $complementObserved = $connection->query()->fromSub($viewsFor($complementBase), 'complement_views');
            $complementBands = (clone $complementObserved)
                ->selectRaw('COUNT(*) AS c_views')
                ->addSelect(self::raw('COUNT(DISTINCT actor_id) AS c_actors'));

            for ($band = 1; $band <= self::SCROLL_BANDS; $band++) {
                $threshold = $band * 500;
                $complementBands->addSelect(self::raw("COUNT(DISTINCT actor_id) FILTER (WHERE max_reach >= {$threshold}) AS comp_band_{$band}_reached_actors"));
                $complementBands->addSelect(self::raw("COUNT(DISTINCT actor_id) FILTER (WHERE max_reach < {$threshold}) AS comp_band_{$band}_unreached_actors"));
            }

            $bandQuery->crossJoinSub($complementBands, 'complement_bands')
                ->selectRaw('scroll_bands.views AS views')
                ->addSelect(self::raw('scroll_bands.actors AS actors'));

            for ($band = 1; $band <= self::SCROLL_BANDS; $band++) {
                $blocked = "complement_bands.comp_band_{$band}_reached_actors BETWEEN 1 AND {$complementMax} OR complement_bands.comp_band_{$band}_unreached_actors BETWEEN 1 AND {$complementMax}";
                $bandQuery->addSelect(self::raw("CASE WHEN scroll_bands.band_{$band}_views IS NULL OR {$blocked} THEN NULL ELSE scroll_bands.band_{$band}_views END AS band_{$band}_views"));
                $bandQuery->addSelect(self::raw("CASE WHEN scroll_bands.band_{$band}_actors IS NULL OR {$blocked} THEN NULL ELSE scroll_bands.band_{$band}_actors END AS band_{$band}_actors"));
            }
        }

        $bandRow = $bandQuery->first();

        if ($bandRow === null) {
            return $this->result($query, HeatmapResultStatus::Suppressed, $minimum, $sampling, $snapshot, $partialCoverage, $imageWidth, $imageHeight, 16);
        }

        $totalViews = (int) $summaryRow->views;
        $totalActors = (int) $summaryRow->actors;
        $bands = [];

        for ($band = 1; $band <= self::SCROLL_BANDS; $band++) {
            $viewsCount = $bandRow->{"band_{$band}_views"} ?? null;
            $actorsCount = $bandRow->{"band_{$band}_actors"} ?? null;
            $bands[] = new HeatmapScrollBand(
                startBp: ($band - 1) * 500,
                endBp: $band * 500,
                views: $viewsCount === null ? null : (int) $viewsCount,
                actors: $actorsCount === null ? null : (int) $actorsCount,
                reachPercent: $viewsCount === null || $totalViews < 1 ? null : round((int) $viewsCount / $totalViews * 100, 2),
                suppressed: $viewsCount === null,
            );
        }

        $status = $backgroundStatus === HeatmapResultStatus::Ready ? HeatmapResultStatus::Ready : $backgroundStatus;

        return new HeatmapResult(
            status: $status,
            type: $query->type,
            propertyId: $query->propertyId,
            path: $query->path,
            pageVersion: $query->pageVersion,
            viewport: $query->viewport,
            from: $query->from,
            until: $query->until,
            imageWidth: $imageWidth,
            imageHeight: $imageHeight,
            binSize: 16,
            scrollTotalViews: $totalViews,
            scrollTotalActors: $totalActors,
            bands: $bands,
            elementPage: $query->elementPage,
            elementLimit: $query->elementLimit,
            snapshot: $snapshot,
            cohortMinimum: $minimum,
            samplingPercent: $sampling,
            partialCoverage: $partialCoverage,
        );
    }

    /**
     * @param  list<HeatmapBin>  $bins
     * @param  list<HeatmapElement>  $elements
     */
    private function result(
        HeatmapQuery $query,
        HeatmapResultStatus $status,
        int $minimum,
        int $sampling,
        ?PageSnapshotDescriptor $snapshot,
        bool $partialCoverage,
        int $imageWidth,
        int $imageHeight,
        int $binSize,
        array $bins = [],
        array $elements = [],
        int $elementTotal = 0,
    ): HeatmapResult {
        return new HeatmapResult(
            status: $status,
            type: $query->type,
            propertyId: $query->propertyId,
            path: $query->path,
            pageVersion: $query->pageVersion,
            viewport: $query->viewport,
            from: $query->from,
            until: $query->until,
            imageWidth: $imageWidth,
            imageHeight: $imageHeight,
            binSize: $binSize,
            bins: $bins,
            elements: $elements,
            elementTotal: $elementTotal,
            elementPage: $query->elementPage,
            elementLimit: $query->elementLimit,
            snapshot: $snapshot,
            cohortMinimum: $minimum,
            samplingPercent: $sampling,
            partialCoverage: $partialCoverage,
        );
    }

    private function emptyResult(HeatmapQuery $query, HeatmapResultStatus $status, int $minimum, int $sampling): HeatmapResult
    {
        return $this->result(
            $query,
            $status,
            $minimum,
            $sampling,
            null,
            false,
            $query->viewport->canonicalWidth(),
            $query->viewport->canonicalHeight(),
            16,
        );
    }

    /**
     * @param  list<string>  $approvedPaths
     * @return array{0: ?PageSnapshotDescriptor, 1: HeatmapResultStatus, 2: int, 3: int}
     */
    private function resolveBackground(TrackedProperty $property, array $approvedPaths, HeatmapQuery $query): array
    {
        $snapshot = null;

        foreach ($approvedPaths as $path) {
            $candidate = $this->snapshots->forPage((string) $property->id, $path, $query->pageVersion, $query->viewport);

            if ($candidate === null) {
                continue;
            }

            if ($candidate->isReady()) {
                $snapshot = $candidate;

                break;
            }

            $snapshot ??= $candidate;
        }

        if ($snapshot === null) {
            return [null, HeatmapResultStatus::BackgroundMissing, $query->viewport->canonicalWidth(), $query->viewport->canonicalHeight()];
        }

        if ($snapshot->isReady()) {
            return [$snapshot, HeatmapResultStatus::Ready, (int) $snapshot->imageWidth, (int) $snapshot->imageHeight];
        }

        $status = match ($snapshot->status) {
            PageSnapshotStatus::Pending, PageSnapshotStatus::Capturing => HeatmapResultStatus::BackgroundPending,
            PageSnapshotStatus::Failed => HeatmapResultStatus::BackgroundFailed,
            default => HeatmapResultStatus::BackgroundMissing,
        };

        return [$snapshot, $status, $query->viewport->canonicalWidth(), $query->viewport->canonicalHeight()];
    }

    /**
     * @return list<string>
     */
    private function observedPages(TrackedProperty $property, int $minimum, ResolvedPrivacyPolicy $privacyPolicy): array
    {
        $connection = (new SignalEvent)->getConnection();
        $table = (new SignalEvent)->getTable();
        $since = $this->retentionCutoff($property)->toIso8601String();
        $builder = $connection->query()->from($table . ' as e')
            ->where('e.tracked_property_id', $property->id)
            ->whereIn('e.event_name', [HeatmapObservation::POINT_EVENT, HeatmapObservation::REACH_EVENT])
            ->where('e.occurred_at', '>=', $since)
            ->whereNotNull('e.properties')
            ->whereNotNull('e.path')
            ->whereRaw("e.properties->>'page_version' IS NOT NULL");

        if ($property->owner_type === null && $property->owner_id === null) {
            $builder->whereNull('e.owner_type')->whereNull('e.owner_id');
        } else {
            $builder->where('e.owner_type', $property->owner_type)->where('e.owner_id', $property->owner_id);
        }

        $this->applyConsentAccess($builder, 'e', $privacyPolicy);
        $this->applyStableActorFilter($builder, 'e');
        $aggregate = $builder
            ->selectRaw('e.path AS path')
            ->selectRaw("e.properties->>'page_version' AS page_version")
            ->addSelect(self::raw('COUNT(DISTINCT ' . $this->actorKey('e') . ') AS actors'))
            ->groupByRaw("e.path, e.properties->>'page_version'");
        $rows = $aggregate->newQuery()->fromSub($aggregate, 'observed_pages')
            ->where('actors', '>=', $minimum)
            ->orderBy('path')
            ->orderBy('page_version')
            ->limit(self::DISCOVERY_LIMIT)
            ->get();
        $result = [];

        foreach ($rows as $row) {
            if (is_string($row->path) && is_string($row->page_version)) {
                $result[] = $row->path . "\0" . $row->page_version;
            }
        }

        return $result;
    }

    private function cohortMinimum(): int
    {
        $configured = config('signals.reporting.privacy.min_cohort_size', 5);
        $value = is_int($configured) ? $configured : (is_numeric($configured) ? (int) $configured : 5);

        return max(5, $value);
    }

    private function reportingPolicy(TrackedProperty $property): ResolvedPrivacyPolicy
    {
        return $this->privacyPolicies->resolve(new PrivacyEvaluationContext(propertyId: (string) $property->id));
    }

    private function actorKey(string $alias = 'e'): string
    {
        return "CASE WHEN {$alias}.consent_id IS NOT NULL THEN 'c:' || {$alias}.consent_id::text WHEN {$alias}.signal_identity_id IS NOT NULL THEN 'i:' || {$alias}.signal_identity_id::text WHEN {$alias}.signal_session_id IS NOT NULL THEN 's:' || {$alias}.signal_session_id::text ELSE NULL END";
    }

    private function applyStableActorFilter(QueryBuilder $query, string $alias = 'e'): void
    {
        $query->where(function (QueryBuilder $actor) use ($alias): void {
            $actor->whereNotNull($alias . '.consent_id')
                ->orWhereNotNull($alias . '.signal_identity_id')
                ->orWhereNotNull($alias . '.signal_session_id');
        });
    }
}
