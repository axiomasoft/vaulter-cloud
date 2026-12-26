<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Vaulter\Cloud\Contracts\AccountContextResolver;
use Vaulter\Cloud\Contracts\WorkspaceProvisioner;
use Vaulter\Cloud\Http\CloudProblemResponse;

final readonly class WorkspaceController
{
    public function __construct(
        private AccountContextResolver $accounts,
        private WorkspaceProvisioner $provisioner,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return CloudProblemResponse::execute($request, function () use ($request): JsonResponse {
            $account = $this->accounts->resolveAuthenticated($request);
            $workspaces = $this->provisioner->listForAccount($account->tenantId, $account->id);

            return new JsonResponse(['workspaces' => $workspaces], 200);
        });
    }

    public function ensurePersonal(Request $request): JsonResponse
    {
        return CloudProblemResponse::execute($request, function () use ($request): JsonResponse {
            $account = $this->accounts->resolveAuthenticated($request);

            $validated = CloudProblemResponse::validate($request, [
                'name' => ['sometimes', 'nullable', 'string', 'max:255'],
            ]);

            $name = isset($validated['name']) && is_string($validated['name']) ? $validated['name'] : null;
            $workspace = $this->provisioner->ensurePersonalWorkspace($account->tenantId, $account->id, $name);

            return new JsonResponse(['workspace' => $workspace], 200);
        });
    }

    public function capabilities(Request $request, string $workspace): JsonResponse
    {
        return CloudProblemResponse::execute($request, function () use ($request, $workspace): JsonResponse {
            $account = $this->accounts->resolveAuthenticated($request);
            $capabilities = $this->provisioner->capabilities($account->tenantId, $workspace, $account->id);

            return new JsonResponse($capabilities, 200);
        });
    }
}
