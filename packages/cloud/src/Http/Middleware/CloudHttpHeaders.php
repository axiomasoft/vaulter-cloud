<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Vaulter\Cloud\Http\CloudProblemResponse;

/**
 * Ensures every Vaulter Cloud response carries X-Vaulter-Api-Version, Cache-Control: private, no-store, and X-Request-Id.
 */
final class CloudHttpHeaders
{
    /**
     * @param Closure(Request): Response $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        CloudProblemResponse::resolveRequestId($request);
        $response = $next($request);
        CloudProblemResponse::applyHeaders($response, $request);

        return $response;
    }
}
