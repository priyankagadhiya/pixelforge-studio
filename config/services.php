<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'pixelforge' => [
        'api_key' => env('PIXELFORGE_API_KEY'),
        'webhook_secret' => env('PIXELFORGE_WEBHOOK_SECRET'),
        'base_url' => env('PIXELFORGE_BASE_URL') ?: 'https://pixelforge.promptedit.dev/v1',
        'timeout' => 15,
        'connect_timeout' => 5,

        // Hosts the result image may be downloaded from (https only), comma separated in
        // PIXELFORGE_IMAGE_HOSTS. Empty means the host of base_url.
        'image_hosts' => array_values(array_filter(array_map(trim(...), explode(',', (string) env('PIXELFORGE_IMAGE_HOSTS', ''))))),
        'image_max_bytes' => 20 * 1024 * 1024,

        // Reconciliation poller (pixelforge:reconcile), see docs/reconciliation.md.
        'reconcile' => [
            // A queued/processing generation with no update for this long is polled.
            'stale_after_minutes' => (int) env('PIXELFORGE_RECONCILE_STALE_MINUTES', 5),
            // Pixelforge API calls per run.
            'batch_size' => 20,
            // Queued with no Pixelforge id this long after creation is failed (submit retries last 15 minutes).
            'unsubmitted_after_minutes' => 20,
            // A 404 for a generation we hold an id for only fails it once it is this old.
            'not_found_grace_minutes' => 30,
            // Unmatched webhook events are retried for this long after they arrived.
            'unmatched_window_hours' => 6,
            // A queued/processing generation older than this (from submitted_at) fails as reconcile_timeout.
            'max_age_hours' => 24,
            // Succeeded generations without a stored image queued for copying per run.
            'image_batch_size' => 25,
        ],
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
