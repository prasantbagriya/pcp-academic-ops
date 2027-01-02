"use client";

import Link from "next/link";
import { usePathname, useRouter } from "next/navigation";
import {
  BarChart3,
  Bell,
  BookOpenCheck,
  Building2,
  CalendarDays,
  CheckSquare,
  ChevronLeft,
  ChevronRight,
  ClipboardCheck,
  Command,
  FileText,
  Flag,
  Grid3X3,
  Inbox,
  LogOut,
  Mail,
  Menu,
  PieChart,
  Radio,
  Scale,
  Search,
  Settings,
  Shield,
  ShieldCheck,
  UserCircle,
  Users,
  Volume2,
  VolumeX,
  X,
} from "lucide-react";
import { InfoHint } from "@/components/InfoHint";
import {
  isNotificationSoundMuted,
  playNotificationChime,
  setNotificationSoundMuted,
} from "@/lib/notificationSound";
import {
  apiRequest,
  clearAuthSession,
  IS_STATIC_EXPORT,
  navigateClientHref,
} from "@/lib/api";
import { isCapacitorNativeApp } from "@/lib/nativeBiometric";
import {
  listenForegroundFcmMessages,
  subscribeBrowserAndFcmPush,
  syncGrantedMobilePushSilently,
  unsubscribeBrowserAndFcmPush,
} from "@/lib/firebaseClient";
import { dismissRuntimeBug } from "@/support-desk/bugBus";
import { defaultRouteForUser, userHasPermission } from "@/lib/useAuthGuard";
import { BirthdayWishOverlay } from "@/components/BirthdayWishOverlay";
import { NotificationFeedList } from "@/components/NotificationFeedList";
import { ForcePasswordChangeModal } from "@/components/ForcePasswordChangeModal";
import type { AuthUser, BootstrapData, NotificationLogItem } from "@/lib/types";
import { useCallback, useEffect, useMemo, useRef, useState } from "react";

interface LocalNotifState {
  seenBeforeId: number;
  clearedBeforeId: number;
  dismissedIds: number[];
}

const EMPTY_LOCAL_NOTIF_STATE: LocalNotifState = {
  seenBeforeId: 0,
  clearedBeforeId: 0,
  dismissedIds: [],
};

function readLocalNotifState(userId: number): LocalNotifState {
  if (typeof window === "undefined") return EMPTY_LOCAL_NOTIF_STATE;
  try {
    const raw = window.localStorage.getItem(`pcp_notif_state_v1_${userId}`);
    if (!raw) return EMPTY_LOCAL_NOTIF_STATE;
    const parsed = JSON.parse(raw) as Partial<LocalNotifState>;
    return {
      seenBeforeId: typeof parsed.seenBeforeId === "number" ? parsed.seenBeforeId : 0,
      clearedBeforeId: typeof parsed.clearedBeforeId === "number" ? parsed.clearedBeforeId : 0,
      dismissedIds: Array.isArray(parsed.dismissedIds)
        ? parsed.dismissedIds.filter((x): x is number => typeof x === "number").slice(-300)
        : [],
    };
  } catch {
    return EMPTY_LOCAL_NOTIF_STATE;
  }
}

function writeLocalNotifState(userId: number, state: LocalNotifState): void {
  if (typeof window === "undefined") return;
  try {
    window.localStorage.setItem(
      `pcp_notif_state_v1_${userId}`,
      JSON.stringify({
        seenBeforeId: state.seenBeforeId,
        clearedBeforeId: state.clearedBeforeId,
        dismissedIds: state.dismissedIds.slice(-300),
      })
    );
  } catch {
    // ignore storage quota errors
  }
}

interface NavItem {
  href: string;
  label: string;
  mobileLabel: string;
  showOnMobileBar?: boolean;
  group:
    | "Planning"
    | "Live Operations"
    | "Governance & Workflows"
    | "Reports & Analytics"
    | "Account & Admin";
  icon: React.ReactNode;
  permissions?: string[];
  superAdminOnly?: boolean;
}

