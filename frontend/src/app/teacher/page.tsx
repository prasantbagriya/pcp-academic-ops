"use client";

import { useCallback, useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import {
  AlertTriangle,
  BookOpenCheck,
  CalendarDays,
  CalendarOff,
  CheckCircle2,
  ClipboardCheck,
  Clock,
  Download,
  FileText,
  Flag,
  History,
  LayoutGrid,
  Lock,
  MapPin,
  Printer,
  UserCheck,
  X,
} from "lucide-react";
import { AppShell } from "@/components/AppShell";
import { InfoHint } from "@/components/InfoHint";
import { DspLectureTopicPicker } from "@/components/DspLectureTopicPicker";
import { LoadingState } from "@/components/LoadingState";
import { getInitialsMonogram, RoleAppHomeHero } from "@/components/RoleAppHomeHero";
import { SideDrawer } from "@/components/SideDrawer";
import {
  TeacherMyPlanView,
  type TeacherPlanItem,
  type TeacherPlanRequestItem,
} from "@/components/TeacherMyPlanView";
import { TeacherNoticeInbox } from "@/components/TeacherNoticeInbox";
import { resolveTaskColorTokens } from "@/lib/taskColors";
import {
  applyEodStatusChange,
  applyHierarchicalNodeProgress,
  applyPrimaryLectureSelection,
  applyQuickOutcome,
  applyTopicKeysToggle,
  buildDraftFromTopicState,
} from "@/lib/dspTopics";
import {
  apiRequest,
  downloadTeacherClNoticePdf,
  downloadTeacherReportPdf,
  getSafeHttpUrl,
  navigateClientHref,
} from "@/lib/api";
import {
  clampMaxDateYmd,
  formatShortIstDate,
  getCurrentIstHhmm,
  getTodayIstYmd,
  shiftDateYmd,
} from "@/lib/dateIst";
import { formatDurationHours } from "@/lib/formatDuration";
import { useAuthGuard, userHasPermission } from "@/lib/useAuthGuard";
import type {
  AcademicCalendarDayItem,
  ActiveLeaveBanner,
  BootstrapData,
  DprTaskItem,
  EodStatus,
  LeaveScopeType,
  EodWindowMeta,
  FullProfile,
  LunchBreakTracking,
  NotificationLogItem,
  PenaltySummary,
  QuestionPaperSummary,
  QuestionPaperTaskItem,
  ResolutionWindowMeta,
  TeacherDailyEodReport,
  TeacherHistoryDay,
  TeacherHistoryWeek,
} from "@/lib/types";

interface TeacherScheduleResponse {
  schedule_date: string;
  today_ist?: string;
  tomorrow_ist?: string;
  is_tomorrow_preview?: boolean;
  is_tomorrow_final_plan?: boolean;
  schedule_day_num?: number | null;
  teacher_note?: string;
  future_locked?: boolean;
  is_teacher_owner: boolean;
  teacher_dsp_plans?: Array<{
    id: number;
    campus_id: number;
    campus_code?: string | null;
    batch_id: number | null;
    batch_display: string;
    subject: string;
    title: string;
    total_lectures: number;
  }>;
  window: ResolutionWindowMeta;
  eod_window?: EodWindowMeta;
  daily_eod_report?: TeacherDailyEodReport | null;
  daily_pattern?: {
    first_start: string | null;
    last_end: string | null;
    class_slots_count: number;
    pure_class_minutes: number;
    cross_wing_transit_minutes?: number;
    lunch_travel_minutes?: number;
    direct_travel_minutes?: number;
    lunch_source?: string;
    lunch_window: string;
    lunch_break_enabled?: boolean;
    lunch_break_tracking?: LunchBreakTracking | null;
    morning_breaks: Array<{ window: string; label: string }>;
    campuses: string[];
    blocks: Array<{
      kind: string;
      start: string;
      end: string;
      minutes: number;
      label: string;
      campus_code?: string | null;
    }>;
  } | null;
  faculty: {
    id: number;
    emp_code: string | null;
    faculty_code: string;
    name: string;
    subject: string | null;
    department?: string | null;
    home_campus?: { code: string; name: string } | null;
  };
  profile?: FullProfile;
  summary: {
    effective_duty_hours: number;
    pure_class_minutes?: number;
    cross_wing_transit_minutes?: number;
    lunch_travel_minutes?: number;
    direct_travel_minutes?: number;
    norm_minutes: number;
    has_clash: boolean;
  } | null;
  penalty_summary?: PenaltySummary | null;
  notices_count: number;
  open_notices_count?: number;
  calendar_day?: AcademicCalendarDayItem | null;
  active_leave?: ActiveLeaveBanner | null;
  tasks: DprTaskItem[];
  alerts: NotificationLogItem[];
}

interface WeeklyRectGridData {
  days: Array<{
    date: string;
    day_num?: number;
    day_heading?: string;
    day: string;
    short_day: string;
    is_today?: boolean;
    is_tomorrow_final?: boolean;
    is_tentative?: boolean;
    tasks_count: number;
    scheduled_hours: number;
  }>;
  rows: Array<
    | {
        row_type: "LUNCH_BREAK";
        time_key: string;
        label: string;
      }
    | {
        row_type: "SLOT";
        time_key: string;
        cells: Record<
          string,
          Array<{
            id: number;
            campus_code: string | null;
            building_code: string | null;
            room_no: string | null;
            floor_label: string | null;
            batch_display: string | null;
            short_class_label: string | null;
            subject: string | null;
            task_type: string;
            task_label: string;
            task_color: string | null;
            day_numbers_label?: string;
          }>
        >;
      }
  >;
  lunch_window: string;
  wings: string[];
  total_tasks: number;
  total_scheduled_hours: number;
  teacher_note?: string;
}

interface DraftEodEntry {
  dpr_task_id: number;
  eod_status: EodStatus;
  topic_name: string;
  lecture_no: string;
  test_name: string;
  remarks: string;
  dsp_lecture_ids: number[];
  session_outcome: "COMPLETED" | "PARTIAL" | "CONTINUED" | "NOT_TAKEN";
  actual_minutes: string;
  progress_pct_delta: string;
  remaining_subtopic: string;
  covered_topic_paths: string[];
  topic_progress: Record<string, number>;
  delay_reason_code: string;
}

function isSingleLineEodTask(taskType?: string | null): boolean {
  return taskType === "SMDP" || taskType === "DOUBT_CLEARING";
}

function makeDefaultDraft(task: DprTaskItem): DraftEodEntry {
  const eod = task.eod_teaching_log;
  const savedSel = task.eod_dsp_selection;
  const selectable = task.dsp_progress?.selectable_lectures || [];
  const hasSelectable = selectable.length > 0;
  const defaultLecId =
    savedSel && savedSel.dsp_lecture_ids.length > 0
      ? savedSel.dsp_lecture_ids
      : !eod && hasSelectable && task.dsp_progress?.target_lecture_id
        ? [task.dsp_progress.target_lecture_id]
        : [];
  const defaultOutcomeRaw = (
    savedSel?.session_outcome || (hasSelectable && !savedSel && !eod ? "PARTIAL" : "COMPLETED")
  ).toUpperCase();
  const defaultOutcome: DraftEodEntry["session_outcome"] =
    defaultOutcomeRaw === "PARTIAL" ||
    defaultOutcomeRaw === "CONTINUED" ||
    defaultOutcomeRaw === "NOT_TAKEN"
      ? defaultOutcomeRaw
      : "COMPLETED";
  const matchedLec =
    defaultLecId.length > 0 ? selectable.find((l) => l.id === defaultLecId[0]) : undefined;
  const defaultCoveredKeys =
    savedSel && Array.isArray(savedSel.covered_topic_paths) ? savedSel.covered_topic_paths : [];
  const defaultTopicProgress =
    savedSel && savedSel.topic_progress && typeof savedSel.topic_progress === "object"
      ? { ...savedSel.topic_progress }
      : {};

  return {
    dpr_task_id: task.id,
    eod_status: eod?.eod_status || (hasSelectable && !savedSel ? "IN_PROCESS" : "COMPLETED"),
    topic_name: eod?.topic_name || "",
    lecture_no: eod?.lecture_no || (!eod && matchedLec ? `L${matchedLec.lecture_no}` : ""),
    test_name: eod?.test_name || "",
    remarks: eod?.remarks || "",
    dsp_lecture_ids: defaultLecId,
    session_outcome: defaultOutcome,
    actual_minutes:
      savedSel !== null && savedSel !== undefined
        ? String(savedSel.actual_minutes)
        : String(
            task.dsp_progress?.dpr_actual_minutes && task.dsp_progress.dpr_actual_minutes > 0
              ? task.dsp_progress.dpr_actual_minutes
              : task.monitoring_log?.credit_minutes && task.monitoring_log.credit_minutes > 0
                ? task.monitoring_log.credit_minutes
                : task.duration_minutes > 0
                  ? task.duration_minutes
                  : 80
          ),
    progress_pct_delta:
      savedSel !== null && savedSel !== undefined
        ? String(savedSel.progress_pct_delta)
        : "0",
    remaining_subtopic:
      savedSel?.remaining_subtopic ?? (matchedLec?.remaining_subtopic || ""),
    covered_topic_paths: defaultCoveredKeys,
    topic_progress: defaultTopicProgress,
    delay_reason_code: savedSel?.delay_reason_code || "",
  };
}

const EOD_STATUS_OPTIONS: Array<{
  value: EodStatus;
  label: string;
  activeClass: string;
  badgeClass: string;
}> = [
  {
    value: "COMPLETED",
    label: "Completed",
    activeClass: "bg-[#99A637] text-[#010440] border-[#99A637]",
    badgeClass: "bg-[#99A637]/20 border-[#99A637] text-[#010440]",
  },
  {
    value: "IN_PROCESS",
    label: "In Process",
    activeClass: "bg-[#3B4FBF] text-white border-[#3B4FBF]",
    badgeClass: "bg-[#3B4FBF]/10 border-[#3B4FBF] text-[#3B4FBF]",
  },
  {
    value: "PENDING",
    label: "Pending",
    activeClass: "bg-amber-400 text-[#010440] border-amber-500",
    badgeClass: "bg-amber-100 border-amber-400 text-amber-900",
  },
  {
    value: "NOT_COMPLETED",
    label: "Not Completed",
    activeClass: "bg-rose-600 text-white border-rose-600",
    badgeClass: "bg-rose-100 border-rose-400 text-rose-800",
  },
];

function getEodMeta(status?: string | null) {
  return EOD_STATUS_OPTIONS.find((opt) => opt.value === status) || EOD_STATUS_OPTIONS[0];
}

export default function TeacherPortalPage() {
  const router = useRouter();
  const { user, loading } = useAuthGuard({
    permissions: ["teacher_portal", "faculty_dpr", "ocs_scheduler"],
  });
  const [tab, setTab] = useState<"schedule" | "weekly_grid" | "eod" | "my_plan" | "papers" | "history" | "notices">("schedule");
  const todayIst = getTodayIstYmd();
  const tomorrowIst = shiftDateYmd(todayIst, 1);
  const [date, setDate] = useState(() => getTodayIstYmd());
  const [meta, setMeta] = useState<BootstrapData | null>(null);
  const [previewFacultyId, setPreviewFacultyId] = useState<number>(0);

  const [schedule, setSchedule] = useState<TeacherScheduleResponse | null>(null);
  const [weeklyGrid, setWeeklyGrid] = useState<WeeklyRectGridData | null>(null);
  const [historyDays, setHistoryDays] = useState<TeacherHistoryDay[]>([]);
  const [historyWeeks, setHistoryWeeks] = useState<TeacherHistoryWeek[]>([]);
  const [busy, setBusy] = useState(false);

  // Full Daily EOD Report (Time Table cum DPR) state
  const [eodDrafts, setEodDrafts] = useState<Record<number, DraftEodEntry>>({});
  const [remarksByFaculty, setRemarksByFaculty] = useState("");
  const [facultySignature, setFacultySignature] = useState("");
  const [savingDailyEod, setSavingDailyEod] = useState(false);

  // Single-Slot EOD Drawer state
  const [eodTask, setEodTask] = useState<DprTaskItem | null>(null);
  const [eodSlotStatus, setEodSlotStatus] = useState<EodStatus>("COMPLETED");
  const [topicName, setTopicName] = useState("");
  const [lectureNo, setLectureNo] = useState("");
  const [eodTestName, setEodTestName] = useState("");
  const [eodSlotRemarks, setEodSlotRemarks] = useState("");
  const [eodSelectedLectureIds, setEodSelectedLectureIds] = useState<number[]>([]);
  const [eodSessionOutcome, setEodSessionOutcome] = useState<"COMPLETED" | "PARTIAL" | "CONTINUED" | "NOT_TAKEN">("COMPLETED");
  const [eodActualMinutes, setEodActualMinutes] = useState("80");
  const [eodPctDelta, setEodPctDelta] = useState("100");
  const [eodRemainingSubtopic, setEodRemainingSubtopic] = useState("");
  const [eodCoveredTopicKeys, setEodCoveredTopicKeys] = useState<string[]>([]);
  const [eodTopicProgress, setEodTopicProgress] = useState<Record<string, number>>({});
  const [eodDelayReasonCode, setEodDelayReasonCode] = useState("");
  const [eodSlotBusy, setEodSlotBusy] = useState(false);

  // Resolution Request Drawer state (Teacher only)
  const [resTask, setResTask] = useState<DprTaskItem | null>(null);
  const [resType, setResType] = useState<
    "TIMING_ERROR" | "SCHEDULE_ERROR" | "CREDIT_DISPUTE" | "STATUS_ERROR"
  >("TIMING_ERROR");
  const [resReason, setResReason] = useState("");
  const [reqStatus, setReqStatus] = useState("");
  const [reqInTime, setReqInTime] = useState("");
  const [reqOutTime, setReqOutTime] = useState("");
  const [resSubmitting, setResSubmitting] = useState(false);
  const [eodDrawerErr, setEodDrawerErr] = useState<string | null>(null);
  const [resDrawerErr, setResDrawerErr] = useState<string | null>(null);
  const [myLeaves, setMyLeaves] = useState<ActiveLeaveBanner[]>([]);
  const [leaveDrawerOpen, setLeaveDrawerOpen] = useState(false);
  const [leaveFromDate, setLeaveFromDate] = useState(() => getTodayIstYmd());
  const [leaveToDate, setLeaveToDate] = useState(() => getTodayIstYmd());
  const [leaveScope, setLeaveScope] = useState<LeaveScopeType>("FULL_DAY");
  const [leaveStartTime, setLeaveStartTime] = useState("08:00");
  const [leaveEndTime, setLeaveEndTime] = useState("13:00");
  const [leaveType, setLeaveType] = useState("CL");
  const [leaveReason, setLeaveReason] = useState("");
  const [leaveSaving, setLeaveSaving] = useState(false);

  // Teacher read-only Master Lecture Plan (DSP) & Revision Request state
  const [dspPlans, setDspPlans] = useState<TeacherPlanItem[]>([]);
  const [dspRequests, setDspRequests] = useState<TeacherPlanRequestItem[]>([]);
  const [dspSaving, setDspSaving] = useState(false);

  // Standalone Question Paper tasks (independent of timetable)
  const [paperTasks, setPaperTasks] = useState<QuestionPaperTaskItem[]>([]);
  const [paperSummary, setPaperSummary] = useState<QuestionPaperSummary>({
    total: 0,
    pending: 0,
    overdue: 0,
    on_time: 0,
    late: 0,
    corrections: 0,
  });
  const [paperSubmitId, setPaperSubmitId] = useState<number | null>(null);
  const [paperSubNote, setPaperSubNote] = useState("");
  const [paperSubLink, setPaperSubLink] = useState("");
  const [paperSubCount, setPaperSubCount] = useState("");
  const [paperSubmitting, setPaperSubmitting] = useState(false);

  const [banner, setBanner] = useState<{ type: "ok" | "err"; text: string } | null>(null);

  const canPreviewFaculty = user
    ? userHasPermission(user, "faculty_dpr", "ocs_scheduler")
    : false;

  const loadTeacherDspPlans = useCallback(async () => {
    try {
      const fidParam =
        canPreviewFaculty && previewFacultyId > 0 ? `?faculty_id=${previewFacultyId}` : "";
      const res = await apiRequest<{
        success: boolean;
        data: {
          plans: TeacherPlanItem[];
          change_requests?: TeacherPlanRequestItem[];
        };
      }>(`/teacher/dsp-plans${fidParam}`);
      const list = res.data.plans || [];
      setDspPlans(list);
      setDspRequests(res.data.change_requests || []);
    } catch {
      setDspPlans([]);
    }
  }, [canPreviewFaculty, previewFacultyId]);

  async function handleSubmitDspRevisionRequest(payload: {
    dsp_plan_id: number;
    dsp_lecture_id: number | null;
    request_type: "EXTENSION" | "REORDER" | "PACE_ADJUST" | "OTHER";
    requested_extra_sessions: number;
    reason: string;
  }): Promise<boolean> {
    setDspSaving(true);
    setBanner(null);
    try {
      const res = await apiRequest<{ message?: string }>("/teacher/dsp-change-requests", {
        method: "POST",
        body: JSON.stringify(payload),
      });
      setBanner({
        type: "ok",
        text: res.message || "Revision request sent to Academy Head.",
      });
      await loadTeacherDspPlans();
      return true;
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to submit revision request.",
      });
      return false;
    } finally {
      setDspSaving(false);
    }
  }

  const selectScheduleDate = useCallback(
    (nextDate: string) => {
      setDate(canPreviewFaculty ? nextDate : clampMaxDateYmd(nextDate, tomorrowIst));
    },
    [canPreviewFaculty, tomorrowIst]
  );

  useEffect(() => {
    if (user && !canPreviewFaculty && date > tomorrowIst) {
      Promise.resolve().then(() => setDate(todayIst));
    }
  }, [user, canPreviewFaculty, date, todayIst, tomorrowIst]);

  useEffect(() => {
    if (typeof window === "undefined") return;
    const params = new URLSearchParams(window.location.search);
    const t = params.get("tab");
    const d = params.get("date");
    if (t === "resolutions") {
      navigateClientHref("/resolutions", router);
      return;
    }
    if (t === "reports") {
      navigateClientHref("/reports", router);
      return;
    }
    if (t === "profile") {
      navigateClientHref("/profile", router);
      return;
    }
    Promise.resolve().then(() => {
      if (t === "history" || t === "schedule" || t === "eod" || t === "my_plan" || t === "weekly_grid" || t === "notices" || t === "papers") {
        setTab(t);
        if (t === "my_plan") void loadTeacherDspPlans();
      }
      if (d) {
        setDate(canPreviewFaculty ? d : clampMaxDateYmd(d, tomorrowIst));
      }
    });
  }, [router, canPreviewFaculty, tomorrowIst, loadTeacherDspPlans]);

  useEffect(() => {
    if (!user || !canPreviewFaculty) return;
    apiRequest<{ success: boolean; data: BootstrapData }>("/meta/bootstrap")
      .then((res) => {
        setMeta(res.data);
        const rsz = res.data.faculty.find((f) => f.faculty_code === "RSZ");
        setPreviewFacultyId((prev) => prev || rsz?.id || res.data.faculty[0]?.id || 0);
      })
      .catch((err) => {
        setBanner({
          type: "err",
          text: err instanceof Error ? err.message : "Failed to load faculty directory.",
        });
      });
  }, [user, canPreviewFaculty]);

  const facultyQuerySuffix =
    canPreviewFaculty && previewFacultyId > 0 ? `&faculty_id=${previewFacultyId}` : "";

  const loadAll = useCallback(async () => {
    if (!user) return;
    if (canPreviewFaculty && !user.faculty && previewFacultyId <= 0) return;

    setBusy(true);
    try {
      const fidParam =
        canPreviewFaculty && previewFacultyId > 0 ? `?faculty_id=${previewFacultyId}` : "";
      const [schedRes, histRes, gridRes, myLvRes, qpRes] = await Promise.all([
        apiRequest<{ success: boolean; data: TeacherScheduleResponse }>(
          `/teacher/schedule?date=${encodeURIComponent(date)}${facultyQuerySuffix}`
        ),
        apiRequest<{
          success: boolean;
          data: {
            daily_history: TeacherHistoryDay[];
            weekly_summaries: TeacherHistoryWeek[];
          };
        }>(`/teacher/history${fidParam}`),
        apiRequest<{
          success: boolean;
          data: {
            weekly_rect_grid?: WeeklyRectGridData;
          };
        }>(`/teacher/weekly-grid?date=${encodeURIComponent(date)}${facultyQuerySuffix}`).catch(
          () => ({ success: false, data: { weekly_rect_grid: undefined } })
        ),
        apiRequest<{
          success: boolean;
          data: { leaves: ActiveLeaveBanner[] };
        }>("/my-leaves").catch(() => ({ success: false, data: { leaves: [] as ActiveLeaveBanner[] } })),
        apiRequest<{
          success: boolean;
          data: { tasks: QuestionPaperTaskItem[]; summary: QuestionPaperSummary };
        }>(`/question-papers${fidParam}`).catch(() => ({
          success: false,
          data: {
            tasks: [] as QuestionPaperTaskItem[],
            summary: { total: 0, pending: 0, overdue: 0, on_time: 0, late: 0, corrections: 0 },
          },
        })),
      ]);

      setSchedule(schedRes.data);
      setWeeklyGrid(gridRes.data?.weekly_rect_grid || null);
      setMyLeaves(myLvRes.data?.leaves || []);
      setPaperTasks(qpRes.data?.tasks || []);
      setPaperSummary(
        qpRes.data?.summary || { total: 0, pending: 0, overdue: 0, on_time: 0, late: 0, corrections: 0 }
      );
      const nextDrafts: Record<number, DraftEodEntry> = {};
      for (const task of schedRes.data.tasks || []) {
        if (task.task_type === "LUNCH_BREAK" || task.task_type === "ROOM_BREAK") continue;
        nextDrafts[task.id] = makeDefaultDraft(task);
      }
      setEodDrafts(nextDrafts);
      setRemarksByFaculty(schedRes.data.daily_eod_report?.remarks_by_faculty || "");
      setFacultySignature(
        schedRes.data.daily_eod_report?.faculty_signature || schedRes.data.faculty?.name || ""
      );
      setHistoryDays(histRes.data.daily_history || []);
      setHistoryWeeks(histRes.data.weekly_summaries || []);
    } catch (err) {
      setSchedule(null);
      setBanner({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to load teacher schedule.",
      });
    } finally {
      setBusy(false);
    }
  }, [user, canPreviewFaculty, date, previewFacultyId, facultyQuerySuffix]);

  useEffect(() => {
    if (!user) return;
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) void loadAll();
    });
    return () => {
      cancelled = true;
    };
  }, [user, loadAll]);

  async function handleSubmitMyLeave(e: React.FormEvent) {
    e.preventDefault();
    setLeaveSaving(true);
    try {
      const payload: Record<string, unknown> = {
        from_date: leaveFromDate,
        to_date: leaveToDate && leaveToDate >= leaveFromDate ? leaveToDate : leaveFromDate,
        leave_type: leaveType,
        leave_scope: leaveScope,
        reason: leaveReason.trim(),
      };
      if (leaveScope === "CUSTOM_WINDOW") {
        payload.start_time = leaveStartTime;
        payload.end_time = leaveEndTime;
      }
      const res = await apiRequest<{ message?: string }>("/my-leaves", {
        method: "POST",
        body: JSON.stringify(payload),
      });
      setLeaveReason("");
      setLeaveDrawerOpen(false);
      setBanner({ type: "ok", text: res.message || "Leave request submitted." });
      await loadAll();
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to submit leave request.",
      });
    } finally {
      setLeaveSaving(false);
    }
  }

  function updateDraftField<K extends keyof DraftEodEntry>(
    taskId: number,
    field: K,
    value: DraftEodEntry[K]
  ) {
    setEodDrafts((prev) => {
      const task = (schedule?.tasks || []).find((x) => x.id === taskId);
      const base: DraftEodEntry =
        prev[taskId] ||
        (task
          ? makeDefaultDraft(task)
          : {
              dpr_task_id: taskId,
              eod_status: "COMPLETED",
              topic_name: "",
              lecture_no: "",
              test_name: "",
              remarks: "",
              dsp_lecture_ids: [],
              session_outcome: "COMPLETED",
              actual_minutes: "80",
              progress_pct_delta: "100",
              remaining_subtopic: "",
              covered_topic_paths: [],
              topic_progress: {},
              delay_reason_code: "",
            });
      return {
        ...prev,
        [taskId]: {
          ...base,
          [field]: value,
        },
      };
    });
  }

  function updateDraftDsp(
    task: DprTaskItem,
    updater: (base: DraftEodEntry) => DraftEodEntry
  ) {
    setEodDrafts((prev) => {
      const base = prev[task.id] || makeDefaultDraft(task);
      return {
        ...prev,
        [task.id]: updater(base),
      };
    });
  }

  function handleDraftStatusChange(t: DprTaskItem, nextStatus: EodStatus) {
    const selectable = t.dsp_progress?.selectable_lectures || [];
    updateDraftDsp(t, (base) => {
      const nextDsp = applyEodStatusChange(selectable, base, nextStatus);
      return {
        ...base,
        ...nextDsp,
        eod_status: nextStatus,
        actual_minutes: nextStatus === "NOT_COMPLETED" ? "0" : base.actual_minutes,
      };
    });
  }

  function renderDailyDspPicker(t: DprTaskItem, draft: DraftEodEntry) {
    if (isSingleLineEodTask(t.task_type)) {
      return null;
    }
    const selectable = t.dsp_progress?.selectable_lectures || [];
    if (!t.dsp_progress || selectable.length === 0) {
      if ((schedule?.teacher_dsp_plans?.length || 0) > 0 && t.task_type !== "LUNCH_BREAK" && t.task_type !== "ROOM_BREAK") {
        return (
          <div className="px-2 py-1 rounded-lg bg-[#F6F8FA] border border-slate-200 text-[10px] text-slate-700">
            No DSP weekly plan linked for{" "}
            <strong className="text-[#010440]">{t.batch_display || "unassigned batch"}</strong> ·
            Active DSP:{" "}
            {(schedule?.teacher_dsp_plans || [])
              .map((p) => `${p.batch_display} (${p.subject})`)
              .join(", ")}
          </div>
        );
      }
      return null;
    }

    return (
      <DspLectureTopicPicker
        lectures={selectable}
        selectedLectureIds={draft.dsp_lecture_ids}
        targetLectureNo={t.dsp_progress.target_lecture_no}
        coveredTopicKeys={draft.covered_topic_paths}
        topicProgressMap={draft.topic_progress}
        sessionOutcome={draft.session_outcome}
        progressPctDelta={draft.progress_pct_delta}
        actualMinutes={draft.actual_minutes}
        remainingSubtopic={draft.remaining_subtopic}
        delayReasonCode={draft.delay_reason_code}
        delayReasons={t.dsp_progress.delay_reasons}
        dprTimeSource={t.dsp_progress.dpr_time_source}
        allLecturesCompleted={Boolean(t.dsp_progress.all_lectures_completed)}
        disabled={!canEditEod}
        onSelectPrimaryLecture={(lecId) =>
          updateDraftDsp(t, (base) => ({
            ...base,
            ...applyPrimaryLectureSelection(selectable, base, lecId),
            eod_status: lecId ? "IN_PROCESS" : "COMPLETED",
          }))
        }
        onToggleExtraLecture={(lecId, checked) =>
          updateDraftDsp(t, (base) => {
            const nextIds = checked
              ? Array.from(new Set([...base.dsp_lecture_ids, lecId]))
              : base.dsp_lecture_ids.filter((id) => id !== lecId);
            const nextCovered = checked
              ? base.covered_topic_paths
              : base.covered_topic_paths.filter((k) => !k.startsWith(`L${lecId}::`));
            const nextTopicProg = checked
              ? base.topic_progress
              : Object.fromEntries(
                  Object.entries(base.topic_progress || {}).filter(
                    ([k]) => !k.startsWith(`L${lecId}::`)
                  )
                );
            return {
              ...base,
              ...buildDraftFromTopicState(selectable, base, nextIds, nextCovered, nextTopicProg),
            };
          })
        }
        onToggleTopicKeys={(keys, checked) =>
          updateDraftDsp(t, (base) => {
            const keySet = new Set(keys);
            const nextCovered = checked
              ? Array.from(new Set([...base.covered_topic_paths, ...keys]))
              : base.covered_topic_paths.filter((k) => !keySet.has(k));
            const nextDsp = applyTopicKeysToggle(selectable, base, base.dsp_lecture_ids, nextCovered);
            return {
              ...base,
              ...nextDsp,
              eod_status:
                nextDsp.session_outcome === "COMPLETED"
                  ? "COMPLETED"
                  : nextDsp.session_outcome === "NOT_TAKEN"
                    ? "NOT_COMPLETED"
                    : "IN_PROCESS",
            };
          })
        }
        onChangeNodeProgress={(lecId, nodePath, targetTotalPct) =>
          updateDraftDsp(t, (base) => {
            const nextDsp = applyHierarchicalNodeProgress(
              selectable,
              base,
              lecId,
              nodePath,
              targetTotalPct
            );
            return {
              ...base,
              ...nextDsp,
              eod_status:
                nextDsp.session_outcome === "COMPLETED"
                  ? "COMPLETED"
                  : nextDsp.session_outcome === "NOT_TAKEN"
                    ? "NOT_COMPLETED"
                    : "IN_PROCESS",
            };
          })
        }
        onSelectPercent={(totalPct) =>
          updateDraftDsp(t, (base) => {
            const mode = totalPct >= 100 ? "COMPLETED" : totalPct <= 0 ? "NOT_TAKEN" : "RUNNING";
            const nextDsp = applyQuickOutcome(selectable, base, mode, totalPct);
            return {
              ...base,
              ...nextDsp,
              eod_status:
                mode === "COMPLETED"
                  ? "COMPLETED"
                  : mode === "NOT_TAKEN"
                    ? "NOT_COMPLETED"
                    : "IN_PROCESS",
            };
          })
        }
        onChangeMeta={(field, value) => {
          if (field === "session_outcome") {
            const v = value as DraftEodEntry["session_outcome"];
            updateDraftDsp(t, (base) => ({
              ...base,
              session_outcome: v,
              progress_pct_delta:
                v === "COMPLETED" ? "100" : v === "PARTIAL" ? "50" : v === "CONTINUED" ? "25" : "0",
              actual_minutes: v === "NOT_TAKEN" ? "0" : base.actual_minutes,
            }));
          } else {
            updateDraftField(t.id, field, value);
          }
        }}
      />
    );
  }

  function openEodDrawer(t: DprTaskItem) {
    setEodTask(t);
    setEodDrawerErr(null);
    const savedDraft = makeDefaultDraft(t);
    setEodSlotStatus(savedDraft.eod_status);
    setTopicName(savedDraft.topic_name);
    setLectureNo(savedDraft.lecture_no);
    setEodTestName(savedDraft.test_name);
    setEodSlotRemarks(savedDraft.remarks);
    setEodSelectedLectureIds(savedDraft.dsp_lecture_ids);
    setEodSessionOutcome(savedDraft.session_outcome);
    setEodActualMinutes(savedDraft.actual_minutes);
    setEodPctDelta(savedDraft.progress_pct_delta);
    setEodRemainingSubtopic(savedDraft.remaining_subtopic);
    setEodCoveredTopicKeys(savedDraft.covered_topic_paths);
    setEodTopicProgress(savedDraft.topic_progress);
    setEodDelayReasonCode(savedDraft.delay_reason_code);
  }

  async function handlePdfDownload(layout: "timetable_daily" | "timetable_weekly" | "full") {
    if (!schedule?.faculty) return;
    try {
      await downloadTeacherReportPdf(
        date,
        schedule.faculty.faculty_code,
        canPreviewFaculty ? schedule.faculty.id : undefined,
        undefined,
        undefined,
        layout
      );
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to download PDF report.",
      });
    }
  }

  async function submitEod(e: React.FormEvent) {
    e.preventDefault();
    if (!eodTask || eodSlotBusy) return;
    setEodSlotBusy(true);
    setEodDrawerErr(null);
    setBanner(null);
    try {
      const isSingleLine = isSingleLineEodTask(eodTask.task_type);
      await apiRequest(`/teacher/dpr-tasks/${eodTask.id}/eod`, {
        method: "POST",
        body: JSON.stringify({
          eod_status: eodSlotStatus,
          topic_name: topicName.trim() || null,
          lecture_no: isSingleLine ? null : lectureNo.trim() || null,
          test_name: isSingleLine ? null : eodTestName.trim() || null,
          remarks: eodSlotRemarks.trim() || null,
          ...(!isSingleLine &&
          eodSelectedLectureIds.length > 0 &&
          (Boolean(eodTask.eod_dsp_selection) ||
            eodCoveredTopicKeys.length > 0 ||
            Object.keys(eodTopicProgress).length > 0 ||
            Number(eodPctDelta || 0) > 0 ||
            eodSessionOutcome === "NOT_TAKEN" ||
            eodSlotStatus === "COMPLETED" ||
            eodSlotStatus === "NOT_COMPLETED")
            ? {
                dsp_lecture_ids: eodSelectedLectureIds,
                session_outcome: eodSessionOutcome,
                actual_minutes:
                  eodActualMinutes.trim() !== "" && !Number.isNaN(Number(eodActualMinutes))
                    ? Math.max(0, Math.min(600, Number(eodActualMinutes)))
                    : undefined,
                progress_pct_delta: eodPctDelta !== "" ? Number(eodPctDelta) : 0,
                remaining_subtopic: eodRemainingSubtopic.trim() || null,
                covered_topic_paths: eodCoveredTopicKeys,
                topic_progress: eodTopicProgress,
                delay_reason_code: eodDelayReasonCode || null,
              }
            : {}),
        }),
      });
      setEodTask(null);
      setTopicName("");
      setLectureNo("");
      setEodTestName("");
      setEodSlotRemarks("");
      setBanner({ type: "ok", text: "EOD Slot Report saved (Auto-Accepted)." });
      await loadAll();
    } catch (err) {
      setEodDrawerErr(err instanceof Error ? err.message : "Failed to submit EOD log.");
    } finally {
      setEodSlotBusy(false);
    }
  }

  async function submitDailyEodReport(e: React.FormEvent) {
    e.preventDefault();
    if (!schedule || !schedule.eod_window?.can_edit_eod) return;
    setSavingDailyEod(true);
    setBanner(null);
    try {
      const targetTasks = (schedule.tasks || []).filter((t) => t.task_type !== "LUNCH_BREAK" && t.task_type !== "ROOM_BREAK");
      const entries = targetTasks.map((t) => {
        const d = eodDrafts[t.id] || makeDefaultDraft(t);
        const isSingleLine = isSingleLineEodTask(t.task_type);
        return {
          dpr_task_id: t.id,
          eod_status: d.eod_status || "COMPLETED",
          topic_name: d.topic_name.trim() || null,
          lecture_no: isSingleLine ? null : d.lecture_no.trim() || null,
          test_name: isSingleLine ? null : d.test_name.trim() || null,
          remarks: d.remarks.trim() || null,
          ...(!isSingleLine &&
          d.dsp_lecture_ids.length > 0 &&
          (Boolean(t.eod_dsp_selection) ||
            d.covered_topic_paths.length > 0 ||
            Object.keys(d.topic_progress || {}).length > 0 ||
            Number(d.progress_pct_delta || 0) > 0 ||
            d.session_outcome === "NOT_TAKEN" ||
            d.eod_status === "COMPLETED" ||
            d.eod_status === "NOT_COMPLETED")
            ? {
                dsp_lecture_ids: d.dsp_lecture_ids,
                session_outcome: d.session_outcome,
                actual_minutes:
                  d.actual_minutes.trim() !== "" && !Number.isNaN(Number(d.actual_minutes))
                    ? Math.max(0, Math.min(600, Number(d.actual_minutes)))
                    : undefined,
                progress_pct_delta: d.progress_pct_delta !== "" ? Number(d.progress_pct_delta) : 0,
                remaining_subtopic: d.remaining_subtopic.trim() || null,
                covered_topic_paths: d.covered_topic_paths,
                topic_progress: d.topic_progress || {},
                delay_reason_code: d.delay_reason_code || null,
              }
            : {}),
        };
      });

      const res = await apiRequest<{ success: boolean; message: string }>(
        "/teacher/eod-report",
        {
          method: "POST",
          body: JSON.stringify({
            faculty_id: canPreviewFaculty && schedule.faculty?.id ? schedule.faculty.id : undefined,
            schedule_date: date,
            remarks_by_faculty: remarksByFaculty.trim() || null,
            faculty_signature: facultySignature.trim() || schedule.faculty?.name || null,
            entries,
          }),
        }
      );

      setBanner({
        type: "ok",
        text: res.message || `Daily EOD Progress Report submitted for ${date} (Auto-Accepted).`,
      });
      await loadAll();
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to submit Daily EOD Report.",
      });
    } finally {
      setSavingDailyEod(false);
    }
  }

  async function handleSubmitQuestionPaper(e: React.FormEvent, task: QuestionPaperTaskItem) {
    e.preventDefault();
    setPaperSubmitting(true);
    setBanner(null);
    try {
      const res = await apiRequest<{ message?: string }>(`/question-papers/${task.id}/submit`, {
        method: "POST",
        body: JSON.stringify({
          submission_note: paperSubNote.trim() || null,
          submission_link: paperSubLink.trim() || null,
          question_count: paperSubCount.trim() ? Number(paperSubCount) : null,
        }),
      });
      setPaperSubmitId(null);
      setPaperSubNote("");
      setPaperSubLink("");
      setPaperSubCount("");
      setBanner({ type: "ok", text: res.message || "Question paper submitted." });
      await loadAll();
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to submit question paper.",
      });
    } finally {
      setPaperSubmitting(false);
    }
  }

  function openResolutionModal(t: DprTaskItem) {
    router.push(`/resolutions?task=${t.id}&date=${encodeURIComponent(date)}`);
  }

  async function submitResolution(e: React.FormEvent) {
    e.preventDefault();
    if (!resTask) return;
    setResDrawerErr(null);
    if (reqInTime && reqOutTime && reqOutTime <= reqInTime) {
      setResDrawerErr("Actual Out time must be strictly after Actual In time.");
      return;
    }
    setResSubmitting(true);
    setBanner(null);
    try {
      const res = await apiRequest<{ success: boolean; message: string }>(
        "/teacher/resolutions",
        {
          method: "POST",
          body: JSON.stringify({
            dpr_task_id: resTask.id,
            resolution_type: resType,
            reason_text: resReason,
            requested_status: reqStatus || null,
            requested_in_time: reqInTime || null,
            requested_out_time: reqOutTime || null,
          }),
        }
      );
      setResTask(null);
      setBanner({ type: "ok", text: res.message });
      await loadAll();
    } catch (err) {
      setResDrawerErr(err instanceof Error ? err.message : "Could not submit resolution request.");
    } finally {
      setResSubmitting(false);
    }
  }

  if (loading || !user) {
    return <LoadingState label="Loading Teacher Portal..." />;
  }

  const reportableTasks = (schedule?.tasks || []).filter((t) => t.task_type !== "LUNCH_BREAK" && t.task_type !== "ROOM_BREAK");
  const eodDoneCount = reportableTasks.filter((t) => Boolean(t.eod_teaching_log)).length;
  const win = schedule?.window;
  const eodWindow = schedule?.eod_window;
  const isHolidayPaused = Boolean(
    schedule?.calendar_day &&
      (schedule.calendar_day.day_type === "HOLIDAY" ||
        schedule.calendar_day.day_type === "VACATION") &&
      schedule.calendar_day.blocks_schedule &&
      !schedule.calendar_day.is_half_day &&
      schedule.calendar_day.applies_to !== "STUDENTS_ONLY"
  );
  const canEditEod =
    !isHolidayPaused &&
    userHasPermission(user, "teacher_portal") &&
    Boolean(eodWindow?.can_edit_eod);
  const isLateEodWindow = Boolean(eodWindow?.is_late_window);
  const lateEodMinutes = Number(eodWindow?.late_by_minutes ?? 0);
  const canRaiseResolution = Boolean(schedule?.is_teacher_owner && win?.can_submit_resolution);
  const nowHhmm = getCurrentIstHhmm();
  const isViewingToday = date === todayIst;
  const liveTask = isViewingToday
    ? reportableTasks.find((t) => nowHhmm >= t.start_time && nowHhmm <= t.end_time)
    : undefined;
  const nextTask = isViewingToday
    ? reportableTasks.find((t) => t.start_time > nowHhmm)
    : undefined;
  const activeFacultyName = schedule?.faculty?.name || user.name;
  const activeFacultyCode = schedule?.faculty?.faculty_code || user.faculty?.faculty_code || "";
  const activeEmpCode = schedule?.faculty?.emp_code || user.faculty?.emp_code || "";
  const activeSubject = schedule?.faculty?.subject || user.faculty?.subject || "Faculty";
  const activeCampusCode =
    schedule?.faculty?.home_campus?.code || user.campus?.code || "PCP";

  return (
    <AppShell
      user={user}
      title="Faculty Home"
      subtitle="Today's classes, Evening DPR submission, past history & direct corrections"
      headerActions={
        <div className="flex items-center gap-1.5 w-full sm:w-auto">
          {canPreviewFaculty && meta && (
            <select
              value={previewFacultyId}
              onChange={(e) => setPreviewFacultyId(Number(e.target.value))}
              className="flex-1 sm:flex-none sm:w-auto px-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white text-[#010440] font-medium sm:max-w-[180px] min-w-0"
            >
              {meta.faculty.map((f) => (
                <option key={f.id} value={f.id}>
                  {f.faculty_code} — {f.name}
                </option>
              ))}
            </select>
          )}
          <input
            type="date"
            max={!canPreviewFaculty ? tomorrowIst : undefined}
            value={date}
            onChange={(e) => selectScheduleDate(e.target.value)}
            className="flex-1 sm:flex-none sm:w-auto px-2.5 py-1.5 text-xs font-medium border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white text-[#010440] tabular-nums"
          />
        </div>
      }
    >
      <div className="w-full space-y-4">
        {/* App-Style Teacher Home Hero */}
        <RoleAppHomeHero
          monogram={getInitialsMonogram(activeFacultyName, activeFacultyCode)}
          avatarUrl={schedule?.is_teacher_owner || !canPreviewFaculty ? user.avatar_url : undefined}
          eyebrow={canPreviewFaculty && !schedule?.is_teacher_owner ? "Schedule Preview" : ""}
          title={activeFacultyName}
          subtitle={`${activeSubject}${activeEmpCode ? ` · EMP ${activeEmpCode}` : ""} · ${formatShortIstDate(date)}`}
          badges={[
            { label: activeCampusCode, accent: "olive" },
            ...(activeFacultyCode &&
            activeFacultyCode.toUpperCase() !==
              getInitialsMonogram(activeFacultyName, activeFacultyCode)
              ? [{ label: activeFacultyCode, accent: "cobalt" as const }]
              : []),
            ...(user.is_birthday_today && (schedule?.is_teacher_owner || !canPreviewFaculty)
              ? [{ label: "Happy Birthday!", accent: "olive" as const }]
              : []),
            {
              label: isViewingToday
                ? "Today"
                : date === tomorrowIst
                ? "Tomorrow · Published"
                : date < todayIst
                ? "Past History"
                : "Locked",
              accent: "dark",
            },
          ]}
          rightSlot={
            (schedule?.is_teacher_owner || !canPreviewFaculty) ? (
              <div className="flex flex-wrap items-center gap-1.5 lg:justify-end">
                <button
                  type="button"
                  onClick={() => {
                    setLeaveFromDate(date);
                    setLeaveToDate(date);
                    setLeaveDrawerOpen(true);
                  }}
                  className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-md border border-amber-300 bg-amber-50 hover:bg-amber-100 text-amber-950 text-xs font-semibold whitespace-nowrap btn-tactile"
                >
                  <CalendarOff className="w-3.5 h-3.5" strokeWidth={1.6} />
                  <span>Request Leave</span>
                </button>
              </div>
            ) : undefined
          }
          stats={
            schedule?.faculty
              ? [
                  {
                    label: isViewingToday ? (liveTask ? "Live Class Now" : nextTask ? "Next Upcoming" : "Today Status") : "Classes Loaded",
                    value: isViewingToday
                      ? liveTask
                        ? `${liveTask.start_time} · ${liveTask.room_no || liveTask.campus_code}`
                        : nextTask
                        ? `${nextTask.start_time} · ${nextTask.room_no || nextTask.campus_code}`
                        : reportableTasks.length > 0
                        ? `${reportableTasks.length} Done`
                        : "No Classes"
                      : `${reportableTasks.length} Classes`,
                    sub:
                      liveTask?.batch_display ||
                      nextTask?.batch_display ||
                      (schedule.future_locked ? `Opens on ${date}` : `${schedule.tasks.length} total slots`),
                    tone: liveTask ? "olive" : nextTask ? "cobalt" : "default",
                  },
                  {
                    label: "Effective Duty",
                    value: formatDurationHours(schedule.summary?.effective_duty_hours ?? 0),
                    sub: (schedule.summary?.cross_wing_transit_minutes ?? 0) > 0
                      ? `Incl. ${schedule.summary?.cross_wing_transit_minutes}m Wing Transfer${(schedule.summary?.lunch_travel_minutes ?? 0) > 0 ? " (Lunch)" : ""}`
                      : schedule.summary?.norm_minutes
                      ? `Daily Norm ${formatDurationHours(schedule.summary.norm_minutes / 60)}`
                      : "Verified duty hours",
                    tone: (schedule.summary?.cross_wing_transit_minutes ?? 0) > 0 ? "cobalt" : "default",
                  },
                  {
                    label: "Evening EOD DPR",
                    value: `${eodDoneCount}/${reportableTasks.length}`,
                    sub: schedule.daily_eod_report
                      ? schedule.daily_eod_report.is_late_submission
                        ? "Late Submitted"
                        : "Auto-Accepted"
                      : isLateEodWindow
                      ? "Late (Marked in Report)"
                      : canEditEod
                      ? `Open till ${eodWindow?.eod_deadline_label || "11:59 PM"}`
                      : "Opens on active day",
                    tone: isLateEodWindow ? "amber" : canEditEod ? "olive" : "default",
                  },
                  {
                    label: "Notices & Window",
                    value: `${schedule.notices_count ?? 0} Notices`,
                    sub: win
                      ? win.is_finalized
                        ? `Week ${win.week_label} Finalized`
                        : `Open till ${win.resolution_deadline_label.replace(/\s*\([^)]*\)/, "")}`
                      : "Schedule Audit",
                    tone: win?.is_finalized ? "rose" : "default",
                  },
                ]
              : []
          }
          actions={[
            {
              label: "Schedule",
              icon: <CalendarDays className="w-3.5 h-3.5 shrink-0" />,
              active: tab === "schedule",
              onClick: () => setTab("schedule"),
            },
            {
              label: "Weekly Grid",
              icon: <LayoutGrid className="w-3.5 h-3.5 shrink-0" />,
              active: tab === "weekly_grid",
              onClick: () => setTab("weekly_grid"),
            },
            {
              label: `EOD (${eodDoneCount}/${reportableTasks.length})`,
              icon: <ClipboardCheck className="w-3.5 h-3.5 shrink-0" />,
              active: tab === "eod",
              onClick: () => setTab("eod"),
            },
            ...(canPreviewFaculty && !schedule?.is_teacher_owner
              ? [
                  {
                    label: "My Plan",
                    icon: <BookOpenCheck className="w-3.5 h-3.5 shrink-0" />,
                    active: tab === "my_plan",
                    onClick: () => {
                      setTab("my_plan");
                      void loadTeacherDspPlans();
                    },
                  },
                ]
              : []),
            {
              label: `Q. Papers${paperSummary.total > 0 ? ` (${paperSummary.pending > 0 ? `${paperSummary.pending} pend` : paperSummary.total})` : ""}`,
              icon: <FileText className="w-3.5 h-3.5 shrink-0" />,
              active: tab === "papers",
              onClick: () => setTab("papers"),
            },
            {
              label: `History (${historyDays.length})`,
              icon: <History className="w-3.5 h-3.5 shrink-0" />,
              active: tab === "history",
              onClick: () => setTab("history"),
            },
            ...(canPreviewFaculty && !schedule?.is_teacher_owner
              ? [
                  {
                    label: `Notices (${schedule?.notices_count ?? 0})`,
                    icon: <BookOpenCheck className="w-3.5 h-3.5 shrink-0" />,
                    active: tab === "notices",
                    onClick: () => setTab("notices"),
                  },
                ]
              : []),
          ]}
          footerNote={
            win ? (
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
                <div className="flex items-center gap-2 px-2.5 py-1.5 rounded-lg bg-white border border-slate-200 min-w-0">
                  {win.is_finalized ? (
                    <Lock className="w-3.5 h-3.5 text-rose-600 shrink-0" />
                  ) : (
                    <CheckCircle2 className="w-3.5 h-3.5 text-[#5c6619] shrink-0" />
                  )}
                  <span className="truncate text-[11px] text-slate-700">
                    Week <strong className="text-[#010440]">{win.week_label}</strong>:{" "}
                    {win.is_finalized ? (
                      <strong className="text-rose-700">Finalized ({win.resolution_deadline_label})</strong>
                    ) : (
                      <span>
                        Resolutions till <strong className="text-[#010440]">{win.resolution_deadline_label}</strong>
                      </span>
                    )}
                  </span>
                </div>
                {eodWindow && (
                  <div
                    className={`flex items-center gap-2 px-2.5 py-1.5 rounded-lg border min-w-0 text-[11px] ${
                      isLateEodWindow
                        ? "bg-amber-50 border-amber-200 text-amber-900"
                        : canEditEod
                        ? "bg-white border-slate-200 text-slate-700"
                        : "bg-slate-50 border-slate-200 text-slate-700"
                    }`}
                  >
                    <ClipboardCheck
                      className={`w-3.5 h-3.5 shrink-0 ${
                        isLateEodWindow ? "text-amber-700" : canEditEod ? "text-[#3B4FBF]" : "text-slate-500"
                      }`}
                    />
                    <span className="truncate">
                      EOD (<span className="tabular-nums">{date}</span>):{" "}
                      <strong className={isLateEodWindow ? "text-amber-950" : "text-[#010440]"}>
                        {date > todayIst
                          ? `Opens on ${date}`
                          : isLateEodWindow
                          ? `Late (+${lateEodMinutes}m)`
                          : canEditEod
                          ? `Open till ${eodWindow.eod_deadline_label}`
                          : "Read-Only"}
                      </strong>
                    </span>
                  </div>
                )}
              </div>
            ) : undefined
          }
        />

        {schedule?.calendar_day && (
          <div
            className={`px-4 py-2.5 rounded-lg border text-xs flex flex-wrap items-center justify-between gap-2 font-medium ${
              schedule.calendar_day.day_type === "HOLIDAY" || schedule.calendar_day.day_type === "VACATION"
                ? "border-amber-300 bg-amber-50 text-amber-950"
                : schedule.calendar_day.day_type === "EXAM_DAY"
                ? "border-[#3B4FBF]/40 bg-[#EEF1FA] text-[#010440]"
                : "border-[#99A637]/60 bg-[#F3F5E4] text-[#3F4A0E]"
            }`}
          >
            <div>
              <strong>
                {schedule.calendar_day.day_type}
                {schedule.calendar_day.blocks_schedule ? " (Locked)" : ""}:
              </strong>{" "}
              {schedule.calendar_day.title} ({schedule.calendar_day.campus_code})
              {schedule.calendar_day.description ? ` — ${schedule.calendar_day.description}` : ""}
              {schedule.calendar_day.is_half_day ? " · Half Day (0.5d)" : ""}
              {isHolidayPaused
                ? " · Teacher schedule, EOD & Floor monitoring are paused for this holiday and resume automatically next working day."
                : ""}
            </div>
          </div>
        )}

        {schedule?.active_leave && (
          <div className="px-4 py-2.5 rounded-xl border border-amber-300 bg-amber-50 text-amber-950 text-xs flex flex-wrap items-center justify-between gap-2 font-medium">
            <div>
              <strong>ON LEAVE ({schedule.active_leave.status}):</strong>{" "}
              {schedule.active_leave.leave_type} · {schedule.active_leave.scope_label}
              {schedule.active_leave.start_time && schedule.active_leave.end_time
                ? ` (${schedule.active_leave.start_time}–${schedule.active_leave.end_time})`
                : ""}
              {schedule.active_leave.reason ? ` — ${schedule.active_leave.reason}` : ""}
            </div>
          </div>
        )}

        {banner && (
          <div
            role={banner.type === "err" ? "alert" : "status"}
            className={`px-4 py-2.5 rounded-xl border text-xs font-semibold flex items-center justify-between gap-2 ${
              banner.type === "ok"
                ? "bg-[#99A637]/15 border-[#99A637] text-[#010440]"
                : "bg-rose-50 border-rose-300 text-rose-800"
            }`}
          >
            <span>{banner.text}</span>
            <button type="button" onClick={() => setBanner(null)}>
              <X className="w-3.5 h-3.5" />
            </button>
          </div>
        )}

        {(schedule?.open_notices_count ?? 0) > 0 && tab !== "notices" && (
          <div className="px-4 py-2.5 rounded-lg border border-[#3B4FBF]/35 bg-[#EEF2FF] text-xs font-semibold text-[#010440] flex flex-wrap items-center justify-between gap-2">
            <span>
              You have {schedule?.open_notices_count} official notice(s) open for acknowledgment or reply/objection within the deadline.
            </span>
            <button
              type="button"
              onClick={() => setTab("notices")}
              className="px-3 py-1 rounded-lg bg-[#3B4FBF] hover:bg-[#010440] text-white text-[11px] font-semibold btn-tactile"
            >
              Open Notices &amp; Reply
            </button>
          </div>
        )}

        {paperSummary.pending > 0 && tab !== "papers" && (
          <div
            className={`px-4 py-2.5 rounded-lg border text-xs flex flex-wrap items-center justify-between gap-2 ${
              paperSummary.overdue > 0
                ? "border-rose-300 bg-rose-50/75 text-rose-950"
                : "border-[#3B4FBF]/30 bg-[#EEF2FF]/75 text-[#010440]"
            }`}
          >
            <div className="space-y-0.5 min-w-0">
              <div className="font-bold flex flex-wrap items-center gap-1.5">
                <FileText className="w-3.5 h-3.5 text-[#3B4FBF]" />
                <span>
                  {paperSummary.pending} Question Paper Task(s) Pending (Separate from Timetable)
                </span>
                {paperSummary.overdue > 0 && (
                  <span className="px-1.5 py-0.5 rounded-lg bg-rose-600 text-white text-[10px] font-bold">
                    {paperSummary.overdue} OVERDUE
                  </span>
                )}
              </div>
              <div className="text-[11px] opacity-85 truncate">
                {paperTasks
                  .filter((qp) => qp.status === "ASSIGNED")
                  .slice(0, 2)
                  .map((qp) => `${qp.title} (Due ${qp.due_at_label})`)
                  .join(" · ")}
              </div>
            </div>
            <button
              type="button"
              onClick={() => setTab("papers")}
              className="px-3 py-1 rounded-lg bg-[#010440] hover:bg-[#3B4FBF] text-white text-[11px] font-bold whitespace-nowrap btn-tactile"
            >
              Open &amp; Submit Paper
            </button>
          </div>
        )}

        {/* TAB 1: DAILY SCHEDULE & EOD + RESOLUTION TRIGGER */}
        {tab === "schedule" && (
          <>
            {busy && !schedule ? (
              <LoadingState label="Loading daily schedule..." compact />
            ) : schedule?.future_locked && schedule.schedule_date === date ? (
              <div className="card-clean rounded-xl p-8 text-center space-y-3 bg-white">
                <Lock className="w-6 h-6 text-[#3B4FBF] mx-auto" />
                <div className="text-sm font-bold text-[#010440]">
                  Schedule for {schedule.schedule_date} unlocks closer to {formatShortIstDate(schedule.schedule_date)}
                </div>
                <p className="text-xs text-slate-600 max-w-md mx-auto">
                  Teachers can view Today ({todayIst}) and Tomorrow&apos;s published timetable ({tomorrowIst}) plus Past History.
                </p>
                <div className="flex justify-center gap-2">
                  <button
                    type="button"
                    onClick={() => selectScheduleDate(todayIst)}
                    className="px-3.5 py-1.5 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile"
                  >
                    Go to Today ({todayIst})
                  </button>
                  <button
                    type="button"
                    onClick={() => setTab("history")}
                    className="px-3.5 py-1.5 rounded-lg border border-slate-200 bg-white text-[#010440] text-xs font-semibold btn-tactile"
                  >
                    Past History
                  </button>
                </div>
              </div>
            ) : !schedule || schedule.tasks.length === 0 ? (
              <div className="card-clean rounded-xl p-10 text-center text-sm text-slate-600">
                No scheduled classes or duties found for {date}. Check{" "}
                <button
                  type="button"
                  onClick={() => setTab("history")}
                  className="text-[#3B4FBF] font-semibold underline"
                >
                  Past History
                </button>{" "}
                to view earlier scheduled days.
              </div>
            ) : (
              <>
                {schedule.is_tomorrow_preview && (
                  <div className="card-clean rounded-xl px-4 py-2.5 bg-[#EEF2FF]/70 border border-[#3B4FBF]/30 text-xs text-[#010440] flex flex-wrap items-center justify-between gap-2">
                    <span>
                      <strong>
                        Next Day Final Plan ({schedule.schedule_date}
                        {schedule.schedule_day_num ? ` · Day ${schedule.schedule_day_num}` : ""})
                      </strong>{" "}
                      — Only published classes &amp; breaks are shown. Floor logs, EOD, and Resolutions activate on {schedule.schedule_date}.
                    </span>
                  </div>
                )}

                {schedule.daily_pattern && schedule.daily_pattern.blocks.length > 0 && (
                  <div className="card-clean rounded-xl p-3.5 bg-white space-y-2.5">
                    <div className="flex flex-wrap items-center justify-between gap-2 text-xs">
                      <span className="font-bold text-[#010440]">
                        Full-Day Teaching Pattern ({formatShortIstDate(date)})
                      </span>
                      <div className="flex flex-wrap items-center gap-2 text-[11px] font-medium text-slate-700 tabular-nums">
                        {schedule.daily_pattern.first_start && schedule.daily_pattern.last_end && (
                          <span>
                            Span:{" "}
                            <strong className="text-[#010440]">
                              {schedule.daily_pattern.first_start}–{schedule.daily_pattern.last_end}
                            </strong>
                          </span>
                        )}
                        <span>
                          Classes:{" "}
                          <strong className="text-[#010440]">{schedule.daily_pattern.class_slots_count}</strong>
                        </span>
                        {schedule.daily_pattern.lunch_window &&
                          schedule.daily_pattern.lunch_window !== "Disabled" &&
                          schedule.daily_pattern.lunch_window !== "Off" && (
                            <span>
                              Lunch Window:{" "}
                              <strong className="text-[#010440]">{schedule.daily_pattern.lunch_window}</strong>
                            </span>
                          )}
                        {schedule.daily_pattern.morning_breaks.length > 0 && (
                          <span>
                            Morning Break:{" "}
                            <strong className="text-[#010440]">
                              {schedule.daily_pattern.morning_breaks.map((b) => b.window).join(", ")}
                            </strong>
                          </span>
                        )}
                      </div>
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-1.5">
                      {schedule.daily_pattern.blocks.map((blk, bi) => {
                        const isLunch = blk.kind === "LUNCH_WINDOW";
                        const isMornBreak = blk.kind === "MORNING_BREAK";
                        const isFree = blk.kind === "FREE_WINDOW";
                        const isWingTransfer = blk.kind === "CROSS_WING_TRAVEL";
                        return (
                          <div
                            key={`${blk.start}-${blk.end}-${bi}`}
                            className={`px-2.5 py-1.5 rounded-lg border text-[11px] tabular-nums min-w-0 ${
                              isWingTransfer
                                ? "bg-indigo-50 border-indigo-300 text-[#010440]"
                                : isLunch
                                ? "bg-[#99A637]/15 border-[#99A637]/50 text-[#010440]"
                                : isMornBreak
                                ? "bg-amber-50 border-amber-200 text-amber-900"
                                : isFree
                                ? "bg-slate-50 border-slate-200 text-slate-700"
                                : "bg-[#EEF2FF]/60 border-[#3B4FBF]/30 text-[#010440]"
                            }`}
                          >
                            <div className="tabular-nums font-bold text-[10px]">
                              {blk.start}–{blk.end} ({blk.minutes}m)
                              {isWingTransfer && (
                                <span className="ml-1 text-[#3B4FBF] font-semibold">· Duty</span>
                              )}
                            </div>
                            <div className="font-medium truncate">
                              {blk.label}
                              {blk.campus_code ? ` · ${blk.campus_code}` : ""}
                            </div>
                          </div>
                        );
                      })}
                    </div>

                    {schedule.daily_pattern.lunch_break_tracking && (() => {
                      const lb = schedule.daily_pattern.lunch_break_tracking;
                      const actualRange =
                        lb.actual_start && lb.actual_end
                          ? `${lb.actual_start}–${lb.actual_end}`
                          : null;
                      const hasActualScan =
                        lb.actual_received_minutes !== null &&
                        actualRange !== null &&
                        !lb.is_estimated;
                      const showDifferentActual =
                        lb.actual_received_minutes !== null &&
                        actualRange !== null &&
                        (hasActualScan ||
                          actualRange !== lb.scheduled_window ||
                          lb.shortfall_minutes > 0 ||
                          lb.overrun_minutes > 0);
                      const statusLabel =
                        lb.status === "RECEIVED_FULL"
                          ? "Full Break"
                          : lb.status === "SHORT_LUNCH"
                          ? "Short Break"
                          : lb.status === "OVERRUN"
                          ? "Extra Break"
                          : lb.status === "MISSED"
                          ? "Missed"
                          : lb.status === "SCHEDULED"
                          ? "Scheduled"
                          : lb.status.replaceAll("_", " ");
                      return (
                        <div
                          className={`p-2.5 rounded-lg border text-xs flex flex-wrap items-center justify-between gap-2 ${
                            !lb.enabled
                              ? "bg-slate-50 border-slate-200 text-slate-700"
                              : lb.status === "SHORT_LUNCH" || lb.status === "MISSED"
                              ? "bg-rose-50 border-rose-200 text-rose-900"
                              : lb.status === "OVERRUN"
                              ? "bg-amber-50 border-amber-300 text-amber-950"
                              : "bg-[#99A637]/12 border-[#99A637]/50 text-[#010440]"
                          }`}
                        >
                          <div className="flex flex-wrap items-center gap-1.5 min-w-0">
                            <span className="font-bold">Lunch Break:</span>
                            {!lb.enabled ? (
                              <span>Off</span>
                            ) : (
                              <>
                                <span className="tabular-nums font-semibold">
                                  {lb.scheduled_window} ({lb.scheduled_minutes}m)
                                </span>
                                {showDifferentActual ? (
                                  <span className="tabular-nums text-slate-700">
                                    · Actual:{" "}
                                    <strong>
                                      {actualRange} ({lb.actual_received_minutes}m)
                                    </strong>
                                  </span>
                                ) : lb.is_estimated ? (
                                  <span className="text-slate-700">· As per timetable</span>
                                ) : null}
                              </>
                            )}
                          </div>
                          {lb.enabled && (
                            <div className="flex items-center gap-1.5 text-[11px] font-bold shrink-0">
                              {lb.shortfall_minutes > 0 && (
                                <span className="px-2 py-0.5 rounded bg-rose-100 border border-rose-300 text-rose-800">
                                  -{lb.shortfall_minutes}m short
                                </span>
                              )}
                              {lb.overrun_minutes > 0 && (
                                <span className="px-2 py-0.5 rounded bg-amber-100 border border-amber-300 text-amber-900">
                                  +{lb.overrun_minutes}m extra
                                </span>
                              )}
                              <span className="px-2 py-0.5 rounded bg-white border border-slate-200 text-[#010440]">
                                {statusLabel}
                              </span>
                            </div>
                          )}
                        </div>
                      );
                    })()}
                  </div>
                )}

                {schedule.penalty_summary && (
                  <div className="card-clean rounded-xl p-3.5 bg-white space-y-2 text-xs">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                      <div className="flex flex-wrap items-center gap-2">
                        <span className="font-bold text-[#010440]">
                          Fault Point Ledger ({schedule.penalty_summary.billing_month})
                        </span>
                        {schedule.penalty_summary.monthly_ledger && (
                          <span
                            className={`px-2 py-0.5 rounded-lg border text-[10px] font-bold ${
                              schedule.penalty_summary.monthly_ledger.ca_status === "APPROVED"
                                ? "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                                : schedule.penalty_summary.monthly_ledger.ca_status === "RETURNED"
                                  ? "bg-rose-50 border-rose-300 text-rose-800"
                                  : "bg-[#3B4FBF]/10 border-[#3B4FBF] text-[#3B4FBF]"
                            }`}
                          >
                            CA: {schedule.penalty_summary.monthly_ledger.ca_status.replace(/_/g, " ")}
                          </span>
                        )}
                      </div>
                      <div className="flex flex-wrap items-center gap-2">
                        <span className="text-[11px] text-slate-600">
                          {schedule.penalty_summary.cl_deduction_enabled === false
                            ? "CL Deduction: OFF (Points tracked only)"
                            : `${schedule.penalty_summary.points_per_half_cl} pts = ${schedule.penalty_summary.penalty_cl_step ?? 0.5} CL · Carry-Forward: ${schedule.penalty_summary.carry_forward_enabled !== false ? "ON" : "OFF"}`}
                        </span>
                        <button
                          type="button"
                          onClick={() =>
                            void downloadTeacherClNoticePdf(
                              schedule.penalty_summary!.billing_month
                            ).catch((err) =>
                              setBanner({
                                type: "err",
                                text:
                                  err instanceof Error
                                    ? err.message
                                    : "Failed to download CL notice PDF.",
                              })
                            )
                          }
                          className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border border-slate-200 bg-white hover:border-[#3B4FBF]/45 text-[11px] font-semibold text-[#010440]"
                        >
                          <Download className="w-3 h-3 text-[#3B4FBF]" />
                          CL Notice PDF
                        </button>
                      </div>
                    </div>
                    {schedule.penalty_summary.monthly_ledger?.ca_remarks && (
                      <div className="px-2.5 py-1.5 rounded-lg bg-[#F6F8FA] border border-slate-200 text-[11px] text-slate-700">
                        <strong className="text-[#010440]">CA Remark:</strong>{" "}
                        {schedule.penalty_summary.monthly_ledger.ca_remarks}
                      </div>
                    )}
                    <div className="grid grid-cols-2 sm:grid-cols-5 gap-2 tabular-nums">
                      <div className="p-2 rounded-lg bg-[#F6F8FA] border border-slate-200">
                        <div className="text-[10px] font-bold uppercase text-[#4B71BF]">Opening Carry</div>
                        <div className="tabular-nums font-bold text-sm text-[#010440]">
                          {schedule.penalty_summary.opening_carry_forward_points} pts
                        </div>
                      </div>
                      <div className="p-2 rounded-lg bg-[#F6F8FA] border border-slate-200">
                        <div className="text-[10px] font-bold uppercase text-[#4B71BF]">This Month</div>
                        <div className="tabular-nums font-bold text-sm text-[#010440]">
                          {schedule.penalty_summary.month_fault_points} pts
                        </div>
                      </div>
                      <div className="p-2 rounded-lg bg-[#F6F8FA] border border-slate-200">
                        <div className="text-[10px] font-bold uppercase text-[#4B71BF]">Gross Total</div>
                        <div className="tabular-nums font-bold text-sm text-[#010440]">
                          {schedule.penalty_summary.gross_points} pts
                        </div>
                      </div>
                      <div
                        className={`p-2 rounded-lg border ${
                          schedule.penalty_summary.projected_cl_deduction > 0
                            ? "bg-rose-50 border-rose-200"
                            : "bg-[#99A637]/10 border-[#99A637]/40"
                        }`}
                      >
                        <div className="text-[10px] font-bold uppercase text-[#4B71BF]">Projected CL</div>
                        <div className="tabular-nums font-bold text-sm text-[#010440]">
                          {schedule.penalty_summary.projected_cl_deduction} CL
                        </div>
                      </div>
                      <div className="p-2 rounded-lg bg-[#F6F8FA] border border-slate-200">
                        <div className="text-[10px] font-bold uppercase text-[#4B71BF]">Carry Forward</div>
                        <div className="tabular-nums font-bold text-sm text-[#010440]">
                          {schedule.penalty_summary.projected_carry_forward_points} pts
                        </div>
                      </div>
                    </div>
                    {schedule.penalty_summary.entries.length > 0 && (
                      <div className="divide-y divide-slate-100 border-t border-slate-200/70 pt-1 max-h-60 overflow-y-auto ocs-scroll">
                        {schedule.penalty_summary.entries.map((pe) => (
                          <div
                            key={pe.id}
                            className="py-1.5 flex flex-wrap items-center justify-between gap-2 text-[11px]"
                          >
                            <div className="min-w-0">
                              <span className="tabular-nums text-slate-600 mr-1.5">{pe.entry_date}</span>
                              <span className="font-semibold text-[#010440]">{pe.rule_name}</span>
                              {pe.reason && <span className="text-slate-600 ml-1">— {pe.reason}</span>}
                            </div>
                            <span
                              className={`px-1.5 py-0.5 rounded tabular-nums font-bold border ${
                                pe.status === "WAIVED"
                                  ? "bg-slate-100 border-slate-200 text-slate-600 line-through"
                                  : "bg-rose-50 border-rose-200 text-rose-800"
                              }`}
                            >
                              {pe.status === "WAIVED" ? "WAIVED" : `+${pe.total_points} pts`}
                            </span>
                          </div>
                        ))}
                      </div>
                    )}
                  </div>
                )}

                {(schedule.is_teacher_owner || canPreviewFaculty) && (
                  <div className="card-clean rounded-xl p-3 bg-white flex flex-wrap items-center justify-between gap-2 text-xs">
                    <div className="flex items-center gap-2">
                      <BookOpenCheck className="w-4 h-4 text-[#3B4FBF] shrink-0" />
                      <div>
                        <div className="font-bold text-[#010440]">My Lecture Plan &amp; Topic-Wise EOD</div>
                        <div className="text-[11px] text-slate-600">
                          Fill daily completed topics with % progress in EOD or view your full lecture syllabus plan.
                        </div>
                      </div>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                      <button
                        type="button"
                        onClick={() => setTab("eod")}
                        className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border-0 bg-[#99A637] hover:bg-[#88942e] text-[#010440] text-xs font-bold whitespace-nowrap btn-tactile"
                      >
                        <ClipboardCheck className="w-3.5 h-3.5" />
                        Fill Topic EOD ({eodDoneCount}/{reportableTasks.length})
                      </button>
                      <button
                        type="button"
                        onClick={() => {
                          navigateClientHref("/my-plan", router);
                        }}
                        className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold whitespace-nowrap btn-tactile"
                      >
                        Open My Plan
                      </button>
                    </div>
                  </div>
                )}

                <div className="card-clean rounded-xl px-3.5 py-2.5 bg-white space-y-1.5 text-xs">
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="inline-flex items-center gap-1.5 font-semibold text-[#010440]">
                      <span>
                        Daily Timetable
                        {schedule.schedule_day_num ? ` · Day ${schedule.schedule_day_num}` : ""}
                      </span>
                      <InfoHint text="Submit EOD Topic or Resolution after each slot's end time. Day codes: 1=Mon to 7=Sun." />
                      <span className="tabular-nums text-[11px] text-slate-600 font-normal">
                        · {schedule.tasks.length} slots
                      </span>
                    </div>
                    {schedule.faculty && !schedule.future_locked && (
                      <div className="no-print flex items-center gap-1.5">
                        <button
                          type="button"
                          onClick={() => void handlePdfDownload("timetable_daily")}
                          title="Download 1-page printable rectangular Daily Timetable PDF"
                          className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border-0 bg-[#99A637] hover:bg-[#88942e] text-[#010440] text-[11px] font-bold whitespace-nowrap btn-tactile"
                        >
                          <Download className="w-3 h-3" />
                          Day PDF
                        </button>
                        <button
                          type="button"
                          onClick={() => void handlePdfDownload("full")}
                          title="Download Complete DPR, Notices & Resolution Audit PDF"
                          className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border border-slate-200 bg-white hover:border-[#3B4FBF]/45 text-[#010440] text-[11px] font-semibold whitespace-nowrap btn-tactile"
                        >
                          <Download className="w-3 h-3 text-[#3B4FBF]" />
                          Full PDF
                        </button>
                      </div>
                    )}
                  </div>
                  <div className="text-[11px] text-slate-700 bg-[#F6F8FA] border border-slate-200/80 rounded-lg px-2.5 py-1.5">
                    <strong className="text-[#010440]">Teacher Note:</strong>{" "}
                    {schedule.teacher_note ||
                      "Schedule mein kuch badlaav (changes) ho sakte hain. Next day ka published plan final hota hai."}
                  </div>
                </div>

                {/* Mobile App Timeline Feed (Zero horizontal scroll needed on mobile phones) */}
                <div className="md:hidden space-y-2.5">
                  {schedule.tasks.map((t) => {
                    const clash = t.has_fac_clash || t.has_room_clash || Boolean(t.has_batch_clash);
                    const latestObj = t.objections?.[0];
                    const isBreak = t.task_type === "LUNCH_BREAK" || t.task_type === "ROOM_BREAK";
                    const slotAllowRes =
                      schedule.is_teacher_owner &&
                      Boolean(t.can_raise_resolution ?? canRaiseResolution);
                    const floorOk = t.monitoring_log?.status === "HELD";
                    const floorIssue =
                      t.monitoring_log &&
                      ["NAHI_HUA", "CANCELLED"].includes(t.monitoring_log.status);
                    const isLiveSlot =
                      isViewingToday && nowHhmm >= t.start_time && nowHhmm <= t.end_time && !isBreak;

                    return (
                      <div
                        key={t.id}
                        className={`card-clean rounded-xl p-3.5 bg-white space-y-2.5 ${
                          isLiveSlot ? "border-[#3B4FBF] bg-[#EEF2FF]/35" : clash ? "border-rose-300 bg-rose-50/30" : ""
                        }`}
                      >
                        <div className="flex items-center justify-between gap-2">
                          <div className="inline-flex flex-wrap items-center gap-1.5 tabular-nums text-xs font-bold text-[#3B4FBF]">
                            <Clock className="w-3.5 h-3.5 shrink-0" />
                            <span>
                              {t.start_time}–{t.end_time}
                            </span>
                            <span className="text-[10px] font-normal text-slate-600">
                              ({t.duration_minutes}m)
                            </span>
                            {!isBreak && t.day_code_1_7 && (
                              <span
                                title="Days (1=Mon to 7=Sun)"
                                className="px-1.5 py-0.5 rounded-md bg-[#3B4FBF]/10 text-[#3B4FBF] text-[10px] font-bold tabular-nums"
                              >
                                Day {t.day_code_1_7}
                              </span>
                            )}
                            {t.weekly_frequency?.badge_label && (
                              <span
                                title={`Week ${t.weekly_frequency.week_start} to ${t.weekly_frequency.week_end}: ${t.weekly_frequency.dates.join(", ")}`}
                                className="px-1.5 py-0.5 rounded-md bg-[#3B4FBF]/[0.08] text-[#3B4FBF] text-[10px] font-medium"
                              >
                                {t.weekly_frequency.badge_label}
                              </span>
                            )}
                          </div>
                          <div className="flex items-center gap-1">
                            {isLiveSlot && (
                              <span className="px-1.5 py-0.5 rounded bg-[#99A637] text-[#010440] text-[10px] font-semibold">
                                Live
                              </span>
                            )}
                            <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-lg bg-[#F6F8FA] border border-slate-200 text-[10px] font-semibold text-[#010440]">
                              <MapPin className="w-2.5 h-2.5 text-[#4B71BF] shrink-0" />
                              {t.campus_code}
                              {t.room_no ? ` · ${t.room_no}` : ""}
                            </span>
                          </div>
                        </div>

                        <div className="cell-2line text-xs text-[#010440] flex flex-wrap items-center gap-1.5">
                          <span
                            className="inline-flex px-1.5 py-0.5 rounded-lg border text-[10px] font-bold text-[#010440]"
                            style={{
                              backgroundColor: resolveTaskColorTokens(t.task_type, t.task_color).badgeBg,
                              borderColor: resolveTaskColorTokens(t.task_type, t.task_color).badgeBorder,
                            }}
                          >
                            {t.task_label || t.task_type}
                          </span>
                          {t.is_substitute_duty && (
                            <span className="inline-flex items-center gap-1 px-1.5 py-0.5 rounded-lg bg-[#99A637]/25 border border-[#99A637] text-[10px] font-bold text-[#010440]">
                              <UserCheck className="w-3 h-3" />
                              Covering for {t.covering_for_code || t.covering_for_name || "Colleague"}
                              {t.faculty_on_leave ? ` (On Leave${t.leave_type ? `: ${t.leave_type}` : ""})` : ""}
                            </span>
                          )}
                          {t.has_mid_lecture_shift && t.shift_segments && t.shift_segments.length > 0 && (
                            <span className="inline-flex items-center gap-1 px-1.5 py-0.5 rounded-lg bg-indigo-50 border border-[#3B4FBF]/40 text-[10px] font-bold text-[#3B4FBF] tabular-nums">
                              Shifted:{" "}
                              {t.shift_segments
                                .map((sg) => `${sg.assigned_faculty_code || "SS"} ${sg.start_time}–${sg.end_time} (${sg.duration_minutes}m)`)
                                .join(" → ")}
                            </span>
                          )}
                          {t.batch_display || t.short_class_label ? (
                            <span className="text-slate-700">
                              {t.batch_display || t.short_class_label}
                            </span>
                          ) : null}
                          {t.admin_change_note && (
                            <span className="inline-flex items-center px-1.5 py-0.5 rounded-lg bg-amber-50 border border-amber-300 text-[10px] font-semibold text-amber-900">
                              {t.admin_change_note}
                            </span>
                          )}
                        </div>

                        <div className="flex flex-wrap items-center gap-1.5 text-[10px]">
                          {t.monitoring_log ? (
                            <span
                              className={`px-2 py-0.5 rounded-lg border font-semibold ${
                                floorOk
                                  ? "bg-[#99A637]/15 border-[#99A637]/50 text-[#010440]"
                                  : floorIssue
                                  ? "bg-rose-50 border-rose-200 text-rose-800"
                                  : "bg-amber-50 border-amber-200 text-amber-900"
                              }`}
                            >
                              {t.monitoring_log.status === "NAHI_HUA"
                                ? `Not Attended (${t.monitoring_log.credit_minutes}m)`
                                : t.monitoring_log.status === "CHHUTTI"
                                ? `On Leave (${t.monitoring_log.credit_minutes}m)`
                                : `${t.monitoring_log.status} · ${t.monitoring_log.actual_in_time || "—"} (${t.monitoring_log.credit_minutes}m)`}
                            </span>
                          ) : !isBreak ? (
                            <span className="px-2 py-0.5 rounded-lg bg-amber-50 border border-amber-200 font-semibold text-amber-900">
                              Pending Floor Log
                            </span>
                          ) : null}

                          {!isBreak &&
                            (t.eod_teaching_log ? (
                              <span
                                className={`px-2 py-0.5 rounded-lg border font-bold ${
                                  getEodMeta(t.eod_teaching_log.eod_status).badgeClass
                                }`}
                              >
                                EOD: {getEodMeta(t.eod_teaching_log.eod_status).label}
                              </span>
                            ) : (
                              <span className="px-2 py-0.5 rounded-lg bg-slate-100 border border-slate-200 font-semibold text-slate-700">
                                Pending EOD
                              </span>
                            ))}

                          {latestObj && (
                            <span className="px-2 py-0.5 rounded-lg bg-indigo-50 border border-indigo-200 font-bold text-[#3B4FBF]">
                              {latestObj.status === "PENDING_AH"
                                ? "Res Pending"
                                : latestObj.status === "CCTV_VERIFIED_APPROVED"
                                ? "Res Approved"
                                : "Res Rejected"}
                            </span>
                          )}
                          {!isBreak && t.dsp_progress ? (
                            <button
                              type="button"
                              disabled={!canEditEod}
                              onClick={() => openEodDrawer(t)}
                              className={`px-2 py-0.5 rounded-lg border font-semibold text-left ${
                                t.dsp_progress.adherence_status === "BEHIND"
                                  ? "bg-rose-50 border-rose-200 text-rose-800"
                                  : t.dsp_progress.adherence_status === "SLIGHT_LAG"
                                  ? "bg-amber-50 border-amber-200 text-amber-900"
                                  : "bg-[#EEF2FF] border-[#3B4FBF]/30 text-[#010440]"
                              }`}
                            >
                              DSP L{t.dsp_progress.target_lecture_no} · Done L
                              {t.dsp_progress.completed_lecture_no}/{t.dsp_progress.total_lectures}
                              {t.dsp_progress.leaves_shifted_days > 0
                                ? ` (+${t.dsp_progress.leaves_shifted_days}d shift)`
                                : ""}
                              {(t.dsp_progress.selectable_lectures?.length || 0) > 0 && canEditEod
                                ? " · Select Topic →"
                                : ""}
                            </button>
                          ) : (
                            !isBreak &&
                            (schedule.teacher_dsp_plans?.length || 0) > 0 && (
                              <span className="px-2 py-0.5 rounded-lg border border-slate-200 bg-[#F6F8FA] text-[10px] text-slate-700">
                                No DSP for {t.batch_display || "blank batch"}
                              </span>
                            )
                          )}
                        </div>

                        {!isBreak && (
                          <div className="pt-2 border-t border-slate-200/60 flex items-center gap-2">
                            {canEditEod ? (
                              <button
                                type="button"
                                onClick={() => openEodDrawer(t)}
                                className="flex-1 inline-flex items-center justify-center gap-1.5 px-2.5 py-1.5 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold whitespace-nowrap btn-tactile"
                              >
                                <BookOpenCheck className="w-3.5 h-3.5 shrink-0" />
                                {t.eod_teaching_log ? "Edit EOD" : "Log EOD"}
                              </button>
                            ) : (
                              <span className="flex-1 inline-flex items-center justify-center gap-1 px-2.5 py-1.5 rounded-lg border border-slate-200 bg-[#F6F8FA] text-[11px] font-semibold text-slate-600">
                                <Lock className="w-3 h-3" /> EOD Locked
                              </span>
                            )}
                            <button
                              type="button"
                              disabled={!slotAllowRes}
                              title={t.resolution_block_reason || "Request correction"}
                              onClick={() => openResolutionModal(t)}
                              className="flex-1 inline-flex items-center justify-center gap-1.5 px-2.5 py-1.5 rounded-lg border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-[#010440] text-xs font-semibold whitespace-nowrap btn-tactile disabled:opacity-50 disabled:cursor-not-allowed"
                            >
                              <Flag className="w-3 h-3 text-[#3B4FBF] shrink-0" />
                              {slotAllowRes
                                ? "Resolve"
                                : t.resolution_block_reason?.startsWith("Wait")
                                ? t.resolution_block_reason
                                : win?.is_finalized
                                ? "Finalized"
                                : "Locked"}
                            </button>
                          </div>
                        )}
                      </div>
                    );
                  })}
                </div>

                {/* Desktop Tabular Schedule View */}
                <div className="hidden md:block card-clean rounded-xl overflow-hidden bg-white">
                  <div className="overflow-x-auto ocs-scroll">
                    <table className="w-full text-xs text-left tabular-nums">
                    <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                      <tr>
                        <th scope="col" className="px-2.5 py-2 whitespace-nowrap">Time</th>
                        <th scope="col" className="px-2.5 py-2">Location</th>
                        <th scope="col" className="px-2.5 py-2">Task &amp; Batch</th>
                        <th scope="col" className="px-2.5 py-2 text-center whitespace-nowrap">Day (1–7)</th>
                        <th scope="col" className="px-2.5 py-2">Floor Status</th>
                        <th scope="col" className="px-2.5 py-2">EOD Summary</th>
                        <th scope="col" className="px-2.5 py-2">Resolution</th>
                        <th scope="col" className="px-2.5 py-2 text-right whitespace-nowrap">Actions</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-[#CCD3D9]/60">
                      {schedule.tasks.map((t) => {
                        const clash = t.has_fac_clash || t.has_room_clash || Boolean(t.has_batch_clash);
                        const latestObj = t.objections?.[0];
                        const isBreak = t.task_type === "LUNCH_BREAK" || t.task_type === "ROOM_BREAK";
                        const slotAllowRes =
                          schedule.is_teacher_owner &&
                          Boolean(t.can_raise_resolution ?? canRaiseResolution);
                        const floorOk = t.monitoring_log?.status === "HELD";
                        const floorIssue =
                          t.monitoring_log &&
                          ["NAHI_HUA", "CANCELLED"].includes(t.monitoring_log.status);

                        return (
                          <tr
                            key={t.id}
                            className={`hover:bg-[#F6F8FA] ${clash ? "bg-rose-50/40" : ""}`}
                          >
                            <td className="px-3 py-2 whitespace-nowrap">
                              <div className="flex items-center gap-1">
                                <span className="inline-flex items-center gap-1 tabular-nums font-bold text-[#3B4FBF]">
                                  <Clock className="w-3 h-3 shrink-0" />
                                  {t.start_time}–{t.end_time}
                                </span>
                                <span className="text-[10px] text-slate-600">
                                  ({t.duration_minutes}m)
                                </span>
                              </div>
                              {t.weekly_frequency?.badge_label && (
                                <div
                                  title={`Week ${t.weekly_frequency.week_start} to ${t.weekly_frequency.week_end}: ${t.weekly_frequency.dates.join(", ")}`}
                                  className="mt-1 inline-flex items-center px-1.5 py-0.5 rounded-md bg-[#3B4FBF]/[0.08] text-[#3B4FBF] text-[10px] font-medium tabular-nums"
                                >
                                  {t.weekly_frequency.badge_label}
                                </div>
                              )}
                            </td>

                            <td className="px-3 py-2 whitespace-nowrap">
                              <span className="inline-flex items-center gap-1 font-medium text-[#010440]">
                                <MapPin className="w-3 h-3 text-[#4B71BF] shrink-0" />
                                {t.campus_code}
                                {t.room_no ? ` · ${t.room_no}` : ""}
                              </span>
                            </td>

                            <td className="px-3 py-2">
                              <div className="cell-2line max-w-[230px]">
                                <span
                                  className="inline-flex px-1.5 py-0.5 rounded-lg border text-[10px] font-semibold text-[#010440] mr-1"
                                  style={{
                                    backgroundColor: resolveTaskColorTokens(t.task_type, t.task_color).badgeBg,
                                    borderColor: resolveTaskColorTokens(t.task_type, t.task_color).badgeBorder,
                                  }}
                                >
                                  {t.task_label || t.task_type}
                                </span>
                                <span className="text-slate-700">
                                  {t.batch_display || t.short_class_label || "—"}
                                </span>
                                {t.admin_change_note && (
                                  <div className="mt-1 text-[10px] font-semibold text-amber-900 bg-amber-50 border border-amber-200 rounded px-1.5 py-0.5 inline-block max-w-[260px] truncate" title={t.admin_change_note}>
                                    {t.admin_change_note}
                                  </div>
                                )}
                                {t.is_substitute_duty && (
                                  <span className="ml-1 inline-flex items-center gap-0.5 px-1.5 py-0.2 rounded bg-[#99A637]/25 border border-[#99A637] text-[#010440] text-[10px] font-bold">
                                    <UserCheck className="w-2.5 h-2.5" />
                                    Covering {t.covering_for_code || t.covering_for_name || "Sub"}
                                    {t.faculty_on_leave ? " (Leave)" : ""}
                                  </span>
                                )}
                                {clash && (
                                  <span className="ml-1 inline-flex items-center gap-0.5 px-1.5 py-0.2 rounded bg-rose-50 border border-rose-200 text-rose-700 text-[10px] font-bold">
                                    <AlertTriangle className="w-2.5 h-2.5" /> Clash
                                  </span>
                                )}
                                {!isBreak && t.dsp_progress ? (
                                  <div className="mt-1 flex flex-wrap items-center gap-1.5">
                                    <span className="text-[10px] font-semibold text-[#3B4FBF] truncate">
                                      Target L{t.dsp_progress.target_lecture_no}:{" "}
                                      {t.dsp_progress.target_topic || "DSP"} (Done{" "}
                                      {t.dsp_progress.completed_lecture_no}/{t.dsp_progress.total_lectures})
                                    </span>
                                    {(t.dsp_progress.selectable_lectures?.length || 0) > 0 && canEditEod && (
                                      <button
                                        type="button"
                                        onClick={() => openEodDrawer(t)}
                                        className="px-1.5 py-0.5 rounded-lg bg-[#EEF2FF] hover:bg-[#3B4FBF] text-[#3B4FBF] hover:text-white border border-[#3B4FBF]/30 text-[10px] font-bold whitespace-nowrap btn-tactile"
                                      >
                                        Select Lecture / Topic
                                      </button>
                                    )}
                                  </div>
                                ) : (
                                  !isBreak &&
                                  (schedule.teacher_dsp_plans?.length || 0) > 0 && (
                                    <div className="mt-0.5 text-[10px] text-slate-600">
                                      No DSP plan for{" "}
                                      {t.batch_display || "unassigned batch"} (DSP active:{" "}
                                      {(schedule.teacher_dsp_plans || [])
                                        .map((p) => p.batch_display)
                                        .join(", ")}
                                      )
                                    </div>
                                  )
                                )}
                              </div>
                            </td>

                            <td className="px-2.5 py-2 text-center whitespace-nowrap">
                              {isBreak ? (
                                <span className="text-slate-500">—</span>
                              ) : (
                                <span
                                  title="1=Mon, 2=Tue, 3=Wed, 4=Thu, 5=Fri, 6=Sat, 7=Sun"
                                  className="inline-flex px-1.5 py-0.5 rounded-md bg-[#3B4FBF]/[0.08] text-[#3B4FBF] text-[11px] font-bold tabular-nums"
                                >
                                  {t.day_code_1_7 || t.weekly_frequency?.day_numbers_label || "—"}
                                </span>
                              )}
                            </td>

                            <td className="px-3 py-2 whitespace-nowrap">
                              {isBreak ? (
                                <span className="text-slate-500">Break Window</span>
                              ) : t.monitoring_log ? (
                                <span
                                  className={`inline-flex items-center gap-1 px-2 py-0.5 rounded-lg border text-[11px] font-semibold ${
                                    floorOk
                                      ? "bg-[#99A637]/15 border-[#99A637]/50 text-[#010440]"
                                      : floorIssue
                                      ? "bg-rose-50 border-rose-200 text-rose-800"
                                      : "bg-amber-50 border-amber-200 text-amber-900"
                                  }`}
                                >
                                  {t.monitoring_log.status === "NAHI_HUA"
                                    ? `Not Attended (${t.monitoring_log.credit_minutes}m)`
                                    : t.monitoring_log.status === "CHHUTTI"
                                    ? `On Leave (${t.monitoring_log.credit_minutes}m)`
                                    : `${t.monitoring_log.status} · ${t.monitoring_log.actual_in_time || "—"} (${t.monitoring_log.credit_minutes}m)`}
                                </span>
                              ) : (
                                <span className="px-2 py-0.5 rounded-lg bg-amber-50 border border-amber-200 text-[11px] font-semibold text-amber-900">
                                  Pending Floor Log
                                </span>
                              )}
                            </td>

                            <td className="px-3 py-2">
                              {isBreak ? (
                                <span className="text-slate-500">—</span>
                              ) : t.eod_teaching_log ? (
                                <div className="cell-2line max-w-[200px]">
                                  <span
                                    className={`inline-block px-1.5 py-0.2 rounded border text-[10px] font-semibold mr-1 ${
                                      getEodMeta(t.eod_teaching_log.eod_status).badgeClass
                                    }`}
                                  >
                                    {getEodMeta(t.eod_teaching_log.eod_status).label}
                                  </span>
                                  {t.eod_teaching_log.topic_name ||
                                    t.eod_teaching_log.test_name ||
                                    t.eod_teaching_log.remarks ||
                                    "Saved"}
                                </div>
                              ) : (
                                <span className="px-2 py-0.5 rounded-lg bg-amber-50 border border-amber-200 text-[10px] font-semibold text-amber-900 whitespace-nowrap">
                                  Pending EOD
                                </span>
                              )}
                            </td>

                            <td className="px-3 py-2">
                              {latestObj ? (
                                <div className="cell-2line max-w-[180px]">
                                  <span
                                    className={`inline-block px-1.5 py-0.2 rounded border text-[10px] font-semibold mr-1 ${
                                      latestObj.status === "CCTV_VERIFIED_APPROVED"
                                        ? "bg-[#99A637]/15 border-[#99A637]/50 text-[#010440]"
                                        : latestObj.status === "CCTV_VERIFIED_REJECTED"
                                        ? "bg-rose-50 border-rose-200 text-rose-800"
                                        : "bg-amber-50 border-amber-200 text-amber-900"
                                    }`}
                                  >
                                    {latestObj.status === "PENDING_AH"
                                      ? "Pending"
                                      : latestObj.status === "CCTV_VERIFIED_APPROVED"
                                      ? "Approved"
                                      : "Rejected"}
                                  </span>
                                  {latestObj.reason_text}
                                </div>
                              ) : (
                                <span className="text-slate-500">—</span>
                              )}
                            </td>

                            <td className="px-3 py-2 whitespace-nowrap text-right">
                              <div className="inline-flex items-center justify-end gap-1.5">
                                {!isBreak && (
                                  <button
                                    type="button"
                                    disabled={!slotAllowRes}
                                    title={t.resolution_block_reason || "Request correction"}
                                    onClick={() => openResolutionModal(t)}
                                    className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-[#010440] text-[11px] font-semibold whitespace-nowrap btn-tactile disabled:opacity-50 disabled:cursor-not-allowed"
                                  >
                                    <Flag className="w-3 h-3 text-[#3B4FBF]" />
                                    {slotAllowRes
                                      ? "Resolve"
                                      : t.resolution_block_reason?.startsWith("Wait")
                                      ? t.resolution_block_reason
                                      : win?.is_finalized
                                      ? "Finalized"
                                      : "Locked"}
                                  </button>
                                )}

                                {!isBreak &&
                                  (canEditEod ? (
                                    <button
                                      type="button"
                                      onClick={() => openEodDrawer(t)}
                                      className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-[11px] font-semibold whitespace-nowrap btn-tactile"
                                    >
                                      <BookOpenCheck className="w-3 h-3" />
                                      {t.eod_teaching_log ? "Edit EOD" : "Log EOD"}
                                    </button>
                                  ) : (
                                    <span className="inline-flex items-center gap-1 px-2 py-1 rounded-lg border border-slate-200 bg-[#F6F8FA] text-[10px] font-semibold text-slate-600">
                                      <Lock className="w-2.5 h-2.5" /> Locked
                                    </span>
                                  ))}
                              </div>
                            </td>
                          </tr>
                        );
                      })}
                    </tbody>
                  </table>
                </div>
              </div>
              </>
            )}
          </>
        )}

        {/* TAB 2: TIME TABLE CUM DPR — EXACT OFFICIAL DPR EXCEL SHEET FORMAT */}
        {tab === "eod" && (
          <form onSubmit={submitDailyEodReport} className="space-y-4">
            {/* Official Excel DPR Sheet Header Strip (Faculty Code | Dept | Name | Status=Present | Date) */}
            <div className="card-clean rounded-xl overflow-hidden bg-white">
              <div className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] px-4 py-3 flex flex-wrap items-center justify-between gap-2">
                <div>
                  <h3 className="text-sm font-semibold inline-flex items-center gap-1.5">
                    Daily Record (EOD)
                    <InfoHint
                      title="Daily Record"
                      text="Schedule details are pre-filled. Fill only Status @ EOD and topic details."
                    />
                  </h3>
                </div>
                <div className="flex items-center gap-1.5">
                  <span className="px-2.5 py-1 rounded-lg bg-[#99A637] text-[#010440] text-[11px] font-bold whitespace-nowrap">
                    Status = Present
                  </span>
                </div>
              </div>

              <div className="p-3.5 sm:p-4 grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3 text-xs bg-[#F6F8FA] border-b border-slate-200">
                <div>
                  <div className="text-[10px] uppercase text-slate-600 font-bold">Faculty Code</div>
                  <div className="tabular-nums font-bold text-[#3B4FBF]">
                    {schedule?.faculty?.faculty_code || "—"}
                  </div>
                </div>
                <div className="sm:col-span-2 lg:col-span-2 min-w-0">
                  <div className="text-[10px] uppercase text-slate-600 font-bold">Faculty &amp; Department</div>
                  <div className="font-semibold text-[#010440] truncate">
                    {schedule?.faculty?.name || user.name} · Department of{" "}
                    {schedule?.faculty?.department || schedule?.faculty?.subject || "Academic"}
                  </div>
                </div>
                <div>
                  <div className="text-[10px] uppercase text-slate-600 font-bold">Home Wing</div>
                  <div className="font-semibold text-[#010440]">
                    {schedule?.faculty?.home_campus?.code || "PCP"}
                  </div>
                </div>
                <div>
                  <div className="text-[10px] uppercase text-slate-600 font-bold">Date &amp; Day</div>
                  <div className="tabular-nums font-bold text-[#010440] truncate">
                    {date} ({schedule?.window?.day_name || "Day"})
                  </div>
                </div>
                <div>
                  <div className="text-[10px] uppercase text-slate-600 font-bold">Edit Window</div>
                  <div
                    className={`font-bold ${
                      isLateEodWindow
                        ? "text-amber-800"
                        : canEditEod
                          ? "text-[#010440]"
                          : "text-slate-700"
                    }`}
                  >
                    {isLateEodWindow
                      ? `Late (+${lateEodMinutes}m) · Allowed`
                      : canEditEod
                        ? `Open Till ${eodWindow?.eod_deadline_label || "11:59 PM"}`
                        : isHolidayPaused
                          ? "Paused (Holiday)"
                          : date > todayIst
                            ? "Future Date"
                            : "Read-Only"}
                  </div>
                </div>
              </div>

              <div className="px-4 py-2.5 flex flex-wrap items-center justify-between gap-2 text-xs border-b border-slate-200/60">
                <div className="flex flex-wrap items-center gap-1.5">
                  <span className="px-2 py-0.5 rounded-lg border border-[#010440]/20 bg-[#F6F8FA] text-[#010440] text-[11px] font-bold tabular-nums whitespace-nowrap shrink-0">
                    Saved EOD: {eodDoneCount}/{reportableTasks.length}
                  </span>
                  {EOD_STATUS_OPTIONS.map((opt) => {
                    const count = reportableTasks.filter(
                      (t) => eodDrafts[t.id]?.eod_status === opt.value
                    ).length;
                    return (
                      <span
                        key={opt.value}
                        className={`px-2 py-0.5 rounded-lg border text-[11px] font-bold tabular-nums whitespace-nowrap shrink-0 ${opt.badgeClass}`}
                      >
                        {opt.label}: {count}
                      </span>
                    );
                  })}
                </div>
                <div className="flex items-center gap-2">
                  {canEditEod && reportableTasks.length > 0 && (
                    <button
                      type="button"
                      onClick={() => {
                        setEodDrafts((prev) => {
                          const updated = { ...prev };
                          for (const t of reportableTasks) {
                            const base = updated[t.id] || makeDefaultDraft(t);
                            const selectable = t.dsp_progress?.selectable_lectures || [];
                            const nextDsp = applyEodStatusChange(selectable, base, "COMPLETED");
                            updated[t.id] = { ...base, ...nextDsp, eod_status: "COMPLETED" };
                          }
                          return updated;
                        });
                      }}
                      className="px-2.5 py-1 rounded-lg border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-[#010440] text-[11px] font-semibold whitespace-nowrap shrink-0 btn-tactile"
                    >
                      Mark All Completed
                    </button>
                  )}
                  {isLateEodWindow && canEditEod && (
                    <span className="inline-flex items-center gap-1 text-[11px] font-bold text-amber-800 bg-amber-50 border border-amber-300 px-2 py-0.5 rounded-lg whitespace-nowrap">
                      Past {eodWindow?.eod_deadline_label || "deadline"} (+{lateEodMinutes}m) — Marked Late &amp; DPR_PENDING
                    </span>
                  )}
                  {!canEditEod && (
                    <span className="inline-flex items-center gap-1 text-[11px] font-bold text-slate-700 whitespace-nowrap">
                      <Lock className="w-3.5 h-3.5 shrink-0" />
                      {isHolidayPaused
                        ? "Paused for holiday."
                        : date > todayIst
                          ? `Opens on ${date}.`
                          : "Read-only view."}
                    </span>
                  )}
                </div>
              </div>
            </div>

            {busy && !schedule ? (
              <LoadingState label="Loading Time Table cum DPR sheet..." compact />
            ) : reportableTasks.length === 0 ? (
              <div className="card-clean rounded-xl p-8 text-center text-sm text-slate-600">
                No classes or duties assigned on {date}. Choose a scheduled date to fill the evening DPR.
              </div>
            ) : (
              <>
                {/* Unified Full-Width Topic-First EOD Sheet Cards (Desktop & Mobile — Zero Horizontal Cramping) */}
                <div className="space-y-3.5">
                  {reportableTasks.map((t) => {
                    const draft = eodDrafts[t.id] || makeDefaultDraft(t);
                    const taskShort =
                      t.task_label ||
                      (t.task_type === "OFFLINE_CLASS"
                        ? "Class"
                        : t.task_type === "DOUBT_CLEARING"
                        ? "DC"
                        : t.task_type === "VIDEO_RECORDING"
                        ? "Recording"
                        : t.task_type);
                    const dayLabel = schedule?.window?.day_name || "—";
                    const isSingleLine = isSingleLineEodTask(t.task_type);
                    const hasSelectableDsp =
                      !isSingleLine && (t.dsp_progress?.selectable_lectures?.length || 0) > 0;
                    const isDspActive = hasSelectableDsp && draft.dsp_lecture_ids.length > 0;
                    const isBlankFill =
                      !t.eod_teaching_log &&
                      !draft.topic_name.trim() &&
                      draft.covered_topic_paths.length === 0 &&
                      Object.keys(draft.topic_progress || {}).length === 0 &&
                      Number(draft.progress_pct_delta || 0) === 0;

                    return (
                      <div
                        key={t.id}
                        className={`card-clean rounded-xl overflow-hidden border transition-colors ${
                          canEditEod && isBlankFill
                            ? "border-amber-300 bg-white"
                            : "border-slate-200 bg-white"
                        }`}
                      >
                        {/* Top Class Header Band */}
                        <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 flex flex-wrap items-center justify-between gap-2.5">
                          <div className="flex flex-wrap items-center gap-1.5 min-w-0 text-xs">
                            <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-lg bg-[#010440] text-white font-semibold tabular-nums">
                              <Clock className="w-3 h-3 shrink-0" />
                              {t.start_time}–{t.end_time}
                            </span>
                            <span className="px-2 py-0.5 rounded-lg bg-[#3B4FBF]/10 border border-[#3B4FBF]/25 font-bold text-[#3B4FBF]">
                              {taskShort}
                            </span>
                            <span className="px-2 py-0.5 rounded-lg bg-white border border-slate-200 font-semibold text-[#010440] tabular-nums">
                              {t.campus_code || "—"}
                              {t.room_no ? ` · ${t.room_no}` : ""}
                            </span>
                            <span className="text-slate-600 hidden sm:inline">({dayLabel})</span>
                            <span className="font-bold text-[#010440] truncate max-w-[280px]">
                              {t.batch_display || t.short_class_label || t.subject || "—"}
                            </span>
                            {t.is_substitute_duty && (
                              <span className="px-1.5 py-0.5 rounded bg-[#99A637]/25 border border-[#99A637] text-[10px] font-bold text-[#010440]">
                                Sub for {t.covering_for_code || t.covering_for_name || "Colleague"}
                                {t.faculty_on_leave ? " (Leave)" : ""}
                              </span>
                            )}
                            {t.has_mid_lecture_shift && t.shift_segments && t.shift_segments.length > 0 && (
                              <span className="px-1.5 py-0.5 rounded bg-indigo-50 border border-[#3B4FBF]/40 text-[10px] font-bold text-[#3B4FBF] tabular-nums">
                                Shifted:{" "}
                                {t.shift_segments
                                  .map((sg) => `${sg.assigned_faculty_code || "SS"} ${sg.start_time}–${sg.end_time} (${sg.duration_minutes}m)`)
                                  .join(" → ")}
                              </span>
                            )}
                          </div>

                          {/* Status @ EOD Pill Switcher synced cleanly with DSP */}
                          <div className="flex flex-wrap items-center gap-1 shrink-0">
                            {EOD_STATUS_OPTIONS.map((opt) => {
                              const active = draft.eod_status === opt.value;
                              return (
                                <button
                                  key={opt.value}
                                  type="button"
                                  disabled={!canEditEod}
                                  onClick={() => handleDraftStatusChange(t, opt.value)}
                                  className={`px-2.5 py-1 rounded-lg border text-[11px] font-bold whitespace-nowrap transition-colors disabled:opacity-60 disabled:cursor-not-allowed ${
                                    active
                                      ? opt.activeClass
                                      : "bg-white border-slate-200 text-[#010440] hover:border-[#3B4FBF]"
                                  }`}
                                >
                                  {opt.label}
                                </button>
                              );
                            })}
                          </div>
                        </div>

                        {/* Spacious Full-Width Topic & Progress Body */}
                        <div className="p-3.5 sm:p-4 space-y-3">
                          {isSingleLine ? (
                            <input
                              type="text"
                              disabled={!canEditEod}
                              value={draft.topic_name}
                              onChange={(ev) =>
                                updateDraftField(t.id, "topic_name", ev.target.value)
                              }
                              placeholder={
                                t.task_type === "DOUBT_CLEARING"
                                  ? "Doubt clearing work summary (1 line)..."
                                  : "SMDP work summary (1 line)..."
                              }
                              className="w-full px-2.5 py-1.5 text-xs border border-slate-300 focus:border-[#3B4FBF] rounded-lg bg-white disabled:bg-slate-100 disabled:text-slate-600"
                            />
                          ) : (
                            <>
                              {renderDailyDspPicker(t, draft)}

                              {t.dsp_progress && (t.dsp_progress.selectable_lectures?.length || 0) === 0 && (
                                <div className="px-2.5 py-1.5 rounded-lg bg-[#EEF2FF]/70 border border-[#3B4FBF]/25 text-[11px] font-semibold text-[#010440] flex flex-wrap items-center justify-between gap-2">
                                  <span>
                                    DSP Target L{t.dsp_progress.target_lecture_no}:{" "}
                                    {t.dsp_progress.target_topic || "Planned Lecture"}
                                  </span>
                                  <span className="tabular-nums text-[#3B4FBF]">
                                    Done L{t.dsp_progress.completed_lecture_no}/{t.dsp_progress.total_lectures}
                                  </span>
                                </div>
                              )}

                              {isDspActive ? (
                                <input
                                  type="text"
                                  disabled={!canEditEod}
                                  value={draft.remarks}
                                  onChange={(ev) =>
                                    updateDraftField(t.id, "remarks", ev.target.value)
                                  }
                                  placeholder="Remark / note (optional)"
                                  className="w-full px-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white disabled:bg-slate-100 disabled:text-slate-600"
                                />
                              ) : (
                                <div className="space-y-2">
                                  <div className="grid grid-cols-1 sm:grid-cols-12 gap-2">
                                    <div className="sm:col-span-9">
                                      <label className="block text-[10px] font-bold uppercase text-slate-600 mb-0.5">
                                        Topic / Syllabus Work Covered
                                      </label>
                                      <input
                                        type="text"
                                        disabled={!canEditEod}
                                        value={draft.topic_name}
                                        onChange={(ev) =>
                                          updateDraftField(t.id, "topic_name", ev.target.value)
                                        }
                                        placeholder="Topic taught or duty work covered today..."
                                        className="w-full px-2.5 py-1.5 text-xs border border-slate-300 focus:border-[#3B4FBF] rounded-lg bg-white disabled:bg-slate-100 disabled:text-slate-600"
                                      />
                                    </div>
                                    <div className="sm:col-span-3">
                                      <label className="block text-[10px] font-bold uppercase text-slate-600 mb-0.5">
                                        Lecture No.
                                      </label>
                                      <input
                                        type="text"
                                        disabled={!canEditEod}
                                        value={draft.lecture_no}
                                        onChange={(ev) =>
                                          updateDraftField(t.id, "lecture_no", ev.target.value)
                                        }
                                        placeholder="e.g. L1"
                                        className="w-full px-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white disabled:bg-slate-100 disabled:text-slate-600"
                                      />
                                    </div>
                                  </div>
                                  <div className="grid grid-cols-1 sm:grid-cols-12 gap-2">
                                    <input
                                      type="text"
                                      disabled={!canEditEod}
                                      value={draft.test_name}
                                      onChange={(ev) =>
                                        updateDraftField(t.id, "test_name", ev.target.value)
                                      }
                                      placeholder="Test Name (optional)"
                                      className="sm:col-span-5 px-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white disabled:bg-slate-100 disabled:text-slate-600"
                                    />
                                    <input
                                      type="text"
                                      disabled={!canEditEod}
                                      value={draft.remarks}
                                      onChange={(ev) =>
                                        updateDraftField(t.id, "remarks", ev.target.value)
                                      }
                                      placeholder="Class remark / pending note (optional)"
                                      className="sm:col-span-7 px-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white disabled:bg-slate-100 disabled:text-slate-600"
                                    />
                                  </div>
                                </div>
                              )}
                            </>
                          )}
                        </div>
                      </div>
                    );
                  })}
                </div>

                {/* Official DPR Footer Sign-Off (Remarks by Faculty | Sign. | Date) */}
                <div className="card-clean rounded-xl p-4 bg-white space-y-3">
                  <div>
                    <label className="block text-xs font-bold text-[#010440] mb-1">
                      Remarks by Faculty (End of Day Summary)
                    </label>
                    <textarea
                      rows={2}
                      disabled={!canEditEod}
                      value={remarksByFaculty}
                      onChange={(e) => setRemarksByFaculty(e.target.value)}
                      placeholder="Summarize what was completed today, any pending lectures/DCs, or syllabus adjustments..."
                      className="w-full px-3 py-2 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white disabled:bg-slate-100 disabled:text-slate-600"
                    />
                  </div>

                  <div className="grid sm:grid-cols-3 gap-3 items-end">
                    <div>
                      <label className="block text-xs font-bold text-[#010440] mb-1">
                        Sign. (Faculty Name / Code)
                      </label>
                      <input
                        type="text"
                        disabled={!canEditEod}
                        value={facultySignature}
                        onChange={(e) => setFacultySignature(e.target.value)}
                        placeholder={schedule?.faculty?.name || "Faculty Name"}
                        className="w-full px-3 py-2 text-xs font-semibold border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white disabled:bg-slate-100 disabled:text-slate-600"
                      />
                    </div>
                    <div>
                      <label className="block text-xs font-bold text-[#010440] mb-1">Date</label>
                      <div className="w-full px-3 py-2 text-xs tabular-nums font-bold border border-slate-200 rounded-lg bg-[#F6F8FA] text-[#010440]">
                        {date}
                      </div>
                    </div>
                    <div className="flex flex-col sm:items-end justify-end gap-1.5">
                      {canEditEod ? (
                        <button
                          type="submit"
                          disabled={savingDailyEod}
                          className={`w-full sm:w-auto inline-flex items-center justify-center gap-2 px-5 py-2.5 rounded-lg border-0 text-xs font-bold whitespace-nowrap btn-tactile disabled:opacity-60 ${
                            isLateEodWindow
                              ? "bg-amber-400 hover:bg-amber-500 text-amber-950"
                              : "bg-[#99A637] hover:bg-[#88942e] text-[#010440]"
                          }`}
                        >
                          <CheckCircle2 className="w-4 h-4 shrink-0" />
                          {savingDailyEod
                            ? "Saving DPR..."
                            : isLateEodWindow
                              ? schedule?.daily_eod_report
                                ? "Update Late DPR Sheet"
                                : "Submit Late DPR Sheet"
                              : schedule?.daily_eod_report
                                ? "Update DPR Sheet"
                                : "Submit DPR Sheet"}
                        </button>
                      ) : (
                        <button
                          type="button"
                          disabled
                          className="w-full sm:w-auto inline-flex items-center justify-center gap-2 px-5 py-2.5 rounded-lg border border-slate-200 bg-slate-100 text-slate-600 text-xs font-bold whitespace-nowrap cursor-not-allowed"
                        >
                          <Lock className="w-3.5 h-3.5 shrink-0" />
                          Future Date (Read-Only)
                        </button>
                      )}
                      {schedule?.daily_eod_report && (
                        <span className="text-[11px] text-slate-600">
                          Saved:{" "}
                          <strong className="text-[#010440]">
                            {new Date(
                              schedule.daily_eod_report.last_edited_at ||
                                schedule.daily_eod_report.submitted_at
                            ).toLocaleString()}
                          </strong>{" "}
                          ·{" "}
                          {schedule.daily_eod_report.is_late_submission ? (
                            <strong className="text-amber-800">
                              LATE (+{schedule.daily_eod_report.late_by_minutes ?? 0}m)
                            </strong>
                          ) : (
                            "On Time · Auto-Accepted"
                          )}
                        </span>
                      )}
                    </div>
                  </div>
                </div>
              </>
            )}
          </form>
        )}

        {/* TAB: WEEKLY RECTANGULAR GRID */}
        {tab === "weekly_grid" && (
          <div className="space-y-3">
            <div className="card-clean rounded-xl overflow-hidden bg-white">
              <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] flex flex-wrap items-center justify-between gap-2">
                <div>
                  <div className="text-xs sm:text-sm font-bold">
                    Weekly Rectangular Timetable — {schedule?.window?.week_label || date}
                  </div>
                  <div className="text-[11px] text-slate-600">
                    {activeFacultyCode} · {activeFacultyName}
                    {(() => {
                      const lw = weeklyGrid?.lunch_window ?? schedule?.daily_pattern?.lunch_window;
                      if (!lw || lw === "Off" || lw === "Disabled") return null;
                      return (
                        <>
                          {" "}· Wing Lunch Window:{" "}
                          <strong className="text-[#495113]">{lw}</strong>
                        </>
                      );
                    })()}{" "}
                    · {weeklyGrid?.total_tasks ?? 0} periods ({formatDurationHours(weeklyGrid?.total_scheduled_hours ?? 0)})
                  </div>
                </div>
                <div className="no-print flex items-center gap-1.5">
                  <button
                    type="button"
                    onClick={() => window.print()}
                    className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border border-slate-200 bg-white hover:border-[#3B4FBF]/45 text-[#010440] text-xs font-semibold"
                  >
                    <Printer className="w-3.5 h-3.5" />
                    Print Grid
                  </button>
                  {schedule?.faculty && (
                    <button
                      type="button"
                      onClick={() =>
                        void downloadTeacherReportPdf(
                          date,
                          schedule.faculty.faculty_code,
                          canPreviewFaculty ? schedule.faculty.id : undefined,
                          undefined,
                          undefined,
                          "timetable_weekly"
                        )
                      }
                      className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border-0 bg-[#99A637] hover:bg-[#88942e] text-[#010440] text-xs font-bold"
                    >
                      <Download className="w-3.5 h-3.5" />
                      Download Week PDF
                    </button>
                  )}
                </div>
              </div>

              <div className="px-4 py-2 bg-[#F6F8FA]/60 border-b border-slate-200 text-[11px] text-slate-700 flex flex-wrap items-center justify-between gap-2">
                <span>
                  <strong className="text-[#010440]">Teacher Note:</strong>{" "}
                  {weeklyGrid?.teacher_note ||
                    schedule?.teacher_note ||
                    "Schedule mein kuch badlaav (changes) ho sakte hain. Next day ka published plan final hota hai."}
                </span>
                <span className="text-[10px] font-semibold text-[#4B71BF] whitespace-nowrap">
                  1=Mon · 2=Tue · 3=Wed · 4=Thu · 5=Fri · 6=Sat · 7=Sun
                </span>
              </div>

              {!weeklyGrid || weeklyGrid.rows.length === 0 ? (
                <div className="p-10 text-center text-xs text-slate-600">
                  No scheduled classes found across this Monday–Sunday week ({schedule?.window?.week_label || date}).
                </div>
              ) : (
                <div className="overflow-x-auto ocs-scroll">
                  <table className="w-full min-w-[680px] lg:min-w-0 lg:table-fixed border-collapse text-xs tabular-nums">
                    <thead>
                      <tr className="bg-[#3B4FBF] text-white">
                        <th scope="col" className="sticky left-0 z-10 bg-[#010440] border-b border-r border-white/15 px-2.5 py-2 text-left tabular-nums w-[90px]">
                          TIME
                        </th>
                        {weeklyGrid.days.map((day) => (
                          <th scope="col"
                            key={day.date}
                            className={`border-b border-r border-white/15 px-2 py-2 text-left min-w-[96px] lg:min-w-0 ${
                              day.date === date ? "bg-[#010440]" : ""
                            }`}
                          >
                            <div className="flex flex-wrap items-center gap-1">
                              <span className="font-bold">{day.day_heading || day.short_day}</span>
                              {day.is_tomorrow_final && (
                                <span className="px-1 py-0.2 rounded bg-[#99A637] text-[#010440] text-[10px] font-bold leading-tight">
                                  FINAL
                                </span>
                              )}
                              {!day.is_tomorrow_final && day.is_tentative && (
                                <span className="px-1 py-0.2 rounded bg-amber-200 text-amber-950 text-[10px] font-bold leading-tight">
                                  PLAN
                                </span>
                              )}
                            </div>
                            <div className="text-[10px] font-normal text-slate-200">
                              {day.date} · {day.tasks_count} cl ({formatDurationHours(day.scheduled_hours)})
                            </div>
                          </th>
                        ))}
                      </tr>
                    </thead>
                    <tbody>
                      {weeklyGrid.rows.map((row, idx) => {
                        if (row.row_type === "LUNCH_BREAK") {
                          return (
                            <tr key={`lunch-${idx}`} className="bg-amber-50/95">
                              <td className="sticky left-0 z-10 bg-amber-100 border-b border-r border-amber-300 px-3 py-2 tabular-nums font-bold text-amber-950 whitespace-nowrap">
                                {row.time_key}
                              </td>
                              <td
                                colSpan={weeklyGrid.days.length}
                                className="border-b border-amber-300 px-4 py-2 text-center font-bold text-amber-950 tracking-wide"
                              >
                                {row.label}
                              </td>
                            </tr>
                          );
                        }

                        return (
                          <tr key={row.time_key} className="hover:bg-[#F6F8FA]/50">
                            <td className="sticky left-0 z-10 bg-[#F6F8FA] border-b border-r border-slate-200 px-3 py-2 tabular-nums font-bold text-[#010440] align-top whitespace-nowrap">
                              {row.time_key}
                            </td>
                            {weeklyGrid.days.map((day) => {
                              const items = row.cells[day.date] || [];
                              return (
                                <td
                                  key={`${row.time_key}-${day.date}`}
                                  className="border-b border-r border-slate-200 p-1.5 align-top"
                                >
                                  {items.length === 0 ? (
                                    <span className="text-slate-500 text-[11px]">—</span>
                                  ) : (
                                    <div className="space-y-1">
                                      {items.map((item) => {
                                        const cTok = resolveTaskColorTokens(
                                          item.task_type,
                                          item.task_color
                                        );
                                        return (
                                          <div
                                            key={item.id}
                                            style={{
                                              backgroundColor: cTok.cardBg,
                                              borderColor: cTok.cardBorder,
                                            }}
                                            className="p-1.5 rounded-lg border text-[#010440]"
                                          >
                                            <div className="font-bold text-[11px] truncate">
                                              {item.task_label}
                                              {item.subject ? ` · ${item.subject}` : ""}
                                            </div>
                                            <div className="text-[10px] font-semibold text-[#3B4FBF] truncate">
                                              {[
                                                item.campus_code,
                                                item.room_no || item.building_code,
                                              ]
                                                .filter(Boolean)
                                                .join(" · ") || "—"}
                                            </div>
                                            {item.batch_display && (
                                              <div className="text-[10px] font-medium text-slate-700 truncate">
                                                {item.batch_display}
                                              </div>
                                            )}
                                          </div>
                                        );
                                      })}
                                    </div>
                                  )}
                                </td>
                              );
                            })}
                          </tr>
                        );
                      })}
                    </tbody>
                  </table>
                </div>
              )}
            </div>
          </div>
        )}

        {/* TAB 3: PAST HISTORY (DAILY & WEEKLY ARCHIVE) */}
        {tab === "history" && (
          <div className="space-y-4">
            {historyWeeks.length > 0 && (
              <div className="grid sm:grid-cols-2 gap-3">
                {historyWeeks.map((wk) => (
                  <div key={wk.week_start} className="card-clean rounded-xl p-4 space-y-2">
                    <div className="flex items-center justify-between gap-2">
                      <span className="text-xs font-bold text-[#010440]">{wk.week_label}</span>
                      <span
                        className={`px-2 py-0.5 rounded text-[10px] font-bold border ${
                          wk.is_finalized
                            ? "bg-[#F6F8FA] border-slate-200 text-slate-700"
                            : "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                        }`}
                      >
                        {wk.is_finalized ? "FINALIZED" : "OPEN UNTIL MONDAY"}
                      </span>
                    </div>
                    <div className="grid grid-cols-3 gap-2 text-xs tabular-nums pt-1">
                      <div>
                        <div className="text-[10px] text-slate-600">Scheduled</div>
                        <div className="font-bold text-[#010440]">
                          {formatDurationHours(wk.scheduled_hours)}
                        </div>
                      </div>
                      <div>
                        <div className="text-[10px] text-slate-600">Credited</div>
                        <div className="font-bold text-[#3B4FBF]">
                          {formatDurationHours(wk.credited_hours)}
                        </div>
                      </div>
                      <div>
                        <div className="text-[10px] text-slate-600">Held / Total</div>
                        <div className="font-bold text-[#010440]">
                          {wk.held_count}/{wk.tasks_count}
                        </div>
                      </div>
                    </div>
                    <div className="text-[11px] text-slate-600 pt-1 border-t border-slate-200/50">
                      Cutoff: {wk.resolution_deadline_label} · Resolutions: {wk.objections_count}
                    </div>
                  </div>
                ))}
              </div>
            )}

            <div className="card-clean rounded-xl overflow-hidden">
              <div className="px-4 py-3 border-b border-slate-200/70 bg-[#F6F8FA] text-xs font-bold text-[#010440]">
                Daily Schedule History (Click any date to inspect slots & request resolution)
              </div>
              <div className="overflow-x-auto ocs-scroll">
                <table className="w-full min-w-[600px] md:min-w-0 text-xs text-left tabular-nums">
                  <thead className="bg-[#F6F8FA] text-slate-700 text-[11px] font-medium">
                    <tr>
                      <th scope="col" className="px-3 py-2 whitespace-nowrap">Date</th>
                      <th scope="col" className="px-3 py-2">Week Cycle</th>
                      <th scope="col" className="px-3 py-2">Tasks / Held</th>
                      <th scope="col" className="px-3 py-2">Sched / Cred</th>
                      <th scope="col" className="px-3 py-2">Resolution</th>
                      <th scope="col" className="px-3 py-2 whitespace-nowrap">Action</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-[#CCD3D9]/50">
                    {historyDays.map((day) => (
                      <tr key={day.date} className="hover:bg-[#F6F8FA]">
                        <td className="px-3.5 py-2.5 tabular-nums font-semibold text-[#010440] whitespace-nowrap">
                          {day.date} <span className="text-slate-600 font-sans">({day.day_name.slice(0, 3)})</span>
                        </td>
                        <td className="px-3.5 py-2.5 text-slate-700">
                          <div className="cell-2line max-w-[200px]">{day.week_label}</div>
                        </td>
                        <td className="px-3.5 py-2.5 whitespace-nowrap">
                          {day.held_count} held / {day.tasks_count} tasks
                        </td>
                        <td className="px-3.5 py-2.5 whitespace-nowrap">
                          {formatDurationHours(day.scheduled_hours)} /{" "}
                          <strong className="text-[#3B4FBF]">
                            {formatDurationHours(day.credited_hours)}
                          </strong>
                        </td>
                        <td className="px-3.5 py-2.5 whitespace-nowrap">
                          <span
                            className={`px-2 py-0.5 rounded-lg text-[10px] font-bold border whitespace-nowrap ${
                              day.is_finalized
                                ? "bg-[#F6F8FA] border-slate-200 text-slate-700"
                                : "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                            }`}
                          >
                            {day.is_finalized ? "Finalized" : "Open"}
                          </span>
                        </td>
                        <td className="px-3.5 py-2.5 whitespace-nowrap">
                          <button
                            type="button"
                            onClick={() => {
                              setDate(day.date);
                              setTab("schedule");
                            }}
                            className="px-2.5 py-1 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-[11px] font-semibold btn-tactile"
                          >
                            View Day
                          </button>
                        </td>
                      </tr>
                    ))}
                    {historyDays.length === 0 && (
                      <tr>
                        <td colSpan={6} className="py-8 text-center text-slate-600">
                          No historical records found yet.
                        </td>
                      </tr>
                    )}
                  </tbody>
                </table>
              </div>
            </div>
          </div>
        )}

        {/* TAB: STANDALONE QUESTION PAPER PREPARATION TASKS */}
        {tab === "papers" && (
          <div className="space-y-4">
            <div className="card-clean rounded-xl p-4 bg-white space-y-3">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <div>
                  <h3 className="text-sm font-bold text-[#010440] inline-flex items-center gap-1.5">
                    Question Paper Tasks
                    <InfoHint
                      title="Question Papers"
                      text="Papers assigned by Academic Head with submission deadlines. Overdue papers appear in Paper Delay review."
                    />
                  </h3>
                </div>
                <div className="flex flex-wrap items-center gap-1.5 text-[11px] tabular-nums">
                  <span className="px-2 py-0.5 rounded-lg border border-slate-200 bg-[#F6F8FA] font-bold text-[#010440]">
                    Total: {paperSummary.total}
                  </span>
                  <span className="px-2 py-0.5 rounded-lg border border-[#3B4FBF]/30 bg-[#EEF2FF] font-bold text-[#3B4FBF]">
                    Pending: {paperSummary.pending}
                  </span>
                  <span className="px-2 py-0.5 rounded-lg border border-indigo-300 bg-indigo-50 font-bold text-indigo-900">
                    In Q &amp; A: {paperSummary.awaiting_qa_approval ?? 0}
                  </span>
                  {(paperSummary.changes_requested ?? 0) > 0 && (
                    <span className="px-2 py-0.5 rounded-lg border border-orange-300 bg-orange-50 font-bold text-orange-900">
                      Revision Req.: {paperSummary.changes_requested}
                    </span>
                  )}
                  <span className="px-2 py-0.5 rounded-lg border border-[#99A637]/60 bg-[#99A637]/15 font-bold text-[#010440]">
                    Final Approved: {paperSummary.approved_final ?? 0}
                  </span>
                  {paperSummary.overdue > 0 && (
                    <span className="px-2 py-0.5 rounded-lg border border-rose-300 bg-rose-50 font-bold text-rose-800">
                      Overdue: {paperSummary.overdue}
                    </span>
                  )}
                </div>
              </div>

              {paperTasks.length === 0 ? (
                <div className="p-8 text-center text-xs text-slate-600 border border-dashed border-slate-300 rounded-lg">
                  No question paper preparation tasks assigned yet.
                </div>
              ) : (
                <div className="space-y-2.5">
                  {paperTasks.map((t) => {
                    const isOpenSubmit = paperSubmitId === t.id;
                    const canTeacherSubmit = t.status !== "CANCELLED" && t.status !== "VERIFIED";
                    return (
                      <div
                        key={t.id}
                        className={`p-3.5 rounded-lg border space-y-2 text-xs ${
                          t.effective_status === "OVERDUE"
                            ? "bg-rose-50/60 border-rose-300"
                            : t.qa_review_status === "CHANGES_REQUESTED"
                              ? "bg-orange-50/60 border-orange-300"
                              : "bg-white border-slate-200"
                        }`}
                      >
                        <div className="flex flex-wrap items-start justify-between gap-2">
                          <div className="space-y-0.5 min-w-0 flex-1">
                            <div className="flex flex-wrap items-center gap-1.5">
                              <span
                                className={`px-2 py-0.5 rounded-lg border text-[10px] font-bold ${
                                  t.effective_status === "OVERDUE"
                                    ? "bg-rose-50 border-rose-300 text-rose-800"
                                    : t.effective_status === "CHANGES_REQUESTED"
                                      ? "bg-orange-50 border-orange-300 text-orange-900"
                                      : t.effective_status === "SUBMITTED_LATE"
                                        ? "bg-amber-50 border-amber-300 text-amber-900"
                                        : t.effective_status === "SUBMITTED_ON_TIME"
                                          ? "bg-indigo-50 border-indigo-300 text-indigo-900"
                                          : t.effective_status === "VERIFIED"
                                            ? "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                                            : "bg-[#3B4FBF]/10 border-[#3B4FBF]/40 text-[#3B4FBF]"
                                }`}
                              >
                                {t.effective_status_label}
                              </span>
                              {t.qa_review_status === "PENDING_QA_REVIEW" && (
                                <span className="px-1.5 py-0.5 rounded-lg bg-amber-100 border border-amber-300 text-amber-950 text-[10px] font-bold">
                                  NOT FINAL YET
                                </span>
                              )}
                              {t.is_final && (
                                <span className="px-1.5 py-0.5 rounded-lg bg-[#010440] text-white text-[10px] font-bold">
                                  FINAL &amp; LOCKED
                                </span>
                              )}
                              {(t.revision_count ?? 0) > 0 && (
                                <span className="px-1.5 py-0.5 rounded-lg bg-orange-100 border border-orange-300 text-orange-900 text-[10px] font-bold">
                                  Rev #{t.revision_count}
                                </span>
                              )}
                              <span className="px-1.5 py-0.5 rounded-lg bg-[#F6F8FA] border border-slate-200 text-[10px] font-semibold">
                                {t.exam_type}
                              </span>
                              {t.batch_label && (
                                <span className="text-[10px] tabular-nums font-bold text-[#3B4FBF]">
                                  {t.batch_label}
                                </span>
                              )}
                              {t.subject && (
                                <span className="text-[10px] text-slate-700">· {t.subject}</span>
                              )}
                              {t.question_count && (
                                <span className="text-[10px] tabular-nums text-slate-600">
                                  · {t.question_count} Qs
                                </span>
                              )}
                            </div>
                            <div className="font-bold text-[#010440] text-sm">{t.title}</div>
                            {t.assigned_by_name && (
                              <div className="text-[10px] text-slate-600">
                                Assigned by: {t.assigned_by_name}
                              </div>
                            )}
                          </div>
                          <div className="text-right tabular-nums text-[10px] shrink-0">
                            <div className="font-bold text-[#010440]">Due: {t.due_at_label}</div>
                            {t.submitted_at_label && (
                              <div className={t.is_late ? "text-amber-800 font-bold" : "text-[#495113] font-bold"}>
                                Submitted: {t.submitted_at_label}
                              </div>
                            )}
                            {t.late_by_label && (
                              <div className="text-rose-700 font-bold">
                                Delay: +{t.late_by_label}
                              </div>
                            )}
                          </div>
                        </div>

                        {t.instructions && (
                          <div className="text-[11px] text-slate-700 bg-[#F6F8FA] px-2.5 py-1.5 rounded-lg border border-slate-200/70">
                            <strong className="text-[#010440]">Instructions:</strong> {t.instructions}
                          </div>
                        )}

                        {(t.submission_note || t.submission_link) && (
                          <div className="text-[11px] text-[#010440] bg-[#99A637]/10 px-2.5 py-1.5 rounded-lg border border-[#99A637]/30 flex flex-wrap items-center justify-between gap-2">
                            <span>
                              <strong>Your Submission:</strong> {t.submission_note || "Submitted"}
                            </span>
                            {(() => {
                              const safeLink = getSafeHttpUrl(t.submission_link);
                              return safeLink ? (
                                <a
                                  href={safeLink}
                                  target="_blank"
                                  rel="noopener noreferrer"
                                  className="font-bold text-[#3B4FBF] hover:underline"
                                >
                                  View Submitted Link
                                </a>
                              ) : null;
                            })()}
                          </div>
                        )}

                        {t.qa_review_note && (
                          <div
                            className={`text-[11px] px-2.5 py-1.5 rounded-lg border ${
                              t.qa_review_status === "CHANGES_REQUESTED"
                                ? "bg-orange-100/70 border-orange-300 text-orange-950 font-medium"
                                : "bg-[#99A637]/15 border-[#99A637]/50 text-[#010440]"
                            }`}
                          >
                            <strong>
                              Q &amp; A Manager
                              {t.qa_reviewed_by_name ? ` (${t.qa_reviewed_by_name})` : ""}:
                            </strong>{" "}
                            {t.qa_review_note}
                          </div>
                        )}

                        {t.is_final && t.finalized_at_label && (
                          <div className="text-[11px] text-[#495113] font-semibold">
                            Finalized &amp; approved on {t.finalized_at_label} — no further changes allowed.
                          </div>
                        )}

                        {(t.delay_penalty || t.correction_count > 0 || t.linked_notice) && (
                          <div className="flex flex-wrap items-center gap-1.5 text-[10px]">
                            {t.delay_penalty && (
                              <span className="px-2 py-0.5 rounded-lg bg-amber-50 border border-amber-300 text-amber-900 font-bold tabular-nums">
                                {t.delay_penalty.rule_code} (+{t.delay_penalty.total_points} pt · {t.delay_penalty.status})
                              </span>
                            )}
                            {t.correction_count > 0 && (
                              <span className="px-2 py-0.5 rounded-lg bg-rose-50 border border-rose-300 text-rose-800 font-bold">
                                Corrections Logged: {t.correction_count}
                                {t.correction_note ? ` — ${t.correction_note}` : ""}
                              </span>
                            )}
                            {t.linked_notice && (
                              <button
                                type="button"
                                onClick={() => setTab("notices")}
                                className="px-2 py-0.5 rounded-lg bg-[#EEF2FF] border border-[#3B4FBF]/30 text-[#010440] font-semibold hover:bg-[#3B4FBF] hover:text-white"
                              >
                                Notice: {t.linked_notice.reference_no || `#${t.linked_notice.id}`}
                              </button>
                            )}
                          </div>
                        )}

                        {canTeacherSubmit && (
                          <div className="pt-1 flex justify-end">
                            <button
                              type="button"
                              onClick={() => {
                                if (isOpenSubmit) {
                                  setPaperSubmitId(null);
                                } else {
                                  setPaperSubmitId(t.id);
                                  setPaperSubNote(t.submission_note || "");
                                  setPaperSubLink(t.submission_link || "");
                                  setPaperSubCount(t.question_count ? String(t.question_count) : "");
                                }
                              }}
                              className={`inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border-0 text-xs font-bold btn-tactile ${
                                t.status === "ASSIGNED"
                                  ? t.effective_status === "OVERDUE"
                                    ? "bg-amber-500 hover:bg-amber-600 text-white"
                                    : "bg-[#99A637] hover:bg-[#88942e] text-[#010440]"
                                  : "bg-[#F6F8FA] hover:bg-slate-200 text-[#010440] border border-slate-300"
                              }`}
                            >
                              <CheckCircle2 className="w-3.5 h-3.5" />
                              {isOpenSubmit
                                ? "Close"
                                : t.status === "CHANGES_REQUESTED"
                                  ? "Resubmit Revised Question Paper"
                                  : t.status === "ASSIGNED"
                                    ? t.effective_status === "OVERDUE"
                                      ? "Submit Late Question Paper"
                                      : "Submit Question Paper"
                                    : "Update Submission"}
                            </button>
                          </div>
                        )}

                        {isOpenSubmit && (
                          <form
                            onSubmit={(e) => void handleSubmitQuestionPaper(e, t)}
                            className="p-3 rounded-lg bg-[#F6F8FA] border border-slate-200 space-y-2"
                          >
                            {t.effective_status === "OVERDUE" && (
                              <div className="px-2.5 py-1.5 rounded-lg bg-amber-50 border border-amber-300 text-[11px] font-semibold text-amber-950">
                                Deadline passed by +{t.late_by_label} — submitting now marks this paper as LATE &amp; links it to PAPER_DELAY for Academic Head review.
                              </div>
                            )}
                            <div className="grid grid-cols-1 sm:grid-cols-3 gap-2">
                              <label className="sm:col-span-2 block space-y-0.5">
                                <span className="text-[10px] font-bold uppercase text-[#4B71BF]">
                                  Submission Remark / Syllabus Proof *
                                </span>
                                <input
                                  type="text"
                                  required
                                  value={paperSubNote}
                                  onChange={(e) => setPaperSubNote(e.target.value)}
                                  placeholder="e.g. Submitted typed bilingual paper & answer key to Test Cell / HOD"
                                  className="w-full px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white text-xs"
                                />
                              </label>
                              <label className="block space-y-0.5">
                                <span className="text-[10px] font-bold uppercase text-[#4B71BF]">
                                  Questions Prepared
                                </span>
                                <input
                                  type="number"
                                  min={1}
                                  max={1000}
                                  value={paperSubCount}
                                  onChange={(e) => setPaperSubCount(e.target.value)}
                                  placeholder="45"
                                  className="w-full px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white text-xs tabular-nums"
                                />
                              </label>
                              <label className="sm:col-span-3 block space-y-0.5">
                                <span className="text-[10px] font-bold uppercase text-[#4B71BF]">
                                  Document Link / Reference ID (Optional)
                                </span>
                                <input
                                  type="text"
                                  value={paperSubLink}
                                  onChange={(e) => setPaperSubLink(e.target.value)}
                                  placeholder="Google Drive / Docs link or Test Cell Receipt Ref"
                                  className="w-full px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white text-xs"
                                />
                              </label>
                            </div>
                            <div className="flex justify-end gap-2">
                              <button
                                type="button"
                                onClick={() => setPaperSubmitId(null)}
                                className="px-3 py-1.5 rounded-lg border border-slate-200 bg-white text-xs font-semibold text-slate-700"
                              >
                                Cancel
                              </button>
                              <button
                                type="submit"
                                disabled={paperSubmitting}
                                className="px-4 py-1.5 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-bold disabled:opacity-60"
                              >
                                {paperSubmitting ? "Submitting..." : "Confirm Paper Submission"}
                              </button>
                            </div>
                          </form>
                        )}
                      </div>
                    );
                  })}
                </div>
              )}
            </div>
          </div>
        )}

        {/* TAB: DEDICATED FULL-PAGE MY LECTURE PLAN */}
        {tab === "my_plan" && (
          <TeacherMyPlanView
            plans={dspPlans}
            requests={dspRequests}
            savingRequest={dspSaving}
            onBack={() => setTab("schedule")}
            onSubmitRevisionRequest={handleSubmitDspRevisionRequest}
          />
        )}

        {/* TAB 5: OFFICIAL NOTICES, REPLIES & OBJECTIONS */}
        {tab === "notices" && (
          <TeacherNoticeInbox
            heading="My Official Notices & Reply / Objection History"
            subtitle="View notices issued by your Wing Academic Head, download official PDFs, acknowledge, or file an objection within the reply timeline."
            facultyCodeFallback={schedule?.faculty?.faculty_code || "FACULTY"}
            onChanged={loadAll}
          />
        )}

      </div>

      {/* EOD Slot Report Right-Side Drawer */}
      <SideDrawer
        open={Boolean(eodTask)}
        onClose={() => setEodTask(null)}
        title="Log EOD Slot Report"
        subtitle={
          eodTask
            ? `${eodTask.task_label || eodTask.task_type} · ${eodTask.batch_display || "—"} (${
                eodTask.start_time
              }–${eodTask.end_time})`
            : ""
        }
        widthClass="max-w-xl"
      >
        {eodTask && (
          <form onSubmit={submitEod} className="space-y-3.5">
            {!isSingleLineEodTask(eodTask.task_type) &&
              eodTask.dsp_progress &&
              (eodTask.dsp_progress.selectable_lectures?.length || 0) > 0 && (
              <DspLectureTopicPicker
                lectures={eodTask.dsp_progress.selectable_lectures || []}
                selectedLectureIds={eodSelectedLectureIds}
                targetLectureNo={eodTask.dsp_progress.target_lecture_no}
                coveredTopicKeys={eodCoveredTopicKeys}
                topicProgressMap={eodTopicProgress}
                sessionOutcome={eodSessionOutcome}
                progressPctDelta={eodPctDelta}
                actualMinutes={eodActualMinutes}
                remainingSubtopic={eodRemainingSubtopic}
                delayReasonCode={eodDelayReasonCode}
                delayReasons={eodTask.dsp_progress.delay_reasons}
                dprTimeSource={eodTask.dsp_progress.dpr_time_source}
                allLecturesCompleted={Boolean(eodTask.dsp_progress.all_lectures_completed)}
                disabled={!canEditEod}
                onSelectPrimaryLecture={(lecId) => {
                  const selectable = eodTask.dsp_progress?.selectable_lectures || [];
                  const next = applyPrimaryLectureSelection(
                    selectable,
                    {
                      dsp_lecture_ids: eodSelectedLectureIds,
                      covered_topic_paths: eodCoveredTopicKeys,
                      topic_progress: eodTopicProgress,
                      session_outcome: eodSessionOutcome,
                      progress_pct_delta: eodPctDelta,
                      remaining_subtopic: eodRemainingSubtopic,
                      topic_name: topicName,
                      lecture_no: lectureNo,
                    },
                    lecId
                  );
                  setEodSelectedLectureIds(next.dsp_lecture_ids);
                  setEodCoveredTopicKeys(next.covered_topic_paths);
                  setEodTopicProgress(next.topic_progress || {});
                  setTopicName(next.topic_name);
                  setLectureNo(next.lecture_no);
                  setEodSessionOutcome(next.session_outcome);
                  setEodPctDelta(next.progress_pct_delta);
                  setEodRemainingSubtopic(next.remaining_subtopic);
                  setEodSlotStatus(
                    next.session_outcome === "COMPLETED"
                      ? "COMPLETED"
                      : next.session_outcome === "NOT_TAKEN"
                        ? "NOT_COMPLETED"
                        : "IN_PROCESS"
                  );
                }}
                onToggleExtraLecture={(lecId, checked) => {
                  const selectable = eodTask.dsp_progress?.selectable_lectures || [];
                  const nextIds = checked
                    ? Array.from(new Set([...eodSelectedLectureIds, lecId]))
                    : eodSelectedLectureIds.filter((x) => x !== lecId);
                  const nextCovered = checked
                    ? eodCoveredTopicKeys
                    : eodCoveredTopicKeys.filter((k) => !k.startsWith(`L${lecId}::`));
                  const nextTopicProg = checked
                    ? eodTopicProgress
                    : Object.fromEntries(
                        Object.entries(eodTopicProgress).filter(
                          ([k]) => !k.startsWith(`L${lecId}::`)
                        )
                      );
                  const next = buildDraftFromTopicState(
                    selectable,
                    {
                      dsp_lecture_ids: eodSelectedLectureIds,
                      covered_topic_paths: eodCoveredTopicKeys,
                      topic_progress: eodTopicProgress,
                      session_outcome: eodSessionOutcome,
                      progress_pct_delta: eodPctDelta,
                      remaining_subtopic: eodRemainingSubtopic,
                      topic_name: topicName,
                      lecture_no: lectureNo,
                    },
                    nextIds,
                    nextCovered,
                    nextTopicProg
                  );
                  setEodSelectedLectureIds(next.dsp_lecture_ids);
                  setEodCoveredTopicKeys(next.covered_topic_paths);
                  setEodTopicProgress(next.topic_progress || {});
                  setTopicName(next.topic_name);
                  setLectureNo(next.lecture_no);
                  setEodSessionOutcome(next.session_outcome);
                  setEodPctDelta(next.progress_pct_delta);
                  setEodRemainingSubtopic(next.remaining_subtopic);
                  setEodSlotStatus(
                    next.session_outcome === "COMPLETED"
                      ? "COMPLETED"
                      : next.session_outcome === "NOT_TAKEN"
                        ? "NOT_COMPLETED"
                        : "IN_PROCESS"
                  );
                }}
                onToggleTopicKeys={(keys, checked) => {
                  const selectable = eodTask.dsp_progress?.selectable_lectures || [];
                  const keySet = new Set(keys);
                  const nextCovered = checked
                    ? Array.from(new Set([...eodCoveredTopicKeys, ...keys]))
                    : eodCoveredTopicKeys.filter((k) => !keySet.has(k));
                  const next = applyTopicKeysToggle(
                    selectable,
                    {
                      dsp_lecture_ids: eodSelectedLectureIds,
                      covered_topic_paths: eodCoveredTopicKeys,
                      topic_progress: eodTopicProgress,
                      session_outcome: eodSessionOutcome,
                      progress_pct_delta: eodPctDelta,
                      remaining_subtopic: eodRemainingSubtopic,
                      topic_name: topicName,
                      lecture_no: lectureNo,
                    },
                    eodSelectedLectureIds,
                    nextCovered
                  );
                  setEodCoveredTopicKeys(next.covered_topic_paths);
                  setTopicName(next.topic_name);
                  setLectureNo(next.lecture_no);
                  setEodSessionOutcome(next.session_outcome);
                  setEodPctDelta(next.progress_pct_delta);
                  setEodRemainingSubtopic(next.remaining_subtopic);
                  setEodSlotStatus(
                    next.session_outcome === "COMPLETED"
                      ? "COMPLETED"
                      : next.session_outcome === "NOT_TAKEN"
                        ? "NOT_COMPLETED"
                        : "IN_PROCESS"
                  );
                }}
                onChangeNodeProgress={(lecId, nodePath, targetTotalPct) => {
                  const selectable = eodTask.dsp_progress?.selectable_lectures || [];
                  const next = applyHierarchicalNodeProgress(
                    selectable,
                    {
                      dsp_lecture_ids: eodSelectedLectureIds,
                      covered_topic_paths: eodCoveredTopicKeys,
                      topic_progress: eodTopicProgress,
                      session_outcome: eodSessionOutcome,
                      progress_pct_delta: eodPctDelta,
                      remaining_subtopic: eodRemainingSubtopic,
                      topic_name: topicName,
                      lecture_no: lectureNo,
                    },
                    lecId,
                    nodePath,
                    targetTotalPct
                  );
                  setEodSelectedLectureIds(next.dsp_lecture_ids);
                  setEodCoveredTopicKeys(next.covered_topic_paths);
                  setEodTopicProgress(next.topic_progress || {});
                  setTopicName(next.topic_name);
                  setLectureNo(next.lecture_no);
                  setEodSessionOutcome(next.session_outcome);
                  setEodPctDelta(next.progress_pct_delta);
                  setEodRemainingSubtopic(next.remaining_subtopic);
                  setEodSlotStatus(
                    next.session_outcome === "COMPLETED"
                      ? "COMPLETED"
                      : next.session_outcome === "NOT_TAKEN"
                        ? "NOT_COMPLETED"
                        : "IN_PROCESS"
                  );
                }}
                onSelectPercent={(totalPct) => {
                  const selectable = eodTask.dsp_progress?.selectable_lectures || [];
                  const mode = totalPct >= 100 ? "COMPLETED" : totalPct <= 0 ? "NOT_TAKEN" : "RUNNING";
                  const next = applyQuickOutcome(
                    selectable,
                    {
                      dsp_lecture_ids: eodSelectedLectureIds,
                      covered_topic_paths: eodCoveredTopicKeys,
                      topic_progress: eodTopicProgress,
                      session_outcome: eodSessionOutcome,
                      progress_pct_delta: eodPctDelta,
                      remaining_subtopic: eodRemainingSubtopic,
                      topic_name: topicName,
                      lecture_no: lectureNo,
                    },
                    mode,
                    totalPct
                  );
                  setEodCoveredTopicKeys(next.covered_topic_paths);
                  setEodTopicProgress(next.topic_progress || {});
                  setEodSessionOutcome(next.session_outcome);
                  setEodPctDelta(next.progress_pct_delta);
                  setEodRemainingSubtopic(next.remaining_subtopic);
                  setTopicName(next.topic_name);
                  setEodSlotStatus(
                    mode === "COMPLETED"
                      ? "COMPLETED"
                      : mode === "NOT_TAKEN"
                        ? "NOT_COMPLETED"
                        : "IN_PROCESS"
                  );
                }}
                onChangeMeta={(field, value) => {
                  if (field === "actual_minutes") setEodActualMinutes(value);
                  else if (field === "remaining_subtopic") setEodRemainingSubtopic(value);
                  else if (field === "delay_reason_code") setEodDelayReasonCode(value);
                  else if (field === "session_outcome") {
                    const v = value as "COMPLETED" | "PARTIAL" | "CONTINUED" | "NOT_TAKEN";
                    setEodSessionOutcome(v);
                    setEodPctDelta(v === "COMPLETED" ? "100" : v === "PARTIAL" ? "50" : v === "CONTINUED" ? "25" : "0");
                    if (v === "NOT_TAKEN") setEodActualMinutes("0");
                  }
                }}
              />
            )}
            <div>
              <label className="block text-xs font-semibold text-[#010440] mb-1">
                Status @ EOD
              </label>
              <div className="grid grid-cols-2 gap-1.5">
                {EOD_STATUS_OPTIONS.map((opt) => (
                  <button
                    key={opt.value}
                    type="button"
                    disabled={!canEditEod}
                    onClick={() => {
                      setEodSlotStatus(opt.value);
                      const selectable = eodTask.dsp_progress?.selectable_lectures || [];
                      if (
                        !isSingleLineEodTask(eodTask.task_type) &&
                        selectable.length > 0 &&
                        eodSelectedLectureIds.length > 0
                      ) {
                        const next = applyEodStatusChange(
                          selectable,
                          {
                            dsp_lecture_ids: eodSelectedLectureIds,
                            covered_topic_paths: eodCoveredTopicKeys,
                            topic_progress: eodTopicProgress,
                            session_outcome: eodSessionOutcome,
                            progress_pct_delta: eodPctDelta,
                            remaining_subtopic: eodRemainingSubtopic,
                            topic_name: topicName,
                            lecture_no: lectureNo,
                          },
                          opt.value
                        );
                        setEodCoveredTopicKeys(next.covered_topic_paths);
                        setEodTopicProgress(next.topic_progress || {});
                        setEodSessionOutcome(next.session_outcome);
                        setEodPctDelta(next.progress_pct_delta);
                        setEodRemainingSubtopic(next.remaining_subtopic);
                        setTopicName(next.topic_name);
                        setLectureNo(next.lecture_no);
                        if (opt.value === "NOT_COMPLETED") setEodActualMinutes("0");
                      }
                    }}
                    className={`px-2.5 py-1.5 rounded-lg border text-xs font-bold ${
                      eodSlotStatus === opt.value
                        ? opt.activeClass
                        : "bg-white border-slate-200 text-[#010440]"
                    }`}
                  >
                    {opt.label}
                  </button>
                ))}
              </div>
            </div>
            {isSingleLineEodTask(eodTask.task_type) ? (
              <div>
                <label className="block text-xs font-semibold text-[#010440] mb-1">
                  Work Summary
                </label>
                <input
                  type="text"
                  disabled={!canEditEod}
                  value={topicName}
                  onChange={(e) => setTopicName(e.target.value)}
                  placeholder={
                    eodTask.task_type === "DOUBT_CLEARING"
                      ? "Doubt clearing work summary (1 line)..."
                      : "SMDP work summary (1 line)..."
                  }
                  className="w-full px-3 py-2 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white disabled:bg-slate-100"
                />
              </div>
            ) : (
              <>
                {!(
                  eodSelectedLectureIds.length > 0 &&
                  (eodTask.dsp_progress?.selectable_lectures?.length || 0) > 0
                ) && (
                  <>
                    <div>
                      <label className="block text-xs font-semibold text-[#010440] mb-1">
                        Topic / Work Covered
                      </label>
                      <input
                        type="text"
                        disabled={!canEditEod}
                        value={topicName}
                        onChange={(e) => setTopicName(e.target.value)}
                        placeholder="e.g. Biomolecules / Paper check"
                        className="w-full px-3 py-2 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white disabled:bg-slate-100"
                      />
                    </div>
                    <div className="grid grid-cols-2 gap-2">
                      <div>
                        <label className="block text-xs font-semibold text-[#010440] mb-1">
                          Lecture No.
                        </label>
                        <input
                          type="text"
                          disabled={!canEditEod}
                          value={lectureNo}
                          onChange={(e) => setLectureNo(e.target.value)}
                          placeholder="e.g. Lecture 5"
                          className="w-full px-3 py-2 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white disabled:bg-slate-100"
                        />
                      </div>
                      <div>
                        <label className="block text-xs font-semibold text-[#010440] mb-1">
                          Test Name (Optional)
                        </label>
                        <input
                          type="text"
                          disabled={!canEditEod}
                          value={eodTestName}
                          onChange={(e) => setEodTestName(e.target.value)}
                          placeholder="e.g. Minor Test-07"
                          className="w-full px-3 py-2 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white disabled:bg-slate-100"
                        />
                      </div>
                    </div>
                  </>
                )}
                <div>
                  <label className="block text-xs font-semibold text-[#010440] mb-1">
                    Remarks / Pending Notes
                  </label>
                  <textarea
                    rows={2}
                    disabled={!canEditEod}
                    value={eodSlotRemarks}
                    onChange={(e) => setEodSlotRemarks(e.target.value)}
                    placeholder="Completion note, remaining topics, or reschedule reason..."
                    className="w-full px-3 py-2 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white disabled:bg-slate-100"
                  />
                </div>
              </>
            )}
            {eodDrawerErr && (
              <div role="alert" className="p-2.5 rounded-lg bg-rose-50 border border-rose-200 text-xs text-rose-700 font-medium">
                {eodDrawerErr}
              </div>
            )}
            <div className="flex justify-end gap-2 pt-2">
              <button
                type="button"
                onClick={() => setEodTask(null)}
                className="px-3.5 py-2 text-xs font-semibold border border-slate-200 hover:border-[#3B4FBF]/45 bg-white rounded-lg btn-tactile"
              >
                Cancel
              </button>
              <button
                type="submit"
                disabled={!canEditEod || eodSlotBusy}
                className="px-4 py-2 text-xs font-bold bg-[#99A637] hover:bg-[#88942e] border-0 text-[#010440] rounded-lg btn-tactile disabled:opacity-60"
              >
                {eodSlotBusy ? "Saving..." : "Save (Auto-Accept)"}
              </button>
            </div>
          </form>
        )}
      </SideDrawer>

      {/* Teacher Resolution Request Right-Side Drawer */}
      <SideDrawer
        open={Boolean(resTask)}
        onClose={() => setResTask(null)}
        title="Request Correction / Resolution"
        subtitle={
          resTask
            ? `${date} · ${resTask.start_time}–${resTask.end_time} · ${resTask.campus_code} ${
                resTask.room_no || ""
              }`
            : ""
        }
        widthClass="max-w-md"
      >
        {resTask && (
          <form onSubmit={submitResolution} className="space-y-3.5">
            <div>
              <label className="block text-xs font-semibold text-[#010440] mb-1">
                Error Type
              </label>
              <select
                value={resType}
                onChange={(e) => setResType(e.target.value as typeof resType)}
                className="w-full px-3 py-2 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white"
              >
                <option value="TIMING_ERROR">Wrong Arrival / Exit Timing</option>
                <option value="SCHEDULE_ERROR">Wrong Schedule / Batch / Room</option>
                <option value="STATUS_ERROR">Wrong Class Status (Held / Cancelled)</option>
                <option value="CREDIT_DISPUTE">Duty Credit Hours Issue</option>
              </select>
            </div>

            <div className="grid grid-cols-3 gap-2">
              <div>
                <label className="block text-[11px] font-semibold text-[#010440] mb-1">
                  Correct Status
                </label>
                <select
                  value={reqStatus}
                  onChange={(e) => setReqStatus(e.target.value)}
                  className="w-full px-2 py-2 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white"
                >
                  <option value="HELD">Held</option>
                  <option value="NAHI_HUA">Not Held</option>
                  <option value="CHHUTTI">On Leave</option>
                  <option value="CANCELLED">Cancelled</option>
                </select>
              </div>
              <div>
                <label className="block text-[11px] font-semibold text-[#010440] mb-1">
                  Actual In
                </label>
                <input
                  type="time"
                  value={reqInTime}
                  onChange={(e) => setReqInTime(e.target.value)}
                  className="w-full px-2 py-2 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white tabular-nums"
                />
              </div>
              <div>
                <label className="block text-[11px] font-semibold text-[#010440] mb-1">
                  Actual Out
                </label>
                <input
                  type="time"
                  value={reqOutTime}
                  onChange={(e) => setReqOutTime(e.target.value)}
                  className="w-full px-2 py-2 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white tabular-nums"
                />
              </div>
            </div>

            <div>
              <label className="block text-xs font-semibold text-[#010440] mb-1">
                Explanation / Error Details
              </label>
              <textarea
                required
                minLength={5}
                rows={4}
                value={resReason}
                onChange={(e) => setResReason(e.target.value)}
                placeholder="e.g. Floor monitor marked late/absent by mistake; I was in Principal meeting / took class on time."
                className="w-full px-3 py-2 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white"
              />
            </div>

            {resDrawerErr && (
              <div role="alert" className="p-2.5 rounded-lg bg-rose-50 border border-rose-200 text-xs text-rose-700 font-medium">
                {resDrawerErr}
              </div>
            )}

            <div className="flex justify-end gap-2 pt-2">
              <button
                type="button"
                onClick={() => setResTask(null)}
                className="px-3.5 py-2 text-xs font-semibold border border-slate-200 hover:border-[#3B4FBF]/45 bg-white rounded-lg btn-tactile"
              >
                Cancel
              </button>
              <button
                type="submit"
                disabled={resSubmitting}
                className="px-4 py-2 text-xs font-semibold bg-[#3B4FBF] hover:bg-[#2d3fa6] border-0 text-white rounded-lg btn-tactile disabled:opacity-60"
              >
                {resSubmitting ? "Submitting..." : "Send to Admin Incharge"}
              </button>
            </div>
          </form>
        )}
      </SideDrawer>

      {/* Request Leave & My Leave History Drawer */}
      <SideDrawer
        open={leaveDrawerOpen}
        onClose={() => setLeaveDrawerOpen(false)}
        title="Request Leave & History"
        subtitle="Submit full-day, half-day, or partial-window leave for Academic Head / Wing approval"
        widthClass="max-w-md"
      >
        <div className="space-y-4">
          <form onSubmit={handleSubmitMyLeave} className="space-y-3 text-xs">
            <div className="grid grid-cols-2 gap-2">
              <div>
                <label className="block font-semibold text-[#010440] mb-1">From Date</label>
                <input
                  type="date"
                  required
                  value={leaveFromDate}
                  onChange={(e) => {
                    const next = e.target.value;
                    setLeaveFromDate(next);
                    setLeaveToDate((prev) => (prev < next ? next : prev));
                  }}
                  className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white tabular-nums"
                />
              </div>
              <div>
                <label className="block font-semibold text-[#010440] mb-1">To Date</label>
                <input
                  type="date"
                  required
                  min={leaveFromDate}
                  value={leaveToDate}
                  onChange={(e) => setLeaveToDate(e.target.value)}
                  className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white tabular-nums"
                />
              </div>
            </div>

            <div className="grid grid-cols-2 gap-2">
              <div>
                <label className="block font-semibold text-[#010440] mb-1">Leave Type</label>
                <select
                  value={leaveType}
                  onChange={(e) => setLeaveType(e.target.value)}
                  className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white"
                >
                  <option value="CL">Casual Leave (CL)</option>
                  <option value="HALF_CL">Half CL</option>
                  <option value="SL">Sick Leave (SL)</option>
                  <option value="EL">Earned Leave (EL)</option>
                  <option value="LWP">Leave Without Pay (LWP)</option>
                  <option value="OTHER">Other</option>
                </select>
              </div>
              <div>
                <label className="block font-semibold text-[#010440] mb-1">Day Scope</label>
                <select
                  value={leaveScope}
                  onChange={(e) => setLeaveScope(e.target.value as LeaveScopeType)}
                  className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white"
                >
                  <option value="FULL_DAY">Full Day</option>
                  <option value="HALF_FIRST">1st Half (till 13:30)</option>
                  <option value="HALF_SECOND">2nd Half (from 13:30)</option>
                  <option value="CUSTOM_WINDOW">Custom Time Window</option>
                </select>
              </div>
            </div>

            {leaveScope === "CUSTOM_WINDOW" && (
              <div className="grid grid-cols-2 gap-2">
                <div>
                  <label className="block font-semibold text-[#010440] mb-1">Start Time</label>
                  <input
                    type="time"
                    required
                    value={leaveStartTime}
                    onChange={(e) => setLeaveStartTime(e.target.value)}
                    className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white tabular-nums"
                  />
                </div>
                <div>
                  <label className="block font-semibold text-[#010440] mb-1">End Time</label>
                  <input
                    type="time"
                    required
                    value={leaveEndTime}
                    onChange={(e) => setLeaveEndTime(e.target.value)}
                    className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white tabular-nums"
                  />
                </div>
              </div>
            )}

            <div>
              <label className="block font-semibold text-[#010440] mb-1">Reason</label>
              <textarea
                required
                minLength={3}
                rows={3}
                value={leaveReason}
                onChange={(e) => setLeaveReason(e.target.value)}
                placeholder="Reason for leave request..."
                className="w-full px-2.5 py-2 border border-slate-200 rounded-lg bg-white"
              />
            </div>

            <div className="flex justify-end gap-2">
              <button
                type="button"
                onClick={() => setLeaveDrawerOpen(false)}
                className="px-3.5 py-1.5 border border-slate-200 rounded-lg bg-white font-semibold"
              >
                Cancel
              </button>
              <button
                type="submit"
                disabled={leaveSaving}
                className="px-4 py-1.5 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white font-semibold disabled:opacity-60"
              >
                {leaveSaving ? "Submitting..." : "Submit Leave Request"}
              </button>
            </div>
          </form>

          <div className="border-t border-slate-200 pt-3">
            <div className="text-xs font-bold text-[#010440] mb-2">
              Recent Leave Requests ({myLeaves.length})
            </div>
            <div className="divide-y divide-slate-100 max-h-60 overflow-y-auto text-xs">
              {myLeaves.map((lv) => (
                <div key={lv.id} className="py-2 flex items-start justify-between gap-2">
                  <div>
                    <div className="font-semibold text-[#010440]">
                      <span className="tabular-nums">{lv.leave_date}</span> · {lv.leave_type} ·{" "}
                      {lv.scope_label}
                    </div>
                    {lv.reason && <div className="text-[11px] text-slate-700">{lv.reason}</div>}
                    {lv.decision_note && (
                      <div className="text-[11px] text-slate-600">Note: {lv.decision_note}</div>
                    )}
                  </div>
                  <span
                    className={`px-1.5 py-0.5 rounded text-[10px] font-bold shrink-0 ${
                      lv.status === "APPROVED"
                        ? "bg-emerald-50 text-emerald-800 border border-emerald-200"
                        : lv.status === "PENDING"
                        ? "bg-amber-50 text-amber-800 border border-amber-200"
                        : "bg-rose-50 text-rose-800 border border-rose-200"
                    }`}
                  >
                    {lv.status}
                  </span>
                </div>
              ))}
              {myLeaves.length === 0 && (
                <div className="py-4 text-center text-slate-600">No leave requests recorded yet.</div>
              )}
            </div>
          </div>
        </div>
      </SideDrawer>
    </AppShell>
  );
}
