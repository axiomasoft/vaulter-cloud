<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Vaulter\Cloud\Http\Controllers\DeviceController;
use Vaulter\Cloud\Http\Controllers\MergeController;
use Vaulter\Cloud\Http\Controllers\OAuthController;
use Vaulter\Cloud\Http\Controllers\OfflinePolicyController;
use Vaulter\Cloud\Http\Controllers\RecoveryController;
use Vaulter\Cloud\Http\Controllers\SyncController;
use Vaulter\Cloud\Http\Controllers\WorkspaceController;
use Vaulter\Cloud\Http\Middleware\CloudHttpHeaders;
use Vaulter\Cloud\Http\Middleware\EnforceCloudBodyLimit;
use Vaulter\Cloud\Http\Middleware\VerifyCloudDeviceToken;
use Vaulter\Configuration\RoutesOptions;

$routes = app(RoutesOptions::class);
$authenticated = [
    CloudHttpHeaders::class,
    EnforceCloudBodyLimit::class,
    ...$routes->authenticatedMiddleware(),
];
$public = [
    CloudHttpHeaders::class,
    EnforceCloudBodyLimit::class,
    ...$routes->publicMiddleware(),
];
$syncAuthenticated = [
    ...$authenticated,
    VerifyCloudDeviceToken::class,
];
$constraints = [
    'workspace' => '[A-Za-z0-9_-]+',
    'device' => '[A-Za-z0-9_-]+',
    'operationId' => '[A-Za-z0-9._-]+',
    'plan' => '[A-Za-z0-9_-]+',
];

$rawPrefix = config('vaulter-cloud.prefix', 'api/vaulter-cloud/v1');
$prefix = is_string($rawPrefix) && trim($rawPrefix, '/') !== '' ? trim($rawPrefix, '/') : 'api/vaulter-cloud/v1';

$registerCloudRoutes = static function (string $officePrefix, string $syncPrefix, string $namePrefix) use (
    $authenticated,
    $public,
    $syncAuthenticated,
    $constraints,
): void {
    Route::prefix($officePrefix)
        ->name($namePrefix.'office.')
        ->middleware($public)
        ->where($constraints)
        ->group(static function (): void {
            Route::post('oauth/token', [OAuthController::class, 'token'])->name('oauth.token');
        });

    Route::prefix($officePrefix)
        ->name($namePrefix.'office.')
        ->middleware($authenticated)
        ->where($constraints)
        ->group(static function (): void {
            Route::post('oauth/authorize', [OAuthController::class, 'authorize'])->name('oauth.authorize');
            Route::get('workspaces', [WorkspaceController::class, 'index'])->name('workspaces.index');
            Route::post('workspaces/personal', [WorkspaceController::class, 'ensurePersonal'])->name('workspaces.personal');
            Route::get('workspaces/{workspace}/capabilities', [WorkspaceController::class, 'capabilities'])->name('workspaces.capabilities');
            Route::post('devices', [DeviceController::class, 'store'])->name('devices.store');
            Route::get('devices', [DeviceController::class, 'index'])->name('devices.index');
            Route::delete('devices/{device}', [DeviceController::class, 'destroy'])->name('devices.destroy');
            Route::get('devices/{device}/offline-policy', [OfflinePolicyController::class, 'showForDevice'])->name('devices.offline_policy');
            Route::put('workspaces/{workspace}/offline-policy', [OfflinePolicyController::class, 'updateWorkspace'])->name('workspaces.offline_policy');
        });

    Route::prefix($syncPrefix)
        ->name($namePrefix.'sync.')
        ->middleware($syncAuthenticated)
        ->where($constraints)
        ->group(static function (): void {
            Route::post('commands', [SyncController::class, 'submitCommand'])->name('commands.submit');
            Route::get('operations/{operationId}', [SyncController::class, 'operationStatus'])->name('operations.show');
            Route::get('changes', [SyncController::class, 'changes'])->name('changes.index');
            Route::get('recovery/status', [RecoveryController::class, 'status'])->name('recovery.status');
            Route::post('recovery/restore', [RecoveryController::class, 'restore'])->name('recovery.restore');
            Route::post('merge/preview', [MergeController::class, 'preview'])->name('merge.preview');
            Route::get('merge/plans/{plan}', [MergeController::class, 'show'])->name('merge.plans.show');
            Route::post('merge/plans/{plan}/commit', [MergeController::class, 'commit'])->name('merge.plans.commit');
        });
};

$registerCloudRoutes($prefix.'/office', $prefix.'/sync', 'vaulter.cloud.v1.');

if ((bool) config('vaulter-cloud.legacy_aliases.enabled', false)) {
    $rawOfficeAlias = config('vaulter-cloud.legacy_aliases.office_prefix', 'office/v1');
    $rawSyncAlias = config('vaulter-cloud.legacy_aliases.sync_prefix', 'sync/v1');
    $officeAlias = is_string($rawOfficeAlias) && trim($rawOfficeAlias, '/') !== '' ? trim($rawOfficeAlias, '/') : 'office/v1';
    $syncAlias = is_string($rawSyncAlias) && trim($rawSyncAlias, '/') !== '' ? trim($rawSyncAlias, '/') : 'sync/v1';

    $registerCloudRoutes($officeAlias, $syncAlias, 'vaulter.cloud.legacy.');
}
