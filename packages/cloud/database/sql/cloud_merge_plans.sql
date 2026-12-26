CREATE TABLE v_cloud_merge_plans (
    id varchar(64) PRIMARY KEY,
    tenant_id varchar(64) NOT NULL,
    workspace_id varchar(64) NOT NULL REFERENCES v_cloud_workspaces(id) ON DELETE CASCADE,
    device_id varchar(64) NOT NULL REFERENCES v_cloud_devices(id) ON DELETE CASCADE,
    actor_account_id varchar(64) NOT NULL REFERENCES v_cloud_accounts(id) ON DELETE CASCADE,
    resource_id varchar(255) NOT NULL,
    profile_id varchar(64) NOT NULL DEFAULT 'snapshot',
    base_revision varchar(255) NOT NULL,
    expected_remote varchar(255) NOT NULL,
    plan_digest varchar(128) NOT NULL,
    plan_json jsonb NOT NULL,
    state text NOT NULL DEFAULT 'previewed' CHECK (state IN ('previewed', 'committed', 'expired')),
    committed_revision varchar(255) NULL,
    expires_at timestamptz NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX v_cloud_merge_plans_workspace_fk_idx ON v_cloud_merge_plans (workspace_id);
CREATE INDEX v_cloud_merge_plans_device_fk_idx ON v_cloud_merge_plans (device_id);
CREATE INDEX v_cloud_merge_plans_actor_account_fk_idx ON v_cloud_merge_plans (actor_account_id);
CREATE INDEX v_cloud_merge_plans_tenant_ws_state_idx ON v_cloud_merge_plans (tenant_id, workspace_id, state, expires_at);
