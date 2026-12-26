<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Vaulter\Cloud\Contracts\AccountContextResolver;
use Vaulter\Cloud\Contracts\DeviceRegistry;
use Vaulter\Cloud\Data\CloudProblem;
use Vaulter\Cloud\Data\VerifiedCloudDevice;
use Vaulter\Cloud\Http\CloudProblemResponse;

/**
 * Verifies X-Vaulter-Device-Id and X-Vaulter-Token-Generation against v_cloud_devices,
 * rejecting revoked or stale-generation devices with 401 device_revoked.
 */
final readonly class VerifyCloudDeviceToken
{
    public const string ATTRIBUTE = 'vaulter.cloud.verified_device';

    public const string HEADER_DEVICE_ID = 'X-Vaulter-Device-Id';

    public const string HEADER_TOKEN_GENERATION = 'X-Vaulter-Token-Generation';

    public function __construct(
        private AccountContextResolver $accounts,
        private DeviceRegistry $devices,
    ) {}

    /**
     * @param Closure(Request): Response $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $account = $this->accounts->resolveAuthenticated($request);
            $deviceId = trim($request->headers->get(self::HEADER_DEVICE_ID) ?? '');
            $rawGeneration = trim($request->headers->get(self::HEADER_TOKEN_GENERATION) ?? '');

            if ($deviceId === '' || $rawGeneration === '' || !ctype_digit($rawGeneration) || (int) $rawGeneration < 1) {
                throw CloudProblem::unauthorized(
                    code: 'device_credentials_required',
                    detail: 'Headers X-Vaulter-Device-Id and positive integer X-Vaulter-Token-Generation are required.',
                );
            }

            $verified = $this->devices->verifyDeviceToken(
                tenantId: $account->tenantId,
                accountId: $account->id,
                deviceId: $deviceId,
                tokenGeneration: (int) $rawGeneration,
            );

            $requestedWorkspace = $request->input('workspace_id') ?? $request->query('workspace_id');
            if (is_string($requestedWorkspace) && trim($requestedWorkspace) !== '' && trim($requestedWorkspace) !== $verified->workspaceId) {
                throw CloudProblem::forbidden(
                    code: 'workspace_mismatch',
                    detail: 'Verified device is not bound to the requested workspace.',
                );
            }

            $request->attributes->set(self::ATTRIBUTE, $verified);
        } catch (CloudProblem $problem) {
            return CloudProblemResponse::fromProblem($problem, $request);
        }

        return $next($request);
    }

    public static function fromRequest(Request $request): VerifiedCloudDevice
    {
        $verified = $request->attributes->get(self::ATTRIBUTE);
        if (!$verified instanceof VerifiedCloudDevice) {
            throw CloudProblem::unauthorized(
                code: 'device_credentials_required',
                detail: 'A verified cloud device context is required.',
            );
        }

        return $verified;
    }
}
