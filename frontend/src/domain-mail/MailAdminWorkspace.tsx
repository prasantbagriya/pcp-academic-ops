"use client";

import { useCallback, useEffect, useMemo, useState } from "react";
import Link from "next/link";
import {
  AlertTriangle,
  Archive,
  Check,
  CheckCircle2,
  Copy,
  ExternalLink,
  FileText,
  Forward,
  HardDrive,
  Inbox,
  KeyRound,
  Mail,
  Plus,
  RefreshCw,
  Search,
  Send,
  Server,
  ShieldAlert,
  ShieldCheck,
  Trash2,
  Users,
} from "lucide-react";
import { AppShell } from "@/components/AppShell";
import { ConfirmActionModal } from "@/components/ConfirmActionModal";
import { FlatSelect } from "@/components/FlatSelect";
import { LoadingState } from "@/components/LoadingState";
import { ResponsiveTabs } from "@/components/ResponsiveTabs";
import { SideDrawer } from "@/components/SideDrawer";
import { apiRequest, getSafeHttpUrl } from "@/lib/api";
import {
  type DnsCheckItem,
  type MailTemplateItem,
  type ManagedMailbox,
  formatMailDate,
} from "./domainMail";
import { useAuthGuard } from "@/lib/useAuthGuard";

type AdminTab = "mailboxes" | "forwarders" | "templates" | "logs";

interface OverviewData {
  stats: {
    total_mailboxes: number;
    active: number;
    suspended: number;
    archived: number;
    shared: number;
    personal: number;
    near_full: number;
    critical: number;
    inapp_connected: number;
    total_used_mb: number;
    total_quota_mb: number;
    last_synced_at: string | null;
  };
  domains: string[];
  default_domain: string;
  provider: {
    name: string;
    available: boolean;
    http_token_configured: boolean;
    cli_fallback_available: boolean;
    default_quota_mb: number;
    alert_warn_pct: number;
    alert_critical_pct: number;
    imap_host: string;
    smtp_host: string;
    webmail_url: string;
  };
}

interface LookupUser {
  id: number;
  name: string;
  email: string;
  role: string;
  campus_id: number | null;
  is_active: boolean;
}

interface LookupFaculty {
  id: number;
  user_id: number | null;
  faculty_code: string;
  name: string;
  email: string | null;
  subject: string | null;
  home_campus_id: number | null;
}

interface LookupCampus {
  id: number;
  code: string;
  name: string;
  short_name: string;
}

interface ForwarderItem {
  email: string;
  domain: string;
  forward_to: string;
}

interface MemberDraft {
  user_id: number;
  can_view: boolean;
  can_reply: boolean;
  can_assign: boolean;
  can_manage: boolean;
}

interface SyncLogItem {
  id: number;
  mailbox_email: string | null;
  action: string;
  status: string;
  items_processed: number;
  error_message: string | null;
  actor_name: string;
  created_at: string | null;
}

interface AuditLogItem {
  id: number;
  action: string;
  entity_id: number;
  actor_name: string;
  reason: string | null;
  new_values: Record<string, unknown> | null;
  created_at: string | null;
}

