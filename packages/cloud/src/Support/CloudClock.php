<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

final class CloudClock
{
    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::instance(Carbon::now('UTC'));
    }

    public static function fromTimestamp(int $unixTimestamp): CarbonImmutable
    {
        return CarbonImmutable::createFromTimestampUTC($unixTimestamp);
    }

    public static function formatDb(CarbonImmutable $instant): string
    {
        return $instant->utc()->format('Y-m-d H:i:sP');
    }

    public static function formatIso(CarbonImmutable $instant): string
    {
        return $instant->utc()->toIso8601String();
    }

    public static function parse(mixed $value): CarbonImmutable
    {
        if ($value instanceof CarbonImmutable) {
            return $value->utc();
        }
        if ($value instanceof Carbon) {
            return CarbonImmutable::instance($value)->utc();
        }
        if (is_int($value)) {
            return self::fromTimestamp($value);
        }
        if (is_string($value) && $value !== '') {
            return CarbonImmutable::parse($value, 'UTC')->utc();
        }

        return self::now();
    }
}
