<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Browser\EntryPoints\Listeners;

use AIArmada\Signals\Features\Browser\Api\TrackerMarkup;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class InjectSignalsTrackerIntoHtmlResponse
{
    public function __construct(private readonly TrackerMarkup $trackerRenderer) {}

    public function handle(RequestHandled $event): void
    {
        if (! (bool) config('signals.integrations.browser.enabled', false)) {
            return;
        }

        if (! (bool) config('signals.integrations.browser.auto_inject', true)) {
            return;
        }

        if (! $event->request->isMethod('GET')) {
            return;
        }

        /** @var SymfonyResponse $response */
        $response = $event->response;

        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
            return;
        }

        if ($response instanceof BinaryFileResponse || $response instanceof StreamedResponse) {
            return;
        }

        $contentType = mb_strtolower((string) $response->headers->get('Content-Type', ''));

        if ($contentType !== '' && ! str_contains($contentType, 'text/html') && ! str_contains($contentType, 'application/xhtml+xml')) {
            return;
        }

        $content = $response->getContent();

        if (! is_string($content) || $content === '') {
            return;
        }

        if (str_contains($content, 'data-signals-tracker=')) {
            $response->headers->set('Cache-Control', 'private, no-store');

            return;
        }

        $markup = $this->trackerRenderer->render();

        if ($markup === '') {
            return;
        }

        $response->headers->set('Cache-Control', 'private, no-store');
        $response->setContent($this->injectMarkup($content, $markup));
    }

    private function injectMarkup(string $content, string $markup): string
    {
        $bodyPosition = mb_strripos($content, '</body>', 0, '8bit');

        if ($bodyPosition !== false) {
            return substr_replace($content, $markup . PHP_EOL, $bodyPosition, 0);
        }

        $htmlPosition = mb_strripos($content, '</html>', 0, '8bit');

        if ($htmlPosition !== false) {
            return substr_replace($content, $markup . PHP_EOL, $htmlPosition, 0);
        }

        return $content . PHP_EOL . $markup;
    }
}
