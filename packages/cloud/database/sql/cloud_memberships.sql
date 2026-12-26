CREATE TABLE v_cloud_memberships (
    id varchar(64) PRIMARY KEY,
    tenant_id varchar(64) NOT NULL,
    workspace_id varchar(64) NOT NULL REFERENCES v_cloud_workspaces(id) ON DELETE CASCADE,
    account_id varchar(64) NOT NULL REFERENCES v_cloud_accounts(id) ON DELETE CASCADE,
    role text NOT NULL CHECK (role IN ('owner', 'admin', 'editor', 'viewer')),
    state text NOT NULL DEFAULT 'active' CHECK (state IN ('active', 'suspended', 'revoked')),
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (workspace_id, account_id)
);
CREATE INDEX v_cloud_memberships_workspace_fk_idx ON v_cloud_memberships (workspace_id);
CREATE INDEX v_cloud_memberships_account_fk_idx ON v_cloud_memberships (account_id);
CREATE INDEX v_cloud_memberships_tenant_account_state_idx ON v_cloud_memberships (tenant_id, account_id, state);
