CREATE TABLE v_cloud_connections (
    id varchar(64) PRIMARY KEY,
    tenant_id varchar(64) NOT NULL,
    device_id varchar(64) NOT NULL REFERENCES v_cloud_devices(id) ON DELETE CASCADE,
    workspace_id varchar(64) NOT NULL REFERENCES v_cloud_workspaces(id) ON DELETE CASCADE,
    state text NOT NULL DEFAULT 'active' CHECK (state IN ('active', 'suspended', 'revoked')),
    connected_at timestamptz NOT NULL DEFAULT now(),
    revoked_at timestamptz NULL
);
CREATE INDEX v_cloud_connections_device_fk_idx ON v_cloud_connections (device_id);
CREATE INDEX v_cloud_connections_workspace_fk_idx ON v_cloud_connections (workspace_id);
CREATE INDEX v_cloud_connections_tenant_device_ws_idx ON v_cloud_connections (tenant_id, device_id, workspace_id);
