<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

final class ReportRequester
{
    public static function resolve(string $type, string $id): ?Model
    {
        $provider = config('signals.reporting.requester_provider') ?? config('auth.guards.' . config('auth.defaults.guard') . '.provider');

        if (! is_string($provider) || $provider === '') {
            return null;
        }

        $requester = Auth::createUserProvider($provider)?->retrieveById($id);

        return $requester instanceof Model && $requester->getMorphClass() === $type ? $requester : null;
    }
}
