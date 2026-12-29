<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Contracts;

use Packman\Attributes\Api;
use Vaulter\Cloud\Data\VerifiedCloudDevice;

#[Api(since: '1.0')]
interface MergePlanEngine
{
    /**
     * Create a persisted, signed, TTL-bounded merge plan bound to tenant, workspace, device, and actor.
     *
     * @param list<string>         $conflicts
     * @param array<string, mixed> $metadata
     * @return array{
     *     plan_id: string,
     *     workspace_id: string,
     *     device_id: string,
     *     actor_account_id: string,
     *     resource_id: string,
     *     profile_id: string,
     *     base_revision: string,
     *     local_revision: string,
     *     expected_remote: string,
     *     plan_digest: string,
     *     conflict_ids: list<string>,
     *     state: string,
     *     committed_revision: ?string,
     *     expires_at: string,
     *     created_at: string,
     * }
     */
    public function preview(
        VerifiedCloudDevice $device,
        string $resourceId,
        string $profileId,
        string $baseRevision,
        string $localRevision,
        string $expectedRemote,
        array $conflicts = [],
        array $metadata = [],
    ): array;

    /**
     * @return array{
     *     plan_id: string,
     *     workspace_id: string,
     *     device_id: string,
     *     actor_account_id: string,
     *     resource_id: string,
     *     profile_id: string,
     *     base_revision: string,
     *     local_revision: string,
     *     expected_remote: string,
     *     plan_digest: string,
     *     conflict_ids: list<string>,
     *     state: string,
     *     committed_revision: ?string,
     *     expires_at: string,
     *     created_at: string,
     * }|null
     */
    public function findPlan(VerifiedCloudDevice $device, string $planId): ?array;

    /**
     * Conditionally commit a persisted merge plan with actor/device binding, expiry, digest,
     * idempotency, generation fencing, and expected_remote (If-Match) checks.
     *
     * @param list<array{conflict_id: string, choice: string, content_digest?: ?string}> $decisions
     * @param array<string, mixed>                                                       $payload
     * @return array{
     *     plan_id: string,
     *     operation_id: string,
     *     workspace_id: string,
     *     resource_id: string,
     *     status: string,
     *     duplicate: bool,
     *     committed_revision: string,
     *     change_seq: ?int,
     *     generation: int,
     *     plan_digest: string,
     * }
     */
    public function commit(
        VerifiedCloudDevice $device,
        string $planId,
        string $operationId,
        string $planDigest,
        string $expectedRemote,
        array $decisions,
        ?int $clientGeneration = null,
        array $payload = [],
    ): array;
}
