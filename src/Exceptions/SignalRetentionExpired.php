<?php

declare(strict_types=1);

namespace AIArmada\Signals\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

final class SignalRetentionExpired extends HttpException
{
    public function __construct()
    {
        parent::__construct(422, 'The requested observation belongs to a finalized telemetry bucket.');
    }
}
