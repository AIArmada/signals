<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Support;

use AIArmada\Signals\Contracts\PrivacyEvaluationContext;
use AIArmada\Signals\Contracts\PrivacyPolicyResolver;
use AIArmada\Signals\Contracts\ResolvedPrivacyPolicy;
use AIArmada\Signals\Features\Ingestion\Api\BrowserSignalMode;
use AIArmada\Signals\Features\Ingestion\Api\PurposePolicy;
use AIArmada\Signals\Features\Ingestion\Api\SignalPurpose;

final class ConfigPrivacyPolicyResolver implements PrivacyPolicyResolver
{
    public const string POLICY_VERSION_PATTERN = '/\A[A-Za-z0-9._-]{1,64}\z/';

    public function resolve(PrivacyEvaluationContext $context): ResolvedPrivacyPolicy
    {
        $warnings = [];
        $errors = [];

        $rawVersion = config('signals.features.privacy.policy_version');
        $policyVersion = null;
        $policyVersionInvalid = false;

        if ($rawVersion !== null) {
            if (! is_string($rawVersion) || preg_match(self::POLICY_VERSION_PATTERN, $rawVersion) !== 1) {
                $policyVersionInvalid = true;
                $errors[] = 'Invalid signals.features.privacy.policy_version; failing closed.';
            } else {
                $policyVersion = $rawVersion;
            }
        }

        $configuredPurposes = config('signals.features.privacy.purposes', []);
        $basePolicies = [];

        if (! is_array($configuredPurposes)) {
            $errors[] = 'Invalid signals.features.privacy.purposes configuration; expected an array. Failing closed to required.';
            $configuredPurposes = [];
        } else {
            foreach (array_keys($configuredPurposes) as $key) {
                if (! is_string($key) || SignalPurpose::tryFrom($key) === null) {
                    $errors[] = sprintf('Unknown privacy purpose [%s] configured.', (string) $key);
                }
            }
        }

        foreach (SignalPurpose::cases() as $purpose) {
            if ($policyVersionInvalid) {
                $basePolicies[$purpose->value] = PurposePolicy::Required;

                continue;
            }

            if (! array_key_exists($purpose->value, $configuredPurposes)) {
                $basePolicies[$purpose->value] = PurposePolicy::Required;

                continue;
            }

            $rawPolicy = $configuredPurposes[$purpose->value];
            $resolved = is_string($rawPolicy) ? PurposePolicy::tryFrom($rawPolicy) : null;

            if ($resolved === null) {
                $errors[] = sprintf('Invalid policy for purpose [%s]; failing closed to required.', $purpose->value);
                $basePolicies[$purpose->value] = PurposePolicy::Required;

                continue;
            }

            if ($resolved === PurposePolicy::Anonymous && $purpose !== SignalPurpose::Analytics) {
                $errors[] = sprintf('Policy [anonymous] is only valid for purpose [analytics], not [%s]; failing closed to required.', $purpose->value);
                $basePolicies[$purpose->value] = PurposePolicy::Required;

                continue;
            }

            $basePolicies[$purpose->value] = $resolved;
        }

        $effectivePolicies = $basePolicies;

        [$gpcMode, $gpcSuppressed] = $this->readBrowserSignalConfig('gpc', $errors, $warnings);
        [$dntMode, $dntSuppressed] = $this->readBrowserSignalConfig('dnt', $errors, $warnings);

        /** @var list<string> $overrideAllPurposes */
        $overrideAllPurposes = [];
        $gpcApplied = false;
        $dntApplied = false;

        if ($context->gpcActive) {
            $gpcApplied = $this->applyBrowserSignal(
                'Sec-GPC',
                $gpcMode,
                $gpcSuppressed,
                $effectivePolicies,
                $overrideAllPurposes,
                $warnings,
            );
        }

        if ($context->dntActive) {
            $dntApplied = $this->applyBrowserSignal(
                'DNT',
                $dntMode,
                $dntSuppressed,
                $effectivePolicies,
                $overrideAllPurposes,
                $warnings,
            );
        }

        return new ResolvedPrivacyPolicy(
            policies: $effectivePolicies,
            basePolicies: $basePolicies,
            policyVersion: $policyVersion,
            profile: null,
            gpcActive: $context->gpcActive,
            dntActive: $context->dntActive,
            gpcApplied: $gpcApplied,
            dntApplied: $dntApplied,
            gpcMode: $gpcMode->value,
            dntMode: $dntMode->value,
            gpcSuppressedPurposes: $gpcSuppressed,
            dntSuppressedPurposes: $dntSuppressed,
            overrideAllPurposes: array_values(array_unique($overrideAllPurposes)),
            warnings: $warnings,
            errors: $errors,
            policyVersionInvalid: $policyVersionInvalid,
        );
    }

