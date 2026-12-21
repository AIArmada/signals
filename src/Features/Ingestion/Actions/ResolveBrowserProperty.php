<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions;

use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerScopeKey;
use AIArmada\Signals\Features\Ingestion\Api\BrowserProperty;
use AIArmada\Signals\Features\Ingestion\Api\BrowserPropertyResolver;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\BrowserContextCache;
use Illuminate\Database\Eloquent\Model;

final readonly class ResolveBrowserProperty implements BrowserPropertyResolver
{
    private const int CACHE_TTL_SECONDS = 300;

    public function __construct(
        private ResolveTrackedProperty $properties,
        private BrowserContextCache $cache,
    ) {}

    public function resolve(): ?BrowserProperty
    {
        $scoped = OwnerScopeConfigFactory::fromConfig('signals.owner')->enabled;
        $owner = $scoped ? OwnerContext::resolve() : null;

        if ($scoped && ! $owner instanceof Model && ! OwnerContext::isExplicitGlobal()) {
            return null;
        }

        $scope = $scoped ? OwnerScopeKey::forOwner($owner) : OwnerScopeKey::GLOBAL;
        $cacheKey = self::cacheKey();

        return $this->cache->rememberBrowserProperty($scope, $cacheKey, function () use ($owner, $scope, $cacheKey): ?BrowserProperty {
            $cached = OwnerCache::remember(
                $owner,
                $cacheKey,
                self::CACHE_TTL_SECONDS,
                function () use ($owner, $scope): ?array {
                    $loaded = $this->properties->resolveConfiguredForOwner($owner, 'browser');

                    if (! $loaded instanceof TrackedProperty) {
                        return null;
                    }

                    $this->cache->putTrackedProperty($scope, $loaded);

                    return [
                        'id' => (string) $loaded->getKey(),
                        'write_key' => $loaded->write_key,
                    ];
                },
            );

            if (! is_array($cached)) {
                return null;
            }

            return new BrowserProperty($cached['id'], $cached['write_key']);
        });
    }

    public static function forgetCached(?string $ownerType, string | int | null $ownerId): void
    {
        $scoped = OwnerScopeConfigFactory::fromConfig('signals.owner')->enabled;
        $owner = $scoped ? OwnerContext::fromTypeAndId($ownerType, $ownerId) : null;

        OwnerCache::forget($owner, self::cacheKey());
    }

    private static function cacheKey(): string
    {
        return 'signals.browser.property.' . hash('sha256', serialize([
            'id' => config('signals.integrations.browser.tracked_property.id'),
            'slug' => config('signals.integrations.browser.tracked_property.slug'),
            'auto_create' => (bool) config('signals.integrations.browser.tracked_property.auto_create', false),
            'enabled' => (bool) config('signals.integrations.browser.enabled', false),
            'name' => config('signals.integrations.browser.tracked_property.name', 'Commerce Browser'),
            'property_type' => config('signals.defaults.property_type', 'website'),
            'timezone' => config('signals.defaults.timezone', 'UTC'),
            'currency' => config('signals.defaults.currency', 'MYR'),
        ]));
    }
}
