<?php

declare(strict_types=1);

/**
 * Migration 0001_01_01_000102_create_cloud_sync_generations
 * Creates cloud_sync_generations, offline_grants, and sync_receipt_checkpoints tables (SY05).
 */
return [
    'up' => [
        'CREATE TABLE IF NOT EXISTS cloud_sync_generations (
            id TEXT PRIMARY KEY,
            workspace_id TEXT NOT NULL,
            generation INTEGER NOT NULL,
            source_snapshot_id TEXT NULL,
            active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL,
            UNIQUE (workspace_id, generation)
        )',
        'CREATE TABLE IF NOT EXISTS offline_grants (
            id TEXT PRIMARY KEY,
            device_id TEXT NOT NULL,
            workspace_id TEXT NOT NULL,
            profile TEXT NOT NULL,
            offline_until INTEGER NOT NULL,
            policy_version INTEGER NOT NULL,
            revoked_at INTEGER NULL,
            created_at INTEGER NOT NULL
        )',
        'CREATE TABLE IF NOT EXISTS sync_receipt_checkpoints (
            id TEXT PRIMARY KEY,
            workspace_id TEXT NOT NULL,
            generation INTEGER NOT NULL,
            last_receipt_seq INTEGER NOT NULL,
            created_at INTEGER NOT NULL
        )',
    ],
    'down' => [
        'DROP TABLE IF EXISTS sync_receipt_checkpoints',
        'DROP TABLE IF EXISTS offline_grants',
        'DROP TABLE IF EXISTS cloud_sync_generations',
    ],
];
