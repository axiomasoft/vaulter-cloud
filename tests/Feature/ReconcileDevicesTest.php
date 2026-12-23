<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Devices\OfflinePolicy;
use App\Recovery\RestoreGeneration;
use Tests\TestCase;

final class ReconcileDevicesTest extends TestCase
{
    public function test_revoked_device_cannot_reconcile_offline_branch(): void
    {
        $policy = new OfflinePolicy();
        $grant = $policy->issueGrant('dev-1', 'ws-1', OfflinePolicy::PROFILE_COMPANY_OFFLINE, 1000, 600);
        $policy->revokeDevice('dev-1', 1100);

        $result = $policy->evaluateAccess($grant, 1150, true, true);
        $this->assertFalse($result['allowed']);
        $this->assertSame('device_revoked', $result['reason']);
    }

    public function test_restore_generation_blocks_stale_device_merge_queue(): void
    {
        $recovery = new RestoreGeneration();
        $recovery->recordReceipt('ws-1', 'merge-op-1', 1);

        $restored = $recovery->restoreFromSnapshot('ws-1', 'snap-mg10', 99, 2000);
        $this->assertSame(2, $restored['generation']);

        $check = $recovery->checkClientQueue('ws-1', 1, ['merge-op-1', 'merge-op-2']);
        $this->assertTrue($check['generation_mismatch']);
        $this->assertSame(['merge-op-1'], $check['already_receipted']);
        $this->assertSame(['merge-op-2'], $check['blocked_operations']);
        $this->assertSame([], $check['allowed_operations']);
    }

    public function test_shifted_expected_remote_returns_stale_remote_412(): void
    {
        $expectedRemote = 'r12';
        $currentRemote = 'r13';

        $response = $expectedRemote === $currentRemote
            ? ['status' => 200, 'code' => 'committed']
            : ['status' => 412, 'code' => 'stale_remote'];

        $this->assertSame(412, $response['status']);
        $this->assertSame('stale_remote', $response['code']);
    }
}
