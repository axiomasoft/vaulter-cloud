<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Identity;

use Illuminate\Database\Connection;
use Illuminate\Database\UniqueConstraintViolationException;
use Override;
use stdClass;
use Vaulter\Cloud\Configuration\CloudOptions;
use Vaulter\Cloud\Contracts\DeviceRegistry;
use Vaulter\Cloud\Contracts\OfflinePolicyManager;
use Vaulter\Cloud\Contracts\WorkspaceProvisioner;
use Vaulter\Cloud\Data\AuthenticatedCloudAccount;
use Vaulter\Cloud\Data\CloudProblem;
use Vaulter\Cloud\Data\OfflineProfile;
use Vaulter\Cloud\Data\VerifiedCloudDevice;
use Vaulter\Cloud\Support\CloudClock;
use Vaulter\Cloud\Support\CloudIds;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Schema\SchemaHelpers;

/**
 * DB-backed OAuth PKCE device enrollment, registration, token verification, and atomic revocation.
 */
final readonly class ConnectDevice implements DeviceRegistry
{
    public function __construct(
        private VaulterDatabase $database,
        private SchemaHelpers $schema,
        private CloudOptions $options,
        private RedirectUriValidator $redirectUris,
        private WorkspaceProvisioner $provisioner,
        private OfflinePolicyManager $offlinePolicy,
    ) {}

    #[Override]
    public function beginAuthorization(
        string $tenantId,
        ?string $accountId,
        string $issuer,
        string $redirectUri,
        string $codeChallenge,
        string $codeChallengeMethod,
        string $state,
        ?int $ttlSeconds = null,
    ): array {
        $issuer = trim($issuer);
        $state = trim($state);
        if ($issuer === '' || $state === '' || mb_strlen($state) > 128) {
            throw CloudProblem::unprocessable('invalid_authorization_request', 'Authorization issuer and state (1..128 chars) are required.');
        }

        $this->redirectUris->assertAllowed($redirectUri);
        PkceValidator::assertChallenge($codeChallenge, $codeChallengeMethod);

        $now = CloudClock::now();
        $ttl = $ttlSeconds !== null ? max(1, $ttlSeconds) : $this->options->oauthStateTtlSeconds;
        $expiresAt = $now->addSeconds($ttl);

        $this->database->transaction(function (Connection $db) use (
            $tenantId,
            $accountId,
            $issuer,
            $redirectUri,
            $codeChallenge,
            $codeChallengeMethod,
            $state,
            $now,
            $expiresAt,
        ): void {
            $table = $this->schema->table('cloud_oauth_requests');
            try {
                $db->table($table)->insert([
                    'state' => $state,
                    'tenant_id' => $tenantId,
                    'account_id' => $accountId,
                    'issuer' => $issuer,
                    'redirect_uri' => $redirectUri,
                    'code_challenge' => $codeChallenge,
                    'code_challenge_method' => $codeChallengeMethod,
                    'expires_at' => CloudClock::formatDb($expiresAt),
                    'consumed_at' => null,
                    'created_at' => CloudClock::formatDb($now),
                ]);
            } catch (UniqueConstraintViolationException) {
                throw CloudProblem::conflict('duplicate_state', 'An OAuth authorization request with this state already exists.');
            }
        });

        return [
            'state' => $state,
            'issuer' => $issuer,
            'redirect_uri' => $redirectUri,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => $codeChallengeMethod,
            'expires_at' => CloudClock::formatIso($expiresAt),
        ];
    }

    #[Override]
    public function completeAuthorization(
        string $tenantId,
        string $state,
        string $redirectUri,
        string $codeVerifier,
        string $deviceName,
        string $platform = 'desktop',
        ?AuthenticatedCloudAccount $authenticatedAccount = null,
        ?string $issuer = null,
        ?string $externalSubject = null,
        ?string $email = null,
        ?string $displayName = null,
    ): array {
        $deviceName = self::normalizeDeviceName($deviceName);
        $platform = self::normalizePlatform($platform);
        PkceValidator::assertVerifier($codeVerifier);
        $this->redirectUris->assertAllowed($redirectUri);

        return $this->database->transaction(function (Connection $db) use (
            $tenantId,
            $state,
            $redirectUri,
            $codeVerifier,
            $deviceName,
            $platform,
            $authenticatedAccount,
            $issuer,
            $externalSubject,
            $email,
            $displayName,
        ): array {
            $oauthTable = $this->schema->table('cloud_oauth_requests');
            $now = CloudClock::now();

            $requestRow = $db->table($oauthTable)
                ->where('state', $state)
                ->where('tenant_id', $tenantId)
                ->lockForUpdate()
                ->first();

            if (!$requestRow instanceof stdClass) {
                throw CloudProblem::badRequest('unknown_state', 'Unknown OAuth authorization state.');
            }

            if ($requestRow->consumed_at !== null) {
                throw CloudProblem::conflict('replayed_state', 'OAuth authorization state has already been consumed.');
            }

            $expiresAt = CloudClock::parse($requestRow->expires_at ?? null);
            if ($now->greaterThanOrEqualTo($expiresAt)) {
                throw CloudProblem::gone('expired_state', 'OAuth authorization state has expired.');
            }

            $storedIssuer = self::str($requestRow->issuer ?? null);
            if ($issuer !== null && $issuer !== '' && $storedIssuer !== $issuer) {
                throw CloudProblem::badRequest('issuer_mismatch', 'OAuth issuer does not match authorization request.');
            }

            if (self::str($requestRow->redirect_uri ?? null) !== $redirectUri) {
                throw CloudProblem::badRequest('redirect_uri_mismatch', 'OAuth redirect_uri does not match authorization request.');
            }

            if (!PkceValidator::matches(self::str($requestRow->code_challenge ?? null), $codeVerifier)) {
                throw CloudProblem::unauthorized('pkce_mismatch', 'PKCE code_verifier does not match code_challenge.');
            }

            $storedAccountId = is_string($requestRow->account_id ?? null) && $requestRow->account_id !== ''
                ? $requestRow->account_id
                : null;

            if ($authenticatedAccount !== null && $storedAccountId !== null && $authenticatedAccount->id !== $storedAccountId) {
                throw CloudProblem::forbidden('account_mismatch', 'Authenticated account does not match OAuth authorization owner.');
            }

            // Atomic single-use CAS so concurrent token exchanges can never both succeed.
            $updated = $db->table($oauthTable)
                ->where('state', $state)
                ->where('tenant_id', $tenantId)
                ->whereNull('consumed_at')
                ->update([
                    'consumed_at' => CloudClock::formatDb($now),
                ]);

            if ($updated !== 1) {
                throw CloudProblem::conflict('replayed_state', 'OAuth authorization state has already been consumed.');
            }

            $account = $this->resolveOrCreateAccount(
                db: $db,
                tenantId: $tenantId,
                storedAccountId: $storedAccountId,
                authenticatedAccount: $authenticatedAccount,
                issuer: $storedIssuer,
                externalSubject: $externalSubject,
                email: $email,
                displayName: $displayName,
            );

            $workspace = $this->provisioner->ensurePersonalWorkspace($tenantId, $account['id']);
            $device = $this->insertDeviceAndConnection($db, $tenantId, $account['id'], $workspace['id'], $deviceName, $platform);
            $offlineGrant = $this->offlinePolicy->issueGrant(
                tenantId: $tenantId,
                deviceId: $device['device']['id'],
                workspaceId: $workspace['id'],
                profile: OfflineProfile::fromString($workspace['offline_profile']),
            );

            return [
                'account' => $account,
                'workspace' => $workspace,
                'device' => $device['device'],
                'connection' => $device['connection'],
                'offline_policy' => $offlineGrant,
            ];
        });
    }

    #[Override]
    public function registerDevice(
        string $tenantId,
        string $accountId,
        string $workspaceId,
        string $deviceName,
        string $platform = 'desktop',
    ): array {
        $deviceName = self::normalizeDeviceName($deviceName);
        $platform = self::normalizePlatform($platform);

        return $this->database->transaction(function (Connection $db) use ($tenantId, $accountId, $workspaceId, $deviceName, $platform): array {
            $membership = $this->provisioner->membership($tenantId, $accountId, $workspaceId);
            if ($membership === null || $membership['state'] !== 'active') {
                throw CloudProblem::notFound('workspace_not_found', 'Workspace not found or access denied.');
            }

            $workspace = $this->provisioner->findWorkspace($tenantId, $workspaceId);
            if ($workspace === null) {
                throw CloudProblem::notFound('workspace_not_found', 'Workspace not found.');
            }

            $result = $this->insertDeviceAndConnection($db, $tenantId, $accountId, $workspaceId, $deviceName, $platform);

            $this->offlinePolicy->issueGrant(
                tenantId: $tenantId,
                deviceId: $result['device']['id'],
                workspaceId: $workspaceId,
                profile: OfflineProfile::fromString($workspace['offline_profile']),
            );

            return $result['device'];
        });
    }

    #[Override]
    public function listDevices(string $tenantId, string $accountId, ?string $workspaceId = null): array
    {
        $query = $this->database->connection()
            ->table($this->schema->table('cloud_devices'))
            ->where('tenant_id', $tenantId)
            ->where('account_id', $accountId)
            ->orderBy('created_at')
            ->orderBy('id');

        if ($workspaceId !== null && $workspaceId !== '') {
            $query->where('workspace_id', $workspaceId);
        }

        $devices = [];
        foreach ($query->get() as $row) {
            $devices[] = $this->formatDeviceRow($row);
        }

        return $devices;
    }

    #[Override]
    public function revokeDevice(string $tenantId, string $deviceId, string $accountId): array
    {
        return $this->database->transaction(function (Connection $db) use ($tenantId, $deviceId, $accountId): array {
            $devicesTable = $this->schema->table('cloud_devices');
            $connectionsTable = $this->schema->table('cloud_connections');
            $grantsTable = $this->schema->table('cloud_offline_grants');

            $device = $db->table($devicesTable)
                ->where('tenant_id', $tenantId)
                ->where('id', $deviceId)
                ->where('account_id', $accountId)
                ->lockForUpdate()
                ->first();

            if (!$device instanceof stdClass || $device->revoked_at !== null) {
                throw CloudProblem::notFound('device_not_found', 'Active device not found.');
            }

            $now = CloudClock::now();
            $nowDb = CloudClock::formatDb($now);
            $nextGeneration = self::intVal($device->token_generation ?? null, 1) + 1;

            $db->table($devicesTable)
                ->where('tenant_id', $tenantId)
                ->where('id', $deviceId)
                ->where('account_id', $accountId)
                ->update([
                    'revoked_at' => $nowDb,
                    'token_generation' => $nextGeneration,
                    'updated_at' => $nowDb,
                ]);

            $db->table($connectionsTable)
                ->where('tenant_id', $tenantId)
                ->where('device_id', $deviceId)
                ->where('state', '!=', 'revoked')
                ->update([
                    'state' => 'revoked',
                    'revoked_at' => $nowDb,
                ]);

            $db->table($grantsTable)
                ->where('tenant_id', $tenantId)
                ->where('device_id', $deviceId)
                ->whereNull('revoked_at')
                ->update([
                    'revoked_at' => $nowDb,
                ]);

            return [
                'id' => $deviceId,
                'workspace_id' => self::str($device->workspace_id ?? null),
                'token_generation' => $nextGeneration,
                'revoked_at' => CloudClock::formatIso($now),
            ];
        });
    }

    #[Override]
    public function verifyDeviceToken(
        string $tenantId,
        string $accountId,
        string $deviceId,
        int $tokenGeneration,
    ): VerifiedCloudDevice {
        if ($deviceId === '' || $tokenGeneration < 1) {
            throw CloudProblem::unauthorized('device_credentials_required', 'Valid X-Vaulter-Device-Id and X-Vaulter-Token-Generation headers are required.');
        }

        $db = $this->database->connection();
        $device = $db->table($this->schema->table('cloud_devices'))
            ->where('tenant_id', $tenantId)
            ->where('id', $deviceId)
            ->where('account_id', $accountId)
            ->first();

        if (!$device instanceof stdClass) {
            throw CloudProblem::unauthorized('device_not_recognized', 'Device does not exist for the authenticated account.');
        }

        $storedGeneration = self::intVal($device->token_generation ?? null, 0);
        if ($device->revoked_at !== null || $storedGeneration !== $tokenGeneration) {
            throw CloudProblem::unauthorized('device_revoked', 'Device credentials have been revoked or superseded.');
        }

        $workspaceId = self::str($device->workspace_id ?? null);
        $membership = $this->provisioner->membership($tenantId, $accountId, $workspaceId);
        if ($membership === null || $membership['state'] !== 'active') {
            throw CloudProblem::forbidden('workspace_access_revoked', 'Workspace membership is no longer active.');
        }

        return new VerifiedCloudDevice(
            deviceId: $deviceId,
            tenantId: $tenantId,
            accountId: $accountId,
            workspaceId: $workspaceId,
            tokenGeneration: $storedGeneration,
            membershipRole: $membership['role'],
            name: self::str($device->name ?? null),
            platform: self::str($device->platform ?? null, 'desktop'),
        );
    }

    /**
     * @return array{
     *     device: array{
     *         id: string,
     *         tenant_id: string,
     *         account_id: string,
     *         workspace_id: string,
     *         name: string,
     *         platform: string,
     *         token_generation: int,
     *         revoked_at: ?string,
     *         last_seen_at: ?string,
     *         created_at: string,
     *     },
     *     connection: array{
     *         id: string,
     *         device_id: string,
     *         workspace_id: string,
     *         state: string,
     *         connected_at: string,
     *     },
     * }
     */
    private function insertDeviceAndConnection(
        Connection $db,
        string $tenantId,
        string $accountId,
        string $workspaceId,
        string $deviceName,
        string $platform,
    ): array {
        $now = CloudClock::now();
        $nowDb = CloudClock::formatDb($now);
        $deviceId = CloudIds::device();
        $connectionId = CloudIds::connection();

        $db->table($this->schema->table('cloud_devices'))->insert([
            'id' => $deviceId,
            'tenant_id' => $tenantId,
            'account_id' => $accountId,
            'workspace_id' => $workspaceId,
            'name' => $deviceName,
            'platform' => $platform,
            'token_generation' => 1,
            'revoked_at' => null,
            'last_seen_at' => $nowDb,
            'created_at' => $nowDb,
            'updated_at' => $nowDb,
        ]);

        $db->table($this->schema->table('cloud_connections'))->insert([
            'id' => $connectionId,
            'tenant_id' => $tenantId,
            'device_id' => $deviceId,
            'workspace_id' => $workspaceId,
            'state' => 'active',
            'connected_at' => $nowDb,
            'revoked_at' => null,
        ]);

        $isoNow = CloudClock::formatIso($now);

        return [
            'device' => [
                'id' => $deviceId,
                'tenant_id' => $tenantId,
                'account_id' => $accountId,
                'workspace_id' => $workspaceId,
                'name' => $deviceName,
                'platform' => $platform,
                'token_generation' => 1,
                'revoked_at' => null,
                'last_seen_at' => $isoNow,
                'created_at' => $isoNow,
            ],
            'connection' => [
                'id' => $connectionId,
                'device_id' => $deviceId,
                'workspace_id' => $workspaceId,
                'state' => 'active',
                'connected_at' => $isoNow,
            ],
        ];
    }

    /**
     * @return array{id: string, tenant_id: string, issuer: string, external_subject: string, email: string, display_name: string, status: string}
     */
    private function resolveOrCreateAccount(
        Connection $db,
        string $tenantId,
        ?string $storedAccountId,
        ?AuthenticatedCloudAccount $authenticatedAccount,
        string $issuer,
        ?string $externalSubject,
        ?string $email,
        ?string $displayName,
    ): array {
        $accountsTable = $this->schema->table('cloud_accounts');

        if ($storedAccountId !== null) {
            $existing = $db->table($accountsTable)
                ->where('tenant_id', $tenantId)
                ->where('id', $storedAccountId)
                ->first();

            if (!$existing instanceof stdClass) {
                throw CloudProblem::unauthorized('account_not_found', 'Authorized cloud account no longer exists.');
            }
            if (self::str($existing->status ?? null) !== 'active') {
                throw CloudProblem::forbidden('account_disabled', 'Cloud account is not active.');
            }

            return $this->formatAccountRow($existing);
        }

        if ($authenticatedAccount !== null) {
            return $authenticatedAccount->toArray();
        }

        $subject = trim((string) $externalSubject);
        $resolvedEmail = trim((string) $email);
        if ($subject === '' || $resolvedEmail === '') {
            throw CloudProblem::unauthorized('account_required', 'An authorized account or verified identity subject/email is required.');
        }

        $existing = $db->table($accountsTable)
            ->where('tenant_id', $tenantId)
            ->where('issuer', $issuer)
            ->where('external_subject', $subject)
            ->lockForUpdate()
            ->first();

        if ($existing instanceof stdClass) {
            if (self::str($existing->status ?? null) !== 'active') {
                throw CloudProblem::forbidden('account_disabled', 'Cloud account is not active.');
            }

            return $this->formatAccountRow($existing);
        }

        $now = CloudClock::formatDb(CloudClock::now());
        $accountId = CloudIds::account();
        $resolvedDisplayName = trim((string) $displayName);

        $db->table($accountsTable)->insert([
            'id' => $accountId,
            'tenant_id' => $tenantId,
            'issuer' => $issuer,
            'external_subject' => $subject,
            'email' => $resolvedEmail,
            'display_name' => $resolvedDisplayName !== '' ? $resolvedDisplayName : $resolvedEmail,
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [
            'id' => $accountId,
            'tenant_id' => $tenantId,
            'issuer' => $issuer,
            'external_subject' => $subject,
            'email' => $resolvedEmail,
            'display_name' => $resolvedDisplayName !== '' ? $resolvedDisplayName : $resolvedEmail,
            'status' => 'active',
        ];
    }

    private static function normalizeDeviceName(string $name): string
    {
        $trimmed = trim($name);
        if ($trimmed === '' || mb_strlen($trimmed) > 255) {
            throw CloudProblem::unprocessable('invalid_device', 'Device name must be between 1 and 255 characters.');
        }

        return $trimmed;
    }

    private static function normalizePlatform(string $platform): string
    {
        $trimmed = strtolower(trim($platform));
        if ($trimmed === '') {
            return 'desktop';
        }
        if (mb_strlen($trimmed) > 64 || preg_match('/^[a-z0-9._-]+$/D', $trimmed) !== 1) {
            throw CloudProblem::unprocessable('invalid_platform', 'Device platform must be a valid identifier up to 64 characters.');
        }

        return $trimmed;
    }

    /**
     * @return array{
     *     id: string,
     *     tenant_id: string,
     *     account_id: string,
     *     workspace_id: string,
     *     name: string,
     *     platform: string,
     *     token_generation: int,
     *     revoked_at: ?string,
     *     last_seen_at: ?string,
     *     created_at: string,
     * }
     */
    private function formatDeviceRow(stdClass $row): array
    {
        return [
            'id' => self::str($row->id ?? null),
            'tenant_id' => self::str($row->tenant_id ?? null),
            'account_id' => self::str($row->account_id ?? null),
            'workspace_id' => self::str($row->workspace_id ?? null),
            'name' => self::str($row->name ?? null),
            'platform' => self::str($row->platform ?? null, 'desktop'),
            'token_generation' => self::intVal($row->token_generation ?? null, 1),
            'revoked_at' => $row->revoked_at !== null ? CloudClock::formatIso(CloudClock::parse($row->revoked_at)) : null,
            'last_seen_at' => $row->last_seen_at !== null ? CloudClock::formatIso(CloudClock::parse($row->last_seen_at)) : null,
            'created_at' => CloudClock::formatIso(CloudClock::parse($row->created_at ?? null)),
        ];
    }

    /**
     * @return array{id: string, tenant_id: string, issuer: string, external_subject: string, email: string, display_name: string, status: string}
     */
    private function formatAccountRow(stdClass $row): array
    {
        return [
            'id' => self::str($row->id ?? null),
            'tenant_id' => self::str($row->tenant_id ?? null),
            'issuer' => self::str($row->issuer ?? null),
            'external_subject' => self::str($row->external_subject ?? null),
            'email' => self::str($row->email ?? null),
            'display_name' => self::str($row->display_name ?? null),
            'status' => self::str($row->status ?? null, 'active'),
        ];
    }

    private static function str(mixed $value, string $default = ''): string
    {
        return is_string($value) ? $value : (is_int($value) ? (string) $value : $default);
    }

    private static function intVal(mixed $value, int $default = 0): int
    {
        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : $default);
    }
}
