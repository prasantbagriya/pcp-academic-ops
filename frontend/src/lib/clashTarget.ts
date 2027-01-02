import { apiRequest } from "@/lib/api";
import type { DprTaskItem, OcsSlotItem } from "@/lib/types";

export interface ConflictTargetRef {
  ocs_slot_id?: number | null;
  conflicting_task_id?: number | null;
  with_task_id?: number | null;
  with_kind?: string | null;
  campus_code?: string | null;
}

export type ResolvedConflictTarget =
  | { kind: "ocs"; slot: OcsSlotItem; scheduleDate: string }
  | { kind: "dpr"; task: DprTaskItem; scheduleDate: string };

export function canAdjustConflictRef(
  ref: ConflictTargetRef,
  canUseOcs: boolean,
  canManageDpr: boolean
): boolean {
  if (!canUseOcs && !canManageDpr) return false;
  if (ref.campus_code === "OTHER_WING") return false;

  const hasOcsId = Boolean(ref.ocs_slot_id && ref.ocs_slot_id > 0);
  const isOcsWithId = ref.with_kind === "ocs" && Boolean(ref.with_task_id && ref.with_task_id > 0);
  if (hasOcsId || isOcsWithId) {
    return canUseOcs;
  }

  const hasTaskId =
    Boolean(ref.conflicting_task_id && ref.conflicting_task_id > 0) ||
    Boolean(ref.with_task_id && ref.with_task_id > 0);
  return hasTaskId;
}

export async function fetchConflictSlotTarget(
  ref: ConflictTargetRef
): Promise<ResolvedConflictTarget> {
  if (ref.campus_code === "OTHER_WING") {
    throw new Error("This conflicting slot belongs to another wing and cannot be opened.");
  }

  if (ref.ocs_slot_id && ref.ocs_slot_id > 0) {
    const res = await apiRequest<{ success: boolean; data: OcsSlotItem }>(
      `/ocs/slots/${ref.ocs_slot_id}`
    );
    return { kind: "ocs", slot: res.data, scheduleDate: res.data.schedule_date };
  }

  if (ref.with_kind === "ocs" && ref.with_task_id && ref.with_task_id > 0) {
    const res = await apiRequest<{ success: boolean; data: OcsSlotItem }>(
      `/ocs/slots/${ref.with_task_id}`
    );
    return { kind: "ocs", slot: res.data, scheduleDate: res.data.schedule_date };
  }

  const taskId = ref.conflicting_task_id ?? ref.with_task_id;
  if (!taskId || taskId <= 0) {
    throw new Error("No conflicting slot identifier is available for this entry.");
  }

  const res = await apiRequest<{
    success: boolean;
    data: {
      kind: "ocs" | "dpr";
      schedule_date: string;
      ocs_slot: OcsSlotItem | null;
      task: DprTaskItem;
    };
  }>(`/dpr-tasks/${taskId}`);

  if (res.data.ocs_slot) {
    return {
      kind: "ocs",
      slot: res.data.ocs_slot,
      scheduleDate: res.data.ocs_slot.schedule_date || res.data.schedule_date,
    };
  }
  return {
    kind: "dpr",
    task: res.data.task,
    scheduleDate: res.data.schedule_date,
  };
}
