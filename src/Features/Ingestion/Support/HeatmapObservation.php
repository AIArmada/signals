<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Support;

use AIArmada\Signals\Features\Ingestion\Api\HeatmapViewport;
use InvalidArgumentException;

final class HeatmapObservation
{
    public const string POINT_EVENT = 'custom.engagement.heatmap.point';

    public const string REACH_EVENT = 'custom.engagement.heatmap.reach';

    public const string RESERVED_PREFIX = 'custom.engagement.heatmap';

    /** @var list<string> */
    private const BASE_KEYS = [
        'page_version',
        'viewport_bucket',
        'viewport_width',
        'viewport_height',
        'document_width',
        'document_height',
        'scroll_x',
        'scroll_y',
        'view_id',
    ];

    /** @var list<string> */
    private const POINT_KEYS = [
        ...self::BASE_KEYS,
        'x_bp',
        'y_bp',
        'element_key',
        'element_x_bp',
        'element_y_bp',
        'rage',
        'dead',
    ];

    /** @var list<string> */
    private const REACH_KEYS = [
        ...self::BASE_KEYS,
        'reach_bp',
    ];

    /** @var list<string> */
    private const SPATIAL_KEYS = [
        ...self::POINT_KEYS,
        'reach_bp',
    ];

    private const int POSITION_TOLERANCE_PX = 2;

    private const int BASIS_POINT_TOLERANCE = 1;

    public static function isExperienceEvent(string $name): bool
    {
        return $name === self::POINT_EVENT || $name === self::REACH_EVENT;
    }

    public static function isReservedName(string $name): bool
    {
        return str_starts_with($name, self::RESERVED_PREFIX);
    }

    public static function assertEventName(string $name): void
    {
        if (self::isReservedName($name) && ! self::isExperienceEvent($name)) {
            throw new InvalidArgumentException('Reserved Signals heatmap event variant is not allowed.');
        }
    }

    /** @return list<string> */
    public static function spatialKeys(): array
    {
        return self::SPATIAL_KEYS;
    }

