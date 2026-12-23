<?php

declare(strict_types=1);

namespace App\Recovery;

/**
 * Manages sync generations across snapshot restores and blocks replay of stale client queues (SY05).
 */
final class RestoreGeneration
{
    /** @var array<string, int> */
    private array $generations = [];

    /** @var array<string, list<array{generation: int, snapshot_id: string, last_receipt_seq: int, restored_at: int}>> */
    private array $history = [];

    /** @var array<string, array<string, int>> workspace => [operationId => generation] */
    private array $knownReceipts = [];

    public function currentGeneration(string $workspaceId): int
    {
        return $this->generations[$workspaceId] ?? 1;
    }

    public function recordReceipt(string $workspaceId, string $operationId, ?int $generation = null): void
    {
        $gen = $generation ?? $this->currentGeneration($workspaceId);
        $this->knownReceipts[$workspaceId][$operationId] = $gen;
    }

    /**
     * Restoring from a snapshot increments the sync generation so clients must reconcile
     * their pending queues and re-read the change feed instead of replaying old commands.
     *
     * @return array{workspace_id: string, generation: int, snapshot_id: string, last_receipt_seq: int, restored_at: int}
     */
    public function restoreFromSnapshot(
        string $workspaceId,
        string $snapshotId,
        int $lastReceiptSeq,
        int $now
    ): array {
        $next = $this->currentGeneration($workspaceId) + 1;
        $this->generations[$workspaceId] = $next;

        $entry = [
            'workspace_id' => $workspaceId,
            'generation' => $next,
            'snapshot_id' => $snapshotId,
            'last_receipt_seq' => $lastReceiptSeq,
            'restored_at' => $now,
        ];
        $this->history[$workspaceId][] = $entry;

        return $entry;
    }

    /**
     * @param list<string> $pendingOperationIds
     * @return array{
     *     generation_mismatch: bool,
     *     server_generation: int,
     *     must_reread_feed: bool,
     *     blocked_operations: list<string>,
     *     already_receipted: list<string>,
     *     allowed_operations: list<string>
     * }
     */
    public function checkClientQueue(
        string $workspaceId,
        int $clientGeneration,
        array $pendingOperationIds
    ): array {
        $serverGeneration = $this->currentGeneration($workspaceId);
        $mismatch = $clientGeneration !== $serverGeneration;
        $receipts = $this->knownReceipts[$workspaceId] ?? [];

        $blocked = [];
        $alreadyReceipted = [];
        $allowed = [];

        foreach ($pendingOperationIds as $opId) {
            if (array_key_exists($opId, $receipts)) {
                $alreadyReceipted[] = $opId;
                continue;
            }
            if ($mismatch) {
                $blocked[] = $opId;
                continue;
            }
            $allowed[] = $opId;
        }

        return [
            'generation_mismatch' => $mismatch,
            'server_generation' => $serverGeneration,
            'must_reread_feed' => $mismatch,
            'blocked_operations' => $blocked,
            'already_receipted' => $alreadyReceipted,
            'allowed_operations' => $allowed,
        ];
    }

    public function isReplayBlocked(string $workspaceId, int $clientGeneration, string $operationId): bool
    {
        $serverGeneration = $this->currentGeneration($workspaceId);
        if ($clientGeneration < $serverGeneration) {
            return true;
        }

        return isset($this->knownReceipts[$workspaceId][$operationId]);
    }
}
