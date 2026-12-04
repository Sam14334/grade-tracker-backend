-- Apply to existing Supabase databases before deploying professor archive support.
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

ALTER TABLE professor_archived_templates ENABLE ROW LEVEL SECURITY;
