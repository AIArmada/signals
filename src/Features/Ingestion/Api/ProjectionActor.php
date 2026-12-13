<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

final readonly class ProjectionActor
{
    public function __construct(
        public string $propertyId,
        public string $bucket,
        public ?string $ownerType,
        public ?string $ownerId,
        public string $actorKind,
        public string $actorId,
        public bool $converted,
    ) {}
}
