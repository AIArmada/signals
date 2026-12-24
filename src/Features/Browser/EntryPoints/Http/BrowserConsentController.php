<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Browser\EntryPoints\Http;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Signals\Features\Browser\Support\BrowserConsentConfig;
use AIArmada\Signals\Features\Ingestion\Api\BrowserConsentCookie;
use AIArmada\Signals\Features\Ingestion\Api\BrowserPropertyResolver;
use AIArmada\Signals\Features\Ingestion\Api\ConsentAdministration;
use AIArmada\Signals\Features\Ingestion\Api\ConsentDecisionContext;
use AIArmada\Signals\Features\Ingestion\Api\ConsentRead;
use AIArmada\Signals\Features\Ingestion\Api\SignalPurpose;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

final readonly class BrowserConsentController
{
    public function __construct(
        private BrowserPropertyResolver $properties,
        private ConsentAdministration $administration,
        private ConsentRead $consent,
    ) {}

    public function show(Request $request): Response
    {
        $this->assertEnabled();

        return OwnerContext::withOwner($this->owner(), function () use ($request): Response {
            $property = $this->properties->resolve();
            abort_if($property === null, 404);

            $policy = $this->consent->policy($property->id);
            $offeredPurposes = BrowserConsentConfig::offeredPurposes($policy);
            $previous = BrowserConsentCookie::read($request, $property->id);
            $token = $previous?->token;
            $grantedPurposes = $this->consent->grantedPurposes($property->id, $token);
            $selectedPurposes = array_values(array_intersect($offeredPurposes, $grantedPurposes));
            $baselineAllowed = $policy->allowsWithoutCredential(SignalPurpose::Analytics);
            $reconsentRequired = $this->consent->reconsentRequired($property->id, $token);
            $allowed = $reconsentRequired
                ? false
                : ($baselineAllowed || in_array(SignalPurpose::Analytics->value, $grantedPurposes, true));
            $expiryDays = BrowserConsentConfig::expiryDays();

            $purposeItems = [];

            foreach ($offeredPurposes as $purposeValue) {
                $purpose = SignalPurpose::from($purposeValue);
                $copy = BrowserConsentConfig::purposeCopy($purpose);
                $purposeItems[] = [
                    'value' => $purposeValue,
                    'label' => $copy['label'],
                    'description' => $copy['description'],
                    'checked' => in_array($purposeValue, $selectedPurposes, true),
                ];
            }

            $syncPayload = $this->sanitizeSyncPayload($request->session()->get('signals_consent_sync'));

            return response()->view(BrowserConsentConfig::view(), [
                'allowed' => $allowed,
                'baselineAllowed' => $baselineAllowed,
                'offeredPurposes' => $offeredPurposes,
                'selectedPurposes' => $selectedPurposes,
                'purposeItems' => $purposeItems,
                'reconsentRequired' => $reconsentRequired,
                'expiryDays' => $expiryDays,
                'policyUrl' => BrowserConsentConfig::policyUrl(),
                'returnUrl' => BrowserConsentConfig::returnUrl($request),
                'cspNonce' => $syncPayload !== null ? BrowserConsentConfig::cspNonce($request) : null,
                'syncPayload' => $syncPayload,
                'title' => BrowserConsentConfig::copy('title'),
                'intro' => BrowserConsentConfig::copy('intro', ['days' => $expiryDays]),
                'baselineNotice' => BrowserConsentConfig::copy('baseline_notice'),
                'reconsentNotice' => BrowserConsentConfig::copy('reconsent_notice'),
                'statusAllowed' => BrowserConsentConfig::copy('status_allowed'),
                'statusNotAllowed' => BrowserConsentConfig::copy('status_not_allowed'),
                'statusBaseline' => BrowserConsentConfig::copy('status_baseline'),
                'optionalNotice' => BrowserConsentConfig::copy('optional_notice'),
                'policyLinkLabel' => BrowserConsentConfig::copy('policy_link_label'),
                'saveLabel' => BrowserConsentConfig::copy('save_label'),
                'acceptAllLabel' => BrowserConsentConfig::copy('accept_all_label'),
                'rejectAllLabel' => BrowserConsentConfig::copy('reject_all_label'),
                'returnLabel' => BrowserConsentConfig::copy('return_label'),
                'noPurposesNotice' => BrowserConsentConfig::copy('no_purposes_notice'),
            ])->header('Cache-Control', 'private, no-store');
        });
    }

    public function update(Request $request): RedirectResponse
    {
        $this->assertEnabled();

        return OwnerContext::withOwner($this->owner(), function () use ($request): RedirectResponse {
            $property = $this->properties->resolve();
            abort_if($property === null, 404);

            $policy = $this->consent->policy($property->id);
            $offeredPurposes = BrowserConsentConfig::offeredPurposes($policy);

            /** @var array{action: string, purposes?: list<string>} $validated */
            $validated = $request->validate([
                'action' => ['required', 'string', Rule::in(['accept_all', 'reject_all', 'save'])],
                'purposes' => ['sometimes', 'array'],
                'purposes.*' => ['required', 'string', 'distinct', Rule::in($offeredPurposes)],
            ]);

            $action = $validated['action'];
            $selectedPurposes = match ($action) {
                'accept_all' => $offeredPurposes,
                'reject_all' => [],
                default => $validated['purposes'] ?? [],
            };

            $previous = BrowserConsentCookie::read($request, $property->id);
            $subject = $previous?->subject;
            $cookieName = BrowserConsentCookie::nameFor($property->id);
            $cookiePath = BrowserConsentConfig::cookiePath();
            $cookieDomain = BrowserConsentConfig::cookieDomain();
            $cookieSameSite = BrowserConsentConfig::cookieSameSite();
            $cookieSecure = BrowserConsentConfig::cookieSecure($request);
            $locale = app()->getLocale();
            $decisionContext = new ConsentDecisionContext(
                policyVersion: $policy->policyVersionInvalid ? null : $policy->policyVersion,
                method: 'browser_consent_gate',
                locale: $locale !== '' ? mb_substr($locale, 0, 16) : null,
                jurisdiction: null,
                legalBasis: 'consent',
            );
            $response = redirect()->route('signals.consent.show')->header('Cache-Control', 'private, no-store');

            if ($selectedPurposes === []) {
                if ($subject !== null) {
                    $this->administration->withdraw($property->id, $subject, $decisionContext);
                }

                $request->session()->flash('signals_consent_sync', [
                    'writeKey' => $property->writeKey,
                    'action' => $action,
                    'consentRevision' => null,
                    'purposes' => [],
                ]);

                if ($previous !== null || $request->cookies->has($cookieName)) {
                    return $response->withCookie(cookie()->forget($cookieName, $cookiePath, $cookieDomain));
                }

                return $response;
            }

            $subject ??= bin2hex(random_bytes(32));
            $expiryDays = BrowserConsentConfig::expiryDays();
            $token = $this->administration->grant(
                $property->id,
                $subject,
                $selectedPurposes,
                CarbonImmutable::now()->addDays($expiryDays),
                $decisionContext,
            );
            $cookie = new BrowserConsentCookie($property->id, $subject, $token);
            $revision = $this->consent->revision($property->id, $token);

            $request->session()->flash('signals_consent_sync', [
                'writeKey' => $property->writeKey,
                'action' => $action,
                'consentRevision' => $revision,
                'purposes' => $selectedPurposes,
            ]);

            return $response->withCookie(cookie(
                $cookieName,
                $cookie->value(),
                $expiryDays * 24 * 60,
                $cookiePath,
                $cookieDomain,
                $cookieSecure,
                true,
                false,
                $cookieSameSite,
            ));
        });
    }

    /**
     * @return array{writeKey: string, action: string, consentRevision: string|null, purposes: list<string>}|null
     */
    private function sanitizeSyncPayload(mixed $payload): ?array
    {
        if (! is_array($payload)) {
            return null;
        }

        $writeKey = $payload['writeKey'] ?? null;
        $action = $payload['action'] ?? null;
        $revision = $payload['consentRevision'] ?? null;
        $purposes = $payload['purposes'] ?? null;

        if (! is_string($writeKey) || $writeKey === '' || ! is_string($action) || ! in_array($action, ['accept_all', 'reject_all', 'save'], true)) {
            return null;
        }

        if ($revision !== null && (! is_string($revision) || preg_match('/\A[a-f0-9]{64}\z/', $revision) !== 1)) {
            return null;
        }

        if (! is_array($purposes)) {
            return null;
        }

        $cleanPurposes = [];

        foreach ($purposes as $purpose) {
            if (is_string($purpose) && SignalPurpose::tryFrom($purpose) !== null) {
                $cleanPurposes[$purpose] = $purpose;
            }
        }

        return [
            'writeKey' => $writeKey,
            'action' => $action,
            'consentRevision' => $revision,
            'purposes' => array_values($cleanPurposes),
        ];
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
