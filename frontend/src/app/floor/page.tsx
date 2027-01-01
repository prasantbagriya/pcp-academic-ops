"use client";

import dynamic from "next/dynamic";
import Link from "next/link";
import { useCallback, useEffect, useMemo, useState } from "react";
import {
  AlertTriangle,
  ArrowLeftRight,
  Building2,
  CalendarDays,
  CalendarOff,
  CheckCircle2,
  ChevronLeft,
  ChevronRight,
  Clock,
  FileText,
  LayoutGrid,
  List,
  Lock,
  LogOut,
  Search,
  UserCheck,
} from "lucide-react";
import { AppShell } from "@/components/AppShell";
const FloorBuildingOversightView = dynamic(
  () => import("@/components/FloorBuildingOversightView").then((m) => m.FloorBuildingOversightView),
  { ssr: false }
);
import { InfoHint } from "@/components/InfoHint";
import { LoadingState } from "@/components/LoadingState";
import { MidLectureShiftDrawer, isSlotShiftWindowOpen, type ShiftTargetSlot } from "@/components/MidLectureShiftDrawer";
import { getInitialsMonogram, RoleAppHomeHero } from "@/components/RoleAppHomeHero";
import { SideDrawer } from "@/components/SideDrawer";
import { StaffNoticeInbox } from "@/components/StaffNoticeInbox";
import { ApiError, apiRequest } from "@/lib/api";
import {
  clampMaxDateYmd,
  formatShortIstDate,
  getTodayIstYmd,
  shiftDateYmd,
} from "@/lib/dateIst";
import { useAuthGuard, userHasPermission } from "@/lib/useAuthGuard";
import type {
  AcademicCalendarDayItem,
  ActiveLeaveBanner,
  BootstrapData,
  FloorBuildingOversightPayload,
  FloorInchargeWarningItem,
  LeaveScopeType,
  ShiftSegmentItem,
} from "@/lib/types";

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
  campus_id?: number;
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
  is_early_entry_window?: boolean;
  is_live_now?: boolean;
  has_ended?: boolean;
  exit_pending?: boolean;
  exit_required_now?: boolean;
  can_floor_log?: boolean;
  can_floor_escalate?: boolean;
  can_building_fix?: boolean;
  entry_deadline?: string | null;
  exit_deadline?: string | null;
  entry_window_expired?: boolean;
  exit_window_expired?: boolean;
  floor_window_expired?: boolean;
  teacher_on_leave?: boolean;
  leave_type?: string | null;
  scheduled_substitute_faculty_id?: number | null;
  scheduled_substitute_code?: string | null;
  scheduled_substitute_name?: string | null;
  has_mid_lecture_shift?: boolean;
  shift_segments?: ShiftSegmentItem[];
  missed_escalation?: {
    id: number;
    status: string;
    miss_type: string;
    floor_miss_reason: string;
    proposed_payload?: {
      status?: string;
      hui_activity?: string;
      actual_in_time?: string | null;
      actual_out_time?: string | null;
      substitute_faculty_id?: number | null;
      remark?: string | null;
      teacher_arrived_on_time?: boolean;
      teacher_arrived_at?: string | null;
      delay_reason?: string | null;
    } | null;
    floor_user_name?: string | null;
    created_at?: string | null;
  } | null;
  teacher_waiting_on_time?: boolean;
  waiting_arrived_at?: string | null;
  waiting_reason?: string | null;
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
    substitute_faculty_id?: number | null;
    substitute_faculty_code: string | null;
    credit_minutes: number;
    remark: string | null;
    entry_submitted_at?: string | null;
    exit_submitted_at?: string | null;
    missed_before_next_class?: boolean;
    teacher_arrived_on_time?: boolean;
    teacher_arrived_at?: string | null;
    delay_reason?: string | null;
    late_room_join_minutes?: number;
    floor_defaulted?: boolean;
    floor_default_type?: string | null;
    floor_miss_reason?: string | null;
    corrected_by_name?: string | null;
    corrected_at?: string | null;
    is_locked: boolean;
    segment_credits?: Array<{
      faculty_id: number | null;
      faculty_code: string | null;
      faculty_name: string | null;
      start_time: string;
      end_time: string;
      segment_kind: string;
      credit_minutes: number;
    }>;
  } | null;
}

function hhmmToMinutes(hhmm: string): number {
  const [h, m] = hhmm.split(":").map(Number);
  if (Number.isNaN(h) || Number.isNaN(m)) return 0;
  return h * 60 + m;
}

