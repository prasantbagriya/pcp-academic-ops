"use client";

import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { useRouter } from "next/navigation";
import {
  Activity,
  BarChart3,
  Bell,
  BellOff,
  Bug,
  CheckCircle2,
  Download,
  Eye,
  Headset,
  KeyRound,
  LogOut,
  Monitor,
  RefreshCw,
  Search,
  Send,
  ShieldCheck,
  Smartphone,
  Trash2,
  Users,
  Wifi,
} from "lucide-react";
import { LoadingState } from "@/components/LoadingState";
import { ConfirmActionModal } from "@/components/ConfirmActionModal";
import { ResponsiveTabs } from "@/components/ResponsiveTabs";
import { SideDrawer } from "@/components/SideDrawer";
import {
  apiRequest,
  clearAuthSession,
  downloadAuthorizedFile,
  navigateClientHref,
} from "@/lib/api";
import { unsubscribeBrowserAndFcmPush } from "@/lib/firebaseClient";
import { useAuthGuard } from "@/lib/useAuthGuard";
import { dismissRuntimeBug } from "@/support-desk/bugBus";
import {
  CoverageMiniBar,
  DonutRingChart,
  HorizontalBarChart,
  TrendBarChart,
} from "@/support-desk/SupportCharts";

type SupportTab = "overview" | "users" | "notifications" | "devices" | "tickets";

interface SupportTicketRow {
  id: number;
  ticket_code: string;
  source_type: "RUNTIME_BUG" | "PROFILE_ENQUIRY";
  reporter_name: string | null;
  reporter_email: string | null;
  reporter_phone: string | null;
  reporter_role: string | null;
  page_url: string | null;
  error_title: string;
  user_message: string | null;
  error_details: string | null;
  technical_context: Record<string, unknown> | null;
  has_screenshot: boolean;
  status: "OPEN" | "IN_PROGRESS" | "RESOLVED" | "CLOSED";
  owner_notes: string | null;
  resolved_at: string | null;
  created_at: string | null;
}

interface SupportTicketIndexData {
  counts: {
    ALL: number;
    OPEN: number;
    IN_PROGRESS: number;
    RESOLVED: number;
    CLOSED: number;
  };
  tickets: SupportTicketRow[];
}

interface CampusOption {
  id: number;
  code: string;
  name: string;
}

interface RoleOption {
  value: string;
  label: string;
}

interface AnalyticsKpis {
  total_users: number;
  active_users: number;
  inactive_users: number;
  owner_accounts_excluded: number;
  live_now_users: number;
  active_sessions_total: number;
  active_tokens_total: number;
  logged_in_today: number;
  not_logged_in_today: number;
  daily_login_rate_pct: number;
  active_7d_users: number;
  dormant_7d_users: number;
  never_seen_users: number;
  login_events_in_range: number;
  login_events_table_ready: boolean;
  app_installed_users: number;
  app_install_pct: number;
  push_on_users: number;
  push_off_users: number;
  push_on_pct: number;
  push_off_pct: number;
  fcm_only_users: number;
  web_push_only_users: number;
  both_push_users: number;
  passkey_users: number;
  notifications_total: number;
  notifications_delivered: number;
  notifications_failed: number;
  notifications_queued_or_skipped: number;
  notifications_unique_recipients: number;
  delivery_rate_pct: number;
  broadcasts_total: number;
  broadcasts_sent: number;
  broadcast_recipients_sum: number;
  broadcast_push_attempted: number;
  broadcast_push_delivered: number;
  teacher_notices_in_range: number;
  staff_notices_in_range: number;
  open_support_tickets: number;
  support_tickets_in_range: number;
  fcm_configured: boolean;
}

interface AnalyticsUserRow {
  id: number;
  name: string;
  email: string;
  phone: string | null;
  role: string;
  role_label: string;
  campus_id: number | null;
  campus_code: string;
  campus_name: string;
  faculty_code: string | null;
  has_faculty_profile: boolean;
  is_active: boolean;
  is_super_admin: boolean;
  must_change_password: boolean;
  two_factor_otp_enabled: boolean;
  live_now: boolean;
  logged_in_today: boolean;
  login_status: "LIVE_NOW" | "TODAY" | "RECENT_7D" | "DORMANT" | "NEVER" | "INACTIVE";
  active_sessions_count: number;
  active_tokens_count: number;
  last_seen_at_iso: string | null;
  last_seen_at_ist: string | null;
  last_login_at_ist: string | null;
  logins_in_range: number;
  login_days_in_range: number;
  primary_device_type: string;
  primary_device_label: string;
  app_installed: boolean;
  push_enabled: boolean;
  fcm_devices_count: number;
  web_push_devices_count: number;
  passkeys_count: number;
  notifications_received_count: number;
  notifications_delivered_count: number;
  notifications_failed_count: number;
  last_notification_at_ist: string | null;
}

interface WingBreakdownRow {
  campus_id: number | null;
  campus_code: string;
  campus_name: string;
  total_users: number;
  active_users: number;
  inactive_users: number;
  live_now: number;
  logged_in_today: number;
  not_logged_in_today: number;
  active_7d: number;
  dormant_or_never: number;
  app_installed: number;
  push_on: number;
  push_off: number;
  notifications_sent: number;
  notifications_failed: number;
  login_rate_pct: number;
  push_on_pct: number;
}

interface RoleBreakdownRow {
  role: string;
  role_label: string;
  total_users: number;
  active_users: number;
  live_now: number;
  logged_in_today: number;
  not_logged_in_today: number;
  app_installed: number;
  push_on: number;
  push_off: number;
  notifications_sent: number;
  notifications_failed: number;
  login_rate_pct: number;
  push_on_pct: number;
}

interface BroadcastRow {
  id: number;
  campus_code: string;
  title: string;
  category: string;
  target_mode: string;
  dispatch_mode: string;
  status: string;
  recipients_count: number;
  push_attempted_count: number;
  push_delivered_count: number;
  fcm_configured: boolean;
  sent_at_ist: string;
}

interface AnalyticsOverviewData {
  filters: {
    date_from: string;
    date_to: string;
    campus_id: number | null;
    role: string | null;
    live_window_minutes: number;
  };
  campuses: CampusOption[];
  roles: RoleOption[];
  kpis: AnalyticsKpis;
  charts: {
    daily_login_trend: Array<{
      date: string;
      label: string;
      logins: number;
      unique_users: number;
      app_logins: number;
      web_logins: number;
    }>;
    daily_notification_trend: Array<{
      date: string;
      label: string;
      total: number;
      delivered: number;
      failed: number;
    }>;
    device_breakdown: Array<{ key: string; label: string; count: number }>;
    notification_channels: Array<{ key: string; label: string; count: number }>;
    notification_statuses: Array<{ key: string; label: string; count: number }>;
    event_breakdown: Array<{
      event_type: string;
      total: number;
      delivered: number;
      failed: number;
      unique_users: number;
    }>;
  };
  wing_breakdown: WingBreakdownRow[];
  role_breakdown: RoleBreakdownRow[];
  top_recipients: AnalyticsUserRow[];
  broadcasts: BroadcastRow[];
  push_off_users: AnalyticsUserRow[];
  generated_at_ist: string;
}

interface AnalyticsUsersResponse {
  filters: AnalyticsOverviewData["filters"];
  total_matching: number;
  kpis: AnalyticsKpis;
  users: AnalyticsUserRow[];
}

interface NotificationLogItem {
  id: number;
  user_id: number | null;
  user_name: string;
  role: string;
  campus_code: string;
  channel: string;
  event_type: string;
  schedule_date: string | null;
  recipient: string;
  title: string;
  body_preview: string;
  status: string;
  error_message: string | null;
  sent_at_ist: string | null;
}

interface AnalyticsNotificationsResponse {
  filters: AnalyticsOverviewData["filters"];
  total: number;
  notifications: NotificationLogItem[];
}

interface UserDetailResponse {
  user: {
    id: number;
    name: string;
    email: string;
    phone: string | null;
    role: string | null;
    role_label: string | null;
    campus_code: string;
    campus_name: string;
    is_active: boolean;
    must_change_password: boolean;
    two_factor_otp_enabled: boolean;
    created_at_ist: string | null;
  };
  push_devices: Array<{
    id: number;
    channel: string;
    device_type: string;
    device_label: string;
    registered_at_ist: string | null;
    last_used_at_ist: string | null;
  }>;
  active_sessions: Array<{
    type: string;
    device_label: string;
    ip_address: string | null;
    live_now: boolean;
    last_activity_ist: string;
  }>;
  active_tokens: Array<{
    id: number;
    device_name: string;
    live_now: boolean;
    last_used_at_ist: string | null;
  }>;
  login_history: Array<{
    id: number;
    auth_mode: string;
    device_type: string;
    device_label: string;
    ip_address: string | null;
    logged_in_at_ist: string;
  }>;
  recent_notifications: Array<{
    id: number;
    channel: string;
    event_type: string;
    status: string;
    title: string;
    body: string;
    error_message: string | null;
    sent_at_ist: string | null;
  }>;
}

const DEVICE_COLORS: Record<string, string> = {
  ANDROID_APP: "#99A637",
  IOS_APP: "#3B4FBF",
  MOBILE_WEB: "#4B71BF",
  DESKTOP_WEB: "#010440",
  NO_DEVICE: "#94a3b8",
};

const STATUS_COLORS: Record<string, string> = {
  SENT: "#99A637",
  DELIVERED: "#16a34a",
  SUCCESS: "#16a34a",
  LOGGED: "#3B4FBF",
  QUEUED: "#d97706",
  PENDING: "#d97706",
  SKIPPED: "#64748b",
  FAILED: "#e11d48",
  ERROR: "#e11d48",
  BOUNCED: "#be123c",
};

const CHANNEL_COLORS = ["#3B4FBF", "#99A637", "#010440", "#4B71BF", "#d97706"];

function getIstDateString(offsetDays = 0): string {
  const nowMs = Date.now() + offsetDays * 86400000;
  return new Intl.DateTimeFormat("en-CA", {
    timeZone: "Asia/Kolkata",
    year: "numeric",
    month: "2-digit",
    day: "2-digit",
  }).format(new Date(nowMs));
}

function loginStatusBadge(status: AnalyticsUserRow["login_status"]): {
  label: string;
  cls: string;
} {
  switch (status) {
    case "LIVE_NOW":
      return {
        label: "LIVE NOW",
        cls: "bg-emerald-50 border-emerald-300 text-emerald-800",
      };
    case "TODAY":
      return {
        label: "TODAY",
        cls: "bg-[#99A637]/20 border-[#99A637] text-[#353d0b]",
      };
    case "RECENT_7D":
      return {
        label: "ACTIVE 7D",
        cls: "bg-indigo-50 border-indigo-200 text-[#3B4FBF]",
      };
    case "DORMANT":
      return {
        label: "DORMANT 7D+",
        cls: "bg-amber-50 border-amber-300 text-amber-800",
      };
    case "NEVER":
      return {
        label: "NEVER SEEN",
        cls: "bg-rose-50 border-rose-200 text-rose-800",
      };
    default:
      return {
        label: "INACTIVE",
        cls: "bg-slate-100 border-slate-300 text-slate-700",
      };
  }
}

function notifStatusBadge(status: string): string {
  const s = status.toUpperCase();
  if (["SENT", "DELIVERED", "SUCCESS"].includes(s)) {
    return "bg-emerald-50 border-emerald-300 text-emerald-800";
  }
  if (s === "LOGGED") {
    return "bg-indigo-50 border-indigo-200 text-[#3B4FBF]";
  }
  if (["FAILED", "ERROR", "BOUNCED"].includes(s)) {
    return "bg-rose-50 border-rose-200 text-rose-800";
  }
  return "bg-amber-50 border-amber-300 text-amber-800";
}

function DeviceIcon({ type }: { type: string }) {
  if (type === "ANDROID_APP" || type === "IOS_APP" || type === "MOBILE_WEB") {
    return <Smartphone className="w-3.5 h-3.5 text-[#3B4FBF] shrink-0" aria-hidden="true" />;
  }
  if (type === "DESKTOP_WEB") {
    return <Monitor className="w-3.5 h-3.5 text-[#010440] shrink-0" aria-hidden="true" />;
  }
  return <Wifi className="w-3.5 h-3.5 text-slate-500 shrink-0" aria-hidden="true" />;
}

