-- Mandatory before enabling this API version. No legacy passwords or PHP sessions are copied.
CREATE TABLE IF NOT EXISTS ay_v2_admin_links (
    user_id BIGINT UNSIGNED NOT NULL,
    legacy_id INT UNSIGNED NOT NULL,
    legacy_ucode VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    legacy_created VARCHAR(26) NOT NULL,
    linked_at DATETIME(6) NOT NULL,
    linked_by BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (user_id),
    UNIQUE KEY uq_link_admin (legacy_id),
    UNIQUE KEY uq_link_code (legacy_ucode),
    CONSTRAINT fk_link_user FOREIGN KEY (user_id) REFERENCES ay_v2_users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A family lives for at most eight hours from a regular legacy password login.
-- Only the legacy issuer can create a family. A replacement pass supersedes the previous token.
CREATE TABLE IF NOT EXISTS ay_v2_handoffs (
    family_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    legacy_id INT UNSIGNED NOT NULL,
    legacy_ucode VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    login_count INT UNSIGNED NOT NULL,
    issued_at DATETIME(6) NOT NULL,
    valid_until DATETIME(6) NOT NULL,
    pass_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    pass_until DATETIME(6) DEFAULT NULL,
    token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    revoked_at DATETIME(6) DEFAULT NULL,
    PRIMARY KEY (family_hash),
    UNIQUE KEY uq_handoff_token (token_hash),
    KEY ix_handoff_actor (legacy_ucode, revoked_at),
    KEY ix_handoff_expiry (valid_until)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- An explicit additional role mode, never an unscoped grant to a local login.
CREATE TABLE IF NOT EXISTS ay_v2_linked_role_scopes (
    role_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (role_id),
    CONSTRAINT fk_link_scope_role FOREIGN KEY (role_id) REFERENCES ay_v2_roles(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
