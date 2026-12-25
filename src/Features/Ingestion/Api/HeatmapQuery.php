<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

use AIArmada\Signals\Features\Ingestion\Support\HeatmapPagePolicy;
use DateTimeImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class HeatmapQuery
{
    public const int MAX_RANGE_DAYS = 90;

    public const int DEFAULT_ELEMENT_LIMIT = 25;

    public const int MAX_ELEMENT_LIMIT = 100;

    public string $path;

    public function __construct(
        public string $from,
        public string $until,
        public string $propertyId,
        string $path,
        public string $pageVersion,
        public HeatmapViewport $viewport,
        public HeatmapType $type = HeatmapType::Click,
        public ?string $segmentId = null,
        public int $elementPage = 1,
        public int $elementLimit = self::DEFAULT_ELEMENT_LIMIT,
    ) {
        if (! self::validDate($from) || ! self::validDate($until) || $from > $until) {
            throw new InvalidArgumentException('Heatmap queries require an ordered calendar range.');
        }

        $days = (int) (new DateTimeImmutable($from))->diff(new DateTimeImmutable($until))->days + 1;

        if ($days > self::MAX_RANGE_DAYS) {
            throw new InvalidArgumentException('Heatmap queries support at most 90 calendar days.');
        }

        if (! Str::isUuid($propertyId)) {
            throw new InvalidArgumentException('Heatmap queries require a tracked property identifier.');
        }

        $this->path = (new HeatmapPagePolicy)->normalizeQueryPath($path);

        if (preg_match('/\A[A-Za-z0-9._-]{1,64}\z/', $pageVersion) !== 1) {
            throw new InvalidArgumentException('Heatmap queries require a valid page version.');
        }

        if ($segmentId !== null && ($segmentId === '' || ! Str::isUuid($segmentId))) {
            throw new InvalidArgumentException('Heatmap segment identifier is invalid.');
        }

        if ($elementPage < 1 || $elementLimit < 1 || $elementLimit > self::MAX_ELEMENT_LIMIT) {
            throw new InvalidArgumentException('Heatmap element pagination is invalid.');
        }
    }

    private static function validDate(string $date): bool
    {
        return preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date) === 1
            && checkdate((int) mb_substr($date, 5, 2), (int) mb_substr($date, 8, 2), (int) mb_substr($date, 0, 4));
    }
}
