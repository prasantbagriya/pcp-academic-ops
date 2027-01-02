"use client";

import Link from "next/link";
import { useEffect, useMemo, useState } from "react";
import { useRouter } from "next/navigation";
import { AlertTriangle, ArrowLeft, CalendarRange, CheckCircle2, Clock, ExternalLink, Loader2, Pencil, Plus, Trash2 } from "lucide-react";
import { SideDrawer } from "@/components/SideDrawer";
import { ApiError, apiRequest, IS_STATIC_EXPORT, navigateClientHref } from "@/lib/api";
import {
  canAdjustConflictRef,
  fetchConflictSlotTarget,
  type ConflictTargetRef,
} from "@/lib/clashTarget";
import { getTodayIstYmd, isSlotStartedIst, shiftDateYmd } from "@/lib/dateIst";
import { formatDurationMinutes } from "@/lib/formatDuration";
import { userHasPermission } from "@/lib/useAuthGuard";
import type {
  AcademicCalendarDayItem,
  AuthUser,
  BootstrapData,
  ClashDetails,
  DprTaskItem,
  DspLectureOption,
  OcsSlotItem,
  RoomBreakSlotItem,
  TaskType,
  WingTimeSlotItem,
} from "@/lib/types";

export interface SlotFormDrawerProps {
  open: boolean;
  onClose: () => void;
  meta: BootstrapData | null;
  scheduleDate: string;
  user: AuthUser | null;
  editingSlot?: OcsSlotItem | null;
  editingDprTask?: DprTaskItem | null;
  hideGridNavigation?: boolean;
  presetDivisionId?: number | null;
  presetCampusId?: number | null;
  presetBuildingId?: number | null;
  presetRoomId?: number | null;
  presetTimeKey?: string | null;
  presetFacultyId?: number | null;
  presetBatchDisplay?: string | null;
  presetTaskType?: TaskType | null;
  wingTimeSlots?: WingTimeSlotItem[];
  roomBreaks?: RoomBreakSlotItem[];
  onRoomBreaksChanged?: () => Promise<void> | void;
  onSaved: (message: string) => Promise<void> | void;
  onRequestDelete?: (slot: OcsSlotItem) => void;
}

const FALLBACK_TASK_TYPES = [
  { code: "OFFLINE_CLASS", name: "Class", scope: "OCS", color: "#E0E7FF" },
  { code: "VIDEO_RECORDING", name: "Recording", scope: "ALL", color: "#ECF2C8" },
  { code: "SMTP", name: "SMTP", scope: "ALL", color: "#DDF4FF" },
  { code: "AJC", name: "AJC", scope: "ALL", color: "#EFE4FF" },
  { code: "TPF", name: "TPF", scope: "ALL", color: "#DCFCE7" },
  { code: "DOUBT_CLEARING", name: "Doubt Clearing (DC)", scope: "ALL", color: "#CCFBF1" },
  { code: "SMDP", name: "SMDP", scope: "ALL", color: "#E2E8F0" },
  { code: "OTHER_DUTY", name: "Other Duty (SSM)", scope: "ALL", color: "#E8EEF7" },
  { code: "TRANSIT", name: "Transit", scope: "ALL", color: "#F1F5F9" },
  { code: "SELF_REPORTING", name: "Biometric SR", scope: "ALL", color: "#E0F2FE" },
  { code: "LUNCH_BREAK", name: "Lunch Break", scope: "ALL", color: "#FEF3C7" },
  { code: "ROOM_BREAK", name: "Room Break", scope: "ALL", color: "#FDE68A" },
];

function hhmmToMinutes(hhmm: string): number {
  const [h, m] = hhmm.split(":").map(Number);
  return (h || 0) * 60 + (m || 0);
}

function addMinutesToHhmm(hhmm: string, deltaMinutes: number): string {
  const total = Math.max(0, Math.min(23 * 60 + 59, hhmmToMinutes(hhmm) + deltaMinutes));
  const h = Math.floor(total / 60);
  const m = total % 60;
  return `${String(h).padStart(2, "0")}:${String(m).padStart(2, "0")}`;
}

function getWingDefaultPeriodMinutes(meta: BootstrapData | null, campusId?: number | null): number {
  const campus = campusId ? meta?.campuses?.find((c) => c.id === campusId) : undefined;
  const raw = campus?.effective_default_period_minutes ?? meta?.default_period_minutes ?? 80;
  return Math.max(20, Math.min(240, Number(raw) || 80));
}

function resolveInitialFormValues(
  meta: BootstrapData,
  props: Pick<
    SlotFormDrawerProps,
    | "editingSlot"
    | "editingDprTask"
    | "presetDivisionId"
    | "presetCampusId"
    | "presetBuildingId"
    | "presetRoomId"
    | "presetTimeKey"
    | "presetFacultyId"
    | "presetBatchDisplay"
    | "presetTaskType"
    | "wingTimeSlots"
  >
) {
  const { editingSlot, editingDprTask } = props;
  if (editingSlot) {
    const fallbackDiv =
      !editingSlot.ocs_division_id && editingSlot.campus_id
        ? meta.ocs_divisions.find((d) => d.campus_id === editingSlot.campus_id)?.id || 0
        : 0;
    return {
      divisionId: editingSlot.ocs_division_id || fallbackDiv,
      buildingId: editingSlot.building_id,
      roomId: editingSlot.room_id || 0,
      facultyId: editingSlot.faculty_id ? String(editingSlot.faculty_id) : "",
      batchId: editingSlot.batch_id || 0,
      batch: editingSlot.batch_display || "",
      shortLabel: editingSlot.short_class_label || "",
      subject: editingSlot.subject || "",
      topicName: editingSlot.topic_name || "",
      plannedLectureId: editingSlot.planned_dsp_lecture_id || 0,
      substituteFacultyId: editingSlot.substitute_faculty_id
        ? String(editingSlot.substitute_faculty_id)
        : "",
      isSelfStudy: Boolean(editingSlot.is_self_study),
      taskType: editingSlot.task_type,
      execCampusId: String(editingSlot.execution_campus_id || editingSlot.campus_id),
      startTime: editingSlot.start_time,
      endTime: editingSlot.end_time,
    };
  }
  if (editingDprTask) {
    const taskCampusId = editingDprTask.campus_id || props.presetCampusId || meta.campuses[0]?.id || 0;
    const matchedDiv =
      meta.ocs_divisions.find((d) => d.campus_id === taskCampusId) || meta.ocs_divisions[0];
    return {
      divisionId: matchedDiv?.id || 0,
      buildingId: editingDprTask.building_id || 0,
      roomId: editingDprTask.room_id || 0,
      facultyId: editingDprTask.faculty_id
        ? String(editingDprTask.faculty_id)
        : props.presetFacultyId
          ? String(props.presetFacultyId)
          : "",
      batchId: editingDprTask.batch_id || 0,
      batch: editingDprTask.batch_display || "",
      shortLabel: editingDprTask.short_class_label || "",
      subject: editingDprTask.subject || "",
      topicName: editingDprTask.topic_name || "",
      plannedLectureId: editingDprTask.planned_dsp_lecture_id || 0,
      substituteFacultyId: editingDprTask.substitute_faculty_id
        ? String(editingDprTask.substitute_faculty_id)
        : "",
      isSelfStudy: Boolean(editingDprTask.is_self_study),
      taskType: editingDprTask.task_type,
      execCampusId: String(editingDprTask.credit_campus_id || taskCampusId || ""),
      startTime: editingDprTask.start_time,
      endTime: editingDprTask.end_time,
    };
  }

  const presetRoomObj = props.presetRoomId
    ? meta.rooms.find((r) => r.id === props.presetRoomId)
    : undefined;
  const presetFacObj = props.presetFacultyId
    ? meta.faculty.find((f) => f.id === props.presetFacultyId)
    : undefined;
  const preferredCampusId =
    props.presetCampusId || presetRoomObj?.campus_id || presetFacObj?.home_campus_id || null;
  const matchedDiv =
    (props.presetDivisionId
      ? meta.ocs_divisions.find((d) => d.id === props.presetDivisionId)
      : undefined) ||
    (preferredCampusId
      ? meta.ocs_divisions.find((d) => d.campus_id === preferredCampusId)
      : undefined) ||
    meta.ocs_divisions[0];

  const activeCampusId = matchedDiv?.campus_id || preferredCampusId || meta.campuses[0]?.id || 0;
  const divBuildings = meta.buildings.filter((b) => b.campus_id === activeCampusId);
  const divRooms = meta.rooms.filter((r) => r.campus_id === activeCampusId);
  const defaultRoom = presetRoomObj || divRooms[0];
  const nextType: TaskType = props.presetTaskType || "OFFLINE_CLASS";
  const nextIsBreak = nextType === "LUNCH_BREAK" || nextType === "ROOM_BREAK";

  const cleanBatch = props.presetBatchDisplay?.trim() || "";
  const matchedBatch = cleanBatch
    ? (meta.batches || []).find(
        (b) => b.campus_id === activeCampusId && b.name.toLowerCase() === cleanBatch.toLowerCase()
      )
    : undefined;

  const wingDefaultPeriod = getWingDefaultPeriodMinutes(meta, activeCampusId);
  const defaultPeriodEnd = addMinutesToHhmm("08:00", wingDefaultPeriod);
  const activeWingSlots = (props.wingTimeSlots && props.wingTimeSlots.length > 0
    ? props.wingTimeSlots
    : meta.wing_time_slots || []
  ).filter((w) => w.campus_id === activeCampusId);
  const hasPresetMatch =
    Boolean(props.presetTimeKey && props.presetTimeKey.includes("-")) &&
    (nextIsBreak ||
      activeWingSlots.length === 0 ||
      activeWingSlots.some((w) => w.time_key === props.presetTimeKey));
  const [startTime, endTime] = hasPresetMatch && props.presetTimeKey
    ? props.presetTimeKey.split("-")
    : nextType === "LUNCH_BREAK"
      ? ["13:00", "13:40"]
      : activeWingSlots.length > 0
        ? [activeWingSlots[0].start_time, activeWingSlots[0].end_time]
        : ["08:00", defaultPeriodEnd];

  return {
    divisionId: matchedDiv?.id || 0,
    buildingId: props.presetBuildingId || defaultRoom?.building_id || divBuildings[0]?.id || 0,
    roomId: nextIsBreak ? (nextType === "ROOM_BREAK" ? props.presetRoomId || 0 : 0) : props.presetRoomId || defaultRoom?.id || 0,
    facultyId: nextType === "ROOM_BREAK" ? "" : props.presetFacultyId ? String(props.presetFacultyId) : "",
    batchId: nextIsBreak ? 0 : matchedBatch?.id || 0,
    batch:
      nextIsBreak
        ? cleanBatch
        : matchedBatch?.name || cleanBatch,
    shortLabel:
      nextIsBreak
        ? ""
        : matchedBatch?.short_class_label ||
          (matchedDiv?.stream === "JEE" ? "11th JEE" : matchedDiv ? "11th NEET" : ""),
    subject: !nextIsBreak && presetFacObj?.subject ? presetFacObj.subject : "",
    topicName: "",
    plannedLectureId: 0,
    substituteFacultyId: "",
    isSelfStudy: false,
    taskType: nextType,
    execCampusId: activeCampusId ? String(activeCampusId) : "",
    startTime,
    endTime,
  };
}

interface SlotFormDraft {
  divisionId: number;
  buildingId: number;
  roomId: number;
  facultyId: string;
  batchId: number;
  batch: string;
  shortLabel: string;
  subject: string;
  topicName: string;
  plannedLectureId: number;
  substituteFacultyId: string;
  isSelfStudy: boolean;
  taskType: TaskType;
  execCampusId: string;
  startTime: string;
  endTime: string;
  effectiveDate: string;
  allowClash: boolean;
  changeReason: string;
}

interface ConflictStackFrame {
  editingSlot: OcsSlotItem | null;
  editingDprTask: DprTaskItem | null;
  scheduleDate: string;
  savedDraft: SlotFormDraft | null;
  label: string;
  clashRefreshNonce: number;
  notice: string | null;
}

export function SlotFormDrawer(props: SlotFormDrawerProps) {
  const { open, meta, scheduleDate, editingSlot = null, editingDprTask = null } = props;
  const rootResetKey = [
    editingSlot ? `edit-${editingSlot.id}` : editingDprTask ? `edit-dpr-${editingDprTask.id}` : "create",
    scheduleDate,
    props.presetDivisionId ?? "",
    props.presetCampusId ?? "",
    props.presetBuildingId ?? "",
    props.presetRoomId ?? "",
    props.presetTimeKey ?? "",
    props.presetFacultyId ?? "",
    props.presetBatchDisplay ?? "",
    props.presetTaskType ?? "",
  ].join("|");

  if (!open || !meta) {
    return (
      <SideDrawer open={false} onClose={props.onClose} title="Add Slot" subtitle={scheduleDate} widthClass="max-w-2xl">
        {null}
      </SideDrawer>
    );
  }

  return <SlotFormDrawerSession key={rootResetKey} {...props} meta={meta} />;
}

