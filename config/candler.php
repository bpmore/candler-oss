<?php

return [
    'feed_disk_diagnostics' => env('CANDLER_FEED_DISK_DIAGNOSTICS', false),
    'wordfence_api_key' => env('WORDFENCE_API_KEY'),
    'wordfence_webhook_secret' => env('WORDFENCE_WEBHOOK_SECRET'),
    'operator_email' => env('CANDLER_OPERATOR_EMAIL'),
    'a11y_gate_path' => env('A11Y_GATE_PATH'),
    'feeds_path' => storage_path('app/feeds'),
    'persist_feeds' => env('CANDLER_PERSIST_FEEDS', false),
    'max_feed_bytes' => 192 * 1024 * 1024,
    'fixtures_path' => base_path('tests/Fixtures'),
    'verification_path' => storage_path('app/verify-results.json'),
    'dependabot' => ['enabled' => env('CANDLER_DEPENDABOT_ENABLED', false)],
    'github' => [
        'app_id' => env('GITHUB_APP_ID'),
        'client_id' => env('GITHUB_APP_CLIENT_ID'),
        'client_secret' => env('GITHUB_APP_CLIENT_SECRET'),
        'private_key' => env('GITHUB_APP_PRIVATE_KEY'),
        'private_key_path' => env('GITHUB_APP_PRIVATE_KEY_PATH'),
        'webhook_secret' => env('GITHUB_APP_WEBHOOK_SECRET'),
    ],
];
