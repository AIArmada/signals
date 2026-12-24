<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

final readonly class PrivacyPosture
{
    /**
     * @param  array<string, string>  $policies
     * @param  array<string, string>  $basePolicies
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
        public array $gpcSuppressedPurposes,
        public array $dntSuppressedPurposes,
        public array $overrideAllPurposes,
        public string $identifierStrategy,
        public string $ipMode,
        public int $minCohortSize,
        public string $cohortSuppressionScope,
        public array $warnings,
        public array $errors,
    ) {}

    public function policyFor(SignalPurpose $purpose): PurposePolicy
    {
        return PurposePolicy::tryFrom($this->policies[$purpose->value] ?? '') ?? PurposePolicy::Required;
    }

    public function basePolicyFor(SignalPurpose $purpose): PurposePolicy
    {
        return PurposePolicy::tryFrom($this->basePolicies[$purpose->value] ?? '') ?? PurposePolicy::Required;
    }

    public function allowsImplicitAnalytics(): bool
    {
        return $this->policyFor(SignalPurpose::Analytics)->allowsWithoutCredential();
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'policies' => $this->policies,
            'base_policies' => $this->basePolicies,
            'policy_version' => $this->policyVersion,
            'profile' => $this->profile,
            'browser_signals' => [
                'gpc_active' => $this->gpcActive,
                'dnt_active' => $this->dntActive,
                'gpc_applied' => $this->gpcApplied,
                'dnt_applied' => $this->dntApplied,
                'gpc_mode' => $this->gpcMode,
                'dnt_mode' => $this->dntMode,
                'gpc_suppressed_purposes' => $this->gpcSuppressedPurposes,
                'dnt_suppressed_purposes' => $this->dntSuppressedPurposes,
                'override_all_purposes' => $this->overrideAllPurposes,
            ],
            'identifiers' => [
                'strategy' => $this->identifierStrategy,
            ],
            'ip_tracking' => [
                'mode' => $this->ipMode,
            ],
            'reporting_privacy' => [
                'min_cohort_size' => $this->minCohortSize,
                'suppression_scope' => $this->cohortSuppressionScope,
            ],
            'warnings' => $this->warnings,
            'errors' => $this->errors,
        ];
    }
}
