<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Http;

use Override;
use Vaulter\Contracts\Routing\RouteLabelSource;

/**
 * Contributes logical metric and rate-limit labels for all Vaulter Cloud routes.
 */
final class CloudRouteLabels implements RouteLabelSource
{
    /** @return array<string, string> */
    #[Override]
    public function operations(): array
    {
        return [
            'vaulter.cloud.v1.office.oauth.authorize' => 'cloud_oauth_authorize',
            'vaulter.cloud.v1.office.oauth.token' => 'cloud_oauth_token',
            'vaulter.cloud.v1.office.workspaces.index' => 'cloud_workspaces_list',
            'vaulter.cloud.v1.office.workspaces.personal' => 'cloud_workspaces_personal',
            'vaulter.cloud.v1.office.workspaces.capabilities' => 'cloud_workspaces_capabilities',
            'vaulter.cloud.v1.office.devices.store' => 'cloud_devices_register',
            'vaulter.cloud.v1.office.devices.index' => 'cloud_devices_list',
            'vaulter.cloud.v1.office.devices.destroy' => 'cloud_devices_revoke',
            'vaulter.cloud.v1.office.devices.offline_policy' => 'cloud_offline_policy_read',
            'vaulter.cloud.v1.office.workspaces.offline_policy' => 'cloud_offline_policy_update',
            'vaulter.cloud.v1.sync.commands.submit' => 'cloud_sync_command',
            'vaulter.cloud.v1.sync.operations.show' => 'cloud_sync_operation_read',
            'vaulter.cloud.v1.sync.changes.index' => 'cloud_sync_changes_feed',
            'vaulter.cloud.v1.sync.recovery.status' => 'cloud_sync_recovery_status',
            'vaulter.cloud.v1.sync.recovery.restore' => 'cloud_sync_recovery_restore',
            'vaulter.cloud.v1.sync.merge.preview' => 'cloud_sync_merge_preview',
            'vaulter.cloud.v1.sync.merge.plans.show' => 'cloud_sync_merge_plan_read',
            'vaulter.cloud.v1.sync.merge.plans.commit' => 'cloud_sync_merge_commit',
        ];
    }

    /** @return list<array{methods: list<string>, pattern: string, operation: string}> */
    #[Override]
    public function operationPaths(): array
    {
        return [
            ['methods' => ['POST'], 'pattern' => 'office/oauth/authorize', 'operation' => 'cloud_oauth_authorize'],
            ['methods' => ['POST'], 'pattern' => 'office/oauth/token', 'operation' => 'cloud_oauth_token'],
            ['methods' => ['GET'], 'pattern' => 'office/workspaces', 'operation' => 'cloud_workspaces_list'],
            ['methods' => ['POST'], 'pattern' => 'office/workspaces/personal', 'operation' => 'cloud_workspaces_personal'],
            ['methods' => ['GET'], 'pattern' => 'office/workspaces/{id}/capabilities', 'operation' => 'cloud_workspaces_capabilities'],
            ['methods' => ['POST'], 'pattern' => 'office/devices', 'operation' => 'cloud_devices_register'],
            ['methods' => ['GET'], 'pattern' => 'office/devices', 'operation' => 'cloud_devices_list'],
            ['methods' => ['DELETE'], 'pattern' => 'office/devices/{id}', 'operation' => 'cloud_devices_revoke'],
            ['methods' => ['GET'], 'pattern' => 'office/devices/{id}/offline-policy', 'operation' => 'cloud_offline_policy_read'],
            ['methods' => ['PUT'], 'pattern' => 'office/workspaces/{id}/offline-policy', 'operation' => 'cloud_offline_policy_update'],
            ['methods' => ['POST'], 'pattern' => 'sync/commands', 'operation' => 'cloud_sync_command'],
            ['methods' => ['GET'], 'pattern' => 'sync/operations/{id}', 'operation' => 'cloud_sync_operation_read'],
            ['methods' => ['GET'], 'pattern' => 'sync/changes', 'operation' => 'cloud_sync_changes_feed'],
            ['methods' => ['GET'], 'pattern' => 'sync/recovery/status', 'operation' => 'cloud_sync_recovery_status'],
            ['methods' => ['POST'], 'pattern' => 'sync/recovery/restore', 'operation' => 'cloud_sync_recovery_restore'],
            ['methods' => ['POST'], 'pattern' => 'sync/merge/preview', 'operation' => 'cloud_sync_merge_preview'],
            ['methods' => ['GET'], 'pattern' => 'sync/merge/plans/{id}', 'operation' => 'cloud_sync_merge_plan_read'],
            ['methods' => ['POST'], 'pattern' => 'sync/merge/plans/{id}/commit', 'operation' => 'cloud_sync_merge_commit'],
        ];
    }

    /** @return array<string, string> */
    #[Override]
    public function throttled(): array
    {
        return [
            'vaulter.cloud.v1.office.oauth.authorize' => 'cloud.oauth.authorize',
            'vaulter.cloud.v1.office.oauth.token' => 'cloud.oauth.token',
            'vaulter.cloud.v1.sync.commands.submit' => 'cloud.sync.commands',
            'vaulter.cloud.v1.sync.merge.plans.commit' => 'cloud.sync.merge.commit',
        ];
    }
}
