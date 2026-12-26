<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Vaulter\Cloud\Contracts\DeviceRegistry;
use Vaulter\Cloud\Data\CloudProblem;

it('completes persisted OAuth PKCE S256 device enrollment, provisions a real Vaulter Drive, and blocks replay and expiry', function (): void {
    $user = $this->makeUser(101, 'alice@vaulter.test', 'Alice');
    $pkce = $this->makePkcePair();

    $auth = $this->actingAs($user)->postJson('/api/vaulter-cloud/v1/office/oauth/authorize', [
        'redirect_uri' => 'vaulter-office://oauth/callback',
        'code_challenge' => $pkce['challenge'],
        'code_challenge_method' => 'S256',
        'state' => 'state-pkce-1',
    ]);

    $auth->assertStatus(201)
        ->assertHeader('X-Vaulter-Api-Version', '1')
        ->assertJsonPath('state', 'state-pkce-1')
        ->assertJsonPath('code_challenge_method', 'S256');

    expect(DB::table('v_cloud_oauth_requests')->where('state', 'state-pkce-1')->exists())->toBeTrue();

    // Duplicate state rejected with 409 RFC 9457 problem.
    $this->actingAs($user)->postJson('/api/vaulter-cloud/v1/office/oauth/authorize', [
        'redirect_uri' => 'vaulter-office://oauth/callback',
        'code_challenge' => $pkce['challenge'],
        'state' => 'state-pkce-1',
    ])->assertStatus(409)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'duplicate_state');

    // Wrong verifier rejected with 401 pkce_mismatch.
    $this->postJson('/api/vaulter-cloud/v1/office/oauth/token', [
        'state' => 'state-pkce-1',
        'redirect_uri' => 'vaulter-office://oauth/callback',
        'code_verifier' => str_repeat('x', 64),
        'device_name' => 'Alice Laptop',
    ])->assertStatus(401)
        ->assertJsonPath('code', 'pkce_mismatch');

    // Valid PKCE exchange succeeds even without session cookie (desktop app callback) and binds to authorized account.
    $token = $this->postJson('/api/vaulter-cloud/v1/office/oauth/token', [
        'state' => 'state-pkce-1',
        'redirect_uri' => 'vaulter-office://oauth/callback',
        'code_verifier' => $pkce['verifier'],
        'device_name' => '  Рабочий ноутбук Алисы  ',
        'platform' => 'linux',
    ]);

    $token->assertStatus(201)
        ->assertJsonPath('account.email', 'alice@vaulter.test')
        ->assertJsonPath('workspace.kind', 'personal')
        ->assertJsonPath('device.name', 'Рабочий ноутбук Алисы')
        ->assertJsonPath('device.platform', 'linux')
        ->assertJsonPath('device.token_generation', 1)
        ->assertJsonPath('connection.state', 'active')
        ->assertJsonPath('offline_policy.profile', 'personal-cloud');

    $driveId = (string) $token->json('workspace.drive_id');
    expect($driveId)->not->toBe('')
        ->and(DB::table('v_drives')->where('id', $driveId)->exists())->toBeTrue()
        ->and(DB::table('v_nodes')->where('drive_id', $driveId)->whereNull('parent_id')->exists())->toBeTrue();

    // Replay of consumed state is rejected with 409 replayed_state.
    $this->postJson('/api/vaulter-cloud/v1/office/oauth/token', [
        'state' => 'state-pkce-1',
        'redirect_uri' => 'vaulter-office://oauth/callback',
        'code_verifier' => $pkce['verifier'],
        'device_name' => 'Second Attempt',
    ])->assertStatus(409)
        ->assertJsonPath('code', 'replayed_state');

    // Expired state is rejected with 410 expired_state.
    $pkce2 = $this->makePkcePair();
    $this->actingAs($user)->postJson('/api/vaulter-cloud/v1/office/oauth/authorize', [
        'redirect_uri' => 'vaulter-office://oauth/callback',
        'code_challenge' => $pkce2['challenge'],
        'state' => 'state-expiring',
        'ttl_seconds' => 30,
    ])->assertStatus(201);

    Carbon::setTestNow(Carbon::now()->addSeconds(35));
    try {
        $this->postJson('/api/vaulter-cloud/v1/office/oauth/token', [
            'state' => 'state-expiring',
            'redirect_uri' => 'vaulter-office://oauth/callback',
            'code_verifier' => $pkce2['verifier'],
            'device_name' => 'Late Laptop',
        ])->assertStatus(410)
            ->assertJsonPath('code', 'expired_state');
    } finally {
        Carbon::setTestNow();
    }
});

it('creates distinct accounts, workspaces, and drives for the same email across two OIDC issuers', function (): void {
    $registry = app(DeviceRegistry::class);
    $pkceA = $this->makePkcePair();
    $pkceB = $this->makePkcePair();

    $registry->beginAuthorization('tenant-alpha', null, 'https://issuer-a.test', 'vaulter-office://oauth/callback', $pkceA['challenge'], 'S256', 'st-issuer-a');
    $a = $registry->completeAuthorization(
        tenantId: 'tenant-alpha',
        state: 'st-issuer-a',
        redirectUri: 'vaulter-office://oauth/callback',
        codeVerifier: $pkceA['verifier'],
        deviceName: 'MacBook A',
        issuer: 'https://issuer-a.test',
        externalSubject: 'sub-shared',
        email: 'same@example.com',
        displayName: 'Same User',
    );

    $registry->beginAuthorization('tenant-alpha', null, 'https://issuer-b.test', 'vaulter-office://oauth/callback', $pkceB['challenge'], 'S256', 'st-issuer-b');
    $b = $registry->completeAuthorization(
        tenantId: 'tenant-alpha',
        state: 'st-issuer-b',
        redirectUri: 'vaulter-office://oauth/callback',
        codeVerifier: $pkceB['verifier'],
        deviceName: 'MacBook B',
        issuer: 'https://issuer-b.test',
        externalSubject: 'sub-shared',
        email: 'same@example.com',
        displayName: 'Same User',
    );

    expect($a['account']['id'])->not->toBe($b['account']['id'])
        ->and($a['workspace']['id'])->not->toBe($b['workspace']['id'])
        ->and($a['workspace']['drive_id'])->not->toBe($b['workspace']['drive_id'])
        ->and(DB::table('v_drives')->where('id', $a['workspace']['drive_id'])->exists())->toBeTrue()
        ->and(DB::table('v_drives')->where('id', $b['workspace']['drive_id'])->exists())->toBeTrue();
});

