<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Data;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
enum OfflineProfile: string
{
    case LocalOnly = 'local-only';
    case PersonalCloud = 'personal-cloud';
    case CompanyOnline = 'company-online';
    case CompanyOffline = 'company-offline';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(
            static fn (self $profile): string => $profile->value,
            self::cases(),
        );
    }

    public static function fromString(string $profile): self
    {
        $resolved = self::tryFrom($profile);
        if ($resolved === null) {
            throw CloudProblem::unprocessable(
                code: 'invalid_offline_profile',
                detail: sprintf(
                    'Unsupported offline profile "%s". Allowed profiles: %s.',
                    $profile,
                    implode(', ', self::values()),
                ),
            );
        }

        return $resolved;
    }

    public function defaultPersistentLocalCopy(): bool
    {
        return match ($this) {
            self::LocalOnly, self::PersonalCloud => true,
            self::CompanyOnline, self::CompanyOffline => false,
        };
    }

    public function allowsOffline(): bool
    {
        return $this !== self::CompanyOnline;
    }
}
