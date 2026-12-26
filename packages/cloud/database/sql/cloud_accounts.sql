CREATE TABLE v_cloud_accounts (
    id varchar(64) PRIMARY KEY,
    tenant_id varchar(64) NOT NULL,
    issuer text NOT NULL,
    external_subject text NOT NULL,
    email text NOT NULL,
    display_name text NOT NULL DEFAULT '',
    status text NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'suspended', 'disabled')),
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (tenant_id, issuer, external_subject)
);
CREATE INDEX v_cloud_accounts_tenant_email_idx ON v_cloud_accounts (tenant_id, email);
