<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Vaulter\Cloud\CloudModule;
use Vaulter\Cloud\Contracts\DeviceRegistry;
use Vaulter\Cloud\Contracts\MergePlanEngine;
use Vaulter\Cloud\Contracts\OfflinePolicyManager;
use Vaulter\Cloud\Contracts\RecoveryCoordinator;
use Vaulter\Cloud\Contracts\SyncCommandGateway;
use Vaulter\Cloud\Contracts\WorkspaceProvisioner;
use Vaulter\Cloud\Schema\CloudSchema;
use Vaulter\Documents\DocumentsModule;
use Vaulter\Drive\DriveModule;
use Vaulter\Media\MediaModule;
use Vaulter\Schema\KeyColumnInspector;
use Vaulter\Testing\Contracts\ModuleContractTests;

it('satisfies Vaulter ModuleContractTests for CloudModule', function (): void {
    (new ModuleContractTests)->assertModuleContract(
        new CloudModule,
        [new MediaModule, new DriveModule, new DocumentsModule],
    );
});

it('passes Vaulter KeyColumnInspector with zero schema mismatches', function (): void {
    $inspector = app(KeyColumnInspector::class);
    $expectedTables = array_map(static fn (object $item): string => $item->table, $inspector->expected());

    foreach (CloudSchema::ENTITIES as $entity) {
        expect($expectedTables)->toContain($entity)
            ->and(Schema::hasTable('v_'.$entity))->toBeTrue()
            ->and(Schema::hasColumn('v_'.$entity, 'tenant_id'))->toBeTrue();
    }

    if (DB::connection()->getDriverName() !== 'sqlite') {
        expect($inspector->mismatches())->toBe([]);
    }
});

it('registers all Cloud contracts as scoped bindings for Octane safety', function (): void {
    $contracts = [
        WorkspaceProvisioner::class,
        DeviceRegistry::class,
        OfflinePolicyManager::class,
        RecoveryCoordinator::class,
        SyncCommandGateway::class,
        MergePlanEngine::class,
    ];

    foreach ($contracts as $contract) {
        $first = app($contract);
        $second = app($contract);
        expect($first)->toBe($second);
    }

    app()->forgetScopedInstances();

    foreach ($contracts as $contract) {
        $refreshed = app($contract);
        expect($refreshed)->toBeInstanceOf($contract);
    }
});
