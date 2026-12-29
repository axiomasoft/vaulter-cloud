<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Vaulter\Cloud\Contracts\MergePlanEngine;
use Vaulter\Cloud\Data\CloudProblem;
use Vaulter\Cloud\Http\CloudProblemResponse;
use Vaulter\Cloud\Http\Middleware\VerifyCloudDeviceToken;
use Vaulter\Cloud\Http\Support\PreconditionHeader;

final readonly class MergeController
{
    public function __construct(private MergePlanEngine $merge) {}

    public function preview(Request $request): JsonResponse
    {
        return CloudProblemResponse::execute($request, function () use ($request): JsonResponse {
            $device = VerifyCloudDeviceToken::fromRequest($request);

            $validated = CloudProblemResponse::validate($request, [
                'resource_id' => ['required', 'string', 'min:1', 'max:255'],
                'profile_id' => ['sometimes', 'string', 'min:1', 'max:64'],
                'base_revision' => ['required', 'string', 'min:1', 'max:255'],
                'local_revision' => ['required', 'string', 'min:1', 'max:255'],
                'expected_remote' => ['required', 'string', 'min:1', 'max:255'],
                'conflicts' => ['sometimes', 'array'],
                'conflicts.*' => ['string', 'min:1', 'max:255'],
                'metadata' => ['sometimes', 'array'],
            ]);

            $conflicts = [];
            if (isset($validated['conflicts']) && is_array($validated['conflicts'])) {
                foreach ($validated['conflicts'] as $item) {
                    if (is_string($item) && trim($item) !== '') {
                        $conflicts[] = trim($item);
                    }
                }
            }

            /** @var array<string, mixed> $metadata */
            $metadata = isset($validated['metadata']) && is_array($validated['metadata'])
                ? $validated['metadata']
                : [];

            $plan = $this->merge->preview(
                device: $device,
                resourceId: is_string($validated['resource_id']) ? $validated['resource_id'] : '',
                profileId: isset($validated['profile_id']) && is_string($validated['profile_id']) ? $validated['profile_id'] : 'snapshot',
                baseRevision: is_string($validated['base_revision']) ? $validated['base_revision'] : '',
                localRevision: is_string($validated['local_revision']) ? $validated['local_revision'] : '',
                expectedRemote: is_string($validated['expected_remote']) ? $validated['expected_remote'] : '',
                conflicts: $conflicts,
                metadata: $metadata,
            );

            $response = new JsonResponse($plan, 201);
            $response->headers->set('ETag', '"'.$plan['expected_remote'].'"');

            return $response;
        });
    }

    public function show(Request $request, string $plan): JsonResponse
    {
        return CloudProblemResponse::execute($request, function () use ($request, $plan): JsonResponse {
            $device = VerifyCloudDeviceToken::fromRequest($request);
            $found = $this->merge->findPlan($device, $plan);

            if ($found === null) {
                throw CloudProblem::notFound('plan_not_found', 'Merge plan not found for this actor and device.');
            }

            return new JsonResponse($found, 200);
        });
    }

    public function commit(Request $request, string $plan): JsonResponse
    {
        return CloudProblemResponse::execute($request, function () use ($request, $plan): JsonResponse {
            $device = VerifyCloudDeviceToken::fromRequest($request);

            $validated = CloudProblemResponse::validate($request, [
                'operation_id' => ['required', 'string', 'min:1', 'max:255'],
                'plan_digest' => ['required', 'string', 'min:1', 'max:128'],
                'expected_remote' => ['sometimes', 'nullable', 'string', 'max:255'],
                'generation' => ['sometimes', 'integer', 'min:1'],
                'decisions' => ['present', 'array'],
                'decisions.*.conflict_id' => ['required', 'string', 'min:1', 'max:255'],
                'decisions.*.choice' => ['required', 'string', 'in:local,remote,manual'],
                'decisions.*.content_digest' => ['sometimes', 'nullable', 'string', 'max:255'],
                'payload' => ['sometimes', 'array'],
            ]);

            $bodyExpectedRemote = isset($validated['expected_remote']) && is_string($validated['expected_remote'])
                ? $validated['expected_remote']
                : null;
            $expectedRemote = PreconditionHeader::requireExpectedRemote($request, $bodyExpectedRemote);

            $decisions = [];
            if (is_array($validated['decisions'])) {
                foreach ($validated['decisions'] as $decision) {
                    if (!is_array($decision)) {
                        continue;
                    }
                    $decisions[] = [
                        'conflict_id' => is_string($decision['conflict_id'] ?? null) ? $decision['conflict_id'] : '',
                        'choice' => is_string($decision['choice'] ?? null) ? $decision['choice'] : '',
                        'content_digest' => is_string($decision['content_digest'] ?? null) ? $decision['content_digest'] : null,
                    ];
                }
            }

            /** @var array<string, mixed> $payload */
            $payload = isset($validated['payload']) && is_array($validated['payload'])
                ? $validated['payload']
                : [];
            $generation = isset($validated['generation']) && is_int($validated['generation'])
                ? $validated['generation']
                : null;

            $committed = $this->merge->commit(
                device: $device,
                planId: $plan,
                operationId: is_string($validated['operation_id']) ? $validated['operation_id'] : '',
                planDigest: is_string($validated['plan_digest']) ? $validated['plan_digest'] : '',
                expectedRemote: $expectedRemote,
                decisions: $decisions,
                clientGeneration: $generation,
                payload: $payload,
            );

            $status = $committed['duplicate'] ? 200 : 201;
            $response = new JsonResponse($committed, $status);
            $response->headers->set('ETag', '"'.$committed['committed_revision'].'"');

            return $response;
        });
    }
}
