"use client";

import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import Link from "next/link";
import {
  Archive,
  ArrowLeft,
  Download,
  ExternalLink,
  Eye,
  Forward,
  Inbox,
  KeyRound,
  Lock,
  Mail,
  MailOpen,
  MessageSquarePlus,
  Paperclip,
  PenSquare,
  RefreshCw,
  Reply,
  ReplyAll,
  Search,
  Send,
  Settings,
  Star,
  Tag,
  Ticket,
  Trash2,
} from "lucide-react";
import { AppShell } from "@/components/AppShell";
import { ConfirmActionModal } from "@/components/ConfirmActionModal";
import { FlatSelect } from "@/components/FlatSelect";
import { LoadingState } from "@/components/LoadingState";
import { SideDrawer } from "@/components/SideDrawer";
import { apiRequest, getSafeHttpUrl } from "@/lib/api";
import {
  type InboxMailbox,
  type LiveFolderItem,
  type LiveMessageDetail,
  type LiveMessageHeader,
  type MailMessageItem,
  type MailTemplateItem,
  type MailThreadItem,
  buildSandboxedEmailSrcDoc,
  downloadAuthedFile,
  formatBytes,
  formatMailDate,
} from "./domainMail";
import { useAuthGuard, userHasPermission } from "@/lib/useAuthGuard";

interface AssigneeOption {
  id: number;
  name: string;
  email: string;
  role: string;
}

const SHARED_FOLDERS: Array<{ id: "INBOX" | "SENT" | "ARCHIVED" | "TRASH"; label: string }> = [
  { id: "INBOX", label: "Inbox" },
  { id: "SENT", label: "Sent" },
  { id: "ARCHIVED", label: "Archived" },
  { id: "TRASH", label: "Trash" },
];