const NAV_ITEMS: NavItem[] = [
  {
    href: "/ocs",
    label: "Timetable Grid",
    mobileLabel: "Timetable",
    group: "Planning",
    icon: <Grid3X3 className="w-4 h-4 shrink-0" strokeWidth={1.6} />,
    permissions: ["ocs_scheduler"],
  },
  {
    href: "/live",
    label: "Live Classes",
    mobileLabel: "Live",
    showOnMobileBar: true,
    group: "Live Operations",
    icon: <Radio className="w-4 h-4 shrink-0" strokeWidth={1.6} />,
    permissions: [
      "ocs_scheduler",
      "floor_manager",
      "building_incharge",
      "faculty_dpr",
      "reports_all_faculty",
    ],
  },
  {
    href: "/faculty",
    label: "Teacher Daily Record",
    mobileLabel: "Teachers",
    showOnMobileBar: false,
    group: "Planning",
    icon: <Users className="w-4 h-4 shrink-0" strokeWidth={1.6} />,
    permissions: ["faculty_dpr"],
  },
  {
    href: "/floor",
    label: "Floor Queue",
    mobileLabel: "Floor",
    group: "Live Operations",
    icon: <CheckSquare className="w-4 h-4 shrink-0" strokeWidth={1.6} />,
    permissions: ["building_incharge", "floor_manager"],
  },
  {
    href: "/teacher",
    label: "Faculty Home",
    mobileLabel: "Home",
    group: "Live Operations",
    icon: <CalendarDays className="w-4 h-4 shrink-0" strokeWidth={1.6} />,
    permissions: ["teacher_portal"],
  },
  {
    href: "/my-plan",
    label: "My Lecture Plan",
    mobileLabel: "My Plan",
    showOnMobileBar: true,
    group: "Live Operations",
    icon: <BookOpenCheck className="w-4 h-4 shrink-0" strokeWidth={1.6} />,
    permissions: ["teacher_portal"],
  },
  {
    href: "/resolutions",
    label: "Resolutions",
    mobileLabel: "Resolv",
    group: "Governance & Workflows",
    icon: <Flag className="w-4 h-4 shrink-0" strokeWidth={1.6} />,
    permissions: ["resolutions_self", "resolutions_approval"],
  },
  {
    href: "/notices",
    label: "Notices & PDF",
    mobileLabel: "Notices",
    group: "Governance & Workflows",
    icon: <FileText className="w-4 h-4 shrink-0" strokeWidth={1.6} />,
    permissions: [
      "notices_self",
      "notices_dispatch",
      "resolutions_approval",
      "floor_manager",
      "building_incharge",
      "ocs_scheduler",
    ],
  },
  {
    href: "/qa",
    label: "Q & A Paper Desk",
    mobileLabel: "Q & A",
    showOnMobileBar: true,
    group: "Governance & Workflows",
    icon: <ClipboardCheck className="w-4 h-4 shrink-0" strokeWidth={1.6} />,
    permissions: ["qa_paper_manager"],
  },
  {
    href: "/mail",
    label: "Domain Inbox",
    mobileLabel: "Mail",
    showOnMobileBar: false,
    group: "Governance & Workflows",
    icon: <Inbox className="w-4 h-4 shrink-0" strokeWidth={1.6} />,
    permissions: ["mail_inbox"],
  },
  {
    href: "/broadcasts",
    label: "Announcements",
    mobileLabel: "Alerts",
    showOnMobileBar: false,
    group: "Governance & Workflows",
    icon: <Bell className="w-4 h-4 shrink-0" strokeWidth={1.6} />,
    permissions: ["notices_dispatch"],
  },
  {
    href: "/calendar",
    label: "Academic Calendar",
    mobileLabel: "Cal",
    showOnMobileBar: false,
    group: "Governance & Workflows",
    icon: <CalendarDays className="w-4 h-4 shrink-0" strokeWidth={1.6} />,
    permissions: [
      "ocs_scheduler",
      "faculty_dpr",
      "reports_all_faculty",
      "user_access_management",
      "teacher_portal",
      "floor_manager",
      "building_incharge",
      "ca_payroll_approval",
    ],
  },
  {
    href: "/governance",
    label: "Lecture Plans & Faults",
    mobileLabel: "Plans",
    showOnMobileBar: false,
    group: "Governance & Workflows",
    icon: <Scale className="w-4 h-4 shrink-0" strokeWidth={1.6} />,
    permissions: [
      "ocs_scheduler",
      "building_incharge",
      "resolutions_approval",
      "reports_all_faculty",
      "user_access_management",
    ],
  },
  {
    href: "/ca",
    label: "CA / Payroll CL",
    mobileLabel: "CA",
    showOnMobileBar: true,
    group: "Governance & Workflows",
    icon: <FileText className="w-4 h-4 shrink-0" strokeWidth={1.6} />,
    permissions: ["ca_payroll_approval", "reports_all_faculty"],
  },
  {
    href: "/analytics",
    label: "Audit & Imports",
    mobileLabel: "Audit",
    showOnMobileBar: false,
    group: "Governance & Workflows",
    icon: <BarChart3 className="w-4 h-4 shrink-0" strokeWidth={1.6} />,
    permissions: ["audit_alerts"],
  },
  {
    href: "/reports",
    label: "Reports",
    mobileLabel: "Reports",
    group: "Reports & Analytics",
    icon: <PieChart className="w-4 h-4 shrink-0" strokeWidth={1.6} />,
    permissions: ["building_incharge", "reports_self", "reports_all_faculty", "floor_manager"],
  },
  {
    href: "/users",
    label: "Users & Access",
    mobileLabel: "Users",
    group: "Account & Admin",
    icon: <Shield className="w-4 h-4 shrink-0" strokeWidth={1.6} />,
    permissions: ["user_access_management"],
  },
  {
    href: "/mail-admin",
    label: "Email Accounts",
    mobileLabel: "Email",
    showOnMobileBar: false,
    group: "Account & Admin",
    icon: <Mail className="w-4 h-4 shrink-0" strokeWidth={1.6} />,
    permissions: ["mailbox_management"],
  },
  {
    href: "/setup",
    label: "Wings & Setup",
    mobileLabel: "Setup",
    showOnMobileBar: false,
    group: "Account & Admin",
    icon: <Building2 className="w-4 h-4 shrink-0" strokeWidth={1.6} />,
    permissions: ["user_access_management"],
  },
  {
    href: "/settings",
    label: "Settings & Policies",
    mobileLabel: "Settings",
    showOnMobileBar: false,
    group: "Account & Admin",
    icon: <Settings className="w-4 h-4 shrink-0" strokeWidth={1.6} />,
    superAdminOnly: true,
  },
];

