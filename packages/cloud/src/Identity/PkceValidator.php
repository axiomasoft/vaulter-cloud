<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Identity;

use Vaulter\Cloud\Data\CloudProblem;

/**
 * RFC 7636 PKCE S256 challenge and verifier validator.
 */
final class PkceValidator
{
    public static function assertChallenge(string $codeChallenge, string $method = 'S256'): void
    {
        if ($method !== 'S256') {
            throw CloudProblem::unprocessable(
                code: 'unsupported_pkce_method',
                detail: 'Only PKCE code_challenge_method "S256" is supported.',
            );
        }

        if (preg_match('/^[A-Za-z0-9_-]{43,128}$/D', $codeChallenge) !== 1) {
            throw CloudProblem::unprocessable(
                code: 'invalid_code_challenge',
                detail: 'PKCE code_challenge must be an unpadded base64url string of 43 to 128 characters.',
            );
        }
    }

    public static function assertVerifier(string $codeVerifier): void
    {
        if (preg_match('/^[A-Za-z0-9\-._~]{43,128}$/D', $codeVerifier) !== 1) {
            throw CloudProblem::unprocessable(
                code: 'invalid_code_verifier',
                detail: 'PKCE code_verifier must be 43 to 128 unreserved RFC 7636 characters.',
            );
        }
    }

    public static function deriveS256(string $codeVerifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');
    }

    public static function matches(string $expectedChallenge, string $codeVerifier): bool
    {
        return hash_equals($expectedChallenge, self::deriveS256($codeVerifier));
    }
}
