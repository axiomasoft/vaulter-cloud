<?php

declare(strict_types=1);

return [
    'protocol_version' => getenv('OFFICE_PROTOCOL_VERSION') ?: 'v1',
    'default_issuer' => getenv('OFFICE_DEFAULT_ISSUER') ?: 'https://id.vaulter.local',
    'allowed_redirect_uri' => getenv('OFFICE_ALLOWED_REDIRECT_URI') ?: 'vaulter-office://oauth/callback',
    'pkce_methods' => ['S256'],
    'state_ttl_seconds' => 300,
    'offline_policy' => [
        'enabled' => true,
        'max_days' => 14,
    ],
];
