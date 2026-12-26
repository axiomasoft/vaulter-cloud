<?php

declare(strict_types=1);

it('executes idempotent sync commands, validates SHA-256 payload digests, enforces If-Match, and serves cursor delta change feeds', function (): void {
    $user = $this->makeUser(301, 'sync@vaulter.test', 'Sync User');
    $wsId = (string) $this->actingAs($user)->postJson('/api/vaulter-cloud/v1/office/workspaces/personal')
        ->assertStatus(200)
        ->json('workspace.id');

    $deviceId = (string) $this->actingAs($user)->postJson('/api/vaulter-cloud/v1/office/devices', [
        'workspace_id' => $wsId,
        'name' => 'Sync Client',
    ])->assertStatus(201)->json('id');

    $headers = $this->deviceHeaders($deviceId, 1);

    // 1. Submit initial folder.create command.
    $cmd1 = $this->actingAs($user)->withHeaders($headers)->postJson('/api/vaulter-cloud/v1/sync/commands', [
        'operation_id' => 'op-folder-1',
        'command_type' => 'folder.create',
        'resource_id' => 'node-folder-1',
        'generation' => 1,
        'payload' => ['name' => 'Reports', 'meta' => ['b' => 2, 'a' => 1]],
    ]);

    $cmd1->assertStatus(201)
        ->assertHeader('X-Vaulter-Api-Version', '1')
        ->assertJsonPath('status', 'applied')
        ->assertJsonPath('duplicate', false)
        ->assertJsonPath('generation', 1);

    $rev1 = (string) $cmd1->json('result_revision');
    expect($cmd1->headers->get('ETag'))->toBe('"'.$rev1.'"');

    // 2. Idempotent replay with identical payload (different associative key order!) returns 200 duplicate.
    $replay = $this->actingAs($user)->withHeaders($headers)->postJson('/api/vaulter-cloud/v1/sync/commands', [
        'operation_id' => 'op-folder-1',
        'command_type' => 'folder.create',
        'resource_id' => 'node-folder-1',
        'generation' => 1,
        'payload' => ['meta' => ['a' => 1, 'b' => 2], 'name' => 'Reports'],
    ]);

    $replay->assertStatus(200)
        ->assertJsonPath('status', 'duplicate')
        ->assertJsonPath('duplicate', true)
        ->assertJsonPath('result_revision', $rev1);

    // 3. Reusing operation_id with modified payload returns 409 idempotency_payload_mismatch.
    $this->actingAs($user)->withHeaders($headers)->postJson('/api/vaulter-cloud/v1/sync/commands', [
        'operation_id' => 'op-folder-1',
        'command_type' => 'folder.create',
        'resource_id' => 'node-folder-1',
        'generation' => 1,
        'payload' => ['name' => 'Tampered Reports'],
    ])->assertStatus(409)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'idempotency_payload_mismatch');

    // 4. Operation status lookup returns persisted receipt; unknown operation returns 404.
    $this->actingAs($user)->withHeaders($headers)->getJson('/api/vaulter-cloud/v1/sync/operations/op-folder-1')
        ->assertStatus(200)
        ->assertJsonPath('operation_id', 'op-folder-1')
        ->assertJsonPath('result_revision', $rev1);

    $this->actingAs($user)->withHeaders($headers)->getJson('/api/vaulter-cloud/v1/sync/operations/op-missing')
        ->assertStatus(404)
        ->assertJsonPath('code', 'operation_not_found');

    // 5. Conditional update with stale If-Match returns 412 stale_remote; matching X-Vaulter-If-Match succeeds.
    $this->actingAs($user)->postJson('/api/vaulter-cloud/v1/sync/commands', [
        'operation_id' => 'op-rename-stale',
        'command_type' => 'node.rename',
        'resource_id' => 'node-folder-1',
        'generation' => 1,
        'payload' => ['name' => 'Renamed'],
    ], $headers + ['If-Match' => '"rev_stale"'])->assertStatus(412)
        ->assertJsonPath('code', 'stale_remote');

    $this->actingAs($user)->postJson('/api/vaulter-cloud/v1/sync/commands', [
        'operation_id' => 'op-rename-ok',
        'command_type' => 'node.rename',
        'resource_id' => 'node-folder-1',
        'generation' => 1,
        'payload' => ['name' => 'Q4 Reports'],
    ], $headers + ['X-Vaulter-If-Match' => '"'.$rev1.'"'])->assertStatus(201);

    // 6. Add a third change to test cursor pagination cleanly.
    $this->actingAs($user)->postJson('/api/vaulter-cloud/v1/sync/commands', [
        'operation_id' => 'op-file-1',
        'command_type' => 'file.commit',
        'resource_id' => 'node-file-1',
        'parent_id' => 'node-folder-1',
        'generation' => 1,
        'payload' => ['name' => 'budget.xlsx', 'size' => 2048],
    ], $headers)->assertStatus(201);

    // 7. Delta change feed pagination with cursor & limit.
    $page1 = $this->actingAs($user)
        ->getJson('/api/vaulter-cloud/v1/sync/changes?cursor=0&limit=2&generation=1', $headers)
        ->assertStatus(200)
        ->assertJsonPath('generation', 1)
        ->assertJsonPath('has_more', true)
        ->assertJsonCount(2, 'entries');

    $nextCursor = (int) $page1->json('next_cursor');
    expect($nextCursor)->toBeGreaterThan(0);

    $this->actingAs($user)
        ->getJson("/api/vaulter-cloud/v1/sync/changes?cursor={$nextCursor}&limit=2&generation=1", $headers)
        ->assertStatus(200)
        ->assertJsonPath('has_more', false)
        ->assertJsonCount(1, 'entries')
        ->assertJsonPath('entries.0.resource_id', 'node-file-1')
        ->assertJsonPath('entries.0.parent_id', 'node-folder-1');

    // Invalid cursor returns 400 invalid_cursor.
    $this->actingAs($user)
        ->getJson('/api/vaulter-cloud/v1/sync/changes?cursor=-5', $headers)
        ->assertStatus(400)
        ->assertJsonPath('code', 'invalid_cursor');

    // merge.commit on /sync/commands is rejected with 422 merge_plan_required.
    $this->actingAs($user)->postJson('/api/vaulter-cloud/v1/sync/commands', [
        'operation_id' => 'op-direct-merge',
        'command_type' => 'merge.commit',
        'resource_id' => 'node-file-1',
        'generation' => 1,
    ], $headers)->assertStatus(422)
        ->assertJsonPath('code', 'merge_plan_required');

    // 8. Revoking device immediately blocks subsequent sync commands with 401 device_revoked.
    $this->actingAs($user)->deleteJson("/api/vaulter-cloud/v1/office/devices/{$deviceId}")
        ->assertStatus(200);

    $this->actingAs($user)->postJson('/api/vaulter-cloud/v1/sync/commands', [
        'operation_id' => 'op-after-revoke',
        'command_type' => 'file.commit',
        'resource_id' => 'node-file-2',
        'generation' => 1,
    ], $headers)->assertStatus(401)
        ->assertJsonPath('code', 'device_revoked');

    // Even trying the bumped token_generation still returns 401 device_revoked because revoked_at IS NOT NULL.
    $this->actingAs($user)
        ->getJson('/api/vaulter-cloud/v1/sync/changes', $this->deviceHeaders($deviceId, 2))
        ->assertStatus(401)
        ->assertJsonPath('code', 'device_revoked');
});
