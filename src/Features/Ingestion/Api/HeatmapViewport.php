<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

use InvalidArgumentException;

enum HeatmapViewport: string
{
    case Mobile = 'mobile';
    case Tablet = 'tablet';
    case Desktop = 'desktop';
    case Wide = 'wide';

    public static function fromWidth(int $width): self
    {
        return match (true) {
            $width >= 1 && $width <= 599 => self::Mobile,
            $width >= 600 && $width <= 1023 => self::Tablet,
            $width >= 1024 && $width <= 1599 => self::Desktop,
            $width >= 1600 && $width <= 8192 => self::Wide,
            default => throw new InvalidArgumentException('Viewport width is outside the supported range.'),
        };
    }

    public function canonicalWidth(): int
    {
        return match ($this) {
            self::Mobile => 390,
            self::Tablet => 820,
            self::Desktop => 1440,
            self::Wide => 1920,
        };
    }

    public function canonicalHeight(): int
    {
        return match ($this) {
            self::Mobile => 844,
            self::Tablet => 1180,
            self::Desktop => 900,
            self::Wide => 1080,
        };
    }

    public function minWidth(): int
    {
        return match ($this) {
            self::Mobile => 1,
            self::Tablet => 600,
            self::Desktop => 1024,
            self::Wide => 1600,
        };
    }

    public function maxWidth(): int
    {
        return match ($this) {
            self::Mobile => 599,
            self::Tablet => 1023,
            self::Desktop => 1599,
            self::Wide => 8192,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Mobile => 'Mobile',
            self::Tablet => 'Tablet',
            self::Desktop => 'Desktop',
            self::Wide => 'Wide',
        };
    }
}