    /** @param array<string, mixed> $properties */
    public static function assertNoSpatialPropertiesForOtherEvents(string $name, array $properties): void
    {
        if (self::isExperienceEvent($name)) {
            return;
        }

        if (array_intersect_key($properties, array_flip(self::spatialKeys())) !== []) {
            throw new InvalidArgumentException('Spatial Signals properties are only allowed on heatmap observations.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function pointProperties(mixed $properties): array
    {
        $values = self::arrayValue($properties);
        self::assertKeys($values, self::POINT_KEYS, [
            ...self::BASE_KEYS,
            'x_bp',
            'y_bp',
        ]);
        $base = self::baseGeometry($values);
        self::assertDocumentPosition($values, $base, 'x_bp', 'y_bp');
        $result = [
            ...$base,
            'x_bp' => self::intValue($values, 'x_bp', 0, 10000),
            'y_bp' => self::intValue($values, 'y_bp', 0, 10000),
            'rage' => self::boolValue($values, 'rage'),
            'dead' => self::boolValue($values, 'dead'),
        ];

        $hasElement = array_key_exists('element_key', $values)
            || array_key_exists('element_x_bp', $values)
            || array_key_exists('element_y_bp', $values);

        if ($hasElement) {
            $key = $values['element_key'] ?? null;

            if (! is_string($key) || preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,63}\z/', $key) !== 1) {
                throw new InvalidArgumentException('Invalid heatmap element identifier.');
            }

            $result['element_key'] = $key;
            $result['element_x_bp'] = self::intValue($values, 'element_x_bp', 0, 10000);
            $result['element_y_bp'] = self::intValue($values, 'element_y_bp', 0, 10000);
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public static function reachProperties(mixed $properties): array
    {
        $values = self::arrayValue($properties);
        self::assertKeys($values, self::REACH_KEYS, self::REACH_KEYS);
        $base = self::baseGeometry($values);
        $reachBp = self::intValue($values, 'reach_bp', 0, 10000);
        $observed = min($base['document_height'], $base['scroll_y'] + $base['viewport_height']);
        $expected = (int) round($observed / $base['document_height'] * 10000);

        if (abs($reachBp - $expected) > self::BASIS_POINT_TOLERANCE) {
            throw new InvalidArgumentException('Heatmap reach does not match its page geometry.');
        }

        return [...$base, 'reach_bp' => $reachBp];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function sanitizePayload(array $payload): array
    {
        $sanitized = array_intersect_key($payload, array_flip([
            'event_name',
            'event_category',
            'occurred_at',
            'path',
            'properties',
            'anonymous_id',
            'session_identifier',
            'consent_token',
            'consent_revision',
            'idempotency_key',
        ]));
        $sanitized['event_category'] = 'engagement';

        return $sanitized;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function baseGeometry(array $values): array
    {
        $pageVersion = $values['page_version'] ?? null;

        if (! is_string($pageVersion) || preg_match('/\A[A-Za-z0-9._-]{1,64}\z/', $pageVersion) !== 1) {
            throw new InvalidArgumentException('Invalid heatmap page version.');
        }

        $viewport = HeatmapViewport::tryFrom($values['viewport_bucket'] ?? null);

        if (! $viewport instanceof HeatmapViewport) {
            throw new InvalidArgumentException('Invalid heatmap viewport bucket.');
        }

        $viewportWidth = self::intValue($values, 'viewport_width', 1, 8192);
        $viewportHeight = self::intValue($values, 'viewport_height', 1, 8192);
        $documentWidth = self::intValue($values, 'document_width', 1, 16384);
        $documentHeight = self::intValue($values, 'document_height', 1, 65535);

        if (HeatmapViewport::fromWidth($viewportWidth) !== $viewport) {
            throw new InvalidArgumentException('Heatmap viewport bucket does not match the viewport width.');
        }

        if ($documentWidth < $viewportWidth - self::POSITION_TOLERANCE_PX || $documentHeight < $viewportHeight - self::POSITION_TOLERANCE_PX) {
            throw new InvalidArgumentException('Heatmap document dimensions cannot be smaller than the viewport.');
        }

        $scrollX = self::intValue($values, 'scroll_x', 0, max(0, $documentWidth - $viewportWidth) + self::POSITION_TOLERANCE_PX);
        $scrollY = self::intValue($values, 'scroll_y', 0, max(0, $documentHeight - $viewportHeight) + self::POSITION_TOLERANCE_PX);
        $viewId = $values['view_id'] ?? null;

        if (! is_string($viewId) || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/iD', $viewId) !== 1) {
            throw new InvalidArgumentException('Invalid heatmap view identifier.');
        }

        return [
            'page_version' => $pageVersion,
            'viewport_bucket' => $viewport->value,
            'viewport_width' => $viewportWidth,
            'viewport_height' => $viewportHeight,
            'document_width' => $documentWidth,
            'document_height' => $documentHeight,
            'scroll_x' => $scrollX,
            'scroll_y' => $scrollY,
            'view_id' => mb_strtolower($viewId),
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $base
     */
    private static function assertDocumentPosition(array $values, array $base, string $xKey, string $yKey): void
    {
        $x = self::intValue($values, $xKey, 0, 10000);
        $y = self::intValue($values, $yKey, 0, 10000);
        $documentX = $x * $base['document_width'] / 10000;
        $documentY = $y * $base['document_height'] / 10000;
        $minX = max(0, $base['scroll_x']);
        $minY = max(0, $base['scroll_y']);
        $maxX = min($base['document_width'], $base['scroll_x'] + $base['viewport_width']);
        $maxY = min($base['document_height'], $base['scroll_y'] + $base['viewport_height']);
        $toleranceX = max((float) self::POSITION_TOLERANCE_PX, $base['document_width'] / 10000);
        $toleranceY = max((float) self::POSITION_TOLERANCE_PX, $base['document_height'] / 10000);

        if ($documentX < $minX - $toleranceX || $documentX > $maxX + $toleranceX
            || $documentY < $minY - $toleranceY || $documentY > $maxY + $toleranceY) {
            throw new InvalidArgumentException('Heatmap point position is outside the visible document geometry.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function arrayValue(mixed $properties): array
    {
        if (! is_array($properties) || ($properties !== [] && array_is_list($properties))) {
            throw new InvalidArgumentException('Heatmap properties must be an object.');
        }

        return $properties;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  list<string>  $allowed
     * @param  list<string>  $required
     */
    private static function assertKeys(array $values, array $allowed, array $required): void
    {
        if (array_diff_key($values, array_flip($allowed)) !== []) {
            throw new InvalidArgumentException('Undeclared heatmap property.');
        }

        if (array_diff($required, array_keys($values)) !== []) {
            throw new InvalidArgumentException('Required heatmap property is missing.');
        }
    }

    /** @param array<string, mixed> $values */
    private static function intValue(array $values, string $key, int $minimum, int $maximum): int
    {
        $value = $values[$key] ?? null;

        if (! is_int($value) || $value < $minimum || $value > $maximum) {
            throw new InvalidArgumentException('Heatmap integer property is out of range.');
        }

        return $value;
    }

    /** @param array<string, mixed> $values */
    private static function boolValue(array $values, string $key): bool
    {
        if (! array_key_exists($key, $values)) {
            return false;
        }

        if (! is_bool($values[$key])) {
            throw new InvalidArgumentException('Heatmap boolean property is invalid.');
        }

        return $values[$key];
    }
}
