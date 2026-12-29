<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Vaulter\Cloud\Configuration\CloudOptions;
use Vaulter\Cloud\Contracts\SyncCommandGateway;
use Vaulter\Cloud\Data\CloudProblem;
use Vaulter\Cloud\Http\CloudProblemResponse;
use Vaulter\Cloud\Http\Middleware\VerifyCloudDeviceToken;
use Vaulter\Cloud\Http\Support\PreconditionHeader;

final readonly class SyncController
{
    public function __construct(
        private SyncCommandGateway $sync,
        private CloudOptions $options,
    ) {}

    public function submitCommand(Request $request): JsonResponse
    {
        return CloudProblemResponse::execute($request, function () use ($request): JsonResponse {
            $device = VerifyCloudDeviceToken::fromRequest($request);

            $validated = CloudProblemResponse::validate($request, [
                'operation_id' => ['required', 'string', 'min:1', 'max:255'],
                'command_type' => ['required', 'string', 'min:1', 'max:64'],
                'resource_id' => ['required', 'string', 'min:1', 'max:255'],
                'parent_id' => ['sometimes', 'nullable', 'string', 'max:255'],
                'expected_remote' => ['sometimes', 'nullable', 'string', 'max:255'],
                'generation' => ['required', 'integer', 'min:1'],
                'payload' => ['sometimes', 'array'],
            ]);

            $bodyExpectedRemote = isset($validated['expected_remote']) && is_string($validated['expected_remote'])
                ? $validated['expected_remote']
                : null;
            $expectedRemote = PreconditionHeader::resolveOptional($request, $bodyExpectedRemote);
            $parentId = isset($validated['parent_id']) && is_string($validated['parent_id'])
                ? $validated['parent_id']
                : null;
            /** @var array<string, mixed> $payload */
            $payload = isset($validated['payload']) && is_array($validated['payload'])
                ? $validated['payload']
                : [];

            $receipt = $this->sync->submitCommand(
                device: $device,
                operationId: is_string($validated['operation_id']) ? $validated['operation_id'] : '',
                commandType: is_string($validated['command_type']) ? $validated['command_type'] : '',
                resourceId: is_string($validated['resource_id']) ? $validated['resource_id'] : '',
                parentId: $parentId,
                expectedRemote: $expectedRemote,
                clientGeneration: is_int($validated['generation']) ? $validated['generation'] : (int) (is_numeric($validated['generation']) ? $validated['generation'] : 0),
                payload: $payload,
            );

            $status = $receipt['duplicate'] ? 200 : 201;
            $response = new JsonResponse($receipt, $status);
            $response->headers->set('ETag', '"'.$receipt['result_revision'].'"');

            return $response;
        });
    }

    public function operationStatus(Request $request, string $operationId): JsonResponse
    {
        return CloudProblemResponse::execute($request, function () use ($request, $operationId): JsonResponse {
            $device = VerifyCloudDeviceToken::fromRequest($request);
            $receipt = $this->sync->findOperation($device->tenantId, $device->workspaceId, $operationId);

            if ($receipt === null) {
                throw CloudProblem::notFound('operation_not_found', 'Sync operation receipt not found.');
            }

            return new JsonResponse($receipt, 200);
        });
    }

    public function changes(Request $request): JsonResponse
    {
        return CloudProblemResponse::execute($request, function () use ($request): JsonResponse {
            $device = VerifyCloudDeviceToken::fromRequest($request);

            $rawCursor = $request->query('cursor', '0');
            if (!is_string($rawCursor)) {
                throw CloudProblem::badRequest('invalid_cursor', 'cursor must be a non-negative integer.');
            }
            $cursorStr = trim($rawCursor);
            if ($cursorStr === '' || !ctype_digit($cursorStr)) {
                throw CloudProblem::badRequest('invalid_cursor', 'cursor must be a non-negative integer.');
            }
            $cursor = (int) $cursorStr;

            $rawLimit = $request->query('limit', (string) $this->options->defaultChangeLimit);
            if (!is_string($rawLimit)) {
                throw CloudProblem::unprocessable('invalid_limit', 'limit must be a positive integer.');
            }
            $limitStr = trim($rawLimit);
            if ($limitStr === '' || !ctype_digit($limitStr) || (int) $limitStr < 1 || (int) $limitStr > $this->options->maxChangeLimit) {
                throw CloudProblem::unprocessable(
                    code: 'invalid_limit',
                    detail: sprintf('limit must be an integer between 1 and %d.', $this->options->maxChangeLimit),
                );
            }
            $limit = (int) $limitStr;

            $clientGeneration = null;
            if ($request->query->has('generation')) {
                $rawGen = $request->query('generation');
                if (!is_string($rawGen) || !ctype_digit($rawGen) || (int) $rawGen < 1) {
                    throw CloudProblem::unprocessable('invalid_generation', 'generation must be an integer >= 1.');
                }
                $clientGeneration = (int) $rawGen;
            }

            $page = $this->sync->listChanges($device, $cursor, $limit, $clientGeneration);

            return new JsonResponse($page, 200);
        });
    }
}
