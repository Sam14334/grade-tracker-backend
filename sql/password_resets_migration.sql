BEGIN;
SET LOCAL search_path = public;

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

ALTER TABLE password_resets ENABLE ROW LEVEL SECURITY;

DO $$
BEGIN
    IF (SELECT count(*) FROM pg_roles WHERE rolname IN ('anon', 'authenticated', 'service_role')) = 3 THEN
        REVOKE ALL ON TABLE public.password_resets FROM anon, authenticated;
        GRANT ALL ON TABLE public.password_resets TO service_role;
        GRANT USAGE, SELECT ON SEQUENCE public.password_resets_id_seq TO service_role;
    END IF;
END;
$$;

COMMIT;
