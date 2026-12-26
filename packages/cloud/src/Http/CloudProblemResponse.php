<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Http;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use Vaulter\Cloud\Data\CloudProblem;

/**
 * Renders RFC 9457 `application/problem+json` error envelopes with strict redaction
 * and mandatory Vaulter response headers (`Cache-Control: private, no-store`, `X-Vaulter-Api-Version: 1`).
 */
final class CloudProblemResponse
{
    public const string REQUEST_ID_ATTRIBUTE = 'vaulter.request_id';

    private const string API_VERSION = '1';

    /** @var list<string> */
    private const array FORBIDDEN_META_KEYS = [
        'path',
        'storage_key',
        'tenant_id',
        'token',
        'sql',
        'trace',
        'file',
        'line',
        'password',
        'secret',
        'signature',
    ];

    /**
     * @param  array<string, list<string>> $rules
     * @return array<string, mixed>
     */
    public static function validate(Request $request, array $rules): array
    {
        /** @var array<string, mixed> $validated */
        $validated = Validator::make($request->all(), $rules)->validate();

        return $validated;
    }

    /**
     * @param Closure(): JsonResponse $callback
     */
    public static function execute(Request $request, Closure $callback): JsonResponse
    {
        try {
            $response = $callback();
            self::applyHeaders($response, $request);

            return $response;
        } catch (CloudProblem $problem) {
            return self::fromProblem($problem, $request);
        } catch (ValidationException $validation) {
            /** @var array<string, list<string>> $errors */
            $errors = $validation->errors();

            return self::fromProblem(
                CloudProblem::unprocessable('validation_failed', 'The request payload failed validation.', $errors),
                $request,
            );
        } catch (AuthenticationException) {
            return self::fromProblem(
                CloudProblem::unauthorized('authentication_required', 'An authenticated session is required.'),
                $request,
            );
        } catch (AuthorizationException) {
            return self::fromProblem(
                CloudProblem::forbidden('permission_denied', 'You are not authorized to perform this action.'),
                $request,
            );
        } catch (Throwable) {
            return self::fromProblem(
                new CloudProblem('internal_error', 500, 'An unexpected error occurred while processing the request.'),
                $request,
            );
        }
    }

    public static function fromProblem(CloudProblem $problem, Request $request): JsonResponse
    {
        $requestId = self::resolveRequestId($request);
        $title = Response::$statusTexts[$problem->httpStatus] ?? 'Error';
        $meta = self::redactMeta($problem->meta);

        $body = [
            'type' => 'https://vaulter.axiomasoft.dev/problems/cloud/'.$problem->problemCode,
            'title' => $title,
            'status' => $problem->httpStatus,
            'code' => $problem->problemCode,
            'detail' => $problem->detail,
            'retryable' => $problem->retryable,
            'request_id' => $requestId,
            'errors' => $problem->errors === [] ? null : $problem->errors,
            'meta' => $meta === [] ? new stdClass : $meta,
        ];

        $headers = $problem->headers + [
            'Content-Type' => 'application/problem+json',
            'Cache-Control' => 'private, no-store',
            'X-Vaulter-Api-Version' => self::API_VERSION,
            'X-Request-Id' => $requestId,
        ];

        return new JsonResponse($body, $problem->httpStatus, $headers);
    }

    public static function applyHeaders(Response $response, Request $request): void
    {
        $requestId = self::resolveRequestId($request);
        $response->headers->set('X-Vaulter-Api-Version', self::API_VERSION);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Request-Id', $requestId);
    }

    public static function resolveRequestId(Request $request): string
    {
        $existing = $request->attributes->get(self::REQUEST_ID_ATTRIBUTE);
        if (is_string($existing) && $existing !== '') {
            return $existing;
        }

        $candidate = self::acceptedCorrelationId($request->headers->get('X-Request-Id'))
            ?? self::acceptedCorrelationId($request->headers->get('X-Correlation-Id'))
            ?? (string) Str::ulid();

        $request->attributes->set(self::REQUEST_ID_ATTRIBUTE, $candidate);

        return $candidate;
    }

    private static function acceptedCorrelationId(?string $incoming): ?string
    {
        return $incoming !== null && preg_match('/^[A-Za-z0-9._:-]{1,64}$/D', $incoming) === 1
            ? $incoming
            : null;
    }

    /**
     * @param  array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private static function redactMeta(array $meta): array
    {
        $clean = [];
        foreach ($meta as $key => $value) {
            if (in_array(strtolower($key), self::FORBIDDEN_META_KEYS, true)) {
                continue;
            }
            if (is_array($value)) {
                $clean[$key] = self::redactNested($value);
            } else {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }

    /**
     * @param  array<array-key, mixed> $value
     * @return array<array-key, mixed>
     */
    private static function redactNested(array $value): array
    {
        $clean = [];
        foreach ($value as $key => $item) {
            if (is_string($key) && in_array(strtolower($key), self::FORBIDDEN_META_KEYS, true)) {
                continue;
            }
            $clean[$key] = is_array($item) ? self::redactNested($item) : $item;
        }

        return $clean;
    }
}
