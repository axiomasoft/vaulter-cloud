<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Vaulter\Cloud\Configuration\CloudOptions;
use Vaulter\Cloud\Contracts\AccountContextResolver;
use Vaulter\Cloud\Contracts\DeviceRegistry;
use Vaulter\Cloud\Http\CloudProblemResponse;

final readonly class OAuthController
{
    public function __construct(
        private AccountContextResolver $accounts,
        private DeviceRegistry $devices,
        private CloudOptions $options,
    ) {}

    public function authorize(Request $request): JsonResponse
    {
        return CloudProblemResponse::execute($request, function () use ($request): JsonResponse {
            $account = $this->accounts->resolveAuthenticated($request);

            $validated = CloudProblemResponse::validate($request, [
                'redirect_uri' => ['required', 'string', 'max:2048'],
                'code_challenge' => ['required', 'string', 'min:43', 'max:128'],
                'code_challenge_method' => ['sometimes', 'string', 'in:S256'],
                'state' => ['required', 'string', 'min:1', 'max:128'],
                'issuer' => ['sometimes', 'string', 'min:1', 'max:255'],
                'ttl_seconds' => ['sometimes', 'integer', 'min:30', 'max:3600'],
            ]);

            $issuer = isset($validated['issuer']) && is_string($validated['issuer'])
                ? $validated['issuer']
                : $this->options->defaultIssuer;
            $method = isset($validated['code_challenge_method']) && is_string($validated['code_challenge_method'])
                ? $validated['code_challenge_method']
                : 'S256';
            $ttl = isset($validated['ttl_seconds']) && is_int($validated['ttl_seconds'])
                ? $validated['ttl_seconds']
                : null;

            $record = $this->devices->beginAuthorization(
                tenantId: $account->tenantId,
                accountId: $account->id,
                issuer: $issuer,
                redirectUri: self::str($validated['redirect_uri']),
                codeChallenge: self::str($validated['code_challenge']),
                codeChallengeMethod: $method,
                state: self::str($validated['state']),
                ttlSeconds: $ttl,
            );

            return new JsonResponse($record, 201);
        });
    }

    public function token(Request $request): JsonResponse
    {
        return CloudProblemResponse::execute($request, function () use ($request): JsonResponse {
            $validated = CloudProblemResponse::validate($request, [
                'state' => ['required', 'string', 'min:1', 'max:128'],
                'redirect_uri' => ['required', 'string', 'max:2048'],
                'code_verifier' => ['required', 'string', 'min:43', 'max:128'],
                'device_name' => ['required', 'string', 'min:1', 'max:255'],
                'platform' => ['sometimes', 'string', 'min:1', 'max:64'],
                'issuer' => ['sometimes', 'string', 'min:1', 'max:255'],
            ]);

            $tenantId = $this->accounts->currentTenantId();
            $account = $this->accounts->resolveOptional($request);
            $platform = isset($validated['platform']) && is_string($validated['platform'])
                ? $validated['platform']
                : 'desktop';
            $issuer = isset($validated['issuer']) && is_string($validated['issuer'])
                ? $validated['issuer']
                : null;

            $result = $this->devices->completeAuthorization(
                tenantId: $tenantId,
                state: self::str($validated['state']),
                redirectUri: self::str($validated['redirect_uri']),
                codeVerifier: self::str($validated['code_verifier']),
                deviceName: self::str($validated['device_name']),
                platform: $platform,
                authenticatedAccount: $account,
                issuer: $issuer,
            );

            return new JsonResponse($result, 201);
        });
    }

    private static function str(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
