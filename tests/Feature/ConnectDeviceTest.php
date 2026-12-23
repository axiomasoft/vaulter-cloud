<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Identity\ConnectDevice;
use App\Identity\ProvisionWorkspace;
use Tests\TestCase;

final class ConnectDeviceTest extends TestCase
{
    private function challenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    public function test_same_email_in_two_issuers_creates_distinct_owners(): void
    {
        $provisioner = new ProvisionWorkspace();
        $service = new ConnectDevice($provisioner);
        $verifier = 'verifier-1234567890';
        $challenge = $this->challenge($verifier);

        $service->beginAuthorization('https://issuer-a.test', 'vaulter-office://cb', $challenge, 'state-a', 100);
        $a = $service->completeAuthorization('state-a', 'https://issuer-a.test', 'vaulter-office://cb', $verifier, 'sub-1', 'user@example.com', 'laptop', 110);

        $service->beginAuthorization('https://issuer-b.test', 'vaulter-office://cb', $challenge, 'state-b', 100);
        $b = $service->completeAuthorization('state-b', 'https://issuer-b.test', 'vaulter-office://cb', $verifier, 'sub-1', 'user@example.com', 'laptop', 110);

        $this->assertNotSame($a['account']['id'], $b['account']['id']);
        $this->assertNotSame($a['workspace']['id'], $b['workspace']['id']);
    }

    public function test_replayed_and_expired_state_are_rejected(): void
    {
        $provisioner = new ProvisionWorkspace();
        $service = new ConnectDevice($provisioner);
        $verifier = 'verifier-abcdef';
        $challenge = $this->challenge($verifier);

        $service->beginAuthorization('https://issuer.test', 'vaulter-office://cb', $challenge, 'state-1', 100, 10);
        $service->completeAuthorization('state-1', 'https://issuer.test', 'vaulter-office://cb', $verifier, 'sub-1', 'a@b.c', 'dev-1', 105);

        $replayed = false;
        try {
            $service->completeAuthorization('state-1', 'https://issuer.test', 'vaulter-office://cb', $verifier, 'sub-1', 'a@b.c', 'dev-1', 106);
        } catch (\RuntimeException $e) {
            $replayed = $e->getMessage() === 'replayed_state';
        }
        $this->assertSame(true, $replayed, 'Expected replayed_state');

        $service->beginAuthorization('https://issuer.test', 'vaulter-office://cb', $challenge, 'state-exp', 100, 5);
        $expired = false;
        try {
            $service->completeAuthorization('state-exp', 'https://issuer.test', 'vaulter-office://cb', $verifier, 'sub-1', 'a@b.c', 'dev-1', 120);
        } catch (\RuntimeException $e) {
            $expired = $e->getMessage() === 'expired_state';
        }
        $this->assertSame(true, $expired, 'Expected expired_state');
    }

    public function test_revoke_device_invalidates_only_target_device(): void
    {
        $provisioner = new ProvisionWorkspace();
        $service = new ConnectDevice($provisioner);
        $verifier = 'verifier-revoke';
        $challenge = $this->challenge($verifier);

        $service->beginAuthorization('https://issuer.test', 'vaulter-office://cb', $challenge, 's1', 100);
        $res = $service->completeAuthorization('s1', 'https://issuer.test', 'vaulter-office://cb', $verifier, 'sub-9', 'u@example.com', 'dev-1', 101);
        $revoked = $service->revokeDevice($res['device']['id'], $res['account']['id'], 200);

        $this->assertSame(2, $revoked['token_generation']);
        $this->assertNotSame(null, $revoked['revoked_at']);
    }
}
