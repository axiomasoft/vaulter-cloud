<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Contracts;

use Packman\Attributes\Api;
use Vaulter\Cloud\Data\OfflineProfile;

#[Api(since: '1.0')]
interface OfflinePolicyManager
{
    public function currentPolicyVersion(string $tenantId, string $workspaceId): int;

    /**
     * Update workspace offline profile and bump policy_version atomically.
     *
     * @return array{
     *     workspace_id: string,
     *     profile: string,
     *     policy_version: int,
     *     persistent_local_copy: bool,
     *     max_days: int,
     * }
     */
    public function updateWorkspacePolicy(
        string $tenantId,
        string $workspaceId,
        string $accountId,
        OfflineProfile $profile,
    ): array;

    /**
     * Issue a signed, DB-persisted offline grant keyed by (tenant_id, device_id, workspace_id).
     *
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
    public function issueGrant(
        string $tenantId,
        string $deviceId,
        string $workspaceId,
        OfflineProfile $profile,
        ?int $ttlSeconds = null,
    ): array;

    /**
     * Fetch the active offline grant for a device (verifying account ownership, active membership, and signature).
     *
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
    public function activeGrantForDevice(
        string $tenantId,
        string $deviceId,
        string $accountId,
        ?string $workspaceId = null,
    ): array;

    /**
     * Evaluate a presented offline grant against HMAC signature, DB revocation, policy version, clock trust, and expiry.
     *
     * @param  array<string, mixed>                                       $grant
     * @return array{allowed: bool, reason: string, require_reauth: bool}
     */
    public function evaluateAccess(
        string $tenantId,
        array $grant,
        bool $clockTrusted,
        bool $online,
        ?int $nowUnix = null,
    ): array;
}
