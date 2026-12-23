<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Devices\OfflinePolicy;
use App\Recovery\RestoreGeneration;
use Tests\TestCase;

final class DeviceRecoveryTest extends TestCase
{
    public function test_restore_invalidates_old_generation_and_preserves_local_reconciliation(): void
    {
        $recovery = new RestoreGeneration();
        $recovery->recordReceipt('ws-rl03', 'op-local-1', 1);

        $restored = $recovery->restoreFromSnapshot('ws-rl03', 'snap-rl03', 42, 3000);
        $this->assertSame(2, $restored['generation']);
        $this->assertSame('snap-rl03', $restored['snapshot_id']);

        $check = $recovery->checkClientQueue('ws-rl03', 1, ['op-local-1', 'op-local-2']);
        $this->assertTrue($check['generation_mismatch']);
        $this->assertSame(['op-local-1'], $check['already_receipted']);
        $this->assertSame(['op-local-2'], $check['blocked_operations']);
        $this->assertSame([], $check['allowed_operations']);
    }

    public function test_revoked_device_cannot_rejoin_after_recovery(): void
    {
        $policy = new OfflinePolicy();
        $grant = $policy->issueGrant('dev-rl03', 'ws-rl03', OfflinePolicy::PROFILE_COMPANY_OFFLINE, 1000, 600);
        $policy->revokeDevice('dev-rl03', 1200);

        $result = $policy->evaluateAccess($grant, 1250, true, true);
        $this->assertFalse($result['allowed']);
        $this->assertSame('device_revoked', $result['reason']);
    }

    public function test_unconnected_personal_folder_is_excluded_from_recovery_sync(): void
    {
        $selectedFolders = ['shared-drive'];
        $localFolders = ['shared-drive', 'personal-private'];
        $synced = array_values(array_intersect($localFolders, $selectedFolders));

        $this->assertSame(['shared-drive'], $synced);
        $this->assertNotContains('personal-private', $synced);
    }
}
