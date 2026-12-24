<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

enum SignalPurpose: string
{
    case Analytics = 'analytics';
    case Marketing = 'marketing';
    case IdentityLinkage = 'identity_linkage';
    case PreciseLocation = 'precise_location';
    case ExperienceRecording = 'experience_recording';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $purpose): string => $purpose->value, self::cases());
    }
}
