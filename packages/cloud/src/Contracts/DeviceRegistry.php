<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Contracts;

use Packman\Attributes\Api;
use Vaulter\Cloud\Data\AuthenticatedCloudAccount;
use Vaulter\Cloud\Data\VerifiedCloudDevice;

#[Api(since: '1.0')]
interface DeviceRegistry
{
    /**
     * Persist an OAuth PKCE authorization request in v_cloud_oauth_requests.
     *
     * @return array{
     *     state: string,
     *     issuer: string,
     *     redirect_uri: string,
     *     code_challenge: string,
     *     code_challenge_method: string,
     *     expires_at: string,
     * }
     */
    public function beginAuthorization(
        string $tenantId,
        ?string $accountId,
        string $issuer,
        string $redirectUri,
        string $codeChallenge,
        string $codeChallengeMethod,
        string $state,
        ?int $ttlSeconds = null,
    ): array;

    /**
     * Complete a persisted OAuth PKCE authorization request atomically,
     * provisioning the account/personal workspace, device, connection, and initial offline grant.
     *
     * @return array{
     *     account: array<string, mixed>,
     *     workspace: array<string, mixed>,
     *     device: array<string, mixed>,
     *     connection: array<string, mixed>,
     *     offline_policy: array<string, mixed>,
     * }
     */
    public function completeAuthorization(
        string $tenantId,
        string $state,
        string $redirectUri,
        string $codeVerifier,
        string $deviceName,
        string $platform = 'desktop',
        ?AuthenticatedCloudAccount $authenticatedAccount = null,
        ?string $issuer = null,
        ?string $externalSubject = null,
        ?string $email = null,
        ?string $displayName = null,
    ): array;

    /**
     * @return array{
     *     id: string,
     *     tenant_id: string,
     *     account_id: string,
     *     workspace_id: string,
     *     name: string,
     *     platform: string,
     *     token_generation: int,
     *     revoked_at: ?string,
     *     last_seen_at: ?string,
     *     created_at: string,
     * }
     */
    public function registerDevice(
        string $tenantId,
        string $accountId,
        string $workspaceId,
        string $deviceName,
        string $platform = 'desktop',
    ): array;

    /**
     * @return list<array{
     *     id: string,
     *     tenant_id: string,
     *     account_id: string,
     *     workspace_id: string,
     *     name: string,
     *     platform: string,
     *     token_generation: int,
     *     revoked_at: ?string,
     *     last_seen_at: ?string,
     *     created_at: string,
     * }>
     */
    public function listDevices(string $tenantId, string $accountId, ?string $workspaceId = null): array;

    /**
     * Atomically revoke the device, bump token_generation, revoke connections, and revoke offline grants.
     *
     * @return array{
     *     id: string,
     *     workspace_id: string,
     *     token_generation: int,
     *     revoked_at: string,
     * }
     */
    public function revokeDevice(string $tenantId, string $deviceId, string $accountId): array;

    public function verifyDeviceToken(
        string $tenantId,
        string $accountId,
        string $deviceId,
        int $tokenGeneration,
    ): VerifiedCloudDevice;
}
