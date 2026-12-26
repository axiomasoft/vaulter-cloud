<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Support;

use Illuminate\Support\Str;

final class CloudIds
{
    public static function workspace(): string
    {
        return Str::uuid7()->toString();
    }

    public static function account(): string
    {
        return 'acc_'.bin2hex(random_bytes(16));
    }

    public static function membership(): string
    {
        return 'mem_'.bin2hex(random_bytes(16));
    }

    public static function device(): string
    {
        return 'dev_'.bin2hex(random_bytes(16));
    }

    public static function connection(): string
    {
        return 'con_'.bin2hex(random_bytes(16));
    }

    public static function grant(): string
    {
        return 'grt_'.bin2hex(random_bytes(16));
    }

    public static function generation(): string
    {
        return 'gen_'.bin2hex(random_bytes(16));
    }

    public static function receipt(): string
    {
        return 'rcp_'.bin2hex(random_bytes(16));
    }

    public static function command(): string
    {
        return 'cmd_'.bin2hex(random_bytes(16));
    }

    public static function mergePlan(): string
    {
        return 'pln_'.bin2hex(random_bytes(16));
    }

    public static function revision(): string
    {
        return 'rev_'.bin2hex(random_bytes(16));
    }
}
