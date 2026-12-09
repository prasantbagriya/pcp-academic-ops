"use client";

import { useCallback, useEffect, useMemo, useState } from "react";
import {
  AlertTriangle,
  BarChart3,
  Building2,
  CalendarDays,
  CheckCircle2,
  ChevronLeft,
  ChevronRight,
  Clock,
  LayoutGrid,
  List,
  Lock,
  LogOut,
  Search,
  ShieldCheck,
} from "lucide-react";
import { AppShell } from "@/components/AppShell";
import { LoadingState } from "@/components/LoadingState";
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
  floor_number?: number;
  floor_label?: string | null;
  batch_display: string | null;
  short_class_label: string | null;
  subject: string | null;
  task_type: string;
  start_time: string;
  end_time: string;
  duration_minutes: number;
  can_log_now?: boolean;
  is_prestart_window?: boolean;
  is_live_now?: boolean;
  has_ended?: boolean;
  exit_pending?: boolean;
  exit_required_now?: boolean;
  blocked_by_prior_task?: {
    id: number;
    room_no: string | null;
    time: string;
    label: string;
  } | null;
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
    entry_submitted_at?: string | null;
    exit_submitted_at?: string | null;
    missed_before_next_class?: boolean;
    is_locked: boolean;
  } | null;
}

interface FloorWeeklyKpis {
  total_assigned_slots: number;
  elapsed_slots: number;
  completed_submissions_count: number;
  not_submitted_count: number;
  missing_exit_count: number;
  missed_before_next_class_count: number;
  resolutions_raised_count: number;
  timing_objections_count: number;
  status_objections_count: number;
  schedule_objections_count: number;
  credit_disputes_count: number;
  approved_corrections_count: number;
  pending_objections_count: number;
  rejected_objections_count: number;
  compliance_rate_pct: number;
  accuracy_rate_pct: number;
}

interface FloorInchargeMeta {
  id: number;
  name: string;
  campus_code: string | null;
  building_code: string | null;
  floor_label: string;
  is_active: boolean;
}

interface FloorDailyRow {
  date: string;
  day_name: string;
  assigned_slots: number;
  submitted_complete: number;
  not_submitted: number;
  missing_exit: number;
  missed_before_next_class: number;
  resolutions_count: number;
  timing_objections_count: number;
}

interface FloorWeeklyReportPayload {
  viewer_mode: string;
  teacher_identities_redacted: boolean;
  week_start: string;
  week_end: string;
  week_label: string;
  selected_incharge: FloorInchargeMeta | null;
  kpis: FloorWeeklyKpis;
  daily_rows: FloorDailyRow[];
  floor_incharges_comparison: Array<{
    incharge: FloorInchargeMeta;
    kpis: FloorWeeklyKpis;
  }>;
}

function getTodayIstYmd(): string {
  try {
    return new Intl.DateTimeFormat("en-CA", {
      timeZone: "Asia/Kolkata",
      year: "numeric",
      month: "2-digit",
      day: "2-digit",
    }).format(new Date());
  } catch {
    return "2026-12-09";
  }
}

function shiftDateYmd(baseYmd: string, deltaDays: number): string {
  const [y, m, d] = baseYmd.split("-").map(Number);
  if (!y || !m || !d) return baseYmd;
  const dt = new Date(Date.UTC(y, m - 1, d + deltaDays));
  return dt.toISOString().slice(0, 10);
}

