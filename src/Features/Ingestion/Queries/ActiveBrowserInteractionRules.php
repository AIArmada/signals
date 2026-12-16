<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Queries;

use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Ingestion\Api\BrowserInteractionRules;
use AIArmada\Signals\Features\Ingestion\Models\SignalInteractionRule;
use AIArmada\Signals\Features\Ingestion\Support\SignalOwnershipGuard;

final readonly class ActiveBrowserInteractionRules implements BrowserInteractionRules
{
    private const int CACHE_TTL_SECONDS = 300;

    private const string CACHE_KEY = 'signals.browser.interaction-rules';

    public function forProperty(string $propertyId): array
    {
        if (! (bool) config('signals.integrations.browser.interaction_tracking.enabled', true)) {
            return [];
        }

        $includeRulesWithoutSelector = (bool) config('signals.integrations.browser.interaction_tracking.include_rules_without_selector', false);
        $scoped = SignalOwnershipGuard::ownerScopingEnabled();
        $owner = $scoped ? OwnerContext::resolve() : null;

        if ($scoped) {
            OwnerContext::assertResolvedOrExplicitGlobal(
                $owner,
                sprintf('%s requires an owner context or explicit global context.', SignalInteractionRule::class),
            );
        }

        /** @var list<array{propertyId: string|null, rule: array<string, mixed>}> $cached */
        $cached = OwnerCache::remember($owner, self::CACHE_KEY, self::CACHE_TTL_SECONDS, static function (): array {
            return SignalInteractionRule::query()
                ->forOwner()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('created_at')
                ->get([
                    'id',
                    'tracked_property_id',
                    'name',
                    'slug',
                    'trigger_type',
                    'event_name',
                    'event_category',
                    'selector',
                    'page_pattern',
                    'settings',
                ])
                ->map(static fn (SignalInteractionRule $rule): array => [
                    'propertyId' => $rule->tracked_property_id === null ? null : (string) $rule->tracked_property_id,
                    'rule' => [
                        'id' => (string) $rule->getKey(),
                        'name' => (string) $rule->name,
                        'slug' => (string) $rule->slug,
                        'trigger_type' => (string) $rule->trigger_type,
                        'event_name' => (string) $rule->event_name,
                        'event_category' => $rule->event_category,
                        'selector' => $rule->selector,
                        'page_pattern' => $rule->page_pattern,
                        'settings' => is_array($rule->settings) ? $rule->settings : null,
                    ],
                ])
                ->values()
                ->all();
        });

        $rules = [];

        foreach ($cached as $entry) {
            if ($entry['propertyId'] !== null && $entry['propertyId'] !== $propertyId) {
                continue;
            }

            $rule = $entry['rule'];

            if (! $includeRulesWithoutSelector
                && $rule['trigger_type'] !== 'media'
                && ($rule['selector'] === null || $rule['selector'] === '')) {
                continue;
            }

            $rules[] = $rule;
        }

        return $rules;
    }

    public static function forgetCached(?string $ownerType, string | int | null $ownerId): void
    {
        $scoped = SignalOwnershipGuard::ownerScopingEnabled();
        $owner = $scoped ? OwnerContext::fromTypeAndId($ownerType, $ownerId) : null;

        OwnerCache::forget($owner, self::CACHE_KEY);
    }
}