function SlotFormDrawerSession(props: SlotFormDrawerProps & { meta: BootstrapData }) {
  const { open, onClose, meta, scheduleDate, editingSlot = null, editingDprTask = null } = props;
  const rootLabel = editingSlot
    ? `Slot #${editingSlot.id}`
    : editingDprTask
      ? `Slot #${editingDprTask.id}`
      : "New Slot";

  const [frames, setFrames] = useState<ConflictStackFrame[]>(() => [
    {
      editingSlot,
      editingDprTask,
      scheduleDate,
      savedDraft: null,
      label: rootLabel,
      clashRefreshNonce: 0,
      notice: null,
    },
  ]);
  const [frameSeq, setFrameSeq] = useState(0);

  const activeFrame = frames[frames.length - 1];
  const parentFrame = frames.length > 1 ? frames[frames.length - 2] : null;
  const isNested = frames.length > 1;

  const activeDiv = useMemo(() => {
    if (activeFrame.editingSlot?.ocs_division_id) {
      return meta.ocs_divisions.find((d) => d.id === activeFrame.editingSlot?.ocs_division_id) || meta.ocs_divisions[0] || null;
    }
    if (activeFrame.editingDprTask?.campus_id) {
      return meta.ocs_divisions.find((d) => d.campus_id === activeFrame.editingDprTask?.campus_id) || meta.ocs_divisions[0] || null;
    }
    if (!isNested && props.presetDivisionId) {
      return meta.ocs_divisions.find((d) => d.id === props.presetDivisionId) || meta.ocs_divisions[0] || null;
    }
    const preferredCampus =
      (!isNested ? props.presetCampusId : null) ||
      (!isNested && props.presetFacultyId
        ? meta.faculty.find((f) => f.id === props.presetFacultyId)?.home_campus_id
        : null);
    if (preferredCampus) {
      return meta.ocs_divisions.find((d) => d.campus_id === preferredCampus) || meta.ocs_divisions[0] || null;
    }
    return meta.ocs_divisions[0] || null;
  }, [meta, activeFrame.editingSlot, activeFrame.editingDprTask, isNested, props.presetDivisionId, props.presetCampusId, props.presetFacultyId]);

  function handlePushConflict(
    target: { kind: "ocs"; slot: OcsSlotItem; scheduleDate: string } | { kind: "dpr"; task: DprTaskItem; scheduleDate: string },
    currentDraft: SlotFormDraft,
    currentLabel: string
  ) {
    const nextSlot = target.kind === "ocs" ? target.slot : null;
    const nextTask = target.kind === "dpr" ? target.task : null;
    if (
      (nextSlot && activeFrame.editingSlot?.id === nextSlot.id) ||
      (nextTask && activeFrame.editingDprTask?.id === nextTask.id)
    ) {
      return;
    }
    const nextLabel = nextSlot
      ? `Slot #${nextSlot.id}${nextSlot.faculty_code ? ` (${nextSlot.faculty_code})` : ""}`
      : `Slot #${nextTask?.id}${nextTask?.faculty_code ? ` (${nextTask.faculty_code})` : ""}`;
    setFrames((prev) => {
      const updated = [...prev];
      const topIdx = updated.length - 1;
      updated[topIdx] = {
        ...updated[topIdx],
        savedDraft: currentDraft,
        label: currentLabel,
        notice: null,
      };
      updated.push({
        editingSlot: nextSlot,
        editingDprTask: nextTask,
        scheduleDate: target.scheduleDate || activeFrame.scheduleDate,
        savedDraft: null,
        label: nextLabel,
        clashRefreshNonce: 0,
        notice: null,
      });
      return updated;
    });
    setFrameSeq((s) => s + 1);
  }

  function handlePopBack(notice: string | null = null) {
    setFrames((prev) => {
      if (prev.length <= 1) return prev;
      const next = prev.slice(0, -1);
      const topIdx = next.length - 1;
      next[topIdx] = {
        ...next[topIdx],
        clashRefreshNonce: next[topIdx].clashRefreshNonce + 1,
        notice,
      };
      return next;
    });
    setFrameSeq((s) => s + 1);
  }

  const drawerTitle = isNested
    ? `Adjust Conflicting ${activeFrame.editingSlot ? `Slot #${activeFrame.editingSlot.id}` : `Slot #${activeFrame.editingDprTask?.id}`}`
    : activeFrame.editingSlot
      ? `Edit Slot #${activeFrame.editingSlot.id}`
      : activeFrame.editingDprTask
        ? `Edit Slot #${activeFrame.editingDprTask.id}`
        : "Add Slot";

  return (
    <SideDrawer
      open={Boolean(open && meta)}
      onClose={onClose}
      title={drawerTitle}
      subtitle={
        activeDiv
          ? `${activeDiv.name} · ${activeFrame.scheduleDate}`
          : activeFrame.scheduleDate
      }
      widthClass="max-w-2xl"
    >
      <SlotFormDrawerInner
        key={`frame-${frames.length}-${frameSeq}-${activeFrame.editingSlot?.id ?? activeFrame.editingDprTask?.id ?? "new"}`}
        {...props}
        scheduleDate={activeFrame.scheduleDate}
        editingSlot={activeFrame.editingSlot}
        editingDprTask={activeFrame.editingDprTask}
        presetDivisionId={isNested ? undefined : props.presetDivisionId}
        presetCampusId={isNested ? undefined : props.presetCampusId}
        presetBuildingId={isNested ? undefined : props.presetBuildingId}
        presetRoomId={isNested ? undefined : props.presetRoomId}
        presetTimeKey={isNested ? undefined : props.presetTimeKey}
        presetFacultyId={isNested ? undefined : props.presetFacultyId}
        presetBatchDisplay={isNested ? undefined : props.presetBatchDisplay}
        presetTaskType={isNested ? undefined : props.presetTaskType}
        initialDraft={activeFrame.savedDraft}
        clashRefreshNonce={activeFrame.clashRefreshNonce}
        isNestedConflict={isNested}
        nestedDepth={frames.length - 1}
        parentFrameLabel={parentFrame?.label ?? null}
        nestedNotice={activeFrame.notice}
        onPopBack={() => handlePopBack(null)}
        onNestedSaved={async (msg) => {
          await props.onSaved(msg);
          const adjustedLabel = activeFrame.label;
          handlePopBack(`${adjustedLabel} updated — clashes re-checked.`);
        }}
        onPushConflict={handlePushConflict}
        onRequestDelete={isNested ? undefined : props.onRequestDelete}
      />
    </SideDrawer>
  );
}

const WEEKDAY_OPTIONS: Array<{ iso: number; label: string }> = [
  { iso: 1, label: "Mon" },
  { iso: 2, label: "Tue" },
  { iso: 3, label: "Wed" },
  { iso: 4, label: "Thu" },
  { iso: 5, label: "Fri" },
  { iso: 6, label: "Sat" },
  { iso: 7, label: "Sun" },
];

function computeMatchingDates(fromYmd: string, toYmd: string, weekdays: number[]): { dates: string[]; truncated: boolean; rangeTooWide: boolean } {
  if (!fromYmd || !toYmd || fromYmd > toYmd || weekdays.length === 0) {
    return { dates: [], truncated: false, rangeTooWide: false };
  }
  const [fy, fm, fd] = fromYmd.split("-").map(Number);
  const [ty, tm, td] = toYmd.split("-").map(Number);
  if (!fy || !fm || !fd || !ty || !tm || !td) {
    return { dates: [], truncated: false, rangeTooWide: false };
  }
  const start = new Date(Date.UTC(fy, fm - 1, fd));
  const end = new Date(Date.UTC(ty, tm - 1, td));
  const diffDays = Math.round((end.getTime() - start.getTime()) / (24 * 60 * 60 * 1000));
  if (diffDays > 60) {
    return { dates: [], truncated: false, rangeTooWide: true };
  }
  const out: string[] = [];
  let truncated = false;
  for (let i = 0; i <= diffDays; i++) {
    const cur = new Date(start.getTime() + i * 24 * 60 * 60 * 1000);
    const utcDay = cur.getUTCDay();
    const iso = utcDay === 0 ? 7 : utcDay;
    if (weekdays.includes(iso)) {
      if (out.length >= 31) {
        truncated = true;
        break;
      }
      out.push(cur.toISOString().slice(0, 10));
    }
  }
  return { dates: out, truncated, rangeTooWide: false };
}

interface SlotFormDrawerInnerProps extends SlotFormDrawerProps {
  meta: BootstrapData;
  initialDraft?: SlotFormDraft | null;
  clashRefreshNonce?: number;
  isNestedConflict?: boolean;
  nestedDepth?: number;
  parentFrameLabel?: string | null;
  nestedNotice?: string | null;
  onPopBack?: () => void;
  onNestedSaved?: (msg: string) => Promise<void>;
  onPushConflict?: (
    target: { kind: "ocs"; slot: OcsSlotItem; scheduleDate: string } | { kind: "dpr"; task: DprTaskItem; scheduleDate: string },
    currentDraft: SlotFormDraft,
    currentLabel: string
  ) => void;
}

