-- Classify master subjects while preserving existing subjects as program majors.
-- Back up the database before applying this additive migration.

ALTER TABLE subjecttbl
    ADD COLUMN subject_type VARCHAR(10) NOT NULL DEFAULT 'major' AFTER course_con,
    ADD KEY idx_subject_program_type (course_con, subject_type);
