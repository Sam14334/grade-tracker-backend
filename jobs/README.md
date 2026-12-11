# Missing-grade reminder job

The CLI job emails each student a daily digest of grade components with no saved scores in their active, non-archived courses. It sends at most one reminder per student per UTC date, and an advisory lock prevents overlapping runs.

## Setup

1. Apply `sql/missing_grade_reminders_migration.sql` to an existing database. Fresh databases also get the table from `sql/supabase_schema.sql`.
2. Ensure the backend environment has `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD`, `DB_SSLMODE`, `RESEND_API_KEY`, and `RESEND_FROM_EMAIL` configured.
3. Run once manually to verify:

   ```powershell
   C:\xampp\php\php.exe C:\xampp\htdocs\grade-tracker-backend\jobs\send-missing-grade-reminders.php
   ```

4. Schedule that command to run once daily using Windows Task Scheduler or your hosting provider's cron/scheduled-job service. Review the PHP error log and command exit code for failures.

## cron-job.org

Set a random `REMINDER_CRON_SECRET` in the Render backend environment. Configure the daily job for 8:00 AM in the `Asia/Manila` time zone. Use `POST /api/jobs/missing-grade-reminders` on the Render backend with the header `Authorization: Bearer <REMINDER_CRON_SECRET>`.

If the Render web service sleeps, schedule a separate `GET /api/health` at 7:55 AM to wake it. The reminder request must finish within cron-job.org's 30-second timeout. Test with a staging database and test recipients before enabling the production schedule.
