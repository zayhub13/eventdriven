-- Additive improvements for accounts, billing, and document requirements.
-- Back up the database before applying this migration.

ALTER TABLE usertbl
    ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS portal_password_reset_tokens (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT NOT NULL,
    token_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL,
    created_by INT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_password_reset_token_hash (token_hash),
    KEY idx_password_reset_user (user_id, used_at, expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS portal_password_reset_requests (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'pending',
    requested_at DATETIME NOT NULL,
    handled_by INT NULL,
    handled_at DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_password_reset_request_status (status, requested_at),
    KEY idx_password_reset_request_user (user_id, status, requested_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS portal_payments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    enrollment_id BIGINT UNSIGNED NOT NULL,
    reference_code VARCHAR(40) NOT NULL,
    amount DECIMAL(10,2) NOT NULL,
    payment_method VARCHAR(30) NOT NULL,
    external_reference VARCHAR(100) NOT NULL DEFAULT '',
    notes TEXT NULL,
    paid_at DATETIME NOT NULL,
    recorded_by INT NULL,
    voided_at DATETIME NULL,
    voided_by INT NULL,
    void_reason VARCHAR(255) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_payment_reference_code (reference_code),
    KEY idx_payment_enrollment (enrollment_id, voided_at, paid_at),
    CONSTRAINT fk_payment_enrollment FOREIGN KEY (enrollment_id)
        REFERENCES enrollment_records (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS portal_document_requirements (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    document_type VARCHAR(100) NOT NULL,
    course_code VARCHAR(100) NOT NULL DEFAULT '',
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_by INT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_document_requirement (document_type, course_code),
    KEY idx_document_requirement_active (active, course_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
