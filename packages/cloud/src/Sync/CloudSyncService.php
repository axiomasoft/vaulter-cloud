<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Sync;

use Illuminate\Database\Connection;
use Override;
use stdClass;
use Vaulter\Cloud\Configuration\CloudOptions;
use Vaulter\Cloud\Contracts\DeviceRegistry;
use Vaulter\Cloud\Contracts\RecoveryCoordinator;
use Vaulter\Cloud\Contracts\SyncCommandGateway;
use Vaulter\Cloud\Data\CloudProblem;
use Vaulter\Cloud\Data\VerifiedCloudDevice;
use Vaulter\Cloud\Support\CanonicalDigest;
use Vaulter\Cloud\Support\CloudClock;
use Vaulter\Cloud\Support\CloudIds;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Schema\SchemaHelpers;

/**
 * DB-backed Sync Plane gateway handling idempotent commands, SHA-256 payload digest checks,
 * expected_remote concurrency checks, generation fencing, and cursor-based delta change feeds.
 */
final readonly class CloudSyncService implements SyncCommandGateway
{
    /** @var list<string> */
    public const array ALLOWED_COMMAND_TYPES = [
        'folder.create',
        'file.commit',
        'node.rename',
        'node.move',
        'node.delete',
        'document.update',
    ];

    public function __construct(
        private VaulterDatabase $database,
        private SchemaHelpers $schema,
        private CloudOptions $options,
        private DeviceRegistry $devices,
        private RecoveryCoordinator $recovery,
    ) {}

    #[Override]
    public function submitCommand(
        VerifiedCloudDevice $device,
        string $operationId,
        string $commandType,
        string $resourceId,
        ?string $parentId,
        ?string $expectedRemote,
        int $clientGeneration,
        array $payload,
    ): array {
        $operationId = trim($operationId);
        $resourceId = trim($resourceId);
        if ($operationId === '' || mb_strlen($operationId) > 255) {
            throw CloudProblem::unprocessable('invalid_operation_id', 'operation_id must be 1 to 255 characters.');
        }
        if ($resourceId === '' || mb_strlen($resourceId) > 255) {
            throw CloudProblem::unprocessable('invalid_resource_id', 'resource_id must be 1 to 255 characters.');
        }
        if ($commandType === 'merge.commit') {
            throw CloudProblem::unprocessable('merge_plan_required', 'Merge commits must use /sync/merge/plans/{plan}/commit.');
        }
        if (!in_array($commandType, self::ALLOWED_COMMAND_TYPES, true)) {
            throw CloudProblem::unprocessable('unsupported_command_type', sprintf('Unsupported sync command_type "%s".', $commandType));
        }
        if ($clientGeneration < 1) {
            throw CloudProblem::unprocessable('invalid_generation', 'generation must be an integer >= 1.');
        }

        $fingerprint = CanonicalDigest::sha256([
            'command_type' => $commandType,
            'resource_id' => $resourceId,
            'parent_id' => $parentId,
            'expected_remote' => $expectedRemote,
            'payload' => $payload,
        ]);

        return $this->database->transaction(function (Connection $db) use (
            $device,
            $operationId,
            $commandType,
            $resourceId,
            $parentId,
            $expectedRemote,
            $clientGeneration,
            $payload,
            $fingerprint,
        ): array {
            $this->database->advisoryLock('vaulter:cloud:ws:'.$device->workspaceId);

            // TOCTOU guard: re-verify device revocation, token_generation, and active membership inside transaction.
            $this->devices->verifyDeviceToken(
                tenantId: $device->tenantId,
                accountId: $device->accountId,
                deviceId: $device->deviceId,
                tokenGeneration: $device->tokenGeneration,
            );

            $commandsTable = $this->schema->table('cloud_sync_commands');
            $changesTable = $this->schema->table('cloud_sync_changes');
            $checkpointsTable = $this->schema->table('cloud_receipt_checkpoints');

            $existing = $db->table($commandsTable)
                ->where('tenant_id', $device->tenantId)
                ->where('workspace_id', $device->workspaceId)
                ->where('operation_id', $operationId)
                ->lockForUpdate()
                ->first();

            if ($existing instanceof stdClass) {
                $existingFingerprint = self::str($existing->fingerprint ?? null);
                if (!hash_equals($existingFingerprint, $fingerprint)) {
                    throw CloudProblem::conflict(
                        code: 'idempotency_payload_mismatch',
                        detail: 'The operation_id was already used with a different command payload.',
                        meta: ['operation_id' => $operationId],
                    );
                }

                $receipt = self::decodeJsonArray($existing->receipt_json ?? null);

                return [
                    'operation_id' => $operationId,
                    'workspace_id' => $device->workspaceId,
                    'device_id' => self::str($existing->device_id ?? null),
                    'status' => 'duplicate',
                    'duplicate' => true,
                    'command_type' => self::str($existing->command_type ?? null),
                    'resource_id' => self::str($existing->resource_id ?? null),
                    'generation' => self::intVal($existing->generation ?? null, 1),
                    'result_revision' => self::str($existing->result_revision ?? null),
                    'change_seq' => isset($receipt['change_seq']) && is_numeric($receipt['change_seq']) ? (int) $receipt['change_seq'] : null,
                    'fingerprint' => $existingFingerprint,
                    'receipt' => $receipt,
                    'created_at' => CloudClock::formatIso(CloudClock::parse($existing->created_at ?? null)),
                ];
            }

            $serverGeneration = $this->recovery->currentGeneration($device->tenantId, $device->workspaceId);
            if ($clientGeneration !== $serverGeneration) {
                throw CloudProblem::conflict(
                    code: 'generation_mismatch',
                    detail: 'Client sync generation does not match the active server generation. Re-read the change feed before retrying.',
                    meta: [
                        'client_generation' => $clientGeneration,
                        'server_generation' => $serverGeneration,
                        'must_reread_feed' => true,
                    ],
                );
            }

            $latestChange = $db->table($changesTable)
                ->where('tenant_id', $device->tenantId)
                ->where('workspace_id', $device->workspaceId)
                ->where('generation', $serverGeneration)
                ->where('resource_id', $resourceId)
                ->orderByDesc('seq')
                ->first(['revision']);

            $currentRemote = $latestChange instanceof stdClass ? self::str($latestChange->revision ?? null) : null;
            if ($expectedRemote !== null && $expectedRemote !== $currentRemote) {
                throw CloudProblem::preconditionFailed(
                    code: 'stale_remote',
                    detail: 'The expected remote revision does not match the current server revision.',
                    meta: ['resource_id' => $resourceId],
                );
            }

            $now = CloudClock::now();
            $nowDb = CloudClock::formatDb($now);
            $resultRevision = CloudIds::revision();
            $payloadJson = json_encode($payload, JSON_THROW_ON_ERROR);

            $changeSeq = $db->table($changesTable)->insertGetId([
                'tenant_id' => $device->tenantId,
                'workspace_id' => $device->workspaceId,
                'generation' => $serverGeneration,
                'resource_id' => $resourceId,
                'parent_id' => $parentId,
                'change_type' => $commandType,
                'revision' => $resultRevision,
                'payload_json' => $payloadJson,
                'occurred_at' => $nowDb,
            ], 'seq');

            $receipt = [
                'operation_id' => $operationId,
                'command_type' => $commandType,
                'resource_id' => $resourceId,
                'parent_id' => $parentId,
                'generation' => $serverGeneration,
                'result_revision' => $resultRevision,
                'change_seq' => $changeSeq,
                'recorded_at' => CloudClock::formatIso($now),
            ];

            $db->table($commandsTable)->insert([
                'id' => CloudIds::command(),
                'tenant_id' => $device->tenantId,
                'workspace_id' => $device->workspaceId,
                'device_id' => $device->deviceId,
                'operation_id' => $operationId,
                'fingerprint' => $fingerprint,
                'command_type' => $commandType,
                'resource_id' => $resourceId,
                'expected_remote' => $expectedRemote,
                'generation' => $serverGeneration,
                'state' => 'applied',
                'result_revision' => $resultRevision,
                'receipt_json' => json_encode($receipt, JSON_THROW_ON_ERROR),
                'error_code' => null,
                'created_at' => $nowDb,
            ]);

            $db->table($checkpointsTable)->insertOrIgnore([
                'id' => CloudIds::receipt(),
                'tenant_id' => $device->tenantId,
                'workspace_id' => $device->workspaceId,
                'generation' => $serverGeneration,
                'operation_id' => $operationId,
                'device_id' => $device->deviceId,
                'recorded_at' => $nowDb,
            ]);

            return [
                'operation_id' => $operationId,
                'workspace_id' => $device->workspaceId,
                'device_id' => $device->deviceId,
                'status' => 'applied',
                'duplicate' => false,
                'command_type' => $commandType,
                'resource_id' => $resourceId,
                'generation' => $serverGeneration,
                'result_revision' => $resultRevision,
                'change_seq' => $changeSeq,
                'fingerprint' => $fingerprint,
                'receipt' => $receipt,
                'created_at' => CloudClock::formatIso($now),
            ];
        });
    }

    #[Override]
    public function findOperation(string $tenantId, string $workspaceId, string $operationId): ?array
    {
        $row = $this->database->connection()
            ->table($this->schema->table('cloud_sync_commands'))
            ->where('tenant_id', $tenantId)
            ->where('workspace_id', $workspaceId)
            ->where('operation_id', $operationId)
            ->first();

        if (!$row instanceof stdClass) {
            return null;
        }

        return [
            'operation_id' => self::str($row->operation_id ?? null),
            'workspace_id' => self::str($row->workspace_id ?? null),
            'device_id' => self::str($row->device_id ?? null),
            'status' => self::str($row->state ?? null, 'applied'),
            'command_type' => self::str($row->command_type ?? null),
            'resource_id' => self::str($row->resource_id ?? null),
            'generation' => self::intVal($row->generation ?? null, 1),
            'result_revision' => is_string($row->result_revision ?? null) ? $row->result_revision : null,
            'fingerprint' => self::str($row->fingerprint ?? null),
            'error_code' => is_string($row->error_code ?? null) ? $row->error_code : null,
            'receipt' => self::decodeJsonArray($row->receipt_json ?? null),
            'created_at' => CloudClock::formatIso(CloudClock::parse($row->created_at ?? null)),
        ];
    }

    #[Override]
    public function listChanges(
        VerifiedCloudDevice $device,
        int $cursor,
        int $limit,
        ?int $clientGeneration = null,
    ): array {
        if ($cursor < 0) {
            throw CloudProblem::badRequest('invalid_cursor', 'Change feed cursor must be a non-negative integer.');
        }

        $boundedLimit = max(1, min($limit, $this->options->maxChangeLimit));
        $serverGeneration = $this->recovery->currentGeneration($device->tenantId, $device->workspaceId);

        if ($clientGeneration !== null && $clientGeneration !== $serverGeneration) {
            throw CloudProblem::conflict(
                code: 'generation_mismatch',
                detail: 'Client generation is stale. Reset cursor and re-read from the active generation.',
                meta: [
                    'client_generation' => $clientGeneration,
                    'server_generation' => $serverGeneration,
                    'must_reread_feed' => true,
                ],
            );
        }

        $rows = $this->database->connection()
            ->table($this->schema->table('cloud_sync_changes'))
            ->where('tenant_id', $device->tenantId)
            ->where('workspace_id', $device->workspaceId)
            ->where('generation', $serverGeneration)
            ->where('seq', '>', $cursor)
            ->orderBy('seq')
            ->limit($boundedLimit + 1)
            ->get();

        // TOCTOU post-read check ensuring device and membership remain active before returning feed entries.
        $this->devices->verifyDeviceToken(
            tenantId: $device->tenantId,
            accountId: $device->accountId,
            deviceId: $device->deviceId,
            tokenGeneration: $device->tokenGeneration,
        );

        $entries = [];
        $hasMore = false;
        $nextCursor = $cursor;

        foreach ($rows as $row) {
            if (count($entries) >= $boundedLimit) {
                $hasMore = true;

                break;
            }
            $seq = self::intVal($row->seq ?? null, 0);
            $nextCursor = $seq;
            $entries[] = [
                'seq' => $seq,
                'resource_id' => self::str($row->resource_id ?? null),
                'parent_id' => is_string($row->parent_id ?? null) ? $row->parent_id : null,
                'change_type' => self::str($row->change_type ?? null),
                'revision' => self::str($row->revision ?? null),
                'payload' => self::decodeJsonArray($row->payload_json ?? null),
                'occurred_at' => CloudClock::formatIso(CloudClock::parse($row->occurred_at ?? null)),
            ];
        }

        return [
            'workspace_id' => $device->workspaceId,
            'generation' => $serverGeneration,
            'cursor' => $cursor,
            'next_cursor' => $nextCursor,
            'has_more' => $hasMore,
            'entries' => $entries,
        ];
    }

    /** @return array<string, mixed> */
    private static function decodeJsonArray(mixed $raw): array
    {
        if (is_array($raw)) {
            /** @var array<string, mixed> $raw */
            return $raw;
        }
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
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
