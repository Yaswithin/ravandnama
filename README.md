# rn-testlab

Isolated, lab-only test environment for Ravandnama 0.6.9 (tests B and C: registration with a UUID in a BIGINT UNSIGNED
`users.id` column, and the PHP PDO type of `users.id`). It is separate from the Ravandnama application.

- No live host, domain or database is ever contacted. The lab network is `internal`, no ports are published.
- The Ravandnama source is mounted read-only. It is NOT part of this repository: place
  `Ravandnama-0.6.9-review-a3-1.zip` in `source-zip/` (its SHA-256 is pinned in `EXPECTED_SOURCE_SHA256`).
- No `.env`, password, token or real data is stored here. `scripts/lab.sh init-env` creates random lab-only values.
- You supply two phpMyAdmin exports yourself: structure only (`schema/live-structure.sql`) and the three rows of the
  `migrations` table (`schema/migrations-data.sql`). They are git-ignored.

Status: files were generated and statically checked only (`php -l`, `bash -n`, YAML parse, text scans). No test has been run.
See `docs/STATIC_CHECK_REPORT.fa.txt` and `docs/RUNBOOK.fa.txt` (Persian) and `scripts/lab.sh help`.
