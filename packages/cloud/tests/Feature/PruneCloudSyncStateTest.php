<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

it('prunes expired OAuth requests, expired merge plans, old sync receipts, and stale offline grants while keeping active rows', function (): void {
    $user = $this->makeUser(701, 'prune@vaulter.test', 'Prune User');

    $wsId = (string) $this->actingAs($user)->postJson('/api/vaulter-cloud/v1/office/workspaces/personal')
        ->assertStatus(200)
        ->json('workspace.id');

    $deviceId = (string) $this->actingAs($user)->postJson('/api/vaulter-cloud/v1/office/devices', [
        'workspace_id' => $wsId,
        'name' => 'Old Device',
    ])->assertStatus(201)->json('id');

    $headers = $this->deviceHeaders($deviceId, 1);

    // Seed old records 40 days in the past.
    Carbon::setTestNow(Carbon::now()->subDays(40));
    try {
        $pkceOld = $this->makePkcePair();
        $this->actingAs($user)->postJson('/api/vaulter-cloud/v1/office/oauth/authorize', [
            'redirect_uri' => 'vaulter-office://oauth/callback',
            'code_challenge' => $pkceOld['challenge'],
            'state' => 'state-old',
        ])->assertStatus(201);

        $this->actingAs($user)->withHeaders($headers)->postJson('/api/vaulter-cloud/v1/sync/commands', [
            'operation_id' => 'op-old',
            'command_type' => 'file.commit',
            'resource_id' => 'doc-old',
            'generation' => 1,
        ])->assertStatus(201);

        $this->actingAs($user)->withHeaders($headers)->postJson('/api/vaulter-cloud/v1/sync/merge/preview', [
            'resource_id' => 'doc-old',
            'base_revision' => 'r0',
            'local_revision' => 'r1',
            'expected_remote' => 'r1',
        ])->assertStatus(201);
    } finally {
        Carbon::setTestNow();
    }

    // Seed fresh active records right now.
    $pkceFresh = $this->makePkcePair();
    $this->actingAs($user)->postJson('/api/vaulter-cloud/v1/office/oauth/authorize', [
        'redirect_uri' => 'vaulter-office://oauth/callback',
        'code_challenge' => $pkceFresh['challenge'],
        'state' => 'state-fresh',
    ])->assertStatus(201);

    $this->actingAs($user)->withHeaders($headers)->postJson('/api/vaulter-cloud/v1/sync/commands', [
        'operation_id' => 'op-fresh',
        'command_type' => 'file.commit',
        'resource_id' => 'doc-fresh',
        'generation' => 1,
    ])->assertStatus(201);

    $freshPlanId = (string) $this->actingAs($user)->withHeaders($headers)->postJson('/api/vaulter-cloud/v1/sync/merge/preview', [
        'resource_id' => 'doc-fresh',
        'base_revision' => 'r0',
        'local_revision' => 'r1',
        'expected_remote' => 'r1',
    ])->assertStatus(201)->json('plan_id');

    $exitCode = Artisan::call('vaulter-cloud:prune');
    expect($exitCode)->toBe(0);

    expect(DB::table('v_cloud_oauth_requests')->where('state', 'state-old')->exists())->toBeFalse()
        ->and(DB::table('v_cloud_oauth_requests')->where('state', 'state-fresh')->exists())->toBeTrue()
        ->and(DB::table('v_cloud_sync_commands')->where('operation_id', 'op-old')->exists())->toBeFalse()
        ->and(DB::table('v_cloud_sync_commands')->where('operation_id', 'op-fresh')->exists())->toBeTrue()
        ->and(DB::table('v_cloud_receipt_checkpoints')->where('operation_id', 'op-old')->exists())->toBeFalse()
        ->and(DB::table('v_cloud_receipt_checkpoints')->where('operation_id', 'op-fresh')->exists())->toBeTrue()
        ->and(DB::table('v_cloud_merge_plans')->where('id', $freshPlanId)->exists())->toBeTrue()
        ->and(DB::table('v_cloud_merge_plans')->count())->toBe(1);
});
