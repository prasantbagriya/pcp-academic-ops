"use client";

import dynamic from "next/dynamic";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import {
  AlertTriangle,
  BellRing,
  BookOpenCheck,
  Building2,
  Cake,
  CalendarOff,
  Clock,
  Download,
  Eye,
  FileText,
  Loader2,
  Pencil,
  Plus,
  Search,
  Send,
  Trash2,
  UserCheck,
  X,
} from "lucide-react";
import { AppShell } from "@/components/AppShell";
import { ConfirmActionModal } from "@/components/ConfirmActionModal";
import {
  DspTeacherPlansDrawer,
  type TeacherScopedPlanItem,
} from "@/components/DspTeacherPlansDrawer";
import { InfoHint } from "@/components/InfoHint";
import { LoadingState } from "@/components/LoadingState";
import { NoticeCompactCard, NoticeDetailDrawer } from "@/components/NoticeDetailDrawer";
import {
  PromptConfirmDialog,
  type PromptConfirmDialogConfig,
} from "@/components/PromptConfirmDialog";
const QuestionPaperTaskDrawer = dynamic(
  () => import("@/components/QuestionPaperTaskDrawer").then((m) => m.QuestionPaperTaskDrawer),
  { ssr: false }
);
import { SideDrawer } from "@/components/SideDrawer";
import { SubstituteConflictCard } from "@/components/SubstituteConflictCard";
import { TeacherLeaveFormDrawer } from "@/components/TeacherLeaveFormDrawer";
const SlotFormDrawer = dynamic(
  () => import("@/components/SlotFormDrawer").then((m) => m.SlotFormDrawer),
  { ssr: false }
);
import {
  ApiError,
  apiRequest,
  downloadFormalNoticePdf,
  downloadTeacherReportPdf,
} from "@/lib/api";
import {
  canAdjustConflictRef,
  fetchConflictSlotTarget,
  type ConflictTargetRef,
} from "@/lib/clashTarget";
import { getTodayIstYmd, isSlotStartedIst, shiftDateYmd } from "@/lib/dateIst";
import { formatDurationMinutes } from "@/lib/formatDuration";
import { resolveTaskColorTokens } from "@/lib/taskColors";
import { useAuthGuard, userHasPermission } from "@/lib/useAuthGuard";
import type {
  ActiveLeaveBanner,
  BootstrapData,
  ClashDetails,
  DprTaskItem,
  FacultySummary,
  FullProfile,
  OcsSlotItem,
  QuestionPaperSummary,
  QuestionPaperTaskItem,
  TeacherDailyEodReport,
  TeacherNoticeItem,
  UpcomingScheduleResponse,
} from "@/lib/types";

interface FacultyDprResponse {
  schedule_date: string;
  faculty: FacultySummary & { legacy_name_variants?: string[] };
  profile?: FullProfile;
  daily_eod_report?: TeacherDailyEodReport | null;
  question_paper_daily_notes?: QuestionPaperTaskItem[];
  active_leave?: ActiveLeaveBanner | null;
  summary: {
    effective_duty_minutes?: number;
    effective_duty_hours: number;
    pure_class_minutes?: number;
    admin_effective_working_minutes?: number;
    admin_effective_duty_hours?: number;
    norm_minutes: number;
    deficit_minutes: number;
    overlap_deducted_minutes: number;
    gap_credit_minutes: number;
    cross_wing_transit_minutes?: number;
    lunch_travel_minutes?: number;
    direct_travel_minutes?: number;
    room_break_minutes?: number;
    free_gap_minutes?: number;
    scheduled_campuses: string[];
    credit_campuses: string[];
    low_duty_category: string | null;
    has_clash: boolean;
  } | null;
  tasks: DprTaskItem[];
  covered_tasks?: DprTaskItem[];
}

interface FormattedClashReason {
  text: string;
  ref: ConflictTargetRef | null;
}

function formatTaskClashReasons(t: DprTaskItem): FormattedClashReason[] {
  const reasons: FormattedClashReason[] = [];
  const details = t.clash_details;

  for (const c of details?.faculty_clashes || []) {
    const scope = c.cross_campus ? "cross-wing " : "";
    const where = c.campus_code || t.campus_code || "wing";
    const timeText = c.time || (c.start_time && c.end_time ? `${c.start_time}–${c.end_time}` : "");
    reasons.push({
      text: `Faculty/time ${scope}overlap (${c.overlap_minutes}m) with ${where} ${c.task_type}${timeText ? ` (${timeText})` : ""}`,
      ref: {
        ocs_slot_id: c.ocs_slot_id,
        conflicting_task_id: c.conflicting_task_id,
        with_task_id: c.with_task_id,
        with_kind: c.with_kind,
        campus_code: c.campus_code,
      },
    });
  }
  for (const c of details?.room_clashes || []) {
    const roomLabel = c.room_no || t.room_no || "Room";
    const peer = c.with_faculty || c.faculty_code || "another teacher";
    const timeText = c.time || (c.start_time && c.end_time ? `${c.start_time}–${c.end_time}` : "");
    reasons.push({
      text: `Room clash (${roomLabel}, ${c.overlap_minutes}m) with ${peer}${timeText ? ` (${timeText})` : ""}`,
      ref: {
        ocs_slot_id: c.ocs_slot_id,
        conflicting_task_id: c.conflicting_task_id,
        with_task_id: c.with_task_id,
        with_kind: c.with_kind,
        campus_code: c.campus_code,
      },
    });
  }
  for (const c of details?.batch_clashes || []) {
    const batchLabel = c.batch_display || t.batch_display || "Batch";
    const peer = c.with_faculty || c.faculty_code || "another teacher";
    const timeText = c.time || (c.start_time && c.end_time ? `${c.start_time}–${c.end_time}` : "");
    reasons.push({
      text: `Batch clash (${batchLabel}, ${c.overlap_minutes}m) with ${peer}${timeText ? ` (${timeText})` : ""}`,
      ref: {
        ocs_slot_id: c.ocs_slot_id,
        conflicting_task_id: c.conflicting_task_id,
        with_task_id: c.with_task_id,
        with_kind: c.with_kind,
        campus_code: c.campus_code,
      },
    });
  }

  if (reasons.length === 0) {
    if (t.has_fac_clash) {
      reasons.push({ text: "Faculty/time conflict flagged (overlap details unavailable)", ref: null });
    }
    if (t.has_room_clash) {
      reasons.push({ text: `Room conflict flagged (${t.room_no || "Room"})`, ref: null });
    }
    if (t.has_batch_clash) {
      reasons.push({ text: `Batch conflict flagged (${t.batch_display || "Batch"})`, ref: null });
    }
  }

  const seen = new Set<string>();
  return reasons.filter((item) => {
    if (seen.has(item.text)) return false;
    seen.add(item.text);
    return true;
  });
}

function toMins(hhmm: string): number {
  const [h, m] = hhmm.split(":").map(Number);
  return (h || 0) * 60 + (m || 0);
}

