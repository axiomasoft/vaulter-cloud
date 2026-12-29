CREATE TABLE v_cloud_receipt_checkpoints (
    id varchar(64) PRIMARY KEY,
    tenant_id varchar(64) NOT NULL,
    workspace_id varchar(64) NOT NULL REFERENCES v_cloud_workspaces(id) ON DELETE CASCADE,
    generation bigint NOT NULL CHECK (generation >= 1),
    operation_id varchar(255) NOT NULL,
    device_id varchar(64) NULL REFERENCES v_cloud_devices(id) ON DELETE SET NULL,
    recorded_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (tenant_id, workspace_id, operation_id)
);
CREATE INDEX v_cloud_receipt_checkpoints_workspace_fk_idx ON v_cloud_receipt_checkpoints (workspace_id);
CREATE INDEX v_cloud_receipt_checkpoints_device_fk_idx ON v_cloud_receipt_checkpoints (device_id);
CREATE INDEX v_cloud_receipt_checkpoints_tenant_ws_gen_idx ON v_cloud_receipt_checkpoints (tenant_id, workspace_id, generation);
CREATE INDEX v_cloud_receipt_checkpoints_recorded_idx ON v_cloud_receipt_checkpoints (recorded_at);
