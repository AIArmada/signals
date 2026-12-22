<?php

declare(strict_types=1);

namespace AIArmada\Signals\Support\Http\Middleware;

use Closure;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class AuthenticateSignalsAnalytics
{
    public function __construct(
        private readonly AuthFactory $auth,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        foreach ($this->resolveGuards() as $guard) {
            if ($this->auth->guard($guard)->check()) {
                $this->auth->shouldUse($guard);

                return $next($request);
            }
        }

        return response()
            ->json(['message' => 'Unauthenticated.'], 401)
            ->header('Cache-Control', 'private, no-store');
    }

    /**
     * @return list<string|null>
     */
    private function resolveGuards(): array
    {
        $configured = config('signals.http.analytics_guard');

        if (is_string($configured)) {
            $guard = mb_trim($configured);

            return $guard === '' ? [null] : [$guard];
        }

        if (is_array($configured)) {
            $guards = [];

            foreach ($configured as $candidate) {
                if (! is_string($candidate)) {
                    continue;
                }

                $guard = mb_trim($candidate);

                if ($guard !== '' && ! in_array($guard, $guards, true)) {
                    $guards[] = $guard;
                }
            }

            return $guards !== [] ? $guards : [null];
        }

        return [null];
    }
}
