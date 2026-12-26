<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Identity;

use Vaulter\Cloud\Configuration\CloudOptions;
use Vaulter\Cloud\Data\CloudProblem;

/**
 * Validates OAuth redirect_uri against the configured allowlist using strict RFC 3986 matching.
 */
final readonly class RedirectUriValidator
{
    public function __construct(private CloudOptions $options) {}

    public function assertAllowed(string $redirectUri): void
    {
        if ($redirectUri === ''
            || strlen($redirectUri) > 2048
            || str_contains($redirectUri, '#')
            || preg_match('/[\x00-\x20\x7F]/', $redirectUri) === 1
            || preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]*:\/\/[^\s#]+$/D', $redirectUri) !== 1) {
            throw CloudProblem::unprocessable(
                code: 'invalid_redirect_uri',
                detail: 'The supplied redirect_uri is malformed or contains a disallowed fragment.',
            );
        }

        if (!in_array($redirectUri, $this->options->allowedRedirectUris, true)) {
            throw CloudProblem::unprocessable(
                code: 'redirect_uri_not_allowed',
                detail: 'The supplied redirect_uri is not on the configured allowlist.',
            );
        }
    }
}