export function SupportOwnerDashboard() {
  const router = useRouter();
  const { user, loading } = useAuthGuard({ roles: ["PLATFORM_OWNER"] });

  const [activeTab, setActiveTab] = useState<SupportTab>("overview");
  const [dateFrom, setDateFrom] = useState<string>(() => getIstDateString(-13));
  const [dateTo, setDateTo] = useState<string>(() => getIstDateString(0));
  const [campusId, setCampusId] = useState<string>("ALL");
  const [roleFilter, setRoleFilter] = useState<string>("ALL");
  const [autoRefresh, setAutoRefresh] = useState(false);

  const [overview, setOverview] = useState<AnalyticsOverviewData | null>(null);
  const [overviewBusy, setOverviewBusy] = useState(false);

  const [usersData, setUsersData] = useState<AnalyticsUsersResponse | null>(null);
  const [usersBusy, setUsersBusy] = useState(false);
  const [loginFilter, setLoginFilter] = useState<string>("ALL");
  const [pushFilter, setPushFilter] = useState<string>("ALL");
  const [userSearch, setUserSearch] = useState("");

  const [notifsData, setNotifsData] = useState<AnalyticsNotificationsResponse | null>(null);
  const [notifsBusy, setNotifsBusy] = useState(false);
  const [notifChannel, setNotifChannel] = useState("ALL");
  const [notifStatus, setNotifStatus] = useState("ALL");
  const [notifEvent, setNotifEvent] = useState("ALL");
  const [notifSearch, setNotifSearch] = useState("");

  const [pushOffSearch, setPushOffSearch] = useState("");
  const [exporting, setExporting] = useState<string | null>(null);

  const [inspectUserId, setInspectUserId] = useState<number | null>(null);
  const [inspectUserName, setInspectUserName] = useState<string>("");
  const [userDetail, setUserDetail] = useState<UserDetailResponse | null>(null);
  const [userDetailBusy, setUserDetailBusy] = useState(false);
  const userDetailSeqRef = useRef(0);

  // Existing Support Tickets state (kept 100% intact)
  const [ticketsData, setTicketsData] = useState<SupportTicketIndexData | null>(null);
  const [statusFilter, setStatusFilter] = useState("ALL");
  const [sourceFilter, setSourceFilter] = useState("ALL");
  const [ticketSearch, setTicketSearch] = useState("");
  const [ticketsBusy, setTicketsBusy] = useState(false);
  const [selectedTicket, setSelectedTicket] = useState<SupportTicketRow | null>(null);
  const [screenshotUrl, setScreenshotUrl] = useState<string | null>(null);
  const [screenshotLoading, setScreenshotLoading] = useState(false);
  const [editStatus, setEditStatus] = useState<SupportTicketRow["status"]>("OPEN");
  const [ownerNotes, setOwnerNotes] = useState("");
  const [saving, setSaving] = useState(false);
  const [deletingId, setDeletingId] = useState<number | null>(null);
  const [confirmDeleteTicket, setConfirmDeleteTicket] = useState<SupportTicketRow | null>(null);
  const inspectSeqRef = useRef(0);

  const [loggingOut, setLoggingOut] = useState(false);
  const [banner, setBanner] = useState<string | null>(null);
  const [errorMsg, setErrorMsg] = useState<string | null>(null);

  const baseAnalyticsQs = useMemo(() => {
    const qs = new URLSearchParams();
    qs.set("date_from", dateFrom);
    qs.set("date_to", dateTo);
    if (campusId !== "ALL") qs.set("campus_id", campusId);
    if (roleFilter !== "ALL") qs.set("role", roleFilter);
    return qs;
  }, [dateFrom, dateTo, campusId, roleFilter]);

  const loadOverview = useCallback(async () => {
    setOverviewBusy(true);
    setErrorMsg(null);
    try {
      const res = await apiRequest<{ success: boolean; data: AnalyticsOverviewData }>(
        `/support-desk/admin/analytics/overview?${baseAnalyticsQs.toString()}`
      );
      setOverview(res.data);
    } catch (err) {
      setErrorMsg(err instanceof Error ? err.message : "Failed to load Support Admin analytics.");
    } finally {
      setOverviewBusy(false);
    }
  }, [baseAnalyticsQs]);

  const loadUsers = useCallback(async () => {
    setUsersBusy(true);
    setErrorMsg(null);
    try {
      const qs = new URLSearchParams(baseAnalyticsQs.toString());
      if (loginFilter !== "ALL") qs.set("login_status", loginFilter);
      if (pushFilter !== "ALL") qs.set("push_status", pushFilter);
      if (userSearch.trim()) qs.set("search", userSearch.trim());
      qs.set("limit", "300");
      const res = await apiRequest<{ success: boolean; data: AnalyticsUsersResponse }>(
        `/support-desk/admin/analytics/users?${qs.toString()}`
      );
      setUsersData(res.data);
    } catch (err) {
      setErrorMsg(err instanceof Error ? err.message : "Failed to load users telemetry.");
    } finally {
      setUsersBusy(false);
    }
  }, [baseAnalyticsQs, loginFilter, pushFilter, userSearch]);

  const loadNotifications = useCallback(async () => {
    setNotifsBusy(true);
    setErrorMsg(null);
    try {
      const qs = new URLSearchParams(baseAnalyticsQs.toString());
      if (notifChannel !== "ALL") qs.set("channel", notifChannel);
      if (notifStatus !== "ALL") qs.set("notif_status", notifStatus);
      if (notifEvent !== "ALL") qs.set("event_type", notifEvent);
      if (notifSearch.trim()) qs.set("search", notifSearch.trim());
      qs.set("limit", "250");
      const res = await apiRequest<{ success: boolean; data: AnalyticsNotificationsResponse }>(
        `/support-desk/admin/analytics/notifications?${qs.toString()}`
      );
      setNotifsData(res.data);
    } catch (err) {
      setErrorMsg(err instanceof Error ? err.message : "Failed to load notification delivery logs.");
    } finally {
      setNotifsBusy(false);
    }
  }, [baseAnalyticsQs, notifChannel, notifStatus, notifEvent, notifSearch]);

  const loadTickets = useCallback(async () => {
    setTicketsBusy(true);
    setErrorMsg(null);
    try {
      const qs = new URLSearchParams();
      if (statusFilter !== "ALL") qs.set("status", statusFilter);
      if (sourceFilter !== "ALL") qs.set("source_type", sourceFilter);
      if (ticketSearch.trim()) qs.set("search", ticketSearch.trim());
      const res = await apiRequest<{ success: boolean; data: SupportTicketIndexData }>(
        `/support-desk/admin/tickets?${qs.toString()}`
      );
      setTicketsData(res.data);
    } catch (err) {
      setErrorMsg(err instanceof Error ? err.message : "Failed to load support tickets.");
    } finally {
      setTicketsBusy(false);
    }
  }, [statusFilter, sourceFilter, ticketSearch]);

  const refreshActiveTab = useCallback(() => {
    void loadOverview();
    if (activeTab === "users") void loadUsers();
    if (activeTab === "notifications") void loadNotifications();
    if (activeTab === "tickets") void loadTickets();
  }, [activeTab, loadOverview, loadUsers, loadNotifications, loadTickets]);

  useEffect(() => {
    if (!user) return;
    const t = window.setTimeout(() => {
      void loadOverview();
    }, 80);
    return () => window.clearTimeout(t);
  }, [user, loadOverview]);

  useEffect(() => {
    if (!user || activeTab !== "users") return;
    const t = window.setTimeout(() => {
      void loadUsers();
    }, 160);
    return () => window.clearTimeout(t);
  }, [user, activeTab, loadUsers]);

  useEffect(() => {
    if (!user || activeTab !== "notifications") return;
    const t = window.setTimeout(() => {
      void loadNotifications();
    }, 160);
    return () => window.clearTimeout(t);
  }, [user, activeTab, loadNotifications]);

  useEffect(() => {
    if (!user || activeTab !== "tickets") return;
    const t = window.setTimeout(() => {
      void loadTickets();
    }, 150);
    return () => window.clearTimeout(t);
  }, [user, activeTab, loadTickets]);

  useEffect(() => {
    if (!user || !autoRefresh) return;
    const id = window.setInterval(() => {
      if (typeof document !== "undefined" && document.hidden) return;
      refreshActiveTab();
    }, 30000);
    return () => window.clearInterval(id);
  }, [user, autoRefresh, refreshActiveTab]);

  async function openUserDetail(userId: number, displayName: string) {
    const seq = ++userDetailSeqRef.current;
    setInspectUserId(userId);
    setInspectUserName(displayName);
    setUserDetail(null);
    setUserDetailBusy(true);
    try {
      const res = await apiRequest<{ success: boolean; data: UserDetailResponse }>(
        `/support-desk/admin/analytics/users/${userId}`
      );
      if (userDetailSeqRef.current === seq) {
        setUserDetail(res.data);
      }
    } catch (err) {
      if (userDetailSeqRef.current === seq) {
        setErrorMsg(err instanceof Error ? err.message : "Failed to load user details.");
        setInspectUserId(null);
      }
    } finally {
      if (userDetailSeqRef.current === seq) {
        setUserDetailBusy(false);
      }
    }
  }

  async function handleExport(type: "users" | "push_off" | "notifications") {
    if (exporting) return;
    setExporting(type);
    setErrorMsg(null);
    try {
      const qs = new URLSearchParams(baseAnalyticsQs.toString());
      qs.set("type", type);
      if (type === "users") {
        if (loginFilter !== "ALL") qs.set("login_status", loginFilter);
        if (pushFilter !== "ALL") qs.set("push_status", pushFilter);
        if (userSearch.trim()) qs.set("search", userSearch.trim());
      } else if (type === "push_off") {
        if (pushOffSearch.trim()) qs.set("search", pushOffSearch.trim());
      } else if (type === "notifications") {
        if (notifChannel !== "ALL") qs.set("channel", notifChannel);
        if (notifStatus !== "ALL") qs.set("notif_status", notifStatus);
        if (notifEvent !== "ALL") qs.set("event_type", notifEvent);
        if (notifSearch.trim()) qs.set("search", notifSearch.trim());
      }
      const fallback = `support_${type}_${dateFrom}_to_${dateTo}.csv`;
      await downloadAuthorizedFile(
        `/support-desk/admin/analytics/export-csv?${qs.toString()}`,
        fallback
      );
      setBanner(`Downloaded ${fallback}.`);
    } catch (err) {
      setErrorMsg(err instanceof Error ? err.message : "CSV export failed.");
    } finally {
      setExporting(null);
    }
  }

  function applyPresetDays(days: number) {
    setDateTo(getIstDateString(0));
    setDateFrom(getIstDateString(-(days - 1)));
  }

  function jumpToUsers(nextLogin: string, nextPush = "ALL") {
    setLoginFilter(nextLogin);
    setPushFilter(nextPush);
    setActiveTab("users");
  }

  async function inspectTicket(t: SupportTicketRow) {
    const seq = ++inspectSeqRef.current;
    setSelectedTicket(t);
    setEditStatus(t.status);
    setOwnerNotes(t.owner_notes || "");
    setScreenshotUrl(null);
    if (t.has_screenshot) {
      setScreenshotLoading(true);
      try {
        const res = await apiRequest<{ success: boolean; data: { data_url: string } }>(
          `/support-desk/admin/tickets/${t.id}/screenshot`
        );
        if (inspectSeqRef.current === seq) {
          setScreenshotUrl(res.data.data_url);
        }
      } catch {
        if (inspectSeqRef.current === seq) {
          setScreenshotUrl(null);
        }
      } finally {
        if (inspectSeqRef.current === seq) {
          setScreenshotLoading(false);
        }
      }
    } else {
      setScreenshotLoading(false);
    }
  }

  async function handleSaveTicket(e: React.FormEvent) {
    e.preventDefault();
    if (!selectedTicket || saving) return;
    setSaving(true);
    setErrorMsg(null);
    try {
      const res = await apiRequest<{ success: boolean; message: string; data: SupportTicketRow }>(
        `/support-desk/admin/tickets/${selectedTicket.id}`,
        {
          method: "PATCH",
          body: JSON.stringify({
            status: editStatus,
            owner_notes: ownerNotes,
          }),
        }
      );
      setBanner(res.message);
      setSelectedTicket(res.data);
      await loadTickets();
      void loadOverview();
    } catch (err) {
      setErrorMsg(err instanceof Error ? err.message : "Failed to update support ticket.");
    } finally {
      setSaving(false);
    }
  }

  async function handleConfirmDeleteTicket() {
    if (!confirmDeleteTicket || deletingId !== null) return;
    const target = confirmDeleteTicket;
    setDeletingId(target.id);
    setErrorMsg(null);
    try {
      const res = await apiRequest<{ success: boolean; message: string }>(
        `/support-desk/admin/tickets/${target.id}`,
        { method: "DELETE" }
      );
      setBanner(res.message);
      if (selectedTicket?.id === target.id) setSelectedTicket(null);
      setConfirmDeleteTicket(null);
      await loadTickets();
      void loadOverview();
    } catch (err) {
      setErrorMsg(err instanceof Error ? err.message : "Failed to delete support ticket.");
    } finally {
      setDeletingId(null);
    }
  }

  async function handleLogout() {
    if (loggingOut) return;
    setLoggingOut(true);
    try {
      await unsubscribeBrowserAndFcmPush();
      await apiRequest("/auth/logout", { method: "POST" });
    } catch {
      // ignore offline logout
    } finally {
      dismissRuntimeBug();
      clearAuthSession();
      navigateClientHref("/login", router);
    }
  }

  const filteredPushOffUsers = useMemo(() => {
    const list = overview?.push_off_users ?? [];
    const q = pushOffSearch.trim().toLowerCase();
    if (!q) return list;
    return list.filter((u) =>
      [u.name, u.email, u.phone ?? "", u.faculty_code ?? "", u.campus_code, u.role_label]
        .join(" ")
        .toLowerCase()
        .includes(q)
    );
  }, [overview?.push_off_users, pushOffSearch]);

  if (loading || !user) {
    return <LoadingState label="Opening Isolated Support Admin Console..." />;
  }

  const kpis = overview?.kpis;
  const wingList = overview?.wing_breakdown ?? [];
  const roleList = overview?.role_breakdown ?? [];
  const counts = ticketsData?.counts || {
    ALL: 0,
    OPEN: kpis?.open_support_tickets ?? 0,
    IN_PROGRESS: 0,
    RESOLVED: 0,
    CLOSED: 0,
  };
  const anyBusy = overviewBusy || usersBusy || notifsBusy || ticketsBusy;

  const eventOptions = (overview?.charts.event_breakdown ?? []).map((e) => e.event_type);

  const todayIso = getIstDateString(0);
  const activePreset =
    dateTo === todayIso && dateFrom === todayIso
      ? 1
      : dateTo === todayIso && dateFrom === getIstDateString(-6)
      ? 7
      : dateTo === todayIso && dateFrom === getIstDateString(-13)
      ? 14
      : dateTo === todayIso && dateFrom === getIstDateString(-29)
      ? 30
      : 0;

  return (
    <div className="min-h-screen bg-[#F6F8FA] text-[#010440]">
      {/* Standalone Private Owner Header (No shared coaching menus) */}
      <header className="bg-[#010440] text-white border-b border-[#3B4FBF]/40 px-4 sm:px-6 min-h-14 py-2 flex flex-wrap items-center justify-between gap-3">
        <div className="flex items-center gap-2.5 min-w-0">
          <div className="w-9 h-9 rounded-lg bg-[#3B4FBF] flex items-center justify-center shrink-0">
            <ShieldCheck className="w-4 h-4 text-[#99A637]" aria-hidden="true" />
          </div>
          <div className="min-w-0">
            <div className="text-xs sm:text-sm font-bold truncate">
              Support Admin &amp; Telemetry Console
            </div>
            <div className="text-[10px] text-[#cbd5e1] truncate tabular-nums">
              Isolated Owner Workspace
              {overview?.generated_at_ist ? ` · Updated ${overview.generated_at_ist}` : ""}
            </div>
          </div>
        </div>

        <div className="flex flex-wrap items-center gap-2">
          <button
            type="button"
            onClick={() => setAutoRefresh((v) => !v)}
            aria-pressed={autoRefresh}
            className={`inline-flex items-center gap-1.5 px-3 min-h-[36px] rounded-lg border text-xs font-semibold btn-tactile ${
              autoRefresh
                ? "bg-[#99A637] text-[#010440] border-[#99A637]"
                : "bg-white/10 hover:bg-white/20 text-white border-white/20"
            }`}
          >
            <Activity className={`w-3.5 h-3.5 ${autoRefresh ? "animate-pulse" : ""}`} aria-hidden="true" />
            {autoRefresh ? "Live 30s ON" : "Auto 30s"}
          </button>

          <button
            type="button"
            onClick={refreshActiveTab}
            className="inline-flex items-center gap-1.5 px-3 min-h-[36px] rounded-lg bg-white/10 hover:bg-white/20 text-white border border-white/20 text-xs font-semibold btn-tactile"
          >
            <RefreshCw className={`w-3.5 h-3.5 ${anyBusy ? "animate-spin" : ""}`} aria-hidden="true" />
            Refresh
          </button>

          <button
            type="button"
            disabled={loggingOut}
            onClick={() => void handleLogout()}
            className="inline-flex items-center gap-1.5 px-3 min-h-[36px] rounded-lg bg-white/10 hover:bg-rose-600/80 text-white border border-white/20 text-xs font-semibold btn-tactile disabled:opacity-50"
          >
            <LogOut className="w-3.5 h-3.5" aria-hidden="true" />
            {loggingOut ? "Signing out..." : "Sign Out"}
          </button>
        </div>
      </header>

      <main className="max-w-7xl mx-auto p-4 sm:p-6 space-y-4">
        {errorMsg && (
          <div
            role="alert"
            className="p-3 rounded-xl bg-rose-50 border border-rose-200 text-rose-800 text-xs font-semibold flex items-center justify-between gap-2"
          >
            <span>{errorMsg}</span>
            <button
              type="button"
              onClick={() => setErrorMsg(null)}
              className="underline text-[11px] shrink-0"
            >
              Dismiss
            </button>
          </div>
        )}
        {banner && (
          <div
            role="status"
            className="p-3 rounded-xl bg-[#99A637]/15 border border-[#99A637] text-[#010440] text-xs font-semibold flex items-center justify-between gap-2"
          >
            <span>{banner}</span>
            <button
              type="button"
              onClick={() => setBanner(null)}
              className="underline text-[11px] shrink-0"
            >
              Dismiss
            </button>
          </div>
        )}

        {/* Primary Tabs & Quick Exports */}
        <div className="flex flex-col lg:flex-row lg:items-center justify-between gap-3">
          <ResponsiveTabs<SupportTab>
            activeId={activeTab}
            onChange={setActiveTab}
            items={[
              { id: "overview", label: "Overview & Graphs", icon: <BarChart3 className="w-3.5 h-3.5" aria-hidden="true" /> },
              {
                id: "users",
                label: kpis ? `Users & Logins (${kpis.total_users})` : "Users & Logins",
                icon: <Users className="w-3.5 h-3.5" aria-hidden="true" />,
              },
              {
                id: "notifications",
                label: kpis ? `Notifications (${kpis.notifications_total})` : "Notifications",
                icon: <Bell className="w-3.5 h-3.5" aria-hidden="true" />,
              },
              {
                id: "devices",
                label: kpis ? `Push OFF (${kpis.push_off_users})` : "Push OFF & Devices",
                icon: <BellOff className="w-3.5 h-3.5" aria-hidden="true" />,
              },
              {
                id: "tickets",
                label: kpis ? `Support Tickets (${kpis.open_support_tickets})` : "Support Tickets",
                icon: <Bug className="w-3.5 h-3.5" aria-hidden="true" />,
              },
            ]}
          />

          <div className="flex flex-wrap items-center gap-1.5 text-xs">
            <button
              type="button"
              disabled={exporting !== null}
              onClick={() => void handleExport("users")}
              className="inline-flex items-center gap-1.5 px-3 min-h-[36px] rounded-lg bg-white border border-[#CCD3D9] hover:border-[#3B4FBF] text-[#010440] font-semibold btn-tactile disabled:opacity-50"
            >
              <Download className="w-3.5 h-3.5 text-[#3B4FBF]" aria-hidden="true" />
              {exporting === "users" ? "Exporting..." : "Users CSV"}
            </button>
            <button
              type="button"
              disabled={exporting !== null}
              onClick={() => void handleExport("push_off")}
              className="inline-flex items-center gap-1.5 px-3 min-h-[36px] rounded-lg bg-white border border-[#CCD3D9] hover:border-rose-400 text-[#010440] font-semibold btn-tactile disabled:opacity-50"
            >
              <Download className="w-3.5 h-3.5 text-rose-600" aria-hidden="true" />
              {exporting === "push_off" ? "Exporting..." : "Push OFF CSV"}
            </button>
            <button
              type="button"
              disabled={exporting !== null}
              onClick={() => void handleExport("notifications")}
              className="inline-flex items-center gap-1.5 px-3 min-h-[36px] rounded-lg bg-[#010440] hover:bg-[#3B4FBF] text-white border-0 font-semibold btn-tactile disabled:opacity-50"
            >
              <Download className="w-3.5 h-3.5" aria-hidden="true" />
              {exporting === "notifications" ? "Exporting..." : "Notifs CSV"}
            </button>
          </div>
        </div>

        {/* Global Wing / Role / Date Filter Bar (for analytics tabs) */}
        {activeTab !== "tickets" && (
          <section
            aria-label="Analytics filters"
            className="card-clean rounded-xl bg-white p-3.5 flex flex-col xl:flex-row xl:items-center justify-between gap-3 text-xs"
          >
            <div className="flex flex-wrap items-center gap-1.5">
              {[
                { days: 1, label: "Today" },
                { days: 7, label: "7d" },
                { days: 14, label: "14d" },
                { days: 30, label: "30d" },
              ].map((p) => (
                <button
                  key={p.days}
                  type="button"
                  onClick={() => applyPresetDays(p.days)}
                  className={`px-3 min-h-[36px] rounded-lg border font-semibold btn-tactile ${
                    activePreset === p.days
                      ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                      : "bg-[#F6F8FA] text-[#010440] border-slate-200 hover:border-[#3B4FBF]/60"
                  }`}
                >
                  {p.label}
                </button>
              ))}

              <label className="inline-flex items-center gap-1.5 pl-1 text-slate-700 font-medium">
                <span>From</span>
                <input
                  type="date"
                  value={dateFrom}
                  max={dateTo}
                  onChange={(e) => e.target.value && setDateFrom(e.target.value)}
                  className="px-2 min-h-[36px] rounded-lg border border-slate-200 bg-[#F6F8FA] focus:bg-white focus:border-[#3B4FBF] tabular-nums"
                />
              </label>
              <label className="inline-flex items-center gap-1.5 text-slate-700 font-medium">
                <span>To</span>
                <input
                  type="date"
                  value={dateTo}
                  min={dateFrom}
                  max={todayIso}
                  onChange={(e) => e.target.value && setDateTo(e.target.value)}
                  className="px-2 min-h-[36px] rounded-lg border border-slate-200 bg-[#F6F8FA] focus:bg-white focus:border-[#3B4FBF] tabular-nums"
                />
              </label>
            </div>

            <div className="flex flex-wrap items-center gap-2">
              <label className="inline-flex items-center gap-1.5 text-slate-700 font-semibold">
                <span>Wing</span>
                <select
                  value={campusId}
                  onChange={(e) => setCampusId(e.target.value)}
                  className="px-2.5 min-h-[36px] rounded-lg border border-slate-200 bg-[#F6F8FA] focus:bg-white focus:border-[#3B4FBF] font-semibold text-[#010440]"
                >
                  <option value="ALL">All Wings</option>
                  {(overview?.campuses ?? []).map((c) => (
                    <option key={c.id} value={String(c.id)}>
                      {c.code} — {c.name}
                    </option>
                  ))}
                </select>
              </label>

              <label className="inline-flex items-center gap-1.5 text-slate-700 font-semibold">
                <span>Role</span>
                <select
                  value={roleFilter}
                  onChange={(e) => setRoleFilter(e.target.value)}
                  className="px-2.5 min-h-[36px] rounded-lg border border-slate-200 bg-[#F6F8FA] focus:bg-white focus:border-[#3B4FBF] font-semibold text-[#010440]"
                >
                  <option value="ALL">All Roles</option>
                  {(overview?.roles ?? []).map((r) => (
                    <option key={r.value} value={r.value}>
                      {r.label}
                    </option>
                  ))}
                </select>
              </label>
            </div>
          </section>
        )}

        {/* TAB 1: OVERVIEW & GRAPHS */}
        {activeTab === "overview" && (
          <div className="space-y-4">
            {!overview && overviewBusy ? (
              <LoadingState label="Computing live wing, login, and notification analytics..." compact />
            ) : (
              <>
                {kpis && (!kpis.login_events_table_ready || kpis.login_events_in_range === 0) && (
                  <div
                    role="status"
                    className="p-3 rounded-xl bg-indigo-50/80 border border-indigo-200 text-xs text-[#010440] text-pretty"
                  >
                    <strong>Note:</strong>{" "}
                    {!kpis.login_events_table_ready
                      ? "Permanent login history table (`user_login_events`) is not migrated yet on this database. Live sessions, API tokens, push devices, and audit activity are shown now."
                      : "Historical login events begin recording from this update onward; live sessions, tokens, push devices, and audit activity are shown right now."}
                  </div>
                )}

                {/* 8 KPI Cards */}
                <div className="grid grid-cols-2 md:grid-cols-4 gap-2.5 text-xs tabular-nums">
                  <button
                    type="button"
                    onClick={() => jumpToUsers("ALL")}
                    className="card-clean rounded-xl bg-white p-3.5 text-left hover:border-[#3B4FBF] btn-tactile"
                  >
                    <div className="text-[10px] font-bold uppercase text-[#4B71BF]">Active Users</div>
                    <div className="text-2xl font-bold text-[#010440] mt-1">
                      {kpis?.active_users ?? 0}
                    </div>
                    <div className="text-[11px] text-slate-600 mt-1">
                      {kpis?.inactive_users ?? 0} inactive · {kpis?.owner_accounts_excluded ?? 0} owner excl.
                    </div>
                  </button>

                  <button
                    type="button"
                    onClick={() => jumpToUsers("LIVE_NOW")}
                    className="card-clean rounded-xl bg-white p-3.5 text-left hover:border-emerald-500 btn-tactile"
                  >
                    <div className="text-[10px] font-bold uppercase text-emerald-700 inline-flex items-center gap-1">
                      <span className="w-2 h-2 rounded-full bg-emerald-500 animate-pulse" aria-hidden="true" />
                      Live Now (15m)
                    </div>
                    <div className="text-2xl font-bold text-emerald-800 mt-1">
                      {kpis?.live_now_users ?? 0}
                    </div>
                    <div className="text-[11px] text-slate-600 mt-1">
                      {kpis?.active_sessions_total ?? 0} sessions · {kpis?.active_tokens_total ?? 0} tokens
                    </div>
                  </button>

                  <button
                    type="button"
                    onClick={() => jumpToUsers("LOGGED_IN_TODAY")}
                    className="card-clean rounded-xl bg-white p-3.5 text-left hover:border-[#99A637] btn-tactile"
                  >
                    <div className="text-[10px] font-bold uppercase text-[#495113]">Logged In Today</div>
                    <div className="text-2xl font-bold text-[#010440] mt-1">
                      {kpis?.logged_in_today ?? 0}
                    </div>
                    <div className="text-[11px] text-slate-600 mt-1">
                      {kpis?.daily_login_rate_pct.toFixed(1) ?? "0.0"}% daily active · {kpis?.active_7d_users ?? 0} in 7d
                    </div>
                  </button>

                  <button
                    type="button"
                    onClick={() => jumpToUsers("NOT_LOGGED_IN_TODAY")}
                    className="card-clean rounded-xl bg-white p-3.5 text-left hover:border-amber-500 btn-tactile"
                  >
                    <div className="text-[10px] font-bold uppercase text-amber-700">Not Logged In Today</div>
                    <div className="text-2xl font-bold text-amber-800 mt-1">
                      {kpis?.not_logged_in_today ?? 0}
                    </div>
                    <div className="text-[11px] text-slate-600 mt-1">
                      {kpis?.dormant_7d_users ?? 0} dormant 7d+ · {kpis?.never_seen_users ?? 0} never seen
                    </div>
                  </button>

                  <button
                    type="button"
                    onClick={() => jumpToUsers("APP_INSTALLED")}
                    className="card-clean rounded-xl bg-white p-3.5 text-left hover:border-[#3B4FBF] btn-tactile"
                  >
                    <div className="text-[10px] font-bold uppercase text-[#3B4FBF]">App Installs (FCM)</div>
                    <div className="text-2xl font-bold text-[#010440] mt-1">
                      {kpis?.app_installed_users ?? 0}
                    </div>
                    <div className="text-[11px] text-slate-600 mt-1">
                      {kpis?.app_install_pct.toFixed(1) ?? "0.0"}% of active · {kpis?.passkey_users ?? 0} passkeys
                    </div>
                  </button>

                  <button
                    type="button"
                    onClick={() => setActiveTab("devices")}
                    className="card-clean rounded-xl bg-white p-3.5 text-left hover:border-rose-500 btn-tactile"
                  >
                    <div className="text-[10px] font-bold uppercase text-rose-700">Push ON / OFF</div>
                    <div className="text-2xl font-bold text-[#010440] mt-1">
                      <span className="text-emerald-700">{kpis?.push_on_users ?? 0}</span>
                      <span className="text-slate-400 mx-1">/</span>
                      <span className="text-rose-700">{kpis?.push_off_users ?? 0}</span>
                    </div>
                    <div className="text-[11px] text-slate-600 mt-1">
                      {kpis?.push_on_pct.toFixed(1) ?? "0.0"}% ON · {kpis?.push_off_pct.toFixed(1) ?? "0.0"}% OFF
                    </div>
                  </button>

                  <button
                    type="button"
                    onClick={() => setActiveTab("notifications")}
                    className="card-clean rounded-xl bg-white p-3.5 text-left hover:border-[#3B4FBF] btn-tactile"
                  >
                    <div className="text-[10px] font-bold uppercase text-[#4B71BF]">Notifications Sent</div>
                    <div className="text-2xl font-bold text-[#010440] mt-1">
                      {kpis?.notifications_total.toLocaleString("en-IN") ?? 0}
                    </div>
                    <div className="text-[11px] text-slate-600 mt-1">
                      {kpis?.delivery_rate_pct.toFixed(1) ?? "0.0"}% delivered · {kpis?.notifications_failed ?? 0} failed
                    </div>
                  </button>

                  <button
                    type="button"
                    onClick={() => setActiveTab("tickets")}
                    className="card-clean rounded-xl bg-white p-3.5 text-left hover:border-rose-500 btn-tactile"
                  >
                    <div className="text-[10px] font-bold uppercase text-slate-700">Open Tickets</div>
                    <div className="text-2xl font-bold text-[#010440] mt-1">
                      {kpis?.open_support_tickets ?? 0}
                    </div>
                    <div className="text-[11px] text-slate-600 mt-1">
                      {kpis?.support_tickets_in_range ?? 0} raised in range
                    </div>
                  </button>
                </div>

                {/* Primary Charts Row */}
                <div className="grid grid-cols-1 lg:grid-cols-3 gap-4">
                  <div className="lg:col-span-2">
                    <TrendBarChart
                      title="Daily Login & Active Users Trend"
                      subtitle="Total logins split by App vs Web alongside unique users logged in each day (IST)."
                      data={(overview?.charts.daily_login_trend ?? []).map((d) => ({
                        label: d.label,
                        app_logins: d.app_logins,
                        web_logins: d.web_logins,
                        unique_users: d.unique_users,
                      }))}
                      series={[
                        { key: "app_logins", label: "App Logins", color: "#99A637" },
                        { key: "web_logins", label: "Web Logins", color: "#3B4FBF" },
                        { key: "unique_users", label: "Unique Users", color: "#010440" },
                      ]}
                      emptyLabel="Login trend will populate as users sign in from this update onward."
                    />
                  </div>

                  <DonutRingChart
                    title="Push Notifications ON vs OFF"
                    subtitle="Active users with at least one registered FCM or Web Push device."
                    centerValue={`${kpis?.push_on_pct.toFixed(0) ?? 0}%`}
                    centerLabel="Push ON"
                    segments={[
                      {
                        key: "on",
                        label: "Notifications ON",
                        count: kpis?.push_on_users ?? 0,
                        color: "#99A637",
                      },
                      {
                        key: "off",
                        label: "Notifications OFF",
                        count: kpis?.push_off_users ?? 0,
                        color: "#e11d48",
                      },
                    ]}
                  />
                </div>

                {/* Second Charts Row */}
                <div className="grid grid-cols-1 lg:grid-cols-3 gap-4">
                  <div className="lg:col-span-2">
                    <TrendBarChart
                      title="Daily Notifications Delivered vs Failed"
                      subtitle={`Messages logged across ${kpis?.notifications_unique_recipients ?? 0} unique recipients in selected range.`}
                      stacked
                      data={(overview?.charts.daily_notification_trend ?? []).map((d) => ({
                        label: d.label,
                        delivered: d.delivered,
                        failed: d.failed,
                        other: Math.max(0, d.total - d.delivered - d.failed),
                      }))}
                      series={[
                        { key: "delivered", label: "Delivered / Logged", color: "#3B4FBF" },
                        { key: "other", label: "Queued / Skipped", color: "#d97706" },
                        { key: "failed", label: "Failed", color: "#e11d48" },
                      ]}
                    />
                  </div>

                  <DonutRingChart
                    title="Device & App Install Split"
                    subtitle="Primary device category across active accounts."
                    centerValue={String(kpis?.app_installed_users ?? 0)}
                    centerLabel="App Users"
                    segments={(overview?.charts.device_breakdown ?? []).map((d) => ({
                      key: d.key,
                      label: d.label,
                      count: d.count,
                      color: DEVICE_COLORS[d.key] ?? "#64748b",
                    }))}
                  />
                </div>

                {/* Wing-wise Comparison Chart + Table */}
                <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                  <HorizontalBarChart
                    title="Wing-wise Daily Login Adoption"
                    subtitle="Active users logged in today vs not logged in today by wing."
                    legendPrimary={{ label: "Logged In Today", color: "#3B4FBF" }}
                    legendSecondary={{ label: "Not Today", color: "#d97706" }}
                    items={wingList.map((w) => ({
                      key: w.campus_code,
                      label: `${w.campus_code} — ${w.campus_name}`,
                      sublabel: `${w.live_now} live · ${w.app_installed} app installs · ${w.notifications_sent} notifs`,
                      primary: w.logged_in_today,
                      secondary: w.not_logged_in_today,
                      total: w.active_users,
                      primaryLabel: "Today",
                      secondaryLabel: "Not Today",
                    }))}
                  />

                  <HorizontalBarChart
                    title="Wing-wise Push Reach (ON vs OFF)"
                    subtitle="Active users with push notifications enabled vs turned OFF."
                    legendPrimary={{ label: "Push ON", color: "#99A637" }}
                    legendSecondary={{ label: "Push OFF", color: "#e11d48" }}
                    items={wingList.map((w) => ({
                      key: `push-${w.campus_code}`,
                      label: `${w.campus_code} — ${w.campus_name}`,
                      sublabel: `${w.push_on_pct.toFixed(1)}% reachable`,
                      primary: w.push_on,
                      secondary: w.push_off,
                      total: w.active_users,
                      primaryLabel: "Push ON",
                      secondaryLabel: "Push OFF",
                    }))}
                  />
                </div>

                <section className="card-clean rounded-xl overflow-hidden bg-white">
                  <div className="px-4 py-3 border-b border-[#CCD3D9]/60 flex items-center justify-between gap-2">
                    <h3 className="text-xs sm:text-sm font-bold text-[#010440]">
                      Wing-wise User Activity, App Installs &amp; Notification Summary
                    </h3>
                    <span className="text-[11px] text-slate-600 tabular-nums">
                      {wingList.length} wing(s)
                    </span>
                  </div>
                  <div className="overflow-x-auto ocs-scroll">
                    <table className="w-full min-w-[920px] text-xs text-left tabular-nums">
                      <thead className="bg-[#010440] text-white text-[11px] font-medium">
                        <tr>
                          <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Wing</th>
                          <th scope="col" className="px-3 py-2.5 whitespace-nowrap text-right">Active / Total</th>
                          <th scope="col" className="px-3 py-2.5 whitespace-nowrap text-right">Live Now</th>
                          <th scope="col" className="px-3 py-2.5 whitespace-nowrap text-right">Today</th>
                          <th scope="col" className="px-3 py-2.5 whitespace-nowrap text-right">Not Today</th>
                          <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Login Rate</th>
                          <th scope="col" className="px-3 py-2.5 whitespace-nowrap text-right">App Installed</th>
                          <th scope="col" className="px-3 py-2.5 whitespace-nowrap text-right">Push ON / OFF</th>
                          <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Push Rate</th>
                          <th scope="col" className="px-3 py-2.5 whitespace-nowrap text-right">Notifs (Fail)</th>
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-[#CCD3D9]/60">
                        {wingList.length === 0 ? (
                          <tr>
                            <td colSpan={10} className="px-4 py-8 text-center text-slate-600">
                              No wing records found for selected filters.
                            </td>
                          </tr>
                        ) : (
                          wingList.map((w) => (
                            <tr
                              key={w.campus_code}
                              className="hover:bg-[#F6F8FA] cursor-pointer"
                              onClick={() => {
                                if (w.campus_id !== null) {
                                  setCampusId(String(w.campus_id));
                                }
                              }}
                            >
                              <td className="px-3 py-2.5 whitespace-nowrap">
                                <div className="font-bold text-[#010440]">{w.campus_code}</div>
                                <div className="text-[10px] text-slate-600">{w.campus_name}</div>
                              </td>
                              <td className="px-3 py-2.5 text-right font-semibold">
                                {w.active_users} / {w.total_users}
                              </td>
                              <td className="px-3 py-2.5 text-right font-bold text-emerald-700">
                                {w.live_now}
                              </td>
                              <td className="px-3 py-2.5 text-right font-semibold text-[#3B4FBF]">
                                {w.logged_in_today}
                              </td>
                              <td className="px-3 py-2.5 text-right font-semibold text-amber-800">
                                {w.not_logged_in_today}
                              </td>
                              <td className="px-3 py-2.5">
                                <CoverageMiniBar
                                  pct={w.login_rate_pct}
                                  color="#3B4FBF"
                                  label={`${w.campus_code} login rate`}
                                />
                              </td>
                              <td className="px-3 py-2.5 text-right font-semibold">
                                {w.app_installed}
                              </td>
                              <td className="px-3 py-2.5 text-right whitespace-nowrap">
                                <span className="font-semibold text-emerald-700">{w.push_on}</span>
                                <span className="text-slate-500 mx-1">/</span>
                                <span className="font-semibold text-rose-700">{w.push_off}</span>
                              </td>
                              <td className="px-3 py-2.5">
                                <CoverageMiniBar
                                  pct={w.push_on_pct}
                                  color="#99A637"
                                  label={`${w.campus_code} push ON rate`}
                                />
                              </td>
                              <td className="px-3 py-2.5 text-right whitespace-nowrap">
                                <span className="font-semibold">{w.notifications_sent}</span>
                                {w.notifications_failed > 0 && (
                                  <span className="text-rose-700 font-bold ml-1">
                                    ({w.notifications_failed})
                                  </span>
                                )}
                              </td>
                            </tr>
                          ))
                        )}
                      </tbody>
                    </table>
                  </div>
                </section>

                {/* Role-wise + Top Event Types + Channels */}
                <div className="grid grid-cols-1 lg:grid-cols-3 gap-4">
                  <HorizontalBarChart
                    title="Role-wise Activity Today"
                    subtitle="Logged in today vs not today per role."
                    legendPrimary={{ label: "Today", color: "#3B4FBF" }}
                    legendSecondary={{ label: "Not Today", color: "#94a3b8" }}
                    items={roleList.map((r) => ({
                      key: r.role,
                      label: r.role_label,
                      sublabel: `${r.live_now} live · ${r.push_off} push OFF`,
                      primary: r.logged_in_today,
                      secondary: r.not_logged_in_today,
                      total: r.active_users,
                    }))}
                  />

                  <HorizontalBarChart
                    title="Top Notification Event Types"
                    subtitle="Most frequently triggered alert events."
                    items={(overview?.charts.event_breakdown ?? []).slice(0, 8).map((ev) => ({
                      key: ev.event_type,
                      label: ev.event_type.replaceAll("_", " "),
                      sublabel: `${ev.unique_users} unique user(s) · ${ev.failed} failed`,
                      primary: ev.total,
                      total: ev.total,
                      primaryColor: ev.failed > 0 ? "#d97706" : "#3B4FBF",
                    }))}
                  />

                  <DonutRingChart
                    title="Notification Status Mix"
                    subtitle="Delivery outcomes in selected date range."
                    centerValue={`${kpis?.delivery_rate_pct.toFixed(0) ?? 0}%`}
                    centerLabel="Delivered"
                    segments={(overview?.charts.notification_statuses ?? []).map((s) => ({
                      key: s.key,
                      label: s.label,
                      count: s.count,
                      color: STATUS_COLORS[s.key.toUpperCase()] ?? "#64748b",
                    }))}
                  />
                </div>
              </>
            )}
          </div>
        )}

        {/* TAB 2: USERS & LOGINS */}
        {activeTab === "users" && (
          <div className="space-y-4">
            <div className="card-clean rounded-xl bg-white p-3.5 space-y-3 text-xs">
              <div className="flex flex-wrap items-center gap-1.5">
                {[
                  { id: "ALL", label: "All Users" },
                  { id: "LIVE_NOW", label: "Live Now" },
                  { id: "LOGGED_IN_TODAY", label: "Logged In Today" },
                  { id: "NOT_LOGGED_IN_TODAY", label: "Not Today" },
                  { id: "ACTIVE_7D", label: "Active 7d" },
                  { id: "DORMANT_7D", label: "Dormant 7d+" },
                  { id: "NEVER_SEEN", label: "Never Seen" },
                  { id: "APP_INSTALLED", label: "App Installed" },
                  { id: "INACTIVE", label: "Inactive" },
                ].map((f) => (
                  <button
                    key={f.id}
                    type="button"
                    onClick={() => setLoginFilter(f.id)}
                    className={`px-3 min-h-[36px] rounded-lg border font-semibold btn-tactile ${
                      loginFilter === f.id
                        ? "bg-[#010440] text-white border-[#010440]"
                        : "bg-[#F6F8FA] text-[#010440] border-slate-200 hover:border-[#3B4FBF]/60"
                    }`}
                  >
                    {f.label}
                  </button>
                ))}
              </div>

              <div className="flex flex-col sm:flex-row sm:items-center gap-2.5">
                <div className="relative flex-1">
                  <Search className="w-3.5 h-3.5 text-[#4B71BF] absolute left-3 top-3" aria-hidden="true" />
                  <input
                    type="text"
                    value={userSearch}
                    onChange={(e) => setUserSearch(e.target.value)}
                    placeholder="Search name, faculty code, email, phone, wing, role, or device..."
                    className="w-full pl-8 pr-3 min-h-[38px] border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-[#F6F8FA] focus:bg-white focus:outline-none"
                  />
                </div>

                <label className="inline-flex items-center gap-1.5 font-semibold text-slate-700 shrink-0">
                  <span>Push</span>
                  <select
                    value={pushFilter}
                    onChange={(e) => setPushFilter(e.target.value)}
                    className="px-2.5 min-h-[38px] rounded-lg border border-slate-200 bg-[#F6F8FA] focus:bg-white focus:border-[#3B4FBF] font-semibold text-[#010440]"
                  >
                    <option value="ALL">All</option>
                    <option value="PUSH_ON">Push ON</option>
                    <option value="PUSH_OFF">Push OFF</option>
                    <option value="FCM_APP">FCM App</option>
                    <option value="WEB_ONLY">Web Push Only</option>
                  </select>
                </label>

                <span className="text-[11px] font-semibold text-slate-600 tabular-nums whitespace-nowrap">
                  {usersData?.total_matching ?? 0} matching
                </span>
              </div>
            </div>

            <div className="card-clean rounded-xl overflow-hidden bg-white">
              <div className="overflow-x-auto ocs-scroll">
                <table className="w-full min-w-[1040px] text-xs text-left tabular-nums">
                  <thead className="bg-[#010440] text-white text-[11px] font-medium">
                    <tr>
                      <th scope="col" className="px-3 py-2.5 whitespace-nowrap">User &amp; Contact</th>
                      <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Wing &amp; Role</th>
                      <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Status</th>
                      <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Last Seen / Login</th>
                      <th scope="col" className="px-3 py-2.5 whitespace-nowrap text-right">Logins</th>
                      <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Device / App</th>
                      <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Push</th>
                      <th scope="col" className="px-3 py-2.5 whitespace-nowrap text-right">Notifs</th>
                      <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Security</th>
                      <th scope="col" className="px-3 py-2.5 whitespace-nowrap text-right">Inspect</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-[#CCD3D9]/60">
                    {usersBusy && !usersData ? (
                      <tr>
                        <td colSpan={10} className="px-4 py-10 text-center text-slate-600">
                          Loading user activity roster...
                        </td>
                      </tr>
                    ) : (usersData?.users ?? []).length === 0 ? (
                      <tr>
                        <td colSpan={10} className="px-4 py-10 text-center text-slate-600">
                          No users match the selected filters.
                        </td>
                      </tr>
                    ) : (
                      (usersData?.users ?? []).map((u) => {
                        const badge = loginStatusBadge(u.login_status);
                        return (
                          <tr
                            key={u.id}
                            className="hover:bg-[#F6F8FA] cursor-pointer"
                            onClick={() => void openUserDetail(u.id, u.name)}
                          >
                            <td className="px-3 py-2.5">
                              <div className="max-w-[220px]">
                                <div className="font-bold text-[#010440] truncate">
                                  {u.name}
                                  {u.faculty_code ? (
                                    <span className="ml-1.5 font-mono text-[10px] font-semibold text-[#3B4FBF]">
                                      {u.faculty_code}
                                    </span>
                                  ) : null}
                                </div>
                                <div className="text-[10px] text-slate-600 truncate">
                                  {[u.phone, u.email].filter(Boolean).join(" · ") || "—"}
                                </div>
                              </div>
                            </td>
                            <td className="px-3 py-2.5 whitespace-nowrap">
                              <div className="font-semibold text-[#010440]">{u.campus_code}</div>
                              <div className="text-[10px] text-slate-600">{u.role_label}</div>
                            </td>
                            <td className="px-3 py-2.5 whitespace-nowrap">
                              <span
                                className={`px-2 py-0.5 rounded-lg border text-[10px] font-bold ${badge.cls}`}
                              >
                                {badge.label}
                              </span>
                              {(u.active_sessions_count > 0 || u.active_tokens_count > 0) && (
                                <div className="text-[10px] text-slate-600 mt-0.5">
                                  {u.active_sessions_count}s · {u.active_tokens_count}t
                                </div>
                              )}
                            </td>
                            <td className="px-3 py-2.5 whitespace-nowrap">
                              <div className="font-medium text-[#010440]">
                                {u.last_seen_at_ist || "Never"}
                              </div>
                              {u.last_login_at_ist && (
                                <div className="text-[10px] text-slate-600">
                                  Login: {u.last_login_at_ist}
                                </div>
                              )}
                            </td>
                            <td className="px-3 py-2.5 text-right whitespace-nowrap">
                              <div className="font-bold text-[#010440]">{u.logins_in_range}</div>
                              <div className="text-[10px] text-slate-600">
                                {u.login_days_in_range}d
                              </div>
                            </td>
                            <td className="px-3 py-2.5 whitespace-nowrap">
                              <div className="inline-flex items-center gap-1.5">
                                <DeviceIcon type={u.primary_device_type} />
                                <span className="font-medium text-[#010440]">
                                  {u.primary_device_label}
                                </span>
                              </div>
                              {u.app_installed && (
                                <div className="text-[10px] font-semibold text-[#495113]">
                                  App Installed
                                </div>
                              )}
                            </td>
                            <td className="px-3 py-2.5 whitespace-nowrap">
                              {u.push_enabled ? (
                                <div>
                                  <span className="px-2 py-0.5 rounded-lg bg-emerald-50 border border-emerald-300 text-emerald-800 text-[10px] font-bold">
                                    ON
                                  </span>
                                  <div className="text-[10px] text-slate-600 mt-0.5">
                                    {u.fcm_devices_count} FCM · {u.web_push_devices_count} Web
                                  </div>
                                </div>
                              ) : (
                                <span className="px-2 py-0.5 rounded-lg bg-rose-50 border border-rose-200 text-rose-800 text-[10px] font-bold">
                                  OFF
                                </span>
                              )}
                            </td>
                            <td className="px-3 py-2.5 text-right whitespace-nowrap">
                              <div className="font-bold text-[#010440]">
                                {u.notifications_received_count}
                              </div>
                              {u.notifications_failed_count > 0 && (
                                <div className="text-[10px] font-bold text-rose-700">
                                  {u.notifications_failed_count} failed
                                </div>
                              )}
                            </td>
                            <td className="px-3 py-2.5 whitespace-nowrap">
                              <div className="flex flex-wrap items-center gap-1 text-[10px] font-semibold">
                                {u.passkeys_count > 0 && (
                                  <span className="inline-flex items-center gap-0.5 px-1.5 py-0.5 rounded bg-indigo-50 border border-indigo-200 text-[#3B4FBF]">
                                    <KeyRound className="w-2.5 h-2.5" aria-hidden="true" />
                                    {u.passkeys_count}
                                  </span>
                                )}
                                {u.two_factor_otp_enabled && (
                                  <span className="px-1.5 py-0.5 rounded bg-emerald-50 border border-emerald-200 text-emerald-800">
                                    2FA
                                  </span>
                                )}
                                {u.must_change_password && (
                                  <span className="px-1.5 py-0.5 rounded bg-amber-50 border border-amber-300 text-amber-800">
                                    Temp Pwd
                                  </span>
                                )}
                                {u.passkeys_count === 0 &&
                                  !u.two_factor_otp_enabled &&
                                  !u.must_change_password && (
                                    <span className="text-slate-600">—</span>
                                  )}
                              </div>
                            </td>
                            <td className="px-3 py-2.5 text-right whitespace-nowrap">
                              <button
                                type="button"
                                onClick={(e) => {
                                  e.stopPropagation();
                                  void openUserDetail(u.id, u.name);
                                }}
                                className="inline-flex items-center gap-1 px-2.5 min-h-[32px] rounded-lg bg-[#3B4FBF] hover:bg-[#010440] text-white border-0 text-[11px] font-semibold btn-tactile"
                              >
                                <Eye className="w-3 h-3" aria-hidden="true" />
                                View
                              </button>
                            </td>
                          </tr>
                        );
                      })
                    )}
                  </tbody>
                </table>
              </div>
            </div>
          </div>
        )}

        {/* TAB 3: NOTIFICATIONS & MESSAGES */}
        {activeTab === "notifications" && (
          <div className="space-y-4">
            {/* Summary KPI Strip */}
            <div className="grid grid-cols-2 md:grid-cols-4 gap-2.5 text-xs tabular-nums">
              {[
                { label: "Total Logged", val: kpis?.notifications_total ?? 0, sub: `${kpis?.notifications_unique_recipients ?? 0} unique users` },
                { label: "Delivered / Logged", val: kpis?.notifications_delivered ?? 0, sub: `${kpis?.delivery_rate_pct.toFixed(1) ?? "0.0"}% delivery rate`, cls: "text-emerald-800" },
                { label: "Failed", val: kpis?.notifications_failed ?? 0, sub: `${kpis?.notifications_queued_or_skipped ?? 0} queued / skipped`, cls: "text-rose-700" },
                { label: "Broadcast Campaigns", val: kpis?.broadcasts_total ?? 0, sub: `${kpis?.broadcast_push_delivered ?? 0}/${kpis?.broadcast_push_attempted ?? 0} push delivered` },
                { label: "Broadcast Recipients", val: kpis?.broadcast_recipients_sum ?? 0, sub: `${kpis?.broadcasts_sent ?? 0} sent campaigns` },
                { label: "Teacher Notices", val: kpis?.teacher_notices_in_range ?? 0, sub: "Formal notices in range" },
                { label: "Staff Notices", val: kpis?.staff_notices_in_range ?? 0, sub: "Staff notices in range" },
                { label: "FCM Engine", val: kpis?.fcm_configured ? "READY" : "OFF", sub: "Mobile push server config", cls: kpis?.fcm_configured ? "text-emerald-700" : "text-amber-700" },
              ].map((card) => (
                <div key={card.label} className="card-clean rounded-xl bg-white p-3.5">
                  <div className="text-[10px] font-bold uppercase text-[#4B71BF]">{card.label}</div>
                  <div className={`text-xl font-bold mt-1 ${card.cls ?? "text-[#010440]"}`}>
                    {typeof card.val === "number" ? card.val.toLocaleString("en-IN") : card.val}
                  </div>
                  <div className="text-[11px] text-slate-600 mt-0.5">{card.sub}</div>
                </div>
              ))}
            </div>

            {/* Notification Charts */}
            <div className="grid grid-cols-1 lg:grid-cols-3 gap-4">
              <DonutRingChart
                title="Status Breakdown"
                subtitle="Exact notification outcomes."
                centerValue={`${kpis?.delivery_rate_pct.toFixed(0) ?? 0}%`}
                centerLabel="Success"
                segments={(overview?.charts.notification_statuses ?? []).map((s) => ({
                  key: s.key,
                  label: s.label,
                  count: s.count,
                  color: STATUS_COLORS[s.key.toUpperCase()] ?? "#64748b",
                }))}
              />

              <DonutRingChart
                title="Channel Breakdown"
                subtitle="Web Push vs WhatsApp delivery logs."
                centerValue={String(kpis?.notifications_total ?? 0)}
                centerLabel="Messages"
                segments={(overview?.charts.notification_channels ?? []).map((c, idx) => ({
                  key: c.key,
                  label: c.label,
                  count: c.count,
                  color: CHANNEL_COLORS[idx % CHANNEL_COLORS.length],
                }))}
              />

              <TrendBarChart
                title="Daily Send Volume"
                subtitle="Delivered vs queued vs failed."
                stacked
                data={(overview?.charts.daily_notification_trend ?? []).map((d) => ({
                  label: d.label,
                  delivered: d.delivered,
                  other: Math.max(0, d.total - d.delivered - d.failed),
                  failed: d.failed,
                }))}
                series={[
                  { key: "delivered", label: "Delivered", color: "#3B4FBF" },
                  { key: "other", label: "Other", color: "#d97706" },
                  { key: "failed", label: "Failed", color: "#e11d48" },
                ]}
              />
            </div>

            {/* Top Recipients & Broadcast Campaigns */}
            <div className="grid grid-cols-1 xl:grid-cols-2 gap-4">
              <section className="card-clean rounded-xl overflow-hidden bg-white">
                <div className="px-4 py-3 border-b border-[#CCD3D9]/60">
                  <h3 className="text-xs sm:text-sm font-bold text-[#010440]">
                    Top Notification Recipients
                  </h3>
                </div>
                <div className="overflow-x-auto ocs-scroll">
                  <table className="w-full min-w-[520px] text-xs text-left tabular-nums">
                    <thead className="bg-[#010440] text-white text-[11px] font-medium">
                      <tr>
                        <th scope="col" className="px-3 py-2">Recipient</th>
                        <th scope="col" className="px-3 py-2">Wing / Role</th>
                        <th scope="col" className="px-3 py-2 text-right">Total</th>
                        <th scope="col" className="px-3 py-2 text-right">Failed</th>
                        <th scope="col" className="px-3 py-2">Last Sent</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-[#CCD3D9]/60">
                      {(overview?.top_recipients ?? []).length === 0 ? (
                        <tr>
                          <td colSpan={5} className="px-3 py-6 text-center text-slate-600">
                            No recipients logged in selected range.
                          </td>
                        </tr>
                      ) : (
                        (overview?.top_recipients ?? []).map((r) => (
                          <tr
                            key={r.id}
                            className="hover:bg-[#F6F8FA] cursor-pointer"
                            onClick={() => void openUserDetail(r.id, r.name)}
                          >
                            <td className="px-3 py-2 font-bold text-[#3B4FBF]">{r.name}</td>
                            <td className="px-3 py-2 text-slate-700">
                              {r.campus_code} · {r.role_label}
                            </td>
                            <td className="px-3 py-2 text-right font-bold">
                              {r.notifications_received_count}
                            </td>
                            <td className="px-3 py-2 text-right font-semibold text-rose-700">
                              {r.notifications_failed_count}
                            </td>
                            <td className="px-3 py-2 text-slate-600 whitespace-nowrap">
                              {r.last_notification_at_ist || "—"}
                            </td>
                          </tr>
                        ))
                      )}
                    </tbody>
                  </table>
                </div>
              </section>

              <section className="card-clean rounded-xl overflow-hidden bg-white">
                <div className="px-4 py-3 border-b border-[#CCD3D9]/60 flex items-center justify-between gap-2">
                  <h3 className="text-xs sm:text-sm font-bold text-[#010440] inline-flex items-center gap-1.5">
                    <Send className="w-3.5 h-3.5 text-[#3B4FBF]" aria-hidden="true" />
                    Broadcast Campaigns
                  </h3>
                  <span className="text-[11px] text-slate-600 tabular-nums">
                    {(overview?.broadcasts ?? []).length} campaign(s)
                  </span>
                </div>
                <div className="overflow-x-auto ocs-scroll">
                  <table className="w-full min-w-[540px] text-xs text-left tabular-nums">
                    <thead className="bg-[#010440] text-white text-[11px] font-medium">
                      <tr>
                        <th scope="col" className="px-3 py-2">Campaign</th>
                        <th scope="col" className="px-3 py-2">Wing / Target</th>
                        <th scope="col" className="px-3 py-2 text-right">Recipients</th>
                        <th scope="col" className="px-3 py-2 text-right">Delivered</th>
                        <th scope="col" className="px-3 py-2">Status</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-[#CCD3D9]/60">
                      {(overview?.broadcasts ?? []).length === 0 ? (
                        <tr>
                          <td colSpan={5} className="px-3 py-6 text-center text-slate-600">
                            No broadcasts recorded in selected range.
                          </td>
                        </tr>
                      ) : (
                        (overview?.broadcasts ?? []).map((b) => (
                          <tr key={b.id} className="hover:bg-[#F6F8FA]">
                            <td className="px-3 py-2">
                              <div className="font-bold text-[#010440] max-w-[200px] truncate">
                                {b.title}
                              </div>
                              <div className="text-[10px] text-slate-600">{b.sent_at_ist}</div>
                            </td>
                            <td className="px-3 py-2 whitespace-nowrap text-slate-700">
                              {b.campus_code} · {b.target_mode}
                            </td>
                            <td className="px-3 py-2 text-right font-semibold">
                              {b.recipients_count}
                            </td>
                            <td className="px-3 py-2 text-right whitespace-nowrap">
                              <span className="font-bold text-emerald-700">
                                {b.push_delivered_count}
                              </span>
                              <span className="text-slate-500"> / {b.push_attempted_count}</span>
                            </td>
                            <td className="px-3 py-2 whitespace-nowrap">
                              <span
                                className={`px-2 py-0.5 rounded-lg border text-[10px] font-bold ${notifStatusBadge(b.status)}`}
                              >
                                {b.status}
                              </span>
                            </td>
                          </tr>
                        ))
                      )}
                    </tbody>
                  </table>
                </div>
              </section>
            </div>

            {/* Filterable Delivery Log Table */}
            <section className="card-clean rounded-xl bg-white overflow-hidden">
              <div className="p-3.5 border-b border-[#CCD3D9]/60 flex flex-col lg:flex-row lg:items-center gap-2.5 text-xs">
                <div className="relative flex-1">
                  <Search className="w-3.5 h-3.5 text-[#4B71BF] absolute left-3 top-3" aria-hidden="true" />
                  <input
                    type="text"
                    value={notifSearch}
                    onChange={(e) => setNotifSearch(e.target.value)}
                    placeholder="Search user, recipient, title, or event type..."
                    className="w-full pl-8 pr-3 min-h-[38px] border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-[#F6F8FA] focus:bg-white focus:outline-none"
                  />
                </div>
                <div className="flex flex-wrap items-center gap-2">
                  <select
                    aria-label="Filter notification channel"
                    value={notifChannel}
                    onChange={(e) => setNotifChannel(e.target.value)}
                    className="px-2.5 min-h-[38px] rounded-lg border border-slate-200 bg-[#F6F8FA] font-semibold"
                  >
                    <option value="ALL">All Channels</option>
                    <option value="WEB_PUSH">WEB_PUSH</option>
                    <option value="WHATSAPP">WHATSAPP</option>
                  </select>
                  <select
                    aria-label="Filter notification status"
                    value={notifStatus}
                    onChange={(e) => setNotifStatus(e.target.value)}
                    className="px-2.5 min-h-[38px] rounded-lg border border-slate-200 bg-[#F6F8FA] font-semibold"
                  >
                    <option value="ALL">All Statuses</option>
                    <option value="SENT">SENT</option>
                    <option value="DELIVERED">DELIVERED</option>
                    <option value="LOGGED">LOGGED</option>
                    <option value="QUEUED">QUEUED</option>
                    <option value="FAILED">FAILED</option>
                    <option value="SKIPPED">SKIPPED</option>
                  </select>
                  <select
                    aria-label="Filter notification event type"
                    value={notifEvent}
                    onChange={(e) => setNotifEvent(e.target.value)}
                    className="px-2.5 min-h-[38px] rounded-lg border border-slate-200 bg-[#F6F8FA] font-semibold max-w-[200px]"
                  >
                    <option value="ALL">All Events</option>
                    {eventOptions.map((ev) => (
                      <option key={ev} value={ev}>
                        {ev}
                      </option>
                    ))}
                  </select>
                  <span className="text-[11px] font-semibold text-slate-600 tabular-nums whitespace-nowrap">
                    {notifsData?.total ?? 0} total
                  </span>
                </div>
              </div>

              <div className="overflow-x-auto ocs-scroll">
                <table className="w-full min-w-[980px] text-xs text-left tabular-nums">
                  <thead className="bg-[#010440] text-white text-[11px] font-medium">
                    <tr>
                      <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Sent At (IST)</th>
                      <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Recipient</th>
                      <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Channel / Event</th>
                      <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Message Title &amp; Preview</th>
                      <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Status</th>
                      <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Error (if any)</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-[#CCD3D9]/60">
                    {notifsBusy && !notifsData ? (
                      <tr>
                        <td colSpan={6} className="px-4 py-10 text-center text-slate-600">
                          Loading notification logs...
                        </td>
                      </tr>
                    ) : (notifsData?.notifications ?? []).length === 0 ? (
                      <tr>
                        <td colSpan={6} className="px-4 py-10 text-center text-slate-600">
                          No notifications found for selected filters.
                        </td>
                      </tr>
                    ) : (
                      (notifsData?.notifications ?? []).map((n) => (
                        <tr key={n.id} className="hover:bg-[#F6F8FA]">
                          <td className="px-3 py-2.5 whitespace-nowrap text-slate-700">
                            {n.sent_at_ist || "—"}
                          </td>
                          <td className="px-3 py-2.5">
                            <div className="max-w-[190px]">
                              <div className="font-bold text-[#010440] truncate">{n.user_name}</div>
                              <div className="text-[10px] text-slate-600 truncate">
                                {n.campus_code} · {n.role}
                              </div>
                            </div>
                          </td>
                          <td className="px-3 py-2.5 whitespace-nowrap">
                            <div className="font-semibold text-[#3B4FBF]">{n.channel}</div>
                            <div className="text-[10px] text-slate-600">{n.event_type}</div>
                          </td>
                          <td className="px-3 py-2.5">
                            <div className="max-w-[300px]">
                              <div className="font-semibold text-[#010440] truncate">{n.title}</div>
                              <div className="text-[10px] text-slate-600 truncate">
                                {n.body_preview}
                              </div>
                            </div>
                          </td>
                          <td className="px-3 py-2.5 whitespace-nowrap">
                            <span
                              className={`px-2 py-0.5 rounded-lg border text-[10px] font-bold ${notifStatusBadge(n.status)}`}
                            >
                              {n.status}
                            </span>
                          </td>
                          <td className="px-3 py-2.5">
                            <div className="max-w-[210px] text-[10px] text-rose-700 truncate">
                              {n.error_message || "—"}
                            </div>
                          </td>
                        </tr>
                      ))
                    )}
                  </tbody>
                </table>
              </div>
            </section>
          </div>
        )}

        {/* TAB 4: PUSH OFF & DEVICES */}
        {activeTab === "devices" && (
          <div className="space-y-4">
            <div className="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-6 gap-2.5 text-xs tabular-nums">
              {[
                { label: "App Installed", val: kpis?.app_installed_users ?? 0, sub: `${kpis?.app_install_pct.toFixed(1) ?? "0.0"}% active` },
                { label: "FCM Only", val: kpis?.fcm_only_users ?? 0, sub: "Native Android/iOS" },
                { label: "Web Push Only", val: kpis?.web_push_only_users ?? 0, sub: "Browser VAPID" },
                { label: "Both FCM + Web", val: kpis?.both_push_users ?? 0, sub: "Multi-device ON" },
                { label: "Push OFF Users", val: kpis?.push_off_users ?? 0, sub: `${kpis?.push_off_pct.toFixed(1) ?? "0.0"}% unreachable`, cls: "text-rose-700" },
                { label: "FCM Server", val: kpis?.fcm_configured ? "READY" : "OFF", sub: "Server credentials", cls: kpis?.fcm_configured ? "text-emerald-700" : "text-amber-700" },
              ].map((c) => (
                <div key={c.label} className="card-clean rounded-xl bg-white p-3.5">
                  <div className="text-[10px] font-bold uppercase text-[#4B71BF]">{c.label}</div>
                  <div className={`text-xl font-bold mt-1 ${c.cls ?? "text-[#010440]"}`}>{c.val}</div>
                  <div className="text-[11px] text-slate-600 mt-0.5">{c.sub}</div>
                </div>
              ))}
            </div>

            <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
              <HorizontalBarChart
                title="Wing-wise Users with Notifications OFF"
                subtitle="Active users without any FCM or Web Push subscription."
                legendPrimary={{ label: "Push OFF", color: "#e11d48" }}
                legendSecondary={{ label: "Push ON", color: "#99A637" }}
                items={wingList.map((w) => ({
                  key: `poff-${w.campus_code}`,
                  label: `${w.campus_code} — ${w.campus_name}`,
                  sublabel: `${w.push_off} OFF of ${w.active_users} active`,
                  primary: w.push_off,
                  secondary: w.push_on,
                  total: w.active_users,
                  primaryLabel: "Push OFF",
                  secondaryLabel: "Push ON",
                }))}
              />

              <HorizontalBarChart
                title="Role-wise Users with Notifications OFF"
                subtitle="Which roles need follow-up to turn alerts ON."
                legendPrimary={{ label: "Push OFF", color: "#e11d48" }}
                legendSecondary={{ label: "Push ON", color: "#99A637" }}
                items={roleList.map((r) => ({
                  key: `rpoff-${r.role}`,
                  label: r.role_label,
                  sublabel: `${r.push_off} OFF of ${r.active_users} active`,
                  primary: r.push_off,
                  secondary: r.push_on,
                  total: r.active_users,
                  primaryLabel: "Push OFF",
                  secondaryLabel: "Push ON",
                }))}
              />
            </div>

            <section className="card-clean rounded-xl bg-white overflow-hidden">
              <div className="p-3.5 border-b border-[#CCD3D9]/60 flex flex-col sm:flex-row sm:items-center justify-between gap-2.5 text-xs">
                <div>
                  <h3 className="text-xs sm:text-sm font-bold text-[#010440]">
                    Exact List: Active Users with Notifications Turned OFF ({filteredPushOffUsers.length})
                  </h3>
                  <p className="text-[11px] text-slate-600 mt-0.5">
                    Click any row to inspect sessions, logins, and recent device history.
                  </p>
                </div>
                <div className="flex flex-wrap items-center gap-2">
                  <div className="relative">
                    <Search className="w-3.5 h-3.5 text-[#4B71BF] absolute left-3 top-3" aria-hidden="true" />
                    <input
                      type="text"
                      value={pushOffSearch}
                      onChange={(e) => setPushOffSearch(e.target.value)}
                      placeholder="Filter Push OFF users..."
                      className="pl-8 pr-3 min-h-[38px] border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-[#F6F8FA] focus:bg-white focus:outline-none w-56"
                    />
                  </div>
                  <button
                    type="button"
                    disabled={exporting !== null}
                    onClick={() => void handleExport("push_off")}
                    className="inline-flex items-center gap-1.5 px-3 min-h-[38px] rounded-lg bg-rose-600 hover:bg-rose-700 text-white border-0 font-semibold btn-tactile disabled:opacity-50"
                  >
                    <Download className="w-3.5 h-3.5" aria-hidden="true" />
                    Export Push-OFF CSV
                  </button>
                </div>
              </div>

              <div className="overflow-x-auto ocs-scroll">
                <table className="w-full min-w-[880px] text-xs text-left tabular-nums">
                  <thead className="bg-[#010440] text-white text-[11px] font-medium">
                    <tr>
                      <th scope="col" className="px-3 py-2.5 whitespace-nowrap">User &amp; Contact</th>
                      <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Wing &amp; Role</th>
                      <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Login Status</th>
                      <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Last Seen (IST)</th>
                      <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Device / App</th>
                      <th scope="col" className="px-3 py-2.5 whitespace-nowrap text-right">Notifs Missed/Sent</th>
                      <th scope="col" className="px-3 py-2.5 whitespace-nowrap text-right">Inspect</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-[#CCD3D9]/60">
                    {filteredPushOffUsers.length === 0 ? (
                      <tr>
                        <td colSpan={7} className="px-4 py-10 text-center text-emerald-700 font-semibold">
                          All active users in this filter have notifications enabled.
                        </td>
                      </tr>
                    ) : (
                      filteredPushOffUsers.map((u) => {
                        const badge = loginStatusBadge(u.login_status);
                        return (
                          <tr
                            key={u.id}
                            className="hover:bg-[#F6F8FA] cursor-pointer"
                            onClick={() => void openUserDetail(u.id, u.name)}
                          >
                            <td className="px-3 py-2.5">
                              <div className="font-bold text-[#010440]">
                                {u.name}
                                {u.faculty_code ? (
                                  <span className="ml-1.5 font-mono text-[10px] text-[#3B4FBF]">
                                    {u.faculty_code}
                                  </span>
                                ) : null}
                              </div>
                              <div className="text-[10px] text-slate-600">
                                {[u.phone, u.email].filter(Boolean).join(" · ") || "—"}
                              </div>
                            </td>
                            <td className="px-3 py-2.5 whitespace-nowrap">
                              <div className="font-semibold text-[#010440]">{u.campus_code}</div>
                              <div className="text-[10px] text-slate-600">{u.role_label}</div>
                            </td>
                            <td className="px-3 py-2.5 whitespace-nowrap">
                              <span className={`px-2 py-0.5 rounded-lg border text-[10px] font-bold ${badge.cls}`}>
                                {badge.label}
                              </span>
                            </td>
                            <td className="px-3 py-2.5 whitespace-nowrap text-slate-700">
                              {u.last_seen_at_ist || "Never"}
                            </td>
                            <td className="px-3 py-2.5 whitespace-nowrap">
                              <span className="inline-flex items-center gap-1.5">
                                <DeviceIcon type={u.primary_device_type} />
                                {u.primary_device_label}
                              </span>
                            </td>
                            <td className="px-3 py-2.5 text-right whitespace-nowrap">
                              <span className="font-semibold">{u.notifications_received_count}</span>
                              {u.notifications_failed_count > 0 && (
                                <span className="text-rose-700 font-bold ml-1">
                                  ({u.notifications_failed_count} fail)
                                </span>
                              )}
                            </td>
                            <td className="px-3 py-2.5 text-right whitespace-nowrap">
                              <button
                                type="button"
                                onClick={(e) => {
                                  e.stopPropagation();
                                  void openUserDetail(u.id, u.name);
                                }}
                                className="inline-flex items-center gap-1 px-2.5 min-h-[32px] rounded-lg bg-[#3B4FBF] hover:bg-[#010440] text-white border-0 text-[11px] font-semibold btn-tactile"
                              >
                                <Eye className="w-3 h-3" aria-hidden="true" />
                                View
                              </button>
                            </td>
                          </tr>
                        );
                      })
                    )}
                  </tbody>
                </table>
              </div>
            </section>
          </div>
        )}

        {/* TAB 5: SUPPORT TICKETS (100% Preserved Existing Workspace) */}
        {activeTab === "tickets" && (
          <div className="space-y-4">
            {/* KPI Cards */}
            <div className="grid grid-cols-2 sm:grid-cols-5 gap-2.5 text-xs tabular-nums">
              {[
                { id: "ALL", label: "Total Tickets", val: counts.ALL },
                { id: "OPEN", label: "Open Bugs", val: counts.OPEN },
                { id: "IN_PROGRESS", label: "In Progress", val: counts.IN_PROGRESS },
                { id: "RESOLVED", label: "Resolved", val: counts.RESOLVED },
                { id: "CLOSED", label: "Closed", val: counts.CLOSED },
              ].map((c) => (
                <button
                  key={c.id}
                  type="button"
                  onClick={() => setStatusFilter(c.id)}
                  className={`card-clean rounded-xl p-3 text-left border hover:border-[#3B4FBF]/45 btn-tactile ${
                    statusFilter === c.id
                      ? "bg-[#3B4FBF]/[0.10] text-[#010440] border-[#3B4FBF]/35"
                      : "bg-white"
                  }`}
                >
                  <div
                    className={`text-[10px] font-bold uppercase ${
                      statusFilter === c.id ? "text-[#495113]" : "text-[#4B71BF]"
                    }`}
                  >
                    {c.label}
                  </div>
                  <div className="text-xl font-bold mt-1">{c.val}</div>
                </button>
              ))}
            </div>

            {/* Search & Type Filter */}
            <div className="card-clean rounded-xl p-3.5 bg-white flex flex-col sm:flex-row sm:items-center justify-between gap-2.5 text-xs">
              <div className="relative flex-1">
                <Search className="w-3.5 h-3.5 text-[#4B71BF] absolute left-3 top-3" aria-hidden="true" />
                <input
                  type="text"
                  value={ticketSearch}
                  onChange={(e) => setTicketSearch(e.target.value)}
                  placeholder="Search ticket code, reporter, page URL, or issue..."
                  className="w-full pl-8 pr-3 min-h-[38px] border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-[#F6F8FA] focus:bg-white focus:outline-none"
                />
              </div>

              <div className="flex flex-wrap items-center gap-1.5">
                {[
                  { id: "ALL", label: "All Sources" },
                  { id: "RUNTIME_BUG", label: "Runtime Bugs" },
                  { id: "PROFILE_ENQUIRY", label: "Profile Enquiries" },
                ].map((s) => (
                  <button
                    key={s.id}
                    type="button"
                    onClick={() => setSourceFilter(s.id)}
                    className={`px-3 min-h-[36px] rounded-lg border font-semibold btn-tactile ${
                      sourceFilter === s.id
                        ? "bg-[#3B4FBF] !text-white border-[#3B4FBF]"
                        : "bg-[#F6F8FA] text-[#010440] border-slate-200 hover:border-[#3B4FBF]/45"
                    }`}
                  >
                    {s.label}
                  </button>
                ))}

                <button
                  type="button"
                  onClick={() => void loadTickets()}
                  className="inline-flex items-center gap-1 px-3 min-h-[36px] rounded-lg border border-slate-200 hover:border-[#3B4FBF]/45 bg-white font-semibold btn-tactile"
                >
                  <RefreshCw className={`w-3.5 h-3.5 ${ticketsBusy ? "animate-spin" : ""}`} aria-hidden="true" />
                  Refresh
                </button>
              </div>
            </div>

            {/* Tickets Table */}
            <div className="card-clean rounded-xl overflow-hidden bg-white">
              <div className="overflow-x-auto ocs-scroll">
                <table className="w-full min-w-[900px] text-xs text-left tabular-nums">
                  <thead className="bg-[#010440] text-white text-[11px] font-medium">
                    <tr>
                      <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Ticket &amp; Source</th>
                      <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Reporter &amp; Role</th>
                      <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Issue Summary &amp; Page</th>
                      <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Screenshot</th>
                      <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Status</th>
                      <th scope="col" className="px-3 py-2.5 text-right whitespace-nowrap">Manage</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-[#CCD3D9]/60">
                    {(ticketsData?.tickets || []).length === 0 ? (
                      <tr>
                        <td colSpan={6} className="px-4 py-10 text-center text-slate-600">
                          No tickets recorded for selected filter.
                        </td>
                      </tr>
                    ) : (
                      (ticketsData?.tickets || []).map((t) => (
                        <tr key={t.id} className="hover:bg-[#F6F8FA]">
                          <td className="px-3 py-2.5 whitespace-nowrap">
                            <div className="font-mono font-bold text-[#3B4FBF]">{t.ticket_code}</div>
                            <div className="inline-flex items-center gap-1 text-[10px] text-slate-700 mt-0.5">
                              {t.source_type === "RUNTIME_BUG" ? (
                                <>
                                  <Bug className="w-3 h-3 text-rose-600" aria-hidden="true" /> Runtime Bug
                                </>
                              ) : (
                                <>
                                  <Headset className="w-3 h-3 text-[#495113]" aria-hidden="true" /> Profile Enquiry
                                </>
                              )}
                            </div>
                          </td>
                          <td className="px-3 py-2.5">
                            <div className="max-w-[200px]">
                              <div className="font-bold text-[#010440] truncate">
                                {t.reporter_name || "Guest"}
                              </div>
                              <div className="text-[10px] text-slate-600 truncate">
                                {t.reporter_role || "USER"} · {[t.reporter_phone, t.reporter_email].filter(Boolean).join(" · ") || "—"}
                              </div>
                            </div>
                          </td>
                          <td className="px-3 py-2.5">
                            <div className="max-w-[260px]">
                              <div className="font-semibold text-[#010440] truncate">{t.error_title}</div>
                              <div className="text-[10px] font-mono text-slate-600 truncate">
                                {t.page_url || "/"}
                              </div>
                            </div>
                          </td>
                          <td className="px-3 py-2.5 whitespace-nowrap">
                            {t.has_screenshot ? (
                              <span className="px-2 py-0.5 rounded-lg bg-indigo-50 border border-indigo-200 text-[10px] font-bold text-[#3B4FBF]">
                                Attached
                              </span>
                            ) : (
                              <span className="text-slate-600">None</span>
                            )}
                          </td>
                          <td className="px-3 py-2.5 whitespace-nowrap">
                            <span
                              className={`px-2 py-0.5 rounded-lg border text-[10px] font-bold ${
                                t.status === "RESOLVED" || t.status === "CLOSED"
                                  ? "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                                  : t.status === "IN_PROGRESS"
                                  ? "bg-amber-50 border-amber-300 text-amber-800"
                                  : "bg-rose-50 border-rose-200 text-rose-800"
                              }`}
                            >
                              {t.status}
                            </span>
                          </td>
                          <td className="px-3 py-2.5 text-right whitespace-nowrap">
                            <div className="inline-flex items-center gap-1.5">
                              <button
                                type="button"
                                onClick={() => void inspectTicket(t)}
                                className="inline-flex items-center gap-1 px-2.5 min-h-[32px] rounded-lg bg-[#3B4FBF] hover:bg-[#010440] text-white border-0 text-[11px] font-semibold btn-tactile"
                              >
                                <Eye className="w-3 h-3" aria-hidden="true" />
                                Inspect
                              </button>
                              <button
                                type="button"
                                disabled={deletingId === t.id}
                                onClick={() => setConfirmDeleteTicket(t)}
                                aria-label={`Delete ticket ${t.ticket_code}`}
                                className="p-2 rounded-lg border border-rose-200 hover:border-rose-400 text-rose-700 bg-white btn-tactile disabled:opacity-50"
                                title="Delete Ticket"
                              >
                                <Trash2 className="w-3.5 h-3.5" aria-hidden="true" />
                              </button>
                            </div>
                          </td>
                        </tr>
                      ))
                    )}
                  </tbody>
                </table>
              </div>
            </div>
          </div>
        )}
      </main>

      {/* User Detail Inspection SideDrawer (Zero secrets / push keys / tokens exposed) */}
      <SideDrawer
        open={inspectUserId !== null}
        onClose={() => {
          setInspectUserId(null);
          setUserDetail(null);
        }}
        title={userDetail?.user.name || inspectUserName || "User Telemetry"}
        subtitle={
          userDetail
            ? `${userDetail.user.campus_code} · ${userDetail.user.role_label || userDetail.user.role || ""}`
            : "Loading user session, device & notification history..."
        }
        widthClass="max-w-2xl"
      >
        {userDetailBusy || !userDetail ? (
          <LoadingState label="Loading user telemetry details..." compact />
        ) : (
          <div className="space-y-4 text-xs tabular-nums">
            <section className="card-clean rounded-xl p-4 bg-white grid grid-cols-1 sm:grid-cols-2 gap-3">
              <div>
                <span className="text-[10px] font-bold uppercase text-slate-600 block">Email / Phone</span>
                <div className="font-semibold text-[#010440] break-all">
                  {userDetail.user.email}
                </div>
                <div className="text-slate-600">{userDetail.user.phone || "No phone"}</div>
              </div>
              <div>
                <span className="text-[10px] font-bold uppercase text-slate-600 block">Wing &amp; Status</span>
                <div className="font-semibold text-[#010440]">
                  {userDetail.user.campus_code} — {userDetail.user.campus_name}
                </div>
                <div className="text-slate-600">
                  {userDetail.user.is_active ? "Active" : "Inactive"} · 2FA{" "}
                  {userDetail.user.two_factor_otp_enabled ? "ON" : "OFF"}
                  {userDetail.user.must_change_password ? " · Must Change Password" : ""}
                </div>
              </div>
            </section>

            <section className="card-clean rounded-xl p-4 bg-white space-y-2">
              <h3 className="font-bold text-[#010440]">
                Registered Push Devices ({userDetail.push_devices.length})
              </h3>
              {userDetail.push_devices.length === 0 ? (
                <div className="text-rose-700 font-semibold">
                  Notifications OFF — no FCM or Web Push device registered.
                </div>
              ) : (
                <ul className="space-y-2">
                  {userDetail.push_devices.map((d) => (
                    <li
                      key={d.id}
                      className="p-2.5 rounded-lg bg-[#F6F8FA] border border-slate-200 flex items-center justify-between gap-2"
                    >
                      <div className="inline-flex items-center gap-2 min-w-0">
                        <DeviceIcon type={d.device_type} />
                        <div className="min-w-0">
                          <div className="font-semibold text-[#010440] truncate">
                            {d.device_label} ({d.channel})
                          </div>
                          <div className="text-[10px] text-slate-600">
                            Added: {d.registered_at_ist || "—"}
                          </div>
                        </div>
                      </div>
                      <div className="text-[10px] text-slate-700 whitespace-nowrap">
                        Used: {d.last_used_at_ist || "—"}
                      </div>
                    </li>
                  ))}
                </ul>
              )}
            </section>

            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <section className="card-clean rounded-xl p-3.5 bg-white space-y-2">
                <h3 className="font-bold text-[#010440]">
                  Active Web Sessions ({userDetail.active_sessions.length})
                </h3>
                {userDetail.active_sessions.length === 0 ? (
                  <div className="text-slate-600">No active cookie sessions.</div>
                ) : (
                  <ul className="space-y-1.5">
                    {userDetail.active_sessions.map((s, idx) => (
                      <li
                        key={idx}
                        className="p-2 rounded-lg bg-[#F6F8FA] border border-slate-200"
                      >
                        <div className="flex items-center justify-between gap-2">
                          <span className="font-semibold text-[#010440] truncate">
                            {s.device_label}
                          </span>
                          {s.live_now && (
                            <span className="px-1.5 py-0.5 rounded bg-emerald-50 border border-emerald-300 text-emerald-800 text-[10px] font-bold">
                              LIVE
                            </span>
                          )}
                        </div>
                        <div className="text-[10px] text-slate-600">
                          {s.ip_address || "—"} · {s.last_activity_ist}
                        </div>
                      </li>
                    ))}
                  </ul>
                )}
              </section>

              <section className="card-clean rounded-xl p-3.5 bg-white space-y-2">
                <h3 className="font-bold text-[#010440]">
                  Active API Tokens ({userDetail.active_tokens.length})
                </h3>
                {userDetail.active_tokens.length === 0 ? (
                  <div className="text-slate-600">No active bearer tokens.</div>
                ) : (
                  <ul className="space-y-1.5">
                    {userDetail.active_tokens.map((t) => (
                      <li
                        key={t.id}
                        className="p-2 rounded-lg bg-[#F6F8FA] border border-slate-200"
                      >
                        <div className="flex items-center justify-between gap-2">
                          <span className="font-semibold text-[#010440] truncate">
                            {t.device_name}
                          </span>
                          {t.live_now && (
                            <span className="px-1.5 py-0.5 rounded bg-emerald-50 border border-emerald-300 text-emerald-800 text-[10px] font-bold">
                              LIVE
                            </span>
                          )}
                        </div>
                        <div className="text-[10px] text-slate-600">
                          Used: {t.last_used_at_ist || "—"}
                        </div>
                      </li>
                    ))}
                  </ul>
                )}
              </section>
            </div>

            <section className="card-clean rounded-xl p-4 bg-white space-y-2">
              <h3 className="font-bold text-[#010440]">
                Recent Login History ({userDetail.login_history.length})
              </h3>
              {userDetail.login_history.length === 0 ? (
                <div className="text-slate-600">No login events recorded yet for this user.</div>
              ) : (
                <div className="overflow-x-auto ocs-scroll">
                  <table className="w-full min-w-[460px] text-[11px] text-left">
                    <thead className="bg-[#F6F8FA] text-[#010440] border-b border-slate-200">
                      <tr>
                        <th scope="col" className="px-2 py-1.5">Time (IST)</th>
                        <th scope="col" className="px-2 py-1.5">Device</th>
                        <th scope="col" className="px-2 py-1.5">Mode</th>
                        <th scope="col" className="px-2 py-1.5">IP</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                      {userDetail.login_history.map((ev) => (
                        <tr key={ev.id}>
                          <td className="px-2 py-1.5 whitespace-nowrap">{ev.logged_in_at_ist}</td>
                          <td className="px-2 py-1.5">{ev.device_label}</td>
                          <td className="px-2 py-1.5 uppercase text-slate-600">{ev.auth_mode}</td>
                          <td className="px-2 py-1.5 font-mono text-slate-600">
                            {ev.ip_address || "—"}
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </section>

            <section className="card-clean rounded-xl p-4 bg-white space-y-2">
              <h3 className="font-bold text-[#010440]">
                Recent Notifications ({userDetail.recent_notifications.length})
              </h3>
              {userDetail.recent_notifications.length === 0 ? (
                <div className="text-slate-600">No notifications sent to this user.</div>
              ) : (
                <ul className="space-y-2">
                  {userDetail.recent_notifications.map((n) => (
                    <li
                      key={n.id}
                      className="p-2.5 rounded-lg bg-[#F6F8FA] border border-slate-200 space-y-1"
                    >
                      <div className="flex flex-wrap items-center justify-between gap-2">
                        <span className="font-bold text-[#010440]">{n.title}</span>
                        <span
                          className={`px-2 py-0.5 rounded border text-[10px] font-bold ${notifStatusBadge(n.status)}`}
                        >
                          {n.status}
                        </span>
                      </div>
                      <div className="text-[10px] text-slate-600">
                        {n.channel} · {n.event_type} · {n.sent_at_ist || "—"}
                      </div>
                      {n.body && <div className="text-[11px] text-slate-700">{n.body}</div>}
                      {n.error_message && (
                        <div className="text-[10px] font-semibold text-rose-700">
                          Error: {n.error_message}
                        </div>
                      )}
                    </li>
                  ))}
                </ul>
              )}
            </section>
          </div>
        )}
      </SideDrawer>

      {/* Support Ticket Inspect Drawer (Preserved intact) */}
      <SideDrawer
        open={Boolean(selectedTicket)}
        onClose={() => setSelectedTicket(null)}
        title={
          selectedTicket
            ? `${selectedTicket.ticket_code} — ${selectedTicket.error_title}`
            : "Ticket Details"
        }
        subtitle={
          selectedTicket
            ? `${selectedTicket.reporter_name || "Guest"} · ${selectedTicket.page_url || "/"}`
            : undefined
        }
        widthClass="max-w-2xl"
      >
        {selectedTicket && (
          <div className="space-y-4 text-xs">
            <div className="card-clean rounded-xl p-3.5 bg-white space-y-2">
              <div className="grid grid-cols-2 gap-2">
                <div>
                  <span className="text-[10px] uppercase text-slate-600 block">Reporter</span>
                  <strong>{selectedTicket.reporter_name || "Guest"}</strong> (
                  {selectedTicket.reporter_role})
                </div>
                <div>
                  <span className="text-[10px] uppercase text-slate-600 block">Phone / Email</span>
                  <strong>
                    {[selectedTicket.reporter_phone, selectedTicket.reporter_email]
                      .filter(Boolean)
                      .join(" · ") || "—"}
                  </strong>
                </div>
              </div>
              {selectedTicket.technical_context &&
                Object.keys(selectedTicket.technical_context).length > 0 && (
                  <div className="p-2.5 rounded-lg bg-[#F6F8FA] border border-slate-200 font-mono text-[11px] space-y-0.5">
                    <div className="text-[10px] font-bold uppercase text-[#4B71BF] font-sans mb-1">
                      Technical Context
                    </div>
                    {Object.entries(selectedTicket.technical_context).map(([k, v]) => (
                      <div key={k} className="break-all">
                        <span className="text-slate-600">{k}:</span> {String(v)}
                      </div>
                    ))}
                  </div>
                )}
              {selectedTicket.user_message && (
                <div className="p-2.5 rounded-lg bg-[#F6F8FA] border border-slate-200">
                  <div className="text-[10px] font-bold uppercase text-[#4B71BF] mb-1">
                    User Description
                  </div>
                  <div className="whitespace-pre-wrap">{selectedTicket.user_message}</div>
                </div>
              )}
              {selectedTicket.error_details && (
                <div className="p-2.5 rounded-lg bg-rose-50/60 border border-rose-200 font-mono text-[11px] max-h-40 overflow-y-auto ocs-scroll whitespace-pre-wrap">
                  {selectedTicket.error_details}
                </div>
              )}
            </div>

            {selectedTicket.has_screenshot && (
              <div className="card-clean rounded-xl p-3.5 bg-white space-y-2">
                <div className="font-bold text-[#010440]">Submitted Screenshot</div>
                {screenshotLoading ? (
                  <LoadingState label="Loading screenshot..." compact />
                ) : screenshotUrl ? (
                  /* eslint-disable-next-line @next/next/no-img-element */
                  <img
                    src={screenshotUrl}
                    alt={`Screenshot for ${selectedTicket.ticket_code}`}
                    className="w-full max-h-[380px] object-contain rounded-lg border border-slate-200 bg-[#F6F8FA]"
                  />
                ) : (
                  <div className="text-slate-600">Screenshot preview unavailable.</div>
                )}
              </div>
            )}

            <form
              onSubmit={handleSaveTicket}
              className="card-clean rounded-xl p-3.5 bg-white space-y-3"
            >
              <label className="block space-y-1">
                <span className="font-semibold text-[#010440] block">Resolution Status</span>
                <select
                  value={editStatus}
                  onChange={(e) => setEditStatus(e.target.value as SupportTicketRow["status"])}
                  className="w-full px-3 min-h-[38px] border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white font-semibold"
                >
                  <option value="OPEN">OPEN</option>
                  <option value="IN_PROGRESS">IN_PROGRESS</option>
                  <option value="RESOLVED">RESOLVED</option>
                  <option value="CLOSED">CLOSED</option>
                </select>
              </label>

              <label className="block space-y-1">
                <span className="font-semibold text-[#010440] block">Owner Resolution Notes</span>
                <textarea
                  rows={3}
                  value={ownerNotes}
                  onChange={(e) => setOwnerNotes(e.target.value)}
                  placeholder="Private fix notes..."
                  className="w-full px-3 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white"
                />
              </label>

              <button
                type="submit"
                disabled={saving}
                className="inline-flex items-center gap-1.5 px-4 min-h-[38px] rounded-lg bg-[#010440] hover:bg-[#3B4FBF] text-white border-0 font-bold btn-tactile"
              >
                <CheckCircle2 className="w-3.5 h-3.5" aria-hidden="true" />
                {saving ? "Saving..." : "Update Ticket"}
              </button>
            </form>
          </div>
        )}
      </SideDrawer>

      <ConfirmActionModal
        open={Boolean(confirmDeleteTicket)}
        title="Delete Support Ticket?"
        description={
          confirmDeleteTicket
            ? `Permanently delete ticket ${confirmDeleteTicket.ticket_code} (${confirmDeleteTicket.error_title})?`
            : ""
        }
        confirmLabel={deletingId !== null ? "Deleting..." : "Delete Ticket"}
        busy={deletingId !== null}
        tone="danger"
        onCancel={() => setConfirmDeleteTicket(null)}
        onConfirm={() => void handleConfirmDeleteTicket()}
      />
    </div>
  );
}
