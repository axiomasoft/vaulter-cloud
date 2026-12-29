<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;

it('executes two-phase merge preview and conditional commit with If-Match, idempotency, and change feed emission', function (): void {
    $user = $this->makeUser(501, 'merge@vaulter.test', 'Merge Owner');
    $wsId = (string) $this->actingAs($user)->postJson('/api/vaulter-cloud/v1/office/workspaces/personal')
        ->assertStatus(200)
        ->json('workspace.id');

    $device1Id = (string) $this->actingAs($user)->postJson('/api/vaulter-cloud/v1/office/devices', [
        'workspace_id' => $wsId,
        'name' => 'Device One',
    ])->assertStatus(201)->json('id');

    $device2Id = (string) $this->actingAs($user)->postJson('/api/vaulter-cloud/v1/office/devices', [
        'workspace_id' => $wsId,
        'name' => 'Device Two',
    ])->assertStatus(201)->json('id');

    $h1 = $this->deviceHeaders($device1Id, 1);
    $h2 = $this->deviceHeaders($device2Id, 1);

    // Seed initial remote revision for doc-merge.
    $initial = $this->actingAs($user)->withHeaders($h1)->postJson('/api/vaulter-cloud/v1/sync/commands', [
        'operation_id' => 'op-seed-doc',
        'command_type' => 'document.update',
        'resource_id' => 'doc-merge',
        'generation' => 1,
        'payload' => ['content' => 'v1'],
    ])->assertStatus(201);

    $remoteRev = (string) $initial->json('result_revision');

    // Preview merge on device 1.
    $preview = $this->actingAs($user)->withHeaders($h1)->postJson('/api/vaulter-cloud/v1/sync/merge/preview', [
        'resource_id' => 'doc-merge',
        'profile_id' => 'snapshot',
        'base_revision' => 'rev_base_0',
        'local_revision' => 'rev_local_1',
        'expected_remote' => $remoteRev,
        'conflicts' => ['c-2', 'c-1'],
    ])->assertStatus(201)
        ->assertJsonPath('state', 'previewed')
        ->assertJsonPath('conflict_ids', ['c-1', 'c-2']);

    $planId = (string) $preview->json('plan_id');
    $planDigest = (string) $preview->json('plan_digest');

    // Device 1 can read its plan; Device 2 cannot (strict actor+device binding).
    $this->actingAs($user)->withHeaders($h1)->getJson("/api/vaulter-cloud/v1/sync/merge/plans/{$planId}")
        ->assertStatus(200)
        ->assertJsonPath('plan_id', $planId);

    $this->actingAs($user)->withHeaders($h2)->getJson("/api/vaulter-cloud/v1/sync/merge/plans/{$planId}")
        ->assertStatus(404)
        ->assertJsonPath('code', 'plan_not_found');

    // Missing If-Match and expected_remote returns 428 precondition_required.
    $this->actingAs($user)->withHeaders($h1)->postJson("/api/vaulter-cloud/v1/sync/merge/plans/{$planId}/commit", [
        'operation_id' => 'op-merge-missing-if-match',
        'plan_digest' => $planDigest,
        'decisions' => [
            ['conflict_id' => 'c-1', 'choice' => 'local'],
            ['conflict_id' => 'c-2', 'choice' => 'remote'],
        ],
    ])->assertStatus(428)
        ->assertJsonPath('code', 'precondition_required');

    // Incomplete decisions rejected with 422.
    $this->actingAs($user)->withHeaders($h1 + ['If-Match' => '"'.$remoteRev.'"'])
        ->postJson("/api/vaulter-cloud/v1/sync/merge/plans/{$planId}/commit", [
            'operation_id' => 'op-merge-incomplete',
            'plan_digest' => $planDigest,
            'decisions' => [
                ['conflict_id' => 'c-1', 'choice' => 'local'],
            ],
        ])->assertStatus(422)
        ->assertJsonPath('code', 'incomplete_decisions');

    // Tampered plan_digest rejected with 409 digest_mismatch.
    $this->actingAs($user)->withHeaders($h1 + ['If-Match' => '"'.$remoteRev.'"'])
        ->postJson("/api/vaulter-cloud/v1/sync/merge/plans/{$planId}/commit", [
            'operation_id' => 'op-merge-bad-digest',
            'plan_digest' => 'hmac-sha256:bad',
            'decisions' => [
                ['conflict_id' => 'c-1', 'choice' => 'local'],
                ['conflict_id' => 'c-2', 'choice' => 'remote'],
            ],
        ])->assertStatus(409)
        ->assertJsonPath('code', 'digest_mismatch');

    // Valid commit with X-Vaulter-If-Match succeeds and emits change feed entry!
    $commit = $this->actingAs($user)->withHeaders($h1 + ['X-Vaulter-If-Match' => '"'.$remoteRev.'"'])
        ->postJson("/api/vaulter-cloud/v1/sync/merge/plans/{$planId}/commit", [
            'operation_id' => 'op-merge-commit-1',
            'plan_digest' => $planDigest,
            'decisions' => [
                ['conflict_id' => 'c-1', 'choice' => 'local'],
                ['conflict_id' => 'c-2', 'choice' => 'manual', 'content_digest' => 'sha256:abcd'],
            ],
        ])->assertStatus(201)
        ->assertJsonPath('status', 'applied')
        ->assertJsonPath('duplicate', false);

    $committedRev = (string) $commit->json('committed_revision');
    expect($commit->headers->get('ETag'))->toBe('"'.$committedRev.'"');

    // Idempotent retry with SAME operation_id & decisions (even in different order) returns 200 duplicate.
    $this->actingAs($user)->withHeaders($h1 + ['If-Match' => '"'.$remoteRev.'"'])
        ->postJson("/api/vaulter-cloud/v1/sync/merge/plans/{$planId}/commit", [
            'operation_id' => 'op-merge-commit-1',
            'plan_digest' => $planDigest,
            'decisions' => [
                ['conflict_id' => 'c-2', 'choice' => 'manual', 'content_digest' => 'sha256:abcd'],
                ['conflict_id' => 'c-1', 'choice' => 'local'],
            ],
        ])->assertStatus(200)
        ->assertJsonPath('status', 'duplicate')
        ->assertJsonPath('committed_revision', $committedRev);

    // Reusing the consumed plan with a DIFFERENT operation_id returns 410 plan_consumed.
    $this->actingAs($user)->withHeaders($h1 + ['If-Match' => '"'.$remoteRev.'"'])
        ->postJson("/api/vaulter-cloud/v1/sync/merge/plans/{$planId}/commit", [
            'operation_id' => 'op-merge-commit-second',
            'plan_digest' => $planDigest,
            'decisions' => [
                ['conflict_id' => 'c-1', 'choice' => 'local'],
                ['conflict_id' => 'c-2', 'choice' => 'remote'],
            ],
        ])->assertStatus(410)
        ->assertJsonPath('code', 'plan_consumed');

    // Verify change feed contains the merge.commit entry.
    $changes = $this->actingAs($user)->withHeaders($h1)->getJson('/api/vaulter-cloud/v1/sync/changes?cursor=0')
        ->assertStatus(200)
        ->json('entries');

    expect($changes)->toHaveCount(2)
        ->and($changes[1]['change_type'])->toBe('merge.commit')
        ->and($changes[1]['revision'])->toBe($committedRev);
});

