"use client";

import Link from "next/link";
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import {
  AlertTriangle,
  BellRing,
  Building2,
  Check,
  Clock,
  Copy,
  Download,
  ExternalLink,
  FileSpreadsheet,
  FileText,
  Layers,
  LayoutGrid,
  Plus,
  Printer,
  RefreshCw,
  Search,
  Send,
  SlidersHorizontal,
  Table2,
  Trash2,
  UserCheck,
  Video,
  X,
} from "lucide-react";
import { useRouter } from "next/navigation";
import { AppShell } from "@/components/AppShell";
import { ConfirmActionModal } from "@/components/ConfirmActionModal";
import { InfoHint } from "@/components/InfoHint";
import { LoadingState } from "@/components/LoadingState";
import { SideDrawer } from "@/components/SideDrawer";
import {
  ApiError,
  apiRequest,
  downloadOcsMasterExcel,
  downloadOcsMasterPdf,
  IS_STATIC_EXPORT,
  navigateClientHref,
} from "@/lib/api";
import {
  getMsUntilNextIstMidnight,
  getTodayIstYmd,
  shiftDateYmd,
} from "@/lib/dateIst";
import { resolveTaskColorTokens } from "@/lib/taskColors";
import { useAuthGuard, userHasPermission } from "@/lib/useAuthGuard";
import type {
  BootstrapData,
  ClashDetails,
  OcsDivision,
  OcsSlotItem,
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
}

interface PdfShiftCellItem {
  id: number;
  faculty_code: string | null;
  faculty_name: string | null;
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
      morning_status: "CLASS" | "RECORDING" | "SELF_STUDY";
      morning_batch: string | null;
      morning_faculty: string | null;
      evening_status: "CLASS" | "RECORDING" | "SELF_STUDY";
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

interface PublicationMeta {
  recommended_stage: string;
  auto_stage_reason: string;
  is_evening_window: boolean;
  unpublished_changes_count: number;
  unpublished_by_division: Record<string, number>;
  latest_publication: {
    id: number;
    stage: string;
    slots_count: number;
    notified_teachers_count: number;
    published_by_name: string | null;
    published_at: string | null;
  } | null;
}

interface MatrixResponse {
  division: OcsDivision | null;
  schedule_date: string;
  columns: MatrixColumn[];
  time_rows: string[];
  wing_time_slots?: WingTimeSlotItem[];
  slots: OcsSlotItem[];
  publication_meta?: PublicationMeta;
  wing_lunch_policies?: WingLunchPolicyItem[];
  lunch_breaks?: MatrixLunchBreakItem[];
  pdf_divisions?: PdfDivisionData[];
  buildings_floor_view?: BuildingFloorViewData[];
  auxiliary_and_ssm_duties?: AuxiliaryDutyItem[];
}

export default function OcsMatrixPage() {
  const router = useRouter();
  const { user, loading } = useAuthGuard({ permissions: ["ocs_scheduler"] });
  const [meta, setMeta] = useState<BootstrapData | null>(null);
  const [selectedCampusFilter, setSelectedCampusFilter] = useState<string>("ALL");
  const canManageSetup = userHasPermission(user, "user_access_management");
  const divInitializedRef = useRef(false);
  const [selectedDivId, setSelectedDivId] = useState<string>("");
  const [deleteConfirmOpen, setDeleteConfirmOpen] = useState(false);
  const [quickDeleteSlot, setQuickDeleteSlot] = useState<OcsSlotItem | null>(null);
  const [wingCfgOpen, setWingCfgOpen] = useState(false);
  const [wingCfgCampusId, setWingCfgCampusId] = useState<number>(0);
  const [wingCfgLoading, setWingCfgLoading] = useState(false);
  const [wingCfgBusy, setWingCfgBusy] = useState(false);
  const [wingCfgSlots, setWingCfgSlots] = useState<WingTimeSlotItem[]>([]);
  const [wingCfgLunchStart, setWingCfgLunchStart] = useState("13:15");
  const [wingCfgLunchEnd, setWingCfgLunchEnd] = useState("14:00");
  const [wingCfgIsOverride, setWingCfgIsOverride] = useState(false);
  const [newSlotStart, setNewSlotStart] = useState("08:00");
  const [newSlotEnd, setNewSlotEnd] = useState("09:20");
  const [newSlotLabel, setNewSlotLabel] = useState("");
  const [wingCfgMsg, setWingCfgMsg] = useState<{ type: "ok" | "err"; text: string } | null>(null);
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
  const [stageManuallyChosen, setStageManuallyChosen] = useState(false);

  const [statusBanner, setStatusBanner] = useState<{
    type: "ok" | "err";
    text: string;
  } | null>(null);

  useEffect(() => {
    if (!statusBanner || statusBanner.type !== "ok") return;
    const t = setTimeout(() => setStatusBanner(null), 5500);
    return () => clearTimeout(t);
  }, [statusBanner]);

  const [drawerOpen, setDrawerOpen] = useState(false);
  const [editingSlot, setEditingSlot] = useState<OcsSlotItem | null>(null);
  const [formDivisionId, setFormDivisionId] = useState<number>(0);
  const [formBuildingId, setFormBuildingId] = useState<number>(0);
  const [formRoomId, setFormRoomId] = useState<number>(0);
  const [formFacultyId, setFormFacultyId] = useState<string>("");
  const [formBatchId, setFormBatchId] = useState<number>(0);
  const [formBatch, setFormBatch] = useState("");
  const [formShortLabel, setFormShortLabel] = useState("");
  const [formSubject, setFormSubject] = useState("");
  const [formTaskType, setFormTaskType] = useState<TaskType>("OFFLINE_CLASS");
  const [formExecCampusId, setFormExecCampusId] = useState<string>("");
  const [formStartTime, setFormStartTime] = useState("08:00");
  const [formEndTime, setFormEndTime] = useState("09:20");
  const [allowClash, setAllowClash] = useState(false);
  const [clashPreview, setClashPreview] = useState<ClashDetails | null>(null);
  const [slotFormErr, setSlotFormErr] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  const ocsTaskTypeOptions = useMemo(() => {
    const fallback = [
      { code: "OFFLINE_CLASS", name: "Class", scope: "ALL", color: "#E0E7FF" },
      { code: "VIDEO_RECORDING", name: "Recording", scope: "ALL", color: "#ECF2C8" },
      { code: "SMTP", name: "SMTP", scope: "ALL", color: "#DDF4FF" },
      { code: "AJC", name: "AJC", scope: "ALL", color: "#EFE4FF" },
      { code: "TPF", name: "TPF", scope: "ALL", color: "#DCFCE7" },
    ];
    const active = (meta?.task_types || []).filter(
      (t) => t.is_active !== false && (t.scope === "ALL" || t.scope === "OCS")
    );
    const base = active.length > 0 ? active : fallback;
    if (formTaskType && !base.some((t) => t.code === formTaskType)) {
      const matched = (meta?.task_types || []).find((t) => t.code === formTaskType);
      return [
        ...base,
        {
          code: formTaskType,
          name: matched?.name || formTaskType,
          scope: matched?.scope || "ALL",
          color: matched?.color || null,
        },
      ];
    }
    return base;
  }, [meta?.task_types, formTaskType]);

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

  const [publishStage, setPublishStage] = useState("TARGET_5PM");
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
  const [textPublishStage, setTextPublishStage] = useState("TARGET_5PM");
  const [applyingText, setApplyingText] = useState(false);
  const [copiedQuick, setCopiedQuick] = useState(false);
  const [copiedDrawer, setCopiedDrawer] = useState(false);
  const [textFeedback, setTextFeedback] = useState<{
    type: "ok" | "err" | "info";
    title: string;
    details?: string[];
  } | null>(null);

  const [cloneSourceDate, setCloneSourceDate] = useState(() => getTodayIstYmd());
  const [cloneTargetDate, setCloneTargetDate] = useState(() => shiftDateYmd(getTodayIstYmd(), 1));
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
      setStageManuallyChosen(false);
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
    const pollInterval = setInterval(syncTodayRollover, 60_000);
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
          const firstDiv =
            (res.data.ocs_divisions || []).find((d) => d.is_active !== false) ||
            res.data.ocs_divisions?.[0];
          setSelectedDivId(firstDiv ? String(firstDiv.id) : "ALL");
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
      if (res.data.publication_meta?.recommended_stage && !stageManuallyChosen) {
        setPublishStage(res.data.publication_meta.recommended_stage);
        setTextPublishStage(res.data.publication_meta.recommended_stage);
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
  }, [selectedDivId, selectedCampusFilter, scheduleDate, stageManuallyChosen, viewMode]);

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

  const filteredDivisions = useMemo(() => {
    const all = meta?.ocs_divisions || [];
    if (selectedCampusFilter === "ALL") return all;
    return all.filter((d) => String(d.campus_id) === selectedCampusFilter);
  }, [meta, selectedCampusFilter]);

  const division = matrix?.division || null;
  const activeDrawerDivision = useMemo(() => {
    if (formDivisionId > 0) {
      return meta?.ocs_divisions.find((d) => d.id === formDivisionId) || division || null;
    }
    if (division) return division;
    return filteredDivisions[0] || meta?.ocs_divisions[0] || null;
  }, [formDivisionId, meta, division, filteredDivisions]);

  const currentWingId = useMemo(() => {
    if (user?.wing_restricted_campus_id) return user.wing_restricted_campus_id;
    if (selectedCampusFilter !== "ALL" && Number(selectedCampusFilter) > 0) {
      return Number(selectedCampusFilter);
    }
    if (division?.campus_id) return division.campus_id;
    return meta?.campuses[0]?.id || 0;
  }, [user, selectedCampusFilter, division, meta]);

  const drawerWingTimeSlots = useMemo(() => {
    const cid = activeDrawerDivision?.campus_id;
    if (!cid) return [];
    const fromMatrix = (matrix?.wing_time_slots || []).filter((w) => w.campus_id === cid);
    const fromMeta = (meta?.wing_time_slots || []).filter((w) => w.campus_id === cid);
    return fromMatrix.length > 0 ? fromMatrix : fromMeta;
  }, [activeDrawerDivision, matrix, meta]);

  const divisionCampusRooms = useMemo(() => {
    if (!meta || !activeDrawerDivision) return [];
    return meta.rooms.filter((r) => r.campus_id === activeDrawerDivision.campus_id);
  }, [meta, activeDrawerDivision]);

  const divisionBuildings = useMemo(() => {
    if (!meta || !activeDrawerDivision) return [];
    return meta.buildings.filter((b) => b.campus_id === activeDrawerDivision.campus_id);
  }, [meta, activeDrawerDivision]);

  const divisionBatches = useMemo(() => {
    if (!meta || !activeDrawerDivision) return [];
    return [...(meta.batches || [])]
      .filter((b) => b.campus_id === activeDrawerDivision.campus_id)
      .sort((a, b) => {
        const aExact = a.ocs_division_id === activeDrawerDivision.id ? 0 : 1;
        const bExact = b.ocs_division_id === activeDrawerDivision.id ? 0 : 1;
        if (aExact !== bExact) return aExact - bExact;
        return a.name.localeCompare(b.name);
      });
  }, [meta, activeDrawerDivision]);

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

