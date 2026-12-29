<?php

declare(strict_types=1);

namespace Vaulter\Cloud;

use Override;
use Packman\Attributes\Api;
use Packman\Extensions\Concerns\Composition\ContributesToSlots;
use Packman\Extensions\Contracts\Composition\WithSlots;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar;
use Vaulter\Cloud\Console\PruneCloudSyncState;
use Vaulter\Cloud\Http\CloudRouteLabels;
use Vaulter\Cloud\Schema\CloudSchema;
use Vaulter\Cloud\Schema\CloudSchemaSets;
use Vaulter\Contracts\Routing\RouteLabelSource;
use Vaulter\Modules\Activation;
use Vaulter\Modules\ModuleId;
use Vaulter\Modules\PluginModuleSpec;
use Vaulter\Modules\WithModuleRuntime;

#[Api(since: '1.0')]
final class CloudModule implements ExtensionPlugin, WithModuleRuntime, WithSchema, WithSlots
{
    use ContributesToSlots;

    #[Override]
    public function manifest(): PluginManifest
    {
        return new PluginManifest(
            id: 'vaulter.'.$this->id()->value,
            version: '1.0.0',
            requires: array_map(
                static fn (string $id): string => 'vaulter.'.$id,
                array_keys($this->requires()),
            ),
        );
    }

    #[Override]
    public function register(PluginRegistrar $registrar): void {}

    #[Override]
    public function moduleRuntime(): PluginModuleSpec
    {
        return new PluginModuleSpec(
            plugin: self::class,
            activation: $this->activation(),
            protocolVersion: $this->version(),
            requires: $this->requires(),
            routes: [dirname(__DIR__).'/routes/cloud.php'],
            commands: [PruneCloudSyncState::class],
            bindings: [CloudBindings::class],
        );
    }

    public function id(): ModuleId
    {
        return new ModuleId('cloud');
    }

    public function version(): string
    {
        return '1.0';
    }

    public function activation(): Activation
    {
        return Activation::Auto;
    }

    /** @return array<string, string> */
    public function requires(): array
    {
        return [
            'core' => '^1.0',
            'drive' => '^1.0',
            'documents' => '^1.0',
        ];
    }

    #[Override]
    public function migrationPath(): string
    {
        return dirname(__DIR__).'/database/migrations';
    }

    #[Override]
    public function tablePrefix(): string
    {
        return 'v_';
    }

    /** @return list<string> */
    #[Override]
    public function tableNouns(): array
    {
        return CloudSchema::ENTITIES;
    }

    /** @return list<class-string> */
    #[Override]
    public function schemaSetProviders(): array
    {
        return [CloudSchemaSets::class];
    }

    /** @return list<class-string> */
    #[Override]
    public function schemaComponents(): array
    {
        return [CloudSchema::class];
    }

    /** @return list<array{slot: class-string, id: string, implementation: class-string, key?: string}> */
    #[Override]
    public function slotContributions(): array
    {
        return [
            [
                'slot' => RouteLabelSource::class,
                'id' => 'cloud.routes',
                'implementation' => CloudRouteLabels::class,
            ],
        ];
    }
}
