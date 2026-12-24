<?php

declare(strict_types=1);

namespace AIArmada\Signals\Contracts;

use AIArmada\Signals\Features\Ingestion\Api\ConsentBasis;
use AIArmada\Signals\Features\Ingestion\Api\PurposePolicy;
use AIArmada\Signals\Features\Ingestion\Api\SignalPurpose;

final readonly class ResolvedPrivacyPolicy
{
    /**
     * @param  array<string, PurposePolicy>  $policies
     * @param  array<string, PurposePolicy>  $basePolicies
     * @param  list<string>  $gpcSuppressedPurposes
     * @param  list<string>  $dntSuppressedPurposes
     * @param  list<string>  $overrideAllPurposes
     * @param  list<string>  $warnings
     * @param  list<string>  $errors
     */
    public function __construct(
        public array $policies,
        public array $basePolicies,
        public ?string $policyVersion,
        public ?string $profile,
        public bool $gpcActive,
        public bool $dntActive,
        public bool $gpcApplied,
        public bool $dntApplied,
        public string $gpcMode,
        public string $dntMode,
        public array $gpcSuppressedPurposes = [],
        public array $dntSuppressedPurposes = [],
        public array $overrideAllPurposes = [],
        public array $warnings = [],
        public array $errors = [],
        public bool $policyVersionInvalid = false,
    ) {}

    public function policyFor(SignalPurpose $purpose): PurposePolicy
    {
        return $this->policies[$purpose->value] ?? PurposePolicy::Required;
    }

    public function basePolicyFor(SignalPurpose $purpose): PurposePolicy
    {
        return $this->basePolicies[$purpose->value] ?? PurposePolicy::Required;
    }

    public function isHardDisabled(SignalPurpose $purpose): bool
    {
        return $this->basePolicyFor($purpose) === PurposePolicy::Disabled
            || in_array($purpose->value, $this->overrideAllPurposes, true);
    }

    public function evaluate(SignalPurpose $purpose, bool $hasLiveGrant, bool $grantAllowsPurpose): ?ConsentBasis
    {
        if ($this->policyVersionInvalid || $this->isHardDisabled($purpose)) {
            return null;
        }

        if ($hasLiveGrant) {
            if ($grantAllowsPurpose) {
                return ConsentBasis::Consent;
            }

            return $this->policyFor($purpose)->allowsWithoutCredential()
                ? ConsentBasis::Consent
                : null;
        }

        return match ($this->policyFor($purpose)) {
            PurposePolicy::Anonymous => ConsentBasis::Anonymous,
            PurposePolicy::Exempt => ConsentBasis::Exempt,
            PurposePolicy::Required, PurposePolicy::Disabled => null,
        };
    }

    public function allowsWithoutCredential(SignalPurpose $purpose): bool
    {
        return $this->evaluate($purpose, hasLiveGrant: false, grantAllowsPurpose: false) !== null;
    }
}
