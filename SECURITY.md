# Security Policy — PCP Academic Ops

## Reporting a Vulnerability

Please report security issues privately to the repository owners / Super Admin team rather than opening a public GitHub issue:

- Do **not** include live credentials, API tokens, student/faculty PII, or database dumps in bug reports.
- Include affected route/component, reproduction steps, impact assessment, and any suggested fix.
- We aim to acknowledge reports within 48 hours and prioritize fixes for critical authentication, authorization, or data-exposure issues immediately.

## Security Expectations

- All production environments run with `APP_DEBUG=false`, `SESSION_ENCRYPT=true`, `CACHE_STORE=database` (or Redis), `ADMIN_REQUIRE_MFA=true`, HTTPS enforced, and additive-only database migrations per `AGENTS.md`.
- See [docs/BACKUP_RESTORE_AND_ROLLBACK.md](docs/BACKUP_RESTORE_AND_ROLLBACK.md) for deployment hardening and recovery procedures.
