"use client";

import { useCallback, useEffect, useMemo, useState } from "react";
import { Building2, CheckCircle2, Clock, LayoutGrid, List, Lock, Search } from "lucide-react";
import { AppShell } from "@/components/AppShell";
import { SideDrawer } from "@/components/SideDrawer";
import { ApiError, apiRequest } from "@/lib/api";
import { useAuthGuard } from "@/lib/useAuthGuard";
import type { BootstrapData } from "@/lib/types";

interface FloorBuilding {
  id: number;
  campus_id: number;
  code: string;
  name: string;
}

interface FloorRoom {
  id: number;
  campus_id: number;
  building_id: number;
  room_no: string;
  room_type: string;
}

interface FloorTaskItem {
  id: number;
  faculty_id: number;
  faculty_code: string;
  faculty_name: string;
  campus_code: string;
  building_id: number | null;
  building_code: string | null;
  room_id: number | null;
  room_no: string | null;
  batch_display: string | null;
  short_class_label: string | null;
  subject: string | null;
  task_type: string;
  start_time: string;
  end_time: string;
  duration_minutes: number;
  can_log_now?: boolean;
  monitoring_log: {
    id: number;
    status: string;
    hui_activity: string;
    actual_in_time: string | null;
    actual_out_time: string | null;
    substitute_faculty_code: string | null;
    credit_minutes: number;
    student_count?: number | null;
    remark: string | null;
    is_locked: boolean;
  } | null;
}

