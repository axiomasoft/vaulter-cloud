# Cloud Recovery and Offline Operations Runbook (SY05)

## Offline Profiles

| Profile | Persistent local copy by default | Offline lease |
| --- | --- | --- |
| `local-only` | enabled | unrestricted local |
| `personal-cloud` | enabled | bounded by `offline_until` and `policy_version` |
| `company-online` | disabled | disallowed offline (`ttl = 0`) |
| `company-offline` | disabled | bounded by `offline_until`, `policy_version`, and device grant |

- On permission or policy change, `policy_version` is incremented and access is denied immediately when online.
- If the local clock is untrusted while offline, protected offline access requires re-authentication.
- After `offline_until` expires, reading and uploading are blocked until the server re-validates the grant.
- Independent user-exported copies are not treated as managed cache.

## Snapshot Restore & Sync Generations

1. Restore the consistent set of PostgreSQL, object storage, and receipt checkpoints on an isolated server.
2. Increment the workspace `generation` via `RestoreGeneration::restoreFromSnapshot()`.
3. Compare each device's `clientGeneration` and pending outbox tail against server generation and known receipts.
4. Block disputed stale tails (`blocked_operations`) and require clients to re-read the change feed (`must_reread_feed = true`).
5. Never allow restoring an older database to replay previously executed commands.

## Local Revocation Purge

When access is lost or a device is revoked:
- Clear search index results, notifications, and assistant fragments, including across other app processes.
- In Rust (`office-jobs`), `SearchIndex::purge_workspace()` removes all entries and queued jobs for the revoked workspace.

## Rollback Procedure

1. Suspend issuing new offline grants.
2. Disable new connections and writes while preserving read access to authorized data and recovery endpoints.
3. Re-enable server reads and writes only after rights reconciliation and divergence resolution.

## Pilot Gate (RPO / RTO)

Until RPO/RTO targets are formally approved and verified on an isolated staging stand, cloud sync remains in closed pilot.
