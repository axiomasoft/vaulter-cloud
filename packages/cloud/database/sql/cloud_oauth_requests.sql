CREATE TABLE v_cloud_oauth_requests (
    state varchar(128) PRIMARY KEY,
    tenant_id varchar(64) NOT NULL,
    account_id varchar(64) NULL REFERENCES v_cloud_accounts(id) ON DELETE CASCADE,
    issuer text NOT NULL,
    redirect_uri text NOT NULL,
    code_challenge varchar(128) NOT NULL,
    code_challenge_method varchar(16) NOT NULL DEFAULT 'S256' CHECK (code_challenge_method = 'S256'),
    expires_at timestamptz NOT NULL,
    consumed_at timestamptz NULL,
    created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX v_cloud_oauth_requests_account_fk_idx ON v_cloud_oauth_requests (account_id);
CREATE INDEX v_cloud_oauth_requests_tenant_expires_idx ON v_cloud_oauth_requests (tenant_id, expires_at);
CREATE INDEX v_cloud_oauth_requests_expires_idx ON v_cloud_oauth_requests (expires_at);