function SlotFormDrawerInner(props: SlotFormDrawerInnerProps) {
  const {
    onClose,
    meta,
    scheduleDate,
    user,
    editingSlot = null,
    editingDprTask = null,
    hideGridNavigation = false,
    wingTimeSlots = [],
    roomBreaks = [],
    onRoomBreaksChanged,
    onSaved,
    onRequestDelete,
    initialDraft = null,
    clashRefreshNonce = 0,
    isNestedConflict = false,
    nestedDepth = 0,
    parentFrameLabel = null,
    nestedNotice = null,
    onPopBack,
    onNestedSaved,
    onPushConflict,
  } = props;
  const router = useRouter();
  const canUseOcsApi = userHasPermission(user, "ocs_scheduler");
  const canManageDprApi = userHasPermission(user, "faculty_dpr");
  const ocsSaveBlocked = Boolean(editingSlot && !canUseOcsApi);
  const initial = useMemo(() => resolveInitialFormValues(meta, props), [meta, props]);

  const [formDivisionId, setFormDivisionId] = useState<number>(initialDraft?.divisionId ?? initial.divisionId);
  const [formBuildingId, setFormBuildingId] = useState<number>(initialDraft?.buildingId ?? initial.buildingId);
  const [formRoomId, setFormRoomId] = useState<number>(initialDraft?.roomId ?? initial.roomId);
  const [formFacultyId, setFormFacultyId] = useState<string>(initialDraft?.facultyId ?? initial.facultyId);
  const [formBatchId, setFormBatchId] = useState<number>(initialDraft?.batchId ?? initial.batchId);
  const [formBatch, setFormBatch] = useState<string>(initialDraft?.batch ?? initial.batch);
  const [formShortLabel, setFormShortLabel] = useState<string>(initialDraft?.shortLabel ?? initial.shortLabel);
  const [formSubject, setFormSubject] = useState<string>(initialDraft?.subject ?? initial.subject);
  const [formTopicName, setFormTopicName] = useState<string>(initialDraft?.topicName ?? initial.topicName);
  const [formPlannedLectureId, setFormPlannedLectureId] = useState<number>(initialDraft?.plannedLectureId ?? initial.plannedLectureId);
  const todayIst = useMemo(() => getTodayIstYmd(), []);
  const defaultMultiFrom = scheduleDate >= todayIst ? scheduleDate : todayIst;
  const [effectiveDate, setEffectiveDate] = useState<string>(initialDraft?.effectiveDate ?? scheduleDate);
  const [planMode, setPlanMode] = useState<"single" | "multi">("single");
  const [multiFrom, setMultiFrom] = useState<string>(defaultMultiFrom);
  const [multiTo, setMultiTo] = useState<string>(() => shiftDateYmd(defaultMultiFrom, 6));
  const [multiWeekdays, setMultiWeekdays] = useState<number[]>([1, 2, 3, 4, 5, 6]);
  const [autoSequenceLectures, setAutoSequenceLectures] = useState<boolean>(true);
  const [datedWingSlots, setDatedWingSlots] = useState<WingTimeSlotItem[] | null>(null);
  const [dspLectures, setDspLectures] = useState<DspLectureOption[]>([]);
  const [dspLecturesLoading, setDspLecturesLoading] = useState<boolean>(false);
  const [bulkResult, setBulkResult] = useState<{
    message: string;
    created_count: number;
    skipped_count: number;
    created: Array<{ date: string; topic_name?: string | null }>;
    skipped: Array<{ date: string; reason_code?: string; reason: string }>;
  } | null>(null);
  const [formSubstituteFacultyId, setFormSubstituteFacultyId] = useState<string>(
    initialDraft?.substituteFacultyId ?? initial.substituteFacultyId
  );
  const [formIsSelfStudy, setFormIsSelfStudy] = useState<boolean>(initialDraft?.isSelfStudy ?? initial.isSelfStudy);
  const [formTaskType, setFormTaskType] = useState<TaskType>(initialDraft?.taskType ?? initial.taskType);
  const [formExecCampusId, setFormExecCampusId] = useState<string>(initialDraft?.execCampusId ?? initial.execCampusId);
  const [formStartTime, setFormStartTime] = useState<string>(initialDraft?.startTime ?? initial.startTime);
  const [formEndTime, setFormEndTime] = useState<string>(initialDraft?.endTime ?? initial.endTime);
  const [allowClash, setAllowClash] = useState(initialDraft?.allowClash ?? false);
  const [clashPreview, setClashPreview] = useState<ClashDetails | null>(null);
  const [loadingConflictKey, setLoadingConflictKey] = useState<string | null>(null);
  const [slotFormErr, setSlotFormErr] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const [calendarDayLock, setCalendarDayLock] = useState<AcademicCalendarDayItem | null>(null);
  const editingTargetDate = editingSlot?.schedule_date || scheduleDate;
  const editingTargetStart = editingSlot?.start_time || editingDprTask?.start_time || "";
  const isEditingSlotStarted = Boolean(
    (editingSlot && (editingSlot.has_started || isSlotStartedIst(editingTargetDate, editingTargetStart))) ||
      (editingDprTask && (editingDprTask.has_started || isSlotStartedIst(editingTargetDate, editingTargetStart)))
  );
  const canAdminManageStarted = Boolean(
    user?.is_super_admin || user?.role === "ADMIN_HEAD" || user?.role === "ACADEMIC_HEAD"
  );
  const [changeReason, setChangeReason] = useState(initialDraft?.changeReason ?? "");
  const startedEditLockedForUser = isEditingSlotStarted && !canAdminManageStarted;
  const startedReasonMissing = isEditingSlotStarted && canAdminManageStarted && changeReason.trim().length < 5;
  const isEditingSlotProtectedHistory = Boolean(
    editingSlot?.has_historical_records || editingDprTask?.has_historical_records
  );

  const [rbBreakKind, setRbBreakKind] = useState<"LUNCH_BREAK" | "CLASS_BREAK" | "SHORT_BREAK">("CLASS_BREAK");
  const [rbBuildingFilterId, setRbBuildingFilterId] = useState<number>(props.presetBuildingId || 0);
  const [rbSelectedRoomIds, setRbSelectedRoomIds] = useState<number[]>(
    props.presetRoomId && props.presetRoomId > 0 ? [props.presetRoomId] : []
  );
  const [deletedRoomBreakIds, setDeletedRoomBreakIds] = useState<number[]>([]);
  const [rbDeletingId, setRbDeletingId] = useState<number | null>(null);

  const isLunchBreak = formTaskType === "LUNCH_BREAK";
  const isRoomBreak = formTaskType === "ROOM_BREAK";
  const isBreakSlot = isLunchBreak || isRoomBreak;
  const isCreateMode = !editingSlot && !editingDprTask;
  const canPlanFutureDates = isCreateMode && !isRoomBreak;
  const activeTargetDate = canPlanFutureDates ? effectiveDate || scheduleDate : scheduleDate;
  const isUnifiedRoomBreakManager = isRoomBreak && !editingSlot && !editingDprTask && canUseOcsApi;
  const allowNoRoom = isBreakSlot || formTaskType !== "OFFLINE_CLASS" || !canUseOcsApi;

  const multiDatePreview = useMemo(() => {
    if (!multiFrom) {
      return { dates: [], truncated: false, rangeTooWide: false };
    }
    const safeFrom = multiFrom >= todayIst ? multiFrom : todayIst;
    return computeMatchingDates(safeFrom, multiTo, multiWeekdays);
  }, [multiFrom, multiTo, multiWeekdays, todayIst]);

  const activeDrawerDivision = useMemo(() => {
    if (formDivisionId > 0) {
      return meta.ocs_divisions.find((d) => d.id === formDivisionId) || meta.ocs_divisions[0] || null;
    }
    return meta.ocs_divisions[0] || null;
  }, [formDivisionId, meta]);

  const activeCampusId = activeDrawerDivision?.campus_id || meta.campuses[0]?.id || 0;

  useEffect(() => {
    if (!activeTargetDate || activeCampusId <= 0) {
      const clearTimer = setTimeout(() => setCalendarDayLock(null), 0);
      return () => clearTimeout(clearTimer);
    }
    let cancelled = false;
    apiRequest<{ success: boolean; data: AcademicCalendarDayItem[] }>(
      `/governance/calendar-days?date_from=${encodeURIComponent(activeTargetDate)}&date_to=${encodeURIComponent(activeTargetDate)}&campus_id=${activeCampusId}`
    )
      .then((res) => {
        if (cancelled) return;
        const rows = res.data || [];
        const locked = rows.find((d) => d.is_active && d.blocks_schedule) || null;
        setCalendarDayLock(locked);
      })
      .catch(() => {
        if (!cancelled) setCalendarDayLock(null);
      });
    return () => {
      cancelled = true;
    };
  }, [activeTargetDate, activeCampusId]);

  useEffect(() => {
    if (activeCampusId <= 0 || !activeTargetDate || activeTargetDate === scheduleDate) {
      const clearTimer = setTimeout(() => setDatedWingSlots(null), 0);
      return () => clearTimeout(clearTimer);
    }
    let cancelled = false;
    apiRequest<{
      success: boolean;
      data: {
        campuses: Array<{
          campus_id: number;
          time_slots: Array<WingTimeSlotItem & { effective_from?: string | null; effective_to?: string | null }>;
        }>;
      };
    }>(`/ocs/wing-config?campus_id=${activeCampusId}&date=${encodeURIComponent(activeTargetDate)}`)
      .then((res) => {
        if (cancelled) return;
        const row = res.data?.campuses?.find((c) => c.campus_id === activeCampusId);
        const filtered = (row?.time_slots || []).filter((s) => {
          if (s.effective_from && s.effective_from > activeTargetDate) return false;
          if (s.effective_to && s.effective_to < activeTargetDate) return false;
          return true;
        });
        setDatedWingSlots(filtered);
        if (isCreateMode && !isBreakSlot && filtered.length > 0) {
          setFormStartTime((prevSt) => {
            const keep = filtered.some((w) => w.start_time === prevSt);
            return keep ? prevSt : filtered[0].start_time;
          });
          setFormEndTime((prevEn) => {
            const keep = filtered.some((w) => w.end_time === prevEn);
            return keep ? prevEn : filtered[0].end_time;
          });
        }
      })
      .catch(() => {
        if (!cancelled) setDatedWingSlots(null);
      });
    return () => {
      cancelled = true;
    };
  }, [activeCampusId, activeTargetDate, scheduleDate, isCreateMode, isBreakSlot]);

  const taskTypeOptions = useMemo(() => {
    const active = (meta.task_types || []).filter((t) => {
      if (t.is_active === false) return false;
      if (!canUseOcsApi && !editingSlot && !editingDprTask && t.code === "ROOM_BREAK") return false;
      if (canUseOcsApi) {
        return t.scope === "ALL" || t.scope === "OCS" || t.scope === "DPR";
      }
      return t.scope === "ALL" || t.scope === "DPR";
    });
    const base = active.length > 0 ? active : FALLBACK_TASK_TYPES;
    if (formTaskType && !base.some((t) => t.code === formTaskType)) {
      const matched = (meta.task_types || []).find((t) => t.code === formTaskType);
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
  }, [meta.task_types, formTaskType, canUseOcsApi, editingSlot, editingDprTask]);

  const drawerWingTimeSlots = useMemo(() => {
    if (!activeCampusId) return [];
    if (datedWingSlots !== null && activeTargetDate !== scheduleDate) {
      return datedWingSlots;
    }
    const fromProp = wingTimeSlots.filter((w) => w.campus_id === activeCampusId);
    const fromMeta = (meta.wing_time_slots || []).filter((w) => w.campus_id === activeCampusId);
    return fromProp.length > 0 ? fromProp : fromMeta;
  }, [activeCampusId, datedWingSlots, activeTargetDate, scheduleDate, wingTimeSlots, meta]);
  const strictWingSlotMode = !isBreakSlot && drawerWingTimeSlots.length > 0;
  const currentTimeKey = `${formStartTime}-${formEndTime}`;
  const isLegacyUnlistedTime =
    strictWingSlotMode &&
    Boolean(editingSlot || editingDprTask) &&
    !drawerWingTimeSlots.some((w) => w.start_time === formStartTime && w.end_time === formEndTime);

  const divisionCampusRooms = useMemo(() => {
    if (!activeCampusId) return [];
    return meta.rooms.filter((r) => r.campus_id === activeCampusId);
  }, [meta, activeCampusId]);

  const divisionBuildings = useMemo(() => {
    if (!activeCampusId) return [];
    return meta.buildings.filter((b) => b.campus_id === activeCampusId);
  }, [meta, activeCampusId]);

  const divisionBatches = useMemo(() => {
    if (!activeCampusId) return [];
    return [...(meta.batches || [])]
      .filter((b) => b.campus_id === activeCampusId)
      .sort((a, b) => {
        const aExact = activeDrawerDivision && a.ocs_division_id === activeDrawerDivision.id ? 0 : 1;
        const bExact = activeDrawerDivision && b.ocs_division_id === activeDrawerDivision.id ? 0 : 1;
        if (aExact !== bExact) return aExact - bExact;
        return a.name.localeCompare(b.name);
      });
  }, [meta, activeCampusId, activeDrawerDivision]);

  const { teacherDspPlans, matchedSlotDspPlan } = useMemo(() => {
    const allPlans = (meta.active_dsp_plans || []).filter(
      (p) => !activeCampusId || p.campus_id === activeCampusId
    );
    const facIdNum = formFacultyId ? Number(formFacultyId) : null;
    const forTeacher = facIdNum
      ? allPlans.filter((p) => p.owner_faculty_id === facIdNum)
      : [];

    const norm = (s: string | null | undefined) =>
      String(s || "")
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, "");
    const baseSub = (s: string | null | undefined) =>
      String(s || "")
        .toLowerCase()
        .replace(/\([^)]*\)/g, "")
        .trim();

    const curBatchNorm = norm(formBatch);
    const curSubBase = baseSub(formSubject);
    const matched =
      (formBatchId > 0 || curBatchNorm)
        ? allPlans.find((p) => {
            const batchHit =
              (formBatchId > 0 && p.batch_id === formBatchId) ||
              (curBatchNorm !== "" && norm(p.batch_display) === curBatchNorm);
            if (!batchHit) return false;
            if (!formSubject.trim()) {
              return facIdNum !== null && p.owner_faculty_id === facIdNum;
            }
            const pSubBase = baseSub(p.subject);
            return (
              p.subject.trim().toLowerCase() === formSubject.trim().toLowerCase() ||
              (curSubBase !== "" && curSubBase === pSubBase)
            );
          }) || null
        : null;

    return { teacherDspPlans: forTeacher, matchedSlotDspPlan: matched };
  }, [meta.active_dsp_plans, activeCampusId, formFacultyId, formBatchId, formBatch, formSubject]);

  const matchedPlanId = matchedSlotDspPlan?.id ?? 0;

  useEffect(() => {
    if (!matchedPlanId || isBreakSlot) {
      const clearTimer = setTimeout(() => {
        setDspLectures([]);
        setDspLecturesLoading(false);
      }, 0);
      return () => clearTimeout(clearTimer);
    }
    let cancelled = false;
    const startTimer = setTimeout(() => {
      if (!cancelled) setDspLecturesLoading(true);
    }, 0);
    apiRequest<{ success: boolean; data: { plan_id: number; lectures: DspLectureOption[] } }>(
      `/dsp-plans/${matchedPlanId}/lectures`
    )
      .then((res) => {
        if (cancelled) return;
        const rows = res.data?.lectures || [];
        setDspLectures(rows);
      })
      .catch(() => {
        if (!cancelled) setDspLectures([]);
      })
      .finally(() => {
        if (!cancelled) setDspLecturesLoading(false);
      });
    return () => {
      cancelled = true;
      clearTimeout(startTimer);
    };
  }, [matchedPlanId, isBreakSlot]);

  const plannedLectureSequence = useMemo(() => {
    if (!matchedSlotDspPlan || dspLectures.length === 0 || !canPlanFutureDates || planMode !== "multi") {
      return [] as Array<{ date: string; lecture: DspLectureOption | null }>;
    }
    const startIdx =
      formPlannedLectureId > 0
        ? dspLectures.findIndex((l) => l.id === formPlannedLectureId)
        : dspLectures.findIndex((l) => l.status !== "COMPLETED");
    const safeStart = startIdx >= 0 ? startIdx : 0;
    return multiDatePreview.dates.map((d, idx) => {
      if (!autoSequenceLectures) {
        return {
          date: d,
          lecture: formPlannedLectureId > 0 ? dspLectures.find((l) => l.id === formPlannedLectureId) || null : null,
        };
      }
      return {
        date: d,
        lecture: dspLectures[safeStart + idx] || null,
      };
    });
  }, [matchedSlotDspPlan, dspLectures, canPlanFutureDates, planMode, formPlannedLectureId, autoSequenceLectures, multiDatePreview.dates]);

  const roomTypeNameByCode = useMemo(() => {
    const m = new Map<string, string>();
    for (const rt of meta.room_types || []) {
      m.set(rt.code, rt.name);
    }
    return m;
  }, [meta]);

  const eligibleDrawerFaculty = useMemo(() => {
    const list = meta.faculty || [];
    const targetCampusId = activeCampusId || null;
    const execCampusId =
      !isBreakSlot && formExecCampusId ? Number(formExecCampusId) : targetCampusId;
    return list
      .filter((f) => {
        if (String(f.id) === formFacultyId) return true;
        if (f.is_active === false) return false;
        if (f.visibility_mode !== "GLOBAL") {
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
  }, [meta, activeCampusId, formExecCampusId, formFacultyId, isBreakSlot]);

  const rbVisibleRooms = useMemo(() => {
    return divisionCampusRooms
      .filter((r) => rbBuildingFilterId === 0 || r.building_id === rbBuildingFilterId)
      .sort((a, b) => a.room_no.localeCompare(b.room_no, undefined, { numeric: true }));
  }, [divisionCampusRooms, rbBuildingFilterId]);

  const activeVisibleRoomBreaks = useMemo(() => {
    return roomBreaks.filter((b) => {
      if (deletedRoomBreakIds.includes(b.id)) return false;
      if (activeCampusId && b.campus_id && b.campus_id !== activeCampusId) return false;
      if (rbBuildingFilterId > 0 && b.building_id && b.building_id !== rbBuildingFilterId) return false;
      if (rbSelectedRoomIds.length > 0 && !rbSelectedRoomIds.includes(b.room_id)) return false;
      return true;
    });
  }, [roomBreaks, deletedRoomBreakIds, activeCampusId, rbBuildingFilterId, rbSelectedRoomIds]);

  const durationMinutes =
    formStartTime && formEndTime && formEndTime > formStartTime
      ? hhmmToMinutes(formEndTime) - hhmmToMinutes(formStartTime)
      : 0;

  useEffect(() => {
    if (
      !activeCampusId ||
      isUnifiedRoomBreakManager ||
      (canPlanFutureDates && planMode === "multi") ||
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
          schedule_date: activeTargetDate,
          faculty_id: isRoomBreak ? null : formFacultyId ? Number(formFacultyId) : null,
          campus_id: activeCampusId,
          building_id: isLunchBreak ? null : formBuildingId || null,
          room_id: isLunchBreak ? null : formRoomId || null,
          batch_id: isBreakSlot ? null : formBatchId > 0 ? formBatchId : null,
          batch_display: isBreakSlot ? null : formBatch || null,
          start_time: formStartTime,
          end_time: formEndTime,
          task_type: formTaskType,
          ignore_ocs_slot_id: editingSlot?.id ?? null,
          ignore_dpr_task_id: editingDprTask?.id ?? null,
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
    activeCampusId,
    isUnifiedRoomBreakManager,
    canPlanFutureDates,
    planMode,
    isLunchBreak,
    isRoomBreak,
    isBreakSlot,
    activeTargetDate,
    formFacultyId,
    formBuildingId,
    formRoomId,
    formBatchId,
    formBatch,
    formStartTime,
    formEndTime,
    formTaskType,
    editingSlot,
    editingDprTask?.id,
    clashRefreshNonce,
  ]);

  async function handleAdjustConflict(ref: ConflictTargetRef, key: string) {
    if (!onPushConflict || loadingConflictKey) return;
    setLoadingConflictKey(key);
    setSlotFormErr(null);
    try {
      const target = await fetchConflictSlotTarget(ref);
      const currentDraft: SlotFormDraft = {
        divisionId: formDivisionId,
        buildingId: formBuildingId,
        roomId: formRoomId,
        facultyId: formFacultyId,
        batchId: formBatchId,
        batch: formBatch,
        shortLabel: formShortLabel,
        subject: formSubject,
        topicName: formTopicName,
        plannedLectureId: formPlannedLectureId,
        substituteFacultyId: formSubstituteFacultyId,
        isSelfStudy: formIsSelfStudy,
        taskType: formTaskType,
        execCampusId: formExecCampusId,
        startTime: formStartTime,
        endTime: formEndTime,
        effectiveDate,
        allowClash,
        changeReason,
      };
      const currentLabel = editingSlot
        ? `Slot #${editingSlot.id} (${formStartTime}–${formEndTime})`
        : editingDprTask
          ? `Slot #${editingDprTask.id} (${formStartTime}–${formEndTime})`
          : `New Slot (${formStartTime}–${formEndTime})`;
      onPushConflict(target, currentDraft, currentLabel);
    } catch (err) {
      setSlotFormErr(err instanceof Error ? err.message : "Could not load conflicting slot details.");
    } finally {
      setLoadingConflictKey(null);
    }
  }

  async function saveSlot(e: React.FormEvent) {
    e.preventDefault();
    if (!activeCampusId || saving) return;
    if (calendarDayLock && (!canPlanFutureDates || planMode === "single")) {
      setSlotFormErr(`Schedule is locked on ${activeTargetDate} (${calendarDayLock.day_type}: ${calendarDayLock.title}).`);
      return;
    }
    if (!allowNoRoom && !isUnifiedRoomBreakManager && formRoomId <= 0) {
      setSlotFormErr("Select a classroom/room before saving this offline class.");
      return;
    }
    if (formEndTime <= formStartTime) {
      setSlotFormErr("End time must be strictly after Start time.");
      return;
    }
    if (
      strictWingSlotMode &&
      !isLegacyUnlistedTime &&
      !drawerWingTimeSlots.some((w) => w.start_time === formStartTime && w.end_time === formEndTime)
    ) {
      setSlotFormErr("Please choose one of this wing's configured time slots (manage slots in Settings).");
      return;
    }

    if (isUnifiedRoomBreakManager) {
      if (rbSelectedRoomIds.length === 0) {
        setSlotFormErr("Select at least one classroom/room for this Room Break.");
        return;
      }
      setSaving(true);
      setSlotFormErr(null);
      try {
        const res = await apiRequest<{ message?: string }>("/ocs/room-breaks", {
          method: "POST",
          body: JSON.stringify({
            room_ids: rbSelectedRoomIds,
            break_kind: rbBreakKind,
            label: formBatch.trim() || null,
            start_time: formStartTime,
            end_time: formEndTime,
            schedule_date: scheduleDate,
          }),
        });
        setSlotFormErr(null);
        if (typeof window !== "undefined") {
          window.dispatchEvent(new Event("pcp:notifications-refresh"));
        }
        onClose();
        await onSaved(res.message || "Room break slot saved.");
      } catch (err) {
        setSlotFormErr(err instanceof Error ? err.message : "Failed to save room break slot.");
      } finally {
        setSaving(false);
      }
      return;
    }

    if (isLunchBreak && !formFacultyId) {
      setSlotFormErr("Select a faculty member for this Lunch Break slot.");
      return;
    }
    if (!canUseOcsApi && !formFacultyId) {
      setSlotFormErr("Select a faculty member before adding a DPR slot.");
      return;
    }
    if (canUseOcsApi && !activeDrawerDivision) {
      setSlotFormErr("No active OCS division found for this wing.");
      return;
    }

    setSaving(true);
    setSlotFormErr(null);
    setBulkResult(null);

    try {
      const resolvedExecCampusId = isBreakSlot
        ? activeCampusId
        : formExecCampusId
          ? Number(formExecCampusId)
          : activeCampusId;

      if (canPlanFutureDates && planMode === "multi") {
        if (multiFrom < todayIst) {
          setSlotFormErr(`From Date cannot be in the past. Choose ${todayIst} or later.`);
          setSaving(false);
          return;
        }
        if (multiDatePreview.rangeTooWide) {
          setSlotFormErr("Date range must be 60 days or fewer.");
          setSaving(false);
          return;
        }
        if (multiDatePreview.dates.length === 0) {
          setSlotFormErr("Select at least one valid date and weekday.");
          setSaving(false);
          return;
        }
        const plannedLectureIds =
          matchedSlotDspPlan && dspLectures.length > 0 && !isBreakSlot
            ? plannedLectureSequence.map((item) => item.lecture?.id ?? null)
            : [];
        const bulkPayload = canUseOcsApi
          ? {
              dates: multiDatePreview.dates,
              ocs_division_id: activeDrawerDivision?.id || null,
              campus_id: activeCampusId,
              building_id: isLunchBreak
                ? divisionBuildings[0]?.id || formBuildingId || 0
                : formBuildingId || divisionBuildings[0]?.id || 0,
              room_id: isLunchBreak ? null : formRoomId || null,
              batch_id: isBreakSlot ? null : formBatchId > 0 ? formBatchId : null,
              batch_display: isBreakSlot
                ? formBatch.trim() || "LUNCH BREAK"
                : formBatch || null,
              short_class_label: isBreakSlot ? "LUNCH" : formShortLabel || null,
              faculty_id: formFacultyId ? Number(formFacultyId) : null,
              substitute_faculty_id: isBreakSlot
                ? null
                : formSubstituteFacultyId
                  ? Number(formSubstituteFacultyId)
                  : null,
              subject: isBreakSlot ? null : formSubject || null,
              topic_name: isBreakSlot ? null : formTopicName.trim() || null,
              planned_lecture_ids: plannedLectureIds,
              task_type: formTaskType,
              is_self_study: isBreakSlot ? false : formIsSelfStudy,
              execution_campus_id: resolvedExecCampusId,
              start_time: formStartTime,
              end_time: formEndTime,
              allow_clash: allowClash,
            }
          : {
              dates: multiDatePreview.dates,
              campus_id: activeCampusId,
              credit_campus_id: resolvedExecCampusId,
              building_id: isLunchBreak ? null : formBuildingId || null,
              room_id: isLunchBreak ? null : formRoomId || null,
              batch_id: isBreakSlot ? null : formBatchId > 0 ? formBatchId : null,
              batch_display: isBreakSlot
                ? formBatch.trim() || "LUNCH BREAK"
                : formBatch || null,
              short_class_label: isBreakSlot ? "LUNCH" : formShortLabel || null,
              subject: isBreakSlot ? null : formSubject || null,
              topic_name: isBreakSlot ? null : formTopicName.trim() || null,
              planned_lecture_ids: plannedLectureIds,
              substitute_faculty_id: isBreakSlot
                ? null
                : formSubstituteFacultyId
                  ? Number(formSubstituteFacultyId)
                  : null,
              is_self_study: isBreakSlot ? false : formIsSelfStudy,
              task_type: formTaskType,
              start_time: formStartTime,
              end_time: formEndTime,
              allow_clash: allowClash,
            };

        const res = await apiRequest<{
          success: boolean;
          message: string;
          data: {
            created_count: number;
            skipped_count: number;
            created: Array<{ date: string; topic_name?: string | null }>;
            skipped: Array<{ date: string; reason_code?: string; reason: string }>;
          };
        }>(
          canUseOcsApi ? "/ocs/slots/bulk-dates" : `/faculty/${Number(formFacultyId)}/dpr-tasks/bulk-dates`,
          {
            method: "POST",
            body: JSON.stringify(bulkPayload),
          }
        );

        if (typeof window !== "undefined") {
          window.dispatchEvent(new Event("pcp:notifications-refresh"));
        }
        if (res.data.skipped_count > 0) {
          setBulkResult({
            message: res.message,
            created_count: res.data.created_count,
            skipped_count: res.data.skipped_count,
            created: res.data.created || [],
            skipped: res.data.skipped || [],
          });
          if (res.data.created_count > 0) {
            await onSaved(res.message);
          }
        } else {
          onClose();
          await onSaved(res.message);
        }
        return;
      }

      if (editingDprTask) {
        await apiRequest(`/dpr-tasks/${editingDprTask.id}`, {
          method: "PUT",
          body: JSON.stringify({
            schedule_date: activeTargetDate,
            campus_id: activeCampusId,
            credit_campus_id: resolvedExecCampusId,
            building_id: isLunchBreak ? null : formBuildingId || null,
            room_id: isLunchBreak ? null : formRoomId || null,
            batch_id: isBreakSlot ? null : formBatchId > 0 ? formBatchId : null,
            batch_display: isBreakSlot
              ? formBatch.trim() || (isRoomBreak ? "ROOM BREAK" : "LUNCH BREAK")
              : formBatch || null,
            short_class_label: isBreakSlot
              ? isRoomBreak
                ? "BREAK"
                : "LUNCH"
              : formShortLabel || null,
            subject: isBreakSlot ? null : formSubject || null,
            topic_name: isBreakSlot ? null : formTopicName.trim() || null,
            planned_dsp_lecture_id: isBreakSlot ? null : formPlannedLectureId > 0 ? formPlannedLectureId : null,
            substitute_faculty_id: isBreakSlot
              ? null
              : formSubstituteFacultyId
                ? Number(formSubstituteFacultyId)
                : null,
            is_self_study: isBreakSlot ? false : formIsSelfStudy,
            task_type: formTaskType,
            start_time: formStartTime,
            end_time: formEndTime,
            allow_clash: allowClash,
            ...(isEditingSlotStarted ? { change_reason: changeReason.trim() } : {}),
          }),
        });
      } else if (editingSlot || canUseOcsApi) {
        const payload = {
          ocs_division_id: activeDrawerDivision?.id || null,
          schedule_date: activeTargetDate,
          campus_id: activeCampusId,
          building_id: isLunchBreak
            ? divisionBuildings[0]?.id || formBuildingId || 0
            : formBuildingId || divisionBuildings[0]?.id || 0,
          room_id: isLunchBreak ? null : formRoomId || null,
          batch_id: isBreakSlot ? null : formBatchId > 0 ? formBatchId : null,
          batch_display: isBreakSlot
            ? formBatch.trim() || (isRoomBreak ? "ROOM BREAK" : "LUNCH BREAK")
            : formBatch || null,
          short_class_label: isBreakSlot
            ? isRoomBreak
              ? "BREAK"
              : "LUNCH"
            : formShortLabel || null,
          faculty_id: isRoomBreak ? null : formFacultyId ? Number(formFacultyId) : null,
          substitute_faculty_id: isBreakSlot
            ? null
            : formSubstituteFacultyId
              ? Number(formSubstituteFacultyId)
              : null,
          subject: isBreakSlot ? null : formSubject || null,
          topic_name: isBreakSlot ? null : formTopicName.trim() || null,
          planned_dsp_lecture_id: isBreakSlot ? null : formPlannedLectureId > 0 ? formPlannedLectureId : null,
          task_type: formTaskType,
          is_self_study: isBreakSlot ? false : formIsSelfStudy,
          execution_campus_id: resolvedExecCampusId,
          start_time: formStartTime,
          end_time: formEndTime,
          allow_clash: allowClash,
          ...(isEditingSlotStarted && editingSlot ? { change_reason: changeReason.trim() } : {}),
        };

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
      } else {
        await apiRequest(`/faculty/${Number(formFacultyId)}/dpr-tasks`, {
          method: "POST",
          body: JSON.stringify({
            schedule_date: activeTargetDate,
            campus_id: activeCampusId,
            credit_campus_id: resolvedExecCampusId,
            building_id: isLunchBreak ? null : formBuildingId || null,
            room_id: isLunchBreak ? null : formRoomId || null,
            batch_id: isBreakSlot ? null : formBatchId > 0 ? formBatchId : null,
            batch_display: isBreakSlot
              ? formBatch.trim() || "LUNCH BREAK"
              : formBatch || null,
            short_class_label: isBreakSlot ? "LUNCH" : formShortLabel || null,
            subject: isBreakSlot ? null : formSubject || null,
            topic_name: isBreakSlot ? null : formTopicName.trim() || null,
            planned_dsp_lecture_id: isBreakSlot ? null : formPlannedLectureId > 0 ? formPlannedLectureId : null,
            substitute_faculty_id: isBreakSlot
              ? null
              : formSubstituteFacultyId
                ? Number(formSubstituteFacultyId)
                : null,
            is_self_study: isBreakSlot ? false : formIsSelfStudy,
            task_type: formTaskType,
            start_time: formStartTime,
            end_time: formEndTime,
            allow_clash: allowClash,
          }),
        });
      }

      setSlotFormErr(null);
      if (typeof window !== "undefined") {
        window.dispatchEvent(new Event("pcp:notifications-refresh"));
      }
      const savedMsg = editingDprTask
        ? "DPR slot updated."
        : editingSlot
          ? "OCS slot updated and synced to Faculty DPR."
          : canUseOcsApi
            ? "Slot saved and synced to OCS Matrix & Faculty DPR."
            : "Duty slot added to Faculty DPR.";
      if (isNestedConflict && onNestedSaved) {
        await onNestedSaved(savedMsg);
      } else {
        onClose();
        await onSaved(savedMsg);
      }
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
          setSlotFormErr(
            "Clash detected — inspect conflict details above or tick Override Clash to proceed."
          );
        }
      } else {
        setSlotFormErr(err instanceof Error ? err.message : "Failed to save slot.");
      }
    } finally {
      setSaving(false);
    }
  }

  async function handleDeleteRoomBreak(breakId: number) {
    setRbDeletingId(breakId);
    setSlotFormErr(null);
    try {
      await apiRequest(`/ocs/room-breaks/${breakId}`, { method: "DELETE" });
      setDeletedRoomBreakIds((prev) => [...prev, breakId]);
      if (onRoomBreaksChanged) {
        await onRoomBreaksChanged();
      }
    } catch (err) {
      setSlotFormErr(err instanceof Error ? err.message : "Failed to remove room break.");
    } finally {
      setRbDeletingId(null);
    }
  }

  return (
    <div className="space-y-4">
      <form onSubmit={saveSlot} className="card-clean rounded-xl p-4 bg-white space-y-4">
        {isNestedConflict && onPopBack && (
          <div className="p-2.5 rounded-lg border border-[#3B4FBF]/30 bg-[#EEF2FF] text-xs text-[#010440] flex flex-wrap items-center justify-between gap-2">
            <div className="flex items-center gap-2 font-semibold">
              <button
                type="button"
                onClick={onPopBack}
                className="inline-flex items-center gap-1 px-2 py-1 rounded-md border border-[#3B4FBF]/40 bg-white hover:bg-[#3B4FBF] hover:text-white text-[#010440] text-[11px] font-semibold transition-colors"
              >
                <ArrowLeft className="w-3.5 h-3.5" />
                Back{parentFrameLabel ? ` to ${parentFrameLabel}` : ""}
              </button>
              <span>
                Adjusting conflicting slot{nestedDepth > 1 ? ` (step ${nestedDepth})` : ""}
              </span>
            </div>
            <span className="text-[11px] text-slate-600">
              Unsaved edits on previous slot are preserved.
            </span>
          </div>
        )}

        {nestedNotice && (
          <div className="p-2.5 rounded-lg border border-emerald-200 bg-emerald-50 text-xs font-semibold text-emerald-900 flex items-center gap-2">
            <CheckCircle2 className="w-4 h-4 text-emerald-700 shrink-0" />
            <span>{nestedNotice}</span>
          </div>
        )}

        {ocsSaveBlocked && (
          <div className="p-2.5 rounded-lg border border-amber-300 bg-amber-50 text-xs font-medium text-amber-950 flex items-center gap-2">
            <AlertTriangle className="w-4 h-4 text-amber-700 shrink-0" />
            <span>
              View-only: You need <strong>OCS Scheduler</strong> permission to save changes to this OCS slot.
            </span>
          </div>
        )}

        {calendarDayLock && (!canPlanFutureDates || planMode === "single") && (
          <div className="p-3 rounded-lg border border-amber-300 bg-amber-50 text-xs text-amber-950 flex items-start gap-2">
            <AlertTriangle className="w-4 h-4 shrink-0 text-amber-700 mt-0.5" />
            <div>
              <strong>
                {calendarDayLock.day_type} (Schedule Locked): {calendarDayLock.title}
              </strong>
              <div className="text-[11px] text-amber-900 mt-0.5">
                {isCreateMode ? "New slots are blocked" : "Slot changes are blocked"} on {activeTargetDate} (existing records are preserved). To proceed, turn OFF Lock Schedule in Academic Calendar or add a Working Override.
              </div>
            </div>
          </div>
        )}

        {isEditingSlotStarted && !canAdminManageStarted && (
          <div className="p-3 rounded-lg bg-slate-50 border border-slate-200 text-xs font-medium text-slate-700">
            Class already started ({editingTargetDate} · {editingTargetStart.slice(0, 5)} IST). Only Admin or Academic Head can edit or cancel a started class with a reason.
          </div>
        )}

        {isEditingSlotStarted && canAdminManageStarted && (
          <div className="p-3.5 rounded-xl bg-amber-50 border border-amber-300 text-xs text-amber-950 space-y-2.5">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <div className="font-bold">
                Started Class — Admin Edit Mode ({editingTargetDate} · {editingTargetStart.slice(0, 5)} IST)
              </div>
              <span
                className={`px-2 py-0.5 rounded-full text-[10px] font-bold tabular-nums ${
                  changeReason.trim().length >= 5
                    ? "bg-emerald-100 text-emerald-800 border border-emerald-300"
                    : "bg-amber-200/70 text-amber-950 border border-amber-300"
                }`}
              >
                {changeReason.trim().length >= 5
                  ? "Reason ready"
                  : `${changeReason.trim().length}/5 min chars`}
              </span>
            </div>
            {editingSlot?.last_change_note && (
              <div className="px-2.5 py-1.5 rounded-lg bg-white/80 border border-amber-200 text-[11px] text-amber-900">
                <strong>Previous Note:</strong> {editingSlot.last_change_note}
              </div>
            )}
            <div className="space-y-1.5">
              <label className="block text-[11px] font-semibold text-amber-950">
                Change Reason (Required — shown on Floor, Teacher & Audit)
              </label>
              <div className="flex flex-wrap gap-1.5">
                {[
                  "Teacher Swap",
                  "Emergency Leave",
                  "Room Changed",
                  "Batch Merged",
                  "Time Adjusted",
                ].map((preset) => (
                  <button
                    key={preset}
                    type="button"
                    onClick={() => setChangeReason(preset)}
                    className={`px-2 py-0.5 rounded-md border text-[10px] font-semibold transition-colors ${
                      changeReason.trim() === preset
                        ? "bg-amber-700 text-white border-amber-700"
                        : "bg-white text-amber-900 border-amber-300 hover:bg-amber-100"
                    }`}
                  >
                    {preset}
                  </button>
                ))}
              </div>
              <input
                type="text"
                value={changeReason}
                onChange={(e) => setChangeReason(e.target.value)}
                placeholder="Write why this started class is being edited (min 5 chars)..."
                aria-label="Change reason for started class"
                className="w-full px-3 py-2 rounded-lg border border-amber-300 bg-white text-xs text-[#010440] placeholder:text-slate-500 focus:outline-none focus:border-[#3B4FBF]"
              />
            </div>
            <div className="text-[10px] text-amber-900">
              Tip: To split a running class between 2 teachers, shorten <strong>End Time</strong> here with a reason, save, then add a new slot for the next teacher using the same Add Slot form.
            </div>
          </div>
        )}

        {canPlanFutureDates && (
          <div className="p-3 rounded-lg border border-slate-200 bg-[#F6F8FA] space-y-2.5 text-xs">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <span className="inline-flex items-center gap-1.5 font-semibold text-[#010440]">
                <CalendarRange className="w-3.5 h-3.5 text-[#3B4FBF]" />
                Schedule Planning Date
              </span>
              <div className="inline-flex rounded-lg border border-slate-200 bg-white overflow-hidden">
                <button
                  type="button"
                  onClick={() => {
                    setPlanMode("single");
                    setBulkResult(null);
                    setFormPlannedLectureId(0);
                    setFormTopicName("");
                  }}
                  className={`px-2.5 py-1 text-[11px] font-semibold transition-colors ${
                    planMode === "single"
                      ? "bg-[#3B4FBF] text-white"
                      : "text-slate-700 hover:bg-[#F6F8FA]"
                  }`}
                >
                  Single Date
                </button>
                <button
                  type="button"
                  onClick={() => {
                    const startFrom =
                      effectiveDate && effectiveDate >= todayIst ? effectiveDate : todayIst;
                    setPlanMode("multi");
                    setBulkResult(null);
                    setFormPlannedLectureId(0);
                    setFormTopicName("");
                    setMultiFrom(startFrom);
                    setMultiTo((prev) =>
                      prev && prev >= startFrom ? prev : shiftDateYmd(startFrom, 6)
                    );
                  }}
                  className={`px-2.5 py-1 text-[11px] font-semibold border-l border-slate-200 transition-colors ${
                    planMode === "multi"
                      ? "bg-[#3B4FBF] text-white"
                      : "text-slate-700 hover:bg-[#F6F8FA]"
                  }`}
                >
                  Week / Multi-Date Plan
                </button>
              </div>
            </div>

            {planMode === "single" ? (
              <div className="flex flex-wrap items-center gap-2">
                <input
                  type="date"
                  value={effectiveDate}
                  min={todayIst}
                  onChange={(e) => {
                    setBulkResult(null);
                    setEffectiveDate(e.target.value);
                  }}
                  className="px-2.5 py-1.5 text-xs border border-slate-200 rounded-lg bg-white font-mono tabular-nums"
                />
                {effectiveDate !== scheduleDate && (
                  <span className="text-[11px] text-[#3B4FBF] font-semibold">
                    {effectiveDate < todayIst
                      ? "Past date selected — choose today or an upcoming date"
                      : "Future/alternate date (saved as DRAFT; visible in Faculty DPR immediately)"}
                  </span>
                )}
              </div>
            ) : (
              <div className="space-y-2.5">
                <div className="grid grid-cols-2 gap-2">
                  <label className="space-y-1">
                    <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                      Start Date (From)
                    </span>
                    <input
                      type="date"
                      value={multiFrom}
                      min={todayIst}
                      onChange={(e) => {
                        const raw = e.target.value;
                        const v = raw && raw < todayIst ? todayIst : raw;
                        setMultiFrom(v);
                        if (v) {
                          setEffectiveDate(v);
                          if (multiTo < v) setMultiTo(shiftDateYmd(v, 6));
                        }
                      }}
                      className="w-full px-2 py-1.5 text-xs border border-slate-200 rounded-lg bg-white font-mono tabular-nums"
                    />
                  </label>
                  <label className="space-y-1">
                    <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                      Last Date (To)
                    </span>
                    <input
                      type="date"
                      value={multiTo}
                      min={multiFrom >= todayIst ? multiFrom : todayIst}
                      onChange={(e) => setMultiTo(e.target.value)}
                      className="w-full px-2 py-1.5 text-xs border border-slate-200 rounded-lg bg-white font-mono tabular-nums"
                    />
                  </label>
                </div>
                <div className="flex flex-wrap items-center gap-2">
                  <span className="text-[10px] font-bold uppercase text-[#4B71BF]">Days</span>
                  {WEEKDAY_OPTIONS.map((wd) => {
                    const active = multiWeekdays.includes(wd.iso);
                    return (
                      <label
                        key={wd.iso}
                        title={wd.label}
                        className="inline-flex items-center gap-1 text-xs font-semibold text-[#010440] cursor-pointer select-none"
                      >
                        <input
                          type="checkbox"
                          checked={active}
                          onChange={() =>
                            setMultiWeekdays((prev) =>
                              prev.includes(wd.iso)
                                ? prev.filter((x) => x !== wd.iso)
                                : [...prev, wd.iso].sort((a, b) => a - b)
                            )
                          }
                          className="w-3.5 h-3.5 accent-[#3B4FBF] rounded cursor-pointer"
                        />
                        <span className="font-mono">{wd.iso}</span>
                      </label>
                    );
                  })}
                  <span className="ml-auto text-[11px] font-semibold text-[#010440] tabular-nums">
                    {multiDatePreview.rangeTooWide
                      ? "Max 60 days"
                      : multiWeekdays.length === 0
                        ? "Pick day(s)"
                        : `${multiDatePreview.dates.length} date(s)${multiDatePreview.truncated ? " (max 31)" : ""}`}
                  </span>
                </div>
              </div>
            )}
          </div>
        )}
        {activeDrawerDivision && (
          <div>
            <label className="block text-xs font-semibold text-[#010440] mb-1">
              OCS Division / Wing
            </label>
            <select
              value={activeDrawerDivision.id}
              onChange={(e) => {
                const nextId = Number(e.target.value);
                const nextDiv = meta.ocs_divisions.find((d) => d.id === nextId);
                setFormDivisionId(nextId);
                setFormPlannedLectureId(0);
                setFormTopicName("");
                setBulkResult(null);
                setRbBuildingFilterId(0);
                setRbSelectedRoomIds([]);
                if (nextDiv) {
                  const nextBuildings = meta.buildings.filter((b) => b.campus_id === nextDiv.campus_id);
                  const nextRooms = meta.rooms.filter((r) => r.campus_id === nextDiv.campus_id);
                  setFormBuildingId(nextBuildings[0]?.id || 0);
                  setFormRoomId(isBreakSlot ? 0 : nextRooms[0]?.id || 0);
                  setFormExecCampusId(String(nextDiv.campus_id));
                  if (!isBreakSlot && !editingSlot) {
                    const nextSlots = (
                      wingTimeSlots.filter((w) => w.campus_id === nextDiv.campus_id).length > 0
                        ? wingTimeSlots
                        : meta.wing_time_slots || []
                    ).filter((w) => w.campus_id === nextDiv.campus_id);
                    if (nextSlots.length > 0) {
                      setFormStartTime(nextSlots[0].start_time);
                      setFormEndTime(nextSlots[0].end_time);
                    }
                  }
                }
              }}
              className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg bg-white font-semibold"
            >
              {meta.ocs_divisions.map((div) => (
                <option key={div.id} value={div.id}>
                  {div.name}
                </option>
              ))}
            </select>
          </div>
        )}

        <div className={isBreakSlot ? "" : "grid grid-cols-2 gap-3"}>
          <div>
            <label className="block text-xs font-semibold text-[#010440] mb-1">Task Type</label>
            <select
              value={formTaskType}
              onChange={(e) => {
                const nextType = e.target.value as TaskType;
                setFormTaskType(nextType);
                setSlotFormErr(null);
                if (nextType === "LUNCH_BREAK" || nextType === "ROOM_BREAK") {
                  if (nextType === "ROOM_BREAK") {
                    const seedRoom = formRoomId > 0 ? formRoomId : props.presetRoomId || 0;
                    if (seedRoom > 0 && rbSelectedRoomIds.length === 0) {
                      setRbSelectedRoomIds([seedRoom]);
                    }
                    setFormFacultyId("");
                    const defaultEnd = addMinutesToHhmm(
                      "08:00",
                      getWingDefaultPeriodMinutes(meta, Number(formExecCampusId) || props.presetCampusId || meta?.campuses?.[0]?.id)
                    );
                    if (!props.presetTimeKey && !editingSlot && formStartTime === "08:00" && formEndTime === defaultEnd) {
                      setFormStartTime("10:20");
                      setFormEndTime("10:30");
                    }
                  } else {
                    setFormRoomId(0);
                    const defaultEnd = addMinutesToHhmm(
                      "08:00",
                      getWingDefaultPeriodMinutes(meta, Number(formExecCampusId) || props.presetCampusId || meta?.campuses?.[0]?.id)
                    );
                    if (!props.presetTimeKey && !editingSlot && formStartTime === "08:00" && formEndTime === defaultEnd) {
                      setFormStartTime("13:00");
                      setFormEndTime("13:40");
                    }
                  }
                  setFormBatchId(0);
                  setFormBatch("");
                  setFormShortLabel("");
                  setFormSubject("");
                  setFormSubstituteFacultyId("");
                  setFormIsSelfStudy(false);
                }
              }}
              className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg bg-white"
            >
              {taskTypeOptions.map((tt) => (
                <option key={tt.code} value={tt.code}>
                  {tt.name}
                </option>
              ))}
            </select>
          </div>

          {!isBreakSlot && (
            <div>
              <label className="block text-xs font-semibold text-[#010440] mb-1">
                Execution Campus
              </label>
              <select
                value={formExecCampusId}
                onChange={(e) => setFormExecCampusId(e.target.value)}
                className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg bg-white"
              >
                {meta.campuses.map((c) => (
                  <option key={c.id} value={c.id}>
                    {c.code} — {c.name}
                  </option>
                ))}
              </select>
            </div>
          )}
        </div>

        {isLunchBreak && (
          <div className="p-2.5 rounded-lg border border-amber-300 bg-amber-50 text-[11px] font-medium text-amber-950">
            <strong>Custom Teacher Lunch Break:</strong> Select the teacher and break window below —
            this overrides the global lunch break strictly for that teacher on {activeTargetDate}.
          </div>
        )}

        {isRoomBreak && (
          <div className="p-2.5 rounded-lg border border-amber-300 bg-amber-50 text-[11px] font-medium text-amber-950">
            <strong>Classroom Break Slot:</strong> Uses the exact Start–End time you select —
            system/room-level only; flags overlapping classes in Clash Shield &amp; Room Reports.
          </div>
        )}

        {(formTaskType === "SMDP" || formTaskType === "DOUBT_CLEARING") && (
          <div className="p-2.5 rounded-lg border border-[#3B4FBF]/25 bg-[#3B4FBF]/[0.06] text-[11px] font-medium text-[#010440]">
            <strong>
              {formTaskType === "DOUBT_CLEARING"
                ? "Shared Doubt Clearing (DC) Slot:"
                : "Shared SMDP Slot:"}
            </strong>{" "}
            Multiple teachers can be allotted to the same room at the same time with no room or
            batch clash against other SMDP / Doubt Clearing slots. Fixed shared halls (
            {formTaskType === "DOUBT_CLEARING" ? "Doubt Hall (DC)" : "SMDP / SMTP"}) are
            recommended, and individual teacher time overlaps remain blocked.
          </div>
        )}

        {isUnifiedRoomBreakManager ? (
          <div className="space-y-3 p-3 rounded-lg border border-slate-200 bg-[#F6F8FA]">
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
              <div>
                <label className="block text-[10px] font-bold uppercase text-[#4B71BF] mb-1">
                  Break Category
                </label>
                <select
                  value={rbBreakKind}
                  onChange={(e) => {
                    const next = e.target.value as "LUNCH_BREAK" | "CLASS_BREAK" | "SHORT_BREAK";
                    setRbBreakKind(next);
                    if (next === "LUNCH_BREAK") {
                      setFormStartTime("13:00");
                      setFormEndTime("13:40");
                    } else {
                      setFormStartTime("10:20");
                      setFormEndTime("10:30");
                    }
                  }}
                  className="w-full px-2 py-1.5 text-xs border border-slate-200 rounded-lg bg-white text-[#010440]"
                >
                  <option value="CLASS_BREAK">Class / Washroom Break</option>
                  <option value="LUNCH_BREAK">Classroom Lunch Break</option>
                  <option value="SHORT_BREAK">Short / Tea Break</option>
                </select>
              </div>
              <div>
                <label className="block text-[10px] font-bold uppercase text-[#4B71BF] mb-1">
                  Applies To Date
                </label>
                <div className="w-full px-2 py-1.5 text-xs border border-slate-200 rounded-lg bg-white text-[#010440] font-semibold font-mono tabular-nums">
                  {scheduleDate} only
                </div>
                <p className="text-[10px] text-slate-600 mt-1">
                  Room breaks copy to the next date when copying a day; edits apply only to that date.
                </p>
              </div>
            </div>

            <div>
              <label className="block text-[10px] font-bold uppercase text-[#4B71BF] mb-1">
                Filter Building
              </label>
              <select
                value={rbBuildingFilterId}
                onChange={(e) => setRbBuildingFilterId(Number(e.target.value))}
                className="w-full px-2 py-1.5 text-xs border border-slate-200 rounded-lg bg-white text-[#010440]"
              >
                <option value={0}>All Buildings ({divisionBuildings.length})</option>
                {divisionBuildings.map((b) => (
                  <option key={b.id} value={b.id}>
                    {b.code} — {b.name}
                  </option>
                ))}
              </select>
            </div>

            <div className="space-y-1.5">
              <div className="flex items-center justify-between gap-2">
                <span className="text-[10px] font-bold uppercase text-[#4B71BF]">
                  Select Room(s) ({rbSelectedRoomIds.length} selected)
                </span>
                <div className="flex items-center gap-2">
                  <button
                    type="button"
                    onClick={() => setRbSelectedRoomIds(rbVisibleRooms.map((r) => r.id))}
                    className="text-[11px] font-semibold text-[#3B4FBF] hover:underline"
                  >
                    Select Visible ({rbVisibleRooms.length})
                  </button>
                  <button
                    type="button"
                    onClick={() => setRbSelectedRoomIds([])}
                    className="text-[11px] font-semibold text-slate-600 hover:underline"
                  >
                    Clear
                  </button>
                </div>
              </div>
              <div className="max-h-28 overflow-y-auto ocs-scroll flex flex-wrap gap-1.5 p-2 rounded-lg border border-slate-200 bg-white">
                {rbVisibleRooms.map((r) => {
                  const checked = rbSelectedRoomIds.includes(r.id);
                  const bCode = divisionBuildings.find((b) => b.id === r.building_id)?.code || "";
                  return (
                    <button
                      key={r.id}
                      type="button"
                      onClick={() =>
                        setRbSelectedRoomIds((prev) =>
                          prev.includes(r.id) ? prev.filter((id) => id !== r.id) : [...prev, r.id]
                        )
                      }
                      className={`px-2 py-1 rounded-lg border text-[11px] font-mono btn-tactile ${
                        checked
                          ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                          : "bg-[#F6F8FA] text-[#010440] border-slate-200 hover:border-[#3B4FBF]/45"
                      }`}
                    >
                      {bCode ? `${bCode} ` : ""}
                      {r.room_no}
                    </button>
                  );
                })}
                {rbVisibleRooms.length === 0 && (
                  <span className="text-[11px] text-slate-600">No rooms found in selected building.</span>
                )}
              </div>
            </div>
          </div>
        ) : !isLunchBreak ? (
          <div className="grid grid-cols-2 gap-3">
            <div>
              <label className="block text-xs font-semibold text-[#010440] mb-1">Building</label>
              <select
                value={formBuildingId}
                onChange={(e) => {
                  const bId = Number(e.target.value);
                  setFormBuildingId(bId);
                  const firstRoom = divisionCampusRooms.find((r) => r.building_id === bId);
                  setFormRoomId(allowNoRoom && formRoomId === 0 ? 0 : firstRoom?.id || 0);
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
                {allowNoRoom && <option value={0}>No Room (Optional)</option>}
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
        ) : null}

        {strictWingSlotMode ? (
          <div className="space-y-2 p-3 rounded-lg border border-[#3B4FBF]/25 bg-[#F6F8FA]">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <label className="text-xs font-semibold text-[#010440] inline-flex items-center gap-1.5">
                <Clock className="w-3.5 h-3.5 text-[#3B4FBF]" />
                Select Wing Time Slot (
                {meta.campuses.find((c) => c.id === activeCampusId)?.code || "Wing"}) *
              </label>
              {!hideGridNavigation && Boolean(user && (user.is_super_admin || user.role === "ADMIN_HEAD")) && (
                <Link
                  href="/settings#wing-time-slots"
                  className="text-[11px] font-semibold text-[#3B4FBF] hover:underline whitespace-nowrap"
                >
                  Manage / Replace Slots in Settings →
                </Link>
              )}
            </div>

            <select
              value={currentTimeKey}
              required
              onChange={(e) => {
                const val = e.target.value;
                if (val.includes("-")) {
                  const [st, en] = val.split("-");
                  setFormStartTime(st);
                  setFormEndTime(en);
                }
              }}
              className="w-full px-2.5 py-2 text-xs border border-slate-300 rounded-lg bg-white font-mono font-semibold text-[#010440] tabular-nums"
            >
              {isLegacyUnlistedTime && (
                <option value={currentTimeKey}>
                  Legacy Slot · {formStartTime}–{formEndTime} ({durationMinutes}m — not in current wing slots)
                </option>
              )}
              {drawerWingTimeSlots.map((wts) => {
                const dur = wts.duration_minutes ?? (hhmmToMinutes(wts.end_time) - hhmmToMinutes(wts.start_time));
                return (
                  <option key={wts.id} value={wts.time_key}>
                    {wts.label ? `${wts.label} · ` : ""}
                    {wts.start_time}–{wts.end_time} ({dur}m)
                  </option>
                );
              })}
            </select>
            <div className="text-[10px] text-slate-600">
              {hideGridNavigation
                ? "Time uses this wing's configured slot list."
                : "Time strictly comes from this wing's configured slots. To change a slot time from a future date, use Settings → Wing Time Slots → Replace Time."}
            </div>
          </div>
        ) : (
          <div className="space-y-1.5">
            {!isBreakSlot && (
              <div className="flex flex-wrap items-center justify-between gap-2 text-[11px] text-slate-700">
                <span>No fixed wing time slots configured yet for this wing.</span>
                {!hideGridNavigation && Boolean(user && (user.is_super_admin || user.role === "ADMIN_HEAD")) && (
                  <Link
                    href="/settings#wing-time-slots"
                    className="font-semibold text-[#3B4FBF] hover:underline whitespace-nowrap"
                  >
                    Configure wing slots in Settings →
                  </Link>
                )}
              </div>
            )}
            <div className="grid grid-cols-2 gap-3">
              <div>
                <label className="block text-xs font-semibold text-[#010440] mb-1">Start Time</label>
                <input
                  type="time"
                  value={formStartTime}
                  onChange={(e) => setFormStartTime(e.target.value)}
                  required
                  className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg tabular-nums"
                />
              </div>
              <div>
                <div className="flex items-center justify-between mb-1">
                  <label className="text-xs font-semibold text-[#010440]">End Time</label>
                  <div className="flex items-center gap-1.5">
                    {durationMinutes > 0 && (
                      <span className="text-[10px] font-bold text-[#3B4FBF] tabular-nums">
                        {formatDurationMinutes(durationMinutes)} ({durationMinutes}m)
                      </span>
                    )}
                    {!isLunchBreak && !isRoomBreak && formStartTime && (
                      <button
                        type="button"
                        onClick={() => {
                          const mins = getWingDefaultPeriodMinutes(
                            meta,
                            Number(formExecCampusId) || props.presetCampusId || meta?.campuses?.[0]?.id
                          );
                          setFormEndTime(addMinutesToHhmm(formStartTime, mins));
                        }}
                        className="px-1.5 py-0.5 rounded-md border border-slate-200 bg-[#F6F8FA] hover:border-[#3B4FBF]/45 text-[10px] font-semibold text-[#010440] tabular-nums"
                        title="Set End Time using this Wing's default period duration from Settings"
                      >
                        +{getWingDefaultPeriodMinutes(meta, Number(formExecCampusId) || props.presetCampusId || meta?.campuses?.[0]?.id)}m
                      </button>
                    )}
                  </div>
                </div>
                <input
                  type="time"
                  value={formEndTime}
                  onChange={(e) => setFormEndTime(e.target.value)}
                  required
                  className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg tabular-nums"
                />
              </div>
            </div>
          </div>
        )}

        {!isRoomBreak && (
          <div>
            <div className="flex items-center justify-between mb-1">
              <label className="text-xs font-semibold text-[#010440]">
                Faculty {isLunchBreak ? <span className="text-rose-600">*</span> : null}
              </label>
              {!hideGridNavigation && editingSlot?.faculty_code && (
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
              required={isLunchBreak}
              onChange={(e) => {
                const nextFacId = e.target.value;
                setFormFacultyId(nextFacId);
                setFormPlannedLectureId(0);
                setFormTopicName("");
                setBulkResult(null);
                if (!isBreakSlot) {
                  const f = meta.faculty.find((item) => String(item.id) === nextFacId);
                  setFormSubject(f?.subject ? f.subject : "");
                }
              }}
              className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg bg-white"
            >
              <option value="">-- Select Faculty --</option>
              {eligibleDrawerFaculty.map((f) => {
                const scopeBadge =
                  f.visibility_mode === "GLOBAL"
                    ? "Global"
                    : `Wing-Scoped: ${(f.visible_campus_ids || [])
                        .map((cid) => meta.campuses.find((c) => c.id === cid)?.code || `#${cid}`)
                        .join("/")}`;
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
        )}

        {isBreakSlot ? (
          <div>
            <label className="block text-xs font-semibold text-[#010440] mb-1">
              Break Label <span className="text-slate-500 font-normal">(optional)</span>
            </label>
            <input
              type="text"
              value={formBatch}
              onChange={(e) => setFormBatch(e.target.value)}
              placeholder={
                isRoomBreak ? "e.g. NEET Classroom Lunch / Tea Break" : "e.g. Personal Lunch Break"
              }
              className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg"
            />
          </div>
        ) : (
          <>
            <div className="grid grid-cols-2 gap-3">
              <div>
                <label className="block text-xs font-semibold text-[#010440] mb-1">Short Label</label>
                <input
                  type="text"
                  value={formShortLabel}
                  onChange={(e) => setFormShortLabel(e.target.value)}
                  placeholder="11th NEET"
                  className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg"
                />
              </div>
              <div>
                <label className="block text-xs font-semibold text-[#010440] mb-1">Subject</label>
                <input
                  type="text"
                  value={formSubject}
                  onChange={(e) => {
                  setFormSubject(e.target.value);
                  setFormPlannedLectureId(0);
                  setBulkResult(null);
                }}
                  placeholder="Physics"
                  className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg"
                />
              </div>
            </div>

            <div className="space-y-3">
              <div>
                <label className="block text-xs font-semibold text-[#010440] mb-1">
                  Substitute Faculty <span className="text-slate-500 font-normal">(optional)</span>
                </label>
                <select
                  value={formSubstituteFacultyId}
                  onChange={(e) => setFormSubstituteFacultyId(e.target.value)}
                  className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg bg-white"
                >
                  <option value="">-- No Substitute --</option>
                  {eligibleDrawerFaculty
                    .filter((f) => String(f.id) !== formFacultyId)
                    .map((f) => (
                      <option key={`sub-${f.id}`} value={f.id}>
                        {f.faculty_code} — {f.name} ({f.subject || "General"})
                      </option>
                    ))}
                </select>
              </div>
              <label className="flex items-center gap-2 px-2.5 py-2 rounded-lg border border-slate-200 bg-[#F6F8FA] text-xs font-semibold text-[#010440] cursor-pointer">
                <input
                  type="checkbox"
                  checked={formIsSelfStudy}
                  onChange={(e) => setFormIsSelfStudy(e.target.checked)}
                  className="rounded border-slate-300 text-[#3B4FBF] focus:ring-[#3B4FBF]"
                />
                <span>Self-Study / Student Supervision Slot</span>
              </label>
            </div>

            <div className="space-y-2">
              <label className="block text-xs font-semibold text-[#010440]">
                Batch{activeDrawerDivision ? ` (${activeDrawerDivision.name})` : ""}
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
                  setFormPlannedLectureId(0);
                  setBulkResult(null);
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
                <option value={-1}>+ Custom Batch / Task Label</option>
              </select>

              {(formBatchId === -1 || (formBatchId === 0 && formBatch.trim() !== "")) && (
                <input
                  type="text"
                  value={formBatch}
                  onChange={(e) => {
                    setFormBatchId(-1);
                    setFormBatch(e.target.value);
                    setFormPlannedLectureId(0);
                    setBulkResult(null);
                  }}
                  placeholder="Enter batch or duty label (e.g. N-Striker Beta EM / Doubt Clearing)"
                  className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg"
                />
              )}

              {!isBreakSlot && (teacherDspPlans.length > 0 || matchedSlotDspPlan) && (
                <div className="p-2.5 rounded-lg border border-slate-200 bg-[#F6F8FA] space-y-1.5 text-[11px]">
                  {matchedSlotDspPlan ? (
                    <div className="text-[#010440] font-semibold flex flex-wrap items-center gap-1.5">
                      <span className="px-1.5 py-0.5 rounded bg-[#99A637]/20 border border-[#99A637] text-[#495113] text-[10px] font-bold">
                        DSP Linked
                      </span>
                      <span>
                        {matchedSlotDspPlan.title} ({matchedSlotDspPlan.batch_display} · {matchedSlotDspPlan.subject} · {matchedSlotDspPlan.total_lectures} lec)
                      </span>
                      <span className="text-[10px] text-slate-700 font-normal">
                        — Teacher gets Lecture/Topic Select automatically in Schedule &amp; EOD.
                      </span>
                    </div>
                  ) : (
                    <div className="text-amber-900 text-[10px] font-semibold">
                      {formBatch.trim()
                        ? `Batch "${formBatch.trim()}" has no active Weekly DSP Plan — DSP Lecture Select only appears for matched batch plans.`
                        : "Select a Batch matching this teacher's Weekly DSP Plan so Lecture/Topic Select unlocks for them in EOD."}
                    </div>
                  )}

                  {teacherDspPlans.length > 0 && (
                    <div className="flex flex-wrap items-center gap-1.5 pt-0.5">
                      <span className="text-[10px] font-bold uppercase text-[#4B71BF]">
                        Teacher Weekly DSP Batches:
                      </span>
                      {teacherDspPlans.map((dp) => {
                        const isCurrent = matchedSlotDspPlan?.id === dp.id;
                        return (
                          <button
                            key={dp.id}
                            type="button"
                            onClick={() => {
                              const picked = divisionBatches.find(
                                (b) =>
                                  (dp.batch_id && b.id === dp.batch_id) ||
                                  b.name.trim().toLowerCase() === dp.batch_display.trim().toLowerCase()
                              );
                              if (picked) {
                                setFormBatchId(picked.id);
                                setFormBatch(picked.name);
                                setFormShortLabel(picked.short_class_label);
                              } else {
                                setFormBatchId(-1);
                                setFormBatch(dp.batch_display);
                              }
                              if (dp.subject) setFormSubject(dp.subject);
                              setFormPlannedLectureId(0);
                              setBulkResult(null);
                            }}
                            className={`px-2 py-0.5 rounded-lg border text-[10px] font-semibold btn-tactile ${
                              isCurrent
                                ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                                : "bg-white text-[#010440] border-slate-300 hover:border-[#3B4FBF]"
                            }`}
                            title={`${dp.title} (${dp.total_lectures} lec)`}
                          >
                            {dp.batch_display} · {dp.subject}
                          </button>
                        );
                      })}
                    </div>
                  )}
                </div>
              )}

              <div className="space-y-2 pt-1">
                <label className="block text-xs font-semibold text-[#010440]">
                  Planned Topic / Lecture <span className="text-slate-500 font-normal">(optional)</span>
                </label>
                {matchedSlotDspPlan && (
                  <div className="p-2.5 rounded-lg border border-slate-200 bg-white space-y-2 text-[11px]">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                      <span className="font-semibold text-[#010440]">
                        DSP Plan Lecture ({dspLectures.length} lectures)
                      </span>
                      {canPlanFutureDates && planMode === "multi" && (
                        <label className="inline-flex items-center gap-1.5 text-[10px] font-semibold text-[#3B4FBF] cursor-pointer">
                          <input
                            type="checkbox"
                            checked={autoSequenceLectures}
                            onChange={(e) => setAutoSequenceLectures(e.target.checked)}
                          />
                          Auto-sequence next lectures across dates
                        </label>
                      )}
                    </div>
                    {dspLecturesLoading ? (
                      <div className="text-[10px] text-slate-600">Loading lectures...</div>
                    ) : dspLectures.length > 0 ? (
                      <select
                        value={formPlannedLectureId}
                        onChange={(e) => {
                          const nextId = Number(e.target.value);
                          setFormPlannedLectureId(nextId);
                          const lec = dspLectures.find((l) => l.id === nextId);
                          if (lec && (!canPlanFutureDates || planMode === "single")) {
                            const lbl = (lec.lecture_name || lec.topic_name || "").trim();
                            setFormTopicName(lbl ? `L${lec.lecture_no}: ${lbl}` : `Lecture ${lec.lecture_no}`);
                          }
                        }}
                        className="w-full px-2 py-1.5 text-xs border border-slate-200 rounded-lg bg-white"
                      >
                        <option value={0}>
                          {canPlanFutureDates && planMode === "multi" && autoSequenceLectures
                            ? "-- Auto-start from first incomplete lecture --"
                            : "-- No specific lecture linked --"}
                        </option>
                        {dspLectures.map((l) => (
                          <option key={l.id} value={l.id}>
                            W{l.week_no}·L{l.lecture_no} — {l.lecture_name || l.topic_name || "Untitled"} ({l.status})
                          </option>
                        ))}
                      </select>
                    ) : (
                      <div className="text-[10px] text-slate-600">No lectures found in this DSP plan yet.</div>
                    )}
                    {canPlanFutureDates && planMode === "multi" && plannedLectureSequence.length > 0 && (
                      <div className="flex flex-wrap gap-1 pt-0.5">
                        {plannedLectureSequence.slice(0, 8).map((item) => (
                          <span
                            key={`seq-${item.date}`}
                            className="px-1.5 py-0.5 rounded bg-[#EEF2FF] border border-[#3B4FBF]/25 text-[10px] font-mono text-[#010440]"
                          >
                            {item.date.slice(5)} → {item.lecture ? `L${item.lecture.lecture_no}` : "—"}
                          </span>
                        ))}
                        {plannedLectureSequence.length > 8 && (
                          <span className="text-[10px] text-slate-600">
                            +{plannedLectureSequence.length - 8} more
                          </span>
                        )}
                      </div>
                    )}
                  </div>
                )}
                <input
                  type="text"
                  value={formTopicName}
                  onChange={(e) => setFormTopicName(e.target.value)}
                  placeholder="Optional topic note (auto-filled when a DSP lecture is picked)"
                  maxLength={200}
                  className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-lg"
                />
              </div>
            </div>
          </>
        )}

        {!isUnifiedRoomBreakManager &&
          clashPreview?.room_break_warnings &&
          clashPreview.room_break_warnings.length > 0 && (
            <div className="p-3 rounded-lg bg-amber-50 border border-amber-300 text-xs text-amber-950 space-y-1">
              <div className="font-bold inline-flex items-center gap-1.5">
                <Clock className="w-3.5 h-3.5 text-amber-700" />
                Room Break Overlap Warning
              </div>
              {clashPreview.room_break_warnings.map((bw, idx) => (
                <div key={`rbw-${idx}`}>
                  • {bw.room_no || "Selected room"} has <strong>{bw.label}</strong> ({bw.window})
                  {bw.overlap_minutes ? ` — overlaps by ${bw.overlap_minutes}m` : ""}
                </div>
              ))}
            </div>
          )}

        {!isUnifiedRoomBreakManager && clashPreview?.has_clash && (
          <div role="alert" className="p-3 rounded-lg bg-rose-50 border border-rose-200 text-xs text-rose-900 space-y-1.5">
            <div className="font-bold flex items-center gap-1.5">
              <AlertTriangle className="w-4 h-4 text-rose-700" />
              Real-Time Clash Shield
            </div>
            {clashPreview.on_leave && (
              <div className="p-2 rounded-lg bg-amber-50 border border-amber-300 text-amber-950 font-medium">
                • <strong>Teacher on Approved Leave</strong> (
                {clashPreview.leave_details?.leave_type || "LEAVE"} ·{" "}
                {clashPreview.leave_details?.leave_scope || "FULL_DAY"}
                {clashPreview.leave_details?.reason ? ` — ${clashPreview.leave_details.reason}` : ""})
                : pick another teacher or assign a <strong>Substitute Faculty</strong> above.
              </div>
            )}
            {(clashPreview.faculty_clashes || []).map((c, idx) => {
              const rowKey = `fc-${idx}`;
              const adjustable = canAdjustConflictRef(c, canUseOcsApi, canManageDprApi);
              const isSameSelf = Boolean(
                (c.ocs_slot_id && editingSlot?.id === c.ocs_slot_id) ||
                  (c.conflicting_task_id && editingDprTask?.id === c.conflicting_task_id)
              );
              return (
                <div key={rowKey} className="flex flex-wrap items-center justify-between gap-2">
                  <span>
                    • Faculty overlap ({c.overlap_minutes}m){" "}
                    {c.cross_campus && c.campus_code === "OTHER_WING" ? (
                      <strong>(Busy in another wing)</strong>
                    ) : (
                      <>
                        at <strong>{c.campus_code}</strong>
                        {c.room_no ? <> · Room <strong>{c.room_no}</strong></> : null}
                        {c.batch_display ? <> · {c.batch_display}</> : null}
                      </>
                    )}{" "}
                    ({c.task_type}, {c.start_time}-{c.end_time})
                  </span>
                  {adjustable && !isSameSelf && (
                    <button
                      type="button"
                      disabled={loadingConflictKey !== null}
                      onClick={() => handleAdjustConflict(c, rowKey)}
                      className="inline-flex items-center gap-1 px-2 py-0.5 rounded-md border border-rose-300 bg-white hover:bg-rose-700 hover:text-white text-rose-800 text-[10px] font-bold whitespace-nowrap transition-colors disabled:opacity-50"
                      title="Open this conflicting slot right here to inspect or adjust it"
                    >
                      {loadingConflictKey === rowKey ? (
                        <Loader2 className="w-3 h-3 animate-spin" />
                      ) : (
                        <Pencil className="w-3 h-3" />
                      )}
                      Adjust Slot
                    </button>
                  )}
                </div>
              );
            })}
            {(clashPreview.room_clashes || []).map((c, idx) => {
              const rowKey = `rc-${idx}`;
              const adjustable = canAdjustConflictRef(c, canUseOcsApi, canManageDprApi);
              const isSameSelf = Boolean(
                (c.ocs_slot_id && editingSlot?.id === c.ocs_slot_id) ||
                  (c.conflicting_task_id && editingDprTask?.id === c.conflicting_task_id)
              );
              return (
                <div key={rowKey} className="flex flex-wrap items-center justify-between gap-2">
                  <span>
                    • Room overlap ({c.overlap_minutes}m) with{" "}
                    <strong>{c.faculty_code || c.with_faculty || "Slot"}</strong>
                    {c.faculty_name ? ` (${c.faculty_name})` : ""}
                    {c.batch_display ? ` · ${c.batch_display}` : ""} (
                    {c.start_time || c.time}
                    {c.end_time ? `-${c.end_time}` : ""})
                  </span>
                  {adjustable && !isSameSelf && (
                    <button
                      type="button"
                      disabled={loadingConflictKey !== null}
                      onClick={() => handleAdjustConflict(c, rowKey)}
                      className="inline-flex items-center gap-1 px-2 py-0.5 rounded-md border border-rose-300 bg-white hover:bg-rose-700 hover:text-white text-rose-800 text-[10px] font-bold whitespace-nowrap transition-colors disabled:opacity-50"
                      title="Open this conflicting slot right here to inspect or adjust it"
                    >
                      {loadingConflictKey === rowKey ? (
                        <Loader2 className="w-3 h-3 animate-spin" />
                      ) : (
                        <Pencil className="w-3 h-3" />
                      )}
                      Adjust Slot
                    </button>
                  )}
                </div>
              );
            })}
            {(clashPreview.batch_clashes || []).map((c, idx) => {
              const rowKey = `bc-${idx}`;
              const adjustable = canAdjustConflictRef(c, canUseOcsApi, canManageDprApi);
              const isSameSelf = Boolean(
                (c.ocs_slot_id && editingSlot?.id === c.ocs_slot_id) ||
                  (c.conflicting_task_id && editingDprTask?.id === c.conflicting_task_id)
              );
              return (
                <div key={rowKey} className="flex flex-wrap items-center justify-between gap-2">
                  <span>
                    • Batch overlap ({c.overlap_minutes}m) for{" "}
                    <strong>{c.batch_display || "Batch"}</strong> with{" "}
                    <strong>{c.faculty_code || c.with_faculty || "Faculty"}</strong>
                    {c.faculty_name ? ` (${c.faculty_name})` : ""}
                    {c.room_no ? ` · Room ${c.room_no}` : ""} (
                    {c.start_time || c.time}
                    {c.end_time ? `-${c.end_time}` : ""})
                  </span>
                  {adjustable && !isSameSelf && (
                    <button
                      type="button"
                      disabled={loadingConflictKey !== null}
                      onClick={() => handleAdjustConflict(c, rowKey)}
                      className="inline-flex items-center gap-1 px-2 py-0.5 rounded-md border border-rose-300 bg-white hover:bg-rose-700 hover:text-white text-rose-800 text-[10px] font-bold whitespace-nowrap transition-colors disabled:opacity-50"
                      title="Open this conflicting slot right here to inspect or adjust it"
                    >
                      {loadingConflictKey === rowKey ? (
                        <Loader2 className="w-3 h-3 animate-spin" />
                      ) : (
                        <Pencil className="w-3 h-3" />
                      )}
                      Adjust Slot
                    </button>
                  )}
                </div>
              );
            })}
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

        {bulkResult && (
          <div className="p-3 rounded-lg border border-amber-300 bg-amber-50 text-xs text-amber-950 space-y-2">
            <div className="font-bold">{bulkResult.message}</div>
            {bulkResult.skipped.length > 0 && (
              <div className="space-y-1">
                <div className="text-[10px] font-bold uppercase text-amber-900">Skipped Dates</div>
                <ul className="list-disc pl-4 space-y-0.5 text-[11px]">
                  {bulkResult.skipped.map((sk) => (
                    <li key={`sk-${sk.date}`}>
                      <strong className="font-mono">{sk.date}</strong> — {sk.reason}
                    </li>
                  ))}
                </ul>
              </div>
            )}
            <div className="flex justify-end">
              <button
                type="button"
                onClick={onClose}
                className="px-3 py-1 rounded-lg bg-[#010440] text-white text-[11px] font-semibold"
              >
                Done
              </button>
            </div>
          </div>
        )}

        <div className="flex items-center justify-between gap-3 pt-4 border-t border-slate-200/60">
          {editingSlot && onRequestDelete && ((!isEditingSlotStarted && !isEditingSlotProtectedHistory) || canAdminManageStarted) ? (
            <button
              type="button"
              onClick={() => onRequestDelete(editingSlot)}
              disabled={saving}
              className="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg border border-rose-200 text-rose-700 hover:bg-rose-50 text-xs font-semibold btn-tactile"
            >
              <Trash2 className="w-3.5 h-3.5" />
              {isEditingSlotStarted ? "Cancel Slot" : "Delete"}
            </button>
          ) : (
            <div />
          )}

          <div className="flex flex-col items-end gap-2">
            {isEditingSlotStarted && canAdminManageStarted && startedReasonMissing && (
              <div className="text-[11px] font-semibold text-amber-800">
                Enter Change Reason (min 5 chars) at the top to save.
              </div>
            )}
            {slotFormErr && (
              <div role="alert" className="w-full p-2.5 rounded-lg bg-rose-50 border border-rose-200 text-xs font-medium text-rose-800">
                {slotFormErr}
              </div>
            )}
            <div className="flex items-center gap-2">
              <button
                type="button"
                onClick={isNestedConflict && onPopBack ? onPopBack : onClose}
                className="px-3.5 py-2 rounded-lg border border-slate-200 hover:border-[#3B4FBF]/45 text-xs font-semibold text-slate-700 hover:bg-[#F6F8FA] btn-tactile"
              >
                {isNestedConflict ? "Back" : "Close"}
              </button>
              <button
                type="submit"
                disabled={
                  saving ||
                  ocsSaveBlocked ||
                  startedEditLockedForUser ||
                  startedReasonMissing ||
                  Boolean(calendarDayLock && (!canPlanFutureDates || planMode === "single")) ||
                  (!allowNoRoom && !isUnifiedRoomBreakManager && formRoomId <= 0) ||
                  (canPlanFutureDates && planMode === "multi" && (multiDatePreview.dates.length === 0 || multiDatePreview.rangeTooWide)) ||
                  (!isUnifiedRoomBreakManager &&
                    !(canPlanFutureDates && planMode === "multi") &&
                    ((clashPreview?.faculty_clashes?.length || 0) > 0 ||
                      (!isBreakSlot && Boolean(clashPreview?.on_leave) && !formSubstituteFacultyId)))
                }
                className="inline-flex items-center gap-1.5 px-4 py-2 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile disabled:opacity-60"
              >
                {isUnifiedRoomBreakManager && <Plus className="w-3.5 h-3.5" />}
                {saving
                  ? "Saving..."
                  : isEditingSlotStarted && canAdminManageStarted
                    ? "Save Started Edit"
                    : isUnifiedRoomBreakManager
                      ? "Save Room Break"
                      : canPlanFutureDates && planMode === "multi"
                        ? `Plan ${multiDatePreview.dates.length} Date(s) (Draft)`
                        : isLunchBreak
                          ? "Save Lunch Break"
                          : canUseOcsApi
                            ? "Save & Sync DPR"
                            : "Save DPR Slot"}
              </button>
            </div>
          </div>
        </div>
      </form>

      {isUnifiedRoomBreakManager && (
        <div className="card-clean rounded-xl p-3.5 bg-white space-y-2 text-xs">
          <div className="text-[11px] font-bold uppercase text-[#4B71BF]">
            Active Room Break Slots ({activeVisibleRoomBreaks.length})
          </div>
          {activeVisibleRoomBreaks.length === 0 ? (
            <div className="p-3 rounded-lg border border-dashed border-slate-200 text-slate-600 text-center">
              No room-specific break slots configured yet for this selection.
            </div>
          ) : (
            <div className="divide-y divide-slate-200 border border-slate-200 rounded-lg overflow-hidden max-h-56 overflow-y-auto ocs-scroll">
              {activeVisibleRoomBreaks.map((brk) => (
                <div
                  key={brk.id}
                  className="px-3 py-2 bg-white flex items-center justify-between gap-2"
                >
                  <div className="min-w-0">
                    <div className="font-bold text-[#010440]">
                      {brk.campus_code ? `${brk.campus_code} · ` : ""}
                      {brk.building_code ? `${brk.building_code} ` : ""}
                      {brk.room_no}{" "}
                      <span className="ml-1 px-1.5 py-0.5 rounded bg-amber-100 border border-amber-300 text-amber-950 font-mono text-[10px]">
                        {brk.window} ({brk.duration_minutes}m)
                      </span>
                    </div>
                    <div className="text-[11px] text-slate-600">
                      {brk.label} ·{" "}
                      {brk.scope === "DATE"
                        ? `For ${brk.schedule_date}`
                        : "Legacy Daily Default"}
                    </div>
                  </div>
                  <button
                    type="button"
                    disabled={rbDeletingId === brk.id}
                    onClick={() => void handleDeleteRoomBreak(brk.id)}
                    className="p-1.5 rounded-lg border border-slate-200 bg-[#F6F8FA] text-slate-600 hover:text-rose-700 hover:border-rose-300 disabled:opacity-50"
                    title="Remove room break slot"
                  >
                    <Trash2 className="w-3.5 h-3.5" />
                  </button>
                </div>
              ))}
            </div>
          )}
        </div>
      )}
    </div>
  );
}
