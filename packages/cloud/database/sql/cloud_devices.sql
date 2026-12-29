CREATE TABLE v_cloud_devices (
    id varchar(64) PRIMARY KEY,
    tenant_id varchar(64) NOT NULL,
    account_id varchar(64) NOT NULL REFERENCES v_cloud_accounts(id) ON DELETE CASCADE,
    workspace_id varchar(64) NOT NULL REFERENCES v_cloud_workspaces(id) ON DELETE CASCADE,
    name varchar(255) NOT NULL,
    platform varchar(64) NOT NULL DEFAULT 'desktop',
    token_generation bigint NOT NULL DEFAULT 1 CHECK (token_generation >= 1),
    revoked_at timestamptz NULL,
    last_seen_at timestamptz NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX v_cloud_devices_account_fk_idx ON v_cloud_devices (account_id);
CREATE INDEX v_cloud_devices_workspace_fk_idx ON v_cloud_devices (workspace_id);
CREATE INDEX v_cloud_devices_tenant_account_idx ON v_cloud_devices (tenant_id, account_id, revoked_at);
CREATE INDEX v_cloud_devices_tenant_workspace_idx ON v_cloud_devices (tenant_id, workspace_id, revoked_at);
