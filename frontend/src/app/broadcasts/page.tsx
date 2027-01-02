"use client";

import React, { useCallback, useEffect, useMemo, useState } from "react";
import {
  AlertTriangle,
  BellRing,
  CalendarClock,
  CheckCircle2,
  Plus,
  Send,
  Smartphone,
  Users,
  XCircle,
} from "lucide-react";
import { AppShell } from "@/components/AppShell";
import { FlatSelect } from "@/components/FlatSelect";
import { LoadingState } from "@/components/LoadingState";
import { SideDrawer } from "@/components/SideDrawer";
import { ApiError, apiRequest } from "@/lib/api";
import { getTodayIstYmd } from "@/lib/dateIst";
import { useAuthGuard } from "@/lib/useAuthGuard";
import type { Campus } from "@/lib/types";

interface BroadcastItem {
  id: number;
  campus_id: number | null;
  campus_code: string;
  campus_name: string;
  title: string;
  body: string;
  category: string;
  target_mode: "ALL_WING" | "ROLES" | "SELECTED_USERS" | string;
  target_roles: string[];
  target_user_ids: number[];
  target_url: string;
  dispatch_mode: "NOW" | "SCHEDULED" | string;
  status: "SENT" | "SCHEDULED" | "CANCELLED" | "FAILED" | string;
  scheduled_for_ist: string;
  sent_at_ist: string;
  created_at_ist: string;
  created_by_name: string;
  recipients_count: number;
  push_attempted_count: number;
  push_delivered_count: number;
  fcm_configured: boolean;
}

interface AudienceUser {
  id: number;
  name: string;
  role: string;
  campus_id: number | null;
  campus_code: string | null;
  faculty_code: string | null;
  devices_count: number;
  has_fcm: boolean;
}

interface FirebaseHealth {
  is_fcm_configured: boolean;
  project_id: string;
  total_active_devices: number;
  fcm_devices: number;
  web_push_devices: number;
  users_with_push: number;
}

const ROLE_OPTIONS = [
  { code: "TEACHER", label: "Teachers" },
  { code: "FLOOR_INCHARGE", label: "Floor Managers" },
  { code: "BUILDING_INCHARGE", label: "Building Incharges" },
  { code: "SCHEDULER", label: "Schedulers" },
  { code: "QA_MANAGER", label: "Q & A Managers" },
  { code: "ACADEMIC_HEAD", label: "Academic Heads" },
  { code: "ADMIN_HEAD", label: "Super Admins" },
  { code: "CA_ACCOUNTS", label: "CA / Accounts" },
];

const CATEGORIES = [
  "ANNOUNCEMENT",
  "URGENT",
  "SCHEDULE",
  "REMINDER",
  "MEETING",
  "POLICY",
] as const;

const TARGET_LINKS: Array<{ path: string; label: string; sublabel: string; roles: string[] }> = [
  {
    path: "AUTO",
    label: "Auto — User's Own App Home",
    sublabel: "Recommended: opens Teacher / Floor / OCS / CA home per user",
    roles: ["ALL"],
  },
  { path: "/teacher", label: "Teacher Portal", sublabel: "/teacher", roles: ["TEACHER", "ACADEMIC_HEAD", "ADMIN_HEAD"] },
  { path: "/ocs", label: "OCS Schedule", sublabel: "/ocs", roles: ["SCHEDULER", "ACADEMIC_HEAD", "ADMIN_HEAD"] },
  { path: "/qa", label: "Q & A Paper Desk", sublabel: "/qa", roles: ["QA_MANAGER", "ACADEMIC_HEAD", "ADMIN_HEAD"] },
  { path: "/floor", label: "Floor Monitoring", sublabel: "/floor", roles: ["FLOOR_INCHARGE", "BUILDING_INCHARGE", "ACADEMIC_HEAD", "ADMIN_HEAD"] },
  { path: "/calendar", label: "Academic Calendar", sublabel: "/calendar", roles: ["ALL"] },
  { path: "/notices", label: "Notices & PDF", sublabel: "/notices", roles: ["TEACHER", "FLOOR_INCHARGE", "BUILDING_INCHARGE", "SCHEDULER", "ACADEMIC_HEAD", "ADMIN_HEAD"] },
  { path: "/resolutions", label: "Resolutions", sublabel: "/resolutions", roles: ["TEACHER", "FLOOR_INCHARGE", "BUILDING_INCHARGE", "ACADEMIC_HEAD", "ADMIN_HEAD"] },
  { path: "/reports", label: "Reports", sublabel: "/reports", roles: ["TEACHER", "FLOOR_INCHARGE", "BUILDING_INCHARGE", "SCHEDULER", "ACADEMIC_HEAD", "ADMIN_HEAD"] },
  { path: "/governance", label: "Lecture Plans & Faults", sublabel: "/governance", roles: ["SCHEDULER", "ACADEMIC_HEAD", "ADMIN_HEAD"] },
  { path: "/ca", label: "CA / Accounts", sublabel: "/ca", roles: ["CA_ACCOUNTS", "ADMIN_HEAD"] },
  { path: "/profile", label: "My Profile", sublabel: "/profile", roles: ["ALL"] },
];

