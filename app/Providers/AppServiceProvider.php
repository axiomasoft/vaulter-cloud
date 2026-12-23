<?php

declare(strict_types=1);

namespace App\Providers;

final class AppServiceProvider
{
    public function register(): void
    {
        // Bindings for ConnectDevice and ProvisionWorkspace are registered here.
    }

    public function boot(): void
    {
        // Load office routes and migrations.
    }
}
