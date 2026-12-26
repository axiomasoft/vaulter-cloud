<?php

declare(strict_types=1);

return [
    'prefix' => env('VAULTER_CLOUD_PREFIX', 'api/vaulter-cloud/v1'),
    'legacy_aliases' => [
        'enabled' => (bool) env('VAULTER_CLOUD_LEGACY_ALIASES', false),
        'office_prefix' => env('VAULTER_CLOUD_LEGACY_OFFICE_PREFIX', 'office/v1'),
        'sync_prefix' => env('VAULTER_CLOUD_LEGACY_SYNC_PREFIX', 'sync/v1'),
    ],
    'protocol_version' => env('VAULTER_CLOUD_PROTOCOL_VERSION', 'v1'),
    'default_tenant' => env('VAULTER_CLOUD_DEFAULT_TENANT', 'default'),
    'default_issuer' => env('VAULTER_CLOUD_DEFAULT_ISSUER', 'https://id.vaulter.local'),
    'drive_profile' => env('VAULTER_CLOUD_DRIVE_PROFILE', 'default'),
    'allowed_redirect_uris' => array_values(array_filter(array_map(
        trim(...),
        explode(',', (string) env('VAULTER_CLOUD_ALLOWED_REDIRECT_URIS', 'vaulter-office://oauth/callback')),
    ))),
    'pkce_methods' => ['S256'],
    'oauth_state_ttl_seconds' => (int) env('VAULTER_CLOUD_OAUTH_STATE_TTL_SECONDS', 300),
    'max_body_bytes' => (int) env('VAULTER_CLOUD_MAX_BODY_BYTES', 1_048_576),
    'merge_plan_ttl_seconds' => (int) env('VAULTER_CLOUD_MERGE_PLAN_TTL_SECONDS', 900),
    'offline_grant_secret' => env('VAULTER_CLOUD_OFFLINE_GRANT_SECRET'),
    'offline_policy' => [
        'enabled' => (bool) env('VAULTER_CLOUD_OFFLINE_ENABLED', true),
        'default_profile' => env('VAULTER_CLOUD_OFFLINE_DEFAULT_PROFILE', 'personal-cloud'),
        'max_days' => (int) env('VAULTER_CLOUD_OFFLINE_MAX_DAYS', 14),
    ],
    'sync' => [
        'default_change_limit' => (int) env('VAULTER_CLOUD_CHANGE_LIMIT', 100),
        'max_change_limit' => (int) env('VAULTER_CLOUD_MAX_CHANGE_LIMIT', 500),
    ],
    'prune' => [
        'oauth_retention_seconds' => (int) env('VAULTER_CLOUD_OAUTH_RETENTION_SECONDS', 86_400),
        'merge_plan_retention_seconds' => (int) env('VAULTER_CLOUD_MERGE_RETENTION_SECONDS', 86_400),
        'command_retention_days' => (int) env('VAULTER_CLOUD_COMMAND_RETENTION_DAYS', 30),
        'offline_grant_retention_days' => (int) env('VAULTER_CLOUD_GRANT_RETENTION_DAYS', 30),
    ],
];
