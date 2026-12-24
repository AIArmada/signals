<?php

declare(strict_types=1);

namespace AIArmada\Signals\Data;

use AIArmada\Signals\Features\Ingestion\Api\BrowserIdentifierStrategy;

final readonly class SignalsBrowserContext
{
    public function __construct(
        public ?string $visitorId,
        public ?string $sessionId,
        public ?string $sessionStartedAt = null,
        public bool $visitorWasGenerated = false,
        public bool $sessionWasGenerated = false,
        public BrowserIdentifierStrategy $strategy = BrowserIdentifierStrategy::Cookie,
    ) {}
}
