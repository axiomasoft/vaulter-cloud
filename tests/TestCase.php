<?php

declare(strict_types=1);

namespace Tests;

spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = __DIR__.'/../app/'.$relative.'.php';
    if (is_file($file)) {
        require_once $file;
    }
});

abstract class TestCase
{
    protected function assertSame(mixed $expected, mixed $actual, string $message = ''): void
    {
        if ($expected !== $actual) {
            throw new \RuntimeException($message !== '' ? $message : sprintf('Expected %s, got %s', var_export($expected, true), var_export($actual, true)));
        }
    }

    protected function assertNotSame(mixed $expected, mixed $actual, string $message = ''): void
    {
        if ($expected === $actual) {
            throw new \RuntimeException($message !== '' ? $message : 'Values should not be identical');
        }
    }
}
