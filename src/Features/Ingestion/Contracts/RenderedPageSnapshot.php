<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Contracts;

final readonly class RenderedPageSnapshot
{
    /**
     * @param  array<string, array{x: int, y: int, width: int, height: int}>  $elementBounds
     */
    public function __construct(
        public string $contents,
        public int $width,
        public int $height,
        public int $documentWidth,
        public int $documentHeight,
        public string $checksum,
        public int $sizeBytes,
        public array $elementBounds,
    ) {}
}
