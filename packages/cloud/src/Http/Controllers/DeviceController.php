<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Vaulter\Cloud\Contracts\AccountContextResolver;
use Vaulter\Cloud\Contracts\DeviceRegistry;
use Vaulter\Cloud\Http\CloudProblemResponse;

final readonly class DeviceController
{
    public function __construct(
        private AccountContextResolver $accounts,
        private DeviceRegistry $devices,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return CloudProblemResponse::execute($request, function () use ($request): JsonResponse {
            $account = $this->accounts->resolveAuthenticated($request);
            $workspaceId = $request->query('workspace_id');
            $filterWorkspace = is_string($workspaceId) && trim($workspaceId) !== '' ? trim($workspaceId) : null;

            $devices = $this->devices->listDevices($account->tenantId, $account->id, $filterWorkspace);

            return new JsonResponse(['devices' => $devices], 200);
        });
    }

    public function store(Request $request): JsonResponse
    {
        return CloudProblemResponse::execute($request, function () use ($request): JsonResponse {
            $account = $this->accounts->resolveAuthenticated($request);

            $validated = CloudProblemResponse::validate($request, [
                'workspace_id' => ['required', 'string', 'min:1', 'max:64'],
                'name' => ['required', 'string', 'min:1', 'max:255'],
                'platform' => ['sometimes', 'string', 'min:1', 'max:64'],
            ]);

            $platform = isset($validated['platform']) && is_string($validated['platform'])
                ? $validated['platform']
                : 'desktop';

            $device = $this->devices->registerDevice(
                tenantId: $account->tenantId,
                accountId: $account->id,
                workspaceId: is_string($validated['workspace_id']) ? $validated['workspace_id'] : '',
                deviceName: is_string($validated['name']) ? $validated['name'] : '',
                platform: $platform,
            );

            return new JsonResponse($device, 201);
        });
    }

    public function destroy(Request $request, string $device): JsonResponse
    {
        return CloudProblemResponse::execute($request, function () use ($request, $device): JsonResponse {
            $account = $this->accounts->resolveAuthenticated($request);
            $revoked = $this->devices->revokeDevice($account->tenantId, $device, $account->id);

            return new JsonResponse($revoked, 200);
        });
    }
}
