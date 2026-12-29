<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Devices;

use Vaulter\Cloud\Configuration\CloudOptions;
use Vaulter\Cloud\Support\CanonicalDigest;

/**
 * Signs and verifies offline policy grants and merge plan digests using HMAC-SHA256.
 */
final readonly class OfflineGrantSigner
{
    public function __construct(private CloudOptions $options) {}

    public function signGrant(
        string $grantId,
        string $tenantId,
        string $deviceId,
        string $workspaceId,
        string $profile,
        int $policyVersion,
        int $issuedAtUnix,
        int $expiresAtUnix,
    ): string {
        $payload = CanonicalDigest::encode([
            'v' => 1,
            'id' => $grantId,
            'tenant_id' => $tenantId,
            'device_id' => $deviceId,
            'workspace_id' => $workspaceId,
            'profile' => $profile,
            'policy_version' => $policyVersion,
            'issued_at' => $issuedAtUnix,
            'expires_at' => $expiresAtUnix,
        ]);

        return hash_hmac('sha256', $payload, $this->options->requireSigningSecret());
    }

    public function verifyGrant(
        string $signature,
        string $grantId,
        string $tenantId,
        string $deviceId,
        string $workspaceId,
        string $profile,
        int $policyVersion,
        int $issuedAtUnix,
        int $expiresAtUnix,
    ): bool {
        if ($signature === '') {
            return false;
        }

        $expected = $this->signGrant(
            grantId: $grantId,
            tenantId: $tenantId,
            deviceId: $deviceId,
            workspaceId: $workspaceId,
            profile: $profile,
            policyVersion: $policyVersion,
            issuedAtUnix: $issuedAtUnix,
            expiresAtUnix: $expiresAtUnix,
        );

        return hash_equals($expected, $signature);
    }

    /**
     * @param array<string, mixed> $planPayload
     */
    public function signMergePlan(array $planPayload): string
    {
        $encoded = CanonicalDigest::encode($planPayload);

        return 'hmac-sha256:'.hash_hmac('sha256', $encoded, $this->options->requireSigningSecret());
    }
}
