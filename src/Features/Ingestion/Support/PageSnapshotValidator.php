<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Support;

use finfo;
use InvalidArgumentException;

final class PageSnapshotValidator
{
    public const int MAX_WIDTH = 16384;

    public const int MAX_HEIGHT = 65535;

    public const int MAX_PIXEL_AREA = 100000000;

    public const int MAX_ELEMENTS = 200;

    private const string PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";

    private const string PNG_IEND = "\x00\x00\x00\x00IEND\xaeB\x60\x82";

    /**
     * @return array{contents: string, width: int, height: int, checksum: string, size_bytes: int}
     */
    public static function assertPng(mixed $contents, int $maxBytes): array
    {
        if (! is_string($contents) || $contents === '') {
            throw new InvalidArgumentException('Page snapshot image is empty.');
        }

        $size = mb_strlen($contents, '8bit');

        if ($size > $maxBytes) {
            throw new InvalidArgumentException('Page snapshot image exceeds its byte limit.');
        }

        if (mb_strlen($contents, '8bit') < 33 || ! str_starts_with($contents, self::PNG_SIGNATURE)) {
            throw new InvalidArgumentException('Page snapshot image is not a PNG.');
        }

        if ((new finfo(FILEINFO_MIME_TYPE))->buffer($contents) !== 'image/png') {
            throw new InvalidArgumentException('Page snapshot image MIME type is not PNG.');
        }

        $ihdrLength = unpack('N', mb_substr($contents, 8, 4, '8bit'));

        if (! is_array($ihdrLength) || ($ihdrLength[1] ?? null) !== 13 || mb_substr($contents, 12, 4, '8bit') !== 'IHDR') {
            throw new InvalidArgumentException('Page snapshot PNG header is invalid.');
        }

        $dimensions = unpack('Nwidth/Nheight', mb_substr($contents, 16, 8, '8bit'));

        if (! is_array($dimensions)) {
            throw new InvalidArgumentException('Page snapshot PNG dimensions are unreadable.');
        }

        $width = (int) $dimensions['width'];
        $height = (int) $dimensions['height'];

        if ($width < 1 || $width > self::MAX_WIDTH || $height < 1 || $height > self::MAX_HEIGHT || $width * $height > self::MAX_PIXEL_AREA) {
            throw new InvalidArgumentException('Page snapshot PNG dimensions are out of bounds.');
        }

        if (! str_ends_with($contents, self::PNG_IEND)) {
            throw new InvalidArgumentException('Page snapshot PNG is truncated.');
        }

        return [
            'contents' => $contents,
            'width' => $width,
            'height' => $height,
            'checksum' => hash('sha256', $contents),
            'size_bytes' => $size,
        ];
    }

    /**
     * @return array<string, array{x: int, y: int, width: int, height: int}>
     */
    public static function assertElementBounds(mixed $bounds, int $imageWidth, int $imageHeight): array
    {
        if (! is_array($bounds) || count($bounds) > self::MAX_ELEMENTS) {
            throw new InvalidArgumentException('Page snapshot element bounds are invalid.');
        }

        $normalized = [];

        foreach ($bounds as $key => $rect) {
            $normalizedKey = (string) $key;

            if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,63}\z/', $normalizedKey) !== 1 || ! is_array($rect)) {
                throw new InvalidArgumentException('Page snapshot element key or bounds are invalid.');
            }

            $x = $rect['x'] ?? null;
            $y = $rect['y'] ?? null;
            $width = $rect['width'] ?? null;
            $height = $rect['height'] ?? null;

            if (! is_int($x) || ! is_int($y) || ! is_int($width) || ! is_int($height)
                || $x < 0 || $y < 0 || $width < 1 || $height < 1
                || $x + $width > $imageWidth || $y + $height > $imageHeight) {
                throw new InvalidArgumentException('Page snapshot element bounds are outside the captured image.');
            }

            $normalized[$normalizedKey] = ['x' => $x, 'y' => $y, 'width' => $width, 'height' => $height];
        }

        return $normalized;
    }
}
