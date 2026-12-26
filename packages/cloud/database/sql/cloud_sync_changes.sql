CREATE TABLE v_cloud_sync_changes (
    seq bigserial PRIMARY KEY,
    tenant_id varchar(64) NOT NULL,
    workspace_id varchar(64) NOT NULL REFERENCES v_cloud_workspaces(id) ON DELETE CASCADE,
    generation bigint NOT NULL CHECK (generation >= 1),
    resource_id varchar(255) NOT NULL,
    parent_id varchar(255) NULL,
    change_type varchar(64) NOT NULL,
    revision varchar(255) NOT NULL,
    payload_json jsonb NOT NULL,
    occurred_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX v_cloud_sync_changes_workspace_fk_idx ON v_cloud_sync_changes (workspace_id);
CREATE INDEX v_cloud_sync_changes_feed_idx ON v_cloud_sync_changes (tenant_id, workspace_id, generation, seq);
CREATE INDEX v_cloud_sync_changes_resource_idx ON v_cloud_sync_changes (tenant_id, workspace_id, resource_id, seq);
