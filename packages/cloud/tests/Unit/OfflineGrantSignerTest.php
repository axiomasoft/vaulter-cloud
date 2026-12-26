<?php

declare(strict_types=1);

use Vaulter\Cloud\Devices\OfflineGrantSigner;
use Vaulter\Cloud\Support\CanonicalDigest;

it('signs and verifies offline grants with HMAC-SHA256 and rejects tampered payloads', function (): void {
    $signer = app(OfflineGrantSigner::class);

    $signature = $signer->signGrant(
        grantId: 'grt_1',
        tenantId: 'tenant-alpha',
        deviceId: 'dev_1',
        workspaceId: 'ws_1',
        profile: 'company-offline',
        policyVersion: 2,
        issuedAtUnix: 1_700_000_000,
        expiresAtUnix: 1_700_086_400,
    );

    expect($signature)->toMatch('/^[0-9a-f]{64}$/')
        ->and($signer->verifyGrant($signature, 'grt_1', 'tenant-alpha', 'dev_1', 'ws_1', 'company-offline', 2, 1_700_000_000, 1_700_086_400))->toBeTrue()
        ->and($signer->verifyGrant($signature, 'grt_1', 'tenant-alpha', 'dev_1', 'ws_1', 'company-offline', 2, 1_700_000_000, 1_700_999_999))->toBeFalse()
        ->and($signer->verifyGrant($signature, 'grt_1', 'tenant-alpha', 'dev_1', 'ws_1', 'personal-cloud', 2, 1_700_000_000, 1_700_086_400))->toBeFalse()
        ->and($signer->verifyGrant($signature, 'grt_1', 'tenant-beta', 'dev_1', 'ws_1', 'company-offline', 2, 1_700_000_000, 1_700_086_400))->toBeFalse()
        ->and($signer->verifyGrant('', 'grt_1', 'tenant-alpha', 'dev_1', 'ws_1', 'company-offline', 2, 1_700_000_000, 1_700_086_400))->toBeFalse();
});

it('produces identical canonical SHA-256 digests regardless of associative key order', function (): void {
    $a = CanonicalDigest::sha256(['b' => 2, 'a' => ['y' => true, 'x' => [1, 2, 3]]]);
    $b = CanonicalDigest::sha256(['a' => ['x' => [1, 2, 3], 'y' => true], 'b' => 2]);
    $c = CanonicalDigest::sha256(['a' => ['x' => [3, 2, 1], 'y' => true], 'b' => 2]);

    expect($a)->toBe($b)
        ->and($a)->not->toBe($c)
        ->and($a)->toMatch('/^[0-9a-f]{64}$/');
});