it('provisions personal workspaces idempotently, exposes capabilities with offline block, validates device names, and revokes atomically', function (): void {
    $user = $this->makeUser(102, 'bob@vaulter.test', 'Bob');

    $first = $this->actingAs($user)->postJson('/api/vaulter-cloud/v1/office/workspaces/personal', [
        'name' => 'Bob Personal',
    ])->assertStatus(200);

    $second = $this->actingAs($user)->postJson('/api/vaulter-cloud/v1/office/workspaces/personal')
        ->assertStatus(200);

    $workspaceId = (string) $first->json('workspace.id');
    expect($second->json('workspace.id'))->toBe($workspaceId)
        ->and($second->json('workspace.drive_id'))->toBe($first->json('workspace.drive_id'));

    $this->actingAs($user)->getJson('/api/vaulter-cloud/v1/office/workspaces')
        ->assertStatus(200)
        ->assertJsonCount(1, 'workspaces')
        ->assertJsonPath('workspaces.0.id', $workspaceId);

    $this->actingAs($user)->getJson("/api/vaulter-cloud/v1/office/workspaces/{$workspaceId}/capabilities")
        ->assertStatus(200)
        ->assertJsonPath('workspace_id', $workspaceId)
        ->assertJsonPath('protocol_versions.0', 'v1')
        ->assertJsonPath('offline.enabled', true)
        ->assertJsonPath('offline.profile', 'personal-cloud')
        ->assertJsonPath('offline.max_days', 14)
        ->assertJsonPath('offline.persistent_local_copy', true);

    // Whitespace-only and >255 mb_strlen device names are rejected.
    $this->actingAs($user)->postJson('/api/vaulter-cloud/v1/office/devices', [
        'workspace_id' => $workspaceId,
        'name' => '   ',
    ])->assertStatus(422);

    $this->actingAs($user)->postJson('/api/vaulter-cloud/v1/office/devices', [
        'workspace_id' => $workspaceId,
        'name' => str_repeat('Я', 256),
    ])->assertStatus(422);

    // Register two distinct devices and verify CSPRNG ids and atomic single-device revocation.
    $dev1 = $this->actingAs($user)->postJson('/api/vaulter-cloud/v1/office/devices', [
        'workspace_id' => $workspaceId,
        'name' => 'Desktop One',
        'platform' => 'macos',
    ])->assertStatus(201);

    $dev2 = $this->actingAs($user)->postJson('/api/vaulter-cloud/v1/office/devices', [
        'workspace_id' => $workspaceId,
        'name' => 'Laptop Two',
        'platform' => 'windows',
    ])->assertStatus(201);

    $dev1Id = (string) $dev1->json('id');
    $dev2Id = (string) $dev2->json('id');
    expect($dev1Id)->toStartWith('dev_')
        ->and($dev1Id)->not->toBe($dev2Id);

    $this->actingAs($user)->getJson('/api/vaulter-cloud/v1/office/devices')
        ->assertStatus(200)
        ->assertJsonCount(2, 'devices');

    $this->actingAs($user)->deleteJson("/api/vaulter-cloud/v1/office/devices/{$dev1Id}")
        ->assertStatus(200)
        ->assertJsonPath('id', $dev1Id)
        ->assertJsonPath('token_generation', 2);

    // Device 1's connections and offline grants are revoked atomically; Device 2 remains active.
    expect(DB::table('v_cloud_connections')->where('device_id', $dev1Id)->where('state', '!=', 'revoked')->count())->toBe(0)
        ->and(DB::table('v_cloud_offline_grants')->where('device_id', $dev1Id)->whereNull('revoked_at')->count())->toBe(0)
        ->and(DB::table('v_cloud_connections')->where('device_id', $dev2Id)->where('state', 'active')->count())->toBe(1)
        ->and(DB::table('v_cloud_offline_grants')->where('device_id', $dev2Id)->whereNull('revoked_at')->count())->toBe(1);

    // Revoked device cannot read offline policy (401 device_revoked), while active device can.
    $this->actingAs($user)->getJson("/api/vaulter-cloud/v1/office/devices/{$dev1Id}/offline-policy")
        ->assertStatus(401)
        ->assertJsonPath('code', 'device_revoked');

    $this->actingAs($user)->getJson("/api/vaulter-cloud/v1/office/devices/{$dev2Id}/offline-policy")
        ->assertStatus(200)
        ->assertJsonPath('device_id', $dev2Id);

    // Disallowed redirect URI rejected.
    $pkce = $this->makePkcePair();
    expect(fn (): mixed => app(DeviceRegistry::class)->beginAuthorization(
        'tenant-alpha',
        null,
        'https://id.vaulter.local',
        'https://evil.example/cb',
        $pkce['challenge'],
        'S256',
        'st-evil',
    ))->toThrow(CloudProblem::class);
});
