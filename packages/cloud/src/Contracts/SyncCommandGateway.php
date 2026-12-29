<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Contracts;

use Packman\Attributes\Api;
use Vaulter\Cloud\Data\VerifiedCloudDevice;

#[Api(since: '1.0')]
interface SyncCommandGateway
{
    /**
     * Submit an idempotent sync command with SHA-256 payload digest verification,
     * generation fencing, and expected_remote concurrency checks.
     *
     * @param array<string, mixed> $payload
     * @return array{
     *     operation_id: string,
     *     workspace_id: string,
     *     device_id: string,
     *     status: string,
     *     duplicate: bool,
     *     command_type: string,
     *     resource_id: string,
     *     generation: int,
     *     result_revision: string,
     *     change_seq: ?int,
     *     fingerprint: string,
     *     receipt: array<string, mixed>,
     *     created_at: string,
     * }
     */
    public function submitCommand(
        VerifiedCloudDevice $device,
        string $operationId,
        string $commandType,
        string $resourceId,
        ?string $parentId,
        ?string $expectedRemote,
        int $clientGeneration,
        array $payload,
    ): array;

    /**
     * @return array{
     *     operation_id: string,
     *     workspace_id: string,
     *     device_id: string,
     *     status: string,
     *     command_type: string,
     *     resource_id: string,
     *     generation: int,
     *     result_revision: ?string,
     *     fingerprint: string,
     *     error_code: ?string,
     *     receipt: array<string, mixed>,
     *     created_at: string,
     * }|null
     */
    public function findOperation(string $tenantId, string $workspaceId, string $operationId): ?array;

    /**
     * @return array{
     *     workspace_id: string,
     *     generation: int,
     *     cursor: int,
     *     next_cursor: int,
     *     has_more: bool,
     *     entries: list<array{
     *         seq: int,
     *         resource_id: string,
     *         parent_id: ?string,
     *         change_type: string,
     *         revision: string,
     *         payload: array<string, mixed>,
     *         occurred_at: string,
     *     }>,
     * }
     */
    public function listChanges(
        VerifiedCloudDevice $device,
        int $cursor,
        int $limit,
        ?int $clientGeneration = null,
    ): array;
}
