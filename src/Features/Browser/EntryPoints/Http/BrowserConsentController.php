<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Browser\EntryPoints\Http;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Signals\Features\Ingestion\Api\BrowserConsentCookie;
use AIArmada\Signals\Features\Ingestion\Api\BrowserPropertyResolver;
use AIArmada\Signals\Features\Ingestion\Api\ConsentAdministration;
use AIArmada\Signals\Features\Ingestion\Api\ConsentRead;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final readonly class BrowserConsentController
{
    public function __construct(
        private BrowserPropertyResolver $properties,
        private ConsentAdministration $administration,
        private ConsentRead $consent,
    ) {}

    public function show(): Response
    {
        $this->assertEnabled();

        return OwnerContext::withOwner($this->owner(), function (): Response {
            $property = $this->properties->resolve();
            abort_if($property === null, 404);

            return response()->view((string) config('signals.integrations.browser.consent.view', 'signals::browser-consent'), [
                'allowed' => $this->consent->allows($property->id),
            ])->header('Cache-Control', 'private, no-store');
        });
    }

    public function update(Request $request): RedirectResponse
    {
        $this->assertEnabled();
        $decision = $request->validate(['decision' => ['required', 'in:allow,deny']])['decision'];

        return OwnerContext::withOwner($this->owner(), function () use ($request, $decision): RedirectResponse {
            $property = $this->properties->resolve();
            abort_if($property === null, 404);
            $previous = BrowserConsentCookie::read($request, $property->id);
            $subject = $previous?->subject;
            $cookieName = BrowserConsentCookie::nameFor($property->id);
            $response = redirect()->route('signals.consent.show')->header('Cache-Control', 'private, no-store');

            if ($decision === 'deny') {
                if ($subject !== null) {
                    $this->administration->withdraw($property->id, $subject);
                }

                return $response->withCookie(cookie()->forget($cookieName, '/'));
            }

            $subject ??= bin2hex(random_bytes(32));
            $token = $this->administration->grant($property->id, $subject, ['analytics'], CarbonImmutable::now()->addDays(90));
            $cookie = new BrowserConsentCookie($property->id, $subject, $token);

            return $response->withCookie(cookie($cookieName, $cookie->value(), 90 * 24 * 60, '/', null, $request->isSecure(), true, false, 'lax'));
        });
    }

    private function owner(): ?Model
    {
        if (! OwnerScopeConfigFactory::fromConfig('signals.owner')->enabled) {
            return null;
        }

        $owner = OwnerContext::resolve();
        OwnerContext::assertResolvedOrExplicitGlobal($owner);

        return $owner;
    }

    private function assertEnabled(): void
    {
        abort_unless(config('signals.integrations.browser.enabled', false) && config('signals.integrations.browser.consent.enabled', false), 404);
    }
}
