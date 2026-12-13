<?php

declare(strict_types=1);

namespace AIArmada\Signals\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;

final class SignalConsentDenied extends AuthorizationException
{
    public function __construct()
    {
        parent::__construct('Signals collection requires an active consent grant for this property and purpose.');
    }
}