export default function FloorQueuePage() {
  const { user, loading } = useAuthGuard({ permissions: ["floor_manager"] });
  const [meta, setMeta] = useState<BootstrapData | null>(null);
  const [campusId, setCampusId] = useState<number>(0);
  const [buildingId, setBuildingId] = useState<number>(0);
  const [timeWindow, setTimeWindow] = useState<string>("");
  const [onlyLive, setOnlyLive] = useState(false);
  const [viewMode, setViewMode] = useState<"rooms" | "list">("rooms");
  const [date, setDate] = useState("2026-12-08");
  const [search, setSearch] = useState("");
  const [queueFilter, setQueueFilter] = useState<"ALL" | "PENDING" | "LOGGED" | "LOCKED">("ALL");

  const [buildings, setBuildings] = useState<FloorBuilding[]>([]);
  const [rooms, setRooms] = useState<FloorRoom[]>([]);
  const [timeWindows, setTimeWindows] = useState<string[]>([]);
  const [liveTimeIst, setLiveTimeIst] = useState<string>("");
  const [tasks, setTasks] = useState<FloorTaskItem[]>([]);
  const [busy, setBusy] = useState(false);

  const [selectedTask, setSelectedTask] = useState<FloorTaskItem | null>(null);
  const [status, setStatus] = useState("HELD");
  const [huiActivity, setHuiActivity] = useState("AS_SCHEDULED");
  const [inTime, setInTime] = useState("");
  const [outTime, setOutTime] = useState("");
  const [substituteId, setSubstituteId] = useState("");
  const [studentCount, setStudentCount] = useState("");
  const [remark, setRemark] = useState("");
  const [feedback, setFeedback] = useState<string | null>(null);
  const [bannerMsg, setBannerMsg] = useState<string | null>(null);

  useEffect(() => {
    if (!user) return;
    apiRequest<{ success: boolean; data: BootstrapData }>("/meta/bootstrap")
      .then((res) => {
        setMeta(res.data);
        if (user.campus) {
          setCampusId(user.campus.id);
        } else if (res.data.campuses[0]) {
          setCampusId(res.data.campuses[0].id);
        }
      })
      .catch(() => {});
  }, [user]);

  const loadQueue = useCallback(async () => {
    setBusy(true);
    try {
      const qs = new URLSearchParams({ date });
      if (campusId > 0 && user?.role === "ADMIN_HEAD") qs.set("campus_id", String(campusId));
      if (buildingId > 0) qs.set("building_id", String(buildingId));
      if (timeWindow) qs.set("time_window", timeWindow);
      if (onlyLive) qs.set("only_live", "1");
      if (search.trim()) qs.set("search", search.trim());

      const res = await apiRequest<{
        success: boolean;
        data: {
          live_time_ist: string;
          buildings: FloorBuilding[];
          rooms: FloorRoom[];
          time_windows: string[];
          tasks: FloorTaskItem[];
        };
      }>(`/floor/queue?${qs.toString()}`);

      setLiveTimeIst(res.data.live_time_ist || "");
      setBuildings(res.data.buildings || []);
      setRooms(res.data.rooms || []);
      setTimeWindows(res.data.time_windows || []);
      setTasks(res.data.tasks || []);
    } finally {
      setBusy(false);
    }
  }, [date, campusId, buildingId, timeWindow, onlyLive, search, user?.role]);

  useEffect(() => {
    if (!user) return;
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) void loadQueue();
    });
    return () => {
      cancelled = true;
    };
  }, [user, loadQueue]);

  const stats = useMemo(() => {
    let logged = 0;
    let locked = 0;
    for (const t of tasks) {
      if (t.monitoring_log) {
        logged++;
        if (t.monitoring_log.is_locked) locked++;
      }
    }
    return { total: tasks.length, logged, pending: tasks.length - logged, locked };
  }, [tasks]);

  const visibleTasks = useMemo(() => {
    return tasks.filter((t) => {
      if (queueFilter === "PENDING") return !t.monitoring_log;
      if (queueFilter === "LOGGED") return Boolean(t.monitoring_log);
      if (queueFilter === "LOCKED") return Boolean(t.monitoring_log?.is_locked);
      return true;
    });
  }, [tasks, queueFilter]);

  const roomOccupancyCards = useMemo(() => {
    const byRoom = new Map<
      string,
      { key: string; buildingCode: string; roomNo: string; tasks: FloorTaskItem[] }
    >();
    for (const t of visibleTasks) {
      const bCode = t.building_code || "COMMON";
      const rNo = t.room_no || "COMMON";
      const k = `${bCode}::${rNo}`;
      const existing = byRoom.get(k);
      if (existing) {
        existing.tasks.push(t);
      } else {
        byRoom.set(k, { key: k, buildingCode: bCode, roomNo: rNo, tasks: [t] });
      }
    }
    return Array.from(byRoom.values()).sort((a, b) => a.key.localeCompare(b.key));
  }, [visibleTasks]);

  function openLogger(task: FloorTaskItem) {
    setSelectedTask(task);
    setStatus(task.monitoring_log?.status || "HELD");
    setHuiActivity(task.monitoring_log?.hui_activity || "AS_SCHEDULED");
    setInTime(task.monitoring_log?.actual_in_time || task.start_time);
    setOutTime(task.monitoring_log?.actual_out_time || task.end_time);
    setSubstituteId("");
    setStudentCount(task.monitoring_log?.student_count ? String(task.monitoring_log.student_count) : "");
    setRemark(task.monitoring_log?.remark || "");
    setFeedback(null);
  }

  async function submitLog(e: React.FormEvent) {
    e.preventDefault();
    if (!selectedTask) return;
    setFeedback(null);
    try {
      const res = await apiRequest<{ success: boolean; message?: string }>(
        `/floor/dpr-tasks/${selectedTask.id}/log`,
        {
          method: "POST",
          body: JSON.stringify({
            status,
            hui_activity: huiActivity,
            actual_in_time: inTime || null,
            actual_out_time: outTime || null,
            substitute_faculty_id: substituteId ? Number(substituteId) : null,
            student_count: studentCount ? Number(studentCount) : null,
            remark: remark || null,
          }),
        }
      );
      setSelectedTask(null);
      setBannerMsg(
        res.message || "Floor entry applied directly (No Admin Approval Needed)."
      );
      setTimeout(() => setBannerMsg(null), 4000);
      await loadQueue();
    } catch (err) {
      if (err instanceof ApiError) {
        setFeedback(err.message);
      } else {
        setFeedback("Failed to save monitoring entry.");
      }
    }
  }

  if (loading || !user) {
    return <div className="p-8 text-sm text-slate-500">Loading Floor Incharge Queue...</div>;
  }

  return (
    <AppShell
      user={user}
      title="Floor & House Incharge — Room & Arrival Monitor"
      subtitle="Room-wise faculty arrival tracker, live time-window filtering & instant direct approval"
      headerActions={
        <div className="flex items-center gap-1.5 w-full sm:w-auto">
          {liveTimeIst && (
            <span className="px-2.5 py-1.5 rounded-[4px] bg-[#F6F8FA] border border-[#CCD3D9] text-[11px] font-mono font-semibold text-[#010440] whitespace-nowrap tabular-nums">
              IST {liveTimeIst}
            </span>
          )}
          <input
            type="date"
            value={date}
            onChange={(e) => setDate(e.target.value)}
            className="flex-1 sm:flex-none sm:w-auto px-2.5 py-1.5 text-xs font-medium border border-[#CCD3D9] focus:border-[#3B4FBF] rounded-[4px] bg-white text-[#010440] tabular-nums"
          />
        </div>
      }
    >
      <div className="card-clean rounded-md p-3.5 mb-4 space-y-2.5 bg-white">
        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2 text-xs">
          {user.role === "ADMIN_HEAD" ? (
            <select
              aria-label="Filter Campus"
              value={campusId}
              onChange={(e) => {
                setCampusId(Number(e.target.value));
                setBuildingId(0);
                setTimeWindow("");
              }}
              className="w-full px-2.5 py-1.5 text-xs border border-[#CCD3D9] focus:border-[#3B4FBF] rounded-[4px] bg-white font-semibold text-[#010440]"
            >
              {(meta?.campuses || []).map((c) => (
                <option key={c.id} value={c.id}>
                  {c.code} — {c.name}
                </option>
              ))}
            </select>
          ) : (
            <div className="px-3 py-1.5 rounded-[4px] bg-[#010440] text-white text-xs font-bold flex items-center">
              Campus: {user.campus?.code}
            </div>
          )}

          <select
            aria-label="Filter Block or Building"
            value={buildingId}
            onChange={(e) => setBuildingId(Number(e.target.value))}
            className="w-full px-2.5 py-1.5 text-xs border border-[#CCD3D9] focus:border-[#3B4FBF] rounded-[4px] bg-white font-semibold text-[#010440]"
          >
            <option value={0}>All Blocks ({rooms.length} rooms)</option>
            {buildings.map((b) => (
              <option key={b.id} value={b.id}>
                {b.code} — {b.name}
              </option>
            ))}
          </select>

          <select
            aria-label="Filter Time Window"
            value={timeWindow}
            onChange={(e) => {
              setTimeWindow(e.target.value);
              setOnlyLive(false);
            }}
            className="w-full px-2.5 py-1.5 text-xs border border-[#CCD3D9] focus:border-[#3B4FBF] rounded-[4px] bg-white font-medium text-[#010440] tabular-nums"
          >
            <option value="">All Time Windows ({timeWindows.length})</option>
            {timeWindows.map((tw) => (
              <option key={tw} value={tw}>
                Slot {tw}
              </option>
            ))}
          </select>

          <div className="relative min-w-0">
            <Search className="w-3.5 h-3.5 text-[#4B71BF] absolute left-2.5 top-2" />
            <input
              type="text"
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder="Faculty, room (B4-09), batch..."
              className="w-full pl-8 pr-3 py-1.5 text-xs border border-[#CCD3D9] focus:border-[#3B4FBF] rounded-[4px] bg-[#F6F8FA] focus:bg-white focus:outline-none"
            />
          </div>
        </div>

        <div className="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-[#CCD3D9]/50">
          <div className="flex flex-wrap items-center justify-start gap-1.5 tabular-nums">
            <button
              type="button"
              onClick={() => {
                setOnlyLive((v) => !v);
                setTimeWindow("");
              }}
              className={`inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-[4px] text-xs font-semibold whitespace-nowrap btn-tactile ${
                onlyLive
                  ? "bg-[#99A637] hover:bg-[#88942e] text-[#010440] border-0 font-bold"
                  : "bg-white text-[#010440] border border-[#CCD3D9] hover:border-[#3B4FBF]"
              }`}
            >
              <Clock className="w-3.5 h-3.5" />
              Live Now
            </button>

            {[
              { id: "ALL", label: `All (${stats.total})` },
              { id: "PENDING", label: `Pending (${stats.pending})` },
              { id: "LOGGED", label: `Logged (${stats.logged})` },
              { id: "LOCKED", label: `Locked (${stats.locked})` },
            ].map((f) => (
              <button
                key={f.id}
                type="button"
                onClick={() => setQueueFilter(f.id as typeof queueFilter)}
                className={`px-2.5 py-1.5 rounded-[4px] text-xs font-semibold border whitespace-nowrap btn-tactile ${
                  queueFilter === f.id
                    ? "bg-[#3B4FBF] text-white border-[#3B4FBF] hover:border-[#010440]"
                    : "bg-white text-[#010440] border-[#CCD3D9] hover:border-[#3B4FBF]"
                }`}
              >
                {f.label}
              </button>
            ))}
          </div>

          <div className="flex items-center justify-start gap-1.5">
            <button
              type="button"
              onClick={() => setViewMode("rooms")}
              className={`inline-flex items-center gap-1 px-2.5 py-1.5 rounded-[4px] text-xs font-semibold border whitespace-nowrap btn-tactile ${
                viewMode === "rooms"
                  ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                  : "bg-white text-[#010440] border-[#CCD3D9] hover:border-[#3B4FBF]"
              }`}
            >
              <LayoutGrid className="w-3.5 h-3.5" />
              Rooms ({roomOccupancyCards.length})
            </button>
            <button
              type="button"
              onClick={() => setViewMode("list")}
              className={`inline-flex items-center gap-1 px-2.5 py-1.5 rounded-[4px] text-xs font-semibold border whitespace-nowrap btn-tactile ${
                viewMode === "list"
                  ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                  : "bg-white text-[#010440] border-[#CCD3D9] hover:border-[#3B4FBF]"
              }`}
            >
              <List className="w-3.5 h-3.5" />
              Table ({visibleTasks.length})
            </button>
          </div>
        </div>

        <div className="text-[11px] text-[#010440] bg-[#99A637]/15 border border-[#99A637]/40 rounded-[4px] px-3 py-1.5 font-medium flex items-center gap-1.5">
          <Building2 className="w-3.5 h-3.5 text-[#010440] shrink-0" />
          Direct Approval Mode: Floor entries save directly once class starts (no premature logging before slot start).
        </div>
      </div>

      {bannerMsg && (
        <div className="mb-4 px-3.5 py-2 rounded-[4px] bg-[#99A637]/15 border border-[#99A637]/50 text-xs font-semibold text-[#010440]">
          {bannerMsg}
        </div>
      )}

      {busy ? (
        <div className="p-10 text-center text-sm text-slate-500">Loading room &amp; teacher queue...</div>
      ) : visibleTasks.length === 0 ? (
        <div className="card-clean rounded-md p-10 text-center text-xs text-slate-500">
          No active room assignments match your current floor / time-window / teacher filter.
        </div>
      ) : viewMode === "rooms" ? (
        <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3">
          {roomOccupancyCards.slice(0, 60).map((roomGroup) => (
            <div key={roomGroup.key} className="card-clean rounded-md overflow-hidden flex flex-col">
              <div className="px-3.5 py-2 bg-[#010440] text-white flex items-center justify-between">
                <span className="font-mono text-xs font-bold">
                  {roomGroup.buildingCode} · Room {roomGroup.roomNo}
                </span>
                <span className="text-[10px] font-mono text-[#CCD3D9] tabular-nums">
                  {roomGroup.tasks.length} slot(s)
                </span>
              </div>
              <div className="divide-y divide-[#CCD3D9]/50 bg-white">
                {roomGroup.tasks.map((t) => {
                  const locked = Boolean(t.monitoring_log?.is_locked);
                  const blockedPremature = t.can_log_now === false && user.role !== "ADMIN_HEAD";
                  const isOk = t.monitoring_log?.status === "HELD";
                  const isIssue =
                    t.monitoring_log &&
                    ["NAHI_HUA", "CANCELLED"].includes(t.monitoring_log.status);
                  return (
                    <div key={t.id} className="p-3 space-y-1.5">
                      <div className="flex items-center justify-between gap-2">
                        <span className="font-mono text-xs font-bold text-[#3B4FBF] tabular-nums">
                          {t.start_time}–{t.end_time}
                        </span>
                        <span className="text-[10px] font-semibold px-2 py-0.5 rounded-[4px] bg-[#F6F8FA] border border-[#CCD3D9] text-[#010440]">
                          {t.short_class_label || t.task_type}
                        </span>
                      </div>

                      <div className="flex items-center gap-2 min-w-0">
                        <span className="font-mono text-xs font-bold px-2 py-0.5 rounded-[4px] bg-[#F6F8FA] border border-[#CCD3D9] text-[#010440] shrink-0">
                          {t.faculty_code}
                        </span>
                        <span className="text-xs font-semibold text-[#010440] truncate">
                          {t.faculty_name}
                        </span>
                      </div>

                      <div className="flex items-center justify-between gap-2 pt-1">
                        {t.monitoring_log ? (
                          <span
                            className={`inline-flex items-center gap-1 px-2 py-0.5 rounded-[4px] border text-[11px] font-semibold tabular-nums ${
                              isOk
                                ? "bg-[#99A637]/15 border-[#99A637]/50 text-[#010440]"
                                : isIssue
                                ? "bg-rose-50 border-rose-200 text-rose-800"
                                : "bg-amber-50 border-amber-200 text-amber-900"
                            }`}
                          >
                            {locked ? (
                              <Lock className="w-3 h-3 text-slate-600" />
                            ) : (
                              <CheckCircle2 className="w-3 h-3 text-[#99A637]" />
                            )}
                            {t.monitoring_log.status} · In{" "}
                            <strong>{t.monitoring_log.actual_in_time || "—"}</strong>
                          </span>
                        ) : (
                          <span className="px-2 py-0.5 rounded-[4px] bg-amber-50 border border-amber-200 text-[11px] font-semibold text-amber-900">
                            {blockedPremature ? `Upcoming (${t.start_time})` : "Arrival Pending"}
                          </span>
                        )}

                        <button
                          type="button"
                          disabled={blockedPremature || (locked && user.role !== "ADMIN_HEAD")}
                          onClick={() => openLogger(t)}
                          className="px-2.5 py-1 rounded-[4px] bg-[#3B4FBF] hover:bg-[#010440] text-white border border-[#3B4FBF] hover:border-[#010440] text-[11px] font-semibold whitespace-nowrap btn-tactile disabled:opacity-50 disabled:cursor-not-allowed"
                        >
                          {blockedPremature
                            ? `Starts ${t.start_time}`
                            : locked && user.role !== "ADMIN_HEAD"
                            ? "Locked"
                            : t.monitoring_log
                            ? "Update"
                            : "Apply"}
                        </button>
                      </div>
                    </div>
                  );
                })}
              </div>
            </div>
          ))}
        </div>
      ) : (
        <>
          {/* Desktop Compact Horizontal-Scroll Queue Table */}
          <div className="hidden md:block card-clean rounded-md overflow-hidden bg-white">
            <div className="overflow-x-auto ocs-scroll">
              <table className="w-full min-w-[940px] text-xs text-left tabular-nums">
                <thead className="bg-[#010440] text-white text-[10px] uppercase tracking-wider">
                  <tr>
                    <th className="px-3 py-2.5 whitespace-nowrap">Slot</th>
                    <th className="px-3 py-2.5 whitespace-nowrap">Faculty</th>
                    <th className="px-3 py-2.5 whitespace-nowrap">Block &amp; Room</th>
                    <th className="px-3 py-2.5 whitespace-nowrap">Batch / Work</th>
                    <th className="px-3 py-2.5 whitespace-nowrap">Floor Status</th>
                    <th className="px-3 py-2.5 whitespace-nowrap text-right">Action</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[#CCD3D9]/60">
                  {visibleTasks.slice(0, 120).map((t) => {
                    const locked = Boolean(t.monitoring_log?.is_locked);
                    const blockedPremature = t.can_log_now === false && user.role !== "ADMIN_HEAD";
                    const isOk = t.monitoring_log?.status === "HELD";
                    const isIssue =
                      t.monitoring_log &&
                      ["NAHI_HUA", "CANCELLED"].includes(t.monitoring_log.status);
                    return (
                      <tr key={t.id} className="hover:bg-[#F6F8FA]">
                        <td className="px-3 py-2 font-mono font-bold text-[#3B4FBF] whitespace-nowrap">
                          {t.start_time}–{t.end_time}
                        </td>
                        <td className="px-3 py-2">
                          <div className="cell-2line max-w-[200px]">
                            <span className="font-mono font-bold text-[#010440]">
                              {t.faculty_code}
                            </span>{" "}
                            {t.faculty_name}
                          </div>
                        </td>
                        <td className="px-3 py-2 whitespace-nowrap">
                          {t.building_code || "—"} · <strong>{t.room_no || "COMMON"}</strong>
                        </td>
                        <td className="px-3 py-2">
                          <div className="cell-2line max-w-[210px]">
                            {t.batch_display || t.short_class_label || t.task_type}
                          </div>
                        </td>
                        <td className="px-3 py-2 whitespace-nowrap">
                          {t.monitoring_log ? (
                            <span
                              className={`inline-flex items-center gap-1 px-2 py-0.5 rounded-[4px] border text-[11px] font-semibold ${
                                isOk
                                  ? "bg-[#99A637]/15 border-[#99A637]/50 text-[#010440]"
                                  : isIssue
                                  ? "bg-rose-50 border-rose-200 text-rose-800"
                                  : "bg-amber-50 border-amber-200 text-amber-900"
                              }`}
                            >
                              {t.monitoring_log.status} · {t.monitoring_log.actual_in_time || "—"} (
                              {t.monitoring_log.credit_minutes}m)
                            </span>
                          ) : (
                            <span className="px-2 py-0.5 rounded-[4px] bg-amber-50 border border-amber-200 text-[11px] font-semibold text-amber-900">
                              {blockedPremature ? `Upcoming (${t.start_time})` : "Pending Log"}
                            </span>
                          )}
                        </td>
                        <td className="px-3 py-2 text-right whitespace-nowrap">
                          <button
                            type="button"
                            disabled={blockedPremature || (locked && user.role !== "ADMIN_HEAD")}
                            onClick={() => openLogger(t)}
                            className="px-2.5 py-1 rounded-[4px] border border-[#3B4FBF] hover:border-[#010440] bg-[#3B4FBF] hover:bg-[#010440] text-white text-[11px] font-semibold btn-tactile disabled:opacity-50 disabled:cursor-not-allowed"
                          >
                            {blockedPremature
                              ? `Starts ${t.start_time}`
                              : locked && user.role !== "ADMIN_HEAD"
                              ? "Locked"
                              : t.monitoring_log
                              ? "Update"
                              : "Apply Log"}
                          </button>
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
          </div>

          {/* Mobile Card List View */}
          <div className="md:hidden grid grid-cols-1 gap-2.5">
            {visibleTasks.slice(0, 60).map((t) => {
              const locked = Boolean(t.monitoring_log?.is_locked);
              const blockedPremature = t.can_log_now === false && user.role !== "ADMIN_HEAD";
              const isOk = t.monitoring_log?.status === "HELD";
              const isIssue =
                t.monitoring_log &&
                ["NAHI_HUA", "CANCELLED"].includes(t.monitoring_log.status);
              return (
                <div key={t.id} className="card-clean rounded-md p-3 bg-white space-y-2">
                  <div className="flex items-center justify-between gap-2">
                    <span className="font-mono text-xs font-bold text-[#3B4FBF] tabular-nums">
                      {t.start_time}–{t.end_time}
                    </span>
                    <span className="text-[11px] font-semibold px-2 py-0.5 rounded-[4px] bg-[#F6F8FA] border border-[#CCD3D9] text-[#010440]">
                      {t.building_code || "—"} · {t.room_no || "COMMON"}
                    </span>
                  </div>
                  <div className="flex items-center gap-2 text-xs">
                    <span className="font-mono font-bold text-[#3B4FBF]">{t.faculty_code}</span>
                    <span className="font-semibold text-[#010440] truncate">{t.faculty_name}</span>
                  </div>
                  <div className="text-xs text-slate-600 truncate">
                    {t.batch_display || t.short_class_label || t.task_type}
                  </div>
                  <div className="pt-2 border-t border-[#CCD3D9]/45 flex items-center justify-between gap-2">
                    {t.monitoring_log ? (
                      <span
                        className={`inline-flex items-center gap-1 px-2 py-0.5 rounded-[4px] border text-[11px] font-semibold tabular-nums ${
                          isOk
                            ? "bg-[#99A637]/15 border-[#99A637]/50 text-[#010440]"
                            : isIssue
                            ? "bg-rose-50 border-rose-200 text-rose-800"
                            : "bg-amber-50 border-amber-200 text-amber-900"
                        }`}
                      >
                        {t.monitoring_log.status} · {t.monitoring_log.credit_minutes}m
                      </span>
                    ) : (
                      <span className="px-2 py-0.5 rounded-[4px] bg-amber-50 border border-amber-200 text-[11px] text-amber-900 font-semibold">
                        {blockedPremature ? `Starts ${t.start_time}` : "Pending Log"}
                      </span>
                    )}

                    <button
                      type="button"
                      disabled={blockedPremature || (locked && user.role !== "ADMIN_HEAD")}
                      onClick={() => openLogger(t)}
                      className="px-3 py-1.5 rounded-[4px] border border-[#3B4FBF] hover:border-[#010440] bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold whitespace-nowrap btn-tactile disabled:opacity-50"
                    >
                      {blockedPremature
                        ? `Wait ${t.start_time}`
                        : locked && user.role !== "ADMIN_HEAD"
                        ? "Locked"
                        : "Apply Log"}
                    </button>
                  </div>
                </div>
              );
            })}
          </div>
        </>
      )}

      <SideDrawer
        open={Boolean(selectedTask)}
        onClose={() => setSelectedTask(null)}
        title={
          selectedTask
            ? `${selectedTask.faculty_code} · ${
                selectedTask.short_class_label || selectedTask.task_type
              }`
            : "Log Arrival & Class Execution"
        }
        subtitle={
          selectedTask
            ? `Room ${selectedTask.room_no || "COMMON"} · ${selectedTask.start_time}–${
                selectedTask.end_time
              }`
            : undefined
        }
      >
        {selectedTask && (
          <form onSubmit={submitLog} className="card-clean rounded-md p-4 bg-white space-y-4">
            <div>
              <label className="block text-xs font-semibold text-[#010440] mb-1.5">
                Class Status
              </label>
              <div className="grid grid-cols-2 gap-2">
                {[
                  { id: "HELD", label: "Held" },
                  { id: "NAHI_HUA", label: "Not Held" },
                  { id: "CHHUTTI", label: "On Leave" },
                  { id: "CANCELLED", label: "Cancelled" },
                ].map((opt) => (
                  <button
                    key={opt.id}
                    type="button"
                    onClick={() => setStatus(opt.id)}
                    className={`py-2 px-3 rounded-[4px] text-xs font-semibold border btn-tactile ${
                      status === opt.id
                        ? "bg-[#3B4FBF] text-white border-[#3B4FBF] hover:border-[#010440]"
                        : "bg-white text-[#010440] border-[#CCD3D9] hover:border-[#3B4FBF]"
                    }`}
                  >
                    {opt.label}
                  </button>
                ))}
              </div>
            </div>

            <div className="grid grid-cols-2 gap-3">
              <div>
                <label className="block text-xs font-semibold text-[#010440] mb-1">
                  Execution Activity
                </label>
                <select
                  value={huiActivity}
                  onChange={(e) => setHuiActivity(e.target.value)}
                  className="w-full px-2.5 py-2 text-xs border border-[#CCD3D9] rounded-lg bg-white"
                >
                  <option value="AS_SCHEDULED">As Scheduled</option>
                  <option value="ARRANGEMENT">Arrangement (Substitute)</option>
                  <option value="TEST">Test Duty</option>
                  <option value="SELF_STUDY">Self Study (0 credit)</option>
                  <option value="OTHER">Other Activity</option>
                </select>
              </div>
              <div>
                <label className="block text-xs font-semibold text-[#010440] mb-1">
                  Substitute (Optional)
                </label>
                <select
                  value={substituteId}
                  onChange={(e) => setSubstituteId(e.target.value)}
                  className="w-full px-2.5 py-2 text-xs border border-[#CCD3D9] rounded-lg bg-white"
                >
                  <option value="">-- None --</option>
                  {(meta?.faculty || []).map((f) => (
                    <option key={f.id} value={f.id}>
                      {f.faculty_code} — {f.name}
                    </option>
                  ))}
                </select>
              </div>
            </div>

            <div className="grid grid-cols-3 gap-2.5">
              <div>
                <label className="block text-xs font-semibold text-[#010440] mb-1">
                  Arrival In
                </label>
                <input
                  type="time"
                  value={inTime}
                  onChange={(e) => setInTime(e.target.value)}
                  className="w-full px-2.5 py-2 text-xs border border-[#CCD3D9] rounded-lg tabular-nums"
                />
              </div>
              <div>
                <label className="block text-xs font-semibold text-[#010440] mb-1">
                  Actual Out
                </label>
                <input
                  type="time"
                  value={outTime}
                  onChange={(e) => setOutTime(e.target.value)}
                  className="w-full px-2.5 py-2 text-xs border border-[#CCD3D9] rounded-lg tabular-nums"
                />
              </div>
              <div>
                <label className="block text-xs font-semibold text-[#010440] mb-1">
                  Students
                </label>
                <input
                  type="number"
                  min={0}
                  value={studentCount}
                  onChange={(e) => setStudentCount(e.target.value)}
                  placeholder="Count"
                  className="w-full px-2.5 py-2 text-xs border border-[#CCD3D9] rounded-lg tabular-nums"
                />
              </div>
            </div>

            <div>
              <label className="block text-xs font-semibold text-[#010440] mb-1">
                Remark (Optional)
              </label>
              <input
                type="text"
                value={remark}
                onChange={(e) => setRemark(e.target.value)}
                placeholder="e.g. Arrived 5m after bell / arrangement taken"
                className="w-full px-2.5 py-2 text-xs border border-[#CCD3D9] rounded-lg"
              />
            </div>

            {feedback && (
              <div className="p-2.5 rounded-lg bg-rose-50 border border-rose-200 text-xs text-rose-700 font-medium">
                {feedback}
              </div>
            )}

            <div className="flex justify-end gap-2 pt-2">
              <button
                type="button"
                onClick={() => setSelectedTask(null)}
                className="px-4 py-2 text-xs font-semibold border border-[#CCD3D9] hover:border-[#3B4FBF] bg-white rounded-[4px] btn-tactile"
              >
                Cancel
              </button>
              <button
                type="submit"
                className="px-4 py-2 text-xs font-semibold bg-[#3B4FBF] hover:bg-[#010440] text-white border border-[#3B4FBF] hover:border-[#010440] rounded-[4px] btn-tactile"
              >
                Apply Directly
              </button>
            </div>
          </form>
        )}
      </SideDrawer>
    </AppShell>
  );
}
