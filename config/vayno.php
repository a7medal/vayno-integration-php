<?php

return [
    'key' => env('VAYNO_KEY'),
    'url' => env('VAYNO_URL'),
    'webhook_secret' => env('VAYNO_WEBHOOK_SECRET'),

    // Only for connections that run on your server. Publish this file, then list the provider
    // hosts (VAYNO_ALLOW_HOSTS="api.provider.com,auth.provider.com") and read the provider
    // secrets from the environment, by capability name.
    'private' => [
        'allow_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('VAYNO_ALLOW_HOSTS'))))),
        'secrets' => [
            // 'payment.create' => ['token' => env('PROVIDER_TOKEN')],
        ],
    ],
];
