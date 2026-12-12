-- GradeSeer public schema from the production Supabase export.
-- For fresh setup; CREATE TABLE IF NOT EXISTS does not migrate existing tables.

BEGIN;
SET LOCAL search_path = public;

CREATE TABLE IF NOT EXISTS roles (
    role_id INT PRIMARY KEY,
    role_name VARCHAR(64) NOT NULL
);

-- Role mappings verified against production.
INSERT INTO roles (role_id, role_name) VALUES
    (2, 'Professor'),
    (3, 'Student')
ON CONFLICT (role_id) DO NOTHING;

CREATE TABLE IF NOT EXISTS users (
    user_id SERIAL PRIMARY KEY,
    full_name VARCHAR(100),
    email VARCHAR(100) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    role_id INT NOT NULL DEFAULT 3 REFERENCES roles(role_id) ON DELETE RESTRICT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_users_email ON users(email);

CREATE TABLE IF NOT EXISTS otp_verifications (
    id SERIAL PRIMARY KEY,
    email VARCHAR(100) NOT NULL UNIQUE,
    full_name VARCHAR(100) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    role_id INT NOT NULL DEFAULT 3,
    otp_code VARCHAR(10) NOT NULL,
    expires_at TIMESTAMPTZ NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    resend_count INT DEFAULT 0,
    failed_attempts INT DEFAULT 0,
    last_resend_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_otp_verifications_email ON otp_verifications(email);

CREATE TABLE IF NOT EXISTS password_resets (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    email VARCHAR(100) NOT NULL UNIQUE REFERENCES users(email) ON DELETE CASCADE,
    otp_code VARCHAR(10) NOT NULL,
    expires_at TIMESTAMPTZ NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    resend_count INT NOT NULL DEFAULT 0,
    failed_attempts INT NOT NULL DEFAULT 0,
    last_resend_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS grade_templates (
    template_id SERIAL PRIMARY KEY,
    user_id INT REFERENCES users(user_id) ON DELETE CASCADE,
    course_code VARCHAR(20),
    course_title VARCHAR(100),
    class_code VARCHAR(30) UNIQUE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    course_unit NUMERIC(3,1) NOT NULL DEFAULT 3.0 CHECK (course_unit > 0)
);

CREATE INDEX IF NOT EXISTS idx_grade_templates_user ON grade_templates(user_id);
CREATE INDEX IF NOT EXISTS idx_grade_templates_class_code ON grade_templates(class_code);

CREATE TABLE IF NOT EXISTS midterms_template_components (
    id SERIAL PRIMARY KEY,
    template_id INT NOT NULL REFERENCES grade_templates(template_id) ON DELETE CASCADE,
    component_name VARCHAR(100) NOT NULL,
    weight INT NOT NULL DEFAULT 0 CHECK (weight BETWEEN 0 AND 100),
    is_exam BOOLEAN NOT NULL DEFAULT FALSE,
    is_attendance BOOLEAN NOT NULL DEFAULT FALSE,
    is_professor_managed BOOLEAN NOT NULL DEFAULT FALSE
);
CREATE INDEX IF NOT EXISTS idx_midterms_components_template ON midterms_template_components(template_id);
CREATE UNIQUE INDEX IF NOT EXISTS idx_midterms_one_exam ON midterms_template_components(template_id) WHERE is_exam;

CREATE TABLE IF NOT EXISTS finals_template_components (
    id SERIAL PRIMARY KEY,
    template_id INT NOT NULL REFERENCES grade_templates(template_id) ON DELETE CASCADE,
    component_name VARCHAR(100) NOT NULL,
    weight INT NOT NULL DEFAULT 0 CHECK (weight BETWEEN 0 AND 100),
    is_exam BOOLEAN NOT NULL DEFAULT FALSE,
    is_attendance BOOLEAN NOT NULL DEFAULT FALSE,
    is_professor_managed BOOLEAN NOT NULL DEFAULT FALSE
);
CREATE INDEX IF NOT EXISTS idx_finals_components_template ON finals_template_components(template_id);
CREATE UNIQUE INDEX IF NOT EXISTS idx_finals_one_exam ON finals_template_components(template_id) WHERE is_exam;

CREATE TABLE IF NOT EXISTS enrolled_courses (
    enrollment_id SERIAL PRIMARY KEY,
    user_id INT NOT NULL REFERENCES users(user_id) ON DELETE CASCADE,
    template_id INT NOT NULL REFERENCES grade_templates(template_id) ON DELETE CASCADE,
    enrolled_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    target_grade NUMERIC(3,2) NOT NULL DEFAULT 1.00
        CHECK (target_grade IN (1.00, 1.25, 1.50, 1.75, 2.00, 2.25, 2.50, 2.75, 3.00)),
    is_archived BOOLEAN NOT NULL DEFAULT FALSE,
    CONSTRAINT unique_student_template UNIQUE (user_id, template_id)
);

CREATE INDEX IF NOT EXISTS idx_enrolled_courses_user ON enrolled_courses(user_id);
CREATE INDEX IF NOT EXISTS idx_enrolled_courses_template ON enrolled_courses(template_id);
CREATE INDEX IF NOT EXISTS idx_enrolled_courses_active_user ON enrolled_courses(user_id, enrollment_id)
    WHERE is_archived = FALSE;

CREATE TABLE IF NOT EXISTS archived_semesters (
    archive_id SERIAL PRIMARY KEY,
    user_id INT NOT NULL REFERENCES users(user_id) ON DELETE CASCADE,
    enrollment_id INT REFERENCES enrolled_courses(enrollment_id) ON DELETE SET NULL,
    semester_name VARCHAR(100) NOT NULL,
    snapshot JSONB NOT NULL,
    archived_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    restored_at TIMESTAMPTZ
);

CREATE INDEX IF NOT EXISTS idx_archived_semesters_user ON archived_semesters(user_id, archived_at DESC);
CREATE UNIQUE INDEX IF NOT EXISTS idx_archived_semesters_active_enrollment
    ON archived_semesters(enrollment_id) WHERE restored_at IS NULL;

CREATE TABLE IF NOT EXISTS professor_archived_templates (
    archive_id SERIAL PRIMARY KEY,
    professor_id INT NOT NULL REFERENCES users(user_id) ON DELETE CASCADE,
    template_id INT REFERENCES grade_templates(template_id) ON DELETE SET NULL,
    semester_name VARCHAR(100) NOT NULL,
    snapshot JSONB NOT NULL,
    archived_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    restored_at TIMESTAMPTZ
);

CREATE INDEX IF NOT EXISTS idx_professor_archived_templates_user
    ON professor_archived_templates(professor_id, archived_at DESC);
CREATE UNIQUE INDEX IF NOT EXISTS idx_professor_archived_templates_active_template
    ON professor_archived_templates(template_id)
    WHERE template_id IS NOT NULL AND restored_at IS NULL;

CREATE TABLE IF NOT EXISTS student_component_scores (
    score_id SERIAL PRIMARY KEY,
    enrollment_id INT NOT NULL REFERENCES enrolled_courses(enrollment_id) ON DELETE CASCADE,
    assessment_title VARCHAR(100) NOT NULL CHECK (length(trim(assessment_title)) > 0),
    raw_score NUMERIC(9,2) NOT NULL CHECK (raw_score >= 0),
    total_items INT NOT NULL CHECK (total_items > 0),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    midterm_component_id INT REFERENCES midterms_template_components(id) ON DELETE CASCADE,
    final_component_id INT REFERENCES finals_template_components(id) ON DELETE CASCADE,
    CONSTRAINT student_component_scores_check CHECK (raw_score <= total_items),
    CONSTRAINT student_component_scores_one_period CHECK ((midterm_component_id IS NOT NULL AND final_component_id IS NULL)
        OR (midterm_component_id IS NULL AND final_component_id IS NOT NULL))
);

CREATE INDEX IF NOT EXISTS idx_student_component_scores_midterm ON student_component_scores(midterm_component_id);
CREATE INDEX IF NOT EXISTS idx_student_component_scores_final ON student_component_scores(final_component_id);
CREATE INDEX IF NOT EXISTS idx_student_component_scores_enrollment ON student_component_scores(enrollment_id);

CREATE TABLE IF NOT EXISTS missing_grade_reminder_deliveries (
    user_id INT NOT NULL REFERENCES users(user_id) ON DELETE CASCADE,
    reminder_date DATE NOT NULL,
    sent_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, reminder_date)
);

-- The application uses its PHP session to scope queries to the signed-in user.
ALTER TABLE roles ENABLE ROW LEVEL SECURITY;
ALTER TABLE users ENABLE ROW LEVEL SECURITY;
ALTER TABLE otp_verifications ENABLE ROW LEVEL SECURITY;
ALTER TABLE password_resets ENABLE ROW LEVEL SECURITY;
ALTER TABLE grade_templates ENABLE ROW LEVEL SECURITY;
ALTER TABLE midterms_template_components ENABLE ROW LEVEL SECURITY;
ALTER TABLE finals_template_components ENABLE ROW LEVEL SECURITY;
ALTER TABLE enrolled_courses ENABLE ROW LEVEL SECURITY;
ALTER TABLE archived_semesters ENABLE ROW LEVEL SECURITY;
ALTER TABLE professor_archived_templates ENABLE ROW LEVEL SECURITY;
ALTER TABLE student_component_scores ENABLE ROW LEVEL SECURITY;
ALTER TABLE missing_grade_reminder_deliveries ENABLE ROW LEVEL SECURITY;

-- Apply production's object grants on Supabase. Plain local PostgreSQL can use
-- the database owner. Project-level default privileges are managed by Supabase.
DO $$
BEGIN
    IF (SELECT count(*) FROM pg_roles WHERE rolname IN ('anon', 'authenticated', 'service_role')) = 3 THEN
        GRANT USAGE ON SCHEMA public TO anon, authenticated, service_role;

        GRANT ALL ON TABLE
            public.archived_semesters,
            public.enrolled_courses,
            public.finals_template_components,
            public.grade_templates,
            public.midterms_template_components,
            public.missing_grade_reminder_deliveries,
            public.otp_verifications,
            public.professor_archived_templates,
            public.roles,
            public.student_component_scores,
            public.users
        TO anon, authenticated, service_role;

        GRANT ALL ON SEQUENCE
            public.archived_semesters_archive_id_seq,
            public.enrolled_courses_enrollment_id_seq,
            public.finals_template_components_id_seq,
            public.grade_templates_template_id_seq,
            public.midterms_template_components_id_seq,
            public.otp_verifications_id_seq,
            public.professor_archived_templates_archive_id_seq,
            public.student_component_scores_score_id_seq,
            public.users_user_id_seq
        TO anon, authenticated, service_role;
    END IF;
END;
$$;

COMMIT;
