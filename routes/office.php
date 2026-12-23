<?php

declare(strict_types=1);

/**
 * Host routes for /office/v1 identity and workspace capabilities (SY01).
 */
return [
    [
        'method' => 'GET',
        'path' => '/office/v1/workspaces',
        'handler' => 'listWorkspaces',
        'requires_session' => true,
    ],
    [
        'method' => 'POST',
        'path' => '/office/v1/devices',
        'handler' => 'registerDevice',
        'requires_session' => true,
    ],
    [
        'method' => 'DELETE',
        'path' => '/office/v1/devices/{id}',
        'handler' => 'revokeDevice',
        'requires_session' => true,
    ],
    [
        'method' => 'GET',
        'path' => '/office/v1/workspaces/{id}/capabilities',
        'handler' => 'workspaceCapabilities',
        'requires_session' => true,
    ],
    [
        'method' => 'POST',
        'path' => '/sync/v1/commands',
        'handler' => 'submitSyncCommand',
        'requires_session' => true,
    ],
    [
        'method' => 'GET',
        'path' => '/sync/v1/operations/{operationId}',
        'handler' => 'syncOperationStatus',
        'requires_session' => true,
    ],
    [
        'method' => 'GET',
        'path' => '/office/v1/devices/{id}/offline-policy',
        'handler' => 'deviceOfflinePolicy',
        'requires_session' => true,
    ],
    [
        'method' => 'GET',
        'path' => '/sync/v1/recovery/status',
        'handler' => 'syncRecoveryStatus',
        'requires_session' => true,
    ],
    [
        'method' => 'POST',
        'path' => '/sync/v1/merge/preview',
        'handler' => 'previewMerge',
        'requires_session' => true,
    ],
    [
        'method' => 'POST',
        'path' => '/sync/v1/merge/plans/{planId}/commit',
        'handler' => 'commitMerge',
        'requires_session' => true,
    ],
    [
        'method' => 'GET',
        'path' => '/sync/v1/merge/plans/{planId}',
        'handler' => 'mergePlanStatus',
        'requires_session' => true,
    ],
];
