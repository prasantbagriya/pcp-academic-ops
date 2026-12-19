import { getApiBaseUrl, getStoredToken } from "@/lib/api";

export interface MailAccessFlags {
  can_view: boolean;
  can_reply: boolean;
  can_assign: boolean;
  can_manage: boolean;
}

export interface ManagedMailbox {
  id: number;
  email_address: string;
  local_part: string;
  domain: string;
  display_name: string;
  mailbox_type: "PERSONAL" | "SHARED";
  provider: string;
  quota_mb: number;
  used_mb: number;
  usage_pct: number;
  status: string;
  suspended_login: boolean;
  suspended_incoming: boolean;
  suspended_outgoing: boolean;
  forward_to_email: string | null;
  has_inapp_credentials: boolean;
  imap_connected_at: string | null;
  signature_text: string | null;
  notes: string | null;
  is_active: boolean;
  user_id: number | null;
  user_name: string | null;
  user_email: string | null;
  user_role: string | null;
  faculty_id: number | null;
  faculty_code: string | null;
  faculty_name: string | null;
  campus_id: number | null;
  campus_code: string | null;
  campus_name: string | null;
  members_count: number;
  open_threads_count: number;
  unread_threads_count: number;
  last_synced_at: string | null;
  last_inbox_synced_at: string | null;
  last_sync_error: string | null;
  created_at: string | null;
}

export interface InboxMailbox {
  id: number;
  email_address: string;
  display_name: string;
  domain: string;
  mailbox_type: "PERSONAL" | "SHARED";
  quota_mb: number;
  used_mb: number;
  usage_pct: number;
  status: string;
  suspended_login: boolean;
  suspended_outgoing: boolean;
  has_inapp_credentials: boolean;
  signature_text: string | null;
  campus_code: string | null;
  open_threads_count: number;
  unread_threads_count: number;
  last_synced_at: string | null;
  last_inbox_synced_at: string | null;
  last_sync_error: string | null;
  access: MailAccessFlags;
}

export interface MailThreadItem {
  id: number;
  mailbox_id: number;
  subject: string;
  counterparty_email: string | null;
  counterparty_name: string | null;
  snippet: string | null;
  status: "OPEN" | "PENDING" | "RESOLVED" | "ARCHIVED";
  folder: "INBOX" | "SENT" | "ARCHIVED" | "TRASH";
  priority: "LOW" | "NORMAL" | "HIGH" | "URGENT";
  assigned_to_user_id: number | null;
  assignee_name: string | null;
  labels: string[];
  unread_count: number;
  message_count: number;
  is_starred: boolean;
  linked_entity_type: string | null;
  linked_entity_id: number | null;
  last_message_at: string | null;
}

export interface MailAddress {
  email: string;
  name: string | null;
}

export interface MailAttachmentItem {
  id?: number;
  index?: number;
  original_name: string;
  mime_type: string;
  size_bytes: number;
}

export interface MailMessageItem {
  id: number;
  direction: "IN" | "OUT" | "INTERNAL_NOTE";
  from_email: string | null;
  from_name: string | null;
  to: MailAddress[];
  cc: MailAddress[];
  subject: string;
  body_text: string | null;
  body_html_sanitized: string | null;
  has_remote_images: boolean;
  sent_by_name: string | null;
  delivery_status: string;
  delivery_provider: string | null;
  is_read: boolean;
  sent_at: string | null;
  attachments: MailAttachmentItem[];
}

export interface LiveFolderItem {
  name: string;
  label: string;
}

export interface LiveMessageHeader {
  uid: number;
  folder: string;
  subject: string;
  from_email: string | null;
  from_name: string | null;
  to: MailAddress[];
  message_id: string | null;
  in_reply_to: string | null;
  is_read: boolean;
  is_starred: boolean;
  size_bytes: number;
  sent_at: string;
}

export interface LiveMessageDetail extends LiveMessageHeader {
  cc: MailAddress[];
  references: string | null;
  body_text: string;
  body_html_sanitized: string;
  has_remote_images: boolean;
  attachments: MailAttachmentItem[];
}

export interface MailTemplateItem {
  id: number;
  mailbox_id: number | null;
  mailbox_email?: string | null;
  name: string;
  subject_prefix: string | null;
  body_text: string;
  is_active?: boolean;
}

export interface DnsCheckItem {
  key: string;
  label: string;
  status: "OK" | "WARN" | "ERROR";
  value: string | null;
  hint: string;
}

export function formatBytes(bytes: number): string {
  if (!Number.isFinite(bytes) || bytes <= 0) return "0 B";
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
  return `${(bytes / (1024 * 1024)).toFixed(2)} MB`;
}

export function formatMailDate(iso: string | null | undefined): string {
  if (!iso) return "";
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return "";
  const now = new Date();
  const sameDay =
    d.getFullYear() === now.getFullYear() &&
    d.getMonth() === now.getMonth() &&
    d.getDate() === now.getDate();
  if (sameDay) {
    return d.toLocaleTimeString("en-IN", { hour: "2-digit", minute: "2-digit", hour12: true });
  }
  return d.toLocaleDateString("en-IN", { day: "2-digit", month: "short", year: d.getFullYear() === now.getFullYear() ? undefined : "2-digit" });
}

export function buildSandboxedEmailSrcDoc(html: string, allowRemoteImages: boolean): string {
  const safeHtml = allowRemoteImages
    ? html.replace(/\bdata-blocked-src="/gi, 'src="')
    : html;
  return `<!doctype html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1" />
<style>
  body {
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
    font-size: 13px;
    line-height: 1.55;
    color: #0f172a;
    background: #ffffff;
    margin: 0;
    padding: 12px;
    word-break: break-word;
  }
  a { color: #3b4fbf; text-decoration: underline; }
  img { max-width: 100%; height: auto; border-radius: 3px; }
  blockquote { margin: 8px 0; padding-left: 10px; border-left: 2px solid #cbd5e1; color: #475569; }
  pre, code { background: #f1f5f9; border-radius: 3px; padding: 2px 4px; font-size: 12px; overflow-x: auto; }
  table { border-collapse: collapse; max-width: 100%; overflow-x: auto; display: block; }
  th, td { border: 1px solid #e2e8f0; padding: 5px 8px; text-align: left; }
</style>
</head>
<body>${safeHtml || "<p style='color:#64748b'>(Empty message body)</p>"}</body>
</html>`;
}

export async function downloadAuthedFile(apiPath: string, filename: string): Promise<void> {
  const base = getApiBaseUrl();
  const token = getStoredToken();
  const res = await fetch(`${base}${apiPath}`, {
    method: "GET",
    headers: token ? { Authorization: `Bearer ${token}` } : {},
  });
  if (!res.ok) {
    throw new Error(`Download failed (HTTP ${res.status})`);
  }
  const blob = await res.blob();
  const url = URL.createObjectURL(blob);
  const a = document.createElement("a");
  a.href = url;
  a.download = filename;
  document.body.appendChild(a);
  a.click();
  a.remove();
  window.setTimeout(() => URL.revokeObjectURL(url), 10000);
}
