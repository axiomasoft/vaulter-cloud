<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Contracts;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
interface WorkspaceProvisioner
{
    /**
     * Ensure an idempotent personal workspace (and backing Vaulter Drive) exists for the account.
     *
     * @return array{
     *     id: string,
     *     tenant_id: string,
     *     owner_account_id: string,
     *     drive_id: string,
     *     kind: string,
     *     name: string,
     *     rights_version: int,
     *     policy_version: int,
     *     offline_profile: string,
     *     role: string,
     *     created_at: string,
     * }
     */
    public function ensurePersonalWorkspace(string $tenantId, string $accountId, ?string $name = null): array;

    /**
     * @return list<array{
     *     id: string,
     *     tenant_id: string,
     *     owner_account_id: string,
     *     drive_id: string,
     *     kind: string,
     *     name: string,
     *     rights_version: int,
     *     policy_version: int,
     *     offline_profile: string,
     *     role: string,
     *     created_at: string,
     * }>
     */
    public function listForAccount(string $tenantId, string $accountId): array;

    /**
     * @return array{
     *     id: string,
     *     tenant_id: string,
     *     owner_account_id: string,
     *     drive_id: string,
     *     kind: string,
     *     name: string,
     *     rights_version: int,
     *     policy_version: int,
     *     offline_profile: string,
     *     created_at: string,
     * }|null
     */
    public function findWorkspace(string $tenantId, string $workspaceId): ?array;

    /**
     * @return array{
     *     id: string,
     *     tenant_id: string,
     *     workspace_id: string,
     *     account_id: string,
     *     role: string,
     *     state: string,
     * }|null
     */
    public function membership(string $tenantId, string $accountId, string $workspaceId): ?array;

    /**
     * @return array{
     *     workspace_id: string,
     *     drives: list<string>,
     *     rights_version: int,
     *     policy_version: int,
     *     sync_generation: int,
     *     protocol_versions: list<string>,
     *     offline: array{
     *         enabled: bool,
     *         profile: string,
     *         max_days: int,
     *         persistent_local_copy: bool,
     *     },
     * }
     */
    public function capabilities(string $tenantId, string $workspaceId, string $accountId): array;
}
