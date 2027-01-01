"use client";

import { useCallback, useEffect, useMemo, useState } from "react";
import { AlertTriangle, ArrowLeftRight, CheckCircle2, Clock, RefreshCw } from "lucide-react";
import { SideDrawer } from "@/components/SideDrawer";
import { ApiError, apiRequest } from "@/lib/api";
import { getCurrentIstHhmm, getTodayIstYmd } from "@/lib/dateIst";
import type { ShiftSegmentItem } from "@/lib/types";

export function isSlotShiftWindowOpen(scheduleDate: string, endTime: string, startTime?: string): boolean {
  const today = getTodayIstYmd();
  if (scheduleDate !== today) return false;
  const nowHm = getCurrentIstHhmm();
  if (startTime && nowHm < startTime.slice(0, 5)) return false;
  if (nowHm >= endTime.slice(0, 5)) return false;
  return true;
}

export interface ShiftTargetSlot {
  dpr_task_id: number;
  schedule_date: string;
  campus_id: number;
  campus_code?: string | null;
  building_code?: string | null;
  room_no?: string | null;
  batch_display?: string | null;
  subject?: string | null;
  task_type?: string | null;
  start_time: string;
  end_time: string;
  faculty_id?: number | null;
  faculty_code?: string | null;
  faculty_name?: string | null;
  shift_segments?: ShiftSegmentItem[];
}

interface AvailableTeacherRow {
  id: number;
  faculty_code: string;
  name: string;
  subject: string | null;
  home_campus_code: string | null;
  availability: "FREE" | "BUSY" | "ON_LEAVE";
  leave_label: string | null;
  overlapping_tasks: Array<{
    dpr_task_id: number;
    start_time: string;
    end_time: string;
    overlap_minutes: number;
    campus_code: string;
    room_no: string | null;
    batch_display: string;
    subject: string | null;
    is_cross_wing: boolean;
  }>;
}

interface OverlapItem {
  dpr_task_id: number;
  depth: number;
  displaced_faculty_id: number;
  displaced_faculty_code: string | null;
  displaced_faculty_name: string | null;
  campus_code: string;
  building_code: string | null;
  room_no: string | null;
  batch_display: string;
  subject: string | null;
  task_type: string;
  slot_start_time: string;
  slot_end_time: string;
  overlap_start_time: string;
  overlap_end_time: string;
  handoff_mode: "FULL_REMAINDER" | "OVERLAP_ONLY";
  displace_start_time: string;
  displace_end_time: string;
  displace_minutes: number;
  can_offer_return: boolean;
  is_cross_wing: boolean;
  default_extend_start_time?: string;
  default_extend_end_time?: string;
  co_teachers?: Array<{ faculty_id: number; faculty_code: string | null; name: string | null }>;
  trigger_label: string;
}

interface TeacherImpactRow {
  faculty_id: number;
  faculty_code: string;
  name: string;
  subject: string | null;
  before_scheduled_minutes: number;
  after_scheduled_minutes: number;
  delta_minutes: number;
  before_transit_minutes: number;
  after_transit_minutes: number;
  before_segments: Array<{ window: string; minutes: number; wing: string; room_no: string | null; batch_display: string | null }>;
  after_segments: Array<{ window: string; minutes: number; wing: string; room_no: string | null; batch_display: string | null }>;
  after_wings: string[];
  has_cross_wing_hop: boolean;
  role_in_shift: "OUTGOING" | "INCOMING" | "DISPLACEMENT_COVER";
}

interface PreviewResponse {
  ready_to_execute: boolean;
  effective_time: string;
  outgoing_faculty: { id: number; faculty_code: string; name: string; subject: string | null } | null;
  incoming_faculty: { id: number; faculty_code: string; name: string; subject: string | null } | null;
  blocking_errors: string[];
  warnings: string[];
  unresolved_overlaps: OverlapItem[];
  planned_extensions?: Array<{
    source_dpr_task_id: number;
    faculty_code: string | null;
    room_no: string | null;
    batch_display: string | null;
    start_time: string;
    end_time: string;
    duration_minutes: number;
  }>;
  teacher_impacts: TeacherImpactRow[];
  planned_splits: Array<{
    dpr_task_id: number;
    room_no: string | null;
    batch_display: string | null;
    segments: ShiftSegmentItem[];
  }>;
}

