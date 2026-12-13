<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Signals\Features\Ingestion\Api\BrowserProperty;
use AIArmada\Signals\Features\Ingestion\Api\BrowserPropertyResolver;
use Illuminate\Database\Eloquent\Model;

final readonly class ResolveBrowserProperty implements BrowserPropertyResolver
{
    public function __construct(private ResolveTrackedProperty $properties) {}

    public function resolve(): ?BrowserProperty
    {
        $scoped = OwnerScopeConfigFactory::fromConfig('signals.owner')->enabled;
        $owner = $scoped ? OwnerContext::resolve() : null;

        if ($scoped && ! $owner instanceof Model && ! OwnerContext::isExplicitGlobal()) {
            return null;
        }

        $property = $this->properties->resolveConfiguredForOwner($owner, 'browser');

        return $property === null ? null : new BrowserProperty((string) $property->getKey(), $property->write_key);
    }
}
