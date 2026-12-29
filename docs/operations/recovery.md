# Vaulter Cloud Recovery and Offline Operations Runbook

## Offline Profiles

All workspace offline policies and signed device grants (`v_cloud_offline_grants`, keyed per `(tenant_id, device_id, workspace_id)`) strictly enforce the canonical `OfflineProfile` enum:

| Profile | Persistent local copy by default | Offline lease |
| --- | --- | --- |
| `local-only` | enabled | bounded by `expires_at` (`offline_until`) and `policy_version` |
| `personal-cloud` | enabled | bounded by `expires_at` (`offline_until`) and `policy_version` |
| `company-online` | disabled | disallowed offline (`ttl = 0`) |
| `company-offline` | disabled | bounded by `expires_at` (`offline_until`), `policy_version`, and HMAC-SHA256 device grant |

- Every offline grant is HMAC-SHA256 signed (`OfflineGrantSigner`) using `vaulter-cloud.offline_grant_secret` (falling back to `app.key`) and verified in constant time (`hash_equals`).
- On policy change (`PUT /api/vaulter-cloud/v1/office/workspaces/{workspace}/offline-policy`), `v_cloud_workspaces.policy_version` is incremented atomically and active grants for prior versions are revoked immediately.
- On device revocation (`DELETE /api/vaulter-cloud/v1/office/devices/{device}`), `v_cloud_devices.revoked_at` is set, `token_generation` is incremented, all `v_cloud_connections` are revoked, and all `v_cloud_offline_grants` for the device are revoked inside a single `VaulterDatabase::transaction()`.
- Any subsequent `/sync/*` request carrying a revoked device or stale `X-Vaulter-Token-Generation` is immediately rejected with RFC 9457 `401 device_revoked`.
- If the local device clock is untrusted while offline (`clockTrusted = false`), access is denied with `untrusted_clock` and re-authentication is required.

## Snapshot Restore & Sync Generations

1. Restore the consistent set of PostgreSQL (`v_cloud_*`, `v_drives`, `v_nodes`, `v_documents`), object storage, and receipt checkpoints on an isolated recovery host.
2. Advance the workspace sync generation atomically via `POST /api/vaulter-cloud/v1/sync/recovery/restore` (owner/admin role required) or `RestoreGeneration::restoreFromSnapshot()`. This deactivates the prior generation in `v_cloud_sync_generations` and activates `generation + 1`.
3. Clients poll `GET /api/vaulter-cloud/v1/sync/recovery/status?client_generation=<n>&pending_operations=<ids>` to classify pending operations against `v_cloud_receipt_checkpoints`:
   - `already_receipted`: confirmed operations already present in the restored checkpoint ledger.
   - `blocked_operations`: disputed stale operations from older generations that must not be replayed automatically.
   - `must_reread_feed = true`: clients must reset their delta cursor and pull from `GET /api/vaulter-cloud/v1/sync/changes` on the new generation.
4. Any write to `POST /api/vaulter-cloud/v1/sync/commands` or `POST /api/vaulter-cloud/v1/sync/merge/plans/{plan}/commit` presenting an older generation is rejected with `409 generation_mismatch`.

## Periodic State Pruning

Schedule `php artisan vaulter-cloud:prune` to clean up expired OAuth PKCE requests (`v_cloud_oauth_requests`), expired/old merge plans (`v_cloud_merge_plans`), historical command receipts and checkpoints beyond the configured retention window, and expired/revoked offline grants inside a single transactional pass.

## Rollback Procedure

1. Suspend issuing new offline grants by switching target workspaces to `company-online` (`PUT /office/workspaces/{workspace}/offline-policy`), bumping `policy_version`.
2. Revoke compromised devices via `DELETE /office/devices/{device}` so `VerifyCloudDeviceToken` rejects sync traffic immediately.
3. Re-enable normal sync traffic only after workspace generation reconciliation and rights verification complete.
