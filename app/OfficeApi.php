<?php

declare(strict_types=1);

namespace App;

use PDO;

final readonly class OfficeApi
{
    public function __construct(private PDO $db) {}

    /** @return array{int, array} The account is supplied by the authenticated server, never by the body. */
    public function handle(string $method, string $path, string $account, array $body = []): array
    {
        if ($account === '') {
            return [401, ['error_code' => 'session_required']];
        }

        foreach (require __DIR__.'/../routes/office.php' as $route) {
            $pattern = preg_replace('/\{\w+\}/', '([a-zA-Z0-9_.-]+)', $route['path']);
            if ($method !== $route['method'] || !preg_match('#^'.$pattern.'$#D', $path, $matches)) {
                continue;
            }

            $id = $matches[1] ?? '';
            $membership = " FROM memberships m JOIN workspaces w ON m.workspace_id=w.id
                WHERE m.account_id=? AND m.state='active'";
            switch ($route['handler']) {
                case 'listWorkspaces':
                    $query = $this->db->prepare('SELECT w.id, w.kind, w.drive_id, m.role, m.rights_version'.$membership.' ORDER BY w.id');
                    $query->execute([$account]);
                    return [200, ['workspaces' => $query->fetchAll()]];
                case 'workspaceCapabilities':
                    $query = $this->db->prepare('SELECT w.id, w.drive_id, m.rights_version'.$membership.' AND w.id=?');
                    $query->execute([$account, $id]);
                    $row = $query->fetch();
                    return !$row ? self::missing() : [200, [
                        'workspace_id' => $id, 'drives' => [$row['drive_id']],
                        'rights_version' => $row['rights_version'], 'protocol_versions' => ['v1'],
                    ]];
                case 'registerDevice':
                    if (!is_string($body['workspace_id'] ?? null) || !is_string($body['name'] ?? null)
                        || trim($body['name']) === '' || strlen($body['name']) > 255) {
                        return [422, ['error_code' => 'invalid_device']];
                    }
                    $query = $this->db->prepare('INSERT INTO devices (id,account_id,workspace_id,name,created_at)
                        SELECT ?,m.account_id,w.id,?,current_timestamp'.$membership.' AND w.id=?
                        RETURNING id, workspace_id, name, token_generation');
                    $query->execute(['dev_'.bin2hex(random_bytes(16)), $body['name'], $account, $body['workspace_id']]);
                    $row = $query->fetch();
                    return $row ? [201, $row] : self::missing();
                case 'revokeDevice':
                    $query = $this->db->prepare("WITH revoked AS (
                          UPDATE devices SET revoked_at=current_timestamp, token_generation=token_generation+1
                          WHERE id=? AND account_id=? AND revoked_at IS NULL RETURNING id,token_generation
                        ), disconnected AS (
                          UPDATE connections SET state='revoked', revoked_at=current_timestamp
                          WHERE device_id IN (SELECT id FROM revoked)
                        ), invalidated AS (
                          UPDATE offline_grants SET revoked_at=extract(epoch from now())::bigint
                          WHERE device_id IN (SELECT id FROM revoked) AND revoked_at IS NULL
                        ) SELECT * FROM revoked");
                    $query->execute([$id, $account]);
                    $row = $query->fetch();
                    return $row ? [200, $row] : self::missing();
                case 'deviceOfflinePolicy':
                    $query = $this->db->prepare("SELECT g.profile, g.offline_until, g.policy_version
                        FROM devices d JOIN offline_grants g ON d.id=g.device_id AND d.workspace_id=g.workspace_id
                        JOIN memberships m ON d.account_id=m.account_id AND d.workspace_id=m.workspace_id
                        WHERE d.id=? AND d.account_id=? AND d.revoked_at IS NULL AND m.state='active'
                        AND g.revoked_at IS NULL ORDER BY g.created_at DESC, g.id DESC LIMIT 1");
                    $query->execute([$id, $account]);
                    $row = $query->fetch();
                    return $row ? [200, $row] : self::missing();
                default:
                    return [503, ['error_code' => 'sync_host_unavailable']];
            }
        }
        return self::missing();
    }

    private static function missing(): array
    {
        return [404, ['error_code' => 'not_found']];
    }
}
