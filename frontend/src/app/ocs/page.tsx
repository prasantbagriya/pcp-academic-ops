"use client";

import dynamic from "next/dynamic";
import Link from "next/link";
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import {
  AlertTriangle,
  BellRing,
  Building2,
  Check,
  Copy,
  Download,
  FileSpreadsheet,
  FileText,
  Layers,
  LayoutGrid,
  Plus,
  Printer,
  Radio,
  RefreshCw,
  Search,
  Send,
  Table2,
  Trash2,
  UserCheck,
  Video,
  X,
} from "lucide-react";
import { AppShell } from "@/components/AppShell";
import { ConfirmActionModal } from "@/components/ConfirmActionModal";
import { InfoHint } from "@/components/InfoHint";
import { LoadingState } from "@/components/LoadingState";
import {
  PromptConfirmDialog,
  type PromptConfirmDialogConfig,
} from "@/components/PromptConfirmDialog";
import { SideDrawer } from "@/components/SideDrawer";
import { SubstituteConflictCard } from "@/components/SubstituteConflictCard";
const SlotFormDrawer = dynamic(
  () => import("@/components/SlotFormDrawer").then((m) => m.SlotFormDrawer),
  { ssr: false }
);
import {
  ApiError,
  apiRequest,
  downloadOcsMasterExcel,
  downloadOcsMasterPdf,
  triggerBlobDownload,
} from "@/lib/api";
import {
  getMsUntilNextIstMidnight,
  getTodayIstYmd,
  isSlotStartedIst,
  shiftDateYmd,
} from "@/lib/dateIst";
import { fetchConflictSlotTarget, type ConflictTargetRef } from "@/lib/clashTarget";
import { resolveTaskColorTokens } from "@/lib/taskColors";
import { useAuthGuard, userHasPermission } from "@/lib/useAuthGuard";
import type {
  AcademicCalendarDayItem,
  BootstrapData,
  ClashDetails,
  DprTaskItem,
  OcsDivision,
  OcsMatrixLeaveAlerts,
  OcsSlotItem,
  RoomBreakSlotItem,
  TaskType,
  WingTimeSlotItem,
} from "@/lib/types";

interface MatrixColumn {
  room_id: number;
  campus_id?: number;
  campus_code?: string | null;
  building_id: number;
  building_code: string;
  building_name: string;
  room_no: string;
  room_type: string;
  floor_number?: number;
  floor_label?: string | null;
  ocs_division_id?: number | null;
  ocs_division_code?: string | null;
  ocs_division_name?: string | null;
  primary_batch?: string | null;
  primary_class?: string | null;
  has_unpublished_changes?: boolean;
  break_slots?: RoomBreakSlotItem[];
  lunch_break_window?: string | null;
  label: string;
}

interface PdfShiftColumn {
  col_key: string;
  campus_code: string | null;
  building_id?: number | null;
  building_code: string | null;
  building_name: string | null;
  room_id: number | null;
  room_no: string;
  floor_number: number;
  floor_label: string;
  batch_display: string;
  short_class_label: string;
  has_unpublished_changes: boolean;
  slots_count: number;
  break_slots?: RoomBreakSlotItem[];
  lunch_break_window?: string | null;
}

interface PdfShiftCellItem {
  id: number;
  faculty_code: string | null;
  faculty_name: string | null;
  substitute_faculty_id?: number | null;
  substitute_faculty_code?: string | null;
  substitute_faculty_name?: string | null;
  subject: string | null;
  task_type: TaskType;
  task_label?: string;
  task_color?: string | null;
  batch_display: string | null;
  short_class_label: string | null;
  status: string;
  has_unpublished_changes: boolean;
  last_change_note: string | null;
  has_fac_clash: boolean;
  has_room_clash: boolean;
  has_batch_clash?: boolean;
  faculty_on_leave?: boolean;
  leave_type?: string | null;
  leave_scope?: string | null;
  coverage_status?: "ON_SCHEDULE" | "NEEDS_SUBSTITUTE" | "COVERED" | string;
}

interface PdfShiftData {
  time_rows: string[];
  columns: PdfShiftColumn[];
  cells: Record<string, PdfShiftCellItem[]>;
  slots_count: number;
}

interface PdfDivisionData {
  division_id: number;
  division_code: string;
  division_name: string;
  campus_id: number;
  campus_code: string | null;
  stream: string;
  lunch_window_start?: string;
  lunch_window_end?: string;
  lunch_label?: string;
  is_wing_lunch_override?: boolean;
  slots_count: number;
  changed_slots_count: number;
  morning: PdfShiftData | null;
  evening: PdfShiftData | null;
}

interface WingLunchPolicyItem {
  campus_id: number;
  campus_code: string;
  campus_name: string;
  short_name: string;
  lunch_window_start: string;
  lunch_window_end: string;
  lunch_window: string;
  is_wing_override: boolean;
}

interface MatrixLunchBreakItem {
  key: string;
  start_time: string;
  end_time: string;
  window: string;
  campus_codes: string[];
  is_wing_override: boolean;
  label: string;
  custom_lunch_overrides?: Array<{
    slot_id: number;
    faculty_id: number;
    faculty_code?: string | null;
    faculty_name?: string | null;
    campus_code?: string | null;
    window: string;
  }>;
}

interface BuildingFloorViewData {
  building_id: number;
  building_code: string;
  building_name: string;
  campus_id: number;
  campus_code: string | null;
  floors: Array<{
    floor_number: number;
    floor_label: string;
    floor_incharges: Array<{ id: number; name: string; scope_type: string }>;
    rooms: Array<{
      room_id: number;
      room_no: string;
      room_type: string;
      morning_status: string;
      morning_batch: string | null;
      morning_faculty: string | null;
      evening_status: string;
      evening_batch: string | null;
      evening_faculty: string | null;
    }>;
  }>;
}

interface AuxiliaryDutyItem {
  id: number;
  faculty_code: string | null;
  faculty_name: string | null;
  subject: string | null;
  campus_code: string | null;
  building_code: string | null;
  room_no: string | null;
  floor_label: string | null;
  batch_display: string | null;
  task_type: string;
  task_label: string;
  task_color?: string | null;
  start_time: string;
  end_time: string;
}

interface WingPublicationStatusItem {
  campus_id: number;
  campus_code: string;
  campus_name: string;
  status: string;
  total_slots: number;
  unpublished_changes_count: number;
  published_at: string | null;
  published_at_ist: string | null;
  published_by_name: string | null;
  is_auto_dispatched: boolean;
  notifications_dispatched: boolean;
  notifications_dispatched_at_ist: string | null;
  scheduled_dispatch_at_ist: string | null;
}

interface PublicationMeta {
  recommended_stage: string;
  auto_stage_reason: string;
  is_evening_window: boolean;
  daily_publish_time?: string;
  auto_publish_enabled?: boolean;
  cutoff_passed?: boolean;
  initial_dispatched?: boolean;
  unpublished_changes_count: number;
  unpublished_by_division: Record<string, number>;
  wing_publications?: WingPublicationStatusItem[];
  latest_publication: {
    id: number;
    campus_id?: number | null;
    campus_code?: string | null;
    stage: string;
    publish_kind?: string;
    is_auto_dispatched?: boolean;
    notifications_dispatched?: boolean;
    slots_count: number;
    notified_teachers_count: number;
    published_by_name: string | null;
    published_at: string | null;
    published_at_ist?: string | null;
    notifications_dispatched_at_ist?: string | null;
  } | null;
}

interface MatrixResponse {
  division: OcsDivision | null;
  schedule_date: string;
  calendar_day?: AcademicCalendarDayItem | null;
  columns: MatrixColumn[];
  time_rows: string[];
  wing_time_slots?: WingTimeSlotItem[];
  room_break_slots?: RoomBreakSlotItem[];
  slots: OcsSlotItem[];
  publication_meta?: PublicationMeta;
  wing_lunch_policies?: WingLunchPolicyItem[];
  lunch_breaks?: MatrixLunchBreakItem[];
  pdf_divisions?: PdfDivisionData[];
  buildings_floor_view?: BuildingFloorViewData[];
  auxiliary_and_ssm_duties?: AuxiliaryDutyItem[];
  leave_alerts?: OcsMatrixLeaveAlerts;
}

