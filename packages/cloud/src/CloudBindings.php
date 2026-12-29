<?php

declare(strict_types=1);

namespace Vaulter\Cloud;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Override;
use Vaulter\Cloud\Configuration\CloudOptions;
use Vaulter\Cloud\Contracts\AccountContextResolver;
use Vaulter\Cloud\Contracts\DeviceRegistry;
use Vaulter\Cloud\Contracts\MergePlanEngine;
use Vaulter\Cloud\Contracts\OfflinePolicyManager;
use Vaulter\Cloud\Contracts\RecoveryCoordinator;
use Vaulter\Cloud\Contracts\SyncCommandGateway;
use Vaulter\Cloud\Contracts\WorkspaceProvisioner;
use Vaulter\Cloud\Devices\OfflineGrantSigner;
use Vaulter\Cloud\Devices\OfflinePolicy;
use Vaulter\Cloud\Http\Support\LaravelAccountContextResolver;
use Vaulter\Cloud\Identity\ConnectDevice;
use Vaulter\Cloud\Identity\ProvisionWorkspace;
use Vaulter\Cloud\Identity\RedirectUriValidator;
use Vaulter\Cloud\Recovery\RestoreGeneration;
use Vaulter\Cloud\Sync\CloudMergeService;
use Vaulter\Cloud\Sync\CloudSyncService;
use Vaulter\Modules\ModuleBindings;

final class CloudBindings implements ModuleBindings
{
    #[Override]
    public function register(Application $app): void
    {
        self::bindScopedDefault(
            $app,
            CloudOptions::class,
            static fn (Application $app): CloudOptions => CloudOptions::fromConfig($app->make(Repository::class)),
        );
        self::bindScopedDefault($app, RedirectUriValidator::class, RedirectUriValidator::class);
        self::bindScopedDefault($app, OfflineGrantSigner::class, OfflineGrantSigner::class);
        self::bindScopedDefault($app, AccountContextResolver::class, LaravelAccountContextResolver::class);
        self::bindScopedDefault($app, ProvisionWorkspace::class, ProvisionWorkspace::class);
        self::bindScopedDefault($app, WorkspaceProvisioner::class, ProvisionWorkspace::class);
        self::bindScopedDefault($app, OfflinePolicy::class, OfflinePolicy::class);
        self::bindScopedDefault($app, OfflinePolicyManager::class, OfflinePolicy::class);
        self::bindScopedDefault($app, ConnectDevice::class, ConnectDevice::class);
        self::bindScopedDefault($app, DeviceRegistry::class, ConnectDevice::class);
        self::bindScopedDefault($app, RestoreGeneration::class, RestoreGeneration::class);
        self::bindScopedDefault($app, RecoveryCoordinator::class, RestoreGeneration::class);
        self::bindScopedDefault($app, CloudSyncService::class, CloudSyncService::class);
        self::bindScopedDefault($app, SyncCommandGateway::class, CloudSyncService::class);
        self::bindScopedDefault($app, CloudMergeService::class, CloudMergeService::class);
        self::bindScopedDefault($app, MergePlanEngine::class, CloudMergeService::class);
    }

    #[Override]
    public function boot(Application $app): void {}

    /**
     * Register a default scoped binding only when the host has not already bound the contract.
     *
     * @param class-string                              $contract
     * @param class-string|Closure(Application): object $concrete
     */
    private static function bindScopedDefault(Application $app, string $contract, string|Closure $concrete): void
    {
        if (!$app->bound($contract)) {
            $app->scoped($contract, $concrete);
        }
    }
}
