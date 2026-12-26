<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Recovery;

use Illuminate\Database\Connection;
use Override;
use stdClass;
use Vaulter\Cloud\Contracts\RecoveryCoordinator;
use Vaulter\Cloud\Data\CloudProblem;
use Vaulter\Cloud\Support\CloudClock;
use Vaulter\Cloud\Support\CloudIds;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Schema\SchemaHelpers;

/**
 * DB-backed sync generation coordinator across snapshot restores and receipt checkpoints.
 * Prevents stale client queues from replaying commands across restored generations.
 */
final readonly class RestoreGeneration implements RecoveryCoordinator
{
    public function __construct(
        private VaulterDatabase $database,
        private SchemaHelpers $schema,
    ) {}

    #[Override]
    public function currentGeneration(string $tenantId, string $workspaceId): int
    {
        $row = $this->database->connection()
            ->table($this->schema->table('cloud_sync_generations'))
            ->where('tenant_id', $tenantId)
            ->where('workspace_id', $workspaceId)
            ->where('active', true)
            ->orderByDesc('generation')
            ->first(['generation']);

        if (!$row instanceof stdClass) {
            return 1;
        }

        return self::intVal($row->generation ?? null, 1);
    }

    #[Override]
    public function recordReceipt(
        string $tenantId,
        string $workspaceId,
        string $operationId,
        ?string $deviceId = null,
        ?int $generation = null,
    ): void {
        if (trim($operationId) === '') {
            throw CloudProblem::unprocessable('invalid_operation_id', 'Operation identifier is required.');
        }

        $this->database->transaction(function (Connection $db) use ($tenantId, $workspaceId, $operationId, $deviceId, $generation): void {
            $gen = $generation ?? $this->currentGeneration($tenantId, $workspaceId);
            $table = $this->schema->table('cloud_receipt_checkpoints');

            $db->table($table)->insertOrIgnore([
                'id' => CloudIds::receipt(),
                'tenant_id' => $tenantId,
                'workspace_id' => $workspaceId,
                'generation' => $gen,
                'operation_id' => $operationId,
                'device_id' => $deviceId,
                'recorded_at' => CloudClock::formatDb(CloudClock::now()),
            ]);
        });
    }

    #[Override]
    public function restoreFromSnapshot(
        string $tenantId,
        string $workspaceId,
        string $snapshotId,
        int $lastReceiptSeq = 0,
        string $reason = 'snapshot_restore',
    ): array {
        $snapshotId = trim($snapshotId);
        if ($snapshotId === '') {
            throw CloudProblem::unprocessable('invalid_snapshot_id', 'Snapshot identifier is required for recovery restore.');
        }
        if ($lastReceiptSeq < 0) {
            throw CloudProblem::unprocessable('invalid_receipt_seq', 'last_receipt_seq must be non-negative.');
        }

        return $this->database->transaction(function (Connection $db) use ($tenantId, $workspaceId, $snapshotId, $lastReceiptSeq, $reason): array {
            $this->database->advisoryLock('vaulter:cloud:ws:'.$workspaceId);

            $workspace = $db->table($this->schema->table('cloud_workspaces'))
                ->where('tenant_id', $tenantId)
                ->where('id', $workspaceId)
                ->lockForUpdate()
                ->first(['id']);

            if (!$workspace instanceof stdClass) {
                throw CloudProblem::notFound('workspace_not_found', 'Workspace not found.');
            }

            $generationsTable = $this->schema->table('cloud_sync_generations');
            $latest = $db->table($generationsTable)
                ->where('tenant_id', $tenantId)
                ->where('workspace_id', $workspaceId)
                ->orderByDesc('generation')
                ->lockForUpdate()
                ->first(['generation']);

            $current = $latest instanceof stdClass ? self::intVal($latest->generation ?? null, 1) : 1;
            $next = $current + 1;
            $now = CloudClock::now();
            $generationId = CloudIds::generation();

            $db->table($generationsTable)
                ->where('tenant_id', $tenantId)
                ->where('workspace_id', $workspaceId)
                ->where('active', true)
                ->update(['active' => false]);

            $db->table($generationsTable)->insert([
                'id' => $generationId,
                'tenant_id' => $tenantId,
                'workspace_id' => $workspaceId,
                'generation' => $next,
                'reason' => trim($reason) !== '' ? trim($reason) : 'snapshot_restore',
                'snapshot_id' => $snapshotId,
                'last_receipt_seq' => $lastReceiptSeq,
                'active' => true,
                'activated_at' => CloudClock::formatDb($now),
            ]);

            return [
                'id' => $generationId,
                'workspace_id' => $workspaceId,
                'generation' => $next,
                'reason' => trim($reason) !== '' ? trim($reason) : 'snapshot_restore',
                'snapshot_id' => $snapshotId,
                'last_receipt_seq' => $lastReceiptSeq,
                'activated_at' => CloudClock::formatIso($now),
            ];
        });
    }

    #[Override]
    public function checkClientQueue(
        string $tenantId,
        string $workspaceId,
        int $clientGeneration,
        array $pendingOperationIds,
    ): array {
        $serverGeneration = $this->currentGeneration($tenantId, $workspaceId);
        $mismatch = $clientGeneration !== $serverGeneration;

        $knownReceipts = [];
        if ($pendingOperationIds !== []) {
            $rows = $this->database->connection()
                ->table($this->schema->table('cloud_receipt_checkpoints'))
                ->where('tenant_id', $tenantId)
                ->where('workspace_id', $workspaceId)
                ->whereIn('operation_id', $pendingOperationIds)
                ->get(['operation_id']);

            foreach ($rows as $row) {
                $opId = self::str($row->operation_id ?? null);
                if ($opId !== '') {
                    $knownReceipts[$opId] = true;
                }
            }
        }

        $blocked = [];
        $alreadyReceipted = [];
        $allowed = [];

        foreach ($pendingOperationIds as $opId) {
            if (isset($knownReceipts[$opId])) {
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
            'workspace_id' => $workspaceId,
            'generation_mismatch' => $mismatch,
            'server_generation' => $serverGeneration,
            'must_reread_feed' => $mismatch,
            'blocked_operations' => $blocked,
            'already_receipted' => $alreadyReceipted,
            'allowed_operations' => $allowed,
        ];
    }

    #[Override]
    public function isReplayBlocked(
        string $tenantId,
        string $workspaceId,
        int $clientGeneration,
        string $operationId,
    ): bool {
        $serverGeneration = $this->currentGeneration($tenantId, $workspaceId);
        if ($clientGeneration < $serverGeneration) {
            return true;
        }

        return $this->database->connection()
            ->table($this->schema->table('cloud_receipt_checkpoints'))
            ->where('tenant_id', $tenantId)
            ->where('workspace_id', $workspaceId)
            ->where('operation_id', $operationId)
            ->exists();
    }

    #[Override]
    public function status(string $tenantId, string $workspaceId): array
    {
        $db = $this->database->connection();
        $generationsTable = $this->schema->table('cloud_sync_generations');

        $active = $db->table($generationsTable)
            ->where('tenant_id', $tenantId)
            ->where('workspace_id', $workspaceId)
            ->where('active', true)
            ->orderByDesc('generation')
            ->first();

        $historyCount = $db->table($generationsTable)
            ->where('tenant_id', $tenantId)
            ->where('workspace_id', $workspaceId)
            ->count();

        if (!$active instanceof stdClass) {
            $now = CloudClock::formatIso(CloudClock::now());

            return [
                'workspace_id' => $workspaceId,
                'server_generation' => 1,
                'active_generation' => [
                    'generation' => 1,
                    'reason' => 'initial',
                    'snapshot_id' => null,
                    'last_receipt_seq' => 0,
                    'activated_at' => $now,
                ],
                'history_count' => $historyCount,
            ];
        }

        $generation = self::intVal($active->generation ?? null, 1);

        return [
            'workspace_id' => $workspaceId,
            'server_generation' => $generation,
            'active_generation' => [
                'generation' => $generation,
                'reason' => self::str($active->reason ?? null, 'initial'),
                'snapshot_id' => is_string($active->snapshot_id ?? null) ? $active->snapshot_id : null,
                'last_receipt_seq' => self::intVal($active->last_receipt_seq ?? null, 0),
                'activated_at' => CloudClock::formatIso(CloudClock::parse($active->activated_at ?? null)),
            ],
            'history_count' => $historyCount,
        ];
    }

    private static function str(mixed $value, string $default = ''): string
    {
        return is_string($value) ? $value : (is_int($value) ? (string) $value : $default);
    }

    private static function intVal(mixed $value, int $default = 0): int
    {
        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : $default);
    }
}
