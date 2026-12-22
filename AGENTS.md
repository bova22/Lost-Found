# MinskFound backend working agreement

Laravel 12 / PHP 8.4+ / MySQL 8.4 backend. This is not the DSH GUI. No React/Vue, no unrelated filesystem changes. Use read/edit/write and coordinate disjoint write scopes; do not edit vendor. Read docs/IMPLEMENTATION_CONTRACT.md and docs/API.md before changing any shared contract. Use Russian user-facing messages and English snake_case JSON keys. UTC database connection/timestamps, Europe/Minsk date-only events and presentation.

Backend owns app/, database/, routes/api.php, backend configuration and tests. Frontend teammate integrates resources/views, resources/css and resources/js with the existing API. QA owns test documentation and extends automated/HTTP cases. Designer/marketer supplies Figma, labels, warnings and pilot materials. Changes to schema and contracts require an explicit coordinated decision and updated migrations/docs/Postman. Never run a global formatter, migrations or seeder while another member is writing those scopes.

Tests default to SQLite :memory: and a fake private photo disk. MySQL integration requires an explicit MINSKFOUND_TEST_MYSQL=1 flag and exactly the local minskfound_test database; tests run migrate:fresh there. Never run destructive tests on minskfound or any real user database. Production seeding is refused. Demo passwords and local DB/SMTP credentials are private .env values, not exported Postman files. Do not commit passwords, tokens, mail reset URLs or logs.

Use installed PHP 8.4 and Composer 2. On the original Windows workspace, scripts/Run-Backend.ps1 and scripts/Setup.ps1 can also detect the sibling .minskfound-tools portable runtime without changing machine PATH. Other checkouts need their own installed dependencies. The narrow Windows bootstrap-cache compatibility check verifies an actual write without changing Windows permissions or vendor files.

Review the final diff and rerun tests after edits. Do not claim frontend, live external SMTP delivery, load testing or multi-process races were verified merely because backend unit tests passed. Evidence and limitations are recorded in docs/VERIFICATION.md.
