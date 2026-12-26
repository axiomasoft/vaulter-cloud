<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Sync;

use Illuminate\Database\Connection;
use Override;
use stdClass;
use Vaulter\Cloud\Configuration\CloudOptions;
use Vaulter\Cloud\Contracts\DeviceRegistry;
use Vaulter\Cloud\Contracts\MergePlanEngine;
use Vaulter\Cloud\Contracts\RecoveryCoordinator;
use Vaulter\Cloud\Data\CloudProblem;
use Vaulter\Cloud\Data\VerifiedCloudDevice;
use Vaulter\Cloud\Devices\OfflineGrantSigner;
use Vaulter\Cloud\Support\CanonicalDigest;
use Vaulter\Cloud\Support\CloudClock;
use Vaulter\Cloud\Support\CloudIds;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Schema\SchemaHelpers;

/**
 * DB-backed two-phase merge preview and conditional commit service.
 * Plans are HMAC-signed, TTL-bounded, and strictly bound to (tenant, workspace, device, actor).
 */
final readonly class CloudMergeService implements MergePlanEngine
{
    public function __construct(
        private VaulterDatabase $database,
        private SchemaHelpers $schema,
        private CloudOptions $options,
        private OfflineGrantSigner $signer,
        private DeviceRegistry $devices,
        private RecoveryCoordinator $recovery,
    ) {}

    #[Override]
    public function preview(
        VerifiedCloudDevice $device,
        string $resourceId,
        string $profileId,
        string $baseRevision,
        string $localRevision,
        string $expectedRemote,
        array $conflicts = [],
        array $metadata = [],
    ): array {
        $resourceId = trim($resourceId);
        $profileId = trim($profileId) !== '' ? trim($profileId) : 'snapshot';
        $baseRevision = trim($baseRevision);
        $localRevision = trim($localRevision);
        $expectedRemote = trim($expectedRemote);

        if ($resourceId === '' || $baseRevision === '' || $localRevision === '' || $expectedRemote === '') {
            throw CloudProblem::unprocessable(
                code: 'invalid_merge_preview',
                detail: 'resource_id, base_revision, local_revision, and expected_remote are required.',
            );
        }

        $conflictIds = array_values(array_unique(array_filter(
            array_map(trim(...), $conflicts),
            static fn (string $id): bool => $id !== '',
        )));
        sort($conflictIds);

        return $this->database->transaction(function (Connection $db) use (
            $device,
            $resourceId,
            $profileId,
            $baseRevision,
            $localRevision,
            $expectedRemote,
            $conflictIds,
            $metadata,
        ): array {
            $this->devices->verifyDeviceToken(
                tenantId: $device->tenantId,
                accountId: $device->accountId,
                deviceId: $device->deviceId,
                tokenGeneration: $device->tokenGeneration,
            );

            $now = CloudClock::now();
            $expiresAt = $now->addSeconds($this->options->mergePlanTtlSeconds);
            $planId = CloudIds::mergePlan();

            $planPayload = [
                'plan_id' => $planId,
                'tenant_id' => $device->tenantId,
                'workspace_id' => $device->workspaceId,
                'device_id' => $device->deviceId,
                'actor_account_id' => $device->accountId,
                'resource_id' => $resourceId,
                'profile_id' => $profileId,
                'base_revision' => $baseRevision,
                'local_revision' => $localRevision,
                'expected_remote' => $expectedRemote,
                'conflict_ids' => $conflictIds,
                'metadata' => $metadata,
            ];

            $planDigest = $this->signer->signMergePlan($planPayload);

            $db->table($this->schema->table('cloud_merge_plans'))->insert([
                'id' => $planId,
                'tenant_id' => $device->tenantId,
                'workspace_id' => $device->workspaceId,
                'device_id' => $device->deviceId,
                'actor_account_id' => $device->accountId,
                'resource_id' => $resourceId,
                'profile_id' => $profileId,
                'base_revision' => $baseRevision,
                'expected_remote' => $expectedRemote,
                'plan_digest' => $planDigest,
                'plan_json' => json_encode($planPayload, JSON_THROW_ON_ERROR),
                'state' => 'previewed',
                'committed_revision' => null,
                'expires_at' => CloudClock::formatDb($expiresAt),
                'created_at' => CloudClock::formatDb($now),
            ]);

            return [
                'plan_id' => $planId,
                'workspace_id' => $device->workspaceId,
                'device_id' => $device->deviceId,
                'actor_account_id' => $device->accountId,
                'resource_id' => $resourceId,
                'profile_id' => $profileId,
                'base_revision' => $baseRevision,
                'local_revision' => $localRevision,
                'expected_remote' => $expectedRemote,
                'plan_digest' => $planDigest,
                'conflict_ids' => $conflictIds,
                'state' => 'previewed',
                'committed_revision' => null,
                'expires_at' => CloudClock::formatIso($expiresAt),
                'created_at' => CloudClock::formatIso($now),
            ];
        });
    }

    #[Override]
    public function findPlan(VerifiedCloudDevice $device, string $planId): ?array
    {
        $row = $this->database->connection()
            ->table($this->schema->table('cloud_merge_plans'))
            ->where('id', $planId)
            ->where('tenant_id', $device->tenantId)
            ->where('workspace_id', $device->workspaceId)
            ->where('device_id', $device->deviceId)
            ->where('actor_account_id', $device->accountId)
            ->first();

        if (!$row instanceof stdClass) {
            return null;
        }

        // Post-read TOCTOU check before returning sensitive merge plan metadata.
        $this->devices->verifyDeviceToken(
            tenantId: $device->tenantId,
            accountId: $device->accountId,
            deviceId: $device->deviceId,
            tokenGeneration: $device->tokenGeneration,
        );

        $planJson = self::decodeJsonArray($row->plan_json ?? null);
        $expiresAt = CloudClock::parse($row->expires_at ?? null);
        $state = self::str($row->state ?? null, 'previewed');
        if ($state === 'previewed' && CloudClock::now()->greaterThanOrEqualTo($expiresAt)) {
            $state = 'expired';
        }

        return [
            'plan_id' => self::str($row->id ?? null),
            'workspace_id' => self::str($row->workspace_id ?? null),
            'device_id' => self::str($row->device_id ?? null),
            'actor_account_id' => self::str($row->actor_account_id ?? null),
            'resource_id' => self::str($row->resource_id ?? null),
            'profile_id' => self::str($row->profile_id ?? null, 'snapshot'),
            'base_revision' => self::str($row->base_revision ?? null),
            'local_revision' => self::str($planJson['local_revision'] ?? null),
            'expected_remote' => self::str($row->expected_remote ?? null),
            'plan_digest' => self::str($row->plan_digest ?? null),
            'conflict_ids' => self::stringList($planJson['conflict_ids'] ?? null),
            'state' => $state,
            'committed_revision' => is_string($row->committed_revision ?? null) ? $row->committed_revision : null,
            'expires_at' => CloudClock::formatIso($expiresAt),
            'created_at' => CloudClock::formatIso(CloudClock::parse($row->created_at ?? null)),
        ];
    }

    #[Override]
    public function commit(
        VerifiedCloudDevice $device,
        string $planId,
        string $operationId,
        string $planDigest,
        string $expectedRemote,
        array $decisions,
        ?int $clientGeneration = null,
        array $payload = [],
    ): array {
        $operationId = trim($operationId);
        if ($operationId === '' || mb_strlen($operationId) > 255) {
            throw CloudProblem::unprocessable('invalid_operation_id', 'operation_id must be 1 to 255 characters.');
        }

        $fingerprint = CanonicalDigest::sha256([
            'plan_id' => $planId,
            'plan_digest' => $planDigest,
            'expected_remote' => $expectedRemote,
            'decisions' => self::normalizeDecisions($decisions),
            'payload' => $payload,
        ]);

        return $this->database->transaction(function (Connection $db) use (
            $device,
            $planId,
            $operationId,
            $planDigest,
            $expectedRemote,
            $decisions,
            $clientGeneration,
            $payload,
            $fingerprint,
        ): array {
            $this->database->advisoryLock('vaulter:cloud:ws:'.$device->workspaceId);

            // Re-verify device & membership inside the writing transaction.
            $this->devices->verifyDeviceToken(
                tenantId: $device->tenantId,
                accountId: $device->accountId,
                deviceId: $device->deviceId,
                tokenGeneration: $device->tokenGeneration,
            );

            $plansTable = $this->schema->table('cloud_merge_plans');
            $commandsTable = $this->schema->table('cloud_sync_commands');
            $changesTable = $this->schema->table('cloud_sync_changes');
            $checkpointsTable = $this->schema->table('cloud_receipt_checkpoints');

            $plan = $db->table($plansTable)
                ->where('id', $planId)
                ->where('tenant_id', $device->tenantId)
                ->where('workspace_id', $device->workspaceId)
                ->lockForUpdate()
                ->first();

            if (!$plan instanceof stdClass
                || self::str($plan->device_id ?? null) !== $device->deviceId
                || self::str($plan->actor_account_id ?? null) !== $device->accountId) {
                throw CloudProblem::notFound('plan_not_found', 'Merge plan not found for this actor and device.');
            }

            // Check prior idempotent receipt BEFORE checking plan_consumed so safe retries return 200 duplicate.
            $existingCommand = $db->table($commandsTable)
                ->where('tenant_id', $device->tenantId)
                ->where('workspace_id', $device->workspaceId)
                ->where('operation_id', $operationId)
                ->lockForUpdate()
                ->first();

            if ($existingCommand instanceof stdClass) {
                $existingFingerprint = self::str($existingCommand->fingerprint ?? null);
                if (!hash_equals($existingFingerprint, $fingerprint)) {
                    throw CloudProblem::conflict(
                        code: 'idempotency_payload_mismatch',
                        detail: 'The operation_id was already used with different merge commit arguments.',
                        meta: ['operation_id' => $operationId],
                    );
                }

                $receipt = self::decodeJsonArray($existingCommand->receipt_json ?? null);

                return [
                    'plan_id' => $planId,
                    'operation_id' => $operationId,
                    'workspace_id' => $device->workspaceId,
                    'resource_id' => self::str($plan->resource_id ?? null),
                    'status' => 'duplicate',
                    'duplicate' => true,
                    'committed_revision' => self::str($existingCommand->result_revision ?? null),
                    'change_seq' => isset($receipt['change_seq']) && is_numeric($receipt['change_seq']) ? (int) $receipt['change_seq'] : null,
                    'generation' => self::intVal($existingCommand->generation ?? null, 1),
                    'plan_digest' => self::str($plan->plan_digest ?? null),
                ];
            }

            $storedDigest = self::str($plan->plan_digest ?? null);
            if (!hash_equals($storedDigest, $planDigest)) {
                throw CloudProblem::conflict('digest_mismatch', 'Submitted plan_digest does not match the stored merge plan.');
            }

            $planJson = self::decodeJsonArray($plan->plan_json ?? null);
            self::validateDecisions(self::stringList($planJson['conflict_ids'] ?? null), $decisions);

            $state = self::str($plan->state ?? null);
            if ($state === 'committed') {
                throw CloudProblem::gone('plan_consumed', 'Merge plan has already been committed.');
            }

            $now = CloudClock::now();
            $expiresAt = CloudClock::parse($plan->expires_at ?? null);
            if ($state === 'expired' || $now->greaterThanOrEqualTo($expiresAt)) {
                $db->table($plansTable)
                    ->where('id', $planId)
                    ->where('tenant_id', $device->tenantId)
                    ->update(['state' => 'expired']);

                throw CloudProblem::gone('plan_expired', 'Merge plan has expired; generate a fresh preview.');
            }

            $serverGeneration = $this->recovery->currentGeneration($device->tenantId, $device->workspaceId);
            if ($clientGeneration !== null && $clientGeneration !== $serverGeneration) {
                throw CloudProblem::conflict(
                    code: 'generation_mismatch',
                    detail: 'Client sync generation does not match the active server generation.',
                    meta: [
                        'client_generation' => $clientGeneration,
                        'server_generation' => $serverGeneration,
                        'must_reread_feed' => true,
                    ],
                );
            }

            $resourceId = self::str($plan->resource_id ?? null);
            $planExpectedRemote = self::str($plan->expected_remote ?? null);

            $latestChange = $db->table($changesTable)
                ->where('tenant_id', $device->tenantId)
                ->where('workspace_id', $device->workspaceId)
                ->where('generation', $serverGeneration)
                ->where('resource_id', $resourceId)
                ->orderByDesc('seq')
                ->first(['revision']);

            $currentRemote = $latestChange instanceof stdClass ? self::str($latestChange->revision ?? null) : null;

            if ($expectedRemote !== $planExpectedRemote
                || ($currentRemote !== null && $currentRemote !== $planExpectedRemote)) {
                throw CloudProblem::preconditionFailed(
                    code: 'stale_remote',
                    detail: 'The remote revision moved since the merge preview was created.',
                    meta: ['resource_id' => $resourceId],
                );
            }

            $nowDb = CloudClock::formatDb($now);
            $committedRevision = CloudIds::revision();
            $changePayload = [
                'plan_id' => $planId,
                'base_revision' => self::str($plan->base_revision ?? null),
                'expected_remote' => $planExpectedRemote,
                'decisions' => self::normalizeDecisions($decisions),
                'payload' => $payload,
            ];

            $changeSeq = $db->table($changesTable)->insertGetId([
                'tenant_id' => $device->tenantId,
                'workspace_id' => $device->workspaceId,
                'generation' => $serverGeneration,
                'resource_id' => $resourceId,
                'parent_id' => null,
                'change_type' => 'merge.commit',
                'revision' => $committedRevision,
                'payload_json' => json_encode($changePayload, JSON_THROW_ON_ERROR),
                'occurred_at' => $nowDb,
            ], 'seq');

            $receipt = [
                'plan_id' => $planId,
                'operation_id' => $operationId,
                'resource_id' => $resourceId,
                'generation' => $serverGeneration,
                'committed_revision' => $committedRevision,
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
                'command_type' => 'merge.commit',
                'resource_id' => $resourceId,
                'expected_remote' => $planExpectedRemote,
                'generation' => $serverGeneration,
                'state' => 'applied',
                'result_revision' => $committedRevision,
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

            $db->table($plansTable)
                ->where('id', $planId)
                ->where('tenant_id', $device->tenantId)
                ->update([
                    'state' => 'committed',
                    'committed_revision' => $committedRevision,
                ]);

            return [
                'plan_id' => $planId,
                'operation_id' => $operationId,
                'workspace_id' => $device->workspaceId,
                'resource_id' => $resourceId,
                'status' => 'applied',
                'duplicate' => false,
                'committed_revision' => $committedRevision,
                'change_seq' => $changeSeq,
                'generation' => $serverGeneration,
                'plan_digest' => $storedDigest,
            ];
        });
    }

    /**
     * @param list<string>                                                               $expectedConflicts
     * @param list<array{conflict_id: string, choice: string, content_digest?: ?string}> $decisions
     */
    private static function validateDecisions(array $expectedConflicts, array $decisions): void
    {
        $expectedSet = array_flip($expectedConflicts);
        $seen = [];

        foreach ($decisions as $decision) {
            $conflictId = $decision['conflict_id'];
            if (!isset($expectedSet[$conflictId])) {
                throw CloudProblem::unprocessable('unknown_conflict', sprintf('Decision references unknown conflict "%s".', $conflictId));
            }
            if (isset($seen[$conflictId])) {
                throw CloudProblem::unprocessable('duplicate_decision', sprintf('Duplicate decision for conflict "%s".', $conflictId));
            }
            $choice = $decision['choice'];
            if (!in_array($choice, ['local', 'remote', 'manual'], true)) {
                throw CloudProblem::unprocessable('invalid_decision', 'Merge decision choice must be local, remote, or manual.');
            }
            if ($choice === 'manual' && trim($decision['content_digest'] ?? '') === '') {
                throw CloudProblem::unprocessable('invalid_decision', 'Manual merge decisions require a non-empty content_digest.');
            }
            $seen[$conflictId] = true;
        }

        if (count($seen) !== count($expectedSet)) {
            throw CloudProblem::unprocessable('incomplete_decisions', 'Every conflict in the merge plan must have an explicit decision.');
        }
    }

    /**
     * @param  list<array{conflict_id: string, choice: string, content_digest?: ?string}> $decisions
     * @return list<array{conflict_id: string, choice: string, content_digest: ?string}>
     */
    private static function normalizeDecisions(array $decisions): array
    {
        $normalized = array_map(
            static fn (array $decision): array => [
                'conflict_id' => $decision['conflict_id'],
                'choice' => $decision['choice'],
                'content_digest' => isset($decision['content_digest']) && trim($decision['content_digest']) !== ''
                    ? trim($decision['content_digest'])
                    : null,
            ],
            $decisions,
        );

        usort(
            $normalized,
            static fn (array $a, array $b): int => strcmp($a['conflict_id'], $b['conflict_id']),
        );

        return $normalized;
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

    /** @return list<string> */
    private static function stringList(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $list = [];
        foreach ($raw as $item) {
            if (is_string($item) && $item !== '') {
                $list[] = $item;
            }
        }

        return $list;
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
