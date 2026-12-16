<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

interface TelemetryRead
{
    /** @return array<string, string> */
    public function propertyOptions(): array;

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     */
    public function constrainToOwnedProperties(Builder $query, string $propertyColumn): void;

    /** @return array<string, string> */
    public function searchPropertyOptions(string $search): array;

    public function propertyLabel(string $id): ?string;

    /** @param list<string> $ids
     * @return array<string, PropertyDetails>
     */
    public function propertyDetails(array $ids): array;

    public function propertyCurrency(string $id): ?string;

    public function propertyTimezone(string $id): string;

    public function requirePropertyCurrency(string $id): string;

    public function propertyCurrencyForWrite(string $id): string;

    /** @return array{tracked_properties:int,identities:int|null,visitors:int|null,converted_visitors:int|null} */
    public function counts(?string $propertyId, CarbonImmutable $startAt, CarbonImmutable $endAt): array;

    /** @return array{tracked_properties:int,raw_incomplete:bool,currency:string|null} */
    public function dashboardCoverage(?string $propertyId, CarbonImmutable $startAt): array;
}
