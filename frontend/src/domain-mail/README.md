# Domain Mail Module (Frontend)

All Domain Email UI components, types, and API helpers live in this single folder — matching the repository's `support-desk/` pattern.

## Files
- `domainMail.ts` — Shared TypeScript interfaces, `buildSandboxedEmailSrcDoc`, `downloadAuthedFile`, date/byte formatters.
- `MailAdminWorkspace.tsx` — Email Accounts Control Center (provisioning, quotas, password reset, suspend/resume, forwarders, team permissions, DNS health, templates, test-email, logs).
- `MailInboxWorkspace.tsx` — 3-pane Domain Email Inbox (shared team threads, internal notes, convert to ticket, live personal IMAP, compose/reply with attachments, Webmail SSO).
- `index.ts` — Clean barrel export.

## Host App Connectors
- `frontend/src/app/mail/page.tsx` → renders `<MailInboxWorkspace />`
- `frontend/src/app/mail-admin/page.tsx` → renders `<MailAdminWorkspace />`
- `frontend/src/components/AppShell.tsx` → 2 sidebar links (`/mail`, `/mail-admin`)
- `frontend/src/lib/useAuthGuard.ts` → permission defaults (`mail_inbox`, `mailbox_management`)

## Backend Counterpart
`backend/app/DomainMail/`
