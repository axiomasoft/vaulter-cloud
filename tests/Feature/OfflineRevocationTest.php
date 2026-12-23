<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Devices\OfflinePolicy;
use App\Recovery\RestoreGeneration;
use Tests\TestCase;

final class OfflineRevocationTest extends TestCase
{
    public function test_company_profiles_disable_persistent_local_copy_by_default(): void
    {
        $this->assertSame(true, OfflinePolicy::defaultPersistentLocalCopy(OfflinePolicy::PROFILE_LOCAL_ONLY));
        $this->assertSame(true, OfflinePolicy::defaultPersistentLocalCopy(OfflinePolicy::PROFILE_PERSONAL_CLOUD));
        $this->assertSame(false, OfflinePolicy::defaultPersistentLocalCopy(OfflinePolicy::PROFILE_COMPANY_ONLINE));
        $this->assertSame(false, OfflinePolicy::defaultPersistentLocalCopy(OfflinePolicy::PROFILE_COMPANY_OFFLINE));
    }

    public function test_offline_expiry_policy_change_and_untrusted_clock(): void
    {
        $policy = new OfflinePolicy();
        $grant = $policy->issueGrant('dev-1', 'ws-1', OfflinePolicy::PROFILE_COMPANY_OFFLINE, 1000, 600);

        $this->assertSame(1600, $grant['offline_until']);
        $this->assertSame(1, $grant['policy_version']);
        $this->assertSame(false, $grant['persistent_local_copy']);

        $ok = $policy->evaluateAccess($grant, 1200, true, false);
        $this->assertSame(true, $ok['allowed']);

        $untrusted = $policy->evaluateAccess($grant, 1200, false, false);
        $this->assertSame(false, $untrusted['allowed']);
        $this->assertSame('untrusted_clock', $untrusted['reason']);
        $this->assertSame(true, $untrusted['require_reauth']);

        $expired = $policy->evaluateAccess($grant, 1600, true, false);
        $this->assertSame(false, $expired['allowed']);
        $this->assertSame('offline_expired', $expired['reason']);

        $tampered = array_replace($grant, ['offline_until' => 9999]);
        $this->assertFalse($policy->evaluateAccess($tampered, 1601, true, false)['allowed']);
        $policy->bumpPolicyVersion('ws-1');
        $changed = $policy->evaluateAccess($grant, 1200, true, true);
        $this->assertSame(false, $changed['allowed']);
        $this->assertSame('policy_changed', $changed['reason']);
    }

    public function test_revoke_device_denies_access_immediately(): void
    {
        $policy = new OfflinePolicy();
        $grant = $policy->issueGrant('dev-2', 'ws-1', OfflinePolicy::PROFILE_PERSONAL_CLOUD, 1000, 600);
        $policy->revokeDevice('dev-2', 1100);

        $res = $policy->evaluateAccess($grant, 1101, true, true);
        $this->assertSame(false, $res['allowed']);
        $this->assertSame('device_revoked', $res['reason']);
    }

    public function test_restore_generation_blocks_stale_queue_and_replay(): void
    {
        $recovery = new RestoreGeneration();
        $recovery->recordReceipt('ws-1', 'op-1', 1);

        $restored = $recovery->restoreFromSnapshot('ws-1', 'snap-2026-12', 42, 2000);
        $this->assertSame(2, $restored['generation']);

        $check = $recovery->checkClientQueue('ws-1', 1, ['op-1', 'op-2']);
        $this->assertSame(true, $check['generation_mismatch']);
        $this->assertSame(true, $check['must_reread_feed']);
        $this->assertSame(['op-1'], $check['already_receipted']);
        $this->assertSame(['op-2'], $check['blocked_operations']);
        $this->assertSame([], $check['allowed_operations']);
        $this->assertSame(true, $recovery->isReplayBlocked('ws-1', 1, 'op-1'));
        $this->assertSame(true, $recovery->isReplayBlocked('ws-1', 1, 'op-2'));
    }
}
