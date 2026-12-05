<?php

declare(strict_types=1);

namespace AIArmada\Signals\Support;

use Illuminate\Database\QueryException;

final class DuplicateKeyViolation
{
    public static function is(QueryException $exception): bool
    {
        return (string) ($exception->errorInfo[0] ?? $exception->getCode()) === '23505';
    }
}
