CREATE TABLE v_cloud_sync_commands (
    id varchar(64) PRIMARY KEY,
    tenant_id varchar(64) NOT NULL,
    workspace_id varchar(64) NOT NULL REFERENCES v_cloud_workspaces(id) ON DELETE CASCADE,
    device_id varchar(64) NOT NULL REFERENCES v_cloud_devices(id) ON DELETE CASCADE,
    operation_id varchar(255) NOT NULL,
    fingerprint varchar(64) NOT NULL CHECK (fingerprint ~ '^[0-9a-f]{64}$'),
    command_type varchar(64) NOT NULL,
    resource_id varchar(255) NOT NULL,
    expected_remote varchar(255) NULL,
    generation bigint NOT NULL CHECK (generation >= 1),
    state text NOT NULL CHECK (state IN ('applied', 'rejected', 'expired')),
    result_revision varchar(255) NULL,
    receipt_json jsonb NOT NULL,
    error_code varchar(64) NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (tenant_id, workspace_id, operation_id)
);
CREATE INDEX v_cloud_sync_commands_workspace_fk_idx ON v_cloud_sync_commands (workspace_id);
CREATE INDEX v_cloud_sync_commands_device_fk_idx ON v_cloud_sync_commands (device_id);
CREATE INDEX v_cloud_sync_commands_tenant_ws_resource_idx ON v_cloud_sync_commands (tenant_id, workspace_id, resource_id, created_at);
CREATE INDEX v_cloud_sync_commands_created_idx ON v_cloud_sync_commands (created_at);