  const eligibleDrawerFaculty = useMemo(() => {
    const list = meta?.faculty || [];
    const targetCampusId = activeDrawerDivision?.campus_id || null;
    const execCampusId = formExecCampusId ? Number(formExecCampusId) : targetCampusId;
    return list
      .filter((f) => {
        if (String(f.id) === formFacultyId) return true;
        if (f.is_active === false) return false;
        if (f.visibility_mode === "WING_SCOPED") {
          const allowed = f.visible_campus_ids || (f.home_campus_id ? [f.home_campus_id] : []);
          if (targetCampusId && !allowed.includes(targetCampusId)) return false;
          if (execCampusId && execCampusId !== targetCampusId && !allowed.includes(execCampusId)) {
            return false;
          }
        }
        return true;
      })
      .sort((a, b) => {
        const aHome = targetCampusId && a.home_campus_id === targetCampusId ? 0 : 1;
        const bHome = targetCampusId && b.home_campus_id === targetCampusId ? 0 : 1;
        if (aHome !== bHome) return aHome - bHome;
        return a.faculty_code.localeCompare(b.faculty_code);
      });
  }, [meta, activeDrawerDivision, formExecCampusId, formFacultyId]);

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
  }, [matrix]);

  useEffect(() => {
    if (
      !drawerOpen ||
      !activeDrawerDivision ||
      !formStartTime ||
      !formEndTime ||
      formStartTime >= formEndTime
    ) {
      const clearTimer = setTimeout(() => setClashPreview(null), 0);
      return () => clearTimeout(clearTimer);
    }

    const timer = setTimeout(() => {
      apiRequest<{ success: boolean; data: ClashDetails }>("/ocs/slots/check-clash", {
        method: "POST",
        body: JSON.stringify({
          schedule_date: scheduleDate,
          faculty_id: formFacultyId ? Number(formFacultyId) : null,
          campus_id: activeDrawerDivision.campus_id,
          building_id: formBuildingId || null,
          room_id: formRoomId || null,
          batch_id: formBatchId > 0 ? formBatchId : null,
          batch_display: formBatch || null,
          start_time: formStartTime,
          end_time: formEndTime,
          task_type: formTaskType,
          ignore_ocs_slot_id: editingSlot?.id ?? null,
        }),
      })
        .then((res) => {
          setClashPreview(res.data);
          if ((res.data.faculty_clashes?.length || 0) > 0) {
            setAllowClash(false);
          }
        })
        .catch(() => {});
    }, 200);

    return () => clearTimeout(timer);
  }, [
    drawerOpen,
    activeDrawerDivision,
    scheduleDate,
    formFacultyId,
    formBuildingId,
    formRoomId,
    formBatchId,
    formBatch,
    formStartTime,
    formEndTime,
    formTaskType,
    editingSlot,
  ]);

  function openCreateDrawer(
    presetTimeKey?: string,
    presetRoomId?: number,
    presetBuildingId?: number,
    presetDivisionId?: number,
    presetBatchDisplay?: string
  ) {
    const roomObj = presetRoomId ? meta?.rooms.find((r) => r.id === presetRoomId) : undefined;
    const matchedDiv =
      (presetDivisionId ? meta?.ocs_divisions.find((d) => d.id === presetDivisionId) : undefined) ||
      division ||
      (roomObj ? meta?.ocs_divisions.find((d) => d.campus_id === roomObj.campus_id) : undefined) ||
      filteredDivisions[0] ||
      meta?.ocs_divisions[0];
    if (!matchedDiv || !meta) return;

    const divRooms = meta.rooms.filter((r) => r.campus_id === matchedDiv.campus_id);
    const divBuildings = meta.buildings.filter((b) => b.campus_id === matchedDiv.campus_id);
    const defaultRoom = roomObj || divRooms[0];

    setEditingSlot(null);
    setQuickDeleteSlot(null);
    setFormDivisionId(matchedDiv.id);
    setFormBuildingId(presetBuildingId || defaultRoom?.building_id || divBuildings[0]?.id || 0);
    setFormRoomId(presetRoomId || defaultRoom?.id || 0);
    setFormFacultyId("");
    const cleanBatch = presetBatchDisplay?.trim() || "";
    const matchedBatch = cleanBatch
      ? (meta.batches || []).find(
          (b) => b.campus_id === matchedDiv.campus_id && b.name.toLowerCase() === cleanBatch.toLowerCase()
        )
      : undefined;
    setFormBatchId(matchedBatch?.id || 0);
    setFormBatch(matchedBatch?.name || cleanBatch);
    setFormShortLabel(matchedBatch?.short_class_label || (matchedDiv.stream === "JEE" ? "11th JEE" : "11th NEET"));
    setFormSubject("");
    setFormTaskType("OFFLINE_CLASS");
    setFormExecCampusId(String(matchedDiv.campus_id));
    if (presetTimeKey && presetTimeKey.includes("-")) {
      const [s, e] = presetTimeKey.split("-");
      setFormStartTime(s);
      setFormEndTime(e);
    } else {
      setFormStartTime("08:00");
      setFormEndTime("09:20");
    }
    setAllowClash(false);
    setClashPreview(null);
    setSlotFormErr(null);
    setDrawerOpen(true);
  }

  function openEditDrawer(slot: OcsSlotItem) {
    setEditingSlot(slot);
    setQuickDeleteSlot(null);
    setFormDivisionId(slot.ocs_division_id || 0);
    setFormBuildingId(slot.building_id);
    setFormRoomId(slot.room_id || 0);
    setFormFacultyId(slot.faculty_id ? String(slot.faculty_id) : "");
    setFormBatchId(slot.batch_id || 0);
    setFormBatch(slot.batch_display || "");
    setFormShortLabel(slot.short_class_label || "");
    setFormSubject(slot.subject || "");
    setFormTaskType(slot.task_type);
    setFormExecCampusId(String(slot.execution_campus_id || slot.campus_id));
    setFormStartTime(slot.start_time);
    setFormEndTime(slot.end_time);
    setAllowClash(false);
    setClashPreview(null);
    setSlotFormErr(null);
    setDrawerOpen(true);
  }

  async function saveSlot(e: React.FormEvent) {
    e.preventDefault();
    if (!activeDrawerDivision || saving) return;
    if (formEndTime <= formStartTime) {
      setSlotFormErr("End time must be strictly after Start time.");
      return;
    }
    setSaving(true);
    setSlotFormErr(null);
    setStatusBanner(null);

    const payload = {
      ocs_division_id: activeDrawerDivision.id,
      schedule_date: scheduleDate,
      campus_id: activeDrawerDivision.campus_id,
      building_id: formBuildingId,
      room_id: formRoomId || null,
      batch_id: formBatchId > 0 ? formBatchId : null,
      batch_display: formBatch || null,
      short_class_label: formShortLabel || null,
      faculty_id: formFacultyId ? Number(formFacultyId) : null,
      subject: formSubject || null,
      task_type: formTaskType,
      execution_campus_id: formExecCampusId
        ? Number(formExecCampusId)
        : activeDrawerDivision.campus_id,
      start_time: formStartTime,
      end_time: formEndTime,
      allow_clash: allowClash,
    };

    try {
      if (editingSlot) {
        await apiRequest(`/ocs/slots/${editingSlot.id}`, {
          method: "PUT",
          body: JSON.stringify(payload),
        });
      } else {
        await apiRequest("/ocs/slots", {
          method: "POST",
          body: JSON.stringify(payload),
        });
      }
      setDrawerOpen(false);
      setSlotFormErr(null);
      setStatusBanner({
        type: "ok",
        text: "OCS slot saved and synced to Faculty DPR.",
      });
      if (typeof window !== "undefined") {
        window.dispatchEvent(new Event("pcp:notifications-refresh"));
      }
      await loadMatrix();
    } catch (err) {
      if (err instanceof ApiError && err.status === 409) {
        const clashData = (err.data as { data?: ClashDetails })?.data;
        if (clashData) setClashPreview(clashData);
        if (clashData?.faculty_clashes && clashData.faculty_clashes.length > 0) {
          setAllowClash(false);
          setSlotFormErr(
            "Teacher time overlap blocked: a faculty member cannot be assigned to two overlapping slots at the same time."
          );
        } else {
          setSlotFormErr("Clash detected — inspect conflict details above or tick Override Clash to proceed.");
        }
      } else {
        setSlotFormErr(err instanceof Error ? err.message : "Failed to save OCS slot.");
      }
    } finally {
      setSaving(false);
    }
  }

  async function deleteSlot(explicitSlot?: OcsSlotItem | null) {
    const target = explicitSlot || quickDeleteSlot || editingSlot;
    if (!target || saving) return;
    setSaving(true);
    setSlotFormErr(null);
    try {
      await apiRequest(`/ocs/slots/${target.id}`, { method: "DELETE" });
      if (editingSlot?.id === target.id) {
        setDrawerOpen(false);
      }
      setQuickDeleteSlot(null);
      setStatusBanner({ type: "ok", text: "Slot removed & Faculty DPR updated." });
      if (typeof window !== "undefined") {
        window.dispatchEvent(new Event("pcp:notifications-refresh"));
      }
      await loadMatrix();
    } catch (err) {
      const msg = err instanceof Error ? err.message : "Failed to delete slot.";
      if (quickDeleteSlot) {
        setQuickDeleteSlot(null);
        setStatusBanner({ type: "err", text: msg });
      } else {
        setSlotFormErr(msg);
      }
    } finally {
      setSaving(false);
    }
  }

  async function loadWingConfig(targetCampusId?: number) {
    setWingCfgLoading(true);
    setWingCfgMsg(null);
    try {
      const qs = targetCampusId ? `?campus_id=${targetCampusId}` : "";
      const res = await apiRequest<{
        success: boolean;
        data: {
          campuses: Array<{
            campus_id: number;
            code: string;
            name: string;
            short_name: string;
            effective_lunch_window_start: string;
            effective_lunch_window_end: string;
            is_wing_override: boolean;
            time_slots: WingTimeSlotItem[];
          }>;
        };
      }>(`/ocs/wing-config${qs}`);
      const list = res.data.campuses || [];
      const matched =
        (targetCampusId ? list.find((c) => c.campus_id === targetCampusId) : undefined) || list[0];
      if (!matched) {
        setWingCfgCampusId(0);
        setWingCfgSlots([]);
        return;
      }
      setWingCfgCampusId(matched.campus_id);
      setWingCfgSlots(
        (matched.time_slots || []).map((s) => ({
          ...s,
          time_key: s.time_key || `${s.start_time}-${s.end_time}`,
        }))
      );
      setWingCfgLunchStart(matched.effective_lunch_window_start || "13:15");
      setWingCfgLunchEnd(matched.effective_lunch_window_end || "14:00");
      setWingCfgIsOverride(Boolean(matched.is_wing_override));
    } catch (err) {
      setWingCfgMsg({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to load wing slot & lunch config.",
      });
    } finally {
      setWingCfgLoading(false);
    }
  }

  async function openWingConfigDrawer(explicitCampusId?: number) {
    setWingCfgOpen(true);
    const targetId = explicitCampusId && explicitCampusId > 0 ? explicitCampusId : currentWingId;
    await loadWingConfig(targetId > 0 ? targetId : undefined);
  }

  async function handleAddWingTimeSlot(e: React.FormEvent) {
    e.preventDefault();
    if (!wingCfgCampusId || wingCfgBusy) return;
    if (newSlotEnd <= newSlotStart) {
      setWingCfgMsg({ type: "err", text: "End time must be strictly after Start time." });
      return;
    }
    setWingCfgBusy(true);
    setWingCfgMsg(null);
    try {
      const res = await apiRequest<{ success: boolean; message?: string }>("/ocs/wing-time-slots", {
        method: "POST",
        body: JSON.stringify({
          campus_id: wingCfgCampusId,
          label: newSlotLabel.trim() || null,
          start_time: newSlotStart,
          end_time: newSlotEnd,
        }),
      });
      setNewSlotLabel("");
      setWingCfgMsg({ type: "ok", text: res.message || "Wing time slot added." });
      await loadWingConfig(wingCfgCampusId);
      const boot = await apiRequest<{ success: boolean; data: BootstrapData }>("/meta/bootstrap");
      setMeta(boot.data);
      await loadMatrix();
    } catch (err) {
      setWingCfgMsg({
        type: "err",
        text: err instanceof Error ? err.message : "Could not add wing time slot.",
      });
    } finally {
      setWingCfgBusy(false);
    }
  }

  async function handleDeleteWingTimeSlot(slotId: number) {
    if (wingCfgBusy) return;
    setWingCfgBusy(true);
    setWingCfgMsg(null);
    try {
      const res = await apiRequest<{ success: boolean; message?: string }>(
        `/ocs/wing-time-slots/${slotId}`,
        { method: "DELETE" }
      );
      setWingCfgMsg({ type: "ok", text: res.message || "Wing time slot removed." });
      await loadWingConfig(wingCfgCampusId);
      const boot = await apiRequest<{ success: boolean; data: BootstrapData }>("/meta/bootstrap");
      setMeta(boot.data);
      await loadMatrix();
    } catch (err) {
      setWingCfgMsg({
        type: "err",
        text: err instanceof Error ? err.message : "Could not remove wing time slot.",
      });
    } finally {
      setWingCfgBusy(false);
    }
  }

  async function handleSaveWingLunch(useGlobalDefault = false) {
    if (!wingCfgCampusId || wingCfgBusy) return;
    if (!useGlobalDefault && wingCfgLunchEnd <= wingCfgLunchStart) {
      setWingCfgMsg({ type: "err", text: "Lunch End time must be strictly after Start time." });
      return;
    }
    setWingCfgBusy(true);
    setWingCfgMsg(null);
    try {
      const res = await apiRequest<{ success: boolean; message?: string }>("/ocs/wing-lunch", {
        method: "PUT",
        body: JSON.stringify({
          campus_id: wingCfgCampusId,
          lunch_window_start: useGlobalDefault ? null : wingCfgLunchStart,
          lunch_window_end: useGlobalDefault ? null : wingCfgLunchEnd,
        }),
      });
      setWingCfgMsg({ type: "ok", text: res.message || "Wing lunch break updated." });
      await loadWingConfig(wingCfgCampusId);
      await loadMatrix();
    } catch (err) {
      setWingCfgMsg({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to save wing lunch policy.",
      });
    } finally {
      setWingCfgBusy(false);
    }
  }

  async function handlePublish() {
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
        data: { slots_count: number; tasks_count: number; notified_teachers_count: number };
      }>("/ocs/publish", {
        method: "POST",
        body: JSON.stringify({
          schedule_date: scheduleDate,
          stage: publishStage,
          campus_id: scopedCampusId,
        }),
      });
      setStatusBanner({
        type: "ok",
        text: `Published (${publishStage}): ${res.data.slots_count} OCS slots / ${res.data.tasks_count} DPR tasks. Web Push + WhatsApp queued for ${res.data.notified_teachers_count} teachers.`,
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
    setCloneTargetDate(shiftDateYmd(srcDate, 1));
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

  async function handleQuickCopySet() {
    setStatusBanner(null);
    try {
      const res = await fetchTextSetForScope(scheduleDate);
      const copied = await writeClipboardSafe(res.data.text);
      setTextEditorValue(res.data.text);
      setTextEditorFilename(res.data.filename);
      setTextEditorScopeLabel(res.data.scope_label);
      setTextEditorSlotsCount(res.data.slots_count);
      setTextTargetDate(scheduleDate);

      if (copied) {
        setCopiedQuick(true);
        setTimeout(() => setCopiedQuick(false), 3000);
        setStatusBanner({
          type: "ok",
          text: `Copied ${res.data.slots_count} slots (${res.data.schedule_date} · ${res.data.scope_label}) to clipboard. Paste into any Text Editor or open Text Editor & Clone to modify and publish.`,
        });
      } else {
        setSetDrawerTab("text");
        setTextFeedback({
          type: "info",
          title: "Schedule set text loaded. Select all & copy into your Text Editor.",
        });
        setTextSetDrawerOpen(true);
      }
    } catch (err) {
      setStatusBanner({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to export schedule set text.",
      });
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
    const url = URL.createObjectURL(blob);
    const a = document.createElement("a");
    a.href = url;
    a.download = textEditorFilename || `pcp-ocs-set-${textTargetDate || scheduleDate}.txt`;
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
    URL.revokeObjectURL(url);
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
          publication?: { slots_count: number; notified_teachers_count: number; stage: string };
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
          publish_stage: publishAfterSave ? textPublishStage : null,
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
        setStatusBanner({
          type: "ok",
          text: `Saved & Published (${res.data.publication.stage}) for ${res.data.target_date}: ${res.data.created_count ?? 0} added, ${res.data.updated_count ?? 0} updated, ${res.data.removed_count ?? 0} removed. Alerts sent to ${res.data.publication.notified_teachers_count} teachers.`,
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
      setStatusBanner({
        type: "ok",
        text: `Copied ${res.data.created_count} slots from ${res.data.source_date} → ${res.data.target_date} (${res.data.scope_label}) as editable DRAFT${clashesTotal > 0 ? ` (${clashesTotal} clashes flagged)` : ""}. Modify slots or use Text Editor, then click Publish & Alert.`,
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
        <div className="flex items-center gap-1.5 w-full sm:w-auto">
          <input
            type="date"
            value={scheduleDate}
            onChange={(e) => {
              setScheduleDate(e.target.value);
              setStageManuallyChosen(false);
            }}
            className="flex-1 sm:flex-none sm:w-auto px-2.5 py-1.5 text-xs font-medium border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white text-[#010440] tabular-nums"
          />
          {scheduleDate !== todayIst && (
            <button
              type="button"
              onClick={() => {
                setScheduleDate(todayIst);
                setStageManuallyChosen(false);
              }}
              className="px-2.5 py-1.5 rounded-[4px] border border-[#3B4FBF]/40 bg-[#EEF2FF] text-[#3B4FBF] text-xs font-bold whitespace-nowrap btn-tactile shrink-0"
            >
              Today
            </button>
          )}
          <button
            type="button"
            onClick={() => openCreateDrawer()}
            className="inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold whitespace-nowrap btn-tactile"
          >
            <Plus className="w-3.5 h-3.5" />
            Add Slot
          </button>
        </div>
      }
    >
      {/* Structured Wing / Campus / Block / Floor Selector Toolbar */}
      <div className="no-print card-clean rounded-md p-3.5 mb-4 space-y-3 bg-white">
        <div className="grid grid-cols-2 md:grid-cols-3 xl:grid-cols-12 gap-2 sm:gap-2.5 items-end text-xs">
          <label className="space-y-1 xl:col-span-2 min-w-0">
            <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
              {user.wing_restricted_campus_id ? "Assigned Wing" : "Campus / Wing"}
            </span>
            {user.wing_restricted_campus_id ? (
              <div className="w-full px-2.5 py-1.5 text-xs border border-[#3B4FBF]/30 rounded-[4px] bg-[#3B4FBF]/5 text-[#010440] font-semibold truncate">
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
                className="w-full px-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white text-[#010440] font-semibold"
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

          <label className="space-y-1 xl:col-span-2 min-w-0">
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
              className={`w-full px-2.5 py-1.5 text-xs border focus:border-[#3B4FBF] rounded-[4px] text-[#010440] font-semibold ${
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

          <label className="space-y-1 xl:col-span-2 min-w-0">
            <span className="text-[10px] font-bold uppercase text-[#4B71BF] flex items-center gap-1">
              <Building2 className="w-3 h-3" /> Block
            </span>
            <select
              value={selectedBuildingCode}
              onChange={(e) => {
                setSelectedBuildingCode(e.target.value);
                setSelectedFloorLabel("ALL");
              }}
              className="w-full px-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white text-[#010440] font-semibold"
            >
              <option value="ALL">All Blocks ({matrix?.columns.length || 0})</option>
              {matrixBuildings.map((b) => (
                <option key={b.code} value={b.code}>
                  {b.code} — {b.name}
                </option>
              ))}
            </select>
          </label>

          <label className="space-y-1 xl:col-span-2 min-w-0">
            <span className="text-[10px] font-bold uppercase text-[#4B71BF] flex items-center gap-1">
              <Layers className="w-3 h-3" /> Floor
            </span>
            <select
              value={selectedFloorLabel}
              onChange={(e) => setSelectedFloorLabel(e.target.value)}
              className="w-full px-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white text-[#010440] font-semibold"
            >
              <option value="ALL">All Floors ({matrixFloors.length})</option>
              {matrixFloors.map((fl) => (
                <option key={fl.floor_label} value={fl.floor_label}>
                  {fl.floor_label}
                </option>
              ))}
            </select>
          </label>

          {user.role === "ADMIN_HEAD" || Boolean(user.is_super_admin) ? (
            <>
              <label className="space-y-1 xl:col-span-2 min-w-0">
                <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                  Publish Stage
                </span>
                <select
                  value={publishStage}
                  onChange={(e) => {
                    setPublishStage(e.target.value);
                    setStageManuallyChosen(true);
                  }}
                  className="w-full px-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white text-[#010440] font-medium"
                >
                  <option value="TARGET_5PM">5:00 PM Target Publish</option>
                  <option value="FINAL_10PM">10:00 PM Final Cutoff</option>
                  <option value="MORNING_EMERGENCY">Morning Emergency Update</option>
                </select>
              </label>

              <div className="xl:col-span-2">
                <button
                  type="button"
                  onClick={handlePublish}
                  disabled={publishing}
                  className="w-full inline-flex items-center justify-center gap-1.5 px-3.5 py-1.5 rounded-[4px] border-0 bg-[#99A637] hover:bg-[#88942e] text-[#010440] text-xs font-bold whitespace-nowrap btn-tactile disabled:opacity-60"
                >
                  <Send className="w-3.5 h-3.5" />
                  {publishing
                    ? "Publishing..."
                    : (matrix?.publication_meta?.unpublished_changes_count || 0) > 0
                    ? `Publish (${matrix?.publication_meta?.unpublished_changes_count})`
                    : "Publish & Alert"}
                </button>
              </div>
            </>
          ) : (
            <div className="xl:col-span-4 flex flex-col justify-end">
              <div className="px-2.5 py-1.5 rounded-[4px] border border-amber-300/80 bg-amber-50/75 text-[11px] font-medium text-[#010440] flex items-center justify-between gap-2">
                <span>Changes save as Draft</span>
                <span className="font-mono text-[10px] font-bold text-amber-900">
                  Admin Head publishes
                </span>
              </div>
            </div>
          )}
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
                className="w-full pl-8 pr-3 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-[#F6F8FA] focus:bg-white focus:outline-none"
              />
            </div>

            <div className="grid grid-cols-3 sm:inline-flex sm:flex-wrap items-center gap-1.5 w-full sm:w-auto">
              <button
                type="button"
                onClick={() => setViewMode("matrix")}
                className={`inline-flex items-center justify-center gap-1 sm:gap-1.5 px-1.5 sm:px-3 py-1.5 rounded-[4px] text-[11px] sm:text-xs font-semibold border whitespace-nowrap min-w-0 btn-tactile ${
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
                className={`inline-flex items-center justify-center gap-1 sm:gap-1.5 px-1.5 sm:px-3 py-1.5 rounded-[4px] text-[11px] sm:text-xs font-semibold border whitespace-nowrap min-w-0 btn-tactile ${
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
                className={`inline-flex items-center justify-center gap-1 sm:gap-1.5 px-1.5 sm:px-3 py-1.5 rounded-[4px] text-[11px] sm:text-xs font-semibold border whitespace-nowrap min-w-0 btn-tactile ${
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
                <span className="truncate">Show Empty Rooms</span>
              </button>
            </div>
          </div>

          <div className="flex flex-wrap items-center justify-start sm:justify-end gap-1.5 w-full sm:w-auto">
              <button
                type="button"
                onClick={() => openCreateDrawer()}
                className="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-[4px] border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-[#010440] text-xs font-semibold whitespace-nowrap shrink-0 btn-tactile"
              >
                <Plus className="w-3.5 h-3.5 text-[#3B4FBF]" />
                Add Slot
              </button>

              <button
                type="button"
                onClick={() => void openWingConfigDrawer()}
                className="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-[4px] border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-[#010440] text-xs font-semibold whitespace-nowrap shrink-0 btn-tactile"
                title="Add/Remove per-wing standard time slots and wing lunch break"
              >
                <SlidersHorizontal className="w-3.5 h-3.5 text-[#3B4FBF]" />
                Wing Slots &amp; Lunch
              </button>

              <button
                type="button"
                onClick={handleQuickCopySet}
                className={`inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-[4px] border text-xs font-semibold whitespace-nowrap shrink-0 btn-tactile ${
                  copiedQuick
                    ? "bg-[#99A637]/15 border-[#99A637]/40 text-[#010440]"
                    : "bg-white border-slate-200 hover:border-[#3B4FBF]/45 text-[#010440]"
                }`}
              >
                {copiedQuick ? (
                  <Check className="w-3.5 h-3.5 text-[#495113]" />
                ) : (
                  <Copy className="w-3.5 h-3.5 text-[#3B4FBF]" />
                )}
                {copiedQuick ? "Copied Set" : "Copy Set"}
              </button>

              <button
                type="button"
                onClick={() => openSetDrawer("text")}
                className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold whitespace-nowrap shrink-0 btn-tactile"
              >
                <FileText className="w-3.5 h-3.5" />
                Text Editor & Clone
              </button>
          </div>
        </div>
      </div>

      {statusBanner && (
        <div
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
            className="text-slate-500 hover:text-slate-800"
          >
            <X className="w-3.5 h-3.5" />
          </button>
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
              <div className="card-clean rounded-md overflow-hidden bg-white">
                <div className="bg-[#99A637]/90 px-4 py-2.5 flex flex-wrap items-center justify-between gap-2 text-[#010440]">
                  <div className="flex items-center gap-2.5">
                    <span className="px-2 py-0.5 rounded-[4px] bg-[#010440] text-white font-mono text-[11px] font-bold">
                      PCP OCS
                    </span>
                    <h2 className="text-sm sm:text-base font-semibold">
                      Offline Class Schedule (OCS)
                    </h2>
                  </div>
                  <div className="flex flex-wrap items-center gap-2 text-xs font-bold">
                    <span className="px-2.5 py-0.5 rounded-[4px] bg-white border border-slate-200 tabular-nums">
                      Date: {scheduleDate}
                    </span>
                    <span className="px-2.5 py-0.5 rounded-[4px] bg-white border border-slate-200">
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
                        className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-[4px] border border-[#010440]/25 hover:border-[#3B4FBF] bg-white hover:bg-[#F6F8FA] text-[#010440] text-xs font-semibold whitespace-nowrap shrink-0 btn-tactile"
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
                        className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-[4px] border border-[#010440]/25 hover:border-[#495113] bg-white hover:bg-[#F6F8FA] text-[#010440] text-xs font-semibold whitespace-nowrap shrink-0 btn-tactile"
                      >
                        <FileSpreadsheet className="w-3.5 h-3.5 text-[#495113]" />
                        OCS Excel
                      </button>

                      <button
                        type="button"
                        onClick={() => window.print()}
                        className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-[4px] border border-[#010440]/25 hover:border-[#3B4FBF] bg-white hover:bg-[#F6F8FA] text-[#010440] text-xs font-semibold whitespace-nowrap shrink-0 btn-tactile"
                      >
                        <Printer className="w-3.5 h-3.5 text-[#3B4FBF]" />
                        Print Sheet
                      </button>
                    </div>
                  </div>
                </div>

                <div className="px-4 py-2 bg-[#F6F8FA] border-b border-slate-200 flex flex-wrap items-center justify-between gap-2 text-[11px] text-slate-600">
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
                <div className="card-clean rounded-md p-10 text-center text-xs text-slate-500 bg-white">
                  No OCS division schedule slots found for {scheduleDate}.
                </div>
              ) : (
                (matrix?.pdf_divisions || []).map((divBlock, divIdx) => (
                  <div
                    key={`${divBlock.division_id}-${divBlock.division_code}-${divIdx}`}
                    className={`card-clean rounded-md overflow-hidden ${
                      divBlock.changed_slots_count > 0
                        ? "bg-amber-50/35 border-amber-300"
                        : "bg-white"
                    }`}
                  >
                    <div className="px-4 py-2 border-b flex flex-wrap items-center justify-between gap-2 bg-[#010440] text-white border-white/10">
                      <div className="flex flex-wrap items-center gap-2">
                        <span className="font-mono text-[11px] font-bold px-2 py-0.5 rounded-[4px] bg-[#3B4FBF] text-white">
                          {divBlock.division_code}
                        </span>
                        <span className="text-xs sm:text-sm font-bold">{divBlock.division_name}</span>
                        <span className="text-[11px] font-medium text-[#CCD3D9]">
                          ({divBlock.campus_code} · {divBlock.stream} · {divBlock.slots_count} slots)
                        </span>
                      </div>

                      <div className="flex flex-wrap items-center gap-1.5">
                        {divBlock.lunch_label && (
                          <span className="px-2 py-0.5 rounded-[4px] bg-amber-100 text-amber-950 border border-amber-300 text-[10px] font-bold tabular-nums">
                            {divBlock.lunch_label}
                          </span>
                        )}
                        {divBlock.changed_slots_count > 0 && (
                          <span className="px-2 py-0.5 rounded-[4px] bg-amber-200 text-amber-950 text-[10px] font-bold">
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
                            <div className="px-3 py-1.5 rounded-[4px] bg-amber-50 border border-amber-300 text-amber-950 text-[11px] font-bold text-center tracking-wide tabular-nums">
                              {divBlock.lunch_label}
                            </div>
                          )}
                          {shift && (
                            <>
                              <div className="flex items-center justify-between text-xs font-semibold text-[#3B4FBF]">
                                <span>
                                  {divBlock.division_name} — {label} ({shift.slots_count} slots)
                                </span>
                                <span className="text-slate-500 font-medium normal-case">
                                  {shift.columns.length} Room Columns
                                </span>
                              </div>

                              <div className="overflow-x-auto ocs-scroll max-h-[65vh] border border-slate-200 rounded-[4px]">
                                <table className="w-full border-collapse text-[11px] tabular-nums">
                                  <thead className="sticky top-0 z-20">
                                    {/* Row 1: OCS Division + Building + Floor */}
                                    <tr className="bg-[#010440] text-white">
                                      <th className="sticky left-0 z-20 bg-[#010440] border-b border-r border-white/15 px-2.5 py-1.5 text-left font-mono w-[105px] min-w-[105px]">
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
                                          <th
                                            key={`r1-${col.col_key}`}
                                            className={`border-b border-r border-white/15 px-2.5 py-1 text-left min-w-[138px] font-semibold ${
                                              col.has_unpublished_changes
                                                ? "bg-amber-600/40"
                                                : "bg-[#010440]"
                                            }`}
                                          >
                                            <div className="flex items-center justify-between gap-1">
                                              <span className="truncate">
                                                {divBlock.division_code} · {col.building_code}
                                              </span>
                                              <span className="text-[9px] px-1 rounded bg-white/15 whitespace-nowrap">
                                                {col.floor_label}
                                              </span>
                                            </div>
                                          </th>
                                        ))}
                                    </tr>

                                    {/* Row 2: Room No */}
                                    <tr className="bg-[#3B4FBF] text-white">
                                      <th className="sticky left-0 z-20 bg-[#3B4FBF] border-b border-r border-white/20 px-2.5 py-1 text-left font-mono">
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
                                          <th
                                            key={`r2-${col.col_key}`}
                                            className="border-b border-r border-white/20 px-2.5 py-1 text-left font-bold"
                                          >
                                            {col.room_no}
                                          </th>
                                        ))}
                                    </tr>

                                    {/* Row 3: Batch */}
                                    <tr className="bg-[#F6F8FA] text-[#010440]">
                                      <th className="sticky left-0 z-20 bg-[#F6F8FA] border-b border-r border-slate-200 px-2.5 py-1 text-left font-bold">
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
                                          <th
                                            key={`r3-${col.col_key}`}
                                            className="border-b border-r border-slate-200 px-2.5 py-1 text-left font-semibold text-[#010440] bg-[#F8FAFC]"
                                          >
                                            <div className="cell-2line">{col.batch_display}</div>
                                          </th>
                                        ))}
                                    </tr>

                                    {/* Row 4: Class / Stream */}
                                    <tr className="bg-[#99A637]/15 text-[#010440]">
                                      <th className="sticky left-0 z-20 bg-[#99A637]/20 border-b border-r border-slate-200 px-2.5 py-1 text-left font-bold">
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
                                          <th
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
                                                    className="no-print w-full py-1.5 rounded text-slate-300 hover:text-[#3B4FBF] hover:bg-[#F6F8FA] inline-flex items-center justify-center"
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
                                                    const matchQuery =
                                                      !normalizedSearch ||
                                                      [
                                                        cell.faculty_code,
                                                        cell.faculty_name,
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
                                                    const useTypeBg = !clash && !isChanged;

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
                                                          title={cell.last_change_note || undefined}
                                                          style={
                                                            useTypeBg
                                                              ? {
                                                                  backgroundColor: cellColors.cardBg,
                                                                  borderColor: cellColors.cardBorder,
                                                                }
                                                              : undefined
                                                          }
                                                          className={`w-full text-center px-1.5 py-1 rounded-[4px] border transition-opacity ${
                                                            matchQuery ? "opacity-100" : "opacity-25"
                                                          } ${
                                                            clash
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
                                                            <span className="truncate">{cell.faculty_code || "UNASSIGNED"}</span>
                                                            {isChanged && (
                                                              <span className="text-[9px] font-sans font-bold text-amber-800 uppercase shrink-0">
                                                                · {cell.status === "DRAFT" ? "Draft" : "Edited"}
                                                              </span>
                                                            )}
                                                          </div>
                                                        </button>
                                                        {fullSlotObj && (
                                                          <button
                                                            type="button"
                                                            onClick={(e) => {
                                                              e.stopPropagation();
                                                              setQuickDeleteSlot(fullSlotObj);
                                                              setDeleteConfirmOpen(true);
                                                            }}
                                                            title="Remove slot"
                                                            className="no-print opacity-0 group-hover:opacity-100 focus:opacity-100 transition-opacity absolute top-1 right-1 p-0.5 rounded bg-white/90 hover:bg-rose-50 text-slate-400 hover:text-rose-700 border border-slate-200/80"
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
                                                    className="no-print w-full py-0.5 rounded text-[10px] text-slate-400 hover:text-[#3B4FBF] hover:bg-[#F6F8FA] inline-flex items-center justify-center border border-dashed border-transparent hover:border-slate-200"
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
                <div className="card-clean rounded-md overflow-hidden bg-white">
                  <div className="px-4 py-2.5 bg-[#010440] text-white flex flex-wrap items-center justify-between gap-2">
                    <div className="flex items-center gap-2">
                      <Layers className="w-4 h-4 text-[#99A637]" />
                      <h3 className="text-xs sm:text-sm font-bold">
                        Buildings View — Floor-by-Floor Room Status &amp; Floor Incharge Coverage
                      </h3>
                    </div>
                    <span className="text-[11px] text-[#CCD3D9]">
                      Morning vs Evening Occupancy (Class vs Self Study)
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
                          className="border border-slate-200 rounded-[4px] overflow-hidden"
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
                                      className="p-1.5 rounded-[4px] border border-slate-200 bg-white space-y-1 text-[10px]"
                                    >
                                      <div className="font-mono font-bold text-[#010440] truncate">
                                        {rm.room_no}
                                      </div>
                                      <div className="flex items-center justify-between gap-1">
                                        <span className="text-slate-400">AM:</span>
                                        <span
                                          className={`px-1 rounded font-semibold ${
                                            rm.morning_status === "SELF_STUDY"
                                              ? "bg-slate-100 text-slate-600"
                                              : rm.morning_status === "RECORDING"
                                              ? "bg-[#99A637]/20 text-[#495113]"
                                              : "bg-[#3B4FBF]/15 text-[#3B4FBF]"
                                          }`}
                                        >
                                          {rm.morning_status === "SELF_STUDY"
                                            ? "SELF STUDY"
                                            : rm.morning_faculty || rm.morning_status}
                                        </span>
                                      </div>
                                      <div className="flex items-center justify-between gap-1">
                                        <span className="text-slate-400">PM:</span>
                                        <span
                                          className={`px-1 rounded font-semibold ${
                                            rm.evening_status === "SELF_STUDY"
                                              ? "bg-slate-100 text-slate-600"
                                              : rm.evening_status === "RECORDING"
                                              ? "bg-[#99A637]/20 text-[#495113]"
                                              : "bg-[#3B4FBF]/15 text-[#3B4FBF]"
                                          }`}
                                        >
                                          {rm.evening_status === "SELF_STUDY"
                                            ? "SELF STUDY"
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
                <div className="card-clean rounded-md overflow-hidden bg-white">
                  <div className="px-4 py-2.5 bg-[#010440] text-white flex items-center justify-between text-xs">
                    <span className="font-bold">
                      Self Study Duty (SSM), Doubt Clearing &amp; Auxiliary / Extra Duties
                    </span>
                    <span className="font-mono text-[11px] text-[#CCD3D9]">
                      {(matrix?.auxiliary_and_ssm_duties || []).length} entries
                    </span>
                  </div>
                  <div className="overflow-x-auto ocs-scroll">
                    <table className="w-full min-w-[600px] lg:min-w-0 text-left text-xs tabular-nums">
                      <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[10px] uppercase text-[#010440]">
                        <tr>
                          <th className="px-3 py-2 whitespace-nowrap">Time</th>
                          <th className="px-3 py-2 whitespace-nowrap">Faculty</th>
                          <th className="px-3 py-2 whitespace-nowrap">Type</th>
                          <th className="px-3 py-2 whitespace-nowrap">Location &amp; Floor</th>
                          <th className="px-3 py-2 whitespace-nowrap">Duty / Batch / Subject</th>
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
                                <span className="text-slate-600">{d.faculty_name}</span>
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
          <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200/60 flex flex-wrap items-center justify-between gap-2 text-xs">
            <div className="flex flex-wrap items-center gap-3 text-slate-600 tabular-nums">
              <span>
                <strong className="text-[#010440]">{matrix?.slots.length || 0}</strong> slots
              </span>
              <span className="text-[#CCD3D9]">/</span>
              <span>
                <strong className="text-[#010440]">{visibleColumns.length}</strong> of{" "}
                {matrix?.columns.length || 0} rooms
              </span>
              <span className="text-[#CCD3D9]">/</span>
              <span>
                <strong className="text-[#010440]">{matrix?.time_rows.length || 0}</strong> windows
              </span>
              {(matrix?.wing_lunch_policies || []).map((wp) => (
                <span
                  key={wp.campus_id}
                  className="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-amber-50 border border-amber-300 text-amber-950 font-semibold text-[11px]"
                >
                  {wp.campus_code} Lunch: {wp.lunch_window}
                </span>
              ))}
              {clashCount > 0 && (
                <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-md bg-rose-100 text-rose-800 font-bold text-[11px]">
                  <AlertTriangle className="w-3 h-3" />
                  {clashCount} Clash
                </span>
              )}
            </div>

            <div className="flex flex-wrap items-center gap-3 text-[11px] text-slate-600">
              {ocsTaskTypeOptions.map((tt) => {
                const cTok = resolveTaskColorTokens(tt.code, tt.color);
                return (
                  <span key={tt.code} className="inline-flex items-center gap-1.5">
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
              <span className="inline-flex items-center gap-1.5">
                <span className="w-2.5 h-2.5 rounded-xs bg-amber-100 border border-amber-300" /> Edited / Draft
              </span>
              <span className="inline-flex items-center gap-1.5">
                <span className="w-2.5 h-2.5 rounded-xs bg-rose-100 border border-rose-400" /> Clash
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
              <div className="p-12 text-center space-y-3">
                <p className="text-sm font-medium text-slate-600">
                  No populated rooms match the current filter on {scheduleDate}.
                </p>
                <div className="flex flex-wrap items-center justify-center gap-3">
                  <button
                    type="button"
                    onClick={() => setShowEmptyRooms(true)}
                    className="text-xs font-semibold text-[#3B4FBF] hover:underline"
                  >
                    Show empty rooms to assign new slots
                  </button>
                  <span className="text-slate-300">·</span>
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
            ) : (
              <table className="w-full border-collapse text-xs">
                <thead className="sticky top-0 z-20 bg-[#010440] text-white">
                  <tr>
                    <th className="sticky left-0 z-30 bg-[#010440] border-b border-r border-white/15 px-3 py-2 text-left font-mono text-[11px] w-[112px] min-w-[112px]">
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
                          className="w-[18px] h-[18px] rounded-full bg-transparent border border-white/30 hover:border-white/75 text-[10px] font-bold leading-none !text-[#CCD3D9] hover:!text-white inline-flex items-center justify-center"
                          aria-label="Inspect schedule overview & legend"
                        >
                          ?
                        </button>
                      </div>
                    </th>
                    {visibleColumns.map((col) => {
                      const count = roomSlotCounts.get(col.room_id) || 0;
                      return (
                        <th
                          key={`${col.building_id}-${col.room_id}`}
                          className={`border-b border-r border-white/10 px-2.5 py-2 text-left min-w-[172px] ${
                            col.has_unpublished_changes ? "bg-amber-900/40" : ""
                          }`}
                        >
                          <div className="flex items-center justify-between gap-1.5">
                            <span className="text-[10px] text-[#CCD3D9]/90 font-medium truncate">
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
                                className="w-4 h-4 rounded-full bg-transparent border border-white/30 hover:border-white/75 text-[10px] font-bold leading-none !text-[#CCD3D9] hover:!text-white inline-flex items-center justify-center"
                                aria-label={`Inspect ${col.room_no} details`}
                              >
                                ?
                              </button>
                              <span className="text-[10px] font-mono px-1.5 py-0.5 rounded bg-[#3B4FBF]/45 text-white tabular-nums">
                                {count}
                              </span>
                            </div>
                          </div>
                          <div className="font-bold text-white text-xs truncate mt-0.5">
                            {col.room_no}
                          </div>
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
                            {rowItem.lunch.label}
                          </td>
                        </tr>
                      );
                    }
                    const timeKey = rowItem.timeKey;
                    return (
                    <tr key={timeKey}>
                      <td className="sticky left-0 z-10 bg-[#F6F8FA] border-b border-r border-slate-200/70 px-3 py-2.5 font-mono font-bold text-[#010440] align-top tabular-nums">
                        {timeKey}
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

                                const haystack = [
                                  slot.ocs_division_code,
                                  slot.faculty_code,
                                  slot.faculty_name,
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
                                const useSlotTypeBg = !clash && !isChanged;

                                return (
                                  <div key={slot.id} className="relative group">
                                    <button
                                      type="button"
                                      onClick={() => openEditDrawer(slot)}
                                      title={slot.last_change_note || undefined}
                                      style={
                                        useSlotTypeBg
                                          ? {
                                              backgroundColor: slotColors.cardBg,
                                              borderColor: slotColors.cardBorder,
                                            }
                                          : undefined
                                      }
                                      className={`w-full text-left p-2 rounded-lg border btn-tactile transition-all ${
                                        isMatch ? "opacity-100" : "opacity-25"
                                      } ${
                                        normalizedSearch && isMatch
                                          ? "border-[#3B4FBF] shadow-none"
                                          : ""
                                      } ${
                                        clash
                                          ? "bg-rose-50/90 border-rose-300 hover:border-rose-400 text-rose-950"
                                          : isChanged
                                          ? "bg-amber-50/95 border-amber-300 hover:border-amber-400 text-[#010440]"
                                          : "hover:brightness-95 text-[#010440]"
                                      }`}
                                    >
                                      <div className="flex items-center justify-between gap-1.5 pr-4">
                                        <span className="font-mono font-bold text-xs text-[#010440] truncate">
                                          {slot.faculty_code || "UNASSIGNED"}
                                        </span>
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
                                        {clash ? (
                                          <span className="inline-flex items-center gap-0.5 text-[9px] font-bold text-rose-700 shrink-0">
                                            <AlertTriangle className="w-2.5 h-2.5" />
                                            CLASH
                                          </span>
                                        ) : isChanged ? (
                                          <span className="font-mono font-bold text-[9px] text-amber-900 shrink-0">
                                            {slot.status === "DRAFT" ? "DRAFT" : "EDITED"}
                                          </span>
                                        ) : null}
                                      </div>
                                    </button>
                                    <button
                                      type="button"
                                      onClick={(e) => {
                                        e.stopPropagation();
                                        setQuickDeleteSlot(slot);
                                        setDeleteConfirmOpen(true);
                                      }}
                                      title="Remove this slot"
                                      className="no-print opacity-0 group-hover:opacity-100 focus:opacity-100 transition-opacity absolute top-1.5 right-1.5 p-0.5 rounded bg-white/90 hover:bg-rose-50 text-slate-400 hover:text-rose-700 border border-slate-200/80"
                                    >
                                      <Trash2 className="w-3 h-3" />
                                    </button>
                                  </div>
                                );
                              })}

                              <button
                                type="button"
                                onClick={() =>
                                  openCreateDrawer(timeKey, col.room_id, col.building_id)
                                }
                                className={`no-print w-full rounded-lg border border-dashed border-slate-200 hover:border-[#3B4FBF]/45 hover:bg-white text-[#94A3B8] hover:text-[#3B4FBF] flex items-center justify-center gap-1 btn-tactile ${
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

      {/* Right Slide-Over Slot Inspector Drawer */}
      <SideDrawer
        open={Boolean(drawerOpen && activeDrawerDivision)}
        onClose={() => setDrawerOpen(false)}
        title={editingSlot ? `Edit Slot #${editingSlot.id}` : "Create OCS Slot"}
        subtitle={
          activeDrawerDivision
            ? `${activeDrawerDivision.name} · ${scheduleDate}`
            : scheduleDate
        }
        widthClass="max-w-md"
      >
        {activeDrawerDivision && (
          <form onSubmit={saveSlot} className="card-clean rounded-md p-4 bg-white space-y-4">
            <div>
                <label className="block text-xs font-semibold text-[#010440] mb-1">
                  OCS Division / Wing
                </label>
                <select
                  value={activeDrawerDivision.id}
                  onChange={(e) => {
                    const nextId = Number(e.target.value);
                    const nextDiv = meta?.ocs_divisions.find((d) => d.id === nextId);
                    setFormDivisionId(nextId);
                    if (nextDiv && meta) {
                      const nextBuildings = meta.buildings.filter(
                        (b) => b.campus_id === nextDiv.campus_id
                      );
                      const nextRooms = meta.rooms.filter(
                        (r) => r.campus_id === nextDiv.campus_id
                      );
                      setFormBuildingId(nextBuildings[0]?.id || 0);
                      setFormRoomId(nextRooms[0]?.id || 0);
                      setFormExecCampusId(String(nextDiv.campus_id));
                    }
                  }}
                  className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-[4px] bg-white font-semibold"
                >
                  {(meta?.ocs_divisions || []).map((div) => (
                    <option key={div.id} value={div.id}>
                      {div.name}
                    </option>
                  ))}
                </select>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className="block text-xs font-semibold text-[#010440] mb-1">
                    Task Type
                  </label>
                  <select
                    value={formTaskType}
                    onChange={(e) => setFormTaskType(e.target.value as TaskType)}
                    className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg bg-white"
                  >
                    {ocsTaskTypeOptions.map((tt) => (
                      <option key={tt.code} value={tt.code}>
                        {tt.name}
                      </option>
                    ))}
                  </select>
                </div>

                <div>
                  <label className="block text-xs font-semibold text-[#010440] mb-1">
                    Execution Campus
                  </label>
                  <select
                    value={formExecCampusId}
                    onChange={(e) => setFormExecCampusId(e.target.value)}
                    className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg bg-white"
                  >
                    {(meta?.campuses || []).map((c) => (
                      <option key={c.id} value={c.id}>
                        {c.code} — {c.name}
                      </option>
                    ))}
                  </select>
                </div>
              </div>

              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className="block text-xs font-semibold text-[#010440] mb-1">
                    Building
                  </label>
                  <select
                    value={formBuildingId}
                    onChange={(e) => {
                      const bId = Number(e.target.value);
                      setFormBuildingId(bId);
                      const firstRoom = divisionCampusRooms.find((r) => r.building_id === bId);
                      setFormRoomId(firstRoom?.id || 0);
                    }}
                    className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg bg-white"
                  >
                    {divisionBuildings.map((b) => (
                      <option key={b.id} value={b.id}>
                        {b.code} — {b.name}
                      </option>
                    ))}
                  </select>
                </div>

                <div>
                  <label className="block text-xs font-semibold text-[#010440] mb-1">Room</label>
                  <select
                    value={formRoomId}
                    onChange={(e) => setFormRoomId(Number(e.target.value))}
                    className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg bg-white"
                  >
                    {divisionCampusRooms
                      .filter((r) => r.building_id === formBuildingId)
                      .map((r) => (
                        <option key={r.id} value={r.id}>
                          {r.room_no} ({roomTypeNameByCode.get(r.room_type) || r.room_type})
                        </option>
                      ))}
                  </select>
                </div>
              </div>

              {drawerWingTimeSlots.length > 0 && (
                <div className="space-y-1.5">
                  <div className="flex items-center justify-between">
                    <span className="text-[11px] font-semibold text-[#4B71BF]">
                      Wing Standard Slots (
                      {meta?.campuses.find((c) => c.id === activeDrawerDivision.campus_id)?.code ||
                        "Wing"}
                      )
                    </span>
                    <button
                      type="button"
                      onClick={() => void openWingConfigDrawer(activeDrawerDivision?.campus_id)}
                      className="text-[11px] font-semibold text-[#3B4FBF] hover:underline bg-transparent border-0"
                    >
                      Manage Slots
                    </button>
                  </div>
                  <div className="flex flex-wrap gap-1.5">
                    {drawerWingTimeSlots.map((wts) => {
                      const active = formStartTime === wts.start_time && formEndTime === wts.end_time;
                      return (
                        <button
                          key={wts.id}
                          type="button"
                          onClick={() => {
                            setFormStartTime(wts.start_time);
                            setFormEndTime(wts.end_time);
                          }}
                          className={`px-2 py-1 rounded-[4px] border text-[11px] font-mono tabular-nums btn-tactile ${
                            active
                              ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                              : "bg-[#F6F8FA] text-[#010440] border-slate-200 hover:border-[#3B4FBF]/45"
                          }`}
                        >
                          {wts.label ? `${wts.label} · ` : ""}
                          {wts.time_key}
                        </button>
                      );
                    })}
                  </div>
                </div>
              )}

              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className="block text-xs font-semibold text-[#010440] mb-1">
                    Start Time
                  </label>
                  <input
                    type="time"
                    value={formStartTime}
                    onChange={(e) => setFormStartTime(e.target.value)}
                    required
                    className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg tabular-nums"
                  />
                </div>
                <div>
                  <label className="block text-xs font-semibold text-[#010440] mb-1">
                    End Time
                  </label>
                  <input
                    type="time"
                    value={formEndTime}
                    onChange={(e) => setFormEndTime(e.target.value)}
                    required
                    className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg tabular-nums"
                  />
                </div>
              </div>

              <div>
                <div className="flex items-center justify-between mb-1">
                  <label className="text-xs font-semibold text-[#010440]">Faculty</label>
                  {editingSlot?.faculty_code && (
                    <Link
                      href={`/faculty?code=${encodeURIComponent(editingSlot.faculty_code)}`}
                      prefetch={!IS_STATIC_EXPORT}
                      onClick={(e) =>
                        navigateClientHref(
                          `/faculty?code=${encodeURIComponent(editingSlot.faculty_code || "")}`,
                          router,
                          e
                        )
                      }
                      className="inline-flex items-center gap-1 text-[11px] font-semibold text-[#3B4FBF] hover:underline"
                    >
                      Open {editingSlot.faculty_code} DPR
                      <ExternalLink className="w-3 h-3" />
                    </Link>
                  )}
                </div>
                <select
                  value={formFacultyId}
                  onChange={(e) => {
                    const nextFacId = e.target.value;
                    setFormFacultyId(nextFacId);
                    const f = meta?.faculty.find((item) => String(item.id) === nextFacId);
                    setFormSubject(f?.subject ? f.subject : "");
                  }}
                  className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg bg-white"
                >
                  <option value="">-- Select Faculty --</option>
                  {eligibleDrawerFaculty.map((f) => {
                    const scopeBadge =
                      f.visibility_mode === "WING_SCOPED"
                        ? `Wing-Scoped: ${(f.visible_campus_ids || [])
                            .map((cid) => meta?.campuses.find((c) => c.id === cid)?.code || `#${cid}`)
                            .join("/")}`
                        : "Global";
                    return (
                      <option key={f.id} value={f.id}>
                        {f.faculty_code} — {f.name} ({f.subject || "General"}) [
                        {f.home_campus_code || "NA"} · {scopeBadge}]
                        {f.is_active === false ? " [DEACTIVATED]" : ""}
                      </option>
                    );
                  })}
                </select>
              </div>

              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className="block text-xs font-semibold text-[#010440] mb-1">
                    Short Label
                  </label>
                  <input
                    type="text"
                    value={formShortLabel}
                    onChange={(e) => setFormShortLabel(e.target.value)}
                    placeholder="11th NEET"
                    className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg"
                  />
                </div>
                <div>
                  <label className="block text-xs font-semibold text-[#010440] mb-1">
                    Subject
                  </label>
                  <input
                    type="text"
                    value={formSubject}
                    onChange={(e) => setFormSubject(e.target.value)}
                    placeholder="Physics"
                    className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg"
                  />
                </div>
              </div>

              <div className="space-y-2">
                <label className="block text-xs font-semibold text-[#010440]">
                  Batch ({activeDrawerDivision.name})
                </label>

                <select
                  value={
                    formBatchId > 0
                      ? formBatchId
                      : formBatchId === -1 || formBatch.trim() !== ""
                        ? -1
                        : 0
                  }
                  onChange={(e) => {
                    const nextId = Number(e.target.value);
                    setFormBatchId(nextId);
                    if (nextId > 0) {
                      const picked = divisionBatches.find((b) => b.id === nextId);
                      if (picked) {
                        setFormBatch(picked.name);
                        setFormShortLabel(picked.short_class_label);
                      }
                    } else if (nextId === 0) {
                      setFormBatch("");
                    }
                  }}
                  className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg bg-white font-medium"
                >
                  <option value={0}>-- Select Batch --</option>
                  {divisionBatches.map((b) => (
                    <option key={b.id} value={b.id}>
                      {b.name} ({b.short_class_label})
                      {b.ocs_division_code ? ` [${b.ocs_division_code}]` : ""}
                    </option>
                  ))}
                  <option value={-1}>+ Custom Batch Label</option>
                </select>

                {(formBatchId === -1 || (formBatchId === 0 && formBatch.trim() !== "")) && (
                  <input
                    type="text"
                    value={formBatch}
                    onChange={(e) => {
                      setFormBatchId(-1);
                      setFormBatch(e.target.value);
                    }}
                    placeholder="Enter batch label (e.g. N-Striker Beta EM)"
                    className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg"
                  />
                )}
              </div>

              {clashPreview?.has_clash && (
                <div className="p-3.5 rounded-xl bg-rose-50 border border-rose-200 text-xs text-rose-900 space-y-1.5">
                  <div className="font-bold flex items-center gap-1.5">
                    <AlertTriangle className="w-4 h-4 text-rose-700" />
                    Real-Time Clash Shield
                  </div>
                  {(clashPreview.faculty_clashes || []).map((c, idx) => (
                    <div key={`fc-${idx}`}>
                      • Faculty overlap ({c.overlap_minutes}m){" "}
                      {c.cross_campus && c.campus_code === "OTHER_WING" ? (
                        <strong>(Busy in another wing)</strong>
                      ) : (
                        <>
                          at <strong>{c.campus_code}</strong>
                        </>
                      )}{" "}
                      ({c.task_type}, {c.start_time}-{c.end_time})
                    </div>
                  ))}
                  {(clashPreview.room_clashes || []).map((c, idx) => (
                    <div key={`rc-${idx}`}>
                      • Room overlap ({c.overlap_minutes}m) with{" "}
                      <strong>{c.faculty_code || c.with_faculty || "Slot"}</strong> ({c.start_time || c.time}
                      {c.end_time ? `-${c.end_time}` : ""})
                    </div>
                  ))}
                  {(clashPreview.batch_clashes || []).map((c, idx) => (
                    <div key={`bc-${idx}`}>
                      • Batch overlap ({c.overlap_minutes}m) for{" "}
                      <strong>{c.batch_display || "Batch"}</strong> with{" "}
                      <strong>{c.faculty_code || c.with_faculty || "Faculty"}</strong>{" "}
                      ({c.start_time || c.time}
                      {c.end_time ? `-${c.end_time}` : ""})
                    </div>
                  ))}
                  {(clashPreview.faculty_clashes?.length || 0) > 0 ? (
                    <div className="pt-1 font-semibold text-rose-900">
                      Blocked: a teacher cannot be assigned to two overlapping slots at the same time.
                    </div>
                  ) : (
                    <label className="flex items-center gap-2 pt-1 font-semibold">
                      <input
                        type="checkbox"
                        checked={allowClash}
                        onChange={(e) => setAllowClash(e.target.checked)}
                      />
                      Admin Override (Allow batch/room clash &amp; log audit trail)
                    </label>
                  )}
                </div>
              )}

              <div className="flex items-center justify-between gap-3 pt-4 border-t border-slate-200/60">
                {editingSlot ? (
                  <button
                    type="button"
                    onClick={() => {
                      setQuickDeleteSlot(null);
                      setDeleteConfirmOpen(true);
                    }}
                    disabled={saving}
                    className="inline-flex items-center gap-1.5 px-3 py-2 rounded-[4px] border border-rose-200 text-rose-700 hover:bg-rose-50 text-xs font-semibold btn-tactile"
                  >
                    <Trash2 className="w-3.5 h-3.5" />
                    Delete
                  </button>
                ) : (
                  <div />
                )}

                <div className="flex flex-col items-end gap-2">
                  {slotFormErr && (
                    <div className="w-full p-2.5 rounded-[4px] bg-rose-50 border border-rose-200 text-xs font-medium text-rose-800">
                      {slotFormErr}
                    </div>
                  )}
                  <div className="flex items-center gap-2">
                    <button
                      type="button"
                      onClick={() => {
                        setDrawerOpen(false);
                        setSlotFormErr(null);
                      }}
                      className="px-3.5 py-2 rounded-[4px] border border-slate-200 hover:border-[#3B4FBF]/45 text-xs font-semibold text-slate-700 hover:bg-[#F6F8FA] btn-tactile"
                    >
                      Cancel
                    </button>
                    <button
                      type="submit"
                      disabled={saving || (clashPreview?.faculty_clashes?.length || 0) > 0}
                      className="px-4 py-2 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile disabled:opacity-60"
                    >
                      {saving ? "Saving..." : "Save & Sync DPR"}
                    </button>
                  </div>
                </div>
              </div>
          </form>
        )}
      </SideDrawer>

      {/* Right Slide-Over Schedule Set Copy / Text Editor & Publish Drawer */}
      <SideDrawer
        open={textSetDrawerOpen}
        onClose={() => setTextSetDrawerOpen(false)}
        title="Schedule Set — Copy, Text Editor & Publish"
        subtitle={`Source: ${scheduleDate} · ${textEditorScopeLabel} · ${textEditorSlotsCount} slots`}
        widthClass="max-w-2xl"
      >
        <div className="flex flex-col min-h-full bg-white card-clean rounded-md overflow-hidden">
            {/* Segmented Mode Switcher */}
            <div className="px-4 py-3 bg-[#F6F8FA] border-b border-slate-200/70">
              <div className="grid grid-cols-2 gap-1.5">
                <button
                  type="button"
                  onClick={() => {
                    setSetDrawerTab("text");
                    setTextFeedback(null);
                  }}
                  className={`px-3 py-1.5 rounded-[4px] text-xs font-semibold transition-colors btn-tactile ${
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
                  className={`px-3 py-1.5 rounded-[4px] text-xs font-semibold transition-colors btn-tactile ${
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
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <div className="flex flex-wrap items-center gap-1.5">
                    <button
                      type="button"
                      onClick={() => openSetDrawer("text", scheduleDate)}
                      disabled={setLoadingText}
                      className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-[4px] border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-[#010440] text-xs font-semibold btn-tactile disabled:opacity-60"
                    >
                      <RefreshCw className={`w-3.5 h-3.5 text-[#3B4FBF] ${setLoadingText ? "animate-spin" : ""}`} />
                      Load {scheduleDate}
                    </button>
                    <button
                      type="button"
                      onClick={handleCopyDrawerText}
                      disabled={!textEditorValue}
                      className={`inline-flex items-center gap-1 px-2.5 py-1.5 rounded-[4px] border text-xs font-semibold btn-tactile disabled:opacity-60 ${
                        copiedDrawer
                          ? "bg-[#99A637]/15 border-[#99A637]/40 text-[#010440]"
                          : "bg-white border-slate-200 hover:border-[#3B4FBF]/45 text-[#010440]"
                      }`}
                    >
                      {copiedDrawer ? (
                        <Check className="w-3.5 h-3.5 text-[#495113]" />
                      ) : (
                        <Copy className="w-3.5 h-3.5 text-[#3B4FBF]" />
                      )}
                      {copiedDrawer ? "Copied" : "Copy to Clipboard"}
                    </button>
                    <button
                      type="button"
                      onClick={handleDownloadTextFile}
                      disabled={!textEditorValue}
                      className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-[4px] border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-[#010440] text-xs font-semibold btn-tactile disabled:opacity-60"
                    >
                      <Download className="w-3.5 h-3.5 text-[#3B4FBF]" />
                      Save .txt
                    </button>
                  </div>

                  <button
                    type="button"
                    onClick={() => {
                      setTextEditorValue("");
                      setTextFeedback(null);
                    }}
                    className="px-2.5 py-1.5 rounded-[4px] border border-slate-200 hover:border-rose-300 bg-white text-slate-600 hover:text-rose-700 text-xs font-medium btn-tactile"
                  >
                    Clear Text
                  </button>
                </div>

                {/* Target Date & Sync Mode */}
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5 text-xs">
                  <label className="space-y-1">
                    <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                      Apply To Target Date
                    </span>
                    <input
                      type="date"
                      value={textTargetDate}
                      onChange={(e) => setTextTargetDate(e.target.value)}
                      className="w-full px-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white text-[#010440] font-semibold tabular-nums"
                    />
                  </label>

                  <label className="space-y-1">
                    <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                      Apply Mode ({textEditorScopeLabel})
                    </span>
                    <select
                      value={textMode}
                      onChange={(e) =>
                        setTextMode(e.target.value as "REPLACE_SCOPE" | "MERGE_LINES")
                      }
                      className="w-full px-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white text-[#010440] font-semibold"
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
                      className="w-full flex-1 min-h-[240px] p-3 font-mono text-[11px] leading-relaxed border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-[#F6F8FA]/70 focus:bg-white text-[#010440] whitespace-pre overflow-auto ocs-scroll focus:outline-none"
                    />
                  )}
                  <p className="text-[11px] text-slate-500 mt-1.5">
                    Tip: Copy text to save/edit in any external Text Editor (Notepad/VS Code), modify faculty, room, time, batch, or subject, paste back here, apply as Draft, then Publish.
                  </p>
                </div>

                {textFeedback && (
                  <div
                    className={`p-3 rounded-[4px] border text-xs space-y-1 ${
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
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <button
                      type="button"
                      onClick={() => handleApplyTextSet({ dryRun: true })}
                      disabled={applyingText || !textEditorValue.trim()}
                      className="px-3 py-1.5 rounded-[4px] border border-slate-200 hover:border-[#3B4FBF]/45 text-xs font-semibold text-[#010440] bg-white btn-tactile disabled:opacity-60"
                    >
                      Validate Text
                    </button>

                    <div className="flex flex-wrap items-center gap-2">
                      <button
                        type="button"
                        onClick={() => handleApplyTextSet({ dryRun: false, publishAfterSave: false })}
                        disabled={applyingText || !textEditorValue.trim()}
                        className="px-3.5 py-1.5 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile disabled:opacity-60"
                      >
                        {applyingText ? "Applying..." : "Save Changes (Draft)"}
                      </button>
                    </div>
                  </div>

                  {(user.role === "ADMIN_HEAD" || Boolean(user.is_super_admin)) && (
                    <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2 p-2.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200">
                      <select
                        value={textPublishStage}
                        onChange={(e) => setTextPublishStage(e.target.value)}
                        className="flex-1 px-2.5 py-1.5 text-xs border border-slate-200 rounded-[4px] bg-white text-[#010440] font-medium"
                      >
                        <option value="TARGET_5PM">5:00 PM Target Publish</option>
                        <option value="FINAL_10PM">10:00 PM Final Cutoff</option>
                        <option value="MORNING_EMERGENCY">Morning Emergency Update</option>
                      </select>

                      <button
                        type="button"
                        onClick={() => handleApplyTextSet({ dryRun: false, publishAfterSave: true })}
                        disabled={applyingText || !textEditorValue.trim()}
                        className="inline-flex items-center justify-center gap-1.5 px-3.5 py-1.5 rounded-[4px] border-0 bg-[#99A637] hover:bg-[#88942e] text-[#010440] text-xs font-bold whitespace-nowrap btn-tactile disabled:opacity-60"
                      >
                        <Send className="w-3.5 h-3.5" />
                        Save &amp; Publish
                      </button>
                    </div>
                  )}
                </div>
              </div>
            ) : (
              <div className="flex-1 flex flex-col justify-between p-4 sm:p-5 space-y-4 overflow-y-auto ocs-scroll">
                <div className="space-y-4">
                  <div className="p-3 rounded-[4px] bg-[#F6F8FA] border border-slate-200 text-xs text-slate-600">
                    Copy a complete working day&apos;s schedule set to another date as an editable{" "}
                    <strong className="text-[#010440]">DRAFT</strong>. You can adjust any slot in
                    the Matrix Grid or Text Editor before clicking{" "}
                    <strong className="text-[#010440]">Publish &amp; Alert</strong>.
                  </div>

                  <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 text-xs">
                    <label className="space-y-1">
                      <span className="font-semibold text-[#010440] block">
                        Copy From (Source Date)
                      </span>
                      <input
                        type="date"
                        value={cloneSourceDate}
                        onChange={(e) => setCloneSourceDate(e.target.value)}
                        className="w-full px-2.5 py-2 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white tabular-nums"
                      />
                    </label>

                    <label className="space-y-1">
                      <span className="font-semibold text-[#010440] block">
                        Copy Into (Target Date)
                      </span>
                      <input
                        type="date"
                        value={cloneTargetDate}
                        onChange={(e) => setCloneTargetDate(e.target.value)}
                        className="w-full px-2.5 py-2 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white tabular-nums"
                      />
                    </label>

                    <label className="space-y-1">
                      <span className="font-semibold text-[#010440] block">Schedule Scope</span>
                      <select
                        value={cloneScope}
                        onChange={(e) => setCloneScope(e.target.value as "CURRENT" | "ALL")}
                        className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-[4px] bg-white font-medium"
                      >
                        <option value="CURRENT">Current View ({textEditorScopeLabel})</option>
                        <option value="ALL">All 7 Divisions (Full Institute)</option>
                      </select>
                    </label>

                    <label className="space-y-1">
                      <span className="font-semibold text-[#010440] block">Target Mode</span>
                      <select
                        value={cloneMode}
                        onChange={(e) =>
                          setCloneMode(e.target.value as "REPLACE_SCOPE" | "APPEND_ONLY")
                        }
                        className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-[4px] bg-white font-medium"
                      >
                        <option value="REPLACE_SCOPE">Replace Target Draft Scope</option>
                        <option value="APPEND_ONLY">Append Missing Slots Only</option>
                      </select>
                    </label>
                  </div>

                  {textFeedback && (
                    <div
                      className={`p-3 rounded-[4px] border text-xs space-y-1 ${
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
                    className="px-3.5 py-2 rounded-[4px] border border-slate-200 hover:border-[#3B4FBF]/45 text-xs font-semibold text-slate-700 hover:bg-[#F6F8FA] btn-tactile"
                  >
                    Cancel
                  </button>
                  <button
                    type="button"
                    onClick={handleCloneSet}
                    disabled={cloning || !cloneSourceDate || !cloneTargetDate}
                    className="inline-flex items-center gap-1.5 px-4 py-2 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile disabled:opacity-60"
                  >
                    <Copy className="w-3.5 h-3.5" />
                    {cloning ? "Copying Set..." : "Copy Set to Date (Draft)"}
                  </button>
                </div>
              </div>
            )}
        </div>
      </SideDrawer>

      {/* Per-Wing Standard Time Slots & Wing Lunch Break Drawer */}
      <SideDrawer
        open={wingCfgOpen}
        onClose={() => setWingCfgOpen(false)}
        title="Wing Slots & Lunch Configuration"
        subtitle="Each wing keeps independent time slots and lunch break windows (never shared globally)"
        widthClass="max-w-lg"
      >
        <div className="space-y-5 text-xs">
          <div className="space-y-1">
            <span className="font-semibold text-[#010440] block">Active Wing / Campus</span>
            {user?.wing_restricted_campus_id ? (
              <div className="px-3 py-2 rounded-[4px] bg-[#F6F8FA] border border-slate-200 font-semibold text-[#010440]">
                {meta?.campuses.find((c) => c.id === (wingCfgCampusId || user.wing_restricted_campus_id))
                  ?.code || "Assigned Wing"} — Isolated Scope
              </div>
            ) : (
              <select
                value={wingCfgCampusId}
                onChange={(e) => {
                  const nextId = Number(e.target.value);
                  setWingCfgCampusId(nextId);
                  if (nextId > 0) void loadWingConfig(nextId);
                }}
                className="w-full px-3 py-2 text-xs border border-slate-200 rounded-[4px] bg-white font-semibold text-[#010440]"
              >
                {(meta?.campuses || []).map((c) => (
                  <option key={c.id} value={c.id}>
                    {c.code} — {c.name}
                  </option>
                ))}
              </select>
            )}
          </div>

          {wingCfgMsg && (
            <div
              className={`p-2.5 rounded-[4px] border text-xs font-medium ${
                wingCfgMsg.type === "ok"
                  ? "bg-[#99A637]/15 border-[#99A637]/40 text-[#010440]"
                  : "bg-rose-50 border-rose-200 text-rose-900"
              }`}
            >
              {wingCfgMsg.text}
            </div>
          )}

          {wingCfgLoading ? (
            <LoadingState label="Loading wing configuration..." compact />
          ) : (
            <>
              {/* Wing Standard Time Slots */}
              <div className="p-3.5 rounded-lg border border-slate-200 bg-white space-y-3">
                <div className="flex items-center justify-between gap-2">
                  <div className="flex items-center gap-1.5 font-bold text-[#010440]">
                    <Clock className="w-3.5 h-3.5 text-[#3B4FBF]" />
                    <span>Standard Wing Time Slots ({wingCfgSlots.length})</span>
                  </div>
                  <span className="text-[10px] font-semibold px-2 py-0.5 rounded bg-[#F6F8FA] border border-slate-200 text-slate-600">
                    Per-Wing Only
                  </span>
                </div>

                {wingCfgSlots.length === 0 ? (
                  <div className="p-2.5 rounded bg-[#F6F8FA] border border-dashed border-slate-200 text-slate-500 text-[11px]">
                    No fixed wing slots saved yet. Add your wing&apos;s class periods below so they appear cleanly in this wing&apos;s OCS matrix.
                  </div>
                ) : (
                  <div className="space-y-1.5 max-h-52 overflow-y-auto pr-1">
                    {wingCfgSlots.map((wts) => (
                      <div
                        key={wts.id}
                        className="flex items-center justify-between gap-2 px-2.5 py-1.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200"
                      >
                        <div className="flex items-center gap-2 min-w-0">
                          <span className="font-mono font-bold text-[#010440] tabular-nums">
                            {wts.time_key}
                          </span>
                          {wts.label && (
                            <span className="text-slate-600 truncate">· {wts.label}</span>
                          )}
                        </div>
                        <button
                          type="button"
                          disabled={wingCfgBusy}
                          onClick={() => void handleDeleteWingTimeSlot(wts.id)}
                          title="Remove this wing time slot"
                          className="p-1 rounded border border-slate-200 bg-white text-slate-500 hover:text-rose-700 hover:border-rose-300 btn-tactile disabled:opacity-50"
                        >
                          <Trash2 className="w-3.5 h-3.5" />
                        </button>
                      </div>
                    ))}
                  </div>
                )}

                <form onSubmit={handleAddWingTimeSlot} className="pt-2 border-t border-slate-100 space-y-2">
                  <div className="grid grid-cols-3 gap-2">
                    <label className="space-y-1">
                      <span className="text-[10px] font-semibold text-slate-600 block">Start</span>
                      <input
                        type="time"
                        value={newSlotStart}
                        onChange={(e) => setNewSlotStart(e.target.value)}
                        required
                        className="w-full px-2 py-1.5 text-xs border border-slate-200 rounded-[4px] tabular-nums"
                      />
                    </label>
                    <label className="space-y-1">
                      <span className="text-[10px] font-semibold text-slate-600 block">End</span>
                      <input
                        type="time"
                        value={newSlotEnd}
                        onChange={(e) => setNewSlotEnd(e.target.value)}
                        required
                        className="w-full px-2 py-1.5 text-xs border border-slate-200 rounded-[4px] tabular-nums"
                      />
                    </label>
                    <label className="space-y-1">
                      <span className="text-[10px] font-semibold text-slate-600 block">Label</span>
                      <input
                        type="text"
                        value={newSlotLabel}
                        onChange={(e) => setNewSlotLabel(e.target.value)}
                        placeholder="Slot 1"
                        className="w-full px-2 py-1.5 text-xs border border-slate-200 rounded-[4px]"
                      />
                    </label>
                  </div>
                  <button
                    type="submit"
                    disabled={wingCfgBusy}
                    className="w-full inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile disabled:opacity-60"
                  >
                    <Plus className="w-3.5 h-3.5" />
                    Add Time Slot to Wing
                  </button>
                </form>
              </div>

              {/* Wing Lunch Break */}
              <div className="p-3.5 rounded-lg border border-amber-200 bg-amber-50/40 space-y-3">
                <div className="flex items-center justify-between gap-2">
                  <div className="font-bold text-[#010440]">
                    Wing Lunch Break Window
                  </div>
                  <span className="text-[10px] font-semibold px-2 py-0.5 rounded bg-white border border-amber-300 text-amber-950">
                    {wingCfgIsOverride ? "Custom Wing Override" : "Using Default Policy"}
                  </span>
                </div>
                <p className="text-[11px] text-slate-600">
                  Only visible inside this wing&apos;s OCS matrix and printouts. Never leaks into other wings.
                </p>

                <div className="grid grid-cols-2 gap-2.5">
                  <label className="space-y-1">
                    <span className="text-[10px] font-semibold text-slate-700 block">Lunch Start</span>
                    <input
                      type="time"
                      value={wingCfgLunchStart}
                      onChange={(e) => setWingCfgLunchStart(e.target.value)}
                      className="w-full px-2.5 py-1.5 text-xs border border-slate-200 rounded-[4px] bg-white tabular-nums"
                    />
                  </label>
                  <label className="space-y-1">
                    <span className="text-[10px] font-semibold text-slate-700 block">Lunch End</span>
                    <input
                      type="time"
                      value={wingCfgLunchEnd}
                      onChange={(e) => setWingCfgLunchEnd(e.target.value)}
                      className="w-full px-2.5 py-1.5 text-xs border border-slate-200 rounded-[4px] bg-white tabular-nums"
                    />
                  </label>
                </div>

                <div className="flex flex-wrap items-center justify-end gap-2 pt-1">
                  {wingCfgIsOverride && (
                    <button
                      type="button"
                      disabled={wingCfgBusy}
                      onClick={() => void handleSaveWingLunch(true)}
                      className="px-3 py-1.5 rounded-[4px] border border-slate-200 bg-white hover:border-[#3B4FBF]/45 text-xs font-semibold text-slate-700 btn-tactile disabled:opacity-60"
                    >
                      Use Default
                    </button>
                  )}
                  <button
                    type="button"
                    disabled={wingCfgBusy}
                    onClick={() => void handleSaveWingLunch(false)}
                    className="px-3.5 py-1.5 rounded-[4px] border-0 bg-[#010440] hover:bg-[#3B4FBF] text-white text-xs font-semibold btn-tactile disabled:opacity-60"
                  >
                    Save Wing Lunch
                  </button>
                </div>
              </div>
            </>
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
              className="card-clean rounded-md bg-white max-w-md w-full overflow-hidden text-xs"
              onClick={(e) => e.stopPropagation()}
            >
              <div className="px-4 py-3 bg-[#010440] text-white flex items-center justify-between gap-2">
                <div>
                  <h3 className="text-sm font-bold">
                    {inspectingCol.room_no} — Room Details
                  </h3>
                  <p className="text-[11px] text-[#CCD3D9]/85">
                    {inspectingCol.building_code} · {inspectingCol.floor_label || "Unassigned Floor"}
                  </p>
                </div>
                <button
                  type="button"
                  onClick={() => setInspectingCol(null)}
                  className="p-1 rounded-[4px] border border-white/25 hover:border-white !text-white"
                >
                  <X className="w-4 h-4" />
                </button>
              </div>

              <div className="p-4 space-y-3">
                <div className="grid grid-cols-2 gap-2.5">
                  <div className="p-2.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200">
                    <div className="text-[10px] uppercase font-bold text-[#4B71BF]">Campus / Wing</div>
                    <div className="font-bold text-[#010440] mt-0.5">
                      {inspectingCol.campus_code || "—"}
                    </div>
                  </div>
                  <div className="p-2.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200">
                    <div className="text-[10px] uppercase font-bold text-[#4B71BF]">OCS Division</div>
                    <div className="font-bold text-[#010440] mt-0.5 truncate">
                      {inspectingCol.ocs_division_name || inspectingCol.ocs_division_code || "—"}
                    </div>
                  </div>
                  <div className="p-2.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200">
                    <div className="text-[10px] uppercase font-bold text-[#4B71BF]">Building &amp; Floor</div>
                    <div className="font-bold text-[#010440] mt-0.5">
                      {inspectingCol.building_name || inspectingCol.building_code} ·{" "}
                      {inspectingCol.floor_label || "—"}
                    </div>
                  </div>
                  <div className="p-2.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200">
                    <div className="text-[10px] uppercase font-bold text-[#4B71BF]">Room Type</div>
                    <div className="font-bold text-[#010440] mt-0.5">
                      {roomTypeNameByCode.get(inspectingCol.room_type) || inspectingCol.room_type}{" "}
                      <span className="text-[10px] font-mono text-slate-500">
                        ({inspectingCol.room_type})
                      </span>
                    </div>
                  </div>
                  <div className="p-2.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200">
                    <div className="text-[10px] uppercase font-bold text-[#4B71BF]">Primary Batch</div>
                    <div className="font-bold text-[#010440] mt-0.5 truncate">
                      {inspectingCol.primary_batch || "—"}
                    </div>
                  </div>
                  <div className="p-2.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200">
                    <div className="text-[10px] uppercase font-bold text-[#4B71BF]">Class Label</div>
                    <div className="font-bold text-[#010440] mt-0.5">
                      {inspectingCol.primary_class || "—"}
                    </div>
                  </div>
                </div>

                <div className="p-2.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200 space-y-1.5">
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
                    <div className="text-slate-500">No floor incharge linked yet.</div>
                  )}
                </div>

                <div className="flex items-center justify-between pt-2 border-t border-slate-200">
                  <div className="text-slate-600 tabular-nums">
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
                        className="px-2.5 py-1.5 rounded-[4px] border border-slate-200 hover:border-[#3B4FBF]/45 font-semibold text-[#010440]"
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
                      className="inline-flex items-center gap-1 px-3 py-1.5 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] !text-white font-semibold"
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
            className="card-clean rounded-md bg-white max-w-md w-full overflow-hidden text-xs"
            onClick={(e) => e.stopPropagation()}
          >
            <div className="px-4 py-3 bg-[#010440] text-white flex items-center justify-between gap-2">
              <div>
                <h3 className="text-sm font-bold">Schedule Table Overview</h3>
                <p className="text-[11px] text-[#CCD3D9]/85">
                  OCS Matrix Details for {scheduleDate}
                </p>
              </div>
              <button
                type="button"
                onClick={() => setTableInfoOpen(false)}
                className="p-1 rounded-[4px] border border-white/25 hover:border-white !text-white"
              >
                <X className="w-4 h-4" />
              </button>
            </div>

            <div className="p-4 space-y-3">
              <div className="grid grid-cols-2 gap-2.5 tabular-nums">
                <div className="p-2.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200">
                  <div className="text-[10px] uppercase font-bold text-[#4B71BF]">Total Slots</div>
                  <div className="text-base font-bold text-[#010440]">
                    {matrix?.slots.length || 0}
                  </div>
                </div>
                <div className="p-2.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200">
                  <div className="text-[10px] uppercase font-bold text-[#4B71BF]">Rooms Shown</div>
                  <div className="text-base font-bold text-[#010440]">
                    {visibleColumns.length} / {matrix?.columns.length || 0}
                  </div>
                </div>
                <div className="p-2.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200">
                  <div className="text-[10px] uppercase font-bold text-[#4B71BF]">Time Windows</div>
                  <div className="text-base font-bold text-[#010440]">
                    {matrix?.time_rows.length || 0}
                  </div>
                </div>
                <div className="p-2.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200">
                  <div className="text-[10px] uppercase font-bold text-[#4B71BF]">Clashes / Edits</div>
                  <div className="text-base font-bold text-[#010440]">
                    {clashCount} clash ·{" "}
                    {matrix?.publication_meta?.unpublished_changes_count || 0} draft/edited
                  </div>
                </div>
              </div>

              <div className="p-3 rounded-[4px] bg-[#F6F8FA] border border-slate-200 space-y-2.5">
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
                  className="px-3 py-1.5 rounded-[4px] border-0 bg-[#010440] !text-white text-xs font-semibold"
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
              className="pointer-events-none fixed z-50 w-72 rounded-md bg-white border border-slate-300 shadow-xl overflow-hidden text-xs"
            >
              <div className="px-3 py-2 bg-[#010440] text-white flex items-center justify-between gap-2">
                <span className="font-bold">General Schedule Info</span>
                <span className="text-[10px] font-mono text-[#CCD3D9]">{scheduleDate}</span>
              </div>
              <div className="p-2.5 space-y-2 text-[11px]">
                <div className="grid grid-cols-2 gap-1.5 tabular-nums">
                  <div className="px-2 py-1 rounded bg-[#F6F8FA] border border-slate-200">
                    <span className="text-slate-500">Total Slots:</span>{" "}
                    <strong className="text-[#010440]">{matrix?.slots.length || 0}</strong>
                  </div>
                  <div className="px-2 py-1 rounded bg-[#F6F8FA] border border-slate-200">
                    <span className="text-slate-500">Rooms:</span>{" "}
                    <strong className="text-[#010440]">
                      {visibleColumns.length}/{matrix?.columns.length || 0}
                    </strong>
                  </div>
                  <div className="px-2 py-1 rounded bg-[#F6F8FA] border border-slate-200">
                    <span className="text-slate-500">Windows:</span>{" "}
                    <strong className="text-[#010440]">{matrix?.time_rows.length || 0}</strong>
                  </div>
                  <div className="px-2 py-1 rounded bg-[#F6F8FA] border border-slate-200">
                    <span className="text-slate-500">Clashes:</span>{" "}
                    <strong className={clashCount > 0 ? "text-rose-700" : "text-[#010440]"}>
                      {clashCount}
                    </strong>
                  </div>
                </div>
                <div className="text-[10px] text-slate-500 border-t border-slate-100 pt-1.5">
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
            className="pointer-events-none fixed z-50 w-72 rounded-md bg-white border border-slate-300 shadow-xl overflow-hidden text-xs"
          >
            <div className="px-3 py-2 bg-[#010440] text-white flex items-center justify-between gap-2">
              <div className="min-w-0">
                <div className="font-bold truncate">{c.room_no} — General Info</div>
                <div className="text-[10px] text-[#CCD3D9] truncate">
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
                  <span className="text-slate-500 block text-[9px] uppercase">Division</span>
                  <strong className="text-[#010440]">
                    {c.ocs_division_name || c.ocs_division_code || "—"}
                  </strong>
                </div>
                <div className="px-2 py-1 rounded bg-[#F6F8FA] border border-slate-200 truncate">
                  <span className="text-slate-500 block text-[9px] uppercase">Room Type</span>
                  <strong className="text-[#010440]">
                    {roomTypeNameByCode.get(c.room_type) || c.room_type}
                  </strong>
                </div>
                <div className="px-2 py-1 rounded bg-[#F6F8FA] border border-slate-200 truncate">
                  <span className="text-slate-500 block text-[9px] uppercase">Primary Batch</span>
                  <strong className="text-[#010440]">{c.primary_batch || "—"}</strong>
                </div>
                <div className="px-2 py-1 rounded bg-[#F6F8FA] border border-slate-200 truncate">
                  <span className="text-slate-500 block text-[9px] uppercase">Class Label</span>
                  <strong className="text-[#010440]">{c.primary_class || "—"}</strong>
                </div>
              </div>
              {flView && flView.floor_incharges.length > 0 && (
                <div className="px-2 py-1 rounded bg-[#99A637]/10 border border-[#99A637]/30 text-[10px] text-[#010440] truncate">
                  <span className="font-bold">Floor Incharge:</span>{" "}
                  {flView.floor_incharges.map((fi) => fi.name).join(", ")}
                </div>
              )}
              <div className="text-[10px] text-slate-500 border-t border-slate-100 pt-1">
                Click <strong>?</strong> for full room modal details.
              </div>
            </div>
          </div>
        );
      })()}

      <ConfirmActionModal
        open={deleteConfirmOpen}
        title={
          (quickDeleteSlot || editingSlot)
            ? `Delete OCS Slot #${(quickDeleteSlot || editingSlot)!.id}?`
            : "Delete OCS Slot?"
        }
        description="Confirm removal of this timetable slot from the OCS matrix and linked Faculty DPR for this date."
        details={
          (quickDeleteSlot || editingSlot)
            ? `${(quickDeleteSlot || editingSlot)!.start_time}–${(quickDeleteSlot || editingSlot)!.end_time} · ${(quickDeleteSlot || editingSlot)!.batch_display || (quickDeleteSlot || editingSlot)!.task_type} · ${(quickDeleteSlot || editingSlot)!.room_no || "Unassigned Room"}`
            : undefined
        }
        safetyNote="If this slot was already published, the assigned teacher receives a direct slot-removal alert."
        confirmLabel="Confirm Delete Slot"
        tone="danger"
        busy={saving}
        onCancel={() => {
          setDeleteConfirmOpen(false);
          setQuickDeleteSlot(null);
        }}
        onConfirm={async () => {
          await deleteSlot(quickDeleteSlot || editingSlot);
          setDeleteConfirmOpen(false);
        }}
      />
    </AppShell>
  );
}
