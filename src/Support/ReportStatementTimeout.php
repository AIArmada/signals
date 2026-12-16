<?php

declare(strict_types=1);

namespace AIArmada\Signals\Support;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Throwable;

final class ReportStatementTimeout
{
    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public static function run(ConnectionInterface $connection, Closure $callback, ?int $timeoutMs = null): mixed
    {
        $timeout = $timeoutMs ?? (int) config('signals.reporting.statement_timeout_ms', 15000);

        if ($timeout <= 0) {
            return $callback();
        }

        $current = $connection->selectOne("SELECT current_setting('statement_timeout') AS value");
        $currentMs = self::milliseconds(is_object($current) ? (string) ($current->value ?? '0') : '0');

        $inTransaction = $connection->transactionLevel() > 0
            || ($connection instanceof Connection && $connection->getPdo()->inTransaction());

        $shouldOverride = $currentMs === 0 || $currentMs > $timeout;

        if (! $inTransaction) {
            if (! $shouldOverride) {
                return $callback();
            }

            return $connection->transaction(static function () use ($connection, $timeout, $callback): mixed {
                $connection->statement('SET LOCAL statement_timeout = ' . $timeout);

                return $callback();
            });
        }

        $savepoint = 'sig_timeout_' . bin2hex(random_bytes(8));
        $connection->statement('SAVEPOINT ' . $savepoint);

        try {
            if ($shouldOverride) {
                $connection->statement('SET LOCAL statement_timeout = ' . $timeout);
            }

            $result = $callback();

            if ($shouldOverride) {
                $connection->statement('SET LOCAL statement_timeout = ' . $currentMs);
            }

            $connection->statement('RELEASE SAVEPOINT ' . $savepoint);

            return $result;
        } catch (Throwable $exception) {
            try {
                $connection->statement('ROLLBACK TO SAVEPOINT ' . $savepoint);
                $connection->statement('RELEASE SAVEPOINT ' . $savepoint);
            } catch (Throwable) {
            }

            throw $exception;
        }
    }

    private static function milliseconds(string $value): int
    {
        $value = mb_trim($value);

        if ($value === '' || $value === '0') {
            return 0;
        }

        if (preg_match('/\A(\d+)\s*(ms|s|min|h|d)?\z/', $value, $matches) !== 1) {
            return 0;
        }

        $amount = (int) $matches[1];
        $multipliers = ['ms' => 1, 's' => 1000, 'min' => 60_000, 'h' => 3_600_000, 'd' => 86_400_000];

        return $amount * $multipliers[$matches[2] ?? 'ms'];
    }
}
