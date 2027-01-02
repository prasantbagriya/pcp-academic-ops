"use client";

import { AlertTriangle, Loader2, Pencil, RefreshCw, X } from "lucide-react";
import { canAdjustConflictRef, type ConflictTargetRef } from "@/lib/clashTarget";
import type { ClashDetails } from "@/lib/types";

export interface SubstituteConflictCardProps {
  message: string;
  clash: ClashDetails | null;
  canUseOcs: boolean;
  canManageDpr: boolean;
  loadingConflictKey?: string | null;
  retrying?: boolean;
  onAdjustConflict: (ref: ConflictTargetRef, key: string) => void;
  onRetryAssign: () => void;
  onDismiss: () => void;
  keyPrefix?: string;
}

export function SubstituteConflictCard({
  message,
  clash,
  canUseOcs,
  canManageDpr,
  loadingConflictKey = null,
  retrying = false,
  onAdjustConflict,
  onRetryAssign,
  onDismiss,
  keyPrefix = "subc",
}: SubstituteConflictCardProps) {
  const rows: Array<{ key: string; text: string; ref: ConflictTargetRef }> = [];

  (clash?.faculty_clashes || []).forEach((c, idx) => {
    const timeText =
      c.time || (c.start_time && c.end_time ? `${c.start_time}–${c.end_time}` : "");
    const where =
      c.cross_campus && c.campus_code === "OTHER_WING"
        ? "Busy in another wing"
        : [
            c.campus_code,
            c.room_no ? `Room ${c.room_no}` : null,
            c.batch_display || null,
          ]
            .filter(Boolean)
            .join(" · ");
    rows.push({
      key: `${keyPrefix}-fc-${idx}`,
      text: `${where || c.task_type} (${c.task_type}${timeText ? `, ${timeText}` : ""}, ${c.overlap_minutes}m overlap)`,
      ref: {
        ocs_slot_id: c.ocs_slot_id,
        conflicting_task_id: c.conflicting_task_id,
        with_task_id: c.with_task_id,
        with_kind: c.with_kind,
        campus_code: c.campus_code,
      },
    });
  });

  (clash?.room_clashes || []).forEach((c, idx) => {
    const timeText =
      c.time || (c.start_time && c.end_time ? `${c.start_time}–${c.end_time}` : "");
    rows.push({
      key: `${keyPrefix}-rc-${idx}`,
      text: `Room clash (${c.room_no || "Room"}, ${c.overlap_minutes}m) with ${c.faculty_code || c.with_faculty || "another slot"}${timeText ? ` (${timeText})` : ""}`,
      ref: {
        ocs_slot_id: c.ocs_slot_id,
        conflicting_task_id: c.conflicting_task_id,
        with_task_id: c.with_task_id,
        with_kind: c.with_kind,
        campus_code: c.campus_code,
      },
    });
  });

  (clash?.batch_clashes || []).forEach((c, idx) => {
    const timeText =
      c.time || (c.start_time && c.end_time ? `${c.start_time}–${c.end_time}` : "");
    rows.push({
      key: `${keyPrefix}-bc-${idx}`,
      text: `Batch clash (${c.batch_display || "Batch"}, ${c.overlap_minutes}m) with ${c.faculty_code || c.with_faculty || "another slot"}${timeText ? ` (${timeText})` : ""}`,
      ref: {
        ocs_slot_id: c.ocs_slot_id,
        conflicting_task_id: c.conflicting_task_id,
        with_task_id: c.with_task_id,
        with_kind: c.with_kind,
        campus_code: c.campus_code,
      },
    });
  });

  return (
    <div
      role="alert"
      className="w-full p-3 rounded-lg bg-rose-50 border border-rose-300 text-xs text-rose-950 space-y-2"
    >
      <div className="flex items-start justify-between gap-2">
        <div className="flex items-start gap-2 font-semibold text-rose-900">
          <AlertTriangle className="w-4 h-4 text-rose-700 shrink-0 mt-0.5" />
          <div>
            <div>Blocked: double-booking is not allowed</div>
            <div className="text-[11px] font-medium text-rose-800 mt-0.5">
              {message}
            </div>
          </div>
        </div>
        <button
          type="button"
          onClick={onDismiss}
          className="p-1 rounded hover:bg-rose-100 text-rose-700"
          aria-label="Dismiss clash details"
        >
          <X className="w-3.5 h-3.5" />
        </button>
      </div>

      {rows.length > 0 && (
        <div className="pl-6 space-y-1.5 text-[11px] font-medium text-rose-900">
          {rows.map((r) => {
            const adjustable = canAdjustConflictRef(r.ref, canUseOcs, canManageDpr);
            return (
              <div
                key={r.key}
                className="flex flex-wrap items-center justify-between gap-2 px-2.5 py-1.5 rounded-md bg-white/90 border border-rose-200"
              >
                <span>• {r.text}</span>
                {adjustable && (
                  <button
                    type="button"
                    disabled={loadingConflictKey !== null}
                    onClick={() => onAdjustConflict(r.ref, r.key)}
                    className="inline-flex items-center gap-1 px-2 py-0.5 rounded-md border border-rose-300 bg-white hover:bg-rose-700 hover:text-white text-rose-800 text-[10px] font-bold whitespace-nowrap transition-colors disabled:opacity-50"
                    title="Open this conflicting slot in the edit form and adjust step-by-step"
                  >
                    {loadingConflictKey === r.key ? (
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
        </div>
      )}

      <div className="pl-6 flex flex-wrap items-center gap-2 pt-0.5">
        <button
          type="button"
          disabled={retrying}
          onClick={onRetryAssign}
          className="inline-flex items-center gap-1 px-2.5 py-1 rounded-md border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-[11px] font-semibold disabled:opacity-50"
        >
          {retrying ? (
            <Loader2 className="w-3 h-3 animate-spin" />
          ) : (
            <RefreshCw className="w-3 h-3" />
          )}
          Retry Assign Sub
        </button>
        <button
          type="button"
          onClick={onDismiss}
          className="px-2.5 py-1 rounded-md border border-rose-200 bg-white hover:bg-rose-100 text-rose-900 text-[11px] font-semibold"
        >
          Choose Another Teacher
        </button>
        <span className="text-[10px] text-rose-800">
          Adjust the conflicting slot(s) step-by-step using the form, then click Retry Assign Sub.
        </span>
      </div>
    </div>
  );
}
