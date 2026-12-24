# Backup, Restore Rehearsal, Rollback & Hardening Runbook

> **Non-Negotiable DB Policy (`AGENTS.md`):** Never run `db:wipe`, `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `TRUNCATE TABLE`, or `DROP TABLE` against `local`, `staging`, or `production` databases.

## 1. Production Database Backup (MySQL / MariaDB)
Run on the cPanel host over SSH (never commit dump files or print `.env` secrets):

```bash
BACKUP_DIR="$HOME/db-backups"
mkdir -p "$BACKUP_DIR" && chmod 700 "$BACKUP_DIR"
TS="$(date +%Y%m%d-%H%M%S)"
# Credentials supplied via ~/.my.cnf (chmod 600), never on command line argv
mysqldump --single-transaction --routines --triggers --quick \
  "$DB_DATABASE" | gzip -9 > "$BACKUP_DIR/pcp-${TS}.sql.gz"
sha256sum "$BACKUP_DIR/pcp-${TS}.sql.gz" > "$BACKUP_DIR/pcp-${TS}.sql.gz.sha256"
```

Keep at least 14 daily dumps and 4 weekly off-host encrypted copies.

## 2. Non-Destructive Restore Rehearsal (Isolated Temp DB Only)
Never restore over the live database during a drill. Always verify against an isolated staging/temp database:

1. Verify checksum: `sha256sum -c pcp-<ts>.sql.gz.sha256`.
2. Create an isolated temp database (`pcp_restore_drill_<ts>`).
3. Load dump: `gunzip -c pcp-<ts>.sql.gz | mysql pcp_restore_drill_<ts>`.
4. Verify key row counts match live snapshot (`users`, `faculty`, `campuses`, `ocs_slots`, `faculty_penalty_entries`, `teacher_notices`, `audit_trails`).
5. Drop only the isolated temporary drill database when finished.

## 3. Application Deployment Rollback (cPanel)
1. Identify the previous known-good commit SHA: `git log --oneline -n 10`.
2. Revert cleanly on `main` (preferred over force-push):
   `git revert <bad-sha> --no-edit && git push origin main && git push cpanel main`.
3. Refresh Laravel config/routes on the cPanel host:
   `cd /home4/coachtim/schedulerops/backend && php artisan config:cache && php artisan route:cache`.
4. Verify live probes:
   - `GET /api/v1/health` → `200`
   - `GET /sanctum/csrf-cookie` → `204` (`secure; httponly; samesite=lax`)
   - `GET /api/v1/auth/me` (unauth) → `401`
5. Because all migrations are additive, code rollback stays backward-compatible with the schema.

## 4. Queue, Cache Locks & Multi-Instance Cutover
- `config/queue.php` uses `'after_commit' => true` on `database` and `redis` connections so jobs never fire before DB transactions commit (`retry_after = 90s`).
- Single-host cPanel runs `CACHE_STORE=database` + `SESSION_DRIVER=database` + `SESSION_ENCRYPT=true` (atomic `cache_locks` table).
- Before scaling to multiple backend instances behind a load balancer:
  - Switch `CACHE_STORE=redis`, `SESSION_DRIVER=redis`, `QUEUE_CONNECTION=redis` pointing to a shared managed Redis instance with TLS and AUTH.
  - Ensure `TRUSTED_PROXIES` is pinned to the load balancer subnet so `request()->ip()` resolves the real client IP for rate limits and IP-scoped lockouts.

## 5. GitHub Repository Hardening Checklist (Owner Action in GitHub UI)
Because branch protection rules live in GitHub repository settings (not Git files):
1. **Settings → Branches → Branch protection rule (`main`):**
   - Enable **Require a pull request before merging** (minimum 1 approval).
   - Enable **Require review from Code Owners** (enforces `.github/CODEOWNERS`).
   - Enable **Require status checks to pass before merging**: `backend-tests`, `mariadb-integration`, `frontend-checks`.
   - Enable **Do not allow bypassing the above settings**.
   - Disable force pushes and branch deletions on `main`.
2. **Settings → Security → Secret scanning & Push protection:** enable both.
3. **Firebase Console:**
   - Restrict SMS Region Policy to `+91`.
   - Create App Check reCAPTCHA site key, add `FIREBASE_APP_CHECK_SITE_KEY` to live `.env`, then enable Enforcement.
   - Configure daily SMS quota cap and Cloud Billing budget alerts.
4. **CSP Enforcement:** After confirming zero violations in live browser DevTools (`Content-Security-Policy-Report-Only`), run `CSP_ENFORCE=true node scripts/generate-csp-htaccess.mjs out`.
