CREATE TABLE v_cloud_offline_grants (
    id varchar(64) PRIMARY KEY,
    tenant_id varchar(64) NOT NULL,
    device_id varchar(64) NOT NULL REFERENCES v_cloud_devices(id) ON DELETE CASCADE,
    workspace_id varchar(64) NOT NULL REFERENCES v_cloud_workspaces(id) ON DELETE CASCADE,
    profile text NOT NULL CHECK (profile IN ('local-only', 'personal-cloud', 'company-online', 'company-offline')),
    policy_version bigint NOT NULL CHECK (policy_version >= 1),
    issued_at timestamptz NOT NULL,
    expires_at timestamptz NOT NULL,
    revoked_at timestamptz NULL,
    signature varchar(128) NOT NULL,
    CHECK (expires_at >= issued_at)
);
CREATE INDEX v_cloud_offline_grants_device_fk_idx ON v_cloud_offline_grants (device_id);
CREATE INDEX v_cloud_offline_grants_workspace_fk_idx ON v_cloud_offline_grants (workspace_id);
CREATE INDEX v_cloud_offline_grants_device_ws_idx ON v_cloud_offline_grants (tenant_id, device_id, workspace_id, issued_at);
CREATE INDEX v_cloud_offline_grants_expires_idx ON v_cloud_offline_grants (expires_at);
