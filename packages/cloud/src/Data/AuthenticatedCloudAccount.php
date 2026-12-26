<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Data;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class AuthenticatedCloudAccount
{
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $issuer,
        public string $externalSubject,
        public string $email,
        public string $displayName,
        public string $status,
    ) {}

    /** @return array{id: string, tenant_id: string, issuer: string, external_subject: string, email: string, display_name: string, status: string} */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenant_id' => $this->tenantId,
            'issuer' => $this->issuer,
            'external_subject' => $this->externalSubject,
            'email' => $this->email,
            'display_name' => $this->displayName,
            'status' => $this->status,
        ];
    }
}
