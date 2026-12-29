<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Vaulter\Cloud\Contracts\AccountContextResolver;
use Vaulter\Cloud\Contracts\OfflinePolicyManager;
use Vaulter\Cloud\Data\OfflineProfile;
use Vaulter\Cloud\Http\CloudProblemResponse;

final readonly class OfflinePolicyController
{
    public function __construct(
        private AccountContextResolver $accounts,
        private OfflinePolicyManager $policy,
    ) {}

    public function showForDevice(Request $request, string $device): JsonResponse
    {
        return CloudProblemResponse::execute($request, function () use ($request, $device): JsonResponse {
            $account = $this->accounts->resolveAuthenticated($request);
            $workspaceId = $request->query('workspace_id');
            $targetWorkspace = is_string($workspaceId) && trim($workspaceId) !== '' ? trim($workspaceId) : null;

            $grant = $this->policy->activeGrantForDevice(
                tenantId: $account->tenantId,
                deviceId: $device,
                accountId: $account->id,
                workspaceId: $targetWorkspace,
            );

            return new JsonResponse($grant, 200);
        });
    }

    public function updateWorkspace(Request $request, string $workspace): JsonResponse
    {
        return CloudProblemResponse::execute($request, function () use ($request, $workspace): JsonResponse {
            $account = $this->accounts->resolveAuthenticated($request);

            $validated = CloudProblemResponse::validate($request, [
                'profile' => ['required', 'string'],
            ]);

            $profile = OfflineProfile::fromString(is_string($validated['profile']) ? $validated['profile'] : '');
            $updated = $this->policy->updateWorkspacePolicy(
                tenantId: $account->tenantId,
                workspaceId: $workspace,
                accountId: $account->id,
                profile: $profile,
            );

            return new JsonResponse($updated, 200);
        });
    }
}