export default function OcsMatrixPage() {
  const { user, loading } = useAuthGuard({ permissions: ["ocs_scheduler"] });
  const [meta, setMeta] = useState<BootstrapData | null>(null);
  const [selectedCampusFilter, setSelectedCampusFilter] = useState<string>("ALL");
  const canManageSetup = userHasPermission(user, "user_access_management");
  const divInitializedRef = useRef(false);
  const pendingEditSlotIdRef = useRef<number | null>(null);
  const [selectedDivId, setSelectedDivId] = useState<string>("");
  const [deleteConfirmOpen, setDeleteConfirmOpen] = useState(false);
  const [quickDeleteSlot, setQuickDeleteSlot] = useState<OcsSlotItem | null>(null);
  const canAdminManageStarted = Boolean(
    user?.is_super_admin || user?.role === "ADMIN_HEAD" || user?.role === "ACADEMIC_HEAD"
  );
  const [todayIst, setTodayIst] = useState(() => getTodayIstYmd());
  const autoTodayRef = useRef(todayIst);
  const [scheduleDate, setScheduleDate] = useState(() => todayIst);
  const scheduleDateRef = useRef(scheduleDate);
  const matrixRequestSeqRef = useRef(0);
  const [matrix, setMatrix] = useState<MatrixResponse | null>(null);
  const [busy, setBusy] = useState(false);

  const [selectedBuildingCode, setSelectedBuildingCode] = useState<string>("ALL");
  const [selectedFloorLabel, setSelectedFloorLabel] = useState<string>("ALL");
  const [inspectingCol, setInspectingCol] = useState<MatrixColumn | null>(null);
  const [tableInfoOpen, setTableInfoOpen] = useState(false);
  const [hoverInfoBox, setHoverInfoBox] = useState<{
    kind: "time" | "col";
    col?: MatrixColumn;
    top: number;
    left: number;
  } | null>(null);

  const showHoverInfo = (
    e: { currentTarget: HTMLElement },
    kind: "time" | "col",
    col?: MatrixColumn
  ) => {
    const rect = e.currentTarget.getBoundingClientRect();
    const boxWidth = 288;
    const left =
      typeof window !== "undefined"
        ? Math.max(12, Math.min(window.innerWidth - boxWidth - 12, rect.left - 24))
        : rect.left;
    const top =
      typeof window !== "undefined"
        ? Math.min(window.innerHeight - 230, rect.bottom + 8)
        : rect.bottom + 8;
    setHoverInfoBox({ kind, col, top, left });
  };
  const [gridSearch, setGridSearch] = useState("");
  const [debouncedGridSearch, setDebouncedGridSearch] = useState("");
  const [showEmptyRooms, setShowEmptyRooms] = useState(false);

  useEffect(() => {
    const t = setTimeout(() => setDebouncedGridSearch(gridSearch), 180);
    return () => clearTimeout(t);
  }, [gridSearch]);
  const [viewMode, setViewMode] = useState<"matrix" | "pdf">("matrix");

  const [statusBanner, setStatusBanner] = useState<{
    type: "ok" | "err";
    text: string;
  } | null>(null);
  const [leaveSubMap, setLeaveSubMap] = useState<Record<number, number>>({});
  const [leaveSubBusyId, setLeaveSubBusyId] = useState<number | null>(null);
  const [promptDialog, setPromptDialog] = useState<PromptConfirmDialogConfig | null>(null);
  const [showLeaveStrip, setShowLeaveStrip] = useState(true);

  useEffect(() => {
    if (!statusBanner || statusBanner.type !== "ok") return;
    const t = setTimeout(() => setStatusBanner(null), 5500);
    return () => clearTimeout(t);
  }, [statusBanner]);

  const [drawerOpen, setDrawerOpen] = useState(false);
  const [editingSlot, setEditingSlot] = useState<OcsSlotItem | null>(null);
  const [editingDprTask, setEditingDprTask] = useState<DprTaskItem | null>(null);
  const [editingDateOverride, setEditingDateOverride] = useState<string | null>(null);
  const [loadingClashKey, setLoadingClashKey] = useState<string | null>(null);
  const [leaveSubConflict, setLeaveSubConflict] = useState<{
    slotId: number;
    substituteId: number;
    message: string;
    clash: ClashDetails | null;
  } | null>(null);
  const [drawerPreset, setDrawerPreset] = useState<{
    divisionId?: number | null;
    campusId?: number | null;
    buildingId?: number | null;
    roomId?: number | null;
    timeKey?: string | null;
    batchDisplay?: string | null;
    taskType?: TaskType | null;
  }>({});
  const [saving, setSaving] = useState(false);

  const ocsTaskTypeOptions = useMemo(() => {
    const fallback = [
      { code: "OFFLINE_CLASS", name: "Class", scope: "OCS", color: "#E0E7FF" },
      { code: "VIDEO_RECORDING", name: "Recording", scope: "ALL", color: "#ECF2C8" },
      { code: "SMTP", name: "SMTP", scope: "ALL", color: "#DDF4FF" },
      { code: "AJC", name: "AJC", scope: "ALL", color: "#EFE4FF" },
      { code: "TPF", name: "TPF", scope: "ALL", color: "#DCFCE7" },
      { code: "DOUBT_CLEARING", name: "Doubt Clearing (DC)", scope: "ALL", color: "#CCFBF1" },
      { code: "SMDP", name: "SMDP", scope: "ALL", color: "#E2E8F0" },
      { code: "OTHER_DUTY", name: "Other Duty (SSM)", scope: "ALL", color: "#E8EEF7" },
      { code: "LUNCH_BREAK", name: "Lunch / Break", scope: "ALL", color: "#FEF3C7" },
      { code: "ROOM_BREAK", name: "Room Break", scope: "ALL", color: "#FDE68A" },
    ];
    const active = (meta?.task_types || []).filter(
      (t) => t.is_active !== false && (t.scope === "ALL" || t.scope === "OCS")
    );
    return active.length > 0 ? active : fallback;
  }, [meta?.task_types]);

  const taskTypeLabelMap = useMemo(() => {
    const m = new Map<string, string>([
      ["OFFLINE_CLASS", "Class"],
      ["VIDEO_RECORDING", "Recording"],
      ["SMTP", "SMTP"],
      ["AJC", "AJC"],
      ["TPF", "TPF"],
      ["DOUBT_CLEARING", "Doubt Clearing (DC)"],
      ["SMDP", "SMDP"],
      ["OTHER_DUTY", "Other Duty (SSM)"],
      ["SELF_REPORTING", "Biometric SR"],
      ["TRANSIT", "Transit"],
      ["LUNCH_BREAK", "Lunch / Break"],
    ]);
    for (const tt of meta?.task_types || []) {
      m.set(tt.code, tt.name);
    }
    return m;
  }, [meta?.task_types]);

  const taskTypeColorMap = useMemo(() => {
    const m = new Map<string, string>();
    for (const tt of meta?.task_types || []) {
      if (tt.color) m.set(tt.code, tt.color);
    }
    return m;
  }, [meta?.task_types]);

  const [publishing, setPublishing] = useState(false);

  // Schedule Set Copy / Text Editor & Date Clone Drawer
  const [textSetDrawerOpen, setTextSetDrawerOpen] = useState(false);
  const [setDrawerTab, setSetDrawerTab] = useState<"text" | "clone">("text");
  const [setLoadingText, setSetLoadingText] = useState(false);
  const [textEditorValue, setTextEditorValue] = useState("");
  const [textEditorFilename, setTextEditorFilename] = useState("pcp-ocs-set.txt");
  const [textEditorScopeLabel, setTextEditorScopeLabel] = useState("All Divisions");
  const [textEditorSlotsCount, setTextEditorSlotsCount] = useState(0);
  const [textTargetDate, setTextTargetDate] = useState(() => getTodayIstYmd());
  const [textMode, setTextMode] = useState<"REPLACE_SCOPE" | "MERGE_LINES">("REPLACE_SCOPE");
  const [applyingText, setApplyingText] = useState(false);
  const [copiedDrawer, setCopiedDrawer] = useState(false);
  const [textFeedback, setTextFeedback] = useState<{
    type: "ok" | "err" | "info";
    title: string;
    details?: string[];
  } | null>(null);

  const [cloneSourceDate, setCloneSourceDate] = useState(() => getTodayIstYmd());
  const [cloneTargetDate, setCloneTargetDate] = useState(() => shiftDateYmd(getTodayIstYmd(), 1));
  const [cloneTargetMode, setCloneTargetMode] = useState<"day" | "week">("day");
  const [cloneSourceWeekStart, setCloneSourceWeekStart] = useState(() => {
    const today = getTodayIstYmd();
    const [y, m, d] = today.split("-").map(Number);
    const dt = new Date(Date.UTC(y, m - 1, d));
    const iso = dt.getUTCDay() === 0 ? 7 : dt.getUTCDay();
    return shiftDateYmd(today, -(iso - 1));
  });
  const [cloneTargetWeekStart, setCloneTargetWeekStart] = useState(() => {
    const today = getTodayIstYmd();
    const [y, m, d] = today.split("-").map(Number);
    const dt = new Date(Date.UTC(y, m - 1, d));
    const iso = dt.getUTCDay() === 0 ? 7 : dt.getUTCDay();
    return shiftDateYmd(today, -(iso - 1) + 7);
  });
  const [cloneWeekDays, setCloneWeekDays] = useState<6 | 7>(6);
  const [cloneWeekResult, setCloneWeekResult] = useState<{
    created_count: number;
    skipped_count: number;
    room_breaks_copied: number;
    day_results: Array<{
      day: string;
      source_date: string;
      target_date: string;
      status: string;
      reason?: string;
      created_count: number;
      skipped_count: number;
    }>;
  } | null>(null);
  const [cloneScope, setCloneScope] = useState<"CURRENT" | "ALL">("CURRENT");
  const [cloneMode, setCloneMode] = useState<"REPLACE_SCOPE" | "APPEND_ONLY">("REPLACE_SCOPE");
  const [cloning, setCloning] = useState(false);

  useEffect(() => {
    scheduleDateRef.current = scheduleDate;
  }, [scheduleDate]);

  const syncTodayRollover = useCallback(() => {
    const currentToday = getTodayIstYmd();
    const prevToday = autoTodayRef.current;
    if (currentToday === prevToday) return;

    autoTodayRef.current = currentToday;
    setTodayIst(currentToday);

    // Advance automatically when the grid was tracking the prior current day.
    const activeDate = scheduleDateRef.current;
    if (!activeDate || activeDate === prevToday) {
      setScheduleDate(currentToday);
    }

    if (!textSetDrawerOpen) {
      setTextTargetDate((prev) => (!prev || prev === prevToday ? currentToday : prev));
      setCloneSourceDate((prev) => (!prev || prev === prevToday ? currentToday : prev));
      setCloneTargetDate((prev) =>
        !prev || prev === shiftDateYmd(prevToday, 1) ? shiftDateYmd(currentToday, 1) : prev
      );
    }
  }, [textSetDrawerOpen]);

  useEffect(() => {
    if (typeof window === "undefined") return;
    let midnightTimer: ReturnType<typeof setTimeout> | null = null;

    const scheduleMidnightCheck = () => {
      if (midnightTimer) clearTimeout(midnightTimer);
      midnightTimer = setTimeout(() => {
        syncTodayRollover();
        scheduleMidnightCheck();
      }, getMsUntilNextIstMidnight());
    };

    const handleVisibilityOrFocus = () => {
      if (document.visibilityState !== "hidden") {
        syncTodayRollover();
      }
    };

    const initialCheck = setTimeout(syncTodayRollover, 0);
    scheduleMidnightCheck();
    const pollInterval = setInterval(() => {
      if (document.visibilityState !== "hidden") {
        syncTodayRollover();
      }
    }, 60_000);
    window.addEventListener("focus", handleVisibilityOrFocus);
    document.addEventListener("visibilitychange", handleVisibilityOrFocus);

    return () => {
      clearTimeout(initialCheck);
      if (midnightTimer) clearTimeout(midnightTimer);
      clearInterval(pollInterval);
      window.removeEventListener("focus", handleVisibilityOrFocus);
      document.removeEventListener("visibilitychange", handleVisibilityOrFocus);
    };
  }, [syncTodayRollover]);

  useEffect(() => {
    if (!user) return;
    let cancelled = false;
    if (user.wing_restricted_campus_id) {
      Promise.resolve().then(() => {
        if (!cancelled) setSelectedCampusFilter(String(user.wing_restricted_campus_id));
      });
    }
    apiRequest<{ success: boolean; data: BootstrapData }>("/meta/bootstrap")
      .then((res) => {
        if (cancelled) return;
        setMeta(res.data);
        if (!divInitializedRef.current) {
          divInitializedRef.current = true;
          const params =
            typeof window !== "undefined" ? new URLSearchParams(window.location.search) : null;
          const qDate = params?.get("date") || "";
          const qCampus = params?.get("campus_id") || "";
          const qEditSlot = Number(params?.get("edit_slot") || 0);
          if (/^\d{4}-\d{2}-\d{2}$/.test(qDate)) {
            setScheduleDate(qDate);
            scheduleDateRef.current = qDate;
          }
          if (!user.wing_restricted_campus_id && qCampus && Number(qCampus) > 0) {
            setSelectedCampusFilter(qCampus);
          }
          if (qEditSlot > 0) {
            pendingEditSlotIdRef.current = qEditSlot;
            setSelectedDivId("ALL");
          } else {
            const firstDiv =
              (res.data.ocs_divisions || []).find((d) => d.is_active !== false) ||
              res.data.ocs_divisions?.[0];
            setSelectedDivId(firstDiv ? String(firstDiv.id) : "ALL");
          }
        }
      })
      .catch(() => {});
    return () => {
      cancelled = true;
    };
  }, [user]);

  const loadMatrix = useCallback(async () => {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(scheduleDate) || !selectedDivId) return;
    const reqSeq = ++matrixRequestSeqRef.current;
    setBusy(true);
    try {
      const qs = new URLSearchParams();
      qs.set("division_id", selectedDivId || "ALL");
      if (selectedDivId === "ALL") qs.set("all", "1");
      if (selectedCampusFilter !== "ALL") qs.set("campus_id", selectedCampusFilter);
      qs.set("date", scheduleDate);
      qs.set("mode", viewMode === "pdf" ? "pdf" : "compact");
      const res = await apiRequest<{ success: boolean; data: MatrixResponse }>(
        `/ocs/matrix?${qs.toString()}`
      );
      if (reqSeq !== matrixRequestSeqRef.current) return;
      setMatrix(res.data);
      const pendingId = pendingEditSlotIdRef.current;
      if (pendingId && res.data.slots) {
        pendingEditSlotIdRef.current = null;
        const match = res.data.slots.find((sl) => sl.id === pendingId);
        if (match) {
          setEditingSlot(match);
          setDrawerPreset({});
          setDrawerOpen(true);
        }
      }
    } catch (err) {
      if (reqSeq !== matrixRequestSeqRef.current) return;
      setStatusBanner({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to load OCS matrix.",
      });
    } finally {
      if (reqSeq === matrixRequestSeqRef.current) {
        setBusy(false);
      }
    }
  }, [selectedDivId, selectedCampusFilter, scheduleDate, viewMode]);

  useEffect(() => {
    if (!user) return;
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) void loadMatrix();
    });
    return () => {
      cancelled = true;
    };
  }, [user, loadMatrix]);

  async function handleQuickAssignSubstitute(
    slotId: number,
    substituteId: number | null
  ) {
    if (substituteId === 0) {
      setStatusBanner({ type: "err", text: "Select a substitute teacher first." });
      return;
    }
    setLeaveSubBusyId(slotId);
    try {
      const res = await apiRequest<{ message?: string }>(`/ocs/slots/${slotId}/assign-substitute`, {
        method: "POST",
        body: JSON.stringify({
          substitute_faculty_id: substituteId,
        }),
      });
      setLeaveSubConflict((prev) => (prev?.slotId === slotId ? null : prev));
      setStatusBanner({ type: "ok", text: res.message || "Substitute teacher assigned." });
      await loadMatrix();
    } catch (err) {
      if (err instanceof ApiError && err.status === 409 && substituteId) {
        const clashData = (err.data as { data?: ClashDetails } | null)?.data ?? null;
        setLeaveSubConflict({
          slotId,
          substituteId,
          message: err.message,
          clash: clashData,
        });
        return;
      }
      setStatusBanner({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to assign substitute.",
      });
    } finally {
      setLeaveSubBusyId(null);
    }
  }

  async function openConflictSlotForAdjust(ref: ConflictTargetRef, key: string) {
    if (loadingClashKey) return;
    setLoadingClashKey(key);
    try {
      const target = await fetchConflictSlotTarget(ref);
      setEditingDateOverride(target.scheduleDate || null);
      if (target.kind === "ocs") {
        setEditingDprTask(null);
        setEditingSlot(target.slot);
      } else {
        setEditingSlot(null);
        setEditingDprTask(target.task);
      }
      setQuickDeleteSlot(null);
      setDrawerOpen(true);
    } catch (err) {
      setStatusBanner({
        type: "err",
        text: err instanceof Error ? err.message : "Could not load conflicting slot details.",
      });
    } finally {
      setLoadingClashKey(null);
    }
  }

  const filteredDivisions = useMemo(() => {
    const all = meta?.ocs_divisions || [];
    if (selectedCampusFilter === "ALL") return all;
    return all.filter((d) => String(d.campus_id) === selectedCampusFilter);
  }, [meta, selectedCampusFilter]);

  const division = matrix?.division || null;

  const { slotLookup, roomSlotCounts, clashCount } = useMemo(() => {
    const map = new Map<string, OcsSlotItem[]>();
    const counts = new Map<number, number>();
    let clashes = 0;

    if (matrix) {
      for (const slot of matrix.slots) {
        const rid = slot.room_id ?? 0;
        const key = `${slot.time_key}::${rid}`;
        const arr = map.get(key) || [];
        arr.push(slot);
        map.set(key, arr);

        counts.set(rid, (counts.get(rid) || 0) + 1);
        if (slot.has_fac_clash || slot.has_room_clash || slot.has_batch_clash) {
          clashes++;
        }
      }
    }

    return { slotLookup: map, roomSlotCounts: counts, clashCount: clashes };
  }, [matrix]);

  const matrixBuildings = useMemo(() => {
    if (!matrix) return [];
    const seen = new Map<string, string>();
    for (const c of matrix.columns) {
      if (!seen.has(c.building_code)) {
        seen.set(c.building_code, c.building_name || c.building_code);
      }
    }
    return Array.from(seen.entries()).map(([code, name]) => ({ code, name }));
  }, [matrix]);

  const matrixFloors = useMemo(() => {
    const seen = new Map<string, number>();
    if (matrix) {
      for (const c of matrix.columns) {
        if (selectedBuildingCode !== "ALL" && c.building_code !== selectedBuildingCode) {
          continue;
        }
        if (c.floor_label && !seen.has(c.floor_label)) {
          seen.set(c.floor_label, c.floor_number ?? 99);
        }
      }
    }

    if (selectedBuildingCode !== "ALL" && meta?.buildings?.length) {
      const targetCampusId =
        selectedCampusFilter !== "ALL"
          ? Number(selectedCampusFilter)
          : division?.campus_id || null;
      const bObj = meta.buildings.find(
        (b) =>
          b.code === selectedBuildingCode &&
          (targetCampusId === null || b.campus_id === targetCampusId)
      );
      if (bObj?.floor_options?.length) {
        bObj.floor_options.forEach((fl, idx) => {
          if (!seen.has(fl)) {
            const lower = fl.toLowerCase();
            const inferredNum =
              lower === "basement" ? -1 : lower === "ground floor" ? 0 : idx + 1;
            seen.set(fl, inferredNum);
          }
        });
      }
    }

    return Array.from(seen.entries())
      .map(([floor_label, floor_number]) => ({ floor_label, floor_number }))
      .sort((a, b) =>
        a.floor_number !== b.floor_number
          ? a.floor_number - b.floor_number
          : a.floor_label.localeCompare(b.floor_label)
      );
  }, [matrix, selectedBuildingCode, selectedCampusFilter, meta, division]);

  const roomTypeNameByCode = useMemo(() => {
    const m = new Map<string, string>();
    for (const rt of meta?.room_types || []) {
      m.set(rt.code, rt.name);
    }
    return m;
  }, [meta]);

  const emptyRoomsCount = useMemo(() => {
    if (!matrix) return 0;
    return matrix.columns.filter((col) => {
      if (selectedBuildingCode !== "ALL" && col.building_code !== selectedBuildingCode) {
        return false;
      }
      if (selectedFloorLabel !== "ALL" && (col.floor_label || "") !== selectedFloorLabel) {
        return false;
      }
      return (roomSlotCounts.get(col.room_id) || 0) === 0;
    }).length;
  }, [matrix, selectedBuildingCode, selectedFloorLabel, roomSlotCounts]);

  const visibleColumns = useMemo(() => {
    if (!matrix) return [];
    return matrix.columns.filter((col) => {
      if (selectedBuildingCode !== "ALL" && col.building_code !== selectedBuildingCode) {
        return false;
      }
      if (selectedFloorLabel !== "ALL" && (col.floor_label || "") !== selectedFloorLabel) {
        return false;
      }
      if (!showEmptyRooms && (roomSlotCounts.get(col.room_id) || 0) === 0) {
        return false;
      }
      return true;
    });
  }, [matrix, selectedBuildingCode, selectedFloorLabel, showEmptyRooms, roomSlotCounts]);

  const compactTimelineRows = useMemo(() => {
    const slotRows = (matrix?.time_rows || []).map((tk) => ({
      rowType: "SLOT" as const,
      key: `SLOT::${tk}`,
      sortStart: tk.split("-")[0] || "",
      timeKey: tk,
    }));
    if (slotRows.length === 0 && visibleColumns.length > 0) {
      slotRows.push({
        rowType: "SLOT" as const,
        key: "SLOT::08:00-09:20",
        sortStart: "08:00",
        timeKey: "08:00-09:20",
      });
    }
    const lunchRows = (matrix?.lunch_breaks || []).map((lb) => ({
      rowType: "LUNCH_BREAK" as const,
      key: lb.key,
      sortStart: lb.start_time,
      lunch: lb,
    }));
    return [...slotRows, ...lunchRows].sort((a, b) => {
      if (a.sortStart !== b.sortStart) return a.sortStart.localeCompare(b.sortStart);
      if (a.rowType === b.rowType) return 0;
      return a.rowType === "LUNCH_BREAK" ? -1 : 1;
    });
  }, [matrix, visibleColumns.length]);

  function openCreateDrawer(
    presetTimeKey?: string,
    presetRoomId?: number,
    presetBuildingId?: number,
    presetDivisionId?: number,
    presetBatchDisplay?: string,
    presetTaskType?: TaskType
  ) {
    const roomObj = presetRoomId ? meta?.rooms.find((r) => r.id === presetRoomId) : undefined;
    const matchedDiv =
      (presetDivisionId ? meta?.ocs_divisions.find((d) => d.id === presetDivisionId) : undefined) ||
      division ||
      (roomObj ? meta?.ocs_divisions.find((d) => d.campus_id === roomObj.campus_id) : undefined) ||
      filteredDivisions[0] ||
      meta?.ocs_divisions[0];
    if (!matchedDiv || !meta) return;

    setEditingSlot(null);
    setEditingDprTask(null);
    setEditingDateOverride(null);
    setQuickDeleteSlot(null);
    setDrawerPreset({
      divisionId: matchedDiv.id,
      campusId: matchedDiv.campus_id,
      buildingId: presetBuildingId || roomObj?.building_id || null,
      roomId: presetRoomId || null,
      timeKey: presetTimeKey || null,
      batchDisplay: presetBatchDisplay || null,
      taskType: presetTaskType || null,
    });
    setDrawerOpen(true);
  }

  function openEditDrawer(slot: OcsSlotItem) {
    setEditingSlot(slot);
    setEditingDprTask(null);
    setEditingDateOverride(null);
    setQuickDeleteSlot(null);
    setDrawerPreset({});
    setDrawerOpen(true);
  }

  async function deleteSlot(explicitSlot?: OcsSlotItem | null, reason?: string) {
    const target = explicitSlot || quickDeleteSlot || editingSlot;
    if (!target || saving) return;
    const isStarted = Boolean(target.has_started || isSlotStartedIst(target.schedule_date, target.start_time));
    const cleanReason = (reason || "").trim();
    setSaving(true);
    try {
      const url = cleanReason
        ? `/ocs/slots/${target.id}?reason=${encodeURIComponent(cleanReason)}`
        : `/ocs/slots/${target.id}`;
      await apiRequest(url, { method: "DELETE" });
      if (editingSlot?.id === target.id) {
        setDrawerOpen(false);
      }
      setQuickDeleteSlot(null);
      setStatusBanner({
        type: "ok",
        text: isStarted
          ? "Started slot cancelled (archived with reason) & Faculty/Floor notified."
          : "Slot removed & Faculty DPR updated.",
      });
      if (typeof window !== "undefined") {
        window.dispatchEvent(new Event("pcp:notifications-refresh"));
      }
      await loadMatrix();
    } catch (err) {
      const msg = err instanceof Error ? err.message : "Failed to delete slot.";
      setQuickDeleteSlot(null);
      setStatusBanner({ type: "err", text: msg });
    } finally {
      setSaving(false);
    }
  }

  async function handlePublish(dispatchMode: "AUTO" | "IMMEDIATE" = "AUTO") {
    setPublishing(true);
    setStatusBanner(null);
    const scopedCampusId =
      division?.campus_id ??
      (selectedCampusFilter !== "ALL" && Number(selectedCampusFilter) > 0
        ? Number(selectedCampusFilter)
        : null);
    try {
      const res = await apiRequest<{
        success: boolean;
        message?: string;
        data: {
          slots_count: number;
          tasks_count: number;
          notified_teachers_count: number;
          notifications_dispatched?: boolean;
          publish_kind?: string;
        };
      }>("/ocs/publish", {
        method: "POST",
        body: JSON.stringify({
          schedule_date: scheduleDate,
          stage: null,
          dispatch_mode: dispatchMode,
          campus_id: scopedCampusId,
        }),
      });
      setStatusBanner({
        type: "ok",
        text:
          res.message ||
          `Published ${res.data.slots_count} OCS slots / ${res.data.tasks_count} DPR tasks. Alerts processed for ${res.data.notified_teachers_count} teacher(s).`,
      });
      if (typeof window !== "undefined") {
        window.dispatchEvent(new Event("pcp:notifications-refresh"));
      }
      await loadMatrix();
    } catch (err) {
      setStatusBanner({
        type: "err",
        text: err instanceof Error ? err.message : "Publish failed.",
      });
    } finally {
      setPublishing(false);
    }
  }

  function currentScopeParams() {
    const divId =
      selectedDivId !== "ALL" && Number(selectedDivId) > 0 ? Number(selectedDivId) : null;
    const campusId =
      selectedCampusFilter !== "ALL" && Number(selectedCampusFilter) > 0
        ? Number(selectedCampusFilter)
        : null;
    const bld = selectedBuildingCode !== "ALL" ? selectedBuildingCode : null;
    return { divId, campusId, bld };
  }

  async function fetchTextSetForScope(targetDate: string) {
    const { divId, campusId, bld } = currentScopeParams();
    const qs = new URLSearchParams();
    qs.set("schedule_date", targetDate);
    if (divId) qs.set("division_id", String(divId));
    if (campusId) qs.set("campus_id", String(campusId));
    if (bld) qs.set("building_code", bld);
    return apiRequest<{
      success: boolean;
      data: {
        schedule_date: string;
        scope_label: string;
        slots_count: number;
        filename: string;
        text: string;
      };
    }>(`/ocs/text-set?${qs.toString()}`);
  }

  async function writeClipboardSafe(text: string): Promise<boolean> {
    if (typeof navigator !== "undefined" && navigator.clipboard?.writeText) {
      try {
        await navigator.clipboard.writeText(text);
        return true;
      } catch {
        // Fallback below
      }
    }
    if (typeof document !== "undefined") {
      try {
        const el = document.createElement("textarea");
        el.value = text;
        el.style.position = "fixed";
        el.style.left = "-9999px";
        document.body.appendChild(el);
        el.select();
        const ok = document.execCommand("copy");
        document.body.removeChild(el);
        return ok;
      } catch {
        return false;
      }
    }
    return false;
  }

  async function openSetDrawer(initialTab: "text" | "clone" = "text", sourceDateOverride?: string) {
    const srcDate = sourceDateOverride || scheduleDate;
    setSetDrawerTab(initialTab);
    setTextTargetDate(srcDate);
    setCloneSourceDate(srcDate);
    setCloneTargetDate(shiftDateYmd(srcDate < todayIst ? todayIst : srcDate, 1));
    const [sy, sm, sd] = srcDate.split("-").map(Number);
    const sDt = new Date(Date.UTC(sy, (sm || 1) - 1, sd || 1));
    const sIso = sDt.getUTCDay() === 0 ? 7 : sDt.getUTCDay();
    const srcMon = shiftDateYmd(srcDate, -(sIso - 1));
    setCloneSourceWeekStart(srcMon);
    setCloneTargetWeekStart(shiftDateYmd(srcMon, 7));
    setCloneWeekResult(null);
    setTextFeedback(null);
    setTextSetDrawerOpen(true);
    setSetLoadingText(true);
    try {
      const res = await fetchTextSetForScope(srcDate);
      setTextEditorValue(res.data.text);
      setTextEditorFilename(res.data.filename);
      setTextEditorScopeLabel(res.data.scope_label);
      setTextEditorSlotsCount(res.data.slots_count);
    } catch (err) {
      setTextFeedback({
        type: "err",
        title: err instanceof Error ? err.message : "Failed to load schedule set text.",
      });
    } finally {
      setSetLoadingText(false);
    }
  }

  async function handleCopyDrawerText() {
    const ok = await writeClipboardSafe(textEditorValue);
    if (ok) {
      setCopiedDrawer(true);
      setTimeout(() => setCopiedDrawer(false), 3000);
      setTextFeedback({
        type: "ok",
        title: "Copied schedule text to clipboard — paste into Notepad / VS Code / any Text Editor to keep saved or edit.",
      });
    } else {
      setTextFeedback({
        type: "err",
        title: "Browser blocked clipboard access. Press Ctrl+A then Ctrl+C inside the editor.",
      });
    }
  }

  function handleDownloadTextFile() {
    const blob = new Blob([textEditorValue], { type: "text/plain;charset=utf-8" });
    triggerBlobDownload(
      blob,
      textEditorFilename || `pcp-ocs-set-${textTargetDate || scheduleDate}.txt`
    );
  }

  async function handleApplyTextSet(options: { dryRun?: boolean; publishAfterSave?: boolean }) {
    const dryRun = Boolean(options.dryRun);
    const publishAfterSave = Boolean(options.publishAfterSave);
    setApplyingText(true);
    setTextFeedback(null);

    const { divId, campusId, bld } = currentScopeParams();
    try {
      const res = await apiRequest<{
        success: boolean;
        data: {
          dry_run: boolean;
          target_date: string;
          parsed_lines: number;
          to_create?: number;
          to_update?: number;
          to_remove?: number;
          created_count?: number;
          updated_count?: number;
          removed_count?: number;
          clash_summary?: {
            fac_clash_tasks: number;
            room_clash_tasks: number;
            batch_clash_tasks?: number;
            conflicts_preview?: string[];
          };
          publication?: {
            slots_count: number;
            notified_teachers_count: number;
            stage: string;
            publish_kind?: string;
            notifications_dispatched?: boolean;
            scheduled_dispatch_at_ist?: string | null;
          };
        };
      }>("/ocs/apply-text-set", {
        method: "POST",
        body: JSON.stringify({
          target_date: textTargetDate,
          raw_text: textEditorValue,
          ocs_division_id: divId,
          campus_id: campusId,
          building_code: bld,
          mode: textMode,
          dry_run: dryRun,
          publish_stage: publishAfterSave
            ? matrix?.publication_meta?.initial_dispatched
              ? "MANUAL_UPDATE"
              : textTargetDate <= todayIst
              ? "MORNING_EMERGENCY"
              : "SCHEDULED_RELEASE"
            : null,
        }),
      });

      if (dryRun) {
        const cs = res.data.clash_summary;
        const dryClashCount =
          (cs?.fac_clash_tasks || 0) +
          (cs?.room_clash_tasks || 0) +
          (cs?.batch_clash_tasks || 0);
        setTextFeedback({
          type: dryClashCount > 0 ? "err" : "info",
          title: `Validation OK (${res.data.parsed_lines} rows) — Target ${res.data.target_date}: +${res.data.to_create ?? 0} new, ${res.data.to_update ?? 0} updated, -${res.data.to_remove ?? 0} removed.${
            dryClashCount > 0 ? ` ⚠ ${dryClashCount} potential overlap(s) detected!` : ""
          }`,
          details: cs?.conflicts_preview && cs.conflicts_preview.length > 0 ? cs.conflicts_preview : undefined,
        });
        return;
      }

      const clashesTotal =
        (res.data.clash_summary?.fac_clash_tasks || 0) +
        (res.data.clash_summary?.room_clash_tasks || 0) +
        (res.data.clash_summary?.batch_clash_tasks || 0);

      if (textTargetDate !== scheduleDate) {
        setScheduleDate(textTargetDate);
      } else {
        await loadMatrix();
      }

      const refreshed = await fetchTextSetForScope(textTargetDate);
      setTextEditorValue(refreshed.data.text);
      setTextEditorFilename(refreshed.data.filename);
      setTextEditorScopeLabel(refreshed.data.scope_label);
      setTextEditorSlotsCount(refreshed.data.slots_count);

      if (res.data.publication) {
        const pub = res.data.publication;
        setStatusBanner({
          type: "ok",
          text:
            pub.notifications_dispatched === false
              ? `Saved & Wing Published for ${res.data.target_date}: ${res.data.created_count ?? 0} added, ${res.data.updated_count ?? 0} updated, ${res.data.removed_count ?? 0} removed. Alerts queued for ${pub.scheduled_dispatch_at_ist || "Super Admin cutoff"}.`
              : `Saved & Published for ${res.data.target_date}: ${res.data.created_count ?? 0} added, ${res.data.updated_count ?? 0} updated, ${res.data.removed_count ?? 0} removed. Alerts dispatched to ${pub.notified_teachers_count} teacher(s).`,
        });
        if (typeof window !== "undefined") {
          window.dispatchEvent(new Event("pcp:notifications-refresh"));
        }
        setTextSetDrawerOpen(false);
      } else {
        setTextFeedback({
          type: "ok",
          title: `Saved as Editable DRAFT for ${res.data.target_date}: +${res.data.created_count ?? 0} added, ${res.data.updated_count ?? 0} updated, -${res.data.removed_count ?? 0} removed${clashesTotal > 0 ? ` · ${clashesTotal} clash flag(s)` : ""}. Review in Grid & click Publish & Alert when ready.`,
        });
      }
    } catch (err) {
      let details: string[] | undefined;
      if (err instanceof ApiError && err.data && typeof err.data === "object") {
        const errObj = (err.data as { errors?: Record<string, string[]> }).errors;
        if (errObj) {
          details = Object.values(errObj).flat().slice(0, 10);
        }
      }
      setTextFeedback({
        type: "err",
        title: err instanceof Error ? err.message : "Failed to apply schedule text changes.",
        details,
      });
    } finally {
      setApplyingText(false);
    }
  }

  async function handleCloneWeek() {
    setCloning(true);
    setTextFeedback(null);
    setCloneWeekResult(null);
    const { divId, campusId, bld } = currentScopeParams();
    try {
      const res = await apiRequest<{
        success: boolean;
        data: {
          source_week_start: string;
          target_week_start: string;
          scope_label: string;
          created_count: number;
          skipped_count: number;
          removed_count: number;
          room_breaks_copied: number;
          day_results: Array<{
            day: string;
            source_date: string;
            target_date: string;
            status: string;
            reason?: string;
            created_count: number;
            skipped_count: number;
          }>;
        };
      }>("/ocs/clone-week", {
        method: "POST",
        body: JSON.stringify({
          source_week_start: cloneSourceWeekStart,
          target_week_start: cloneTargetWeekStart,
          ocs_division_id: cloneScope === "ALL" ? null : divId,
          campus_id: cloneScope === "ALL" ? null : campusId,
          building_code: cloneScope === "ALL" ? null : bld,
          mode: cloneMode,
          days: cloneWeekDays,
        }),
      });
      setCloneWeekResult({
        created_count: res.data.created_count,
        skipped_count: res.data.skipped_count,
        room_breaks_copied: res.data.room_breaks_copied || 0,
        day_results: res.data.day_results || [],
      });
      if (res.data.target_week_start !== scheduleDate) {
        setScheduleDate(res.data.target_week_start);
      } else {
        await loadMatrix();
      }
      setStatusBanner({
        type: "ok",
        text: `Week cloned (${cloneSourceWeekStart} → ${cloneTargetWeekStart}): ${res.data.created_count} draft slot(s) created${res.data.room_breaks_copied ? ` + ${res.data.room_breaks_copied} room break(s)` : ""}, ${res.data.skipped_count} skipped.`,
      });
      setTextFeedback({
        type: "ok",
        title: `Copied ${res.data.created_count} draft slot(s) (${res.data.scope_label}). Review per-day breakdown below.`,
      });
    } catch (err) {
      let details: string[] | undefined;
      if (err instanceof ApiError && err.data && typeof err.data === "object") {
        const errObj = (err.data as { errors?: Record<string, string[]> }).errors;
        if (errObj) {
          details = Object.values(errObj).flat().slice(0, 8);
        }
      }
      setTextFeedback({
        type: "err",
        title: err instanceof Error ? err.message : "Failed to clone week.",
        details,
      });
    } finally {
      setCloning(false);
    }
  }

  async function handleCloneSet() {
    setCloning(true);
    setTextFeedback(null);
    const { divId, campusId, bld } = currentScopeParams();
    try {
      const res = await apiRequest<{
        success: boolean;
        data: {
          source_date: string;
          target_date: string;
          scope_label: string;
          created_count: number;
          skipped_count: number;
          removed_count: number;
          room_breaks_copied?: number;
          clash_summary?: {
            fac_clash_tasks: number;
            room_clash_tasks: number;
            batch_clash_tasks?: number;
          };
        };
      }>("/ocs/clone-set", {
        method: "POST",
        body: JSON.stringify({
          source_date: cloneSourceDate,
          target_date: cloneTargetDate,
          ocs_division_id: cloneScope === "ALL" ? null : divId,
          campus_id: cloneScope === "ALL" ? null : campusId,
          building_code: cloneScope === "ALL" ? null : bld,
          mode: cloneMode,
        }),
      });

      const clashesTotal =
        (res.data.clash_summary?.fac_clash_tasks || 0) +
        (res.data.clash_summary?.room_clash_tasks || 0) +
        (res.data.clash_summary?.batch_clash_tasks || 0);

      if (res.data.target_date !== scheduleDate) {
        setScheduleDate(res.data.target_date);
      } else {
        await loadMatrix();
      }
      const roomBreaksCopied = res.data.room_breaks_copied || 0;
      setStatusBanner({
        type: "ok",
        text: `Copied ${res.data.created_count} slots${roomBreaksCopied > 0 ? ` + ${roomBreaksCopied} room break(s)` : ""} from ${res.data.source_date} → ${res.data.target_date} (${res.data.scope_label}) as editable DRAFT${clashesTotal > 0 ? ` (${clashesTotal} clashes flagged)` : ""}. Modify slots or use Text Editor, then click Publish & Alert.`,
      });
      setTextSetDrawerOpen(false);
    } catch (err) {
      let details: string[] | undefined;
      if (err instanceof ApiError && err.data && typeof err.data === "object") {
        const errObj = (err.data as { errors?: Record<string, string[]> }).errors;
        if (errObj) {
          details = Object.values(errObj).flat().slice(0, 8);
        }
      }
      setTextFeedback({
        type: "err",
        title: err instanceof Error ? err.message : "Failed to clone schedule set.",
        details,
      });
    } finally {
      setCloning(false);
    }
  }

  if (loading || !user) {
    return <LoadingState label="Loading OCS workspace..." />;
  }

  const normalizedSearch = debouncedGridSearch.trim().toLowerCase();

  return (
    <AppShell
      user={user}
      title="OCS Excel-Matrix Grids"
      subtitle="Room-time timetable canvas synced live with Faculty DPR timelines"
      headerActions={
        <div className="flex flex-wrap items-center sm:justify-end gap-1.5 w-full sm:w-auto">
          <input
            type="date"
            value={scheduleDate}
            onChange={(e) => {
              setScheduleDate(e.target.value);
            }}
            className="px-2 py-1.5 text-xs font-medium border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white text-[#010440] tabular-nums shrink-0"
          />
          {scheduleDate !== todayIst && (
            <button
              type="button"
              onClick={() => {
                setScheduleDate(todayIst);
              }}
              className="px-2 py-1.5 rounded-lg border border-[#3B4FBF]/40 bg-[#EEF2FF] text-[#3B4FBF] text-xs font-bold whitespace-nowrap btn-tactile shrink-0"
            >
              Today
            </button>
          )}
          {Boolean(user.is_super_admin) ? (
            <Link
              href="/settings"
              className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-slate-200 hover:border-[#3B4FBF]/45 bg-[#F6F8FA] text-[#010440] text-xs font-semibold whitespace-nowrap shrink-0 btn-tactile"
              title="Change Daily Auto-Dispatch Cutoff Time in Settings"
            >
              Cutoff: {matrix?.publication_meta?.daily_publish_time || "18:00"} IST
            </Link>
          ) : (
            <span className="inline-flex items-center px-2.5 py-1.5 rounded-lg border border-slate-200 bg-[#F6F8FA] text-[#010440] text-xs font-semibold whitespace-nowrap shrink-0">
              Cutoff: {matrix?.publication_meta?.daily_publish_time || "18:00"} IST
            </span>
          )}
          <button
            type="button"
            onClick={() => void handlePublish("AUTO")}
            disabled={publishing}
            className="inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-lg border-0 bg-[#99A637] hover:bg-[#88942e] text-[#010440] text-xs font-bold whitespace-nowrap shrink-0 btn-tactile disabled:opacity-60"
            title={matrix?.publication_meta?.auto_stage_reason || "Publish wing schedule"}
          >
            <Send className="w-3.5 h-3.5 shrink-0" />
            {publishing
              ? "Publishing..."
              : matrix?.publication_meta?.initial_dispatched
              ? (matrix?.publication_meta?.unpublished_changes_count || 0) > 0
                ? `Publish Edited (${matrix?.publication_meta?.unpublished_changes_count})`
                : "Republish Wing"
              : scheduleDate > todayIst && !matrix?.publication_meta?.cutoff_passed
              ? `Publish (Queue ${matrix?.publication_meta?.daily_publish_time || "18:00"})`
              : (matrix?.publication_meta?.unpublished_changes_count || 0) > 0
              ? `Publish (${matrix?.publication_meta?.unpublished_changes_count})`
              : "Publish & Alert"}
          </button>
          {Boolean(user.is_super_admin) &&
            scheduleDate > todayIst &&
            !matrix?.publication_meta?.cutoff_passed &&
            !matrix?.publication_meta?.initial_dispatched && (
              <button
                type="button"
                onClick={() => void handlePublish("IMMEDIATE")}
                disabled={publishing}
                className="inline-flex items-center justify-center px-2.5 py-1.5 rounded-lg border border-[#010440] bg-white hover:bg-[#010440] hover:text-white text-[#010440] text-xs font-bold whitespace-nowrap shrink-0 btn-tactile disabled:opacity-60"
                title="Send teacher alerts immediately before daily cutoff time"
              >
                Alert Now
              </button>
            )}
        </div>
      }
    >
      {/* Structured Wing / Campus / Block / Floor Selector Toolbar */}
      <div className="no-print card-clean rounded-xl p-3.5 mb-4 space-y-3 bg-white">
        <div className="grid grid-cols-2 md:grid-cols-4 gap-2 sm:gap-2.5 items-end text-xs">
          <label className="space-y-1 min-w-0">
            <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
              {user.wing_restricted_campus_id ? "Assigned Wing" : "Campus / Wing"}
            </span>
            {user.wing_restricted_campus_id ? (
              <div className="w-full px-2.5 py-1.5 text-xs border border-[#3B4FBF]/30 rounded-lg bg-[#3B4FBF]/5 text-[#010440] font-semibold truncate">
                {meta?.campuses?.[0]
                  ? `${meta.campuses[0].code} — ${meta.campuses[0].name}`
                  : user.campus
                  ? `${user.campus.code} — ${user.campus.name}`
                  : "Assigned Wing"}
              </div>
            ) : (
              <select
                value={selectedCampusFilter}
                onChange={(e) => {
                  setSelectedCampusFilter(e.target.value);
                  setSelectedDivId("ALL");
                  setSelectedBuildingCode("ALL");
                  setSelectedFloorLabel("ALL");
                }}
                className="w-full px-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white text-[#010440] font-semibold"
              >
                <option value="ALL">All Campuses ({meta?.campuses.length || 0})</option>
                {(meta?.campuses || []).map((c) => (
                  <option key={c.id} value={String(c.id)}>
                    {c.code} — {c.name}
                  </option>
                ))}
              </select>
            )}
          </label>

          <label className="space-y-1 min-w-0">
            <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
              OCS Division / Sheet
            </span>
            <select
              value={selectedDivId || "ALL"}
              onChange={(e) => {
                setSelectedDivId(e.target.value);
                setSelectedBuildingCode("ALL");
                setSelectedFloorLabel("ALL");
              }}
              className={`w-full px-2.5 py-1.5 text-xs border focus:border-[#3B4FBF] rounded-lg text-[#010440] font-semibold ${
                (selectedDivId === "ALL"
                  ? matrix?.publication_meta?.unpublished_changes_count || 0
                  : matrix?.publication_meta?.unpublished_by_division?.[selectedDivId] || 0) > 0
                  ? "bg-amber-50/90 border-amber-300"
                  : "bg-white border-slate-200"
              }`}
            >
              <option value="ALL">
                All Divisions ({filteredDivisions.length})
                {(matrix?.publication_meta?.unpublished_changes_count || 0) > 0
                  ? ` · ${matrix?.publication_meta?.unpublished_changes_count} edited`
                  : ""}
              </option>
              {filteredDivisions.map((div) => {
                const divEdits =
                  matrix?.publication_meta?.unpublished_by_division?.[String(div.id)] || 0;
                return (
                  <option key={div.id} value={String(div.id)}>
                    {div.name}
                    {divEdits > 0 ? ` · ${divEdits} edited` : ""}
                  </option>
                );
              })}
            </select>
          </label>

          <label className="space-y-1 min-w-0">
            <span className="text-[10px] font-bold uppercase text-[#4B71BF] flex items-center gap-1">
              <Building2 className="w-3 h-3" /> Block
            </span>
            <select
              value={selectedBuildingCode}
              onChange={(e) => {
                setSelectedBuildingCode(e.target.value);
                setSelectedFloorLabel("ALL");
              }}
              className="w-full px-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white text-[#010440] font-semibold"
            >
              <option value="ALL">All Blocks ({matrix?.columns.length || 0})</option>
              {matrixBuildings.map((b) => (
                <option key={b.code} value={b.code}>
                  {b.code} — {b.name}
                </option>
              ))}
            </select>
          </label>

          <label className="space-y-1 min-w-0">
            <span className="text-[10px] font-bold uppercase text-[#4B71BF] flex items-center gap-1">
              <Layers className="w-3 h-3" /> Floor
            </span>
            <select
              value={selectedFloorLabel}
              onChange={(e) => setSelectedFloorLabel(e.target.value)}
              className="w-full px-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white text-[#010440] font-semibold"
            >
              <option value="ALL">All Floors ({matrixFloors.length})</option>
              {matrixFloors.map((fl) => (
                <option key={fl.floor_label} value={fl.floor_label}>
                  {fl.floor_label}
                </option>
              ))}
            </select>
          </label>
        </div>

        {/* Search, View Toggle & Text Set Controls */}
        <div className="flex flex-col lg:flex-row lg:items-center justify-between gap-2.5 pt-2.5 border-t border-slate-200/50">
          <div className="flex flex-wrap items-center gap-2 flex-1">
            <div className="relative flex-1 min-w-[200px] max-w-md">
              <Search className="w-3.5 h-3.5 text-[#4B71BF] absolute left-2.5 top-2" />
              <input
                type="text"
                value={gridSearch}
                onChange={(e) => setGridSearch(e.target.value)}
                placeholder="Highlight faculty, batch, room..."
                className="w-full pl-8 pr-3 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-[#F6F8FA] focus:bg-white focus:outline-none"
              />
            </div>

            <div className="grid grid-cols-3 sm:inline-flex sm:flex-wrap items-center gap-1.5 w-full sm:w-auto">
              <button
                type="button"
                onClick={() => setViewMode("matrix")}
                className={`inline-flex items-center justify-center gap-1 sm:gap-1.5 px-1.5 sm:px-3 py-1.5 rounded-lg text-[11px] sm:text-xs font-semibold border whitespace-nowrap min-w-0 btn-tactile ${
                  viewMode === "matrix"
                    ? "bg-[#010440] !text-white border-[#010440] hover:border-[#3B4FBF]/45"
                    : "bg-white border-slate-200 text-[#010440] hover:border-[#3B4FBF]/45"
                }`}
              >
                <LayoutGrid className="w-3.5 h-3.5 shrink-0 hidden sm:block" />
                <span className="truncate">Compact Matrix</span>
              </button>
              <button
                type="button"
                onClick={() => setViewMode("pdf")}
                className={`inline-flex items-center justify-center gap-1 sm:gap-1.5 px-1.5 sm:px-3 py-1.5 rounded-lg text-[11px] sm:text-xs font-semibold border whitespace-nowrap min-w-0 btn-tactile ${
                  viewMode === "pdf"
                    ? "bg-[#010440] !text-white border-[#010440] hover:border-[#3B4FBF]/45"
                    : "bg-white border-slate-200 text-[#010440] hover:border-[#3B4FBF]/45"
                }`}
              >
                <Table2 className="w-3.5 h-3.5 shrink-0 hidden sm:block" />
                <span className="truncate">PDF Format View</span>
              </button>
              <button
                type="button"
                onClick={() => {
                  if (viewMode === "pdf") setViewMode("matrix");
                  setShowEmptyRooms((v) => !v);
                }}
                className={`inline-flex items-center justify-center gap-1 sm:gap-1.5 px-1.5 sm:px-3 py-1.5 rounded-lg text-[11px] sm:text-xs font-semibold border whitespace-nowrap min-w-0 btn-tactile ${
                  viewMode === "matrix" && showEmptyRooms
                    ? "bg-[#3B4FBF] !text-white border-[#3B4FBF] hover:border-[#3B4FBF]/45"
                    : "bg-white border-slate-200 text-[#010440] hover:border-[#3B4FBF]/45"
                }`}
              >
                <input
                  type="checkbox"
                  readOnly
                  checked={viewMode === "matrix" && showEmptyRooms}
                  tabIndex={-1}
                  className="pointer-events-none w-3 h-3 sm:w-3.5 sm:h-3.5 rounded border-slate-300 accent-[#99A637] shrink-0"
                />
                <span className="truncate">
                  Show Empty Rooms{emptyRoomsCount > 0 ? ` (${emptyRoomsCount})` : ""}
                </span>
              </button>
            </div>
          </div>

          <div className="flex flex-wrap items-center justify-start sm:justify-end gap-1.5 w-full sm:w-auto">
              <Link
                href="/live"
                className="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg border border-[#99A637] bg-[#99A637]/20 hover:bg-[#99A637]/35 text-[#010440] text-xs font-bold whitespace-nowrap shrink-0 btn-tactile"
              >
                <Radio className="w-3.5 h-3.5 text-[#495113]" />
                Live Classes
              </Link>
              <button
                type="button"
                onClick={() => openCreateDrawer()}
                className="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-[#010440] text-xs font-semibold whitespace-nowrap shrink-0 btn-tactile"
              >
                <Plus className="w-3.5 h-3.5 text-[#3B4FBF]" />
                Add Slot
              </button>

              <button
                type="button"
                onClick={() => openSetDrawer("text")}
                className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold whitespace-nowrap shrink-0 btn-tactile"
              >
                <FileText className="w-3.5 h-3.5" />
                Text Editor & Clone
              </button>
          </div>
        </div>
      </div>

      {statusBanner && (
        <div
          role={statusBanner.type === "err" ? "alert" : "status"}
          className={`mb-4 px-4 py-2.5 rounded-xl border text-xs font-medium flex items-center justify-between gap-2 ${
            statusBanner.type === "ok"
              ? "bg-[#99A637]/15 border-[#99A637]/40 text-[#010440]"
              : "bg-rose-50 border-rose-200 text-rose-900"
          }`}
        >
          <div className="flex items-center gap-2">
            <BellRing className="w-4 h-4 shrink-0" />
            <span>{statusBanner.text}</span>
          </div>
          <button
            type="button"
            onClick={() => setStatusBanner(null)}
            className="text-slate-600 hover:text-slate-800"
          >
            <X className="w-3.5 h-3.5" />
          </button>
        </div>
      )}

      {matrix?.calendar_day && (
        <div
          className={`no-print mb-3 px-4 py-2 rounded-lg border text-xs flex flex-wrap items-center justify-between gap-2 ${
            matrix.calendar_day.day_type === "HOLIDAY" || matrix.calendar_day.day_type === "VACATION"
              ? "border-amber-300 bg-amber-50 text-amber-950"
              : matrix.calendar_day.day_type === "EXAM_DAY"
              ? "border-[#3B4FBF]/40 bg-[#EEF1FA] text-[#010440]"
              : matrix.calendar_day.day_type === "WORKING_OVERRIDE"
              ? "border-[#99A637]/60 bg-[#F3F5E4] text-[#3F4A0E]"
              : "border-purple-300 bg-purple-50 text-purple-900"
          }`}
        >
          <div className="font-medium">
            <strong>
              {matrix.calendar_day.day_type}
              {matrix.calendar_day.blocks_schedule ? " (Schedule Locked)" : ""}:
            </strong>{" "}
            {matrix.calendar_day.title} ({matrix.calendar_day.campus_code})
            {matrix.calendar_day.is_half_day ? " · Half Day (0.5d)" : ""}
            {matrix.calendar_day.preserved_ocs_slots > 0
              ? ` · ${matrix.calendar_day.preserved_ocs_slots} existing slot(s) safely preserved untouched.`
              : ""}
          </div>
          <Link href="/calendar" className="text-[11px] font-semibold text-[#3B4FBF] hover:underline whitespace-nowrap">
            Manage Academic Calendar →
          </Link>
        </div>
      )}

      {(matrix?.leave_alerts?.covering_campus_ids?.length || 0) > 0 && (
        <div className="no-print mb-3 px-4 py-2 rounded-lg border border-[#3B4FBF]/30 bg-[#3B4FBF]/10 text-[#010440] text-xs flex flex-wrap items-center justify-between gap-2">
          <div className="flex items-center gap-2 font-medium">
            <UserCheck className="w-4 h-4 text-[#3B4FBF] shrink-0" />
            <span>
              <strong>Temporary Wing Delegation Active:</strong> You are covering{" "}
              {(matrix?.leave_alerts?.covering_campus_ids || [])
                .map((cid) => meta?.campuses.find((c) => c.id === cid)?.code || `Wing #${cid}`)
                .join(", ")}{" "}
              for {scheduleDate}.
            </span>
          </div>
          <Link href="/governance" className="text-[11px] font-semibold text-[#3B4FBF] hover:underline">
            View Coverage Hub
          </Link>
        </div>
      )}

      {matrix?.leave_alerts &&
        ((matrix.leave_alerts.uncovered_teacher_slots?.length || 0) > 0 ||
          (matrix.leave_alerts.uncovered_floor_leaves?.length || 0) > 0 ||
          (matrix.leave_alerts.uncovered_staff_leaves?.length || 0) > 0) && (
          <div className="no-print mb-4 rounded-lg border border-amber-300 bg-amber-50/90 overflow-hidden text-xs">
            <div className="px-4 py-2.5 bg-amber-100/80 border-b border-amber-200 flex flex-wrap items-center justify-between gap-2">
              <div className="flex flex-wrap items-center gap-2 text-amber-950 font-semibold">
                <AlertTriangle className="w-4 h-4 text-rose-700 shrink-0" />
                <span>
                  On-Leave Coverage Alerts ({scheduleDate}):{" "}
                  {matrix.leave_alerts.uncovered_teacher_slots?.length || 0} Teacher Slot(s) Need Sub
                  {(matrix.leave_alerts.covered_teacher_slots?.length || 0) > 0
                    ? ` · ${matrix.leave_alerts.covered_teacher_slots.length} Covered`
                    : ""}
                  {(matrix.leave_alerts.uncovered_floor_leaves?.length || 0) > 0
                    ? ` · ${matrix.leave_alerts.uncovered_floor_leaves.length} Floor Uncovered`
                    : ""}
                  {(matrix.leave_alerts.uncovered_staff_leaves?.length || 0) > 0
                    ? ` · ${matrix.leave_alerts.uncovered_staff_leaves.length} Staff Uncovered`
                    : ""}
                </span>
              </div>
              <div className="flex items-center gap-2">
                <Link
                  href="/governance"
                  className="px-2.5 py-1 rounded-lg border border-amber-300 bg-white text-[#010440] text-[11px] font-semibold hover:bg-amber-100"
                >
                  Open Leave &amp; Coverage Hub
                </Link>
                <button
                  type="button"
                  onClick={() => setShowLeaveStrip((v) => !v)}
                  className="px-2.5 py-1 rounded-lg border border-amber-300 bg-white text-amber-950 text-[11px] font-semibold"
                >
                  {showLeaveStrip ? "Hide" : "Expand"}
                </button>
              </div>
            </div>
            {showLeaveStrip && (matrix.leave_alerts.uncovered_teacher_slots?.length || 0) > 0 && (
              <div className="divide-y divide-amber-200/70">
                {matrix.leave_alerts.uncovered_teacher_slots.map((uSlot) => {
                  const eligibleSubs = (meta?.faculty || []).filter(
                    (f) =>
                      f.id !== uSlot.faculty_id &&
                      (f.visibility_mode === "GLOBAL" ||
                        !f.visible_campus_ids ||
                        !uSlot.campus_id ||
                        f.visible_campus_ids.includes(uSlot.campus_id))
                  );
                  const rowConflict =
                    leaveSubConflict && leaveSubConflict.slotId === uSlot.slot_id
                      ? leaveSubConflict
                      : null;
                  return (
                    <div
                      key={`ocs-uncov-${uSlot.slot_id}`}
                      className="px-4 py-2 bg-white/80 space-y-2"
                    >
                      <div className="flex flex-wrap items-center justify-between gap-2">
                        <div className="text-[11px] text-[#010440]">
                          <span className="font-mono font-bold">{uSlot.time_key}</span> ·{" "}
                          <strong className="text-rose-800">
                            {uSlot.faculty_code} ({uSlot.faculty_name})
                          </strong>{" "}
                          on <span className="font-semibold">{uSlot.leave_type}</span> ({uSlot.leave_scope}) ·{" "}
                          {uSlot.campus_code} Room {uSlot.room_no} · {uSlot.batch_display}
                        </div>
                        <div className="flex flex-wrap items-center gap-1.5">
                          <select
                            value={leaveSubMap[uSlot.slot_id] || 0}
                            onChange={(e) => {
                              const nextId = Number(e.target.value);
                              setLeaveSubMap((prev) => ({
                                ...prev,
                                [uSlot.slot_id]: nextId,
                              }));
                              if (leaveSubConflict?.slotId === uSlot.slot_id) {
                                setLeaveSubConflict(null);
                              }
                            }}
                            className="px-2 py-1 border border-slate-200 rounded-lg bg-white text-[11px] min-w-[180px]"
                          >
                            <option value={0}>Select substitute teacher...</option>
                            {eligibleSubs.map((f) => (
                              <option key={f.id} value={f.id}>
                                {f.faculty_code} — {f.name}
                              </option>
                            ))}
                          </select>
                          <button
                            type="button"
                            disabled={leaveSubBusyId === uSlot.slot_id}
                            onClick={() =>
                              void handleQuickAssignSubstitute(uSlot.slot_id, leaveSubMap[uSlot.slot_id] || 0)
                            }
                            className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-[11px] font-semibold disabled:opacity-60"
                          >
                            <UserCheck className="w-3 h-3" />
                            {leaveSubBusyId === uSlot.slot_id ? "Saving..." : "Assign Sub"}
                          </button>
                        </div>
                      </div>
                      {rowConflict && (
                        <SubstituteConflictCard
                          keyPrefix={`ocs-subc-${uSlot.slot_id}`}
                          message={rowConflict.message}
                          clash={rowConflict.clash}
                          canUseOcs={userHasPermission(user, "ocs_scheduler")}
                          canManageDpr={userHasPermission(user, "faculty_dpr")}
                          loadingConflictKey={loadingClashKey}
                          retrying={leaveSubBusyId === uSlot.slot_id}
                          onAdjustConflict={openConflictSlotForAdjust}
                          onRetryAssign={() =>
                            void handleQuickAssignSubstitute(uSlot.slot_id, rowConflict.substituteId)
                          }
                          onDismiss={() => setLeaveSubConflict(null)}
                        />
                      )}
                    </div>
                  );
                })}
              </div>
            )}
          </div>
        )}

      {/* Ultra-Clean Excel Matrix Grid OR Official OCS PDF Format View */}
      {viewMode === "pdf" ? (
        <div className="space-y-4">
          {busy ? (
            <LoadingState label="Rendering Official OCS PDF Layout..." compact />
          ) : (
            <>
              {/* Official PDF Style Top Header Banner */}
              <div className="card-clean rounded-xl overflow-hidden bg-white">
                <div className="bg-[#99A637]/90 px-4 py-2.5 flex flex-wrap items-center justify-between gap-2 text-[#010440]">
                  <div className="flex items-center gap-2.5">
                    <span className="px-2 py-0.5 rounded-lg bg-[#010440] text-white font-mono text-[11px] font-bold">
                      PCP OCS
                    </span>
                    <h2 className="text-sm sm:text-base font-semibold">
                      Offline Class Schedule (OCS)
                    </h2>
                  </div>
                  <div className="flex flex-wrap items-center gap-2 text-xs font-bold">
                    <span className="px-2.5 py-0.5 rounded-lg bg-white border border-slate-200 tabular-nums">
                      Date: {scheduleDate}
                    </span>
                    <span className="px-2.5 py-0.5 rounded-lg bg-white border border-slate-200">
                      {selectedCampusFilter === "ALL"
                        ? "All Campuses"
                        : meta?.campuses.find((c) => String(c.id) === selectedCampusFilter)?.name ||
                          "Campus"}{" "}
                      {selectedDivId === "ALL"
                        ? "· All Divisions"
                        : `· ${matrix?.division?.name || ""}`}
                    </span>
                    <div className="no-print flex flex-wrap items-center gap-1.5 sm:pl-2 sm:border-l sm:border-[#010440]/20">
                      <button
                        type="button"
                        onClick={() =>
                          void downloadOcsMasterPdf({
                            date: scheduleDate,
                            divisionId: selectedDivId,
                            campusId: user.wing_restricted_campus_id
                              ? String(user.wing_restricted_campus_id)
                              : selectedCampusFilter,
                            buildingCode: selectedBuildingCode,
                            floorLabel: selectedFloorLabel,
                          }).catch((err) =>
                            setStatusBanner({
                              type: "err",
                              text:
                                err instanceof Error
                                  ? err.message
                                  : "Failed to download OCS Master PDF.",
                            })
                          )
                        }
                        className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg border border-[#010440]/25 hover:border-[#3B4FBF] bg-white hover:bg-[#F6F8FA] text-[#010440] text-xs font-semibold whitespace-nowrap shrink-0 btn-tactile"
                      >
                        <Download className="w-3.5 h-3.5 text-[#3B4FBF]" />
                        OCS PDF
                      </button>

                      <button
                        type="button"
                        onClick={() =>
                          void downloadOcsMasterExcel({
                            date: scheduleDate,
                            divisionId: selectedDivId,
                            campusId: user.wing_restricted_campus_id
                              ? String(user.wing_restricted_campus_id)
                              : selectedCampusFilter,
                            buildingCode: selectedBuildingCode,
                            floorLabel: selectedFloorLabel,
                          }).catch((err) =>
                            setStatusBanner({
                              type: "err",
                              text:
                                err instanceof Error
                                  ? err.message
                                  : "Failed to download OCS Excel.",
                            })
                          )
                        }
                        className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg border border-[#010440]/25 hover:border-[#495113] bg-white hover:bg-[#F6F8FA] text-[#010440] text-xs font-semibold whitespace-nowrap shrink-0 btn-tactile"
                      >
                        <FileSpreadsheet className="w-3.5 h-3.5 text-[#495113]" />
                        OCS Excel
                      </button>

                      <button
                        type="button"
                        onClick={() => window.print()}
                        className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg border border-[#010440]/25 hover:border-[#3B4FBF] bg-white hover:bg-[#F6F8FA] text-[#010440] text-xs font-semibold whitespace-nowrap shrink-0 btn-tactile"
                      >
                        <Printer className="w-3.5 h-3.5 text-[#3B4FBF]" />
                        Print Sheet
                      </button>
                    </div>
                  </div>
                </div>

                <div className="px-4 py-2 bg-[#F6F8FA] border-b border-slate-200 flex flex-wrap items-center justify-between gap-2 text-[11px] text-slate-700">
                  <span className="inline-flex items-center gap-1.5 font-medium text-[#010440]">
                    <span>Timetable Grid</span>
                    <InfoHint text="Click any cell to edit Faculty, Room, or Time, or click + to assign a slot. Edited / unpublished cells appear in soft amber." />
                  </span>
                  <div className="flex flex-wrap items-center gap-3">
                    {ocsTaskTypeOptions.map((tt) => {
                      const cTok = resolveTaskColorTokens(tt.code, tt.color);
                      return (
                        <span key={tt.code} className="inline-flex items-center gap-1">
                          <span
                            className="w-2.5 h-2.5 rounded-xs border"
                            style={{
                              backgroundColor: cTok.swatchBg,
                              borderColor: cTok.swatchBorder,
                            }}
                          />{" "}
                          {tt.name}
                        </span>
                      );
                    })}
                    <span className="inline-flex items-center gap-1">
                      <span className="w-2.5 h-2.5 rounded-xs bg-amber-100 border border-amber-300" /> Edited / Draft
                    </span>
                    <span className="inline-flex items-center gap-1">
                      <span className="w-2.5 h-2.5 rounded-xs bg-rose-100 border border-rose-400" /> Clash
                    </span>
                  </div>
                </div>
              </div>

              {/* OCS Division Morning & Evening Shift Tables */}
              {(matrix?.pdf_divisions || []).length === 0 ? (
                <div className="card-clean rounded-xl p-10 text-center text-xs text-slate-600 bg-white">
                  No OCS division schedule slots found for {scheduleDate}.
                </div>
              ) : (
                (matrix?.pdf_divisions || []).map((divBlock, divIdx) => (
                  <div
                    key={`${divBlock.division_id}-${divBlock.division_code}-${divIdx}`}
                    className={`card-clean rounded-xl overflow-hidden ${
                      divBlock.changed_slots_count > 0
                        ? "bg-amber-50/35 border-amber-300"
                        : "bg-white"
                    }`}
                  >
                    <div className="px-4 py-2 border-b flex flex-wrap items-center justify-between gap-2 bg-[#F6F8FA] text-[#010440] border-slate-200">
                      <div className="flex flex-wrap items-center gap-2">
                        <span className="font-mono text-[11px] font-bold px-2 py-0.5 rounded-lg bg-[#3B4FBF] text-white">
                          {divBlock.division_code}
                        </span>
                        <span className="text-xs sm:text-sm font-bold">{divBlock.division_name}</span>
                        <span className="text-[11px] font-medium text-slate-600">
                          ({divBlock.campus_code} · {divBlock.stream} · {divBlock.slots_count} slots)
                        </span>
                      </div>

                      <div className="flex flex-wrap items-center gap-1.5">
                        {divBlock.lunch_label && (
                          <span className="px-2 py-0.5 rounded-lg bg-amber-100 text-amber-950 border border-amber-300 text-[10px] font-bold tabular-nums">
                            {divBlock.lunch_label}
                          </span>
                        )}
                        {divBlock.changed_slots_count > 0 && (
                          <span className="px-2 py-0.5 rounded-lg bg-amber-200 text-amber-950 text-[10px] font-bold">
                            {divBlock.changed_slots_count} Modified (Pending Publish)
                          </span>
                        )}
                      </div>
                    </div>

                    <div className="p-3 space-y-3">
                      {[
                        { key: "morning", label: "Morning / Pre-Lunch Shift", shift: divBlock.morning },
                        { key: "evening", label: "Second / Post-Lunch Shift", shift: divBlock.evening },
                      ].map(({ key, label, shift }, sIdx) => (
                        <div key={key} className="space-y-1.5">
                          {sIdx === 1 && divBlock.lunch_label && (
                            <div className="px-3 py-1.5 rounded-lg bg-amber-50 border border-amber-300 text-amber-950 text-[11px] font-bold text-center tracking-wide tabular-nums">
                              {divBlock.lunch_label}
                            </div>
                          )}
                          {shift && (
                            <>
                              <div className="flex items-center justify-between text-xs font-semibold text-[#3B4FBF]">
                                <span>
                                  {divBlock.division_name} — {label} ({shift.slots_count} slots)
                                </span>
                                <span className="text-slate-600 font-medium normal-case">
                                  {shift.columns.length} Room Columns
                                </span>
                              </div>

                              <div className="overflow-x-auto ocs-scroll max-h-[65vh] border border-slate-200 rounded-lg">
                                <table className="w-full border-collapse text-[11px] tabular-nums">
                                  <thead className="sticky top-0 z-20">
                                    {/* Row 1: OCS Division + Building + Floor */}
                                    <tr className="bg-[#F6F8FA] text-[#010440]">
                                      <th scope="col" className="sticky left-0 z-20 bg-[#F6F8FA] border-b border-r border-[#CCD3D9]/65 px-2.5 py-2 text-left font-mono text-[10px] font-semibold text-slate-600 w-[105px] min-w-[105px]">
                                        DIV / BLDG
                                      </th>
                                      {shift.columns
                                        .filter(
                                          (c) =>
                                            (selectedBuildingCode === "ALL" ||
                                              c.building_code === selectedBuildingCode) &&
                                            (selectedFloorLabel === "ALL" ||
                                              c.floor_label === selectedFloorLabel)
                                        )
                                        .map((col) => (
                                          <th scope="col"
                                            key={`r1-${col.col_key}`}
                                            className={`border-b border-r border-[#CCD3D9]/60 px-2.5 py-1.5 text-left min-w-[138px] font-semibold ${
                                              col.has_unpublished_changes
                                                ? "bg-amber-50/90 text-amber-950"
                                                : "bg-[#F6F8FA] text-[#010440]"
                                            }`}
                                          >
                                            <div className="flex items-center justify-between gap-1">
                                              <span className="truncate text-slate-700">
                                                {divBlock.division_code} · {col.building_code}
                                              </span>
                                              <span className="text-[10px] px-1.5 py-0.5 rounded-full bg-white text-slate-600 whitespace-nowrap">
                                                {col.floor_label}
                                              </span>
                                            </div>
                                          </th>
                                        ))}
                                    </tr>

                                    {/* Row 2: Room No */}
                                    <tr className="bg-white text-[#010440]">
                                      <th scope="col" className="sticky left-0 z-20 bg-white border-b border-r border-[#CCD3D9]/65 px-2.5 py-1.5 text-left font-mono text-[10px] text-slate-600 font-medium">
                                        Room No.
                                      </th>
                                      {shift.columns
                                        .filter(
                                          (c) =>
                                            (selectedBuildingCode === "ALL" ||
                                              c.building_code === selectedBuildingCode) &&
                                            (selectedFloorLabel === "ALL" ||
                                              c.floor_label === selectedFloorLabel)
                                        )
                                        .map((col) => (
                                          <th scope="col"
                                            key={`r2-${col.col_key}`}
                                            className="border-b border-r border-[#CCD3D9]/60 px-2.5 py-1.5 text-left font-semibold text-[#010440]"
                                          >
                                            <div>{col.room_no}</div>
                                            {col.break_slots && col.break_slots.length > 0 && (
                                              <div
                                                className="mt-0.5 inline-flex items-center px-1.5 py-0.5 rounded bg-amber-100 text-amber-950 font-mono font-normal text-[10px] leading-tight"
                                                title={col.break_slots
                                                  .map((bs) => `${bs.label}: ${bs.window} (${bs.duration_minutes}m)`)
                                                  .join(" · ")}
                                              >
                                                {col.break_slots[0].label.replace(" Break", "")}: {col.break_slots[0].window}
                                                {col.break_slots.length > 1 ? ` +${col.break_slots.length - 1}` : ""}
                                              </div>
                                            )}
                                          </th>
                                        ))}
                                    </tr>

                                    {/* Row 3: Batch */}
                                    <tr className="bg-[#F6F8FA] text-[#010440]">
                                      <th scope="col" className="sticky left-0 z-20 bg-[#F6F8FA] border-b border-r border-slate-200 px-2.5 py-1 text-left font-bold">
                                        Batch
                                      </th>
                                      {shift.columns
                                        .filter(
                                          (c) =>
                                            (selectedBuildingCode === "ALL" ||
                                              c.building_code === selectedBuildingCode) &&
                                            (selectedFloorLabel === "ALL" ||
                                              c.floor_label === selectedFloorLabel)
                                        )
                                        .map((col) => (
                                          <th scope="col"
                                            key={`r3-${col.col_key}`}
                                            className="border-b border-r border-slate-200 px-2.5 py-1 text-left font-semibold text-[#010440] bg-[#F8FAFC]"
                                          >
                                            <div className="cell-2line">{col.batch_display}</div>
                                          </th>
                                        ))}
                                    </tr>

                                    {/* Row 4: Class / Stream */}
                                    <tr className="bg-[#99A637]/15 text-[#010440]">
                                      <th scope="col" className="sticky left-0 z-20 bg-[#99A637]/20 border-b border-r border-slate-200 px-2.5 py-1 text-left font-bold">
                                        Time / Class
                                      </th>
                                      {shift.columns
                                        .filter(
                                          (c) =>
                                            (selectedBuildingCode === "ALL" ||
                                              c.building_code === selectedBuildingCode) &&
                                            (selectedFloorLabel === "ALL" ||
                                              c.floor_label === selectedFloorLabel)
                                        )
                                        .map((col) => (
                                          <th scope="col"
                                            key={`r4-${col.col_key}`}
                                            className="border-b border-r border-slate-200 px-2.5 py-1 text-left font-bold text-[#495113]"
                                          >
                                            {col.short_class_label}
                                          </th>
                                        ))}
                                    </tr>
                                  </thead>

                                  <tbody>
                                    {shift.time_rows.map((timeKey) => (
                                      <tr key={`${key}-${timeKey}`} className="hover:bg-[#F6F8FA]/50">
                                        <td className="sticky left-0 z-10 bg-[#F6F8FA] border-b border-r border-slate-200 px-2.5 py-2 font-mono font-bold text-[#010440] whitespace-nowrap align-top">
                                          {timeKey}
                                        </td>
                                        {shift.columns
                                          .filter(
                                            (c) =>
                                              (selectedBuildingCode === "ALL" ||
                                                c.building_code === selectedBuildingCode) &&
                                              (selectedFloorLabel === "ALL" ||
                                                c.floor_label === selectedFloorLabel)
                                          )
                                          .map((col) => {
                                            const items =
                                              shift.cells[`${timeKey}::${col.col_key}`] || [];
                                            if (items.length === 0) {
                                              return (
                                                <td
                                                  key={`${timeKey}-${col.col_key}`}
                                                  className="border-b border-r border-slate-200 p-1 text-center align-middle"
                                                >
                                                  <button
                                                    type="button"
                                                    onClick={() =>
                                                      openCreateDrawer(
                                                        timeKey,
                                                        col.room_id || undefined,
                                                        col.building_id || undefined,
                                                        divBlock.division_id || undefined,
                                                        col.batch_display && col.batch_display !== "—"
                                                          ? col.batch_display.split(" / ")[0]
                                                          : undefined
                                                      )
                                                    }
                                                    className="no-print w-full py-1.5 rounded text-slate-500 hover:text-[#3B4FBF] hover:bg-[#F6F8FA] inline-flex items-center justify-center"
                                                    title="Add slot in this cell"
                                                  >
                                                    <Plus className="w-3 h-3" />
                                                  </button>
                                                </td>
                                              );
                                            }
                                            return (
                                              <td
                                                key={`${timeKey}-${col.col_key}`}
                                                className="border-b border-r border-slate-200 p-1 align-top"
                                              >
                                                <div className="space-y-1">
                                                  {items.map((cell) => {
                                                    const clash =
                                                      cell.has_fac_clash ||
                                                      cell.has_room_clash ||
                                                      Boolean(cell.has_batch_clash);
                                                    const isRec =
                                                      cell.task_type === "VIDEO_RECORDING";
                                                    const isChanged =
                                                      cell.has_unpublished_changes ||
                                                      cell.status === "DRAFT";
                                                    const needsSub = cell.coverage_status === "NEEDS_SUBSTITUTE";
                                                    const isCoveredLeave = cell.coverage_status === "COVERED";
                                                    const matchQuery =
                                                      !normalizedSearch ||
                                                      [
                                                        cell.faculty_code,
                                                        cell.faculty_name,
                                                        cell.substitute_faculty_code,
                                                        cell.subject,
                                                        cell.batch_display,
                                                      ]
                                                        .filter(Boolean)
                                                        .join(" ")
                                                        .toLowerCase()
                                                        .includes(normalizedSearch);

                                                    const cellColors = resolveTaskColorTokens(
                                                      cell.task_type,
                                                      cell.task_color || taskTypeColorMap.get(cell.task_type)
                                                    );
                                                    const useTypeBg = !clash && !isChanged && !needsSub;

                                                    const fullSlotObj = matrix?.slots.find(
                                                      (s) => s.id === cell.id
                                                    );

                                                    return (
                                                      <div key={cell.id} className="relative group">
                                                        <button
                                                          type="button"
                                                          onClick={() => {
                                                            if (fullSlotObj) openEditDrawer(fullSlotObj);
                                                          }}
                                                          title={
                                                            needsSub
                                                              ? `Teacher on ${cell.leave_type || "Leave"} — Substitute needed`
                                                              : cell.last_change_note || undefined
                                                          }
                                                          style={
                                                            useTypeBg
                                                              ? {
                                                                  backgroundColor: cellColors.cardBg,
                                                                  borderColor: cellColors.cardBorder,
                                                                }
                                                              : undefined
                                                          }
                                                          className={`w-full text-center px-1.5 py-1 rounded-lg border transition-opacity ${
                                                            matchQuery ? "opacity-100" : "opacity-25"
                                                          } ${
                                                            clash || needsSub
                                                              ? "bg-rose-50 border-rose-300 text-rose-950"
                                                              : isChanged
                                                              ? "bg-amber-50/95 border-amber-300 text-[#010440]"
                                                              : "hover:brightness-95 text-[#010440]"
                                                          }`}
                                                        >
                                                          <div className="font-semibold text-[11px] truncate flex items-center justify-center gap-1 pr-3">
                                                            {isChanged && (
                                                              <span
                                                                className="w-2 h-2 rounded-xs border shrink-0"
                                                                style={{
                                                                  backgroundColor: cellColors.swatchBg,
                                                                  borderColor: cellColors.swatchBorder,
                                                                }}
                                                              />
                                                            )}
                                                            <span className="truncate">
                                                              {cell.subject ||
                                                                cell.task_label ||
                                                                taskTypeLabelMap.get(cell.task_type) ||
                                                                (isRec ? "Recording" : "Class")}
                                                            </span>
                                                          </div>
                                                          <div className="flex items-center justify-center gap-1 font-mono font-bold text-[11px] text-[#3B4FBF] truncate">
                                                            <span
                                                              className={`truncate ${
                                                                cell.faculty_on_leave ? "line-through text-rose-700" : ""
                                                              }`}
                                                            >
                                                              {cell.faculty_code || "UNASSIGNED"}
                                                            </span>
                                                            {cell.substitute_faculty_code ? (
                                                              <span className="text-[10px] font-sans font-bold text-[#010440] bg-[#99A637]/25 px-1 rounded shrink-0">
                                                                → {cell.substitute_faculty_code}
                                                              </span>
                                                            ) : needsSub ? (
                                                              <span className="text-[10px] font-sans font-bold text-rose-700 uppercase shrink-0">
                                                                · LEAVE
                                                              </span>
                                                            ) : isChanged ? (
                                                              <span className="text-[10px] font-sans font-bold text-amber-800 uppercase shrink-0">
                                                                · {cell.status === "DRAFT" ? "Draft" : "Edited"}
                                                              </span>
                                                            ) : null}
                                                          </div>
                                                          {(needsSub || isCoveredLeave) && (
                                                            <div
                                                              className={`text-[10px] font-bold uppercase truncate mt-0.5 ${
                                                                needsSub ? "text-rose-700" : "text-emerald-800"
                                                              }`}
                                                            >
                                                              {needsSub
                                                                ? `ON ${cell.leave_type || "LEAVE"} · NEEDS SUB`
                                                                : `COVERED (${cell.leave_type || "LEAVE"})`}
                                                            </div>
                                                          )}
                                                        </button>
                                                        {fullSlotObj &&
                                                          ((!fullSlotObj.has_started &&
                                                            !fullSlotObj.has_historical_records &&
                                                            !isSlotStartedIst(
                                                              fullSlotObj.schedule_date,
                                                              fullSlotObj.start_time
                                                            )) ||
                                                            canAdminManageStarted) && (
                                                          <button
                                                            type="button"
                                                            onClick={(e) => {
                                                              e.stopPropagation();
                                                              setQuickDeleteSlot(fullSlotObj);
                                                              setDeleteConfirmOpen(true);
                                                            }}
                                                            title="Remove slot"
                                                            className="no-print opacity-0 group-hover:opacity-100 focus:opacity-100 transition-opacity absolute top-1 right-1 p-0.5 rounded bg-white/90 hover:bg-rose-50 text-slate-500 hover:text-rose-700 border border-slate-200/80"
                                                          >
                                                            <Trash2 className="w-2.5 h-2.5" />
                                                          </button>
                                                        )}
                                                      </div>
                                                    );
                                                  })}
                                                  <button
                                                    type="button"
                                                    onClick={() =>
                                                      openCreateDrawer(
                                                        timeKey,
                                                        col.room_id || undefined,
                                                        col.building_id || undefined,
                                                        divBlock.division_id || undefined,
                                                        col.batch_display && col.batch_display !== "—"
                                                          ? col.batch_display.split(" / ")[0]
                                                          : undefined
                                                      )
                                                    }
                                                    className="no-print w-full py-0.5 rounded text-[10px] text-slate-500 hover:text-[#3B4FBF] hover:bg-[#F6F8FA] inline-flex items-center justify-center border border-dashed border-transparent hover:border-slate-200"
                                                    title="Add another slot in this time window"
                                                  >
                                                    <Plus className="w-2.5 h-2.5" />
                                                  </button>
                                                </div>
                                              </td>
                                            );
                                          })}
                                      </tr>
                                    ))}
                                  </tbody>
                                </table>
                              </div>
                            </>
                          )}
                        </div>
                      ))}
                    </div>
                  </div>
                ))
              )}

              {/* PDF Buildings View: Floor-by-Floor Status + Floor Incharge Coverage */}
              {(matrix?.buildings_floor_view || []).length > 0 && (
                <div className="card-clean rounded-xl overflow-hidden bg-white">
                  <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] flex flex-wrap items-center justify-between gap-2">
                    <div className="flex items-center gap-2">
                      <Layers className="w-4 h-4 text-[#3B4FBF]" />
                      <h3 className="text-xs sm:text-sm font-bold">
                        Buildings View — Floor-by-Floor Room Status &amp; Floor Incharge Coverage
                      </h3>
                    </div>
                    <span className="text-[11px] text-slate-600">
                      Morning vs Evening Occupancy (Scheduled vs Free Room)
                    </span>
                  </div>

                  <div className="p-3.5 grid grid-cols-1 xl:grid-cols-2 gap-3.5">
                    {(matrix?.buildings_floor_view || [])
                      .filter(
                        (b) =>
                          selectedBuildingCode === "ALL" ||
                          b.building_code === selectedBuildingCode
                      )
                      .map((bld) => (
                        <div
                          key={bld.building_id}
                          className="border border-slate-200 rounded-lg overflow-hidden"
                        >
                          <div className="px-3 py-2 bg-[#F6F8FA] border-b border-slate-200 flex items-center justify-between text-xs font-bold text-[#010440]">
                            <span>
                              {bld.campus_code} · {bld.building_code} — {bld.building_name}
                            </span>
                            <span className="font-mono text-[10px] text-[#4B71BF]">
                              {bld.floors.length} floors
                            </span>
                          </div>

                          <div className="divide-y divide-slate-200">
                            {bld.floors
                              .filter(
                                (fl) =>
                                  selectedFloorLabel === "ALL" ||
                                  fl.floor_label === selectedFloorLabel
                              )
                              .map((fl) => (
                              <div key={fl.floor_label} className="p-2.5 space-y-2 text-xs">
                                <div className="flex flex-wrap items-center justify-between gap-1.5">
                                  <span className="font-bold text-[#010440] text-[11px]">
                                    {fl.floor_label}
                                  </span>
                                  <div className="flex flex-wrap items-center gap-1">
                                    {fl.floor_incharges.length === 0 ? (
                                      <span className="text-[10px] px-1.5 py-0.5 rounded bg-amber-50 border border-amber-200 text-amber-900 font-medium">
                                        No Floor Incharge assigned
                                      </span>
                                    ) : (
                                      fl.floor_incharges.map((fi) => (
                                        <span
                                          key={fi.id}
                                          className="inline-flex items-center gap-1 text-[10px] px-1.5 py-0.5 rounded bg-[#99A637]/15 border border-[#99A637]/40 text-[#010440] font-semibold"
                                        >
                                          <UserCheck className="w-3 h-3 text-[#495113]" />
                                          {fi.name} ({fi.scope_type})
                                        </span>
                                      ))
                                    )}
                                  </div>
                                </div>

                                <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 gap-1.5">
                                  {fl.rooms.map((rm) => (
                                    <div
                                      key={rm.room_id}
                                      className="p-1.5 rounded-lg border border-slate-200 bg-white space-y-1 text-[10px]"
                                    >
                                      <div className="font-mono font-bold text-[#010440] truncate">
                                        {rm.room_no}
                                      </div>
                                      <div className="flex items-center justify-between gap-1">
                                        <span className="text-slate-500">AM:</span>
                                        <span
                                          className={`px-1 rounded font-semibold ${
                                            rm.morning_status === "FREE"
                                              ? "bg-slate-100 text-slate-600"
                                              : rm.morning_status === "RECORDING"
                                              ? "bg-[#99A637]/20 text-[#495113]"
                                              : "bg-[#3B4FBF]/15 text-[#3B4FBF]"
                                          }`}
                                        >
                                          {rm.morning_status === "FREE"
                                            ? "FREE"
                                            : rm.morning_faculty || rm.morning_status}
                                        </span>
                                      </div>
                                      <div className="flex items-center justify-between gap-1">
                                        <span className="text-slate-500">PM:</span>
                                        <span
                                          className={`px-1 rounded font-semibold ${
                                            rm.evening_status === "FREE"
                                              ? "bg-slate-100 text-slate-600"
                                              : rm.evening_status === "RECORDING"
                                              ? "bg-[#99A637]/20 text-[#495113]"
                                              : "bg-[#3B4FBF]/15 text-[#3B4FBF]"
                                          }`}
                                        >
                                          {rm.evening_status === "FREE"
                                            ? "FREE"
                                            : rm.evening_faculty || rm.evening_status}
                                        </span>
                                      </div>
                                    </div>
                                  ))}
                                </div>
                              </div>
                            ))}
                          </div>
                        </div>
                      ))}
                  </div>
                </div>
              )}

              {/* Self Study Duty (SSM), Doubt Clearing, & Auxiliary Classes Section */}
              {(matrix?.auxiliary_and_ssm_duties || []).length > 0 && (
                <div className="card-clean rounded-xl overflow-hidden bg-white">
                  <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] flex items-center justify-between text-xs">
                    <span className="font-bold">
                      Self Study Duty (SSM), Doubt Clearing &amp; Auxiliary / Extra Duties
                    </span>
                    <span className="font-mono text-[11px] text-slate-600">
                      {(matrix?.auxiliary_and_ssm_duties || []).length} entries
                    </span>
                  </div>
                  <div className="overflow-x-auto ocs-scroll">
                    <table className="w-full min-w-[600px] lg:min-w-0 text-left text-xs tabular-nums">
                      <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[10px] uppercase text-[#010440]">
                        <tr>
                          <th scope="col" className="px-3 py-2 whitespace-nowrap">Time</th>
                          <th scope="col" className="px-3 py-2 whitespace-nowrap">Faculty</th>
                          <th scope="col" className="px-3 py-2 whitespace-nowrap">Type</th>
                          <th scope="col" className="px-3 py-2 whitespace-nowrap">Location &amp; Floor</th>
                          <th scope="col" className="px-3 py-2 whitespace-nowrap">Duty / Batch / Subject</th>
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-slate-200/70">
                        {(matrix?.auxiliary_and_ssm_duties || []).map((d) => (
                          <tr key={d.id} className="hover:bg-[#F6F8FA]/60">
                            <td className="px-3 py-1.5 font-mono font-semibold text-[#3B4FBF] whitespace-nowrap">
                              {d.start_time}–{d.end_time}
                            </td>
                            <td className="px-3 py-1.5">
                              <div className="cell-2line max-w-[230px]">
                                <span className="font-mono font-bold text-[#010440]">
                                  {d.faculty_code}
                                </span>{" "}
                                <span className="text-slate-700">{d.faculty_name}</span>
                              </div>
                            </td>
                            <td className="px-3 py-1.5 whitespace-nowrap">
                              <span
                                className="px-1.5 py-0.5 rounded border text-[#010440] text-[10px] font-semibold whitespace-nowrap"
                                style={{
                                  backgroundColor: resolveTaskColorTokens(
                                    d.task_type,
                                    d.task_color || taskTypeColorMap.get(d.task_type)
                                  ).badgeBg,
                                  borderColor: resolveTaskColorTokens(
                                    d.task_type,
                                    d.task_color || taskTypeColorMap.get(d.task_type)
                                  ).badgeBorder,
                                }}
                              >
                                {d.task_label}
                              </span>
                            </td>
                            <td className="px-3 py-1.5 text-slate-700">
                              <div className="cell-2line max-w-[240px]">
                                {[d.campus_code, d.building_code, d.floor_label, d.room_no]
                                  .filter(Boolean)
                                  .join(" · ")}
                              </div>
                            </td>
                            <td className="px-3 py-1.5 text-[#010440]">
                              <div className="cell-2line max-w-[250px]">
                                {[d.batch_display, d.subject].filter(Boolean).join(" · ") || "—"}
                              </div>
                            </td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                </div>
              )}
            </>
          )}
        </div>
      ) : (
        <div className="card-clean rounded-xl overflow-hidden">
          <div className="px-3.5 sm:px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200/60 flex flex-col gap-2 text-xs">
            <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-1.5">
              <div className="flex flex-wrap items-center gap-x-2 gap-y-1 text-slate-700 tabular-nums">
                <span className="whitespace-nowrap">
                  <strong className="text-[#010440]">{matrix?.slots.length || 0}</strong> slots
                </span>
                <span className="text-slate-500">/</span>
                <span className="whitespace-nowrap">
                  <strong className="text-[#010440]">{visibleColumns.length}</strong> of{" "}
                  {matrix?.columns.length || 0} rooms
                </span>
                <span className="text-slate-500">/</span>
                <span className="whitespace-nowrap">
                  <strong className="text-[#010440]">{matrix?.time_rows.length || 0}</strong> windows
                </span>
              </div>

              {((matrix?.publication_meta?.unpublished_changes_count || 0) > 0 ||
                clashCount > 0) && (
                <div className="flex flex-wrap items-center gap-1.5">
                  {(matrix?.publication_meta?.unpublished_changes_count || 0) > 0 && (
                    <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-md bg-amber-100 text-amber-950 font-bold text-[11px] whitespace-nowrap">
                      {matrix?.publication_meta?.unpublished_changes_count} Edited
                    </span>
                  )}
                  {clashCount > 0 && (
                    <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-md bg-rose-100 text-rose-800 font-bold text-[11px] whitespace-nowrap">
                      <AlertTriangle className="w-3 h-3 shrink-0" />
                      {clashCount} Clash
                    </span>
                  )}
                </div>
              )}
            </div>

            <div className="flex flex-wrap items-center gap-x-3 gap-y-1.5 pt-1.5 border-t border-slate-200/60 text-[11px] text-slate-700">
              {ocsTaskTypeOptions.map((tt) => {
                const cTok = resolveTaskColorTokens(tt.code, tt.color);
                return (
                  <span key={tt.code} className="inline-flex items-center gap-1.5 whitespace-nowrap">
                    <span
                      className="w-2.5 h-2.5 rounded-xs border shrink-0"
                      style={{
                        backgroundColor: cTok.swatchBg,
                        borderColor: cTok.swatchBorder,
                      }}
                    />
                    {tt.name}
                  </span>
                );
              })}
              <span className="inline-flex items-center gap-1.5 whitespace-nowrap">
                <span className="w-2.5 h-2.5 rounded-xs bg-amber-100 border border-amber-300 shrink-0" />
                Edited / Draft
              </span>
              <span className="inline-flex items-center gap-1.5 whitespace-nowrap">
                <span className="w-2.5 h-2.5 rounded-xs bg-rose-100 border border-rose-400 shrink-0" />
                Clash
              </span>
            </div>
          </div>

          <div
            onScroll={() => {
              if (hoverInfoBox) setHoverInfoBox(null);
            }}
            className="overflow-x-auto ocs-scroll max-h-[68vh]"
          >
            {busy ? (
              <LoadingState label="Loading OCS matrix..." compact />
            ) : !matrix || visibleColumns.length === 0 ? (
              <div>
                {(matrix?.lunch_breaks?.length || 0) > 0 && (
                  <div className="divide-y divide-amber-200 border-b border-amber-300 bg-amber-50/95">
                    {(matrix?.lunch_breaks || []).map((lb) => (
                      <div
                        key={`empty-lb-${lb.key}`}
                        className="flex flex-wrap items-center gap-3 px-3.5 py-2 text-xs text-amber-950"
                      >
                        <span className="px-2 py-0.5 rounded-lg bg-amber-100 border border-amber-300 font-mono font-bold tabular-nums whitespace-nowrap">
                          {lb.window}
                        </span>
                        <span className="font-bold tracking-wide">{lb.label}</span>
                        {lb.custom_lunch_overrides && lb.custom_lunch_overrides.length > 0 && (
                          <span className="font-medium text-[11px] text-amber-900">
                            · Custom slot (global skipped):{" "}
                            {lb.custom_lunch_overrides
                              .map((ov) => `${ov.faculty_code || "Faculty"} (${ov.window})`)
                              .join(", ")}
                          </span>
                        )}
                      </div>
                    ))}
                  </div>
                )}
                <div className="p-12 text-center space-y-3">
                  <p className="text-sm font-medium text-slate-700">
                    No populated rooms match the current filter on {scheduleDate}.
                  </p>
                  <div className="flex flex-wrap items-center justify-center gap-3">
                    <button
                      type="button"
                      onClick={() => setShowEmptyRooms(true)}
                      className="text-xs font-semibold text-[#3B4FBF] hover:underline"
                    >
                      {emptyRoomsCount > 0
                        ? `Show ${emptyRoomsCount} empty room(s) to assign new slots`
                        : "Show empty rooms to assign new slots"}
                    </button>
                    <span className="text-slate-500">·</span>
                    <button
                      type="button"
                      onClick={() => openCreateDrawer()}
                      className="inline-flex items-center gap-1 text-xs font-semibold text-[#010440] hover:text-[#3B4FBF]"
                    >
                      <Plus className="w-3.5 h-3.5" />
                      Add First Slot
                    </button>
                  </div>
                </div>
              </div>
            ) : (
              <table className="w-full border-collapse text-xs">
                <thead className="sticky top-0 z-20 bg-[#F6F8FA] text-[#010440]">
                  <tr>
                    <th scope="col" className="sticky left-0 z-30 bg-[#F6F8FA] border-b border-r border-[#CCD3D9]/65 px-3 py-2.5 text-left font-mono text-[11px] font-semibold text-slate-600 w-[112px] min-w-[112px]">
                      <div className="flex items-center justify-between gap-1.5">
                        <span>TIME</span>
                        <button
                          type="button"
                          onMouseEnter={(e) => showHoverInfo(e, "time")}
                          onMouseLeave={() => setHoverInfoBox(null)}
                          onFocus={(e) => showHoverInfo(e, "time")}
                          onBlur={() => setHoverInfoBox(null)}
                          onClick={() => {
                            setHoverInfoBox(null);
                            setTableInfoOpen(true);
                          }}
                          className="w-[18px] h-[18px] rounded-full bg-white border border-[#CCD3D9]/80 hover:border-[#3B4FBF]/50 text-[10px] font-semibold leading-none text-slate-600 hover:text-[#3B4FBF] inline-flex items-center justify-center"
                          aria-label="Inspect schedule overview & legend"
                        >
                          ?
                        </button>
                      </div>
                    </th>
                    {visibleColumns.map((col) => {
                      const count = roomSlotCounts.get(col.room_id) || 0;
                      return (
                        <th scope="col"
                          key={`${col.building_id}-${col.room_id}`}
                          className={`border-b border-r border-[#CCD3D9]/60 px-3 py-2.5 text-left min-w-[172px] ${
                            col.has_unpublished_changes ? "bg-amber-50/85" : "bg-[#F6F8FA]"
                          }`}
                        >
                          <div className="flex items-center justify-between gap-1.5">
                            <span className="text-[10px] text-slate-600 font-medium truncate">
                              {col.building_code}
                              {col.floor_label ? ` · ${col.floor_label}` : ""}
                            </span>
                            <div className="flex items-center gap-1 shrink-0">
                              <button
                                type="button"
                                onMouseEnter={(e) => showHoverInfo(e, "col", col)}
                                onMouseLeave={() => setHoverInfoBox(null)}
                                onFocus={(e) => showHoverInfo(e, "col", col)}
                                onBlur={() => setHoverInfoBox(null)}
                                onClick={(e) => {
                                  e.stopPropagation();
                                  setHoverInfoBox(null);
                                  setInspectingCol(col);
                                }}
                                className="w-4 h-4 rounded-full bg-white border border-[#CCD3D9]/80 hover:border-[#3B4FBF]/50 text-[10px] font-semibold leading-none text-slate-600 hover:text-[#3B4FBF] inline-flex items-center justify-center"
                                aria-label={`Inspect ${col.room_no} details`}
                              >
                                ?
                              </button>
                              <span className="text-[10px] font-mono px-1.5 py-0.5 rounded-full bg-[#3B4FBF]/[0.09] text-[#3B4FBF] font-semibold tabular-nums">
                                {count}
                              </span>
                            </div>
                          </div>
                          <div className="font-semibold text-[#010440] text-xs truncate mt-0.5">
                            {col.room_no}
                          </div>
                          {col.break_slots && col.break_slots.length > 0 && (
                            <div
                              className="mt-0.5 text-[10px] font-mono text-amber-800 truncate"
                              title={col.break_slots
                                .map((b) => `${b.label}: ${b.window}`)
                                .join(" · ")}
                            >
                              {col.break_slots[0].label.replace(" Break", "")}: {col.break_slots[0].window}
                              {col.break_slots.length > 1 ? ` +${col.break_slots.length - 1}` : ""}
                            </div>
                          )}
                        </th>
                      );
                    })}
                  </tr>
                </thead>
                <tbody>
                  {compactTimelineRows.map((rowItem) => {
                    if (rowItem.rowType === "LUNCH_BREAK") {
                      return (
                        <tr key={rowItem.key} className="bg-amber-50/95">
                          <td className="sticky left-0 z-10 bg-amber-100 border-b border-r border-amber-300 px-3 py-2 font-mono font-bold text-amber-950 tabular-nums whitespace-nowrap">
                            {rowItem.lunch.window}
                          </td>
                          <td
                            colSpan={Math.max(1, visibleColumns.length)}
                            className="border-b border-amber-300 px-4 py-2 text-center font-bold text-xs text-amber-950 tracking-wide"
                          >
                            <span>{rowItem.lunch.label}</span>
                            {rowItem.lunch.custom_lunch_overrides &&
                              rowItem.lunch.custom_lunch_overrides.length > 0 && (
                                <span className="ml-2 inline-flex flex-wrap items-center gap-1 font-medium text-[11px] text-amber-900">
                                  · Custom slot (global skipped):{" "}
                                  {rowItem.lunch.custom_lunch_overrides
                                    .map((ov) => `${ov.faculty_code || "Faculty"} (${ov.window})`)
                                    .join(", ")}
                                </span>
                              )}
                          </td>
                        </tr>
                      );
                    }
                    const timeKey = rowItem.timeKey;
                    const isLiveRow = (() => {
                      if (scheduleDate !== todayIst) return false;
                      const parts = timeKey.split("-");
                      if (parts.length !== 2) return false;
                      const toM = (s: string) => {
                        const [hh, mm] = s.trim().split(":").map(Number);
                        return (hh || 0) * 60 + (mm || 0);
                      };
                      const nowParts = new Intl.DateTimeFormat("en-GB", {
                        timeZone: "Asia/Kolkata",
                        hour: "2-digit",
                        minute: "2-digit",
                        hour12: false,
                      })
                        .format(new Date())
                        .split(":")
                        .map(Number);
                      const nowM = (nowParts[0] || 0) * 60 + (nowParts[1] || 0);
                      return nowM >= toM(parts[0]) && nowM < toM(parts[1]);
                    })();
                    return (
                    <tr
                      key={timeKey}
                      className={isLiveRow ? "bg-[#99A637]/10 ring-1 ring-inset ring-[#99A637]/50" : undefined}
                    >
                      <td
                        className={`sticky left-0 z-10 border-b border-r px-3 py-2.5 font-bold text-[#010440] align-top tabular-nums ${
                          isLiveRow
                            ? "bg-[#99A637]/25 border-[#99A637]/70 border-l-4 border-l-[#495113]"
                            : "bg-[#F6F8FA] border-slate-200/70"
                        }`}
                      >
                        <div>{timeKey}</div>
                        {isLiveRow && (
                          <span className="inline-flex items-center gap-1 mt-1 px-1.5 py-0.5 rounded-md bg-[#010440] text-[#99A637] text-[10px] font-bold uppercase tracking-wide">
                            Live Now
                          </span>
                        )}
                      </td>
                      {visibleColumns.map((col) => {
                        const cellSlots = slotLookup.get(`${timeKey}::${col.room_id}`) || [];
                        return (
                          <td
                            key={`${timeKey}-${col.room_id}`}
                            className="border-b border-r border-slate-200/50 p-2 align-top bg-[#F6F8FA]/40"
                          >
                            <div className="space-y-1.5">
                              {cellSlots.map((slot) => {
                                const clash =
                                  slot.has_fac_clash ||
                                  slot.has_room_clash ||
                                  Boolean(slot.has_batch_clash);
                                const isRec = slot.task_type === "VIDEO_RECORDING";
                                const isChanged =
                                  Boolean(slot.has_unpublished_changes) ||
                                  slot.status === "DRAFT";
                                const needsSub = slot.coverage_status === "NEEDS_SUBSTITUTE";
                                const isCoveredLeave = slot.coverage_status === "COVERED";

                                const haystack = [
                                  slot.ocs_division_code,
                                  slot.faculty_code,
                                  slot.faculty_name,
                                  slot.substitute_faculty_code,
                                  slot.substitute_faculty_name,
                                  slot.batch_display,
                                  slot.short_class_label,
                                  slot.subject,
                                  slot.floor_label,
                                ]
                                  .filter(Boolean)
                                  .join(" ")
                                  .toLowerCase();

                                const isMatch =
                                  !normalizedSearch || haystack.includes(normalizedSearch);

                                const slotColors = resolveTaskColorTokens(
                                  slot.task_type,
                                  slot.task_color || taskTypeColorMap.get(slot.task_type)
                                );
                                const useSlotTypeBg = !clash && !isChanged && !needsSub;

                                return (
                                  <div key={slot.id} className="relative group">
                                    <button
                                      type="button"
                                      onClick={() => openEditDrawer(slot)}
                                      title={
                                        needsSub
                                          ? `Teacher on ${slot.leave_type || "Leave"} — Substitute needed`
                                          : slot.last_change_note || undefined
                                      }
                                      style={
                                        useSlotTypeBg
                                          ? {
                                              backgroundColor: slotColors.cardBg,
                                              borderColor: slotColors.cardBorder,
                                            }
                                          : undefined
                                      }
                                      className={`w-full text-left p-2 rounded-lg border btn-tactile transition-[background-color,border-color,opacity,filter] duration-150 ${
                                        isMatch ? "opacity-100" : "opacity-25"
                                      } ${
                                        normalizedSearch && isMatch
                                          ? "border-[#3B4FBF] shadow-none"
                                          : ""
                                      } ${
                                        clash || needsSub
                                          ? "bg-rose-50/90 border-rose-300 hover:border-rose-400 text-rose-950"
                                          : isChanged
                                          ? "bg-amber-50/95 border-amber-300 hover:border-amber-400 text-[#010440]"
                                          : "hover:brightness-95 text-[#010440]"
                                      }`}
                                    >
                                      <div className="flex items-center justify-between gap-1.5 pr-4">
                                        <div className="flex items-center gap-1 min-w-0">
                                          <span
                                            className={`font-mono font-bold text-xs truncate ${
                                              slot.faculty_on_leave
                                                ? "line-through text-rose-700"
                                                : "text-[#010440]"
                                            }`}
                                          >
                                            {slot.faculty_code || "UNASSIGNED"}
                                          </span>
                                          {slot.substitute_faculty_code && (
                                            <span className="font-mono font-bold text-[10px] px-1 rounded bg-[#99A637]/30 text-[#010440] shrink-0">
                                              → {slot.substitute_faculty_code}
                                            </span>
                                          )}
                                        </div>
                                        <span
                                          style={
                                            isChanged
                                              ? {
                                                  backgroundColor: slotColors.badgeBg,
                                                  borderColor: slotColors.badgeBorder,
                                                }
                                              : undefined
                                          }
                                          className={`inline-flex items-center gap-1 text-[10px] px-1.5 py-0.5 rounded font-semibold truncate max-w-[96px] ${
                                            isChanged
                                              ? "border text-[#010440]"
                                              : "bg-white/75 border border-slate-300/60 text-[#010440]"
                                          }`}
                                        >
                                          {isRec && <Video className="w-2.5 h-2.5 text-[#99A637] shrink-0" />}
                                          {slot.subject ||
                                            slot.task_label ||
                                            taskTypeLabelMap.get(slot.task_type) ||
                                            (isRec ? "Recording" : "Class")}
                                        </span>
                                      </div>

                                      <div className="flex items-center justify-between gap-1 mt-1 text-[11px] font-medium text-slate-700">
                                        <span className="truncate">
                                          {slot.batch_display ||
                                            slot.short_class_label ||
                                            slot.task_label ||
                                            taskTypeLabelMap.get(slot.task_type) ||
                                            slot.task_type}
                                        </span>
                                        {needsSub ? (
                                          <span className="inline-flex items-center gap-0.5 text-[10px] font-bold text-rose-700 shrink-0">
                                            <AlertTriangle className="w-2.5 h-2.5" />
                                            LEAVE · SUB
                                          </span>
                                        ) : isCoveredLeave ? (
                                          <span className="font-mono font-bold text-[10px] text-emerald-800 shrink-0">
                                            COVERED
                                          </span>
                                        ) : clash ? (
                                          <span className="inline-flex items-center gap-0.5 text-[10px] font-bold text-rose-700 shrink-0">
                                            <AlertTriangle className="w-2.5 h-2.5" />
                                            CLASH
                                          </span>
                                        ) : isChanged ? (
                                          <span className="font-mono font-bold text-[10px] text-amber-900 shrink-0">
                                            {slot.status === "DRAFT" ? "DRAFT" : "EDITED"}
                                          </span>
                                        ) : null}
                                      </div>
                                    </button>
                                    {((!slot.has_started &&
                                      !slot.has_historical_records &&
                                      !isSlotStartedIst(slot.schedule_date, slot.start_time)) ||
                                      canAdminManageStarted) && (
                                      <button
                                        type="button"
                                        onClick={(e) => {
                                          e.stopPropagation();
                                          setQuickDeleteSlot(slot);
                                          setDeleteConfirmOpen(true);
                                        }}
                                        title="Remove this slot"
                                        className="no-print opacity-0 group-hover:opacity-100 focus:opacity-100 transition-opacity absolute top-1.5 right-1.5 p-0.5 rounded bg-white/90 hover:bg-rose-50 text-slate-500 hover:text-rose-700 border border-slate-200/80"
                                      >
                                        <Trash2 className="w-3 h-3" />
                                      </button>
                                    )}
                                  </div>
                                );
                              })}

                              <button
                                type="button"
                                onClick={() =>
                                  openCreateDrawer(timeKey, col.room_id, col.building_id)
                                }
                                className={`no-print w-full rounded-lg border border-dashed border-slate-200 hover:border-[#3B4FBF]/45 hover:bg-white text-slate-500 hover:text-[#3B4FBF] flex items-center justify-center gap-1 btn-tactile ${
                                  cellSlots.length === 0 ? "h-11" : "py-1 text-[10px] font-semibold"
                                }`}
                                title="Assign class in this cell"
                              >
                                <Plus className={cellSlots.length === 0 ? "w-3.5 h-3.5" : "w-3 h-3"} />
                                {cellSlots.length > 0 && <span>Add</span>}
                              </button>
                            </div>
                          </td>
                        );
                      })}
                    </tr>
                    );
                  })}
                </tbody>
              </table>
            )}
          </div>
        </div>
      )}

      {/* Unified Right Slide-Over Slot Inspector Drawer */}
      {drawerOpen && (
        <SlotFormDrawer
          open={drawerOpen}
          onClose={() => {
            setDrawerOpen(false);
            setEditingDprTask(null);
            setEditingDateOverride(null);
          }}
          meta={meta}
          scheduleDate={editingDateOverride || scheduleDate}
          user={user}
          editingSlot={editingSlot}
          editingDprTask={editingDprTask}
          presetDivisionId={drawerPreset.divisionId}
          presetCampusId={drawerPreset.campusId}
          presetBuildingId={drawerPreset.buildingId}
          presetRoomId={drawerPreset.roomId}
          presetTimeKey={drawerPreset.timeKey}
          presetBatchDisplay={drawerPreset.batchDisplay}
          presetTaskType={drawerPreset.taskType}
          wingTimeSlots={matrix?.wing_time_slots || meta?.wing_time_slots || []}
          roomBreaks={matrix?.room_break_slots || []}
          onRoomBreaksChanged={loadMatrix}
          onSaved={async (msg) => {
            setStatusBanner({
              type: "ok",
              text: `${msg} (If you planned an alternate/future date, switch the grid date or view Upcoming Planned in Faculty DPR.)`,
            });
            await loadMatrix();
          }}
          onRequestDelete={() => {
            setQuickDeleteSlot(null);
            setDeleteConfirmOpen(true);
          }}
        />
      )}

      {/* Right Slide-Over Schedule Set Copy / Text Editor & Publish Drawer */}
      <SideDrawer
        open={textSetDrawerOpen}
        onClose={() => setTextSetDrawerOpen(false)}
        title="Schedule Set — Copy, Text Editor & Publish"
        subtitle={`Source: ${scheduleDate} · ${textEditorScopeLabel} · ${textEditorSlotsCount} slots`}
        widthClass="max-w-2xl"
      >
        <div className="flex flex-col min-h-full bg-white card-clean rounded-xl overflow-hidden">
            {/* Segmented Mode Switcher */}
            <div className="px-4 py-3 bg-[#F6F8FA] border-b border-slate-200/70">
              <div className="grid grid-cols-2 gap-1.5">
                <button
                  type="button"
                  onClick={() => {
                    setSetDrawerTab("text");
                    setTextFeedback(null);
                  }}
                  className={`px-3 py-1.5 rounded-lg text-xs font-semibold transition-colors btn-tactile ${
                    setDrawerTab === "text"
                      ? "bg-[#3B4FBF] !text-white border-0"
                      : "bg-white border border-slate-200 text-[#010440] hover:border-[#3B4FBF]/45"
                  }`}
                >
                  Text Editor (Copy / Edit / Publish)
                </button>
                <button
                  type="button"
                  onClick={() => {
                    setSetDrawerTab("clone");
                    setTextFeedback(null);
                  }}
                  className={`px-3 py-1.5 rounded-lg text-xs font-semibold transition-colors btn-tactile ${
                    setDrawerTab === "clone"
                      ? "bg-[#3B4FBF] !text-white border-0"
                      : "bg-white border border-slate-200 text-[#010440] hover:border-[#3B4FBF]/45"
                  }`}
                >
                  Clone Set to Date (Draft)
                </button>
              </div>
            </div>

            {setDrawerTab === "text" ? (
              <div className="flex-1 flex flex-col min-h-0 p-4 sm:p-5 space-y-3 overflow-y-auto ocs-scroll">
                {/* Export / Clipboard / Download Utility Row */}
                <div className="space-y-2">
                  <div className="grid grid-cols-3 gap-1.5">
                    <button
                      type="button"
                      onClick={() => openSetDrawer("text", scheduleDate)}
                      disabled={setLoadingText}
                      className="inline-flex items-center justify-center gap-1 px-2 py-1.5 rounded-lg border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-[#010440] text-[11px] font-semibold whitespace-nowrap truncate btn-tactile disabled:opacity-60"
                    >
                      <RefreshCw className={`w-3 h-3 text-[#3B4FBF] shrink-0 ${setLoadingText ? "animate-spin" : ""}`} />
                      <span className="truncate">Load</span>
                    </button>
                    <button
                      type="button"
                      onClick={handleCopyDrawerText}
                      disabled={!textEditorValue}
                      className={`inline-flex items-center justify-center gap-1 px-2 py-1.5 rounded-lg border text-[11px] font-semibold whitespace-nowrap truncate btn-tactile disabled:opacity-60 ${
                        copiedDrawer
                          ? "bg-[#99A637]/15 border-[#99A637]/40 text-[#010440]"
                          : "bg-white border-slate-200 hover:border-[#3B4FBF]/45 text-[#010440]"
                      }`}
                    >
                      {copiedDrawer ? (
                        <Check className="w-3 h-3 text-[#495113] shrink-0" />
                      ) : (
                        <Copy className="w-3 h-3 text-[#3B4FBF] shrink-0" />
                      )}
                      <span className="truncate">{copiedDrawer ? "Copied" : "Copy to Clipboard"}</span>
                    </button>
                    <button
                      type="button"
                      onClick={handleDownloadTextFile}
                      disabled={!textEditorValue}
                      className="inline-flex items-center justify-center gap-1 px-2 py-1.5 rounded-lg border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-[#010440] text-[11px] font-semibold whitespace-nowrap truncate btn-tactile disabled:opacity-60"
                    >
                      <Download className="w-3 h-3 text-[#3B4FBF] shrink-0" />
                      <span className="truncate">Save .txt</span>
                    </button>
                  </div>
                </div>

                {/* Target Date & Sync Mode */}
                <div className="grid grid-cols-2 gap-2 text-xs">
                  <label className="space-y-1 min-w-0">
                    <span className="text-[10px] font-bold uppercase text-[#4B71BF] block truncate">
                      Apply To Target Date
                    </span>
                    <input
                      type="date"
                      value={textTargetDate}
                      onChange={(e) => setTextTargetDate(e.target.value)}
                      className="w-full px-2 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white text-[#010440] font-semibold tabular-nums"
                    />
                  </label>

                  <label className="space-y-1 min-w-0">
                    <span className="text-[10px] font-bold uppercase text-[#4B71BF] block truncate">
                      Apply Mode ({textEditorScopeLabel})
                    </span>
                    <select
                      value={textMode}
                      onChange={(e) =>
                        setTextMode(e.target.value as "REPLACE_SCOPE" | "MERGE_LINES")
                      }
                      className="w-full px-2 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white text-[#010440] font-semibold"
                    >
                      <option value="REPLACE_SCOPE">Replace Scope (Exact Text Lines)</option>
                      <option value="MERGE_LINES">Merge / Update Text Lines Only</option>
                    </select>
                  </label>
                </div>

                {/* Monospace Editable Textarea */}
                <div className="flex-1 flex flex-col min-h-[240px]">
                  {setLoadingText ? (
                    <LoadingState label="Generating schedule text set..." compact />
                  ) : (
                    <textarea
                      value={textEditorValue}
                      onChange={(e) => setTextEditorValue(e.target.value)}
                      spellCheck={false}
                      placeholder={
                        "# TIME | DIVISION | BUILDING | ROOM | FACULTY | TASK | BATCH | LABEL | SUBJECT | EXEC_CAMPUS | SLOT_REF\n08:00-09:20 | PARC_NEET | B5 | B5-305 | RSZ | OFFLINE_CLASS | N-Igniters Alpha | 11th NEET | Physics | PARC"
                      }
                      className="w-full flex-1 min-h-[240px] p-3 font-mono text-[11px] leading-relaxed border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-[#F6F8FA]/70 focus:bg-white text-[#010440] whitespace-pre overflow-auto ocs-scroll focus:outline-none"
                    />
                  )}
                  <div className="mt-1.5 inline-flex items-center gap-1 text-[11px] font-semibold text-slate-600">
                    <span>Text Editor Format</span>
                    <InfoHint
                      title="Text Editor Tip"
                      text="Copy to edit in Notepad or VS Code, change faculty, room, time, batch, or subject, paste back here, apply as Draft, then Publish."
                    />
                  </div>
                </div>

                {textFeedback && (
                  <div
                    className={`p-3 rounded-lg border text-xs space-y-1 ${
                      textFeedback.type === "ok"
                        ? "bg-[#99A637]/15 border-[#99A637]/40 text-[#010440]"
                        : textFeedback.type === "info"
                        ? "bg-[#3B4FBF]/10 border-[#3B4FBF]/30 text-[#010440]"
                        : "bg-rose-50 border-rose-200 text-rose-900"
                    }`}
                  >
                    <div className="font-semibold">{textFeedback.title}</div>
                    {textFeedback.details && textFeedback.details.length > 0 && (
                      <ul className="list-disc pl-4 space-y-0.5 text-[11px]">
                        {textFeedback.details.map((msg, idx) => (
                          <li key={idx}>{msg}</li>
                        ))}
                      </ul>
                    )}
                  </div>
                )}

                {/* Sticky Drawer Footer */}
                <div className="pt-3 border-t border-slate-200/70 space-y-2.5">
                  <div className="flex flex-nowrap items-center justify-between gap-2">
                    <button
                      type="button"
                      onClick={() => handleApplyTextSet({ dryRun: true })}
                      disabled={applyingText || !textEditorValue.trim()}
                      className="px-3 py-1.5 rounded-lg border border-slate-200 hover:border-[#3B4FBF]/45 text-xs font-semibold text-[#010440] bg-white whitespace-nowrap btn-tactile disabled:opacity-60"
                    >
                      Validate Text
                    </button>

                    <button
                      type="button"
                      onClick={() => handleApplyTextSet({ dryRun: false, publishAfterSave: false })}
                      disabled={applyingText || !textEditorValue.trim()}
                      className="px-3.5 py-1.5 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold whitespace-nowrap btn-tactile disabled:opacity-60"
                    >
                      {applyingText ? "Applying..." : "Save Changes (Draft)"}
                    </button>
                  </div>

                  {(user.role === "ADMIN_HEAD" || Boolean(user.is_super_admin)) && (
                    <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2 p-2.5 rounded-lg bg-[#F6F8FA] border border-slate-200">
                      <div className="flex-1 text-[11px] text-slate-700 font-medium">
                        {matrix?.publication_meta?.initial_dispatched
                          ? "Initial timetable dispatched — Save & Publish alerts ONLY teachers whose slots changed."
                          : `Follows Super Admin ${matrix?.publication_meta?.daily_publish_time || "18:00"} IST cutoff policy (queues alerts before cutoff).`}
                      </div>

                      <button
                        type="button"
                        onClick={() => handleApplyTextSet({ dryRun: false, publishAfterSave: true })}
                        disabled={applyingText || !textEditorValue.trim()}
                        className="inline-flex items-center justify-center gap-1.5 px-3.5 py-1.5 rounded-lg border-0 bg-[#99A637] hover:bg-[#88942e] text-[#010440] text-xs font-bold whitespace-nowrap btn-tactile disabled:opacity-60"
                      >
                        <Send className="w-3.5 h-3.5" />
                        {matrix?.publication_meta?.initial_dispatched
                          ? "Save & Alert Edited"
                          : "Save & Publish Wing"}
                      </button>
                    </div>
                  )}
                </div>
              </div>
            ) : (
              <div className="flex-1 flex flex-col justify-between p-4 sm:p-5 space-y-4 overflow-y-auto ocs-scroll">
                <div className="space-y-4">
                  <div className="inline-flex rounded-lg border border-slate-200 bg-white overflow-hidden text-xs">
                    <button
                      type="button"
                      onClick={() => {
                        setCloneTargetMode("day");
                        setCloneWeekResult(null);
                        setTextFeedback(null);
                      }}
                      className={`px-3 py-1.5 font-semibold transition-colors ${
                        cloneTargetMode === "day"
                          ? "bg-[#3B4FBF] text-white"
                          : "text-[#010440] hover:bg-[#F6F8FA]"
                      }`}
                    >
                      Single Day
                    </button>
                    <button
                      type="button"
                      onClick={() => {
                        setCloneTargetMode("week");
                        setCloneWeekResult(null);
                        setTextFeedback(null);
                      }}
                      className={`px-3 py-1.5 font-semibold border-l border-slate-200 transition-colors ${
                        cloneTargetMode === "week"
                          ? "bg-[#3B4FBF] text-white"
                          : "text-[#010440] hover:bg-[#F6F8FA]"
                      }`}
                    >
                      Full Week (Previous → Next)
                    </button>
                  </div>

                  {cloneTargetMode === "day" ? (
                    <div className="p-3 rounded-lg bg-[#F6F8FA] border border-slate-200 text-xs text-slate-700">
                      Copy a complete working day&apos;s schedule set to another date as an editable{" "}
                      <strong className="text-[#010440]">DRAFT</strong>. You can adjust any slot in
                      the Matrix Grid or Text Editor before clicking{" "}
                      <strong className="text-[#010440]">Publish &amp; Alert</strong>.
                    </div>
                  ) : (
                    <div className="p-3 rounded-lg bg-[#F6F8FA] border border-slate-200 text-xs text-slate-700">
                      Copy an entire week&apos;s schedule (day by day) into a target week as editable{" "}
                      <strong className="text-[#010440]">DRAFT</strong> slots. Empty source days and locked
                      target holidays are automatically skipped. Planned lecture links are cleared so each
                      week starts fresh.
                    </div>
                  )}

                  {cloneTargetMode === "day" ? (
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 text-xs">
                      <label className="space-y-1">
                        <span className="font-semibold text-[#010440] block">
                          Copy From (Source Date)
                        </span>
                        <input
                          type="date"
                          value={cloneSourceDate}
                          onChange={(e) => setCloneSourceDate(e.target.value)}
                          className="w-full px-2.5 py-2 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white tabular-nums"
                        />
                      </label>

                      <label className="space-y-1">
                        <span className="font-semibold text-[#010440] block">
                          Copy Into (Target Date)
                        </span>
                        <input
                          type="date"
                          value={cloneTargetDate}
                          min={todayIst}
                          onChange={(e) => setCloneTargetDate(e.target.value)}
                          className="w-full px-2.5 py-2 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white tabular-nums"
                        />
                      </label>

                      <label className="space-y-1">
                        <span className="font-semibold text-[#010440] block">Schedule Scope</span>
                        <select
                          value={cloneScope}
                          onChange={(e) => {
                            setCloneScope(e.target.value as "CURRENT" | "ALL");
                            setCloneWeekResult(null);
                          }}
                          className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg bg-white font-medium"
                        >
                          <option value="CURRENT">Current View ({textEditorScopeLabel})</option>
                          {!user.wing_restricted_campus_id && (
                            <option value="ALL">All Divisions (Full Institute)</option>
                          )}
                        </select>
                      </label>

                      <label className="space-y-1">
                        <span className="font-semibold text-[#010440] block">Target Mode</span>
                        <select
                          value={cloneMode}
                          onChange={(e) =>
                            setCloneMode(e.target.value as "REPLACE_SCOPE" | "APPEND_ONLY")
                          }
                          className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg bg-white font-medium"
                        >
                          <option value="REPLACE_SCOPE">Replace Target Draft Scope</option>
                          <option value="APPEND_ONLY">Append Missing Slots Only</option>
                        </select>
                      </label>
                    </div>
                  ) : (
                    <div className="space-y-3 text-xs">
                      <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <label className="space-y-1">
                          <span className="font-semibold text-[#010440] block">
                            Source Start Date
                          </span>
                          <input
                            type="date"
                            value={cloneSourceWeekStart}
                            onChange={(e) => {
                              const v = e.target.value;
                              setCloneSourceWeekStart(v);
                              setCloneWeekResult(null);
                              if (v) setCloneTargetWeekStart(shiftDateYmd(v, 7));
                            }}
                            className="w-full px-2.5 py-2 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white tabular-nums"
                          />
                        </label>

                        <label className="space-y-1">
                          <span className="font-semibold text-[#010440] block">
                            Target Start Date (+7d default)
                          </span>
                          <input
                            type="date"
                            value={cloneTargetWeekStart}
                            onChange={(e) => {
                              setCloneTargetWeekStart(e.target.value);
                              setCloneWeekResult(null);
                            }}
                            className="w-full px-2.5 py-2 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white tabular-nums"
                          />
                        </label>

                        <label className="space-y-1">
                          <span className="font-semibold text-[#010440] block">Days to Copy</span>
                          <select
                            value={cloneWeekDays}
                            onChange={(e) => {
                              setCloneWeekDays(Number(e.target.value) === 7 ? 7 : 6);
                              setCloneWeekResult(null);
                            }}
                            className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg bg-white font-medium"
                          >
                            <option value={6}>6 Consecutive Days</option>
                            <option value={7}>7 Consecutive Days (Full Week)</option>
                          </select>
                        </label>

                        <label className="space-y-1">
                          <span className="font-semibold text-[#010440] block">Schedule Scope</span>
                          <select
                            value={cloneScope}
                            onChange={(e) => setCloneScope(e.target.value as "CURRENT" | "ALL")}
                            className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg bg-white font-medium"
                          >
                            <option value="CURRENT">Current View ({textEditorScopeLabel})</option>
                            <option value="ALL">All 7 Divisions (Full Institute)</option>
                          </select>
                        </label>

                        <label className="space-y-1 sm:col-span-2">
                          <span className="font-semibold text-[#010440] block">Target Mode</span>
                          <select
                            value={cloneMode}
                            onChange={(e) =>
                              setCloneMode(e.target.value as "REPLACE_SCOPE" | "APPEND_ONLY")
                            }
                            className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg bg-white font-medium"
                          >
                            <option value="REPLACE_SCOPE">Replace Target Draft Scope</option>
                            <option value="APPEND_ONLY">Append Missing Slots Only</option>
                          </select>
                        </label>
                      </div>

                      {cloneWeekResult && (
                        <div className="rounded-lg border border-slate-200 overflow-hidden bg-white">
                          <div className="px-3 py-1.5 bg-[#F6F8FA] border-b border-slate-200 font-bold text-[11px] text-[#010440] flex items-center justify-between">
                            <span>Per-Day Summary</span>
                            <span className="font-mono text-[10px] text-slate-700">
                              +{cloneWeekResult.created_count} created · {cloneWeekResult.skipped_count} skipped
                            </span>
                          </div>
                          <div className="divide-y divide-slate-100 text-[11px]">
                            {cloneWeekResult.day_results.map((dr) => (
                              <div
                                key={`${dr.source_date}-${dr.target_date}`}
                                className="px-3 py-1.5 flex items-center justify-between gap-2"
                              >
                                <span className="font-mono text-[#010440]">
                                  <strong>{dr.day}</strong> {dr.source_date} → {dr.target_date}
                                </span>
                                <span
                                  className={`px-1.5 py-0.5 rounded border text-[10px] font-bold ${
                                    dr.status === "CLONED"
                                      ? "bg-[#99A637]/15 border-[#99A637]/60 text-[#495113]"
                                      : dr.status === "SKIPPED_HOLIDAY" || dr.status === "SKIPPED_CONFLICT"
                                        ? "bg-amber-50 border-amber-300 text-amber-900"
                                        : "bg-slate-50 border-slate-200 text-slate-700"
                                  }`}
                                  title={dr.reason || ""}
                                >
                                  {dr.status === "CLONED"
                                    ? `+${dr.created_count}`
                                    : dr.status.replace(/_/g, " ")}
                                </span>
                              </div>
                            ))}
                          </div>
                        </div>
                      )}
                    </div>
                  )}

                  {textFeedback && (
                    <div
                      className={`p-3 rounded-lg border text-xs space-y-1 ${
                        textFeedback.type === "ok"
                          ? "bg-[#99A637]/15 border-[#99A637]/40 text-[#010440]"
                          : "bg-rose-50 border-rose-200 text-rose-900"
                      }`}
                    >
                      <div className="font-semibold">{textFeedback.title}</div>
                      {textFeedback.details && textFeedback.details.length > 0 && (
                        <ul className="list-disc pl-4 space-y-0.5 text-[11px]">
                          {textFeedback.details.map((msg, idx) => (
                            <li key={idx}>{msg}</li>
                          ))}
                        </ul>
                      )}
                    </div>
                  )}
                </div>

                <div className="flex items-center justify-end gap-2 pt-3 border-t border-slate-200/70">
                  <button
                    type="button"
                    onClick={() => setTextSetDrawerOpen(false)}
                    className="px-3.5 py-2 rounded-lg border border-slate-200 hover:border-[#3B4FBF]/45 text-xs font-semibold text-slate-700 hover:bg-[#F6F8FA] btn-tactile"
                  >
                    Cancel
                  </button>
                  {cloneTargetMode === "day" ? (
                    <button
                      type="button"
                      onClick={handleCloneSet}
                      disabled={cloning || !cloneSourceDate || !cloneTargetDate}
                      className="inline-flex items-center gap-1.5 px-4 py-2 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile disabled:opacity-60"
                    >
                      <Copy className="w-3.5 h-3.5" />
                      {cloning ? "Copying Set..." : "Copy Set to Date (Draft)"}
                    </button>
                  ) : (
                    <button
                      type="button"
                      onClick={handleCloneWeek}
                      disabled={cloning || !cloneSourceWeekStart || !cloneTargetWeekStart}
                      className="inline-flex items-center gap-1.5 px-4 py-2 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile disabled:opacity-60"
                    >
                      <Copy className="w-3.5 h-3.5" />
                      {cloning ? "Cloning Week..." : `Clone ${cloneWeekDays}-Day Week (Draft)`}
                    </button>
                  )}
                </div>
              </div>
            )}
        </div>
      </SideDrawer>

      {/* ? Column Details Modal */}
      {inspectingCol && (() => {
        const bldView = matrix?.buildings_floor_view?.find(
          (b) => b.building_id === inspectingCol.building_id
        );
        const flView = bldView?.floors.find(
          (f) => f.floor_label === (inspectingCol.floor_label || "")
        );
        const colSlots = (matrix?.slots || []).filter(
          (s) => s.room_id === inspectingCol.room_id
        );
        const pendingColEdits = colSlots.filter(
          (s) => Boolean(s.has_unpublished_changes) || s.status === "DRAFT"
        ).length;

        return (
          <div
            className="fixed inset-0 z-50 bg-[#010440]/45 flex items-center justify-center p-4"
            onClick={() => setInspectingCol(null)}
          >
            <div
              className="card-clean rounded-xl bg-white max-w-md w-full overflow-hidden text-xs"
              onClick={(e) => e.stopPropagation()}
            >
              <div className="px-4 py-3 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] flex items-center justify-between gap-2">
                <div>
                  <h3 className="text-sm font-bold">
                    {inspectingCol.room_no} — Room Details
                  </h3>
                  <p className="text-[11px] text-slate-600">
                    {inspectingCol.building_code} · {inspectingCol.floor_label || "Unassigned Floor"}
                  </p>
                </div>
                <button
                  type="button"
                  onClick={() => setInspectingCol(null)}
                  className="p-1 rounded-lg border border-slate-200 bg-white hover:border-[#3B4FBF]/45 text-[#010440]"
                >
                  <X className="w-4 h-4" />
                </button>
              </div>

              <div className="p-4 space-y-3">
                <div className="grid grid-cols-2 gap-2.5">
                  <div className="p-2.5 rounded-lg bg-[#F6F8FA] border border-slate-200">
                    <div className="text-[10px] uppercase font-bold text-[#4B71BF]">Campus / Wing</div>
                    <div className="font-bold text-[#010440] mt-0.5">
                      {inspectingCol.campus_code || "—"}
                    </div>
                  </div>
                  <div className="p-2.5 rounded-lg bg-[#F6F8FA] border border-slate-200">
                    <div className="text-[10px] uppercase font-bold text-[#4B71BF]">OCS Division</div>
                    <div className="font-bold text-[#010440] mt-0.5 truncate">
                      {inspectingCol.ocs_division_name || inspectingCol.ocs_division_code || "—"}
                    </div>
                  </div>
                  <div className="p-2.5 rounded-lg bg-[#F6F8FA] border border-slate-200">
                    <div className="text-[10px] uppercase font-bold text-[#4B71BF]">Building &amp; Floor</div>
                    <div className="font-bold text-[#010440] mt-0.5">
                      {inspectingCol.building_name || inspectingCol.building_code} ·{" "}
                      {inspectingCol.floor_label || "—"}
                    </div>
                  </div>
                  <div className="p-2.5 rounded-lg bg-[#F6F8FA] border border-slate-200">
                    <div className="text-[10px] uppercase font-bold text-[#4B71BF]">Room Type</div>
                    <div className="font-bold text-[#010440] mt-0.5">
                      {roomTypeNameByCode.get(inspectingCol.room_type) || inspectingCol.room_type}{" "}
                      <span className="text-[10px] font-mono text-slate-600">
                        ({inspectingCol.room_type})
                      </span>
                    </div>
                  </div>
                  <div className="p-2.5 rounded-lg bg-[#F6F8FA] border border-slate-200">
                    <div className="text-[10px] uppercase font-bold text-[#4B71BF]">Primary Batch</div>
                    <div className="font-bold text-[#010440] mt-0.5 truncate">
                      {inspectingCol.primary_batch || "—"}
                    </div>
                  </div>
                  <div className="p-2.5 rounded-lg bg-[#F6F8FA] border border-slate-200">
                    <div className="text-[10px] uppercase font-bold text-[#4B71BF]">Class Label</div>
                    <div className="font-bold text-[#010440] mt-0.5">
                      {inspectingCol.primary_class || "—"}
                    </div>
                  </div>
                </div>

                <div className="p-2.5 rounded-lg bg-[#F6F8FA] border border-slate-200 space-y-1.5">
                  <div className="text-[10px] uppercase font-bold text-[#4B71BF]">
                    Stationed Floor Incharge(s)
                  </div>
                  {flView && flView.floor_incharges.length > 0 ? (
                    <div className="flex flex-wrap gap-1.5">
                      {flView.floor_incharges.map((fi) => (
                        <span
                          key={fi.id}
                          className="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-[#99A637]/15 border border-[#99A637]/40 text-[#010440] font-semibold"
                        >
                          <UserCheck className="w-3 h-3 text-[#495113]" />
                          {fi.name} ({fi.scope_type})
                        </span>
                      ))}
                    </div>
                  ) : (
                    <div className="text-slate-600">No floor incharge linked yet.</div>
                  )}
                </div>

                <div className="p-2.5 rounded-lg bg-amber-50/60 border border-amber-200 space-y-1.5">
                  <div className="flex items-center justify-between gap-2">
                    <span className="text-[10px] uppercase font-bold text-amber-900">
                      Room Break Slots
                    </span>
                    <button
                      type="button"
                      onClick={() => {
                        const rid = inspectingCol.room_id;
                        const bid = inspectingCol.building_id;
                        const divId = inspectingCol.ocs_division_id || undefined;
                        setInspectingCol(null);
                        openCreateDrawer(undefined, rid, bid, divId, undefined, "ROOM_BREAK");
                      }}
                      className="text-[11px] font-semibold text-[#3B4FBF] hover:underline"
                    >
                      Manage via Add Slot
                    </button>
                  </div>
                  {inspectingCol.break_slots && inspectingCol.break_slots.length > 0 ? (
                    <div className="flex flex-wrap gap-1.5">
                      {inspectingCol.break_slots.map((bs) => (
                        <span
                          key={`insp-brk-${bs.id}`}
                          className="px-2 py-0.5 rounded bg-amber-100 border border-amber-300 text-amber-950 font-mono text-[11px]"
                        >
                          {bs.label} · {bs.window} ({bs.duration_minutes}m)
                        </span>
                      ))}
                    </div>
                  ) : (
                    <div className="text-amber-900/75 text-[11px]">
                      No room-specific break slots set (uses wing default lunch window).
                    </div>
                  )}
                </div>

                <div className="flex items-center justify-between pt-2 border-t border-slate-200">
                  <div className="text-slate-700 tabular-nums">
                    <strong className="text-[#010440]">{colSlots.length}</strong> scheduled slots
                    {pendingColEdits > 0 && (
                      <span className="ml-2 font-bold text-amber-800">
                        ({pendingColEdits} pending)
                      </span>
                    )}
                  </div>
                  <div className="flex items-center gap-2">
                    {canManageSetup && (
                      <Link
                        href="/setup"
                        className="px-2.5 py-1.5 rounded-lg border border-slate-200 hover:border-[#3B4FBF]/45 font-semibold text-[#010440]"
                      >
                        Edit Floor/Room
                      </Link>
                    )}
                    <button
                      type="button"
                      onClick={() => {
                        const target = inspectingCol;
                        setInspectingCol(null);
                        openCreateDrawer("08:00-09:20", target.room_id, target.building_id);
                      }}
                      className="inline-flex items-center gap-1 px-3 py-1.5 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] !text-white font-semibold"
                    >
                      <Plus className="w-3.5 h-3.5" />
                      Add Slot
                    </button>
                  </div>
                </div>
              </div>
            </div>
          </div>
        );
      })()}

      {/* ? Table Overview & Legend Modal */}
      {tableInfoOpen && (
        <div
          className="fixed inset-0 z-50 bg-[#010440]/45 flex items-center justify-center p-4"
          onClick={() => setTableInfoOpen(false)}
        >
          <div
            className="card-clean rounded-xl bg-white max-w-md w-full overflow-hidden text-xs"
            onClick={(e) => e.stopPropagation()}
          >
            <div className="px-4 py-3 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] flex items-center justify-between gap-2">
              <div>
                <h3 className="text-sm font-bold">Schedule Table Overview</h3>
                <p className="text-[11px] text-slate-600">
                  OCS Matrix Details for {scheduleDate}
                </p>
              </div>
              <button
                type="button"
                onClick={() => setTableInfoOpen(false)}
                className="p-1 rounded-lg border border-slate-200 bg-white hover:border-[#3B4FBF]/45 text-[#010440]"
              >
                <X className="w-4 h-4" />
              </button>
            </div>

            <div className="p-4 space-y-3">
              <div className="grid grid-cols-2 gap-2.5 tabular-nums">
                <div className="p-2.5 rounded-lg bg-[#F6F8FA] border border-slate-200">
                  <div className="text-[10px] uppercase font-bold text-[#4B71BF]">Total Slots</div>
                  <div className="text-base font-bold text-[#010440]">
                    {matrix?.slots.length || 0}
                  </div>
                </div>
                <div className="p-2.5 rounded-lg bg-[#F6F8FA] border border-slate-200">
                  <div className="text-[10px] uppercase font-bold text-[#4B71BF]">Rooms Shown</div>
                  <div className="text-base font-bold text-[#010440]">
                    {visibleColumns.length} / {matrix?.columns.length || 0}
                  </div>
                </div>
                <div className="p-2.5 rounded-lg bg-[#F6F8FA] border border-slate-200">
                  <div className="text-[10px] uppercase font-bold text-[#4B71BF]">Time Windows</div>
                  <div className="text-base font-bold text-[#010440]">
                    {matrix?.time_rows.length || 0}
                  </div>
                </div>
                <div className="p-2.5 rounded-lg bg-[#F6F8FA] border border-slate-200">
                  <div className="text-[10px] uppercase font-bold text-[#4B71BF]">Clashes / Edits</div>
                  <div className="text-base font-bold text-[#010440]">
                    {clashCount} clash ·{" "}
                    {matrix?.publication_meta?.unpublished_changes_count || 0} draft/edited
                  </div>
                </div>
              </div>

              <div className="p-3 rounded-lg bg-[#F6F8FA] border border-slate-200 space-y-2.5">
                <div className="text-[10px] uppercase font-bold text-[#4B71BF]">
                  Task Type Lite Colors &amp; Status Guide
                </div>
                <div className="grid grid-cols-2 gap-1.5 text-[11px]">
                  {ocsTaskTypeOptions.map((tt) => {
                    const cTok = resolveTaskColorTokens(tt.code, tt.color);
                    return (
                      <span key={tt.code} className="inline-flex items-center gap-1.5">
                        <span
                          className="w-3 h-3 rounded border shrink-0"
                          style={{
                            backgroundColor: cTok.swatchBg,
                            borderColor: cTok.swatchBorder,
                          }}
                        />
                        {tt.name}
                      </span>
                    );
                  })}
                  <span className="inline-flex items-center gap-1.5">
                    <span className="w-3 h-3 rounded bg-amber-100 border border-amber-300" /> Draft / Edited Slot
                  </span>
                  <span className="inline-flex items-center gap-1.5">
                    <span className="w-3 h-3 rounded bg-rose-100 border border-rose-300" /> Conflict / Clash
                  </span>
                </div>
              </div>

              <div className="flex items-center justify-between pt-2 border-t border-slate-200">
                {canManageSetup ? (
                  <Link
                    href="/setup"
                    className="text-xs font-semibold text-[#3B4FBF] hover:underline"
                  >
                    Configure Campuses, Divisions, Rooms &amp; Batches →
                  </Link>
                ) : (
                  <span />
                )}
                <button
                  type="button"
                  onClick={() => setTableInfoOpen(false)}
                  className="px-3 py-1.5 rounded-lg border-0 bg-[#010440] !text-white text-xs font-semibold"
                >
                  Close
                </button>
              </div>
            </div>
          </div>
        </div>
      )}

      {/* Auto-hover General Information Box for ? badges */}
      {hoverInfoBox && (() => {
        if (hoverInfoBox.kind === "time") {
          return (
            <div
              role="tooltip"
              style={{ top: hoverInfoBox.top, left: hoverInfoBox.left }}
              className="pointer-events-none fixed z-50 w-72 rounded-xl popover-surface overflow-hidden text-xs"
            >
              <div className="px-3.5 py-2.5 bg-[#F6F8FA] border-b border-[#CCD3D9]/50 text-[#010440] flex items-center justify-between gap-2">
                <span className="font-bold">General Schedule Info</span>
                <span className="text-[10px] font-mono text-slate-600">{scheduleDate}</span>
              </div>
              <div className="p-2.5 space-y-2 text-[11px]">
                <div className="grid grid-cols-2 gap-1.5 tabular-nums">
                  <div className="px-2 py-1 rounded bg-[#F6F8FA] border border-slate-200">
                    <span className="text-slate-600">Total Slots:</span>{" "}
                    <strong className="text-[#010440]">{matrix?.slots.length || 0}</strong>
                  </div>
                  <div className="px-2 py-1 rounded bg-[#F6F8FA] border border-slate-200">
                    <span className="text-slate-600">Rooms:</span>{" "}
                    <strong className="text-[#010440]">
                      {visibleColumns.length}/{matrix?.columns.length || 0}
                    </strong>
                  </div>
                  <div className="px-2 py-1 rounded bg-[#F6F8FA] border border-slate-200">
                    <span className="text-slate-600">Windows:</span>{" "}
                    <strong className="text-[#010440]">{matrix?.time_rows.length || 0}</strong>
                  </div>
                  <div className="px-2 py-1 rounded bg-[#F6F8FA] border border-slate-200">
                    <span className="text-slate-600">Clashes:</span>{" "}
                    <strong className={clashCount > 0 ? "text-rose-700" : "text-[#010440]"}>
                      {clashCount}
                    </strong>
                  </div>
                </div>
                <div className="text-[10px] text-slate-600 border-t border-slate-100 pt-1.5">
                  Click any cell to edit/assign slot · Draft edits appear amber · Click{" "}
                  <strong>?</strong> for full legend.
                </div>
              </div>
            </div>
          );
        }

        const c = hoverInfoBox.col;
        if (!c) return null;
        const colSlotsCount = roomSlotCounts.get(c.room_id) || 0;
        const bldView = matrix?.buildings_floor_view?.find(
          (b) => b.building_id === c.building_id
        );
        const flView = bldView?.floors.find((f) => f.floor_label === (c.floor_label || ""));

        return (
          <div
            role="tooltip"
            style={{ top: hoverInfoBox.top, left: hoverInfoBox.left }}
            className="pointer-events-none fixed z-50 w-72 rounded-xl popover-surface overflow-hidden text-xs"
          >
            <div className="px-3.5 py-2.5 bg-[#F6F8FA] border-b border-[#CCD3D9]/50 text-[#010440] flex items-center justify-between gap-2">
              <div className="min-w-0">
                <div className="font-bold truncate">{c.room_no} — General Info</div>
                <div className="text-[10px] text-slate-600 truncate">
                  {c.campus_code ? `${c.campus_code} · ` : ""}
                  {c.building_code} · {c.floor_label || "Unassigned Floor"}
                </div>
              </div>
              <span className="px-1.5 py-0.5 rounded bg-[#3B4FBF] text-white font-mono text-[10px] shrink-0">
                {colSlotsCount} slots
              </span>
            </div>
            <div className="p-2.5 space-y-1.5 text-[11px]">
              <div className="grid grid-cols-2 gap-1.5">
                <div className="px-2 py-1 rounded bg-[#F6F8FA] border border-slate-200 truncate">
                  <span className="text-slate-600 block text-[10px] uppercase">Division</span>
                  <strong className="text-[#010440]">
                    {c.ocs_division_name || c.ocs_division_code || "—"}
                  </strong>
                </div>
                <div className="px-2 py-1 rounded bg-[#F6F8FA] border border-slate-200 truncate">
                  <span className="text-slate-600 block text-[10px] uppercase">Room Type</span>
                  <strong className="text-[#010440]">
                    {roomTypeNameByCode.get(c.room_type) || c.room_type}
                  </strong>
                </div>
                <div className="px-2 py-1 rounded bg-[#F6F8FA] border border-slate-200 truncate">
                  <span className="text-slate-600 block text-[10px] uppercase">Primary Batch</span>
                  <strong className="text-[#010440]">{c.primary_batch || "—"}</strong>
                </div>
                <div className="px-2 py-1 rounded bg-[#F6F8FA] border border-slate-200 truncate">
                  <span className="text-slate-600 block text-[10px] uppercase">Class Label</span>
                  <strong className="text-[#010440]">{c.primary_class || "—"}</strong>
                </div>
              </div>
              {flView && flView.floor_incharges.length > 0 && (
                <div className="px-2 py-1 rounded bg-[#99A637]/10 border border-[#99A637]/30 text-[10px] text-[#010440] truncate">
                  <span className="font-bold">Floor Incharge:</span>{" "}
                  {flView.floor_incharges.map((fi) => fi.name).join(", ")}
                </div>
              )}
              <div className="text-[10px] text-slate-600 border-t border-slate-100 pt-1">
                Click <strong>?</strong> for full room modal details.
              </div>
            </div>
          </div>
        );
      })()}

      {(() => {
        const delTarget = quickDeleteSlot || editingSlot;
        const delStarted = Boolean(
          delTarget && (delTarget.has_started || isSlotStartedIst(delTarget.schedule_date, delTarget.start_time))
        );
        return (
          <ConfirmActionModal
            open={deleteConfirmOpen}
            title={
              delTarget
                ? delStarted
                  ? `Cancel Started Slot #${delTarget.id}?`
                  : `Delete OCS Slot #${delTarget.id}?`
                : "Delete OCS Slot?"
            }
            description={
              delStarted
                ? "This class has already started. Enter a reason to cancel it (record stays archived safely for audit and Floor/Teacher are notified)."
                : "Confirm removal of this timetable slot from the OCS matrix and linked Faculty DPR for this date."
            }
            details={
              delTarget
                ? `${delTarget.start_time}–${delTarget.end_time} · ${delTarget.batch_display || delTarget.task_type} · ${delTarget.room_no || "Unassigned Room"}`
                : undefined
            }
            safetyNote={
              delStarted
                ? "Historical Floor/EOD records stay safely preserved; slot status switches to Cancelled."
                : "If this slot was already published, the assigned teacher receives a direct slot-removal alert."
            }
            reasonLabel={delStarted ? "Cancellation Reason (Required)" : undefined}
            reasonPlaceholder={delStarted ? "e.g., Faculty emergency, merged with next batch..." : undefined}
            reasonMinLength={delStarted ? 5 : 0}
            confirmLabel={delStarted ? "Cancel Started Slot" : "Confirm Delete Slot"}
            tone="danger"
            busy={saving}
            onCancel={() => {
              setDeleteConfirmOpen(false);
              setQuickDeleteSlot(null);
            }}
            onConfirm={async (_otpProof, reason) => {
              await deleteSlot(delTarget, reason);
              setDeleteConfirmOpen(false);
            }}
          />
        );
      })()}
      <PromptConfirmDialog config={promptDialog} onClose={() => setPromptDialog(null)} />
    </AppShell>
  );
}
