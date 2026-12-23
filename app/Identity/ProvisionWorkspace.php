<?php

declare(strict_types=1);

namespace App\Identity;

final class ProvisionWorkspace
{
    /** @var array<string, array<string, mixed>> */
    private array $workspacesByOwner = [];

    /** @var array<string, array<string, mixed>> */
    private array $workspacesById = [];

    /** @var array<string, array<string, mixed>> */
    private array $memberships = [];

    /**
     * Repeated registration completion returns the exact same personal workspace and drive.
     *
     * @param array<string, mixed> $account
     * @return array<string, mixed>
     */
    public function ensurePersonalWorkspace(array $account): array
    {
        $ownerId = (string) ($account['id'] ?? '');
        if ($ownerId === '') {
            throw new \InvalidArgumentException('account id is required');
        }

        if (isset($this->workspacesByOwner[$ownerId])) {
            return $this->workspacesByOwner[$ownerId];
        }

        $workspaceId = 'ws_'.substr(hash('sha256', $ownerId.':personal'), 0, 16);
        $tenantId = 'ten_'.substr(hash('sha256', $ownerId.':tenant'), 0, 12);
        $driveId = 'drv_'.substr(hash('sha256', $ownerId.':drive'), 0, 12);

        $workspace = [
            'id' => $workspaceId,
            'owner_account_id' => $ownerId,
            'tenant_id' => $tenantId,
            'kind' => 'personal',
            'drive_id' => $driveId,
        ];

        $membershipKey = $ownerId.':'.$workspaceId;
        $this->memberships[$membershipKey] = [
            'account_id' => $ownerId,
            'workspace_id' => $workspaceId,
            'role' => 'owner',
            'state' => 'active',
            'rights_version' => 1,
        ];

        $this->workspacesByOwner[$ownerId] = $workspace;
        $this->workspacesById[$workspaceId] = $workspace;

        return $workspace;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findWorkspace(string $workspaceId): ?array
    {
        return $this->workspacesById[$workspaceId] ?? null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function membership(string $accountId, string $workspaceId): ?array
    {
        return $this->memberships[$accountId.':'.$workspaceId] ?? null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listForAccount(string $accountId): array
    {
        $result = [];
        foreach ($this->memberships as $m) {
            if ($m['account_id'] === $accountId && $m['state'] === 'active') {
                $ws = $this->workspacesById[$m['workspace_id']] ?? null;
                if ($ws !== null) {
                    $result[] = $ws + ['role' => $m['role'], 'rights_version' => $m['rights_version']];
                }
            }
        }
        return $result;
    }
}
