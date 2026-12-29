<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Http\Support;

use Illuminate\Http\Request;
use Vaulter\Cloud\Data\CloudProblem;

/**
 * Parses If-Match / X-Vaulter-If-Match precondition headers strictly (RFC 9110).
 */
final class PreconditionHeader
{
    public static function rawIfMatch(Request $request): ?string
    {
        $value = $request->headers->get('If-Match') ?? $request->headers->get('X-Vaulter-If-Match');

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * Resolve an optional revision from If-Match / X-Vaulter-If-Match or body expected_remote.
     * Rejects weak ETags, wildcard '*', and mismatched header vs body values.
     */
    public static function resolveOptional(Request $request, ?string $bodyExpectedRemote): ?string
    {
        $headerTag = self::parseStrongTag(self::rawIfMatch($request));
        $bodyValue = $bodyExpectedRemote !== null && trim($bodyExpectedRemote) !== '' ? trim($bodyExpectedRemote) : null;

        if ($headerTag !== null && $bodyValue !== null && $headerTag !== $bodyValue) {
            throw CloudProblem::unprocessable(
                code: 'precondition_mismatch',
                detail: 'If-Match header does not match body expected_remote.',
            );
        }

        return $headerTag ?? $bodyValue;
    }

    /**
     * Resolve a mandatory revision from If-Match / X-Vaulter-If-Match (or body expected_remote).
     * Throws 428 precondition_required when absent.
     */
    public static function requireExpectedRemote(Request $request, ?string $bodyExpectedRemote): string
    {
        $resolved = self::resolveOptional($request, $bodyExpectedRemote);
        if ($resolved === null) {
            throw CloudProblem::preconditionRequired();
        }

        return $resolved;
    }

    private static function parseStrongTag(?string $header): ?string
    {
        if ($header === null) {
            return null;
        }

        if ($header === '*') {
            throw CloudProblem::preconditionRequired('Wildcard If-Match "*" is not allowed; supply an exact revision ETag.');
        }

        if (str_starts_with($header, 'W/') || str_starts_with($header, 'w/')) {
            throw CloudProblem::preconditionRequired('Weak entity tags are not allowed for If-Match preconditions.');
        }

        if (str_starts_with($header, '"') && str_ends_with($header, '"') && strlen($header) >= 2) {
            $unquoted = substr($header, 1, -1);
            if (trim($unquoted) === '' || str_contains($unquoted, '"')) {
                throw CloudProblem::badRequest('invalid_if_match', 'Malformed If-Match entity tag.');
            }

            return $unquoted;
        }

        if (str_contains($header, ',') || str_contains($header, '"')) {
            throw CloudProblem::badRequest('invalid_if_match', 'Supply a single strong If-Match entity tag.');
        }

        return $header;
    }
}