export function MailAdminWorkspace() {
  const { user, loading } = useAuthGuard({ permissions: ["mailbox_management"] });

  const [activeTab, setActiveTab] = useState<AdminTab>("mailboxes");
  const [overview, setOverview] = useState<OverviewData | null>(null);
  const [mailboxes, setMailboxes] = useState<ManagedMailbox[]>([]);
  const [usersLookup, setUsersLookup] = useState<LookupUser[]>([]);
  const [facultyLookup, setFacultyLookup] = useState<LookupFaculty[]>([]);
  const [campusesLookup, setCampusesLookup] = useState<LookupCampus[]>([]);
  const [dnsChecks, setDnsChecks] = useState<DnsCheckItem[]>([]);
  const [dnsDomain, setDnsDomain] = useState("coachingsinsikar.com");
  const [dnsLoading, setDnsLoading] = useState(false);

  const [forwarders, setForwarders] = useState<ForwarderItem[]>([]);
  const [templates, setTemplates] = useState<MailTemplateItem[]>([]);
  const [syncLogs, setSyncLogs] = useState<SyncLogItem[]>([]);
  const [auditLogs, setAuditLogs] = useState<AuditLogItem[]>([]);

  const [domainFilter, setDomainFilter] = useState("ALL");
  const [typeFilter, setTypeFilter] = useState("ALL");
  const [statusFilter, setStatusFilter] = useState("ALL");
  const [search, setSearch] = useState("");
  const [debouncedSearch, setDebouncedSearch] = useState("");

  const [busySync, setBusySync] = useState(false);
  const [busyId, setBusyId] = useState<number | null>(null);
  const [banner, setBanner] = useState<{ kind: "ok" | "err"; text: string } | null>(null);
  const [revealedSecret, setRevealedSecret] = useState<{ email: string; password: string; note: string } | null>(null);
  const [copiedSecret, setCopiedSecret] = useState(false);

  // Create Mailbox Drawer
  const [createOpen, setCreateOpen] = useState(false);
  const [createSaving, setCreateSaving] = useState(false);
  const [createForm, setCreateForm] = useState({
    local_part: "",
    domain: "coachingsinsikar.com",
    display_name: "",
    mailbox_type: "PERSONAL" as "PERSONAL" | "SHARED",
    quota_mb: "500",
    password: "",
    user_id: "",
    faculty_id: "",
    campus_id: "",
    enable_inapp_inbox: false,
    signature_text: "",
    notes: "",
  });

  // Edit Mailbox Drawer
  const [editMb, setEditMb] = useState<ManagedMailbox | null>(null);
  const [editSaving, setEditSaving] = useState(false);
  const [editForm, setEditForm] = useState({
    display_name: "",
    mailbox_type: "PERSONAL" as "PERSONAL" | "SHARED",
    user_id: "",
    faculty_id: "",
    campus_id: "",
    signature_text: "",
    notes: "",
    status: "ACTIVE" as "ACTIVE" | "ARCHIVED",
  });

  // Reset Password Drawer
  const [resetMb, setResetMb] = useState<ManagedMailbox | null>(null);
  const [resetPassword, setResetPassword] = useState("");
  const [resetEnableInApp, setResetEnableInApp] = useState(false);
  const [resetSaving, setResetSaving] = useState(false);

  // Quota Drawer
  const [quotaMbTarget, setQuotaMbTarget] = useState<ManagedMailbox | null>(null);
  const [quotaValue, setQuotaValue] = useState("500");
  const [quotaSaving, setQuotaSaving] = useState(false);

  // Test Email Drawer
  const [testMb, setTestMb] = useState<ManagedMailbox | null>(null);
  const [testTo, setTestTo] = useState("");
  const [testSubject, setTestSubject] = useState("");
  const [testSending, setTestSending] = useState(false);

  // Members Drawer
  const [membersMb, setMembersMb] = useState<ManagedMailbox | null>(null);
  const [memberDrafts, setMemberDrafts] = useState<MemberDraft[]>([]);
  const [addMemberUserId, setAddMemberUserId] = useState("");
  const [membersSaving, setMembersSaving] = useState(false);

  // Forwarder Form
  const [fwdLocal, setFwdLocal] = useState("");
  const [fwdDomain, setFwdDomain] = useState("coachingsinsikar.com");
  const [fwdTarget, setFwdTarget] = useState("");
  const [fwdSaving, setFwdSaving] = useState(false);
  const [confirmState, setConfirmState] = useState<{
    title: string;
    description: string;
    confirmLabel: string;
    tone: "danger" | "warning" | "primary";
    onConfirm: () => Promise<void>;
  } | null>(null);

  // Template Form
  const [tplName, setTplName] = useState("");
  const [tplMailboxId, setTplMailboxId] = useState("");
  const [tplSubject, setTplSubject] = useState("");
  const [tplBody, setTplBody] = useState("");
  const [tplSaving, setTplSaving] = useState(false);

  const showToast = useCallback((kind: "ok" | "err", text: string) => {
    setBanner({ kind, text });
  }, []);

  const loadOverviewAndLookups = useCallback(async () => {
    try {
      const [ovRes, luRes] = await Promise.all([
        apiRequest<{ success: boolean; data: OverviewData }>("/mail-admin/overview"),
        apiRequest<{
          success: boolean;
          data: { users: LookupUser[]; faculty: LookupFaculty[]; campuses: LookupCampus[] };
        }>("/mail-admin/users-lookup"),
      ]);
      setOverview(ovRes.data);
      setUsersLookup(luRes.data.users);
      setFacultyLookup(luRes.data.faculty);
      setCampusesLookup(luRes.data.campuses);
      if (ovRes.data.default_domain) {
        setDnsDomain((prev) => prev || ovRes.data.default_domain);
        setCreateForm((prev) => ({
          ...prev,
          domain: prev.domain || ovRes.data.default_domain,
          quota_mb: String(ovRes.data.provider.default_quota_mb || 500),
        }));
        setFwdDomain((prev) => prev || ovRes.data.default_domain);
      }
    } catch (e) {
      showToast("err", e instanceof Error ? e.message : "Failed to load email overview.");
    }
  }, [showToast]);

  useEffect(() => {
    const t = setTimeout(() => setDebouncedSearch(search), 300);
    return () => clearTimeout(t);
  }, [search]);

  const loadMailboxes = useCallback(async () => {
    try {
      const qs = new URLSearchParams({
        domain: domainFilter,
        type: typeFilter,
        status: statusFilter,
        search: debouncedSearch.trim(),
        per_page: "100",
      });
      const res = await apiRequest<{
        success: boolean;
        data: { mailboxes: ManagedMailbox[] };
      }>(`/mail-admin/mailboxes?${qs.toString()}`);
      setMailboxes(res.data.mailboxes);
    } catch (e) {
      showToast("err", e instanceof Error ? e.message : "Failed to load mailboxes.");
    }
  }, [domainFilter, typeFilter, statusFilter, debouncedSearch, showToast]);

  const loadDns = useCallback(
    async (domain: string) => {
      if (!domain) return;
      setDnsLoading(true);
      try {
        const res = await apiRequest<{
          success: boolean;
          data: { domain: string; checks: DnsCheckItem[] };
        }>(`/mail-admin/dns-health?domain=${encodeURIComponent(domain)}`);
        setDnsChecks(res.data.checks);
      } catch (e) {
        showToast("err", e instanceof Error ? e.message : "DNS check failed.");
      } finally {
        setDnsLoading(false);
      }
    },
    [showToast]
  );

  const loadForwarders = useCallback(async () => {
    try {
      const qs = domainFilter !== "ALL" ? `?domain=${encodeURIComponent(domainFilter)}` : "";
      const res = await apiRequest<{ success: boolean; data: { forwarders: ForwarderItem[] } }>(
        `/mail-admin/forwarders${qs}`
      );
      setForwarders(res.data.forwarders);
    } catch (e) {
      showToast("err", e instanceof Error ? e.message : "Unable to load forwarders.");
    }
  }, [domainFilter, showToast]);

  const loadTemplates = useCallback(async () => {
    try {
      const res = await apiRequest<{ success: boolean; data: { templates: MailTemplateItem[] } }>(
        "/mail-admin/templates"
      );
      setTemplates(res.data.templates);
    } catch (e) {
      showToast("err", e instanceof Error ? e.message : "Unable to load templates.");
    }
  }, [showToast]);

  const loadLogs = useCallback(async () => {
    try {
      const res = await apiRequest<{
        success: boolean;
        data: { sync_logs: SyncLogItem[]; audit_logs: AuditLogItem[] };
      }>("/mail-admin/logs");
      setSyncLogs(res.data.sync_logs);
      setAuditLogs(res.data.audit_logs);
    } catch (e) {
      showToast("err", e instanceof Error ? e.message : "Unable to load logs.");
    }
  }, [showToast]);

  useEffect(() => {
    if (!user) return;
    let cancelled = false;
    void Promise.resolve().then(() => {
      if (cancelled) return;
      void loadOverviewAndLookups();
      void loadMailboxes();
    });
    return () => {
      cancelled = true;
    };
  }, [user, loadOverviewAndLookups, loadMailboxes]);

  useEffect(() => {
    if (!user || !overview?.default_domain) return;
    let cancelled = false;
    void Promise.resolve().then(() => {
      if (cancelled) return;
      void loadDns(overview.default_domain);
    });
    return () => {
      cancelled = true;
    };
  }, [user, overview?.default_domain, loadDns]);

  useEffect(() => {
    if (!user) return;
    let cancelled = false;
    void Promise.resolve().then(() => {
      if (cancelled) return;
      if (activeTab === "forwarders") void loadForwarders();
      if (activeTab === "templates") void loadTemplates();
      if (activeTab === "logs") void loadLogs();
    });
    return () => {
      cancelled = true;
    };
  }, [user, activeTab, loadForwarders, loadTemplates, loadLogs]);

  const domainOptions = useMemo(() => {
    const list = overview?.domains ?? ["coachingsinsikar.com"];
    return [
      { value: "ALL", label: "All Domains" },
      ...list.map((d) => ({ value: d, label: d })),
    ];
  }, [overview]);

  const plainDomainOptions = useMemo(
    () => (overview?.domains ?? ["coachingsinsikar.com"]).map((d) => ({ value: d, label: d })),
    [overview]
  );

  const userOptions = useMemo(
    () =>
      usersLookup.map((u) => ({
        value: String(u.id),
        label: u.name,
        code: u.role,
        sublabel: u.email,
      })),
    [usersLookup]
  );

  const facultyOptions = useMemo(
    () =>
      facultyLookup.map((f) => ({
        value: String(f.id),
        label: f.name,
        code: f.faculty_code,
        sublabel: f.subject || f.email || undefined,
      })),
    [facultyLookup]
  );

  const campusOptions = useMemo(
    () =>
      campusesLookup.map((c) => ({
        value: String(c.id),
        label: c.name,
        code: c.code,
      })),
    [campusesLookup]
  );

  async function handleSyncProvider() {
    setBusySync(true);
    try {
      const res = await apiRequest<{ success: boolean; message: string }>("/mail-admin/sync", {
        method: "POST",
        body: JSON.stringify({ domain: domainFilter }),
      });
      showToast("ok", res.message);
      await Promise.all([loadOverviewAndLookups(), loadMailboxes()]);
    } catch (e) {
      showToast("err", e instanceof Error ? e.message : "cPanel sync failed.");
    } finally {
      setBusySync(false);
    }
  }

  async function handleCreateMailbox(e: React.FormEvent) {
    e.preventDefault();
    setCreateSaving(true);
    try {
      const res = await apiRequest<{
        success: boolean;
        message: string;
        data: { mailbox: ManagedMailbox; generated_password: string | null };
      }>("/mail-admin/mailboxes", {
        method: "POST",
        body: JSON.stringify({
          local_part: createForm.local_part.trim().toLowerCase(),
          domain: createForm.domain,
          display_name: createForm.display_name.trim() || undefined,
          mailbox_type: createForm.mailbox_type,
          quota_mb: Number(createForm.quota_mb || 0),
          password: createForm.password || undefined,
          user_id: createForm.user_id ? Number(createForm.user_id) : null,
          faculty_id: createForm.faculty_id ? Number(createForm.faculty_id) : null,
          campus_id: createForm.campus_id ? Number(createForm.campus_id) : null,
          enable_inapp_inbox: createForm.enable_inapp_inbox,
          signature_text: createForm.signature_text.trim() || undefined,
          notes: createForm.notes.trim() || undefined,
        }),
      });
      setCreateOpen(false);
      setCreateForm({
        local_part: "",
        domain: overview?.default_domain || "coachingsinsikar.com",
        display_name: "",
        mailbox_type: "PERSONAL",
        quota_mb: String(overview?.provider.default_quota_mb || 500),
        password: "",
        user_id: "",
        faculty_id: "",
        campus_id: "",
        enable_inapp_inbox: false,
        signature_text: "",
        notes: "",
      });
      if (res.data.generated_password) {
        setRevealedSecret({
          email: res.data.mailbox.email_address,
          password: res.data.generated_password,
          note: "Copy this password now — it is not stored in plain text.",
        });
        setCopiedSecret(false);
      }
      showToast("ok", res.message);
      await Promise.all([loadOverviewAndLookups(), loadMailboxes()]);
    } catch (err) {
      showToast("err", err instanceof Error ? err.message : "Failed to create mailbox.");
    } finally {
      setCreateSaving(false);
    }
  }

  function openEdit(mb: ManagedMailbox) {
    setEditMb(mb);
    setEditForm({
      display_name: mb.display_name,
      mailbox_type: mb.mailbox_type,
      user_id: mb.user_id ? String(mb.user_id) : "",
      faculty_id: mb.faculty_id ? String(mb.faculty_id) : "",
      campus_id: mb.campus_id ? String(mb.campus_id) : "",
      signature_text: mb.signature_text || "",
      notes: mb.notes || "",
      status: mb.status === "ARCHIVED" ? "ARCHIVED" : "ACTIVE",
    });
  }

  async function handleSaveEdit(e: React.FormEvent) {
    e.preventDefault();
    if (!editMb) return;
    setEditSaving(true);
    try {
      await apiRequest(`/mail-admin/mailboxes/${editMb.id}`, {
        method: "PUT",
        body: JSON.stringify({
          display_name: editForm.display_name.trim(),
          mailbox_type: editForm.mailbox_type,
          user_id: editForm.user_id ? Number(editForm.user_id) : null,
          faculty_id: editForm.faculty_id ? Number(editForm.faculty_id) : null,
          campus_id: editForm.campus_id ? Number(editForm.campus_id) : null,
          signature_text: editForm.signature_text.trim() || null,
          notes: editForm.notes.trim() || null,
          status: editForm.status,
          is_active: editForm.status !== "ARCHIVED",
        }),
      });
      setEditMb(null);
      showToast("ok", "Mailbox details updated.");
      await Promise.all([loadOverviewAndLookups(), loadMailboxes()]);
    } catch (err) {
      showToast("err", err instanceof Error ? err.message : "Update failed.");
    } finally {
      setEditSaving(false);
    }
  }

  async function handleResetPassword(e: React.FormEvent) {
    e.preventDefault();
    if (!resetMb) return;
    setResetSaving(true);
    try {
      const res = await apiRequest<{
        success: boolean;
        message: string;
        data: { generated_password: string | null };
      }>(`/mail-admin/mailboxes/${resetMb.id}/reset-password`, {
        method: "POST",
        body: JSON.stringify({
          password: resetPassword || undefined,
          auto_generate: !resetPassword,
          enable_inapp_inbox: resetEnableInApp,
        }),
      });
      const email = resetMb.email_address;
      setResetMb(null);
      setResetPassword("");
      setResetEnableInApp(false);
      if (res.data.generated_password) {
        setRevealedSecret({
          email,
          password: res.data.generated_password,
          note: "New password generated — share securely with the staff member.",
        });
        setCopiedSecret(false);
      }
      showToast("ok", res.message);
      await loadMailboxes();
    } catch (err) {
      showToast("err", err instanceof Error ? err.message : "Password reset failed.");
    } finally {
      setResetSaving(false);
    }
  }

  async function handleUpdateQuota(e: React.FormEvent) {
    e.preventDefault();
    if (!quotaMbTarget) return;
    setQuotaSaving(true);
    try {
      await apiRequest(`/mail-admin/mailboxes/${quotaMbTarget.id}/quota`, {
        method: "PUT",
        body: JSON.stringify({ quota_mb: Number(quotaValue || 0) }),
      });
      setQuotaMbTarget(null);
      showToast("ok", "Storage quota updated.");
      await Promise.all([loadOverviewAndLookups(), loadMailboxes()]);
    } catch (err) {
      showToast("err", err instanceof Error ? err.message : "Quota update failed.");
    } finally {
      setQuotaSaving(false);
    }
  }

  async function executeToggleSuspension(mb: ManagedMailbox, scope: "LOGIN" | "INCOMING" | "OUTGOING", suspended: boolean) {
    setBusyId(mb.id);
    try {
      const res = await apiRequest<{ success: boolean; message: string }>(
        `/mail-admin/mailboxes/${mb.id}/suspension`,
        {
          method: "POST",
          body: JSON.stringify({ scope, suspended }),
        }
      );
      showToast("ok", res.message);
      await Promise.all([loadOverviewAndLookups(), loadMailboxes()]);
    } catch (err) {
      showToast("err", err instanceof Error ? err.message : "Failed to update mailbox access.");
    } finally {
      setBusyId(null);
    }
  }

  function handleToggleSuspension(mb: ManagedMailbox, scope: "LOGIN" | "INCOMING" | "OUTGOING", suspended: boolean) {
    if (suspended) {
      setConfirmState({
        title: `Suspend ${scope} access`,
        description: `Suspend ${scope} access for ${mb.email_address}? Existing mailbox history will be preserved.`,
        confirmLabel: "Suspend Access",
        tone: "warning",
        onConfirm: async () => {
          setConfirmState(null);
          await executeToggleSuspension(mb, scope, suspended);
        },
      });
      return;
    }
    void executeToggleSuspension(mb, scope, suspended);
  }

  async function handleOpenWebmailSso(mb: ManagedMailbox) {
    setBusyId(mb.id);
    try {
      const res = await apiRequest<{ success: boolean; data: { url: string } }>(
        `/mail-admin/mailboxes/${mb.id}/webmail-sso`,
        { method: "POST", body: JSON.stringify({}) }
      );
      const safeUrl = getSafeHttpUrl(res.data.url);
      if (!safeUrl) {
        showToast("err", "Blocked unsafe Webmail SSO URL returned by server.");
        return;
      }
      window.open(safeUrl, "_blank", "noopener,noreferrer");
    } catch (err) {
      showToast("err", err instanceof Error ? err.message : "SSO unavailable right now.");
    } finally {
      setBusyId(null);
    }
  }

  async function handleSyncSharedInbox(mb: ManagedMailbox) {
    setBusyId(mb.id);
    try {
      const res = await apiRequest<{ success: boolean; message: string }>(
        `/mail-admin/mailboxes/${mb.id}/sync-inbox`,
        { method: "POST", body: JSON.stringify({}) }
      );
      showToast("ok", res.message);
      await loadMailboxes();
    } catch (err) {
      showToast("err", err instanceof Error ? err.message : "Inbox sync failed.");
    } finally {
      setBusyId(null);
    }
  }

  async function handleSendTestEmail(e: React.FormEvent) {
    e.preventDefault();
    if (!testMb || !testTo.trim()) return;
    setTestSending(true);
    try {
      const res = await apiRequest<{ success: boolean; message: string; data: { provider: string } }>(
        `/mail-admin/mailboxes/${testMb.id}/test-email`,
        {
          method: "POST",
          body: JSON.stringify({
            to: testTo.trim(),
            subject: testSubject.trim() || undefined,
          }),
        }
      );
      showToast("ok", `${res.message} (via ${res.data.provider})`);
      setTestMb(null);
      setTestTo("");
      setTestSubject("");
    } catch (err) {
      showToast("err", err instanceof Error ? err.message : "Test email failed.");
    } finally {
      setTestSending(false);
    }
  }

  async function openMembers(mb: ManagedMailbox) {
    setMembersMb(mb);
    setAddMemberUserId("");
    try {
      const res = await apiRequest<{
        success: boolean;
        data: { members: MemberDraft[] };
      }>(`/mail-admin/mailboxes/${mb.id}/members`);
      setMemberDrafts(res.data.members);
    } catch (err) {
      showToast("err", err instanceof Error ? err.message : "Failed to load members.");
    }
  }

  function addMemberDraft() {
    const uid = Number(addMemberUserId);
    if (!uid || memberDrafts.some((m) => m.user_id === uid)) return;
    setMemberDrafts((prev) => [
      ...prev,
      { user_id: uid, can_view: true, can_reply: true, can_assign: false, can_manage: false },
    ]);
    setAddMemberUserId("");
  }

  async function saveMembers() {
    if (!membersMb) return;
    setMembersSaving(true);
    try {
      await apiRequest(`/mail-admin/mailboxes/${membersMb.id}/members`, {
        method: "PUT",
        body: JSON.stringify({ members: memberDrafts }),
      });
      setMembersMb(null);
      showToast("ok", "Team permissions updated.");
      await loadMailboxes();
    } catch (err) {
      showToast("err", err instanceof Error ? err.message : "Failed to save members.");
    } finally {
      setMembersSaving(false);
    }
  }

  async function handleAddForwarder(e: React.FormEvent) {
    e.preventDefault();
    setFwdSaving(true);
    try {
      const res = await apiRequest<{ success: boolean; message: string }>("/mail-admin/forwarders", {
        method: "POST",
        body: JSON.stringify({
          email: fwdLocal.trim(),
          domain: fwdDomain,
          forward_to: fwdTarget.trim(),
        }),
      });
      setFwdLocal("");
      setFwdTarget("");
      showToast("ok", res.message);
      await Promise.all([loadForwarders(), loadMailboxes()]);
    } catch (err) {
      showToast("err", err instanceof Error ? err.message : "Failed to create forwarder.");
    } finally {
      setFwdSaving(false);
    }
  }

  function handleRemoveForwarder(item: ForwarderItem) {
    setConfirmState({
      title: "Remove Email Forwarder",
      description: `Remove forwarder ${item.email} -> ${item.forward_to}?`,
      confirmLabel: "Remove Forwarder",
      tone: "danger",
      onConfirm: async () => {
        setConfirmState(null);
        try {
          const res = await apiRequest<{ success: boolean; message: string }>("/mail-admin/forwarders", {
            method: "DELETE",
            body: JSON.stringify({ email: item.email, forward_to: item.forward_to }),
          });
          showToast("ok", res.message);
          await loadForwarders();
        } catch (err) {
          showToast("err", err instanceof Error ? err.message : "Failed to remove forwarder.");
        }
      },
    });
  }

  async function handleSaveTemplate(e: React.FormEvent) {
    e.preventDefault();
    setTplSaving(true);
    try {
      await apiRequest("/mail-admin/templates", {
        method: "POST",
        body: JSON.stringify({
          name: tplName.trim(),
          mailbox_id: tplMailboxId ? Number(tplMailboxId) : null,
          subject_prefix: tplSubject.trim() || null,
          body_text: tplBody.trim(),
        }),
      });
      setTplName("");
      setTplMailboxId("");
      setTplSubject("");
      setTplBody("");
      showToast("ok", "Reply template created.");
      await loadTemplates();
    } catch (err) {
      showToast("err", err instanceof Error ? err.message : "Failed to create template.");
    } finally {
      setTplSaving(false);
    }
  }

  async function handleToggleTemplate(tpl: MailTemplateItem) {
    try {
      await apiRequest(`/mail-admin/templates/${tpl.id}`, {
        method: "PUT",
        body: JSON.stringify({ is_active: !tpl.is_active }),
      });
      await loadTemplates();
    } catch (err) {
      showToast("err", err instanceof Error ? err.message : "Failed to update template.");
    }
  }

  if (loading || !user) {
    return <LoadingState label="Loading Email Accounts..." />;
  }

  const stats = overview?.stats;
  const prov = overview?.provider;

  return (
    <AppShell
      user={user}
      title="Email Accounts & Control"
      subtitle="Manage domain mailboxes, storage quotas, password resets, suspension, forwarders & shared team access"
      headerActions={
        <div className="flex items-center gap-2">
          <Link
            href="/mail"
            className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold rounded-[4px] border border-slate-200 bg-white text-[#010440] hover:border-[#3B4FBF]/45 btn-tactile"
          >
            <Inbox className="w-3.5 h-3.5" />
            <span>Open Inbox</span>
          </Link>
          <button
            type="button"
            disabled={busySync}
            onClick={() => void handleSyncProvider()}
            className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold rounded-[4px] border border-slate-200 bg-white text-[#010440] hover:border-[#3B4FBF]/45 btn-tactile disabled:opacity-60"
          >
            <RefreshCw className={`w-3.5 h-3.5 ${busySync ? "animate-spin" : ""}`} />
            <span>Sync cPanel</span>
          </button>
          <button
            type="button"
            onClick={() => setCreateOpen(true)}
            className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold rounded-[4px] bg-[#3B4FBF] text-white border border-[#3B4FBF] hover:bg-[#2f41a5] btn-tactile"
          >
            <Plus className="w-3.5 h-3.5" />
            <span>Create Mailbox</span>
          </button>
        </div>
      }
    >
      <div className="space-y-4">
        {banner && (
          <div
            role={banner.kind === "err" ? "alert" : "status"}
            className={`px-3.5 py-2.5 rounded-md border text-xs font-medium flex items-center justify-between gap-2 ${
              banner.kind === "ok"
                ? "bg-emerald-50 border-emerald-200 text-emerald-900"
                : "bg-red-50 border-red-200 text-red-900"
            }`}
          >
            <span>{banner.text}</span>
            <button
              type="button"
              onClick={() => setBanner(null)}
              className="text-[11px] font-semibold underline shrink-0"
            >
              Dismiss
            </button>
          </div>
        )}

        {revealedSecret && (
          <div className="card-clean rounded-md p-3.5 border-amber-300 bg-amber-50 flex flex-wrap items-center justify-between gap-3">
            <div className="min-w-0">
              <div className="text-xs font-bold text-[#010440] flex items-center gap-1.5">
                <KeyRound className="w-3.5 h-3.5 text-amber-700" />
                One-time password for <span className="font-mono">{revealedSecret.email}</span>
              </div>
              <p className="text-[11px] text-amber-900 mt-0.5">{revealedSecret.note}</p>
            </div>
            <div className="flex items-center gap-2">
              <code className="px-2.5 py-1 rounded-[4px] bg-white border border-amber-300 text-xs font-mono font-bold text-[#010440]">
                {revealedSecret.password}
              </code>
              <button
                type="button"
                onClick={() => {
                  if (!navigator.clipboard) {
                    showToast("err", "Clipboard access unavailable. Please copy manually.");
                    return;
                  }
                  void navigator.clipboard
                    .writeText(revealedSecret.password)
                    .then(() => setCopiedSecret(true))
                    .catch(() => showToast("err", "Clipboard copy failed. Please copy manually."));
                }}
                className="inline-flex items-center gap-1 px-2.5 py-1 rounded-[4px] border border-amber-300 bg-white text-[11px] font-semibold text-[#010440] btn-tactile"
              >
                {copiedSecret ? <Check className="w-3 h-3 text-emerald-600" /> : <Copy className="w-3 h-3" />}
                <span>{copiedSecret ? "Copied" : "Copy"}</span>
              </button>
              <button
                type="button"
                onClick={() => setRevealedSecret(null)}
                className="text-[11px] font-semibold text-amber-900 underline"
              >
                Hide
              </button>
            </div>
          </div>
        )}

        {/* KPI Bar */}
        <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-2.5">
          {[
            { label: "Total Mailboxes", value: stats?.total_mailboxes ?? 0, sub: `${stats?.shared ?? 0} shared · ${stats?.personal ?? 0} personal` },
            { label: "Active Accounts", value: stats?.active ?? 0, sub: `${stats?.archived ?? 0} archived` },
            {
              label: "Storage Used",
              value: `${stats?.total_used_mb ?? 0} MB`,
              sub: `of ${stats?.total_quota_mb ?? 0} MB quota`,
            },
            {
              label: "Near Full (≥80%)",
              value: stats?.near_full ?? 0,
              sub: `${stats?.critical ?? 0} critical`,
              warn: (stats?.near_full ?? 0) > 0,
            },
            { label: "Suspended", value: stats?.suspended ?? 0, sub: "History preserved" },
            { label: "In-App Connected", value: stats?.inapp_connected ?? 0, sub: stats?.last_synced_at ? `Synced ${formatMailDate(stats.last_synced_at)}` : "Not synced yet" },
          ].map((k) => (
            <div key={k.label} className="card-clean rounded-md p-3">
              <div className="text-[11px] text-[#64748B] font-medium">{k.label}</div>
              <div className={`text-lg font-bold tabular-nums mt-0.5 ${k.warn ? "text-amber-700" : "text-[#010440]"}`}>
                {k.value}
              </div>
              <div className="text-[10px] text-[#64748B] mt-0.5 truncate">{k.sub}</div>
            </div>
          ))}
        </div>

        {/* Provider + DNS Health */}
        <div className="grid grid-cols-1 lg:grid-cols-12 gap-3">
          <div className="lg:col-span-5 card-clean rounded-md p-3.5 space-y-2">
            <div className="flex items-center justify-between gap-2">
              <div className="flex items-center gap-1.5 text-xs font-bold text-[#010440]">
                <Server className="w-3.5 h-3.5 text-[#3B4FBF]" />
                <span>Mail Engine Status</span>
              </div>
              <span
                className={`px-2 py-0.5 rounded-[4px] text-[10px] font-bold border ${
                  prov?.available
                    ? "bg-emerald-50 text-emerald-800 border-emerald-200"
                    : "bg-amber-50 text-amber-800 border-amber-200"
                }`}
              >
                {prov?.available ? "READY" : "NEEDS ENV"}
              </span>
            </div>
            <div className="grid grid-cols-2 gap-2 text-[11px]">
              <div className="bg-[#F6F8FA] border border-slate-200 rounded-[4px] px-2.5 py-1.5">
                <div className="text-[#64748B]">Driver</div>
                <div className="font-semibold text-[#010440]">{prov?.name ?? "CPANEL_UAPI"}</div>
              </div>
              <div className="bg-[#F6F8FA] border border-slate-200 rounded-[4px] px-2.5 py-1.5">
                <div className="text-[#64748B]">Auth Mode</div>
                <div className="font-semibold text-[#010440]">
                  {prov?.http_token_configured ? "API Token" : prov?.cli_fallback_available ? "cPanel CLI" : "Configure .env"}
                </div>
              </div>
              <div className="bg-[#F6F8FA] border border-slate-200 rounded-[4px] px-2.5 py-1.5">
                <div className="text-[#64748B]">IMAP Host</div>
                <div className="font-mono text-[10.5px] font-semibold text-[#010440] truncate">{prov?.imap_host}</div>
              </div>
              <div className="bg-[#F6F8FA] border border-slate-200 rounded-[4px] px-2.5 py-1.5">
                <div className="text-[#64748B]">SMTP Host</div>
                <div className="font-mono text-[10.5px] font-semibold text-[#010440] truncate">{prov?.smtp_host}</div>
              </div>
            </div>
            <p className="text-[10.5px] text-[#64748B]">
              Anti-delete active: Accounts are suspended/archived instead of hard-deleted so institute email history is preserved.
            </p>
          </div>

          <div className="lg:col-span-7 card-clean rounded-md p-3.5 space-y-2.5">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <div className="flex items-center gap-1.5 text-xs font-bold text-[#010440]">
                <ShieldCheck className="w-3.5 h-3.5 text-[#3B4FBF]" />
                <span>DNS Deliverability Health</span>
              </div>
              <div className="flex items-center gap-2">
                <div className="w-48">
                  <FlatSelect
                    value={dnsDomain}
                    onChange={(v) => {
                      setDnsDomain(v);
                      void loadDns(v);
                    }}
                    options={plainDomainOptions}
                  />
                </div>
                <button
                  type="button"
                  disabled={dnsLoading}
                  onClick={() => void loadDns(dnsDomain)}
                  className="px-2.5 py-1.5 rounded-[4px] border border-slate-200 bg-white text-[11px] font-semibold text-[#010440] btn-tactile"
                >
                  {dnsLoading ? "Checking..." : "Check"}
                </button>
              </div>
            </div>
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
              {dnsChecks.map((c) => (
                <div key={c.key} className="border border-slate-200 rounded-[4px] px-2.5 py-2 bg-[#F6F8FA]">
                  <div className="flex items-center justify-between gap-2">
                    <span className="text-[11px] font-semibold text-[#010440]">{c.label}</span>
                    <span
                      className={`inline-flex items-center gap-1 px-1.5 py-0.5 rounded-[3px] text-[10px] font-bold border ${
                        c.status === "OK"
                          ? "bg-emerald-50 text-emerald-800 border-emerald-200"
                          : c.status === "WARN"
                          ? "bg-amber-50 text-amber-800 border-amber-200"
                          : "bg-red-50 text-red-800 border-red-200"
                      }`}
                    >
                      {c.status === "OK" ? <CheckCircle2 className="w-2.5 h-2.5" /> : <AlertTriangle className="w-2.5 h-2.5" />}
                      {c.status}
                    </span>
                  </div>
                  {c.value && (
                    <div className="text-[10px] font-mono text-[#334155] truncate mt-0.5" title={c.value}>
                      {c.value}
                    </div>
                  )}
                  <div className="text-[10px] text-[#64748B] mt-0.5">{c.hint}</div>
                </div>
              ))}
            </div>
          </div>
        </div>

        {/* Navigation Tabs */}
        <ResponsiveTabs<AdminTab>
          activeId={activeTab}
          onChange={setActiveTab}
          items={[
            { id: "mailboxes", label: `Mailboxes (${mailboxes.length})`, icon: <Mail className="w-3.5 h-3.5" /> },
            { id: "forwarders", label: "Forwarders", icon: <Forward className="w-3.5 h-3.5" /> },
            { id: "templates", label: "Reply Templates", icon: <FileText className="w-3.5 h-3.5" /> },
            { id: "logs", label: "Sync & Audit Logs", icon: <ShieldAlert className="w-3.5 h-3.5" /> },
          ]}
        />

        {/* TAB 1: Mailboxes */}
        {activeTab === "mailboxes" && (
          <div className="card-clean rounded-md overflow-hidden">
            <div className="p-3 border-b border-slate-200 bg-[#F6F8FA] flex flex-wrap items-center gap-2">
              <div className="relative flex-1 min-w-[200px]">
                <Search className="w-3.5 h-3.5 text-[#64748B] absolute left-2.5 top-1/2 -translate-y-1/2" />
                <input
                  value={search}
                  onChange={(e) => setSearch(e.target.value)}
                  placeholder="Search email, teacher, code, campus..."
                  className="w-full pl-8 pr-3 py-1.5 text-xs rounded-[4px] border border-slate-200 bg-white text-[#010440]"
                />
              </div>
              <div className="w-48">
                <FlatSelect value={domainFilter} onChange={setDomainFilter} options={domainOptions} />
              </div>
              <div className="w-36">
                <FlatSelect
                  value={typeFilter}
                  onChange={setTypeFilter}
                  options={[
                    { value: "ALL", label: "All Types" },
                    { value: "SHARED", label: "Shared Team" },
                    { value: "PERSONAL", label: "Personal Staff" },
                  ]}
                />
              </div>
              <div className="w-36">
                <FlatSelect
                  value={statusFilter}
                  onChange={setStatusFilter}
                  options={[
                    { value: "ALL", label: "All Status" },
                    { value: "ACTIVE", label: "Active" },
                    { value: "NEAR_FULL", label: "Near Full" },
                    { value: "SUSPENDED", label: "Suspended" },
                    { value: "ARCHIVED", label: "Archived" },
                  ]}
                />
              </div>
            </div>

            {mailboxes.length === 0 ? (
              <div className="p-10 text-center space-y-2">
                <Mail className="w-8 h-8 text-[#94A3B8] mx-auto" />
                <div className="text-sm font-semibold text-[#010440]">No mailboxes matched</div>
                <p className="text-xs text-[#64748B]">
                  Click <strong>Sync cPanel</strong> to pull existing accounts or <strong>Create Mailbox</strong> to add a new one.
                </p>
              </div>
            ) : (
              <div className="overflow-x-auto">
                <table className="w-full text-xs">
                  <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#475569] text-[11px]">
                    <tr>
                      <th className="text-left px-3 py-2 font-semibold">Mailbox</th>
                      <th className="text-left px-3 py-2 font-semibold">Type / Linked</th>
                      <th className="text-left px-3 py-2 font-semibold min-w-[160px]">Storage Usage</th>
                      <th className="text-left px-3 py-2 font-semibold">Status</th>
                      <th className="text-right px-3 py-2 font-semibold">Controls</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {mailboxes.map((mb) => {
                      const pct = Math.min(100, Math.round(mb.usage_pct));
                      const barClass =
                        pct >= (prov?.alert_critical_pct ?? 95)
                          ? "bg-red-500"
                          : pct >= (prov?.alert_warn_pct ?? 80)
                          ? "bg-amber-500"
                          : "bg-[#3B4FBF]";
                      return (
                        <tr key={mb.id} className="hover:bg-[#F6F8FA]/60">
                          <td className="px-3 py-2.5 align-top">
                            <div className="font-semibold text-[#010440]">{mb.display_name}</div>
                            <div className="font-mono text-[11px] text-[#3B4FBF]">{mb.email_address}</div>
                            {mb.forward_to_email && (
                              <div className="text-[10px] text-[#64748B] mt-0.5">
                                → fwd: {mb.forward_to_email}
                              </div>
                            )}
                            {mb.last_sync_error && (
                              <div className="text-[10px] text-red-600 mt-0.5 max-w-[260px] truncate" title={mb.last_sync_error}>
                                Sync error: {mb.last_sync_error}
                              </div>
                            )}
                          </td>
                          <td className="px-3 py-2.5 align-top">
                            <div className="flex flex-wrap items-center gap-1">
                              <span
                                className={`px-1.5 py-0.5 rounded-[3px] text-[10px] font-bold border ${
                                  mb.mailbox_type === "SHARED"
                                    ? "bg-indigo-50 text-[#3B4FBF] border-indigo-200"
                                    : "bg-slate-50 text-[#334155] border-slate-200"
                                }`}
                              >
                                {mb.mailbox_type}
                              </span>
                              {mb.has_inapp_credentials && (
                                <span className="px-1.5 py-0.5 rounded-[3px] text-[10px] font-bold border bg-emerald-50 text-emerald-700 border-emerald-200">
                                  IN-APP
                                </span>
                              )}
                              {mb.campus_code && (
                                <span className="px-1.5 py-0.5 rounded-[3px] text-[10px] font-semibold border bg-white text-[#475569] border-slate-200">
                                  {mb.campus_code}
                                </span>
                              )}
                            </div>
                            <div className="text-[11px] text-[#475569] mt-1">
                              {mb.mailbox_type === "SHARED"
                                ? `${mb.members_count} member(s) · ${mb.unread_threads_count} unread`
                                : mb.user_name || mb.faculty_name || "Unlinked"}
                            </div>
                          </td>
                          <td className="px-3 py-2.5 align-top">
                            <div className="flex items-center justify-between text-[11px] tabular-nums">
                              <span className="font-semibold text-[#010440]">{mb.used_mb} MB</span>
                              <span className="text-[#64748B]">
                                {mb.quota_mb > 0 ? `/ ${mb.quota_mb} MB (${pct}%)` : "Unlimited"}
                              </span>
                            </div>
                            <div className="h-1.5 w-full bg-slate-200 rounded-full overflow-hidden mt-1">
                              <div className={`h-full ${barClass}`} style={{ width: `${mb.quota_mb > 0 ? pct : 12}%` }} />
                            </div>
                          </td>
                          <td className="px-3 py-2.5 align-top">
                            <div className="flex flex-col gap-1 items-start">
                              <span
                                className={`px-1.5 py-0.5 rounded-[3px] text-[10px] font-bold border ${
                                  mb.status === "ACTIVE"
                                    ? "bg-emerald-50 text-emerald-800 border-emerald-200"
                                    : mb.status === "ARCHIVED"
                                    ? "bg-slate-100 text-slate-700 border-slate-300"
                                    : "bg-amber-50 text-amber-800 border-amber-200"
                                }`}
                              >
                                {mb.status}
                              </span>
                              {mb.suspended_outgoing && (
                                <span className="text-[10px] text-red-700 font-semibold">Outgoing held</span>
                              )}
                            </div>
                          </td>
                          <td className="px-3 py-2.5 align-top text-right">
                            <div className="inline-flex flex-wrap justify-end gap-1">
                              <button
                                type="button"
                                disabled={busyId === mb.id}
                                onClick={() => void handleOpenWebmailSso(mb)}
                                title="Open Webmail (1-click SSO)"
                                className="px-2 py-1 rounded-[3px] border border-slate-200 bg-white text-[11px] font-medium text-[#010440] hover:border-[#3B4FBF]/45 btn-tactile inline-flex items-center gap-1"
                              >
                                <ExternalLink className="w-3 h-3" />
                                <span>SSO</span>
                              </button>
                              {mb.mailbox_type === "SHARED" && (
                                <>
                                  <button
                                    type="button"
                                    onClick={() => void openMembers(mb)}
                                    title="Assign team members"
                                    className="px-2 py-1 rounded-[3px] border border-slate-200 bg-white text-[11px] font-medium text-[#010440] hover:border-[#3B4FBF]/45 btn-tactile inline-flex items-center gap-1"
                                  >
                                    <Users className="w-3 h-3" />
                                    <span>Team</span>
                                  </button>
                                  <button
                                    type="button"
                                    disabled={busyId === mb.id}
                                    onClick={() => void handleSyncSharedInbox(mb)}
                                    title="Pull new emails from IMAP"
                                    className="px-2 py-1 rounded-[3px] border border-slate-200 bg-white text-[11px] font-medium text-[#010440] hover:border-[#3B4FBF]/45 btn-tactile"
                                  >
                                    Sync
                                  </button>
                                </>
                              )}
                              <button
                                type="button"
                                onClick={() => {
                                  setQuotaMbTarget(mb);
                                  setQuotaValue(String(mb.quota_mb));
                                }}
                                title="Resize storage quota"
                                className="px-2 py-1 rounded-[3px] border border-slate-200 bg-white text-[11px] font-medium text-[#010440] hover:border-[#3B4FBF]/45 btn-tactile inline-flex items-center gap-1"
                              >
                                <HardDrive className="w-3 h-3" />
                                <span>Quota</span>
                              </button>
                              <button
                                type="button"
                                onClick={() => {
                                  setTestMb(mb);
                                  setTestTo(mb.email_address);
                                  setTestSubject("");
                                }}
                                title="Send live test email"
                                className="px-2 py-1 rounded-[3px] border border-slate-200 bg-white text-[11px] font-medium text-[#010440] hover:border-[#3B4FBF]/45 btn-tactile inline-flex items-center gap-1"
                              >
                                <Send className="w-3 h-3" />
                                <span>Test</span>
                              </button>
                              <button
                                type="button"
                                onClick={() => {
                                  setResetMb(mb);
                                  setResetPassword("");
                                  setResetEnableInApp(mb.has_inapp_credentials);
                                }}
                                title="Reset mailbox password"
                                className="px-2 py-1 rounded-[3px] border border-slate-200 bg-white text-[11px] font-medium text-[#010440] hover:border-[#3B4FBF]/45 btn-tactile inline-flex items-center gap-1"
                              >
                                <KeyRound className="w-3 h-3" />
                                <span>Reset</span>
                              </button>
                              <button
                                type="button"
                                disabled={busyId === mb.id}
                                onClick={() => void handleToggleSuspension(mb, "LOGIN", !mb.suspended_login)}
                                className={`px-2 py-1 rounded-[3px] border text-[11px] font-medium btn-tactile ${
                                  mb.suspended_login
                                    ? "bg-emerald-50 text-emerald-800 border-emerald-200"
                                    : "bg-amber-50 text-amber-900 border-amber-200"
                                }`}
                              >
                                {mb.suspended_login ? "Resume" : "Suspend"}
                              </button>
                              <button
                                type="button"
                                onClick={() => openEdit(mb)}
                                className="px-2 py-1 rounded-[3px] border border-slate-200 bg-white text-[11px] font-medium text-[#3B4FBF] hover:border-[#3B4FBF]/45 btn-tactile"
                              >
                                Edit
                              </button>
                            </div>
                          </td>
                        </tr>
                      );
                    })}
                  </tbody>
                </table>
              </div>
            )}
          </div>
        )}

        {/* TAB 2: Forwarders */}
        {activeTab === "forwarders" && (
          <div className="space-y-3">
            <form onSubmit={handleAddForwarder} className="card-clean rounded-md p-3.5 grid grid-cols-1 md:grid-cols-4 gap-2.5 items-end">
              <div>
                <label className="block text-[11px] font-semibold text-[#010440] mb-1">Alias / Email prefix</label>
                <input
                  required
                  value={fwdLocal}
                  onChange={(e) => setFwdLocal(e.target.value)}
                  placeholder="e.g. admissions"
                  className="w-full px-2.5 py-1.5 text-xs rounded-[4px] border border-slate-200 bg-white"
                />
              </div>
              <div>
                <label className="block text-[11px] font-semibold text-[#010440] mb-1">Domain</label>
                <FlatSelect value={fwdDomain} onChange={setFwdDomain} options={plainDomainOptions} />
              </div>
              <div>
                <label className="block text-[11px] font-semibold text-[#010440] mb-1">Forward To</label>
                <input
                  required
                  type="email"
                  value={fwdTarget}
                  onChange={(e) => setFwdTarget(e.target.value)}
                  placeholder="target@coachingsinsikar.com"
                  className="w-full px-2.5 py-1.5 text-xs rounded-[4px] border border-slate-200 bg-white"
                />
              </div>
              <button
                type="submit"
                disabled={fwdSaving}
                className="px-3 py-1.5 rounded-[4px] bg-[#3B4FBF] text-white text-xs font-semibold border border-[#3B4FBF] btn-tactile"
              >
                {fwdSaving ? "Adding..." : "Add Forwarder"}
              </button>
            </form>

            <div className="card-clean rounded-md overflow-hidden">
              {forwarders.length === 0 ? (
                <div className="p-8 text-center text-xs text-[#64748B]">No email forwarders configured on cPanel yet.</div>
              ) : (
                <div className="overflow-x-auto">
                  <table className="w-full text-xs">
                  <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[11px] text-[#475569]">
                    <tr>
                      <th className="text-left px-3 py-2 font-semibold">From Address</th>
                      <th className="text-left px-3 py-2 font-semibold">Forwards To</th>
                      <th className="text-right px-3 py-2 font-semibold">Action</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {forwarders.map((f, idx) => (
                      <tr key={`${f.email}-${f.forward_to}-${idx}`}>
                        <td className="px-3 py-2 font-mono text-[#010440]">{f.email}</td>
                        <td className="px-3 py-2 font-mono text-[#3B4FBF]">{f.forward_to}</td>
                        <td className="px-3 py-2 text-right">
                          <button
                            type="button"
                            onClick={() => void handleRemoveForwarder(f)}
                            className="inline-flex items-center gap-1 px-2 py-1 rounded-[3px] border border-red-200 bg-red-50 text-red-700 text-[11px] font-medium"
                          >
                            <Trash2 className="w-3 h-3" />
                            <span>Remove</span>
                          </button>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
                </div>
              )}
            </div>
          </div>
        )}

        {/* TAB 3: Reply Templates */}
        {activeTab === "templates" && (
          <div className="grid grid-cols-1 lg:grid-cols-12 gap-3">
            <form onSubmit={handleSaveTemplate} className="lg:col-span-5 card-clean rounded-md p-3.5 space-y-2.5">
              <div className="text-xs font-bold text-[#010440]">Create Canned Reply Template</div>
              <div>
                <label className="block text-[11px] font-semibold text-[#010440] mb-1">Template Name</label>
                <input
                  required
                  value={tplName}
                  onChange={(e) => setTplName(e.target.value)}
                  placeholder="e.g. Admission Fee Receipt Reply"
                  className="w-full px-2.5 py-1.5 text-xs rounded-[4px] border border-slate-200 bg-white"
                />
              </div>
              <div>
                <label className="block text-[11px] font-semibold text-[#010440] mb-1">Scope Mailbox (Optional)</label>
                <FlatSelect
                  value={tplMailboxId}
                  onChange={setTplMailboxId}
                  clearable
                  placeholder="Global (All mailboxes)"
                  options={mailboxes.map((m) => ({ value: String(m.id), label: m.email_address, sublabel: m.display_name }))}
                />
              </div>
              <div>
                <label className="block text-[11px] font-semibold text-[#010440] mb-1">Subject Prefix (Optional)</label>
                <input
                  value={tplSubject}
                  onChange={(e) => setTplSubject(e.target.value)}
                  placeholder="Re: Admission Enquiry"
                  className="w-full px-2.5 py-1.5 text-xs rounded-[4px] border border-slate-200 bg-white"
                />
              </div>
              <div>
                <label className="block text-[11px] font-semibold text-[#010440] mb-1">Body Text</label>
                <textarea
                  required
                  rows={5}
                  value={tplBody}
                  onChange={(e) => setTplBody(e.target.value)}
                  placeholder="Dear Sir/Ma'am, Thank you for contacting PCP..."
                  className="w-full px-2.5 py-1.5 text-xs rounded-[4px] border border-slate-200 bg-white"
                />
              </div>
              <button
                type="submit"
                disabled={tplSaving}
                className="w-full py-1.5 rounded-[4px] bg-[#3B4FBF] text-white text-xs font-semibold border border-[#3B4FBF] btn-tactile"
              >
                {tplSaving ? "Saving..." : "Save Template"}
              </button>
            </form>

            <div className="lg:col-span-7 card-clean rounded-md divide-y divide-slate-100">
              {templates.length === 0 ? (
                <div className="p-8 text-center text-xs text-[#64748B]">No canned templates yet.</div>
              ) : (
                templates.map((t) => (
                  <div key={t.id} className="p-3.5 flex items-start justify-between gap-3">
                    <div className="min-w-0">
                      <div className="flex items-center gap-2">
                        <span className="text-xs font-bold text-[#010440]">{t.name}</span>
                        <span className="px-1.5 py-0.5 text-[10px] rounded-[3px] border border-slate-200 bg-[#F6F8FA] text-[#475569]">
                          {t.mailbox_email || "Global"}
                        </span>
                        {!t.is_active && (
                          <span className="px-1.5 py-0.5 text-[10px] rounded-[3px] border border-slate-300 bg-slate-100 text-slate-600">
                            Archived
                          </span>
                        )}
                      </div>
                      <p className="text-[11px] text-[#475569] mt-1 whitespace-pre-wrap line-clamp-3">{t.body_text}</p>
                    </div>
                    <button
                      type="button"
                      onClick={() => void handleToggleTemplate(t)}
                      className="px-2 py-1 rounded-[3px] border border-slate-200 bg-white text-[11px] font-medium text-[#010440] shrink-0"
                    >
                      <Archive className="w-3 h-3 inline mr-1" />
                      {t.is_active ? "Archive" : "Restore"}
                    </button>
                  </div>
                ))
              )}
            </div>
          </div>
        )}

        {/* TAB 4: Logs */}
        {activeTab === "logs" && (
          <div className="grid grid-cols-1 lg:grid-cols-2 gap-3">
            <div className="card-clean rounded-md overflow-hidden">
              <div className="px-3.5 py-2.5 border-b border-slate-200 bg-[#F6F8FA] text-xs font-bold text-[#010440]">
                Sync & Provider Logs
              </div>
              <div className="divide-y divide-slate-100 max-h-[420px] overflow-y-auto">
                {syncLogs.length === 0 ? (
                  <div className="p-6 text-center text-xs text-[#64748B]">No sync logs yet.</div>
                ) : (
                  syncLogs.map((l) => (
                    <div key={l.id} className="px-3.5 py-2 text-[11px]">
                      <div className="flex items-center justify-between gap-2">
                        <span className="font-semibold text-[#010440]">{l.action}</span>
                        <span
                          className={`px-1.5 py-0.5 rounded-[3px] text-[10px] font-bold border ${
                            l.status === "OK"
                              ? "bg-emerald-50 text-emerald-700 border-emerald-200"
                              : l.status === "WARN"
                              ? "bg-amber-50 text-amber-800 border-amber-200"
                              : "bg-red-50 text-red-700 border-red-200"
                          }`}
                        >
                          {l.status}
                        </span>
                      </div>
                      <div className="text-[#64748B] mt-0.5">
                        {l.mailbox_email || "All mailboxes"} · {l.items_processed} items · {l.actor_name} · {formatMailDate(l.created_at)}
                      </div>
                      {l.error_message && <div className="text-red-600 mt-0.5">{l.error_message}</div>}
                    </div>
                  ))
                )}
              </div>
            </div>

            <div className="card-clean rounded-md overflow-hidden">
              <div className="px-3.5 py-2.5 border-b border-slate-200 bg-[#F6F8FA] text-xs font-bold text-[#010440]">
                Admin Security Audit Trail
              </div>
              <div className="divide-y divide-slate-100 max-h-[420px] overflow-y-auto">
                {auditLogs.length === 0 ? (
                  <div className="p-6 text-center text-xs text-[#64748B]">No audit entries yet.</div>
                ) : (
                  auditLogs.map((a) => (
                    <div key={a.id} className="px-3.5 py-2 text-[11px]">
                      <div className="flex items-center justify-between gap-2">
                        <span className="font-semibold text-[#010440]">{a.action}</span>
                        <span className="text-[#64748B]">{formatMailDate(a.created_at)}</span>
                      </div>
                      <div className="text-[#475569] mt-0.5">
                        By {a.actor_name} · {a.reason || "Action logged"}
                      </div>
                    </div>
                  ))
                )}
              </div>
            </div>
          </div>
        )}
      </div>

      {/* Create Mailbox Drawer */}
      <SideDrawer
        open={createOpen}
        onClose={() => setCreateOpen(false)}
        title="Create Domain Mailbox"
        subtitle="Provisions mailbox live on cPanel & registers it in PCP portal"
      >
        <form onSubmit={handleCreateMailbox} className="p-4 space-y-3 text-xs">
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
            <div>
              <label className="block text-[11px] font-semibold text-[#010440] mb-1">Email Handle</label>
              <input
                required
                value={createForm.local_part}
                onChange={(e) => setCreateForm((p) => ({ ...p, local_part: e.target.value }))}
                placeholder="e.g. rsz or admissions"
                className="w-full px-2.5 py-1.5 rounded-[4px] border border-slate-200 bg-white font-mono"
              />
            </div>
            <div>
              <label className="block text-[11px] font-semibold text-[#010440] mb-1">Domain</label>
              <FlatSelect
                value={createForm.domain}
                onChange={(v) => setCreateForm((p) => ({ ...p, domain: v }))}
                options={plainDomainOptions}
              />
            </div>
          </div>
          <div className="text-[11px] text-[#3B4FBF] font-mono bg-[#F6F8FA] border border-slate-200 rounded-[4px] px-2.5 py-1.5">
            {(createForm.local_part || "username").toLowerCase()}@{createForm.domain}
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
            <div>
              <label className="block text-[11px] font-semibold text-[#010440] mb-1">Display Name</label>
              <input
                value={createForm.display_name}
                onChange={(e) => setCreateForm((p) => ({ ...p, display_name: e.target.value }))}
                placeholder="e.g. Admissions Desk"
                className="w-full px-2.5 py-1.5 rounded-[4px] border border-slate-200 bg-white"
              />
            </div>
            <div>
              <label className="block text-[11px] font-semibold text-[#010440] mb-1">Mailbox Type</label>
              <FlatSelect
                value={createForm.mailbox_type}
                onChange={(v) => setCreateForm((p) => ({ ...p, mailbox_type: v as "PERSONAL" | "SHARED" }))}
                options={[
                  { value: "PERSONAL", label: "Personal Staff/Teacher" },
                  { value: "SHARED", label: "Shared Team Inbox" },
                ]}
              />
            </div>
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
            <div>
              <label className="block text-[11px] font-semibold text-[#010440] mb-1">Storage Quota (MB, 0=Unlimited)</label>
              <input
                type="number"
                min={0}
                max={102400}
                value={createForm.quota_mb}
                onChange={(e) => setCreateForm((p) => ({ ...p, quota_mb: e.target.value }))}
                className="w-full px-2.5 py-1.5 rounded-[4px] border border-slate-200 bg-white tabular-nums"
              />
            </div>
            <div>
              <label className="block text-[11px] font-semibold text-[#010440] mb-1">Password (blank = auto-generate)</label>
              <input
                type="password"
                value={createForm.password}
                onChange={(e) => setCreateForm((p) => ({ ...p, password: e.target.value }))}
                placeholder="Min 12 chars or leave blank"
                className="w-full px-2.5 py-1.5 rounded-[4px] border border-slate-200 bg-white"
              />
            </div>
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
            <div>
              <label className="block text-[11px] font-semibold text-[#010440] mb-1">Link Portal User (Optional)</label>
              <FlatSelect
                value={createForm.user_id}
                onChange={(v) => setCreateForm((p) => ({ ...p, user_id: v }))}
                clearable
                placeholder="Select user..."
                options={userOptions}
              />
            </div>
            <div>
              <label className="block text-[11px] font-semibold text-[#010440] mb-1">Link Faculty (Optional)</label>
              <FlatSelect
                value={createForm.faculty_id}
                onChange={(v) => setCreateForm((p) => ({ ...p, faculty_id: v }))}
                clearable
                placeholder="Select faculty..."
                options={facultyOptions}
              />
            </div>
          </div>

          <div>
            <label className="block text-[11px] font-semibold text-[#010440] mb-1">Campus / Wing (Optional)</label>
            <FlatSelect
              value={createForm.campus_id}
              onChange={(v) => setCreateForm((p) => ({ ...p, campus_id: v }))}
              clearable
              placeholder="All / General"
              options={campusOptions}
            />
          </div>

          <label className="flex items-start gap-2 bg-[#F6F8FA] border border-slate-200 rounded-[4px] p-2.5 cursor-pointer">
            <input
              type="checkbox"
              checked={createForm.enable_inapp_inbox}
              onChange={(e) => setCreateForm((p) => ({ ...p, enable_inapp_inbox: e.target.checked }))}
              className="mt-0.5"
            />
            <div>
              <div className="font-semibold text-[#010440]">Enable In-App Inbox Sync</div>
              <div className="text-[10.5px] text-[#64748B]">
                Stores encrypted IMAP/SMTP credential so this mailbox works inside <code>/mail</code> immediately (recommended for Shared mailboxes).
              </div>
            </div>
          </label>

          <div>
            <label className="block text-[11px] font-semibold text-[#010440] mb-1">Default Signature (Optional)</label>
            <textarea
              rows={2}
              value={createForm.signature_text}
              onChange={(e) => setCreateForm((p) => ({ ...p, signature_text: e.target.value }))}
              placeholder="Regards,&#10;PCP - Prince Eduhub, Sikar"
              className="w-full px-2.5 py-1.5 rounded-[4px] border border-slate-200 bg-white"
            />
          </div>

          <button
            type="submit"
            disabled={createSaving}
            className="w-full py-2 rounded-[4px] bg-[#3B4FBF] text-white font-semibold border border-[#3B4FBF] btn-tactile"
          >
            {createSaving ? "Creating on cPanel..." : "Create Mailbox"}
          </button>
        </form>
      </SideDrawer>

      {/* Edit Mailbox Drawer */}
      <SideDrawer
        open={Boolean(editMb)}
        onClose={() => setEditMb(null)}
        title={`Edit ${editMb?.email_address ?? ""}`}
        subtitle="Update portal linkage, signature & archival status (no mail deleted)"
      >
        <form onSubmit={handleSaveEdit} className="p-4 space-y-3 text-xs">
          <div>
            <label className="block text-[11px] font-semibold text-[#010440] mb-1">Display Name</label>
            <input
              required
              value={editForm.display_name}
              onChange={(e) => setEditForm((p) => ({ ...p, display_name: e.target.value }))}
              className="w-full px-2.5 py-1.5 rounded-[4px] border border-slate-200 bg-white"
            />
          </div>
          <div className="grid grid-cols-2 gap-2.5">
            <div>
              <label className="block text-[11px] font-semibold text-[#010440] mb-1">Type</label>
              <FlatSelect
                value={editForm.mailbox_type}
                onChange={(v) => setEditForm((p) => ({ ...p, mailbox_type: v as "PERSONAL" | "SHARED" }))}
                options={[
                  { value: "PERSONAL", label: "Personal" },
                  { value: "SHARED", label: "Shared Team" },
                ]}
              />
            </div>
            <div>
              <label className="block text-[11px] font-semibold text-[#010440] mb-1">Portal Status</label>
              <FlatSelect
                value={editForm.status}
                onChange={(v) => setEditForm((p) => ({ ...p, status: v as "ACTIVE" | "ARCHIVED" }))}
                options={[
                  { value: "ACTIVE", label: "Active" },
                  { value: "ARCHIVED", label: "Archived (Safe)" },
                ]}
              />
            </div>
          </div>
          <div>
            <label className="block text-[11px] font-semibold text-[#010440] mb-1">Linked User</label>
            <FlatSelect
              value={editForm.user_id}
              onChange={(v) => setEditForm((p) => ({ ...p, user_id: v }))}
              clearable
              options={userOptions}
            />
          </div>
          <div>
            <label className="block text-[11px] font-semibold text-[#010440] mb-1">Linked Faculty</label>
            <FlatSelect
              value={editForm.faculty_id}
              onChange={(v) => setEditForm((p) => ({ ...p, faculty_id: v }))}
              clearable
              options={facultyOptions}
            />
          </div>
          <div>
            <label className="block text-[11px] font-semibold text-[#010440] mb-1">Campus / Wing</label>
            <FlatSelect
              value={editForm.campus_id}
              onChange={(v) => setEditForm((p) => ({ ...p, campus_id: v }))}
              clearable
              options={campusOptions}
            />
          </div>
          <div>
            <label className="block text-[11px] font-semibold text-[#010440] mb-1">Signature</label>
            <textarea
              rows={3}
              value={editForm.signature_text}
              onChange={(e) => setEditForm((p) => ({ ...p, signature_text: e.target.value }))}
              className="w-full px-2.5 py-1.5 rounded-[4px] border border-slate-200 bg-white"
            />
          </div>
          <div>
            <label className="block text-[11px] font-semibold text-[#010440] mb-1">Admin Notes</label>
            <textarea
              rows={2}
              value={editForm.notes}
              onChange={(e) => setEditForm((p) => ({ ...p, notes: e.target.value }))}
              className="w-full px-2.5 py-1.5 rounded-[4px] border border-slate-200 bg-white"
            />
          </div>
          {editMb && (
            <div className="pt-2 border-t border-slate-200 flex flex-wrap gap-2">
              <button
                type="button"
                onClick={() => void handleToggleSuspension(editMb, "INCOMING", !editMb.suspended_incoming)}
                className="px-2.5 py-1.5 rounded-[4px] border border-slate-200 bg-[#F6F8FA] text-[11px] font-semibold text-[#010440]"
              >
                {editMb.suspended_incoming ? "Restore Incoming" : "Suspend Incoming"}
              </button>
              <button
                type="button"
                onClick={() => void handleToggleSuspension(editMb, "OUTGOING", !editMb.suspended_outgoing)}
                className="px-2.5 py-1.5 rounded-[4px] border border-slate-200 bg-[#F6F8FA] text-[11px] font-semibold text-[#010440]"
              >
                {editMb.suspended_outgoing ? "Restore Outgoing" : "Hold Outgoing"}
              </button>
            </div>
          )}
          <button
            type="submit"
            disabled={editSaving}
            className="w-full py-2 rounded-[4px] bg-[#3B4FBF] text-white font-semibold border border-[#3B4FBF] btn-tactile"
          >
            {editSaving ? "Saving..." : "Save Changes"}
          </button>
        </form>
      </SideDrawer>

      {/* Reset Password Drawer */}
      <SideDrawer
        open={Boolean(resetMb)}
        onClose={() => setResetMb(null)}
        title="Reset Mailbox Password"
        subtitle={resetMb?.email_address}
      >
        <form onSubmit={handleResetPassword} className="p-4 space-y-3 text-xs">
          <div>
            <label className="block text-[11px] font-semibold text-[#010440] mb-1">New Password (leave blank to auto-generate strong password)</label>
            <input
              type="password"
              value={resetPassword}
              onChange={(e) => setResetPassword(e.target.value)}
              placeholder="Min 8 characters"
              className="w-full px-2.5 py-1.5 rounded-[4px] border border-slate-200 bg-white"
            />
          </div>
          <label className="flex items-start gap-2 bg-[#F6F8FA] border border-slate-200 rounded-[4px] p-2.5 cursor-pointer">
            <input
              type="checkbox"
              checked={resetEnableInApp}
              onChange={(e) => setResetEnableInApp(e.target.checked)}
              className="mt-0.5"
            />
            <div>
              <div className="font-semibold text-[#010440]">Update encrypted In-App Inbox credential</div>
              <div className="text-[10.5px] text-[#64748B]">
                Unchecked clears the previous stored credential so stale logins do not fail repeatedly.
              </div>
            </div>
          </label>
          <button
            type="submit"
            disabled={resetSaving}
            className="w-full py-2 rounded-[4px] bg-[#3B4FBF] text-white font-semibold border border-[#3B4FBF] btn-tactile"
          >
            {resetSaving ? "Updating..." : "Reset Password"}
          </button>
        </form>
      </SideDrawer>

      {/* Quota Drawer */}
      <SideDrawer
        open={Boolean(quotaMbTarget)}
        onClose={() => setQuotaMbTarget(null)}
        title="Resize Storage Quota"
        subtitle={quotaMbTarget ? `${quotaMbTarget.email_address} (used ${quotaMbTarget.used_mb} MB)` : undefined}
      >
        <form onSubmit={handleUpdateQuota} className="p-4 space-y-3 text-xs">
          <div>
            <label className="block text-[11px] font-semibold text-[#010440] mb-1">Quota (MB — 0 for Unlimited)</label>
            <input
              type="number"
              min={0}
              max={102400}
              required
              value={quotaValue}
              onChange={(e) => setQuotaValue(e.target.value)}
              className="w-full px-2.5 py-1.5 rounded-[4px] border border-slate-200 bg-white tabular-nums"
            />
          </div>
          <div className="flex flex-wrap gap-1.5">
            {[250, 500, 1024, 2048, 5120].map((mb) => (
              <button
                key={mb}
                type="button"
                onClick={() => setQuotaValue(String(mb))}
                className="px-2.5 py-1 rounded-[4px] border border-slate-200 bg-[#F6F8FA] text-[11px] font-semibold text-[#010440]"
              >
                {mb >= 1024 ? `${mb / 1024} GB` : `${mb} MB`}
              </button>
            ))}
          </div>
          <button
            type="submit"
            disabled={quotaSaving}
            className="w-full py-2 rounded-[4px] bg-[#3B4FBF] text-white font-semibold border border-[#3B4FBF] btn-tactile"
          >
            {quotaSaving ? "Saving..." : "Update Quota"}
          </button>
        </form>
      </SideDrawer>

      {/* Send Test Email Drawer */}
      <SideDrawer
        open={Boolean(testMb)}
        onClose={() => setTestMb(null)}
        title="Send Test Email"
        subtitle={testMb ? `From ${testMb.email_address}` : undefined}
      >
        <form onSubmit={handleSendTestEmail} className="p-4 space-y-3 text-xs">
          <div>
            <label className="block text-[11px] font-semibold text-[#010440] mb-1">Recipient Email</label>
            <input
              type="email"
              required
              value={testTo}
              onChange={(e) => setTestTo(e.target.value)}
              placeholder="admin@coachingsinsikar.com"
              className="w-full px-2.5 py-1.5 rounded-[4px] border border-slate-200 bg-white"
            />
          </div>
          <div>
            <label className="block text-[11px] font-semibold text-[#010440] mb-1">Subject (Optional)</label>
            <input
              value={testSubject}
              onChange={(e) => setTestSubject(e.target.value)}
              placeholder="Auto-filled verification subject"
              className="w-full px-2.5 py-1.5 rounded-[4px] border border-slate-200 bg-white"
            />
          </div>
          <p className="text-[11px] text-[#64748B]">
            Sends strictly via this mailbox&apos;s own domain SMTP (no Brevo fallback). Connect In-App credentials first if not already connected.
          </p>
          <button
            type="submit"
            disabled={testSending}
            className="w-full py-2 rounded-[4px] bg-[#3B4FBF] text-white font-semibold border border-[#3B4FBF] btn-tactile inline-flex items-center justify-center gap-1.5"
          >
            <Send className="w-3.5 h-3.5" />
            <span>{testSending ? "Sending..." : "Send Test Email"}</span>
          </button>
        </form>
      </SideDrawer>

      {/* Shared Mailbox Team Access Drawer */}
      <SideDrawer
        open={Boolean(membersMb)}
        onClose={() => setMembersMb(null)}
        title="Shared Mailbox Team Access"
        subtitle={membersMb?.email_address}
      >
        <div className="p-4 space-y-3 text-xs">
          <div className="flex gap-2">
            <div className="flex-1">
              <FlatSelect
                value={addMemberUserId}
                onChange={setAddMemberUserId}
                placeholder="Select staff user to add..."
                options={userOptions}
              />
            </div>
            <button
              type="button"
              onClick={addMemberDraft}
              className="px-3 py-1.5 rounded-[4px] bg-[#3B4FBF] text-white font-semibold text-xs border border-[#3B4FBF]"
            >
              Add
            </button>
          </div>

          <div className="divide-y divide-slate-200 border border-slate-200 rounded-[4px]">
            {memberDrafts.length === 0 ? (
              <div className="p-4 text-center text-[#64748B]">No team members assigned (Super Admins can still access).</div>
            ) : (
              memberDrafts.map((m) => {
                const u = usersLookup.find((x) => x.id === m.user_id);
                return (
                  <div key={m.user_id} className="p-2.5 space-y-1.5">
                    <div className="flex items-center justify-between">
                      <div>
                        <div className="font-semibold text-[#010440]">{u?.name || `User #${m.user_id}`}</div>
                        <div className="text-[10.5px] text-[#64748B]">{u?.email}</div>
                      </div>
                      <button
                        type="button"
                        onClick={() => setMemberDrafts((prev) => prev.filter((x) => x.user_id !== m.user_id))}
                        className="text-[11px] font-semibold text-red-600"
                      >
                        Remove
                      </button>
                    </div>
                    <div className="flex flex-wrap gap-3 text-[11px]">
                      {(["can_view", "can_reply", "can_assign", "can_manage"] as const).map((flag) => (
                        <label key={flag} className="inline-flex items-center gap-1 cursor-pointer">
                          <input
                            type="checkbox"
                            checked={m[flag]}
                            onChange={(e) =>
                              setMemberDrafts((prev) =>
                                prev.map((x) => (x.user_id === m.user_id ? { ...x, [flag]: e.target.checked } : x))
                              )
                            }
                          />
                          <span>{flag.replace("can_", "")}</span>
                        </label>
                      ))}
                    </div>
                  </div>
                );
              })
            )}
          </div>

          <button
            type="button"
            disabled={membersSaving}
            onClick={() => void saveMembers()}
            className="w-full py-2 rounded-[4px] bg-[#3B4FBF] text-white font-semibold border border-[#3B4FBF] btn-tactile"
          >
            {membersSaving ? "Saving..." : "Save Team Permissions"}
          </button>
        </div>
      </SideDrawer>

      <ConfirmActionModal
        open={confirmState !== null}
        title={confirmState?.title || ""}
        description={confirmState?.description || ""}
        confirmLabel={confirmState?.confirmLabel || "Confirm"}
        tone={confirmState?.tone || "warning"}
        onCancel={() => setConfirmState(null)}
        onConfirm={() => {
          if (confirmState) {
            return confirmState.onConfirm();
          }
        }}
      />
    </AppShell>
  );
}
