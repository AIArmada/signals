<?php

declare(strict_types=1);

namespace AIArmada\Signals\Contracts;

interface PrivacyPolicyResolver
{
    public function resolve(PrivacyEvaluationContext $context): ResolvedPrivacyPolicy;
}
