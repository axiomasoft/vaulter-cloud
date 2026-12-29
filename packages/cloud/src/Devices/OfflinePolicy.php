<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Devices;

use Illuminate\Database\Connection;
use Override;
use stdClass;
use Vaulter\Cloud\Configuration\CloudOptions;
use Vaulter\Cloud\Contracts\OfflinePolicyManager;
use Vaulter\Cloud\Data\CloudProblem;
use Vaulter\Cloud\Data\OfflineProfile;
use Vaulter\Cloud\Support\CloudClock;
use Vaulter\Cloud\Support\CloudIds;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Schema\SchemaHelpers;

/**
 * DB-backed offline policy engine managing signed multi-workspace leases keyed by (device_id, workspace_id).
 */
final readonly class OfflinePolicy implements OfflinePolicyManager
{
    public const string PROFILE_LOCAL_ONLY = OfflineProfile::LocalOnly->value;

    public const string PROFILE_PERSONAL_CLOUD = OfflineProfile::PersonalCloud->value;

    public const string PROFILE_COMPANY_ONLINE = OfflineProfile::CompanyOnline->value;

    public const string PROFILE_COMPANY_OFFLINE = OfflineProfile::CompanyOffline->value;

    public function __construct(
        private VaulterDatabase $database,
        private SchemaHelpers $schema,
        private CloudOptions $options,
        private OfflineGrantSigner $signer,
    ) {}

    public static function defaultPersistentLocalCopy(string $profile): bool
    {
        return OfflineProfile::fromString($profile)->defaultPersistentLocalCopy();
    }

    #[Override]
    public function currentPolicyVersion(string $tenantId, string $workspaceId): int
    {
        $row = $this->database->connection()
            ->table($this->schema->table('cloud_workspaces'))
            ->where('tenant_id', $tenantId)
            ->where('id', $workspaceId)
            ->first(['policy_version']);

        if (!$row instanceof stdClass) {
            throw CloudProblem::notFound('workspace_not_found', 'Workspace not found.');
        }

        return self::intVal($row->policy_version ?? null, 1);
    }

    #[Override]
    public function updateWorkspacePolicy(
        string $tenantId,
        string $workspaceId,
        string $accountId,
        OfflineProfile $profile,
    ): array {
        return $this->database->transaction(function (Connection $db) use ($tenantId, $workspaceId, $accountId, $profile): array {
            $membershipsTable = $this->schema->table('cloud_memberships');
            $workspacesTable = $this->schema->table('cloud_workspaces');
            $grantsTable = $this->schema->table('cloud_offline_grants');

            $membership = $db->table($membershipsTable)
                ->where('tenant_id', $tenantId)
                ->where('workspace_id', $workspaceId)
                ->where('account_id', $accountId)
                ->where('state', 'active')
                ->first(['role']);

            if (!$membership instanceof stdClass) {
                throw CloudProblem::notFound('workspace_not_found', 'Workspace not found or access denied.');
            }

            $role = self::str($membership->role ?? null);
            if (!in_array($role, ['owner', 'admin'], true)) {
                throw CloudProblem::forbidden('insufficient_workspace_role', 'Only workspace owners or admins can update offline policy.');
            }

            $workspace = $db->table($workspacesTable)
                ->where('tenant_id', $tenantId)
                ->where('id', $workspaceId)
                ->lockForUpdate()
                ->first(['id', 'policy_version']);

            if (!$workspace instanceof stdClass) {
                throw CloudProblem::notFound('workspace_not_found', 'Workspace not found.');
            }

            $nextVersion = self::intVal($workspace->policy_version ?? null, 1) + 1;
            $now = CloudClock::formatDb(CloudClock::now());

            $db->table($workspacesTable)
                ->where('tenant_id', $tenantId)
                ->where('id', $workspaceId)
                ->update([
                    'offline_profile' => $profile->value,
                    'policy_version' => $nextVersion,
                    'updated_at' => $now,
                ]);

            // Existing active grants for prior policy versions become immediately invalidated on policy change.
            $db->table($grantsTable)
                ->where('tenant_id', $tenantId)
                ->where('workspace_id', $workspaceId)
                ->whereNull('revoked_at')
                ->where('policy_version', '<', $nextVersion)
                ->update([
                    'revoked_at' => $now,
                ]);

            return [
                'workspace_id' => $workspaceId,
                'profile' => $profile->value,
                'policy_version' => $nextVersion,
                'persistent_local_copy' => $profile->defaultPersistentLocalCopy(),
                'max_days' => $profile->allowsOffline() ? $this->options->offlineMaxDays : 0,
            ];
        });
    }

    #[Override]
    public function issueGrant(
        string $tenantId,
        string $deviceId,
        string $workspaceId,
        OfflineProfile $profile,
        ?int $ttlSeconds = null,
    ): array {
        $maxTtl = $this->options->offlineMaxDays * 86_400;
        $requestedTtl = $ttlSeconds ?? $maxTtl;
        if ($requestedTtl < 0) {
            throw CloudProblem::unprocessable('invalid_ttl', 'Offline grant TTL must be non-negative.');
        }

        $effectiveTtl = $profile->allowsOffline() && $this->options->offlineEnabled
            ? min($requestedTtl, $maxTtl)
            : 0;

        return $this->database->transaction(function (Connection $db) use ($tenantId, $deviceId, $workspaceId, $profile, $effectiveTtl): array {
            $devicesTable = $this->schema->table('cloud_devices');
            $workspacesTable = $this->schema->table('cloud_workspaces');
            $grantsTable = $this->schema->table('cloud_offline_grants');

            $device = $db->table($devicesTable)
                ->where('tenant_id', $tenantId)
                ->where('id', $deviceId)
                ->lockForUpdate()
                ->first(['id', 'revoked_at']);

            if (!$device instanceof stdClass) {
                throw CloudProblem::notFound('device_not_found', 'Device not found in the current tenant.');
            }
            if ($device->revoked_at !== null) {
                throw CloudProblem::unauthorized('device_revoked', 'Cannot issue an offline grant for a revoked device.');
            }

            $workspace = $db->table($workspacesTable)
                ->where('tenant_id', $tenantId)
                ->where('id', $workspaceId)
                ->first(['id', 'policy_version']);

            if (!$workspace instanceof stdClass) {
                throw CloudProblem::notFound('workspace_not_found', 'Workspace not found.');
            }

            $policyVersion = self::intVal($workspace->policy_version ?? null, 1);
            $issuedAt = CloudClock::now();
            $expiresAt = $issuedAt->addSeconds($effectiveTtl);
            $grantId = CloudIds::grant();

            // Supersede any prior active grant for this exact (device_id, workspace_id) pair only.
            $db->table($grantsTable)
                ->where('tenant_id', $tenantId)
                ->where('device_id', $deviceId)
                ->where('workspace_id', $workspaceId)
                ->whereNull('revoked_at')
                ->update([
                    'revoked_at' => CloudClock::formatDb($issuedAt),
                ]);

            $signature = $this->signer->signGrant(
                grantId: $grantId,
                tenantId: $tenantId,
                deviceId: $deviceId,
                workspaceId: $workspaceId,
                profile: $profile->value,
                policyVersion: $policyVersion,
                issuedAtUnix: $issuedAt->getTimestamp(),
                expiresAtUnix: $expiresAt->getTimestamp(),
            );

            $db->table($grantsTable)->insert([
                'id' => $grantId,
                'tenant_id' => $tenantId,
                'device_id' => $deviceId,
                'workspace_id' => $workspaceId,
                'profile' => $profile->value,
                'policy_version' => $policyVersion,
                'issued_at' => CloudClock::formatDb($issuedAt),
                'expires_at' => CloudClock::formatDb($expiresAt),
                'revoked_at' => null,
                'signature' => $signature,
            ]);

            return [
                'id' => $grantId,
                'device_id' => $deviceId,
                'workspace_id' => $workspaceId,
                'profile' => $profile->value,
                'policy_version' => $policyVersion,
                'persistent_local_copy' => $profile->defaultPersistentLocalCopy(),
                'issued_at' => CloudClock::formatIso($issuedAt),
                'expires_at' => CloudClock::formatIso($expiresAt),
                'offline_until' => $expiresAt->getTimestamp(),
                'revoked_at' => null,
                'signature' => $signature,
            ];
        });
    }

    #[Override]
    public function activeGrantForDevice(
        string $tenantId,
        string $deviceId,
        string $accountId,
        ?string $workspaceId = null,
    ): array {
        $db = $this->database->connection();
        $devicesTable = $this->schema->table('cloud_devices');
        $membershipsTable = $this->schema->table('cloud_memberships');
        $workspacesTable = $this->schema->table('cloud_workspaces');
        $grantsTable = $this->schema->table('cloud_offline_grants');

        $device = $db->table($devicesTable)
            ->where('tenant_id', $tenantId)
            ->where('id', $deviceId)
            ->where('account_id', $accountId)
            ->first(['id', 'workspace_id', 'revoked_at']);

        if (!$device instanceof stdClass) {
            throw CloudProblem::notFound('device_not_found', 'Device not found.');
        }

        if ($device->revoked_at !== null) {
            throw CloudProblem::unauthorized('device_revoked', 'Device has been revoked.');
        }

        $targetWorkspaceId = $workspaceId !== null && $workspaceId !== ''
            ? $workspaceId
            : self::str($device->workspace_id ?? null);

        $membership = $db->table($membershipsTable)
            ->where('tenant_id', $tenantId)
            ->where('workspace_id', $targetWorkspaceId)
            ->where('account_id', $accountId)
            ->where('state', 'active')
            ->first(['id']);

        if (!$membership instanceof stdClass) {
            throw CloudProblem::notFound('workspace_not_found', 'Workspace membership is not active.');
        }

        $workspace = $db->table($workspacesTable)
            ->where('tenant_id', $tenantId)
            ->where('id', $targetWorkspaceId)
            ->first(['id', 'offline_profile', 'policy_version']);

        if (!$workspace instanceof stdClass) {
            throw CloudProblem::notFound('workspace_not_found', 'Workspace not found.');
        }

        $currentPolicyVersion = self::intVal($workspace->policy_version ?? null, 1);

        $grant = $db->table($grantsTable)
            ->where('tenant_id', $tenantId)
            ->where('device_id', $deviceId)
            ->where('workspace_id', $targetWorkspaceId)
            ->whereNull('revoked_at')
            ->orderByDesc('issued_at')
            ->orderByDesc('id')
            ->first();

        if (!$grant instanceof stdClass) {
            // Re-issue a fresh signed grant reflecting current workspace policy when none is active.
            return $this->issueGrant(
                tenantId: $tenantId,
                deviceId: $deviceId,
                workspaceId: $targetWorkspaceId,
                profile: OfflineProfile::fromString(self::str($workspace->offline_profile ?? null, OfflineProfile::PersonalCloud->value)),
            );
        }

        $grantPolicyVersion = self::intVal($grant->policy_version ?? null, 0);
        if ($grantPolicyVersion !== $currentPolicyVersion) {
            return $this->issueGrant(
                tenantId: $tenantId,
                deviceId: $deviceId,
                workspaceId: $targetWorkspaceId,
                profile: OfflineProfile::fromString(self::str($workspace->offline_profile ?? null, OfflineProfile::PersonalCloud->value)),
            );
        }

        return $this->formatGrantRow($grant);
    }

    #[Override]
    public function evaluateAccess(
        string $tenantId,
        array $grant,
        bool $clockTrusted,
        bool $online,
        ?int $nowUnix = null,
    ): array {
        $grantId = self::str($grant['id'] ?? null);
        $deviceId = self::str($grant['device_id'] ?? null);
        $workspaceId = self::str($grant['workspace_id'] ?? null);
        $profileValue = self::str($grant['profile'] ?? null);
        $policyVersion = self::intVal($grant['policy_version'] ?? null, 0);
        $signature = self::str($grant['signature'] ?? null);

        if ($grantId === '' || $deviceId === '' || $workspaceId === '' || $profileValue === '' || $signature === '') {
            return ['allowed' => false, 'reason' => 'invalid_grant', 'require_reauth' => true];
        }

        $profile = OfflineProfile::tryFrom($profileValue);
        if ($profile === null) {
            return ['allowed' => false, 'reason' => 'invalid_grant', 'require_reauth' => true];
        }

        $issuedAt = CloudClock::parse($grant['issued_at'] ?? null);
        $expiresAt = array_key_exists('offline_until', $grant) && is_int($grant['offline_until'])
            ? CloudClock::fromTimestamp($grant['offline_until'])
            : CloudClock::parse($grant['expires_at'] ?? null);

        $signatureValid = $this->signer->verifyGrant(
            signature: $signature,
            grantId: $grantId,
            tenantId: $tenantId,
            deviceId: $deviceId,
            workspaceId: $workspaceId,
            profile: $profile->value,
            policyVersion: $policyVersion,
            issuedAtUnix: $issuedAt->getTimestamp(),
            expiresAtUnix: $expiresAt->getTimestamp(),
        );

        if (!$signatureValid) {
            return ['allowed' => false, 'reason' => 'invalid_grant_signature', 'require_reauth' => true];
        }

        if (($grant['revoked_at'] ?? null) !== null) {
            return ['allowed' => false, 'reason' => 'device_revoked', 'require_reauth' => true];
        }

        $db = $this->database->connection();
        $deviceRow = $db->table($this->schema->table('cloud_devices'))
            ->where('tenant_id', $tenantId)
            ->where('id', $deviceId)
            ->first(['id', 'revoked_at']);

        if (!$deviceRow instanceof stdClass || $deviceRow->revoked_at !== null) {
            return ['allowed' => false, 'reason' => 'device_revoked', 'require_reauth' => true];
        }

        $storedGrant = $db->table($this->schema->table('cloud_offline_grants'))
            ->where('tenant_id', $tenantId)
            ->where('id', $grantId)
            ->where('device_id', $deviceId)
            ->where('workspace_id', $workspaceId)
            ->first(['id', 'policy_version', 'revoked_at', 'signature']);

        if (!$storedGrant instanceof stdClass || !hash_equals(self::str($storedGrant->signature ?? null), $signature)) {
            return ['allowed' => false, 'reason' => 'invalid_grant', 'require_reauth' => true];
        }

        $workspaceRow = $db->table($this->schema->table('cloud_workspaces'))
            ->where('tenant_id', $tenantId)
            ->where('id', $workspaceId)
            ->first(['policy_version']);

        if (!$workspaceRow instanceof stdClass) {
            return ['allowed' => false, 'reason' => 'workspace_not_found', 'require_reauth' => true];
        }

        $currentPolicyVersion = self::intVal($workspaceRow->policy_version ?? null, 1);
        if ($policyVersion !== $currentPolicyVersion) {
            return ['allowed' => false, 'reason' => 'policy_changed', 'require_reauth' => true];
        }

        if ($storedGrant->revoked_at !== null) {
            return ['allowed' => false, 'reason' => 'grant_revoked', 'require_reauth' => true];
        }

        $now = $nowUnix ?? CloudClock::now()->getTimestamp();
        if ($now < $issuedAt->getTimestamp()) {
            return ['allowed' => false, 'reason' => 'invalid_grant', 'require_reauth' => true];
        }

        if ($online) {
            return ['allowed' => true, 'reason' => 'ok_online', 'require_reauth' => false];
        }

        if (!$clockTrusted) {
            return ['allowed' => false, 'reason' => 'untrusted_clock', 'require_reauth' => true];
        }

        if (!$profile->allowsOffline()) {
            return ['allowed' => false, 'reason' => 'offline_disallowed_for_profile', 'require_reauth' => true];
        }

        if ($now >= $expiresAt->getTimestamp()) {
            return ['allowed' => false, 'reason' => 'offline_expired', 'require_reauth' => true];
        }

        return ['allowed' => true, 'reason' => 'ok_offline', 'require_reauth' => false];
    }

    /**
     * @return array{
     *     id: string,
     *     device_id: string,
     *     workspace_id: string,
     *     profile: string,
     *     policy_version: int,
     *     persistent_local_copy: bool,
     *     issued_at: string,
     *     expires_at: string,
     *     offline_until: int,
     *     revoked_at: ?string,
     *     signature: string,
     * }
     */
    private function formatGrantRow(stdClass $row): array
    {
        $profile = OfflineProfile::fromString(self::str($row->profile ?? null, OfflineProfile::PersonalCloud->value));
        $issuedAt = CloudClock::parse($row->issued_at ?? null);
        $expiresAt = CloudClock::parse($row->expires_at ?? null);

        return [
            'id' => self::str($row->id ?? null),
            'device_id' => self::str($row->device_id ?? null),
            'workspace_id' => self::str($row->workspace_id ?? null),
            'profile' => $profile->value,
            'policy_version' => self::intVal($row->policy_version ?? null, 1),
            'persistent_local_copy' => $profile->defaultPersistentLocalCopy(),
            'issued_at' => CloudClock::formatIso($issuedAt),
            'expires_at' => CloudClock::formatIso($expiresAt),
            'offline_until' => $expiresAt->getTimestamp(),
            'revoked_at' => $row->revoked_at !== null ? CloudClock::formatIso(CloudClock::parse($row->revoked_at)) : null,
            'signature' => self::str($row->signature ?? null),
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
