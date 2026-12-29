CREATE TABLE v_cloud_sync_generations (
    id varchar(64) PRIMARY KEY,
    tenant_id varchar(64) NOT NULL,
    workspace_id varchar(64) NOT NULL REFERENCES v_cloud_workspaces(id) ON DELETE CASCADE,
    generation bigint NOT NULL CHECK (generation >= 1),
    reason text NOT NULL DEFAULT 'initial',
    snapshot_id text NULL,
    last_receipt_seq bigint NOT NULL DEFAULT 0 CHECK (last_receipt_seq >= 0),
    active boolean NOT NULL DEFAULT true,
    activated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (workspace_id, generation)
);
CREATE INDEX v_cloud_sync_generations_workspace_fk_idx ON v_cloud_sync_generations (workspace_id);
CREATE INDEX v_cloud_sync_generations_tenant_ws_active_idx ON v_cloud_sync_generations (tenant_id, workspace_id, active);
