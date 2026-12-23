<?php

declare(strict_types=1);

namespace App\Devices;

/**
 * Enforces offline profiles, offlineUntil leases, policy versions, and untrusted-clock checks (SY05).
 */
final class OfflinePolicy
{
    public const PROFILE_LOCAL_ONLY = 'local-only';
    public const PROFILE_PERSONAL_CLOUD = 'personal-cloud';
    public const PROFILE_COMPANY_ONLINE = 'company-online';
    public const PROFILE_COMPANY_OFFLINE = 'company-offline';

    /** @var list<string> */
    public const PROFILES = [
        self::PROFILE_LOCAL_ONLY,
        self::PROFILE_PERSONAL_CLOUD,
        self::PROFILE_COMPANY_ONLINE,
        self::PROFILE_COMPANY_OFFLINE,
    ];

    /** @var array<string, int> */
    private array $policyVersions = [];

    /** @var array<string, int> */
    private array $revokedDevices = [];

    /** @var array<string, array<string, mixed>> */
    private array $grants = [];

    public static function defaultPersistentLocalCopy(string $profile): bool
    {
        return match ($profile) {
            self::PROFILE_LOCAL_ONLY, self::PROFILE_PERSONAL_CLOUD => true,
            self::PROFILE_COMPANY_ONLINE, self::PROFILE_COMPANY_OFFLINE => false,
            default => throw new \InvalidArgumentException('unknown_profile'),
        };
    }

    public function currentPolicyVersion(string $workspaceId): int
    {
        return $this->policyVersions[$workspaceId] ?? 1;
    }

    public function bumpPolicyVersion(string $workspaceId): int
    {
        $next = $this->currentPolicyVersion($workspaceId) + 1;
        $this->policyVersions[$workspaceId] = $next;

        return $next;
    }

    public function revokeDevice(string $deviceId, int $now): void
    {
        $this->revokedDevices[$deviceId] = $now;
        if (isset($this->grants[$deviceId])) {
            $this->grants[$deviceId]['revoked_at'] = $now;
        }
    }

    /**
     * @return array{
     *     device_id: string,
     *     workspace_id: string,
     *     profile: string,
     *     offline_until: int,
     *     policy_version: int,
     *     persistent_local_copy: bool,
     *     revoked_at: ?int,
     *     issued_at: int
     * }
     */
    public function issueGrant(
        string $deviceId,
        string $workspaceId,
        string $profile,
        int $now,
        int $ttlSeconds
    ): array {
        if (!in_array($profile, self::PROFILES, true)) {
            throw new \InvalidArgumentException('unknown_profile');
        }
        if ($ttlSeconds < 0) {
            throw new \InvalidArgumentException('invalid_ttl');
        }

        $effectiveTtl = $profile === self::PROFILE_COMPANY_ONLINE ? 0 : $ttlSeconds;
        $grant = [
            'device_id' => $deviceId,
            'workspace_id' => $workspaceId,
            'profile' => $profile,
            'offline_until' => $now + $effectiveTtl,
            'policy_version' => $this->currentPolicyVersion($workspaceId),
            'persistent_local_copy' => self::defaultPersistentLocalCopy($profile),
            'revoked_at' => $this->revokedDevices[$deviceId] ?? null,
            'issued_at' => $now,
        ];

        $this->grants[$deviceId] = $grant;

        return $grant;
    }

    /**
     * @param array{
     *     device_id: string,
     *     workspace_id: string,
     *     profile: string,
     *     offline_until: int,
     *     policy_version: int,
     *     revoked_at: ?int
     * } $grant
     * @return array{allowed: bool, reason: string, require_reauth: bool}
     */
    public function evaluateAccess(array $grant, int $now, bool $clockTrusted, bool $online): array
    {
        if ($grant['revoked_at'] !== null || isset($this->revokedDevices[$grant['device_id']])) {
            return ['allowed' => false, 'reason' => 'device_revoked', 'require_reauth' => true];
        }

        $issued = $this->grants[$grant['device_id']] ?? null;
        if ($issued === null || $issued !== $grant || $now < $issued['issued_at']) {
            return ['allowed' => false, 'reason' => 'invalid_grant', 'require_reauth' => true];
        }

        $currentVersion = $this->currentPolicyVersion($grant['workspace_id']);
        if ($grant['policy_version'] !== $currentVersion) {
            return ['allowed' => false, 'reason' => 'policy_changed', 'require_reauth' => true];
        }

        if ($online) {
            return ['allowed' => true, 'reason' => 'ok_online', 'require_reauth' => false];
        }

        if (!$clockTrusted) {
            return ['allowed' => false, 'reason' => 'untrusted_clock', 'require_reauth' => true];
        }

        if ($grant['profile'] === self::PROFILE_COMPANY_ONLINE) {
            return ['allowed' => false, 'reason' => 'offline_disallowed_for_profile', 'require_reauth' => true];
        }

        if ($now >= $grant['offline_until']) {
            return ['allowed' => false, 'reason' => 'offline_expired', 'require_reauth' => true];
        }

        return ['allowed' => true, 'reason' => 'ok_offline', 'require_reauth' => false];
    }
}
