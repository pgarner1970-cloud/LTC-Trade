-- Run before deploying Stage 2C3A. Additive; existing accounts are untouched.
CREATE TABLE IF NOT EXISTS tblportalpasswordreset (
    user_id INT(11) NOT NULL,
    token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    account_binding CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    expires_at DATETIME NOT NULL,
    PRIMARY KEY (user_id),
    UNIQUE KEY uq_portal_reset_token (token_hash),
    KEY idx_portal_reset_expiry (expires_at),
    CONSTRAINT fk_portal_reset_user FOREIGN KEY (user_id) REFERENCES tblusers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS tblportalratelimit (
    bucket_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    hits INT UNSIGNED NOT NULL DEFAULT 0,
    expires_at DATETIME NOT NULL,
    PRIMARY KEY (bucket_key),
    KEY idx_portal_rate_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
