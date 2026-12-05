-- Apply to existing Supabase databases before deploying the semester archive API.
ALTER TABLE enrolled_courses
    ADD COLUMN IF NOT EXISTS is_archived BOOLEAN NOT NULL DEFAULT FALSE;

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

ALTER TABLE archived_semesters ENABLE ROW LEVEL SECURITY;
