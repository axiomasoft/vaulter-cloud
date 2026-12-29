<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Schema;

use InvalidArgumentException;
use LogicException;
use Override;
use RuntimeException;
use Vaulter\Schema\HostKeyColumns;
use Vaulter\Schema\ModuleSchema;
use Vaulter\Schema\SchemaHelpers;
use Vaulter\Schema\ValueObjects\KeyColumnExpectation;

final readonly class CloudSchema implements ModuleSchema
{
    /** @var list<string> */
    public const array ENTITIES = [
        'cloud_accounts',
        'cloud_workspaces',
        'cloud_memberships',
        'cloud_oauth_requests',
        'cloud_devices',
        'cloud_connections',
        'cloud_offline_grants',
        'cloud_sync_generations',
        'cloud_receipt_checkpoints',
        'cloud_sync_commands',
        'cloud_sync_changes',
        'cloud_merge_plans',
    ];

    public function __construct(private SchemaHelpers $schema) {}

    /** @return list<string> */
    #[Override]
    public function entities(): array
    {
        return self::ENTITIES;
    }

    /** @return list<KeyColumnExpectation> */
    #[Override]
    public function keyColumns(): array
    {
        return array_map(
            static fn (string $entity): KeyColumnExpectation => new KeyColumnExpectation($entity, 'tenant_id', 'HK'),
            self::ENTITIES,
        );
    }

    #[Override]
    public function create(string $entity): void
    {
        if (!in_array($entity, self::ENTITIES, true)) {
            throw new InvalidArgumentException('Unknown Cloud table '.$entity);
        }

        $rawSql = file_get_contents(dirname(__DIR__, 2).'/database/sql/'.$entity.'.sql');
        if ($rawSql === false) {
            throw new RuntimeException('Missing Cloud SQL definition '.$entity);
        }

        $db = $this->schema->dbConnection();
        $sql = $rawSql;
        $driver = $db->getDriverName();

        if ($driver === 'pgsql') {
            $db->statement("SET LOCAL lock_timeout = '2s'");
            $db->statement("SET LOCAL statement_timeout = '15s'");
            $hostKeyType = HostKeyColumns::sqlType('pgsql');
            $sql = str_replace('tenant_id varchar(64)', 'tenant_id '.$hostKeyType, $sql);
        } elseif ($driver === 'sqlite') {
            $sql = str_replace(
                [
                    'bigserial PRIMARY KEY',
                    'DEFAULT now()',
                    'timestamptz',
                    'jsonb',
                    'boolean NOT NULL DEFAULT true',
                    "fingerprint ~ '^[0-9a-f]{64}$'",
                ],
                [
                    'INTEGER PRIMARY KEY AUTOINCREMENT',
                    'DEFAULT CURRENT_TIMESTAMP',
                    'text',
                    'text',
                    'integer NOT NULL DEFAULT 1',
                    "length(fingerprint) = 64 AND fingerprint NOT GLOB '*[^0-9a-f]*'",
                ],
                $sql,
            );
        } else {
            throw new LogicException('Vaulter Cloud requires PostgreSQL or SQLite.');
        }

        $replaced = preg_replace_callback('/\bv_(\w+)/', fn (array $match): string => $this->schema->table($match[1]), $sql);
        $sql = is_string($replaced) ? $replaced : $sql;

        foreach (array_filter(array_map(trim(...), explode(';', $sql)), static fn (string $statement): bool => $statement !== '') as $statement) {
            $db->statement($statement);
        }
    }

    #[Override]
    public function drop(string $entity): void
    {
        $this->schema->schemaConnection()->dropIfExists($this->schema->table($entity));
    }
}
