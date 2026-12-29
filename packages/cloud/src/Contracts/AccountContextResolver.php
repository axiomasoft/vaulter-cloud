<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Contracts;

use Illuminate\Http\Request;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Vaulter\Cloud\Data\AuthenticatedCloudAccount;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface AccountContextResolver
{
    public function currentTenantId(): string;

    public function resolveAuthenticated(Request $request): AuthenticatedCloudAccount;

    public function resolveOptional(Request $request): ?AuthenticatedCloudAccount;
}
