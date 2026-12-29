<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

it('rejects unauthenticated requests with RFC 9457 problem+json even when REMOTE_USER is spoofed', function (): void {
    $response = $this->withServerVariables(['REMOTE_USER' => 'spoofed-admin'])
        ->getJson('/api/vaulter-cloud/v1/office/workspaces');

    $response->assertStatus(401)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertHeader('X-Vaulter-Api-Version', '1')
        ->assertJsonPath('code', 'authentication_required')
        ->assertJsonPath('status', 401)
        ->assertJsonPath('retryable', 'after_reauth');

    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('Cache-Control'))->toContain('private')
        ->and($response->json('detail'))->toBeString()
        ->and($response->json('request_id'))->toBeString();
});

it('enforces explicit payload byte limits and returns RFC 9457 413 payload_too_large', function (): void {
    config()->set('vaulter-cloud.max_body_bytes', 1024);
    app()->forgetScopedInstances();

    $user = $this->makeUser(601, 'limit@vaulter.test', 'Limit User');
    $oversizedBody = json_encode(['name' => str_repeat('a', 2048)], JSON_THROW_ON_ERROR);

    $response = $this->actingAs($user)->call(
        method: 'POST',
        uri: '/api/vaulter-cloud/v1/office/workspaces/personal',
        server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_LENGTH' => (string) strlen($oversizedBody),
        ],
        content: $oversizedBody,
    );

    $response->assertStatus(413)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertHeader('X-Vaulter-Api-Version', '1')
        ->assertJsonPath('code', 'payload_too_large')
        ->assertJsonPath('meta.max_bytes', 1024);
});

it('enforces strict cross-tenant isolation across workspaces, devices, sync commands, changes, and merge plans', function (): void {
    $user = $this->makeUser(602, 'shared-subject@vaulter.test', 'Multi Tenant User');

    // Tenant Alpha creates workspace, device, sync command, and merge plan.
    $this->tenantResolver->tenant = 'tenant-alpha';
    $wsAlpha = (string) $this->actingAs($user)->postJson('/api/vaulter-cloud/v1/office/workspaces/personal')
        ->assertStatus(200)
        ->json('workspace.id');

    $devAlpha = (string) $this->actingAs($user)->postJson('/api/vaulter-cloud/v1/office/devices', [
        'workspace_id' => $wsAlpha,
        'name' => 'Alpha Device',
    ])->assertStatus(201)->json('id');

    $hAlpha = $this->deviceHeaders($devAlpha, 1);

    $revAlpha = (string) $this->actingAs($user)->withHeaders($hAlpha)->postJson('/api/vaulter-cloud/v1/sync/commands', [
        'operation_id' => 'op-alpha-secret',
        'command_type' => 'file.commit',
        'resource_id' => 'secret-alpha-doc',
        'generation' => 1,
        'payload' => ['classified' => true],
    ])->assertStatus(201)->json('result_revision');

    $planAlpha = (string) $this->actingAs($user)->withHeaders($hAlpha)->postJson('/api/vaulter-cloud/v1/sync/merge/preview', [
        'resource_id' => 'secret-alpha-doc',
        'base_revision' => 'rev_0',
        'local_revision' => 'rev_1',
        'expected_remote' => $revAlpha,
    ])->assertStatus(201)->json('plan_id');

    // Switch to Tenant Beta (even with the SAME Laravel user id!) and confirm total isolation.
    $this->tenantResolver->tenant = 'tenant-beta';
    app()->forgetScopedInstances();

    $this->actingAs($user)->getJson('/api/vaulter-cloud/v1/office/workspaces')
        ->assertStatus(200)
        ->assertJsonCount(0, 'workspaces');

    $this->actingAs($user)->getJson("/api/vaulter-cloud/v1/office/workspaces/{$wsAlpha}/capabilities")
        ->assertStatus(404);

    $this->actingAs($user)->postJson('/api/vaulter-cloud/v1/office/devices', [
        'workspace_id' => $wsAlpha,
        'name' => 'Cross Tenant Probe',
    ])->assertStatus(404);

    $this->actingAs($user)->deleteJson("/api/vaulter-cloud/v1/office/devices/{$devAlpha}")
        ->assertStatus(404);

    // Tenant Beta cannot use Alpha's device headers at all.
    $this->actingAs($user)->getJson('/api/vaulter-cloud/v1/sync/changes', $hAlpha)
        ->assertStatus(401)
        ->assertJsonPath('code', 'device_not_recognized');

    // Even with a valid Tenant Beta device, Beta cannot see Alpha's operations, changes, or merge plans.
    $wsBeta = (string) $this->actingAs($user)->postJson('/api/vaulter-cloud/v1/office/workspaces/personal')
        ->assertStatus(200)
        ->json('workspace.id');

    $devBeta = (string) $this->actingAs($user)->postJson('/api/vaulter-cloud/v1/office/devices', [
        'workspace_id' => $wsBeta,
        'name' => 'Beta Device',
    ])->assertStatus(201)->json('id');

    $hBeta = $this->deviceHeaders($devBeta, 1);

    $this->actingAs($user)->getJson('/api/vaulter-cloud/v1/sync/operations/op-alpha-secret', $hBeta)
        ->assertStatus(404);

    $this->actingAs($user)->getJson('/api/vaulter-cloud/v1/sync/changes', $hBeta)
        ->assertStatus(200)
        ->assertJsonCount(0, 'entries');

    $this->actingAs($user)->getJson("/api/vaulter-cloud/v1/sync/merge/plans/{$planAlpha}", $hBeta)
        ->assertStatus(404);

    // Cross-workspace spoofing with Beta device targeting Alpha workspace fails 403 workspace_mismatch.
    $this->actingAs($user)->postJson('/api/vaulter-cloud/v1/sync/commands', [
        'workspace_id' => $wsAlpha,
        'operation_id' => 'op-cross-ws',
        'command_type' => 'file.commit',
        'resource_id' => 'doc-x',
        'generation' => 1,
    ], $hBeta)->assertStatus(403)
        ->assertJsonPath('code', 'workspace_mismatch');
});

it('supports optional legacy /office/v1 and /sync/v1 route aliases when enabled', function (): void {
    config()->set('vaulter-cloud.legacy_aliases.enabled', true);
    require dirname(__DIR__, 2).'/routes/cloud.php';
    Route::getRoutes()->refreshNameLookups();
    Route::getRoutes()->refreshActionLookups();

    expect(Route::has('vaulter.cloud.legacy.office.workspaces.index'))->toBeTrue()
        ->and(Route::has('vaulter.cloud.legacy.sync.commands.submit'))->toBeTrue();

    $user = $this->makeUser(603, 'legacy@vaulter.test', 'Legacy Client');
    $this->actingAs($user)->getJson('/office/v1/workspaces')
        ->assertStatus(200)
        ->assertHeader('X-Vaulter-Api-Version', '1');
});
