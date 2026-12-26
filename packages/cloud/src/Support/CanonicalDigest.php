<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Support;

final class CanonicalDigest
{
    /**
     * Produce a deterministic 64-character lowercase hex SHA-256 digest of any JSON-serializable value.
     */
    public static function sha256(mixed $value): string
    {
        return hash('sha256', self::encode($value));
    }

    /**
     * Produce a deterministic canonical JSON string with recursively sorted object keys.
     */
    public static function encode(mixed $value): string
    {
        return json_encode(
            self::normalize($value),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }

    private static function normalize(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(self::normalize(...), $value);
        }

        ksort($value, SORT_STRING);
        $normalized = [];
        foreach ($value as $key => $item) {
            $normalized[(string) $key] = self::normalize($item);
        }

        return $normalized;
    }
}
