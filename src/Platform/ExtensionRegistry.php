<?php

declare(strict_types=1);

namespace AIArmada\Signals\Platform;

use Illuminate\Contracts\Container\Container;
use RuntimeException;

final class ExtensionRegistry
{
    /** @param array<string, list<string>> $slots */
    public function __construct(
        private readonly Container $container,
        private readonly array $slots,
    ) {}

    /** @return list<string> */
    public function classesFor(string $slot): array
    {
        return $this->slots[$slot] ?? [];
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>|null  $expectedInterface
     * @return ($expectedInterface is null ? list<object> : list<T>)
     */
    public function resolve(string $slot, ?string $expectedInterface = null): array
    {
        $resolved = [];
        foreach ($this->classesFor($slot) as $class) {
            $instance = $this->container->make($class);
            if (! is_object($instance)) {
                throw new RuntimeException("Extension {$class} in slot '{$slot}' must resolve to an object.");
            }

            if ($expectedInterface !== null && ! $instance instanceof $expectedInterface) {
                throw new RuntimeException("Extension {$class} in slot '{$slot}' must implement {$expectedInterface}.");
            }
            $resolved[] = $instance;
        }

        return $resolved;
    }
}
