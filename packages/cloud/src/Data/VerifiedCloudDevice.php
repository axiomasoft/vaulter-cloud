<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Data;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class VerifiedCloudDevice
{
    public function __construct(
        public string $deviceId,
        public string $tenantId,
        public string $accountId,
        public string $workspaceId,
        public int $tokenGeneration,
        public string $membershipRole,
        public string $name,
        public string $platform,
    ) {}
}
