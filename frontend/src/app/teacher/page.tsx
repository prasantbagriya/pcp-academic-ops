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
import { TeacherNoticeInbox } from "@/components/TeacherNoticeInbox";
import { resolveTaskColorTokens } from "@/lib/taskColors";
import {
  flattenTopicTreeIndented,
  getLectureScopedLeafKeys,
  summarizeSelectedLectureTopics,
  type DspTopicNode,
} from "@/lib/dspTopics";
import {
  apiRequest,
  downloadTeacherClNoticePdf,
  downloadTeacherReportPdf,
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
    day: string;
    short_day: string;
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
          }>
        >;
      }
  >;
  lunch_window: string;
  wings: string[];
  total_tasks: number;
  total_scheduled_hours: number;
}

interface DraftEodEntry {
  dpr_task_id: number;
  eod_status: EodStatus;
  topic_name: string;
  lecture_no: string;
  test_name: string;
  students_count: string;
  remarks: string;
  dsp_lecture_ids: number[];
  session_outcome: "COMPLETED" | "PARTIAL" | "CONTINUED" | "NOT_TAKEN";
  actual_minutes: string;
  progress_pct_delta: string;
  remaining_subtopic: string;
  covered_topic_paths: string[];
  delay_reason_code: string;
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
  const defaultOutcomeRaw = (savedSel?.session_outcome || "COMPLETED").toUpperCase();
  const defaultOutcome: DraftEodEntry["session_outcome"] =
    defaultOutcomeRaw === "PARTIAL" ||
    defaultOutcomeRaw === "CONTINUED" ||
    defaultOutcomeRaw === "NOT_TAKEN"
      ? defaultOutcomeRaw
      : "COMPLETED";
  const matchedLec =
    defaultLecId.length > 0 ? selectable.find((l) => l.id === defaultLecId[0]) : undefined;
  const defaultCoveredKeys =
    savedSel && Array.isArray(savedSel.covered_topic_paths)
      ? savedSel.covered_topic_paths
      : !eod && matchedLec
        ? getLectureScopedLeafKeys(matchedLec)
        : [];

