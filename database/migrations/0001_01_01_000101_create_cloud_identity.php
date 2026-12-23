<?php

declare(strict_types=1);

/**
 * Migration 0001_01_01_000101_create_cloud_identity
 * Creates accounts, memberships, workspaces, devices, and connections tables.
 */
return [
    'up' => [
        'CREATE TABLE IF NOT EXISTS accounts (
            id TEXT PRIMARY KEY,
            issuer TEXT NOT NULL,
            subject TEXT NOT NULL,
            email TEXT NOT NULL,
            email_verified_at TEXT NULL,
            created_at TEXT NOT NULL,
            UNIQUE (issuer, subject)
        )',
        'CREATE TABLE IF NOT EXISTS workspaces (
            id TEXT PRIMARY KEY,
            owner_account_id TEXT NOT NULL,
            tenant_id TEXT NOT NULL,
            kind TEXT NOT NULL DEFAULT \'personal\',
            drive_id TEXT NOT NULL,
            created_at TEXT NOT NULL,
            UNIQUE (owner_account_id, kind),
            FOREIGN KEY (owner_account_id) REFERENCES accounts(id)
        )',
        'CREATE TABLE IF NOT EXISTS memberships (
            id TEXT PRIMARY KEY,
            account_id TEXT NOT NULL,
            workspace_id TEXT NOT NULL,
            role TEXT NOT NULL,
            state TEXT NOT NULL,
            rights_version INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL,
            UNIQUE (account_id, workspace_id),
            FOREIGN KEY (account_id) REFERENCES accounts(id),
            FOREIGN KEY (workspace_id) REFERENCES workspaces(id)
        )',
        'CREATE TABLE IF NOT EXISTS devices (
            id TEXT PRIMARY KEY,
            account_id TEXT NOT NULL,
            workspace_id TEXT NOT NULL,
            name TEXT NOT NULL,
            token_generation INTEGER NOT NULL DEFAULT 1,
            revoked_at TEXT NULL,
            created_at TEXT NOT NULL,
            FOREIGN KEY (account_id) REFERENCES accounts(id),
            FOREIGN KEY (workspace_id) REFERENCES workspaces(id)
        )',
        'CREATE TABLE IF NOT EXISTS connections (
            id TEXT PRIMARY KEY,
            account_id TEXT NOT NULL,
            workspace_id TEXT NOT NULL,
            device_id TEXT NOT NULL,
            mode TEXT NOT NULL,
            state TEXT NOT NULL,
            revoked_at TEXT NULL,
            created_at TEXT NOT NULL,
            FOREIGN KEY (account_id) REFERENCES accounts(id),
            FOREIGN KEY (workspace_id) REFERENCES workspaces(id),
            FOREIGN KEY (device_id) REFERENCES devices(id)
        )',
    ],
    'down' => [
        'DROP TABLE IF EXISTS connections',
        'DROP TABLE IF EXISTS devices',
        'DROP TABLE IF EXISTS memberships',
        'DROP TABLE IF EXISTS workspaces',
        'DROP TABLE IF EXISTS accounts',
    ],
];
