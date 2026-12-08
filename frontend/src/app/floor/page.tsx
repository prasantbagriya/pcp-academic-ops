"use client";

import { useCallback, useEffect, useMemo, useState } from "react";
import { Building2, CheckCircle2, Clock, LayoutGrid, List, Lock, Search, X } from "lucide-react";
import { AppShell } from "@/components/AppShell";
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
  const { user, loading } = useAuthGuard(["ADMIN_HEAD", "FLOOR_INCHARGE"]);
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
        <div className="flex items-center gap-2">
          {liveTimeIst && (
            <span className="px-2.5 py-1 rounded-lg bg-[#F6F8FA] border border-[#CCD3D9] text-[11px] font-mono font-semibold text-[#010440] tabular-nums">
              IST {liveTimeIst}
            </span>
          )}
          <input
            type="date"
            value={date}
            onChange={(e) => setDate(e.target.value)}
            className="px-2.5 py-1.5 text-xs font-medium border border-[#CCD3D9] rounded-lg bg-white text-[#010440] tabular-nums"
          />
        </div>
      }
    >
      <div className="card-clean rounded-xl p-3.5 mb-4 space-y-3">
        <div className="flex flex-wrap items-center justify-between gap-2">
          <div className="flex flex-wrap items-center gap-2">
            {user.role === "ADMIN_HEAD" ? (
              <select
                value={campusId}
                onChange={(e) => {
                  setCampusId(Number(e.target.value));
                  setBuildingId(0);
                  setTimeWindow("");
                }}
                className="w-full sm:w-auto max-w-full px-3 py-2 text-xs border border-[#CCD3D9] rounded-lg bg-white font-semibold text-[#010440]"
              >
                {(meta?.campuses || []).map((c) => (
                  <option key={c.id} value={c.id}>
                    {c.code} — {c.name}
                  </option>
                ))}
              </select>
            ) : (
              <span className="px-3 py-1.5 rounded-lg bg-[#010440] text-white text-xs font-bold">
                Campus: {user.campus?.code}
              </span>
            )}

            <select
              value={timeWindow}
              onChange={(e) => {
                setTimeWindow(e.target.value);
                setOnlyLive(false);
              }}
              className="w-full sm:w-auto max-w-full px-3 py-2 text-xs border border-[#CCD3D9] rounded-lg bg-white font-medium text-[#010440] tabular-nums"
            >
              <option value="">All Time Windows ({timeWindows.length})</option>
              {timeWindows.map((tw) => (
                <option key={tw} value={tw}>
                  Slot {tw}
                </option>
              ))}
            </select>

            <button
              type="button"
              onClick={() => {
                setOnlyLive((v) => !v);
                setTimeWindow("");
              }}
              className={`inline-flex items-center gap-1.5 px-3 py-2 rounded-lg text-xs font-semibold border btn-tactile ${
                onlyLive
                  ? "bg-[#99A637] text-[#010440] border-[#99A637]"
                  : "bg-white text-[#010440] border-[#CCD3D9] hover:border-[#3B4FBF]"
              }`}
            >
              <Clock className="w-3.5 h-3.5" />
              Live Now
            </button>
          </div>

          <div className="flex items-center gap-1.5">
            <button
              type="button"
              onClick={() => setViewMode("rooms")}
              className={`inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg text-xs font-semibold border btn-tactile ${
                viewMode === "rooms"
                  ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                  : "bg-white text-[#010440] border-[#CCD3D9]"
              }`}
            >
              <LayoutGrid className="w-3.5 h-3.5" />
              Rooms ({roomOccupancyCards.length})
            </button>
            <button
              type="button"
              onClick={() => setViewMode("list")}
              className={`inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg text-xs font-semibold border btn-tactile ${
                viewMode === "list"
                  ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                  : "bg-white text-[#010440] border-[#CCD3D9]"
              }`}
            >
              <List className="w-3.5 h-3.5" />
              List ({visibleTasks.length})
            </button>
          </div>
        </div>

        {/* Building / Floor Filter Pills */}
        {buildings.length > 0 && (
          <div className="flex flex-nowrap sm:flex-wrap overflow-x-auto ocs-scroll items-center gap-1.5 pb-1 sm:pb-0">
            <span className="shrink-0 whitespace-nowrap inline-flex items-center gap-1 text-[11px] font-semibold text-[#4B71BF] mr-1">
              <Building2 className="w-3.5 h-3.5" /> Floor / Block:
            </span>
            <button
              type="button"
              onClick={() => setBuildingId(0)}
              className={`shrink-0 whitespace-nowrap px-2.5 min-h-[34px] py-1 rounded-md text-[11px] font-semibold border btn-tactile ${
                buildingId === 0
                  ? "bg-[#010440] text-white border-[#010440]"
                  : "bg-white text-[#010440] border-[#CCD3D9]"
              }`}
            >
              All ({rooms.length} rooms)
            </button>
            {buildings.map((b) => (
              <button
                key={b.id}
                type="button"
                onClick={() => setBuildingId(b.id)}
                className={`shrink-0 whitespace-nowrap px-2.5 min-h-[34px] py-1 rounded-md text-[11px] font-semibold border btn-tactile ${
                  buildingId === b.id
                    ? "bg-[#010440] text-white border-[#010440]"
                    : "bg-white text-[#010440] border-[#CCD3D9]"
                }`}
              >
                {b.code}
              </button>
            ))}
          </div>
        )}

        <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2 pt-2 border-t border-[#CCD3D9]/50">
          <div className="relative flex-1 min-w-0">
            <Search className="w-3.5 h-3.5 text-[#4B71BF] absolute left-3 top-2.5" />
            <input
              type="text"
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder="Filter teacher code/name (RSZ), room no (B4-09), or batch..."
              className="w-full pl-8 pr-3 py-2 text-xs border border-[#CCD3D9] rounded-lg bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
            />
          </div>

          <div className="flex flex-nowrap sm:flex-wrap overflow-x-auto ocs-scroll gap-1.5 tabular-nums pb-1 sm:pb-0">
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
                className={`shrink-0 whitespace-nowrap px-3 min-h-[36px] py-1.5 rounded-lg text-xs font-semibold border btn-tactile ${
                  queueFilter === f.id
                    ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                    : "bg-white text-slate-600 border-[#CCD3D9] hover:border-[#4B71BF]"
                }`}
              >
                {f.label}
              </button>
            ))}
          </div>
        </div>

        <div className="text-[11px] text-[#010440] bg-[#99A637]/15 border border-[#99A637]/60 rounded-lg px-3 py-1.5 font-medium">
          Direct Approval Mode: Floor / House Incharge entries apply directly without Admin approval.
        </div>
      </div>

      {bannerMsg && (
        <div className="mb-4 px-4 py-2.5 rounded-xl bg-[#99A637]/20 border border-[#99A637] text-xs font-semibold text-[#010440]">
          {bannerMsg}
        </div>
      )}

      {busy ? (
        <div className="p-10 text-center text-sm text-slate-500">Loading room &amp; teacher queue...</div>
      ) : visibleTasks.length === 0 ? (
        <div className="card-clean rounded-xl p-10 text-center text-xs text-slate-500">
          No active room assignments match your current floor / time-window / teacher filter.
        </div>
      ) : viewMode === "rooms" ? (
        <div className="grid sm:grid-cols-2 lg:grid-cols-3 gap-3.5">
          {roomOccupancyCards.slice(0, 60).map((roomGroup) => (
            <div key={roomGroup.key} className="card-clean rounded-xl overflow-hidden flex flex-col">
              <div className="px-3.5 py-2.5 bg-[#010440] text-white flex items-center justify-between">
                <span className="font-mono text-xs font-bold">
                  {roomGroup.buildingCode} · Room {roomGroup.roomNo}
                </span>
                <span className="text-[10px] font-mono text-[#CCD3D9] tabular-nums">
                  {roomGroup.tasks.length} slot(s)
                </span>
              </div>
              <div className="divide-y divide-[#CCD3D9]/50">
                {roomGroup.tasks.map((t) => {
                  const locked = Boolean(t.monitoring_log?.is_locked);
                  return (
                    <div key={t.id} className="p-3 space-y-1.5">
                      <div className="flex items-center justify-between gap-2">
                        <span className="font-mono text-xs font-bold text-[#3B4FBF] tabular-nums">
                          {t.start_time}–{t.end_time}
                        </span>
                        <span className="text-[10px] font-bold px-2 py-0.5 rounded bg-[#99A637]/20 text-[#010440]">
                          {t.short_class_label || t.task_type}
                        </span>
                      </div>

                      <div className="flex items-center gap-2">
                        <span className="font-mono text-xs font-bold px-2 py-0.5 rounded bg-[#F6F8FA] border border-[#CCD3D9] text-[#010440]">
                          {t.faculty_code}
                        </span>
                        <span className="text-xs font-semibold text-[#010440] truncate">
                          {t.faculty_name}
                        </span>
                      </div>

                      <div className="flex items-center justify-between gap-2 pt-1">
                        {t.monitoring_log ? (
                          <span className="inline-flex items-center gap-1 text-[11px] font-semibold text-[#010440] tabular-nums">
                            {locked ? (
                              <Lock className="w-3 h-3 text-slate-600" />
                            ) : (
                              <CheckCircle2 className="w-3 h-3 text-[#99A637]" />
                            )}
                            {t.monitoring_log.status} · In{" "}
                            <strong>{t.monitoring_log.actual_in_time || "—"}</strong>
                          </span>
                        ) : (
                          <span className="text-[11px] font-semibold text-[#4B71BF]">
                            Arrival Pending
                          </span>
                        )}

                        <button
                          type="button"
                          onClick={() => openLogger(t)}
                          className="px-2.5 py-1 rounded-lg bg-[#3B4FBF] hover:bg-[#2d3fa6] text-white text-[11px] font-semibold btn-tactile"
                        >
                          {locked && user.role !== "ADMIN_HEAD"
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
        <div className="grid sm:grid-cols-2 lg:grid-cols-3 gap-3.5">
          {visibleTasks.slice(0, 60).map((t) => {
            const locked = Boolean(t.monitoring_log?.is_locked);
            return (
              <div
                key={t.id}
                className={`card-clean rounded-xl p-4 flex flex-col justify-between gap-3 ${
                  t.monitoring_log ? "border-[#99A637]/60" : ""
                }`}
              >
                <div>
                  <div className="flex items-center justify-between gap-2">
                    <span className="font-mono text-xs font-bold text-[#3B4FBF] tabular-nums">
                      {t.start_time} – {t.end_time}
                    </span>
                    <span className="text-[11px] font-bold px-2 py-0.5 rounded bg-[#99A637]/20 text-[#010440]">
                      {t.short_class_label || t.task_type}
                    </span>
                  </div>

                  <div className="mt-2.5 flex items-center gap-2">
                    <span className="font-mono font-bold text-sm px-2 py-0.5 rounded bg-[#F6F8FA] border border-[#CCD3D9] text-[#010440]">
                      {t.faculty_code}
                    </span>
                    <span className="text-xs font-semibold text-[#010440] truncate">
                      {t.faculty_name}
                    </span>
                  </div>

                  <div className="text-xs text-slate-500 mt-1.5">
                    {t.campus_code} · {t.building_code || "—"} · Room{" "}
                    <strong className="text-[#010440]">{t.room_no || "COMMON"}</strong>
                  </div>
                  <div className="text-xs text-slate-700 mt-1 truncate font-medium">
                    {t.batch_display || t.task_type}
                  </div>
                </div>

                <div className="pt-3 border-t border-[#CCD3D9]/45 flex items-center justify-between gap-2">
                  {t.monitoring_log ? (
                    <span className="inline-flex items-center gap-1 text-[11px] font-semibold text-[#010440] tabular-nums">
                      {locked ? (
                        <Lock className="w-3.5 h-3.5 text-slate-600" />
                      ) : (
                        <CheckCircle2 className="w-3.5 h-3.5 text-[#99A637]" />
                      )}
                      {t.monitoring_log.status} · In {t.monitoring_log.actual_in_time || "—"} (
                      {t.monitoring_log.credit_minutes}m)
                    </span>
                  ) : (
                    <span className="text-[11px] text-[#4B71BF] font-semibold">Pending Log</span>
                  )}

                  <button
                    type="button"
                    onClick={() => openLogger(t)}
                    className="px-3.5 py-2 rounded-lg bg-[#3B4FBF] hover:bg-[#2d3fa6] text-white text-xs font-semibold btn-tactile"
                  >
                    {locked && user.role !== "ADMIN_HEAD" ? "Locked" : "Apply Log"}
                  </button>
                </div>
              </div>
            );
          })}
        </div>
      )}

      {selectedTask && (
        <div
          className="fixed inset-0 z-50 bg-[#010440]/40 flex items-end sm:items-center justify-center p-0 sm:p-4"
          onClick={() => setSelectedTask(null)}
        >
          <form
            onSubmit={submitLog}
            onClick={(e) => e.stopPropagation()}
            className="bg-white rounded-t-2xl sm:rounded-2xl border border-[#CCD3D9] max-w-md w-full p-5 space-y-4"
          >
            <div className="flex items-start justify-between gap-3">
              <div>
                <h3 className="text-sm font-bold text-[#010440]">
                  {selectedTask.faculty_code} ·{" "}
                  {selectedTask.short_class_label || selectedTask.task_type}
                </h3>
                <p className="text-xs text-slate-500 mt-0.5 tabular-nums">
                  Room {selectedTask.room_no || "COMMON"} · {selectedTask.start_time}–
                  {selectedTask.end_time}
                </p>
              </div>
              <button
                type="button"
                onClick={() => setSelectedTask(null)}
                className="p-1.5 rounded-lg border border-[#CCD3D9] text-[#010440] hover:bg-[#F6F8FA]"
              >
                <X className="w-4 h-4" />
              </button>
            </div>

            <div>
              <label className="block text-xs font-semibold text-[#010440] mb-1.5">
                Class Status
              </label>
              <div className="grid grid-cols-2 gap-2">
                {[
                  { id: "HELD", label: "HELD (Hua)" },
                  { id: "NAHI_HUA", label: "Nahi Hua" },
                  { id: "CHHUTTI", label: "Chhutti" },
                  { id: "CANCELLED", label: "Cancelled" },
                ].map((opt) => (
                  <button
                    key={opt.id}
                    type="button"
                    onClick={() => setStatus(opt.id)}
                    className={`py-2 px-3 rounded-lg text-xs font-semibold border btn-tactile ${
                      status === opt.id
                        ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                        : "bg-white text-[#010440] border-[#CCD3D9]"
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
                  Hui Activity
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
                className="px-4 py-2 text-xs font-semibold border border-[#CCD3D9] bg-white rounded-lg"
              >
                Cancel
              </button>
              <button
                type="submit"
                className="px-4 py-2 text-xs font-semibold bg-[#3B4FBF] hover:bg-[#2d3fa6] text-white rounded-lg btn-tactile"
              >
                Apply Directly
              </button>
            </div>
          </form>
        </div>
      )}
    </AppShell>
  );
}