export default function FloorQueuePage() {
  const { user, loading } = useAuthGuard({ permissions: ["floor_manager"] });
  const [activeTab, setActiveTab] = useState<"queue" | "weekly_report">("queue");

  const [meta, setMeta] = useState<BootstrapData | null>(null);
  const [campusId, setCampusId] = useState<number>(0);
  const [buildingId, setBuildingId] = useState<number>(0);
  const [floorLabel, setFloorLabel] = useState<string>("ALL");
  const [timeWindow, setTimeWindow] = useState<string>("");
  const [onlyLive, setOnlyLive] = useState(false);
  const [includeCompleted, setIncludeCompleted] = useState(false);
  const [viewMode, setViewMode] = useState<"rooms" | "list">("rooms");
  const [date, setDate] = useState<string>(() => getTodayIstYmd());
  const [search, setSearch] = useState("");
  const [queueFilter, setQueueFilter] = useState<
    "ALL" | "PENDING" | "EXIT_PENDING" | "LOGGED" | "LOCKED"
  >("ALL");

  const [buildings, setBuildings] = useState<FloorBuilding[]>([]);
  const [floorOptions, setFloorOptions] = useState<string[]>([]);
  const [stationedScope, setStationedScope] = useState<{
    campus_code?: string | null;
    building_id?: number | null;
    building_code?: string | null;
    building_name?: string | null;
    floor_label?: string | null;
    is_locked_to_building?: boolean;
    is_locked_to_floor?: boolean;
  } | null>(null);
  const [queueSummary, setQueueSummary] = useState<{
    total_day_slots: number;
    completed_count: number;
    pending_exit_count: number;
    unsubmitted_overdue_count: number;
    visible_active_count: number;
  } | null>(null);
  const [liveWindowMode, setLiveWindowMode] = useState<string>("");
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

  // Weekly Accountability Report state
  const [reportDate, setReportDate] = useState<string>(() => getTodayIstYmd());
  const [selectedFloorUserId, setSelectedFloorUserId] = useState<number>(0);
  const [weeklyReport, setWeeklyReport] = useState<FloorWeeklyReportPayload | null>(null);
  const [reportBusy, setReportBusy] = useState(false);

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
      if (floorLabel && floorLabel !== "ALL") qs.set("floor_label", floorLabel);
      if (timeWindow) qs.set("time_window", timeWindow);
      if (onlyLive) qs.set("only_live", "1");
      if (includeCompleted) qs.set("include_completed", "1");
      if (search.trim()) qs.set("search", search.trim());

      const res = await apiRequest<{
        success: boolean;
        data: {
          live_time_ist: string;
          live_window_mode?: string;
          queue_summary?: {
            total_day_slots: number;
            completed_count: number;
            pending_exit_count: number;
            unsubmitted_overdue_count: number;
            visible_active_count: number;
          };
          stationed_scope?: {
            campus_code?: string | null;
            building_id?: number | null;
            building_code?: string | null;
            building_name?: string | null;
            floor_label?: string | null;
            is_locked_to_building?: boolean;
            is_locked_to_floor?: boolean;
          };
          buildings: FloorBuilding[];
          floor_options?: string[];
          rooms: FloorRoom[];
          time_windows: string[];
          tasks: FloorTaskItem[];
        };
      }>(`/floor/queue?${qs.toString()}`);

      setLiveTimeIst(res.data.live_time_ist || "");
      setLiveWindowMode(res.data.live_window_mode || "");
      setQueueSummary(res.data.queue_summary || null);
      setStationedScope(res.data.stationed_scope || null);
      if (res.data.stationed_scope?.is_locked_to_building && res.data.stationed_scope.building_id) {
        setBuildingId(res.data.stationed_scope.building_id);
      }
      if (res.data.stationed_scope?.is_locked_to_floor && res.data.stationed_scope.floor_label) {
        setFloorLabel(res.data.stationed_scope.floor_label);
      }
      setBuildings(res.data.buildings || []);
      setFloorOptions(res.data.floor_options || []);
      setRooms(res.data.rooms || []);
      setTimeWindows(res.data.time_windows || []);
      setTasks(res.data.tasks || []);
    } finally {
      setBusy(false);
    }
  }, [date, campusId, buildingId, floorLabel, timeWindow, onlyLive, includeCompleted, search, user?.role]);

  const loadWeeklyReport = useCallback(async () => {
    setReportBusy(true);
    try {
      const qs = new URLSearchParams({ date: reportDate });
      if (selectedFloorUserId > 0) {
        qs.set("floor_user_id", String(selectedFloorUserId));
      }
      const res = await apiRequest<{ success: boolean; data: FloorWeeklyReportPayload }>(
        `/floor/weekly-report?${qs.toString()}`
      );
      setWeeklyReport(res.data);
    } finally {
      setReportBusy(false);
    }
  }, [reportDate, selectedFloorUserId]);

  useEffect(() => {
    if (!user || activeTab !== "queue") return;
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) void loadQueue();
    });
    return () => {
      cancelled = true;
    };
  }, [user, activeTab, loadQueue]);

  useEffect(() => {
    if (!user || activeTab !== "weekly_report") return;
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) void loadWeeklyReport();
    });
    return () => {
      cancelled = true;
    };
  }, [user, activeTab, loadWeeklyReport]);

  const stats = useMemo(() => {
    let logged = 0;
    let exitPending = 0;
    let locked = 0;
    for (const t of tasks) {
      if (t.monitoring_log) {
        if (t.exit_pending) {
          exitPending++;
        } else {
          logged++;
        }
        if (t.monitoring_log.is_locked) locked++;
      }
    }
    return {
      total: tasks.length,
      logged,
      exitPending,
      pending: Math.max(0, tasks.length - logged - exitPending),
      locked,
    };
  }, [tasks]);

  const overdueExitTasks = useMemo(
    () =>
      tasks.filter(
        (t) =>
          (t.exit_required_now || t.exit_pending) &&
          !t.monitoring_log?.is_locked
      ),
    [tasks]
  );

  const visibleTasks = useMemo(() => {
    return tasks.filter((t) => {
      if (queueFilter === "PENDING") return !t.monitoring_log;
      if (queueFilter === "EXIT_PENDING") return Boolean(t.exit_pending || t.exit_required_now);
      if (queueFilter === "LOGGED") return Boolean(t.monitoring_log && !t.exit_pending);
      if (queueFilter === "LOCKED") return Boolean(t.monitoring_log?.is_locked);
      return true;
    });
  }, [tasks, queueFilter]);

  const roomOccupancyCards = useMemo(() => {
    const byRoom = new Map<
      string,
      { key: string; buildingCode: string; floorLabel: string; roomNo: string; tasks: FloorTaskItem[] }
    >();
    for (const t of visibleTasks) {
      const bCode = t.building_code || "COMMON";
      const rNo = t.room_no || "COMMON";
      const fLabel = t.floor_label || "Floor";
      const k = `${bCode}::${rNo}`;
      const existing = byRoom.get(k);
      if (existing) {
        existing.tasks.push(t);
      } else {
        byRoom.set(k, { key: k, buildingCode: bCode, floorLabel: fLabel, roomNo: rNo, tasks: [t] });
      }
    }
    return Array.from(byRoom.values()).sort((a, b) => a.key.localeCompare(b.key));
  }, [visibleTasks]);

  function openLogger(task: FloorTaskItem) {
    setSelectedTask(task);
    setStatus(task.monitoring_log?.status || "HELD");
    setHuiActivity(task.monitoring_log?.hui_activity || "AS_SCHEDULED");
    setInTime(task.monitoring_log?.actual_in_time || task.start_time);

    // For a currently running class with no log yet, keep Exit empty until teacher actually exits;
    // when finishing Exit or logging an ended class, pre-fill end_time cleanly.
    const shouldPrefillExit = Boolean(
      task.exit_pending || task.has_ended || task.monitoring_log?.actual_out_time
    );
    setOutTime(
      task.monitoring_log?.actual_out_time || (shouldPrefillExit ? task.end_time : "")
    );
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
    return <LoadingState label="Loading Floor Incharge Monitor..." />;
  }

  const isStrictFloorMode = liveWindowMode === "STRICT_10M_PRESTART_AND_PENDING_EXITS";

  return (
    <AppShell
      user={user}
      title="Floor & House Incharge — Room Monitor & Weekly Report"
      subtitle="10-min pre-start live queue, mandatory class exit submission, and anonymous weekly accountability"
      headerActions={
        <div className="flex items-center gap-1.5 w-full sm:w-auto">
          {liveTimeIst && (
            <span className="px-2.5 py-1.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200 text-[11px] font-mono font-semibold text-[#010440] whitespace-nowrap tabular-nums">
              IST {liveTimeIst}
            </span>
          )}
          <input
            type="date"
            value={activeTab === "queue" ? date : reportDate}
            onChange={(e) => {
              if (activeTab === "queue") setDate(e.target.value);
              else setReportDate(e.target.value);
            }}
            className="flex-1 sm:flex-none sm:w-auto px-2.5 py-1.5 text-xs font-medium border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white text-[#010440] tabular-nums"
          />
        </div>
      }
    >
      {/* Top Workspace Tabs */}
      <div className="card-clean rounded-md p-2 mb-4 bg-white flex flex-wrap items-center justify-between gap-2">
        <div className="grid grid-cols-2 sm:flex gap-1.5 w-full sm:w-auto">
          <button
            type="button"
            onClick={() => setActiveTab("queue")}
            className={`inline-flex items-center justify-center gap-1.5 px-3.5 py-2 rounded-[4px] text-xs font-semibold border btn-tactile ${
              activeTab === "queue"
                ? "bg-[#3B4FBF] !text-white border-[#3B4FBF]"
                : "bg-[#F6F8FA] text-[#010440] border-slate-200 hover:border-[#3B4FBF]/45"
            }`}
          >
            <Building2 className="w-3.5 h-3.5" />
            <span>Live Floor Queue</span>
            {(stats.pending + stats.exitPending) > 0 && (
              <span
                className={`px-1.5 py-0.5 rounded-[3px] font-mono text-[10px] tabular-nums ${
                  activeTab === "queue"
                    ? "bg-white/20 !text-white"
                    : "bg-amber-100 text-amber-900"
                }`}
              >
                {stats.pending + stats.exitPending}
              </span>
            )}
          </button>

          <button
            type="button"
            onClick={() => setActiveTab("weekly_report")}
            className={`inline-flex items-center justify-center gap-1.5 px-3.5 py-2 rounded-[4px] text-xs font-semibold border btn-tactile ${
              activeTab === "weekly_report"
                ? "bg-[#010440] !text-white border-[#010440]"
                : "bg-[#F6F8FA] text-[#010440] border-slate-200 hover:border-[#3B4FBF]/45"
            }`}
          >
            <BarChart3 className="w-3.5 h-3.5" />
            <span>Weekly Floor Report</span>
          </button>
        </div>

        {queueSummary && activeTab === "queue" && (
          <div className="flex flex-wrap items-center gap-1.5 text-[11px] font-semibold tabular-nums">
            <span className="px-2 py-1 rounded-[4px] bg-[#99A637]/15 border border-[#99A637]/40 text-[#010440]">
              Completed: {queueSummary.completed_count}/{queueSummary.total_day_slots}
            </span>
            {queueSummary.pending_exit_count > 0 && (
              <span className="px-2 py-1 rounded-[4px] bg-amber-50 border border-amber-300 text-amber-900">
                Exit Pending: {queueSummary.pending_exit_count}
              </span>
            )}
            {queueSummary.unsubmitted_overdue_count > 0 && (
              <span className="px-2 py-1 rounded-[4px] bg-rose-50 border border-rose-200 text-rose-800">
                Overdue: {queueSummary.unsubmitted_overdue_count}
              </span>
            )}
          </div>
        )}
      </div>

      {activeTab === "queue" ? (
        <>
          <div className="card-clean rounded-md p-3.5 mb-4 space-y-2.5 bg-white">
            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-2 text-xs">
              {user.role === "ADMIN_HEAD" ? (
                <select
                  aria-label="Filter Campus"
                  value={campusId}
                  onChange={(e) => {
                    setCampusId(Number(e.target.value));
                    setBuildingId(0);
                    setFloorLabel("ALL");
                    setTimeWindow("");
                  }}
                  className="w-full px-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white font-semibold text-[#010440]"
                >
                  {(meta?.campuses || []).map((c) => (
                    <option key={c.id} value={c.id}>
                      {c.code} — {c.name}
                    </option>
                  ))}
                </select>
              ) : (
                <div className="px-3 py-1.5 rounded-[4px] bg-[#010440] text-white text-xs font-bold flex items-center truncate">
                  {[
                    user.campus?.code || "CAMPUS",
                    stationedScope?.building_code,
                    stationedScope?.floor_label,
                  ]
                    .filter(Boolean)
                    .join(" · ")}
                </div>
              )}

              <select
                aria-label="Filter Block or Building"
                value={buildingId}
                disabled={Boolean(stationedScope?.is_locked_to_building)}
                onChange={(e) => {
                  setBuildingId(Number(e.target.value));
                  setFloorLabel("ALL");
                }}
                className="w-full px-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white font-semibold text-[#010440] disabled:bg-[#F6F8FA]"
              >
                {!stationedScope?.is_locked_to_building && (
                  <option value={0}>All Blocks ({rooms.length} rooms)</option>
                )}
                {buildings.map((b) => (
                  <option key={b.id} value={b.id}>
                    {b.code} — {b.name}
                  </option>
                ))}
              </select>

              <select
                aria-label="Filter Building Floor"
                value={floorLabel}
                disabled={Boolean(stationedScope?.is_locked_to_floor)}
                onChange={(e) => setFloorLabel(e.target.value)}
                className="w-full px-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white font-semibold text-[#010440] disabled:bg-[#F6F8FA]"
              >
                {!stationedScope?.is_locked_to_floor && (
                  <option value="ALL">All Floors ({floorOptions.length})</option>
                )}
                {floorOptions.map((fl) => (
                  <option key={fl} value={fl}>
                    {fl}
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
                className="w-full px-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white font-medium text-[#010440] tabular-nums"
              >
                <option value="">Active Window ({timeWindows.length})</option>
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
                  className="w-full pl-8 pr-3 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-[#F6F8FA] focus:bg-white focus:outline-none"
                />
              </div>
            </div>

            <div className="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-slate-200/50">
              <div className="flex flex-wrap items-center justify-start gap-1.5 tabular-nums">
                {user.role === "ADMIN_HEAD" && (
                  <button
                    type="button"
                    onClick={() => {
                      setOnlyLive((v) => !v);
                      setTimeWindow("");
                    }}
                    className={`inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-[4px] text-xs font-semibold whitespace-nowrap btn-tactile ${
                      onlyLive
                        ? "bg-[#99A637] hover:bg-[#88942e] text-[#010440] border-0 font-bold"
                        : "bg-white text-[#010440] border border-slate-200 hover:border-[#3B4FBF]/45"
                    }`}
                  >
                    <Clock className="w-3.5 h-3.5" />
                    10m Live Window
                  </button>
                )}

                <button
                  type="button"
                  onClick={() => setIncludeCompleted((v) => !v)}
                  className={`inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-[4px] text-xs font-semibold border whitespace-nowrap btn-tactile ${
                    includeCompleted
                      ? "bg-[#010440] text-white border-[#010440]"
                      : "bg-white text-[#010440] border-slate-200 hover:border-[#3B4FBF]/45"
                  }`}
                >
                  <CheckCircle2 className="w-3.5 h-3.5" />
                  {includeCompleted ? "Showing Completed" : "Include Completed"}
                </button>

                {[
                  { id: "ALL", label: `Visible (${stats.total})` },
                  { id: "PENDING", label: `Pending (${stats.pending})` },
                  { id: "EXIT_PENDING", label: `Exit Due (${stats.exitPending})` },
                  { id: "LOGGED", label: `Done (${stats.logged})` },
                ].map((f) => (
                  <button
                    key={f.id}
                    type="button"
                    onClick={() => setQueueFilter(f.id as typeof queueFilter)}
                    className={`px-2.5 py-1.5 rounded-[4px] text-xs font-semibold border whitespace-nowrap btn-tactile ${
                      queueFilter === f.id
                        ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                        : "bg-white text-[#010440] border-slate-200 hover:border-[#3B4FBF]/45"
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
                      : "bg-white text-[#010440] border-slate-200 hover:border-[#3B4FBF]/45"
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
                      : "bg-white text-[#010440] border-slate-200 hover:border-[#3B4FBF]/45"
                  }`}
                >
                  <List className="w-3.5 h-3.5" />
                  Table ({visibleTasks.length})
                </button>
              </div>
            </div>

            <div className="text-[11px] text-[#010440] bg-[#99A637]/15 border border-[#99A637]/40 rounded-[4px] px-3 py-1.5 font-medium flex items-center gap-1.5">
              <Building2 className="w-3.5 h-3.5 text-[#010440] shrink-0" />
              {isStrictFloorMode
                ? "Live Floor Mode: Batches unlock 10 minutes before class start. Submit Class Entry + mandatory Class Exit before the next class begins."
                : "Direct Mode: Floor monitoring saves directly; Class Exit (Out Time) is mandatory before starting the next class."}
            </div>
          </div>

          {overdueExitTasks.length > 0 && (
            <div className="mb-4 p-3 rounded-md bg-amber-50 border border-amber-300 text-xs flex flex-col sm:flex-row sm:items-center justify-between gap-2">
              <div className="flex items-start gap-2 text-amber-950">
                <AlertTriangle className="w-4 h-4 shrink-0 text-amber-700 mt-0.5" />
                <div>
                  <div className="font-bold">
                    {overdueExitTasks.length} Class Exit / Final Submission Pending
                  </div>
                  <div className="text-[11px] text-amber-900">
                    Submit Class Exit (Out Time) or final status for finished classes before logging the next batch.
                  </div>
                </div>
              </div>
              <button
                type="button"
                onClick={() => openLogger(overdueExitTasks[0])}
                className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] bg-amber-600 hover:bg-amber-700 text-white text-xs font-bold whitespace-nowrap btn-tactile self-start sm:self-auto"
              >
                <LogOut className="w-3.5 h-3.5" />
                Submit Exit Now ({overdueExitTasks[0].room_no || overdueExitTasks[0].start_time})
              </button>
            </div>
          )}

          {bannerMsg && (
            <div className="mb-4 px-3.5 py-2 rounded-[4px] bg-[#99A637]/15 border border-[#99A637]/50 text-xs font-semibold text-[#010440]">
              {bannerMsg}
            </div>
          )}

          {busy ? (
            <LoadingState label="Loading room & teacher queue..." compact />
          ) : visibleTasks.length === 0 ? (
            <div className="card-clean rounded-md p-10 text-center text-xs text-slate-500">
              No active batches right now (batches appear 10 minutes before start time, plus any pending class exits).
            </div>
          ) : viewMode === "rooms" ? (
            <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4 gap-3">
              {roomOccupancyCards.slice(0, 60).map((roomGroup) => (
                <div key={roomGroup.key} className="card-clean rounded-md overflow-hidden flex flex-col">
                  <div className="px-3.5 py-2 bg-[#010440] text-white flex items-center justify-between gap-2">
                    <div className="min-w-0 truncate">
                      <span className="font-mono text-xs font-bold">
                        {roomGroup.buildingCode} · Room {roomGroup.roomNo}
                      </span>
                      <span className="ml-2 text-[10px] px-1.5 py-0.5 rounded bg-white/15 text-[#CCD3D9] font-medium">
                        {roomGroup.floorLabel}
                      </span>
                    </div>
                    <span className="text-[10px] font-mono text-[#CCD3D9] tabular-nums shrink-0">
                      {roomGroup.tasks.length} slot(s)
                    </span>
                  </div>
                  <div className="divide-y divide-[#CCD3D9]/50 bg-white">
                    {roomGroup.tasks.map((t) => {
                      const locked = Boolean(t.monitoring_log?.is_locked);
                      const blockedPremature = t.can_log_now === false && user.role !== "ADMIN_HEAD";
                      const blockedPrior = Boolean(t.blocked_by_prior_task && user.role !== "ADMIN_HEAD");
                      const isOk = t.monitoring_log?.status === "HELD" && !t.exit_pending;
                      const isIssue =
                        t.monitoring_log &&
                        ["NAHI_HUA", "CANCELLED"].includes(t.monitoring_log.status);
                      return (
                        <div key={t.id} className="p-3 space-y-1.5">
                          <div className="flex items-center justify-between gap-2">
                            <span className="font-mono text-xs font-bold text-[#3B4FBF] tabular-nums">
                              {t.start_time}–{t.end_time}
                            </span>
                            <div className="flex items-center gap-1">
                              {t.is_prestart_window && (
                                <span className="text-[10px] font-bold px-1.5 py-0.5 rounded-[4px] bg-indigo-50 border border-indigo-200 text-[#010440]">
                                  Starts ≤10m
                                </span>
                              )}
                              <span className="text-[10px] font-semibold px-2 py-0.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200 text-[#010440]">
                                {t.short_class_label || t.task_type}
                              </span>
                            </div>
                          </div>

                          <div className="flex items-center gap-2 min-w-0">
                            <span className="font-mono text-xs font-bold px-2 py-0.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200 text-[#010440] shrink-0">
                              {t.faculty_code}
                            </span>
                            <span className="text-xs font-semibold text-[#010440] truncate">
                              {t.faculty_name}
                            </span>
                          </div>

                          {t.batch_display && (
                            <div className="text-[11px] text-slate-600 truncate">
                              Batch: <strong className="text-[#010440]">{t.batch_display}</strong>
                            </div>
                          )}

                          {blockedPrior && t.blocked_by_prior_task && (
                            <div className="text-[10px] font-semibold text-rose-700 bg-rose-50 border border-rose-200 rounded-[4px] px-2 py-1">
                              Blocked: Close prior exit {t.blocked_by_prior_task.label} first
                            </div>
                          )}

                          <div className="flex items-center justify-between gap-2 pt-1">
                            {t.monitoring_log ? (
                              <span
                                className={`inline-flex items-center gap-1 px-2 py-0.5 rounded-[4px] border text-[11px] font-semibold tabular-nums ${
                                  t.exit_pending
                                    ? "bg-amber-50 border-amber-300 text-amber-900"
                                    : isOk
                                    ? "bg-[#99A637]/15 border-[#99A637]/50 text-[#010440]"
                                    : isIssue
                                    ? "bg-rose-50 border-rose-200 text-rose-800"
                                    : "bg-amber-50 border-amber-200 text-amber-900"
                                }`}
                              >
                                {locked ? (
                                  <Lock className="w-3 h-3 text-slate-600" />
                                ) : t.exit_pending ? (
                                  <LogOut className="w-3 h-3 text-amber-700" />
                                ) : (
                                  <CheckCircle2 className="w-3 h-3 text-[#99A637]" />
                                )}
                                {t.exit_pending
                                  ? `Exit Pending · In ${t.monitoring_log.actual_in_time || "—"}`
                                  : `${t.monitoring_log.status} · ${t.monitoring_log.actual_in_time || "—"}–${t.monitoring_log.actual_out_time || "—"}`}
                              </span>
                            ) : (
                              <span className="px-2 py-0.5 rounded-[4px] bg-amber-50 border border-amber-200 text-[11px] font-semibold text-amber-900">
                                {blockedPremature
                                  ? `Upcoming (${t.start_time})`
                                  : t.exit_required_now
                                  ? "Exit Submission Due"
                                  : "Arrival Pending"}
                              </span>
                            )}

                            <button
                              type="button"
                              disabled={
                                blockedPremature ||
                                blockedPrior ||
                                (locked && user.role !== "ADMIN_HEAD")
                              }
                              onClick={() => openLogger(t)}
                              className={`px-2.5 py-1 rounded-[4px] border-0 text-[11px] font-semibold whitespace-nowrap btn-tactile disabled:opacity-50 disabled:cursor-not-allowed ${
                                t.exit_pending || t.exit_required_now
                                  ? "bg-amber-600 hover:bg-amber-700 text-white"
                                  : "bg-[#3B4FBF] hover:bg-[#010440] text-white"
                              }`}
                            >
                              {blockedPremature
                                ? `Starts ${t.start_time}`
                                : blockedPrior
                                ? "Finish Prior"
                                : locked && user.role !== "ADMIN_HEAD"
                                ? "Locked"
                                : t.exit_pending || (t.has_ended && !t.monitoring_log)
                                ? "Submit Exit"
                                : t.monitoring_log
                                ? "Update"
                                : "Log Entry"}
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
              <div className="hidden md:block card-clean rounded-md overflow-hidden bg-white">
                <div className="overflow-x-auto ocs-scroll">
                  <table className="w-full min-w-[960px] text-xs text-left tabular-nums">
                    <thead className="bg-[#010440] text-white text-[10px] uppercase tracking-wider">
                      <tr>
                        <th className="px-3 py-2.5 whitespace-nowrap">Slot</th>
                        <th className="px-3 py-2.5 whitespace-nowrap">Faculty</th>
                        <th className="px-3 py-2.5 whitespace-nowrap">Block &amp; Room</th>
                        <th className="px-3 py-2.5 whitespace-nowrap">Batch / Work</th>
                        <th className="px-3 py-2.5 whitespace-nowrap">Entry / Exit Status</th>
                        <th className="px-3 py-2.5 whitespace-nowrap text-right">Action</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-[#CCD3D9]/60">
                      {visibleTasks.slice(0, 120).map((t) => {
                        const locked = Boolean(t.monitoring_log?.is_locked);
                        const blockedPremature = t.can_log_now === false && user.role !== "ADMIN_HEAD";
                        const blockedPrior = Boolean(t.blocked_by_prior_task && user.role !== "ADMIN_HEAD");
                        const isOk = t.monitoring_log?.status === "HELD" && !t.exit_pending;
                        const isIssue =
                          t.monitoring_log &&
                          ["NAHI_HUA", "CANCELLED"].includes(t.monitoring_log.status);
                        return (
                          <tr key={t.id} className="hover:bg-[#F6F8FA]">
                            <td className="px-3 py-2 font-mono font-bold text-[#3B4FBF] whitespace-nowrap">
                              {t.start_time}–{t.end_time}
                              {t.is_prestart_window && (
                                <span className="ml-1.5 text-[10px] px-1.5 py-0.5 rounded bg-indigo-50 text-[#010440]">
                                  ≤10m
                                </span>
                              )}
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
                              <div>
                                {t.building_code || "—"} · <strong>{t.room_no || "COMMON"}</strong>
                              </div>
                              {t.floor_label && (
                                <div className="text-[10px] text-[#4B71BF] font-semibold">
                                  {t.floor_label}
                                </div>
                              )}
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
                                    t.exit_pending
                                      ? "bg-amber-50 border-amber-300 text-amber-900"
                                      : isOk
                                      ? "bg-[#99A637]/15 border-[#99A637]/50 text-[#010440]"
                                      : isIssue
                                      ? "bg-rose-50 border-rose-200 text-rose-800"
                                      : "bg-amber-50 border-amber-200 text-amber-900"
                                  }`}
                                >
                                  {t.exit_pending
                                    ? `Exit Pending · In ${t.monitoring_log.actual_in_time || "—"}`
                                    : `${t.monitoring_log.status} · ${t.monitoring_log.actual_in_time || "—"}–${t.monitoring_log.actual_out_time || "—"} (${t.monitoring_log.credit_minutes}m)`}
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
                                disabled={
                                  blockedPremature ||
                                  blockedPrior ||
                                  (locked && user.role !== "ADMIN_HEAD")
                                }
                                onClick={() => openLogger(t)}
                                className={`px-2.5 py-1 rounded-[4px] border-0 text-[11px] font-semibold btn-tactile disabled:opacity-50 disabled:cursor-not-allowed ${
                                  t.exit_pending || t.exit_required_now
                                    ? "bg-amber-600 hover:bg-amber-700 text-white"
                                    : "bg-[#3B4FBF] hover:bg-[#010440] text-white"
                                }`}
                              >
                                {blockedPremature
                                  ? `Starts ${t.start_time}`
                                  : blockedPrior
                                  ? "Finish Prior"
                                  : locked && user.role !== "ADMIN_HEAD"
                                  ? "Locked"
                                  : t.exit_pending || (t.has_ended && !t.monitoring_log)
                                  ? "Submit Exit"
                                  : t.monitoring_log
                                  ? "Update"
                                  : "Log Entry"}
                              </button>
                            </td>
                          </tr>
                        );
                      })}
                    </tbody>
                  </table>
                </div>
              </div>

              <div className="md:hidden grid grid-cols-1 gap-2.5">
                {visibleTasks.slice(0, 60).map((t) => {
                  const locked = Boolean(t.monitoring_log?.is_locked);
                  const blockedPremature = t.can_log_now === false && user.role !== "ADMIN_HEAD";
                  const blockedPrior = Boolean(t.blocked_by_prior_task && user.role !== "ADMIN_HEAD");
                  const isOk = t.monitoring_log?.status === "HELD" && !t.exit_pending;
                  const isIssue =
                    t.monitoring_log &&
                    ["NAHI_HUA", "CANCELLED"].includes(t.monitoring_log.status);
                  return (
                    <div key={t.id} className="card-clean rounded-md p-3 bg-white space-y-2">
                      <div className="flex items-center justify-between gap-2">
                        <span className="font-mono text-xs font-bold text-[#3B4FBF] tabular-nums">
                          {t.start_time}–{t.end_time}
                        </span>
                        <span className="text-[11px] font-semibold px-2 py-0.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200 text-[#010440]">
                          {t.building_code || "—"}
                          {t.floor_label ? ` (${t.floor_label})` : ""} · {t.room_no || "COMMON"}
                        </span>
                      </div>
                      <div className="flex items-center gap-2 text-xs">
                        <span className="font-mono font-bold text-[#3B4FBF]">{t.faculty_code}</span>
                        <span className="font-semibold text-[#010440] truncate">{t.faculty_name}</span>
                      </div>
                      <div className="text-xs text-slate-600 truncate">
                        {t.batch_display || t.short_class_label || t.task_type}
                      </div>
                      {blockedPrior && t.blocked_by_prior_task && (
                        <div className="text-[10px] font-semibold text-rose-700 bg-rose-50 border border-rose-200 rounded-[4px] px-2 py-1">
                          Close prior exit first: {t.blocked_by_prior_task.label}
                        </div>
                      )}
                      <div className="pt-2 border-t border-slate-200/45 flex items-center justify-between gap-2">
                        {t.monitoring_log ? (
                          <span
                            className={`inline-flex items-center gap-1 px-2 py-0.5 rounded-[4px] border text-[11px] font-semibold tabular-nums ${
                              t.exit_pending
                                ? "bg-amber-50 border-amber-300 text-amber-900"
                                : isOk
                                ? "bg-[#99A637]/15 border-[#99A637]/50 text-[#010440]"
                                : isIssue
                                ? "bg-rose-50 border-rose-200 text-rose-800"
                                : "bg-amber-50 border-amber-200 text-amber-900"
                            }`}
                          >
                            {t.exit_pending
                              ? `Exit Pending · ${t.monitoring_log.actual_in_time || "—"}`
                              : `${t.monitoring_log.status} · ${t.monitoring_log.credit_minutes}m`}
                          </span>
                        ) : (
                          <span className="px-2 py-0.5 rounded-[4px] bg-amber-50 border border-amber-200 text-[11px] text-amber-900 font-semibold">
                            {blockedPremature ? `Starts ${t.start_time}` : "Pending Log"}
                          </span>
                        )}

                        <button
                          type="button"
                          disabled={
                            blockedPremature ||
                            blockedPrior ||
                            (locked && user.role !== "ADMIN_HEAD")
                          }
                          onClick={() => openLogger(t)}
                          className={`px-3 py-1.5 rounded-[4px] border-0 text-white text-xs font-semibold whitespace-nowrap btn-tactile disabled:opacity-50 ${
                            t.exit_pending || t.exit_required_now
                              ? "bg-amber-600 hover:bg-amber-700"
                              : "bg-[#3B4FBF] hover:bg-[#010440]"
                          }`}
                        >
                          {blockedPremature
                            ? `Wait ${t.start_time}`
                            : blockedPrior
                            ? "Finish Prior"
                            : locked && user.role !== "ADMIN_HEAD"
                            ? "Locked"
                            : t.exit_pending || (t.has_ended && !t.monitoring_log)
                            ? "Submit Exit"
                            : "Log Entry"}
                        </button>
                      </div>
                    </div>
                  );
                })}
              </div>
            </>
          )}
        </>
      ) : (
        /* TAB 2: FLOOR INCHARGE WEEKLY ACCOUNTABILITY REPORT */
        <div className="space-y-4">
          <div className="card-clean rounded-md p-3.5 bg-white flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div className="space-y-0.5">
              <div className="text-xs font-bold text-[#010440] flex items-center gap-1.5">
                <CalendarDays className="w-4 h-4 text-[#3B4FBF]" />
                Weekly Floor Accountability ({weeklyReport?.week_label || "Loading..."})
              </div>
              {weeklyReport?.selected_incharge && (
                <div className="text-[11px] text-slate-600">
                  Incharge: <strong className="text-[#010440]">{weeklyReport.selected_incharge.name}</strong>
                  {" · "}
                  {[
                    weeklyReport.selected_incharge.campus_code,
                    weeklyReport.selected_incharge.building_code,
                    weeklyReport.selected_incharge.floor_label,
                  ]
                    .filter(Boolean)
                    .join(" · ")}
                </div>
              )}
            </div>

            <div className="flex flex-wrap items-center gap-1.5">
              <button
                type="button"
                onClick={() => setReportDate((prev) => shiftDateYmd(prev, -7))}
                className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-[4px] border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-xs font-semibold text-[#010440] btn-tactile"
              >
                <ChevronLeft className="w-3.5 h-3.5" />
                Prev Week
              </button>
              <button
                type="button"
                onClick={() => setReportDate(getTodayIstYmd())}
                className="px-2.5 py-1.5 rounded-[4px] border border-slate-200 hover:border-[#3B4FBF]/45 bg-[#F6F8FA] text-xs font-semibold text-[#010440] btn-tactile"
              >
                This Week
              </button>
              <button
                type="button"
                onClick={() => setReportDate((prev) => shiftDateYmd(prev, 7))}
                className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-[4px] border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-xs font-semibold text-[#010440] btn-tactile"
              >
                Next Week
                <ChevronRight className="w-3.5 h-3.5" />
              </button>
            </div>
          </div>

          <div className="p-3 rounded-md bg-indigo-50/70 border border-indigo-200 text-xs text-[#010440] flex items-start gap-2">
            <ShieldCheck className="w-4 h-4 shrink-0 text-[#3B4FBF] mt-0.5" />
            <span>
              <strong>Anonymous Compliance Report:</strong> Shows weekly missed submissions, incomplete class exits, and teacher objection totals (including timing disputes) — teacher names, faculty codes, and personal objection details are strictly hidden.
            </span>
          </div>

          {reportBusy && !weeklyReport ? (
            <LoadingState label="Computing Weekly Floor Accountability Report..." compact />
          ) : weeklyReport ? (
            <>
              <div className="grid grid-cols-2 md:grid-cols-3 xl:grid-cols-6 gap-2.5 text-xs">
                <div className="card-clean rounded-md p-3 bg-white">
                  <div className="text-[10px] font-bold uppercase text-[#4B71BF]">Assigned Slots</div>
                  <div className="text-xl font-bold text-[#010440] mt-1 tabular-nums">
                    {weeklyReport.kpis.total_assigned_slots}
                  </div>
                  <div className="text-[10px] text-slate-500">
                    Elapsed: {weeklyReport.kpis.elapsed_slots}
                  </div>
                </div>

                <div className="card-clean rounded-md p-3 bg-white">
                  <div className="text-[10px] font-bold uppercase text-emerald-700">Completed Exits</div>
                  <div className="text-xl font-bold text-[#010440] mt-1 tabular-nums">
                    {weeklyReport.kpis.completed_submissions_count}
                  </div>
                  <div className="text-[10px] text-emerald-700 font-semibold">
                    {weeklyReport.kpis.compliance_rate_pct}% Compliance
                  </div>
                </div>

                <div className="card-clean rounded-md p-3 bg-white">
                  <div className="text-[10px] font-bold uppercase text-rose-700">Not Submitted</div>
                  <div className="text-xl font-bold text-rose-700 mt-1 tabular-nums">
                    {weeklyReport.kpis.not_submitted_count}
                  </div>
                  <div className="text-[10px] text-slate-500">Zero log recorded</div>
                </div>

                <div className="card-clean rounded-md p-3 bg-white">
                  <div className="text-[10px] font-bold uppercase text-amber-700">Exit Missing</div>
                  <div className="text-xl font-bold text-amber-700 mt-1 tabular-nums">
                    {weeklyReport.kpis.missing_exit_count}
                  </div>
                  <div className="text-[10px] text-slate-500">Out-Time not filed</div>
                </div>

                <div className="card-clean rounded-md p-3 bg-white">
                  <div className="text-[10px] font-bold uppercase text-rose-700">Late Before Next</div>
                  <div className="text-xl font-bold text-[#010440] mt-1 tabular-nums">
                    {weeklyReport.kpis.missed_before_next_class_count}
                  </div>
                  <div className="text-[10px] text-slate-500">Overdue past next start</div>
                </div>

                <div className="card-clean rounded-md p-3 bg-white">
                  <div className="text-[10px] font-bold uppercase text-[#3B4FBF]">Teacher Objections</div>
                  <div className="text-xl font-bold text-[#010440] mt-1 tabular-nums">
                    {weeklyReport.kpis.resolutions_raised_count}
                  </div>
                  <div className="text-[10px] text-[#3B4FBF] font-bold">
                    Timing: {weeklyReport.kpis.timing_objections_count} · Approved: {weeklyReport.kpis.approved_corrections_count}
                  </div>
                </div>
              </div>

              {/* Breakdown by Objection Type & Accuracy */}
              <div className="card-clean rounded-md p-3.5 bg-white grid grid-cols-1 md:grid-cols-2 gap-4 text-xs">
                <div className="space-y-2">
                  <div className="font-bold text-[#010440]">Teacher Objection Categories (Anonymous Counts)</div>
                  <div className="grid grid-cols-2 gap-2">
                    <div className="p-2.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200 flex items-center justify-between">
                      <span className="font-medium text-slate-700">Timing Errors</span>
                      <strong className="text-[#3B4FBF] tabular-nums">{weeklyReport.kpis.timing_objections_count}</strong>
                    </div>
                    <div className="p-2.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200 flex items-center justify-between">
                      <span className="font-medium text-slate-700">Status Errors</span>
                      <strong className="text-[#010440] tabular-nums">{weeklyReport.kpis.status_objections_count}</strong>
                    </div>
                    <div className="p-2.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200 flex items-center justify-between">
                      <span className="font-medium text-slate-700">Schedule Errors</span>
                      <strong className="text-[#010440] tabular-nums">{weeklyReport.kpis.schedule_objections_count}</strong>
                    </div>
                    <div className="p-2.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200 flex items-center justify-between">
                      <span className="font-medium text-slate-700">Credit Disputes</span>
                      <strong className="text-[#010440] tabular-nums">{weeklyReport.kpis.credit_disputes_count}</strong>
                    </div>
                  </div>
                </div>

                <div className="space-y-2">
                  <div className="font-bold text-[#010440]">Weekly Accuracy &amp; Verification Status</div>
                  <div className="grid grid-cols-3 gap-2">
                    <div className="p-2.5 rounded-[4px] bg-emerald-50 border border-emerald-200 text-center">
                      <div className="text-[10px] font-bold text-emerald-800 uppercase">Accuracy</div>
                      <div className="text-base font-bold text-emerald-900 tabular-nums mt-0.5">
                        {weeklyReport.kpis.accuracy_rate_pct}%
                      </div>
                    </div>
                    <div className="p-2.5 rounded-[4px] bg-amber-50 border border-amber-200 text-center">
                      <div className="text-[10px] font-bold text-amber-800 uppercase">Pending AH</div>
                      <div className="text-base font-bold text-amber-900 tabular-nums mt-0.5">
                        {weeklyReport.kpis.pending_objections_count}
                      </div>
                    </div>
                    <div className="p-2.5 rounded-[4px] bg-rose-50 border border-rose-200 text-center">
                      <div className="text-[10px] font-bold text-rose-800 uppercase">Approved Corr.</div>
                      <div className="text-base font-bold text-rose-900 tabular-nums mt-0.5">
                        {weeklyReport.kpis.approved_corrections_count}
                      </div>
                    </div>
                  </div>
                </div>
              </div>

              {/* Admin Head Comparison Across All Floor Incharges */}
              {weeklyReport.floor_incharges_comparison.length > 0 && (
                <div className="card-clean rounded-md overflow-hidden bg-white">
                  <div className="px-4 py-2.5 border-b border-slate-200 bg-[#F6F8FA] text-xs font-bold text-[#010440]">
                    All Floor Incharges Weekly Summary (Click row to inspect day-wise details)
                  </div>
                  <div className="overflow-x-auto ocs-scroll">
                    <table className="w-full min-w-[760px] text-xs text-left tabular-nums">
                      <thead className="bg-[#010440] text-white text-[10px] uppercase tracking-wider">
                        <tr>
                          <th className="px-3 py-2">Floor Incharge</th>
                          <th className="px-3 py-2 text-center">Assigned</th>
                          <th className="px-3 py-2 text-center">Completed</th>
                          <th className="px-3 py-2 text-center">Not Submitted</th>
                          <th className="px-3 py-2 text-center">Exit Missing</th>
                          <th className="px-3 py-2 text-center">Late Next Class</th>
                          <th className="px-3 py-2 text-center">Objections (Timing)</th>
                          <th className="px-3 py-2 text-right">Compliance</th>
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-[#CCD3D9]/60">
                        {weeklyReport.floor_incharges_comparison.map((row) => {
                          const selected = weeklyReport.selected_incharge?.id === row.incharge.id;
                          return (
                            <tr
                              key={row.incharge.id}
                              onClick={() => setSelectedFloorUserId(row.incharge.id)}
                              className={`cursor-pointer ${selected ? "bg-indigo-50/70" : "hover:bg-[#F6F8FA]"}`}
                            >
                              <td className="px-3 py-2">
                                <div className="cell-2line max-w-[220px]">
                                  <div className="font-bold text-[#010440] truncate">{row.incharge.name}</div>
                                  <div className="text-[10px] text-slate-500 truncate">
                                    {[row.incharge.campus_code, row.incharge.building_code, row.incharge.floor_label]
                                      .filter(Boolean)
                                      .join(" · ")}
                                  </div>
                                </div>
                              </td>
                              <td className="px-3 py-2 text-center font-semibold">{row.kpis.total_assigned_slots}</td>
                              <td className="px-3 py-2 text-center text-emerald-700 font-bold">{row.kpis.completed_submissions_count}</td>
                              <td className="px-3 py-2 text-center text-rose-700 font-bold">{row.kpis.not_submitted_count}</td>
                              <td className="px-3 py-2 text-center text-amber-700 font-bold">{row.kpis.missing_exit_count}</td>
                              <td className="px-3 py-2 text-center font-semibold">{row.kpis.missed_before_next_class_count}</td>
                              <td className="px-3 py-2 text-center">
                                <span className="font-bold text-[#010440]">{row.kpis.resolutions_raised_count}</span>{" "}
                                <span className="text-[#3B4FBF]">({row.kpis.timing_objections_count}T)</span>
                              </td>
                              <td className="px-3 py-2 text-right font-bold text-[#010440]">
                                {row.kpis.compliance_rate_pct}%
                              </td>
                            </tr>
                          );
                        })}
                      </tbody>
                    </table>
                  </div>
                </div>
              )}

              {/* Day-Wise Mon–Sun Table */}
              <div className="card-clean rounded-md overflow-hidden bg-white">
                <div className="px-4 py-2.5 border-b border-slate-200 bg-[#F6F8FA] text-xs font-bold text-[#010440]">
                  Day-Wise Anonymous Log &amp; Objection Counts ({weeklyReport.week_label})
                </div>
                <div className="overflow-x-auto ocs-scroll">
                  <table className="w-full min-w-[680px] text-xs text-left tabular-nums">
                    <thead className="bg-[#010440] text-white text-[10px] uppercase tracking-wider">
                      <tr>
                        <th className="px-3 py-2">Day &amp; Date</th>
                        <th className="px-3 py-2 text-center">Assigned</th>
                        <th className="px-3 py-2 text-center">Submitted</th>
                        <th className="px-3 py-2 text-center">Not Submitted</th>
                        <th className="px-3 py-2 text-center">Exit Missing</th>
                        <th className="px-3 py-2 text-center">Missed Next</th>
                        <th className="px-3 py-2 text-center">Resolutions</th>
                        <th className="px-3 py-2 text-center">Timing Obj.</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-[#CCD3D9]/60">
                      {weeklyReport.daily_rows.map((d) => (
                        <tr key={d.date} className="hover:bg-[#F6F8FA]">
                          <td className="px-3 py-2 font-semibold text-[#010440] whitespace-nowrap">
                            {d.day_name} · <span className="font-mono">{d.date}</span>
                          </td>
                          <td className="px-3 py-2 text-center">{d.assigned_slots}</td>
                          <td className="px-3 py-2 text-center text-emerald-700 font-semibold">{d.submitted_complete}</td>
                          <td className="px-3 py-2 text-center text-rose-700 font-semibold">{d.not_submitted}</td>
                          <td className="px-3 py-2 text-center text-amber-700 font-semibold">{d.missing_exit}</td>
                          <td className="px-3 py-2 text-center">{d.missed_before_next_class}</td>
                          <td className="px-3 py-2 text-center font-semibold">{d.resolutions_count}</td>
                          <td className="px-3 py-2 text-center font-bold text-[#3B4FBF]">{d.timing_objections_count}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              </div>
            </>
          ) : null}
        </div>
      )}

      {/* Right Slide-Over Direct Floor Entry / Exit Drawer */}
      <SideDrawer
        open={Boolean(selectedTask)}
        onClose={() => setSelectedTask(null)}
        title={
          selectedTask
            ? selectedTask.exit_pending
              ? `Submit Class Exit — ${selectedTask.building_code || ""} ${selectedTask.room_no || "Room"}`
              : `Log Entry / Exit — ${selectedTask.building_code || ""} ${selectedTask.room_no || "Room"}`
            : "Floor Monitoring"
        }
        subtitle={
          selectedTask
            ? `${selectedTask.faculty_code} · ${selectedTask.faculty_name} · ${selectedTask.start_time}–${selectedTask.end_time}`
            : undefined
        }
      >
        {selectedTask && (
          <form onSubmit={submitLog} className="card-clean rounded-md p-4 bg-white space-y-4">
            <div className="p-2.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200 text-[11px] text-[#010440]">
              {selectedTask.exit_pending
                ? "Entry already saved — confirm Actual Out (Class Exit) when teacher exits the room before next class."
                : selectedTask.has_ended
                ? "Class time finished — submit status and mandatory Class Exit (Out Time) now."
                : "You can save Arrival Entry now and submit Class Exit (Out Time) as soon as the teacher exits."}
            </div>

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
                        ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                        : "bg-white text-[#010440] border-slate-200 hover:border-[#3B4FBF]/45"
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
                  className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg bg-white"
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
                  className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg bg-white"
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
                  className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg tabular-nums"
                />
              </div>
              <div>
                <label className="block text-xs font-semibold text-[#010440] mb-1">
                  Class Exit (Out){status === "HELD" && selectedTask.has_ended ? " *" : ""}
                </label>
                <input
                  type="time"
                  value={outTime}
                  required={status === "HELD" && Boolean(selectedTask.has_ended) && user.role !== "ADMIN_HEAD"}
                  onChange={(e) => setOutTime(e.target.value)}
                  className={`w-full px-2.5 py-2 text-xs border rounded-lg tabular-nums ${
                    selectedTask.exit_pending ? "border-amber-400 bg-amber-50/40" : "border-slate-200"
                  }`}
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
                  className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg tabular-nums"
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
                placeholder="e.g. Exited room at 09:20 / arrangement taken"
                className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg"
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
                className="px-4 py-2 text-xs font-semibold border border-slate-200 hover:border-[#3B4FBF]/45 bg-white rounded-[4px] btn-tactile"
              >
                Cancel
              </button>
              <button
                type="submit"
                className={`px-4 py-2 text-xs font-semibold text-white border-0 rounded-[4px] btn-tactile ${
                  selectedTask.exit_pending || (status === "HELD" && outTime)
                    ? "bg-[#3B4FBF] hover:bg-[#010440]"
                    : "bg-amber-600 hover:bg-amber-700"
                }`}
              >
                {status === "HELD" && !outTime
                  ? "Save Entry (Exit Pending)"
                  : selectedTask.exit_pending
                  ? "Submit Class Exit"
                  : "Apply Directly"}
              </button>
            </div>
          </form>
        )}
      </SideDrawer>
    </AppShell>
  );
}
