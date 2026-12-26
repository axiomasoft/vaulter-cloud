<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Vaulter\Cloud\Configuration\CloudOptions;
use Vaulter\Cloud\Data\CloudProblem;
use Vaulter\Cloud\Http\CloudProblemResponse;

/**
 * Enforces an explicit request body byte ceiling, returning RFC 9457 413 payload_too_large instead of truncating.
 */
final readonly class EnforceCloudBodyLimit
{
    public function __construct(private CloudOptions $options) {}

    /**
     * @param Closure(Request): Response $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $maxBytes = $this->options->maxBodyBytes;
        $contentLength = $request->headers->get('Content-Length');
        if ($contentLength !== null && ctype_digit(trim($contentLength)) && (int) trim($contentLength) > $maxBytes) {
            return CloudProblemResponse::fromProblem(
                CloudProblem::payloadTooLarge(
                    detail: sprintf('Request body exceeds maximum allowed size of %d bytes.', $maxBytes),
                    meta: ['max_bytes' => $maxBytes],
                ),
                $request,
            );
        }

        $rawContent = $request->getContent();
        if (strlen($rawContent) > $maxBytes) {
            return CloudProblemResponse::fromProblem(
                CloudProblem::payloadTooLarge(
                    detail: sprintf('Request body exceeds maximum allowed size of %d bytes.', $maxBytes),
                    meta: ['max_bytes' => $maxBytes],
                ),
                $request,
            );
        }

        return $next($request);
    }
}
