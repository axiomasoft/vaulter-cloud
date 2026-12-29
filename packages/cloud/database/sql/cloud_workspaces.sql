CREATE TABLE v_cloud_workspaces (
    id varchar(64) PRIMARY KEY,
    tenant_id varchar(64) NOT NULL,
    owner_account_id varchar(64) NOT NULL REFERENCES v_cloud_accounts(id) ON DELETE CASCADE,
    drive_id varchar(64) NOT NULL,
    kind text NOT NULL DEFAULT 'personal' CHECK (kind IN ('personal', 'team', 'organization')),
    name text NOT NULL DEFAULT '',
    rights_version bigint NOT NULL DEFAULT 1 CHECK (rights_version >= 1),
    policy_version bigint NOT NULL DEFAULT 1 CHECK (policy_version >= 1),
    offline_profile text NOT NULL DEFAULT 'personal-cloud' CHECK (offline_profile IN ('local-only', 'personal-cloud', 'company-online', 'company-offline')),
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX v_cloud_workspaces_personal_owner_uidx ON v_cloud_workspaces (tenant_id, owner_account_id) WHERE kind = 'personal';
CREATE INDEX v_cloud_workspaces_owner_account_fk_idx ON v_cloud_workspaces (owner_account_id);
CREATE INDEX v_cloud_workspaces_tenant_drive_idx ON v_cloud_workspaces (tenant_id, drive_id);
