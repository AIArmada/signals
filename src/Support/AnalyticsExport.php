<?php

declare(strict_types=1);

namespace AIArmada\Signals\Support;

use Generator;
use InvalidArgumentException;

final class AnalyticsExport
{
    /**
     * @param  array{rows: list<array{dimensions: array<string, string|null>, value: string|null}>, truncated: bool, currency: string|null}  $result
     * @return Generator<int, string>
     */
    public static function chunks(array $result, string $format): Generator
    {
        if ($result['truncated']) {
            throw new InvalidArgumentException('Cannot export truncated analytics results.');
        }

        if ($format === 'json') {
            yield json_encode($result, JSON_THROW_ON_ERROR);

            return;
        }

        if ($format !== 'csv') {
            throw new InvalidArgumentException('Unsupported analytics export format.');
        }

        yield from self::csvLines($result['rows']);
    }

    /**
     * @param  list<array{dimensions: array<string, string|null>, value: string|null}>  $rows
     * @return Generator<int, string>
     */
    private static function csvLines(array $rows): Generator
    {
        $dimensions = array_keys($rows[0]['dimensions'] ?? []);
        yield self::line([...$dimensions, 'value']);

        foreach ($rows as $row) {
            $cells = [];

            foreach ($dimensions as $dimension) {
                $value = $row['dimensions'][$dimension] ?? '';

                if (preg_match('/\\A[\\s\\x00-\\x1f]*[=+@-]|\\A[\\x00-\\x1f]/u', $value) === 1) {
                    $value = "'" . $value;
                }

                $cells[] = $value;
            }

            yield self::line([...$cells, $row['value'] ?? '']);
        }
    }

    /** @param  list<string>  $cells */
    private static function line(array $cells): string
    {
        return implode(',', array_map(static fn (string $cell): string => '"' . str_replace('"', '""', $cell) . '"', $cells)) . "\r\n";
    }
}
