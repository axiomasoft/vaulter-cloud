<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Configuration;

use Illuminate\Contracts\Config\Repository;
use Packman\Attributes\Api;
use RuntimeException;

#[Api(since: '1.0')]
final readonly class CloudOptions
{
    /**
     * @param list<string> $allowedRedirectUris
     * @param list<string> $pkceMethods
     */
    public function __construct(
        public string $prefix,
        public bool $legacyAliasesEnabled,
        public string $legacyOfficePrefix,
        public string $legacySyncPrefix,
        public string $protocolVersion,
        public string $defaultTenant,
        public string $defaultIssuer,
        public string $driveProfile,
        public array $allowedRedirectUris,
        public array $pkceMethods,
        public int $oauthStateTtlSeconds,
        public int $maxBodyBytes,
        public int $mergePlanTtlSeconds,
        public string $offlineGrantSecret,
        public bool $offlineEnabled,
        public string $defaultOfflineProfile,
        public int $offlineMaxDays,
        public int $defaultChangeLimit,
        public int $maxChangeLimit,
        public int $oauthRetentionSeconds,
        public int $mergePlanRetentionSeconds,
        public int $commandRetentionDays,
        public int $offlineGrantRetentionDays,
    ) {}

    public static function fromConfig(Repository $config): self
    {
        $rawRedirectUris = $config->get('vaulter-cloud.allowed_redirect_uris', ['vaulter-office://oauth/callback']);
        $allowedRedirectUris = [];
        if (is_array($rawRedirectUris)) {
            foreach ($rawRedirectUris as $uri) {
                if (is_string($uri) && trim($uri) !== '') {
                    $allowedRedirectUris[] = trim($uri);
                }
            }
        }

        $rawPkce = $config->get('vaulter-cloud.pkce_methods', ['S256']);
        $pkceMethods = [];
        if (is_array($rawPkce)) {
            foreach ($rawPkce as $method) {
                if (is_string($method) && trim($method) !== '') {
                    $pkceMethods[] = trim($method);
                }
            }
        }

        $configuredSecret = $config->get('vaulter-cloud.offline_grant_secret');
        $appKey = $config->get('app.key');
        $secret = is_string($configuredSecret) && $configuredSecret !== ''
            ? $configuredSecret
            : (is_string($appKey) && $appKey !== '' ? $appKey : '');

        $prefix = self::stringValue($config->get('vaulter-cloud.prefix'), 'api/vaulter-cloud/v1');
        $legacyOfficePrefix = self::stringValue($config->get('vaulter-cloud.legacy_aliases.office_prefix'), 'office/v1');
        $legacySyncPrefix = self::stringValue($config->get('vaulter-cloud.legacy_aliases.sync_prefix'), 'sync/v1');

        return new self(
            prefix: trim($prefix, '/'),
            legacyAliasesEnabled: (bool) $config->get('vaulter-cloud.legacy_aliases.enabled', false),
            legacyOfficePrefix: trim($legacyOfficePrefix, '/'),
            legacySyncPrefix: trim($legacySyncPrefix, '/'),
            protocolVersion: self::stringValue($config->get('vaulter-cloud.protocol_version'), 'v1'),
            defaultTenant: self::stringValue($config->get('vaulter-cloud.default_tenant'), 'default'),
            defaultIssuer: self::stringValue($config->get('vaulter-cloud.default_issuer'), 'https://id.vaulter.local'),
            driveProfile: self::stringValue($config->get('vaulter-cloud.drive_profile'), 'default'),
            allowedRedirectUris: $allowedRedirectUris,
            pkceMethods: $pkceMethods === [] ? ['S256'] : $pkceMethods,
            oauthStateTtlSeconds: max(30, self::intValue($config->get('vaulter-cloud.oauth_state_ttl_seconds'), 300)),
            maxBodyBytes: max(1024, self::intValue($config->get('vaulter-cloud.max_body_bytes'), 1_048_576)),
            mergePlanTtlSeconds: max(30, self::intValue($config->get('vaulter-cloud.merge_plan_ttl_seconds'), 900)),
            offlineGrantSecret: $secret,
            offlineEnabled: (bool) $config->get('vaulter-cloud.offline_policy.enabled', true),
            defaultOfflineProfile: self::stringValue($config->get('vaulter-cloud.offline_policy.default_profile'), 'personal-cloud'),
            offlineMaxDays: max(1, self::intValue($config->get('vaulter-cloud.offline_policy.max_days'), 14)),
            defaultChangeLimit: max(1, self::intValue($config->get('vaulter-cloud.sync.default_change_limit'), 100)),
            maxChangeLimit: max(1, self::intValue($config->get('vaulter-cloud.sync.max_change_limit'), 500)),
            oauthRetentionSeconds: max(60, self::intValue($config->get('vaulter-cloud.prune.oauth_retention_seconds'), 86_400)),
            mergePlanRetentionSeconds: max(60, self::intValue($config->get('vaulter-cloud.prune.merge_plan_retention_seconds'), 86_400)),
            commandRetentionDays: max(1, self::intValue($config->get('vaulter-cloud.prune.command_retention_days'), 30)),
            offlineGrantRetentionDays: max(1, self::intValue($config->get('vaulter-cloud.prune.offline_grant_retention_days'), 30)),
        );
    }

    public function requireSigningSecret(): string
    {
        if ($this->offlineGrantSecret === '') {
            throw new RuntimeException('Vaulter Cloud requires a non-empty offline_grant_secret or app.key.');
        }

        return $this->offlineGrantSecret;
    }

    private static function stringValue(mixed $value, string $default): string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : $default;
    }

    private static function intValue(mixed $value, int $default): int
    {
        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : $default);
    }
}