interface DisplacementChoice {
  handoff_mode: "FULL_REMAINDER" | "OVERLAP_ONLY";
  resolution: "" | "SWAP_WITH_OUTGOING" | "ASSIGN_TEACHER" | "SELF_STUDY" | "CANCEL_REMAINDER" | "MOVE_TO_SLOT" | "ADJUST_FORWARD";
  replacement_faculty_id?: number | null;
  target_dpr_task_id?: number | null;
  extend_start_time?: string;
  extend_end_time?: string;
  note: string;
}

const REASON_OPTIONS = [
  { value: "EMERGENCY_LEAVE", label: "Emergency Leave" },
  { value: "HEALTH_ISSUE", label: "Health / Urgent Issue" },
  { value: "SWAP_REQUEST", label: "Teacher Swap Request" },
  { value: "CROSS_WING_URGENT", label: "Cross-Wing Urgent Duty" },
  { value: "ADMIN_REASSIGNMENT", label: "Admin Reassignment" },
  { value: "LATE_ARRIVAL", label: "Late Arrival Cover" },
  { value: "OTHER", label: "Other" },
];

const DISPOSITION_OPTIONS = [
  { value: "RELEASED_FREE", label: "Released / Free" },
  { value: "SHIFTED_TO_TASK", label: "Shifted to Another Slot (or Swapped)" },
  { value: "ASSIGNED_NEW_DUTY", label: "Assigned New Duty (DC / Rec / Other)" },
  { value: "MARKED_LEAVE", label: "Marked on Leave" },
  { value: "EMERGENCY_EXIT", label: "Emergency Exit from Campus" },
  { value: "CANCELLED", label: "Class / Duty Cancelled" },
];

function hhmmToMin(hm: string): number {
  const [h, m] = hm.slice(0, 5).split(":").map(Number);
  return (Number.isFinite(h) ? h : 0) * 60 + (Number.isFinite(m) ? m : 0);
}

function minToHhmm(total: number): string {
  const c = Math.max(0, Math.min(1439, total));
  return `${String(Math.floor(c / 60)).padStart(2, "0")}:${String(c % 60).padStart(2, "0")}`;
}

function getDefaultShiftTime(start: string, end: string): string {
  const nowParts = new Intl.DateTimeFormat("en-GB", {
    timeZone: "Asia/Kolkata",
    hour: "2-digit",
    minute: "2-digit",
    hour12: false,
  }).format(new Date());
  const nowMin = hhmmToMin(nowParts);
  const s = hhmmToMin(start);
  const e = hhmmToMin(end);
  if (nowMin >= s && nowMin < e) return minToHhmm(nowMin);
  return minToHhmm(s + Math.floor(Math.max(1, e - s) / 2));
}

export function MidLectureShiftDrawer({
  open,
  target,
  onClose,
  onShifted,
}: {
  open: boolean;
  target: ShiftTargetSlot | null;
  onClose: () => void;
  onShifted: (msg: string) => void | Promise<void>;
}) {
  if (!open || !target) return null;
  return (
    <MidLectureShiftDrawerInner
      key={`${target.dpr_task_id}-${target.schedule_date}-${target.start_time}`}
      target={target}
      onClose={onClose}
      onShifted={onShifted}
    />
  );
}

