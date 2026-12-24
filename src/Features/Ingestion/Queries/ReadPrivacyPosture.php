<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Queries;

use AIArmada\Signals\Contracts\PrivacyPolicyResolver;
use AIArmada\Signals\Features\Ingestion\Api\BrowserIdentifierStrategy;
use AIArmada\Signals\Features\Ingestion\Api\CohortSuppressionScope;
use AIArmada\Signals\Features\Ingestion\Api\IpTreatmentMode;
use AIArmada\Signals\Features\Ingestion\Api\PrivacyPosture;
use AIArmada\Signals\Features\Ingestion\Api\PrivacyPostureRead;
use AIArmada\Signals\Features\Ingestion\Api\PurposePolicy;
use AIArmada\Signals\Features\Ingestion\Api\SignalPurpose;
use AIArmada\Signals\Features\Ingestion\Support\PrivacyContextFactory;
use AIArmada\Signals\Features\Ingestion\Support\SignalPropertyFilter;
use AIArmada\Signals\Support\RetentionPolicy;
use InvalidArgumentException;

final readonly class ReadPrivacyPosture implements PrivacyPostureRead
{
    public function __construct(private PrivacyPolicyResolver $resolver) {}

    public function current(?string $propertyId = null): PrivacyPosture
    {
        $resolved = $this->resolver->resolve(PrivacyContextFactory::fromCurrentRequest($propertyId));
        $warnings = $resolved->warnings;
        $errors = $resolved->errors;

        $identifierStrategy = $this->resolveIdentifierStrategy($errors);
        $this->validateEphemeralRotation($errors);
        $ipMode = $this->resolveIpMode($errors);
        $this->validateIpSettings($errors);
        [$minCohortSize, $suppressionScope] = $this->resolveReportingPrivacy($errors, $warnings);
        $this->validatePropertyPatterns($errors);
        $this->validateRetention($errors);
        $this->validateConsentGate($errors);

        if ($identifierStrategy === BrowserIdentifierStrategy::Cookie
            && $resolved->policyFor(SignalPurpose::Analytics) === PurposePolicy::Anonymous) {
            $warnings[] = 'Cookie identifiers are active under anonymous analytics policy; consider ephemeral_hash or stateless.';
        }

        if ($ipMode === IpTreatmentMode::Raw) {
            $warnings[] = 'Raw IP tracking mode is enabled; IP addresses are stored without truncation or hashing.';
        }

        foreach (SignalPurpose::cases() as $purpose) {
            if ($resolved->basePolicyFor($purpose) === PurposePolicy::Exempt) {
                $warnings[] = sprintf('Purpose [%s] is explicitly configured as exempt from consent.', $purpose->value);
            }
        }

        return new PrivacyPosture(
            policies: array_map(static fn (PurposePolicy $policy): string => $policy->value, $resolved->policies),
            basePolicies: array_map(static fn (PurposePolicy $policy): string => $policy->value, $resolved->basePolicies),
            policyVersion: $resolved->policyVersion,
            profile: $resolved->profile,
            gpcActive: $resolved->gpcActive,
            dntActive: $resolved->dntActive,
            gpcApplied: $resolved->gpcApplied,
            dntApplied: $resolved->dntApplied,
            gpcMode: $resolved->gpcMode,
            dntMode: $resolved->dntMode,
            gpcSuppressedPurposes: $resolved->gpcSuppressedPurposes,
            dntSuppressedPurposes: $resolved->dntSuppressedPurposes,
            overrideAllPurposes: $resolved->overrideAllPurposes,
            identifierStrategy: $identifierStrategy->value,
            ipMode: $ipMode->value,
            minCohortSize: $minCohortSize,
            cohortSuppressionScope: $suppressionScope->value,
            warnings: $warnings,
            errors: $errors,
        );
    }

    /** @param list<string> $errors */
    private function resolveIdentifierStrategy(array &$errors): BrowserIdentifierStrategy
    {
        $raw = config('signals.integrations.browser.identifiers.strategy', BrowserIdentifierStrategy::Cookie->value);
        $strategy = is_string($raw) ? BrowserIdentifierStrategy::tryFrom($raw) : null;

        if ($strategy === null) {
            $errors[] = 'Invalid signals.integrations.browser.identifiers.strategy; failing closed to stateless.';

            return BrowserIdentifierStrategy::Stateless;
        }

        return $strategy;
    }

    /** @param list<string> $errors */
    private function validateEphemeralRotation(array &$errors): void
    {
        $hours = config('signals.integrations.browser.identifiers.ephemeral_rotation_hours', 24);

        if (! is_int($hours) || $hours < 1 || $hours > 24) {
            $errors[] = 'Invalid signals.integrations.browser.identifiers.ephemeral_rotation_hours; expected integer between 1 and 24.';
        }
    }

    /** @param list<string> $errors */
    private function resolveIpMode(array &$errors): IpTreatmentMode
    {
        $raw = config('signals.features.ip_tracking.mode', IpTreatmentMode::Truncate->value);
        $mode = is_string($raw) ? IpTreatmentMode::tryFrom($raw) : null;

        if ($mode === null) {
            $errors[] = 'Invalid signals.features.ip_tracking.mode; failing closed to drop.';

            return IpTreatmentMode::Drop;
        }

        return $mode;
    }

    /** @param list<string> $errors */
    private function validateIpSettings(array &$errors): void
    {
        $ipv4Bits = config('signals.features.ip_tracking.ipv4_prefix_bits', 24);
        if (! is_int($ipv4Bits) || $ipv4Bits < 8 || $ipv4Bits > 32) {
            $errors[] = 'Invalid signals.features.ip_tracking.ipv4_prefix_bits; expected integer between 8 and 32.';
        }

        $ipv6Bits = config('signals.features.ip_tracking.ipv6_prefix_bits', 48);
        if (! is_int($ipv6Bits) || $ipv6Bits < 16 || $ipv6Bits > 128) {
            $errors[] = 'Invalid signals.features.ip_tracking.ipv6_prefix_bits; expected integer between 16 and 128.';
        }

        $rotationDays = config('signals.features.ip_tracking.hash_rotation_days', 1);
        if (! is_int($rotationDays) || $rotationDays < 1 || $rotationDays > 30) {
            $errors[] = 'Invalid signals.features.ip_tracking.hash_rotation_days; expected integer between 1 and 30.';
        }
    }

    /**
     * @param  list<string>  $errors
     * @param  list<string>  $warnings
     * @return array{0: int, 1: CohortSuppressionScope}
     */
    private function resolveReportingPrivacy(array &$errors, array &$warnings): array
    {
        $rawMin = config('signals.reporting.privacy.min_cohort_size', 5);
        $minCohortSize = 5;

        if (! is_int($rawMin) || $rawMin < 0) {
            $errors[] = 'Invalid signals.reporting.privacy.min_cohort_size; expected integer >= 0.';
        } else {
            $minCohortSize = $rawMin;
        }

        if ($minCohortSize === 0) {
            $warnings[] = 'Cohort k-anonymity suppression is disabled (min_cohort_size = 0).';
        }

        $rawScope = config('signals.reporting.privacy.suppression_scope', CohortSuppressionScope::Sensitive->value);
        $scope = is_string($rawScope) ? CohortSuppressionScope::tryFrom($rawScope) : null;

        if ($scope === null) {
            $errors[] = 'Invalid signals.reporting.privacy.suppression_scope; failing closed to all_breakdowns.';
            $scope = CohortSuppressionScope::AllBreakdowns;
        }

        return [$minCohortSize, $scope];
    }

    /** @param list<string> $errors */
    private function validatePropertyPatterns(array &$errors): void
    {
        foreach ([
            'signals.features.privacy.properties.extra_blocked_patterns',
            'signals.features.privacy.properties.value_redaction.extra_blocked_value_patterns',
        ] as $configKey) {
            $patterns = config($configKey, []);

            if (! is_array($patterns)) {
                $errors[] = sprintf('Invalid %s; expected a list of regex patterns.', $configKey);

                continue;
            }

            if (count($patterns) > SignalPropertyFilter::MAX_CUSTOM_PATTERNS) {
                $errors[] = sprintf('%s exceeds maximum of %d patterns.', $configKey, SignalPropertyFilter::MAX_CUSTOM_PATTERNS);
            }

            foreach ($patterns as $pattern) {
                if (! is_string($pattern) || mb_strlen($pattern, '8bit') > SignalPropertyFilter::MAX_PATTERN_BYTES || @preg_match($pattern, '') === false) {
                    $errors[] = sprintf('Invalid regex pattern in %s; filter will fail closed.', $configKey);

                    break;
                }
            }
        }
    }

    /** @param list<string> $errors */
    private function validateRetention(array &$errors): void
    {
        try {
            RetentionPolicy::nullableDays('ip', null, null);
        } catch (InvalidArgumentException) {
            $errors[] = 'Invalid signals.retention.days.ip; expected null or integer between 1 and 3650.';
        }

        try {
            RetentionPolicy::anonymizeRawDays(null, null);
        } catch (InvalidArgumentException $exception) {
            $errors[] = $exception->getMessage();
        }
    }

    /** @param list<string> $errors */
    private function validateConsentGate(array &$errors): void
    {
        if (! (bool) config('signals.integrations.browser.consent.enabled', false)) {
            return;
        }

        $routePrefix = config('signals.integrations.browser.consent.route_prefix', 'signals/privacy');
        $normalizedPrefix = is_string($routePrefix) ? mb_trim(mb_trim($routePrefix), '/') : '';
        if ($normalizedPrefix === '' || mb_strlen($normalizedPrefix, '8bit') > 128
            || preg_match('/\A[A-Za-z0-9._-]+(?:\/[A-Za-z0-9._-]+)*\z/', $normalizedPrefix) !== 1
            || in_array('..', explode('/', $normalizedPrefix), true)
            || in_array('.', explode('/', $normalizedPrefix), true)) {
            $errors[] = 'Invalid signals.integrations.browser.consent.route_prefix.';
        }

        $maxExpiryDays = config('signals.integrations.browser.consent.max_expiry_days', 365);
        $validMax = is_int($maxExpiryDays) && $maxExpiryDays >= 1 && $maxExpiryDays <= 730;
        if (! $validMax) {
            $errors[] = 'Invalid signals.integrations.browser.consent.max_expiry_days; expected integer between 1 and 730.';
        }

        $expiryDays = config('signals.integrations.browser.consent.expiry_days', 90);
        $upperBound = $validMax ? $maxExpiryDays : 365;
        if (! is_int($expiryDays) || $expiryDays < 1 || $expiryDays > $upperBound) {
            $errors[] = sprintf('Invalid signals.integrations.browser.consent.expiry_days; expected integer between 1 and %d.', $upperBound);
        }

        $purposes = config('signals.integrations.browser.consent.purposes', [SignalPurpose::Analytics->value]);
        if (! is_array($purposes)) {
            $errors[] = 'Invalid signals.integrations.browser.consent.purposes; expected a list of purpose values.';
        } else {
            foreach ($purposes as $purpose) {
                if (! is_string($purpose) || SignalPurpose::tryFrom($purpose) === null) {
                    $errors[] = sprintf('Unknown purpose [%s] in signals.integrations.browser.consent.purposes.', is_scalar($purpose) ? (string) $purpose : get_debug_type($purpose));
                }
            }
        }

        $namePrefix = config('signals.integrations.browser.consent.cookie.name_prefix', 'signals_consent_');
        if (! is_string($namePrefix) || preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $namePrefix) !== 1) {
            $errors[] = 'Invalid signals.integrations.browser.consent.cookie.name_prefix.';
        }

        $cookiePath = config('signals.integrations.browser.consent.cookie.path', '/');
        if (! is_string($cookiePath) || $cookiePath === '' || ! str_starts_with($cookiePath, '/') || str_starts_with($cookiePath, '//') || preg_match('/[\x00-\x20;\x5c]/', $cookiePath) === 1) {
            $errors[] = 'Invalid signals.integrations.browser.consent.cookie.path.';
        }

        $sameSite = config('signals.integrations.browser.consent.cookie.same_site', 'lax');
        if (! is_string($sameSite) || ! in_array(mb_strtolower(mb_trim($sameSite)), ['lax', 'strict', 'none'], true)) {
            $errors[] = 'Invalid signals.integrations.browser.consent.cookie.same_site; expected lax, strict, or none.';
        }

        $policyUrl = config('signals.integrations.browser.consent.policy_url');
        if ($policyUrl !== null && $policyUrl !== '' && ! $this->isValidConsentUrl($policyUrl)) {
            $errors[] = 'Invalid signals.integrations.browser.consent.policy_url; expected relative path or http(s) URL.';
        }

        $returnUrl = config('signals.integrations.browser.consent.return_url', '/');
        if (! $this->isValidConsentUrl($returnUrl)) {
            $errors[] = 'Invalid signals.integrations.browser.consent.return_url; expected relative path or same-origin http(s) URL.';
        }
    }

    private function isValidConsentUrl(mixed $value): bool
    {
        if (! is_string($value) || $value === '' || preg_match('/[\x00-\x1f\x7f\x5c]/', $value) === 1) {
            return false;
        }

        if (str_starts_with($value, '/')) {
            return ! str_starts_with($value, '//');
        }

        $parts = parse_url($value);

        if (! is_array($parts)) {
            return false;
        }

        $scheme = isset($parts['scheme']) ? mb_strtolower($parts['scheme']) : '';
        $host = isset($parts['host']) ? mb_strtolower($parts['host']) : '';

        return in_array($scheme, ['http', 'https'], true) && $host !== '' && ! isset($parts['user']) && ! isset($parts['pass']);
    }
}
