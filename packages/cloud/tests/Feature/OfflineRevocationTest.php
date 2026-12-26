<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Vaulter\Cloud\Contracts\OfflinePolicyManager;
use Vaulter\Cloud\Data\OfflineProfile;
use Vaulter\Cloud\Devices\OfflinePolicy;
use Vaulter\Cloud\Support\CloudClock;
use Vaulter\Cloud\Support\CloudIds;

it('enforces strict offline profiles, rejects company_offline typo, and disables persistent local copy for company profiles', function (): void {
    expect(OfflinePolicy::defaultPersistentLocalCopy('local-only'))->toBeTrue()
        ->and(OfflinePolicy::defaultPersistentLocalCopy('personal-cloud'))->toBeTrue()
        ->and(OfflinePolicy::defaultPersistentLocalCopy('company-online'))->toBeFalse()
        ->and(OfflinePolicy::defaultPersistentLocalCopy('company-offline'))->toBeFalse();

    $owner = $this->makeUser(201, 'owner@vaulter.test', 'Owner');
    $ws = $this->actingAs($owner)->postJson('/api/vaulter-cloud/v1/office/workspaces/personal')
        ->assertStatus(200)
        ->json('workspace');

    $workspaceId = (string) $ws['id'];

    // Legacy typo "company_offline" MUST be rejected with 422 invalid_offline_profile.
    $this->actingAs($owner)->putJson("/api/vaulter-cloud/v1/office/workspaces/{$workspaceId}/offline-policy", [
        'profile' => 'company_offline',
    ])->assertStatus(422)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'invalid_offline_profile');

    // Canonical kebab-case "company-offline" succeeds and bumps policy_version.
    $this->actingAs($owner)->putJson("/api/vaulter-cloud/v1/office/workspaces/{$workspaceId}/offline-policy", [
        'profile' => 'company-offline',
    ])->assertStatus(200)
        ->assertJsonPath('profile', 'company-offline')
        ->assertJsonPath('policy_version', 2)
        ->assertJsonPath('persistent_local_copy', false);
});

