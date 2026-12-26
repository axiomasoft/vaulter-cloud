<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Contracts;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
interface RecoveryCoordinator
{
    public function currentGeneration(string $tenantId, string $workspaceId): int;

    public function recordReceipt(
        string $tenantId,
        string $workspaceId,
        string $operationId,
        ?string $deviceId = null,
        ?int $generation = null,
    ): void;

    /**
     * Atomically advance the workspace sync generation after a snapshot restore.
     *
     * @return array{
     *     id: string,
     *     workspace_id: string,
     *     generation: int,
     *     reason: string,
     *     snapshot_id: string,
     *     last_receipt_seq: int,
     *     activated_at: string,
     * }
     */
    public function restoreFromSnapshot(
        string $tenantId,
        string $workspaceId,
        string $snapshotId,
        int $lastReceiptSeq = 0,
        string $reason = 'snapshot_restore',
    ): array;

    /**
     * @param list<string> $pendingOperationIds
     * @return array{
     *     workspace_id: string,
     *     generation_mismatch: bool,
     *     server_generation: int,
     *     must_reread_feed: bool,
     *     blocked_operations: list<string>,
     *     already_receipted: list<string>,
     *     allowed_operations: list<string>,
     * }
     */
    public function checkClientQueue(
        string $tenantId,
        string $workspaceId,
        int $clientGeneration,
        array $pendingOperationIds,
    ): array;

    public function isReplayBlocked(
        string $tenantId,
        string $workspaceId,
        int $clientGeneration,
        string $operationId,
    ): bool;

    /**
     * @return array{
     *     workspace_id: string,
     *     server_generation: int,
     *     active_generation: array{
     *         generation: int,
     *         reason: string,
     *         snapshot_id: ?string,
     *         last_receipt_seq: int,
     *         activated_at: string,
     *     },
     *     history_count: int,
     * }
     */
    public function status(string $tenantId, string $workspaceId): array;
}
