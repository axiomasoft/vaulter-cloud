<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Identity;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Override;
use stdClass;
use Vaulter\Cloud\Configuration\CloudOptions;
use Vaulter\Cloud\Contracts\WorkspaceProvisioner;
use Vaulter\Cloud\Data\CloudProblem;
use Vaulter\Cloud\Data\OfflineProfile;
use Vaulter\Cloud\Models\CloudWorkspaceOwner;
use Vaulter\Cloud\Support\CloudClock;
use Vaulter\Cloud\Support\CloudIds;
use Vaulter\Configuration\IdsOptions;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Vaulter;
use Vaulter\Schema\SchemaHelpers;

/**
 * DB-backed workspace provisioner wired to Vaulter Drive.
 * Guarantees idempotent personal workspace creation with a real Vaulter Drive row.
 */
final readonly class ProvisionWorkspace implements WorkspaceProvisioner
{
    public function __construct(
        private VaulterDatabase $database,
        private SchemaHelpers $schema,
        private CloudOptions $options,
        private IdsOptions $ids,
        private Vaulter $vaulter,
    ) {}

    /**
     * Repeated calls for the same (tenant_id, account_id) return the exact same personal workspace and drive.
     */
    #[Override]
    public function ensurePersonalWorkspace(string $tenantId, string $accountId, ?string $name = null): array
    {
        if (trim($tenantId) === '' || trim($accountId) === '') {
            throw CloudProblem::unprocessable('invalid_account', 'Tenant and account identifiers are required.');
        }

        $workspaceName = $name !== null && trim($name) !== '' ? trim($name) : 'Personal Workspace';
        if (mb_strlen($workspaceName) > 255) {
            throw CloudProblem::unprocessable('invalid_workspace_name', 'Workspace name must not exceed 255 characters.');
        }

        return $this->database->transaction(function (Connection $db) use ($tenantId, $accountId, $workspaceName): array {
            $this->database->advisoryLock('vaulter:cloud:personal-ws:'.$tenantId.':'.$accountId);

            $accountsTable = $this->schema->table('cloud_accounts');
            $account = $db->table($accountsTable)
                ->where('tenant_id', $tenantId)
                ->where('id', $accountId)
                ->first();

            if (!$account instanceof stdClass) {
                throw CloudProblem::notFound('account_not_found', 'Cloud account not found in the current tenant.');
            }

            $workspacesTable = $this->schema->table('cloud_workspaces');
            $membershipsTable = $this->schema->table('cloud_memberships');
            $generationsTable = $this->schema->table('cloud_sync_generations');

            $existing = $db->table($workspacesTable)
                ->where('tenant_id', $tenantId)
                ->where('owner_account_id', $accountId)
                ->where('kind', 'personal')
                ->lockForUpdate()
                ->first();

            if ($existing instanceof stdClass) {
                $existingId = self::str($existing->id ?? null);
                $this->ensureOwnerMembership($db, $membershipsTable, $tenantId, $existingId, $accountId);
                $this->ensureInitialGeneration($db, $generationsTable, $tenantId, $existingId);

                return $this->formatWorkspaceRow($existing, 'owner');
            }

            $now = CloudClock::formatDb(CloudClock::now());
            $workspaceId = CloudIds::workspace();
            $defaultProfile = OfflineProfile::fromString($this->options->defaultOfflineProfile);

            $db->table($workspacesTable)->insert([
                'id' => $workspaceId,
                'tenant_id' => $tenantId,
                'owner_account_id' => $accountId,
                'drive_id' => 'pending',
                'kind' => 'personal',
                'name' => $workspaceName,
                'rights_version' => 1,
                'policy_version' => 1,
                'offline_profile' => $defaultProfile->value,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $driveId = $this->provisionDrive($workspaceId, $tenantId, $workspaceName);

            $db->table($workspacesTable)
                ->where('tenant_id', $tenantId)
                ->where('id', $workspaceId)
                ->update([
                    'drive_id' => $driveId,
                    'updated_at' => $now,
                ]);

            $this->ensureOwnerMembership($db, $membershipsTable, $tenantId, $workspaceId, $accountId);
            $this->ensureInitialGeneration($db, $generationsTable, $tenantId, $workspaceId);

            $created = $db->table($workspacesTable)
                ->where('tenant_id', $tenantId)
                ->where('id', $workspaceId)
                ->first();

            if (!$created instanceof stdClass) {
                throw CloudProblem::conflict('workspace_provision_failed', 'Provisioned workspace could not be reloaded.');
            }

            return $this->formatWorkspaceRow($created, 'owner');
        });
    }

    #[Override]
    public function listForAccount(string $tenantId, string $accountId): array
    {
        $db = $this->database->connection();
        $workspacesTable = $this->schema->table('cloud_workspaces');
        $membershipsTable = $this->schema->table('cloud_memberships');

        $rows = $db->table($membershipsTable.' as m')
            ->join($workspacesTable.' as w', 'm.workspace_id', '=', 'w.id')
            ->where('m.tenant_id', $tenantId)
            ->where('w.tenant_id', $tenantId)
            ->where('m.account_id', $accountId)
            ->where('m.state', 'active')
            ->orderBy('w.created_at')
            ->orderBy('w.id')
            ->get([
                'w.id',
                'w.tenant_id',
                'w.owner_account_id',
                'w.drive_id',
                'w.kind',
                'w.name',
                'w.rights_version',
                'w.policy_version',
                'w.offline_profile',
                'w.created_at',
                'm.role',
            ]);

        $workspaces = [];
        foreach ($rows as $row) {
            $workspaces[] = $this->formatWorkspaceRow($row, self::str($row->role ?? null, 'viewer'));
        }

        return $workspaces;
    }

    #[Override]
    public function findWorkspace(string $tenantId, string $workspaceId): ?array
    {
        $row = $this->database->connection()
            ->table($this->schema->table('cloud_workspaces'))
            ->where('tenant_id', $tenantId)
            ->where('id', $workspaceId)
            ->first();

        if (!$row instanceof stdClass) {
            return null;
        }

        return [
            'id' => self::str($row->id ?? null),
            'tenant_id' => self::str($row->tenant_id ?? null),
            'owner_account_id' => self::str($row->owner_account_id ?? null),
            'drive_id' => self::str($row->drive_id ?? null),
            'kind' => self::str($row->kind ?? null, 'personal'),
            'name' => self::str($row->name ?? null),
            'rights_version' => self::intVal($row->rights_version ?? null, 1),
            'policy_version' => self::intVal($row->policy_version ?? null, 1),
            'offline_profile' => self::str($row->offline_profile ?? null, OfflineProfile::PersonalCloud->value),
            'created_at' => CloudClock::formatIso(CloudClock::parse($row->created_at ?? null)),
        ];
    }

    #[Override]
    public function membership(string $tenantId, string $accountId, string $workspaceId): ?array
    {
        $row = $this->database->connection()
            ->table($this->schema->table('cloud_memberships'))
            ->where('tenant_id', $tenantId)
            ->where('account_id', $accountId)
            ->where('workspace_id', $workspaceId)
            ->first();

        if (!$row instanceof stdClass) {
            return null;
        }

        return [
            'id' => self::str($row->id ?? null),
            'tenant_id' => self::str($row->tenant_id ?? null),
            'workspace_id' => self::str($row->workspace_id ?? null),
            'account_id' => self::str($row->account_id ?? null),
            'role' => self::str($row->role ?? null, 'viewer'),
            'state' => self::str($row->state ?? null, 'revoked'),
        ];
    }

    #[Override]
    public function capabilities(string $tenantId, string $workspaceId, string $accountId): array
    {
        $membership = $this->membership($tenantId, $accountId, $workspaceId);
        if ($membership === null || $membership['state'] !== 'active') {
            throw CloudProblem::notFound('workspace_not_found', 'Workspace not found or access denied.');
        }

        $workspace = $this->findWorkspace($tenantId, $workspaceId);
        if ($workspace === null) {
            throw CloudProblem::notFound('workspace_not_found', 'Workspace not found.');
        }

        $activeGenRow = $this->database->connection()
            ->table($this->schema->table('cloud_sync_generations'))
            ->where('tenant_id', $tenantId)
            ->where('workspace_id', $workspaceId)
            ->where('active', true)
            ->orderByDesc('generation')
            ->first(['generation']);

        $syncGeneration = $activeGenRow instanceof stdClass
            ? self::intVal($activeGenRow->generation ?? null, 1)
            : 1;

        $profile = OfflineProfile::fromString($workspace['offline_profile']);

        return [
            'workspace_id' => $workspace['id'],
            'drives' => [$workspace['drive_id']],
            'rights_version' => $workspace['rights_version'],
            'policy_version' => $workspace['policy_version'],
            'sync_generation' => $syncGeneration,
            'protocol_versions' => [$this->options->protocolVersion],
            'offline' => [
                'enabled' => $this->options->offlineEnabled && $profile->allowsOffline(),
                'profile' => $profile->value,
                'max_days' => $profile->allowsOffline() ? $this->options->offlineMaxDays : 0,
                'persistent_local_copy' => $profile->defaultPersistentLocalCopy(),
            ],
        ];
    }

    private function provisionDrive(string $workspaceId, string $tenantId, string $workspaceName): string
    {
        $owner = $this->buildDriveOwner($workspaceId, $tenantId, $workspaceName);
        $handle = $this->vaulter->drive($owner, $this->options->driveProfile);

        return $handle->snapshot()->id;
    }

    private function buildDriveOwner(string $workspaceId, string $tenantId, string $workspaceName): Model
    {
        if ($this->ids->hostKeys === 'bigint') {
            $hash = hash('sha256', $workspaceId, true);
            /** @var array{1: int}|false $unpacked */
            $unpacked = unpack('J', substr($hash, 0, 8));
            $numericId = $unpacked !== false ? ($unpacked[1] & 0x7FFF_FFFF_FFFF_FFFF) : 1;
            if ($numericId === 0) {
                $numericId = 1;
            }

            $owner = new CloudWorkspaceOwner;
            $owner->forceFill([
                'id' => $numericId,
                'tenant_id' => $tenantId,
                'name' => $workspaceName,
            ]);
            $owner->exists = true;

            return $owner;
        }

        $owner = new CloudWorkspaceOwner;
        $owner->forceFill([
            'id' => $workspaceId,
            'tenant_id' => $tenantId,
            'name' => $workspaceName,
        ]);
        $owner->exists = true;

        return $owner;
    }

    private function ensureOwnerMembership(
        Connection $db,
        string $membershipsTable,
        string $tenantId,
        string $workspaceId,
        string $accountId,
    ): void {
        $existing = $db->table($membershipsTable)
            ->where('workspace_id', $workspaceId)
            ->where('account_id', $accountId)
            ->first(['id']);

        if ($existing instanceof stdClass) {
            return;
        }

        $now = CloudClock::formatDb(CloudClock::now());
        $db->table($membershipsTable)->insert([
            'id' => CloudIds::membership(),
            'tenant_id' => $tenantId,
            'workspace_id' => $workspaceId,
            'account_id' => $accountId,
            'role' => 'owner',
            'state' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function ensureInitialGeneration(
        Connection $db,
        string $generationsTable,
        string $tenantId,
        string $workspaceId,
    ): void {
        $existing = $db->table($generationsTable)
            ->where('workspace_id', $workspaceId)
            ->where('active', true)
            ->first(['id']);

        if ($existing instanceof stdClass) {
            return;
        }

        $db->table($generationsTable)->insert([
            'id' => CloudIds::generation(),
            'tenant_id' => $tenantId,
            'workspace_id' => $workspaceId,
            'generation' => 1,
            'reason' => 'initial',
            'snapshot_id' => null,
            'last_receipt_seq' => 0,
            'active' => true,
            'activated_at' => CloudClock::formatDb(CloudClock::now()),
        ]);
    }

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
     *     role: string,
     *     created_at: string,
     * }
     */
    private function formatWorkspaceRow(stdClass $row, string $role): array
    {
        return [
            'id' => self::str($row->id ?? null),
            'tenant_id' => self::str($row->tenant_id ?? null),
            'owner_account_id' => self::str($row->owner_account_id ?? null),
            'drive_id' => self::str($row->drive_id ?? null),
            'kind' => self::str($row->kind ?? null, 'personal'),
            'name' => self::str($row->name ?? null),
            'rights_version' => self::intVal($row->rights_version ?? null, 1),
            'policy_version' => self::intVal($row->policy_version ?? null, 1),
            'offline_profile' => self::str($row->offline_profile ?? null, OfflineProfile::PersonalCloud->value),
            'role' => $role,
            'created_at' => CloudClock::formatIso(CloudClock::parse($row->created_at ?? null)),
        ];
    }

    private static function str(mixed $value, string $default = ''): string
    {
        return is_string($value) ? $value : (is_int($value) ? (string) $value : $default);
    }

    private static function intVal(mixed $value, int $default = 0): int
    {
        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : $default);
    }
}