function MidLectureShiftDrawerInner({
  target,
  onClose,
  onShifted,
}: {
  target: ShiftTargetSlot;
  onClose: () => void;
  onShifted: (msg: string) => void | Promise<void>;
}) {
  const [effectiveTime, setEffectiveTime] = useState(() =>
    getDefaultShiftTime(target.start_time, target.end_time)
  );
  const [incomingFacultyId, setIncomingFacultyId] = useState<string>("");
  const [reasonCode, setReasonCode] = useState("ADMIN_REASSIGNMENT");
  const [reasonNote, setReasonNote] = useState("");
  const [outgoingDisposition, setOutgoingDisposition] = useState("RELEASED_FREE");
  const [outgoingNote, setOutgoingNote] = useState("");
  const [createLeaveEntry, setCreateLeaveEntry] = useState(false);
  const [displacements, setDisplacements] = useState<Record<number, DisplacementChoice>>({});

  const [teachers, setTeachers] = useState<AvailableTeacherRow[]>([]);
  const [loadingTeachers, setLoadingTeachers] = useState(false);
  const [preview, setPreview] = useState<PreviewResponse | null>(null);
  const [previewBusy, setPreviewBusy] = useState(false);
  const [saving, setSaving] = useState(false);
  const [errMsg, setErrMsg] = useState<string | null>(null);
  const [teacherSearch, setTeacherSearch] = useState("");

  const loadTeachers = useCallback(async () => {
    if (!effectiveTime || effectiveTime >= target.end_time.slice(0, 5)) return;
    setLoadingTeachers(true);
    try {
      const qs = new URLSearchParams({
        date: target.schedule_date,
        start_time: effectiveTime,
        end_time: target.end_time.slice(0, 5),
        campus_id: String(target.campus_id),
        exclude_task_id: String(target.dpr_task_id),
      });
      const res = await apiRequest<{ success: boolean; data: { teachers: AvailableTeacherRow[] } }>(
        `/shifts/available-teachers?${qs.toString()}`
      );
      setTeachers(res.data.teachers || []);
    } catch {
      setTeachers([]);
    } finally {
      setLoadingTeachers(false);
    }
  }, [target, effectiveTime]);

  useEffect(() => {
    const id = setTimeout(() => {
      void loadTeachers();
    }, 180);
    return () => clearTimeout(id);
  }, [loadTeachers]);

  const buildPayload = useCallback(() => {
    const dispList = Object.entries(displacements)
      .filter(([, v]) => Boolean(v.resolution || v.handoff_mode === "OVERLAP_ONLY"))
      .map(([taskId, v]) => ({
        dpr_task_id: Number(taskId),
        handoff_mode: v.handoff_mode,
        resolution: v.resolution || null,
        replacement_faculty_id: v.replacement_faculty_id ? Number(v.replacement_faculty_id) : null,
        target_dpr_task_id: v.target_dpr_task_id ? Number(v.target_dpr_task_id) : null,
        extend_start_time: v.extend_start_time || null,
        extend_end_time: v.extend_end_time || null,
        note: v.note || null,
      }));
    return {
      primary_dpr_task_id: target.dpr_task_id,
      effective_time: effectiveTime,
      incoming_faculty_id: incomingFacultyId ? Number(incomingFacultyId) : null,
      reason_code: reasonCode,
      reason_note: reasonNote.trim() || null,
      outgoing_disposition: outgoingDisposition,
      outgoing_note: outgoingNote.trim() || null,
      create_leave_entry: createLeaveEntry,
      displacements: dispList,
    };
  }, [target, effectiveTime, incomingFacultyId, reasonCode, reasonNote, outgoingDisposition, outgoingNote, createLeaveEntry, displacements]);

  useEffect(() => {
    if (!incomingFacultyId || !effectiveTime) {
      return;
    }
    const payload = buildPayload();
    let cancelled = false;
    const id = setTimeout(() => {
      if (cancelled) return;
      setPreviewBusy(true);
      setErrMsg(null);
      apiRequest<{ success: boolean; data: PreviewResponse }>("/shifts/preview", {
        method: "POST",
        body: JSON.stringify(payload),
      })
        .then((res) => {
          if (!cancelled) setPreview(res.data);
        })
        .catch((err) => {
          if (!cancelled) {
            setPreview(null);
            setErrMsg(err instanceof ApiError ? err.message : "Unable to calculate shift impact.");
          }
        })
        .finally(() => {
          if (!cancelled) setPreviewBusy(false);
        });
    }, 220);
    return () => {
      cancelled = true;
      clearTimeout(id);
    };
  }, [incomingFacultyId, effectiveTime, buildPayload]);

  const filteredTeachers = useMemo(() => {
    const q = teacherSearch.trim().toLowerCase();
    return teachers.filter((t) => {
      if (!q) return true;
      return `${t.faculty_code} ${t.name} ${t.subject || ""} ${t.home_campus_code || ""}`
        .toLowerCase()
        .includes(q);
    });
  }, [teachers, teacherSearch]);

  function updateDisplacement(taskId: number, patch: Partial<DisplacementChoice>) {
    setDisplacements((prev) => {
      const cur: DisplacementChoice = prev[taskId] || {
        handoff_mode: "FULL_REMAINDER",
        resolution: "",
        replacement_faculty_id: null,
        target_dpr_task_id: null,
        note: "",
      };
      return { ...prev, [taskId]: { ...cur, ...patch } };
    });
  }

  async function handleConfirm() {
    if (!target || saving || !preview?.ready_to_execute) return;
    const payload = buildPayload();
    if (!payload) return;
    setSaving(true);
    setErrMsg(null);
    try {
      const res = await apiRequest<{ success: boolean; message: string }>("/shifts/execute", {
        method: "POST",
        body: JSON.stringify(payload),
      });
      await onShifted(res.message || "Shift applied and timings recalculated.");
      onClose();
    } catch (err) {
      setErrMsg(err instanceof ApiError ? err.message : "Failed to apply mid-lecture shift.");
    } finally {
      setSaving(false);
    }
  }

  const slotDurMin = target ? Math.max(0, hhmmToMin(target.end_time) - hhmmToMin(target.start_time)) : 0;
  const effMin = target && effectiveTime ? hhmmToMin(effectiveTime) : 0;
  const outMinPreview = target && effMin >= hhmmToMin(target.start_time) ? effMin - hhmmToMin(target.start_time) : 0;
  const inMinPreview = target && effMin < hhmmToMin(target.end_time) ? hhmmToMin(target.end_time) - effMin : 0;

  return (
    <SideDrawer
      open
      onClose={onClose}
      title="Shift Teacher (Mid-Lecture / Live)"
      subtitle={
        target
          ? `${target.schedule_date} · ${target.start_time.slice(0, 5)}–${target.end_time.slice(0, 5)} · ${target.campus_code || ""} ${target.room_no || "COMMON"}`
          : undefined
      }
      widthClass="max-w-2xl"
    >
      {!target ? null : (
        <div className="space-y-4 text-xs">
          {/* Primary Slot Card */}
          <div className="rounded-xl border border-[#3B4FBF]/25 bg-[#F6F8FA] p-3.5 space-y-1.5">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <div className="font-bold text-sm text-[#010440]">
                {target.batch_display || target.task_type || "Active Slot"}
              </div>
              <span className="px-2 py-0.5 rounded-md bg-[#3B4FBF]/10 text-[#3B4FBF] font-mono font-bold text-[11px] tabular-nums">
                {target.start_time.slice(0, 5)}–{target.end_time.slice(0, 5)} ({slotDurMin}m)
              </span>
            </div>
            <div className="text-[11px] text-slate-600 flex flex-wrap gap-2">
              <span>Current Teacher: <strong className="text-[#010440]">{target.faculty_code || "TBA"} — {target.faculty_name || "Unassigned"}</strong></span>
              {target.subject && <span>· {target.subject}</span>}
              {target.room_no && <span>· Room {target.room_no}</span>}
            </div>
            {effectiveTime && (
              <div className="pt-1 text-[11px] font-semibold text-[#010440] flex items-center gap-2 tabular-nums">
                <Clock className="w-3.5 h-3.5 text-[#3B4FBF]" />
                <span>
                  Split preview: {target.start_time.slice(0, 5)}–{effectiveTime} ({outMinPreview}m) →{" "}
                  {effectiveTime}–{target.end_time.slice(0, 5)} ({inMinPreview}m)
                </span>
              </div>
            )}
          </div>

          {/* Step 1: Time + Incoming Teacher + Reason */}
          <div className="rounded-xl border border-slate-200 bg-white p-3.5 space-y-3">
            <div className="font-bold text-[#010440]">1. Shift Details</div>
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <div>
                <label className="block font-semibold text-[#010440] mb-1">Effective Shift Time (IST)</label>
                <div className="flex items-center gap-1.5">
                  <input
                    type="time"
                    value={effectiveTime}
                    onChange={(e) => setEffectiveTime(e.target.value)}
                    className="flex-1 px-2.5 py-1.5 border border-slate-200 rounded-lg font-mono text-xs bg-white"
                  />
                  <button
                    type="button"
                    onClick={() => setEffectiveTime(getDefaultShiftTime(target.start_time, target.end_time))}
                    className="px-2 py-1.5 rounded-lg border border-slate-200 hover:bg-[#F6F8FA] text-[10px] font-semibold text-[#010440]"
                  >
                    Now
                  </button>
                  <button
                    type="button"
                    onClick={() =>
                      setEffectiveTime(
                        minToHhmm(hhmmToMin(target.start_time) + Math.floor(slotDurMin / 2))
                      )
                    }
                    className="px-2 py-1.5 rounded-lg border border-slate-200 hover:bg-[#F6F8FA] text-[10px] font-semibold text-[#010440]"
                  >
                    Half
                  </button>
                </div>
              </div>
              <div>
                <label className="block font-semibold text-[#010440] mb-1">Reason Code</label>
                <select
                  value={reasonCode}
                  onChange={(e) => {
                    setReasonCode(e.target.value);
                    if (e.target.value === "EMERGENCY_LEAVE" || e.target.value === "HEALTH_ISSUE") {
                      setOutgoingDisposition("EMERGENCY_EXIT");
                    } else if (e.target.value === "SWAP_REQUEST") {
                      setOutgoingDisposition("SHIFTED_TO_TASK");
                    }
                  }}
                  className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white text-xs"
                >
                  {REASON_OPTIONS.map((r) => (
                    <option key={r.value} value={r.value}>{r.label}</option>
                  ))}
                </select>
              </div>
            </div>

            <div>
              <div className="flex items-center justify-between gap-2 mb-1">
                <label className="font-semibold text-[#010440]">Shift To (Incoming Teacher)</label>
                <input
                  type="text"
                  value={teacherSearch}
                  onChange={(e) => setTeacherSearch(e.target.value)}
                  placeholder="Search code/name/subject..."
                  className="w-44 px-2 py-1 border border-slate-200 rounded-md text-[11px] bg-[#F6F8FA]"
                />
              </div>
              <select
                value={incomingFacultyId}
                onChange={(e) => {
                  setIncomingFacultyId(e.target.value);
                  setDisplacements({});
                  if (!e.target.value) setPreview(null);
                }}
                className="w-full px-2.5 py-2 border border-slate-200 rounded-lg bg-white text-xs"
              >
                <option value="">
                  {loadingTeachers ? "Loading available teachers..." : "Select incoming teacher (FREE listed first)"}
                </option>
                {filteredTeachers.map((t) => {
                  const ovTxt =
                    t.availability === "BUSY" && t.overlapping_tasks.length > 0
                      ? ` — BUSY: ${t.overlapping_tasks[0].batch_display} (${t.overlapping_tasks[0].start_time}–${t.overlapping_tasks[0].end_time})`
                      : t.availability === "ON_LEAVE"
                        ? ` — ON LEAVE (${t.leave_label || ""})`
                        : " — FREE";
                  return (
                    <option key={t.id} value={String(t.id)} disabled={t.availability === "ON_LEAVE"}>
                      {t.faculty_code} · {t.name} ({t.subject || "—"}){ovTxt}
                    </option>
                  );
                })}
              </select>
            </div>

            <div>
              <label className="block font-semibold text-[#010440] mb-1">Reason / Handover Note</label>
              <input
                type="text"
                value={reasonNote}
                onChange={(e) => setReasonNote(e.target.value)}
                placeholder="e.g. Teacher called for urgent exam meeting / swapped mid-class"
                className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white text-xs"
              />
            </div>
          </div>

          {/* Step 2: Outgoing Teacher New Assignment */}
          <div className="rounded-xl border border-slate-200 bg-white p-3.5 space-y-2.5">
            <div className="font-bold text-[#010440]">
              2. Outgoing Teacher ({target.faculty_code || "Current"}) — Ab Kahan Assigned Hain?
            </div>
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
              <select
                value={outgoingDisposition}
                onChange={(e) => setOutgoingDisposition(e.target.value)}
                className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white text-xs"
              >
                {DISPOSITION_OPTIONS.map((d) => (
                  <option key={d.value} value={d.value}>{d.label}</option>
                ))}
              </select>
              <input
                type="text"
                value={outgoingNote}
                onChange={(e) => setOutgoingNote(e.target.value)}
                placeholder="Duty location / remark (optional)"
                className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white text-xs"
              />
            </div>
            {(outgoingDisposition === "MARKED_LEAVE" || outgoingDisposition === "EMERGENCY_EXIT") && (
              <label className="inline-flex items-center gap-2 text-[11px] font-medium text-slate-700">
                <input
                  type="checkbox"
                  checked={createLeaveEntry}
                  onChange={(e) => setCreateLeaveEntry(e.target.checked)}
                />
                Also log a custom-window Leave entry ({effectiveTime}–{target.end_time.slice(0, 5)})
              </label>
            )}
          </div>

          {/* Step 3: Mandatory Overlap Displacement Cards */}
          {preview && preview.unresolved_overlaps.length > 0 && (
            <div className="rounded-xl border border-amber-300 bg-amber-50/70 p-3.5 space-y-3">
              <div className="flex items-center gap-1.5 font-bold text-amber-950">
                <AlertTriangle className="w-4 h-4 text-amber-700" />
                <span>
                  3. Overlapping Duty Resolution Required ({preview.unresolved_overlaps.length})
                </span>
              </div>
              {preview.unresolved_overlaps.map((ov) => {
                const choice: DisplacementChoice = displacements[ov.dpr_task_id] || {
                  handoff_mode: ov.handoff_mode,
                  resolution: "",
                  replacement_faculty_id: null,
                  target_dpr_task_id: null,
                  note: "",
                };
                return (
                  <div
                    key={`${ov.dpr_task_id}-${ov.depth}`}
                    className="rounded-lg border border-amber-300/80 bg-white p-3 space-y-2"
                  >
                    <div className="flex flex-wrap items-center justify-between gap-2">
                      <div className="font-bold text-[#010440]">
                        {ov.displaced_faculty_code} overlap: {ov.batch_display}
                        {ov.room_no ? ` · ${ov.room_no}` : ""} ({ov.campus_code})
                      </div>
                      <span className="px-2 py-0.5 rounded bg-amber-100 text-amber-900 font-mono text-[10px] font-bold">
                        {ov.overlap_start_time}–{ov.overlap_end_time} ({ov.displace_minutes}m)
                      </span>
                    </div>
                    <div className="text-[11px] text-slate-600">
                      Original slot: {ov.slot_start_time}–{ov.slot_end_time}
                      {ov.subject ? ` · ${ov.subject}` : ""} · Trigger: {ov.trigger_label}
                    </div>
                    {ov.co_teachers && ov.co_teachers.length > 0 && (
                      <div className="text-[10px] text-emerald-800 bg-emerald-50 border border-emerald-200 rounded px-2 py-1">
                        Already in {ov.room_no || "same room"}: {ov.co_teachers.map((ct) => ct.faculty_code || ct.name).filter(Boolean).join(", ")}
                      </div>
                    )}

                    {ov.can_offer_return && (
                      <div className="flex flex-wrap gap-3 text-[11px]">
                        <label className="inline-flex items-center gap-1.5">
                          <input
                            type="radio"
                            name={`handoff_${ov.dpr_task_id}`}
                            checked={choice.handoff_mode === "FULL_REMAINDER"}
                            onChange={() => updateDisplacement(ov.dpr_task_id, { handoff_mode: "FULL_REMAINDER" })}
                          />
                          Full remainder ({ov.overlap_start_time}–{ov.slot_end_time})
                        </label>
                        <label className="inline-flex items-center gap-1.5">
                          <input
                            type="radio"
                            name={`handoff_${ov.dpr_task_id}`}
                            checked={choice.handoff_mode === "OVERLAP_ONLY"}
                            onChange={() => updateDisplacement(ov.dpr_task_id, { handoff_mode: "OVERLAP_ONLY" })}
                          />
                          Overlap only ({ov.overlap_start_time}–{ov.overlap_end_time}, returns after)
                        </label>
                      </div>
                    )}

                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
                      <select
                        value={choice.resolution}
                        onChange={(e) =>
                          updateDisplacement(ov.dpr_task_id, {
                            resolution: e.target.value as DisplacementChoice["resolution"],
                            replacement_faculty_id: null,
                          })
                        }
                        className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white text-xs"
                      >
                        <option value="">-- Choose where this duty goes --</option>
                        <option value="ADJUST_FORWARD">Adjust Forward (Add Make-up Slot After {ov.slot_end_time})</option>
                        <option value="SWAP_WITH_OUTGOING">2-Way Swap (Outgoing {target.faculty_code} takes this slot)</option>
                        <option value="ASSIGN_TEACHER">Assign Another Teacher (3-Way / Chain)</option>
                        <option value="MOVE_TO_SLOT">Move / Merge into Another Batch or Room</option>
                        <option value="SELF_STUDY">Supervised Self-Study Remainder</option>
                        <option value="CANCEL_REMAINDER">Cancel Remainder (Reason Required)</option>
                      </select>

                      {choice.resolution === "ADJUST_FORWARD" && (
                        <div className="space-y-1.5">
                          <div className="grid grid-cols-2 gap-1.5">
                            <input
                              type="time"
                              value={choice.extend_start_time || ov.default_extend_start_time || ov.slot_end_time}
                              onChange={(e) =>
                                updateDisplacement(ov.dpr_task_id, { extend_start_time: e.target.value })
                              }
                              aria-label="Make-up start time"
                              className="w-full px-2 py-1.5 border border-slate-200 rounded-lg bg-white text-xs font-mono"
                            />
                            <input
                              type="time"
                              value={choice.extend_end_time || ov.default_extend_end_time || ""}
                              onChange={(e) =>
                                updateDisplacement(ov.dpr_task_id, { extend_end_time: e.target.value })
                              }
                              aria-label="Make-up end time"
                              className="w-full px-2 py-1.5 border border-slate-200 rounded-lg bg-white text-xs font-mono"
                            />
                          </div>
                          <input
                            type="text"
                            value={choice.note}
                            onChange={(e) => updateDisplacement(ov.dpr_task_id, { note: e.target.value })}
                            placeholder="Handover / make-up note (optional)"
                            className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white text-xs"
                          />
                        </div>
                      )}

                      {choice.resolution === "ASSIGN_TEACHER" && (
                        <div className="space-y-1.5">
                          <select
                            value={choice.replacement_faculty_id ? String(choice.replacement_faculty_id) : ""}
                            onChange={(e) =>
                              updateDisplacement(ov.dpr_task_id, {
                                replacement_faculty_id: e.target.value ? Number(e.target.value) : null,
                              })
                            }
                            className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white text-xs"
                          >
                            <option value="">Select Teacher C...</option>
                            {teachers
                              .filter((t) => t.id !== ov.displaced_faculty_id && t.availability !== "ON_LEAVE")
                              .map((t) => (
                                <option key={t.id} value={String(t.id)}>
                                  {t.faculty_code} · {t.name} ({t.availability})
                                </option>
                              ))}
                          </select>
                          <input
                            type="text"
                            value={choice.note}
                            onChange={(e) => updateDisplacement(ov.dpr_task_id, { note: e.target.value })}
                            placeholder="Handover note for Teacher C (optional)"
                            className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white text-xs"
                          />
                        </div>
                      )}

                      {choice.resolution === "MOVE_TO_SLOT" && (
                        <div className="space-y-1.5">
                          <input
                            type="number"
                            min={1}
                            value={choice.target_dpr_task_id ? String(choice.target_dpr_task_id) : ""}
                            onChange={(e) =>
                              updateDisplacement(ov.dpr_task_id, {
                                target_dpr_task_id: e.target.value ? Number(e.target.value) : null,
                              })
                            }
                            placeholder="Target Task ID (optional)"
                            aria-label="Target DPR task ID"
                            className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white text-xs font-mono"
                          />
                          <input
                            type="text"
                            value={choice.note}
                            onChange={(e) => updateDisplacement(ov.dpr_task_id, { note: e.target.value })}
                            placeholder="Target room/batch & note..."
                            className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white text-xs"
                          />
                        </div>
                      )}

                      {choice.resolution !== "ASSIGN_TEACHER" &&
                        choice.resolution !== "ADJUST_FORWARD" &&
                        choice.resolution !== "MOVE_TO_SLOT" && (
                          <input
                            type="text"
                            value={choice.note}
                            onChange={(e) => updateDisplacement(ov.dpr_task_id, { note: e.target.value })}
                            placeholder={
                              choice.resolution === "CANCEL_REMAINDER"
                                ? "Required cancellation reason..."
                                : "Handover note (optional)"
                            }
                            className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white text-xs"
                          />
                        )}
                    </div>
                  </div>
                );
              })}
            </div>
          )}

          {/* Step 4: Instant Time Calculation Preview */}
          {(previewBusy || preview) && (
            <div className="rounded-xl border border-slate-200 bg-white p-3.5 space-y-2.5">
              <div className="flex items-center justify-between">
                <div className="font-bold text-[#010440] flex items-center gap-1.5">
                  <ArrowLeftRight className="w-3.5 h-3.5 text-[#3B4FBF]" />
                  <span>4. Instant Duty Time Impact</span>
                </div>
                {previewBusy && <RefreshCw className="w-3.5 h-3.5 animate-spin text-[#3B4FBF]" />}
              </div>

              {preview?.warnings.map((w, i) => (
                <div key={i} className="p-2 rounded-lg border border-amber-300 bg-amber-50 text-[11px] text-amber-900">
                  {w}
                </div>
              ))}
              {preview?.planned_extensions && preview.planned_extensions.length > 0 && (
                <div className="p-2 rounded-lg border border-emerald-300 bg-emerald-50 text-[11px] text-emerald-900 space-y-0.5">
                  <div className="font-bold">Forward Make-up Slot(s) to Create:</div>
                  {preview.planned_extensions.map((ext, i) => (
                    <div key={i}>
                      {ext.faculty_code}: {ext.start_time}–{ext.end_time} ({ext.duration_minutes}m)
                      {ext.room_no ? ` · ${ext.room_no}` : ""}
                      {ext.batch_display ? ` · ${ext.batch_display}` : ""}
                    </div>
                  ))}
                </div>
              )}
              {preview?.blocking_errors.map((e, i) => (
                <div key={i} className="p-2 rounded-lg border border-rose-300 bg-rose-50 text-[11px] font-semibold text-rose-800">
                  {e}
                </div>
              ))}

              {preview && preview.teacher_impacts.length > 0 && (
                <div className="overflow-x-auto border border-slate-200 rounded-lg">
                  <table className="w-full text-[11px]">
                    <thead className="bg-[#F6F8FA] text-slate-600 font-semibold border-b border-slate-200">
                      <tr>
                        <th className="text-left px-2.5 py-1.5">Teacher</th>
                        <th className="text-right px-2.5 py-1.5">Before</th>
                        <th className="text-right px-2.5 py-1.5">After</th>
                        <th className="text-right px-2.5 py-1.5">Change</th>
                        <th className="text-left px-2.5 py-1.5">Updated Duties</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                      {preview.teacher_impacts.map((imp) => (
                        <tr key={imp.faculty_id}>
                          <td className="px-2.5 py-2 font-semibold text-[#010440] whitespace-nowrap">
                            {imp.faculty_code}
                            <div className="text-[10px] font-normal text-slate-500">
                              {imp.role_in_shift.replace(/_/g, " ")}
                            </div>
                          </td>
                          <td className="px-2.5 py-2 text-right font-mono tabular-nums">
                            {imp.before_scheduled_minutes}m
                          </td>
                          <td className="px-2.5 py-2 text-right font-mono font-bold text-[#010440] tabular-nums">
                            {imp.after_scheduled_minutes}m
                          </td>
                          <td
                            className={`px-2.5 py-2 text-right font-mono font-bold tabular-nums ${
                              imp.delta_minutes > 0
                                ? "text-emerald-700"
                                : imp.delta_minutes < 0
                                  ? "text-rose-700"
                                  : "text-slate-500"
                            }`}
                          >
                            {imp.delta_minutes > 0 ? `+${imp.delta_minutes}m` : `${imp.delta_minutes}m`}
                          </td>
                          <td className="px-2.5 py-2 text-[10px] text-slate-600">
                            {imp.after_segments.length === 0
                              ? "Released / Leave"
                              : imp.after_segments
                                  .map((r) => `${r.window} ${r.wing}${r.room_no ? ` ${r.room_no}` : ""} (${r.minutes}m)`)
                                  .join(" · ")}
                            {imp.has_cross_wing_hop && (
                              <span className="ml-1 px-1 py-0.5 rounded bg-amber-100 text-amber-900 font-bold">
                                Cross-wing
                              </span>
                            )}
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
              <div className="text-[10px] text-slate-500">
                Every impacted teacher automatically gets their exact segment minutes in Teacher DPR/EOD, Floor Credit, Clash Shield, and Duty Hours. Each teacher can submit their own topic/remarks without overwriting the other.
              </div>
            </div>
          )}

          {errMsg && (
            <div role="alert" className="p-2.5 rounded-lg bg-rose-50 border border-rose-200 text-xs font-semibold text-rose-800">
              {errMsg}
            </div>
          )}

          <div className="flex items-center justify-end gap-2 pt-2 border-t border-slate-200">
            <button
              type="button"
              onClick={onClose}
              className="px-3.5 py-2 rounded-lg border border-slate-200 text-xs font-semibold text-slate-700 hover:bg-[#F6F8FA]"
            >
              Cancel
            </button>
            <button
              type="button"
              disabled={saving || previewBusy || !preview?.ready_to_execute}
              onClick={() => void handleConfirm()}
              className="inline-flex items-center gap-1.5 px-4 py-2 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold disabled:opacity-50 btn-tactile"
            >
              <CheckCircle2 className="w-3.5 h-3.5" />
              {saving ? "Applying Shift..." : "Confirm Shift & Recalculate"}
            </button>
          </div>
        </div>
      )}
    </SideDrawer>
  );
}
