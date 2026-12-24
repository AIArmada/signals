<?php

declare(strict_types=1);

return [
    'title' => 'Privacy preferences',
    'intro' => 'Choose which optional tracking preferences you want to allow. Saved permissions last up to :days days and can be changed at any time.',
    'baseline_notice' => 'Anonymous baseline analytics are active without optional cookies or cross-site identifiers.',
    'reconsent_notice' => 'Our privacy policy has been updated. Please review and confirm your preferences.',
    'status_allowed' => 'Analytics are currently allowed.',
    'status_not_allowed' => 'Analytics are currently not allowed.',
    'status_baseline' => 'Baseline anonymous analytics are currently active.',
    'optional_notice' => 'Declining optional preferences will not prevent you from using this website.',
    'policy_link_label' => 'Read our privacy policy',
    'save_label' => 'Save preferences',
    'accept_all_label' => 'Accept all',
    'reject_all_label' => 'Reject all',
    'return_label' => 'Return to the website',
    'no_purposes_notice' => 'No optional privacy preferences are currently available.',
    'purposes' => [
        'analytics' => [
            'label' => 'Analytics',
            'description' => 'Measure page views, usage, and site interactions.',
        ],
        'marketing' => [
            'label' => 'Marketing attribution',
            'description' => 'Measure campaign sources, referrers, and marketing parameters.',
        ],
        'identity_linkage' => [
            'label' => 'Account identification',
            'description' => 'Associate browser activity with your signed-in account.',
        ],
        'precise_location' => [
            'label' => 'Precise location',
            'description' => 'Use browser geolocation to record approximate coordinates when permitted.',
        ],
        'experience_recording' => [
            'label' => 'Experience recording',
            'description' => 'Record aggregated scroll and click heatmaps to improve page layouts.',
        ],
    ],
];
