# PCP Academic Ops Platform

Unified Academic Operations, 7 OCS Matrix Grids, Faculty DPR Automation, Floor Incharge Monitoring & Executive Audit Platform for **PCP – Prince Eduhub, Sikar**.

## Tech Stack
- **Backend (`backend/`):** Laravel (`PHP 8.4`, Sanctum API auth, `PhpSpreadsheet`, Service/Action architecture)
- **Database:** MariaDB `11.4.4` / MySQL (`pcp_academic_ops`, `utf8mb4_unicode_ci`)
- **Frontend (`frontend/`):** Next.js `16.5` (`React 19`, TypeScript, Tailwind CSS v4, PWA Service Worker + Manifest)

## Local Setup & Commands

### 1. Start Backend API (`http://127.0.0.1:8010`)
```powershell
cd e:\Apps\Software\backend
php artisan serve --host=127.0.0.1 --port=8010
```

Re-import the 5 legacy `DPR cum TT` Excel workbooks (`08.12.2026`):
```powershell
php artisan pcp:import-resources --date=2026-12-08
```

Run automated PHPUnit suite:
```powershell
php artisan test
```

### 2. Start Frontend PWA (`http://localhost:3000`)
```powershell
cd e:\Apps\Software\frontend
pnpm dev
```

Verify lint and production build:
```powershell
pnpm lint
pnpm build
```

## Local Dev Accounts & Secrets Hygiene
Do **not** commit or reuse shared demo passwords in production. For local development:
- Set `LEGACY_IMPORTER_DEFAULT_PASSWORD` and `SUPPORT_OWNER_PASSWORD` locally in `backend/.env` (never commit `.env`).
- Provisioned local roles: Admin / Academic Head (`rkr@pcp.edu`, `pandey@pcp.edu`), Campus Floor Incharges (`floor.parc@pcp.edu`, `floor.pirc@pcp.edu`, `floor.pb@pcp.edu`, `floor.jpr@pcp.edu`), and Teachers (email or faculty code, e.g. `RSZ`, `MKPC`).
- In production, rotate all seeded passwords immediately, enforce unique passwords per account, and configure `CACHE_STORE=database` (or Redis) for shared atomic locks.

## WhatsApp Business API & Push Alerts
Schedule publications (`5 PM Target`, `10 PM Final`, `Morning Emergency`) automatically log both `WEB_PUSH` and `WHATSAPP` deliveries in `notification_logs`. When `WHATSAPP_API_URL` and `WHATSAPP_ACCESS_TOKEN` are blank in `backend/.env`, WhatsApp sends run in safe `SANDBOX_LOGGED` mode.
