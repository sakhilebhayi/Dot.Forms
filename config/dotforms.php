<?php

return [
    'teams' => [
        'max_members' => env('DOTFORMS_TEAM_MAX_MEMBERS', 10),
        'owner_role' => env('DOTFORMS_TEAM_OWNER_ROLE', 'owner'),
    ],

    'exports' => [
        // EA-6: how long a built export stays available (hours), and how long its signed link lives (minutes).
        'ttl_hours' => (int) env('DOTFORMS_EXPORT_TTL_HOURS', 24),
        'link_minutes' => (int) env('DOTFORMS_EXPORT_LINK_MINUTES', 15),
        'chunk' => (int) env('DOTFORMS_EXPORT_CHUNK', 500),
        // The spreadsheet writer holds every cell in memory (about 6 MB per 1,000 copies), so
        // an Excel export above this many copies is offered as CSV, which streams.
        'xlsx_max_rows' => (int) env('DOTFORMS_EXPORT_XLSX_MAX_ROWS', 20000),
    ],

    'forms' => [
        'upload_disk' => env('DOTFORMS_UPLOAD_DISK', env('FILESYSTEM_DISK', 'public')),
        'min_submit_seconds' => env('DOTFORMS_MIN_SUBMIT_SECONDS', 2),
        // EA-2: respondents' files and signatures live on a PRIVATE disk and are only
        // served through the authorised download route. Builder media (logos, covers)
        // stay on upload_disk.
        'respondent_disk' => env('DOTFORMS_RESPONDENT_DISK', 'local'),
        // Open and close dates are typed as local times and read in this zone.
        'timezone' => env('DOTFORMS_TIMEZONE', 'Africa/Johannesburg'),
        // Copies one form accepts per hour across every address (0 = no ceiling).
        'max_copies_per_hour' => (int) env('DOTFORMS_MAX_COPIES_PER_HOUR', 300),
        // EA-3 (D-05): full IP address and browser are kept this long, then reduced.
        'device_data_days' => (int) env('DOTFORMS_DEVICE_DATA_DAYS', 30),
    ],

    'queues' => [
        'notifications' => env('DOTFORMS_QUEUE_NOTIFICATIONS', 'notifications'),
        'ai' => env('DOTFORMS_QUEUE_AI', 'ai'),
    ],
];