    /**
     * @param  list<string>  $errors
     * @param  list<string>  $warnings
     * @return array{0: BrowserSignalMode, 1: list<string>}
     */
    private function readBrowserSignalConfig(string $signal, array &$errors, array &$warnings): array
    {
        $defaultMode = $signal === 'gpc' ? BrowserSignalMode::SuppressImplicit : BrowserSignalMode::Ignore;
        $rawMode = config("signals.features.privacy.browser_signals.{$signal}_mode", $defaultMode->value);
        $mode = is_string($rawMode) ? BrowserSignalMode::tryFrom($rawMode) : null;

        if ($mode === null) {
            $errors[] = sprintf('Invalid %s_mode configured; failing closed to suppress_implicit.', $signal);
            $mode = BrowserSignalMode::SuppressImplicit;
        }

        $rawPurposes = config("signals.features.privacy.browser_signals.{$signal}_suppressed_purposes", [
            SignalPurpose::Marketing->value,
            SignalPurpose::IdentityLinkage->value,
            SignalPurpose::PreciseLocation->value,
            SignalPurpose::ExperienceRecording->value,
        ]);

        $purposes = [];

        if (! is_array($rawPurposes)) {
            $errors[] = sprintf('Invalid %s_suppressed_purposes configuration; expected a list. Failing closed to all purposes.', $signal);

            return [$mode, SignalPurpose::values()];
        }

        foreach ($rawPurposes as $rawPurpose) {
            $purpose = is_string($rawPurpose) ? SignalPurpose::tryFrom($rawPurpose) : null;

            if ($purpose === null) {
                $warnings[] = sprintf('Ignoring unknown purpose in %s_suppressed_purposes.', $signal);

                continue;
            }

            $purposes[$purpose->value] = $purpose->value;
        }

        return [$mode, array_values($purposes)];
    }

    /**
     * @param  list<string>  $suppressedPurposes
     * @param  array<string, PurposePolicy>  $effectivePolicies
     * @param  list<string>  $overrideAllPurposes
     * @param  list<string>  $warnings
     */
    private function applyBrowserSignal(
        string $header,
        BrowserSignalMode $mode,
        array $suppressedPurposes,
        array &$effectivePolicies,
        array &$overrideAllPurposes,
        array &$warnings,
    ): bool {
        if ($mode === BrowserSignalMode::Ignore || $suppressedPurposes === []) {
            return false;
        }

        $applied = false;

        foreach ($suppressedPurposes as $purpose) {
            $current = $effectivePolicies[$purpose] ?? PurposePolicy::Required;

            if ($mode === BrowserSignalMode::SuppressImplicit) {
                if ($current->allowsWithoutCredential()) {
                    $effectivePolicies[$purpose] = PurposePolicy::Disabled;
                    $applied = true;
                }

                continue;
            }

            if ($current !== PurposePolicy::Disabled || ! in_array($purpose, $overrideAllPurposes, true)) {
                $effectivePolicies[$purpose] = PurposePolicy::Disabled;
                $overrideAllPurposes[] = $purpose;
                $applied = true;
            }
        }

        if ($applied) {
            $warnings[] = sprintf('%s signal active (%s): suppressed matching purposes.', $header, $mode->value);
        }

        return $applied;
    }
}