it('returns real 412 stale_remote when a concurrent device advances the remote revision before merge commit, and 410 plan_expired after TTL', function (): void {
    $user = $this->makeUser(502, 'race@vaulter.test', 'Race Owner');
    $wsId = (string) $this->actingAs($user)->postJson('/api/vaulter-cloud/v1/office/workspaces/personal')
        ->assertStatus(200)
        ->json('workspace.id');

    $dev1 = (string) $this->actingAs($user)->postJson('/api/vaulter-cloud/v1/office/devices', [
        'workspace_id' => $wsId,
        'name' => 'Dev 1',
    ])->assertStatus(201)->json('id');

    $dev2 = (string) $this->actingAs($user)->postJson('/api/vaulter-cloud/v1/office/devices', [
        'workspace_id' => $wsId,
        'name' => 'Dev 2',
    ])->assertStatus(201)->json('id');

    $h1 = $this->deviceHeaders($dev1, 1);
    $h2 = $this->deviceHeaders($dev2, 1);

    $r1 = (string) $this->actingAs($user)->withHeaders($h1)->postJson('/api/vaulter-cloud/v1/sync/commands', [
        'operation_id' => 'op-r1',
        'command_type' => 'document.update',
        'resource_id' => 'doc-race',
        'generation' => 1,
    ])->assertStatus(201)->json('result_revision');

    $plan = $this->actingAs($user)->withHeaders($h1)->postJson('/api/vaulter-cloud/v1/sync/merge/preview', [
        'resource_id' => 'doc-race',
        'base_revision' => 'rev_0',
        'local_revision' => 'rev_local',
        'expected_remote' => $r1,
    ])->assertStatus(201)->json();

    // Concurrent write by device 2 advances remote revision to r2.
    $this->actingAs($user)->withHeaders($h2 + ['If-Match' => '"'.$r1.'"'])
        ->postJson('/api/vaulter-cloud/v1/sync/commands', [
            'operation_id' => 'op-r2-concurrent',
            'command_type' => 'document.update',
            'resource_id' => 'doc-race',
            'generation' => 1,
        ])->assertStatus(201);

    // Device 1's merge commit MUST fail with 412 stale_remote!
    $this->actingAs($user)->withHeaders($h1 + ['If-Match' => '"'.$r1.'"'])
        ->postJson("/api/vaulter-cloud/v1/sync/merge/plans/{$plan['plan_id']}/commit", [
            'operation_id' => 'op-merge-stale',
            'plan_digest' => (string) $plan['plan_digest'],
            'decisions' => [],
        ])->assertStatus(412)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'stale_remote');

    // Expiry check: travel past merge plan TTL and confirm 410 plan_expired.
    Carbon::setTestNow(Carbon::now()->addSeconds(905));
    try {
        $this->actingAs($user)->withHeaders($h1 + ['If-Match' => '"'.$r1.'"'])
            ->postJson("/api/vaulter-cloud/v1/sync/merge/plans/{$plan['plan_id']}/commit", [
                'operation_id' => 'op-merge-expired',
                'plan_digest' => (string) $plan['plan_digest'],
                'decisions' => [],
            ])->assertStatus(410)
            ->assertJsonPath('code', 'plan_expired');
    } finally {
        Carbon::setTestNow();
    }
});
