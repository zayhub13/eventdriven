-- Additive migration for the enrollment portal.
-- Back up the database before applying. Existing legacy tables are not dropped.

ALTER TABLE usertbl MODIFY password VARCHAR(255) NOT NULL;
ALTER TABLE usertbl MODIFY user_type VARCHAR(30) NOT NULL;
ALTER TABLE usertbl MODIFY username VARCHAR(100) NOT NULL;
ALTER TABLE usertbl MODIFY fullname VARCHAR(200) NOT NULL;
ALTER TABLE studenttbl MODIFY studnum VARCHAR(30) NOT NULL;
ALTER TABLE studenttbl MODIFY contact VARCHAR(32) NOT NULL;
ALTER TABLE studenttbl MODIFY emailaddress VARCHAR(254) NOT NULL;
ALTER TABLE usertbl ADD UNIQUE KEY uq_usertbl_username (username);
ALTER TABLE studenttbl ADD UNIQUE KEY uq_student_account (accountID);
ALTER TABLE studenttbl ADD UNIQUE KEY uq_student_number (studnum);
ALTER TABLE subjecttbl ADD UNIQUE KEY uq_subject_code (subjectcode);

CREATE TABLE IF NOT EXISTS academic_terms (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    school_year VARCHAR(20) NOT NULL,
    semester VARCHAR(30) NOT NULL,
    opens_at DATETIME NULL,
    closes_at DATETIME NULL,
    add_drop_until DATETIME NULL,
    tuition_per_unit DECIMAL(10,2) NOT NULL DEFAULT 0,
    entrance_fee DECIMAL(10,2) NOT NULL DEFAULT 0,
    internet_fee DECIMAL(10,2) NOT NULL DEFAULT 0,
    miscellaneous_fee DECIMAL(10,2) NOT NULL DEFAULT 0,
    lab_fee DECIMAL(10,2) NOT NULL DEFAULT 0,
    tutorial_fee DECIMAL(10,2) NOT NULL DEFAULT 0,
    status VARCHAR(20) NOT NULL DEFAULT 'draft',
    created_by INT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_academic_term (school_year, semester),
    KEY idx_term_status_dates (status, opens_at, closes_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS portal_sections (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    course_code VARCHAR(100) NOT NULL,
    year_level VARCHAR(30) NOT NULL,
    section_name VARCHAR(100) NOT NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_portal_section (course_code, year_level, section_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS term_offerings (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    term_id INT UNSIGNED NOT NULL,
    subject_id INT NOT NULL,
    section_id INT UNSIGNED NOT NULL,
    capacity INT UNSIGNED NOT NULL DEFAULT 40,
    instructor VARCHAR(100) NOT NULL DEFAULT '',
    room VARCHAR(100) NOT NULL DEFAULT '',
    day_name VARCHAR(30) NOT NULL DEFAULT '',
    starts_at TIME NULL,
    ends_at TIME NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_term_subject_section (term_id, subject_id, section_id),
    KEY idx_offering_term_active (term_id, active),
    CONSTRAINT fk_offering_term FOREIGN KEY (term_id) REFERENCES academic_terms (id),
    CONSTRAINT fk_offering_section FOREIGN KEY (section_id) REFERENCES portal_sections (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS subject_prerequisites (
    subject_id INT NOT NULL,
    prerequisite_subject_id INT NOT NULL,
    PRIMARY KEY (subject_id, prerequisite_subject_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS completed_subjects (
    student_id INT NOT NULL,
    subject_id INT NOT NULL,
    completed_at DATE NOT NULL,
    recorded_by INT NOT NULL,
    PRIMARY KEY (student_id, subject_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS enrollment_records (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    student_id INT NOT NULL,
    term_id INT UNSIGNED NOT NULL,
    status VARCHAR(30) NOT NULL DEFAULT 'pending',
    total_units DECIMAL(6,2) NOT NULL DEFAULT 0,
    total_fee DECIMAL(10,2) NOT NULL DEFAULT 0,
    submitted_at DATETIME NOT NULL,
    reviewed_by INT NULL,
    reviewed_at DATETIME NULL,
    review_note TEXT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_student_term (student_id, term_id),
    KEY idx_enrollment_status (status, submitted_at),
    CONSTRAINT fk_enrollment_term FOREIGN KEY (term_id) REFERENCES academic_terms (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS enrollment_items (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    enrollment_id BIGINT UNSIGNED NOT NULL,
    offering_id INT UNSIGNED NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'enrolled',
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_enrollment_offering (enrollment_id, offering_id),
    KEY idx_offering_item_status (offering_id, status),
    CONSTRAINT fk_item_enrollment FOREIGN KEY (enrollment_id) REFERENCES enrollment_records (id) ON DELETE CASCADE,
    CONSTRAINT fk_item_offering FOREIGN KEY (offering_id) REFERENCES term_offerings (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS portal_user_roles (
    user_id INT NOT NULL,
    role_name VARCHAR(30) NOT NULL,
    PRIMARY KEY (user_id, role_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS portal_notifications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT NOT NULL,
    title VARCHAR(160) NOT NULL,
    message TEXT NOT NULL,
    link VARCHAR(255) NOT NULL DEFAULT '',
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_notification_user (user_id, is_read, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS portal_documents (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    student_id INT NOT NULL,
    document_type VARCHAR(100) NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    storage_name VARCHAR(100) NOT NULL,
    mime_type VARCHAR(100) NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'submitted',
    review_note TEXT NULL,
    uploaded_at DATETIME NOT NULL,
    reviewed_by INT NULL,
    reviewed_at DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_document_student (student_id, status, uploaded_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS portal_audit_log (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    actor_user_id INT NULL,
    action VARCHAR(80) NOT NULL,
    entity_type VARCHAR(80) NOT NULL,
    entity_id BIGINT NULL,
    details TEXT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_audit_created (created_at),
    KEY idx_audit_actor (actor_user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