export default function FacultyDprPage() {
  const { user, loading } = useAuthGuard({ permissions: ["faculty_dpr"] });
  const router = useRouter();
  const [meta, setMeta] = useState<BootstrapData | null>(null);
  const [search, setSearch] = useState("");
  const [dirFilter, setDirFilter] = useState<"ALL" | "MULTI" | "SPECIAL" | "BIRTHDAY">("ALL");
  const [selectedFacultyId, setSelectedFacultyId] = useState<number>(0);
  const [date, setDate] = useState(() => getTodayIstYmd());
  const [scheduleViewMode, setScheduleViewMode] = useState<"day" | "upcoming">("day");
  const [upcomingFrom, setUpcomingFrom] = useState(() => getTodayIstYmd());
  const [upcomingTo, setUpcomingTo] = useState(() => shiftDateYmd(getTodayIstYmd(), 30));
  const [upcomingData, setUpcomingData] = useState<UpcomingScheduleResponse | null>(null);
  const [upcomingLoading, setUpcomingLoading] = useState(false);
  const [editingDateOverride, setEditingDateOverride] = useState<string | null>(null);
  const [dpr, setDpr] = useState<FacultyDprResponse | null>(null);
  const [busy, setBusy] = useState(false);

  const [slotDrawerOpen, setSlotDrawerOpen] = useState(false);
  const [editingSlotForDrawer, setEditingSlotForDrawer] = useState<OcsSlotItem | null>(null);
  const [editingDprTaskForDrawer, setEditingDprTaskForDrawer] = useState<DprTaskItem | null>(null);
  const [loadingClashKey, setLoadingClashKey] = useState<string | null>(null);
  const [fullDprOpen, setFullDprOpen] = useState(false);
  const [paperDrawerOpen, setPaperDrawerOpen] = useState(false);
  const [paperSummaryOverride, setPaperSummaryOverride] = useState<QuestionPaperSummary | null>(null);
  const [teacherPlansOpen, setTeacherPlansOpen] = useState(false);
  const [teacherPlans, setTeacherPlans] = useState<TeacherScopedPlanItem[]>([]);
  const [teacherPlansLoading, setTeacherPlansLoading] = useState(false);
  const [noticesListOpen, setNoticesListOpen] = useState(false);
  const [noticesListTab, setNoticesListTab] = useState<"active" | "rejected">("active");
  const [facultyNotices, setFacultyNotices] = useState<TeacherNoticeItem[]>([]);
  const [facultyNoticesLoading, setFacultyNoticesLoading] = useState(false);
  const [facultyNoticeCounts, setFacultyNoticeCounts] = useState({
    active: 0,
    pendingObjections: 0,
    rejected: 0,
  });
  const [selectedNoticeId, setSelectedNoticeId] = useState<number | null>(null);
  const [noticeReviewBusyId, setNoticeReviewBusyId] = useState<number | null>(null);
  const [notifyModalOpen, setNotifyModalOpen] = useState(false);
  const [notifyNote, setNotifyNote] = useState("");
  const [notifySending, setNotifySending] = useState(false);
  const [deleteSlotModal, setDeleteSlotModal] = useState<{
    kind: "ocs" | "manual";
    id: number;
    label: string;
    details: string;
    isStarted?: boolean;
  } | null>(null);
  const canAdminManageStarted = Boolean(
    user?.is_super_admin || user?.role === "ADMIN_HEAD" || user?.role === "ACADEMIC_HEAD"
  );
  const [deletingSlot, setDeletingSlot] = useState(false);
  const [formMsg, setFormMsg] = useState<string | null>(null);
  const [visEditing, setVisEditing] = useState(false);
  const [visMode, setVisMode] = useState<"GLOBAL" | "WING_SCOPED">("WING_SCOPED");
  const [visCampusIds, setVisCampusIds] = useState<number[]>([]);
  const [visSaving, setVisSaving] = useState(false);
  const [downloadingPdf, setDownloadingPdf] = useState<"daily" | "weekly" | "full" | null>(null);
  const [fullDprPdfErr, setFullDprPdfErr] = useState<string | null>(null);
  const dprReqRef = useRef(0);
  const upcomingReqRef = useRef(0);
  const [subTaskMap, setSubTaskMap] = useState<Record<number, number>>({});
  const [subBusyId, setSubBusyId] = useState<number | null>(null);
  const [subConflict, setSubConflict] = useState<{
    taskId: number;
    substituteId: number;
    message: string;
    clash: ClashDetails | null;
  } | null>(null);
  const [promptDialog, setPromptDialog] = useState<PromptConfirmDialogConfig | null>(null);
  const [applyLeaveOpen, setApplyLeaveOpen] = useState(false);

  useEffect(() => {
    if (!user) return;
    const urlCode =
      typeof window !== "undefined"
        ? new URLSearchParams(window.location.search).get("code")?.trim() || ""
        : "";
    const urlOpen =
      typeof window !== "undefined"
        ? new URLSearchParams(window.location.search).get("open")?.trim().toLowerCase() || ""
        : "";

    apiRequest<{ success: boolean; data: BootstrapData }>("/meta/bootstrap")
      .then((res) => {
        setMeta(res.data);
        const match = urlCode
          ? res.data.faculty.find(
              (f) => f.faculty_code.toUpperCase() === urlCode.toUpperCase()
            )
          : res.data.faculty.find((f) => f.faculty_code === "RSZ");
        setSelectedFacultyId(match?.id || res.data.faculty[0]?.id || 0);
        if (urlCode) setSearch(urlCode);
        if (urlOpen === "plan") setTeacherPlansOpen(true);
        if (urlOpen === "papers") setPaperDrawerOpen(true);
      })
      .catch((err) => {
        setFormMsg(err instanceof Error ? err.message : "Failed to load faculty directory.");
      });
  }, [user]);

  const birthdayCount = useMemo(
    () => (meta?.faculty || []).filter((f) => Boolean(f.is_birthday_today)).length,
    [meta]
  );

  const filteredFaculty = useMemo(() => {
    if (!meta) return [];
    const q = search.trim().toLowerCase();
    return meta.faculty.filter((f) => {
      if (dirFilter === "MULTI" && (f.campuses?.length || 0) <= 1) return false;
      if (dirFilter === "BIRTHDAY" && !f.is_birthday_today) return false;
      if (
        dirFilter === "SPECIAL" &&
        f.monitoring_enabled &&
        !f.is_hod_excluded &&
        f.min_daily_duty_minutes === 480
      ) {
        return false;
      }
      if (!q) return true;
      return (
        f.faculty_code.toLowerCase().includes(q) ||
        f.name.toLowerCase().includes(q) ||
        (f.emp_code || "").includes(q) ||
        (f.subject || "").toLowerCase().includes(q)
      );
    });
  }, [meta, search, dirFilter]);

  const loadDpr = useCallback(async () => {
    if (!selectedFacultyId) return;
    const reqId = ++dprReqRef.current;
    setBusy(true);
    try {
      const res = await apiRequest<{ success: boolean; data: FacultyDprResponse }>(
        `/faculty/${selectedFacultyId}/dpr?date=${encodeURIComponent(date)}`
      );
      if (reqId !== dprReqRef.current) return;
      setDpr(res.data);
      setPaperSummaryOverride(null);
    } catch (err) {
      if (reqId !== dprReqRef.current) return;
      setDpr(null);
      setFormMsg(err instanceof Error ? err.message : "Failed to load DPR timeline.");
    } finally {
      if (reqId === dprReqRef.current) setBusy(false);
    }
  }, [selectedFacultyId, date]);

  useEffect(() => {
    if (!user || selectedFacultyId <= 0) return;
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) void loadDpr();
    });
    return () => {
      cancelled = true;
    };
  }, [user, selectedFacultyId, date, loadDpr]);

  const loadUpcoming = useCallback(async () => {
    if (!selectedFacultyId) return;
    const reqId = ++upcomingReqRef.current;
    setUpcomingLoading(true);
    try {
      const qs = new URLSearchParams({
        date_from: upcomingFrom,
        date_to: upcomingTo,
      });
      const res = await apiRequest<{ success: boolean; data: UpcomingScheduleResponse }>(
        `/faculty/${selectedFacultyId}/upcoming-schedule?${qs.toString()}`
      );
      if (reqId !== upcomingReqRef.current) return;
      setUpcomingData(res.data);
    } catch (err) {
      if (reqId !== upcomingReqRef.current) return;
      setUpcomingData(null);
      setFormMsg(err instanceof Error ? err.message : "Failed to load upcoming planned schedule.");
    } finally {
      if (reqId === upcomingReqRef.current) setUpcomingLoading(false);
    }
  }, [selectedFacultyId, upcomingFrom, upcomingTo]);

  useEffect(() => {
    if (!user || selectedFacultyId <= 0 || scheduleViewMode !== "upcoming") return;
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) void loadUpcoming();
    });
    return () => {
      cancelled = true;
    };
  }, [user, selectedFacultyId, scheduleViewMode, loadUpcoming]);

  const canManageDpr = userHasPermission(user, "faculty_dpr");
  const canUseOcsScheduler = userHasPermission(user, "ocs_scheduler");

  function closeSlotDrawer() {
    setSlotDrawerOpen(false);
    setEditingSlotForDrawer(null);
    setEditingDprTaskForDrawer(null);
    setEditingDateOverride(null);
  }

  function openEditMergedTask(t: DprTaskItem, overrideDate?: string) {
    if (!dpr) return;
    setFormMsg(null);
    const slotDate = overrideDate || dpr.schedule_date;
    setEditingDateOverride(overrideDate || null);
    if (t.ocs_slot_id && canUseOcsScheduler) {
      setEditingDprTaskForDrawer(null);
      setEditingSlotForDrawer({
        id: t.ocs_slot_id,
        ocs_division_id: t.ocs_division_id ?? null,
        schedule_date: slotDate,
        campus_id: t.campus_id ?? dpr.faculty.home_campus_id ?? 0,
        campus_code: t.campus_code,
        building_id: t.building_id ?? 0,
        building_code: t.building_code,
        room_id: t.room_id ?? null,
        room_no: t.room_no,
        batch_id: t.batch_id ?? null,
        batch_display: t.batch_display,
        short_class_label: t.short_class_label,
        faculty_id: t.faculty_id ?? dpr.faculty.id,
        faculty_code: t.faculty_code ?? dpr.faculty.faculty_code,
        faculty_name: t.faculty_name ?? dpr.faculty.name,
        substitute_faculty_id: t.substitute_faculty_id ?? null,
        emp_code: dpr.faculty.emp_code ?? null,
        subject: t.subject,
        topic_name: t.topic_name ?? null,
        planned_dsp_lecture_id: t.planned_dsp_lecture_id ?? null,
        task_type: t.task_type,
        is_self_study: Boolean(t.is_self_study),
        execution_campus_id: t.credit_campus_id ?? t.campus_id ?? null,
        execution_campus_code: t.credit_campus_code ?? t.campus_code ?? null,
        start_time: t.start_time,
        end_time: t.end_time,
        time_key: `${t.start_time}-${t.end_time}`,
        duration_minutes: t.duration_minutes,
        status: t.status,
        has_fac_clash: t.has_fac_clash,
        has_room_clash: t.has_room_clash,
        has_batch_clash: Boolean(t.has_batch_clash),
        clash_details: t.clash_details,
        has_started: t.has_started,
        has_historical_records: t.has_historical_records,
      });
      setSlotDrawerOpen(true);
      return;
    }
    if (!t.ocs_slot_id && (canManageDpr || canUseOcsScheduler)) {
      setEditingSlotForDrawer(null);
      setEditingDprTaskForDrawer(t);
      setSlotDrawerOpen(true);
    }
  }

  async function openConflictSlotForAdjust(ref: ConflictTargetRef, key: string) {
    if (loadingClashKey) return;
    setLoadingClashKey(key);
    setFormMsg(null);
    try {
      const target = await fetchConflictSlotTarget(ref);
      setEditingDateOverride(target.scheduleDate || null);
      if (target.kind === "ocs") {
        setEditingDprTaskForDrawer(null);
        setEditingSlotForDrawer(target.slot);
      } else {
        setEditingSlotForDrawer(null);
        setEditingDprTaskForDrawer(target.task);
      }
      setSlotDrawerOpen(true);
    } catch (err) {
      setFormMsg(err instanceof Error ? err.message : "Could not load conflicting slot details.");
    } finally {
      setLoadingClashKey(null);
    }
  }

  const canViewPlans =
    userHasPermission(user, "faculty_dpr") ||
    userHasPermission(user, "ocs_scheduler") ||
    userHasPermission(user, "user_access_management") ||
    userHasPermission(user, "reports_all_faculty");

  const loadTeacherPlans = useCallback(
    async (targetFacultyId: number) => {
      if (!user || !canViewPlans || targetFacultyId <= 0) return;
      setTeacherPlansLoading(true);
      try {
        const res = await apiRequest<{
          success: boolean;
          data: { plans?: TeacherScopedPlanItem[] };
        }>(`/governance/dsp?owner_faculty_id=${targetFacultyId}`);
        setTeacherPlans(res.data?.plans || []);
      } catch {
        setTeacherPlans([]);
      } finally {
        setTeacherPlansLoading(false);
      }
    },
    [user, canViewPlans]
  );

  useEffect(() => {
    if (!user || !canViewPlans || selectedFacultyId <= 0) return;
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) {
        void loadTeacherPlans(selectedFacultyId);
      }
    });
    return () => {
      cancelled = true;
    };
  }, [user, canViewPlans, selectedFacultyId, loadTeacherPlans]);

  const canViewNotices =
    userHasPermission(user, "notices_dispatch") ||
    userHasPermission(user, "resolutions_approval");
  const canReviewObjections = Boolean(
    user?.is_super_admin ||
      user?.role === "ADMIN_HEAD" ||
      userHasPermission(user, "resolutions_approval")
  );

  const loadFacultyNotices = useCallback(
    async (targetFacultyId: number) => {
      if (!user || !canViewNotices || targetFacultyId <= 0) return;
      setFacultyNoticesLoading(true);
      try {
        const res = await apiRequest<{
          success: boolean;
          active_count?: number;
          pending_objections_count?: number;
          rejected_count?: number;
          data: TeacherNoticeItem[];
        }>(`/admin/notices?faculty_id=${targetFacultyId}&reply_status=ALL`);
        const rows = res.data || [];
        const rejectedRows = rows.filter(
          (n) =>
            n.reply_status === "NOTICE_REJECTED" ||
            n.reply_status === "OBJECTION_APPROVED"
        );
        const pendingRows = rows.filter((n) => n.reply_status === "OBJECTION_PENDING");
        setFacultyNotices(rows);
        setFacultyNoticeCounts({
          active:
            typeof res.active_count === "number"
              ? res.active_count
              : rows.length - rejectedRows.length,
          pendingObjections:
            typeof res.pending_objections_count === "number"
              ? res.pending_objections_count
              : pendingRows.length,
          rejected:
            typeof res.rejected_count === "number"
              ? res.rejected_count
              : rejectedRows.length,
        });
      } catch {
        setFacultyNotices([]);
        setFacultyNoticeCounts({ active: 0, pendingObjections: 0, rejected: 0 });
      } finally {
        setFacultyNoticesLoading(false);
      }
    },
    [user, canViewNotices]
  );

  useEffect(() => {
    if (!user || !canViewNotices || selectedFacultyId <= 0) return;
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) {
        setSelectedNoticeId(null);
        setNoticesListTab("active");
        void loadFacultyNotices(selectedFacultyId);
      }
    });
    return () => {
      cancelled = true;
    };
  }, [user, canViewNotices, selectedFacultyId, loadFacultyNotices]);

  const activeFacultyNotices = useMemo(
    () =>
      facultyNotices.filter(
        (n) =>
          n.reply_status !== "NOTICE_REJECTED" &&
          n.reply_status !== "OBJECTION_APPROVED"
      ),
    [facultyNotices]
  );
  const rejectedFacultyNotices = useMemo(
    () =>
      facultyNotices.filter(
        (n) =>
          n.reply_status === "NOTICE_REJECTED" ||
          n.reply_status === "OBJECTION_APPROVED"
      ),
    [facultyNotices]
  );
  const selectedFacultyNotice = useMemo(
    () =>
      selectedNoticeId === null
        ? null
        : facultyNotices.find((n) => n.id === selectedNoticeId) || null,
    [facultyNotices, selectedNoticeId]
  );

  async function handleNoticeLetterPdf(notice: TeacherNoticeItem) {
    try {
      await downloadFormalNoticePdf(
        notice.id,
        notice.reference_no || notice.faculty?.faculty_code || String(notice.id)
      );
    } catch (err) {
      setFormMsg(
        err instanceof Error ? err.message : "Failed to download Official Notice PDF."
      );
    }
  }

  async function handleReviewNoticeReply(
    noticeId: number,
    decision: "APPROVE_NOTICE" | "REJECT_NOTICE",
    reviewNote: string
  ): Promise<boolean> {
    if (noticeReviewBusyId !== null) return false;
    setNoticeReviewBusyId(noticeId);
    setFormMsg(null);
    try {
      const res = await apiRequest<{ success: boolean; message?: string }>(
        `/admin/notices/${noticeId}/review-reply`,
        {
          method: "POST",
          body: JSON.stringify({
            decision,
            ah_review_note: reviewNote.trim(),
          }),
        }
      );
      setFormMsg(res.message || "Notice decision saved.");
      if (selectedFacultyId > 0) {
        await loadFacultyNotices(selectedFacultyId);
      }
      return true;
    } catch (err) {
      setFormMsg(
        err instanceof Error ? err.message : "Unable to submit notice decision."
      );
      return false;
    } finally {
      setNoticeReviewBusyId(null);
    }
  }

  async function handleConfirmDeleteSlot(reason?: string) {
    if (!deleteSlotModal || deletingSlot) return;
    setDeletingSlot(true);
    setFormMsg(null);
    const target = deleteSlotModal;
    const cleanReason = (reason || "").trim();
    try {
      const baseEndpoint =
        target.kind === "ocs"
          ? `/ocs/slots/${target.id}`
          : `/dpr-tasks/${target.id}`;
      const endpoint = cleanReason
        ? `${baseEndpoint}?reason=${encodeURIComponent(cleanReason)}`
        : baseEndpoint;
      await apiRequest(endpoint, { method: "DELETE" });
      if (
        (target.kind === "ocs" && editingSlotForDrawer?.id === target.id) ||
        (target.kind === "manual" && editingDprTaskForDrawer?.id === target.id)
      ) {
        closeSlotDrawer();
      }
      setDeleteSlotModal(null);
      setFormMsg(
        target.isStarted
          ? "Started slot cancelled (archived with reason) & Faculty/Floor notified."
          : target.kind === "ocs"
            ? "Slot removed & Faculty DPR synced."
            : "Removed manual duty slot."
      );
      if (typeof window !== "undefined") {
        window.dispatchEvent(new Event("pcp:notifications-refresh"));
      }
      await loadDpr();
      if (scheduleViewMode === "upcoming") {
        await loadUpcoming();
      }
    } catch (err) {
      setDeleteSlotModal(null);
      setFormMsg(err instanceof Error ? err.message : "Delete failed.");
      await loadDpr();
    } finally {
      setDeletingSlot(false);
    }
  }

  async function handleNotifySchedule(e: React.FormEvent) {
    e.preventDefault();
    if (!dpr?.faculty?.id || notifySending) return;
    setNotifySending(true);
    setFormMsg(null);
    try {
      const res = await apiRequest<{ success: boolean; message?: string }>(
        `/faculty/${dpr.faculty.id}/notify-schedule`,
        {
          method: "POST",
          body: JSON.stringify({
            schedule_date: date,
            note: notifyNote.trim() || null,
          }),
        }
      );
      setNotifyModalOpen(false);
      setNotifyNote("");
      setFormMsg(res.message || `Schedule update notification sent to ${dpr.faculty.faculty_code}.`);
    } catch (err) {
      setFormMsg(err instanceof Error ? err.message : "Failed to send schedule notification.");
    } finally {
      setNotifySending(false);
    }
  }

  async function handleAssignDprSubstitute(taskId: number, substituteId: number | null) {
    if (substituteId === 0) {
      setFormMsg("Select a substitute teacher first.");
      return;
    }
    setSubBusyId(taskId);
    setFormMsg(null);
    try {
      const res = await apiRequest<{ message?: string }>(`/dpr-tasks/${taskId}/assign-substitute`, {
        method: "POST",
        body: JSON.stringify({
          substitute_faculty_id: substituteId,
        }),
      });
      setSubConflict((prev) => (prev?.taskId === taskId ? null : prev));
      setFormMsg(res.message || "Substitute updated.");
      await loadDpr();
    } catch (err) {
      if (err instanceof ApiError && err.status === 409 && substituteId) {
        const clashData = (err.data as { data?: ClashDetails } | null)?.data ?? null;
        setSubConflict({
          taskId,
          substituteId,
          message: err.message,
          clash: clashData,
        });
        return;
      }
      setFormMsg(err instanceof Error ? err.message : "Failed to update substitute.");
    } finally {
      setSubBusyId(null);
    }
  }

  async function saveFacultyWingVisibility() {
    if (!dpr?.faculty?.id) return;
    if (visMode === "WING_SCOPED" && visCampusIds.length === 0) {
      setFormMsg("Select at least one wing/campus for scoped teachers.");
      return;
    }
    setVisSaving(true);
    setFormMsg(null);
    try {
      const res = await apiRequest<{
        success: boolean;
        message?: string;
      }>(`/faculty/${dpr.faculty.id}/visibility`, {
        method: "PUT",
        body: JSON.stringify({
          visibility_mode: visMode,
          visible_campus_ids: visMode === "WING_SCOPED" ? visCampusIds : [],
        }),
      });
      const boot = await apiRequest<{ success: boolean; data: BootstrapData }>("/meta/bootstrap");
      setMeta(boot.data);
      setVisEditing(false);
      setFormMsg(res.message || "Teacher wing visibility updated.");
      await loadDpr();
    } catch (err) {
      setFormMsg(err instanceof ApiError ? err.message : "Failed to update wing visibility.");
    } finally {
      setVisSaving(false);
    }
  }

  if (loading || !user) {
    return <LoadingState label="Loading Faculty DPR workspace..." />;
  }

  const allTaskMins = (dpr?.tasks || []).flatMap((t) => [toMins(t.start_time), toMins(t.end_time)]);
  const minTaskMin = allTaskMins.length > 0 ? Math.min(...allTaskMins) : 360;
  const maxTaskMin = allTaskMins.length > 0 ? Math.max(...allTaskMins) : 1260;
  const rulerStart = Math.max(0, Math.min(360, Math.floor(minTaskMin / 60) * 60));
  const rulerEnd = Math.min(1440, Math.max(1260, Math.ceil(maxTaskMin / 60) * 60));
  const rulerSpan = Math.max(60, rulerEnd - rulerStart);
  const fmtRuler = (m: number) => {
    const h = Math.floor(m / 60) % 24;
    const ampm = h >= 12 ? "PM" : "AM";
    const h12 = h % 12 === 0 ? 12 : h % 12;
    return `${String(h12).padStart(2, "0")}:00 ${ampm}`;
  };
  const metaFac = meta?.faculty.find((f) => f.id === dpr?.faculty.id);
  const metaCampuses = meta?.shareable_campuses || meta?.campuses || [];
  const dprHomeCampusCode =
    dpr?.faculty.home_campus_code ||
    (dpr?.faculty as { home_campus?: { code?: string | null } } | undefined)?.home_campus?.code ||
    metaFac?.home_campus_code ||
    (dpr?.faculty.home_campus_id
      ? metaCampuses.find((c) => c.id === dpr.faculty.home_campus_id)?.code
      : null) ||
    (metaFac?.visible_campus_ids?.length === 1
      ? metaCampuses.find((c) => c.id === metaFac.visible_campus_ids?.[0])?.code
      : null) ||
    null;

  return (
    <AppShell
      user={user}
      title="Teacher Daily Record"
      subtitle="Daily teacher schedule, attendance & record"
      headerActions={
        <div className="flex items-center gap-1.5 w-full sm:w-auto">
          <input
            type="date"
            value={date}
            onChange={(e) => setDate(e.target.value)}
            className="px-2.5 py-1.5 text-xs font-medium border border-slate-200 rounded-lg bg-white text-[#010440] tabular-nums shrink-0"
          />
          <div className="relative flex-1 sm:w-64 min-w-0">
            <Search className="w-3.5 h-3.5 text-[#4B71BF] absolute left-2.5 top-2" />
            <input
              type="text"
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder="Search code, EMP, name..."
              className="w-full pl-8 pr-2.5 py-1.5 text-xs border border-slate-200 rounded-lg bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
            />
          </div>
        </div>
      }
    >
      <div className="grid grid-cols-1 lg:grid-cols-12 gap-4 xl:gap-5">
        {/* Directory */}
        <div className="lg:col-span-4 xl:col-span-3 card-clean rounded-xl p-3.5 space-y-3 h-fit">

          <div className="flex flex-wrap gap-1.5">
            {[
              { id: "ALL", label: `All (${meta?.faculty.length || 0})` },
              { id: "MULTI", label: "Multi-Campus" },
              { id: "BIRTHDAY", label: `Birthdays (${birthdayCount})` },
              { id: "SPECIAL", label: "HOD / Board / Custom" },
            ].map((chip) => (
              <button
                key={chip.id}
                type="button"
                onClick={() => setDirFilter(chip.id as typeof dirFilter)}
                className={`inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg text-[11px] font-semibold border btn-tactile ${
                  dirFilter === chip.id
                    ? chip.id === "BIRTHDAY"
                      ? "bg-[#99A637] text-[#010440] border-[#99A637]"
                      : "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                    : chip.id === "BIRTHDAY" && birthdayCount > 0
                      ? "bg-[#99A637]/15 text-[#010440] border-[#99A637]/60 hover:border-[#99A637]"
                      : "bg-white text-slate-700 border-slate-200 hover:border-[#3B4FBF]/45"
                }`}
              >
                {chip.id === "BIRTHDAY" && <Cake className="w-3 h-3 shrink-0" />}
                {chip.label}
              </button>
            ))}
          </div>

          <div className="max-h-[40vh] lg:max-h-[62vh] overflow-y-auto ocs-scroll divide-y divide-[#CCD3D9]/50 border border-slate-200/80 rounded-lg">
            {filteredFaculty.map((f) => {
              const active = f.id === selectedFacultyId;
              return (
                <button
                  key={f.id}
                  type="button"
                  onClick={() => {
                    if (f.id !== selectedFacultyId) {
                      setUpcomingData(null);
                      setDpr(null);
                      setFullDprPdfErr(null);
                    }
                    setSelectedFacultyId(f.id);
                  }}
                  className={`w-full text-left px-3 py-2.5 text-xs transition-colors ${
                    active
                      ? "bg-[#3B4FBF]/[0.10] hover:bg-[#3B4FBF]/[0.14] text-[#010440]"
                      : "hover:bg-[#F6F8FA] text-[#010440]"
                  }`}
                >
                  <div className="flex items-center justify-between gap-2">
                    <span className="font-mono font-bold tabular-nums">
                      {f.faculty_code} {f.emp_code ? `· ${f.emp_code}` : ""}
                    </span>
                    <div className="flex items-center gap-1">
                      {f.is_birthday_today && (
                        <span
                          title="Birthday Today!"
                          className={`inline-flex items-center gap-0.5 text-[10px] px-1.5 py-0.5 rounded font-bold ${
                            active
                              ? "bg-[#99A637] text-[#010440]"
                              : "bg-[#99A637]/20 text-[#010440] border border-[#99A637]/60"
                          }`}
                        >
                          <Cake className="w-2.5 h-2.5" />
                          B&apos;day
                        </span>
                      )}
                      {f.is_active === false && (
                        <span
                          className={`text-[10px] px-1.5 py-0.5 rounded font-semibold ${
                            active
                              ? "bg-rose-100 text-rose-800 border border-rose-200"
                              : "bg-rose-50 text-rose-700"
                          }`}
                        >
                          DEACTIVATED
                        </span>
                      )}
                      {(f.visibility_mode === "WING_SCOPED") ? (
                        <span
                          className={`text-[10px] px-1.5 py-0.5 rounded font-semibold ${
                            active
                              ? "bg-amber-100 text-amber-900 border border-amber-300"
                              : "bg-amber-50 text-amber-800 border border-amber-200"
                          }`}
                        >
                          Scoped
                        </span>
                      ) : (f.campuses?.length || 0) > 1 ? (
                        <span
                          className={`text-[10px] px-1.5 py-0.5 rounded font-semibold ${
                            active
                              ? "bg-[#99A637]/25 text-[#3b4210] border border-[#99A637]/50"
                              : "bg-[#99A637]/15 text-[#495113]"
                          }`}
                        >
                          {f.campuses?.length} Campuses
                        </span>
                      ) : null}
                      <span
                        className={`text-[10px] px-1.5 py-0.5 rounded font-semibold ${
                          active ? "bg-[#3B4FBF] text-white" : "bg-[#F6F8FA] text-[#4B71BF]"
                        }`}
                      >
                        {f.home_campus_code || "NA"}
                      </span>
                    </div>
                  </div>
                  <div className={`truncate mt-0.5 ${active ? "text-slate-700 font-medium" : "text-slate-700"}`}>
                    {f.name} {f.subject ? `(${f.subject})` : ""}
                  </div>
                </button>
              );
            })}
          </div>
        </div>

        {/* Right Daily DPR Timeline */}
        <div className="lg:col-span-8 xl:col-span-9 space-y-4">
          {busy || !dpr ? (
            busy ? (
              <LoadingState label="Loading unified faculty DPR..." compact />
            ) : (
              <div className="card-clean rounded-xl p-10 text-center text-sm text-slate-600">
                Select a faculty member.
              </div>
            )
          ) : (
            <>
              <div className="card-clean rounded-xl p-5 space-y-4">
                <div className="space-y-3">
                  <div className="flex flex-col lg:flex-row lg:items-start lg:justify-between gap-3">
                    <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-center gap-2">
                      <span className="font-mono font-bold text-sm px-2.5 py-1 rounded-lg bg-[#010440] text-white">
                        {dpr.faculty.faculty_code}
                      </span>
                      <h2 className="text-lg font-bold text-[#010440]">{dpr.faculty.name}</h2>
                      {dpr.faculty.emp_code && (
                        <span className="text-xs font-mono px-2 py-0.5 rounded-md bg-[#F6F8FA] border border-slate-200 text-[#4B71BF] tabular-nums">
                          EMP {dpr.faculty.emp_code}
                        </span>
                      )}
                      {dpr.faculty.is_hod_excluded && (
                        <span className="text-[11px] px-2 py-0.5 rounded-md bg-[#3B4FBF]/10 text-[#3B4FBF] font-semibold">
                          HOD / Academic Head
                        </span>
                      )}
                      {!dpr.faculty.monitoring_enabled && (
                        <span className="text-[11px] px-2 py-0.5 rounded-md bg-[#CCD3D9]/40 text-[#010440] font-semibold">
                          Board-Batch / Part-Time
                        </span>
                      )}
                      {(dpr.faculty.is_birthday_today || dpr.faculty.is_birthday_on_date) && (
                        <span className="inline-flex items-center gap-1 text-[11px] px-2.5 py-0.5 rounded-lg bg-[#99A637]/20 border border-[#99A637] text-[#010440] font-bold">
                          <Cake className="w-3.5 h-3.5" />
                          {dpr.faculty.is_birthday_today
                            ? `Birthday Today (${dpr.faculty.birth_day_label || "Today"})`
                            : `Birthday on ${dpr.faculty.birth_day_label || date}`}
                        </span>
                      )}
                    </div>
                    <div className="flex flex-wrap items-center gap-2 mt-1.5 text-xs text-slate-600">
                      <span>
                        Home Campus: <strong>{dprHomeCampusCode || "N/A"}</strong> ·
                        Norm:{" "}
                        <strong className="tabular-nums">
                          {formatDurationMinutes(dpr.faculty.min_daily_duty_minutes)}
                        </strong>
                      </span>
                      <span
                        className={`inline-flex items-center gap-1 px-2 py-0.5 rounded-lg border text-[10px] font-bold ${
                          meta?.faculty.find((f) => f.id === dpr.faculty.id)?.visibility_mode ===
                          "GLOBAL"
                            ? "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                            : "bg-amber-50 border-amber-200 text-amber-800"
                        }`}
                      >
                        {meta?.faculty.find((f) => f.id === dpr.faculty.id)?.visibility_mode ===
                        "GLOBAL"
                          ? "Global (All Wings)"
                          : `Wing-Scoped: ${(
                              meta?.faculty.find((f) => f.id === dpr.faculty.id)
                                ?.visible_campus_ids || []
                            )
                              .map(
                                (cid) =>
                                  (meta?.shareable_campuses || meta?.campuses || []).find(
                                    (c) => c.id === cid
                                  )?.code || `#${cid}`
                              )
                              .join(", ") || dprHomeCampusCode || "Scoped"}`}
                      </span>
                      <InfoHint
                        title="Wing Access"
                        text="Global: visible across all wings. Wing-Scoped: visible only in the listed wings. Change access in Users & Access."
                      />
                      <Link
                        href="/users"
                        className="text-[10px] font-semibold text-[#3B4FBF] hover:underline whitespace-nowrap"
                      >
                        Edit Access →
                      </Link>
                      {(() => {
                        const matched = meta?.faculty.find((f) => f.id === dpr.faculty.id);
                        const isSuper = Boolean(user.is_super_admin || user.role === "ADMIN_HEAD");
                        if (
                          !isSuper &&
                          matched?.visibility_mode === "WING_SCOPED" &&
                          dprHomeCampusCode
                        ) {
                          return (
                            <span className="text-[11px] text-amber-800 font-medium">
                              · Shared by Primary Branch ({dprHomeCampusCode})
                            </span>
                          );
                        }
                        return null;
                      })()}
                    </div>
                    {visEditing && (
                      <div className="mt-2.5 p-3 rounded-lg bg-[#F6F8FA] border border-slate-200 space-y-2 text-xs">
                        {(() => {
                          const isSuper = Boolean(user.is_super_admin || user.role === "ADMIN_HEAD");
                          const campusChoices = meta?.shareable_campuses || meta?.campuses || [];
                          const homeId = dpr.faculty.home_campus_id;
                          return (
                            <>
                              <div className="flex flex-wrap items-center justify-between gap-2">
                                <span className="font-bold text-[#010440]">
                                  {isSuper
                                    ? "Teacher Wing Scope"
                                    : `Primary Branch Sharing (${dprHomeCampusCode || "Home Wing"})`}
                                </span>
                                <div className="flex items-center gap-1.5">
                                  {(["GLOBAL", "WING_SCOPED"] as const)
                                    .filter((m) => m === "WING_SCOPED" || isSuper)
                                    .map((m) => (
                                      <button
                                        key={m}
                                        type="button"
                                        onClick={() => setVisMode(m)}
                                        className={`px-2.5 py-1 rounded-lg border text-[11px] font-semibold btn-tactile ${
                                          visMode === m
                                            ? "bg-[#3B4FBF] !text-white border-[#3B4FBF]"
                                            : "bg-white text-[#010440] border-slate-200"
                                        }`}
                                      >
                                        {m === "GLOBAL" ? "All Wings (Global)" : "Specific Wing(s)"}
                                      </button>
                                    ))}
                                </div>
                              </div>
                              {visMode === "WING_SCOPED" && (
                                <div className="flex flex-wrap gap-2">
                                  {campusChoices.map((c) => {
                                    const checked = visCampusIds.includes(c.id);
                                    const isLockedPrimary = !isSuper && homeId === c.id;
                                    return (
                                      <label
                                        key={c.id}
                                        className={`inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg border text-[11px] ${
                                          isLockedPrimary ? "cursor-default" : "cursor-pointer"
                                        } ${
                                          checked
                                            ? "bg-white border-[#3B4FBF] font-semibold text-[#010440]"
                                            : "bg-white/70 border-slate-200 text-slate-700"
                                        }`}
                                      >
                                        <input
                                          type="checkbox"
                                          checked={checked}
                                          disabled={isLockedPrimary}
                                          onChange={() => {
                                            if (isLockedPrimary) return;
                                            setVisCampusIds((prev) =>
                                              prev.includes(c.id)
                                                ? prev.filter((id) => id !== c.id)
                                                : [...prev, c.id]
                                            );
                                          }}
                                        />
                                        {c.code}
                                        {homeId === c.id ? " (Primary)" : ""}
                                      </label>
                                    );
                                  })}
                                </div>
                              )}
                            </>
                          );
                        })()}
                        <div className="flex justify-end">
                          <button
                            type="button"
                            disabled={visSaving}
                            onClick={() => void saveFacultyWingVisibility()}
                            className="px-3 py-1 rounded-lg bg-[#010440] hover:bg-[#3B4FBF] !text-white border-0 text-[11px] font-semibold btn-tactile disabled:opacity-60"
                          >
                            {visSaving ? "Saving..." : "Save Wing Scope"}
                          </button>
                        </div>
                      </div>
                    )}
                    </div>

                    {dpr.summary && (
                      <div className="flex flex-wrap items-center gap-2 text-xs tabular-nums shrink-0">
                        <div className="px-3 py-2 rounded-lg bg-[#F6F8FA] border border-slate-200">
                          <div className="text-[10px] font-semibold text-[#4B71BF] uppercase whitespace-nowrap">
                            Effective Duty
                          </div>
                          <div className="font-bold text-[#010440] text-sm">
                            {formatDurationMinutes(
                              dpr.summary.effective_duty_minutes ??
                                Math.round(dpr.summary.effective_duty_hours * 60)
                            )}
                          </div>
                          {(dpr.summary.cross_wing_transit_minutes ?? 0) > 0 && (
                            <div className="text-[10px] text-slate-600 whitespace-nowrap">
                              Class {formatDurationMinutes(dpr.summary.pure_class_minutes ?? 0)} + Transfer
                            </div>
                          )}
                        </div>
                        <div className="px-3 py-2 rounded-lg bg-[#F6F8FA] border border-slate-200">
                          <div className="text-[10px] font-semibold text-slate-600 uppercase whitespace-nowrap">
                            Overlap Cut
                          </div>
                          <div className="font-bold text-[#010440] text-sm">
                            -{formatDurationMinutes(dpr.summary.overlap_deducted_minutes)}
                          </div>
                        </div>
                        {(dpr.summary.cross_wing_transit_minutes ?? 0) > 0 && (
                          <div className="px-3 py-2 rounded-lg bg-indigo-50/70 border border-indigo-200">
                            <div className="text-[10px] font-semibold text-[#3B4FBF] uppercase whitespace-nowrap">
                              {(dpr.summary.lunch_travel_minutes ?? 0) > 0
                                ? "Lunch + Wing Transfer"
                                : "Wing Transfer"}
                            </div>
                            <div className="font-bold text-[#010440] text-sm">
                              +{formatDurationMinutes(dpr.summary.cross_wing_transit_minutes ?? 0)}
                            </div>
                            {(dpr.summary.lunch_travel_minutes ?? 0) > 0 &&
                              (dpr.summary.direct_travel_minutes ?? 0) > 0 && (
                                <div className="text-[10px] text-[#3B4FBF] whitespace-nowrap">
                                  {dpr.summary.lunch_travel_minutes}m lunch · {dpr.summary.direct_travel_minutes}m direct
                                </div>
                              )}
                          </div>
                        )}
                      </div>
                    )}
                  </div>

                  <div className="flex flex-wrap items-center gap-1.5">
                    <button
                      type="button"
                      disabled={downloadingPdf !== null}
                      onClick={() => {
                        setDownloadingPdf("full");
                        void downloadTeacherReportPdf(
                          date,
                          dpr.faculty.faculty_code,
                          dpr.faculty.id,
                          undefined,
                          undefined,
                          "full"
                        )
                          .catch((err) =>
                            setFormMsg(
                              err instanceof Error
                                ? err.message
                                : "Failed to download Full DPR PDF."
                            )
                          )
                          .finally(() => setDownloadingPdf(null));
                      }}
                      title="Download Complete DPR, Notices & Compliance Audit PDF"
                      className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-[#010440] text-xs font-semibold whitespace-nowrap btn-tactile disabled:opacity-60"
                    >
                      {downloadingPdf === "full" ? "Preparing..." : "Full PDF"}
                    </button>
                    {userHasPermission(
                      user,
                      "ocs_scheduler",
                      "building_incharge",
                      "user_access_management"
                    ) && (
                      <button
                        type="button"
                        onClick={() => setApplyLeaveOpen(true)}
                        className="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg border border-amber-300 bg-amber-50 hover:bg-amber-100 text-amber-950 text-xs font-bold whitespace-nowrap btn-tactile"
                      >
                        <CalendarOff className="w-3.5 h-3.5" />
                        Apply Leave
                      </button>
                    )}
                    <Link
                      href="/governance?tab=leaves"
                      className="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-[#010440] text-xs font-semibold whitespace-nowrap btn-tactile"
                    >
                      Manage Leaves →
                    </Link>
                    {(userHasPermission(user, "faculty_dpr") ||
                      userHasPermission(user, "ocs_scheduler")) && (
                      <button
                        type="button"
                        onClick={() => {
                          setNotifyNote("");
                          setNotifyModalOpen(true);
                        }}
                        title="Send schedule update alert for this date"
                        className="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg border border-slate-300 bg-white hover:border-[#3B4FBF]/60 hover:bg-[#F6F8FA] text-[#010440] text-xs font-bold whitespace-nowrap btn-tactile"
                      >
                        <BellRing className="w-3.5 h-3.5 text-[#3B4FBF]" />
                        Notify Schedule
                      </button>
                    )}
                    {canViewNotices && (
                      <button
                        type="button"
                        onClick={() => setNoticesListOpen(true)}
                        title="View all official notices, objections, and removed notices for this teacher"
                        className={`inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg border text-xs font-bold whitespace-nowrap btn-tactile ${
                          facultyNoticeCounts.pendingObjections > 0
                            ? "border-amber-300 bg-amber-50 hover:bg-amber-100 text-amber-950"
                            : "border-slate-300 bg-white hover:border-[#3B4FBF]/60 hover:bg-[#F6F8FA] text-[#010440]"
                        }`}
                      >
                        <FileText className="w-3.5 h-3.5 text-[#3B4FBF]" />
                        Notices ({facultyNoticeCounts.active})
                        {facultyNoticeCounts.pendingObjections > 0 && (
                          <span className="px-1.5 py-0.5 rounded-full bg-amber-600 text-white text-[10px] leading-none font-mono">
                            {facultyNoticeCounts.pendingObjections} Obj
                          </span>
                        )}
                      </button>
                    )}
                    {canViewPlans && (
                      <button
                        type="button"
                        onClick={() => setTeacherPlansOpen(true)}
                        title="View this teacher's Lecture Plans"
                        className={`inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg border text-xs font-bold whitespace-nowrap btn-tactile ${
                          teacherPlans.some((p) => (p.flagged_lectures || 0) > 0)
                            ? "border-amber-300 bg-amber-50 hover:bg-amber-100 text-amber-950"
                            : "border-slate-300 bg-white hover:border-[#3B4FBF]/60 hover:bg-[#F6F8FA] text-[#010440]"
                        }`}
                      >
                        <BookOpenCheck className="w-3.5 h-3.5 text-[#3B4FBF]" />
                        Lecture Plans ({teacherPlans.length})
                      </button>
                    )}
                    {(userHasPermission(user, "faculty_dpr") ||
                      userHasPermission(user, "ocs_scheduler") ||
                      userHasPermission(user, "notices_dispatch")) && (
                      <button
                        type="button"
                        onClick={() => setPaperDrawerOpen(true)}
                        title="Assign & review Question Paper tasks"
                        className={`inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg border text-xs font-bold whitespace-nowrap btn-tactile ${
                          (paperSummaryOverride?.overdue ??
                            dpr.profile?.stats?.question_papers_overdue ??
                            0) > 0
                            ? "border-rose-300 bg-rose-50 hover:bg-rose-100 text-rose-900"
                            : "border-slate-300 bg-white hover:border-[#3B4FBF]/60 hover:bg-[#F6F8FA] text-[#010440]"
                        }`}
                      >
                        <FileText className="w-3.5 h-3.5 text-[#3B4FBF]" />
                        Question Papers (
                        {paperSummaryOverride?.total ??
                          dpr.profile?.stats?.question_papers_total ??
                          0}
                        )
                        {(paperSummaryOverride?.overdue ??
                          dpr.profile?.stats?.question_papers_overdue ??
                          0) > 0 && (
                          <span className="px-1.5 py-0.5 rounded-full bg-rose-600 text-white text-[10px] leading-none font-mono">
                            {paperSummaryOverride?.overdue ??
                              dpr.profile?.stats?.question_papers_overdue}{" "}
                            Overdue
                          </span>
                        )}
                      </button>
                    )}
                    {userHasPermission(user, "notices_dispatch") && (
                      <Link
                        href={`/notices?compose=1&faculty_id=${dpr.faculty.id}`}
                        title="Open Notice Studio for this teacher"
                        className="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg border border-[#3B4FBF]/40 bg-[#EEF2FF] hover:bg-[#3B4FBF] hover:text-white text-[#010440] text-xs font-bold whitespace-nowrap btn-tactile"
                      >
                        <Send className="w-3.5 h-3.5" />
                        Send Notice →
                      </Link>
                    )}
                  </div>
                </div>

                {/* Shift Timeline Ruler */}
                <div className="pt-3 border-t border-slate-200/50">
                  <div className="flex items-center justify-between text-[11px] text-slate-600 mb-1.5 font-mono tabular-nums">
                    <span>{fmtRuler(rulerStart)}</span>
                    <span>{fmtRuler(Math.round(rulerStart + rulerSpan * 0.33))}</span>
                    <span>{fmtRuler(Math.round(rulerStart + rulerSpan * 0.67))}</span>
                    <span>{fmtRuler(rulerEnd)}</span>
                  </div>
                  <div className="relative h-9 bg-[#F6F8FA] rounded-lg border border-slate-200 overflow-hidden">
                    {dpr.tasks.map((t) => {
                      const s = toMins(t.start_time);
                      const e = toMins(t.end_time);
                      if (e <= s) return null;
                      const leftPct = Math.max(
                        0,
                        Math.min(100, ((s - rulerStart) / rulerSpan) * 100)
                      );
                      const widthPct = Math.max(
                        1.4,
                        Math.min(100 - leftPct, ((e - s) / rulerSpan) * 100)
                      );
                      const clash = t.has_fac_clash || t.has_room_clash || Boolean(t.has_batch_clash);
                      const typeColor = resolveTaskColorTokens(t.task_type, t.task_color);

                      return (
                        <div
                          key={`bar-${t.id}`}
                          title={`${t.start_time}-${t.end_time} ${t.campus_code} ${t.task_label || t.task_type}`}
                          style={
                            clash
                              ? { left: `${leftPct}%`, width: `${widthPct}%` }
                              : {
                                  left: `${leftPct}%`,
                                  width: `${widthPct}%`,
                                  backgroundColor: typeColor.barBg,
                                  borderColor: typeColor.barBorder,
                                  color: "#010440",
                                }
                          }
                          className={`absolute top-1.5 bottom-1.5 rounded border text-[10px] font-bold px-1 flex items-center truncate ${
                            clash ? "bg-rose-200 border-rose-500 text-rose-950" : ""
                          }`}
                        >
                          {t.campus_code}
                        </div>
                      );
                    })}
                  </div>
                </div>

                {dpr.active_leave && (
                  <div className="p-3 rounded-xl bg-amber-50 border border-amber-300 text-xs text-amber-950 flex flex-wrap items-center justify-between gap-2 font-medium">
                    <div>
                      <strong>ON LEAVE ({dpr.active_leave.status}):</strong>{" "}
                      {dpr.active_leave.leave_type} · {dpr.active_leave.scope_label}
                      {dpr.active_leave.start_time && dpr.active_leave.end_time
                        ? ` (${dpr.active_leave.start_time}–${dpr.active_leave.end_time})`
                        : ""}
                      {dpr.active_leave.reason ? ` — ${dpr.active_leave.reason}` : ""}
                    </div>
                    <span className="text-[11px] font-bold text-amber-900">
                      Assign substitute below for any uncovered duties
                    </span>
                  </div>
                )}

                {dpr.summary?.has_clash && (() => {
                  const bannerItems: Array<{ text: string; ref: ConflictTargetRef | null; key: string }> = [];
                  const seenTexts = new Set<string>();
                  const allClashTasks = [...dpr.tasks, ...(dpr.covered_tasks || [])];
                  for (const ct of allClashTasks) {
                    if (!ct.has_fac_clash && !ct.has_room_clash && !ct.has_batch_clash) continue;
                    const prefix = `${ct.start_time}–${ct.end_time}${ct.campus_code ? ` (${ct.campus_code})` : ""}: `;
                    const reasons = formatTaskClashReasons(ct);
                    reasons.forEach((reason, rIdx) => {
                      const fullText = `${prefix}${reason.text}`;
                      if (seenTexts.has(fullText)) return;
                      seenTexts.add(fullText);
                      bannerItems.push({
                        text: fullText,
                        ref: reason.ref,
                        key: `banner-${ct.id}-${rIdx}`,
                      });
                    });
                  }
                  const hasFacOrCross = allClashTasks.some((ct) => ct.has_fac_clash);

                  return (
                    <div className="p-3 rounded-xl bg-rose-50 border border-rose-200 text-xs text-rose-900 space-y-1.5">
                      <div className="flex items-center gap-2 font-semibold">
                        <AlertTriangle className="w-4 h-4 text-rose-700 shrink-0" />
                        <span>
                          {hasFacOrCross
                            ? "Cross-campus or time conflict detected on this human timeline!"
                            : "Room or batch conflict detected on this timeline!"}
                        </span>
                      </div>
                      {bannerItems.length > 0 ? (
                        <ul className="pl-6 list-disc space-y-1 text-[11px] font-medium text-rose-800">
                          {bannerItems.slice(0, 8).map((item) => {
                            const adjustable =
                              item.ref !== null &&
                              canAdjustConflictRef(item.ref, canUseOcsScheduler, canManageDpr);
                            return (
                              <li key={item.key}>
                                <div className="flex flex-wrap items-center gap-2">
                                  <span>{item.text}</span>
                                  {adjustable && item.ref && (
                                    <button
                                      type="button"
                                      disabled={loadingClashKey !== null}
                                      onClick={() => openConflictSlotForAdjust(item.ref!, item.key)}
                                      className="inline-flex items-center gap-1 px-1.5 py-0.5 rounded border border-rose-300 bg-white hover:bg-rose-700 hover:text-white text-rose-800 text-[10px] font-bold whitespace-nowrap transition-colors disabled:opacity-50"
                                      title="Open conflicting slot to inspect or adjust"
                                    >
                                      {loadingClashKey === item.key ? (
                                        <Loader2 className="w-2.5 h-2.5 animate-spin" />
                                      ) : (
                                        <Pencil className="w-2.5 h-2.5" />
                                      )}
                                      Adjust
                                    </button>
                                  )}
                                </div>
                              </li>
                            );
                          })}
                          {bannerItems.length > 8 && (
                            <li>+{bannerItems.length - 8} more conflict(s) listed in slots below</li>
                          )}
                        </ul>
                      ) : (
                        <div className="pl-6 text-[11px] font-medium text-rose-800">
                          Conflict flag is set on a linked slot; refresh the schedule or inspect slot details below.
                        </div>
                      )}
                    </div>
                  );
                })()}

                {subConflict && (
                  <SubstituteConflictCard
                    keyPrefix={`fac-subc-${subConflict.taskId}`}
                    message={subConflict.message}
                    clash={subConflict.clash}
                    canUseOcs={canUseOcsScheduler}
                    canManageDpr={canManageDpr}
                    loadingConflictKey={loadingClashKey}
                    retrying={subBusyId === subConflict.taskId}
                    onAdjustConflict={openConflictSlotForAdjust}
                    onRetryAssign={() =>
                      void handleAssignDprSubstitute(subConflict.taskId, subConflict.substituteId)
                    }
                    onDismiss={() => setSubConflict(null)}
                  />
                )}
              </div>

              {/* Teacher End-of-Day Report & Overall Remark */}
              {dpr.daily_eod_report && (
                <div
                  className={`card-clean rounded-xl p-3.5 text-xs flex flex-wrap items-start justify-between gap-2 ${
                    dpr.daily_eod_report.is_late_submission
                      ? "bg-amber-50/70 border-amber-300"
                      : "bg-[#EEF2FF]/60 border-[#3B4FBF]/25"
                  }`}
                >
                  <div className="space-y-1 min-w-0 flex-1">
                    <div className="flex flex-wrap items-center gap-2">
                      <span className="font-bold text-[#010440]">
                        Teacher EOD Summary ({dpr.schedule_date})
                      </span>
                      {dpr.daily_eod_report.is_late_submission ? (
                        <span className="px-2 py-0.5 rounded-lg border border-amber-400 bg-amber-100 text-amber-950 text-[10px] font-bold">
                          LATE EOD (+{dpr.daily_eod_report.late_by_minutes ?? 0}m) · DPR_PENDING Linked
                        </span>
                      ) : (
                        <span className="px-2 py-0.5 rounded-lg border border-[#99A637]/60 bg-[#99A637]/20 text-[#010440] text-[10px] font-bold">
                          ON TIME
                        </span>
                      )}
                      {dpr.daily_eod_report.faculty_signature && (
                        <span className="text-[10px] text-slate-700">
                          Sign: <strong>{dpr.daily_eod_report.faculty_signature}</strong>
                        </span>
                      )}
                    </div>
                    <div className="text-slate-700">
                      <strong className="text-[#010440]">Remarks by Faculty:</strong>{" "}
                      {dpr.daily_eod_report.remarks_by_faculty?.trim() || "No overall EOD remark added."}
                    </div>
                  </div>
                  <div className="text-[10px] text-slate-600 font-mono whitespace-nowrap">
                    {new Date(
                      dpr.daily_eod_report.last_edited_at || dpr.daily_eod_report.submitted_at
                    ).toLocaleString()}
                  </div>
                </div>
              )}

              {/* Question Paper Daily Note (Due / Submitted / Overdue as of selected DPR date) */}
              {(dpr.question_paper_daily_notes?.length || 0) > 0 && (
                <div className="card-clean rounded-xl overflow-hidden border border-slate-200 bg-white">
                  <div className="px-4 py-2 bg-[#F6F8FA] border-b border-slate-200 flex flex-wrap items-center justify-between gap-2 text-xs">
                    <span className="inline-flex items-center gap-1.5 font-bold text-[#010440]">
                      <FileText className="w-3.5 h-3.5 text-[#3B4FBF]" />
                      Question Paper Daily Note ({dpr.question_paper_daily_notes?.length || 0} on {dpr.schedule_date})
                    </span>
                    <button
                      type="button"
                      onClick={() => setPaperDrawerOpen(true)}
                      className="text-[11px] font-bold text-[#3B4FBF] hover:underline"
                    >
                      Manage Q. Papers
                    </button>
                  </div>
                  <div className="divide-y divide-slate-100 text-xs">
                    {(dpr.question_paper_daily_notes || []).map((qp) => (
                      <div key={`qp-dn-${qp.id}`} className="px-4 py-2.5 flex flex-wrap items-center justify-between gap-2">
                        <div className="space-y-0.5 min-w-0">
                          <div className="flex flex-wrap items-center gap-1.5">
                            <span
                              className={`px-1.5 py-0.5 rounded-lg border text-[10px] font-bold ${
                                qp.effective_status === "OVERDUE"
                                  ? "bg-rose-50 border-rose-300 text-rose-800"
                                  : qp.effective_status === "SUBMITTED_LATE"
                                    ? "bg-amber-50 border-amber-300 text-amber-900"
                                    : qp.effective_status === "VERIFIED" || qp.effective_status === "SUBMITTED_ON_TIME"
                                      ? "bg-[#99A637]/20 border-[#99A637]/60 text-[#010440]"
                                      : "bg-[#EEF2FF] border-[#3B4FBF]/30 text-[#3B4FBF]"
                              }`}
                            >
                              {qp.effective_status_label}
                              {qp.late_by_label ? ` (+${qp.late_by_label})` : ""}
                            </span>
                            <span className="font-semibold text-[#010440]">{qp.title}</span>
                            {qp.batch_label && (
                              <span className="text-[11px] text-slate-700">· {qp.batch_label}</span>
                            )}
                          </div>
                          <div className="text-[11px] text-slate-600">
                            Deadline (AH/Scheduler): <strong className="text-[#010440]">{qp.due_at_label}</strong>
                            {qp.submitted_at_label ? ` · Submitted: ${qp.submitted_at_label}` : ""}
                            {qp.correction_count > 0 ? ` · ${qp.correction_count} Correction(s)` : ""}
                          </div>
                        </div>
                        {qp.delay_penalty && (
                          <span className="px-2 py-0.5 rounded-lg border border-amber-300 bg-amber-50 text-amber-900 font-mono text-[10px] font-bold">
                            {qp.delay_penalty.rule_code} ({qp.delay_penalty.total_points}pt · {qp.delay_penalty.status})
                          </span>
                        )}
                      </div>
                    ))}
                  </div>
                </div>
              )}

              {/* Merged Entries List */}
              <div className="card-clean rounded-xl overflow-hidden">
                <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200/60 flex flex-wrap items-center justify-between gap-2 text-xs font-bold text-[#010440]">
                  <div className="flex flex-wrap items-center gap-2">
                    <span className="inline-flex items-center gap-1.5">
                      <Clock className="w-3.5 h-3.5 text-[#3B4FBF]" />
                      {scheduleViewMode === "day"
                        ? `Merged Schedule (${dpr.tasks.length} entries on ${dpr.schedule_date})`
                        : `Upcoming Planned (${upcomingData?.total_slots ?? 0} entries)`}
                    </span>
                    <div className="inline-flex rounded-lg border border-slate-200 bg-white overflow-hidden">
                      <button
                        type="button"
                        onClick={() => setScheduleViewMode("day")}
                        className={`px-2 py-1 text-[10px] font-bold transition-colors ${
                          scheduleViewMode === "day"
                            ? "bg-[#3B4FBF] text-white"
                            : "text-slate-700 hover:bg-[#F6F8FA]"
                        }`}
                      >
                        Day
                      </button>
                      <button
                        type="button"
                        onClick={() => setScheduleViewMode("upcoming")}
                        className={`px-2 py-1 text-[10px] font-bold border-l border-slate-200 transition-colors ${
                          scheduleViewMode === "upcoming"
                            ? "bg-[#3B4FBF] text-white"
                            : "text-slate-700 hover:bg-[#F6F8FA]"
                        }`}
                      >
                        Upcoming Planned
                      </button>
                    </div>
                  </div>
                  <div className="flex flex-wrap items-center gap-2">
                    {scheduleViewMode === "day" && (
                      <>
                        <span className="text-[11px] font-normal text-slate-600">
                          Campuses: {dpr.summary?.scheduled_campuses.join(" + ") || "—"}
                        </span>
                        <button
                          type="button"
                          onClick={() => setFullDprOpen(true)}
                          className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-[#3B4FBF]/40 bg-[#EEF2FF] hover:bg-[#3B4FBF] hover:text-white text-[#010440] text-[11px] font-semibold whitespace-nowrap btn-tactile"
                          title={`View full DPR for ${dpr.schedule_date}`}
                        >
                          <Eye className="w-3.5 h-3.5 shrink-0" />
                          View DPR
                        </button>
                      </>
                    )}
                    <button
                      type="button"
                      onClick={() => {
                        setFormMsg(null);
                        setEditingSlotForDrawer(null);
                        setEditingDprTaskForDrawer(null);
                        setEditingDateOverride(null);
                        setSlotDrawerOpen(true);
                      }}
                      className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-[11px] font-semibold whitespace-nowrap btn-tactile"
                    >
                      <Plus className="w-3.5 h-3.5 shrink-0" />
                      Add Slot
                    </button>
                  </div>
                </div>
                {formMsg && (
                  <div className="px-4 py-2 bg-[#EEF2FF] border-b border-[#3B4FBF]/20 text-xs text-[#3B4FBF] font-medium flex items-center justify-between gap-2">
                    <span>{formMsg}</span>
                    <button
                      type="button"
                      onClick={() => setFormMsg(null)}
                      className="text-[10px] font-bold text-[#010440] hover:underline"
                    >
                      Dismiss
                    </button>
                  </div>
                )}
                {scheduleViewMode === "upcoming" ? (
                  <div className="bg-white">
                    <div className="px-4 py-2.5 bg-[#F6F8FA]/70 border-b border-slate-200 flex flex-wrap items-center justify-between gap-2 text-xs">
                      <div className="flex flex-wrap items-center gap-2">
                        <label className="inline-flex items-center gap-1.5 text-[11px] font-semibold text-[#010440]">
                          <span>From</span>
                          <input
                            type="date"
                            value={upcomingFrom}
                            onChange={(e) => setUpcomingFrom(e.target.value)}
                            className="px-2 py-1 text-[11px] border border-slate-200 rounded-lg bg-white font-mono tabular-nums"
                          />
                        </label>
                        <label className="inline-flex items-center gap-1.5 text-[11px] font-semibold text-[#010440]">
                          <span>To</span>
                          <input
                            type="date"
                            value={upcomingTo}
                            onChange={(e) => setUpcomingTo(e.target.value)}
                            className="px-2 py-1 text-[11px] border border-slate-200 rounded-lg bg-white font-mono tabular-nums"
                          />
                        </label>
                        <button
                          type="button"
                          onClick={() => void loadUpcoming()}
                          disabled={upcomingLoading}
                          className="px-2.5 py-1 rounded-lg border border-slate-200 bg-white hover:border-[#3B4FBF]/45 text-[11px] font-semibold text-[#010440] btn-tactile disabled:opacity-60"
                        >
                          {upcomingLoading ? "Loading..." : "Refresh"}
                        </button>
                      </div>
                      <span className="text-[11px] text-slate-700 font-medium">
                        {upcomingData ? `${upcomingData.total_slots} slot(s) across ${upcomingData.days.length} day(s) · DRAFT & PUBLISHED` : ""}
                      </span>
                    </div>
                    {upcomingData?.truncated && (
                      <div className="px-4 py-2 bg-amber-50 border-b border-amber-200 text-[11px] font-semibold text-amber-900">
                        Showing first 500 slots in this date range. Narrow the From/To dates to inspect remaining planned classes.
                      </div>
                    )}
                    {upcomingLoading && !upcomingData ? (
                      <div className="p-6 text-center text-xs text-slate-600">Loading upcoming planned slots...</div>
                    ) : !upcomingData || upcomingData.days.length === 0 ? (
                      <div className="p-6 text-center text-xs text-slate-600">
                        No upcoming slots planned between <span className="font-mono font-semibold text-[#010440]">{upcomingFrom}</span> and <span className="font-mono font-semibold text-[#010440]">{upcomingTo}</span>. Use <strong>Add Slot</strong> to plan single or multi-date future slots.
                      </div>
                    ) : (
                      <div className="divide-y divide-slate-200">
                        {upcomingData.days.map((dayGroup) => (
                          <div key={dayGroup.date}>
                            <div className="px-4 py-2 bg-[#F6F8FA] flex flex-wrap items-center justify-between gap-2 text-xs">
                              <div className="flex items-center gap-2 font-bold text-[#010440]">
                                <span className="font-mono tabular-nums">{dayGroup.date}</span>
                                <span className="px-1.5 py-0.5 rounded bg-white border border-slate-200 text-[10px] text-slate-700">
                                  {dayGroup.day_label}
                                </span>
                                <span className="text-[11px] font-normal text-slate-600">
                                  {dayGroup.tasks_count} slot(s)
                                  {dayGroup.draft_count > 0 ? ` · ${dayGroup.draft_count} DRAFT` : ""}
                                </span>
                              </div>
                              <button
                                type="button"
                                onClick={() => {
                                  setDate(dayGroup.date);
                                  setScheduleViewMode("day");
                                  setFullDprOpen(true);
                                }}
                                className="inline-flex items-center gap-1 px-2 py-1 rounded-lg border border-[#3B4FBF]/40 bg-[#EEF2FF] hover:bg-[#3B4FBF] hover:text-white text-[#010440] text-[10px] font-semibold whitespace-nowrap btn-tactile"
                              >
                                <Eye className="w-3 h-3" />
                                View DPR
                              </button>
                            </div>
                            <div className="overflow-x-auto">
                              <table className="w-full text-left border-collapse text-xs">
                                <tbody className="divide-y divide-[#CCD3D9]/50">
                                  {dayGroup.tasks.map((t) => {
                                    const hasRoleForSlot = t.ocs_slot_id
                                      ? canUseOcsScheduler
                                      : canManageDpr || canUseOcsScheduler;
                                    const slotStarted =
                                      Boolean(t.has_started) ||
                                      isSlotStartedIst(dayGroup.date, t.start_time);
                                    const hasHistory = Boolean(
                                      t.has_historical_records ||
                                        t.monitoring_log ||
                                        t.eod_teaching_log ||
                                        (t.dsp_sessions?.length || 0) > 0
                                    );
                                    const canEditThisSlot = hasRoleForSlot && (!slotStarted || canAdminManageStarted);
                                    const canDeleteThisSlot = hasRoleForSlot && ((!slotStarted && !hasHistory) || canAdminManageStarted);
                                    return (
                                      <tr key={`up-${t.id}`} className="hover:bg-[#F6F8FA]/60 align-top">
                                        <td className="px-3.5 py-2.5 whitespace-nowrap w-[148px]">
                                          <div className="font-mono font-bold text-[#3B4FBF] tabular-nums">
                                            {t.start_time} – {t.end_time}
                                          </div>
                                          <div className="text-[10px] text-slate-600 tabular-nums">
                                            {formatDurationMinutes(t.duration_minutes)}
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
                                        <td className="px-3.5 py-2.5 min-w-[200px]">
                                          <div className="flex flex-wrap items-center gap-1.5">
                                            <span
                                              className="text-[10px] px-1.5 py-0.5 rounded border font-semibold text-[#010440]"
                                              style={{
                                                backgroundColor: resolveTaskColorTokens(t.task_type, t.task_color).badgeBg,
                                                borderColor: resolveTaskColorTokens(t.task_type, t.task_color).badgeBorder,
                                              }}
                                            >
                                              {t.task_label || t.task_type}
                                            </span>
                                            <span className="font-semibold text-[#010440]">{t.batch_display || "—"}</span>
                                            {t.subject && <span className="text-slate-700">· {t.subject}</span>}
                                            {t.is_substitute_duty && (
                                              <span className="text-[10px] px-1.5 py-0.5 rounded bg-amber-100 border border-amber-300 text-amber-950 font-bold">
                                                Sub duty for {t.faculty_code || "Faculty"}
                                              </span>
                                            )}
                                          </div>
                                          {(t.dsp_target || t.topic_name) && (
                                            <div className="mt-1 flex flex-wrap items-center gap-1.5 text-[10px]">
                                              {t.dsp_target && (
                                                <span
                                                  className={`px-1.5 py-0.5 rounded border font-bold ${
                                                    t.dsp_target.is_explicitly_planned
                                                      ? "bg-[#99A637]/20 border-[#99A637] text-[#495113]"
                                                      : "bg-[#EEF2FF] border-[#3B4FBF]/30 text-[#3B4FBF]"
                                                  }`}
                                                >
                                                  {t.dsp_target.is_explicitly_planned ? "Planned " : ""}
                                                  W{t.dsp_target.week_no}·L{t.dsp_target.lecture_no}
                                                  {t.dsp_target.lecture_name ? ` ${t.dsp_target.lecture_name}` : ""}
                                                </span>
                                              )}
                                              {t.topic_name && (
                                                <span className="text-slate-700">{t.topic_name}</span>
                                              )}
                                            </div>
                                          )}
                                        </td>
                                        <td className="px-3.5 py-2.5 whitespace-nowrap">
                                          <div className="inline-flex items-center gap-1 text-[10px] px-1.5 py-0.5 rounded bg-[#4B71BF]/12 text-[#010440] font-semibold">
                                            {t.campus_code || "—"}
                                            {t.room_no ? ` / ${t.room_no}` : ""}
                                          </div>
                                          <span
                                            className={`ml-1.5 text-[10px] px-1.5 py-0.5 rounded-md border font-bold ${
                                              t.status === "PUBLISHED"
                                                ? "bg-[#99A637]/15 border-[#99A637]/50 text-[#495113]"
                                                : "bg-amber-50 border-amber-200 text-amber-900"
                                            }`}
                                          >
                                            {t.status}
                                          </span>
                                        </td>
                                        <td className="px-3.5 py-2.5 text-right whitespace-nowrap">
                                          <div className="inline-flex items-center justify-end gap-1.5">
                                            {canEditThisSlot && (
                                              <button
                                                type="button"
                                                onClick={() => openEditMergedTask(t, dayGroup.date)}
                                                className="inline-flex items-center gap-1 px-2 py-1 rounded-lg border border-[#3B4FBF]/40 bg-[#EEF2FF] hover:bg-[#3B4FBF] hover:text-white text-[#010440] text-[10px] font-semibold whitespace-nowrap btn-tactile"
                                              >
                                                <Pencil className="w-3 h-3" />
                                                Edit Slot
                                              </button>
                                            )}
                                            {canDeleteThisSlot && (
                                              <button
                                                type="button"
                                                onClick={() =>
                                                  setDeleteSlotModal({
                                                    kind: t.ocs_slot_id ? "ocs" : "manual",
                                                    id: t.ocs_slot_id || t.id,
                                                    label: t.ocs_slot_id
                                                      ? slotStarted
                                                        ? `Cancel Started Slot #${t.ocs_slot_id}?`
                                                        : `Delete Slot #${t.ocs_slot_id}?`
                                                      : slotStarted
                                                        ? `Cancel Started Manual Slot #${t.id}?`
                                                        : `Delete Manual Slot #${t.id}?`,
                                                    details: `${dayGroup.date} · ${t.start_time}–${t.end_time} · ${t.batch_display || t.task_label || t.task_type}${t.room_no ? ` · ${t.room_no}` : ""}`,
                                                    isStarted: slotStarted,
                                                  })
                                                }
                                                title={slotStarted ? "Cancel started slot with reason" : "Delete this slot before class starts"}
                                                className="p-1.5 rounded-lg border border-slate-200 text-slate-600 hover:text-rose-700 hover:border-rose-400 hover:bg-rose-50 btn-tactile"
                                              >
                                                <Trash2 className="w-3.5 h-3.5" />
                                              </button>
                                            )}
                                            {hasRoleForSlot && slotStarted && !canAdminManageStarted && (
                                              <span className="inline-flex items-center px-2 py-0.5 rounded-md bg-slate-100 text-slate-600 text-[10px] font-semibold">
                                                Started
                                              </span>
                                            )}
                                          </div>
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
                ) : dpr.tasks.length === 0 ? (
                  <div className="p-6 text-center text-xs text-slate-600 bg-white">
                    No scheduled slots or DPR entries found on <span className="font-mono font-semibold text-[#010440]">{dpr.schedule_date}</span>. Use <strong>Add Slot</strong> above to add one.
                  </div>
                ) : (
                  <div className="overflow-x-auto bg-white">
                    <table className="w-full text-left border-collapse text-xs">
                      <thead>
                        <tr className="bg-[#F6F8FA] border-b border-slate-200 text-[10px] font-bold uppercase tracking-wider text-slate-600">
                          <th scope="col" className="px-3.5 py-2.5 whitespace-nowrap">Time</th>
                          <th scope="col" className="px-3.5 py-2.5">Class / Task</th>
                          <th scope="col" className="px-3.5 py-2.5 whitespace-nowrap">Wing / Room</th>
                          <th scope="col" className="px-3.5 py-2.5">DPR Status</th>
                          <th scope="col" className="px-3.5 py-2.5 text-right whitespace-nowrap">Actions</th>
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-[#CCD3D9]/50">
                        {dpr.tasks.map((t) => {
                          const clash = t.has_fac_clash || t.has_room_clash || Boolean(t.has_batch_clash);
                          const needsSub = t.coverage_status === "NEEDS_SUBSTITUTE";
                          const hasRoleForSlot = t.ocs_slot_id
                            ? canUseOcsScheduler
                            : canManageDpr || canUseOcsScheduler;
                          const slotStarted =
                            Boolean(t.has_started) ||
                            isSlotStartedIst(dpr.schedule_date, t.start_time);
                          const hasHistory = Boolean(
                            t.has_historical_records ||
                              t.monitoring_log ||
                              t.eod_teaching_log ||
                              (t.dsp_sessions?.length || 0) > 0
                          );
                          const canEditThisSlot = hasRoleForSlot && (!slotStarted || canAdminManageStarted);
                          const canDeleteThisSlot = hasRoleForSlot && ((!slotStarted && !hasHistory) || canAdminManageStarted);
                          const eligibleSubs = (meta?.faculty || []).filter(
                            (f) =>
                              f.id !== dpr.faculty.id &&
                              (f.visibility_mode === "GLOBAL" ||
                                !f.visible_campus_ids ||
                                !t.campus_id ||
                                f.visible_campus_ids.includes(t.campus_id))
                          );
                          const mLog = t.monitoring_log;
                          const floorLabel =
                            mLog?.status === "CHHUTTI"
                              ? "On Leave"
                              : mLog?.status === "NAHI_HUA"
                                ? "Not Attended"
                                : mLog?.status
                                  ? mLog.status.replace(/_/g, " ")
                                  : "Pending";
                          return (
                            <tr
                              key={t.id}
                              className={`align-top ${
                                clash || needsSub ? "bg-rose-50/60" : "bg-white hover:bg-[#F6F8FA]/60"
                              }`}
                            >
                              <td className="px-3.5 py-3 whitespace-nowrap">
                                <div className="font-mono font-bold text-[#3B4FBF] tabular-nums">
                                  {t.start_time} – {t.end_time}
                                </div>
                                <div className="text-[10px] text-slate-600 tabular-nums mt-0.5">
                                  {formatDurationMinutes(t.duration_minutes)}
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
                              <td className="px-3.5 py-3 min-w-[200px]">
                                <div className="flex flex-wrap items-center gap-1.5">
                                  <span
                                    className="text-[11px] px-2 py-0.5 rounded border font-semibold text-[#010440]"
                                    style={{
                                      backgroundColor: resolveTaskColorTokens(t.task_type, t.task_color).badgeBg,
                                      borderColor: resolveTaskColorTokens(t.task_type, t.task_color).badgeBorder,
                                    }}
                                  >
                                    {t.task_label || t.task_type}
                                  </span>
                                  {t.short_class_label && (
                                    <span className="text-[11px] px-2 py-0.5 rounded bg-[#99A637]/15 text-[#495113] font-semibold">
                                      {t.short_class_label}
                                    </span>
                                  )}
                                  {t.is_self_study && (
                                    <span className="text-[10px] px-2 py-0.5 rounded bg-slate-100 border border-slate-200 text-slate-700 font-semibold">
                                      Self-Study
                                    </span>
                                  )}
                                  {t.faculty_on_leave && !t.substitute_faculty_code && (
                                    <span className="text-[10px] px-2 py-0.5 rounded bg-rose-100 border border-rose-300 text-rose-900 font-bold">
                                      ON LEAVE ({t.leave_type || "LEAVE"}) · NEEDS SUB
                                    </span>
                                  )}
                                  {t.substitute_faculty_code && (
                                    <span className="text-[10px] px-2 py-0.5 rounded bg-[#99A637]/20 border border-[#99A637]/60 text-[#010440] font-bold">
                                      Sub: {t.substitute_faculty_code}
                                      {t.substitute_faculty_name ? ` (${t.substitute_faculty_name})` : ""}
                                    </span>
                                  )}
                                </div>
                                <div className="text-slate-700 mt-1">
                                  <span className="font-semibold text-[#010440]">{t.batch_display || "—"}</span>
                                  {t.subject ? ` · ${t.subject}` : ""}
                                  {t.topic_name ? ` · ${t.topic_name}` : ""}
                                </div>
                                {clash && (
                                  <div className="text-[11px] font-semibold text-rose-700 mt-1 space-y-1">
                                    {formatTaskClashReasons(t).map((reason, idx) => {
                                      const rKey = `row-${t.id}-${idx}`;
                                      const adjustable =
                                        reason.ref !== null &&
                                        canAdjustConflictRef(reason.ref, canUseOcsScheduler, canManageDpr);
                                      return (
                                        <div key={rKey} className="flex flex-wrap items-center gap-1.5">
                                          <span>• {reason.text}</span>
                                          {adjustable && reason.ref && (
                                            <button
                                              type="button"
                                              disabled={loadingClashKey !== null}
                                              onClick={() => openConflictSlotForAdjust(reason.ref!, rKey)}
                                              className="inline-flex items-center gap-1 px-1.5 py-0.5 rounded border border-rose-300 bg-white hover:bg-rose-700 hover:text-white text-rose-800 text-[10px] font-bold whitespace-nowrap transition-colors disabled:opacity-50"
                                              title="Open this conflicting slot right here to inspect or adjust"
                                            >
                                              {loadingClashKey === rKey ? (
                                                <Loader2 className="w-2.5 h-2.5 animate-spin" />
                                              ) : (
                                                <Pencil className="w-2.5 h-2.5" />
                                              )}
                                              Adjust
                                            </button>
                                          )}
                                        </div>
                                      );
                                    })}
                                  </div>
                                )}
                              </td>
                              <td className="px-3.5 py-3 whitespace-nowrap">
                                <div className="inline-flex items-center gap-1 text-[11px] px-2 py-0.5 rounded bg-[#4B71BF]/12 text-[#010440] font-semibold">
                                  <Building2 className="w-3 h-3 text-[#4B71BF]" />
                                  {t.campus_code || "—"}
                                  {t.room_no ? ` / ${t.room_no}` : ""}
                                </div>
                                <div className="flex flex-wrap items-center gap-1 mt-1">
                                  <span
                                    className={`text-[10px] px-1.5 py-0.5 rounded-md border font-bold ${
                                      t.status === "PUBLISHED"
                                        ? "bg-[#99A637]/15 border-[#99A637]/50 text-[#495113]"
                                        : "bg-amber-50 border-amber-200 text-amber-900"
                                    }`}
                                  >
                                    {t.status}
                                  </span>
                                  {t.credit_campus_code && t.credit_campus_code !== t.campus_code && (
                                    <span className="text-[10px] px-1.5 py-0.5 rounded bg-[#99A637]/15 text-[#495113] font-semibold">
                                      Credit: {t.credit_campus_code}
                                    </span>
                                  )}
                                </div>
                              </td>
                              <td className="px-3.5 py-3 min-w-[200px] space-y-1">
                                <div className="flex flex-wrap items-center gap-1 text-[10px]">
                                  <span
                                    className={`inline-flex items-center gap-1 px-1.5 py-0.5 rounded-lg border font-bold ${
                                      mLog?.status === "HELD"
                                        ? "bg-[#99A637]/15 border-[#99A637]/50 text-[#010440]"
                                        : mLog?.status === "NAHI_HUA" || mLog?.status === "CHHUTTI"
                                          ? "bg-rose-50 border-rose-300 text-rose-800"
                                          : "bg-slate-50 border-slate-200 text-slate-700"
                                    }`}
                                  >
                                    Floor: {floorLabel}
                                  </span>
                                  {mLog?.actual_in_time && mLog?.status !== "NAHI_HUA" && (
                                    <span className="font-mono text-slate-700">
                                      {mLog.actual_in_time.slice(0, 5)}–{mLog.actual_out_time ? mLog.actual_out_time.slice(0, 5) : "…"}
                                    </span>
                                  )}
                                </div>
                                {(!t.dsp_sessions || t.dsp_sessions.length === 0) && t.dsp_target && (
                                  <div className="flex flex-wrap items-center gap-1">
                                    <span
                                      className={`inline-flex items-center gap-1 px-1.5 py-0.5 rounded-lg border tabular-nums text-[10px] font-bold ${
                                        t.dsp_target.completion_pct >= 100
                                          ? "bg-[#99A637]/15 border-[#99A637]/60 text-[#495113]"
                                          : t.dsp_target.completion_pct > 0
                                            ? "bg-[#EEF2FF] border-[#3B4FBF]/30 text-[#3B4FBF]"
                                            : "bg-slate-50 border-slate-200 text-[#010440]"
                                      }`}
                                      title={`Plan: ${t.dsp_target.plan_title}`}
                                    >
                                      Assigned: W{t.dsp_target.week_no}·L{t.dsp_target.lecture_no}{" "}
                                      {t.dsp_target.lecture_name || ""} · {t.dsp_target.completion_pct}% (
                                      {t.dsp_target.actual_minutes_spent}/{t.dsp_target.planned_minutes}m)
                                    </span>
                                  </div>
                                )}
                                {t.dsp_sessions && t.dsp_sessions.length > 0 && (
                                  <div className="flex flex-wrap items-center gap-1">
                                    {t.dsp_sessions.map((ds, dsIdx) => (
                                      <span
                                        key={dsIdx}
                                        className={`inline-flex items-center gap-1 px-1.5 py-0.5 rounded-lg border font-mono text-[10px] font-bold ${
                                          ds.verify_status === "FLAGGED"
                                            ? "bg-rose-50 border-rose-300 text-rose-800"
                                            : "bg-[#99A637]/15 border-[#99A637]/50 text-[#010440]"
                                        }`}
                                        title={ds.topic_name || ""}
                                      >
                                        W{ds.week_no}·L{ds.lecture_no ?? "?"} ({ds.actual_minutes}/{ds.planned_minutes}m) · {ds.verify_status}
                                      </span>
                                    ))}
                                  </div>
                                )}
                                {t.eod_teaching_log && (
                                  <div className="flex flex-wrap items-center gap-1 text-[10px]">
                                    <span
                                      className={`inline-flex items-center gap-1 px-1.5 py-0.5 rounded-lg border font-bold ${
                                        t.eod_teaching_log.eod_status === "COMPLETED"
                                          ? "bg-[#99A637]/15 border-[#99A637]/50 text-[#010440]"
                                          : t.eod_teaching_log.eod_status === "IN_PROCESS"
                                            ? "bg-[#3B4FBF]/10 border-[#3B4FBF]/40 text-[#3B4FBF]"
                                            : t.eod_teaching_log.eod_status === "NOT_COMPLETED"
                                              ? "bg-rose-50 border-rose-300 text-rose-800"
                                              : "bg-[#F6F8FA] border-slate-200 text-slate-700"
                                      }`}
                                    >
                                      EOD: {String(t.eod_teaching_log.eod_status || "LOGGED").replace(/_/g, " ")}
                                    </span>
                                    {t.eod_teaching_log.is_late_submission && (
                                      <span className="inline-flex items-center px-1.5 py-0.5 rounded-lg border border-amber-400 bg-amber-100 text-amber-950 font-bold">
                                        LATE (+{t.eod_teaching_log.late_by_minutes ?? 0}m)
                                      </span>
                                    )}
                                    {t.eod_teaching_log.topic_name && (
                                      <span className="text-slate-700 truncate max-w-[180px]" title={t.eod_teaching_log.topic_name}>
                                        {t.eod_teaching_log.topic_name}
                                      </span>
                                    )}
                                  </div>
                                )}
                              </td>
                              <td className="px-3.5 py-3">
                                <div className="flex flex-wrap items-center justify-end gap-1.5">
                                  {canEditThisSlot && (
                                    <button
                                      type="button"
                                      onClick={() => openEditMergedTask(t)}
                                      className="inline-flex items-center gap-1 px-2 py-1 rounded-lg border border-[#3B4FBF]/40 bg-[#EEF2FF] hover:bg-[#3B4FBF] hover:text-white text-[#010440] text-[11px] font-semibold whitespace-nowrap btn-tactile"
                                      title="Edit this slot right here"
                                    >
                                      <Pencil className="w-3 h-3" />
                                      Edit Slot
                                    </button>
                                  )}
                                  {t.task_type !== "LUNCH_BREAK" && (t.faculty_on_leave || t.substitute_faculty_id) && (
                                    <>
                                      <select
                                        value={subTaskMap[t.id] ?? t.substitute_faculty_id ?? 0}
                                        onChange={(e) =>
                                          setSubTaskMap((prev) => ({
                                            ...prev,
                                            [t.id]: Number(e.target.value),
                                          }))
                                        }
                                        className="px-2 py-1 border border-slate-200 rounded-lg bg-white text-[11px] max-w-[155px]"
                                      >
                                        <option value={0}>Select substitute...</option>
                                        {eligibleSubs.map((f) => (
                                          <option key={f.id} value={f.id}>
                                            {f.faculty_code} — {f.name}
                                          </option>
                                        ))}
                                      </select>
                                      <button
                                        type="button"
                                        disabled={subBusyId === t.id}
                                        onClick={() =>
                                          void handleAssignDprSubstitute(
                                            t.id,
                                            subTaskMap[t.id] ?? t.substitute_faculty_id ?? 0
                                          )
                                        }
                                        className="inline-flex items-center gap-1 px-2 py-1 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-[10px] font-semibold disabled:opacity-60"
                                      >
                                        <UserCheck className="w-3 h-3" />
                                        {subBusyId === t.id ? "..." : "Set Sub"}
                                      </button>
                                      {t.substitute_faculty_id && (
                                        <button
                                          type="button"
                                          disabled={subBusyId === t.id}
                                          onClick={() => void handleAssignDprSubstitute(t.id, null)}
                                          className="px-2 py-1 rounded-lg border border-slate-200 bg-white text-slate-700 text-[10px] font-semibold"
                                        >
                                          Clear
                                        </button>
                                      )}
                                    </>
                                  )}
                                  {canDeleteThisSlot && (
                                    <button
                                      type="button"
                                      onClick={() =>
                                        setDeleteSlotModal({
                                          kind: t.ocs_slot_id ? "ocs" : "manual",
                                          id: t.ocs_slot_id || t.id,
                                          label: t.ocs_slot_id
                                            ? slotStarted
                                              ? `Cancel Started Slot #${t.ocs_slot_id}?`
                                              : `Delete Slot #${t.ocs_slot_id}?`
                                            : slotStarted
                                              ? `Cancel Started Manual Slot #${t.id}?`
                                              : `Delete Manual Slot #${t.id}?`,
                                          details: `${dpr.schedule_date} · ${t.start_time}–${t.end_time} · ${t.batch_display || t.task_label || t.task_type}${t.room_no ? ` · ${t.room_no}` : ""}`,
                                          isStarted: slotStarted,
                                        })
                                      }
                                      title={slotStarted ? "Cancel started slot with reason" : "Delete this slot before class starts"}
                                      className="p-1.5 rounded-lg border border-slate-200 text-slate-600 hover:text-rose-700 hover:border-rose-400 hover:bg-rose-50 btn-tactile"
                                    >
                                      <Trash2 className="w-3.5 h-3.5" />
                                    </button>
                                  )}
                                  {hasRoleForSlot && slotStarted && !canAdminManageStarted && (
                                    <span className="inline-flex items-center px-2 py-0.5 rounded-md bg-slate-100 text-slate-600 text-[10px] font-semibold">
                                      Started
                                    </span>
                                  )}
                                </div>
                              </td>
                            </tr>
                          );
                        })}
                      </tbody>
                    </table>
                  </div>
                )}
              </div>

              {(dpr.covered_tasks?.length || 0) > 0 && (
                <div className="card-clean rounded-xl overflow-hidden bg-white">
                  <div className="px-4 py-2.5 bg-[#99A637]/15 border-b border-[#99A637]/40 flex items-center justify-between text-xs font-bold text-[#010440]">
                    <span className="inline-flex items-center gap-1.5">
                      <UserCheck className="w-3.5 h-3.5 text-[#3B4FBF]" />
                      Covered Classes As Substitute ({dpr.covered_tasks?.length || 0})
                    </span>
                  </div>
                  <div className="divide-y divide-slate-100 text-xs">
                    {(dpr.covered_tasks || []).map((ct) => (
                      <div key={`cov-${ct.id}`} className="p-3 flex flex-wrap items-center justify-between gap-2">
                        <div>
                          <span className="font-mono font-bold text-[#3B4FBF] mr-2">
                            {ct.start_time} – {ct.end_time}
                          </span>
                          <span className="font-semibold text-[#010440]">
                            Covering for {ct.faculty_code || "Colleague"}
                            {ct.faculty_name ? ` (${ct.faculty_name})` : ""}
                          </span>
                        </div>
                        <div className="text-[11px] text-slate-700">
                          {ct.campus_code}
                          {ct.room_no ? ` · Room ${ct.room_no}` : ""} · {ct.batch_display || ct.task_label || ct.task_type}
                        </div>
                      </div>
                    ))}
                  </div>
                </div>
              )}

              {slotDrawerOpen && (
                <SlotFormDrawer
                  open={slotDrawerOpen}
                  onClose={closeSlotDrawer}
                  meta={meta}
                  scheduleDate={editingDateOverride || date}
                  user={user}
                  editingSlot={editingSlotForDrawer}
                  editingDprTask={editingDprTaskForDrawer}
                  hideGridNavigation
                  presetFacultyId={dpr.faculty.id}
                  presetCampusId={dpr.faculty.home_campus_id}
                  presetTaskType="OFFLINE_CLASS"
                  wingTimeSlots={meta?.wing_time_slots || []}
                  onSaved={async (msg) => {
                    setFormMsg(msg);
                    await loadDpr();
                    if (scheduleViewMode === "upcoming") {
                      await loadUpcoming();
                    }
                  }}
                  onRequestDelete={(slot) => {
                    setDeleteSlotModal({
                      kind: "ocs",
                      id: slot.id,
                      label: `Delete Slot #${slot.id}?`,
                      details: `${slot.schedule_date} · ${slot.start_time}–${slot.end_time} · ${slot.batch_display || slot.task_type}${slot.room_no ? ` · ${slot.room_no}` : ""}`,
                    });
                  }}
                />
              )}

              <SideDrawer
                open={fullDprOpen}
                onClose={() => setFullDprOpen(false)}
                title={`Full Day DPR — ${dpr.schedule_date}`}
                subtitle={`${dpr.faculty.faculty_code} · ${dpr.faculty.name}${dpr.faculty.subject ? ` (${dpr.faculty.subject})` : ""} · ${dpr.tasks.length} entries`}
                widthClass="max-w-5xl"
              >
                <div className="space-y-4 text-xs">
                  {/* Official DPR Day Header Strip */}
                  <div className="card-clean rounded-xl bg-[#F6F8FA] p-3.5 border border-slate-200 grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-6 gap-3 text-[11px]">
                    <div>
                      <span className="text-[10px] font-bold uppercase text-slate-600 block">Faculty Code</span>
                      <span className="font-mono font-bold text-[#3B4FBF]">{dpr.faculty.faculty_code}</span>
                    </div>
                    <div className="col-span-2 sm:col-span-1 lg:col-span-2">
                      <span className="text-[10px] font-bold uppercase text-slate-600 block">Faculty &amp; Subject</span>
                      <span className="font-semibold text-[#010440]">
                        {dpr.faculty.name}{dpr.faculty.subject ? ` · ${dpr.faculty.subject}` : ""}
                      </span>
                    </div>
                    <div>
                      <span className="text-[10px] font-bold uppercase text-slate-600 block">Duty Hours</span>
                      <span className="font-bold text-[#010440] tabular-nums">
                        {dpr.summary?.effective_duty_hours ?? 0}h
                        {dpr.summary?.norm_minutes ? ` / ${formatDurationMinutes(dpr.summary.norm_minutes)}` : ""}
                      </span>
                    </div>
                    <div>
                      <span className="text-[10px] font-bold uppercase text-slate-600 block">Campuses</span>
                      <span className="font-semibold text-[#010440]">
                        {dpr.summary?.scheduled_campuses.join(" + ") || "—"}
                      </span>
                    </div>
                    <div>
                      <span className="text-[10px] font-bold uppercase text-slate-600 block">Day Status</span>
                      <span className="font-bold text-[#010440]">
                        {dpr.active_leave
                          ? `On Leave (${dpr.active_leave.leave_type})`
                          : dpr.daily_eod_report
                            ? dpr.daily_eod_report.is_late_submission
                              ? `EOD Late (+${dpr.daily_eod_report.late_by_minutes ?? 0}m)`
                              : "EOD Submitted"
                            : "Pending EOD"}
                      </span>
                    </div>
                  </div>

                  {/* Action Bar for Daily / Full DPR PDF Export */}
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="text-[11px] text-slate-700">
                      Showing complete day schedule, floor monitoring logs, teacher EOD updates, and lecture plan tracking for{" "}
                      <strong className="font-mono text-[#010440]">{dpr.schedule_date}</strong>.
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                      <button
                        type="button"
                        disabled={downloadingPdf !== null}
                        onClick={() => {
                          setDownloadingPdf("daily");
                          setFullDprPdfErr(null);
                          void downloadTeacherReportPdf(
                            dpr.schedule_date,
                            dpr.faculty.faculty_code,
                            dpr.faculty.id,
                            undefined,
                            undefined,
                            "timetable_daily"
                          )
                            .catch((err) =>
                              setFullDprPdfErr(
                                err instanceof Error
                                  ? err.message
                                  : "Failed to download Rectangular Daily Timetable PDF."
                              )
                            )
                            .finally(() => setDownloadingPdf(null));
                        }}
                        className="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg border-0 bg-[#99A637] hover:bg-[#88942e] text-[#010440] text-[11px] font-bold btn-tactile disabled:opacity-60"
                      >
                        <Download className="w-3.5 h-3.5" />
                        {downloadingPdf === "daily" ? "Preparing..." : "Daily Rect PDF"}
                      </button>
                      <button
                        type="button"
                        disabled={downloadingPdf !== null}
                        onClick={() => {
                          setDownloadingPdf("weekly");
                          setFullDprPdfErr(null);
                          void downloadTeacherReportPdf(
                            dpr.schedule_date,
                            dpr.faculty.faculty_code,
                            dpr.faculty.id,
                            undefined,
                            undefined,
                            "timetable_weekly"
                          )
                            .catch((err) =>
                              setFullDprPdfErr(
                                err instanceof Error
                                  ? err.message
                                  : "Failed to download Rectangular Weekly Grid PDF."
                              )
                            )
                            .finally(() => setDownloadingPdf(null));
                        }}
                        className="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg border border-[#3B4FBF]/35 bg-white hover:border-[#3B4FBF] text-[#010440] text-[11px] font-bold btn-tactile disabled:opacity-60"
                      >
                        <Download className="w-3.5 h-3.5" />
                        {downloadingPdf === "weekly" ? "Preparing..." : "Weekly Rect PDF"}
                      </button>
                      <button
                        type="button"
                        disabled={downloadingPdf !== null}
                        onClick={() => {
                          setDownloadingPdf("full");
                          setFullDprPdfErr(null);
                          void downloadTeacherReportPdf(
                            dpr.schedule_date,
                            dpr.faculty.faculty_code,
                            dpr.faculty.id,
                            undefined,
                            undefined,
                            "full"
                          )
                            .catch((err) =>
                              setFullDprPdfErr(
                                err instanceof Error ? err.message : "Failed to download Full DPR PDF."
                              )
                            )
                            .finally(() => setDownloadingPdf(null));
                        }}
                        className="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg border border-[#3B4FBF]/40 bg-[#EEF2FF] hover:bg-[#3B4FBF] hover:text-white text-[#010440] text-[11px] font-semibold btn-tactile disabled:opacity-60"
                      >
                        <Download className="w-3.5 h-3.5" />
                        {downloadingPdf === "full" ? "Preparing..." : "Full DPR PDF"}
                      </button>
                    </div>
                  </div>
                  {fullDprPdfErr && (
                    <div role="alert" className="p-2.5 rounded-lg bg-rose-50 border border-rose-200 text-xs font-medium text-rose-800">
                      {fullDprPdfErr}
                    </div>
                  )}

                  {/* Full-Day Time Table cum DPR Sheet */}
                  <div className="card-clean rounded-xl border border-slate-200 overflow-hidden bg-white">
                    {dpr.tasks.length === 0 ? (
                      <div className="p-8 text-center text-xs text-slate-600">
                        No DPR entries recorded for {dpr.schedule_date}.
                      </div>
                    ) : (
                      <div className="overflow-x-auto">
                        <table className="w-full text-left border-collapse text-[11px]">
                          <thead>
                            <tr className="bg-[#F6F8FA] text-slate-700 border-b border-[#CCD3D9]/60 text-[11px] font-semibold">
                              <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Time</th>
                              <th scope="col" className="px-3 py-2.5">Task / Batch / Subject</th>
                              <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Wing / Room</th>
                              <th scope="col" className="px-3 py-2.5">Floor Monitoring</th>
                              <th scope="col" className="px-3 py-2.5">Teacher EOD &amp; Topic</th>
                              <th scope="col" className="px-3 py-2.5">Lecture Plan (DSP)</th>
                            </tr>
                          </thead>
                          <tbody className="divide-y divide-slate-200">
                            {dpr.tasks.map((t) => {
                              const mLog = t.monitoring_log;
                              const floorStatus =
                                mLog?.status === "CHHUTTI"
                                  ? "On Leave"
                                  : mLog?.status === "NAHI_HUA"
                                    ? "Not Attended"
                                    : mLog?.status
                                      ? mLog.status.replace(/_/g, " ")
                                      : "Pending";
                              return (
                                <tr key={`fdpr-${t.id}`} className="align-top bg-white hover:bg-[#F6F8FA]">
                                  <td className="px-3 py-2.5 whitespace-nowrap">
                                    <div className="font-mono font-bold text-[#3B4FBF] tabular-nums">
                                      {t.start_time} – {t.end_time}
                                    </div>
                                    <div className="text-[10px] text-slate-600 tabular-nums">
                                      {formatDurationMinutes(t.duration_minutes)} · {t.status}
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
                                  <td className="px-3 py-2.5 min-w-[160px] space-y-0.5">
                                    <div className="font-bold text-[#010440]">
                                      {t.task_label || t.task_type}
                                      {t.is_self_study ? " · Self-Study" : ""}
                                    </div>
                                    <div className="text-slate-700">
                                      {t.batch_display || "—"}
                                      {t.short_class_label ? ` (${t.short_class_label})` : ""}
                                    </div>
                                    {t.subject && <div className="text-slate-600">{t.subject}</div>}
                                    {t.substitute_faculty_code && (
                                      <div className="text-[10px] font-bold text-[#495113]">
                                        Sub: {t.substitute_faculty_code}
                                        {t.substitute_faculty_name ? ` (${t.substitute_faculty_name})` : ""}
                                      </div>
                                    )}
                                  </td>
                                  <td className="px-3 py-2.5 whitespace-nowrap">
                                    <div className="font-semibold text-[#010440]">
                                      {t.campus_code || "—"}
                                      {t.building_code ? ` · ${t.building_code}` : ""}
                                    </div>
                                    <div className="text-slate-700">{t.room_no ? `Room ${t.room_no}` : "—"}</div>
                                    {t.credit_campus_code && t.credit_campus_code !== t.campus_code && (
                                      <div className="text-[10px] text-[#495113] font-semibold">
                                        Credit: {t.credit_campus_code}
                                      </div>
                                    )}
                                  </td>
                                  <td className="px-3 py-2.5 min-w-[155px] space-y-0.5">
                                    <span
                                      className={`inline-flex px-1.5 py-0.5 rounded-md border text-[10px] font-bold ${
                                        mLog?.status === "HELD"
                                          ? "bg-[#99A637]/15 border-[#99A637]/60 text-[#010440]"
                                          : mLog?.status === "NAHI_HUA" || mLog?.status === "CHHUTTI"
                                            ? "bg-rose-50 border-rose-300 text-rose-800"
                                            : "bg-slate-50 border-slate-200 text-slate-700"
                                      }`}
                                    >
                                      {floorStatus}
                                    </span>
                                    {mLog && (
                                      <>
                                        {mLog.status !== "NAHI_HUA" && (
                                          <div className="font-mono text-[10px] text-slate-700">
                                            In: {mLog.actual_in_time ? mLog.actual_in_time.slice(0, 5) : "—"} · Out:{" "}
                                            {mLog.actual_out_time ? mLog.actual_out_time.slice(0, 5) : "Pending"}
                                          </div>
                                        )}
                                        <div className="text-[10px] text-slate-600">
                                          Credit: {formatDurationMinutes(mLog.credit_minutes)}
                                        </div>
                                        {mLog.remark && <div className="text-[10px] text-slate-700 italic">{mLog.remark}</div>}
                                      </>
                                    )}
                                  </td>
                                  <td className="px-3 py-2.5 min-w-[175px] space-y-0.5">
                                    {t.eod_teaching_log ? (
                                      <>
                                        <div className="flex flex-wrap items-center gap-1">
                                          <span
                                            className={`inline-flex px-1.5 py-0.5 rounded-md border text-[10px] font-bold ${
                                              t.eod_teaching_log.eod_status === "COMPLETED"
                                                ? "bg-[#99A637]/15 border-[#99A637]/60 text-[#010440]"
                                                : t.eod_teaching_log.eod_status === "IN_PROCESS"
                                                  ? "bg-[#3B4FBF]/10 border-[#3B4FBF]/40 text-[#3B4FBF]"
                                                  : "bg-rose-50 border-rose-300 text-rose-800"
                                            }`}
                                          >
                                            {String(t.eod_teaching_log.eod_status || "LOGGED").replace(/_/g, " ")}
                                          </span>
                                          {t.eod_teaching_log.is_late_submission && (
                                            <span className="px-1.5 py-0.5 rounded-md border border-amber-400 bg-amber-100 text-amber-950 text-[10px] font-bold">
                                              LATE +{t.eod_teaching_log.late_by_minutes ?? 0}m
                                            </span>
                                          )}
                                        </div>
                                        {(t.eod_teaching_log.lecture_no || t.eod_teaching_log.topic_name) && (
                                          <div className="text-slate-700 font-medium">
                                            {t.eod_teaching_log.lecture_no ? `${t.eod_teaching_log.lecture_no} · ` : ""}
                                            {t.eod_teaching_log.topic_name || ""}
                                          </div>
                                        )}
                                        {t.eod_teaching_log.remarks && (
                                          <div className="text-[10px] text-slate-700 italic">{t.eod_teaching_log.remarks}</div>
                                        )}
                                      </>
                                    ) : (
                                      <span className="text-slate-500">Not submitted</span>
                                    )}
                                  </td>
                                  <td className="px-3 py-2.5 min-w-[155px] space-y-0.5">
                                    {(t.dsp_sessions?.length || 0) > 0 ? (
                                      (t.dsp_sessions || []).map((ds, idx) => (
                                        <div key={idx} className="text-[10px]">
                                          <div className="font-semibold text-[#010440]">
                                            W{ds.week_no}·L{ds.lecture_no ?? "?"} ({ds.actual_minutes}/{ds.planned_minutes}m) · {ds.verify_status}
                                          </div>
                                          {ds.covered_topic_paths && ds.covered_topic_paths.length > 0 && (
                                            <div className="text-slate-600">{ds.covered_topic_paths.join(" · ")}</div>
                                          )}
                                        </div>
                                      ))
                                    ) : t.dsp_target ? (
                                      <div className="text-[10px] text-slate-700">
                                        Assigned W{t.dsp_target.week_no}·L{t.dsp_target.lecture_no} ({t.dsp_target.completion_pct}% · {t.dsp_target.actual_minutes_spent}/{t.dsp_target.planned_minutes}m)
                                      </div>
                                    ) : (
                                      <span className="text-slate-500">—</span>
                                    )}
                                  </td>
                                </tr>
                              );
                            })}
                          </tbody>
                        </table>
                      </div>
                    )}
                  </div>

                  {/* Overall Teacher EOD Summary & Remarks */}
                  {dpr.daily_eod_report && (
                    <div className="card-clean rounded-xl p-3.5 bg-[#EEF2FF]/60 border border-[#3B4FBF]/25 space-y-1 text-[11px]">
                      <div className="font-bold text-[#010440]">
                        Overall EOD Remarks ({dpr.schedule_date})
                        {dpr.daily_eod_report.faculty_signature
                          ? ` · Signed: ${dpr.daily_eod_report.faculty_signature}`
                          : ""}
                      </div>
                      <div className="text-slate-700">
                        {dpr.daily_eod_report.remarks_by_faculty?.trim() || "No overall EOD remark added."}
                      </div>
                      <div className="text-[10px] font-mono text-slate-600">
                        Submitted: {new Date(dpr.daily_eod_report.last_edited_at || dpr.daily_eod_report.submitted_at).toLocaleString()}
                      </div>
                    </div>
                  )}

                  {/* Question Paper Daily Notes */}
                  {(dpr.question_paper_daily_notes?.length || 0) > 0 && (
                    <div className="card-clean rounded-xl p-3.5 bg-white border border-slate-200 space-y-1.5 text-[11px]">
                      <div className="font-bold text-[#010440]">
                        Question Paper Daily Notes ({dpr.question_paper_daily_notes?.length || 0})
                      </div>
                      {(dpr.question_paper_daily_notes || []).map((qp) => (
                        <div key={`fdpr-qp-${qp.id}`} className="flex flex-wrap items-center justify-between gap-2 border-t border-slate-100 pt-1.5">
                          <span>
                            <strong>{qp.title}</strong> · {qp.effective_status_label}
                            {qp.late_by_label ? ` (+${qp.late_by_label})` : ""}
                          </span>
                          <span className="text-[10px] text-slate-600">Due: {qp.due_at_label}</span>
                        </div>
                      ))}
                    </div>
                  )}

                  {/* Covered Substitute Classes */}
                  {(dpr.covered_tasks?.length || 0) > 0 && (
                    <div className="card-clean rounded-xl p-3.5 bg-[#99A637]/10 border border-[#99A637]/40 space-y-1.5 text-[11px]">
                      <div className="font-bold text-[#010440]">
                        Covered Classes as Substitute ({dpr.covered_tasks?.length || 0})
                      </div>
                      {(dpr.covered_tasks || []).map((ct) => (
                        <div key={`fdpr-cov-${ct.id}`} className="flex flex-wrap items-center justify-between gap-2">
                          <span>
                            <strong className="font-mono text-[#3B4FBF]">{ct.start_time}–{ct.end_time}</strong> · For{" "}
                            {ct.faculty_code || "Colleague"}{ct.faculty_name ? ` (${ct.faculty_name})` : ""}
                          </span>
                          <span className="text-slate-700">
                            {ct.campus_code}{ct.room_no ? ` · Room ${ct.room_no}` : ""} · {ct.batch_display || ct.task_label || ct.task_type}
                          </span>
                        </div>
                      ))}
                    </div>
                  )}

                  <div className="flex items-center justify-end pt-2 border-t border-slate-200">
                    <button
                      type="button"
                      onClick={() => setFullDprOpen(false)}
                      className="px-4 py-2 rounded-lg border border-slate-200 bg-white text-xs font-semibold text-slate-700 hover:bg-[#F6F8FA]"
                    >
                      Close
                    </button>
                  </div>
                </div>
              </SideDrawer>

              <DspTeacherPlansDrawer
                key={`dsp-view-${dpr.faculty.id}`}
                open={teacherPlansOpen}
                onClose={() => setTeacherPlansOpen(false)}
                facultyId={dpr.faculty.id}
                facultyCode={dpr.faculty.faculty_code}
                facultyName={dpr.faculty.name}
                plans={teacherPlans}
                loading={teacherPlansLoading}
                canCreate={false}
                onOpenCreate={() => {}}
              />

              {paperDrawerOpen && (
                <QuestionPaperTaskDrawer
                  open={paperDrawerOpen}
                  onClose={() => setPaperDrawerOpen(false)}
                  meta={meta}
                  restrictedCampusId={user.wing_restricted_campus_id ?? null}
                  facultyId={dpr.faculty.id}
                  facultyCode={dpr.faculty.faculty_code}
                  facultyName={dpr.faculty.name}
                  homeCampusId={dpr.faculty.home_campus_id}
                  defaultSubject={dpr.faculty.subject}
                  canIssueNotice={userHasPermission(user, "notices_dispatch")}
                  canApproveQa={userHasPermission(user, "qa_paper_manager")}
                  onOpenNoticeStudio={(prefill) => {
                    setPaperDrawerOpen(false);
                    const qp = new URLSearchParams({
                      compose: "1",
                      faculty_id: String(dpr.faculty.id),
                      task_id: String(prefill.taskId),
                    });
                    if (prefill.templateSlug) qp.set("template_slug", prefill.templateSlug);
                    if (prefill.penaltyRuleCode) qp.set("penalty_rule_code", prefill.penaltyRuleCode);
                    if (prefill.paperNoticeScope) qp.set("paper_notice_scope", prefill.paperNoticeScope);
                    if (prefill.batchLabel) qp.set("batch_label", prefill.batchLabel);
                    if (prefill.title) qp.set("notice_title", prefill.title);
                    if (prefill.paperTitle) qp.set("paper_title", prefill.paperTitle);
                    if (prefill.correctionCount && prefill.correctionCount > 0) {
                      qp.set("correction_count", String(prefill.correctionCount));
                    }
                    if (prefill.correctionNote) {
                      qp.set("correction_note", prefill.correctionNote.slice(0, 500));
                    }
                    if (
                      prefill.alreadyLoggedPenaltyPoints !== null &&
                      prefill.alreadyLoggedPenaltyPoints !== undefined
                    ) {
                      qp.set(
                        "already_logged_penalty_points",
                        String(prefill.alreadyLoggedPenaltyPoints)
                      );
                    }
                    if (prefill.category) qp.set("paper_category", prefill.category);
                    if (prefill.severity) qp.set("paper_severity", prefill.severity);
                    router.push(`/notices?${qp.toString()}`);
                  }}
                  onSummaryChanged={setPaperSummaryOverride}
                />
              )}

              {canViewNotices && (
                <>
                  <SideDrawer
                    open={noticesListOpen}
                    onClose={() => setNoticesListOpen(false)}
                    disableEscape={Boolean(selectedFacultyNotice)}
                    widthClass="max-w-xl"
                    title={`Notices — ${dpr.faculty.faculty_code}`}
                    subtitle={`${dpr.faculty.name} · ${facultyNoticeCounts.active} Active · ${facultyNoticeCounts.pendingObjections} Pending Objection · ${facultyNoticeCounts.rejected} Removed`}
                  >
                    <div className="space-y-3">
                      <div className="flex flex-wrap items-center justify-between gap-2 pb-2 border-b border-slate-200">
                        <div className="flex flex-wrap items-center gap-1.5">
                          <button
                            type="button"
                            onClick={() => setNoticesListTab("active")}
                            className={`px-2.5 py-1.5 rounded-lg text-xs font-semibold border btn-tactile ${
                              noticesListTab === "active"
                                ? "bg-[#3B4FBF]/[0.10] text-[#010440] border-[#3B4FBF]/35"
                                : "bg-white text-[#010440] border-slate-200"
                            }`}
                          >
                            Active &amp; Approved ({activeFacultyNotices.length})
                          </button>
                          <button
                            type="button"
                            onClick={() => setNoticesListTab("rejected")}
                            className={`px-2.5 py-1.5 rounded-lg text-xs font-semibold border btn-tactile ${
                              noticesListTab === "rejected"
                                ? "bg-[#3B4FBF]/[0.10] text-[#010440] border-[#3B4FBF]/35"
                                : "bg-white text-slate-700 border-slate-200"
                            }`}
                          >
                            Rejected / Removed ({rejectedFacultyNotices.length})
                          </button>
                        </div>
                        {userHasPermission(user, "notices_dispatch") && (
                          <Link
                            href={`/notices?compose=1&faculty_id=${dpr.faculty.id}`}
                            className="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile"
                          >
                            <Send className="w-3 h-3" />
                            Send Notice →
                          </Link>
                        )}
                      </div>

                      {facultyNoticesLoading ? (
                        <LoadingState label="Loading teacher notices..." compact />
                      ) : (noticesListTab === "active"
                          ? activeFacultyNotices
                          : rejectedFacultyNotices
                        ).length === 0 ? (
                        <div className="card-clean rounded-xl p-6 text-center text-xs text-slate-600 bg-white">
                          {noticesListTab === "active"
                            ? `No active notices issued to ${dpr.faculty.faculty_code} yet.`
                            : `No notices have been rejected or removed for ${dpr.faculty.faculty_code}.`}
                        </div>
                      ) : (
                        <div className="space-y-2">
                          {(noticesListTab === "active"
                            ? activeFacultyNotices
                            : rejectedFacultyNotices
                          ).map((n) => (
                            <NoticeCompactCard
                              key={n.id}
                              notice={n}
                              mode="admin"
                              canReviewObjections={canReviewObjections}
                              busy={noticeReviewBusyId === n.id}
                              onView={(item) => setSelectedNoticeId(item.id)}
                              onDownloadPdf={(item) => void handleNoticeLetterPdf(item)}
                              onReviewClick={(item) => setSelectedNoticeId(item.id)}
                            />
                          ))}
                        </div>
                      )}
                    </div>
                  </SideDrawer>

                  <NoticeDetailDrawer
                    notice={selectedFacultyNotice}
                    mode="admin"
                    canReviewObjections={canReviewObjections}
                    busy={
                      selectedFacultyNotice
                        ? noticeReviewBusyId === selectedFacultyNotice.id
                        : false
                    }
                    zIndexClass="z-[55]"
                    onClose={() => setSelectedNoticeId(null)}
                    onDownloadPdf={(item) => void handleNoticeLetterPdf(item)}
                    onDownloadDprPdf={(item) =>
                      void downloadTeacherReportPdf(
                        item.notice_date,
                        item.faculty?.faculty_code || dpr.faculty.faculty_code,
                        item.faculty_id
                      )
                    }
                    onSubmitAhReview={(noticeId, decision, note) =>
                      handleReviewNoticeReply(noticeId, decision, note)
                    }
                  />
                </>
              )}

              {notifyModalOpen && (
                <div
                  className="fixed inset-0 z-[60] flex items-center justify-center p-4 bg-[#010440]/45"
                  onClick={() => {
                    if (!notifySending) setNotifyModalOpen(false);
                  }}
                >
                  <form
                    role="dialog"
                    aria-modal="true"
                    aria-labelledby="notify-schedule-title"
                    onSubmit={(e) => void handleNotifySchedule(e)}
                    onClick={(e) => e.stopPropagation()}
                    onKeyDown={(e) => {
                      if (e.key === "Escape" && !notifySending) setNotifyModalOpen(false);
                    }}
                    className="w-full max-w-md bg-white card-clean rounded-xl overflow-hidden"
                  >
                    <div className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] px-4 py-3 flex items-center justify-between gap-2">
                      <div className="flex items-center gap-2 min-w-0">
                        <BellRing className="w-4 h-4 shrink-0 text-[#3B4FBF]" />
                        <h3 id="notify-schedule-title" className="text-sm font-semibold truncate">
                          Send Schedule Notification
                        </h3>
                      </div>
                      <button
                        type="button"
                        disabled={notifySending}
                        onClick={() => setNotifyModalOpen(false)}
                        aria-label="Close notify dialog"
                        className="w-7 h-7 rounded-md flex items-center justify-center text-slate-600 hover:text-[#010440] hover:bg-slate-200/70 disabled:opacity-40"
                      >
                        <X className="w-4 h-4" />
                      </button>
                    </div>

                    <div className="p-4 bg-[#F6F8FA] space-y-3 text-xs">
                      <div className="bg-white rounded-md border border-slate-200 p-3 space-y-1">
                        <div className="font-bold text-[#010440]">
                          {dpr.faculty.faculty_code} — {dpr.faculty.name}
                        </div>
                        <div className="text-[11px] text-slate-700 tabular-nums inline-flex items-center gap-1.5">
                          <span>
                            Date: <strong className="font-mono text-[#010440]">{date}</strong> · Active tasks:{" "}
                            <strong className="font-mono text-[#010440]">{dpr.tasks.length}</strong>
                          </span>
                          <InfoHint
                            title="Manual Alert"
                            text="Sends one push and in-app summary of this teacher's schedule. Routine slot edits do not auto-notify."
                          />
                        </div>
                      </div>

                      <label className="block space-y-1">
                        <span className="text-[11px] font-bold text-[#010440]">
                          Change Note / Message (Optional)
                        </span>
                        <textarea
                          rows={3}
                          autoFocus
                          maxLength={300}
                          value={notifyNote}
                          onChange={(e) => setNotifyNote(e.target.value)}
                          placeholder="e.g. Room shifted from B4-201 to B4-305 for 09:30 class"
                          className="w-full px-2.5 py-2 rounded-lg border border-slate-200 focus:border-[#3B4FBF] bg-white text-xs text-[#010440] focus:outline-none"
                        />
                      </label>

                      <div className="flex items-center justify-end gap-2 pt-1">
                        <button
                          type="button"
                          disabled={notifySending}
                          onClick={() => setNotifyModalOpen(false)}
                          className="px-3.5 py-1.5 rounded-md bg-white border border-slate-300 text-xs font-semibold text-slate-700 hover:bg-slate-50 btn-tactile disabled:opacity-50"
                        >
                          Cancel
                        </button>
                        <button
                          type="submit"
                          disabled={notifySending}
                          className="inline-flex items-center gap-1.5 px-4 py-1.5 rounded-md border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile disabled:opacity-50"
                        >
                          <BellRing className="w-3.5 h-3.5" />
                          {notifySending ? "Sending..." : "Send Notification"}
                        </button>
                      </div>
                    </div>
                  </form>
                </div>
              )}
            </>
          )}
        </div>
      </div>
      <TeacherLeaveFormDrawer
        open={applyLeaveOpen && Boolean(dpr?.faculty)}
        onClose={() => setApplyLeaveOpen(false)}
        initialDate={date}
        fixedFaculty={
          dpr?.faculty
            ? {
                id: dpr.faculty.id,
                faculty_code: dpr.faculty.faculty_code,
                name: dpr.faculty.name,
                home_campus_code: dpr.faculty.home_campus_code,
              }
            : null
        }
        allowStatusChoice={Boolean(user?.is_super_admin || user?.role === "ADMIN_HEAD")}
        onSuccess={async (message) => {
          setFormMsg(message);
          await loadDpr();
        }}
      />
      <ConfirmActionModal
        open={Boolean(deleteSlotModal)}
        title={deleteSlotModal?.label || "Delete Slot?"}
        description={
          deleteSlotModal?.isStarted
            ? "This class has already started. Enter a reason to cancel it (record stays archived safely for audit and Floor/Teacher are notified)."
            : "Confirm removal of this upcoming slot before the class starts."
        }
        details={deleteSlotModal?.details}
        safetyNote={
          deleteSlotModal?.isStarted
            ? "Historical Floor/EOD records stay safely preserved; slot status switches to Cancelled."
            : "Slots can only be edited or deleted before the class start time (IST) and while no monitoring or EOD logs exist."
        }
        reasonLabel={deleteSlotModal?.isStarted ? "Cancellation Reason (Required)" : undefined}
        reasonPlaceholder={deleteSlotModal?.isStarted ? "e.g., Faculty emergency, merged with next batch..." : undefined}
        reasonMinLength={deleteSlotModal?.isStarted ? 5 : 0}
        confirmLabel={deleteSlotModal?.isStarted ? "Cancel Started Slot" : "Confirm Delete Slot"}
        tone="danger"
        busy={deletingSlot}
        onCancel={() => {
          if (!deletingSlot) setDeleteSlotModal(null);
        }}
        onConfirm={(_otpProof, reason) => {
          void handleConfirmDeleteSlot(reason);
        }}
      />
      <PromptConfirmDialog config={promptDialog} onClose={() => setPromptDialog(null)} />
    </AppShell>
  );
}
