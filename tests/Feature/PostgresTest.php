<?php

declare(strict_types=1);

use App\OfficeApi;
use App\Providers\AppServiceProvider;

it('persists only admitted devices and revokes all their grants atomically', function (): void {
    $db = AppServiceProvider::connection();
    $db->beginTransaction();
    try {
        $schema = "test_".bin2hex(random_bytes(8));
        $db->exec("CREATE SCHEMA ".$schema);
        $db->exec('SET LOCAL search_path TO '.$schema);
        AppServiceProvider::migrate($db);
        $db->exec("INSERT INTO accounts VALUES ('a','issuer','sub','a@example.org',null,now());
            INSERT INTO workspaces (id,owner_account_id,tenant_id,drive_id,created_at) VALUES ('w','a','t','d',now());
            INSERT INTO memberships VALUES ('m','a','w','owner','active',1,now())");
        $api = new OfficeApi($db);
        $device = ['name' => 'PC', 'workspace_id' => 'w'];
        expect($api->handle('GET', '/office/v1/workspaces', '')[0])->toBe(401)
            ->and($api->handle('GET', '/office/v1/workspaces', 'b')[1]['workspaces'])->toBe([])
            ->and($api->handle('POST', '/office/v1/devices', 'b', $device)[0])->toBe(404);
        [$status, $created] = $api->handle('POST', '/office/v1/devices', 'a', $device);
        expect($status)->toBe(201);
        $path = '/office/v1/devices/'.$created['id'];
        $db->prepare("INSERT INTO offline_grants VALUES ('g',?,'w','company_offline',2000,1,null,1000)")->execute([$created['id']]);
        expect($api->handle('DELETE', $path, 'b')[0])->toBe(404)
            ->and($api->handle('GET', $path.'/offline-policy', 'a')[0])->toBe(200)
            ->and($api->handle('DELETE', $path, 'a')[1]['token_generation'])->toBe(2)
            ->and($api->handle('GET', $path.'/offline-policy', 'a')[0])->toBe(404)
            ->and($db->query('SELECT count(*) FROM offline_grants WHERE revoked_at IS NULL')->fetchColumn())->toBe(0);
    } finally {
        $db->rollBack();
    }
});
