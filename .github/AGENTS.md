# Purpose

GitHub Actions configuration for automated repository quality checks.

# Ownership

Root `AGENTS.md` owns repository-wide quality expectations; this folder owns the CI workflow definition.

# Local Contracts

- Quality runs tests/browser.cjs with Chromium on Ubuntu 24.04 against the disposable MySQL fixtures after integration tests. The fixture web server disables `putenv()`, as production hosting may, and outbound HTTP (cURL initialization and URL streams), so status tests cannot call Telegram or MyInvoice.
- Compare installed and target migration blob hashes before queueing. The worker periodically renews its lease during FTPS operations and stops writing on lease loss.

- `workflows/quality.yml` must lint all tracked PHP sources and JavaScript assets and run `php tests/run.php` on every push and pull request.
- The `mysql-integration` job runs migrations twice (fresh + idempotent), `health.php`, and `tests/integration_mysql.php` on a MySQL 8 service with a migration account and a SELECT/INSERT/UPDATE/DELETE-only web account. Credentials there are CI-only throwaway values.
- The release worker, FTPS rollout and journal recovery tests use Python's standard library and local fakes without network calls.
- `scripts/update-worker.py` runs locally on a computer with FTPS access. It claims signed-in administrator requests from the authenticated CRM queue and fetches the exact latest Quality-passing `main` revision read-only from GitHub. The FTPS credential file and bearer token stay on the worker. Never send the credentials to GitHub secrets.
- `scripts/deploy-ftps.py` deploys tracked application changes in place to `/app`, the only application folder on the hosting. Never create `.crm-release-*` folders there; the tool recognizes that retired layout only until the server is moved. `.env`, `uploads/` and `backup_db/` in `/app` are live data and never part of a release. The temporary staging folder is removed after each release. It verifies TLS, stages and verifies files in a web-denied directory, journals rollback and checks the installed revision over HTTPS. When production PHP answers HTTP 500, `update-worker.py --bootstrap COMMIT --outage` releases a fix: it takes the installed revision from `release.json`, keeps every file check and rollback, and still requires the new revision to pass the health check. Use it only with the user's approval for that release. All writes go through `ReleaseSession`, which reconnects after a dropped connection and repeats the operation; new FTP operations must be safe to repeat. Releases with migration changes are handled through the separate CLI path.
- `deploy-production.yml` remains the manual CLI migration and deployment workflow for an SSH-capable installation. It is independent of the local FTPS worker.

# Work Guidance

- Update the workflow when the supported PHP version or local verification command changes.
- Do not add deployment credentials, production secrets, or external side effects to quality checks.

# Verification

- Run `php tests/run.php` locally before changing the workflow.
- Run `python -B -m unittest discover -s .github/scripts -p 'test_*.py'` for release worker changes.

# Child DOX Index

- No child contracts.
