<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Support;

use Closure;

final class VerifiedSignalContexts
{
    /** @var list<LockedSignalContext> */
    private array $contexts = [];

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public function run(LockedSignalContext $context, Closure $callback): mixed
    {
        $this->contexts[] = $context;

        try {
            return $callback();
        } finally {
            array_pop($this->contexts);
        }
    }

    public function current(): ?LockedSignalContext
    {
        return $this->contexts === [] ? null : $this->contexts[count($this->contexts) - 1];
    }
}
