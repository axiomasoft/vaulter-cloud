# Vaulter Cloud (`axiomasoft/vaulter-cloud`)

Canonical Laravel 13 / Vaulter Cloud Sync & Device Control Plane package (`Vaulter\Cloud\`).

## Architecture

- **Package**: `packages/cloud` (`axiomasoft/vaulter-cloud`, `Vaulter\Cloud\`)
- **Provider & Module**: [`VaulterCloudServiceProvider`](packages/cloud/src/VaulterCloudServiceProvider.php) offers [`CloudModule`](packages/cloud/src/CloudModule.php) (`id: 'cloud'`, `Activation::Auto`, `requires: ['core' => '^1.0', 'drive' => '^1.0', 'documents' => '^1.0']`, `tablePrefix: 'v_'`, Octane-safe `scoped()` bindings in [`CloudBindings`](packages/cloud/src/CloudBindings.php), `RouteLabelSource` telemetry slot, and `vaulter-cloud:prune` maintenance command).
- **Schema (`v_cloud_*`)**: 12 PostgreSQL 18+ and SQLite tables managed via [`CloudSchema`](packages/cloud/src/Schema/CloudSchema.php), [`CloudSchemaSets`](packages/cloud/src/Schema/CloudSchemaSets.php), and Laravel migrations, every table tenant-scoped (`tenant_id`), using `TIMESTAMPTZ`, with a non-partial covering index on every foreign key.
- **Security**:
  - Canonical Laravel authentication via `RoutesOptions::authenticatedMiddleware()` (zero trust in `$_SERVER['REMOTE_USER']` or client-supplied identity/permission flags).
  - Sync plane device verification (`VerifyCloudDeviceToken`) enforcing `X-Vaulter-Device-Id` + `X-Vaulter-Token-Generation` against `v_cloud_devices` (`401 device_revoked` on revoked or stale token generations).
  - Explicit request byte ceiling (`EnforceCloudBodyLimit`) returning RFC 9457 `413 payload_too_large`.
  - Persisted single-use OAuth 2.0 PKCE S256 (`v_cloud_oauth_requests`) with strict `redirect_uri` allowlist validation.
  - Multi-workspace HMAC-SHA256 signed offline policy leases keyed by `(tenant_id, device_id, workspace_id)`.
  - RFC 9457 `application/problem+json` error envelopes with `Cache-Control: private, no-store` and `X-Vaulter-Api-Version: 1`.

## HTTP API (`contracts/http-v1.yaml`)

Mounted under `config('vaulter-cloud.prefix', 'api/vaulter-cloud/v1')` (with optional legacy `/office/v1` + `/sync/v1` aliases via `VAULTER_CLOUD_LEGACY_ALIASES=true`):

### Office Control Plane (`/office/...`)
- `POST /office/oauth/authorize` — start persisted PKCE S256 authorization
- `POST /office/oauth/token` — exchange PKCE verifier for enrolled device, personal workspace, Vaulter Drive, connection, and signed offline grant
- `GET /office/workspaces` — list active workspaces for the authenticated account
- `POST /office/workspaces/personal` — idempotently provision personal workspace + backing Vaulter Drive (`v_drives`)
- `GET /office/workspaces/{workspace}/capabilities` — drives, rights/policy versions, sync generation, protocol versions, and `offline` capabilities
- `GET /office/devices`, `POST /office/devices`, `DELETE /office/devices/{device}` — list, register, and atomically revoke devices (bumping `token_generation` and invalidating connections & offline grants)
- `GET /office/devices/{device}/offline-policy` — read signed offline lease grant
- `PUT /office/workspaces/{workspace}/offline-policy` — update workspace profile (`local-only | personal-cloud | company-online | company-offline`) and bump `policy_version`

### Sync Plane (`/sync/...`)
- `POST /sync/commands` — idempotent command ledger (`(tenant_id, workspace_id, operation_id)` + SHA-256 payload digest verification, `If-Match`/`X-Vaulter-If-Match` -> `412 stale_remote`, generation guard -> `409 generation_mismatch`)
- `GET /sync/operations/{operationId}` — tenant+workspace scoped operation receipt status
- `GET /sync/changes` — cursor-based delta change feed (`?cursor=&limit=&generation=`)
- `GET /sync/recovery/status`, `POST /sync/recovery/restore` — active sync generation status, pending queue classification against `v_cloud_receipt_checkpoints`, and snapshot restore generation advance
- `POST /sync/merge/preview`, `GET /sync/merge/plans/{plan}`, `POST /sync/merge/plans/{plan}/commit` — persisted, HMAC-signed, TTL-bounded merge plans bound to `(tenant, workspace, device, actor)` with conditional `If-Match` commit

## Verification

```bash
composer validate --no-check-publish --no-check-version --strict --no-interaction
composer lint:check
composer analyse
composer refactor:check
composer test
composer test:types

# PostgreSQL 18.7 verification
DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5432 DB_DATABASE=vaulter_cloud_test DB_USERNAME=vaulter DB_PASSWORD=vaulter php scripts/ci/migrate-postgres.php
PGPASSWORD=vaulter psql -h 127.0.0.1 -U vaulter -d vaulter_cloud_test -v ON_ERROR_STOP=1 -f scripts/ci/unindexed-fks.sql
DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5432 DB_DATABASE=vaulter_cloud_test DB_USERNAME=vaulter DB_PASSWORD=vaulter composer test
```
