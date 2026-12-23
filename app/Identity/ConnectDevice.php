<?php

declare(strict_types=1);

namespace App\Identity;

final class ConnectDevice
{
    /** @var array<string, array<string, mixed>> */
    private array $authRequests = [];

    /** @var array<string, array<string, mixed>> */
    private array $accountsByKey = [];

    /** @var array<string, array<string, mixed>> */
    private array $devices = [];

    /** @var array<string, array<string, mixed>> */
    private array $connections = [];

    public function __construct(
        private readonly ProvisionWorkspace $provisioner,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function beginAuthorization(
        string $issuer,
        string $redirectUri,
        string $codeChallenge,
        string $state,
        int $now,
        int $ttlSeconds = 300,
    ): array {
        if ($issuer === '' || $redirectUri === '' || $codeChallenge === '' || $state === '') {
            throw new \InvalidArgumentException('authorization parameters must not be empty');
        }

        if (isset($this->authRequests[$state])) {
            throw new \RuntimeException('duplicate_state');
        }

        $record = [
            'issuer' => $issuer,
            'redirect_uri' => $redirectUri,
            'code_challenge' => $codeChallenge,
            'state' => $state,
            'expires_at' => $now + max(1, $ttlSeconds),
            'consumed' => false,
        ];
        $this->authRequests[$state] = $record;
        return $record;
    }

    /**
     * @return array{account: array<string, mixed>, workspace: array<string, mixed>, device: array<string, mixed>}
     */
    public function completeAuthorization(
        string $state,
        string $issuer,
        string $redirectUri,
        string $codeVerifier,
        string $subject,
        string $email,
        string $deviceName,
        int $now,
    ): array {
        $req = $this->authRequests[$state] ?? null;
        if ($req === null) {
            throw new \RuntimeException('unknown_state');
        }
        if ($req['consumed']) {
            throw new \RuntimeException('replayed_state');
        }
        if ($now >= $req['expires_at']) {
            throw new \RuntimeException('expired_state');
        }
        if ($req['issuer'] !== $issuer) {
            throw new \RuntimeException('issuer_mismatch');
        }
        if ($req['redirect_uri'] !== $redirectUri) {
            throw new \RuntimeException('redirect_uri_mismatch');
        }
        $expectedChallenge = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');
        if (!hash_equals($req['code_challenge'], $expectedChallenge)) {
            throw new \RuntimeException('pkce_mismatch');
        }

        $this->authRequests[$state]['consumed'] = true;

        $accountKey = json_encode([$issuer, $subject], JSON_THROW_ON_ERROR);
        if (!isset($this->accountsByKey[$accountKey])) {
            $this->accountsByKey[$accountKey] = [
                'id' => 'acc_'.substr(hash('sha256', $accountKey), 0, 16),
                'issuer' => $issuer,
                'subject' => $subject,
                'email' => $email,
            ];
        }
        $account = $this->accountsByKey[$accountKey];
        $workspace = $this->provisioner->ensurePersonalWorkspace($account);
        $device = $this->registerDevice($account['id'], $workspace['id'], $deviceName);

        return [
            'account' => $account,
            'workspace' => $workspace,
            'device' => $device,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function registerDevice(string $accountId, string $workspaceId, string $deviceName): array
    {
        $membership = $this->provisioner->membership($accountId, $workspaceId);
        if ($membership === null || $membership['state'] !== 'active') {
            throw new \RuntimeException('unauthorized_workspace');
        }

        $deviceId = 'dev_'.substr(hash('sha256', $accountId.':'.$workspaceId.':'.count($this->devices)), 0, 12);
        $device = [
            'id' => $deviceId,
            'account_id' => $accountId,
            'workspace_id' => $workspaceId,
            'name' => $deviceName,
            'token_generation' => 1,
            'revoked_at' => null,
        ];
        $this->devices[$deviceId] = $device;
        return $device;
    }

    /**
     * @return array<string, mixed>
     */
    public function revokeDevice(string $deviceId, string $accountId, int $now): array
    {
        $device = $this->devices[$deviceId] ?? null;
        if ($device === null || $device['account_id'] !== $accountId) {
            throw new \RuntimeException('device_not_found');
        }

        $this->devices[$deviceId]['revoked_at'] = gmdate('c', $now);
        $this->devices[$deviceId]['token_generation']++;

        foreach ($this->connections as $connId => $conn) {
            if ($conn['device_id'] === $deviceId) {
                $this->connections[$connId]['state'] = 'revoked';
                $this->connections[$connId]['revoked_at'] = gmdate('c', $now);
            }
        }

        return $this->devices[$deviceId];
    }

    /**
     * @return array<string, mixed>
     */
    public function capabilities(string $workspaceId, string $accountId): array
    {
        $membership = $this->provisioner->membership($accountId, $workspaceId);
        if ($membership === null || $membership['state'] !== 'active') {
            throw new \RuntimeException('unauthorized_workspace');
        }
        $ws = $this->provisioner->findWorkspace($workspaceId);
        if ($ws === null) {
            throw new \RuntimeException('workspace_not_found');
        }

        return [
            'workspace_id' => $workspaceId,
            'drives' => [$ws['drive_id']],
            'offline' => [
                'enabled' => true,
                'max_days' => 14,
            ],
            'protocol_versions' => ['v1'],
            'rights_version' => $membership['rights_version'],
        ];
    }
}
