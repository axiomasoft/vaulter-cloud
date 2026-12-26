<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Vaulter\Cloud\Contracts\RecoveryCoordinator;
use Vaulter\Cloud\Data\CloudProblem;
use Vaulter\Cloud\Http\CloudProblemResponse;
use Vaulter\Cloud\Http\Middleware\VerifyCloudDeviceToken;

final readonly class RecoveryController
{
    public function __construct(private RecoveryCoordinator $recovery) {}

    public function status(Request $request): JsonResponse
    {
        return CloudProblemResponse::execute($request, function () use ($request): JsonResponse {
            $device = VerifyCloudDeviceToken::fromRequest($request);
            $status = $this->recovery->status($device->tenantId, $device->workspaceId);

            $clientGeneration = null;
            if ($request->query->has('client_generation')) {
                $raw = $request->query('client_generation');
                if (!is_string($raw) || !ctype_digit($raw) || (int) $raw < 1) {
                    throw CloudProblem::unprocessable('invalid_generation', 'client_generation must be an integer >= 1.');
                }
                $clientGeneration = (int) $raw;
            }

            $pending = self::parsePendingOperations($request->query('pending_operations'));
            $effectiveClientGen = $clientGeneration ?? $status['server_generation'];

            $payload = $status + [
                'queue_check' => $this->recovery->checkClientQueue(
                    tenantId: $device->tenantId,
                    workspaceId: $device->workspaceId,
                    clientGeneration: $effectiveClientGen,
                    pendingOperationIds: $pending,
                ),
            ];

            return new JsonResponse($payload, 200);
        });
    }

    public function restore(Request $request): JsonResponse
    {
        return CloudProblemResponse::execute($request, function () use ($request): JsonResponse {
            $device = VerifyCloudDeviceToken::fromRequest($request);
            if (!in_array($device->membershipRole, ['owner', 'admin'], true)) {
                throw CloudProblem::forbidden('insufficient_workspace_role', 'Only workspace owners or admins can trigger a recovery restore.');
            }

            $validated = CloudProblemResponse::validate($request, [
                'snapshot_id' => ['required', 'string', 'min:1', 'max:255'],
                'last_receipt_seq' => ['sometimes', 'integer', 'min:0'],
                'reason' => ['sometimes', 'string', 'min:1', 'max:255'],
            ]);

            $lastSeq = isset($validated['last_receipt_seq']) && is_int($validated['last_receipt_seq'])
                ? $validated['last_receipt_seq']
                : 0;
            $reason = isset($validated['reason']) && is_string($validated['reason'])
                ? $validated['reason']
                : 'snapshot_restore';

            $restored = $this->recovery->restoreFromSnapshot(
                tenantId: $device->tenantId,
                workspaceId: $device->workspaceId,
                snapshotId: is_string($validated['snapshot_id']) ? $validated['snapshot_id'] : '',
                lastReceiptSeq: $lastSeq,
                reason: $reason,
            );

            return new JsonResponse($restored, 201);
        });
    }

    /** @return list<string> */
    private static function parsePendingOperations(mixed $raw): array
    {
        if (is_string($raw) && trim($raw) !== '') {
            return array_values(array_filter(
                array_map(trim(...), explode(',', $raw)),
                static fn (string $op): bool => $op !== '',
            ));
        }

        if (is_array($raw)) {
            $ops = [];
            foreach ($raw as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $ops[] = trim($item);
                }
            }

            return $ops;
        }

        return [];
    }
}
