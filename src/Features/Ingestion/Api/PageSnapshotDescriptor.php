<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

use Carbon\CarbonImmutable;

final readonly class PageSnapshotDescriptor
{
    /**
     * @param  array<string, array{x: int, y: int, width: int, height: int}>  $elementBounds
     */
    public function __construct(
        public string $id,
        public string $propertyId,
        public string $path,
        public string $pageVersion,
        public HeatmapViewport $viewport,
        public PageSnapshotStatus $status,
        public int $viewportWidth,
        public int $viewportHeight,
        public ?int $documentWidth,
        public ?int $documentHeight,
        public ?int $imageWidth,
        public ?int $imageHeight,
        public array $elementBounds,
        public CarbonImmutable $requestedAt,
        public ?CarbonImmutable $startedAt,
        public ?CarbonImmutable $capturedAt,
        public ?CarbonImmutable $failedAt,
        public ?CarbonImmutable $expiresAt,
        public int $attempts,
        public ?string $failureCode,
    ) {}

    public function isExpired(?CarbonImmutable $now = null): bool
    {
        return $this->expiresAt === null || $this->expiresAt->lessThanOrEqualTo($now ?? CarbonImmutable::now());
    }

    public function isReady(?CarbonImmutable $now = null): bool
    {
        return $this->status === PageSnapshotStatus::Ready
            && ! $this->isExpired($now)
            && $this->imageWidth !== null
            && $this->imageHeight !== null;
    }
}
