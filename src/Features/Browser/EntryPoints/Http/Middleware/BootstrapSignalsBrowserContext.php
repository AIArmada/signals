<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Browser\EntryPoints\Http\Middleware;

use AIArmada\Signals\Features\Ingestion\Api\BrowserIdentifierStrategy;
use AIArmada\Signals\Features\Ingestion\Api\BrowserPropertyResolver;
use AIArmada\Signals\Features\Ingestion\Api\ConsentRead;
use AIArmada\Signals\Support\Http\SignalsBrowserContextManager;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class BootstrapSignalsBrowserContext
{
    public function __construct(
        private readonly SignalsBrowserContextManager $browserContextManager,
        private readonly BrowserPropertyResolver $properties,
        private readonly ConsentRead $consent,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! (bool) config('signals.integrations.browser.enabled', false) || $this->browserContextManager->isExcluded($request)) {
            /** @var Response $response */
            $response = $next($request);

            return $response;
        }

        $property = $this->properties->resolve();
        $hasStaleCookies = $request->cookies->has($this->browserContextManager->visitorCookieName())
            || $request->cookies->has($this->browserContextManager->sessionCookieName());

        if ($property === null || ! $this->consent->allows($property->id)) {
            $response = $next($request);

            if ($this->browserContextManager->isSuppressed($request)) {
                return $response;
            }

            if ($hasStaleCookies) {
                $this->browserContextManager->forgetCookies($response);
                $response->headers->set('Cache-Control', 'private, no-store');
            }

            return $response;
        }

        $context = $this->browserContextManager->resolveOrCreate($request, $property->id);

        /** @var Response $response */
        $response = $next($request);

        if ($this->browserContextManager->isSuppressed($request)) {
            return $response;
        }

        if ($context->strategy === BrowserIdentifierStrategy::Cookie && app(ConsentRead::class)->allows($property->id)) {
            $this->browserContextManager->queueCookies($response, $context);
        } elseif ($hasStaleCookies || $context->strategy === BrowserIdentifierStrategy::Cookie) {
            $this->browserContextManager->forgetCookies($response);
        }

        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
