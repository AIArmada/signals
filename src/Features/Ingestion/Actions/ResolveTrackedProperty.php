<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class ResolveTrackedProperty
{
    public function resolveForModel(Model $model, string $integration, ?string $propertyType = null): ?TrackedProperty
    {
        $attributes = $model->getAttributes();

        if (! array_key_exists('owner_type', $attributes) || ! array_key_exists('owner_id', $attributes)) {
            throw new InvalidArgumentException('Trusted signal source requires explicit source ownership.');
        }

        return $this->resolveForOwnerReference($attributes['owner_type'], $attributes['owner_id'], $propertyType, $integration);
    }

    public function resolveForOwner(?Model $owner, ?string $propertyType = null, ?string $integration = null): ?TrackedProperty
    {
        $configuredId = $integration === null ? null : config("signals.integrations.{$integration}.tracked_property.id");

        if ($configuredId !== null) {
            return $this->resolveConfiguredProperty($owner, $propertyType, $integration);
        }

        $query = $this->activeProperties($owner, $propertyType);

        $properties = $query
            ->orderBy('created_at')
            ->limit(2)
            ->get();

        if ($properties->count() !== 1) {
            if ($properties->isEmpty() && $this->shouldAutoCreate($integration)) {
                return $this->createDefaultProperty($owner, $propertyType, (string) $integration);
            }

            return null;
        }

        return $properties->first();
    }

    public function resolveConfiguredForOwner(?Model $owner, string $integration, ?string $propertyType = null): ?TrackedProperty
    {
        $propertyId = config("signals.integrations.{$integration}.tracked_property.id");

        if ($propertyId !== null) {
            return $this->resolveConfiguredProperty($owner, $propertyType, $integration);
        }

        $slug = config("signals.integrations.{$integration}.tracked_property.slug");

        if (! is_string($slug) || $slug === '') {
            return null;
        }

        $property = $this->activeProperties($owner, $propertyType)->where('slug', $slug)->first();

        if ($property instanceof TrackedProperty) {
            return $property;
        }

        return $this->shouldAutoCreate($integration)
            ? $this->createDefaultProperty($owner, $propertyType, $integration)
            : null;
    }

    public function resolveForOwnerReference(?string $ownerType, string | int | null $ownerId, ?string $propertyType = null, ?string $integration = null): ?TrackedProperty
    {
        $owner = OwnerContext::fromTypeAndIdOrFail($ownerType, $ownerId);

        return $this->resolveForOwner($owner, $propertyType, $integration);
    }

    private function resolveConfiguredProperty(?Model $owner, ?string $propertyType, ?string $integration): ?TrackedProperty
    {
        if ($integration === null || $integration === '') {
            return null;
        }

        $propertyId = config("signals.integrations.{$integration}.tracked_property.id");

        if (! is_string($propertyId) || ! Str::isUuid($propertyId)) {
            return null;
        }

        $property = $this->activeProperties($owner, $propertyType)->whereKey($propertyId)->first();

        return $property instanceof TrackedProperty ? $property : null;
    }

    /** @return Builder<TrackedProperty> */
    private function activeProperties(?Model $owner, ?string $propertyType): Builder
    {
        $query = TrackedProperty::query()
            ->withoutOwnerScope()
            ->where('is_active', true)
            ->where('type', $propertyType ?? (string) config('signals.defaults.property_type', 'website'));

        if ($owner instanceof Model) {
            return $query->where('owner_type', $owner->getMorphClass())
                ->where('owner_id', (string) $owner->getKey());
        }

        return $query->whereNull('owner_type')->whereNull('owner_id');
    }

    private function shouldAutoCreate(?string $integration): bool
    {
        if ($integration === null || $integration === '') {
            return false;
        }

        return (bool) config("signals.integrations.{$integration}.enabled", false)
            && (bool) config("signals.integrations.{$integration}.tracked_property.auto_create", false);
    }

    private function createDefaultProperty(?Model $owner, ?string $propertyType, string $integration): ?TrackedProperty
    {
        $slug = (string) config("signals.integrations.{$integration}.tracked_property.slug", 'commerce');
        $name = (string) config("signals.integrations.{$integration}.tracked_property.name", 'Commerce');
        $type = $propertyType ?? (string) config('signals.defaults.property_type', 'website');

        return OwnerContext::withOwner($owner, function () use ($owner, $slug, $name, $type, $integration): ?TrackedProperty {
            $property = TrackedProperty::query()->withoutOwnerScope()->firstOrCreate([
                'owner_type' => $owner?->getMorphClass(),
                'owner_id' => $owner?->getKey(),
                'slug' => $slug,
            ], [
                'name' => $name,
                'type' => $type,
                'timezone' => (string) config('signals.defaults.timezone', 'UTC'),
                'currency' => (string) config('signals.defaults.currency', 'MYR'),
                'is_active' => true,
                'settings' => [
                    'integration' => $integration,
                    'auto_created' => true,
                ],
            ]);

            return $property->is_active && $property->type === $type ? $property : null;
        });
    }
}
