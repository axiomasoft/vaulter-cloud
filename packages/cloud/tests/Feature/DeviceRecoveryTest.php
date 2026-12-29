<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Vaulter\Cloud\Support\CloudClock;
use Vaulter\Cloud\Support\CloudIds;

it('advances sync generation on snapshot restore, classifies pending queues via checkpoints, and blocks stale replay', function (): void {
    $owner = $this->makeUser(401, 'recovery@vaulter.test', 'Recovery Owner');
    $wsId = (string) $this->actingAs($owner)->postJson('/api/vaulter-cloud/v1/office/workspaces/personal')
        ->assertStatus(200)
        ->json('workspace.id');

    $deviceId = (string) $this->actingAs($owner)->postJson('/api/vaulter-cloud/v1/office/devices', [
        'workspace_id' => $wsId,
        'name' => 'Recovery Laptop',
    ])->assertStatus(201)->json('id');

    $headers = $this->deviceHeaders($deviceId, 1);

    // Record a real applied operation in generation 1.
    $this->actingAs($owner)->withHeaders($headers)->postJson('/api/vaulter-cloud/v1/sync/commands', [
        'operation_id' => 'op-committed-gen1',
        'command_type' => 'file.commit',
        'resource_id' => 'doc-1',
        'generation' => 1,
        'payload' => ['title' => 'Before Restore'],
    ])->assertStatus(201);

    // Restore from snapshot advances workspace generation from 1 -> 2.
    $this->actingAs($owner)->withHeaders($headers)->postJson('/api/vaulter-cloud/v1/sync/recovery/restore', [
        'snapshot_id' => 'snap-2026-12-26',
        'last_receipt_seq' => 42,
        'reason' => 'disaster_recovery_drill',
    ])->assertStatus(201)
        ->assertJsonPath('workspace_id', $wsId)
        ->assertJsonPath('generation', 2)
        ->assertJsonPath('snapshot_id', 'snap-2026-12-26')
        ->assertJsonPath('last_receipt_seq', 42);

    // Client still on generation 1 checks recovery status with pending queue.
    $this->actingAs($owner)->withHeaders($headers)
        ->getJson('/api/vaulter-cloud/v1/sync/recovery/status?client_generation=1&pending_operations=op-committed-gen1,op-unconfirmed-gen1')
        ->assertStatus(200)
        ->assertJsonPath('server_generation', 2)
        ->assertJsonPath('active_generation.snapshot_id', 'snap-2026-12-26')
        ->assertJsonPath('queue_check.generation_mismatch', true)
        ->assertJsonPath('queue_check.must_reread_feed', true)
        ->assertJsonPath('queue_check.already_receipted', ['op-committed-gen1'])
        ->assertJsonPath('queue_check.blocked_operations', ['op-unconfirmed-gen1'])
        ->assertJsonPath('queue_check.allowed_operations', []);

    // Attempting to replay stale generation-1 command is blocked with 409 generation_mismatch.
    $this->actingAs($owner)->withHeaders($headers)->postJson('/api/vaulter-cloud/v1/sync/commands', [
        'operation_id' => 'op-unconfirmed-gen1',
        'command_type' => 'file.commit',
        'resource_id' => 'doc-1',
        'generation' => 1,
    ])->assertStatus(409)
        ->assertJsonPath('code', 'generation_mismatch')
        ->assertJsonPath('meta.server_generation', 2)
        ->assertJsonPath('meta.must_reread_feed', true);

    // Attempting to pull delta changes with stale generation=1 is also fenced.
    $this->actingAs($owner)->withHeaders($headers)
        ->getJson('/api/vaulter-cloud/v1/sync/changes?cursor=0&generation=1')
        ->assertStatus(409)
        ->assertJsonPath('code', 'generation_mismatch');

    // Once client reconciles to generation 2, fresh writes succeed cleanly in generation 2.
    $this->actingAs($owner)->withHeaders($headers)->postJson('/api/vaulter-cloud/v1/sync/commands', [
        'operation_id' => 'op-gen2-fresh',
        'command_type' => 'file.commit',
        'resource_id' => 'doc-1',
        'generation' => 2,
        'payload' => ['title' => 'After Restore'],
    ])->assertStatus(201)
        ->assertJsonPath('generation', 2);

    // Workspace capabilities reflect the new active sync_generation = 2.
    $this->actingAs($owner)->getJson("/api/vaulter-cloud/v1/office/workspaces/{$wsId}/capabilities")
        ->assertStatus(200)
        ->assertJsonPath('sync_generation', 2);
});

it('forbids non-admin workspace editors from executing recovery restore', function (): void {
    $owner = $this->makeUser(402, 'owner2@vaulter.test', 'Owner');
    $editor = $this->makeUser(403, 'editor@vaulter.test', 'Editor');

    $wsId = (string) $this->actingAs($owner)->postJson('/api/vaulter-cloud/v1/office/workspaces/personal')
        ->assertStatus(200)
        ->json('workspace.id');

    $this->actingAs($editor)->getJson('/api/vaulter-cloud/v1/office/workspaces')->assertStatus(200);
    $editorAccount = DB::table('v_cloud_accounts')->where('email', 'editor@vaulter.test')->first();
    $nowDb = CloudClock::formatDb(CloudClock::now());

    DB::table('v_cloud_memberships')->insert([
        'id' => CloudIds::membership(),
        'tenant_id' => 'tenant-alpha',
        'workspace_id' => $wsId,
        'account_id' => (string) $editorAccount->id,
        'role' => 'editor',
        'state' => 'active',
        'created_at' => $nowDb,
        'updated_at' => $nowDb,
    ]);

    $editorDeviceId = (string) $this->actingAs($editor)->postJson('/api/vaulter-cloud/v1/office/devices', [
        'workspace_id' => $wsId,
        'name' => 'Editor Laptop',
    ])->assertStatus(201)->json('id');

    $this->actingAs($editor)->withHeaders($this->deviceHeaders($editorDeviceId, 1))
        ->postJson('/api/vaulter-cloud/v1/sync/recovery/restore', [
            'snapshot_id' => 'snap-unauthorized',
        ])->assertStatus(403)
        ->assertJsonPath('code', 'insufficient_workspace_role');
});
