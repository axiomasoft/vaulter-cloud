<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Tests;

use Illuminate\Foundation\Application;
use Orchestra\Testbench\TestCase as OrchestraTestCase;
use Vaulter\Cloud\Identity\PkceValidator;
use Vaulter\Cloud\VaulterCloudServiceProvider;
use Vaulter\Contracts\Tenancy\TenantResolver;
use Vaulter\Documents\VaulterDocumentsServiceProvider;
use Vaulter\Drive\VaulterDriveServiceProvider;
use Vaulter\Media\VaulterMediaServiceProvider;
use Vaulter\Testing\Concerns\RefreshesDatabaseForSchemaVariant;
use Vaulter\Testing\Concerns\UsesSuiteDatabase;
use Vaulter\Testing\Fixtures\TestUser;
use Vaulter\Testing\Tenancy\MutableTenantResolver;
use Vaulter\VaulterServiceProvider;

abstract class TestCase extends OrchestraTestCase
{
    use RefreshesDatabaseForSchemaVariant;
    use UsesSuiteDatabase;

    protected MutableTenantResolver $tenantResolver;

    /**
     * @param  Application              $app
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            VaulterServiceProvider::class,
            VaulterMediaServiceProvider::class,
            VaulterDriveServiceProvider::class,
            VaulterDocumentsServiceProvider::class,
            VaulterCloudServiceProvider::class,
        ];
    }

    /**
     * @param Application $app
     */
    protected function defineEnvironment($app): void
    {
        $this->pinSuiteConnection($app);
        $this->pinOpenSuite($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('c', 32)));
        $app['config']->set('vaulter-drive.access.permission_driver', 'null');
        $app['config']->set('vaulter-cloud.allowed_redirect_uris', [
            'vaulter-office://oauth/callback',
            'https://app.vaulter.test/oauth/callback',
        ]);
        $app['config']->set('vaulter-cloud.offline_grant_secret', str_repeat('s', 64));

        $this->tenantResolver = new MutableTenantResolver;
        $this->tenantResolver->tenant = 'tenant-alpha';
        $app->singleton(TenantResolver::class, fn (): TenantResolver => $this->tenantResolver);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->migrateSuiteDatabase();
    }

    protected function makeUser(int $id, ?string $email = null, ?string $name = null): TestUser
    {
        $user = new TestUser;
        $user->forceFill([
            'id' => $id,
            'email' => $email ?? "user{$id}@vaulter.test",
            'name' => $name ?? "User {$id}",
        ]);
        $user->exists = true;

        return $user;
    }

    /** @return array{verifier: string, challenge: string} */
    protected function makePkcePair(?string $verifier = null): array
    {
        $codeVerifier = $verifier ?? bin2hex(random_bytes(32));

        return [
            'verifier' => $codeVerifier,
            'challenge' => PkceValidator::deriveS256($codeVerifier),
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function deviceHeaders(string $deviceId, int $tokenGeneration = 1): array
    {
        return [
            'X-Vaulter-Device-Id' => $deviceId,
            'X-Vaulter-Token-Generation' => (string) $tokenGeneration,
        ];
    }
}
