"use client";

import Link from "next/link";
import { usePathname, useRouter } from "next/navigation";
import {
  BarChart3,
  Bell,
  CalendarDays,
  CheckSquare,
  ChevronLeft,
  ChevronRight,
  Command,
  Grid3X3,
  LogOut,
  Menu,
  Search,
  ShieldCheck,
  Users,
  X,
} from "lucide-react";
import { apiRequest, clearAuthSession, IS_STATIC_EXPORT, navigateClientHref } from "@/lib/api";
import type { AuthUser, BootstrapData } from "@/lib/types";
import { useEffect, useMemo, useState } from "react";

interface NavItem {
  href: string;
  label: string;
  group: "Planning" | "Live Operations" | "Governance";
  icon: React.ReactNode;
  roles: Array<AuthUser["role"]>;
}

const NAV_ITEMS: NavItem[] = [
  {
    href: "/ocs",
    label: "7 OCS Grids",
    group: "Planning",
    icon: <Grid3X3 className="w-4 h-4 shrink-0" />,
    roles: ["ADMIN_HEAD"],
  },
  {
    href: "/faculty",
    label: "Faculty DPR",
    group: "Planning",
    icon: <Users className="w-4 h-4 shrink-0" />,
    roles: ["ADMIN_HEAD"],
  },
  {
    href: "/floor",
    label: "Floor Queue",
    group: "Live Operations",
    icon: <CheckSquare className="w-4 h-4 shrink-0" />,
    roles: ["ADMIN_HEAD", "FLOOR_INCHARGE"],
  },
  {
    href: "/teacher",
    label: "My Schedule",
    group: "Live Operations",
    icon: <CalendarDays className="w-4 h-4 shrink-0" />,
    roles: ["ADMIN_HEAD", "TEACHER"],
  },
  {
    href: "/analytics",
    label: "Audit & Alerts",
    group: "Governance",
    icon: <BarChart3 className="w-4 h-4 shrink-0" />,
    roles: ["ADMIN_HEAD"],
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
  const [pushReady, setPushReady] = useState(false);
  const [pushMsg, setPushMsg] = useState<string | null>(null);

  const [cmdOpen, setCmdOpen] = useState(false);
  const [cmdQuery, setCmdQuery] = useState("");
  const [quickMeta, setQuickMeta] = useState<BootstrapData | null>(null);

  useEffect(() => {
    if ("serviceWorker" in navigator) {
      navigator.serviceWorker.register("/sw.js").catch(() => {});
    }
    Promise.resolve().then(() => {
      if (typeof Notification !== "undefined" && Notification.permission === "granted") {
        setPushReady(true);
      }
    });
  }, []);

  useEffect(() => {
    function onKeyDown(e: KeyboardEvent) {
      if (user.role === "ADMIN_HEAD" && (e.ctrlKey || e.metaKey) && e.key.toLowerCase() === "k") {
        e.preventDefault();
        setCmdOpen((prev) => !prev);
      } else if (e.key === "Escape") {
        setCmdOpen(false);
        setMobileNavOpen(false);
      }
    }
    window.addEventListener("keydown", onKeyDown);
    return () => window.removeEventListener("keydown", onKeyDown);
  }, [user.role]);

  useEffect(() => {
    if (!cmdOpen || quickMeta || user.role !== "ADMIN_HEAD") return;
    apiRequest<{ success: boolean; data: BootstrapData }>("/meta/bootstrap")
      .then((res) => setQuickMeta(res.data))
      .catch(() => {});
  }, [cmdOpen, quickMeta, user.role]);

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
    try {
      if (typeof Notification !== "undefined" && Notification.permission !== "granted") {
        await Notification.requestPermission();
      }
      const endpoint = `https://webpush.local.pcp/device/${user.id}-${Date.now()}`;
      await apiRequest("/push-subscriptions", {
        method: "POST",
        body: JSON.stringify({
          endpoint,
          keys: { p256dh: "local-pwa-key", auth: "local-pwa-auth" },
        }),
      });
      setPushReady(true);
      setPushMsg("PWA Push alerts active on this device.");
      setTimeout(() => setPushMsg(null), 3500);
    } catch {
      setPushMsg("Unable to register push device.");
    }
  }

  async function handleLogout() {
    try {
      await apiRequest("/auth/logout", { method: "POST" });
    } catch {
      // ignore offline logout
    }
    clearAuthSession();
    router.replace("/login");
  }

  const visibleNav = NAV_ITEMS.filter((item) => item.roles.includes(user.role));
  const groups = Array.from(new Set(visibleNav.map((n) => n.group)));

  function renderSidebarContent(isMobileDrawer: boolean) {
    const isSlim = !isMobileDrawer && collapsed;

    return (
      <>
        <div className="h-14 px-3.5 flex items-center justify-between border-b border-white/10 shrink-0">
          <Link
            href={visibleNav[0]?.href || "/"}
            prefetch={!IS_STATIC_EXPORT}
            onClick={(e) => {
              if (isMobileDrawer) setMobileNavOpen(false);
              navigateClientHref(visibleNav[0]?.href || "/", router, e);
            }}
            className="flex items-center gap-2.5 min-w-0"
          >
            <div className="w-8 h-8 rounded-lg bg-[#3B4FBF] flex items-center justify-center shrink-0">
              <ShieldCheck className="w-4 h-4 text-white" />
            </div>
            {!isSlim && (
              <div className="leading-tight min-w-0">
                <div className="text-sm font-bold text-white tracking-tight truncate">
                  PCP Ops
                </div>
                <div className="text-[10px] font-medium text-[#CCD3D9]/80 truncate">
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
              className="p-2 rounded-lg text-[#CCD3D9] hover:text-white hover:bg-white/10 btn-tactile"
            >
              <X className="w-4 h-4" />
            </button>
          ) : (
            <button
              type="button"
              onClick={() => setCollapsed((c) => !c)}
              title={collapsed ? "Expand sidebar" : "Collapse sidebar"}
              className="p-1.5 rounded-md text-[#CCD3D9]/70 hover:text-white hover:bg-white/10 btn-tactile"
            >
              {collapsed ? (
                <ChevronRight className="w-4 h-4" />
              ) : (
                <ChevronLeft className="w-4 h-4" />
              )}
            </button>
          )}
        </div>

        <div className="flex-1 overflow-y-auto ocs-scroll px-2.5 py-4 space-y-5">
          {isMobileDrawer && user.role === "ADMIN_HEAD" && (
            <button
              type="button"
              onClick={() => {
                setMobileNavOpen(false);
                setCmdOpen(true);
              }}
              className="w-full flex items-center gap-2.5 px-3 py-2.5 rounded-lg bg-white/5 hover:bg-white/10 border border-white/10 text-xs font-medium text-[#CCD3D9] btn-tactile"
            >
              <Search className="w-4 h-4 text-[#99A637] shrink-0" />
              <span>Quick Jump Faculty...</span>
            </button>
          )}

          {groups.map((grp) => (
            <div key={grp}>
              {!isSlim && (
                <div className="px-2.5 mb-1.5 text-[10px] font-semibold uppercase tracking-wider text-[#CCD3D9]/55">
                  {grp}
                </div>
              )}
              <div className="space-y-1">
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
                        className={`relative flex items-center gap-2.5 px-3 min-h-[42px] py-2 rounded-lg text-xs font-medium btn-tactile ${
                          active
                            ? "bg-[#3B4FBF] text-white shadow-xs"
                            : "text-[#CCD3D9]/85 hover:text-white hover:bg-[var(--surface-rail-hover)]"
                        }`}
                      >
                        {active && (
                          <span className="absolute left-0 top-2 bottom-2 w-[3px] rounded-r bg-[#99A637]" />
                        )}
                        <span className={active ? "text-white" : "text-[#4B71BF]"}>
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

        <div className="p-3 border-t border-white/10 bg-[#01032e] space-y-2.5 shrink-0">
          <button
            type="button"
            onClick={enableWebPush}
            className={`w-full flex items-center justify-center gap-2 px-2.5 min-h-[38px] py-2 rounded-lg text-xs font-medium border btn-tactile ${
              pushReady
                ? "bg-[#99A637]/15 border-[#99A637]/40 text-[#d8e27c]"
                : "bg-white/5 border-white/15 text-[#CCD3D9] hover:text-white"
            }`}
          >
            <Bell className="w-3.5 h-3.5 shrink-0" />
            {!isSlim && (pushReady ? "PWA Push Ready" : "Enable Device Alerts")}
          </button>

          <div className="flex items-center justify-between gap-2">
            {!isSlim && (
              <div className="min-w-0 leading-tight">
                <div className="text-xs font-semibold text-white truncate">
                  {user.faculty?.faculty_code ? `${user.faculty.faculty_code} · ` : ""}
                  {user.name}
                </div>
                <div className="text-[10px] text-[#CCD3D9]/75 truncate mt-0.5">
                  {user.role_label}
                  {user.campus ? ` (${user.campus.code})` : ""}
                </div>
              </div>
            )}

            <button
              type="button"
              onClick={handleLogout}
              title="Sign Out"
              aria-label="Sign Out"
              className="p-2 rounded-lg bg-white/5 hover:bg-white/15 text-[#CCD3D9] hover:text-white btn-tactile shrink-0"
            >
              <LogOut className="w-4 h-4" />
            </button>
          </div>
        </div>
      </>
    );
  }

  return (
    <div className="min-h-screen flex bg-[var(--surface-canvas)] text-[#010440]">
      {/* Desktop Left Navigation Rail (#010440) */}
      <aside
        className={`hidden lg:flex flex-col shrink-0 bg-[#010440] text-white border-r border-[#010440] transition-[width] duration-200 ease-out sticky top-0 h-screen z-30 ${
          collapsed ? "w-[72px]" : "w-[240px]"
        }`}
      >
        {renderSidebarContent(false)}
      </aside>

      {/* Mobile Left Slide-Over Drawer */}
      <div
        aria-hidden={!mobileNavOpen}
        className={`lg:hidden fixed inset-0 z-50 transition-opacity duration-200 ${
          mobileNavOpen ? "opacity-100 pointer-events-auto" : "opacity-0 pointer-events-none"
        }`}
      >
        <div
          className="absolute inset-0 bg-[#010440]/50 backdrop-blur-[1px]"
          onClick={() => setMobileNavOpen(false)}
        />
        <aside
          aria-label="Mobile Left Navigation"
          className={`relative z-10 h-full w-[268px] max-w-[82vw] bg-[#010440] text-white shadow-2xl flex flex-col transition-transform duration-200 ease-out ${
            mobileNavOpen ? "translate-x-0" : "-translate-x-full"
          }`}
        >
          {renderSidebarContent(true)}
        </aside>
      </div>

      {/* Main Content Area */}
      <div className="flex-1 flex flex-col min-w-0">
        <header className="sticky top-0 z-20 bg-white/95 backdrop-blur-sm border-b border-[#CCD3D9]/70">
          <div className="max-w-[1640px] mx-auto px-3 sm:px-5 lg:px-7 h-14 flex items-center justify-between gap-3">
            <div className="flex items-center gap-2.5 min-w-0">
              <button
                type="button"
                onClick={() => setMobileNavOpen(true)}
                aria-label="Open navigation menu"
                className="lg:hidden inline-flex items-center justify-center w-10 h-10 rounded-lg bg-[#010440] text-white hover:bg-[#3B4FBF] shrink-0 btn-tactile"
              >
                <Menu className="w-5 h-5" />
              </button>

              <div className="min-w-0">
                <h1 className="text-sm sm:text-base font-bold text-[#010440] heading-balance truncate">
                  {title}
                </h1>
                {subtitle && (
                  <p className="text-xs text-slate-500 truncate hidden md:block">{subtitle}</p>
                )}
              </div>
            </div>

            <div className="flex items-center gap-2 shrink-0">
              {user.role === "ADMIN_HEAD" && (
                <button
                  type="button"
                  onClick={() => setCmdOpen(true)}
                  aria-label="Quick jump faculty"
                  className="inline-flex items-center justify-center gap-2 min-w-[40px] h-9 px-2.5 sm:px-3 rounded-lg bg-[#F6F8FA] hover:bg-[#CCD3D9]/35 border border-[#CCD3D9] text-xs text-slate-600 btn-tactile"
                >
                  <Search className="w-3.5 h-3.5 text-[#4B71BF]" />
                  <span className="hidden sm:inline">Quick Jump</span>
                  <kbd className="hidden md:inline-flex items-center gap-0.5 px-1.5 py-0.5 text-[10px] font-mono bg-white border border-[#CCD3D9] rounded text-slate-500">
                    <Command className="w-2.5 h-2.5" />K
                  </kbd>
                </button>
              )}

              {headerActions && <div className="hidden sm:flex items-center gap-2">{headerActions}</div>}
            </div>
          </div>

          {headerActions && (
            <div className="sm:hidden border-t border-[#CCD3D9]/50 px-3 py-2 bg-[#F6F8FA] flex flex-wrap items-center justify-between gap-2">
              {headerActions}
            </div>
          )}

          {pushMsg && (
            <div className="bg-[#99A637] text-[#010440] text-xs text-center py-1 px-4 font-semibold">
              {pushMsg}
            </div>
          )}
        </header>

        <main className="flex-1 max-w-[1640px] w-full mx-auto px-3 sm:px-5 lg:px-7 py-5 lg:py-6">
          {children}
        </main>
      </div>

      {/* Global Quick Faculty Command Modal */}
      {cmdOpen && (
        <div
          className="fixed inset-0 z-50 bg-[#010440]/45 backdrop-blur-[2px] flex items-start justify-center pt-16 p-4"
          onClick={() => setCmdOpen(false)}
        >
          <div
            className="bg-white rounded-2xl border border-[#CCD3D9] shadow-2xl max-w-lg w-full overflow-hidden"
            onClick={(e) => e.stopPropagation()}
          >
            <div className="px-4 py-3 border-b border-[#CCD3D9]/60 flex items-center gap-2.5">
              <Search className="w-4 h-4 text-[#4B71BF]" />
              <input
                type="text"
                autoFocus
                value={cmdQuery}
                onChange={(e) => setCmdQuery(e.target.value)}
                placeholder="Type faculty code (RSZ, MKPC, RKR), EMP ID, or name..."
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
                  <span className="font-mono text-[11px] px-2 py-0.5 rounded bg-[#F6F8FA] border border-[#CCD3D9]/60 text-slate-600 tabular-nums">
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
    </div>
  );
}
