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
  Command,
  FileText,
  Flag,
  Grid3X3,
  LogOut,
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
}

const NAV_ITEMS: NavItem[] = [
  {
    href: "/ocs",
    label: "OCS Grids",
    mobileLabel: "OCS",
    group: "Planning",
    icon: <Grid3X3 className="w-4 h-4 shrink-0" strokeWidth={1.6} />,
    permissions: ["ocs_scheduler"],
  },
  {
    href: "/live",
    label: "Live Classes Now",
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
    label: "Faculty DPR",
    mobileLabel: "Faculty",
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
    label: "Schedule & EOD",
    mobileLabel: "Schedule",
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
    permissions: ["notices_self", "notices_dispatch"],
  },
  {
    href: "/broadcasts",
    label: "Push Broadcasts",
    mobileLabel: "Push",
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
      "ca_accounts",
    ],
  },
  {
    href: "/governance",
    label: "Governance & DSP",
    mobileLabel: "Gov",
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
    label: "CA / Accounts CL",
    mobileLabel: "CA",
    showOnMobileBar: true,
    group: "Governance & Workflows",
    icon: <FileText className="w-4 h-4 shrink-0" strokeWidth={1.6} />,
    permissions: ["ca_payroll_approval"],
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
    label: "Visual & Table Reports",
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
    href: "/setup",
    label: "Campus, Divisions & Setup",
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
    permissions: ["ocs_scheduler", "user_access_management"],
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
    if ("serviceWorker" in navigator) {
      navigator.serviceWorker.register("/sw.js").catch(() => {});
    }
    Promise.resolve().then(async () => {
      if (typeof Notification !== "undefined" && Notification.permission === "granted") {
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
    if ("serviceWorker" in navigator) {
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

  const canQuickJump = userHasPermission(user, "faculty_dpr", "ocs_scheduler");

  useEffect(() => {
    function onKeyDown(e: KeyboardEvent) {
      if (canQuickJump && (e.ctrlKey || e.metaKey) && e.key.toLowerCase() === "k") {
        e.preventDefault();
        setCmdOpen((prev) => !prev);
      } else if (e.key === "Escape") {
        setCmdOpen(false);
        setMobileNavOpen(false);
        setNotifOpen(false);
      }
    }
    window.addEventListener("keydown", onKeyDown);
    return () => window.removeEventListener("keydown", onKeyDown);
  }, [canQuickJump]);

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

  const visibleNav = NAV_ITEMS.filter(
    (item) => !item.permissions || userHasPermission(user, ...item.permissions)
  );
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
        <div className="h-14 px-3.5 flex items-center justify-between border-b border-slate-200 shrink-0 bg-white">
          <Link
            href={homeHref}
            prefetch={!IS_STATIC_EXPORT}
            onClick={(e) => {
              if (isMobileDrawer) setMobileNavOpen(false);
              navigateClientHref(homeHref, router, e);
            }}
            className="flex items-center gap-2.5 min-w-0"
          >
            <div className="w-8 h-8 rounded-md bg-[#010440] flex items-center justify-center shrink-0">
              <ShieldCheck className="w-4 h-4 text-[#99A637]" strokeWidth={1.6} />
            </div>
            {!isSlim && (
              <div className="leading-tight min-w-0">
                <div className="text-sm font-semibold text-[#010440] truncate">
                  PCP Ops
                </div>
                <div className="text-[11px] font-medium text-slate-500 truncate">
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
              className="p-2 rounded-md text-[#010440] hover:bg-[#F1F4F7] btn-tactile"
            >
              <X className="w-4 h-4" strokeWidth={1.6} />
            </button>
          ) : (
            <button
              type="button"
              onClick={() => setCollapsed((c) => !c)}
              title={collapsed ? "Expand sidebar" : "Collapse sidebar"}
              className="p-1.5 rounded-md text-slate-500 hover:text-[#010440] hover:bg-[#F1F4F7] btn-tactile"
            >
              {collapsed ? (
                <ChevronRight className="w-4 h-4" strokeWidth={1.6} />
              ) : (
                <ChevronLeft className="w-4 h-4" strokeWidth={1.6} />
              )}
            </button>
          )}
        </div>

        <div className="flex-1 min-h-0 overflow-y-auto nav-scroll px-2.5 py-3 space-y-3.5 bg-white">
          {isMobileDrawer && canQuickJump && (
            <button
              type="button"
              onClick={() => {
                setMobileNavOpen(false);
                setCmdOpen(true);
              }}
              className="w-full flex items-center gap-2.5 px-2.5 py-2 rounded-md bg-[#F6F8FA] hover:bg-[#F1F4F7] border border-slate-200 text-xs font-medium text-[#010440] btn-tactile"
            >
              <Search className="w-4 h-4 text-slate-500 shrink-0" strokeWidth={1.6} />
              <span>Quick Jump Faculty</span>
            </button>
          )}

          {groups.map((grp) => (
            <div key={grp}>
              {!isSlim && (
                <div className="px-2.5 mb-1 text-[11px] font-medium text-slate-500">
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
                        className={`relative flex items-center gap-2.5 px-2.5 min-h-[34px] py-1 rounded-md text-[13px] font-medium border btn-tactile ${
                          active
                            ? "bg-[#3B4FBF] text-white border-[#3B4FBF] hover:border-[#3B4FBF]/60"
                            : "text-[#010440] border-transparent hover:border-slate-200 hover:bg-[#F1F4F7]"
                        }`}
                      >
                        {active && (
                          <span className="absolute left-0 top-2 bottom-2 w-[3px] rounded-r bg-[#99A637]" />
                        )}
                        <span className={active ? "text-white" : "text-slate-400"}>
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

        <div className="mt-auto p-3 border-t border-slate-200 bg-[#F6F8FA] shrink-0">
          {isSlim ? (
            <div className="flex flex-col items-center gap-2">
              <Link
                href="/profile"
                prefetch={!IS_STATIC_EXPORT}
                onClick={(e) => navigateClientHref("/profile", router, e)}
                title={`${user.name} (${user.role_label}) — Profile`}
                aria-label="Open Profile & Bio-Data"
                className={`p-2 rounded-md border btn-tactile ${
                  pathname === "/profile"
                    ? "bg-[#3B4FBF] border-[#3B4FBF] text-white"
                    : "bg-white border-slate-200 hover:border-[#3B4FBF]/45 text-[#010440]"
                }`}
              >
                <UserCircle className="w-4 h-4 shrink-0" strokeWidth={1.6} />
              </Link>
              <button
                type="button"
                disabled={loggingOut}
                onClick={handleLogout}
                title="Sign Out"
                aria-label="Sign Out"
                className="p-2 rounded-md bg-white border border-slate-200 text-[#010440] hover:border-[#3B4FBF]/45 hover:bg-[#F1F4F7] btn-tactile disabled:opacity-50"
              >
                <LogOut className="w-4 h-4 shrink-0 text-slate-600" strokeWidth={1.6} />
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
                className={`block w-full px-2.5 py-2 rounded-md border text-left btn-tactile ${
                  pathname === "/profile"
                    ? "bg-[#EEF2FF] border-[#3B4FBF]/50"
                    : "bg-white border-slate-200 hover:border-[#3B4FBF]/45 hover:bg-[#F1F4F7]"
                }`}
              >
                <div className="flex items-start justify-between gap-2">
                  <div className="min-w-0 flex-1 text-xs font-semibold text-[#010440] leading-snug line-clamp-2 break-words">
                    {user.faculty?.faculty_code ? `${user.faculty.faculty_code} · ` : ""}
                    {user.name}
                  </div>
                  {user.avatar_url ? (
                    // eslint-disable-next-line @next/next/no-img-element
                    <img
                      src={user.avatar_url}
                      alt={user.name}
                      className="w-7 h-7 rounded-full object-cover border border-slate-200 shrink-0"
                    />
                  ) : (
                    <UserCircle className="w-4 h-4 text-slate-400 shrink-0 mt-0.5" strokeWidth={1.6} />
                  )}
                </div>
                <div className="mt-1 flex items-center justify-between gap-1.5 flex-wrap">
                  <span className="text-[11px] font-medium text-slate-500 leading-tight">
                    {user.role_label}
                  </span>
                  {user.campus && (
                    <span className="px-1.5 py-0.5 rounded bg-[#EEF2FF] text-[#3B4FBF] font-mono text-[10px] font-semibold leading-none shrink-0">
                      {user.campus.code}
                    </span>
                  )}
                </div>
              </Link>

              <button
                type="button"
                disabled={loggingOut}
                onClick={handleLogout}
                title="Sign Out"
                aria-label="Sign Out"
                className="w-full inline-flex items-center justify-center gap-1.5 px-3 py-2 rounded-md bg-white border border-slate-200 text-[#010440] hover:border-[#3B4FBF]/45 hover:bg-[#F1F4F7] btn-tactile text-xs font-semibold disabled:opacity-50"
              >
                <LogOut className="w-4 h-4 shrink-0 text-slate-600" strokeWidth={1.6} />
                <span>{loggingOut ? "Signing out" : "Logout"}</span>
              </button>
            </div>
          )}
        </div>
      </>
    );
  }

  return (
    <div className="min-h-screen bg-[var(--surface-canvas)] text-[#010440] overflow-x-clip">
      {/* Desktop Left Navigation Rail: Strictly Fixed to Screen Height */}
      <aside
        className={`hidden lg:flex flex-col bg-white text-[#010440] border-r border-slate-200 transition-[width] duration-150 ease-[cubic-bezier(0.22,1,0.36,1)] fixed inset-y-0 left-0 h-[100dvh] z-30 ${
          collapsed ? "w-[68px]" : "w-[236px] xl:w-[252px]"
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
          className="absolute inset-0 bg-[#010440]/40"
          onClick={() => setMobileNavOpen(false)}
        />
        <aside
          aria-label="Mobile Left Navigation"
          className={`relative z-10 h-full w-[268px] max-w-[82vw] bg-white text-[#010440] border-r border-slate-200 flex flex-col transition-transform duration-150 ease-[cubic-bezier(0.22,1,0.36,1)] ${
            mobileNavOpen ? "translate-x-0" : "-translate-x-full"
          }`}
        >
          {renderSidebarContent(true)}
        </aside>
      </div>

      {/* Main Content Area (Independently Scrollable Page Content) */}
      <div
        className={`app-main-content min-h-screen flex flex-col min-w-0 pl-0 print:pl-0 lg:transition-[padding] lg:duration-150 lg:ease-[cubic-bezier(0.22,1,0.36,1)] ${
          collapsed ? "lg:pl-[68px]" : "lg:pl-[236px] xl:pl-[252px]"
        }`}
      >
        <header className="sticky top-0 z-20 bg-white border-b border-slate-200">
          <div className="w-full px-3 sm:px-5 lg:px-6 min-h-14 py-2 flex items-center justify-between gap-3">
            <div className="flex items-center gap-2.5 min-w-0">
              <button
                type="button"
                onClick={() => setMobileNavOpen(true)}
                aria-label="Open navigation menu"
                className="lg:hidden inline-flex items-center justify-center w-9 h-9 rounded-md border border-slate-200 hover:border-[#3B4FBF]/45 bg-[#F6F8FA] text-[#010440] shrink-0 btn-tactile"
              >
                <Menu className="w-4 h-4" strokeWidth={1.6} />
              </button>

              <div className="min-w-0">
                <h1 className="text-sm sm:text-base font-semibold text-[#010440] heading-balance line-clamp-2 sm:truncate">
                  {title}
                </h1>
                {subtitle && (
                  <p className="text-xs text-slate-500 truncate hidden md:block">{subtitle}</p>
                )}
              </div>
            </div>

            <div className="flex items-center gap-1.5 shrink-0">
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
                className="inline-flex items-center justify-center gap-1.5 h-9 px-2.5 rounded-md bg-[#F6F8FA] hover:bg-white border border-slate-200 hover:border-[#3B4FBF]/45 text-xs font-medium text-[#010440] btn-tactile"
              >
                <Bell className="w-3.5 h-3.5 text-slate-500" strokeWidth={1.6} />
                <span className="hidden sm:inline">Alerts</span>
                {unreadNotifCount > 0 && (
                  <span className="px-1.5 py-0.5 rounded bg-[#3B4FBF] text-white font-mono text-[10px] font-semibold tabular-nums">
                    {unreadNotifCount}
                  </span>
                )}
              </button>

              {canQuickJump && (
                <button
                  type="button"
                  onClick={() => setCmdOpen(true)}
                  aria-label="Quick jump faculty"
                  className="inline-flex items-center justify-center gap-1.5 min-w-[36px] h-9 px-2.5 rounded-md bg-[#F6F8FA] hover:bg-white border border-slate-200 hover:border-[#3B4FBF]/45 text-xs text-slate-600 btn-tactile"
                >
                  <Search className="w-3.5 h-3.5 text-slate-500" strokeWidth={1.6} />
                  <span className="hidden sm:inline">Quick Jump</span>
                  <kbd className="hidden md:inline-flex items-center gap-0.5 px-1.5 py-0.5 text-[10px] font-mono bg-white border border-slate-200 rounded text-slate-500">
                    <Command className="w-2.5 h-2.5" strokeWidth={1.6} />K
                  </kbd>
                </button>
              )}

              <Link
                href="/profile"
                prefetch={!IS_STATIC_EXPORT}
                onClick={(e) => navigateClientHref("/profile", router, e)}
                aria-label="My Profile & Bio-Data"
                title="My Profile & Bio-Data"
                className={`inline-flex items-center justify-center w-9 h-9 rounded-full border btn-tactile shrink-0 overflow-hidden ${
                  pathname === "/profile"
                    ? "bg-[#3B4FBF] border-[#3B4FBF] text-white"
                    : "bg-[#F6F8FA] border-slate-200 hover:border-[#3B4FBF]/45 text-[#010440]"
                }`}
              >
                {user.avatar_url ? (
                  // eslint-disable-next-line @next/next/no-img-element
                  <img src={user.avatar_url} alt={user.name} className="w-full h-full object-cover" />
                ) : (
                  <UserCircle className="w-5 h-5" />
                )}
              </Link>

              {headerActions && <div className="hidden xl:flex items-center gap-2">{headerActions}</div>}
            </div>
          </div>

          {headerActions && (
            <div className="xl:hidden border-t border-slate-200/70 px-3 sm:px-5 py-2 bg-[#F6F8FA] flex items-center justify-between gap-2">
              {headerActions}
            </div>
          )}

          {pushMsg && (
            <div className="bg-[#99A637] text-[#010440] text-xs py-1.5 px-4 font-semibold flex items-center justify-center gap-2">
              <span>{pushMsg}</span>
              <button
                type="button"
                aria-label="Dismiss alert banner"
                onClick={() => setPushMsg(null)}
                className="p-0.5 rounded hover:bg-black/10 text-[#010440]"
              >
                <X className="w-3.5 h-3.5" />
              </button>
            </div>
          )}
        </header>

        <main className="flex-1 min-w-0 w-full px-3 sm:px-5 lg:px-6 py-4 sm:py-5 pb-20 lg:pb-6">
          {children}
        </main>

        {/* Mobile Bottom Navigation Bar (Top 5 Permitted Routes, Remaining in Menu Drawer) */}
        <nav
          aria-label="Mobile Bottom Navigation"
          className="lg:hidden fixed bottom-0 inset-x-0 z-30 bg-white border-t border-slate-200 px-1 py-1 flex items-center justify-between gap-1"
        >
          {mobileBottomItems.map((item) => {
            const active = pathname === item.href;
            return (
              <Link
                key={item.href}
                href={item.href}
                prefetch={!IS_STATIC_EXPORT}
                onClick={(e) => navigateClientHref(item.href, router, e)}
                className={`flex-1 min-w-0 flex flex-col items-center justify-center gap-0.5 py-1.5 px-0.5 rounded-md border text-[10px] leading-tight font-medium btn-tactile ${
                  active
                    ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                    : "text-[#010440] border-transparent hover:border-slate-200 hover:bg-[#F1F4F7]"
                }`}
              >
                <span className={active ? "text-white" : "text-slate-500"}>{item.icon}</span>
                <span className="truncate max-w-full">{item.mobileLabel}</span>
              </Link>
            );
          })}
        </nav>
      </div>

      {/* Global Push Notification & Change-Diff Drawer */}
      {notifOpen && (
        <div
          className="fixed inset-0 z-50 bg-[#010440]/40 flex justify-end"
          onClick={() => setNotifOpen(false)}
        >
          <div
            className="bg-white h-full max-w-lg w-full border-l border-slate-200 flex flex-col"
            onClick={(e) => e.stopPropagation()}
          >
            <div className="px-5 py-4 border-b border-slate-200 bg-[#F6F8FA] flex items-center justify-between gap-3">
              <div>
                <h2 className="text-sm font-bold text-[#010440] flex items-center gap-2">
                  <Bell className="w-4 h-4 text-[#3B4FBF]" />
                  Push Notifications & Change Audit
                </h2>
                <p className="text-[11px] text-slate-500 mt-0.5">
                  Complete record explaining why and what changed for every notification
                </p>
              </div>
              <button
                type="button"
                aria-label="Close notifications panel"
                onClick={() => setNotifOpen(false)}
                className="p-1.5 rounded-[4px] border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-[#010440] btn-tactile"
              >
                <X className="w-4 h-4" />
              </button>
            </div>

            <div className="px-5 py-3 border-b border-slate-200/70 bg-white flex flex-wrap items-center justify-between gap-2">
              <div className="flex flex-wrap items-center gap-2">
                <button
                  type="button"
                  disabled={pushBusy}
                  onClick={enableWebPush}
                  className={`px-3 py-1.5 rounded-md border text-xs font-semibold btn-tactile disabled:opacity-50 ${
                    pushReady
                      ? "bg-[#99A637]/15 border-[#99A637] text-[#010440]"
                      : "bg-[#3B4FBF] border-[#3B4FBF] !text-white"
                  }`}
                >
                  {pushBusy ? "Enabling Push..." : pushReady ? "Mobile Push Active" : "Enable Mobile Push"}
                </button>
                {pushReady && (
                  <button
                    type="button"
                    disabled={pushBusy}
                    onClick={async () => {
                      setPushBusy(true);
                      try {
                        const res = await apiRequest<{ message?: string }>("/push-subscriptions/test", {
                          method: "POST",
                        });
                        setPushMsg(res.message || "Test push sent.");
                        void loadNotifications();
                      } catch (err) {
                        setPushMsg(err instanceof Error ? err.message : "Test push failed.");
                      } finally {
                        setPushBusy(false);
                      }
                    }}
                    className="px-2.5 py-1.5 rounded-md border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-xs font-semibold text-[#010440] btn-tactile disabled:opacity-50"
                  >
                    Send Test Push
                  </button>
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
                  className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-md border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-xs font-semibold text-[#010440] btn-tactile"
                >
                  {soundMuted ? (
                    <VolumeX className="w-3.5 h-3.5 text-slate-400" />
                  ) : (
                    <Volume2 className="w-3.5 h-3.5 text-[#3B4FBF]" />
                  )}
                  <span>{soundMuted ? "Sound Off" : "Sound On"}</span>
                </button>
                <button
                  type="button"
                  onClick={() => {
                    const played = playNotificationChime(true);
                    if (!played) {
                      setPushMsg("Audio playback is blocked by browser until you interact with the page.");
                    }
                  }}
                  className="px-2.5 py-1.5 rounded-md border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-xs font-semibold text-[#010440] btn-tactile"
                >
                  Test Bell
                </button>
              </div>
              {notifLogs.length > 0 && (
                <button
                  type="button"
                  disabled={notifClearingAll}
                  onClick={() => void clearAllNotifications()}
                  className="inline-flex items-center gap-1 px-3 py-1.5 rounded-md border border-slate-200 hover:border-rose-300 bg-white text-xs font-semibold text-slate-700 hover:text-rose-700 btn-tactile disabled:opacity-50"
                >
                  <X className="w-3.5 h-3.5" />
                  {notifClearingAll ? "Clearing..." : `Clear All (${notifLogs.length})`}
                </button>
              )}
            </div>

            <div className="flex-1 overflow-y-auto ocs-scroll p-4 bg-[#F6F8FA] space-y-3">
              {notifPubStatus && (
                <div
                  className={`p-3 rounded-lg border text-xs space-y-1.5 ${
                    notifPubStatus.unpublished_changes_count > 0
                      ? "bg-amber-50/90 border-amber-300 text-amber-950"
                      : "bg-white border-slate-200 text-[#010440]"
                  }`}
                >
                  <div className="flex items-center justify-between gap-2 font-semibold">
                    <span>Schedule Publish Status</span>
                    {notifPubStatus.daily_publish_time && (
                      <span className="px-1.5 py-0.5 rounded bg-[#010440] text-white font-mono text-[10px]">
                        Cutoff: {notifPubStatus.daily_publish_time} IST
                      </span>
                    )}
                  </div>
                  <p className="text-[11px] text-slate-600">{notifPubStatus.auto_stage_reason}</p>
                  {notifPubStatus.unpublished_changes_count > 0 && (
                    <div className="text-[11px] font-semibold text-amber-900">
                      {notifPubStatus.unpublished_changes_count} unpublished schedule change(s) pending.
                    </div>
                  )}
                  {notifPubStatus.latest_publication && (
                    <div className="text-[11px] font-mono text-[#4B71BF] pt-1 border-t border-slate-200/70">
                      Last Published:{" "}
                      {notifPubStatus.latest_publication.published_at_ist ||
                        notifPubStatus.latest_publication.stage}{" "}
                      ({notifPubStatus.latest_publication.slots_count} slots)
                    </div>
                  )}
                </div>
              )}

              {notifRecentPubs.length > 0 && (
                <div className="bg-white border border-slate-200 rounded-lg p-3 space-y-1.5 text-xs">
                  <div className="text-xs font-semibold text-[#010440]">
                    Recent OCS Publications
                  </div>
                  {notifRecentPubs.slice(0, 5).map((pub) => (
                    <div
                      key={pub.id}
                      className="flex items-center justify-between gap-2 py-1 border-b border-slate-100 last:border-0 text-[11px]"
                    >
                      <span className="font-semibold text-[#010440]">
                        {pub.campus?.code || "ALL"} ·{" "}
                        {pub.published_at
                          ? new Date(pub.published_at).toLocaleTimeString([], {
                              hour: "2-digit",
                              minute: "2-digit",
                            })
                          : pub.stage}
                      </span>
                      <span className="font-mono text-slate-500 tabular-nums">
                        {pub.schedule_date} ({pub.slots_count} slots · {pub.notified_teachers_count} alerts)
                      </span>
                    </div>
                  ))}
                </div>
              )}

              {notifLoading ? (
                <div className="py-10 text-center text-xs text-slate-500">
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
          className="fixed inset-0 z-50 bg-[#010440]/40 flex items-start justify-center pt-16 p-4"
          onClick={() => setCmdOpen(false)}
        >
          <div
            className="bg-white rounded-xl border border-slate-200 max-w-lg w-full overflow-hidden"
            onClick={(e) => e.stopPropagation()}
          >
            <div className="px-4 py-3 border-b border-slate-200/60 flex items-center gap-2.5">
              <Search className="w-4 h-4 text-slate-500" strokeWidth={1.6} />
              <input
                type="text"
                autoFocus
                value={cmdQuery}
                onChange={(e) => setCmdQuery(e.target.value)}
                placeholder="Type faculty code (RSZ, MKPC, RKR), EMP ID, or name"
                className="flex-1 text-sm bg-transparent focus:outline-none text-[#010440]"
              />
              <button
                type="button"
                onClick={() => setCmdOpen(false)}
                className="p-1 rounded-md text-slate-400 hover:bg-[#F6F8FA]"
              >
                <X className="w-4 h-4" />
              </button>
            </div>
            <div className="max-h-72 overflow-y-auto divide-y divide-[#CCD3D9]/40 p-2">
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
                  className="w-full text-left px-3 py-2.5 rounded-lg hover:bg-[#F6F8FA] flex items-center justify-between gap-2 text-xs"
                >
                  <div>
                    <span className="font-mono font-bold text-[#3B4FBF] mr-2">
                      {f.faculty_code}
                    </span>
                    <span className="font-semibold text-[#010440]">{f.name}</span>
                    <span className="text-slate-500 ml-1.5">
                      ({f.subject || "General"})
                    </span>
                  </div>
                  <span className="font-mono text-[11px] px-2 py-0.5 rounded bg-[#F6F8FA] border border-slate-200/60 text-slate-600 tabular-nums">
                    {f.home_campus_code || "NA"} {f.emp_code ? `· ${f.emp_code}` : ""}
                  </span>
                </button>
              ))}
              {cmdMatches.length === 0 && (
                <div className="py-6 text-center text-xs text-slate-500">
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
