<?php

declare(strict_types=1);

test('office routes register sync v1 command and operation status endpoints', function (): void {
    /** @var array<int, array<string, mixed>> $routes */
    $routes = require __DIR__.'/../../routes/office.php';

    $byPath = [];
    foreach ($routes as $route) {
        $byPath[$route['method'].' '.$route['path']] = $route;
    }

    expect($byPath)->toHaveKey('POST /sync/v1/commands')
        ->and($byPath['POST /sync/v1/commands']['requires_session'])->toBeTrue()
        ->and($byPath)->toHaveKey('GET /sync/v1/operations/{operationId}')
        ->and($byPath['GET /sync/v1/operations/{operationId}']['requires_session'])->toBeTrue();
});
