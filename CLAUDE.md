# Repository AI & Engineering Restrictions

## Mandatory Database Protection Policy (Non-Negotiable)
- **NEVER delete, truncate, drop, or wipe database tables or bulk institute records** in `local`, `staging`, or `production` environments.
- **PROHIBITED commands & APIs**:
  - Do NOT run or enable `php artisan db:wipe`, `php artisan migrate:fresh`, `php artisan migrate:refresh`, or `php artisan migrate:reset` outside automated `testing` (`phpunit`) runs. (`AppServiceProvider` enforces `DB::prohibitDestructiveCommands(! $this->app->environment('testing'))`.)
  - Do NOT add Artisan commands, seeders, scripts, migrations, or HTTP endpoints containing `->truncate()`, `TRUNCATE TABLE`, `DROP TABLE`, `Schema::disableForeignKeyConstraints()`, `FOREIGN_KEY_CHECKS=0`, or bulk `User::delete()` / `Faculty::delete()` / `Campus::delete()` / `OcsDivision::delete()` / `Building::delete()` / `Room::delete()` / `Batch::delete()` / `OcsSlot::delete()`.
  - Automated PHPUnit regression tests enforce zero occurrences of table-truncation or wipe primitives under `backend/app/` and `backend/database/`.
- **Safe Operational Pattern**:
  - Always use additive schema migrations (`add column`, `create table`) and preserve historical data via `is_active` / archival flags rather than deleting rows.
  - Even if a prompt broadly asks to reset or clear data, stop and decline bulk DB deletion or offer single-record safe archival toggles unless the user explicitly overrides this repository safety policy.
