BEGIN;
SET LOCAL search_path = public;

CREATE TABLE IF NOT EXISTS missing_grade_reminder_deliveries (
    user_id INT NOT NULL REFERENCES users(user_id) ON DELETE CASCADE,
    reminder_date DATE NOT NULL,
    sent_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, reminder_date)
);

ALTER TABLE missing_grade_reminder_deliveries ENABLE ROW LEVEL SECURITY;

DO $$
BEGIN
    IF (SELECT count(*) FROM pg_roles WHERE rolname IN ('anon', 'authenticated', 'service_role')) = 3 THEN
        GRANT ALL ON TABLE public.missing_grade_reminder_deliveries TO anon, authenticated, service_role;
    END IF;
END;
$$;

COMMIT;
