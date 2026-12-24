<?php

declare(strict_types=1);

namespace AIArmada\Signals\Support;

use AIArmada\Signals\Features\Ingestion\Api\CohortSuppressionScope;

final class ReportingPrivacy
{
    public const int DEFAULT_MIN_COHORT_SIZE = 5;

    public static function minCohortSize(): int
    {
        $raw = config('signals.reporting.privacy.min_cohort_size', self::DEFAULT_MIN_COHORT_SIZE);

        if (! is_int($raw) || $raw < 0) {
            return self::DEFAULT_MIN_COHORT_SIZE;
        }

        return $raw;
    }

    public static function suppressionScope(): CohortSuppressionScope
    {
        $raw = config('signals.reporting.privacy.suppression_scope', CohortSuppressionScope::Sensitive->value);

        if (! is_string($raw)) {
            return CohortSuppressionScope::AllBreakdowns;
        }

        return CohortSuppressionScope::tryFrom($raw) ?? CohortSuppressionScope::AllBreakdowns;
    }

    public static function appliesToSensitive(): bool
    {
        return self::minCohortSize() > 0;
    }

    public static function appliesToExports(): bool
    {
        return self::minCohortSize() > 0
            && in_array(self::suppressionScope(), [CohortSuppressionScope::Exports, CohortSuppressionScope::AllBreakdowns], true);
    }

    public static function appliesToAllBreakdowns(): bool
    {
        return self::minCohortSize() > 0
            && self::suppressionScope() === CohortSuppressionScope::AllBreakdowns;
    }
}
