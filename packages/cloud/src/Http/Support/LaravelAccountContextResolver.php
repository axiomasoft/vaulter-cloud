<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Http\Support;

use ArrayAccess;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Override;
use stdClass;
use Vaulter\Cloud\Configuration\CloudOptions;
use Vaulter\Cloud\Contracts\AccountContextResolver;
use Vaulter\Cloud\Data\AuthenticatedCloudAccount;
use Vaulter\Cloud\Data\CloudProblem;
use Vaulter\Cloud\Support\CloudClock;
use Vaulter\Cloud\Support\CloudIds;
use Vaulter\Contracts\Tenancy\TenantResolver;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Schema\SchemaHelpers;

/**
 * Resolves the tenant-scoped Cloud account strictly from Laravel's authenticated user.
 * Never trusts $_SERVER['REMOTE_USER'] or client-supplied account headers/body fields.
 */
final readonly class LaravelAccountContextResolver implements AccountContextResolver
{
    public function __construct(
        private VaulterDatabase $database,
        private SchemaHelpers $schema,
        private CloudOptions $options,
        private ?TenantResolver $tenants = null,
    ) {}

    #[Override]
    public function currentTenantId(): string
    {
        $tenant = $this->tenants?->current();
        if (is_string($tenant) && trim($tenant) !== '') {
            return trim($tenant);
        }
        if (is_int($tenant)) {
            return (string) $tenant;
        }

        return $this->options->defaultTenant;
    }

    #[Override]
    public function resolveAuthenticated(Request $request): AuthenticatedCloudAccount
    {
        $account = $this->resolveOptional($request);
        if ($account === null) {
            throw CloudProblem::unauthorized('authentication_required', 'An authenticated Laravel user session is required.');
        }

        return $account;
    }

    #[Override]
    public function resolveOptional(Request $request): ?AuthenticatedCloudAccount
    {
        $user = $request->user();
        if (!$user instanceof Authenticatable) {
            return null;
        }

        $authId = $user->getAuthIdentifier();
        if (!is_string($authId) && !is_int($authId)) {
            throw CloudProblem::unauthorized('authentication_required', 'Authenticated principal has no valid identifier.');
        }

        $externalSubject = trim((string) $authId);
        if ($externalSubject === '') {
            throw CloudProblem::unauthorized('authentication_required', 'Authenticated principal identifier is empty.');
        }

        $tenantId = $this->currentTenantId();
        $issuer = $this->options->defaultIssuer;
        $email = self::extractStringProperty($user, 'email') ?? ($externalSubject.'@vaulter.local');
        $displayName = self::extractStringProperty($user, 'name') ?? $email;

        return $this->database->transaction(function (Connection $db) use (
            $tenantId,
            $issuer,
            $externalSubject,
            $email,
            $displayName,
        ): AuthenticatedCloudAccount {
            $table = $this->schema->table('cloud_accounts');
            $existing = $db->table($table)
                ->where('tenant_id', $tenantId)
                ->where('issuer', $issuer)
                ->where('external_subject', $externalSubject)
                ->first();

            if ($existing instanceof stdClass) {
                $status = self::str($existing->status ?? null, 'active');
                if ($status !== 'active') {
                    throw CloudProblem::forbidden('account_disabled', 'The cloud account is suspended or disabled.');
                }

                return new AuthenticatedCloudAccount(
                    id: self::str($existing->id ?? null),
                    tenantId: self::str($existing->tenant_id ?? null),
                    issuer: self::str($existing->issuer ?? null),
                    externalSubject: self::str($existing->external_subject ?? null),
                    email: self::str($existing->email ?? null),
                    displayName: self::str($existing->display_name ?? null),
                    status: $status,
                );
            }

            $now = CloudClock::formatDb(CloudClock::now());
            $accountId = CloudIds::account();

            $db->table($table)->insertOrIgnore([
                'id' => $accountId,
                'tenant_id' => $tenantId,
                'issuer' => $issuer,
                'external_subject' => $externalSubject,
                'email' => $email,
                'display_name' => $displayName,
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $persisted = $db->table($table)
                ->where('tenant_id', $tenantId)
                ->where('issuer', $issuer)
                ->where('external_subject', $externalSubject)
                ->first();

            if (!$persisted instanceof stdClass) {
                throw CloudProblem::conflict('account_provision_failed', 'Unable to persist authenticated cloud account.');
            }

            $status = self::str($persisted->status ?? null, 'active');
            if ($status !== 'active') {
                throw CloudProblem::forbidden('account_disabled', 'The cloud account is suspended or disabled.');
            }

            return new AuthenticatedCloudAccount(
                id: self::str($persisted->id ?? null),
                tenantId: self::str($persisted->tenant_id ?? null),
                issuer: self::str($persisted->issuer ?? null),
                externalSubject: self::str($persisted->external_subject ?? null),
                email: self::str($persisted->email ?? null),
                displayName: self::str($persisted->display_name ?? null),
                status: $status,
            );
        });
    }

    private static function extractStringProperty(Authenticatable $user, string $attribute): ?string
    {
        if ($user instanceof ArrayAccess && isset($user[$attribute])) {
            $value = $user[$attribute];
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }

    private static function str(mixed $value, string $default = ''): string
    {
        return is_string($value) ? $value : (is_int($value) ? (string) $value : $default);
    }
}