it('evaluates HMAC-signed offline grants across expiry, untrusted clock, tampering, policy bump, and multi-workspace isolation', function (): void {
    $owner = $this->makeUser(202, 'multi@vaulter.test', 'Multi');
    $ws1 = $this->actingAs($owner)->postJson('/api/vaulter-cloud/v1/office/workspaces/personal')
        ->assertStatus(200)
        ->json('workspace');

    $ws1Id = (string) $ws1['id'];
    $accountId = (string) $ws1['owner_account_id'];

    // Create a second team workspace in the same tenant for the same owner to prove (device_id, workspace_id) keying!
    $ws2Id = CloudIds::workspace();
    $nowDb = CloudClock::formatDb(CloudClock::now());
    DB::table('v_cloud_workspaces')->insert([
        'id' => $ws2Id,
        'tenant_id' => 'tenant-alpha',
        'owner_account_id' => $accountId,
        'drive_id' => (string) $ws1['drive_id'],
        'kind' => 'team',
        'name' => 'Company Team Workspace',
        'rights_version' => 1,
        'policy_version' => 1,
        'offline_profile' => 'company-offline',
        'created_at' => $nowDb,
        'updated_at' => $nowDb,
    ]);
    DB::table('v_cloud_memberships')->insert([
        'id' => CloudIds::membership(),
        'tenant_id' => 'tenant-alpha',
        'workspace_id' => $ws2Id,
        'account_id' => $accountId,
        'role' => 'owner',
        'state' => 'active',
        'created_at' => $nowDb,
        'updated_at' => $nowDb,
    ]);

    $device = $this->actingAs($owner)->postJson('/api/vaulter-cloud/v1/office/devices', [
        'workspace_id' => $ws1Id,
        'name' => 'Shared Laptop',
    ])->assertStatus(201)->json();

    $deviceId = (string) $device['id'];
    $policy = app(OfflinePolicyManager::class);

    $grantWs1 = $policy->issueGrant('tenant-alpha', $deviceId, $ws1Id, OfflineProfile::PersonalCloud, 600);
    $grantWs2 = $policy->issueGrant('tenant-alpha', $deviceId, $ws2Id, OfflineProfile::CompanyOffline, 600);

    // Multi-workspace grants do NOT clobber each other!
    $now = CloudClock::now()->getTimestamp();
    expect($policy->evaluateAccess('tenant-alpha', $grantWs1, true, false, $now + 100)['allowed'])->toBeTrue()
        ->and($policy->evaluateAccess('tenant-alpha', $grantWs2, true, false, $now + 100)['allowed'])->toBeTrue();

    // Untrusted clock denies offline access and requires re-auth.
    $untrusted = $policy->evaluateAccess('tenant-alpha', $grantWs2, false, false, $now + 100);
    expect($untrusted['allowed'])->toBeFalse()
        ->and($untrusted['reason'])->toBe('untrusted_clock')
        ->and($untrusted['require_reauth'])->toBeTrue();

    // Expired lease denies offline access.
    $expired = $policy->evaluateAccess('tenant-alpha', $grantWs2, true, false, $grantWs2['offline_until'] + 1);
    expect($expired['allowed'])->toBeFalse()
        ->and($expired['reason'])->toBe('offline_expired');

    // Tampered lease fails HMAC signature check.
    $tampered = array_replace($grantWs2, ['offline_until' => $grantWs2['offline_until'] + 99_999]);
    $tamperedEval = $policy->evaluateAccess('tenant-alpha', $tampered, true, false, $now + 100);
    expect($tamperedEval['allowed'])->toBeFalse()
        ->and($tamperedEval['reason'])->toBe('invalid_grant_signature');

    // Policy update on ws2 bumps policy_version and invalidates grantWs2 immediately without affecting grantWs1!
    $this->actingAs($owner)->putJson("/api/vaulter-cloud/v1/office/workspaces/{$ws2Id}/offline-policy", [
        'profile' => 'company-online',
    ])->assertStatus(200)
        ->assertJsonPath('policy_version', 2);

    $afterPolicyChange = $policy->evaluateAccess('tenant-alpha', $grantWs2, true, true, $now + 100);
    expect($afterPolicyChange['allowed'])->toBeFalse()
        ->and($afterPolicyChange['reason'])->toBe('policy_changed')
        ->and($policy->evaluateAccess('tenant-alpha', $grantWs1, true, false, $now + 100)['allowed'])->toBeTrue();

    // Company-online profile disallows offline access even with fresh grant.
    $onlineOnlyGrant = $this->actingAs($owner)
        ->getJson("/api/vaulter-cloud/v1/office/devices/{$deviceId}/offline-policy?workspace_id={$ws2Id}")
        ->assertStatus(200)
        ->json();

    $offlineAttempt = $policy->evaluateAccess('tenant-alpha', $onlineOnlyGrant, true, false, $now);
    expect($offlineAttempt['allowed'])->toBeFalse()
        ->and($offlineAttempt['reason'])->toBe('offline_disallowed_for_profile');

    // Device revocation invalidates grants across ALL workspaces immediately.
    $this->actingAs($owner)->deleteJson("/api/vaulter-cloud/v1/office/devices/{$deviceId}")
        ->assertStatus(200);

    $revokedCheck = $policy->evaluateAccess('tenant-alpha', $grantWs1, true, true, $now + 100);
    expect($revokedCheck['allowed'])->toBeFalse()
        ->and($revokedCheck['reason'])->toBe('device_revoked');
});

it('forbids non-admin workspace members from modifying workspace offline policy', function (): void {
    $owner = $this->makeUser(203, 'admin@vaulter.test', 'Admin');
    $viewer = $this->makeUser(204, 'viewer@vaulter.test', 'Viewer');

    $wsId = (string) $this->actingAs($owner)->postJson('/api/vaulter-cloud/v1/office/workspaces/personal')
        ->assertStatus(200)
        ->json('workspace.id');

    // Trigger viewer account provisioning in DB.
    $this->actingAs($viewer)->getJson('/api/vaulter-cloud/v1/office/workspaces')->assertStatus(200);
    $viewerAccount = DB::table('v_cloud_accounts')->where('email', 'viewer@vaulter.test')->first();
    $nowDb = CloudClock::formatDb(CloudClock::now());

    DB::table('v_cloud_memberships')->insert([
        'id' => CloudIds::membership(),
        'tenant_id' => 'tenant-alpha',
        'workspace_id' => $wsId,
        'account_id' => (string) $viewerAccount->id,
        'role' => 'viewer',
        'state' => 'active',
        'created_at' => $nowDb,
        'updated_at' => $nowDb,
    ]);

    $this->actingAs($viewer)->putJson("/api/vaulter-cloud/v1/office/workspaces/{$wsId}/offline-policy", [
        'profile' => 'company-online',
    ])->assertStatus(403)
        ->assertJsonPath('code', 'insufficient_workspace_role');
});
