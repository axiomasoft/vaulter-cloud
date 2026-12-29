<?php

declare(strict_types=1);

namespace Vaulter\Cloud;

use Illuminate\Support\ServiceProvider;
use Override;
use Packman\Attributes\Api;
use Vaulter\Modules\OffersModules;

/**
 * Vaulter Cloud — registers the cloud identity, device control plane, and sync module with Vaulter's kernel.
 */
#[Api(since: '1.0')]
final class VaulterCloudServiceProvider extends ServiceProvider
{
    use OffersModules;

    #[Override]
    public function register(): void
    {
        if ($this->moduleProviderRegistered()) {
            return;
        }

        $this->mergeConfigFrom(dirname(__DIR__).'/config/vaulter-cloud.php', 'vaulter-cloud');
        $this->offerModule(CloudModule::class);
    }

    public function boot(): void
    {
        if ($this->moduleProviderBooted()) {
            return;
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([
                dirname(__DIR__).'/config/vaulter-cloud.php' => $this->app->configPath('vaulter-cloud.php'),
            ], 'vaulter-cloud-config');
        }

        $this->markModuleProviderBooted();
    }
}
