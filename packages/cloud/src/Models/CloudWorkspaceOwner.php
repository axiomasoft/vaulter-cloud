<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Models;

use Illuminate\Database\Eloquent\Model;
use Override;
use Packman\Attributes\Internal;
use Vaulter\Configuration\DatabaseOptions;

/**
 * Internal Eloquent morph target representing a persisted v_cloud_workspaces row
 * when provisioning a Vaulter Drive through Vaulter\Drive\Vaulter::drive().
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 */
#[Internal]
final class CloudWorkspaceOwner extends Model
{
    #[Override]
    public $incrementing = false;

    #[Override]
    protected $keyType = 'string';

    #[Override]
    public $timestamps = false;

    #[Override]
    protected $guarded = [];

    #[Override]
    public function getTable(): string
    {
        return app(DatabaseOptions::class)->table('cloud_workspaces');
    }

    #[Override]
    public function getConnectionName(): ?string
    {
        return app(DatabaseOptions::class)->connection;
    }

    #[Override]
    public function getMorphClass(): string
    {
        return 'vaulter.cloud_workspace';
    }
}