export default function PushBroadcastsPage() {
  const { user, loading } = useAuthGuard({ permissions: ["notices_dispatch"] });
  const restrictedCampusId = user?.wing_restricted_campus_id ?? null;

  const [campuses, setCampuses] = useState<Campus[]>([]);
  const [filterCampusId, setFilterCampusId] = useState<string>("");
  const [filterStatus, setFilterStatus] = useState<string>("ALL");
  const [items, setItems] = useState<BroadcastItem[]>([]);
  const [summary, setSummary] = useState({
    sent_count: 0,
    scheduled_count: 0,
    total_recipients: 0,
    total_delivered: 0,
  });
  const [health, setHealth] = useState<FirebaseHealth | null>(null);
  const [audience, setAudience] = useState<AudienceUser[]>([]);
  const [actionBusyId, setActionBusyId] = useState<number | null>(null);
  const [banner, setBanner] = useState<{ type: "ok" | "err"; text: string } | null>(null);

  // Composer Drawer state
  const [drawerOpen, setDrawerOpen] = useState(false);
  const [campusId, setCampusId] = useState<string>("");
  const [category, setCategory] = useState<string>("ANNOUNCEMENT");
  const [title, setTitle] = useState("");
  const [body, setBody] = useState("");
  const [targetMode, setTargetMode] = useState<"ALL_WING" | "ROLES" | "SELECTED_USERS">("ALL_WING");
  const [targetRoles, setTargetRoles] = useState<string[]>(["TEACHER"]);
  const [targetUserIds, setTargetUserIds] = useState<number[]>([]);
  const [audSearch, setAudSearch] = useState("");
  const [targetUrl, setTargetUrl] = useState("AUTO");
  const [dispatchMode, setDispatchMode] = useState<"NOW" | "SCHEDULED">("NOW");
  const [schedDate, setSchedDate] = useState(() => getTodayIstYmd());
  const [schedTime, setSchedTime] = useState("09:00");
  const [saving, setSaving] = useState(false);
  const [formErr, setFormErr] = useState<string | null>(null);

  const effectiveFilterCampus = restrictedCampusId ? String(restrictedCampusId) : filterCampusId;
  const effectiveFormCampus = restrictedCampusId ? String(restrictedCampusId) : campusId;

  const loadData = useCallback(async () => {
    if (!user) return;
    try {
      const qs = new URLSearchParams();
      if (effectiveFilterCampus) qs.set("campus_id", effectiveFilterCampus);
      if (filterStatus !== "ALL") qs.set("status", filterStatus);
      const [metaRes, listRes] = await Promise.all([
        apiRequest<{ success: boolean; data: { campuses: Campus[] } }>("/meta/bootstrap"),
        apiRequest<{
          success: boolean;
          data: {
            items: BroadcastItem[];
            summary: typeof summary;
            firebase_health: FirebaseHealth;
          };
        }>(`/broadcasts?${qs.toString()}`),
      ]);
      setCampuses(metaRes.data.campuses || []);
      setItems(listRes.data.items || []);
      setSummary(listRes.data.summary);
      setHealth(listRes.data.firebase_health);
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to load push broadcasts.",
      });
    }
  }, [user, effectiveFilterCampus, filterStatus]);

  const loadAudience = useCallback(
    async (cId: string) => {
      if (!user) return;
      try {
        const qs = new URLSearchParams();
        if (cId) qs.set("campus_id", cId);
        const res = await apiRequest<{ success: boolean; data: AudienceUser[] }>(
          `/broadcasts/audience?${qs.toString()}`
        );
        setAudience(res.data || []);
      } catch {
        setAudience([]);
      }
    },
    [user]
  );

  useEffect(() => {
    if (!user) return;
    let active = true;
    const t = setTimeout(() => {
      if (!active) return;
      void loadData();
    }, 0);
    return () => {
      active = false;
      clearTimeout(t);
    };
  }, [user, loadData]);

  useEffect(() => {
    if (!drawerOpen || !user) return;
    let active = true;
    const t = setTimeout(() => {
      if (!active) return;
      void loadAudience(effectiveFormCampus);
    }, 0);
    return () => {
      active = false;
      clearTimeout(t);
    };
  }, [drawerOpen, user, effectiveFormCampus, loadAudience]);

  const filteredAudience = useMemo(() => {
    const q = audSearch.trim().toLowerCase();
    if (!q) return audience;
    return audience.filter((u) =>
      `${u.name} ${u.faculty_code || ""} ${u.role} ${u.campus_code || ""}`.toLowerCase().includes(q)
    );
  }, [audience, audSearch]);

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault();
    setFormErr(null);
    if (!title.trim() || !body.trim()) {
      setFormErr("Title and Message Body are required.");
      return;
    }
    if (targetMode === "ROLES" && targetRoles.length === 0) {
      setFormErr("Select at least one role.");
      return;
    }
    if (targetMode === "SELECTED_USERS" && targetUserIds.length === 0) {
      setFormErr("Select at least one recipient.");
      return;
    }
    setSaving(true);
    try {
      const res = await apiRequest<{ message?: string }>("/broadcasts", {
        method: "POST",
        body: JSON.stringify({
          campus_id: effectiveFormCampus ? Number(effectiveFormCampus) : null,
          title: title.trim(),
          body: body.trim(),
          category,
          target_mode: targetMode,
          target_roles: targetMode === "ROLES" ? targetRoles : [],
          target_user_ids: targetMode === "SELECTED_USERS" ? targetUserIds : [],
          target_url: targetUrl,
          dispatch_mode: dispatchMode,
          ...(dispatchMode === "SCHEDULED"
            ? { scheduled_date: schedDate, scheduled_time: schedTime }
            : {}),
        }),
      });
      setTitle("");
      setBody("");
      setTargetUserIds([]);
      setDispatchMode("NOW");
      setDrawerOpen(false);
      setBanner({ type: "ok", text: res.message || "Broadcast created." });
      await loadData();
    } catch (err) {
      setFormErr(err instanceof ApiError ? err.message : "Failed to save broadcast.");
    } finally {
      setSaving(false);
    }
  }

  async function handleSendNow(id: number) {
    setActionBusyId(id);
    setBanner(null);
    try {
      const res = await apiRequest<{ message?: string }>(`/broadcasts/${id}/send-now`, {
        method: "POST",
      });
      setBanner({ type: "ok", text: res.message || "Broadcast dispatched." });
      await loadData();
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof ApiError ? err.message : "Dispatch failed.",
      });
    } finally {
      setActionBusyId(null);
    }
  }

  async function handleCancel(id: number) {
    setActionBusyId(id);
    setBanner(null);
    try {
      const res = await apiRequest<{ message?: string }>(`/broadcasts/${id}/cancel`, {
        method: "POST",
      });
      setBanner({ type: "ok", text: res.message || "Scheduled notification cancelled." });
      await loadData();
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof ApiError ? err.message : "Cancel failed.",
      });
    } finally {
      setActionBusyId(null);
    }
  }

  if (loading || !user) {
    return <LoadingState label="Loading Push Broadcast Console..." />;
  }

  return (
    <AppShell
      user={user}
      title="Announcements"
      subtitle="Send instant or scheduled alerts to wings, roles, or selected staff"
      headerActions={
        <div className="flex flex-wrap items-center gap-1.5">
          <button
            type="button"
            onClick={() => {
              setFormErr(null);
              const multiFirst =
                user?.wing_restricted_campus_ids && user.wing_restricted_campus_ids.length > 0
                  ? String(user.wing_restricted_campus_ids[0])
                  : "";
              setCampusId(restrictedCampusId ? String(restrictedCampusId) : filterCampusId || multiFirst);
              setDrawerOpen(true);
            }}
            className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile"
          >
            <Plus className="w-3.5 h-3.5" />
            New Custom Push
          </button>
        </div>
      }
    >
      <div className="w-full space-y-4">
        {banner && (
          <div
            role={banner.type === "err" ? "alert" : "status"}
            className={`px-3.5 py-2.5 rounded-lg border text-xs font-semibold flex items-center gap-2 ${
              banner.type === "ok"
                ? "bg-[#99A637]/15 border-[#99A637] text-[#010440]"
                : "bg-rose-50 border-rose-200 text-rose-800"
            }`}
          >
            {banner.type === "ok" ? (
              <CheckCircle2 className="w-4 h-4 shrink-0 text-[#495113]" />
            ) : (
              <AlertTriangle className="w-4 h-4 shrink-0 text-rose-700" />
            )}
            <span>{banner.text}</span>
          </div>
        )}

        {/* Firebase & Web Push Live Status Strip */}
        <div className="card-clean rounded-xl bg-white px-4 py-3 flex flex-wrap items-center justify-between gap-3 text-xs tabular-nums">
          <div className="flex flex-wrap items-center gap-2">
            <span
              className={`px-2 py-0.5 rounded-lg border text-[10px] font-bold ${
                health?.is_fcm_configured
                  ? "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                  : "bg-amber-50 border-amber-300 text-amber-900"
              }`}
            >
              {health?.is_fcm_configured
                ? "Mobile Alerts Ready"
                : "Web Alerts Active · Mobile Pending"}
            </span>
            <span className="text-slate-700 inline-flex items-center gap-1">
              <Smartphone className="w-3.5 h-3.5 text-[#3B4FBF]" />
              <strong>{health?.total_active_devices ?? 0}</strong> devices ({health?.fcm_devices ?? 0}{" "}
              Mobile · {health?.web_push_devices ?? 0} Browser)
            </span>
            <span className="text-slate-600">
              · <strong>{health?.users_with_push ?? 0}</strong> push-enabled users
            </span>
          </div>
          <div className="flex flex-wrap items-center gap-2">
            <select
              value={effectiveFilterCampus}
              disabled={Boolean(restrictedCampusId)}
              onChange={(e) => setFilterCampusId(e.target.value)}
              className="px-2.5 py-1 border border-slate-200 rounded-lg bg-white text-xs font-semibold disabled:bg-[#F6F8FA]"
            >
              {!restrictedCampusId && <option value="">All Wings</option>}
              {campuses
                .filter((c) => !restrictedCampusId || c.id === restrictedCampusId)
                .map((c) => (
                  <option key={c.id} value={c.id}>
                    {c.code} — {c.name}
                  </option>
                ))}
            </select>
            <select
              value={filterStatus}
              onChange={(e) => setFilterStatus(e.target.value)}
              className="px-2.5 py-1 border border-slate-200 rounded-lg bg-white text-xs font-semibold"
            >
              <option value="ALL">All Status</option>
              <option value="SCHEDULED">Scheduled</option>
              <option value="SENT">Sent</option>
              <option value="CANCELLED">Cancelled</option>
            </select>
          </div>
        </div>

        {/* KPI Strip (OCS/DPR Flat White Cards) */}
        <div className="grid grid-cols-2 lg:grid-cols-4 gap-2.5 text-xs tabular-nums">
          <div className="p-3 card-clean rounded-xl bg-white">
            <div className="text-[10px] font-bold uppercase text-[#4B71BF]">Sent Broadcasts</div>
            <div className="text-lg font-bold text-[#010440] mt-0.5">{summary.sent_count}</div>
          </div>
          <div className="p-3 card-clean rounded-xl bg-white">
            <div className="text-[10px] font-bold uppercase text-[#3B4FBF]">Scheduled Queue</div>
            <div className="text-lg font-bold text-[#010440] mt-0.5">{summary.scheduled_count}</div>
          </div>
          <div className="p-3 card-clean rounded-xl bg-white">
            <div className="text-[10px] font-bold uppercase text-[#4B71BF]">Users Reached</div>
            <div className="text-lg font-bold text-[#010440] mt-0.5">{summary.total_recipients}</div>
          </div>
          <div className="p-3 card-clean rounded-xl bg-white">
            <div className="text-[10px] font-bold uppercase text-[#495113]">Push Delivered</div>
            <div className="text-lg font-bold text-[#010440] mt-0.5">{summary.total_delivered}</div>
          </div>
        </div>

        {/* Broadcast History */}
        <div className="card-clean rounded-xl bg-white overflow-hidden">
          <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-xs font-semibold flex items-center justify-between gap-2">
            <span>Custom Push Broadcast Log ({items.length})</span>
            <span className="text-[10px] font-medium text-slate-600">Auto-dispatch runs every minute (IST)</span>
          </div>

          {/* Mobile Stacked Cards */}
          <div className="sm:hidden divide-y divide-slate-100 text-xs">
            {items.length === 0 ? (
              <div className="p-8 text-center text-slate-600">
                No custom notifications yet. Tap &ldquo;New Custom Push&rdquo; to compose one.
              </div>
            ) : (
              items.map((b) => (
                <div key={`m-${b.id}`} className="p-3.5 space-y-2">
                  <div className="flex items-start justify-between gap-2">
                    <div className="min-w-0">
                      <span className="font-mono font-bold text-[#3B4FBF] text-[10px] mr-1.5">
                        {b.campus_code}
                      </span>
                      <span className="text-[10px] font-bold text-slate-600 uppercase">
                        {b.category}
                      </span>
                      <div className="font-bold text-[#010440] mt-0.5">{b.title}</div>
                    </div>
                    <span
                      className={`px-2 py-0.5 rounded-lg border text-[10px] font-bold shrink-0 ${
                        b.status === "SENT"
                          ? "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                          : b.status === "SCHEDULED"
                            ? "bg-[#3B4FBF]/10 border-[#3B4FBF] text-[#3B4FBF]"
                            : "bg-[#F6F8FA] border-slate-200 text-slate-600"
                      }`}
                    >
                      {b.status}
                    </span>
                  </div>
                  <p className="text-[11px] text-slate-700">{b.body}</p>
                  <div className="flex flex-wrap gap-x-3 gap-y-1 text-[10px] font-mono text-slate-600 tabular-nums">
                    <span>{b.status === "SENT" ? b.sent_at_ist : b.scheduled_for_ist || b.created_at_ist}</span>
                    <span>
                      {b.push_delivered_count}/{b.recipients_count} delivered
                    </span>
                  </div>
                  {b.status === "SCHEDULED" && (
                    <div className="flex gap-2 pt-1">
                      <button
                        type="button"
                        disabled={actionBusyId === b.id}
                        onClick={() => void handleSendNow(b.id)}
                        className="px-2.5 py-1 rounded-lg border-0 bg-[#3B4FBF] text-white text-[11px] font-semibold"
                      >
                        Send Now
                      </button>
                      <button
                        type="button"
                        disabled={actionBusyId === b.id}
                        onClick={() => void handleCancel(b.id)}
                        className="px-2.5 py-1 rounded-lg border border-slate-200 bg-white text-slate-700 text-[11px] font-semibold"
                      >
                        Cancel
                      </button>
                    </div>
                  )}
                </div>
              ))
            )}
          </div>

          {/* Desktop Table */}
          <div className="hidden sm:block overflow-x-auto ocs-scroll">
            <table className="w-full min-w-[820px] text-xs text-left tabular-nums">
              <thead className="bg-[#F6F8FA] text-[#010440] border-b border-slate-200 text-[11px]">
                <tr>
                  <th scope="col" className="px-3 py-2">Date / Time (IST)</th>
                  <th scope="col" className="px-3 py-2">Wing · Type</th>
                  <th scope="col" className="px-3 py-2">Title &amp; Message</th>
                  <th scope="col" className="px-3 py-2">Audience</th>
                  <th scope="col" className="px-3 py-2">Delivery</th>
                  <th scope="col" className="px-3 py-2">Status</th>
                  <th scope="col" className="px-3 py-2 text-right">Action</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {items.length === 0 ? (
                  <tr>
                    <td colSpan={7} className="px-3 py-10 text-center text-slate-600">
                      No custom notifications yet. Click &ldquo;New Custom Push&rdquo; to compose one.
                    </td>
                  </tr>
                ) : (
                  items.map((b) => (
                    <tr key={b.id} className="hover:bg-[#F6F8FA]">
                      <td className="px-3 py-2 font-mono text-[11px] whitespace-nowrap">
                        <div>
                          {b.status === "SENT"
                            ? b.sent_at_ist
                            : b.scheduled_for_ist || b.created_at_ist}
                        </div>
                        <div className="text-[10px] text-slate-600">{b.created_by_name}</div>
                      </td>
                      <td className="px-3 py-2 whitespace-nowrap">
                        <div className="font-mono font-bold text-[#3B4FBF]">{b.campus_code}</div>
                        <div className="text-[10px] text-slate-700">{b.category}</div>
                      </td>
                      <td className="px-3 py-2 max-w-[280px]">
                        <div className="font-semibold text-[#010440]">{b.title}</div>
                        <div className="text-[11px] text-slate-700 cell-2line">{b.body}</div>
                      </td>
                      <td className="px-3 py-2 text-[11px] whitespace-nowrap">
                        {b.target_mode === "ALL_WING"
                          ? "All in Wing"
                          : b.target_mode === "ROLES"
                            ? b.target_roles.join(", ")
                            : `${b.target_user_ids.length} selected`}
                      </td>
                      <td className="px-3 py-2 font-mono whitespace-nowrap">
                        {b.recipients_count} users · {b.push_delivered_count} push
                      </td>
                      <td className="px-3 py-2 whitespace-nowrap">
                        <span
                          className={`px-2 py-0.5 rounded-lg border text-[10px] font-bold ${
                            b.status === "SENT"
                              ? "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                              : b.status === "SCHEDULED"
                                ? "bg-[#3B4FBF]/10 border-[#3B4FBF] text-[#3B4FBF]"
                                : "bg-[#F6F8FA] border-slate-200 text-slate-600"
                          }`}
                        >
                          {b.status}
                        </span>
                      </td>
                      <td className="px-3 py-2 text-right whitespace-nowrap">
                        {b.status === "SCHEDULED" ? (
                          <div className="inline-flex items-center gap-1">
                            <button
                              type="button"
                              disabled={actionBusyId === b.id}
                              onClick={() => void handleSendNow(b.id)}
                              className="inline-flex items-center gap-1 px-2 py-1 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-[11px] font-semibold"
                            >
                              <Send className="w-3 h-3" />
                              Send Now
                            </button>
                            <button
                              type="button"
                              disabled={actionBusyId === b.id}
                              onClick={() => void handleCancel(b.id)}
                              className="inline-flex items-center gap-1 px-2 py-1 rounded-lg border border-slate-200 bg-white hover:border-rose-300 text-slate-700 hover:text-rose-700 text-[11px] font-semibold"
                            >
                              <XCircle className="w-3 h-3" />
                              Cancel
                            </button>
                          </div>
                        ) : (
                          <span className="text-[10px] font-mono text-slate-500">
                            {b.target_url}
                          </span>
                        )}
                      </td>
                    </tr>
                  ))
                )}
              </tbody>
            </table>
          </div>
        </div>
      </div>

      {/* Composer SideDrawer */}
      <SideDrawer
        open={drawerOpen}
        onClose={() => setDrawerOpen(false)}
        title="New Announcement"
        subtitle="Delivers via mobile alert, browser alert & in-app bell"
        widthClass="max-w-2xl"
      >
        <form onSubmit={handleSubmit} className="space-y-4 text-xs">
          {formErr && (
            <div role="alert" className="px-3 py-2 rounded-lg border border-rose-200 bg-rose-50 text-rose-800 font-semibold">
              {formErr}
            </div>
          )}

          {/* Live Phone Notification Preview */}
          <div className="p-3 rounded-lg bg-[#010440] text-white space-y-1">
            <div className="flex items-center justify-between text-[10px] text-[#CCD3D9] font-mono">
              <span className="inline-flex items-center gap-1">
                <BellRing className="w-3 h-3 text-[#99A637]" />
                PCP Academic Ops · {category}
              </span>
              <span>
                {dispatchMode === "SCHEDULED" ? `${schedDate} ${schedTime} IST` : "Now"}
              </span>
            </div>
            <div className="font-bold text-xs">{title.trim() || "Notification Title Preview"}</div>
            <div className="text-[11px] text-[#CCD3D9] line-clamp-2">
              {body.trim() || "Your custom message preview will appear here on teachers' mobile lock screens."}
            </div>
          </div>

          <div className="card-clean rounded-xl bg-white p-4 space-y-3">
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <label className="space-y-1">
                <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                  Wing Scope
                </span>
                <select
                  value={effectiveFormCampus}
                  disabled={Boolean(restrictedCampusId)}
                  onChange={(e) => {
                    setCampusId(e.target.value);
                    setTargetUserIds([]);
                  }}
                  className="w-full px-2.5 py-2 border border-slate-200 rounded-lg bg-white disabled:bg-[#F6F8FA]"
                >
                  {!restrictedCampusId &&
                    !(user?.wing_restricted_campus_ids && user.wing_restricted_campus_ids.length > 0) && (
                      <option value="">All Wings (Institute-Wide)</option>
                    )}
                  {campuses
                    .filter((c) => !restrictedCampusId || c.id === restrictedCampusId)
                    .map((c) => (
                      <option key={c.id} value={c.id}>
                        {c.code} — {c.name}
                      </option>
                    ))}
                </select>
              </label>

              <label className="space-y-1">
                <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                  Category
                </span>
                <select
                  value={category}
                  onChange={(e) => setCategory(e.target.value)}
                  className="w-full px-2.5 py-2 border border-slate-200 rounded-lg bg-white font-semibold"
                >
                  {CATEGORIES.map((c) => (
                    <option key={c} value={c}>
                      {c}
                    </option>
                  ))}
                </select>
              </label>
            </div>

            <label className="space-y-1 block">
              <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                Title * ({title.length}/120)
              </span>
              <input
                type="text"
                maxLength={120}
                required
                value={title}
                onChange={(e) => setTitle(e.target.value)}
                placeholder="e.g. Tomorrow Morning Assembly at 07:45 AM"
                className="w-full px-2.5 py-2 border border-slate-200 rounded-lg bg-white"
              />
            </label>

            <label className="space-y-1 block">
              <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                Message Body * ({body.length}/1000)
              </span>
              <textarea
                rows={4}
                maxLength={1000}
                required
                value={body}
                onChange={(e) => setBody(e.target.value)}
                placeholder="Write the exact message teachers & staff should receive..."
                className="w-full px-2.5 py-2 border border-slate-200 rounded-lg bg-white"
              />
            </label>

            <div className="space-y-1">
              <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                Tap Action Page (Role-Safe)
              </span>
              {(() => {
                const activeRoles =
                  targetMode === "ROLES"
                    ? targetRoles
                    : targetMode === "SELECTED_USERS"
                      ? Array.from(
                          new Set(
                            audience
                              .filter((u) => targetUserIds.includes(u.id))
                              .map((u) => u.role)
                          )
                        )
                      : ["ALL"];
                const isMixedAll = activeRoles.length === 0 || activeRoles.includes("ALL");
                const visibleLinks = TARGET_LINKS.filter(
                  (lk) =>
                    lk.roles.includes("ALL") ||
                    isMixedAll ||
                    activeRoles.some((r) => lk.roles.includes(r))
                );
                const safeVal = visibleLinks.some((lk) => lk.path === targetUrl) ? targetUrl : "AUTO";
                return (
                  <>
                    <FlatSelect
                      value={safeVal}
                      options={visibleLinks.map((lk) => ({
                        value: lk.path,
                        code: lk.path === "AUTO" ? "AUTO" : undefined,
                        label: lk.label,
                        sublabel: lk.sublabel,
                      }))}
                      placeholder="Auto — User's Own App Home"
                      searchable={visibleLinks.length > 6}
                      onChange={(val) => setTargetUrl(val || "AUTO")}
                    />
                    <span className="block text-[10px] text-slate-600">
                      Only pages allowed for the selected audience are shown. With{" "}
                      <strong>AUTO</strong>, each recipient opens their own authorized home page on tap.
                    </span>
                  </>
                );
              })()}
            </div>

            {/* Audience Selector */}
            <div className="space-y-2 pt-2 border-t border-slate-100">
              <span className="text-[10px] font-bold uppercase text-[#4B71BF] flex items-center gap-1">
                <Users className="w-3 h-3" />
                Audience Target
              </span>
              <div className="grid grid-cols-1 sm:grid-cols-3 gap-1.5">
                {(
                  [
                    { key: "ALL_WING", label: "Entire Wing" },
                    { key: "ROLES", label: "By Role" },
                    { key: "SELECTED_USERS", label: "Pick Users" },
                  ] as const
                ).map((opt) => (
                  <button
                    key={opt.key}
                    type="button"
                    onClick={() => setTargetMode(opt.key)}
                    className={`px-2 py-1.5 rounded-lg border text-[11px] font-semibold btn-tactile ${
                      targetMode === opt.key
                        ? "bg-[#3B4FBF]/[0.10] text-[#010440] border-[#3B4FBF]/35"
                        : "bg-white text-[#010440] border-slate-200"
                    }`}
                  >
                    {opt.label}
                  </button>
                ))}
              </div>

              {targetMode === "ROLES" && (
                <div className="flex flex-wrap gap-2 pt-1">
                  {ROLE_OPTIONS.map((ro) => {
                    const checked = targetRoles.includes(ro.code);
                    return (
                      <label
                        key={ro.code}
                        className={`inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg border cursor-pointer text-[11px] ${
                          checked
                            ? "bg-[#3B4FBF]/10 border-[#3B4FBF] text-[#010440] font-semibold"
                            : "bg-white border-slate-200 text-slate-700"
                        }`}
                      >
                        <input
                          type="checkbox"
                          checked={checked}
                          onChange={(e) =>
                            setTargetRoles((prev) =>
                              e.target.checked
                                ? [...prev, ro.code]
                                : prev.filter((x) => x !== ro.code)
                            )
                          }
                        />
                        {ro.label}
                      </label>
                    );
                  })}
                </div>
              )}

              {targetMode === "SELECTED_USERS" && (
                <div className="space-y-2 pt-1">
                  <input
                    type="text"
                    value={audSearch}
                    onChange={(e) => setAudSearch(e.target.value)}
                    placeholder="Search teacher/staff name, code, role..."
                    className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-[#F6F8FA]"
                  />
                  <div className="max-h-44 overflow-y-auto ocs-scroll border border-slate-200 rounded-lg divide-y divide-slate-100">
                    {filteredAudience.length === 0 ? (
                      <div className="p-3 text-center text-slate-600 text-[11px]">
                        No users match filter.
                      </div>
                    ) : (
                      filteredAudience.map((u) => {
                        const checked = targetUserIds.includes(u.id);
                        return (
                          <label
                            key={u.id}
                            className="flex items-center justify-between gap-2 px-2.5 py-1.5 hover:bg-[#F6F8FA] cursor-pointer text-[11px]"
                          >
                            <span className="flex items-center gap-2 min-w-0">
                              <input
                                type="checkbox"
                                checked={checked}
                                onChange={(e) =>
                                  setTargetUserIds((prev) =>
                                    e.target.checked
                                      ? [...prev, u.id]
                                      : prev.filter((x) => x !== u.id)
                                  )
                                }
                              />
                              <span className="truncate">
                                <strong>{u.name}</strong>{" "}
                                <span className="text-slate-600 font-mono">
                                  ({u.faculty_code || u.role})
                                </span>
                              </span>
                            </span>
                            <span
                              className={`text-[10px] font-mono font-bold shrink-0 px-1.5 py-0.5 rounded-lg border ${
                                u.devices_count > 0
                                  ? "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                                  : "bg-[#F6F8FA] border-slate-200 text-slate-500"
                              }`}
                            >
                              {u.devices_count > 0
                                ? `${u.devices_count} dev${u.has_fcm ? " · FCM" : ""}`
                                : "In-App"}
                            </span>
                          </label>
                        );
                      })
                    )}
                  </div>
                  <div className="text-[10px] text-slate-600">
                    Selected: <strong>{targetUserIds.length}</strong> recipient(s)
                  </div>
                </div>
              )}
            </div>

            {/* Dispatch Timing */}
            <div className="space-y-2 pt-2 border-t border-slate-100">
              <span className="text-[10px] font-bold uppercase text-[#4B71BF] flex items-center gap-1">
                <CalendarClock className="w-3 h-3" />
                Dispatch Timing (IST)
              </span>
              <div className="grid grid-cols-2 gap-1.5">
                <button
                  type="button"
                  onClick={() => setDispatchMode("NOW")}
                  className={`px-2 py-1.5 rounded-lg border text-[11px] font-semibold btn-tactile ${
                    dispatchMode === "NOW"
                      ? "bg-[#3B4FBF]/[0.10] text-[#010440] border-[#3B4FBF]/35"
                      : "bg-white text-[#010440] border-slate-200"
                  }`}
                >
                  Send Immediately
                </button>
                <button
                  type="button"
                  onClick={() => setDispatchMode("SCHEDULED")}
                  className={`px-2 py-1.5 rounded-lg border text-[11px] font-semibold btn-tactile ${
                    dispatchMode === "SCHEDULED"
                      ? "bg-[#3B4FBF]/[0.10] text-[#010440] border-[#3B4FBF]/35"
                      : "bg-white text-[#010440] border-slate-200"
                  }`}
                >
                  Schedule Date &amp; Time
                </button>
              </div>
              {dispatchMode === "SCHEDULED" && (
                <div className="grid grid-cols-2 gap-2">
                  <label className="space-y-1">
                    <span className="text-[10px] text-slate-600 block">Date</span>
                    <input
                      type="date"
                      required
                      value={schedDate}
                      onChange={(e) => setSchedDate(e.target.value)}
                      className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg font-mono bg-white"
                    />
                  </label>
                  <label className="space-y-1">
                    <span className="text-[10px] text-slate-600 block">Time (IST)</span>
                    <input
                      type="time"
                      required
                      value={schedTime}
                      onChange={(e) => setSchedTime(e.target.value)}
                      className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg font-mono bg-white"
                    />
                  </label>
                </div>
              )}
            </div>

            <div className="pt-3 border-t border-slate-100 flex items-center justify-end gap-2">
              <button
                type="button"
                onClick={() => setDrawerOpen(false)}
                className="px-3 py-1.5 rounded-lg border border-slate-200 bg-white text-xs font-semibold text-[#010440] btn-tactile"
              >
                Cancel
              </button>
              <button
                type="submit"
                disabled={saving}
                className="inline-flex items-center gap-1.5 px-4 py-1.5 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile disabled:opacity-60"
              >
                {dispatchMode === "SCHEDULED" ? (
                  <CalendarClock className="w-3.5 h-3.5" />
                ) : (
                  <Send className="w-3.5 h-3.5" />
                )}
                {saving
                  ? "Saving..."
                  : dispatchMode === "SCHEDULED"
                    ? "Schedule Push Broadcast"
                    : "Send Push Now"}
              </button>
            </div>
          </div>
        </form>
      </SideDrawer>
    </AppShell>
  );
}