export default function FloorQueuePage() {
  const { user, loading } = useAuthGuard({ permissions: ["floor_manager", "building_incharge"] });
  const todayIst = getTodayIstYmd();
  const [activeTab, setActiveTab] = useState<"queue" | "coverage" | "notices" | "weekly_report">(() => {
    if (typeof window === "undefined") return "queue";
    const tab = new URLSearchParams(window.location.search).get("tab");
    if (tab === "weekly_report") return "weekly_report";
    if (tab === "coverage") return "coverage";
    if (tab === "notices") return "notices";
    return "queue";
  });

  useEffect(() => {
    if (typeof window === "undefined") return;
    const syncTabFromUrl = () => {
      const tab = new URLSearchParams(window.location.search).get("tab");
      if (tab === "weekly_report" || tab === "coverage" || tab === "notices" || tab === "queue") {
        setActiveTab(tab);
      }
    };
    window.addEventListener("popstate", syncTabFromUrl);
    return () => window.removeEventListener("popstate", syncTabFromUrl);
  }, []);

  const [meta, setMeta] = useState<BootstrapData | null>(null);
  const [campusId, setCampusId] = useState<number>(0);
  const [buildingId, setBuildingId] = useState<number>(0);
  const [floorLabel, setFloorLabel] = useState<string>("ALL");
  const [timeWindow, setTimeWindow] = useState<string>("");
  const [onlyLive, setOnlyLive] = useState(false);
  const [includeCompleted, setIncludeCompleted] = useState(false);
  const [viewMode, setViewMode] = useState<"rooms" | "list">("rooms");
  const [date, setDate] = useState<string>(() => {
    if (typeof window === "undefined") return getTodayIstYmd();
    const raw = new URLSearchParams(window.location.search).get("date")?.trim() || "";
    return /^\d{4}-\d{2}-\d{2}$/.test(raw) ? raw : getTodayIstYmd();
  });
  const [search, setSearch] = useState("");
  const [debouncedSearch, setDebouncedSearch] = useState("");
  const [queueFilter, setQueueFilter] = useState<
    "ALL" | "PENDING" | "EXIT_PENDING" | "LOGGED" | "LOCKED"
  >("ALL");

  useEffect(() => {
    const t = setTimeout(() => setDebouncedSearch(search), 200);
    return () => clearTimeout(t);
  }, [search]);

  const [buildings, setBuildings] = useState<FloorBuilding[]>([]);
  const [floorOptions, setFloorOptions] = useState<string[]>([]);
  const [stationedScope, setStationedScope] = useState<{
    campus_code?: string | null;
    building_id?: number | null;
    building_code?: string | null;
    building_name?: string | null;
    floor_label?: string | null;
    assigned_floors?: string[];
    assigned_room_ids?: number[];
    assigned_rooms?: Array<{
      id: number;
      building_id: number;
      building_code?: string | null;
      room_no: string;
      room_type: string;
      floor_label?: string | null;
    }>;
    is_locked_to_building?: boolean;
    is_locked_to_floor?: boolean;
    is_building_incharge?: boolean;
    assigned_buildings?: FloorBuilding[];
    self_leave?: ActiveLeaveBanner | null;
    covered_scopes?: Array<{
      id: number;
      building_id: number;
      building_code: string | null;
      floor_label: string;
    }>;
  } | null>(null);
  const [floorLeaveOpen, setFloorLeaveOpen] = useState(false);
  const [floorLeaveFromDate, setFloorLeaveFromDate] = useState(() => getTodayIstYmd());
  const [floorLeaveToDate, setFloorLeaveToDate] = useState(() => getTodayIstYmd());
  const [floorLeaveScope, setFloorLeaveScope] = useState<LeaveScopeType>("FULL_DAY");
  const [floorLeaveStartTime, setFloorLeaveStartTime] = useState("08:00");
  const [floorLeaveEndTime, setFloorLeaveEndTime] = useState("13:00");
  const [floorLeaveType, setFloorLeaveType] = useState("CL");
  const [floorLeaveReason, setFloorLeaveReason] = useState("");
  const [floorLeaveBusy, setFloorLeaveBusy] = useState(false);

  // Building Incharge Leave & Floor Replacement desk state
  const [covDate, setCovDate] = useState<string>(() => {
    if (typeof window === "undefined") return getTodayIstYmd();
    const raw = new URLSearchParams(window.location.search).get("date")?.trim() || "";
    return /^\d{4}-\d{2}-\d{2}$/.test(raw) ? raw : getTodayIstYmd();
  });
  const [covBusy, setCovBusy] = useState(false);
  const [covPendingLeaves, setCovPendingLeaves] = useState<
    Array<{
      id: number;
      leave_date: string;
      leave_type: string;
      leave_scope: string;
      scope_label?: string;
      start_time?: string | null;
      end_time?: string | null;
      reason?: string | null;
      user_id: number | null;
      user_name: string;
      campus_code?: string | null;
      building_id?: number | null;
      building_code?: string | null;
      assigned_floor?: string | null;
    }>
  >([]);
  const [covUncoveredLeaves, setCovUncoveredLeaves] = useState<
    Array<{
      leave_id: number;
      leave_date: string;
      leave_type: string;
      floor_user_id: number;
      floor_user_name: string;
      campus_code?: string | null;
      building_id?: number | null;
      building_code?: string | null;
      assigned_floor: string;
    }>
  >([]);
  const [covOverrides, setCovOverrides] = useState<
    Array<{
      id: number;
      coverage_date: string;
      building_code?: string | null;
      floor_label: string;
      original_floor_user_name?: string | null;
      replacement_floor_user_name?: string | null;
      assigned_by_name?: string | null;
      reason?: string | null;
    }>
  >([]);
  const [covCandidates, setCovCandidates] = useState<
    Array<{
      id: number;
      name: string;
      campus_code?: string | null;
      building_id?: number | null;
      building_code?: string | null;
      assigned_floor: string;
    }>
  >([]);
  const [covPickMap, setCovPickMap] = useState<Record<number, number>>({});
  const [covActionBusyKey, setCovActionBusyKey] = useState<string | null>(null);
  const [queueSummary, setQueueSummary] = useState<{
    total_day_slots: number;
    completed_count: number;
    pending_exit_count: number;
    unsubmitted_overdue_count: number;
    visible_active_count: number;
    pending_escalations_count?: number;
  } | null>(null);
  const [liveWindowMode, setLiveWindowMode] = useState<string>("");
  const [rooms, setRooms] = useState<FloorRoom[]>([]);
  const [timeWindows, setTimeWindows] = useState<string[]>([]);
  const [liveTimeIst, setLiveTimeIst] = useState<string>("");
  const [calendarDay, setCalendarDay] = useState<AcademicCalendarDayItem | null>(null);
  const [tasks, setTasks] = useState<FloorTaskItem[]>([]);
  const [busy, setBusy] = useState(false);

  const [selectedTask, setSelectedTask] = useState<FloorTaskItem | null>(null);
  const [status, setStatus] = useState("HELD");
  const [huiActivity, setHuiActivity] = useState("AS_SCHEDULED");
  const [inTime, setInTime] = useState("");
  const [outTime, setOutTime] = useState("");
  const [substituteId, setSubstituteId] = useState("");
  const [remark, setRemark] = useState("");
  const [teacherArrivedOnTime, setTeacherArrivedOnTime] = useState(false);
  const [teacherArrivedAt, setTeacherArrivedAt] = useState("");
  const [delayReason, setDelayReason] = useState("");
  const [floorMissReason, setFloorMissReason] = useState("");
  const [floorWindowMinutes, setFloorWindowMinutes] = useState(30);
  const [activeWarnings, setActiveWarnings] = useState<FloorInchargeWarningItem[]>([]);
  const [ackWarningBusyId, setAckWarningBusyId] = useState<number | null>(null);
  const [waitingBusyId, setWaitingBusyId] = useState<number | null>(null);
  const [savingLog, setSavingLog] = useState(false);
  const [feedback, setFeedback] = useState<string | null>(null);
  const [bannerMsg, setBannerMsg] = useState<string | null>(null);
  const [shiftTarget, setShiftTarget] = useState<ShiftTargetSlot | null>(null);
  const isSuperHead = Boolean(user?.is_super_admin || user?.role === "ADMIN_HEAD");
  const canShiftTeacher = Boolean(isSuperHead || user?.role === "ACADEMIC_HEAD");

  // Weekly Accountability Report state
  const [reportDate, setReportDate] = useState<string>(() => getTodayIstYmd());
  const [reportBuildingId, setReportBuildingId] = useState<number>(0);
  const [selectedFloorUserId, setSelectedFloorUserId] = useState<number>(0);
  const [selectedBiUserId, setSelectedBiUserId] = useState<number>(0);
  const [weeklyReport, setWeeklyReport] = useState<FloorBuildingOversightPayload | null>(null);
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
      .catch((err) => {
        setBannerMsg(err instanceof Error ? err.message : "Failed to load floor setup metadata.");
      });
  }, [user]);

  const loadQueue = useCallback(async () => {
    setBusy(true);
    try {
      const qs = new URLSearchParams({ date });
      if (campusId > 0 && isSuperHead) qs.set("campus_id", String(campusId));
      if (buildingId > 0) qs.set("building_id", String(buildingId));
      if (floorLabel && floorLabel !== "ALL") qs.set("floor_label", floorLabel);
      if (timeWindow) qs.set("time_window", timeWindow);
      if (onlyLive) qs.set("only_live", "1");
      if (includeCompleted) qs.set("include_completed", "1");
      if (debouncedSearch.trim()) qs.set("search", debouncedSearch.trim());

      const res = await apiRequest<{
        success: boolean;
        data: {
          calendar_day?: AcademicCalendarDayItem | null;
          live_time_ist: string;
          live_window_mode?: string;
          floor_submission_window_minutes?: number;
          warnings?: FloorInchargeWarningItem[];
          queue_summary?: {
            total_day_slots: number;
            completed_count: number;
            pending_exit_count: number;
            unsubmitted_overdue_count: number;
            visible_active_count: number;
            pending_escalations_count?: number;
          };
          stationed_scope?: {
            campus_code?: string | null;
            building_id?: number | null;
            building_code?: string | null;
            building_name?: string | null;
            floor_label?: string | null;
            assigned_floors?: string[];
            assigned_room_ids?: number[];
            assigned_rooms?: Array<{
              id: number;
              building_id: number;
              building_code?: string | null;
              room_no: string;
              room_type: string;
              floor_label?: string | null;
            }>;
            is_locked_to_building?: boolean;
            is_locked_to_floor?: boolean;
            is_building_incharge?: boolean;
            assigned_buildings?: FloorBuilding[];
            self_leave?: ActiveLeaveBanner | null;
            covered_scopes?: Array<{
              id: number;
              building_id: number;
              building_code: string | null;
              floor_label: string;
            }>;
          };
          buildings: FloorBuilding[];
          floor_options?: string[];
          rooms: FloorRoom[];
          time_windows: string[];
          tasks: FloorTaskItem[];
        };
      }>(`/floor/queue?${qs.toString()}`);

      setLiveTimeIst(res.data.live_time_ist || "");
      setCalendarDay(res.data.calendar_day ?? null);
      setLiveWindowMode(res.data.live_window_mode || "");
      setFloorWindowMinutes(res.data.floor_submission_window_minutes ?? 30);
      setActiveWarnings(res.data.warnings || []);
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
    } catch (err) {
      setBannerMsg(err instanceof Error ? err.message : "Failed to load live floor queue.");
    } finally {
      setBusy(false);
    }
  }, [date, campusId, buildingId, floorLabel, timeWindow, onlyLive, includeCompleted, debouncedSearch, isSuperHead]);

  const loadWeeklyReport = useCallback(async () => {
    setReportBusy(true);
    try {
      const qs = new URLSearchParams({ date: reportDate });
      if (reportBuildingId > 0) {
        qs.set("building_id", String(reportBuildingId));
      }
      if (selectedFloorUserId > 0) {
        qs.set("floor_user_id", String(selectedFloorUserId));
      }
      if (selectedBiUserId > 0) {
        qs.set("building_incharge_user_id", String(selectedBiUserId));
      }
      const res = await apiRequest<{ success: boolean; data: FloorBuildingOversightPayload }>(
        `/floor/weekly-report?${qs.toString()}`
      );
      setWeeklyReport(res.data);
    } catch (err) {
      setBannerMsg(err instanceof Error ? err.message : "Failed to load floor accountability report.");
    } finally {
      setReportBusy(false);
    }
  }, [reportDate, reportBuildingId, selectedFloorUserId, selectedBiUserId]);

  const loadCoverageDesk = useCallback(async () => {
    setCovBusy(true);
    try {
      const res = await apiRequest<{
        success: boolean;
        data: {
          pending_floor_leaves?: typeof covPendingLeaves;
          uncovered_floor_leaves?: typeof covUncoveredLeaves;
          overrides?: typeof covOverrides;
          floor_incharges?: typeof covCandidates;
        };
      }>(`/governance/floor-coverage?date=${encodeURIComponent(covDate)}`);
      setCovPendingLeaves(res.data.pending_floor_leaves || []);
      setCovUncoveredLeaves(res.data.uncovered_floor_leaves || []);
      setCovOverrides(res.data.overrides || []);
      setCovCandidates(res.data.floor_incharges || []);
    } catch (err) {
      setBannerMsg(err instanceof Error ? err.message : "Failed to load floor leave coverage.");
    } finally {
      setCovBusy(false);
    }
  }, [covDate]);

  async function handleAssignFloorReplacementFromDesk(item: (typeof covUncoveredLeaves)[number]) {
    const replId = covPickMap[item.floor_user_id] || 0;
    if (!replId || !item.building_id) {
      setBannerMsg("Select a replacement Floor Incharge first.");
      return;
    }
    setCovActionBusyKey(`ov-${item.leave_id}`);
    try {
      const res = await apiRequest<{ message?: string }>("/governance/floor-coverage", {
        method: "POST",
        body: JSON.stringify({
          coverage_date: item.leave_date,
          building_id: item.building_id,
          floor_label: item.assigned_floor || "ALL",
          original_floor_user_id: item.floor_user_id,
          replacement_floor_user_id: replId,
        }),
      });
      setBannerMsg(res.message || "Replacement Floor Incharge assigned.");
      await loadCoverageDesk();
      await loadQueue();
    } catch (err) {
      setBannerMsg(err instanceof Error ? err.message : "Failed to assign replacement.");
    } finally {
      setCovActionBusyKey(null);
    }
  }

  async function handleFlagUncoveredNow() {
    setCovActionBusyKey("flag-now");
    try {
      const res = await apiRequest<{ message?: string }>("/governance/floor-coverage/flag-uncovered", {
        method: "POST",
        body: JSON.stringify({ date: covDate }),
      });
      setBannerMsg(res.message || "Checked uncovered floor leaves.");
      await loadCoverageDesk();
    } catch (err) {
      setBannerMsg(err instanceof Error ? err.message : "Failed to check uncovered floors.");
    } finally {
      setCovActionBusyKey(null);
    }
  }

  async function handleFloorSelfLeave(e: React.FormEvent) {
    e.preventDefault();
    setFloorLeaveBusy(true);
    try {
      const safeFrom = floorLeaveFromDate || date;
      const safeTo = floorLeaveToDate && floorLeaveToDate >= safeFrom ? floorLeaveToDate : safeFrom;
      const payload: Record<string, unknown> = {
        from_date: safeFrom,
        to_date: safeTo,
        leave_type: floorLeaveType,
        leave_scope: floorLeaveScope,
        reason: floorLeaveReason.trim(),
      };
      if (floorLeaveScope === "CUSTOM_WINDOW") {
        payload.start_time = floorLeaveStartTime;
        payload.end_time = floorLeaveEndTime;
      }
      const res = await apiRequest<{ message?: string }>("/my-leaves", {
        method: "POST",
        body: JSON.stringify(payload),
      });
      setFloorLeaveReason("");
      setFloorLeaveOpen(false);
      setBannerMsg(res.message || "Floor leave request submitted.");
      await loadQueue();
    } catch (err) {
      setBannerMsg(err instanceof Error ? err.message : "Failed to submit leave request.");
    } finally {
      setFloorLeaveBusy(false);
    }
  }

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

  useEffect(() => {
    if (!user) return;
    const canManage =
      user.is_super_admin ||
      user.role === "ADMIN_HEAD" ||
      user.role === "BUILDING_INCHARGE" ||
      Boolean(stationedScope?.is_building_incharge);
    if (!canManage) return;
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) void loadCoverageDesk();
    });
    return () => {
      cancelled = true;
    };
  }, [user, stationedScope?.is_building_incharge, activeTab, loadCoverageDesk]);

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
    const prop = task.missed_escalation?.proposed_payload;
    setStatus(task.monitoring_log?.status || prop?.status || "HELD");
    setHuiActivity(task.monitoring_log?.hui_activity || prop?.hui_activity || "AS_SCHEDULED");
    setInTime(task.monitoring_log?.actual_in_time || prop?.actual_in_time || task.start_time);

    // For a currently running class with no log yet, keep Exit empty until teacher actually exits;
    // when finishing Exit or logging an ended class, pre-fill end_time cleanly.
    const shouldPrefillExit = Boolean(
      task.exit_pending || task.has_ended || task.monitoring_log?.actual_out_time || prop?.actual_out_time
    );
    setOutTime(
      task.monitoring_log?.actual_out_time || prop?.actual_out_time || (shouldPrefillExit ? task.end_time : "")
    );
    setSubstituteId(
      task.monitoring_log?.substitute_faculty_id
        ? String(task.monitoring_log.substitute_faculty_id)
        : prop?.substitute_faculty_id
        ? String(prop.substitute_faculty_id)
        : task.scheduled_substitute_faculty_id
        ? String(task.scheduled_substitute_faculty_id)
        : ""
    );
    setRemark(task.monitoring_log?.remark || prop?.remark || "");
    const waitingActive = Boolean(
      task.monitoring_log?.teacher_arrived_on_time ??
        prop?.teacher_arrived_on_time ??
        task.teacher_waiting_on_time
    );
    setTeacherArrivedOnTime(waitingActive);
    setTeacherArrivedAt(
      task.monitoring_log?.teacher_arrived_at ||
        prop?.teacher_arrived_at ||
        task.waiting_arrived_at ||
        task.start_time
    );
    setDelayReason(
      task.monitoring_log?.delay_reason ||
        prop?.delay_reason ||
        task.waiting_reason ||
        ""
    );
    setFloorMissReason(
      task.monitoring_log?.floor_miss_reason ||
        task.missed_escalation?.floor_miss_reason ||
        ""
    );
    setFeedback(null);
  }

  async function acknowledgeFloorWarningBanner(warningId: number) {
    if (ackWarningBusyId !== null) return;
    setAckWarningBusyId(warningId);
    try {
      await apiRequest(`/floor/warnings/${warningId}/acknowledge`, { method: "POST" });
      await loadQueue();
    } catch (err) {
      setBannerMsg(err instanceof Error ? err.message : "Failed to acknowledge floor warning.");
    } finally {
      setAckWarningBusyId(null);
    }
  }

  async function toggleWaitingOnTime(task: FloorTaskItem, enable: boolean) {
    setWaitingBusyId(task.id);
    try {
      const res = await apiRequest<{ success: boolean; message?: string }>(
        `/floor/dpr-tasks/${task.id}/mark-waiting`,
        {
          method: "POST",
          body: JSON.stringify({
            waiting: enable,
            arrived_at: liveTimeIst || task.start_time,
            reason: "Waiting outside for previous class to finish",
          }),
        }
      );
      setBannerMsg(
        res.message || "Teacher waiting status updated."
      );
      setTimeout(() => setBannerMsg(null), 4000);
      await loadQueue();
    } catch (err) {
      setBannerMsg(
        err instanceof Error ? err.message : "Failed to update waiting status."
      );
      setTimeout(() => setBannerMsg(null), 4000);
    } finally {
      setWaitingBusyId(null);
    }
  }

  function renderWaitingChip(task: FloorTaskItem, compact = false) {
    if (task.monitoring_log || task.has_ended) return null;
    const isWaiting = Boolean(task.teacher_waiting_on_time);
    const busyBtn = waitingBusyId === task.id;
    return (
      <button
        type="button"
        disabled={busyBtn}
        onClick={() => void toggleWaitingOnTime(task, !isWaiting)}
        title={
          isWaiting
            ? "Click to clear On-Time Waiting mark"
            : "Tick if teacher arrived on time and is waiting for prior class exit"
        }
        className={`inline-flex items-center gap-1 rounded-lg border font-semibold whitespace-nowrap shrink-0 btn-tactile disabled:opacity-50 ${
          compact ? "px-2.5 py-1 text-[11px]" : "px-3 py-1.5 text-xs"
        } ${
          isWaiting
            ? "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
            : "bg-white border-slate-200 hover:border-[#3B4FBF]/45 text-[#010440]"
        }`}
      >
        <CheckCircle2 className={`w-3 h-3 shrink-0 ${isWaiting ? "text-[#495113]" : "text-[#3B4FBF]"}`} />
        {isWaiting
          ? `On Time (${task.waiting_arrived_at || task.start_time})`
          : "Waiting On Time"}
      </button>
    );
  }

  async function submitLog(e: React.FormEvent) {
    e.preventDefault();
    if (!selectedTask || savingLog) return;
    setSavingLog(true);
    setFeedback(null);
    const isFloorEscalateMode = Boolean(
      selectedTask.floor_window_expired && !isBuildingRole && !isSuperHead
    );
    const isWindowFixMode = Boolean(
      selectedTask.floor_window_expired && (isBuildingRole || isSuperHead)
    );
    const endpoint = isFloorEscalateMode
      ? `/floor/dpr-tasks/${selectedTask.id}/escalate-missed`
      : `/floor/dpr-tasks/${selectedTask.id}/log`;

    try {
      const res = await apiRequest<{ success: boolean; message?: string }>(
        endpoint,
        {
          method: "POST",
          body: JSON.stringify({
            status,
            hui_activity: huiActivity,
            actual_in_time: inTime || null,
            actual_out_time: outTime || null,
            substitute_faculty_id: substituteId ? Number(substituteId) : null,
            remark: remark || null,
            teacher_arrived_on_time: teacherArrivedOnTime,
            teacher_arrived_at: teacherArrivedOnTime ? (teacherArrivedAt || null) : null,
            delay_reason: delayReason.trim() || null,
            ...(isFloorEscalateMode || isWindowFixMode
              ? { floor_miss_reason: floorMissReason.trim() || null }
              : {}),
          }),
        }
      );
      setSelectedTask(null);
      setBannerMsg(
        res.message || "Floor entry applied directly (No Admin Approval Needed)."
      );
      setTimeout(() => setBannerMsg(null), 6500);
      await loadQueue();
    } catch (err) {
      if (err instanceof ApiError) {
        setFeedback(err.message);
      } else {
        setFeedback("Failed to save monitoring entry.");
      }
    } finally {
      setSavingLog(false);
    }
  }

  if (loading || !user) {
    return <LoadingState label="Loading Floor Incharge Monitor..." />;
  }

  const isStrictFloorMode = liveWindowMode === "STRICT_10M_PRESTART_AND_PENDING_EXITS";
  const activeDateStr = activeTab === "queue" ? date : activeTab === "coverage" ? covDate : reportDate;
  const isViewingToday = activeDateStr === todayIst;
  const isBuildingRole = Boolean(stationedScope?.is_building_incharge || user.role === "BUILDING_INCHARGE");
  const canManageFloorCoverage = isBuildingRole || isSuperHead;
  const covAlertCount = covPendingLeaves.length + covUncoveredLeaves.length;
  const isHolidayPaused = Boolean(
    calendarDay &&
      (calendarDay.day_type === "HOLIDAY" || calendarDay.day_type === "VACATION") &&
      calendarDay.blocks_schedule &&
      !calendarDay.is_half_day &&
      calendarDay.applies_to !== "STUDENTS_ONLY"
  );

  function renderTaskActionButton(t: FloorTaskItem, size: "xs" | "sm" = "xs") {
    const padClass = size === "sm" ? "px-3 py-1.5 text-xs" : "px-2.5 py-1 text-[11px]";
    if (isHolidayPaused) {
      return (
        <button
          type="button"
          disabled
          className={`${padClass} rounded-lg border border-amber-300 bg-amber-50 text-amber-900 font-semibold whitespace-nowrap shrink-0 cursor-not-allowed`}
        >
          Holiday Paused
        </button>
      );
    }
    const isCompleted = Boolean(t.monitoring_log && !t.exit_pending);
    const locked = Boolean(t.monitoring_log?.is_locked);
    const expired = Boolean(t.floor_window_expired || t.entry_window_expired || t.exit_window_expired);
    const canFixMissed = expired && !isCompleted && (isBuildingRole || isSuperHead);
    const canFixEscalated = expired && isBuildingRole;
    const canEscalate = Boolean((t.can_floor_escalate || expired) && !isCompleted && !isBuildingRole && !isSuperHead);
    const blockedPremature = !t.monitoring_log && !expired && t.can_log_now === false && !isSuperHead && !isBuildingRole;
    const blockedPrior = Boolean(t.blocked_by_prior_task && !isSuperHead && !isBuildingRole && !canEscalate && !canFixMissed);
    const isLockedForFloor = locked && !isSuperHead && !isBuildingRole;

    if (canFixMissed || (canFixEscalated && !isCompleted)) {
      return (
        <button
          type="button"
          onClick={() => openLogger(t)}
          className={`${padClass} rounded-lg border-0 font-semibold whitespace-nowrap shrink-0 btn-tactile bg-rose-600 hover:bg-rose-700 text-white`}
        >
          {t.missed_escalation ? "Review & Fix" : "Fix Missed"}
        </button>
      );
    }

    if (canEscalate) {
      return (
        <button
          type="button"
          onClick={() => openLogger(t)}
          className={`${padClass} rounded-lg border-0 font-semibold whitespace-nowrap shrink-0 btn-tactile bg-amber-600 hover:bg-amber-700 text-white`}
        >
          Submit Late (Reason)
        </button>
      );
    }

    return (
      <button
        type="button"
        disabled={blockedPremature || blockedPrior || isLockedForFloor}
        onClick={() => openLogger(t)}
        className={`${padClass} rounded-lg border-0 font-semibold whitespace-nowrap shrink-0 btn-tactile disabled:opacity-50 disabled:cursor-not-allowed ${
          t.exit_pending || t.exit_required_now
            ? "bg-amber-600 hover:bg-amber-700 text-white"
            : "bg-[#3B4FBF] hover:bg-[#010440] text-white"
        }`}
      >
        {blockedPremature
          ? `Wait ${t.start_time}`
          : blockedPrior
          ? "Finish Prior"
          : isLockedForFloor
          ? "Locked"
          : t.exit_pending || (t.has_ended && !t.monitoring_log)
          ? "Submit Exit"
          : t.monitoring_log
          ? "Override"
          : "Log Entry"}
      </button>
    );
  }
  const assignedFloorSummaryText =
    (stationedScope?.assigned_floors?.length || 0) > 0
      ? stationedScope?.assigned_floors?.join(", ")
      : stationedScope?.floor_label || "All Floors";
  const assignedRoomsCount = stationedScope?.assigned_room_ids?.length || 0;
  const assignedBldCodes = (stationedScope?.assigned_buildings || user.assigned_buildings || [])
    .map((b) => b.code)
    .join(", ");
  const floorScopeLabel = isSuperHead
    ? `${user.campus?.code || "ALL"} · All Buildings & Floors`
    : [
        isBuildingRole
          ? `Assigned: ${assignedBldCodes || buildings.map((b) => b.code).join(", ") || "Building Oversight"}`
          : assignedBldCodes || user.campus?.code || "CAMPUS",
        assignedFloorSummaryText,
        assignedRoomsCount > 0 ? `+${assignedRoomsCount} Room${assignedRoomsCount === 1 ? "" : "s"}` : null,
      ]
        .filter(Boolean)
        .join(" · ");

  function selectFloorDate(nextDate: string) {
    const safe = isSuperHead ? nextDate : clampMaxDateYmd(nextDate, todayIst);
    if (activeTab === "queue") setDate(safe);
    else setReportDate(safe);
  }

  return (
    <AppShell
      user={user}
      title={isBuildingRole ? "Building & Floor Live Monitor" : "Floor Manager Home"}
      subtitle="Live room queue, exit tracking & floor coverage"
      headerActions={
        <div className="flex items-center gap-1.5 w-full sm:w-auto">
          {liveTimeIst && (
            <span className="px-2.5 py-1.5 rounded-lg bg-[#F6F8FA] border border-slate-200 text-[11px] font-mono font-semibold text-[#010440] whitespace-nowrap tabular-nums">
              IST {liveTimeIst}
            </span>
          )}
          <button
            type="button"
            onClick={() => selectFloorDate(shiftDateYmd(activeDateStr, -1))}
            aria-label="Previous Day"
            className="p-1.5 rounded-lg border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-[#010440] btn-tactile shrink-0"
          >
            <ChevronLeft className="w-3.5 h-3.5" />
          </button>
          <input
            type="date"
            max={isSuperHead ? undefined : todayIst}
            value={activeDateStr}
            onChange={(e) => selectFloorDate(e.target.value)}
            className="flex-1 sm:flex-none sm:w-auto px-2.5 py-1.5 text-xs font-medium border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white text-[#010440] tabular-nums"
          />
          {!isViewingToday && (
            <button
              type="button"
              onClick={() => selectFloorDate(todayIst)}
              className="px-2.5 py-1.5 rounded-lg border border-[#3B4FBF]/40 bg-[#EEF2FF] text-[#3B4FBF] text-xs font-bold whitespace-nowrap btn-tactile shrink-0"
            >
              Today
            </button>
          )}
        </div>
      }
    >
      {/* Unified App Home Hero for Floor & Building Incharge */}
      <div className="mb-4">
        <RoleAppHomeHero
          monogram={getInitialsMonogram(user.name, isBuildingRole ? "BH" : "FLR")}
          avatarUrl={user.avatar_url}
          eyebrow={
            isBuildingRole ? "Building Incharge Live Desk" : isSuperHead ? "Admin Floor Monitor" : "Floor Incharge Home"
          }
          title={user.name}
          subtitle={`${floorScopeLabel} · ${formatShortIstDate(activeDateStr)}`}
          badges={[
            ...(user.campus?.code ? [{ label: user.campus.code, accent: "olive" as const }] : []),
            ...(liveTimeIst ? [{ label: `IST ${liveTimeIst}`, accent: "cobalt" as const }] : []),
            { label: isViewingToday ? "Today Live" : "Past Logs", accent: "dark" },
          ]}
          rightSlot={
            <div className="flex flex-wrap items-center gap-1.5 lg:justify-end">
              {!isSuperHead && (
                <button
                  type="button"
                  onClick={() => {
                    setFloorLeaveFromDate(date);
                    setFloorLeaveToDate(date);
                    setFloorLeaveOpen(true);
                  }}
                  className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-md border border-amber-300 bg-amber-50 hover:bg-amber-100 text-amber-950 text-xs font-semibold whitespace-nowrap btn-tactile"
                >
                  <CalendarOff className="w-3.5 h-3.5" strokeWidth={1.6} />
                  <span>Mark Leave / Request Cover</span>
                </button>
              )}
              {overdueExitTasks.length > 0 && activeTab === "queue" && (
                <button
                  type="button"
                  onClick={() => openLogger(overdueExitTasks[0])}
                  className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-md border-0 bg-[#99A637] hover:bg-[#88942e] text-[#010440] text-xs font-semibold whitespace-nowrap btn-tactile"
                >
                  <LogOut className="w-3.5 h-3.5" strokeWidth={1.6} />
                  <span>Submit Exit ({overdueExitTasks[0].room_no || overdueExitTasks[0].start_time})</span>
                </button>
              )}
            </div>
          }
          stats={[
            {
              label: "Visible Queue",
              value: `${stats.total} Slots`,
              sub: `${stats.pending} Pending entry`,
              tone: stats.pending > 0 ? "cobalt" : "default",
            },
            {
              label: "Exit Due Now",
              value: `${stats.exitPending}`,
              sub: overdueExitTasks.length > 0 ? "Submit Out-Time now" : "All rooms cleared",
              tone: stats.exitPending > 0 ? "amber" : "default",
            },
            {
              label: "Completed Today",
              value: queueSummary
                ? `${queueSummary.completed_count}/${queueSummary.total_day_slots}`
                : `${stats.logged}`,
              sub: "Logged & exited",
              tone: "olive",
            },
            {
              label: "Overdue Slots",
              value: `${queueSummary?.unsubmitted_overdue_count ?? 0}`,
              sub: isStrictFloorMode ? `Strict ${floorWindowMinutes}m window` : "Direct log mode",
              tone: (queueSummary?.unsubmitted_overdue_count ?? 0) > 0 ? "rose" : "default",
            },
          ]}
          actions={[
            {
              label: `Queue${stats.pending + stats.exitPending > 0 ? ` (${stats.pending + stats.exitPending})` : ""}`,
              icon: <Building2 className="w-3.5 h-3.5 shrink-0" />,
              active: activeTab === "queue",
              onClick: () => setActiveTab("queue"),
            },
            ...(canManageFloorCoverage
              ? [
                  {
                    label: `Leave & Coverage${covAlertCount > 0 ? ` (${covAlertCount})` : ""}`,
                    icon: <UserCheck className="w-3.5 h-3.5 shrink-0" />,
                    active: activeTab === "coverage",
                    onClick: () => setActiveTab("coverage"),
                  },
                ]
              : []),
            ...((user.role === "FLOOR_INCHARGE" || user.role === "BUILDING_INCHARGE")
              ? [
                  {
                    label: "Notices & Faults",
                    icon: <FileText className="w-3.5 h-3.5 shrink-0" />,
                    active: activeTab === "notices",
                    onClick: () => setActiveTab("notices"),
                  },
                ]
              : []),
          ]}
        />
      </div>

      {activeTab === "queue" ? (
        <>
          <div className="card-clean rounded-xl p-3.5 mb-4 space-y-2.5 bg-white">
            <div className="grid grid-cols-2 lg:grid-cols-5 gap-2 text-xs">
              {isSuperHead ? (
                <select
                  aria-label="Filter Campus"
                  value={campusId}
                  onChange={(e) => {
                    setCampusId(Number(e.target.value));
                    setBuildingId(0);
                    setFloorLabel("ALL");
                    setTimeWindow("");
                  }}
                  className="w-full px-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white font-semibold text-[#010440]"
                >
                  {(meta?.campuses || []).map((c) => (
                    <option key={c.id} value={c.id}>
                      {c.code} — {c.name}
                    </option>
                  ))}
                </select>
              ) : stationedScope?.is_building_incharge ? (
                <div className="px-3 py-1.5 rounded-lg bg-[#3B4FBF]/[0.09] border border-[#3B4FBF]/20 text-[#010440] text-xs font-semibold flex items-center truncate">
                  BI · {stationedScope.assigned_buildings?.length || buildings.length} Bldg
                  {(stationedScope.assigned_floors?.length || 0) > 0
                    ? ` · ${stationedScope.assigned_floors?.join(", ")}`
                    : ""}
                  {(stationedScope.assigned_room_ids?.length || 0) > 0
                    ? ` · ${rooms.length} Rooms`
                    : ""}
                </div>
              ) : (
                <div className="px-3 py-1.5 rounded-lg bg-[#3B4FBF]/[0.09] border border-[#3B4FBF]/20 text-[#010440] text-xs font-semibold flex items-center truncate">
                  {[
                    (stationedScope?.assigned_buildings?.length || 0) > 0
                      ? stationedScope?.assigned_buildings?.map((b) => b.code).join(", ")
                      : stationedScope?.building_code || user.campus?.code || "CAMPUS",
                    (stationedScope?.assigned_floors?.length || 0) > 0
                      ? stationedScope?.assigned_floors?.join(", ")
                      : stationedScope?.floor_label,
                    (stationedScope?.assigned_room_ids?.length || 0) > 0
                      ? `${rooms.length} Rooms`
                      : null,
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
                className="w-full px-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white font-semibold text-[#010440] disabled:bg-[#F6F8FA]"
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
                className="w-full px-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white font-semibold text-[#010440] disabled:bg-[#F6F8FA]"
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
                className="w-full px-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white font-medium text-[#010440] tabular-nums"
              >
                <option value="">Active Window ({timeWindows.length})</option>
                {timeWindows.map((tw) => (
                  <option key={tw} value={tw}>
                    Slot {tw}
                  </option>
                ))}
              </select>

              <div className="col-span-2 lg:col-span-1 relative min-w-0">
                <Search className="w-3.5 h-3.5 text-[#4B71BF] absolute left-2.5 top-2" />
                <input
                  type="text"
                  value={search}
                  onChange={(e) => setSearch(e.target.value)}
                  placeholder="Faculty, room (B4-09), batch..."
                  className="w-full pl-8 pr-3 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-[#F6F8FA] focus:bg-white focus:outline-none"
                />
              </div>
            </div>

            <div className="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-slate-200/50">
              <div className="flex flex-wrap items-center justify-start gap-1.5 tabular-nums w-full sm:w-auto">
                {isSuperHead && (
                  <button
                    type="button"
                    onClick={() => {
                      setOnlyLive((v) => !v);
                      setTimeWindow("");
                    }}
                    className={`inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg text-xs font-semibold whitespace-nowrap shrink-0 btn-tactile ${
                      onlyLive
                        ? "bg-[#99A637] hover:bg-[#88942e] text-[#010440] border-0 font-bold"
                        : "bg-white text-[#010440] border border-slate-200 hover:border-[#3B4FBF]/45"
                    }`}
                  >
                    <Clock className="w-3.5 h-3.5" />
                    {floorWindowMinutes}m Live Window
                  </button>
                )}

                <button
                  type="button"
                  onClick={() => setIncludeCompleted((v) => !v)}
                  className={`inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg text-xs font-semibold border whitespace-nowrap shrink-0 btn-tactile ${
                    includeCompleted
                      ? "bg-[#3B4FBF]/[0.10] text-[#010440] border-[#3B4FBF]/35"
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
                    className={`px-2.5 py-1.5 rounded-lg text-xs font-semibold border whitespace-nowrap shrink-0 btn-tactile ${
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
                  className={`inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg text-xs font-semibold border whitespace-nowrap btn-tactile ${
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
                  className={`inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg text-xs font-semibold border whitespace-nowrap btn-tactile ${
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

            <div className="text-[11px] text-[#010440] bg-[#F6F8FA] border border-slate-200 rounded-lg px-3 py-1.5 font-medium flex flex-wrap items-center justify-between gap-1.5">
              <span className="inline-flex items-center gap-1.5">
                <Building2 className="w-3.5 h-3.5 text-[#3B4FBF] shrink-0" />
                <span>
                  {isStrictFloorMode
                    ? `Live Floor Mode (${floorWindowMinutes}m Window)`
                    : `Oversight Mode (${floorWindowMinutes}m Window)`}
                </span>
                <InfoHint
                  text={
                    isStrictFloorMode
                      ? `Completed entries lock immediately. Submissions past the ${floorWindowMinutes}m deadline require a Floor Miss Reason — Teacher attendance updates right away while counting under Floor Defaults.`
                      : `Floor defaults auto-apply clean Teacher data while counting permanently in your Floor Report & Warning console; Building Incharge can override or warn anytime.`
                  }
                />
              </span>
              {typeof queueSummary?.pending_escalations_count === "number" &&
                queueSummary.pending_escalations_count > 0 && (
                  <span className="px-2 py-0.5 rounded-lg bg-rose-600 text-white font-mono text-[10px] font-bold">
                    {queueSummary.pending_escalations_count} Missed Escalations
                  </span>
                )}
            </div>
          </div>

          {calendarDay && (
            <div
              className={`mb-4 px-4 py-2.5 rounded-md border text-xs flex flex-wrap items-center justify-between gap-2 font-medium ${
                calendarDay.day_type === "HOLIDAY" || calendarDay.day_type === "VACATION"
                  ? "border-amber-300 bg-amber-50 text-amber-950"
                  : calendarDay.day_type === "EXAM_DAY"
                  ? "border-[#3B4FBF]/40 bg-[#EEF1FA] text-[#010440]"
                  : "border-[#99A637]/60 bg-[#F3F5E4] text-[#3F4A0E]"
              }`}
            >
              <div>
                <strong>
                  {calendarDay.day_type}
                  {calendarDay.blocks_schedule ? " (Locked)" : ""}:
                </strong>{" "}
                {calendarDay.title} ({calendarDay.campus_code})
                {calendarDay.description ? ` — ${calendarDay.description}` : ""}
                {calendarDay.is_half_day ? " · Half Day (0.5d)" : ""}
                {calendarDay.blocks_schedule && calendarDay.applies_to !== "STUDENTS_ONLY"
                  ? " · Floor overdue alerts paused for this holiday."
                  : ""}
              </div>
            </div>
          )}

          {stationedScope?.self_leave && (
            <div className="mb-4 p-3 rounded-md bg-amber-50 border border-amber-300 text-xs text-amber-950 flex flex-wrap items-center justify-between gap-2 font-medium">
              <div>
                <strong>YOU ARE ON LEAVE ({stationedScope.self_leave.status}):</strong>{" "}
                {stationedScope.self_leave.leave_type} · {stationedScope.self_leave.scope_label}
                {stationedScope.self_leave.replacement_user_name
                  ? ` · Replacement: ${stationedScope.self_leave.replacement_user_name}`
                  : " · Pending Building Incharge replacement cover"}
              </div>
            </div>
          )}

          {(stationedScope?.covered_scopes?.length || 0) > 0 && (
            <div className="mb-4 p-3 rounded-md bg-[#3B4FBF]/10 border border-[#3B4FBF]/30 text-xs text-[#010440] flex flex-wrap items-center gap-2 font-medium">
              <UserCheck className="w-4 h-4 text-[#3B4FBF] shrink-0" />
              <span>
                <strong>Covering Assignment Active:</strong>{" "}
                {(stationedScope?.covered_scopes || [])
                  .map((cs) => `${cs.building_code || "Bldg"} (${cs.floor_label})`)
                  .join(", ")}
              </span>
            </div>
          )}

          {(() => {
            const openBannerWarnings = activeWarnings.filter((w) => {
              if (w.status !== "OPEN" || isSuperHead) return false;
              if (isBuildingRole) {
                return w.floor_user_id === user.id;
              }
              return true;
            });
            if (openBannerWarnings.length === 0) return null;
            return (
              <div className="mb-4 p-3 rounded-md bg-rose-50 border border-rose-300 text-xs space-y-2">
                <div className="flex flex-wrap items-center justify-between gap-2 font-bold text-rose-900">
                  <div className="flex items-center gap-2">
                    <AlertTriangle className="w-4 h-4 shrink-0 text-rose-700" />
                    <span>
                      {isBuildingRole
                        ? openBannerWarnings.some((w) => w.category === "UNCOVERED_FLOOR")
                          ? `Building Incharge Alert(s) & Uncovered Floors (${openBannerWarnings.length})`
                          : `Open Warning(s) from Academic Head (${openBannerWarnings.length})`
                        : `Open Floor Warning(s) from Building Incharge (${openBannerWarnings.length})`}
                    </span>
                  </div>
                  {isBuildingRole && canManageFloorCoverage && (
                    <button
                      type="button"
                      onClick={() => setActiveTab("coverage")}
                      className="px-2.5 py-1 rounded-lg bg-[#3B4FBF] hover:bg-[#010440] text-white text-[11px] font-semibold whitespace-nowrap btn-tactile"
                    >
                      Assign Replacement
                    </button>
                  )}
                </div>
                <div className="space-y-1.5">
                  {openBannerWarnings.slice(0, 3).map((w) => (
                    <div
                      key={w.id}
                      className="p-2 rounded-lg bg-white border border-rose-200 flex flex-col sm:flex-row sm:items-center justify-between gap-2"
                    >
                      <div className="min-w-0">
                        <div className="font-semibold text-[#010440]">
                          <span className="font-mono text-[10px] text-rose-700 mr-1.5">
                            [{w.category} · {w.warning_date}]
                          </span>
                          {w.reason}
                        </div>
                        <div className="text-[10px] text-slate-500">
                          Issued by {w.issued_by_name || (isBuildingRole ? "System Policy" : "Building Incharge")}
                          {w.building_code ? ` · ${w.building_code}` : ""}
                        </div>
                      </div>
                      <button
                        type="button"
                        disabled={ackWarningBusyId === w.id}
                        onClick={() => void acknowledgeFloorWarningBanner(w.id)}
                        className="px-2.5 py-1 rounded-lg bg-[#010440] hover:bg-[#3B4FBF] text-white border-0 text-[11px] font-semibold whitespace-nowrap shrink-0 btn-tactile disabled:opacity-60"
                      >
                        {ackWarningBusyId === w.id ? "..." : "Acknowledge"}
                      </button>
                    </div>
                  ))}
                </div>
              </div>
            );
          })()}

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
                className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-amber-600 hover:bg-amber-700 text-white text-xs font-bold whitespace-nowrap btn-tactile self-start sm:self-auto"
              >
                <LogOut className="w-3.5 h-3.5" />
                Submit Exit Now ({overdueExitTasks[0].room_no || overdueExitTasks[0].start_time})
              </button>
            </div>
          )}

          {bannerMsg && (
            <div className="mb-4 px-3.5 py-2 rounded-lg bg-[#99A637]/15 border border-[#99A637]/50 text-xs font-semibold text-[#010440]">
              {bannerMsg}
            </div>
          )}

          {busy ? (
            <LoadingState label="Loading room & teacher queue..." compact />
          ) : visibleTasks.length === 0 ? (
            <div className="card-clean rounded-xl p-10 text-center text-xs text-slate-500">
              No active batches right now (batches appear 10 minutes before start time, plus any pending class exits).
            </div>
          ) : viewMode === "rooms" ? (
            <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4 gap-3">
              {roomOccupancyCards.slice(0, 60).map((roomGroup) => (
                <div key={roomGroup.key} className="card-clean rounded-xl overflow-hidden flex flex-col">
                  <div className="px-3.5 py-2 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] flex items-center justify-between gap-2">
                    <div className="min-w-0 truncate">
                      <span className="font-mono text-xs font-bold">
                        {roomGroup.buildingCode} · Room {roomGroup.roomNo}
                      </span>
                      <span className="ml-2 text-[10px] px-1.5 py-0.5 rounded bg-white border border-slate-200 text-slate-600 font-medium">
                        {roomGroup.floorLabel}
                      </span>
                    </div>
                    <span className="text-[10px] font-mono text-slate-500 tabular-nums shrink-0">
                      {roomGroup.tasks.length} slot(s)
                    </span>
                  </div>
                  <div className="divide-y divide-[#CCD3D9]/50 bg-white">
                    {roomGroup.tasks.map((t) => {
                      const locked = Boolean(t.monitoring_log?.is_locked);
                      const blockedPremature = !t.monitoring_log && !t.floor_window_expired && t.can_log_now === false && !isSuperHead && !isBuildingRole;
                      const blockedPrior = Boolean(t.blocked_by_prior_task && !isSuperHead && !isBuildingRole);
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
                                <span className="text-[10px] font-bold px-1.5 py-0.5 rounded-lg bg-indigo-50 border border-indigo-200 text-[#010440]">
                                  Starts ≤10m
                                </span>
                              )}
                              <span className="text-[10px] font-semibold px-2 py-0.5 rounded-lg bg-[#F6F8FA] border border-slate-200 text-[#010440]">
                                {t.short_class_label || t.task_type}
                              </span>
                            </div>
                          </div>

                          <div className="flex items-center gap-2 min-w-0 flex-wrap">
                            <span
                              className={`font-mono text-xs font-bold px-2 py-0.5 rounded-lg border shrink-0 ${
                                t.teacher_on_leave
                                  ? "bg-rose-50 border-rose-300 text-rose-800 line-through"
                                  : "bg-[#F6F8FA] border-slate-200 text-[#010440]"
                              }`}
                            >
                              {t.faculty_code}
                            </span>
                            <span className="text-xs font-semibold text-[#010440] truncate">
                              {t.faculty_name}
                            </span>
                            {t.teacher_on_leave && (
                              <span className="text-[10px] font-bold px-1.5 py-0.5 rounded-lg bg-amber-100 border border-amber-300 text-amber-950 shrink-0">
                                ON {t.leave_type || "LEAVE"}
                                {t.scheduled_substitute_code ? ` → Sub ${t.scheduled_substitute_code}` : " · Needs Sub"}
                              </span>
                            )}
                            {!t.teacher_on_leave && t.scheduled_substitute_code && (
                              <span className="text-[10px] font-bold px-1.5 py-0.5 rounded-lg bg-[#99A637]/25 text-[#010440] shrink-0">
                                Sub: {t.scheduled_substitute_code}
                              </span>
                            )}
                          </div>

                          {t.batch_display && (
                            <div className="text-[11px] text-slate-600 truncate">
                              Batch: <strong className="text-[#010440]">{t.batch_display}</strong>
                            </div>
                          )}

                          {blockedPrior && t.blocked_by_prior_task && (
                            <div className="text-[10px] font-semibold text-rose-700 bg-rose-50 border border-rose-200 rounded-lg px-2 py-1">
                              Blocked: Close prior exit {t.blocked_by_prior_task.label} first
                            </div>
                          )}

                          {t.monitoring_log?.teacher_arrived_on_time &&
                            (t.monitoring_log.late_room_join_minutes ?? 0) > 0 && (
                              <div className="text-[10px] font-semibold text-[#3B4FBF] bg-indigo-50 border border-indigo-200 rounded-lg px-2 py-1 truncate">
                                Room joined +{t.monitoring_log.late_room_join_minutes}m late ({t.monitoring_log.actual_in_time}) · Teacher On Time ({t.monitoring_log.delay_reason || "Wait"})
                              </div>
                            )}

                          <div className="flex items-center justify-between gap-1.5 pt-1 flex-wrap">
                            {t.monitoring_log ? (
                              <span
                                className={`inline-flex items-center gap-1 px-2 py-0.5 rounded-lg border text-[11px] font-semibold tabular-nums ${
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
                              <span
                                className={`px-2 py-0.5 rounded-lg border text-[11px] font-semibold ${
                                  t.floor_window_expired
                                    ? "bg-rose-50 border-rose-300 text-rose-800"
                                    : "bg-amber-50 border-amber-200 text-amber-900"
                                }`}
                              >
                                {t.floor_window_expired
                                  ? t.entry_window_expired
                                    ? `Entry Missed (${floorWindowMinutes}m)`
                                    : `Exit Missed (${floorWindowMinutes}m)`
                                  : blockedPremature
                                  ? `Upcoming (${t.start_time})`
                                  : t.exit_required_now
                                  ? "Exit Submission Due"
                                  : `Open until ${t.entry_deadline || t.end_time}`}
                              </span>
                            )}

                            {t.monitoring_log?.floor_defaulted && (
                              <span className="px-1.5 py-0.5 rounded-lg bg-rose-50 border border-rose-200 text-[10px] font-bold text-rose-800">
                                Floor Default
                              </span>
                            )}
                            {t.missed_escalation && t.missed_escalation.status === "PENDING" && (
                              <span className="px-1.5 py-0.5 rounded-lg bg-amber-50 border border-amber-300 text-[10px] font-semibold text-amber-900">
                                Escalated ({t.missed_escalation.miss_type})
                              </span>
                            )}

                            <div className="flex items-center gap-1.5 ml-auto">
                              {renderWaitingChip(t, true)}
                              {renderTaskActionButton(t, "xs")}
                            </div>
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
              <div className="hidden md:block card-clean rounded-xl overflow-hidden bg-white">
                <div className="overflow-x-auto ocs-scroll">
                  <table className="w-full text-xs text-left tabular-nums">
                    <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                      <tr>
                        <th className="px-2.5 py-2 whitespace-nowrap">Slot</th>
                        <th className="px-2.5 py-2">Faculty</th>
                        <th className="px-2.5 py-2">Block &amp; Room</th>
                        <th className="px-2.5 py-2">Batch / Work</th>
                        <th className="px-2.5 py-2">Entry / Exit Status</th>
                        <th className="px-2.5 py-2 whitespace-nowrap text-right">Action</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-[#CCD3D9]/60">
                      {visibleTasks.slice(0, 120).map((t) => {
                        const blockedPremature = !t.monitoring_log && !t.floor_window_expired && t.can_log_now === false && !isSuperHead && !isBuildingRole;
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
                            <td className="px-2.5 py-2">
                              <div className="cell-2line max-w-[170px]">
                                <span
                                  className={`font-mono font-bold ${
                                    t.teacher_on_leave ? "line-through text-rose-700" : "text-[#010440]"
                                  }`}
                                >
                                  {t.faculty_code}
                                </span>{" "}
                                {t.faculty_name}
                              </div>
                              {t.teacher_on_leave && (
                                <div className="text-[10px] font-bold text-amber-900">
                                  ON {t.leave_type || "LEAVE"}
                                  {t.scheduled_substitute_code
                                    ? ` → Sub ${t.scheduled_substitute_code}`
                                    : " · Needs Sub"}
                                </div>
                              )}
                              {!t.teacher_on_leave && t.scheduled_substitute_code && (
                                <div className="text-[10px] font-bold text-[#3B4FBF]">
                                  Sub: {t.scheduled_substitute_code}
                                </div>
                              )}
                            </td>
                            <td className="px-2.5 py-2">
                              <div>
                                {t.building_code || "—"} · <strong>{t.room_no || "COMMON"}</strong>
                              </div>
                              {t.floor_label && (
                                <div className="text-[10px] text-[#4B71BF] font-semibold">
                                  {t.floor_label}
                                </div>
                              )}
                            </td>
                            <td className="px-2.5 py-2">
                              <div className="cell-2line max-w-[175px]">
                                {t.batch_display || t.short_class_label || t.task_type}
                              </div>
                            </td>
                            <td className="px-2.5 py-2">
                              <div className="flex items-center gap-1.5 flex-wrap">
                                {t.monitoring_log ? (
                                  <span
                                    className={`inline-flex items-center gap-1 px-2 py-0.5 rounded-lg border text-[11px] font-semibold ${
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
                                      : `${t.monitoring_log.status} · ${t.monitoring_log.actual_in_time || "—"}–${t.monitoring_log.actual_out_time || "—"} (${
                                          t.monitoring_log.segment_credits && t.monitoring_log.segment_credits.length > 0
                                            ? t.monitoring_log.segment_credits
                                                .map((sc) => `${sc.faculty_code || "SS"} ${sc.credit_minutes}m`)
                                                .join(" + ")
                                            : `${t.monitoring_log.credit_minutes}m`
                                        })`}
                                  </span>
                                ) : (
                                  <span
                                    className={`px-2 py-0.5 rounded-lg border text-[11px] font-semibold ${
                                      t.floor_window_expired
                                        ? "bg-rose-50 border-rose-300 text-rose-800"
                                        : "bg-amber-50 border-amber-200 text-amber-900"
                                    }`}
                                  >
                                    {t.floor_window_expired
                                      ? t.entry_window_expired
                                        ? "Entry Missed"
                                        : "Exit Missed"
                                      : blockedPremature
                                      ? `Upcoming (${t.start_time})`
                                      : `Until ${t.entry_deadline || t.end_time}`}
                                  </span>
                                )}
                                {t.monitoring_log?.floor_defaulted && (
                                  <span className="px-1.5 py-0.5 rounded-lg bg-rose-50 border border-rose-200 text-[10px] font-bold text-rose-800">
                                    Floor Default
                                  </span>
                                )}
                              </div>
                            </td>
                            <td className="px-3 py-2 text-right whitespace-nowrap">
                              <div className="inline-flex items-center justify-end gap-1.5">
                                {renderWaitingChip(t, true)}
                                {!isHolidayPaused && !t.has_ended && canShiftTeacher && isSlotShiftWindowOpen(date, t.end_time, t.start_time) && (
                                  <button
                                    type="button"
                                    onClick={() =>
                                      setShiftTarget({
                                        dpr_task_id: t.id,
                                        schedule_date: date,
                                        campus_id: t.campus_id ?? campusId,
                                        campus_code: t.campus_code,
                                        building_code: t.building_code,
                                        room_no: t.room_no,
                                        batch_display: t.batch_display,
                                        subject: t.subject,
                                        task_type: t.task_type,
                                        start_time: t.start_time,
                                        end_time: t.end_time,
                                        faculty_id: t.faculty_id,
                                        faculty_code: t.faculty_code,
                                        faculty_name: t.faculty_name,
                                        shift_segments: t.shift_segments,
                                      })
                                    }
                                    className="inline-flex items-center gap-1 px-2 py-1 rounded-lg border border-[#3B4FBF]/40 text-[#3B4FBF] hover:bg-[#EEF2FF] text-[10px] font-semibold btn-tactile"
                                    title="Shift teacher mid-lecture and resolve overlapping duties"
                                  >
                                    <ArrowLeftRight className="w-3 h-3" />
                                    Shift
                                  </button>
                                )}
                                {renderTaskActionButton(t, "xs")}
                              </div>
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
                  const blockedPremature = !t.monitoring_log && !t.floor_window_expired && t.can_log_now === false && !isSuperHead && !isBuildingRole;
                  const blockedPrior = Boolean(t.blocked_by_prior_task && !isSuperHead && !isBuildingRole);
                  const isOk = t.monitoring_log?.status === "HELD" && !t.exit_pending;
                  const isIssue =
                    t.monitoring_log &&
                    ["NAHI_HUA", "CANCELLED"].includes(t.monitoring_log.status);
                  return (
                    <div key={t.id} className="card-clean rounded-xl p-3 bg-white space-y-2">
                      <div className="flex items-center justify-between gap-2">
                        <span className="font-mono text-xs font-bold text-[#3B4FBF] tabular-nums">
                          {t.start_time}–{t.end_time}
                        </span>
                        <span className="text-[11px] font-semibold px-2 py-0.5 rounded-lg bg-[#F6F8FA] border border-slate-200 text-[#010440]">
                          {t.building_code || "—"}
                          {t.floor_label ? ` (${t.floor_label})` : ""} · {t.room_no || "COMMON"}
                        </span>
                      </div>
                      <div className="flex items-center gap-2 text-xs flex-wrap">
                        <span
                          className={`font-mono font-bold ${
                            t.teacher_on_leave ? "line-through text-rose-700" : "text-[#3B4FBF]"
                          }`}
                        >
                          {t.faculty_code}
                        </span>
                        <span className="font-semibold text-[#010440] truncate">{t.faculty_name}</span>
                        {t.teacher_on_leave && (
                          <span className="text-[10px] font-bold px-1.5 py-0.5 rounded-lg bg-amber-100 border border-amber-300 text-amber-950">
                            ON {t.leave_type || "LEAVE"}
                            {t.scheduled_substitute_code
                              ? ` → Sub ${t.scheduled_substitute_code}`
                              : " · Needs Sub"}
                          </span>
                        )}
                      </div>
                      <div className="text-xs text-slate-600 truncate">
                        {t.batch_display || t.short_class_label || t.task_type}
                      </div>
                      {blockedPrior && t.blocked_by_prior_task && (
                        <div className="text-[10px] font-semibold text-rose-700 bg-rose-50 border border-rose-200 rounded-lg px-2 py-1">
                          Close prior exit first: {t.blocked_by_prior_task.label}
                        </div>
                      )}
                      <div className="pt-2 border-t border-slate-200/45 flex items-center justify-between gap-2">
                        {t.monitoring_log ? (
                          <span
                            className={`inline-flex items-center gap-1 px-2 py-0.5 rounded-lg border text-[11px] font-semibold tabular-nums ${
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
                              : `${t.monitoring_log.status} · ${
                                  t.monitoring_log.segment_credits && t.monitoring_log.segment_credits.length > 0
                                    ? t.monitoring_log.segment_credits
                                        .map((sc) => `${sc.faculty_code || "SS"} ${sc.credit_minutes}m`)
                                        .join(" + ")
                                    : `${t.monitoring_log.credit_minutes}m`
                                }`}
                          </span>
                        ) : (
                          <span
                            className={`px-2 py-0.5 rounded-lg border text-[11px] font-semibold ${
                              t.floor_window_expired
                                ? "bg-rose-50 border-rose-300 text-rose-800"
                                : "bg-amber-50 border-amber-200 text-amber-900"
                            }`}
                          >
                            {t.floor_window_expired
                              ? t.entry_window_expired
                                ? "Entry Missed"
                                : "Exit Missed"
                              : blockedPremature
                              ? `Starts ${t.start_time}`
                              : `Open (${t.entry_deadline || t.end_time})`}
                          </span>
                        )}

                        <div className="flex items-center gap-1.5 ml-auto">
                          {renderWaitingChip(t, true)}
                          {!isHolidayPaused && !t.has_ended && canShiftTeacher && isSlotShiftWindowOpen(date, t.end_time, t.start_time) && (
                            <button
                              type="button"
                              onClick={() =>
                                setShiftTarget({
                                  dpr_task_id: t.id,
                                  schedule_date: date,
                                  campus_id: t.campus_id ?? campusId,
                                  campus_code: t.campus_code,
                                  building_code: t.building_code,
                                  room_no: t.room_no,
                                  batch_display: t.batch_display,
                                  subject: t.subject,
                                  task_type: t.task_type,
                                  start_time: t.start_time,
                                  end_time: t.end_time,
                                  faculty_id: t.faculty_id,
                                  faculty_code: t.faculty_code,
                                  faculty_name: t.faculty_name,
                                  shift_segments: t.shift_segments,
                                })
                              }
                              className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-[#3B4FBF]/40 text-[#3B4FBF] hover:bg-[#EEF2FF] text-[11px] font-semibold btn-tactile"
                            >
                              <ArrowLeftRight className="w-3 h-3" />
                              Shift
                            </button>
                          )}
                          {renderTaskActionButton(t, "sm")}
                        </div>
                      </div>
                    </div>
                  );
                })}
              </div>
            </>
          )}
        </>
      ) : activeTab === "coverage" && canManageFloorCoverage ? (
        <div className="space-y-4">
          <div className="card-clean rounded-xl p-3.5 bg-white flex flex-wrap items-center justify-between gap-2 text-xs">
            <div className="flex flex-wrap items-center gap-2">
              <label className="inline-flex items-center gap-2 font-semibold text-[#010440]">
                <span>Date:</span>
                <input
                  type="date"
                  value={covDate}
                  onChange={(e) => setCovDate(e.target.value)}
                  className="px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white font-mono text-xs"
                />
              </label>
              {covPendingLeaves.length > 0 && (
                <span className="px-2 py-1 rounded-lg bg-amber-50 border border-amber-300 text-amber-900 text-[11px] font-semibold">
                  {covPendingLeaves.length} Pending Approval
                </span>
              )}
              {covUncoveredLeaves.length > 0 && (
                <span className="px-2 py-1 rounded-lg bg-rose-50 border border-rose-300 text-rose-900 text-[11px] font-semibold">
                  {covUncoveredLeaves.length} Replacement Needed
                </span>
              )}
            </div>
            <button
              type="button"
              disabled={covActionBusyKey === "flag-now"}
              onClick={() => void handleFlagUncoveredNow()}
              className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-amber-300 bg-amber-50 hover:bg-amber-100 text-amber-950 text-xs font-semibold btn-tactile disabled:opacity-60"
            >
              <AlertTriangle className="w-3.5 h-3.5" />
              {covActionBusyKey === "flag-now" ? "Checking..." : "Check & Flag Uncovered"}
            </button>
          </div>

          {covPendingLeaves.length > 0 && (
            <div className="card-clean rounded-xl bg-white overflow-hidden">
              <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-xs font-semibold">
                Pending Floor Incharge Leave Requests ({covPendingLeaves.length})
              </div>
              <div className="divide-y divide-slate-100 text-xs">
                {covPendingLeaves.map((lv) => (
                  <div
                    key={`fi-pend-${lv.id}`}
                    className="p-3.5 flex flex-wrap items-center justify-between gap-3"
                  >
                    <div>
                      <div className="font-semibold text-[#010440]">
                        {lv.user_name}{" "}
                        <span className="font-mono text-[#3B4FBF] text-[11px]">
                          ({lv.building_code || lv.campus_code || "Wing"} · {lv.assigned_floor || "ALL"})
                        </span>
                      </div>
                      <div className="text-[11px] text-slate-600 mt-0.5">
                        {lv.leave_type} · {lv.scope_label || lv.leave_scope}
                        {lv.start_time && lv.end_time ? ` (${lv.start_time}–${lv.end_time})` : ""} ·{" "}
                        <span className="font-mono">{lv.leave_date}</span>
                      </div>
                      {lv.reason && (
                        <div className="text-[11px] text-slate-500 mt-0.5">Reason: {lv.reason}</div>
                      )}
                    </div>
                    <div className="flex items-center gap-1.5">
                      <span className="px-2 py-0.5 rounded-lg bg-amber-50 border border-amber-200 text-amber-900 text-[10px] font-bold">
                        Pending
                      </span>
                      <Link
                        href="/governance?tab=leaves"
                        className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white hover:border-[#3B4FBF]/45 text-[#3B4FBF] text-[11px] font-semibold btn-tactile"
                      >
                        Manage in Leaves →
                      </Link>
                    </div>
                  </div>
                ))}
              </div>
            </div>
          )}

          <div className="card-clean rounded-xl bg-white overflow-hidden">
            <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-xs font-semibold flex flex-wrap items-center justify-between gap-2">
              <span>Uncovered Floor Managers ({covUncoveredLeaves.length})</span>
              <InfoHint
                title="Floor Coverage"
                text="Checked every 30 min (08:30–20:00 IST). Assign a replacement here to keep floor tracking active."
              />
            </div>
            {covBusy && covUncoveredLeaves.length === 0 ? (
              <div className="p-6 text-center text-xs text-slate-500">Loading coverage status...</div>
            ) : covUncoveredLeaves.length === 0 ? (
              <div className="p-6 text-center text-xs text-slate-500">
                All approved Floor Incharge leaves on {covDate} have replacement coverage assigned.
              </div>
            ) : (
              <div className="divide-y divide-slate-100 text-xs">
                {covUncoveredLeaves.map((item) => (
                  <div
                    key={`fi-uncov-${item.leave_id}`}
                    className="p-3.5 flex flex-wrap items-center justify-between gap-3 bg-rose-50/40"
                  >
                    <div>
                      <div className="font-semibold text-[#010440]">
                        {item.floor_user_name}{" "}
                        <span className="px-1.5 py-0.5 rounded-md bg-rose-100 text-rose-800 text-[10px] font-bold">
                          ON {item.leave_type}
                        </span>
                      </div>
                      <div className="text-[11px] text-slate-600 mt-0.5">
                        {item.building_code || item.campus_code || "Wing"} · Floor{" "}
                        <span className="font-mono font-semibold">{item.assigned_floor}</span> ·{" "}
                        <span className="font-mono">{item.leave_date}</span>
                      </div>
                    </div>
                    <div className="flex flex-col sm:flex-row sm:items-center gap-2 w-full sm:w-auto">
                      <select
                        value={covPickMap[item.floor_user_id] || 0}
                        onChange={(e) =>
                          setCovPickMap((prev) => ({
                            ...prev,
                            [item.floor_user_id]: Number(e.target.value),
                          }))
                        }
                        className="w-full sm:w-auto sm:min-w-[210px] px-2.5 py-1.5 text-xs border border-slate-200 rounded-lg bg-white"
                      >
                        <option value={0}>Select replacement Floor Incharge...</option>
                        {covCandidates
                          .filter((c) => c.id !== item.floor_user_id)
                          .map((c) => (
                            <option key={c.id} value={c.id}>
                              {c.name} ({c.building_code || c.campus_code || "Wing"} · {c.assigned_floor})
                            </option>
                          ))}
                      </select>
                      <button
                        type="button"
                        disabled={covActionBusyKey === `ov-${item.leave_id}`}
                        onClick={() => void handleAssignFloorReplacementFromDesk(item)}
                        className="w-full sm:w-auto inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white font-semibold btn-tactile disabled:opacity-60"
                      >
                        <UserCheck className="w-3.5 h-3.5" />
                        Assign Replacement
                      </button>
                    </div>
                  </div>
                ))}
              </div>
            )}
          </div>

          <div className="card-clean rounded-xl bg-white overflow-hidden">
            <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-xs font-semibold">
              Active Floor Replacements on {covDate} ({covOverrides.length})
            </div>
            {covOverrides.length === 0 ? (
              <div className="p-6 text-center text-xs text-slate-500">
                No replacement assignments recorded for {covDate}.
              </div>
            ) : (
              <div className="divide-y divide-slate-100 text-xs">
                {covOverrides.map((ov) => (
                  <div
                    key={`fi-ov-${ov.id}`}
                    className="p-3 flex flex-wrap items-center justify-between gap-2"
                  >
                    <div>
                      <span className="font-semibold text-[#010440]">
                        {ov.replacement_floor_user_name || "Replacement"}
                      </span>{" "}
                      <span className="text-slate-500">covering for</span>{" "}
                      <span className="font-semibold text-[#010440]">
                        {ov.original_floor_user_name || "Original FI"}
                      </span>
                      <div className="text-[11px] text-slate-500 mt-0.5">
                        {ov.building_code || "Building"} · {ov.floor_label}
                        {ov.assigned_by_name ? ` · Assigned by ${ov.assigned_by_name}` : ""}
                      </div>
                    </div>
                    <span className="px-2 py-0.5 rounded-lg bg-[#99A637]/15 border border-[#99A637]/50 text-[10px] font-bold text-[#010440]">
                      COVERED
                    </span>
                  </div>
                ))}
              </div>
            )}
          </div>
        </div>
      ) : activeTab === "notices" && (user.role === "FLOOR_INCHARGE" || user.role === "BUILDING_INCHARGE") ? (
        <StaffNoticeInbox
          currentUserId={user.id}
          heading="My Official Notices, Warnings & Fault Points"
          subtitle="Read official PCP notices issued for your role, download A4 PDFs, acknowledge or raise objections, and check your Fault Points / CL status."
        />
      ) : (
        /* TAB 2: FLOOR INCHARGE WEEKLY ACCOUNTABILITY REPORT */
        <div className="space-y-4">
          <div className="card-clean rounded-xl p-3.5 bg-white flex flex-col sm:flex-row sm:items-center justify-between gap-3">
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
                className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-xs font-semibold text-[#010440] btn-tactile"
              >
                <ChevronLeft className="w-3.5 h-3.5" />
                Prev Week
              </button>
              <button
                type="button"
                onClick={() => setReportDate(getTodayIstYmd())}
                className="px-2.5 py-1.5 rounded-lg border border-slate-200 hover:border-[#3B4FBF]/45 bg-[#F6F8FA] text-xs font-semibold text-[#010440] btn-tactile"
              >
                This Week
              </button>
              <button
                type="button"
                onClick={() =>
                  setReportDate((prev) =>
                    isSuperHead ? shiftDateYmd(prev, 7) : clampMaxDateYmd(shiftDateYmd(prev, 7), todayIst)
                  )
                }
                disabled={!isSuperHead && reportDate >= todayIst}
                className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-xs font-semibold text-[#010440] btn-tactile disabled:opacity-45"
              >
                Next Week
                <ChevronRight className="w-3.5 h-3.5" />
              </button>
            </div>
          </div>

          {reportBusy && !weeklyReport ? (
            <LoadingState label="Computing Weekly Floor Accountability Report..." compact />
          ) : weeklyReport ? (
            <FloorBuildingOversightView
              report={weeklyReport}
              campusId={campusId > 0 ? campusId : undefined}
              selectedBuildingId={reportBuildingId}
              onSelectBuildingId={setReportBuildingId}
              selectedFloorUserId={selectedFloorUserId}
              onSelectFloorUserId={setSelectedFloorUserId}
              selectedBuildingInchargeId={selectedBiUserId}
              onSelectBuildingInchargeId={setSelectedBiUserId}
              dateFrom={weeklyReport.week_start}
              dateTo={weeklyReport.week_end}
              canExportExcel={userHasPermission(user, "audit_alerts")}
              canIssueNotices={Boolean(user?.is_super_admin || user?.role === "ADMIN_HEAD" || user?.role === "ACADEMIC_HEAD")}
              canWarnBuildingIncharges={Boolean(user?.is_super_admin || user?.role === "ADMIN_HEAD" || user?.role === "ACADEMIC_HEAD")}
              onWarningIssued={() => void loadWeeklyReport()}
            />
          ) : null}
        </div>
      )}

      {/* Right Slide-Over Direct Floor Entry / Exit / Missed Escalation Drawer */}
      <SideDrawer
        open={Boolean(selectedTask)}
        onClose={() => setSelectedTask(null)}
        title={
          selectedTask
            ? selectedTask.floor_window_expired && (isBuildingRole || isSuperHead)
              ? `Oversight Fix / Override — ${selectedTask.building_code || ""} ${selectedTask.room_no || "Room"}`
              : selectedTask.floor_window_expired
              ? `Late Floor Submission (Default) — ${selectedTask.building_code || ""} ${selectedTask.room_no || "Room"}`
              : selectedTask.exit_pending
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
          <form onSubmit={submitLog} className="card-clean rounded-xl p-4 bg-white space-y-4">
            <div
              className={`p-2.5 rounded-lg border text-[11px] ${
                selectedTask.floor_window_expired
                  ? "bg-rose-50 border-rose-200 text-rose-900"
                  : "bg-[#F6F8FA] border-slate-200 text-[#010440]"
              }`}
            >
              {selectedTask.floor_window_expired && (isBuildingRole || isSuperHead)
                ? `Building Incharge Correction (${floorWindowMinutes}m deadline expired): Verify timings below so Teacher attendance stays accurate. Floor Manager's default remains permanently counted.`
                : selectedTask.floor_window_expired
                ? `${floorWindowMinutes}-min deadline expired (${selectedTask.entry_window_expired ? "Entry" : "Exit"}). Submit your Floor Delay Reason + class details below: Teacher attendance updates immediately (no approval required), while permanently counting as a Floor Default in reports.`
                : selectedTask.exit_pending
                ? `Entry saved — submit Actual Out (Class Exit) before ${selectedTask.exit_deadline || "deadline"}. Once completed, entry locks permanently.`
                : selectedTask.has_ended
                ? `Class time finished — submit status and Class Exit before ${selectedTask.exit_deadline || "deadline"}.`
                : `Entry window open until ${selectedTask.entry_deadline || "start +30m"}; once Class Exit is submitted, this slot locks permanently.`}
            </div>

            {selectedTask.missed_escalation && (
              <div className="p-2.5 rounded-lg bg-amber-50 border border-amber-200 text-[11px] text-amber-950 space-y-0.5">
                <div className="font-bold">
                  Floor Escalation Submitted ({selectedTask.missed_escalation.miss_type}):
                </div>
                <div>{selectedTask.missed_escalation.floor_miss_reason}</div>
              </div>
            )}

            {selectedTask.floor_window_expired && (
              <div className="p-3 rounded-lg bg-rose-50/70 border border-rose-200 space-y-2">
                <label className="block text-xs font-bold text-rose-900">
                  Floor Delay / Missed Window Reason (Mandatory · Min 5 chars) *
                </label>
                <textarea
                  rows={2}
                  required
                  minLength={5}
                  maxLength={500}
                  value={floorMissReason}
                  onChange={(e) => setFloorMissReason(e.target.value)}
                  placeholder="Why was the 30-minute Floor submission deadline missed? (e.g. Busy handling room issue on 2nd floor)"
                  className="w-full px-2.5 py-1.5 text-xs border border-rose-200 focus:border-[#3B4FBF] rounded-lg bg-white text-[#010440]"
                />
                <div className="flex flex-wrap gap-1">
                  {[
                    "Floor inspection / class transition delay",
                    "Handling urgent student or AV setup issue",
                    "Device / network delay while logging floor",
                  ].map((preset) => (
                    <button
                      key={preset}
                      type="button"
                      onClick={() => setFloorMissReason(preset)}
                      className="px-2 py-0.5 rounded-lg bg-white border border-rose-200 hover:border-[#3B4FBF] text-[10px] font-medium text-[#010440]"
                    >
                      {preset}
                    </button>
                  ))}
                </div>
              </div>
            )}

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
                    className={`py-2 px-3 rounded-lg text-xs font-semibold border btn-tactile ${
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
                  {Boolean(substituteId) && (
                    <option value="ARRANGEMENT">Arrangement (Set via Shift / Pre-Class)</option>
                  )}
                  <option value="TEST">Test Duty</option>
                  <option value="SELF_STUDY">Self Study (0 credit)</option>
                  <option value="OTHER">Other Activity</option>
                </select>
              </div>
              <div>
                <label className="block text-xs font-semibold text-[#010440] mb-1">
                  Substitute / Shift (Read-Only)
                </label>
                <div className="px-2.5 py-2 text-xs border border-slate-200 rounded-lg bg-[#F6F8FA] text-slate-600">
                  {selectedTask.has_mid_lecture_shift && selectedTask.shift_segments?.length
                    ? `Shifted: ${selectedTask.shift_segments.map((sg) => `${sg.assigned_faculty_code || "Trim"} ${sg.start_time}–${sg.end_time}`).join(" → ")}`
                    : substituteId
                      ? `Assigned: ${(meta?.faculty || []).find((f) => String(f.id) === substituteId)?.faculty_code || selectedTask.scheduled_substitute_code || "Pre-assigned"}`
                      : "Use Shift button while class runs"}
                </div>
              </div>
            </div>
            {selectedTask.has_mid_lecture_shift && selectedTask.shift_segments && selectedTask.shift_segments.length > 0 && (
              <div className="p-2.5 rounded-lg bg-indigo-50 border border-[#3B4FBF]/30 text-[11px] text-[#010440] space-y-0.5">
                <div className="font-bold text-[#3B4FBF]">Shift Handover Flag (Verify Start & End Time)</div>
                <div>
                  {selectedTask.shift_segments
                    .map((sg) => `${sg.assigned_faculty_code || "Trim/Off"} ${sg.start_time}–${sg.end_time} (${sg.duration_minutes}m)`)
                    .join(" → ")}
                </div>
              </div>
            )}

            <div className="grid grid-cols-2 gap-2.5">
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
                  required={status === "HELD" && Boolean(selectedTask.has_ended) && !isSuperHead}
                  onChange={(e) => setOutTime(e.target.value)}
                  className={`w-full px-2.5 py-2 text-xs border rounded-lg tabular-nums ${
                    selectedTask.exit_pending ? "border-amber-400 bg-amber-50/40" : "border-slate-200"
                  }`}
                />
              </div>
            </div>

            {status === "HELD" && (() => {
              const roomJoinDelayMins =
                inTime && selectedTask && inTime > selectedTask.start_time
                  ? Math.max(0, hhmmToMinutes(inTime) - hhmmToMinutes(selectedTask.start_time))
                  : 0;
              const needsDelayReason = teacherArrivedOnTime && roomJoinDelayMins > 0;
              return (
                <div className="p-3 rounded-lg bg-[#F6F8FA] border border-slate-200 space-y-2.5">
                  <label className="flex items-start gap-2 cursor-pointer">
                    <input
                      type="checkbox"
                      checked={teacherArrivedOnTime}
                      onChange={(e) => setTeacherArrivedOnTime(e.target.checked)}
                      className="mt-0.5 rounded border-slate-300 text-[#3B4FBF] focus:ring-[#3B4FBF]"
                    />
                    <span className="text-xs leading-snug text-[#010440]">
                      <strong>Teacher arrived on time (waiting for prior class / room)</strong>
                      <span className="block text-[10px] text-slate-500 mt-0.5">
                        Teacher report keeps scheduled join time &amp; full credit (0m late). Actual room delay &amp; reason appear only in Floor reports.
                      </span>
                    </span>
                  </label>

                  {teacherArrivedOnTime && (
                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-2 pt-1 border-t border-slate-200/70">
                      <div>
                        <label className="block text-[10px] font-bold uppercase text-[#4B71BF] mb-1">
                          Waited Since
                        </label>
                        <input
                          type="time"
                          value={teacherArrivedAt}
                          onChange={(e) => setTeacherArrivedAt(e.target.value)}
                          className="w-full px-2 py-1.5 text-xs border border-slate-200 rounded-lg bg-white tabular-nums"
                        />
                      </div>
                      <div className="sm:col-span-2">
                        <label className="block text-[10px] font-bold uppercase text-[#4B71BF] mb-1">
                          Delay Reason {needsDelayReason ? "(Required)" : "(Optional)"}
                        </label>
                        <input
                          type="text"
                          required={needsDelayReason}
                          value={delayReason}
                          onChange={(e) => setDelayReason(e.target.value)}
                          placeholder="e.g. Waiting for previous class to exit room"
                          className="w-full px-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white"
                        />
                      </div>
                    </div>
                  )}

                  {needsDelayReason && (
                    <div className="space-y-1.5">
                      <div className="text-[11px] font-semibold text-[#3B4FBF]">
                        Floor Log: +{roomJoinDelayMins}m room join delay recorded ({selectedTask.start_time} → {inTime}) · Teacher stays On Time
                      </div>
                      <div className="flex flex-wrap gap-1">
                        {[
                          "Previous class ran late (room occupied)",
                          "Room cleaning / projector / AV setup",
                          "Batch transition / student settling",
                        ].map((preset) => (
                          <button
                            key={preset}
                            type="button"
                            onClick={() => setDelayReason(preset)}
                            className="px-2.5 py-1 rounded-lg bg-white border border-slate-200 hover:border-[#3B4FBF]/45 text-[11px] font-medium whitespace-nowrap text-[#010440]"
                          >
                            {preset}
                          </button>
                        ))}
                      </div>
                    </div>
                  )}
                </div>
              );
            })()}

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
                className="px-4 py-2 text-xs font-semibold border border-slate-200 hover:border-[#3B4FBF]/45 bg-white rounded-lg btn-tactile"
              >
                Cancel
              </button>
              <button
                type="submit"
                disabled={savingLog}
                className={`px-4 py-2 text-xs font-semibold text-white border-0 rounded-lg btn-tactile disabled:opacity-50 ${
                  selectedTask.floor_window_expired && (isBuildingRole || isSuperHead)
                    ? "bg-rose-600 hover:bg-rose-700"
                    : selectedTask.floor_window_expired
                    ? "bg-amber-600 hover:bg-amber-700"
                    : selectedTask.exit_pending || (status === "HELD" && outTime)
                    ? "bg-[#3B4FBF] hover:bg-[#010440]"
                    : "bg-amber-600 hover:bg-amber-700"
                }`}
              >
                {savingLog
                  ? "Saving..."
                  : selectedTask.floor_window_expired && (isBuildingRole || isSuperHead)
                  ? "Fix & Apply (Record Default)"
                  : selectedTask.floor_window_expired
                  ? "Submit Teacher Data (Record Default)"
                  : status === "HELD" && !outTime
                  ? "Save Entry (Exit Pending)"
                  : selectedTask.exit_pending
                  ? "Submit Class Exit (Lock)"
                  : "Apply & Lock"}
              </button>
            </div>
          </form>
        )}
      </SideDrawer>

      <SideDrawer
        open={floorLeaveOpen}
        onClose={() => setFloorLeaveOpen(false)}
        title="Request Floor / Building Leave"
        subtitle="Alerts your Building Incharge & Academic Head so a replacement floor monitor can be assigned"
        widthClass="max-w-md"
      >
        <form onSubmit={handleFloorSelfLeave} className="card-clean rounded-xl p-4 bg-white space-y-4">
          <div className="grid grid-cols-2 gap-3">
            <div>
              <label className="block text-xs font-semibold text-[#010440] mb-1">From Date</label>
              <input
                type="date"
                required
                value={floorLeaveFromDate}
                onChange={(e) => {
                  const next = e.target.value;
                  setFloorLeaveFromDate(next);
                  if (floorLeaveToDate < next) setFloorLeaveToDate(next);
                }}
                className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg bg-white tabular-nums"
              />
            </div>
            <div>
              <label className="block text-xs font-semibold text-[#010440] mb-1">To Date</label>
              <input
                type="date"
                required
                min={floorLeaveFromDate || date}
                value={floorLeaveToDate}
                onChange={(e) => setFloorLeaveToDate(e.target.value)}
                className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg bg-white tabular-nums"
              />
            </div>
          </div>

          <div className="grid grid-cols-2 gap-3">
            <div>
              <label className="block text-xs font-semibold text-[#010440] mb-1">Leave Type</label>
              <select
                value={floorLeaveType}
                onChange={(e) => setFloorLeaveType(e.target.value)}
                className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg bg-white"
              >
                <option value="CL">Casual Leave (CL)</option>
                <option value="HALF_CL">Half CL</option>
                <option value="SL">Sick Leave (SL)</option>
                <option value="EL">Earned Leave (EL)</option>
                <option value="LWP">LWP</option>
                <option value="OTHER">Other</option>
              </select>
            </div>
            <div>
              <label className="block text-xs font-semibold text-[#010440] mb-1">Day Scope</label>
              <select
                value={floorLeaveScope}
                onChange={(e) => setFloorLeaveScope(e.target.value as LeaveScopeType)}
                className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg bg-white"
              >
                <option value="FULL_DAY">Full Day</option>
                <option value="HALF_FIRST">1st Half (till 13:30)</option>
                <option value="HALF_SECOND">2nd Half (from 13:30)</option>
                <option value="CUSTOM_WINDOW">Custom Time Window</option>
              </select>
            </div>
          </div>

          {floorLeaveScope === "CUSTOM_WINDOW" && (
            <div className="grid grid-cols-2 gap-3">
              <div>
                <label className="block text-xs font-semibold text-[#010440] mb-1">From Time</label>
                <input
                  type="time"
                  required
                  value={floorLeaveStartTime}
                  onChange={(e) => setFloorLeaveStartTime(e.target.value)}
                  className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg bg-white tabular-nums"
                />
              </div>
              <div>
                <label className="block text-xs font-semibold text-[#010440] mb-1">To Time</label>
                <input
                  type="time"
                  required
                  value={floorLeaveEndTime}
                  onChange={(e) => setFloorLeaveEndTime(e.target.value)}
                  className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg bg-white tabular-nums"
                />
              </div>
            </div>
          )}

          <div>
            <label className="block text-xs font-semibold text-[#010440] mb-1">
              Reason &amp; Handover Note
            </label>
            <textarea
              required
              minLength={3}
              rows={3}
              value={floorLeaveReason}
              onChange={(e) => setFloorLeaveReason(e.target.value)}
              placeholder="e.g. Medical leave; please assign replacement for Block A Ground Floor."
              className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg bg-white"
            />
          </div>

          <div className="flex justify-end gap-2 pt-3 border-t border-slate-200/60">
            <button
              type="button"
              onClick={() => setFloorLeaveOpen(false)}
              className="px-3.5 py-2 border border-slate-200 hover:border-[#3B4FBF]/45 rounded-lg bg-white text-xs font-semibold text-slate-700 btn-tactile"
            >
              Cancel
            </button>
            <button
              type="submit"
              disabled={floorLeaveBusy}
              className="px-4 py-2 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold disabled:opacity-60 btn-tactile"
            >
              {floorLeaveBusy ? "Submitting..." : "Submit Leave Request"}
            </button>
          </div>
        </form>
      </SideDrawer>
      <MidLectureShiftDrawer
        open={Boolean(shiftTarget)}
        target={shiftTarget}
        onClose={() => setShiftTarget(null)}
        onShifted={async (msg) => {
          setBannerMsg(msg);
          await loadQueue();
        }}
      />
    </AppShell>
  );
}
