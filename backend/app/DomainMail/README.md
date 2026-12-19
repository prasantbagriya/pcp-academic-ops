# DomainMail Module (Backend)

Self-contained domain email provisioning & in-app inbox module connected to the Laravel app via minimal hooks.

## Structure
- `config.php` — Mail ops, cPanel UAPI, IMAP & SMTP configuration (reads from `.env`, never commits secrets).
- `DomainMailServiceProvider.php` — Registers config, `MailboxProviderInterface`, migrations, `mail:sync` command & schedule.
- `Commands/SyncDomainMailCommand.php` — `mail:sync --mode=quotas|shared|all`.
- `database/migrations/` — Additive-only migrations (`staff_mailboxes`, `mail_mailbox_members`, `mail_threads`, `mail_messages`, `mail_attachments`, `mail_templates`, `mail_sync_logs`).
- `Contracts/MailboxProviderInterface.php` — Provider-agnostic contract (swap cPanel UAPI → Mailcow/Stalwart/Zoho/Google later without changing UI).
- `Services/` — `CpanelUapiMailboxDriver`, `MailboxProvisioningService`, `ImapSocketClient` (pure-PHP TLS IMAP4rev1, no `ext-imap`), `MimeMessageParser`, `EmailHtmlSanitizer`, `MailSyncAndSendService`.
- `Controllers/` — `MailAdminController` (`/api/v1/mail-admin/*`) & `MailInboxController` (`/api/v1/mail/*`).
- `routes.php` — All module API routes.

## Host App Connectors (Only 3 tiny touches)
1. `backend/bootstrap/providers.php` → `App\DomainMail\DomainMailServiceProvider::class`
2. `backend/routes/api.php` → `require app_path('DomainMail/routes.php');`
3. `backend/app/Support/PermissionCatalog.php` → `mail_inbox`, `mailbox_management`

## Frontend Counterpart
`frontend/src/domain-mail/` (mounted by thin wrappers at `/mail` and `/mail-admin`).