export function MailInboxWorkspace() {
  const { user, loading } = useAuthGuard({ permissions: ["mail_inbox"] });

  const [mailboxes, setMailboxes] = useState<InboxMailbox[]>([]);
  const [selectedMbId, setSelectedMbId] = useState<number | null>(null);
  const [templates, setTemplates] = useState<MailTemplateItem[]>([]);
  const [teamMembers, setTeamMembers] = useState<AssigneeOption[]>([]);
  const [banner, setBanner] = useState<{ kind: "ok" | "err"; text: string } | null>(null);
  const [busySync, setBusySync] = useState(false);

  // Shared mailbox state
  const [sharedFolder, setSharedFolder] = useState<"INBOX" | "SENT" | "ARCHIVED" | "TRASH">("INBOX");
  const [assignedFilter, setAssignedFilter] = useState<"ALL" | "ME" | "UNASSIGNED">("ALL");
  const [unreadOnly, setUnreadOnly] = useState(false);
  const [starredOnly, setStarredOnly] = useState(false);
  const [search, setSearch] = useState("");
  const [debouncedSearch, setDebouncedSearch] = useState("");
  const [threads, setThreads] = useState<MailThreadItem[]>([]);
  const [selectedThreadId, setSelectedThreadId] = useState<number | null>(null);
  const [activeThread, setActiveThread] = useState<MailThreadItem | null>(null);
  const [threadMessages, setThreadMessages] = useState<MailMessageItem[]>([]);
  const [showRemoteImagesMap, setShowRemoteImagesMap] = useState<Record<number, boolean>>({});
  const [plainModeMap, setPlainModeMap] = useState<Record<number, boolean>>({});

  // Reply / Note state
  const [replyMode, setReplyMode] = useState<"REPLY" | "INTERNAL_NOTE">("REPLY");
  const [replyTo, setReplyTo] = useState("");
  const [replyCc, setReplyCc] = useState("");
  const [replyBody, setReplyBody] = useState("");
  const [replyMarkResolved, setReplyMarkResolved] = useState(false);
  const [replyFiles, setReplyFiles] = useState<File[]>([]);
  const [replySending, setReplySending] = useState(false);
  const [labelInput, setLabelInput] = useState("");
  const replyFileRef = useRef<HTMLInputElement>(null);

  // Personal live IMAP state
  const [connectPw, setConnectPw] = useState("");
  const [connecting, setConnecting] = useState(false);
  const [liveFolders, setLiveFolders] = useState<LiveFolderItem[]>([]);
  const [liveFolder, setLiveFolder] = useState("INBOX");
  const [livePage, setLivePage] = useState(1);
  const [liveTotal, setLiveTotal] = useState(0);
  const [liveHeaders, setLiveHeaders] = useState<LiveMessageHeader[]>([]);
  const [liveDetail, setLiveDetail] = useState<LiveMessageDetail | null>(null);
  const [liveAllowImages, setLiveAllowImages] = useState(false);
  const [livePlainMode, setLivePlainMode] = useState(false);
  const [liveLoading, setLiveLoading] = useState(false);

  // Compose Drawer
  const [composeOpen, setComposeOpen] = useState(false);
  const [composeMbId, setComposeMbId] = useState("");
  const [composeTo, setComposeTo] = useState("");
  const [composeCc, setComposeCc] = useState("");
  const [composeBcc, setComposeBcc] = useState("");
  const [composeSubject, setComposeSubject] = useState("");
  const [composeBody, setComposeBody] = useState("");
  const [composeInReplyTo, setComposeInReplyTo] = useState("");
  const [composeReferences, setComposeReferences] = useState("");
  const [composeFiles, setComposeFiles] = useState<File[]>([]);
  const [composeSending, setComposeSending] = useState(false);
  const composeFileRef = useRef<HTMLInputElement>(null);
  const [confirmDisconnectOpen, setConfirmDisconnectOpen] = useState(false);

  const selectedMb = useMemo(
    () => mailboxes.find((m) => m.id === selectedMbId) || null,
    [mailboxes, selectedMbId]
  );

  const loadMailboxes = useCallback(async () => {
    try {
      const res = await apiRequest<{
        success: boolean;
        data: { mailboxes: InboxMailbox[] };
      }>("/mail/mailboxes");
      setMailboxes(res.data.mailboxes);
      setSelectedMbId((prev) => {
        if (prev && res.data.mailboxes.some((m) => m.id === prev)) return prev;
        return res.data.mailboxes[0]?.id ?? null;
      });
    } catch (e) {
      setBanner({ kind: "err", text: e instanceof Error ? e.message : "Failed to load mailboxes." });
    }
  }, []);

  useEffect(() => {
    const t = setTimeout(() => setDebouncedSearch(search), 350);
    return () => clearTimeout(t);
  }, [search]);

  const loadSharedThreads = useCallback(async (mbId: number) => {
    try {
      const qs = new URLSearchParams({
        mailbox_id: String(mbId),
        folder: sharedFolder,
        assigned: assignedFilter,
        search: debouncedSearch.trim(),
        per_page: "50",
      });
      if (unreadOnly) qs.set("unread", "1");
      if (starredOnly) qs.set("starred", "1");
      const res = await apiRequest<{ success: boolean; data: { threads: MailThreadItem[] } }>(
        `/mail/threads?${qs.toString()}`
      );
      setThreads(res.data.threads);
    } catch (e) {
      setBanner({ kind: "err", text: e instanceof Error ? e.message : "Failed to load threads." });
    }
  }, [sharedFolder, assignedFilter, unreadOnly, starredOnly, debouncedSearch]);

  const loadSharedContext = useCallback(async (mbId: number) => {
    try {
      const [tplRes, teamRes] = await Promise.all([
        apiRequest<{ success: boolean; data: { templates: MailTemplateItem[] } }>(`/mail/templates?mailbox_id=${mbId}`),
        apiRequest<{ success: boolean; data: { members: AssigneeOption[] } }>(`/mail/team-members?mailbox_id=${mbId}`),
      ]);
      setTemplates(tplRes.data.templates);
      setTeamMembers(teamRes.data.members);
    } catch {
      // non-fatal
    }
  }, []);

  const loadThreadDetail = useCallback(async (threadId: number) => {
    try {
      const res = await apiRequest<{
        success: boolean;
        data: { thread: MailThreadItem; messages: MailMessageItem[] };
      }>(`/mail/threads/${threadId}?mark_read=1`);
      setActiveThread(res.data.thread);
      setThreadMessages(res.data.messages);
      setReplyTo(res.data.thread.counterparty_email || "");
      setReplyCc("");
      setShowRemoteImagesMap({});
      setPlainModeMap({});
      setThreads((prev) => prev.map((t) => (t.id === threadId ? { ...t, unread_count: 0 } : t)));
    } catch (e) {
      setBanner({ kind: "err", text: e instanceof Error ? e.message : "Failed to open conversation." });
    }
  }, []);

  const loadLiveFoldersAndList = useCallback(async (mbId: number, folder: string, q = "", page = 1) => {
    setLiveLoading(true);
    try {
      const [fRes, mRes] = await Promise.all([
        apiRequest<{ success: boolean; data: { folders: LiveFolderItem[] } }>(`/mail/live/${mbId}/folders`),
        apiRequest<{ success: boolean; data: { items: LiveMessageHeader[]; total: number; page: number } }>(
          `/mail/live/${mbId}/messages?folder=${encodeURIComponent(folder)}&page=${page}&search=${encodeURIComponent(q)}`
        ),
      ]);
      setLiveFolders(fRes.data.folders);
      setLiveHeaders(mRes.data.items);
      setLiveTotal(mRes.data.total ?? mRes.data.items.length);
      setLivePage(mRes.data.page ?? page);
    } catch (e) {
      setBanner({ kind: "err", text: e instanceof Error ? e.message : "Failed to connect to IMAP mailbox." });
    } finally {
      setLiveLoading(false);
    }
  }, []);

  useEffect(() => {
    if (!user) return;
    let cancelled = false;
    void Promise.resolve().then(() => {
      if (cancelled) return;
      void loadMailboxes();
    });
    return () => {
      cancelled = true;
    };
  }, [user, loadMailboxes]);

  useEffect(() => {
    if (!selectedMb) return;
    let cancelled = false;
    void Promise.resolve().then(() => {
      if (cancelled) return;
      void loadSharedContext(selectedMb.id);
      if (selectedMb.mailbox_type === "SHARED") {
        void loadSharedThreads(selectedMb.id);
      } else if (selectedMb.has_inapp_credentials && !selectedMb.suspended_login) {
        void loadLiveFoldersAndList(selectedMb.id, liveFolder, debouncedSearch, livePage);
      }
    });
    return () => {
      cancelled = true;
    };
  }, [selectedMb, loadSharedContext, loadSharedThreads, loadLiveFoldersAndList, liveFolder, debouncedSearch, livePage]);

  function handleSelectMailbox(mbId: number) {
    setSelectedMbId(mbId);
    setSelectedThreadId(null);
    setActiveThread(null);
    setThreads([]);
    setThreadMessages([]);
    setLiveHeaders([]);
    setLiveDetail(null);
    setLiveFolder("INBOX");
    setLivePage(1);
  }

  async function handleSyncCurrent() {
    if (!selectedMb) return;
    setBusySync(true);
    try {
      if (selectedMb.mailbox_type === "SHARED") {
        const res = await apiRequest<{ success: boolean; message: string }>(
          `/mail/mailboxes/${selectedMb.id}/sync`,
          { method: "POST", body: JSON.stringify({}) }
        );
        setBanner({ kind: "ok", text: res.message });
        await Promise.all([loadSharedThreads(selectedMb.id), loadMailboxes()]);
      } else if (selectedMb.has_inapp_credentials && !selectedMb.suspended_login) {
        await loadLiveFoldersAndList(selectedMb.id, liveFolder, search, livePage);
        setBanner({ kind: "ok", text: "Mailbox refreshed from server." });
      }
    } catch (e) {
      setBanner({ kind: "err", text: e instanceof Error ? e.message : "Sync failed." });
    } finally {
      setBusySync(false);
    }
  }

  async function handleOpenWebmailSso(mb: InboxMailbox) {
    try {
      const res = await apiRequest<{ success: boolean; data: { url: string } }>(
        `/mail/mailboxes/${mb.id}/webmail-sso`,
        { method: "POST", body: JSON.stringify({}) }
      );
      const safeUrl = getSafeHttpUrl(res.data.url);
      if (!safeUrl) {
        setBanner({ kind: "err", text: "Blocked unsafe Webmail SSO URL returned by server." });
        return;
      }
      window.open(safeUrl, "_blank", "noopener,noreferrer");
    } catch (e) {
      setBanner({ kind: "err", text: e instanceof Error ? e.message : "Webmail SSO unavailable right now." });
    }
  }

  async function handleConnectPersonal(e: React.FormEvent) {
    e.preventDefault();
    if (!selectedMb) return;
    setConnecting(true);
    try {
      const res = await apiRequest<{ success: boolean; message: string }>(
        `/mail/mailboxes/${selectedMb.id}/connect-inapp`,
        {
          method: "POST",
          body: JSON.stringify({ password: connectPw }),
        }
      );
      setConnectPw("");
      setBanner({ kind: "ok", text: res.message });
      await loadMailboxes();
    } catch (err) {
      setBanner({ kind: "err", text: err instanceof Error ? err.message : "Could not connect mailbox." });
    } finally {
      setConnecting(false);
    }
  }

  function handleDisconnectPersonal() {
    if (!selectedMb) return;
    setConfirmDisconnectOpen(true);
  }

  async function executeDisconnectPersonal() {
    if (!selectedMb) return;
    setConfirmDisconnectOpen(false);
    try {
      await apiRequest(`/mail/mailboxes/${selectedMb.id}/disconnect-inapp`, { method: "POST" });
      setLiveHeaders([]);
      setLiveDetail(null);
      await loadMailboxes();
      setBanner({ kind: "ok", text: "Stored IMAP credentials cleared." });
    } catch (err) {
      setBanner({ kind: "err", text: err instanceof Error ? err.message : "Failed to disconnect." });
    }
  }

  async function handlePatchThread(patch: Record<string, unknown>) {
    if (!activeThread || !selectedMb) return;
    try {
      const res = await apiRequest<{
        success: boolean;
        data: { thread: Partial<MailThreadItem> };
      }>(`/mail/threads/${activeThread.id}`, {
        method: "PATCH",
        body: JSON.stringify(patch),
      });
      setActiveThread((prev) => (prev ? { ...prev, ...res.data.thread } : prev));
      await loadSharedThreads(selectedMb.id);
    } catch (err) {
      setBanner({ kind: "err", text: err instanceof Error ? err.message : "Failed to update conversation." });
    }
  }

  async function handleSendReply(e: React.FormEvent) {
    e.preventDefault();
    if (!activeThread || !selectedMb || !replyBody.trim()) return;
    setReplySending(true);
    try {
      const fd = new FormData();
      fd.append("mode", replyMode);
      fd.append("body_text", replyBody);
      if (replyMode === "REPLY") {
        fd.append("to", replyTo);
        if (replyCc.trim()) fd.append("cc", replyCc);
        fd.append("mark_resolved", replyMarkResolved ? "1" : "0");
        replyFiles.forEach((f) => fd.append("attachments[]", f));
      }
      const res = await apiRequest<{ success: boolean; message: string }>(
        `/mail/threads/${activeThread.id}/reply`,
        { method: "POST", body: fd, isFormData: true }
      );
      setReplyBody("");
      setReplyFiles([]);
      setReplyMarkResolved(false);
      if (replyFileRef.current) replyFileRef.current.value = "";
      setBanner({ kind: "ok", text: res.message });
      await Promise.all([loadThreadDetail(activeThread.id), loadSharedThreads(selectedMb.id)]);
    } catch (err) {
      setBanner({ kind: "err", text: err instanceof Error ? err.message : "Failed to send." });
    } finally {
      setReplySending(false);
    }
  }

  async function handleConvertToTicket() {
    if (!activeThread) return;
    try {
      const res = await apiRequest<{ success: boolean; message: string; data: { ticket_id: number } }>(
        `/mail/threads/${activeThread.id}/convert-ticket`,
        { method: "POST" }
      );
      setActiveThread((prev) =>
        prev ? { ...prev, linked_entity_type: "SUPPORT_TICKET", linked_entity_id: res.data.ticket_id } : prev
      );
      setBanner({ kind: "ok", text: res.message });
    } catch (err) {
      setBanner({ kind: "err", text: err instanceof Error ? err.message : "Ticket conversion failed." });
    }
  }

  async function handleOpenLiveMessage(header: LiveMessageHeader) {
    if (!selectedMb) return;
    setLiveLoading(true);
    setLiveAllowImages(false);
    setLivePlainMode(false);
    try {
      const res = await apiRequest<{ success: boolean; data: { message: LiveMessageDetail } }>(
        `/mail/live/${selectedMb.id}/message?folder=${encodeURIComponent(header.folder)}&uid=${header.uid}`
      );
      setLiveDetail(res.data.message);
      setLiveHeaders((prev) => prev.map((h) => (h.uid === header.uid ? { ...h, is_read: true } : h)));
    } catch (err) {
      setBanner({ kind: "err", text: err instanceof Error ? err.message : "Unable to load email." });
    } finally {
      setLiveLoading(false);
    }
  }

  async function handleLiveAction(action: "MARK_READ" | "MARK_UNREAD" | "STAR" | "UNSTAR" | "ARCHIVE" | "TRASH" | "INBOX", header: LiveMessageHeader) {
    if (!selectedMb) return;
    try {
      await apiRequest(`/mail/live/${selectedMb.id}/action`, {
        method: "POST",
        body: JSON.stringify({ folder: header.folder, uid: header.uid, action }),
      });
      if (action === "ARCHIVE" || action === "TRASH" || action === "INBOX") {
        setLiveDetail(null);
        await loadLiveFoldersAndList(selectedMb.id, liveFolder, search, livePage);
      } else {
        const starVal = action === "STAR" ? true : action === "UNSTAR" ? false : header.is_starred;
        const readVal = action === "MARK_READ" ? true : action === "MARK_UNREAD" ? false : header.is_read;
        setLiveHeaders((prev) => prev.map((h) => (h.uid === header.uid ? { ...h, is_starred: starVal, is_read: readVal } : h)));
        setLiveDetail((prev) => (prev && prev.uid === header.uid ? { ...prev, is_starred: starVal, is_read: readVal } : prev));
      }
    } catch (err) {
      setBanner({ kind: "err", text: err instanceof Error ? err.message : "Action failed." });
    }
  }

  function openCompose(prefill?: {
    to?: string;
    cc?: string;
    subject?: string;
    body?: string;
    inReplyTo?: string;
    references?: string;
  }) {
    setComposeMbId(selectedMb ? String(selectedMb.id) : mailboxes[0] ? String(mailboxes[0].id) : "");
    setComposeTo(prefill?.to || "");
    setComposeCc(prefill?.cc || "");
    setComposeBcc("");
    setComposeSubject(prefill?.subject || "");
    setComposeBody(prefill?.body || "");
    setComposeInReplyTo(prefill?.inReplyTo || "");
    setComposeReferences(prefill?.references || "");
    setComposeFiles([]);
    setComposeOpen(true);
  }

  function buildQuotedBlock(msg: {
    from_name?: string | null;
    from_email?: string | null;
    to?: Array<{ email: string }>;
    subject: string;
    sent_at?: string | null;
    body_text?: string | null;
  }, isForward: boolean): string {
    const header = [
      isForward ? "---------- Forwarded message ---------" : "---------- Original message ---------",
      `From: ${msg.from_name ? `${msg.from_name} <${msg.from_email || ""}>` : msg.from_email || ""}`,
      msg.sent_at ? `Date: ${formatMailDate(msg.sent_at)}` : "",
      `Subject: ${msg.subject}`,
      msg.to && msg.to.length > 0 ? `To: ${msg.to.map((r) => r.email).join(", ")}` : "",
    ]
      .filter(Boolean)
      .join("\n");
    return `\n\n${header}\n\n${(msg.body_text || "").trim()}`;
  }

  async function handleSendCompose(e: React.FormEvent) {
    e.preventDefault();
    if (!composeMbId) return;
    setComposeSending(true);
    try {
      const fd = new FormData();
      fd.append("mailbox_id", composeMbId);
      fd.append("to", composeTo);
      if (composeCc.trim()) fd.append("cc", composeCc);
      if (composeBcc.trim()) fd.append("bcc", composeBcc);
      fd.append("subject", composeSubject);
      fd.append("body_text", composeBody);
      if (composeInReplyTo) fd.append("in_reply_to", composeInReplyTo);
      if (composeReferences) fd.append("references", composeReferences);
      composeFiles.forEach((f) => fd.append("attachments[]", f));

      const res = await apiRequest<{ success: boolean; message: string }>("/mail/compose", {
        method: "POST",
        body: fd,
        isFormData: true,
      });
      setComposeOpen(false);
      if (composeFileRef.current) composeFileRef.current.value = "";
      setBanner({ kind: "ok", text: res.message });
      if (selectedMb?.mailbox_type === "SHARED") {
        await loadSharedThreads(selectedMb.id);
      } else if (selectedMb?.has_inapp_credentials && !selectedMb.suspended_login) {
        if (liveFolder.toLowerCase().includes("sent")) {
          await loadLiveFoldersAndList(selectedMb.id, liveFolder, search, 1);
        }
      }
    } catch (err) {
      setBanner({ kind: "err", text: err instanceof Error ? err.message : "Failed to send email." });
    } finally {
      setComposeSending(false);
    }
  }

  function applyTemplate(tplId: string, target: "reply" | "compose") {
    const found = templates.find((t) => String(t.id) === tplId);
    if (!found) return;
    if (target === "reply") {
      setReplyBody((prev) => (prev.trim() ? `${prev}\n\n${found.body_text}` : found.body_text));
    } else {
      setComposeBody((prev) => (prev.trim() ? `${prev}\n\n${found.body_text}` : found.body_text));
      if (found.subject_prefix && !composeSubject.trim()) {
        setComposeSubject(found.subject_prefix);
      }
    }
  }

  if (loading || !user) {
    return <LoadingState label="Loading Domain Inbox..." />;
  }

  const canManageAccounts = userHasPermission(user, "mailbox_management");
  const hasSelection = Boolean(selectedThreadId || liveDetail);

  return (
    <AppShell
      user={user}
      title="Domain Email Inbox"
      subtitle="Unified shared team inboxes & personal @coachingsinsikar.com mailboxes"
      headerActions={
        <div className="flex items-center gap-2">
          {canManageAccounts && (
            <Link
              href="/mail-admin"
              className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold rounded-lg border border-slate-200 bg-white text-[#010440] hover:border-[#3B4FBF]/45 btn-tactile"
            >
              <Settings className="w-3.5 h-3.5" />
              <span>Manage Accounts</span>
            </Link>
          )}
          {selectedMb && (
            <>
              <button
                type="button"
                disabled={busySync}
                onClick={() => void handleSyncCurrent()}
                className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold rounded-lg border border-slate-200 bg-white text-[#010440] hover:border-[#3B4FBF]/45 btn-tactile"
              >
                <RefreshCw className={`w-3.5 h-3.5 ${busySync ? "animate-spin" : ""}`} />
                <span>Sync</span>
              </button>
              <button
                type="button"
                onClick={() => openCompose()}
                disabled={!selectedMb.access.can_reply}
                className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold rounded-lg bg-[#3B4FBF] text-white border border-[#3B4FBF] hover:bg-[#2f41a5] btn-tactile disabled:opacity-50"
              >
                <PenSquare className="w-3.5 h-3.5" />
                <span>Compose</span>
              </button>
            </>
          )}
        </div>
      }
    >
      <div className="space-y-3">
        {banner && (
          <div
            role={banner.kind === "err" ? "alert" : "status"}
            className={`px-3 py-2 rounded-md border text-xs font-medium flex items-center justify-between gap-2 ${
              banner.kind === "ok"
                ? "bg-emerald-50 border-emerald-200 text-emerald-900"
                : "bg-red-50 border-red-200 text-red-900"
            }`}
          >
            <span>{banner.text}</span>
            <button type="button" onClick={() => setBanner(null)} className="text-[11px] font-semibold underline">
              Dismiss
            </button>
          </div>
        )}

        {mailboxes.length === 0 ? (
          <div className="card-clean rounded-xl p-10 text-center space-y-3">
            <Mail className="w-10 h-10 text-[#94A3B8] mx-auto" />
            <div className="text-sm font-bold text-[#010440]">No domain mailbox linked to your account yet</div>
            <p className="text-xs text-[#64748B] max-w-md mx-auto">
              Ask your Admin to create your official <code>@coachingsinsikar.com</code> account or assign you to a shared team inbox.
            </p>
            {canManageAccounts && (
              <Link
                href="/mail-admin"
                className="inline-flex items-center gap-1.5 px-4 py-2 rounded-lg bg-[#3B4FBF] text-white text-xs font-semibold border border-[#3B4FBF]"
              >
                <Settings className="w-3.5 h-3.5" />
                <span>Go to Email Accounts Manager</span>
              </Link>
            )}
          </div>
        ) : (
          <div className="grid grid-cols-1 lg:grid-cols-12 gap-3 min-h-[68vh]">
            {/* LEFT PANE: Mailboxes & Folders */}
            <aside className="lg:col-span-3 card-clean rounded-xl p-3 space-y-3 flex flex-col">
              <div>
                <div className="text-[10.5px] font-bold uppercase tracking-wider text-[#64748B] mb-1.5">
                  Mailboxes
                </div>
                <div className="space-y-1">
                  {mailboxes.map((mb) => {
                    const active = mb.id === selectedMbId;
                    return (
                      <button
                        key={mb.id}
                        type="button"
                        onClick={() => handleSelectMailbox(mb.id)}
                        className={`w-full text-left px-3 py-2.5 rounded-xl border-0 btn-tactile ${
                          active
                            ? "bg-[#3B4FBF]/[0.09] text-[#010440]"
                            : "bg-transparent text-[#334155] hover:bg-[#F6F8FA]"
                        }`}
                      >
                        <div className="flex items-center justify-between gap-2">
                          <span className={`text-xs truncate ${active ? "font-semibold" : "font-medium"}`}>{mb.display_name}</span>
                          {mb.mailbox_type === "SHARED" && mb.unread_threads_count > 0 && (
                            <span className="px-1.5 min-w-[18px] h-[18px] inline-flex items-center justify-center rounded-full bg-[#3B4FBF] text-white text-[10px] font-semibold tabular-nums">
                              {mb.unread_threads_count}
                            </span>
                          )}
                        </div>
                        <div className="text-[11px] font-mono text-[#4B71BF] truncate mt-0.5">{mb.email_address}</div>
                        <div className="text-[10px] text-slate-400 mt-0.5">
                          {mb.mailbox_type === "SHARED" ? "Shared" : "Personal"} · {mb.has_inapp_credentials ? "Connected" : "SSO Ready"}
                        </div>
                      </button>
                    );
                  })}
                </div>
              </div>

              {selectedMb && (
                <>
                  <div className="border-t border-slate-200 pt-2.5">
                    <div className="text-[10.5px] font-bold uppercase tracking-wider text-[#64748B] mb-1.5">
                      Folders
                    </div>
                    {selectedMb.mailbox_type === "SHARED" ? (
                      <div className="space-y-1">
                        {SHARED_FOLDERS.map((f) => (
                          <button
                            key={f.id}
                            type="button"
                            onClick={() => setSharedFolder(f.id)}
                            className={`w-full text-left px-2.5 py-1.5 rounded-lg text-xs font-medium border btn-tactile ${
                              sharedFolder === f.id
                                ? "bg-[#F6F8FA] border-[#3B4FBF] text-[#3B4FBF] font-semibold"
                                : "border-transparent text-[#334155] hover:bg-[#F6F8FA]"
                            }`}
                          >
                            {f.label}
                          </button>
                        ))}
                        <div className="pt-2.5 space-y-2 border-t border-[#CCD3D9]/45 mt-2">
                          <div className="flex items-center gap-0.5 p-0.5 rounded-lg bg-[#EEF1F5]">
                            {(["ALL", "ME", "UNASSIGNED"] as const).map((a) => (
                              <button
                                key={a}
                                type="button"
                                onClick={() => setAssignedFilter(a)}
                                className={`flex-1 px-2 py-1 rounded-md text-[10.5px] transition-colors ${
                                  assignedFilter === a
                                    ? "bg-white text-[#010440] font-semibold shadow-[0_1px_2px_rgba(1,4,64,0.06)]"
                                    : "bg-transparent text-slate-500 font-medium hover:text-[#010440]"
                                }`}
                              >
                                {a === "ALL" ? "All" : a === "ME" ? "Mine" : "Open"}
                              </button>
                            ))}
                          </div>
                          <div className="flex flex-wrap gap-1.5">
                            <button
                              type="button"
                              onClick={() => setUnreadOnly((v) => !v)}
                              className={`px-2.5 py-1 rounded-full text-[10.5px] font-medium transition-colors ${
                                unreadOnly ? "bg-[#3B4FBF]/[0.12] text-[#3B4FBF]" : "bg-[#F1F4F7] text-slate-600 hover:bg-[#E7ECF2]"
                              }`}
                            >
                              Unread
                            </button>
                            <button
                              type="button"
                              onClick={() => setStarredOnly((v) => !v)}
                              className={`px-2.5 py-1 rounded-full text-[10.5px] font-medium transition-colors ${
                                starredOnly ? "bg-[#99A637]/20 text-[#495113]" : "bg-[#F1F4F7] text-slate-600 hover:bg-[#E7ECF2]"
                              }`}
                            >
                              Starred
                            </button>
                          </div>
                        </div>
                      </div>
                    ) : (
                      <div className="space-y-1">
                        {(liveFolders.length > 0 ? liveFolders : [{ name: "INBOX", label: "INBOX" }]).map((f) => (
                          <button
                            key={f.name}
                            type="button"
                            onClick={() => {
                              setLiveFolder(f.name);
                              setLivePage(1);
                              setLiveDetail(null);
                            }}
                            className={`w-full text-left px-2.5 py-1.5 rounded-lg text-xs font-medium border btn-tactile ${
                              liveFolder === f.name
                                ? "bg-[#F6F8FA] border-[#3B4FBF] text-[#3B4FBF] font-semibold"
                                : "border-transparent text-[#334155] hover:bg-[#F6F8FA]"
                            }`}
                          >
                            {f.label}
                          </button>
                        ))}
                      </div>
                    )}
                  </div>

                  {/* Storage & Quick Webmail Actions */}
                  <div className="mt-auto border-t border-slate-200 pt-2.5 space-y-2">
                    <div>
                      <div className="flex justify-between text-[10.5px] text-[#64748B] tabular-nums">
                        <span>Storage</span>
                        <span>
                          {selectedMb.used_mb} / {selectedMb.quota_mb > 0 ? `${selectedMb.quota_mb} MB` : "∞"}
                        </span>
                      </div>
                      <div className="h-1.5 bg-slate-200 rounded-full overflow-hidden mt-1">
                        <div
                          className={`h-full ${selectedMb.usage_pct >= 90 ? "bg-red-500" : selectedMb.usage_pct >= 80 ? "bg-amber-500" : "bg-[#3B4FBF]"}`}
                          style={{ width: `${selectedMb.quota_mb > 0 ? Math.min(100, selectedMb.usage_pct) : 10}%` }}
                        />
                      </div>
                    </div>
                    <button
                      type="button"
                      onClick={() => void handleOpenWebmailSso(selectedMb)}
                      className="w-full py-1.5 rounded-lg border border-slate-200 bg-[#F6F8FA] text-[11px] font-semibold text-[#010440] hover:border-[#3B4FBF]/45 btn-tactile inline-flex items-center justify-center gap-1.5"
                    >
                      <ExternalLink className="w-3 h-3" />
                      <span>Open Webmail (SSO)</span>
                    </button>
                    {selectedMb.access.can_manage && selectedMb.has_inapp_credentials && (
                      <button
                        type="button"
                        onClick={() => void handleDisconnectPersonal()}
                        className="w-full py-1 text-[10.5px] font-medium text-[#64748B] hover:text-red-600"
                      >
                        Disconnect stored IMAP login
                      </button>
                    )}
                  </div>
                </>
              )}
            </aside>

            {/* MIDDLE PANE: Thread / Message List */}
            <section
              className={`lg:col-span-4 card-clean rounded-xl flex flex-col overflow-hidden ${
                hasSelection ? "hidden lg:flex" : "flex"
              }`}
            >
              <div className="p-3 border-b border-[#CCD3D9]/50 bg-white flex items-center gap-2">
                <div className="relative flex-1">
                  <Search className="w-3.5 h-3.5 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2" />
                  <input
                    value={search}
                    onChange={(e) => {
                      setSearch(e.target.value);
                      setLivePage(1);
                    }}
                    placeholder="Search messages"
                    className="w-full pl-9 pr-3 py-2 text-xs rounded-xl border-0 bg-[#F4F6F9] focus:bg-white focus:ring-1 focus:ring-[#3B4FBF]/40 text-[#010440] placeholder:text-slate-400"
                  />
                </div>
              </div>

              <div className="flex-1 overflow-y-auto ocs-scroll p-2 space-y-1 max-h-[65vh]">
                {selectedMb?.mailbox_type === "SHARED" ? (
                  threads.length === 0 ? (
                    <div className="p-8 text-center text-xs text-[#64748B]">
                      {selectedMb.has_inapp_credentials
                        ? "No conversations in this folder."
                        : "Connect IMAP password for this shared mailbox to sync incoming emails."}
                    </div>
                  ) : (
                    threads.map((t) => {
                      const active = t.id === selectedThreadId;
                      return (
                        <button
                          key={t.id}
                          type="button"
                          onClick={() => {
                            setSelectedThreadId(t.id);
                            void loadThreadDetail(t.id);
                          }}
                          className={`w-full text-left px-3 py-3 rounded-xl transition-colors ${
                            active ? "bg-[#3B4FBF]/[0.08]" : "hover:bg-[#F6F8FA]"
                          }`}
                        >
                          <div className="flex items-center justify-between gap-2">
                            <span className={`text-xs truncate ${t.unread_count > 0 ? "font-semibold text-[#010440]" : "font-medium text-[#334155]"}`}>
                              {t.unread_count > 0 && <span className="inline-block w-1.5 h-1.5 rounded-full bg-[#3B4FBF] mr-1.5 align-middle" />}
                              {t.counterparty_name || t.counterparty_email || "Unknown Sender"}
                            </span>
                            <span className="text-[10.5px] text-slate-400 shrink-0 tabular-nums">{formatMailDate(t.last_message_at)}</span>
                          </div>
                          <div className={`text-[11.5px] truncate mt-0.5 ${t.unread_count > 0 ? "font-semibold text-[#010440]" : "text-slate-600"}`}>
                            {t.subject}
                          </div>
                          <div className="text-[11px] text-slate-400 truncate mt-0.5">{t.snippet}</div>
                          <div className="flex flex-wrap items-center gap-1.5 mt-2">
                            <span
                              className={`px-2 py-0.5 rounded-full text-[9.5px] font-semibold ${
                                t.status === "OPEN"
                                  ? "bg-[#3B4FBF]/10 text-[#3B4FBF]"
                                  : t.status === "RESOLVED"
                                  ? "bg-[#99A637]/15 text-[#495113]"
                                  : "bg-[#F1F4F7] text-slate-500"
                              }`}
                            >
                              {t.status}
                            </span>
                            {t.priority !== "NORMAL" && (
                              <span className="px-2 py-0.5 rounded-full text-[9.5px] font-semibold bg-amber-50 text-amber-800">
                                {t.priority}
                              </span>
                            )}
                            {t.assignee_name && (
                              <span className="px-2 py-0.5 rounded-full text-[9.5px] bg-[#F1F4F7] text-slate-600">
                                {t.assignee_name}
                              </span>
                            )}
                            {t.is_starred && <Star className="w-3 h-3 text-[#99A637] fill-[#99A637]" />}
                          </div>
                        </button>
                      );
                    })
                  )
                ) : selectedMb?.suspended_login ? (
                  <div className="p-6 text-center text-xs text-amber-900 bg-amber-50/70 space-y-2">
                    <div className="font-semibold">Mailbox login is currently suspended</div>
                    <p className="text-[11px]">
                      Resume login in{" "}
                      {canManageAccounts ? (
                        <Link href="/mail-admin" className="underline font-semibold text-[#3B4FBF]">
                          Email Accounts (/mail-admin)
                        </Link>
                      ) : (
                        <span>Email Accounts (/mail-admin)</span>
                      )}{" "}
                      to read or sync emails.
                    </p>
                  </div>
                ) : !selectedMb?.has_inapp_credentials ? (
                  <div className="p-6 text-center text-xs text-[#64748B]">
                    Connect your mailbox password on the right panel to view live IMAP messages in-app, or use <strong>Open Webmail (SSO)</strong>.
                  </div>
                ) : liveLoading && liveHeaders.length === 0 ? (
                  <div className="p-8 text-center text-xs text-[#64748B]">Loading messages from IMAP...</div>
                ) : liveHeaders.length === 0 ? (
                  <div className="p-8 text-center text-xs text-[#64748B]">Folder is empty.</div>
                ) : (
                  liveHeaders.map((h) => {
                    const active = liveDetail?.uid === h.uid && liveDetail?.folder === h.folder;
                    return (
                      <button
                        key={`${h.folder}-${h.uid}`}
                        type="button"
                        onClick={() => void handleOpenLiveMessage(h)}
                        className={`w-full text-left px-3 py-3 rounded-xl transition-colors ${
                          active ? "bg-[#3B4FBF]/[0.08]" : "hover:bg-[#F6F8FA]"
                        }`}
                      >
                        <div className="flex items-center justify-between gap-2">
                          <span className={`text-xs truncate ${!h.is_read ? "font-bold text-[#010440]" : "font-medium text-[#334155]"}`}>
                            {!h.is_read && <span className="inline-block w-1.5 h-1.5 rounded-full bg-[#3B4FBF] mr-1.5 align-middle" />}
                            {h.from_name || h.from_email || "Unknown"}
                          </span>
                          <span className="text-[10px] text-[#64748B] shrink-0 tabular-nums">{formatMailDate(h.sent_at)}</span>
                        </div>
                        <div className="flex items-center justify-between gap-2 mt-0.5">
                          <span className={`text-[11.5px] truncate ${!h.is_read ? "font-semibold text-[#010440]" : "text-[#475569]"}`}>
                            {h.subject}
                          </span>
                          {h.is_starred && <Star className="w-3 h-3 text-amber-500 fill-amber-400 shrink-0" />}
                        </div>
                      </button>
                    );
                  })
                )}
              </div>

              {selectedMb?.mailbox_type === "PERSONAL" && selectedMb.has_inapp_credentials && !selectedMb.suspended_login && liveTotal > 25 && (
                <div className="px-3 py-2 border-t border-slate-200 bg-[#F6F8FA] flex items-center justify-between text-[11px]">
                  <span className="text-[#475569] tabular-nums">
                    Page {livePage} of {Math.max(1, Math.ceil(liveTotal / 25))} · {liveTotal} mails
                  </span>
                  <div className="flex items-center gap-1">
                    <button
                      type="button"
                      disabled={livePage <= 1 || liveLoading}
                      onClick={() => setLivePage((p) => Math.max(1, p - 1))}
                      className="px-2 py-0.5 rounded-md border border-slate-200 bg-white disabled:opacity-50"
                    >
                      Prev
                    </button>
                    <button
                      type="button"
                      disabled={livePage >= Math.ceil(liveTotal / 25) || liveLoading}
                      onClick={() => setLivePage((p) => p + 1)}
                      className="px-2 py-0.5 rounded-md border border-slate-200 bg-white disabled:opacity-50"
                    >
                      Next
                    </button>
                  </div>
                </div>
              )}
            </section>

            {/* RIGHT PANE: Reading & Actions */}
            <section
              className={`lg:col-span-5 card-clean rounded-xl flex flex-col overflow-hidden ${
                !hasSelection && (selectedMb?.has_inapp_credentials || threads.length > 0)
                  ? "hidden lg:flex"
                  : "flex"
              }`}
            >
              {selectedMb && selectedMb.suspended_login && !activeThread ? (
                <div className="p-6 m-auto max-w-sm text-center space-y-3">
                  <Lock className="w-8 h-8 text-amber-600 mx-auto" />
                  <h3 className="text-sm font-bold text-[#010440]">Login Access Suspended</h3>
                  <p className="text-[11.5px] text-[#64748B]">
                    <strong className="font-mono text-[#010440]">{selectedMb.email_address}</strong> is currently login-suspended on cPanel. Resume login first to connect IMAP, read, or send mail.
                  </p>
                  {canManageAccounts && (
                    <Link
                      href="/mail-admin"
                      className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-[#3B4FBF] text-white text-xs font-semibold border border-[#3B4FBF]"
                    >
                      <Settings className="w-3.5 h-3.5" />
                      <span>Go to Email Accounts &amp; Resume</span>
                    </Link>
                  )}
                </div>
              ) : selectedMb && !selectedMb.has_inapp_credentials && !activeThread ? (
                <div className="p-6 m-auto max-w-sm space-y-4">
                  <div className="text-center space-y-1">
                    <Lock className="w-8 h-8 text-[#3B4FBF] mx-auto" />
                    <h3 className="text-sm font-bold text-[#010440]">Connect In-App Inbox</h3>
                    <p className="text-[11.5px] text-[#64748B]">
                      Enter the password for <strong className="font-mono text-[#010440]">{selectedMb.email_address}</strong> once. It is verified via IMAP and stored encrypted with the app key.
                    </p>
                  </div>
                  {selectedMb.access.can_manage && (
                    <form onSubmit={handleConnectPersonal} className="space-y-2.5">
                      <input
                        type="password"
                        required
                        value={connectPw}
                        onChange={(e) => setConnectPw(e.target.value)}
                        placeholder="Mailbox password"
                        className="w-full px-3 py-2 text-xs rounded-lg border border-slate-200 bg-white"
                      />
                      <button
                        type="submit"
                        disabled={connecting}
                        className="w-full py-2 rounded-lg bg-[#3B4FBF] text-white text-xs font-semibold border border-[#3B4FBF] btn-tactile inline-flex items-center justify-center gap-1.5"
                      >
                        <KeyRound className="w-3.5 h-3.5" />
                        <span>{connecting ? "Verifying IMAP..." : "Verify & Connect In-App"}</span>
                      </button>
                    </form>
                  )}
                  <div className="text-center border-t border-slate-200 pt-3">
                    <p className="text-[10.5px] text-[#64748B] mb-2">Or open directly without entering password:</p>
                    <button
                      type="button"
                      onClick={() => void handleOpenWebmailSso(selectedMb)}
                      className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-slate-200 bg-[#F6F8FA] text-xs font-semibold text-[#010440] hover:border-[#3B4FBF]/45"
                    >
                      <ExternalLink className="w-3.5 h-3.5" />
                      <span>Open Webmail (1-Click SSO)</span>
                    </button>
                  </div>
                </div>
              ) : activeThread ? (
                /* SHARED THREAD VIEW */
                <div className="flex flex-col h-full">
                  <div className="p-3 border-b border-slate-200 bg-[#F6F8FA] space-y-2">
                    <div className="flex items-start justify-between gap-2">
                      <div className="flex items-start gap-2 min-w-0">
                        <button
                          type="button"
                          aria-label="Back to messages"
                          onClick={() => {
                            setSelectedThreadId(null);
                            setActiveThread(null);
                          }}
                          className="lg:hidden p-1 rounded-lg border border-slate-200 bg-white"
                        >
                          <ArrowLeft className="w-3.5 h-3.5" />
                        </button>
                        <div className="min-w-0">
                          <h2 className="text-sm font-bold text-[#010440] break-words">{activeThread.subject}</h2>
                          <div className="text-[11px] text-[#64748B]">
                            {activeThread.counterparty_name || "Unknown Sender"}
                            {activeThread.counterparty_email ? ` <${activeThread.counterparty_email}>` : ""}
                          </div>
                        </div>
                      </div>
                      <div className="flex items-center gap-1 shrink-0">
                        {selectedMb?.access.can_reply && (
                          <button
                            type="button"
                            aria-label="Forward latest message"
                            onClick={() => {
                              const lastMsg = [...threadMessages].reverse().find((m) => m.direction !== "INTERNAL_NOTE");
                              if (!lastMsg) return;
                              openCompose({
                                to: "",
                                subject: activeThread.subject.toLowerCase().startsWith("fwd:") ? activeThread.subject : `Fwd: ${activeThread.subject}`,
                                body: buildQuotedBlock(lastMsg, true),
                              });
                            }}
                            className="p-1.5 rounded-lg border border-slate-200 bg-white"
                            title="Forward latest message"
                          >
                            <Forward className="w-3.5 h-3.5 text-[#3B4FBF]" />
                          </button>
                        )}
                        {(selectedMb?.access.can_reply || selectedMb?.access.can_manage) && (
                          <>
                            <button
                              type="button"
                              aria-label={activeThread.is_starred ? "Unstar conversation" : "Star conversation"}
                              onClick={() => void handlePatchThread({ is_starred: !activeThread.is_starred })}
                              className="p-1.5 rounded-lg border border-slate-200 bg-white"
                              title="Star"
                            >
                              <Star className={`w-3.5 h-3.5 ${activeThread.is_starred ? "text-amber-500 fill-amber-400" : "text-[#64748B]"}`} />
                            </button>
                            <button
                              type="button"
                              aria-label="Archive conversation"
                              onClick={() => void handlePatchThread({ folder: "ARCHIVED", status: "ARCHIVED" })}
                              className="p-1.5 rounded-lg border border-slate-200 bg-white"
                              title="Archive"
                            >
                              <Archive className="w-3.5 h-3.5 text-[#334155]" />
                            </button>
                            <button
                              type="button"
                              aria-label="Move conversation to trash"
                              onClick={() => void handlePatchThread({ folder: "TRASH" })}
                              className="p-1.5 rounded-lg border border-slate-200 bg-white"
                              title="Move to Trash (Safe)"
                            >
                              <Trash2 className="w-3.5 h-3.5 text-red-600" />
                            </button>
                          </>
                        )}
                      </div>
                    </div>

                    <div className="flex flex-wrap items-center gap-2 text-[11px]">
                      <select
                        disabled={!selectedMb?.access.can_reply && !selectedMb?.access.can_manage}
                        value={activeThread.status}
                        onChange={(e) => void handlePatchThread({ status: e.target.value })}
                        className="px-2 py-1 rounded-lg border border-slate-200 bg-white font-semibold text-[#010440] disabled:opacity-60"
                      >
                        <option value="OPEN">OPEN</option>
                        <option value="PENDING">PENDING</option>
                        <option value="RESOLVED">RESOLVED</option>
                        <option value="ARCHIVED">ARCHIVED</option>
                      </select>
                      <select
                        disabled={!selectedMb?.access.can_reply && !selectedMb?.access.can_manage}
                        value={activeThread.priority}
                        onChange={(e) => void handlePatchThread({ priority: e.target.value })}
                        className="px-2 py-1 rounded-lg border border-slate-200 bg-white font-semibold text-[#010440] disabled:opacity-60"
                      >
                        <option value="LOW">LOW</option>
                        <option value="NORMAL">NORMAL</option>
                        <option value="HIGH">HIGH</option>
                        <option value="URGENT">URGENT</option>
                      </select>
                      {selectedMb?.access.can_assign && (
                        <select
                          value={activeThread.assigned_to_user_id ? String(activeThread.assigned_to_user_id) : ""}
                          onChange={(e) =>
                            void handlePatchThread({ assigned_to_user_id: e.target.value ? Number(e.target.value) : null })
                          }
                          className="px-2 py-1 rounded-lg border border-slate-200 bg-white text-[#010440]"
                        >
                          <option value="">Unassigned</option>
                          {teamMembers.map((tm) => (
                            <option key={tm.id} value={tm.id}>{tm.name}</option>
                          ))}
                        </select>
                      )}
                      {activeThread.linked_entity_type === "SUPPORT_TICKET" ? (
                        <span className="px-2 py-1 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-800 font-semibold">
                          Ticket #{activeThread.linked_entity_id}
                        </span>
                      ) : (selectedMb?.access.can_reply || selectedMb?.access.can_manage) ? (
                        <button
                          type="button"
                          onClick={() => void handleConvertToTicket()}
                          className="inline-flex items-center gap-1 px-2 py-1 rounded-lg border border-slate-200 bg-white font-semibold text-[#3B4FBF]"
                        >
                          <Ticket className="w-3 h-3" />
                          <span>Convert to Ticket</span>
                        </button>
                      ) : null}
                    </div>

                    {/* Labels */}
                    <div className="flex flex-wrap items-center gap-1.5">
                      <Tag className="w-3 h-3 text-[#64748B]" />
                      {Array.from(new Set(activeThread.labels)).map((lbl) => (
                        <button
                          key={lbl}
                          type="button"
                          disabled={!selectedMb?.access.can_reply && !selectedMb?.access.can_manage}
                          onClick={() => void handlePatchThread({ labels: activeThread.labels.filter((x) => x !== lbl) })}
                          className="px-1.5 py-0.5 rounded-md bg-indigo-50 border border-indigo-200 text-[10px] font-semibold text-[#3B4FBF] disabled:opacity-70"
                          title="Click to remove label"
                        >
                          {lbl} ×
                        </button>
                      ))}
                      {(selectedMb?.access.can_reply || selectedMb?.access.can_manage) && (
                        <input
                          value={labelInput}
                          onChange={(e) => setLabelInput(e.target.value)}
                          onKeyDown={(e) => {
                            if (e.key === "Enter" && labelInput.trim()) {
                              e.preventDefault();
                              const nextLabel = labelInput.trim();
                              if (!activeThread.labels.includes(nextLabel)) {
                                void handlePatchThread({ labels: [...activeThread.labels, nextLabel] });
                              }
                              setLabelInput("");
                            }
                          }}
                          placeholder="+ label + Enter"
                          className="px-2 py-0.5 text-[10.5px] rounded-md border border-slate-200 bg-white w-28"
                        />
                      )}
                    </div>
                  </div>

                  {/* Conversation Messages */}
                  <div className="flex-1 overflow-y-auto p-3 space-y-3 max-h-[42vh]">
                    {threadMessages.map((msg) => {
                      const isNote = msg.direction === "INTERNAL_NOTE";
                      const isOut = msg.direction === "OUT";
                      const allowImgs = Boolean(showRemoteImagesMap[msg.id]);
                      const plainOnly = Boolean(plainModeMap[msg.id]);
                      return (
                        <div
                          key={msg.id}
                          className={`rounded-md border overflow-hidden ${
                            isNote
                              ? "border-amber-300 bg-amber-50"
                              : isOut
                              ? "border-indigo-200 bg-indigo-50/30"
                              : "border-slate-200 bg-white"
                          }`}
                        >
                          <div className="px-3 py-2 border-b border-black/5 flex items-center justify-between gap-2 text-[11px]">
                            <div className="min-w-0 truncate">
                              <span className="font-bold text-[#010440]">
                                {isNote ? `INTERNAL NOTE · ${msg.sent_by_name || msg.from_name}` : msg.from_name || msg.from_email}
                              </span>
                              {isNote && (
                                <span className="ml-1.5 px-1.5 py-0.5 rounded-md bg-amber-200/70 text-amber-950 text-[9.5px] font-bold">
                                  HIDDEN FROM SENDER
                                </span>
                              )}
                              {isOut && msg.sent_by_name && (
                                <span className="ml-1.5 text-[#64748B]">(via {msg.sent_by_name})</span>
                              )}
                            </div>
                            <span className="text-[10px] text-[#64748B] shrink-0 tabular-nums">{formatMailDate(msg.sent_at)}</span>
                          </div>

                          {!isNote && msg.has_remote_images && !allowImgs && !plainOnly && (
                            <div className="px-3 py-1.5 bg-[#F6F8FA] border-b border-slate-100 flex items-center justify-between text-[10.5px]">
                              <span className="text-[#475569]">Remote images blocked for privacy</span>
                              <button
                                type="button"
                                onClick={() => setShowRemoteImagesMap((p) => ({ ...p, [msg.id]: true }))}
                                className="font-semibold text-[#3B4FBF] inline-flex items-center gap-1"
                              >
                                <Eye className="w-3 h-3" />
                                Load images
                              </button>
                            </div>
                          )}

                          {isNote || plainOnly ? (
                            <pre className="p-3 text-xs whitespace-pre-wrap font-sans text-[#0f172a] leading-relaxed">
                              {msg.body_text || "(Empty)"}
                            </pre>
                          ) : (
                            <iframe
                              title={`Email message ${msg.id}`}
                              sandbox=""
                              srcDoc={buildSandboxedEmailSrcDoc(msg.body_html_sanitized || "", allowImgs)}
                              className="w-full min-h-[140px] max-h-[340px] border-0 bg-white"
                            />
                          )}

                          {!isNote && (
                            <div className="px-3 py-1 border-t border-slate-100 flex items-center justify-between text-[10px] text-[#64748B]">
                              <button
                                type="button"
                                onClick={() => setPlainModeMap((p) => ({ ...p, [msg.id]: !plainOnly }))}
                                className="underline"
                              >
                                {plainOnly ? "Show HTML" : "Show plain text"}
                              </button>
                              {msg.delivery_provider && <span>{msg.delivery_provider}</span>}
                            </div>
                          )}

                          {msg.attachments.length > 0 && (
                            <div className="px-3 py-2 border-t border-slate-200 bg-[#F6F8FA] flex flex-wrap gap-1.5">
                              {msg.attachments.map((att) => (
                                <button
                                  key={att.id ?? att.original_name}
                                  type="button"
                                  onClick={() => {
                                    if (att.id) {
                                      void downloadAuthedFile(`/mail/attachments/${att.id}/download`, att.original_name).catch((err) => {
                                        setBanner({
                                          kind: "err",
                                          text: err instanceof Error ? err.message : "Failed to download attachment.",
                                        });
                                      });
                                    }
                                  }}
                                  className="inline-flex items-center gap-1 px-2 py-1 rounded-md border border-slate-200 bg-white text-[10.5px] font-medium text-[#010440] hover:border-[#3B4FBF]/45"
                                >
                                  <Paperclip className="w-3 h-3 text-[#3B4FBF]" />
                                  <span className="max-w-[160px] truncate">{att.original_name}</span>
                                  <span className="text-[#64748B]">({formatBytes(att.size_bytes)})</span>
                                  <Download className="w-3 h-3" />
                                </button>
                              ))}
                            </div>
                          )}
                        </div>
                      );
                    })}
                  </div>

                  {/* Reply / Internal Note Composer */}
                  {(selectedMb?.access.can_reply || selectedMb?.access.can_manage) && (
                  <form onSubmit={handleSendReply} className="p-3 border-t border-slate-200 bg-[#F6F8FA] space-y-2">
                    <div className="flex items-center justify-between gap-2">
                      <div className="flex items-center gap-1">
                        <button
                          type="button"
                          onClick={() => setReplyMode("REPLY")}
                          className={`px-2.5 py-1 rounded-lg text-[11px] font-semibold border inline-flex items-center gap-1 ${
                            replyMode === "REPLY"
                              ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                              : "bg-white text-[#334155] border-slate-200"
                          }`}
                        >
                          <Reply className="w-3 h-3" />
                          Reply
                        </button>
                        <button
                          type="button"
                          onClick={() => setReplyMode("INTERNAL_NOTE")}
                          className={`px-2.5 py-1 rounded-lg text-[11px] font-semibold border inline-flex items-center gap-1 ${
                            replyMode === "INTERNAL_NOTE"
                              ? "bg-amber-500 text-white border-amber-500"
                              : "bg-white text-[#334155] border-slate-200"
                          }`}
                        >
                          <MessageSquarePlus className="w-3 h-3" />
                          Internal Note
                        </button>
                      </div>
                      {templates.length > 0 && (
                        <select
                          defaultValue=""
                          onChange={(e) => {
                            applyTemplate(e.target.value, "reply");
                            e.target.value = "";
                          }}
                          className="px-2 py-1 text-[11px] rounded-lg border border-slate-200 bg-white max-w-[160px]"
                        >
                          <option value="">Insert template...</option>
                          {templates.map((t) => (
                            <option key={t.id} value={t.id}>{t.name}</option>
                          ))}
                        </select>
                      )}
                    </div>

                    {replyMode === "REPLY" && (
                      <div className="grid grid-cols-1 sm:grid-cols-2 gap-1.5">
                        <input
                          required
                          value={replyTo}
                          onChange={(e) => setReplyTo(e.target.value)}
                          placeholder="To email(s)"
                          className="px-2 py-1 text-[11px] rounded-lg border border-slate-200 bg-white"
                        />
                        <input
                          value={replyCc}
                          onChange={(e) => setReplyCc(e.target.value)}
                          placeholder="CC (optional)"
                          className="px-2 py-1 text-[11px] rounded-lg border border-slate-200 bg-white"
                        />
                      </div>
                    )}

                    <textarea
                      required
                      rows={3}
                      value={replyBody}
                      onChange={(e) => setReplyBody(e.target.value)}
                      placeholder={
                        replyMode === "INTERNAL_NOTE"
                          ? "Write internal team note (never sent externally)..."
                          : "Write your reply..."
                      }
                      className={`w-full px-2.5 py-1.5 text-xs rounded-lg border ${
                        replyMode === "INTERNAL_NOTE" ? "border-amber-300 bg-amber-50" : "border-slate-200 bg-white"
                      }`}
                    />

                    <div className="flex flex-wrap items-center justify-between gap-2">
                      <div className="flex items-center gap-2">
                        {replyMode === "REPLY" && (
                          <>
                            <input
                              ref={replyFileRef}
                              type="file"
                              multiple
                              onChange={(e) => setReplyFiles(Array.from(e.target.files || []))}
                              className="hidden"
                              id="mail-reply-files"
                            />
                            <label
                              htmlFor="mail-reply-files"
                              className="cursor-pointer inline-flex items-center gap-1 px-2 py-1 rounded-lg border border-slate-200 bg-white text-[11px] text-[#334155]"
                            >
                              <Paperclip className="w-3 h-3" />
                              {replyFiles.length > 0 ? `${replyFiles.length} file(s)` : "Attach"}
                            </label>
                            <label className="inline-flex items-center gap-1 text-[11px] text-[#475569]">
                              <input
                                type="checkbox"
                                checked={replyMarkResolved}
                                onChange={(e) => setReplyMarkResolved(e.target.checked)}
                              />
                              Resolve
                            </label>
                          </>
                        )}
                      </div>
                      <button
                        type="submit"
                        disabled={replySending}
                        className={`px-3 py-1.5 rounded-lg text-xs font-semibold border text-white inline-flex items-center gap-1.5 ${
                          replyMode === "INTERNAL_NOTE"
                            ? "bg-amber-600 border-amber-600"
                            : "bg-[#3B4FBF] border-[#3B4FBF]"
                        }`}
                      >
                        <Send className="w-3 h-3" />
                        <span>{replySending ? "Sending..." : replyMode === "INTERNAL_NOTE" ? "Add Note" : "Send Reply"}</span>
                      </button>
                    </div>
                  </form>
                  )}
                </div>
              ) : liveDetail ? (
                /* PERSONAL LIVE IMAP MESSAGE VIEW */
                <div className="flex flex-col h-full">
                  <div className="p-3 border-b border-slate-200 bg-[#F6F8FA] space-y-2">
                    <div className="flex items-start justify-between gap-2">
                      <div className="flex items-start gap-2 min-w-0">
                        <button
                          type="button"
                          aria-label="Back to messages"
                          onClick={() => setLiveDetail(null)}
                          className="lg:hidden p-1 rounded-lg border border-slate-200 bg-white"
                        >
                          <ArrowLeft className="w-3.5 h-3.5" />
                        </button>
                        <div className="min-w-0">
                          <h2 className="text-sm font-bold text-[#010440] break-words">{liveDetail.subject}</h2>
                          <div className="text-[11px] text-[#64748B]">
                            From: {liveDetail.from_name} &lt;{liveDetail.from_email}&gt; · {formatMailDate(liveDetail.sent_at)}
                          </div>
                        </div>
                      </div>
                    </div>
                    <div className="flex flex-wrap gap-1.5">
                      <button
                        type="button"
                        onClick={() =>
                          openCompose({
                            to: liveDetail.from_email || "",
                            subject: liveDetail.subject.toLowerCase().startsWith("re:") ? liveDetail.subject : `Re: ${liveDetail.subject}`,
                            body: buildQuotedBlock(liveDetail, false),
                            inReplyTo: liveDetail.message_id || "",
                            references: liveDetail.references || liveDetail.message_id || "",
                          })
                        }
                        className="px-2.5 py-1 rounded-lg bg-[#3B4FBF] text-white text-[11px] font-semibold inline-flex items-center gap-1"
                      >
                        <Reply className="w-3 h-3" />
                        Reply
                      </button>
                      <button
                        type="button"
                        onClick={() => {
                          const selfAddr = (selectedMb?.email_address || "").toLowerCase();
                          const allTo = Array.from(
                            new Set(
                              [
                                liveDetail.from_email || "",
                                ...(liveDetail.to || []).map((r) => r.email),
                              ]
                                .map((x) => x.toLowerCase().trim())
                                .filter((x) => x && x !== selfAddr)
                            )
                          );
                          const allCc = Array.from(
                            new Set(
                              (liveDetail.cc || [])
                                .map((r) => r.email.toLowerCase().trim())
                                .filter((x) => x && x !== selfAddr && !allTo.includes(x))
                            )
                          );
                          openCompose({
                            to: allTo.join(", "),
                            cc: allCc.join(", "),
                            subject: liveDetail.subject.toLowerCase().startsWith("re:") ? liveDetail.subject : `Re: ${liveDetail.subject}`,
                            body: buildQuotedBlock(liveDetail, false),
                            inReplyTo: liveDetail.message_id || "",
                            references: liveDetail.references || liveDetail.message_id || "",
                          });
                        }}
                        className="px-2 py-1 rounded-lg border border-slate-200 bg-white text-[11px] font-medium text-[#010440] inline-flex items-center gap-1"
                      >
                        <ReplyAll className="w-3 h-3" />
                        Reply All
                      </button>
                      <button
                        type="button"
                        onClick={() =>
                          openCompose({
                            to: "",
                            subject: liveDetail.subject.toLowerCase().startsWith("fwd:") ? liveDetail.subject : `Fwd: ${liveDetail.subject}`,
                            body: buildQuotedBlock(liveDetail, true),
                          })
                        }
                        className="px-2 py-1 rounded-lg border border-slate-200 bg-white text-[11px] font-medium text-[#3B4FBF] inline-flex items-center gap-1"
                      >
                        <Forward className="w-3 h-3" />
                        Forward
                      </button>
                      <button
                        type="button"
                        onClick={() => void handleLiveAction("MARK_UNREAD", liveDetail)}
                        className="px-2 py-1 rounded-lg border border-slate-200 bg-white text-[11px] inline-flex items-center gap-1"
                      >
                        <MailOpen className="w-3 h-3" />
                        Unread
                      </button>
                      <button
                        type="button"
                        onClick={() => void handleLiveAction(liveDetail.is_starred ? "UNSTAR" : "STAR", liveDetail)}
                        className="px-2 py-1 rounded-lg border border-slate-200 bg-white text-[11px] inline-flex items-center gap-1"
                      >
                        <Star className={`w-3 h-3 ${liveDetail.is_starred ? "text-amber-500 fill-amber-400" : ""}`} />
                        {liveDetail.is_starred ? "Unstar" : "Star"}
                      </button>
                      {liveDetail.folder.toUpperCase() !== "INBOX" && (
                        <button
                          type="button"
                          onClick={() => void handleLiveAction("INBOX", liveDetail)}
                          className="px-2 py-1 rounded-lg border border-slate-200 bg-white text-[11px] inline-flex items-center gap-1"
                        >
                          <Inbox className="w-3 h-3" />
                          To Inbox
                        </button>
                      )}
                      <button
                        type="button"
                        onClick={() => void handleLiveAction("ARCHIVE", liveDetail)}
                        className="px-2 py-1 rounded-lg border border-slate-200 bg-white text-[11px] inline-flex items-center gap-1"
                      >
                        <Archive className="w-3 h-3" />
                        Archive
                      </button>
                      <button
                        type="button"
                        onClick={() => void handleLiveAction("TRASH", liveDetail)}
                        className="px-2 py-1 rounded-lg border border-red-200 bg-red-50 text-red-700 text-[11px] inline-flex items-center gap-1"
                      >
                        <Trash2 className="w-3 h-3" />
                        Trash
                      </button>
                    </div>
                  </div>

                  {liveDetail.has_remote_images && !liveAllowImages && !livePlainMode && (
                    <div className="px-3 py-1.5 bg-[#F6F8FA] border-b border-slate-200 flex items-center justify-between text-[11px]">
                      <span className="text-[#475569]">Remote images blocked for privacy</span>
                      <button
                        type="button"
                        onClick={() => setLiveAllowImages(true)}
                        className="font-semibold text-[#3B4FBF]"
                      >
                        Load images
                      </button>
                    </div>
                  )}

                  {livePlainMode ? (
                    <pre className="flex-1 p-3 text-xs whitespace-pre-wrap font-sans text-[#0f172a] leading-relaxed overflow-y-auto bg-white">
                      {liveDetail.body_text || "(Empty)"}
                    </pre>
                  ) : (
                    <iframe
                      title={`Live email ${liveDetail.uid}`}
                      sandbox=""
                      srcDoc={buildSandboxedEmailSrcDoc(liveDetail.body_html_sanitized || "", liveAllowImages)}
                      className="flex-1 w-full min-h-[300px] border-0 bg-white"
                    />
                  )}
                  <div className="px-3 py-1 border-t border-slate-100 bg-[#F6F8FA] flex items-center justify-between text-[10px] text-[#64748B]">
                    <button
                      type="button"
                      onClick={() => setLivePlainMode((v) => !v)}
                      className="underline"
                    >
                      {livePlainMode ? "Show HTML" : "Show plain text"}
                    </button>
                    <span>Folder: {liveDetail.folder}</span>
                  </div>

                  {liveDetail.attachments.length > 0 && selectedMb && (
                    <div className="p-3 border-t border-slate-200 bg-[#F6F8FA] flex flex-wrap gap-1.5">
                      {liveDetail.attachments.map((att) => (
                        <button
                          key={`${att.index}-${att.original_name}`}
                          type="button"
                          onClick={() =>
                            void downloadAuthedFile(
                              `/mail/live/${selectedMb.id}/attachment?folder=${encodeURIComponent(liveDetail.folder)}&uid=${liveDetail.uid}&index=${att.index ?? 0}`,
                              att.original_name
                            ).catch((err) => {
                              setBanner({
                                kind: "err",
                                text: err instanceof Error ? err.message : "Failed to download attachment.",
                              });
                            })
                          }
                          className="inline-flex items-center gap-1 px-2 py-1 rounded-md border border-slate-200 bg-white text-[10.5px] font-medium text-[#010440]"
                        >
                          <Paperclip className="w-3 h-3 text-[#3B4FBF]" />
                          <span>{att.original_name}</span>
                          <span className="text-[#64748B]">({formatBytes(att.size_bytes)})</span>
                          <Download className="w-3 h-3" />
                        </button>
                      ))}
                    </div>
                  )}
                </div>
              ) : (
                <div className="m-auto p-8 text-center space-y-2">
                  <Inbox className="w-8 h-8 text-[#94A3B8] mx-auto" />
                  <div className="text-xs font-semibold text-[#010440]">Select an email to read</div>
                  <p className="text-[11px] text-[#64748B]">HTML emails are rendered inside a sandboxed viewer for security.</p>
                </div>
              )}
            </section>
          </div>
        )}
      </div>

      {/* Compose Email Drawer */}
      <SideDrawer
        open={composeOpen}
        onClose={() => setComposeOpen(false)}
        title="Compose New Email"
        subtitle="Send strictly from your domain mailbox via SMTP"
        widthClass="max-w-xl"
      >
        <form onSubmit={handleSendCompose} className="p-4 space-y-3 text-xs">
          <div>
            <label className="block text-[11px] font-semibold text-[#010440] mb-1">From Mailbox</label>
            <FlatSelect
              value={composeMbId}
              onChange={setComposeMbId}
              options={mailboxes
                .filter((m) => m.access.can_reply)
                .map((m) => ({ value: String(m.id), label: m.email_address, sublabel: m.display_name }))}
            />
          </div>
          <div>
            <label className="block text-[11px] font-semibold text-[#010440] mb-1">To</label>
            <input
              required
              value={composeTo}
              onChange={(e) => setComposeTo(e.target.value)}
              placeholder="recipient@example.com (comma separated for multiple)"
              className="w-full px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white"
            />
          </div>
          <div className="grid grid-cols-2 gap-2">
            <div>
              <label className="block text-[11px] font-semibold text-[#010440] mb-1">CC</label>
              <input
                value={composeCc}
                onChange={(e) => setComposeCc(e.target.value)}
                placeholder="Optional"
                className="w-full px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white"
              />
            </div>
            <div>
              <label className="block text-[11px] font-semibold text-[#010440] mb-1">BCC</label>
              <input
                value={composeBcc}
                onChange={(e) => setComposeBcc(e.target.value)}
                placeholder="Optional"
                className="w-full px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white"
              />
            </div>
          </div>
          <div>
            <div className="flex items-center justify-between mb-1">
              <label className="text-[11px] font-semibold text-[#010440]">Subject</label>
              {templates.length > 0 && (
                <select
                  defaultValue=""
                  onChange={(e) => {
                    applyTemplate(e.target.value, "compose");
                    e.target.value = "";
                  }}
                  className="px-2 py-0.5 text-[10.5px] rounded-md border border-slate-200 bg-white"
                >
                  <option value="">Insert template...</option>
                  {templates.map((t) => (
                    <option key={t.id} value={t.id}>{t.name}</option>
                  ))}
                </select>
              )}
            </div>
            <input
              required
              value={composeSubject}
              onChange={(e) => setComposeSubject(e.target.value)}
              placeholder="Email subject"
              className="w-full px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white"
            />
          </div>
          <div>
            <label className="block text-[11px] font-semibold text-[#010440] mb-1">Message</label>
            <textarea
              required
              rows={8}
              value={composeBody}
              onChange={(e) => setComposeBody(e.target.value)}
              placeholder="Write your message..."
              className="w-full px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white"
            />
          </div>
          <div>
            <input
              ref={composeFileRef}
              type="file"
              multiple
              onChange={(e) => setComposeFiles(Array.from(e.target.files || []))}
              className="text-[11px]"
            />
          </div>
          <button
            type="submit"
            disabled={composeSending}
            className="w-full py-2 rounded-lg bg-[#3B4FBF] text-white font-semibold border border-[#3B4FBF] btn-tactile inline-flex items-center justify-center gap-1.5"
          >
            <Send className="w-3.5 h-3.5" />
            <span>{composeSending ? "Sending..." : "Send Email"}</span>
          </button>
        </form>
      </SideDrawer>

      <ConfirmActionModal
        open={confirmDisconnectOpen && selectedMb !== null}
        title="Disconnect Stored IMAP Login"
        description={`Disconnect stored IMAP credentials for ${selectedMb?.email_address || "this mailbox"}? Your emails remain safe on the mail server.`}
        confirmLabel="Disconnect"
        tone="warning"
        onCancel={() => setConfirmDisconnectOpen(false)}
        onConfirm={() => executeDisconnectPersonal()}
      />
    </AppShell>
  );
}