export function AppShell({
  user,
  title,
  subtitle,
  headerActions,
  children,
}: {
  user: AuthUser;
  title: string;
  subtitle?: string;
  headerActions?: React.ReactNode;
  children: React.ReactNode;
}) {
  const pathname = usePathname();
  const router = useRouter();

  const [collapsed, setCollapsed] = useState(false);
  const [mobileNavOpen, setMobileNavOpen] = useState(false);
  const [notifOpen, setNotifOpen] = useState(false);
  const [notifLogs, setNotifLogs] = useState<NotificationLogItem[]>([]);
  const [notifSeenBeforeId, setNotifSeenBeforeId] = useState(0);
  const [notifClearingAll, setNotifClearingAll] = useState(false);
  const lastNotifFetchAtRef = useRef(0);
  const notifOpenRef = useRef(false);
  useEffect(() => {
    notifOpenRef.current = notifOpen;
  }, [notifOpen]);
  const [notifPubStatus, setNotifPubStatus] = useState<{
    recommended_stage: string;
    auto_stage_reason: string;
    is_evening_window: boolean;
    daily_publish_time?: string;
    unpublished_changes_count: number;
    latest_publication: {
      stage: string;
      slots_count: number;
      notified_teachers_count: number;
      published_by_name: string | null;
      published_at: string | null;
      published_at_ist?: string | null;
    } | null;
  } | null>(null);
  const [notifRecentPubs, setNotifRecentPubs] = useState<
    Array<{
      id: number;
      schedule_date: string;
      stage: string;
      slots_count: number;
      notified_teachers_count: number;
      published_at: string;
      campus?: { code: string } | null;
    }>
  >([]);
  const [notifLoading, setNotifLoading] = useState(false);

  const [pushReady, setPushReady] = useState(false);
  const [pushBusy, setPushBusy] = useState(false);
  const [loggingOut, setLoggingOut] = useState(false);
  const [pushMsg, setPushMsg] = useState<string | null>(null);
  const [soundMuted, setSoundMuted] = useState<boolean>(() => isNotificationSoundMuted());
  const prevUnreadCountRef = useRef<number | null>(null);

  const [cmdOpen, setCmdOpen] = useState(false);
  const [cmdQuery, setCmdQuery] = useState("");
  const [quickMeta, setQuickMeta] = useState<BootstrapData | null>(null);

  const markNotificationsSeen = useCallback(
    async (maxId: number) => {
      if (maxId <= 0) return;
      const local = readLocalNotifState(user.id);
      if (maxId > local.seenBeforeId) {
        writeLocalNotifState(user.id, { ...local, seenBeforeId: maxId });
      }
      setNotifSeenBeforeId((prev) => Math.max(prev, maxId));
      try {
        await apiRequest("/notifications/seen", {
          method: "POST",
          body: JSON.stringify({ up_to_id: maxId }),
        });
      } catch {
        // local state already preserves seen status
      }
    },
    [user.id]
  );

  const loadNotifications = useCallback(
    async (options?: { markSeen?: boolean }) => {
      setNotifLoading(true);
      try {
        const res = await apiRequest<{
          success: boolean;
          data: {
            publication_status?: {
              recommended_stage: string;
              auto_stage_reason: string;
              is_evening_window: boolean;
              unpublished_changes_count: number;
              latest_publication: {
                stage: string;
                slots_count: number;
                notified_teachers_count: number;
                published_by_name: string | null;
                published_at: string | null;
              } | null;
            } | null;
            publications?: Array<{
              id: number;
              schedule_date: string;
              stage: string;
              slots_count: number;
              notified_teachers_count: number;
              published_at: string;
              campus?: { code: string } | null;
            }>;
            notification_logs: NotificationLogItem[];
            seen_before_id?: number;
            cleared_before_id?: number;
          };
        }>("/notifications?exclude_dismissed=1");
        lastNotifFetchAtRef.current = Date.now();

        const local = readLocalNotifState(user.id);
        const mergedCleared = Math.max(local.clearedBeforeId, res.data.cleared_before_id ?? 0);
        let mergedSeen = Math.max(
          local.seenBeforeId,
          res.data.seen_before_id ?? 0,
          mergedCleared
        );
        const dismissedSet = new Set(local.dismissedIds);
        const visibleLogs = (res.data.notification_logs || []).filter(
          (item) => item.id > mergedCleared && !dismissedSet.has(item.id)
        );
        const maxLoadedId = visibleLogs.reduce((mx, item) => Math.max(mx, item.id), 0);

        if ((options?.markSeen || notifOpenRef.current) && maxLoadedId > mergedSeen) {
          mergedSeen = maxLoadedId;
          writeLocalNotifState(user.id, {
            ...local,
            clearedBeforeId: mergedCleared,
            seenBeforeId: mergedSeen,
          });
          void apiRequest("/notifications/seen", {
            method: "POST",
            body: JSON.stringify({ up_to_id: maxLoadedId }),
          }).catch(() => {});
        } else if (
          mergedCleared > local.clearedBeforeId ||
          mergedSeen > local.seenBeforeId
        ) {
          writeLocalNotifState(user.id, {
            ...local,
            clearedBeforeId: mergedCleared,
            seenBeforeId: mergedSeen,
          });
        }

        setNotifPubStatus(res.data.publication_status ?? null);
        setNotifRecentPubs(res.data.publications || []);
        setNotifLogs(visibleLogs);
        setNotifSeenBeforeId(mergedSeen);
      } catch {
        // ignore background notification fetch failure
      } finally {
        setNotifLoading(false);
      }
    },
    [user.id]
  );

  const dismissSingleNotification = useCallback(
    async (notificationId: number) => {
      const local = readLocalNotifState(user.id);
      const nextDismissed = local.dismissedIds.includes(notificationId)
        ? local.dismissedIds
        : [...local.dismissedIds, notificationId];
      writeLocalNotifState(user.id, {
        ...local,
        seenBeforeId: Math.max(local.seenBeforeId, notificationId),
        dismissedIds: nextDismissed,
      });
      setNotifLogs((prev) => prev.filter((item) => item.id !== notificationId));
      setNotifSeenBeforeId((prev) => Math.max(prev, notificationId));

      try {
        await apiRequest("/notifications/dismiss", {
          method: "POST",
          body: JSON.stringify({ notification_id: notificationId }),
        });
      } catch {
        // local state already dismissed this notification
      }
    },
    [user.id]
  );

  const clearAllNotifications = useCallback(async () => {
    if (notifClearingAll) return;
    setNotifClearingAll(true);
    const maxId = notifLogs.reduce((mx, item) => Math.max(mx, item.id), 0);
    const local = readLocalNotifState(user.id);
    const nextCleared = Math.max(local.clearedBeforeId, maxId);
    const nextSeen = Math.max(local.seenBeforeId, nextCleared);
    writeLocalNotifState(user.id, {
      seenBeforeId: nextSeen,
      clearedBeforeId: nextCleared,
      dismissedIds: [],
    });
    setNotifLogs([]);
    setNotifSeenBeforeId(nextSeen);
    try {
      await apiRequest("/notifications/dismiss", {
        method: "POST",
        body: JSON.stringify(maxId > 0 ? { clear_all: true, up_to_id: maxId } : { clear_all: true }),
      });
    } catch {
      // local state already cleared notifications
    } finally {
      setNotifClearingAll(false);
    }
  }, [notifClearingAll, notifLogs, user.id]);

  const unreadNotifCount = useMemo(
    () => notifLogs.filter((item) => item.id > notifSeenBeforeId).length,
    [notifLogs, notifSeenBeforeId]
  );

  useEffect(() => {
    if (prevUnreadCountRef.current !== null && unreadNotifCount > prevUnreadCountRef.current) {
      playNotificationChime();
    }
    if (notifLogs.length > 0 || prevUnreadCountRef.current !== null) {
      prevUnreadCountRef.current = unreadNotifCount;
    }
  }, [unreadNotifCount, notifLogs.length]);

  useEffect(() => {
    if (!pushMsg) return;
    const timer = setTimeout(() => setPushMsg(null), 5000);
    return () => clearTimeout(timer);
  }, [pushMsg]);

  useEffect(() => {
    const isNativeApp = isCapacitorNativeApp();
    if (!isNativeApp && "serviceWorker" in navigator) {
      navigator.serviceWorker.register("/sw.js").catch(() => {});
    }
    Promise.resolve().then(async () => {
      if (isNativeApp) {
        const synced = await syncGrantedMobilePushSilently();
        if (synced) {
          setPushReady(true);
        }
      } else if (typeof Notification !== "undefined" && Notification.permission === "granted") {
        const synced = await syncGrantedMobilePushSilently();
        if (synced) {
          setPushReady(true);
        }
      }
      void loadNotifications();
    });

    const handleSwMsg = (event: MessageEvent) => {
      if ((event.data as { type?: string } | null)?.type === "PCP_PUSH_SUBSCRIPTION_CHANGED") {
        void syncGrantedMobilePushSilently().then((ok) => {
          if (ok) setPushReady(true);
        });
      }
    };
    if (!isNativeApp && "serviceWorker" in navigator) {
      navigator.serviceWorker.addEventListener("message", handleSwMsg);
    }

    const unsub = listenForegroundFcmMessages((msgTitle, reason) => {
      setPushMsg(`${msgTitle}: ${reason}`);
      playNotificationChime();
      void loadNotifications();
    });

    const handleRefreshEvent = () => {
      void loadNotifications();
    };
    const handleVisibilityRefresh = () => {
      if (
        document.visibilityState === "visible" &&
        Date.now() - lastNotifFetchAtRef.current > 30_000
      ) {
        void loadNotifications();
      }
    };

    window.addEventListener("pcp:notifications-refresh", handleRefreshEvent);
    document.addEventListener("visibilitychange", handleVisibilityRefresh);

    return () => {
      unsub();
      if ("serviceWorker" in navigator) {
        navigator.serviceWorker.removeEventListener("message", handleSwMsg);
      }
      window.removeEventListener("pcp:notifications-refresh", handleRefreshEvent);
      document.removeEventListener("visibilitychange", handleVisibilityRefresh);
    };
  }, [loadNotifications]);

  const canQuickJump =
    pathname !== "/faculty" && userHasPermission(user, "faculty_dpr", "ocs_scheduler");

  useEffect(() => {
    function onKeyDown(e: KeyboardEvent) {
      if (canQuickJump && (e.ctrlKey || e.metaKey) && e.key.toLowerCase() === "k") {
        e.preventDefault();
        setCmdOpen((prev) => !prev);
      } else if (e.key === "Escape" && !e.defaultPrevented) {
        if (cmdOpen) {
          setCmdOpen(false);
        } else if (notifOpen) {
          setNotifOpen(false);
        } else if (mobileNavOpen) {
          setMobileNavOpen(false);
        }
      }
    }
    window.addEventListener("keydown", onKeyDown);
    return () => window.removeEventListener("keydown", onKeyDown);
  }, [canQuickJump, cmdOpen, notifOpen, mobileNavOpen]);

  useEffect(() => {
    if (!cmdOpen || quickMeta || !canQuickJump) return;
    apiRequest<{ success: boolean; data: BootstrapData }>("/meta/bootstrap")
      .then((res) => setQuickMeta(res.data))
      .catch(() => {});
  }, [cmdOpen, quickMeta, canQuickJump]);

  const cmdMatches = useMemo(() => {
    if (!quickMeta) return [];
    const q = cmdQuery.trim().toLowerCase();
    const list = quickMeta.faculty;
    if (!q) return list.slice(0, 8);
    return list
      .filter(
        (f) =>
          f.faculty_code.toLowerCase().includes(q) ||
          f.name.toLowerCase().includes(q) ||
          (f.emp_code || "").includes(q)
      )
      .slice(0, 10);
  }, [quickMeta, cmdQuery]);

  async function enableWebPush() {
    if (pushBusy) return;
    setPushBusy(true);
    try {
      const res = await subscribeBrowserAndFcmPush();
      setPushReady(true);
      setPushMsg(res.message);
      void loadNotifications();
    } catch (err) {
      setPushMsg(err instanceof Error ? err.message : "Unable to register push device.");
    } finally {
      setPushBusy(false);
    }
  }

  async function handleLogout() {
    if (loggingOut) return;
    setLoggingOut(true);
    try {
      await Promise.race([
        unsubscribeBrowserAndFcmPush().catch(() => {}),
        new Promise((resolve) => setTimeout(resolve, 1500)),
      ]);
      await apiRequest("/auth/logout", { method: "POST" });
    } catch {
      // ignore offline logout
    } finally {
      dismissRuntimeBug();
      clearAuthSession();
      navigateClientHref("/login", router);
    }
  }

  const visibleNav = NAV_ITEMS.filter((item) => {
    if (item.superAdminOnly) {
      return (
        user.role !== "PLATFORM_OWNER" &&
        Boolean(user.is_super_admin || user.role === "ADMIN_HEAD")
      );
    }
    return !item.permissions || userHasPermission(user, ...item.permissions);
  });
  const groups = Array.from(new Set(visibleNav.map((n) => n.group)));
  const isSuperNav = user.is_super_admin || userHasPermission(user, "user_access_management");
  const mobileBottomItems = visibleNav
    .filter((item) => {
      if (item.showOnMobileBar === false) return false;
      if (isSuperNav && (item.href === "/teacher" || item.href === "/my-plan" || item.href === "/notices")) {
        return false;
      }
      return true;
    })
    .slice(0, 5);

  function renderSidebarContent(isMobileDrawer: boolean) {
    const isSlim = !isMobileDrawer && collapsed;
    const homeHref = defaultRouteForUser(user);

    return (
      <>
        <div className="h-[60px] px-3.5 flex items-center justify-between border-b border-[#CCD3D9]/55 shrink-0 bg-white">
          <Link
            href={homeHref}
            prefetch={!IS_STATIC_EXPORT}
            onClick={(e) => {
              if (isMobileDrawer) setMobileNavOpen(false);
              navigateClientHref(homeHref, router, e);
            }}
            className={`flex items-center gap-2.5 min-w-0 ${isSlim ? "mx-auto" : ""}`}
          >
            <div className="w-8 h-8 rounded-xl bg-[#010440] flex items-center justify-center shrink-0">
              <ShieldCheck className="w-4 h-4 text-[#99A637]" strokeWidth={1.7} />
            </div>
            {!isSlim && (
              <div className="leading-tight min-w-0">
                <div className="text-[13px] font-semibold tracking-[-0.01em] text-[#010440] truncate">
                  PCP Ops
                </div>
                <div className="text-[11px] text-slate-500 truncate">
                  Prince Eduhub
                </div>
              </div>
            )}
          </Link>

          {isMobileDrawer ? (
            <button
              type="button"
              onClick={() => setMobileNavOpen(false)}
              aria-label="Close navigation menu"
              className="w-8 h-8 inline-flex items-center justify-center rounded-lg border-0 text-slate-600 hover:text-[#010440] hover:bg-[#F1F4F7] btn-tactile"
            >
              <X className="w-4 h-4" strokeWidth={1.6} />
            </button>
          ) : (
            !isSlim && (
              <button
                type="button"
                onClick={() => setCollapsed(true)}
                title="Collapse sidebar"
                aria-label="Collapse sidebar"
                className="w-7 h-7 inline-flex items-center justify-center rounded-lg border-0 text-slate-500 hover:text-[#010440] hover:bg-[#F1F4F7] btn-tactile"
              >
                <ChevronLeft className="w-4 h-4" strokeWidth={1.6} />
              </button>
            )
          )}
        </div>

        <div className={`flex-1 min-h-0 overflow-y-auto nav-scroll ${isSlim ? "px-2" : "px-3"} py-3.5 space-y-4 bg-white`}>
          {isSlim && !isMobileDrawer && (
            <div className="flex justify-center pb-1">
              <button
                type="button"
                onClick={() => setCollapsed(false)}
                title="Expand sidebar"
                aria-label="Expand sidebar"
                className="w-9 h-9 inline-flex items-center justify-center rounded-lg border-0 text-slate-500 hover:text-[#010440] hover:bg-[#F1F4F7] btn-tactile"
              >
                <ChevronRight className="w-4 h-4" strokeWidth={1.6} />
              </button>
            </div>
          )}
          {groups.map((grp) => (
            <div key={grp}>
              {!isSlim && (
                <div className="px-2.5 mb-1.5 text-[11px] font-medium tracking-[0.02em] text-slate-500">
                  {grp}
                </div>
              )}
              <div className="space-y-0.5">
                {visibleNav
                  .filter((item) => item.group === grp)
                  .map((item) => {
                    const active = pathname === item.href;
                    return (
                      <Link
                        key={item.href}
                        href={item.href}
                        prefetch={!IS_STATIC_EXPORT}
                        onClick={(e) => {
                          if (isMobileDrawer) setMobileNavOpen(false);
                          navigateClientHref(item.href, router, e);
                        }}
                        title={isSlim ? item.label : undefined}
                        aria-current={active ? "page" : undefined}
                        className={`relative flex items-center ${
                          isSlim ? "justify-center w-10 h-10 mx-auto px-0" : "gap-2.5 px-2.5 min-h-[38px] py-1.5"
                        } rounded-lg text-[13px] border-0 btn-tactile ${
                          active
                            ? "bg-[#3B4FBF]/[0.09] text-[#010440] font-semibold"
                            : "text-slate-700 font-medium hover:text-[#010440] hover:bg-[#F1F4F7]/80"
                        }`}
                      >
                        {active && !isSlim && (
                          <span aria-hidden="true" className="absolute left-0 top-2 bottom-2 w-[3px] rounded-full bg-[#3B4FBF]" />
                        )}
                        <span aria-hidden="true" className={active ? "text-[#3B4FBF]" : "text-slate-500"}>
                          {item.icon}
                        </span>
                        {!isSlim && <span className="truncate">{item.label}</span>}
                      </Link>
                    );
                  })}
              </div>
            </div>
          ))}
        </div>

        <div className="mt-auto p-3 border-t border-[#CCD3D9]/55 bg-white shrink-0">
          {isSlim ? (
            <div className="flex flex-col items-center gap-1.5">
              <Link
                href="/profile"
                prefetch={!IS_STATIC_EXPORT}
                onClick={(e) => navigateClientHref("/profile", router, e)}
                title={`${user.name} (${user.role_label}) — Profile`}
                aria-label="Open Profile & Bio-Data"
                className={`w-10 h-10 inline-flex items-center justify-center rounded-xl border-0 btn-tactile overflow-hidden ${
                  pathname === "/profile"
                    ? "bg-[#3B4FBF]/[0.12] text-[#3B4FBF]"
                    : "bg-[#F6F8FA] hover:bg-[#F1F4F7] text-slate-700"
                }`}
              >
                {user.avatar_url ? (
                  // eslint-disable-next-line @next/next/no-img-element
                  <img src={user.avatar_url} alt={user.name} className="w-7 h-7 rounded-full object-cover" />
                ) : (
                  <UserCircle className="w-4 h-4 shrink-0" strokeWidth={1.6} />
                )}
              </Link>
              <button
                type="button"
                disabled={loggingOut}
                onClick={handleLogout}
                title="Sign Out"
                aria-label="Sign Out"
                className="w-10 h-10 inline-flex items-center justify-center rounded-xl border-0 bg-transparent text-slate-600 hover:text-rose-600 hover:bg-rose-50 btn-tactile disabled:opacity-50"
              >
                <LogOut className="w-4 h-4 shrink-0" strokeWidth={1.6} />
              </button>
            </div>
          ) : (
            <div className="space-y-2">
              <Link
                href="/profile"
                prefetch={!IS_STATIC_EXPORT}
                onClick={(e) => {
                  if (isMobileDrawer) setMobileNavOpen(false);
                  navigateClientHref("/profile", router, e);
                }}
                title="Open Profile & Bio-Data"
                className={`flex items-center gap-2.5 w-full px-2.5 py-2 rounded-xl text-left btn-tactile ${
                  pathname === "/profile"
                    ? "bg-[#3B4FBF]/[0.08] border border-[#3B4FBF]/25"
                    : "bg-[#F6F8FA] border border-[#CCD3D9]/50 hover:bg-[#F1F4F7]"
                }`}
              >
                {user.avatar_url ? (
                  // eslint-disable-next-line @next/next/no-img-element
                  <img
                    src={user.avatar_url}
                    alt={user.name}
                    className="w-8 h-8 rounded-full object-cover shrink-0"
                  />
                ) : (
                  <div className="w-8 h-8 rounded-full bg-[#3B4FBF]/[0.1] text-[#3B4FBF] flex items-center justify-center text-[11px] font-semibold shrink-0">
                    {(user.name || "U").slice(0, 1).toUpperCase()}
                  </div>
                )}
                <div className="min-w-0 flex-1">
                  <div className="text-xs font-semibold text-[#010440] truncate">
                    {user.faculty?.faculty_code ? `${user.faculty.faculty_code} · ` : ""}
                    {user.name}
                  </div>
                  <div className="flex items-center gap-1.5 mt-0.5 min-w-0">
                    <span className="text-[11px] text-slate-600 truncate">
                      {user.role_label}
                    </span>
                    {user.campus && (
                      <span className="px-1.5 py-0.5 rounded-full bg-white text-[#3B4FBF] font-mono text-[10px] font-semibold leading-none shrink-0">
                        {user.campus.code}
                      </span>
                    )}
                  </div>
                </div>
              </Link>

              <button
                type="button"
                disabled={loggingOut}
                onClick={handleLogout}
                title="Sign Out"
                aria-label="Sign Out"
                className="w-full inline-flex items-center justify-center gap-1.5 px-3 py-2 rounded-lg bg-transparent border-0 text-slate-600 hover:text-rose-600 hover:bg-rose-50/70 btn-tactile text-xs font-medium disabled:opacity-50"
              >
                <LogOut className="w-3.5 h-3.5 shrink-0" strokeWidth={1.6} />
                <span>{loggingOut ? "Signing out" : "Sign out"}</span>
              </button>
            </div>
          )}
        </div>
      </>
    );
  }

  return (
    <div className="min-h-screen bg-[var(--surface-canvas)] text-[#010440] overflow-x-clip">
      <a href="#main-content" className="skip-link">
        Skip to main content
      </a>

      {/* Desktop Left Navigation Rail: Quiet Slim Rail */}
      <aside
        aria-label="Primary Navigation"
        className={`hidden lg:flex flex-col bg-white text-[#010440] border-r border-[#CCD3D9]/55 transition-[width] duration-150 ease-[cubic-bezier(0.22,1,0.36,1)] fixed inset-y-0 left-0 h-[100dvh] z-30 ${
          collapsed ? "w-[64px]" : "w-[232px] xl:w-[244px]"
        }`}
      >
        {renderSidebarContent(false)}
      </aside>

      {/* Mobile Left Slide-Over Drawer */}
      <div
        aria-hidden={!mobileNavOpen}
        className={`lg:hidden fixed inset-0 z-50 transition-opacity duration-150 ${
          mobileNavOpen ? "opacity-100 pointer-events-auto" : "opacity-0 pointer-events-none"
        }`}
      >
        <div
          className="absolute inset-0 bg-[#010440]/30 backdrop-blur-[2px]"
          onClick={() => setMobileNavOpen(false)}
        />
        <aside
          aria-label="Mobile Left Navigation"
          className={`relative z-10 h-full w-[268px] max-w-[82vw] bg-white text-[#010440] border-r border-[#CCD3D9]/60 flex flex-col transition-transform duration-150 ease-[cubic-bezier(0.22,1,0.36,1)] ${
            mobileNavOpen ? "translate-x-0" : "-translate-x-full"
          }`}
        >
          {renderSidebarContent(true)}
        </aside>
      </div>

      {/* Main Content Area */}
      <div
        className={`app-main-content min-h-screen flex flex-col min-w-0 pl-0 print:pl-0 lg:transition-[padding] lg:duration-150 lg:ease-[cubic-bezier(0.22,1,0.36,1)] ${
          collapsed ? "lg:pl-[64px]" : "lg:pl-[232px] xl:pl-[244px]"
        }`}
      >
        <header className="sticky top-0 z-20 bg-white/95 backdrop-blur-sm border-b border-[#CCD3D9]/55">
          <div className="w-full px-4 sm:px-6 lg:px-7 min-h-[60px] py-2.5 flex items-center justify-between gap-3">
            <div className="flex items-center gap-3 min-w-0">
              <button
                type="button"
                onClick={() => setMobileNavOpen(true)}
                aria-label="Open navigation menu"
                aria-expanded={mobileNavOpen}
                className="lg:hidden inline-flex items-center justify-center w-10 h-10 rounded-lg border-0 hover:bg-[#F1F4F7] bg-[#F6F8FA] text-[#010440] shrink-0 btn-tactile"
              >
                <Menu className="w-4 h-4" strokeWidth={1.6} />
              </button>

              <div className="min-w-0">
                <h1 className="text-[15px] sm:text-[17px] font-semibold tracking-[-0.015em] text-[#010440] heading-balance line-clamp-2 sm:truncate">
                  {title}
                </h1>
                {subtitle && (
                  <p className="text-xs text-slate-600 truncate hidden md:block text-pretty mt-0.5">{subtitle}</p>
                )}
              </div>
            </div>

            <div className="flex items-center gap-1.5 shrink-0">
              {canQuickJump && (
                <button
                  type="button"
                  onClick={() => setCmdOpen(true)}
                  aria-label="Quick jump faculty"
                  className="inline-flex items-center justify-center gap-2 min-w-[36px] h-9 px-3 rounded-lg bg-[#F6F8FA] hover:bg-[#F1F4F7] border border-[#CCD3D9]/55 text-xs text-slate-600 hover:text-[#010440] btn-tactile"
                >
                  <Search className="w-3.5 h-3.5 text-slate-500" strokeWidth={1.7} />
                  <span className="hidden sm:inline">Search faculty</span>
                  <kbd className="hidden md:inline-flex items-center gap-0.5 px-1.5 py-0.5 text-[10px] font-mono bg-white rounded-md text-slate-500">
                    <Command className="w-2.5 h-2.5" strokeWidth={1.6} />K
                  </kbd>
                </button>
              )}

              <button
                type="button"
                onClick={() => {
                  setNotifOpen(true);
                  const maxId = notifLogs.reduce((mx, item) => Math.max(mx, item.id), 0);
                  if (maxId > notifSeenBeforeId) {
                    void markNotificationsSeen(maxId);
                  }
                  void loadNotifications({ markSeen: true });
                }}
                aria-label="Notifications & Change Audit"
                aria-expanded={notifOpen}
                className="relative inline-flex items-center justify-center gap-1.5 h-9 px-2.5 rounded-lg bg-transparent hover:bg-[#F1F4F7] border-0 text-xs font-medium text-slate-700 hover:text-[#010440] btn-tactile"
              >
                <Bell className="w-4 h-4 text-slate-600" strokeWidth={1.6} />
                {unreadNotifCount > 0 && (
                  <span className="px-1.5 min-w-[18px] h-[18px] inline-flex items-center justify-center rounded-full bg-[#3B4FBF] text-white font-mono text-[10px] font-semibold tabular-nums">
                    {unreadNotifCount}
                  </span>
                )}
              </button>

              <Link
                href="/profile"
                prefetch={!IS_STATIC_EXPORT}
                onClick={(e) => navigateClientHref("/profile", router, e)}
                aria-label="My Profile & Bio-Data"
                title="My Profile & Bio-Data"
                className={`inline-flex items-center justify-center w-9 h-9 rounded-full btn-tactile shrink-0 overflow-hidden ${
                  pathname === "/profile"
                    ? "bg-[#3B4FBF] border-0 text-white"
                    : "bg-[#3B4FBF]/[0.08] border border-[#CCD3D9]/55 text-[#3B4FBF]"
                }`}
              >
                {user.avatar_url ? (
                  // eslint-disable-next-line @next/next/no-img-element
                  <img src={user.avatar_url} alt={user.name} className="w-full h-full object-cover" />
                ) : (
                  <span className="text-xs font-semibold">
                    {(user.name || "U").slice(0, 1).toUpperCase()}
                  </span>
                )}
              </Link>

              {headerActions && (
                <div className="hidden xl:flex items-center gap-2 pl-2 ml-1 border-l border-[#CCD3D9]/55">
                  {headerActions}
                </div>
              )}
            </div>
          </div>

          {headerActions && (
            <div className="xl:hidden border-t border-[#CCD3D9]/45 px-4 sm:px-6 py-2 bg-[#F6F8FA]/80 flex items-center justify-between gap-2">
              {headerActions}
            </div>
          )}

          {pushMsg && (
            <div
              role="status"
              aria-live="polite"
              className="bg-[#99A637]/15 border-t border-[#99A637]/30 text-[#010440] text-xs py-1.5 px-4 font-medium flex items-center justify-center gap-2"
            >
              <span>{pushMsg}</span>
              <button
                type="button"
                aria-label="Dismiss alert banner"
                onClick={() => setPushMsg(null)}
                className="p-1 rounded-md hover:bg-black/5 text-[#010440]"
              >
                <X className="w-3.5 h-3.5" aria-hidden="true" />
              </button>
            </div>
          )}
        </header>

        <main
          id="main-content"
          tabIndex={-1}
          className="flex-1 min-w-0 w-full px-4 sm:px-6 lg:px-7 py-5 sm:py-6 pb-24 lg:pb-8 focus:outline-none"
        >
          {children}
        </main>

        {/* Mobile Bottom Navigation Bar */}
        <nav
          aria-label="Mobile Bottom Navigation"
          className="lg:hidden fixed bottom-0 inset-x-0 z-30 bg-white/95 backdrop-blur-sm border-t border-[#CCD3D9]/60 px-2 py-1.5 flex items-center justify-between gap-1 safe-bottom"
        >
          {mobileBottomItems.map((item) => {
            const active = pathname === item.href;
            return (
              <Link
                key={item.href}
                href={item.href}
                prefetch={!IS_STATIC_EXPORT}
                aria-current={active ? "page" : undefined}
                onClick={(e) => navigateClientHref(item.href, router, e)}
                className={`flex-1 min-w-0 min-h-[44px] flex flex-col items-center justify-center gap-0.5 py-1.5 px-1 rounded-xl border-0 text-[10px] leading-tight btn-tactile ${
                  active
                    ? "bg-[#3B4FBF]/[0.1] text-[#3B4FBF] font-semibold"
                    : "text-slate-600 font-medium hover:bg-[#F1F4F7]"
                }`}
              >
                <span aria-hidden="true">{item.icon}</span>
                <span className="truncate max-w-full">{item.mobileLabel}</span>
              </Link>
            );
          })}
        </nav>
      </div>

      {/* Global Push Notification & Change-Diff Drawer */}
      {notifOpen && (
        <div
          className="fixed inset-0 z-50 bg-[#010440]/30 backdrop-blur-[2px] flex justify-end"
          onClick={() => setNotifOpen(false)}
        >
          <div
            role="dialog"
            aria-modal="true"
            aria-label="Notifications"
            className="bg-white h-full max-w-lg w-full border-l border-[#CCD3D9]/65 shadow-[0_0_40px_rgba(1,4,64,0.08)] flex flex-col"
            onClick={(e) => e.stopPropagation()}
          >
            <div className="px-5 py-4 border-b border-[#CCD3D9]/55 bg-white flex items-center justify-between gap-3">
              <div>
                <h2 className="text-[15px] font-semibold text-[#010440] flex items-center gap-2">
                  <Bell className="w-4 h-4 text-[#3B4FBF]" strokeWidth={1.7} />
                  Notifications
                  <InfoHint
                    title="Notifications"
                    text="Shows recent schedule updates, notices, and alerts with what changed and why."
                  />
                </h2>
              </div>
              <button
                type="button"
                aria-label="Close notifications panel"
                onClick={() => setNotifOpen(false)}
                className="w-8 h-8 inline-flex items-center justify-center rounded-lg border-0 hover:bg-[#F1F4F7] bg-transparent text-slate-600 hover:text-[#010440] btn-tactile"
              >
                <X className="w-4 h-4" />
              </button>
            </div>

            <div className="px-5 py-3 border-b border-[#CCD3D9]/50 bg-[#F6F8FA]/60 flex flex-wrap items-center justify-between gap-2">
              <div className="flex flex-wrap items-center gap-1.5">
                <button
                  type="button"
                  disabled={pushBusy}
                  onClick={enableWebPush}
                  className={`px-3 py-1.5 rounded-lg border-0 text-xs font-semibold btn-tactile disabled:opacity-50 ${
                    pushReady
                      ? "bg-[#99A637]/15 text-[#495113]"
                      : "bg-[#3B4FBF] !text-white hover:bg-[#010440]"
                  }`}
                >
                  {pushBusy ? "Enabling..." : pushReady ? "Push Active" : "Enable Push"}
                </button>
                {pushReady && (
                  <Link
                    href="/profile?tab=security"
                    onClick={() => setNotifOpen(false)}
                    className="px-2.5 py-1.5 rounded-lg bg-white border border-[#CCD3D9]/65 text-xs font-medium text-[#3B4FBF] btn-tactile"
                  >
                    Test in Profile
                  </Link>
                )}
                <button
                  type="button"
                  onClick={() => {
                    const next = !soundMuted;
                    setSoundMuted(next);
                    setNotificationSoundMuted(next);
                    if (!next) playNotificationChime(true);
                  }}
                  title={soundMuted ? "Unmute alert chime" : "Mute alert chime"}
                  className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg bg-white border border-[#CCD3D9]/65 text-xs font-medium text-[#010440] btn-tactile"
                >
                  {soundMuted ? (
                    <VolumeX className="w-3.5 h-3.5 text-slate-500" />
                  ) : (
                    <Volume2 className="w-3.5 h-3.5 text-[#3B4FBF]" />
                  )}
                  <span>{soundMuted ? "Muted" : "Sound"}</span>
                </button>
                <button
                  type="button"
                  onClick={() => {
                    const played = playNotificationChime(true);
                    if (!played) {
                      setPushMsg("Audio playback is blocked by browser until you interact with the page.");
                    }
                  }}
                  className="px-2.5 py-1.5 rounded-lg bg-white border border-[#CCD3D9]/65 text-xs font-medium text-[#010440] btn-tactile"
                >
                  Test Bell
                </button>
              </div>
              {notifLogs.length > 0 && (
                <button
                  type="button"
                  disabled={notifClearingAll}
                  onClick={() => void clearAllNotifications()}
                  className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border-0 bg-transparent hover:bg-rose-50 text-xs font-medium text-slate-600 hover:text-rose-600 btn-tactile disabled:opacity-50"
                >
                  <X className="w-3.5 h-3.5" />
                  {notifClearingAll ? "Clearing..." : `Clear (${notifLogs.length})`}
                </button>
              )}
            </div>

            <div className="flex-1 overflow-y-auto ocs-scroll p-5 bg-[#F6F8FA] space-y-3">
              {notifPubStatus && (
                <div
                  className={`p-4 rounded-xl border-[0.5px] text-xs space-y-1.5 ${
                    notifPubStatus.unpublished_changes_count > 0
                      ? "bg-amber-50/70 border-amber-200 text-amber-950"
                      : "bg-white border-[#CCD3D9]/65 text-[#010440]"
                  }`}
                >
                  <div className="flex items-center justify-between gap-2 font-semibold">
                    <span>Schedule Publish Status</span>
                    {notifPubStatus.daily_publish_time && (
                      <span className="px-2 py-0.5 rounded-full bg-[#3B4FBF]/[0.08] text-[#3B4FBF] font-mono text-[10px]">
                        Cutoff {notifPubStatus.daily_publish_time} IST
                      </span>
                    )}
                  </div>
                  <p className="text-[11px] text-slate-700 text-pretty">{notifPubStatus.auto_stage_reason}</p>
                  {notifPubStatus.unpublished_changes_count > 0 && (
                    <div className="text-[11px] font-semibold text-amber-900">
                      {notifPubStatus.unpublished_changes_count} unpublished schedule change(s) pending.
                    </div>
                  )}
                  {notifPubStatus.latest_publication && (
                    <div className="text-[11px] font-mono text-[#4B71BF] pt-1.5 border-t border-[#CCD3D9]/45">
                      Last Published:{" "}
                      {notifPubStatus.latest_publication.published_at_ist ||
                        notifPubStatus.latest_publication.stage}{" "}
                      ({notifPubStatus.latest_publication.slots_count} slots)
                    </div>
                  )}
                </div>
              )}

              {notifRecentPubs.length > 0 && (
                <div className="bg-white border-[0.5px] border-[#CCD3D9]/65 rounded-xl p-4 space-y-1.5 text-xs">
                  <div className="text-xs font-semibold text-[#010440] mb-1">
                    Recent Publications
                  </div>
                  {notifRecentPubs.slice(0, 5).map((pub) => (
                    <div
                      key={pub.id}
                      className="flex items-center justify-between gap-2 py-1.5 border-b border-[#CCD3D9]/35 last:border-0 text-[11px]"
                    >
                      <span className="font-medium text-[#010440]">
                        {pub.campus?.code || "ALL"} ·{" "}
                        {pub.published_at
                          ? new Date(pub.published_at).toLocaleTimeString("en-IN", {
                              timeZone: "Asia/Kolkata",
                              hour: "2-digit",
                              minute: "2-digit",
                            })
                          : pub.stage}
                      </span>
                      <span className="font-mono text-slate-600 tabular-nums">
                        {pub.schedule_date} ({pub.slots_count} slots · {pub.notified_teachers_count} alerts)
                      </span>
                    </div>
                  ))}
                </div>
              )}

              {notifLoading ? (
                <div className="py-10 text-center text-xs text-slate-600">
                  Loading notifications
                </div>
              ) : (
                <NotificationFeedList
                  items={notifLogs}
                  emptyText="All caught up — no active notifications."
                  onDismiss={(id) => void dismissSingleNotification(id)}
                />
              )}
            </div>
          </div>
        </div>
      )}

      {/* Global Quick Faculty Command Modal */}
      {cmdOpen && (
        <div
          className="fixed inset-0 z-50 bg-[#010440]/30 backdrop-blur-[2px] flex items-start justify-center pt-16 p-4"
          onClick={() => setCmdOpen(false)}
        >
          <div
            role="dialog"
            aria-modal="true"
            aria-label="Quick Jump Faculty"
            className="popover-surface rounded-2xl max-w-lg w-full overflow-hidden"
            onClick={(e) => e.stopPropagation()}
          >
            <div className="px-4 py-3.5 border-b border-[#CCD3D9]/50 flex items-center gap-2.5">
              <Search className="w-4 h-4 text-slate-500" strokeWidth={1.6} />
              <input
                type="text"
                autoFocus
                value={cmdQuery}
                onChange={(e) => setCmdQuery(e.target.value)}
                placeholder="Search faculty code, EMP ID, or name"
                className="flex-1 text-sm bg-transparent border-0 focus:outline-none text-[#010440] placeholder:text-slate-500"
              />
              <button
                type="button"
                aria-label="Close quick jump"
                onClick={() => setCmdOpen(false)}
                className="w-7 h-7 inline-flex items-center justify-center rounded-lg border-0 text-slate-500 hover:bg-[#F1F4F7]"
              >
                <X className="w-4 h-4" />
              </button>
            </div>
            <div className="max-h-72 overflow-y-auto ocs-scroll p-2 space-y-0.5">
              {cmdMatches.map((f) => (
                <button
                  key={f.id}
                  type="button"
                  onClick={() => {
                    setCmdOpen(false);
                    navigateClientHref(
                      `/faculty?code=${encodeURIComponent(f.faculty_code)}`,
                      router
                    );
                  }}
                  className="w-full text-left px-3 py-2.5 rounded-xl border-0 hover:bg-[#F6F8FA] flex items-center justify-between gap-2 text-xs transition-colors"
                >
                  <div className="min-w-0 truncate">
                    <span className="font-mono font-semibold text-[#3B4FBF] mr-2">
                      {f.faculty_code}
                    </span>
                    <span className="font-medium text-[#010440]">{f.name}</span>
                    <span className="text-slate-500 ml-1.5">
                      ({f.subject || "General"})
                    </span>
                  </div>
                  <span className="font-mono text-[10px] px-2 py-0.5 rounded-full bg-[#F1F4F7] text-slate-700 tabular-nums shrink-0">
                    {f.home_campus_code || "NA"} {f.emp_code ? `· ${f.emp_code}` : ""}
                  </span>
                </button>
              ))}
              {cmdMatches.length === 0 && (
                <div className="py-8 text-center text-xs text-slate-600">
                  No matching faculty found.
                </div>
              )}
            </div>
          </div>
        </div>
      )}
      <ForcePasswordChangeModal user={user} />
      <BirthdayWishOverlay user={user} />
    </div>
  );
}
