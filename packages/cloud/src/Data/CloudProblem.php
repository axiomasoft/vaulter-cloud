<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Data;

use Packman\Attributes\Api;
use RuntimeException;

#[Api(since: '1.0')]
final class CloudProblem extends RuntimeException
{
    /**
     * @param array<string, mixed>        $meta
     * @param array<string, list<string>> $errors
     * @param array<string, string>       $headers
     */
    public function __construct(
        public readonly string $problemCode,
        public readonly int $httpStatus,
        public readonly string $detail,
        public readonly string $retryable = 'never',
        public readonly array $meta = [],
        public readonly array $errors = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($detail, $httpStatus);
    }

    /**
     * @param array<string, mixed>  $meta
     * @param array<string, string> $headers
     */
    public static function badRequest(string $code, string $detail, array $meta = [], array $headers = []): self
    {
        return new self($code, 400, $detail, 'never', $meta, [], $headers);
    }

    /**
     * @param array<string, mixed>  $meta
     * @param array<string, string> $headers
     */
    public static function unauthorized(string $code, string $detail, array $meta = [], array $headers = []): self
    {
        return new self($code, 401, $detail, 'after_reauth', $meta, [], $headers);
    }

    /**
     * @param array<string, mixed>  $meta
     * @param array<string, string> $headers
     */
    public static function forbidden(string $code, string $detail, array $meta = [], array $headers = []): self
    {
        return new self($code, 403, $detail, 'never', $meta, [], $headers);
    }

    /**
     * @param array<string, mixed>  $meta
     * @param array<string, string> $headers
     */
    public static function notFound(string $code, string $detail, array $meta = [], array $headers = []): self
    {
        return new self($code, 404, $detail, 'never', $meta, [], $headers);
    }

    /**
     * @param array<string, mixed>  $meta
     * @param array<string, string> $headers
     */
    public static function conflict(string $code, string $detail, array $meta = [], array $headers = []): self
    {
        return new self($code, 409, $detail, 'never', $meta, [], $headers);
    }

    /**
     * @param array<string, mixed>  $meta
     * @param array<string, string> $headers
     */
    public static function gone(string $code, string $detail, array $meta = [], array $headers = []): self
    {
        return new self($code, 410, $detail, 'never', $meta, [], $headers);
    }

    /**
     * @param array<string, mixed>  $meta
     * @param array<string, string> $headers
     */
    public static function preconditionFailed(string $code, string $detail, array $meta = [], array $headers = []): self
    {
        return new self($code, 412, $detail, 'never', $meta, [], $headers);
    }

    /**
     * @param array<string, mixed>  $meta
     * @param array<string, string> $headers
     */
    public static function payloadTooLarge(string $detail = 'Request payload exceeds the maximum allowed byte limit.', array $meta = [], array $headers = []): self
    {
        return new self('payload_too_large', 413, $detail, 'never', $meta, [], $headers);
    }

    /**
     * @param array<string, mixed>        $meta
     * @param array<string, list<string>> $errors
     * @param array<string, string>       $headers
     */
    public static function unprocessable(string $code, string $detail, array $errors = [], array $meta = [], array $headers = []): self
    {
        return new self($code, 422, $detail, 'never', $meta, $errors, $headers);
    }

    /**
     * @param array<string, mixed>  $meta
     * @param array<string, string> $headers
     */
    public static function preconditionRequired(string $detail = 'A strong If-Match or X-Vaulter-If-Match precondition header is required.', array $meta = [], array $headers = []): self
    {
        return new self('precondition_required', 428, $detail, 'never', $meta, [], $headers);
    }
}