  return {
    dpr_task_id: task.id,
    eod_status: eod?.eod_status || "COMPLETED",
    topic_name: eod?.topic_name || (!eod && matchedLec ? matchedLec.topic_name : ""),
    lecture_no: eod?.lecture_no || (!eod && matchedLec ? `L${matchedLec.lecture_no}` : ""),
    test_name: eod?.test_name || "",
    students_count:
      eod?.students_count !== null && eod?.students_count !== undefined
        ? String(eod.students_count)
        : "",
    remarks: eod?.remarks || "",
    dsp_lecture_ids: defaultLecId,
    session_outcome: defaultOutcome,
    actual_minutes:
      savedSel !== null && savedSel !== undefined
        ? String(savedSel.actual_minutes)
        : String(task.duration_minutes > 0 ? task.duration_minutes : 80),
    progress_pct_delta:
      savedSel !== null && savedSel !== undefined ? String(savedSel.progress_pct_delta) : "100",
    remaining_subtopic: savedSel?.remaining_subtopic || "",
    covered_topic_paths: defaultCoveredKeys,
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
  const [tab, setTab] = useState<"schedule" | "weekly_grid" | "eod" | "papers" | "history" | "notices">("schedule");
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
  const [eodStudentsCount, setEodStudentsCount] = useState("");
  const [eodSlotRemarks, setEodSlotRemarks] = useState("");
  const [eodSelectedLectureIds, setEodSelectedLectureIds] = useState<number[]>([]);
  const [eodSessionOutcome, setEodSessionOutcome] = useState<"COMPLETED" | "PARTIAL" | "CONTINUED" | "NOT_TAKEN">("COMPLETED");
  const [eodActualMinutes, setEodActualMinutes] = useState("80");
  const [eodPctDelta, setEodPctDelta] = useState("100");
  const [eodRemainingSubtopic, setEodRemainingSubtopic] = useState("");
  const [eodCoveredTopicKeys, setEodCoveredTopicKeys] = useState<string[]>([]);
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
  const [dspDrawerOpen, setDspDrawerOpen] = useState(false);
  const [dspPlans, setDspPlans] = useState<
    Array<{
      id: number;
      campus_code?: string;
      batch_display: string;
      subject: string;
      title: string;
      start_date: string;
      target_end_date?: string | null;
      forecast_end_date?: string | null;
      total_lectures: number;
      completed_lectures?: number;
      matched_lectures?: number;
      flagged_lectures?: number;
      planned_minutes?: number;
      actual_minutes?: number;
      owner_faculty_code?: string | null;
      owner_faculty_name?: string | null;
      status: string;
      lectures?: Array<{
        id: number;
        lecture_no: number;
        week_no?: number;
        lecture_name?: string | null;
        topic_name: string;
        subtopic?: string | null;
        topics?: DspTopicNode[];
        planned_sessions?: number;
        planned_minutes?: number;
        planned_start_date?: string | null;
        planned_end_date?: string | null;
        actual_sessions_count?: number;
        actual_minutes_spent?: number;
        time_variance_minutes?: number;
        completion_pct?: number;
        delay_days?: number;
        status?: string;
        verify_status?: "MATCHED" | "FLAGGED" | "PENDING" | string;
        flag_reason?: string | null;
      }>;
    }>
  >([]);
  const [dspRequests, setDspRequests] = useState<
    Array<{
      id: number;
      plan_label: string;
      lecture_label: string | null;
      request_type: string;
      requested_extra_sessions: number;
      reason: string;
      status: string;
      review_note?: string | null;
      created_at?: string;
    }>
  >([]);
  const [crPlanId, setCrPlanId] = useState<number>(0);
  const [crLectureId, setCrLectureId] = useState<string>("");
  const [crType, setCrType] = useState<"EXTENSION" | "REORDER" | "PACE_ADJUST" | "OTHER">("EXTENSION");
  const [crExtraSessions, setCrExtraSessions] = useState("1");
  const [crReason, setCrReason] = useState("");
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

  const loadTeacherDspPlans = useCallback(async () => {
    try {
      const res = await apiRequest<{
        success: boolean;
        data: {
          plans: Array<{
            id: number;
            campus_code?: string;
            batch_display: string;
            subject: string;
            title: string;
            start_date: string;
            target_end_date?: string | null;
            forecast_end_date?: string | null;
            total_lectures: number;
            completed_lectures?: number;
            status: string;
            lectures?: Array<{
              id: number;
              lecture_no: number;
              week_no?: number;
              topic_name: string;
              subtopic?: string | null;
              planned_sessions?: number;
              planned_minutes?: number;
              planned_start_date?: string | null;
              planned_end_date?: string | null;
              actual_sessions_count?: number;
              actual_minutes_spent?: number;
              completion_pct?: number;
              delay_days?: number;
              status?: string;
            }>;
          }>;
          change_requests?: Array<{
            id: number;
            plan_label: string;
            lecture_label: string | null;
            request_type: string;
            requested_extra_sessions: number;
            reason: string;
            status: string;
            review_note?: string | null;
            created_at?: string;
          }>;
        };
      }>("/teacher/dsp-plans");
      const list = res.data.plans || [];
      setDspPlans(list);
      setDspRequests(res.data.change_requests || []);
      if (list.length > 0) {
        setCrPlanId((prev) => prev || list[0].id);
      }
    } catch {
      setDspPlans([]);
    }
  }, []);

  async function handleSubmitDspRevisionRequest(e: React.FormEvent) {
    e.preventDefault();
    if (!crPlanId) return;
    setDspSaving(true);
    setBanner(null);
    try {
      const res = await apiRequest<{ message?: string }>("/teacher/dsp-change-requests", {
        method: "POST",
        body: JSON.stringify({
          dsp_plan_id: crPlanId,
          dsp_lecture_id: crLectureId ? Number(crLectureId) : null,
          request_type: crType,
          requested_extra_sessions: Number(crExtraSessions || 1),
          reason: crReason.trim(),
        }),
      });
      setCrReason("");
      setCrLectureId("");
      setCrExtraSessions("1");
      setBanner({
        type: "ok",
        text: res.message || "Revision request sent to Academy Head.",
      });
      await loadTeacherDspPlans();
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to submit revision request.",
      });
    } finally {
      setDspSaving(false);
    }
  }

  const canPreviewFaculty = user
    ? userHasPermission(user, "faculty_dpr", "ocs_scheduler")
    : false;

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
      if (t === "history" || t === "schedule" || t === "eod" || t === "weekly_grid" || t === "notices" || t === "papers") {
        setTab(t);
      }
      if (d) {
        setDate(canPreviewFaculty ? d : clampMaxDateYmd(d, tomorrowIst));
      }
    });
  }, [router, canPreviewFaculty, tomorrowIst]);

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
        if (task.task_type === "LUNCH_BREAK") continue;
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
              students_count: "",
              remarks: "",
              dsp_lecture_ids: [],
              session_outcome: "COMPLETED",
              actual_minutes: "80",
              progress_pct_delta: "100",
              remaining_subtopic: "",
              covered_topic_paths: [],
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

  function applyTopicSelectionToDraft(
    task: DprTaskItem,
    base: DraftEodEntry,
    nextIds: number[],
    nextCoveredKeys: string[],
    changedLec?: { lecture_no: number; topic_name: string },
    wasLectureChecked?: boolean
  ): DraftEodEntry {
    const selectable = task.dsp_progress?.selectable_lectures || [];
    const summary = summarizeSelectedLectureTopics(selectable, nextIds, nextCoveredKeys);
    const chosen = selectable.filter((l) => nextIds.includes(l.id));
    let nextTopic = base.topic_name;
    if (wasLectureChecked && changedLec && !base.topic_name.trim()) {
      nextTopic = changedLec.topic_name;
    } else if (summary.totalLeaves > 0 && summary.coveredLabels.length > 0 && nextIds.length > 0) {
      nextTopic = summary.coveredLabels.join(", ").slice(0, 255);
    } else if (chosen.length === 1 && !base.topic_name.trim()) {
      nextTopic = chosen[0].topic_name;
    }
    const nextLecNo =
      wasLectureChecked &&
      changedLec &&
      (!base.lecture_no.trim() || /^L\d+$/i.test(base.lecture_no.trim()))
        ? `L${changedLec.lecture_no}`
        : chosen.length > 1
          ? chosen.map((l) => `L${l.lecture_no}`).join(", ")
          : base.lecture_no;

    const hasTree = summary.totalLeaves > 0;
    return {
      ...base,
      dsp_lecture_ids: nextIds,
      covered_topic_paths: nextCoveredKeys,
      topic_name: nextTopic,
      lecture_no: nextLecNo,
      ...(hasTree
        ? {
            progress_pct_delta: String(summary.pct),
            session_outcome: summary.suggestedOutcome,
            remaining_subtopic: summary.remainingLabels.join(", ").slice(0, 255),
          }
        : {}),
    };
  }

  function toggleDraftLecture(task: DprTaskItem, lecId: number, checked: boolean) {
    const lec = (task.dsp_progress?.selectable_lectures || []).find((l) => l.id === lecId);
    setEodDrafts((prev) => {
      const base = prev[task.id] || makeDefaultDraft(task);
      const nextIds = checked
        ? Array.from(new Set([...base.dsp_lecture_ids, lecId]))
        : base.dsp_lecture_ids.filter((id) => id !== lecId);
      const lecKeys = lec ? getLectureScopedLeafKeys(lec) : [];
      const nextCovered = checked
        ? Array.from(new Set([...base.covered_topic_paths, ...lecKeys]))
        : base.covered_topic_paths.filter((k) => !k.startsWith(`L${lecId}::`));
      return {
        ...prev,
        [task.id]: applyTopicSelectionToDraft(task, base, nextIds, nextCovered, lec, checked),
      };
    });
  }

  function toggleDraftTopicKeys(task: DprTaskItem, keys: string[], checked: boolean) {
    setEodDrafts((prev) => {
      const base = prev[task.id] || makeDefaultDraft(task);
      const keySet = new Set(keys);
      const nextCovered = checked
        ? Array.from(new Set([...base.covered_topic_paths, ...keys]))
        : base.covered_topic_paths.filter((k) => !keySet.has(k));
      return {
        ...prev,
        [task.id]: applyTopicSelectionToDraft(task, base, base.dsp_lecture_ids, nextCovered),
      };
    });
  }

  function renderDailyDspPicker(t: DprTaskItem, draft: DraftEodEntry) {
    const selectable = t.dsp_progress?.selectable_lectures || [];
    if (!t.dsp_progress || selectable.length === 0) {
      if ((schedule?.teacher_dsp_plans?.length || 0) > 0 && t.task_type !== "LUNCH_BREAK") {
        return (
          <div className="px-2 py-1 rounded-[4px] bg-[#F6F8FA] border border-slate-200 text-[10px] text-slate-600">
            No DSP weekly plan linked for{" "}
            <strong className="text-[#010440]">{t.batch_display || "unassigned batch"}</strong> ·
            Active DSP batch(es):{" "}
            {(schedule?.teacher_dsp_plans || [])
              .map((p) => `${p.batch_display} (${p.subject})`)
              .join(", ")}
          </div>
        );
      }
      return null;
    }

    const chosen = selectable.filter((l) => draft.dsp_lecture_ids.includes(l.id));
    const totalAllotted = chosen.reduce((a, l) => a + (l.planned_minutes || 80), 0);
    const totalDays = chosen.reduce((a, l) => a + (l.planned_days || l.planned_sessions || 1), 0);
    const totalClasses = chosen.reduce((a, l) => a + (l.planned_sessions || 1), 0);
    const alreadyTaken = chosen.reduce((a, l) => a + (l.actual_minutes_spent || 0), 0);
    const enteredMins = Math.max(0, Number(draft.actual_minutes) || 0);
    const projectedTotal = alreadyTaken + enteredMins;
    const diff = totalAllotted > 0 ? projectedTotal - totalAllotted : 0;
    const willFlagTime =
      chosen.length > 0 && draft.session_outcome !== "NOT_TAKEN" && diff > 0;

    return (
      <div className="p-2 rounded-[4px] bg-[#EEF2FF]/60 border border-[#3B4FBF]/25 space-y-1.5 text-[11px]">
        <div className="flex flex-wrap items-center justify-between gap-1 text-[10px] font-bold text-[#010440]">
          <span>
            Lecture Plan (DSP) · Target L{t.dsp_progress.target_lecture_no}
          </span>
          <span className="font-mono text-[#3B4FBF]">
            Done L{t.dsp_progress.completed_lecture_no}/{t.dsp_progress.total_lectures}
          </span>
        </div>
        <DspLectureTopicPicker
          lectures={selectable}
          selectedLectureIds={draft.dsp_lecture_ids}
          coveredTopicKeys={draft.covered_topic_paths}
          disabled={!canEditEod}
          maxHeightClass="max-h-48"
          onToggleLecture={(lec, checked) => toggleDraftLecture(t, lec.id, checked)}
          onToggleTopicKeys={(keys, checked) => toggleDraftTopicKeys(t, keys, checked)}
        />

        <div className="grid grid-cols-2 sm:grid-cols-4 gap-1.5 pt-0.5">
          <div className="px-2 py-1 rounded-[4px] border border-slate-200 bg-white">
            <div className="text-[9px] font-bold uppercase text-[#4B71BF]">Allotted</div>
            <div className="font-mono font-bold text-[#010440] text-[10px] whitespace-nowrap">
              {totalAllotted > 0 ? `${totalDays}d · ${totalClasses}c · ${totalAllotted}m` : "Select"}
            </div>
          </div>
          <label className="px-2 py-1 rounded-[4px] border border-slate-200 bg-white block">
            <span className="text-[9px] font-bold uppercase text-[#4B71BF] block">Taken (m)</span>
            <input
              type="number"
              min={0}
              max={600}
              step={5}
              disabled={!canEditEod}
              value={draft.actual_minutes}
              onChange={(ev) => updateDraftField(t.id, "actual_minutes", ev.target.value)}
              className="w-full font-mono font-bold text-[#010440] text-[10px] bg-transparent outline-none disabled:text-slate-500"
            />
          </label>
          <select
            aria-label={`DSP outcome for ${t.start_time}`}
            disabled={!canEditEod}
            value={draft.session_outcome}
            onChange={(ev) => {
              const v = ev.target.value as DraftEodEntry["session_outcome"];
              setEodDrafts((prev) => {
                const base = prev[t.id] || makeDefaultDraft(t);
                return {
                  ...prev,
                  [t.id]: {
                    ...base,
                    session_outcome: v,
                    progress_pct_delta:
                      v === "COMPLETED" ? "100" : v === "PARTIAL" ? "50" : v === "CONTINUED" ? "25" : "0",
                    actual_minutes: v === "NOT_TAKEN" ? "0" : base.actual_minutes,
                  },
                };
              });
            }}
            className="px-1.5 py-1 border border-slate-200 rounded-[4px] bg-white text-[10px] font-semibold disabled:bg-slate-100"
          >
            <option value="COMPLETED">Completed</option>
            <option value="PARTIAL">In Progress</option>
            <option value="CONTINUED">Extra Time</option>
            <option value="NOT_TAKEN">Not Taken</option>
          </select>
          <select
            aria-label={`DSP coverage percent for ${t.start_time}`}
            disabled={!canEditEod}
            value={draft.progress_pct_delta}
            onChange={(ev) => updateDraftField(t.id, "progress_pct_delta", ev.target.value)}
            className="px-1.5 py-1 border border-slate-200 rounded-[4px] bg-white text-[10px] font-mono disabled:bg-slate-100"
          >
            <option value="100">100%</option>
            <option value="75">75%</option>
            <option value="50">50%</option>
            <option value="25">25%</option>
            <option value="0">0%</option>
          </select>
        </div>

        {chosen.length > 0 && (
          <div
            className={`px-2 py-0.5 rounded-[4px] border text-[9px] font-bold flex flex-wrap items-center justify-between gap-1 ${
              willFlagTime
                ? "bg-amber-50 border-amber-300 text-amber-950"
                : "bg-[#99A637]/15 border-[#99A637]/50 text-[#010440]"
            }`}
          >
            <span>
              {willFlagTime
                ? `Report Note: EXTRA TIME (+${diff}m) · No block`
                : `Pace OK (${projectedTotal}/${totalAllotted}m)`}
            </span>
            <span className="font-mono font-normal">Prev: {alreadyTaken}m</span>
          </div>
        )}

        {draft.session_outcome !== "COMPLETED" && (
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-1.5">
            <select
              aria-label={`Delay reason for ${t.start_time}`}
              disabled={!canEditEod}
              value={draft.delay_reason_code}
              onChange={(ev) => updateDraftField(t.id, "delay_reason_code", ev.target.value)}
              className="px-2 py-1 border border-slate-200 rounded-[4px] bg-white text-[10px] disabled:bg-slate-100"
            >
              <option value="">Select delay reason...</option>
              {Object.entries(t.dsp_progress.delay_reasons || {}).map(([k, label]) => (
                <option key={k} value={k}>
                  {label}
                </option>
              ))}
            </select>
            <input
              type="text"
              disabled={!canEditEod}
              value={draft.remaining_subtopic}
              onChange={(ev) => updateDraftField(t.id, "remaining_subtopic", ev.target.value)}
              placeholder="Remaining subtopic for next class"
              className="px-2 py-1 border border-slate-200 rounded-[4px] bg-white text-[10px] disabled:bg-slate-100"
            />
          </div>
        )}
      </div>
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
    setEodStudentsCount(savedDraft.students_count);
    setEodSlotRemarks(savedDraft.remarks);
    setEodSelectedLectureIds(savedDraft.dsp_lecture_ids);
    setEodSessionOutcome(savedDraft.session_outcome);
    setEodActualMinutes(savedDraft.actual_minutes);
    setEodPctDelta(savedDraft.progress_pct_delta);
    setEodRemainingSubtopic(savedDraft.remaining_subtopic);
    setEodCoveredTopicKeys(savedDraft.covered_topic_paths);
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
      await apiRequest(`/teacher/dpr-tasks/${eodTask.id}/eod`, {
        method: "POST",
        body: JSON.stringify({
          eod_status: eodSlotStatus,
          topic_name: topicName.trim() || null,
          lecture_no: lectureNo.trim() || null,
          test_name: eodTestName.trim() || null,
          students_count:
            eodStudentsCount.trim() !== "" && !Number.isNaN(Number(eodStudentsCount))
              ? Number(eodStudentsCount)
              : null,
          remarks: eodSlotRemarks.trim() || null,
          ...(eodSelectedLectureIds.length > 0
            ? {
                dsp_lecture_ids: eodSelectedLectureIds,
                session_outcome: eodSessionOutcome,
                actual_minutes:
                  eodActualMinutes.trim() !== "" && !Number.isNaN(Number(eodActualMinutes))
                    ? Math.max(0, Math.min(600, Number(eodActualMinutes)))
                    : undefined,
                progress_pct_delta: Number(eodPctDelta || 100),
                remaining_subtopic: eodRemainingSubtopic.trim() || null,
                covered_topic_paths: eodCoveredTopicKeys,
                delay_reason_code: eodDelayReasonCode || null,
              }
            : {}),
        }),
      });
      setEodTask(null);
      setTopicName("");
      setLectureNo("");
      setEodTestName("");
      setEodStudentsCount("");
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
      const targetTasks = (schedule.tasks || []).filter((t) => t.task_type !== "LUNCH_BREAK");
      const entries = targetTasks.map((t) => {
        const d = eodDrafts[t.id] || makeDefaultDraft(t);
        return {
          dpr_task_id: t.id,
          eod_status: d.eod_status || "COMPLETED",
          topic_name: d.topic_name.trim() || null,
          lecture_no: d.lecture_no.trim() || null,
          test_name: d.test_name.trim() || null,
          students_count:
            d.students_count.trim() !== "" && !Number.isNaN(Number(d.students_count))
              ? Number(d.students_count)
              : null,
          remarks: d.remarks.trim() || null,
          ...(d.dsp_lecture_ids.length > 0
            ? {
                dsp_lecture_ids: d.dsp_lecture_ids,
                session_outcome: d.session_outcome,
                actual_minutes:
                  d.actual_minutes.trim() !== "" && !Number.isNaN(Number(d.actual_minutes))
                    ? Math.max(0, Math.min(600, Number(d.actual_minutes)))
                    : undefined,
                progress_pct_delta: Number(d.progress_pct_delta || 100),
                remaining_subtopic: d.remaining_subtopic.trim() || null,
                covered_topic_paths: d.covered_topic_paths,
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
    setResTask(t);
    setResDrawerErr(null);
    setResType(t.monitoring_log ? "TIMING_ERROR" : "SCHEDULE_ERROR");
    setResReason("");
    setReqStatus(t.monitoring_log?.status || "HELD");
    setReqInTime(t.monitoring_log?.actual_in_time || t.start_time);
    setReqOutTime(t.monitoring_log?.actual_out_time || t.end_time);
    setBanner(null);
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

  const reportableTasks = (schedule?.tasks || []).filter((t) => t.task_type !== "LUNCH_BREAK");
  const eodDoneCount = reportableTasks.filter((t) => Boolean(t.eod_teaching_log)).length;
  const win = schedule?.window;
  const eodWindow = schedule?.eod_window;
  const canEditEod = userHasPermission(user, "teacher_portal") && Boolean(eodWindow?.can_edit_eod);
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
      title="Faculty Home — Schedule & EOD"
      subtitle="Today's classes, Evening DPR submission, past history & direct corrections"
      headerActions={
        <div className="flex items-center gap-1.5 w-full sm:w-auto">
          {canPreviewFaculty && meta && (
            <select
              value={previewFacultyId}
              onChange={(e) => setPreviewFacultyId(Number(e.target.value))}
              className="flex-1 sm:flex-none sm:w-auto px-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white text-[#010440] font-medium sm:max-w-[180px] min-w-0"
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
            className="flex-1 sm:flex-none sm:w-auto px-2.5 py-1.5 text-xs font-medium border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white text-[#010440] tabular-nums"
          />
        </div>
      }
    >
      <div className="w-full space-y-4">
        {/* App-Style Teacher Home Hero */}
        <RoleAppHomeHero
          monogram={getInitialsMonogram(activeFacultyName, activeFacultyCode)}
          avatarUrl={schedule?.is_teacher_owner || !canPreviewFaculty ? user.avatar_url : undefined}
          eyebrow={
            canPreviewFaculty && !schedule?.is_teacher_owner ? "Faculty Schedule Preview" : "Teacher Schedule Home"
          }
          title={activeFacultyName}
          subtitle={`${activeSubject}${activeEmpCode ? ` · EMP ${activeEmpCode}` : ""} · ${formatShortIstDate(date)}`}
          badges={[
            { label: activeCampusCode, accent: "olive" },
            ...(activeFacultyCode ? [{ label: activeFacultyCode, accent: "cobalt" as const }] : []),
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
            <div className="flex flex-wrap items-center gap-1.5 lg:justify-end">
              {(schedule?.is_teacher_owner || !canPreviewFaculty) && (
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
              )}
              {canEditEod && reportableTasks.length > 0 && tab !== "eod" && (
                <button
                  type="button"
                  onClick={() => setTab("eod")}
                  className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-md border-0 bg-[#99A637] hover:bg-[#88942e] text-[#010440] text-xs font-semibold whitespace-nowrap btn-tactile"
                >
                  <ClipboardCheck className="w-3.5 h-3.5" strokeWidth={1.6} />
                  <span>Submit EOD</span>
                </button>
              )}
            </div>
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
                    sub: schedule.summary?.norm_minutes
                      ? `Daily Norm ${formatDurationHours(schedule.summary.norm_minutes / 60)}`
                      : "Verified duty hours",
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
                      ? "Open till 11:59 PM"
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
            {
              label: `Notices (${schedule?.notices_count ?? 0})`,
              icon: <BookOpenCheck className="w-3.5 h-3.5 shrink-0" />,
              active: tab === "notices",
              onClick: () => setTab("notices"),
            },
          ]}
          footerNote={
            win ? (
              <div className="flex flex-wrap items-center justify-between gap-2">
                <div className="flex items-center gap-1.5">
                  {win.is_finalized ? (
                    <Lock className="w-3.5 h-3.5 text-rose-600 shrink-0" />
                  ) : (
                    <CheckCircle2 className="w-3.5 h-3.5 text-[#99A637] shrink-0" />
                  )}
                  <span>
                    Week <strong>{win.week_label}</strong>:{" "}
                    {win.is_finalized ? (
                      <strong className="text-rose-700">Finalized ({win.resolution_deadline_label})</strong>
                    ) : (
                      <span>Resolutions open until <strong>{win.resolution_deadline_label}</strong></span>
                    )}
                  </span>
                </div>
                {eodWindow && (
                  <span className={isLateEodWindow ? "font-semibold text-amber-800" : canEditEod ? "font-semibold text-[#010440]" : "font-semibold text-slate-600"}>
                    EOD ({date}):{" "}
                    {date > todayIst
                      ? `Opens on ${date} (Read-Only Tomorrow)`
                      : isLateEodWindow
                      ? `Open — Late Window (+${lateEodMinutes}m after 12:00 AM, marked Late)`
                      : canEditEod
                      ? `Open till ${eodWindow.eod_deadline_label}`
                      : "Read-Only"}
                  </span>
                )}
              </div>
            ) : undefined
          }
        />

        {schedule?.calendar_day && (
          <div
            className={`px-4 py-2.5 rounded-[4px] border text-xs flex flex-wrap items-center justify-between gap-2 font-medium ${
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
          <div className="px-4 py-2.5 rounded-[4px] border border-[#3B4FBF]/35 bg-[#EEF2FF] text-xs font-semibold text-[#010440] flex flex-wrap items-center justify-between gap-2">
            <span>
              You have {schedule?.open_notices_count} official notice(s) open for acknowledgment or reply/objection within the deadline.
            </span>
            <button
              type="button"
              onClick={() => setTab("notices")}
              className="px-3 py-1 rounded-[4px] bg-[#3B4FBF] hover:bg-[#010440] text-white text-[11px] font-semibold btn-tactile"
            >
              Open Notices &amp; Reply
            </button>
          </div>
        )}

        {paperSummary.pending > 0 && tab !== "papers" && (
          <div
            className={`px-4 py-2.5 rounded-[4px] border text-xs flex flex-wrap items-center justify-between gap-2 ${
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
                  <span className="px-1.5 py-0.5 rounded-[4px] bg-rose-600 text-white text-[10px] font-bold">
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
              className="px-3 py-1 rounded-[4px] bg-[#010440] hover:bg-[#3B4FBF] text-white text-[11px] font-bold whitespace-nowrap btn-tactile"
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
                <p className="text-xs text-slate-500 max-w-md mx-auto">
                  Teachers can view Today ({todayIst}) and Tomorrow&apos;s published timetable ({tomorrowIst}) plus Past History.
                </p>
                <div className="flex justify-center gap-2">
                  <button
                    type="button"
                    onClick={() => selectScheduleDate(todayIst)}
                    className="px-3.5 py-1.5 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile"
                  >
                    Go to Today ({todayIst})
                  </button>
                  <button
                    type="button"
                    onClick={() => setTab("history")}
                    className="px-3.5 py-1.5 rounded-[4px] border border-slate-200 bg-white text-[#010440] text-xs font-semibold btn-tactile"
                  >
                    Past History
                  </button>
                </div>
              </div>
            ) : !schedule || schedule.tasks.length === 0 ? (
              <div className="card-clean rounded-xl p-10 text-center text-sm text-slate-500">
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
                      <strong>Tomorrow ({schedule.schedule_date}) · Published Schedule (Read-Only)</strong>{" "}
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
                      <div className="flex flex-wrap items-center gap-2 text-[11px] font-medium text-slate-600 tabular-nums">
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
                        <span>
                          Lunch Window:{" "}
                          <strong className="text-[#010440]">{schedule.daily_pattern.lunch_window}</strong>
                        </span>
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
                        return (
                          <div
                            key={`${blk.start}-${blk.end}-${bi}`}
                            className={`px-2.5 py-1.5 rounded-[4px] border text-[11px] tabular-nums min-w-0 ${
                              isLunch
                                ? "bg-[#99A637]/15 border-[#99A637]/50 text-[#010440]"
                                : isMornBreak
                                ? "bg-amber-50 border-amber-200 text-amber-900"
                                : isFree
                                ? "bg-slate-50 border-slate-200 text-slate-600"
                                : "bg-[#EEF2FF]/60 border-[#3B4FBF]/30 text-[#010440]"
                            }`}
                          >
                            <div className="font-mono font-bold text-[10px]">
                              {blk.start}–{blk.end} ({blk.minutes}m)
                            </div>
                            <div className="font-medium truncate">
                              {blk.label}
                              {blk.campus_code ? ` · ${blk.campus_code}` : ""}
                            </div>
                          </div>
                        );
                      })}
                    </div>

                    {schedule.daily_pattern.lunch_break_tracking && (
                      <div
                        className={`p-2.5 rounded-lg border text-xs flex flex-wrap items-center justify-between gap-2 ${
                          !schedule.daily_pattern.lunch_break_tracking.enabled
                            ? "bg-slate-50 border-slate-200 text-slate-600"
                            : schedule.daily_pattern.lunch_break_tracking.status === "SHORT_LUNCH" ||
                              schedule.daily_pattern.lunch_break_tracking.status === "MISSED"
                            ? "bg-rose-50 border-rose-200 text-rose-900"
                            : schedule.daily_pattern.lunch_break_tracking.status === "OVERRUN"
                            ? "bg-amber-50 border-amber-300 text-amber-950"
                            : "bg-[#99A637]/12 border-[#99A637]/50 text-[#010440]"
                        }`}
                      >
                        <div className="flex flex-wrap items-center gap-2 min-w-0">
                          <span className="font-bold">Lunch Break Received:</span>
                          {!schedule.daily_pattern.lunch_break_tracking.enabled ? (
                            <span>Automatic wing lunch banner OFF (no LUNCH_BREAK slot assigned).</span>
                          ) : (
                            <>
                              <span className="px-1.5 py-0.5 rounded bg-white/80 border border-slate-200 font-mono text-[10px] font-bold">
                                {schedule.daily_pattern.lunch_break_tracking.mode === "SLOT"
                                  ? "Explicit Slot"
                                  : "Wing Policy"}
                              </span>
                              <span className="tabular-nums">
                                Scheduled:{" "}
                                <strong>
                                  {schedule.daily_pattern.lunch_break_tracking.scheduled_window} (
                                  {schedule.daily_pattern.lunch_break_tracking.scheduled_minutes}m)
                                </strong>
                              </span>
                              {schedule.daily_pattern.lunch_break_tracking.actual_received_minutes !== null && (
                                <span className="tabular-nums">
                                  · Received:{" "}
                                  <strong>
                                    {schedule.daily_pattern.lunch_break_tracking.actual_start}–
                                    {schedule.daily_pattern.lunch_break_tracking.actual_end} (
                                    {schedule.daily_pattern.lunch_break_tracking.actual_received_minutes}m)
                                  </strong>
                                  {schedule.daily_pattern.lunch_break_tracking.is_estimated
                                    ? " (est.)"
                                    : ""}
                                </span>
                              )}
                            </>
                          )}
                        </div>
                        {schedule.daily_pattern.lunch_break_tracking.enabled && (
                          <div className="flex items-center gap-1.5 text-[11px] font-bold shrink-0">
                            {schedule.daily_pattern.lunch_break_tracking.shortfall_minutes > 0 && (
                              <span className="px-2 py-0.5 rounded bg-rose-100 border border-rose-300 text-rose-800">
                                -{schedule.daily_pattern.lunch_break_tracking.shortfall_minutes}m short
                              </span>
                            )}
                            {schedule.daily_pattern.lunch_break_tracking.overrun_minutes > 0 && (
                              <span className="px-2 py-0.5 rounded bg-amber-100 border border-amber-300 text-amber-900">
                                +{schedule.daily_pattern.lunch_break_tracking.overrun_minutes}m extra
                              </span>
                            )}
                            <span className="px-2 py-0.5 rounded bg-white border border-slate-200 text-[#010440]">
                              {schedule.daily_pattern.lunch_break_tracking.status.replaceAll("_", " ")}
                            </span>
                          </div>
                        )}
                      </div>
                    )}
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
                            className={`px-2 py-0.5 rounded-[4px] border text-[10px] font-bold ${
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
                        <span className="text-[11px] text-slate-500">
                          {schedule.penalty_summary.points_per_half_cl} pts ={" "}
                          {schedule.penalty_summary.penalty_cl_step ?? 0.5} CL · Carry-Forward:{" "}
                          {schedule.penalty_summary.carry_forward_enabled !== false ? "ON" : "OFF"}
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
                          className="inline-flex items-center gap-1 px-2.5 py-1 rounded-[4px] border border-slate-200 bg-white hover:border-[#3B4FBF]/45 text-[11px] font-semibold text-[#010440]"
                        >
                          <Download className="w-3 h-3 text-[#3B4FBF]" />
                          CL Notice PDF
                        </button>
                      </div>
                    </div>
                    {schedule.penalty_summary.monthly_ledger?.ca_remarks && (
                      <div className="px-2.5 py-1.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200 text-[11px] text-slate-700">
                        <strong className="text-[#010440]">CA Remark:</strong>{" "}
                        {schedule.penalty_summary.monthly_ledger.ca_remarks}
                      </div>
                    )}
                    <div className="grid grid-cols-2 sm:grid-cols-5 gap-2 tabular-nums">
                      <div className="p-2 rounded-[4px] bg-[#F6F8FA] border border-slate-200">
                        <div className="text-[10px] font-bold uppercase text-[#4B71BF]">Opening Carry</div>
                        <div className="font-mono font-bold text-sm text-[#010440]">
                          {schedule.penalty_summary.opening_carry_forward_points} pts
                        </div>
                      </div>
                      <div className="p-2 rounded-[4px] bg-[#F6F8FA] border border-slate-200">
                        <div className="text-[10px] font-bold uppercase text-[#4B71BF]">This Month</div>
                        <div className="font-mono font-bold text-sm text-[#010440]">
                          {schedule.penalty_summary.month_fault_points} pts
                        </div>
                      </div>
                      <div className="p-2 rounded-[4px] bg-[#F6F8FA] border border-slate-200">
                        <div className="text-[10px] font-bold uppercase text-[#4B71BF]">Gross Total</div>
                        <div className="font-mono font-bold text-sm text-[#010440]">
                          {schedule.penalty_summary.gross_points} pts
                        </div>
                      </div>
                      <div
                        className={`p-2 rounded-[4px] border ${
                          schedule.penalty_summary.projected_cl_deduction > 0
                            ? "bg-rose-50 border-rose-200"
                            : "bg-[#99A637]/10 border-[#99A637]/40"
                        }`}
                      >
                        <div className="text-[10px] font-bold uppercase text-[#4B71BF]">Projected CL</div>
                        <div className="font-mono font-bold text-sm text-[#010440]">
                          {schedule.penalty_summary.projected_cl_deduction} CL
                        </div>
                      </div>
                      <div className="p-2 rounded-[4px] bg-[#F6F8FA] border border-slate-200">
                        <div className="text-[10px] font-bold uppercase text-[#4B71BF]">Carry Forward</div>
                        <div className="font-mono font-bold text-sm text-[#010440]">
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
                              <span className="font-mono text-slate-500 mr-1.5">{pe.entry_date}</span>
                              <span className="font-semibold text-[#010440]">{pe.rule_name}</span>
                              {pe.reason && <span className="text-slate-500 ml-1">— {pe.reason}</span>}
                            </div>
                            <span
                              className={`px-1.5 py-0.5 rounded font-mono font-bold border ${
                                pe.status === "WAIVED"
                                  ? "bg-slate-100 border-slate-200 text-slate-500 line-through"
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

                {dspDrawerOpen && (
                  <SideDrawer
                    open={dspDrawerOpen}
                    onClose={() => setDspDrawerOpen(false)}
                    title="My Lecture Plan (DSP) & Verification Table"
                    subtitle="Week-by-week plan allotted by Academy Head. Compare allotted vs taken time and see match/flag status."
                    widthClass="max-w-3xl"
                  >
                    <div className="space-y-4 text-xs">
                      <div className="space-y-3">
                        <div className="text-[11px] font-bold text-[#010440]">
                          Active Master Plans ({dspPlans.length})
                        </div>
                        {dspPlans.length === 0 ? (
                          <div className="p-3 rounded-[4px] bg-[#F6F8FA] border border-slate-200 text-[11px] text-slate-500">
                            Academy Head has not published an active Master Lecture Plan for your wing yet.
                          </div>
                        ) : (
                          <div className="space-y-3 max-h-[55vh] overflow-y-auto ocs-scroll">
                            {dspPlans.map((p) => (
                              <div
                                key={p.id}
                                className="border border-slate-200 rounded-[4px] bg-white overflow-hidden"
                              >
                                <div className="px-3 py-2 bg-[#010440] text-white flex flex-wrap items-center justify-between gap-2">
                                  <div>
                                    <div className="font-semibold text-xs">
                                      {p.batch_display} · {p.subject} — {p.title}
                                    </div>
                                    <div className="text-[10px] text-[#CCD3D9] font-mono">
                                      Start: {p.start_date}
                                      {p.owner_faculty_code ? ` · Teacher: ${p.owner_faculty_code}` : ""}
                                      {p.target_end_date ? ` · Target: ${p.target_end_date}` : ""}
                                      {p.forecast_end_date ? ` · Forecast: ${p.forecast_end_date}` : ""}
                                    </div>
                                  </div>
                                  <div className="flex items-center gap-1.5 text-[10px] font-mono font-bold">
                                    <span className="px-2 py-0.5 rounded-[4px] bg-white/15 text-white">
                                      {p.completed_lectures ?? 0}/{p.total_lectures} done
                                    </span>
                                    {(p.flagged_lectures ?? 0) > 0 && (
                                      <span className="px-2 py-0.5 rounded-[4px] bg-rose-100 text-rose-800">
                                        {p.flagged_lectures} Flagged
                                      </span>
                                    )}
                                  </div>
                                </div>
                                <div className="sm:hidden divide-y divide-slate-100">
                                  {(p.lectures || []).map((l) => {
                                    const vStat = l.verify_status || "PENDING";
                                    const varMin = l.time_variance_minutes ?? 0;
                                    return (
                                      <div key={`m-${l.id}`} className="p-3 space-y-1.5 text-[11px]">
                                        <div className="flex items-start justify-between gap-2">
                                          <div className="min-w-0">
                                            <span className="font-mono font-bold text-[#3B4FBF] mr-1.5">
                                              W{l.week_no ?? 1} · L{l.lecture_no}
                                            </span>
                                            <strong className="text-[#010440]">
                                              {l.lecture_name || l.topic_name}
                                            </strong>
                                          </div>
                                          <span
                                            className={`px-1.5 py-0.5 rounded-[4px] border text-[10px] font-bold shrink-0 ${
                                              vStat === "FLAGGED"
                                                ? "bg-rose-50 border-rose-300 text-rose-800"
                                                : vStat === "MATCHED"
                                                  ? "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                                                  : "bg-[#F6F8FA] border-slate-200 text-slate-500"
                                            }`}
                                          >
                                            {vStat}
                                          </span>
                                        </div>
                                        {l.topics && l.topics.length > 0 && (
                                          <div className="space-y-0.5 pl-1">
                                            {flattenTopicTreeIndented(l.topics).map((nd, ti) => (
                                              <div
                                                key={ti}
                                                style={{ paddingLeft: `${nd.depth * 10}px` }}
                                                className={`text-[10px] ${
                                                  nd.depth === 0
                                                    ? "font-semibold text-[#010440]"
                                                    : "text-slate-600"
                                                }`}
                                              >
                                                {nd.depth > 0 ? "↳ " : ""}
                                                {nd.label}
                                              </div>
                                            ))}
                                          </div>
                                        )}
                                        <div className="flex flex-wrap items-center gap-x-3 gap-y-1 font-mono text-[10px] text-slate-600 pt-0.5 tabular-nums">
                                          <span>Allotted: {l.planned_sessions ?? 1}c · {l.planned_minutes ?? 80}m</span>
                                          <span>Taken: {l.actual_sessions_count ?? 0}c · {l.actual_minutes_spent ?? 0}m</span>
                                          <span
                                            className={
                                              varMin > 0
                                                ? "text-rose-700 font-bold"
                                                : varMin < 0
                                                  ? "text-[#495113] font-bold"
                                                  : ""
                                            }
                                          >
                                            Var: {l.actual_minutes_spent ? `${varMin > 0 ? "+" : ""}${varMin}m` : "—"}
                                          </span>
                                        </div>
                                        {l.flag_reason && (
                                          <div className="text-[10px] text-rose-700 font-semibold">
                                            {l.flag_reason}
                                          </div>
                                        )}
                                      </div>
                                    );
                                  })}
                                </div>
                                <div className="hidden sm:block overflow-x-auto ocs-scroll">
                                  <table className="w-full min-w-[560px] text-[11px] text-left tabular-nums">
                                    <thead className="bg-[#F6F8FA] text-[#010440] border-b border-slate-200">
                                      <tr>
                                        <th className="px-2.5 py-1.5">Wk · Lec</th>
                                        <th className="px-2.5 py-1.5">Topic / Subtopic</th>
                                        <th className="px-2.5 py-1.5">Allotted</th>
                                        <th className="px-2.5 py-1.5">Taken</th>
                                        <th className="px-2.5 py-1.5">Var</th>
                                        <th className="px-2.5 py-1.5">Verify</th>
                                      </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100">
                                      {(p.lectures || []).map((l) => {
                                        const vStat = l.verify_status || "PENDING";
                                        const varMin = l.time_variance_minutes ?? 0;
                                        return (
                                          <tr key={l.id} className="hover:bg-[#F6F8FA]">
                                            <td className="px-2.5 py-1.5 font-mono whitespace-nowrap">
                                              W{l.week_no ?? 1} · L{l.lecture_no}
                                            </td>
                                            <td className="px-2.5 py-1.5">
                                              <div className="font-semibold text-[#010440]">
                                                {l.lecture_name || l.topic_name}
                                              </div>
                                              {l.topics && l.topics.length > 0 ? (
                                                <div className="space-y-0.5 mt-0.5">
                                                  {flattenTopicTreeIndented(l.topics).map((nd, ti) => (
                                                    <div
                                                      key={ti}
                                                      style={{ paddingLeft: `${nd.depth * 10}px` }}
                                                      className={`text-[10px] ${
                                                        nd.depth === 0
                                                          ? "font-semibold text-[#010440]"
                                                          : "text-slate-600"
                                                      }`}
                                                    >
                                                      {nd.depth > 0 ? "↳ " : ""}
                                                      {nd.label}
                                                    </div>
                                                  ))}
                                                </div>
                                              ) : (
                                                l.subtopic && (
                                                  <div className="text-[10px] text-slate-500">
                                                    {l.subtopic}
                                                  </div>
                                                )
                                              )}
                                            </td>
                                            <td className="px-2.5 py-1.5 font-mono whitespace-nowrap">
                                              {l.planned_sessions ?? 1}s · {l.planned_minutes ?? 80}m
                                            </td>
                                            <td className="px-2.5 py-1.5 font-mono whitespace-nowrap">
                                              {l.actual_sessions_count ?? 0}s · {l.actual_minutes_spent ?? 0}m
                                            </td>
                                            <td
                                              className={`px-2.5 py-1.5 font-mono font-bold whitespace-nowrap ${
                                                varMin > 0
                                                  ? "text-rose-700"
                                                  : varMin < 0
                                                    ? "text-[#495113]"
                                                    : "text-slate-500"
                                              }`}
                                            >
                                              {l.actual_minutes_spent ? `${varMin > 0 ? "+" : ""}${varMin}m` : "—"}
                                            </td>
                                            <td className="px-2.5 py-1.5 whitespace-nowrap">
                                              <span
                                                className={`px-1.5 py-0.5 rounded-[4px] border text-[10px] font-bold ${
                                                  vStat === "FLAGGED"
                                                    ? "bg-rose-50 border-rose-300 text-rose-800"
                                                    : vStat === "MATCHED"
                                                      ? "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                                                      : "bg-[#F6F8FA] border-slate-200 text-slate-500"
                                                }`}
                                              >
                                                {vStat}
                                              </span>
                                              {l.flag_reason && (
                                                <div className="text-[9px] text-rose-700 mt-0.5">
                                                  {l.flag_reason}
                                                </div>
                                              )}
                                            </td>
                                          </tr>
                                        );
                                      })}
                                    </tbody>
                                  </table>
                                </div>
                              </div>
                            ))}
                          </div>
                        )}
                      </div>

                      {dspPlans.length > 0 && (
                        <form
                          onSubmit={handleSubmitDspRevisionRequest}
                          className="pt-3 border-t border-slate-200 space-y-2.5"
                        >
                          <div className="text-[11px] font-bold text-[#010440]">
                            Request Revision / Extra Session (To Academy Head)
                          </div>
                          <select
                            required
                            value={crPlanId}
                            onChange={(e) => {
                              setCrPlanId(Number(e.target.value));
                              setCrLectureId("");
                            }}
                            className="w-full px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white"
                          >
                            {dspPlans.map((p) => (
                              <option key={p.id} value={p.id}>
                                {p.batch_display} · {p.subject} — {p.title}
                              </option>
                            ))}
                          </select>
                          <select
                            value={crLectureId}
                            onChange={(e) => setCrLectureId(e.target.value)}
                            className="w-full px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white"
                          >
                            <option value="">Entire plan (or pick specific lecture)</option>
                            {(dspPlans.find((p) => p.id === crPlanId)?.lectures || []).map((l) => (
                              <option key={l.id} value={l.id}>
                                L{l.lecture_no} · {l.topic_name} ({l.status || "PENDING"})
                              </option>
                            ))}
                          </select>
                          <div className="grid grid-cols-2 gap-2">
                            <select
                              value={crType}
                              onChange={(e) =>
                                setCrType(
                                  e.target.value as "EXTENSION" | "REORDER" | "PACE_ADJUST" | "OTHER"
                                )
                              }
                              className="px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white"
                            >
                              <option value="EXTENSION">Extra Session Needed</option>
                              <option value="PACE_ADJUST">Pace Adjustment</option>
                              <option value="REORDER">Reorder Topics</option>
                              <option value="OTHER">Other</option>
                            </select>
                            <input
                              type="number"
                              min={1}
                              max={20}
                              value={crExtraSessions}
                              onChange={(e) => setCrExtraSessions(e.target.value)}
                              placeholder="Extra sessions"
                              className="px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white font-mono"
                            />
                          </div>
                          <textarea
                            required
                            rows={2}
                            value={crReason}
                            onChange={(e) => setCrReason(e.target.value)}
                            placeholder="Explain why revision/extra session is needed..."
                            className="w-full px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white"
                          />
                          <button
                            type="submit"
                            disabled={dspSaving}
                            className="w-full px-3 py-2 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold disabled:opacity-60"
                          >
                            {dspSaving ? "Sending..." : "Send Request to Academy Head"}
                          </button>
                        </form>
                      )}

                      {dspRequests.length > 0 && (
                        <div className="pt-3 border-t border-slate-200 space-y-1.5">
                          <div className="text-[11px] font-bold text-[#010440]">
                            Your Recent Requests ({dspRequests.length})
                          </div>
                          {dspRequests.slice(0, 6).map((rq) => (
                            <div
                              key={rq.id}
                              className="p-2 rounded-[4px] border border-slate-200 bg-white flex items-center justify-between gap-2 text-[11px]"
                            >
                              <div className="min-w-0">
                                <div className="font-semibold truncate">
                                  {rq.plan_label}
                                  {rq.lecture_label ? ` · ${rq.lecture_label}` : ""}
                                </div>
                                <div className="text-slate-500 truncate">{rq.reason}</div>
                              </div>
                              <span
                                className={`px-1.5 py-0.5 rounded border text-[10px] font-bold shrink-0 ${
                                  rq.status === "APPROVED"
                                    ? "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                                    : rq.status === "REJECTED"
                                      ? "bg-rose-50 border-rose-200 text-rose-800"
                                      : "bg-amber-50 border-amber-200 text-amber-900"
                                }`}
                              >
                                {rq.status}
                              </span>
                            </div>
                          ))}
                        </div>
                      )}
                    </div>
                  </SideDrawer>
                )}

                {schedule.is_teacher_owner && (
                  <div className="card-clean rounded-xl p-3 bg-white flex flex-wrap items-center justify-between gap-2 text-xs">
                    <div className="flex items-center gap-2">
                      <BookOpenCheck className="w-4 h-4 text-[#3B4FBF] shrink-0" />
                      <div>
                        <div className="font-bold text-[#010440]">My Lecture Plan (DSP)</div>
                        <div className="text-[11px] text-slate-500">
                          View Academy Head&apos;s Master Plan, weekly targets &amp; request extra sessions if needed.
                        </div>
                      </div>
                    </div>
                    <button
                      type="button"
                      onClick={() => {
                        setDspDrawerOpen(true);
                        void loadTeacherDspPlans();
                      }}
                      className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold whitespace-nowrap btn-tactile"
                    >
                      Open My Plan
                    </button>
                  </div>
                )}

                <div className="card-clean rounded-md px-3.5 py-2.5 bg-white flex flex-wrap items-center justify-between gap-2 text-xs">
                  <div className="inline-flex items-center gap-1.5 font-semibold text-[#010440]">
                    <span>Daily Timetable</span>
                    <InfoHint text="Submit EOD Topic or Resolution after each slot's end time." />
                    <span className="font-mono text-[11px] text-slate-500 font-normal">
                      · {schedule.tasks.length} slots
                    </span>
                  </div>
                  {schedule.faculty && !schedule.future_locked && (
                    <div className="no-print flex items-center gap-1.5">
                      <button
                        type="button"
                        onClick={() => void handlePdfDownload("timetable_daily")}
                        title="Download 1-page printable rectangular Daily Timetable PDF"
                        className="inline-flex items-center gap-1 px-2.5 py-1 rounded-[4px] border-0 bg-[#99A637] hover:bg-[#88942e] text-[#010440] text-[11px] font-bold whitespace-nowrap btn-tactile"
                      >
                        <Download className="w-3 h-3" />
                        Day PDF
                      </button>
                      <button
                        type="button"
                        onClick={() => void handlePdfDownload("full")}
                        title="Download Complete DPR, Notices & Resolution Audit PDF"
                        className="inline-flex items-center gap-1 px-2.5 py-1 rounded-[4px] border border-slate-200 bg-white hover:border-[#3B4FBF]/45 text-[#010440] text-[11px] font-semibold whitespace-nowrap btn-tactile"
                      >
                        <Download className="w-3 h-3 text-[#3B4FBF]" />
                        Full PDF
                      </button>
                    </div>
                  )}
                </div>

                {/* Mobile App Timeline Feed (Zero horizontal scroll needed on mobile phones) */}
                <div className="md:hidden space-y-2.5">
                  {schedule.tasks.map((t) => {
                    const clash = t.has_fac_clash || t.has_room_clash || Boolean(t.has_batch_clash);
                    const latestObj = t.objections?.[0];
                    const isBreak = t.task_type === "LUNCH_BREAK";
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
                          <div className="inline-flex items-center gap-1.5 font-mono text-xs font-bold text-[#3B4FBF] tabular-nums">
                            <Clock className="w-3.5 h-3.5 shrink-0" />
                            <span>
                              {t.start_time}–{t.end_time}
                            </span>
                            <span className="text-[10px] font-normal text-slate-500">
                              ({t.duration_minutes}m)
                            </span>
                          </div>
                          <div className="flex items-center gap-1">
                            {isLiveSlot && (
                              <span className="px-1.5 py-0.5 rounded bg-[#99A637] text-[#010440] text-[10px] font-semibold">
                                Live
                              </span>
                            )}
                            <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200 text-[10px] font-semibold text-[#010440]">
                              <MapPin className="w-2.5 h-2.5 text-[#4B71BF] shrink-0" />
                              {t.campus_code}
                              {t.room_no ? ` · ${t.room_no}` : ""}
                            </span>
                          </div>
                        </div>

                        <div className="cell-2line text-xs text-[#010440] flex flex-wrap items-center gap-1.5">
                          <span
                            className="inline-flex px-1.5 py-0.5 rounded-[4px] border text-[10px] font-bold text-[#010440]"
                            style={{
                              backgroundColor: resolveTaskColorTokens(t.task_type, t.task_color).badgeBg,
                              borderColor: resolveTaskColorTokens(t.task_type, t.task_color).badgeBorder,
                            }}
                          >
                            {t.task_label || t.task_type}
                          </span>
                          {t.is_substitute_duty && (
                            <span className="inline-flex items-center gap-1 px-1.5 py-0.5 rounded-[4px] bg-[#99A637]/25 border border-[#99A637] text-[10px] font-bold text-[#010440]">
                              <UserCheck className="w-3 h-3" />
                              Covering for {t.covering_for_code || t.covering_for_name || "Colleague"}
                            </span>
                          )}
                          {t.batch_display || t.short_class_label ? (
                            <span className="text-slate-600">
                              {t.batch_display || t.short_class_label}
                            </span>
                          ) : null}
                        </div>

                        <div className="flex flex-wrap items-center gap-1.5 text-[10px]">
                          {t.monitoring_log ? (
                            <span
                              className={`px-2 py-0.5 rounded-[4px] border font-semibold ${
                                floorOk
                                  ? "bg-[#99A637]/15 border-[#99A637]/50 text-[#010440]"
                                  : floorIssue
                                  ? "bg-rose-50 border-rose-200 text-rose-800"
                                  : "bg-amber-50 border-amber-200 text-amber-900"
                              }`}
                            >
                              {t.monitoring_log.status} · {t.monitoring_log.actual_in_time || "—"} (
                              {t.monitoring_log.credit_minutes}m)
                            </span>
                          ) : !isBreak ? (
                            <span className="px-2 py-0.5 rounded-[4px] bg-amber-50 border border-amber-200 font-semibold text-amber-900">
                              Pending Floor Log
                            </span>
                          ) : null}

                          {!isBreak &&
                            (t.eod_teaching_log ? (
                              <span
                                className={`px-2 py-0.5 rounded-[4px] border font-bold ${
                                  getEodMeta(t.eod_teaching_log.eod_status).badgeClass
                                }`}
                              >
                                EOD: {getEodMeta(t.eod_teaching_log.eod_status).label}
                              </span>
                            ) : (
                              <span className="px-2 py-0.5 rounded-[4px] bg-slate-100 border border-slate-200 font-semibold text-slate-600">
                                Pending EOD
                              </span>
                            ))}

                          {latestObj && (
                            <span className="px-2 py-0.5 rounded-[4px] bg-indigo-50 border border-indigo-200 font-bold text-[#3B4FBF]">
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
                              className={`px-2 py-0.5 rounded-[4px] border font-semibold text-left ${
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
                              <span className="px-2 py-0.5 rounded-[4px] border border-slate-200 bg-[#F6F8FA] text-[10px] text-slate-600">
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
                                className="flex-1 inline-flex items-center justify-center gap-1.5 px-2.5 py-1.5 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold whitespace-nowrap btn-tactile"
                              >
                                <BookOpenCheck className="w-3.5 h-3.5 shrink-0" />
                                {t.eod_teaching_log ? "Edit EOD" : "Log EOD"}
                              </button>
                            ) : (
                              <span className="flex-1 inline-flex items-center justify-center gap-1 px-2.5 py-1.5 rounded-[4px] border border-slate-200 bg-[#F6F8FA] text-[11px] font-semibold text-slate-500">
                                <Lock className="w-3 h-3" /> EOD Locked
                              </span>
                            )}
                            <button
                              type="button"
                              disabled={!slotAllowRes}
                              title={t.resolution_block_reason || "Request correction"}
                              onClick={() => openResolutionModal(t)}
                              className="flex-1 inline-flex items-center justify-center gap-1.5 px-2.5 py-1.5 rounded-[4px] border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-[#010440] text-xs font-semibold whitespace-nowrap btn-tactile disabled:opacity-50 disabled:cursor-not-allowed"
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
                <div className="hidden md:block card-clean rounded-md overflow-hidden bg-white">
                  <div className="overflow-x-auto ocs-scroll">
                    <table className="w-full text-xs text-left tabular-nums">
                    <thead className="bg-[#010440] text-white text-[11px] font-medium">
                      <tr>
                        <th className="px-2.5 py-2 whitespace-nowrap">Time</th>
                        <th className="px-2.5 py-2">Location</th>
                        <th className="px-2.5 py-2">Task &amp; Batch</th>
                        <th className="px-2.5 py-2">Floor Status</th>
                        <th className="px-2.5 py-2">EOD Summary</th>
                        <th className="px-2.5 py-2">Resolution</th>
                        <th className="px-2.5 py-2 text-right whitespace-nowrap">Actions</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-[#CCD3D9]/60">
                      {schedule.tasks.map((t) => {
                        const clash = t.has_fac_clash || t.has_room_clash || Boolean(t.has_batch_clash);
                        const latestObj = t.objections?.[0];
                        const isBreak = t.task_type === "LUNCH_BREAK";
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
                              <span className="inline-flex items-center gap-1 font-mono font-bold text-[#3B4FBF]">
                                <Clock className="w-3 h-3 shrink-0" />
                                {t.start_time}–{t.end_time}
                              </span>
                              <span className="text-[10px] text-slate-500 ml-1">
                                ({t.duration_minutes}m)
                              </span>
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
                                  className="inline-flex px-1.5 py-0.5 rounded-[4px] border text-[10px] font-semibold text-[#010440] mr-1"
                                  style={{
                                    backgroundColor: resolveTaskColorTokens(t.task_type, t.task_color).badgeBg,
                                    borderColor: resolveTaskColorTokens(t.task_type, t.task_color).badgeBorder,
                                  }}
                                >
                                  {t.task_label || t.task_type}
                                </span>
                                <span className="text-slate-600">
                                  {t.batch_display || t.short_class_label || "—"}
                                </span>
                                {t.is_substitute_duty && (
                                  <span className="ml-1 inline-flex items-center gap-0.5 px-1.5 py-0.2 rounded bg-[#99A637]/25 border border-[#99A637] text-[#010440] text-[10px] font-bold">
                                    <UserCheck className="w-2.5 h-2.5" />
                                    Covering {t.covering_for_code || t.covering_for_name || "Sub"}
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
                                        className="px-1.5 py-0.5 rounded-[4px] bg-[#EEF2FF] hover:bg-[#3B4FBF] text-[#3B4FBF] hover:text-white border border-[#3B4FBF]/30 text-[10px] font-bold whitespace-nowrap btn-tactile"
                                      >
                                        Select Lecture / Topic
                                      </button>
                                    )}
                                  </div>
                                ) : (
                                  !isBreak &&
                                  (schedule.teacher_dsp_plans?.length || 0) > 0 && (
                                    <div className="mt-0.5 text-[10px] text-slate-500">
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

                            <td className="px-3 py-2 whitespace-nowrap">
                              {isBreak ? (
                                <span className="text-slate-400">Break Window</span>
                              ) : t.monitoring_log ? (
                                <span
                                  className={`inline-flex items-center gap-1 px-2 py-0.5 rounded-[4px] border text-[11px] font-semibold ${
                                    floorOk
                                      ? "bg-[#99A637]/15 border-[#99A637]/50 text-[#010440]"
                                      : floorIssue
                                      ? "bg-rose-50 border-rose-200 text-rose-800"
                                      : "bg-amber-50 border-amber-200 text-amber-900"
                                  }`}
                                >
                                  {t.monitoring_log.status} · {t.monitoring_log.actual_in_time || "—"} (
                                  {t.monitoring_log.credit_minutes}m)
                                </span>
                              ) : (
                                <span className="px-2 py-0.5 rounded-[4px] bg-amber-50 border border-amber-200 text-[11px] font-semibold text-amber-900">
                                  Pending Floor Log
                                </span>
                              )}
                            </td>

                            <td className="px-3 py-2">
                              {isBreak ? (
                                <span className="text-slate-400">—</span>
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
                                <span className="px-2 py-0.5 rounded-[4px] bg-amber-50 border border-amber-200 text-[10px] font-semibold text-amber-900 whitespace-nowrap">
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
                                <span className="text-slate-400">—</span>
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
                                    className="inline-flex items-center gap-1 px-2.5 py-1 rounded-[4px] border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-[#010440] text-[11px] font-semibold whitespace-nowrap btn-tactile disabled:opacity-50 disabled:cursor-not-allowed"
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
                                      className="inline-flex items-center gap-1 px-2.5 py-1 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-[11px] font-semibold whitespace-nowrap btn-tactile"
                                    >
                                      <BookOpenCheck className="w-3 h-3" />
                                      {t.eod_teaching_log ? "Edit EOD" : "Log EOD"}
                                    </button>
                                  ) : (
                                    <span className="inline-flex items-center gap-1 px-2 py-1 rounded-[4px] border border-slate-200 bg-[#F6F8FA] text-[10px] font-semibold text-slate-500">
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
              <div className="bg-[#010440] text-white px-4 py-3 flex flex-wrap items-center justify-between gap-2">
                <div>
                  <h3 className="text-sm font-semibold">
                    Time Table cum DPR (Daily Progress Report)
                  </h3>
                  <p className="text-[11px] text-slate-300">
                    Schedule columns are pre-filled automatically — complete only the highlighted Status @ EOD &amp; Details cells
                  </p>
                </div>
                <div className="flex items-center gap-1.5">
                  <span className="px-2.5 py-1 rounded-[4px] bg-[#99A637] text-[#010440] text-[11px] font-bold whitespace-nowrap">
                    Status = Present
                  </span>
                </div>
              </div>

              <div className="p-3.5 sm:p-4 grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3 text-xs bg-[#F6F8FA] border-b border-slate-200">
                <div>
                  <div className="text-[10px] uppercase text-slate-500 font-bold">Faculty Code</div>
                  <div className="font-mono font-bold text-[#3B4FBF]">
                    {schedule?.faculty?.faculty_code || "—"}
                  </div>
                </div>
                <div className="sm:col-span-2 lg:col-span-2 min-w-0">
                  <div className="text-[10px] uppercase text-slate-500 font-bold">Faculty &amp; Department</div>
                  <div className="font-semibold text-[#010440] truncate">
                    {schedule?.faculty?.name || user.name} · Department of{" "}
                    {schedule?.faculty?.department || schedule?.faculty?.subject || "Academic"}
                  </div>
                </div>
                <div>
                  <div className="text-[10px] uppercase text-slate-500 font-bold">Home Wing</div>
                  <div className="font-semibold text-[#010440]">
                    {schedule?.faculty?.home_campus?.code || "PCP"}
                  </div>
                </div>
                <div>
                  <div className="text-[10px] uppercase text-slate-500 font-bold">Date &amp; Day</div>
                  <div className="font-mono font-bold text-[#010440] truncate">
                    {date} ({schedule?.window?.day_name || "Day"})
                  </div>
                </div>
                <div>
                  <div className="text-[10px] uppercase text-slate-500 font-bold">Edit Window</div>
                  <div
                    className={`font-bold ${
                      isLateEodWindow
                        ? "text-amber-800"
                        : canEditEod
                          ? "text-[#010440]"
                          : "text-slate-600"
                    }`}
                  >
                    {isLateEodWindow
                      ? `Late (+${lateEodMinutes}m) · Allowed`
                      : canEditEod
                        ? "Open Till 11:59 PM"
                        : "Future Date"}
                  </div>
                </div>
              </div>

              <div className="px-4 py-2.5 flex flex-wrap items-center justify-between gap-2 text-xs border-b border-slate-200/60">
                <div className="flex flex-wrap items-center gap-1.5">
                  <span className="px-2 py-0.5 rounded-[4px] border border-[#010440]/20 bg-[#F6F8FA] text-[#010440] text-[11px] font-bold tabular-nums whitespace-nowrap shrink-0">
                    Saved EOD: {eodDoneCount}/{reportableTasks.length}
                  </span>
                  {EOD_STATUS_OPTIONS.map((opt) => {
                    const count = reportableTasks.filter(
                      (t) => eodDrafts[t.id]?.eod_status === opt.value
                    ).length;
                    return (
                      <span
                        key={opt.value}
                        className={`px-2 py-0.5 rounded-[4px] border text-[11px] font-bold tabular-nums whitespace-nowrap shrink-0 ${opt.badgeClass}`}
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
                            updated[t.id] = { ...base, eod_status: "COMPLETED" };
                          }
                          return updated;
                        });
                      }}
                      className="px-2.5 py-1 rounded-[4px] border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-[#010440] text-[11px] font-semibold whitespace-nowrap shrink-0 btn-tactile"
                    >
                      Mark All Completed
                    </button>
                  )}
                  {isLateEodWindow && canEditEod && (
                    <span className="inline-flex items-center gap-1 text-[11px] font-bold text-amber-800 bg-amber-50 border border-amber-300 px-2 py-0.5 rounded-[4px] whitespace-nowrap">
                      Late after 12 AM (+{lateEodMinutes}m) — Marked Late &amp; DPR_PENDING
                    </span>
                  )}
                  {!canEditEod && (
                    <span className="inline-flex items-center gap-1 text-[11px] font-bold text-slate-600 whitespace-nowrap">
                      <Lock className="w-3.5 h-3.5 shrink-0" />
                      Opens on {date}.
                    </span>
                  )}
                </div>
              </div>
            </div>

            {busy && !schedule ? (
              <LoadingState label="Loading Time Table cum DPR sheet..." compact />
            ) : reportableTasks.length === 0 ? (
              <div className="card-clean rounded-xl p-8 text-center text-sm text-slate-500">
                No classes or duties assigned on {date}. Choose a scheduled date to fill the evening DPR.
              </div>
            ) : (
              <>
                {/* Desktop Official DPR Excel Sheet Layout:
                    Time | Task | Campus | Room No. | Day | Scheduled (Pre-filled) + Status @ EOD | Details (Fillable Blank Cells) */}
                <div className="hidden md:block card-clean rounded-xl overflow-hidden">
                  <div className="overflow-x-auto ocs-scroll">
                    <table className="w-full text-xs text-left tabular-nums border-collapse">
                      <thead className="bg-[#010440] text-white text-[11px] font-medium">
                        <tr>
                          <th className="px-2 py-2 whitespace-nowrap border-r border-white/10">Time</th>
                          <th className="px-2 py-2 whitespace-nowrap border-r border-white/10">Task</th>
                          <th className="px-2 py-2 whitespace-nowrap border-r border-white/10">Wing</th>
                          <th className="px-2 py-2 whitespace-nowrap border-r border-white/10">Room</th>
                          <th className="px-2 py-2 whitespace-nowrap border-r border-white/10">Day</th>
                          <th className="px-2 py-2 border-r border-white/10">Scheduled</th>
                          <th className="px-2 py-2 bg-[#3B4FBF] text-white border-r border-white/15">
                            Status @ EOD
                          </th>
                          <th className="px-2.5 py-2 bg-[#3B4FBF] text-white">
                            Details (Topic / Lect / Test / Std)
                          </th>
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-[#CCD3D9]/80 bg-white">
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
                          const isBlankFill =
                            !t.eod_teaching_log &&
                            !draft.topic_name.trim() &&
                            !draft.lecture_no.trim() &&
                            !draft.test_name.trim() &&
                            !draft.remarks.trim();

                          return (
                            <tr key={t.id} className="align-top hover:bg-[#F6F8FA]/60">
                              <td className="px-2 py-2 font-mono font-bold text-[#010440] bg-[#F6F8FA]/70 border-r border-slate-200/70 whitespace-nowrap">
                                {t.start_time}–{t.end_time}
                              </td>
                              <td className="px-2 py-2 font-semibold text-[#3B4FBF] bg-[#F6F8FA]/70 border-r border-slate-200/70 whitespace-nowrap">
                                {taskShort}
                              </td>
                              <td className="px-2 py-2 font-mono font-semibold text-[#010440] bg-[#F6F8FA]/70 border-r border-slate-200/70 whitespace-nowrap">
                                {t.campus_code || "—"}
                              </td>
                              <td className="px-2 py-2 font-mono text-[#010440] bg-[#F6F8FA]/70 border-r border-slate-200/70 whitespace-nowrap">
                                {t.room_no || "COMMON"}
                              </td>
                              <td className="px-2 py-2 text-slate-700 bg-[#F6F8FA]/70 border-r border-slate-200/70 whitespace-nowrap">
                                {dayLabel}
                              </td>
                              <td className="px-2 py-2 font-medium text-[#010440] bg-[#F6F8FA]/70 border-r border-slate-200">
                                <div className="cell-2line max-w-[135px]">
                                  {t.batch_display || t.short_class_label || t.subject || "—"}
                                </div>
                                {t.is_substitute_duty && (
                                  <div className="mt-0.5 text-[9px] font-bold text-[#3B4FBF]">
                                    Sub for {t.covering_for_code || t.covering_for_name || "Colleague"}
                                  </div>
                                )}
                              </td>
                              <td
                                className={`px-2 py-2 border-r border-slate-200 ${
                                  canEditEod && isBlankFill ? "bg-amber-50/60" : "bg-white"
                                }`}
                              >
                                <select
                                  aria-label={`Status at EOD for ${t.start_time}`}
                                  disabled={!canEditEod}
                                  value={draft.eod_status}
                                  onChange={(ev) =>
                                    updateDraftField(t.id, "eod_status", ev.target.value as EodStatus)
                                  }
                                  className="w-full max-w-[140px] px-2 py-1.5 text-xs font-semibold rounded-[4px] border border-slate-300 focus:border-[#3B4FBF] bg-white disabled:bg-slate-100 disabled:text-slate-500 disabled:cursor-not-allowed"
                                >
                                  {EOD_STATUS_OPTIONS.map((opt) => (
                                    <option key={opt.value} value={opt.value}>
                                      {opt.label}
                                    </option>
                                  ))}
                                </select>
                              </td>
                              <td
                                className={`px-2.5 py-2 min-w-[210px] ${
                                  canEditEod && isBlankFill ? "bg-amber-50/50" : "bg-white"
                                }`}
                              >
                                <div className="space-y-1.5">
                                  {renderDailyDspPicker(t, draft)}
                                  {t.dsp_progress && (t.dsp_progress.selectable_lectures?.length || 0) === 0 && (
                                    <div className="px-2 py-1 rounded-[4px] bg-[#EEF2FF]/70 border border-[#3B4FBF]/25 text-[10px] font-semibold text-[#010440] flex flex-wrap items-center justify-between gap-1">
                                      <span>
                                        DSP Target L{t.dsp_progress.target_lecture_no}:{" "}
                                        {t.dsp_progress.target_topic || "Planned Lecture"}
                                      </span>
                                      <span className="font-mono text-[#3B4FBF]">
                                        Done L{t.dsp_progress.completed_lecture_no}/{t.dsp_progress.total_lectures}
                                      </span>
                                    </div>
                                  )}
                                  <input
                                    type="text"
                                    disabled={!canEditEod}
                                    value={draft.topic_name}
                                    onChange={(ev) =>
                                      updateDraftField(t.id, "topic_name", ev.target.value)
                                    }
                                    placeholder="Fill Topic / Syllabus / Class Work Done today..."
                                    className="w-full px-2.5 py-1.5 text-xs border border-slate-300 focus:border-[#3B4FBF] rounded-[4px] bg-white disabled:bg-slate-100 disabled:text-slate-500"
                                  />
                                  <div className="grid grid-cols-12 gap-1.5">
                                    <input
                                      type="text"
                                      disabled={!canEditEod}
                                      value={draft.lecture_no}
                                      onChange={(ev) =>
                                        updateDraftField(t.id, "lecture_no", ev.target.value)
                                      }
                                      placeholder="Lec No."
                                      className="col-span-3 px-2 py-1 text-[11px] border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white disabled:bg-slate-100 disabled:text-slate-500"
                                    />
                                    <input
                                      type="text"
                                      disabled={!canEditEod}
                                      value={draft.test_name}
                                      onChange={(ev) =>
                                        updateDraftField(t.id, "test_name", ev.target.value)
                                      }
                                      placeholder="Test Name"
                                      className="col-span-4 px-2 py-1 text-[11px] border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white disabled:bg-slate-100 disabled:text-slate-500"
                                    />
                                    <input
                                      type="number"
                                      min={0}
                                      max={5000}
                                      disabled={!canEditEod}
                                      value={draft.students_count}
                                      onChange={(ev) =>
                                        updateDraftField(t.id, "students_count", ev.target.value)
                                      }
                                      placeholder="Students"
                                      className="col-span-2 px-2 py-1 text-[11px] border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white disabled:bg-slate-100 disabled:text-slate-500"
                                    />
                                    <input
                                      type="text"
                                      disabled={!canEditEod}
                                      value={draft.remarks}
                                      onChange={(ev) =>
                                        updateDraftField(t.id, "remarks", ev.target.value)
                                      }
                                      placeholder="Note"
                                      className="col-span-3 px-2 py-1 text-[11px] border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white disabled:bg-slate-100 disabled:text-slate-500"
                                    />
                                  </div>
                                </div>
                              </td>
                            </tr>
                          );
                        })}
                      </tbody>
                    </table>
                  </div>
                </div>

                {/* Mobile Touch-Friendly Card Stack Matching Official DPR Columns */}
                <div className="md:hidden space-y-3">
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

                    return (
                      <div key={t.id} className="card-clean rounded-xl p-3.5 bg-white space-y-3">
                        {/* Pre-filled 6-Field Excel Read-Only Block */}
                        <div className="rounded-[4px] bg-[#F6F8FA] border border-slate-200 p-2.5 grid grid-cols-3 gap-2 text-[11px]">
                          <div>
                            <div className="text-[9px] font-bold uppercase text-slate-500">Time</div>
                            <div className="font-mono font-bold text-[#3B4FBF] tabular-nums">
                              {t.start_time}–{t.end_time}
                            </div>
                          </div>
                          <div>
                            <div className="text-[9px] font-bold uppercase text-slate-500">Task</div>
                            <div className="font-bold text-[#010440]">{taskShort}</div>
                          </div>
                          <div>
                            <div className="text-[9px] font-bold uppercase text-slate-500">Campus</div>
                            <div className="font-semibold text-[#010440]">{t.campus_code || "—"}</div>
                          </div>
                          <div>
                            <div className="text-[9px] font-bold uppercase text-slate-500">Room No.</div>
                            <div className="font-mono text-[#010440]">{t.room_no || "COMMON"}</div>
                          </div>
                          <div>
                            <div className="text-[9px] font-bold uppercase text-slate-500">Day</div>
                            <div className="text-slate-700">{dayLabel}</div>
                          </div>
                          <div>
                            <div className="text-[9px] font-bold uppercase text-slate-500">Scheduled</div>
                            <div className="font-semibold text-[#010440] truncate">
                              {t.batch_display || t.short_class_label || t.subject || "—"}
                            </div>
                          </div>
                        </div>

                        {/* Blank/Fillable Status @ EOD */}
                        <div>
                          <div className="text-xs font-semibold text-[#3B4FBF] mb-1.5">
                            Status @ EOD (Fill)
                          </div>
                          <div className="flex flex-wrap gap-1.5">
                            {EOD_STATUS_OPTIONS.map((opt) => {
                              const active = draft.eod_status === opt.value;
                              return (
                                <button
                                  key={opt.value}
                                  type="button"
                                  disabled={!canEditEod}
                                  onClick={() => updateDraftField(t.id, "eod_status", opt.value)}
                                  className={`px-2.5 py-1.5 rounded-[4px] border text-xs font-bold whitespace-nowrap shrink-0 btn-tactile disabled:opacity-60 disabled:cursor-not-allowed ${
                                    active
                                      ? opt.activeClass
                                      : "bg-white border-slate-200 text-[#010440]"
                                  }`}
                                >
                                  {opt.label}
                                </button>
                              );
                            })}
                          </div>
                        </div>

                        {/* Blank/Fillable Unified Details Block */}
                        <div className="space-y-2 p-2.5 rounded-[4px] bg-amber-50/40 border border-amber-200/80">
                          {renderDailyDspPicker(t, draft)}
                          <div>
                            <label className="block text-[10px] font-bold text-[#010440] mb-0.5">
                              Details — Topic / Work Covered (Fill)
                            </label>
                            <input
                              type="text"
                              disabled={!canEditEod}
                              value={draft.topic_name}
                              onChange={(ev) =>
                                updateDraftField(t.id, "topic_name", ev.target.value)
                              }
                              placeholder="Topic taught or duty work covered"
                              className="w-full px-2.5 py-1.5 text-xs border border-slate-300 focus:border-[#3B4FBF] rounded-[4px] bg-white disabled:bg-slate-100"
                            />
                          </div>
                          <div className="grid grid-cols-3 gap-2">
                            <div>
                              <label className="block text-[10px] font-bold text-slate-600 mb-0.5">
                                Lecture No.
                              </label>
                              <input
                                type="text"
                                disabled={!canEditEod}
                                value={draft.lecture_no}
                                onChange={(ev) =>
                                  updateDraftField(t.id, "lecture_no", ev.target.value)
                                }
                                placeholder="L-05"
                                className="w-full px-2 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white disabled:bg-slate-100"
                              />
                            </div>
                            <div>
                              <label className="block text-[10px] font-bold text-slate-600 mb-0.5">
                                Test Name
                              </label>
                              <input
                                type="text"
                                disabled={!canEditEod}
                                value={draft.test_name}
                                onChange={(ev) =>
                                  updateDraftField(t.id, "test_name", ev.target.value)
                                }
                                placeholder="MT-07"
                                className="w-full px-2 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white disabled:bg-slate-100"
                              />
                            </div>
                            <div>
                              <label className="block text-[10px] font-bold text-slate-600 mb-0.5">
                                Students
                              </label>
                              <input
                                type="number"
                                min={0}
                                max={5000}
                                disabled={!canEditEod}
                                value={draft.students_count}
                                onChange={(ev) =>
                                  updateDraftField(t.id, "students_count", ev.target.value)
                                }
                                placeholder="Count"
                                className="w-full px-2 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white disabled:bg-slate-100"
                              />
                            </div>
                          </div>
                          <div>
                            <label className="block text-[10px] font-bold text-slate-600 mb-0.5">
                              Slot Remark / Pending Note
                            </label>
                            <input
                              type="text"
                              disabled={!canEditEod}
                              value={draft.remarks}
                              onChange={(ev) =>
                                updateDraftField(t.id, "remarks", ev.target.value)
                              }
                              placeholder="Optional note or pending follow-up"
                              className="w-full px-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white disabled:bg-slate-100"
                            />
                          </div>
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
                      className="w-full px-3 py-2 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white disabled:bg-slate-100 disabled:text-slate-500"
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
                        className="w-full px-3 py-2 text-xs font-semibold border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white disabled:bg-slate-100 disabled:text-slate-500"
                      />
                    </div>
                    <div>
                      <label className="block text-xs font-bold text-[#010440] mb-1">Date</label>
                      <div className="w-full px-3 py-2 text-xs font-mono font-bold border border-slate-200 rounded-[4px] bg-[#F6F8FA] text-[#010440]">
                        {date}
                      </div>
                    </div>
                    <div className="flex flex-col sm:items-end justify-end gap-1.5">
                      {canEditEod ? (
                        <button
                          type="submit"
                          disabled={savingDailyEod}
                          className={`w-full sm:w-auto inline-flex items-center justify-center gap-2 px-5 py-2.5 rounded-[4px] border-0 text-xs font-bold whitespace-nowrap btn-tactile disabled:opacity-60 ${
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
                          className="w-full sm:w-auto inline-flex items-center justify-center gap-2 px-5 py-2.5 rounded-[4px] border border-slate-200 bg-slate-100 text-slate-500 text-xs font-bold whitespace-nowrap cursor-not-allowed"
                        >
                          <Lock className="w-3.5 h-3.5 shrink-0" />
                          Future Date (Read-Only)
                        </button>
                      )}
                      {schedule?.daily_eod_report && (
                        <span className="text-[11px] text-slate-500">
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
            <div className="card-clean rounded-md overflow-hidden bg-white">
              <div className="px-4 py-2.5 bg-[#010440] text-white flex flex-wrap items-center justify-between gap-2">
                <div>
                  <div className="text-xs sm:text-sm font-bold">
                    Weekly Rectangular Timetable — {schedule?.window?.week_label || date}
                  </div>
                  <div className="text-[11px] text-[#CCD3D9]">
                    {activeFacultyCode} · {activeFacultyName} · Wing Lunch Window:{" "}
                    <strong className="text-[#99A637]">
                      {weeklyGrid?.lunch_window || schedule?.daily_pattern?.lunch_window || "13:00–13:40"}
                    </strong>{" "}
                    · {weeklyGrid?.total_tasks ?? 0} periods ({formatDurationHours(weeklyGrid?.total_scheduled_hours ?? 0)})
                  </div>
                </div>
                <div className="no-print flex items-center gap-1.5">
                  <button
                    type="button"
                    onClick={() => window.print()}
                    className="inline-flex items-center gap-1 px-2.5 py-1 rounded-[4px] border border-white/25 bg-white/10 hover:bg-white/20 text-white text-xs font-semibold"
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
                      className="inline-flex items-center gap-1 px-2.5 py-1 rounded-[4px] border-0 bg-[#99A637] hover:bg-[#88942e] text-[#010440] text-xs font-bold"
                    >
                      <Download className="w-3.5 h-3.5" />
                      Download Week PDF
                    </button>
                  )}
                </div>
              </div>

              {!weeklyGrid || weeklyGrid.rows.length === 0 ? (
                <div className="p-10 text-center text-xs text-slate-500">
                  No scheduled classes found across this Monday–Sunday week ({schedule?.window?.week_label || date}).
                </div>
              ) : (
                <div className="overflow-x-auto ocs-scroll">
                  <table className="w-full min-w-[680px] lg:min-w-0 lg:table-fixed border-collapse text-xs tabular-nums">
                    <thead>
                      <tr className="bg-[#3B4FBF] text-white">
                        <th className="sticky left-0 z-10 bg-[#010440] border-b border-r border-white/15 px-2.5 py-2 text-left font-mono w-[90px]">
                          TIME
                        </th>
                        {weeklyGrid.days.map((day) => (
                          <th
                            key={day.date}
                            className={`border-b border-r border-white/15 px-2 py-2 text-left min-w-[96px] lg:min-w-0 ${
                              day.date === date ? "bg-[#010440]" : ""
                            }`}
                          >
                            <div className="font-bold">{day.short_day}</div>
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
                              <td className="sticky left-0 z-10 bg-amber-100 border-b border-r border-amber-300 px-3 py-2 font-mono font-bold text-amber-950 whitespace-nowrap">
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
                            <td className="sticky left-0 z-10 bg-[#F6F8FA] border-b border-r border-slate-200 px-3 py-2 font-mono font-bold text-[#010440] align-top whitespace-nowrap">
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
                                    <span className="text-slate-300 text-[11px]">—</span>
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
                                            className="p-1.5 rounded-[4px] border text-[#010440]"
                                          >
                                            <div className="font-bold text-[11px] truncate">
                                              {item.subject || item.task_label}
                                            </div>
                                            {item.batch_display && (
                                              <div className="text-[10px] font-medium text-slate-700 truncate">
                                                {item.batch_display}
                                              </div>
                                            )}
                                            <div className="text-[10px] text-slate-600 truncate">
                                              {[
                                                item.campus_code,
                                                item.building_code,
                                                item.room_no,
                                                item.floor_label,
                                              ]
                                                .filter(Boolean)
                                                .join(" · ")}
                                            </div>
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
                            ? "bg-[#F6F8FA] border-slate-200 text-slate-600"
                            : "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                        }`}
                      >
                        {wk.is_finalized ? "FINALIZED" : "OPEN UNTIL MONDAY"}
                      </span>
                    </div>
                    <div className="grid grid-cols-3 gap-2 text-xs tabular-nums pt-1">
                      <div>
                        <div className="text-[10px] text-slate-500">Scheduled</div>
                        <div className="font-bold text-[#010440]">
                          {formatDurationHours(wk.scheduled_hours)}
                        </div>
                      </div>
                      <div>
                        <div className="text-[10px] text-slate-500">Credited</div>
                        <div className="font-bold text-[#3B4FBF]">
                          {formatDurationHours(wk.credited_hours)}
                        </div>
                      </div>
                      <div>
                        <div className="text-[10px] text-slate-500">Held / Total</div>
                        <div className="font-bold text-[#010440]">
                          {wk.held_count}/{wk.tasks_count}
                        </div>
                      </div>
                    </div>
                    <div className="text-[11px] text-slate-500 pt-1 border-t border-slate-200/50">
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
                  <thead className="bg-[#F6F8FA] text-slate-600 text-[11px] font-medium">
                    <tr>
                      <th className="px-3 py-2 whitespace-nowrap">Date</th>
                      <th className="px-3 py-2">Week Cycle</th>
                      <th className="px-3 py-2">Tasks / Held</th>
                      <th className="px-3 py-2">Sched / Cred</th>
                      <th className="px-3 py-2">Resolution</th>
                      <th className="px-3 py-2 whitespace-nowrap">Action</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-[#CCD3D9]/50">
                    {historyDays.map((day) => (
                      <tr key={day.date} className="hover:bg-[#F6F8FA]">
                        <td className="px-3.5 py-2.5 font-mono font-semibold text-[#010440] whitespace-nowrap">
                          {day.date} <span className="text-slate-500 font-sans">({day.day_name.slice(0, 3)})</span>
                        </td>
                        <td className="px-3.5 py-2.5 text-slate-600">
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
                            className={`px-2 py-0.5 rounded-[4px] text-[10px] font-bold border whitespace-nowrap ${
                              day.is_finalized
                                ? "bg-[#F6F8FA] border-slate-200 text-slate-600"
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
                            className="px-2.5 py-1 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-[11px] font-semibold btn-tactile"
                          >
                            View Day
                          </button>
                        </td>
                      </tr>
                    ))}
                    {historyDays.length === 0 && (
                      <tr>
                        <td colSpan={6} className="py-8 text-center text-slate-500">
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
                  <h3 className="text-sm font-bold text-[#010440]">
                    Question Paper Preparation Tasks (Independent of Timetable)
                  </h3>
                  <p className="text-[11px] text-slate-500">
                    Papers assigned by Academic Head with exact submission deadlines — late or missed deadlines link automatically with Paper Delay review &amp; notices.
                  </p>
                </div>
                <div className="flex flex-wrap items-center gap-1.5 text-[11px] tabular-nums">
                  <span className="px-2 py-0.5 rounded-[4px] border border-slate-200 bg-[#F6F8FA] font-bold text-[#010440]">
                    Total: {paperSummary.total}
                  </span>
                  <span className="px-2 py-0.5 rounded-[4px] border border-[#3B4FBF]/30 bg-[#EEF2FF] font-bold text-[#3B4FBF]">
                    Pending: {paperSummary.pending}
                  </span>
                  {paperSummary.overdue > 0 && (
                    <span className="px-2 py-0.5 rounded-[4px] border border-rose-300 bg-rose-50 font-bold text-rose-800">
                      Overdue: {paperSummary.overdue}
                    </span>
                  )}
                  <span className="px-2 py-0.5 rounded-[4px] border border-[#99A637]/60 bg-[#99A637]/15 font-bold text-[#010440]">
                    On Time: {paperSummary.on_time}
                  </span>
                  <span className="px-2 py-0.5 rounded-[4px] border border-amber-300 bg-amber-50 font-bold text-amber-900">
                    Late: {paperSummary.late}
                  </span>
                </div>
              </div>

              {paperTasks.length === 0 ? (
                <div className="p-8 text-center text-xs text-slate-500 border border-dashed border-slate-300 rounded-[4px]">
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
                        className={`p-3.5 rounded-[4px] border space-y-2 text-xs ${
                          t.effective_status === "OVERDUE"
                            ? "bg-rose-50/60 border-rose-300"
                            : "bg-white border-slate-200"
                        }`}
                      >
                        <div className="flex flex-wrap items-start justify-between gap-2">
                          <div className="space-y-0.5 min-w-0 flex-1">
                            <div className="flex flex-wrap items-center gap-1.5">
                              <span
                                className={`px-2 py-0.5 rounded-[4px] border text-[10px] font-bold ${
                                  t.effective_status === "OVERDUE"
                                    ? "bg-rose-50 border-rose-300 text-rose-800"
                                    : t.effective_status === "SUBMITTED_LATE"
                                      ? "bg-amber-50 border-amber-300 text-amber-900"
                                      : t.effective_status === "SUBMITTED_ON_TIME" ||
                                          t.effective_status === "VERIFIED"
                                        ? "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                                        : "bg-[#3B4FBF]/10 border-[#3B4FBF]/40 text-[#3B4FBF]"
                                }`}
                              >
                                {t.effective_status_label}
                              </span>
                              <span className="px-1.5 py-0.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200 text-[10px] font-semibold">
                                {t.exam_type}
                              </span>
                              {t.batch_label && (
                                <span className="text-[10px] font-mono font-bold text-[#3B4FBF]">
                                  {t.batch_label}
                                </span>
                              )}
                              {t.subject && (
                                <span className="text-[10px] text-slate-600">· {t.subject}</span>
                              )}
                              {t.question_count && (
                                <span className="text-[10px] font-mono text-slate-500">
                                  · {t.question_count} Qs
                                </span>
                              )}
                            </div>
                            <div className="font-bold text-[#010440] text-sm">{t.title}</div>
                            {t.assigned_by_name && (
                              <div className="text-[10px] text-slate-500">
                                Assigned by: {t.assigned_by_name}
                              </div>
                            )}
                          </div>
                          <div className="text-right font-mono text-[10px] shrink-0">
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
                          <div className="text-[11px] text-slate-700 bg-[#F6F8FA] px-2.5 py-1.5 rounded-[4px] border border-slate-200/70">
                            <strong className="text-[#010440]">Instructions:</strong> {t.instructions}
                          </div>
                        )}

                        {(t.submission_note || t.submission_link) && (
                          <div className="text-[11px] text-[#010440] bg-[#99A637]/10 px-2.5 py-1.5 rounded-[4px] border border-[#99A637]/30 flex flex-wrap items-center justify-between gap-2">
                            <span>
                              <strong>Your Submission:</strong> {t.submission_note || "Submitted"}
                            </span>
                            {t.submission_link && (
                              <a
                                href={t.submission_link}
                                target="_blank"
                                rel="noopener noreferrer"
                                className="font-bold text-[#3B4FBF] hover:underline"
                              >
                                View Submitted Link
                              </a>
                            )}
                          </div>
                        )}

                        {(t.delay_penalty || t.correction_count > 0 || t.linked_notice) && (
                          <div className="flex flex-wrap items-center gap-1.5 text-[10px]">
                            {t.delay_penalty && (
                              <span className="px-2 py-0.5 rounded-[4px] bg-amber-50 border border-amber-300 text-amber-900 font-bold font-mono">
                                {t.delay_penalty.rule_code} (+{t.delay_penalty.total_points} pt · {t.delay_penalty.status})
                              </span>
                            )}
                            {t.correction_count > 0 && (
                              <span className="px-2 py-0.5 rounded-[4px] bg-rose-50 border border-rose-300 text-rose-800 font-bold">
                                Corrections Logged: {t.correction_count}
                                {t.correction_note ? ` — ${t.correction_note}` : ""}
                              </span>
                            )}
                            {t.linked_notice && (
                              <button
                                type="button"
                                onClick={() => setTab("notices")}
                                className="px-2 py-0.5 rounded-[4px] bg-[#EEF2FF] border border-[#3B4FBF]/30 text-[#010440] font-semibold hover:bg-[#3B4FBF] hover:text-white"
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
                              className={`inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] border-0 text-xs font-bold btn-tactile ${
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
                            className="p-3 rounded-[4px] bg-[#F6F8FA] border border-slate-200 space-y-2"
                          >
                            {t.effective_status === "OVERDUE" && (
                              <div className="px-2.5 py-1.5 rounded-[4px] bg-amber-50 border border-amber-300 text-[11px] font-semibold text-amber-950">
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
                                  className="w-full px-2.5 py-1.5 rounded-[4px] border border-slate-200 bg-white text-xs"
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
                                  className="w-full px-2.5 py-1.5 rounded-[4px] border border-slate-200 bg-white text-xs font-mono"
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
                                  className="w-full px-2.5 py-1.5 rounded-[4px] border border-slate-200 bg-white text-xs"
                                />
                              </label>
                            </div>
                            <div className="flex justify-end gap-2">
                              <button
                                type="button"
                                onClick={() => setPaperSubmitId(null)}
                                className="px-3 py-1.5 rounded-[4px] border border-slate-200 bg-white text-xs font-semibold text-slate-600"
                              >
                                Cancel
                              </button>
                              <button
                                type="submit"
                                disabled={paperSubmitting}
                                className="px-4 py-1.5 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-bold disabled:opacity-60"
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
        widthClass="max-w-md"
      >
        {eodTask && (
          <form onSubmit={submitEod} className="space-y-3.5">
            {eodTask.dsp_progress && (eodTask.dsp_progress.selectable_lectures?.length || 0) > 0 && (
              <div className="p-3 rounded-[4px] bg-[#F6F8FA] border border-slate-200 space-y-2.5 text-xs">
                <div className="flex flex-wrap items-center justify-between gap-1">
                  <span className="font-bold text-[#010440]">
                    DSP Check-In · Target L{eodTask.dsp_progress.target_lecture_no}
                  </span>
                  <span className="font-mono text-[10px] text-[#3B4FBF]">
                    {eodTask.dsp_progress.completed_lectures_count ?? 0}/{eodTask.dsp_progress.total_lectures} done
                  </span>
                </div>
                <div className="space-y-1">
                  <div className="text-[10px] font-bold uppercase text-[#4B71BF]">
                    Select planned lecture(s) &amp; tick topics / subtopics covered today
                  </div>
                  <DspLectureTopicPicker
                    lectures={eodTask.dsp_progress.selectable_lectures || []}
                    selectedLectureIds={eodSelectedLectureIds}
                    coveredTopicKeys={eodCoveredTopicKeys}
                    disabled={!canEditEod}
                    maxHeightClass="max-h-56"
                    onToggleLecture={(lec, checked) => {
                      const selectable = eodTask.dsp_progress?.selectable_lectures || [];
                      const nextIds = checked
                        ? Array.from(new Set([...eodSelectedLectureIds, lec.id]))
                        : eodSelectedLectureIds.filter((x) => x !== lec.id);
                      const lecKeys = getLectureScopedLeafKeys(lec);
                      const nextCovered = checked
                        ? Array.from(new Set([...eodCoveredTopicKeys, ...lecKeys]))
                        : eodCoveredTopicKeys.filter((k) => !k.startsWith(`L${lec.id}::`));
                      setEodSelectedLectureIds(nextIds);
                      setEodCoveredTopicKeys(nextCovered);
                      const summary = summarizeSelectedLectureTopics(selectable, nextIds, nextCovered);
                      if (checked && !topicName.trim()) {
                        setTopicName(lec.topic_name);
                        setLectureNo(`L${lec.lecture_no}`);
                      } else if (summary.totalLeaves > 0 && summary.coveredLabels.length > 0) {
                        setTopicName(summary.coveredLabels.join(", ").slice(0, 255));
                      }
                      if (summary.totalLeaves > 0) {
                        setEodPctDelta(String(summary.pct));
                        setEodSessionOutcome(summary.suggestedOutcome);
                        setEodRemainingSubtopic(summary.remainingLabels.join(", ").slice(0, 255));
                      }
                    }}
                    onToggleTopicKeys={(keys, checked) => {
                      const selectable = eodTask.dsp_progress?.selectable_lectures || [];
                      const keySet = new Set(keys);
                      const nextCovered = checked
                        ? Array.from(new Set([...eodCoveredTopicKeys, ...keys]))
                        : eodCoveredTopicKeys.filter((k) => !keySet.has(k));
                      setEodCoveredTopicKeys(nextCovered);
                      const summary = summarizeSelectedLectureTopics(selectable, eodSelectedLectureIds, nextCovered);
                      if (summary.totalLeaves > 0) {
                        setEodPctDelta(String(summary.pct));
                        setEodSessionOutcome(summary.suggestedOutcome);
                        setEodRemainingSubtopic(summary.remainingLabels.join(", ").slice(0, 255));
                        if (summary.coveredLabels.length > 0) {
                          setTopicName(summary.coveredLabels.join(", ").slice(0, 255));
                        }
                      }
                    }}
                  />
                </div>
                {(() => {
                  const chosen = (eodTask.dsp_progress?.selectable_lectures || []).filter((l) =>
                    eodSelectedLectureIds.includes(l.id)
                  );
                  const totalAllotted = chosen.reduce((a, l) => a + (l.planned_minutes || 80), 0);
                  const totalDays = chosen.reduce((a, l) => a + (l.planned_days || l.planned_sessions || 1), 0);
                  const totalClasses = chosen.reduce((a, l) => a + (l.planned_sessions || 1), 0);
                  const alreadyTaken = chosen.reduce((a, l) => a + (l.actual_minutes_spent || 0), 0);
                  const alreadyClasses = chosen.reduce((a, l) => a + (l.actual_sessions_count || 0), 0);
                  const enteredMins = Math.max(0, Number(eodActualMinutes) || 0);
                  const projectedTotal = alreadyTaken + enteredMins;
                  const diff = totalAllotted > 0 ? projectedTotal - totalAllotted : 0;
                  const willFlagTime =
                    chosen.length > 0 && eodSessionOutcome !== "NOT_TAKEN" && diff > 0;
                  const isEarlyPreview =
                    chosen.length > 0 &&
                    eodSessionOutcome === "COMPLETED" &&
                    diff < 0 &&
                    alreadyClasses + 1 <= totalClasses;
                  return (
                    <>
                      <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
                        <div className="px-2.5 py-1.5 rounded-[4px] border border-slate-200 bg-white">
                          <div className="text-[9px] font-bold uppercase text-[#4B71BF]">
                            Plan Allotted
                          </div>
                          <div className="font-mono font-bold text-[#010440] text-xs">
                            {totalAllotted > 0
                              ? `${totalDays}d · ${totalClasses}c · ${totalAllotted}m`
                              : "Select lecture"}
                          </div>
                        </div>
                        <label className="px-2.5 py-1 rounded-[4px] border border-slate-200 bg-white block">
                          <span className="text-[9px] font-bold uppercase text-[#4B71BF] block">
                            Time Taken Today (min)
                          </span>
                          <input
                            type="number"
                            min={0}
                            max={600}
                            step={5}
                            value={eodActualMinutes}
                            onChange={(e) => setEodActualMinutes(e.target.value)}
                            className="w-full font-mono font-bold text-[#010440] text-xs bg-transparent outline-none"
                          />
                        </label>
                      </div>
                      {chosen.length > 0 && (
                        <div
                          className={`px-2 py-1 rounded-[4px] border text-[10px] font-bold flex flex-wrap items-center justify-between gap-1 ${
                            willFlagTime
                              ? "bg-amber-50 border-amber-300 text-amber-950"
                              : "bg-[#99A637]/15 border-[#99A637]/50 text-[#010440]"
                          }`}
                        >
                          <span>
                            {willFlagTime
                              ? `Report Note: EXTRA TIME (+${diff}m) · No block`
                              : isEarlyPreview
                                ? `Report Note: EARLY (${projectedTotal}/${totalAllotted}m)`
                                : `Report Note: ON TIME (${projectedTotal}/${totalAllotted}m)`}
                          </span>
                          <span className="font-mono font-normal">
                            Prev: {alreadyClasses}c · {alreadyTaken}m
                          </span>
                        </div>
                      )}
                    </>
                  );
                })()}
                <div className="grid grid-cols-2 gap-2">
                  <select
                    value={eodSessionOutcome}
                    onChange={(e) => {
                      const v = e.target.value as "COMPLETED" | "PARTIAL" | "CONTINUED" | "NOT_TAKEN";
                      setEodSessionOutcome(v);
                      setEodPctDelta(v === "COMPLETED" ? "100" : v === "PARTIAL" ? "50" : v === "CONTINUED" ? "25" : "0");
                      if (v === "NOT_TAKEN") setEodActualMinutes("0");
                    }}
                    className="px-2 py-1.5 border border-slate-200 rounded-[4px] bg-white text-[11px] font-semibold"
                  >
                    <option value="COMPLETED">Completed (Auto: Early / On Time)</option>
                    <option value="PARTIAL">In Progress (Remaining left)</option>
                    <option value="CONTINUED">Ongoing / Taking Extra Time</option>
                    <option value="NOT_TAKEN">Not Taken Today</option>
                  </select>
                  <select
                    value={eodPctDelta}
                    onChange={(e) => setEodPctDelta(e.target.value)}
                    className="px-2 py-1.5 border border-slate-200 rounded-[4px] bg-white text-[11px] font-mono"
                  >
                    <option value="100">100% covered</option>
                    <option value="75">75% covered</option>
                    <option value="50">50% covered</option>
                    <option value="25">25% covered</option>
                    <option value="0">0% covered</option>
                  </select>
                </div>
                {eodSessionOutcome !== "COMPLETED" && (
                  <div className="space-y-1.5">
                    <select
                      value={eodDelayReasonCode}
                      onChange={(e) => setEodDelayReasonCode(e.target.value)}
                      className="w-full px-2 py-1.5 border border-slate-200 rounded-[4px] bg-white text-[11px]"
                    >
                      <option value="">Select delay reason...</option>
                      {Object.entries(eodTask.dsp_progress.delay_reasons || {}).map(([k, label]) => (
                        <option key={k} value={k}>
                          {label}
                        </option>
                      ))}
                    </select>
                    <input
                      type="text"
                      value={eodRemainingSubtopic}
                      onChange={(e) => setEodRemainingSubtopic(e.target.value)}
                      placeholder="Remaining subtopic to cover next class"
                      className="w-full px-2 py-1.5 border border-slate-200 rounded-[4px] bg-white text-[11px]"
                    />
                  </div>
                )}
              </div>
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
                    onClick={() => setEodSlotStatus(opt.value)}
                    className={`px-2.5 py-1.5 rounded-[4px] border text-xs font-bold ${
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
            <div>
              <label className="block text-xs font-semibold text-[#010440] mb-1">
                Topic / Work Covered
              </label>
              <input
                type="text"
                disabled={!canEditEod}
                value={topicName}
                onChange={(e) => setTopicName(e.target.value)}
                placeholder="e.g. Biomolecules / Doubt desk / Paper check"
                className="w-full px-3 py-2 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white disabled:bg-slate-100"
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
                  className="w-full px-3 py-2 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white disabled:bg-slate-100"
                />
              </div>
              <div>
                <label className="block text-xs font-semibold text-[#010440] mb-1">
                  No. of Students
                </label>
                <input
                  type="number"
                  min={0}
                  max={5000}
                  disabled={!canEditEod}
                  value={eodStudentsCount}
                  onChange={(e) => setEodStudentsCount(e.target.value)}
                  placeholder="e.g. 95"
                  className="w-full px-3 py-2 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white disabled:bg-slate-100"
                />
              </div>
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
                className="w-full px-3 py-2 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white disabled:bg-slate-100"
              />
            </div>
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
                className="w-full px-3 py-2 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white disabled:bg-slate-100"
              />
            </div>
            {eodDrawerErr && (
              <div className="p-2.5 rounded-[4px] bg-rose-50 border border-rose-200 text-xs text-rose-700 font-medium">
                {eodDrawerErr}
              </div>
            )}
            <div className="flex justify-end gap-2 pt-2">
              <button
                type="button"
                onClick={() => setEodTask(null)}
                className="px-3.5 py-2 text-xs font-semibold border border-slate-200 hover:border-[#3B4FBF]/45 bg-white rounded-[4px] btn-tactile"
              >
                Cancel
              </button>
              <button
                type="submit"
                disabled={!canEditEod || eodSlotBusy}
                className="px-4 py-2 text-xs font-bold bg-[#99A637] hover:bg-[#88942e] border-0 text-[#010440] rounded-[4px] btn-tactile disabled:opacity-60"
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
                className="w-full px-3 py-2 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white"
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
                  className="w-full px-2 py-2 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white"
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
                  className="w-full px-2 py-2 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white tabular-nums"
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
                  className="w-full px-2 py-2 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white tabular-nums"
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
                className="w-full px-3 py-2 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white"
              />
            </div>

            {resDrawerErr && (
              <div className="p-2.5 rounded-[4px] bg-rose-50 border border-rose-200 text-xs text-rose-700 font-medium">
                {resDrawerErr}
              </div>
            )}

            <div className="flex justify-end gap-2 pt-2">
              <button
                type="button"
                onClick={() => setResTask(null)}
                className="px-3.5 py-2 text-xs font-semibold border border-slate-200 hover:border-[#3B4FBF]/45 bg-white rounded-[4px] btn-tactile"
              >
                Cancel
              </button>
              <button
                type="submit"
                disabled={resSubmitting}
                className="px-4 py-2 text-xs font-semibold bg-[#3B4FBF] hover:bg-[#2d3fa6] border-0 text-white rounded-[4px] btn-tactile disabled:opacity-60"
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
                  className="w-full px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white font-mono"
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
                  className="w-full px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white font-mono"
                />
              </div>
            </div>

            <div className="grid grid-cols-2 gap-2">
              <div>
                <label className="block font-semibold text-[#010440] mb-1">Leave Type</label>
                <select
                  value={leaveType}
                  onChange={(e) => setLeaveType(e.target.value)}
                  className="w-full px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white"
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
                  className="w-full px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white"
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
                    className="w-full px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white font-mono"
                  />
                </div>
                <div>
                  <label className="block font-semibold text-[#010440] mb-1">End Time</label>
                  <input
                    type="time"
                    required
                    value={leaveEndTime}
                    onChange={(e) => setLeaveEndTime(e.target.value)}
                    className="w-full px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white font-mono"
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
                className="w-full px-2.5 py-2 border border-slate-200 rounded-[4px] bg-white"
              />
            </div>

            <div className="flex justify-end gap-2">
              <button
                type="button"
                onClick={() => setLeaveDrawerOpen(false)}
                className="px-3.5 py-1.5 border border-slate-200 rounded-[4px] bg-white font-semibold"
              >
                Cancel
              </button>
              <button
                type="submit"
                disabled={leaveSaving}
                className="px-4 py-1.5 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white font-semibold disabled:opacity-60"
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
                      <span className="font-mono">{lv.leave_date}</span> · {lv.leave_type} ·{" "}
                      {lv.scope_label}
                    </div>
                    {lv.reason && <div className="text-[11px] text-slate-600">{lv.reason}</div>}
                    {lv.decision_note && (
                      <div className="text-[11px] text-slate-500">Note: {lv.decision_note}</div>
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
                <div className="py-4 text-center text-slate-500">No leave requests recorded yet.</div>
              )}
            </div>
          </div>
        </div>
      </SideDrawer>
    </AppShell>
  );
}
