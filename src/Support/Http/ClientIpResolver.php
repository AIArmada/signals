<?php

declare(strict_types=1);

namespace AIArmada\Signals\Support\Http;

use Illuminate\Http\Request;

final class ClientIpResolver
{
    public static function fromRequest(Request $request): ?string
    {
        if ($request->isFromTrustedProxy()) {
            $cfIp = $request->header('CF-Connecting-IP');

            if ($cfIp !== null && filter_var($cfIp, FILTER_VALIDATE_IP) !== false) {
                return $cfIp;
            }
        }

        return $request->ip();
    }
}
