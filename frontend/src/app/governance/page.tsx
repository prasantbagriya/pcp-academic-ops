"use client";

import dynamic from "next/dynamic";
import Link from "next/link";
import React, { useCallback, useEffect, useMemo, useState } from "react";
import {
  AlertTriangle,
  BookOpen,
  CalendarOff,
  CheckCircle2,
  ClipboardCheck,
  Lock,
  Plus,
  Scale,
  Search,
  ShieldAlert,
  UserCheck,
  X,
  XCircle,
} from "lucide-react";
import { AppShell } from "@/components/AppShell";
const DspPlanDrawer = dynamic(
  () => import("@/components/DspPlanDrawer").then((m) => m.DspPlanDrawer),
  { ssr: false }
);
const SlotFormDrawer = dynamic(
  () => import("@/components/SlotFormDrawer").then((m) => m.SlotFormDrawer),
  { ssr: false }
);
import { InfoHint } from "@/components/InfoHint";
import { LoadingState } from "@/components/LoadingState";
import {
  PromptConfirmDialog,
  type PromptConfirmDialogConfig,
} from "@/components/PromptConfirmDialog";
import { SideDrawer } from "@/components/SideDrawer";
import { StaffPenaltyPanel } from "@/components/StaffPenaltyPanel";
import { SubstituteConflictCard } from "@/components/SubstituteConflictCard";
import { TeacherLeaveFormDrawer } from "@/components/TeacherLeaveFormDrawer";
import {
  SessionHistoryStrip,
  TopicProgressList,
  type TopicProgressLectureInput,
} from "@/components/TopicProgressList";
import { ApiError, apiRequest, downloadClNoticePdf } from "@/lib/api";
import { fetchConflictSlotTarget, type ConflictTargetRef } from "@/lib/clashTarget";
import { getTodayIstYmd } from "@/lib/dateIst";
import { useAuthGuard, userHasPermission } from "@/lib/useAuthGuard";
import type {
  BootstrapData,
  ClashDetails,
  DprTaskItem,
  LeaveScopeType,
  OcsSlotItem,
  PenaltyEntryItem,
  StaffCoverageOverrideItem,
  UncoveredStaffLeaveItem,
  UncoveredTeacherSlotItem,
} from "@/lib/types";

interface DspPlanLectureDetail extends TopicProgressLectureInput {
  planned_sessions?: number;
  planned_minutes?: number;
  actual_sessions_count?: number;
  actual_minutes_spent?: number;
  delay_days?: number;
  planned_start_date?: string | null;
  planned_end_date?: string | null;
  actual_start_date?: string | null;
  actual_end_date?: string | null;
  remaining_subtopic?: string | null;
}

interface DspPlanItem {
  id: number;
  campus_id: number;
  campus_code?: string;
  batch_display: string;
  class_label?: string | null;
  is_master_plan?: boolean;
  master_plan_id?: number | null;
  master_plan_title?: string | null;
  linked_batches_count?: number;
  distinct_teachers_count?: number;
  teachers_taught?: Array<{
    id: number;
    faculty_code: string;
    name: string;
    sessions_count: number;
  }>;
  subject: string;
  title: string;
  owner_faculty_id?: number | null;
  owner_faculty_code?: string | null;
  owner_faculty_name?: string | null;
  default_minutes_per_lecture?: number;
  start_date: string;
  target_end_date?: string | null;
  forecast_end_date?: string | null;
  total_lectures: number;
  completed_lectures?: number;
  running_lectures?: number;
  all_lectures_completed?: boolean;
  overall_completion_pct?: number;
  planned_minutes?: number;
  actual_minutes?: number;
  flagged_lectures?: number;
  status: string;
  uploaded_by_name?: string | null;
  submitted_by_faculty_code?: string | null;
  submitted_by_faculty_name?: string | null;
  approved_by_name?: string | null;
  lectures?: DspPlanLectureDetail[];
}

interface SubjectComparisonRow {
  plan_id: number;
  campus_id: number;
  campus_code?: string;
  class_label?: string | null;
  batch_display: string;
  subject: string;
  title: string;
  master_plan_id?: number | null;
  owner_faculty_id?: number | null;
  owner_faculty_code?: string | null;
  owner_faculty_name?: string | null;
  teachers_taught: Array<{
    id: number;
    faculty_code: string;
    name: string;
    sessions_count: number;
  }>;
  total_lectures: number;
  completed_lectures: number;
  running_lectures: number;
  overall_completion_pct: number;
  planned_minutes: number;
  actual_minutes: number;
  due_lectures: number;
  lag_lectures: number;
  start_date: string;
  target_end_date?: string | null;
  forecast_end_date?: string | null;
  status: string;
}

interface SubjectComparisonGroup {
  group_key: string;
  master_plan_id: number | null;
  is_linked_to_master: boolean;
  campus_id: number;
  campus_code?: string;
  subject: string;
  class_label: string;
  title: string;
  total_lectures: number;
  assigned_batches_count: number;
  distinct_teachers_count: number;
  avg_completion_pct: number;
  best_completion_pct: number;
  lowest_completion_pct: number;
  spread_pct: number;
  batches: SubjectComparisonRow[];
}

interface DspAdherenceItem {
  id: number;
  campus_code?: string;
  batch_display: string;
  subject: string;
  title: string;
  total_lectures: number;
  expected_lecture_no: number;
  completed_lecture_no: number;
  completed_lectures_count?: number;
  running_lectures_count?: number;
  overall_completion_pct?: number;
  leave_shifted_days: number;
  lag_lectures: number;
  status: string;
}

interface MonthlyLedgerItem {
  id: number;
  faculty_id: number;
  faculty_code?: string;
  faculty_name?: string;
  campus_code?: string;
  billing_month: string;
  opening_carry_forward_points: number;
  month_fault_points: number;
  gross_points: number;
  points_per_half_cl: number;
  half_cl_units: number;
  cl_deducted: number;
  closing_carry_forward_points: number;
  notice_sent_at?: string | null;
}

interface LeaveItem {
  id: number;
  leave_date: string;
  leave_type: string;
  leave_scope?: LeaveScopeType | string;
  scope_label?: string;
  start_time?: string | null;
  end_time?: string | null;
  role_snapshot?: string | null;
  status: string;
  source: string;
  reason?: string | null;
  decision_note?: string | null;
  faculty_id?: number | null;
  faculty_code?: string | null;
  faculty_name?: string | null;
  user_id?: number | null;
  user_name?: string | null;
  user_role?: string | null;
  campus_code?: string | null;
  building_id?: number | null;
  building_code?: string | null;
  assigned_floor?: string | null;
  replacement_user_id?: number | null;
  replacement_user_name?: string | null;
  approved_by_name?: string | null;
  requested_by_name?: string | null;
  affected_slots_count?: number;
  uncovered_slots_count?: number;
}

interface StaffUserOption {
  id: number;
  name: string;
  role: string;
  role_label: string;
  campus_id?: number | null;
  campus_code?: string | null;
  building_id?: number | null;
  building_code?: string | null;
  assigned_floor?: string;
}

interface UncoveredFloorItem {
  leave_id: number;
  leave_date: string;
  floor_user_id: number;
  floor_user_name: string;
  campus_code?: string | null;
  building_id?: number | null;
  building_code?: string | null;
  assigned_floor: string;
}

interface FloorCoverageOverrideItem {
  id: number;
  coverage_date: string;
  campus_code?: string | null;
  building_code?: string | null;
  floor_label: string;
  original_floor_user_name?: string | null;
  replacement_floor_user_name?: string | null;
  assigned_by_name?: string | null;
  reason?: string | null;
}

interface FloorInchargeOption {
  id: number;
  name: string;
  campus_id?: number | null;
  campus_code?: string | null;
  building_id?: number | null;
  building_code?: string | null;
  assigned_floor: string;
}

interface ComplianceLogItem {
  id: number;
  campus_code?: string;
  schedule_date: string;
  cutoff_time: string;
  event_type: string;
  submission_status?: string | null;
  variance_minutes?: number | null;
  submitted_at_ist?: string | null;
  actor_name?: string | null;
  details?: string | null;
  occurred_at: string;
}

type GovTab = "dsp" | "penalties" | "staff_penalties" | "leaves" | "compliance";
type DspView = "batches" | "masters" | "comparison";
type DspStatusFilter = "ALL" | "ALERT" | "RUNNING" | "COMPLETED" | "PENDING";
type PenaltyStatusFilter = "ALL" | "PENDING_APPROVAL" | "ACTIVE" | "OTHER";
type ComplianceFilter = "ALL" | "MISSED_CUTOFF" | "LATE" | "ON_TIME";

export default function GovernancePage() {
  const { user, loading } = useAuthGuard({
    permissions: [
      "ocs_scheduler",
      "building_incharge",
      "resolutions_approval",
      "reports_all_faculty",
      "user_access_management",
    ],
  });

  const canManagePenalties = Boolean(user?.is_super_admin || user?.role === "ADMIN_HEAD");
  const canManageStaffPenalties = Boolean(
    user?.is_super_admin || user?.role === "ADMIN_HEAD" || user?.role === "ACADEMIC_HEAD"
  );
  const canAccessDsp = user
    ? userHasPermission(user, "ocs_scheduler", "faculty_dpr", "reports_all_faculty", "user_access_management")
    : false;
  const canAccessCompliance = user
    ? userHasPermission(user, "ocs_scheduler", "reports_all_faculty", "audit_alerts", "user_access_management")
    : false;
  const canCreateDsp = user ? userHasPermission(user, "ocs_scheduler", "user_access_management") : false;
  const canAccessLeaves = user
    ? userHasPermission(user, "ocs_scheduler", "building_incharge", "user_access_management", "reports_all_faculty")
    : false;
  const canUseOcsScheduler = user ? userHasPermission(user, "ocs_scheduler") : false;
  const canManageDpr = user ? userHasPermission(user, "faculty_dpr") : false;

  const [tab, setTab] = useState<GovTab>("dsp");
  const [dspView, setDspView] = useState<DspView>("batches");
  const [dspSearch, setDspSearch] = useState("");
  const [dspStatusFilter, setDspStatusFilter] = useState<DspStatusFilter>("ALL");
  const [masterSearch, setMasterSearch] = useState("");
  const [showResolvedReqs, setShowResolvedReqs] = useState(false);
  const [penaltySearch, setPenaltySearch] = useState("");
  const [penaltyStatusFilter, setPenaltyStatusFilter] = useState<PenaltyStatusFilter>("ALL");
  const [complianceSearch, setComplianceSearch] = useState("");
  const [complianceFilter, setComplianceFilter] = useState<ComplianceFilter>("ALL");
  const [meta, setMeta] = useState<BootstrapData | null>(null);
  const [busy, setBusy] = useState(false);
  const [banner, setBanner] = useState<{ type: "ok" | "err"; text: string } | null>(null);
  const [promptDialog, setPromptDialog] = useState<PromptConfirmDialogConfig | null>(null);

  const todayIst = getTodayIstYmd();
  const [billingMonth, setBillingMonth] = useState(todayIst.slice(0, 7));
  const [leaveDate, setLeaveDate] = useState(todayIst);

  // DSP state
  const [masterPlans, setMasterPlans] = useState<DspPlanItem[]>([]);
  const [dspPlans, setDspPlans] = useState<DspPlanItem[]>([]);
  const [dspAdherence, setDspAdherence] = useState<DspAdherenceItem[]>([]);
  const [subjectComparisonGroups, setSubjectComparisonGroups] = useState<SubjectComparisonGroup[]>([]);
  const [subjectOptions, setSubjectOptions] = useState<string[]>([]);
  const [classLabelOptions, setClassLabelOptions] = useState<string[]>([]);
  const [compSubjectFilter, setCompSubjectFilter] = useState("ALL");
  const [compClassFilter, setCompClassFilter] = useState("ALL");
  const [dspCampusId, setDspCampusId] = useState<number>(0);
  const [dspDrawerOpen, setDspDrawerOpen] = useState(false);
  const [dspDrawerInitialMode, setDspDrawerInitialMode] = useState<"MASTER" | "BATCH">("MASTER");
  const [assignMasterPlan, setAssignMasterPlan] = useState<DspPlanItem | null>(null);
  const [assignRows, setAssignRows] = useState<Array<{ batch_display: string; owner_faculty_id: string; start_date: string }>>([
    { batch_display: "", owner_faculty_id: "", start_date: todayIst },
  ]);
  const [assignBusy, setAssignBusy] = useState(false);
  const [addLecturePlan, setAddLecturePlan] = useState<DspPlanItem | null>(null);
  const [addLecWeek, setAddLecWeek] = useState("1");
  const [addLecTopic, setAddLecTopic] = useState("");
  const [addLecSubtopic, setAddLecSubtopic] = useState("");
  const [addLecSessions, setAddLecSessions] = useState("1");
  const [addLecAutoSync, setAddLecAutoSync] = useState(true);
  const [addLecBusy, setAddLecBusy] = useState(false);
  const [inspectPlanId, setInspectPlanId] = useState<number | null>(null);
  const [topicFilter, setTopicFilter] = useState<"ALL" | "PENDING" | "RUNNING" | "DONE">("ALL");
  const [dspChangeReqs, setDspChangeReqs] = useState<
    Array<{
      id: number;
      campus_code?: string;
      batch_display?: string;
      subject?: string;
      lecture_label?: string | null;
      faculty_code?: string;
      faculty_name?: string;
      request_type: string;
      requested_extra_sessions: number;
      reason: string;
      status: string;
      created_at?: string;
    }>
  >([]);

  // Penalties state
  const [penaltyEntries, setPenaltyEntries] = useState<PenaltyEntryItem[]>([]);
  const [monthlyLedgers, setMonthlyLedgers] = useState<MonthlyLedgerItem[]>([]);
  const [clDeductionEnabled, setClDeductionEnabled] = useState(true);
  const [dispatchNotices, setDispatchNotices] = useState(false);

  // Leaves & Coverage state
  const [leaves, setLeaves] = useState<LeaveItem[]>([]);
  const [uncovered, setUncovered] = useState<UncoveredFloorItem[]>([]);
  const [overrides, setOverrides] = useState<FloorCoverageOverrideItem[]>([]);
  const [uncoveredStaffLeaves, setUncoveredStaffLeaves] = useState<UncoveredStaffLeaveItem[]>([]);
  const [uncoveredTeacherSlots, setUncoveredTeacherSlots] = useState<UncoveredTeacherSlotItem[]>([]);
  const [coveredTeacherSlots, setCoveredTeacherSlots] = useState<UncoveredTeacherSlotItem[]>([]);
  const [slotSubBusyId, setSlotSubBusyId] = useState<number | null>(null);
  const [slotSubConflict, setSlotSubConflict] = useState<{
    slotId: number;
    substituteId: number;
    message: string;
    clash: ClashDetails | null;
  } | null>(null);
  const [slotDrawerOpen, setSlotDrawerOpen] = useState(false);
  const [editingSlotForDrawer, setEditingSlotForDrawer] = useState<OcsSlotItem | null>(null);
  const [editingDprTaskForDrawer, setEditingDprTaskForDrawer] = useState<DprTaskItem | null>(null);
  const [editingDateOverride, setEditingDateOverride] = useState<string | null>(null);
  const [loadingClashKey, setLoadingClashKey] = useState<string | null>(null);
  const [staffOverrides, setStaffOverrides] = useState<StaffCoverageOverrideItem[]>([]);
  const [staffUsers, setStaffUsers] = useState<StaffUserOption[]>([]);
  const [staffReplMap, setStaffReplMap] = useState<Record<number, number>>({});
  const [slotSubMap, setSlotSubMap] = useState<Record<number, number>>({});
  const [applyTeacherLeaveOpen, setApplyTeacherLeaveOpen] = useState(false);

  // Compliance
  const [complianceLogs, setComplianceLogs] = useState<ComplianceLogItem[]>([]);

  useEffect(() => {
    if (typeof window === "undefined") return;
    const t = new URLSearchParams(window.location.search).get("tab");
    if (
      t === "dsp" ||
      t === "penalties" ||
      t === "staff_penalties" ||
      t === "leaves" ||
      t === "compliance"
    ) {
      Promise.resolve().then(() => setTab(t));
    }
  }, []);

  useEffect(() => {
    if (!user) return;
    apiRequest<{ success: boolean; data: BootstrapData }>("/meta/bootstrap")
      .then((res) => {
        setMeta(res.data);
        const firstCampus = user.wing_restricted_campus_id || res.data.campuses[0]?.id || 0;
        setDspCampusId((prev) => prev || firstCampus);
      })
      .catch(() => {});
  }, [user]);

  useEffect(() => {
    if (!user) return;
    const allowed: GovTab[] = [];
    if (canAccessDsp) allowed.push("dsp");
    if (canManagePenalties) allowed.push("penalties");
    if (canManageStaffPenalties) allowed.push("staff_penalties");
    if (canAccessLeaves) allowed.push("leaves");
    if (canAccessCompliance) allowed.push("compliance");
    if (allowed.length > 0 && !allowed.includes(tab)) {
      Promise.resolve().then(() => setTab(allowed[0]));
    }
  }, [user, tab, canAccessDsp, canManagePenalties, canManageStaffPenalties, canAccessLeaves, canAccessCompliance]);

  const loadActiveTab = useCallback(async () => {
    if (!user) return;
    setBusy(true);
    try {
      if (tab === "dsp" && canAccessDsp) {
        const [res, crRes] = await Promise.all([
          apiRequest<{
            success: boolean;
            data: {
              master_plans?: DspPlanItem[];
              plans: DspPlanItem[];
              adherence: DspAdherenceItem[];
              subject_comparison?: { groups: SubjectComparisonGroup[] };
              subject_options?: string[];
              class_label_options?: string[];
            };
          }>("/governance/dsp"),
          apiRequest<{
            success: boolean;
            data: Array<{
              id: number;
              campus_code?: string;
              batch_display?: string;
              subject?: string;
              lecture_label?: string | null;
              faculty_code?: string;
              faculty_name?: string;
              request_type: string;
              requested_extra_sessions: number;
              reason: string;
              status: string;
              created_at?: string;
            }>;
          }>("/governance/dsp-change-requests"),
        ]);
        setMasterPlans(res.data.master_plans || []);
        setDspPlans(res.data.plans || []);
        setDspAdherence(res.data.adherence || []);
        setSubjectComparisonGroups(res.data.subject_comparison?.groups || []);
        setSubjectOptions(res.data.subject_options || []);
        setClassLabelOptions(res.data.class_label_options || []);
        setDspChangeReqs(crRes.data || []);
      } else if (tab === "penalties" && canManagePenalties) {
        const res = await apiRequest<{
          success: boolean;
          data: {
            entries: PenaltyEntryItem[];
            monthly_ledgers: MonthlyLedgerItem[];
            cl_deduction_enabled?: boolean;
          };
        }>(`/governance/penalties?billing_month=${encodeURIComponent(billingMonth)}`);
        setPenaltyEntries(res.data.entries || []);
        setMonthlyLedgers(res.data.monthly_ledgers || []);
        setClDeductionEnabled(res.data.cl_deduction_enabled !== false);
      } else if (tab === "leaves" && canAccessLeaves) {
        const [lvRes, covRes] = await Promise.all([
          apiRequest<{
            success: boolean;
            data: {
              leaves: LeaveItem[];
              uncovered_floor_leaves: UncoveredFloorItem[];
              uncovered_staff_leaves?: UncoveredStaffLeaveItem[];
              uncovered_teacher_slots?: UncoveredTeacherSlotItem[];
              covered_teacher_slots?: UncoveredTeacherSlotItem[];
              staff_overrides?: StaffCoverageOverrideItem[];
              staff_users?: StaffUserOption[];
            };
          }>(`/governance/leaves?date=${encodeURIComponent(leaveDate)}`),
          apiRequest<{
            success: boolean;
            data: {
              overrides: FloorCoverageOverrideItem[];
              uncovered_floor_leaves: UncoveredFloorItem[];
              floor_incharges: FloorInchargeOption[];
            };
          }>(`/governance/floor-coverage?date=${encodeURIComponent(leaveDate)}`),
        ]);
        setLeaves(lvRes.data.leaves || []);
        setUncovered(covRes.data.uncovered_floor_leaves || lvRes.data.uncovered_floor_leaves || []);
        setOverrides(covRes.data.overrides || []);
        setUncoveredStaffLeaves(lvRes.data.uncovered_staff_leaves || []);
        setUncoveredTeacherSlots(lvRes.data.uncovered_teacher_slots || []);
        setCoveredTeacherSlots(lvRes.data.covered_teacher_slots || []);
        setStaffOverrides(lvRes.data.staff_overrides || []);
        setStaffUsers(lvRes.data.staff_users || []);
      } else if (tab === "compliance" && canAccessCompliance) {
        const res = await apiRequest<{ success: boolean; data: ComplianceLogItem[] }>(
          "/governance/scheduler-compliance"
        );
        setComplianceLogs(res.data || []);
      }
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to load governance data.",
      });
    } finally {
      setBusy(false);
    }
  }, [user, tab, canAccessDsp, canManagePenalties, canAccessLeaves, canAccessCompliance, billingMonth, leaveDate]);

  useEffect(() => {
    if (!user) return;
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) void loadActiveTab();
    });
    return () => {
      cancelled = true;
    };
  }, [user, loadActiveTab]);

  function openNewDspDrawer(mode: "MASTER" | "BATCH" = "MASTER") {
    if (dspCampusId <= 0 && meta?.campuses?.[0]?.id) {
      setDspCampusId(meta.campuses[0].id);
    }
    setDspDrawerInitialMode(mode);
    setDspDrawerOpen(true);
  }

  async function handleAssignMasterSubmit(e: React.FormEvent) {
    e.preventDefault();
    if (!assignMasterPlan || assignBusy) return;
    const valid = assignRows.filter((r) => r.batch_display.trim() !== "" && r.start_date);
    if (valid.length === 0) {
      setBanner({ type: "err", text: "Enter at least one Batch name and Start Date." });
      return;
    }
    setAssignBusy(true);
    setBanner(null);
    try {
      const res = await apiRequest<{ message?: string }>(
        `/governance/dsp/${assignMasterPlan.id}/assign-batch`,
        {
          method: "POST",
          body: JSON.stringify({
            assignments: valid.map((r) => {
              const matchedBatch = (meta?.batches || []).find(
                (b) =>
                  b.campus_id === assignMasterPlan.campus_id &&
                  b.name.trim().toLowerCase() === r.batch_display.trim().toLowerCase()
              );
              return {
                batch_id: matchedBatch?.id ?? null,
                batch_display: r.batch_display.trim(),
                owner_faculty_id: r.owner_faculty_id ? Number(r.owner_faculty_id) : null,
                start_date: r.start_date,
                class_label: assignMasterPlan.class_label || matchedBatch?.short_class_label || null,
              };
            }),
          }),
        }
      );
      setAssignMasterPlan(null);
      setAssignRows([{ batch_display: "", owner_faculty_id: "", start_date: todayIst }]);
      setBanner({ type: "ok", text: res.message || "Batches assigned from Master Lecture Plan." });
      await loadActiveTab();
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to assign batches.",
      });
    } finally {
      setAssignBusy(false);
    }
  }

  async function handleSyncMasterPlan(planId: number) {
    setBanner(null);
    try {
      const res = await apiRequest<{ message?: string }>(`/governance/dsp/${planId}/sync-linked`, {
        method: "POST",
      });
      setBanner({ type: "ok", text: res.message || "Master Plan synced to linked batches." });
      await loadActiveTab();
    } catch (err) {
      setBanner({ type: "err", text: err instanceof ApiError ? err.message : "Sync failed." });
    }
  }

  async function handleAppendLectureSubmit(e: React.FormEvent) {
    e.preventDefault();
    if (!addLecturePlan || addLecBusy || !addLecTopic.trim()) return;
    setAddLecBusy(true);
    setBanner(null);
    try {
      const res = await apiRequest<{ message?: string }>(
        `/governance/dsp/${addLecturePlan.id}/lectures`,
        {
          method: "POST",
          body: JSON.stringify({
            week_no: Math.max(1, Number(addLecWeek) || 1),
            topic_name: addLecTopic.trim(),
            subtopic: addLecSubtopic.trim() || null,
            planned_sessions: Math.max(1, Number(addLecSessions) || 1),
            topic_planned_days: Math.max(1, Number(addLecSessions) || 1),
            auto_sync_linked: addLecAutoSync,
          }),
        }
      );
      setAddLecturePlan(null);
      setAddLecTopic("");
      setAddLecSubtopic("");
      setAddLecSessions("1");
      setBanner({ type: "ok", text: res.message || "Lecture added." });
      await loadActiveTab();
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to add lecture.",
      });
    } finally {
      setAddLecBusy(false);
    }
  }

  function handleArchiveDsp(planId: number, label?: string) {
    setPromptDialog({
      mode: "confirm",
      title: "Archive Lecture Plan",
      message: label
        ? `Archive "${label}"? Historical progress and records are preserved safely.`
        : "Archive this lecture plan? Historical progress and records are preserved safely.",
      confirmLabel: "Archive Plan",
      tone: "danger",
      onConfirm: async () => {
        setBanner(null);
        try {
          const res = await apiRequest<{ message?: string }>(`/governance/dsp/${planId}/archive`, {
            method: "PUT",
          });
          setBanner({ type: "ok", text: res.message || "Plan archived." });
          await loadActiveTab();
        } catch (err) {
          setBanner({ type: "err", text: err instanceof ApiError ? err.message : "Archive failed." });
        }
      },
    });
  }

  async function handleRecomputeDsp(planId: number) {
    setBanner(null);
    try {
      const r = await apiRequest<{ message?: string }>(`/governance/dsp/${planId}/recompute`, {
        method: "POST",
      });
      setBanner({ type: "ok", text: r.message || "Timeline recomputed." });
      await loadActiveTab();
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof ApiError ? err.message : "Recompute failed.",
      });
    }
  }

  async function handleReviewChangeRequest(requestId: number, decision: "APPROVED" | "REJECTED") {
    setBanner(null);
    try {
      const res = await apiRequest<{ message?: string }>(
        `/governance/dsp-change-requests/${requestId}/review`,
        {
          method: "POST",
          body: JSON.stringify({ decision }),
        }
      );
      setBanner({
        type: "ok",
        text:
          res.message ||
          (decision === "APPROVED" ? "Request approved & timeline updated." : "Request rejected."),
      });
      await loadActiveTab();
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to review revision request.",
      });
    }
  }

  async function handleApproveDsp(planId: number) {
    try {
      const res = await apiRequest<{ message?: string }>(`/governance/dsp/${planId}/approve`, {
        method: "PUT",
        body: JSON.stringify({ approval_note: "Approved by Academic Head / Scheduler" }),
      });
      setBanner({ type: "ok", text: res.message || "DSP plan approved & activated." });
      await loadActiveTab();
    } catch (err) {
      setBanner({ type: "err", text: err instanceof ApiError ? err.message : "Approve failed." });
    }
  }

  function handleWaivePenalty(entryId: number) {
    setPromptDialog({
      mode: "prompt",
      title: "Waive Fault Entry",
      message: "Enter reason for waiving this fault entry (retained in audit trail).",
      inputLabel: "Waiver reason",
      inputPlaceholder: "Provide reason (minimum 3 characters)...",
      required: true,
      minLength: 3,
      confirmLabel: "Waive Fault",
      tone: "warning",
      onConfirm: async (reason) => {
        try {
          const res = await apiRequest<{ message?: string }>(`/governance/penalties/${entryId}/waive`, {
            method: "POST",
            body: JSON.stringify({ reason: reason.trim() }),
          });
          setBanner({ type: "ok", text: res.message || "Fault waived." });
          await loadActiveTab();
        } catch (err) {
          setBanner({ type: "err", text: err instanceof ApiError ? err.message : "Waive failed." });
        }
      },
    });
  }

  async function handleApprovePenalty(entryId: number, issueNotice = false) {
    setBanner(null);
    try {
      const res = await apiRequest<{ message?: string }>(`/governance/penalties/${entryId}/approve`, {
        method: "POST",
        body: JSON.stringify(issueNotice ? { issue_notice: true } : {}),
      });
      setBanner({
        type: "ok",
        text:
          res.message ||
          (issueNotice
            ? "Fault point approved & linked Official Notice sent."
            : "Fault point approved & linked to Teacher Ledger."),
      });
      await loadActiveTab();
    } catch (err) {
      setBanner({ type: "err", text: err instanceof ApiError ? err.message : "Approval failed." });
    }
  }

  async function handleGenerateNoticeForEntry(entryId: number) {
    setBanner(null);
    try {
      const res = await apiRequest<{ message?: string }>(
        `/governance/penalties/${entryId}/issue-notice`,
        {
          method: "POST",
          body: JSON.stringify({}),
        }
      );
      setBanner({
        type: "ok",
        text: res.message || "Official Notice generated & linked (zero duplicate points).",
      });
      await loadActiveTab();
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof ApiError ? err.message : "Notice generation failed.",
      });
    }
  }

  function handleRejectPenalty(entryId: number) {
    setPromptDialog({
      mode: "prompt",
      title: "Reject Pending Fault Point",
      message: "Enter reason for rejecting this pending fault point (kept in audit trail).",
      inputLabel: "Rejection reason",
      inputPlaceholder: "Provide reason (minimum 3 characters)...",
      required: true,
      minLength: 3,
      confirmLabel: "Reject Fault",
      tone: "danger",
      onConfirm: async (reason) => {
        setBanner(null);
        try {
          const res = await apiRequest<{ message?: string }>(`/governance/penalties/${entryId}/reject`, {
            method: "POST",
            body: JSON.stringify({ reason: reason.trim() }),
          });
          setBanner({ type: "ok", text: res.message || "Pending fault point rejected." });
          await loadActiveTab();
        } catch (err) {
          setBanner({ type: "err", text: err instanceof ApiError ? err.message : "Rejection failed." });
        }
      },
    });
  }

  async function handleGenerateMonthly() {
    setBanner(null);
    try {
      const res = await apiRequest<{ message?: string }>("/governance/penalties/monthly-generate", {
        method: "POST",
        body: JSON.stringify({
          billing_month: billingMonth,
          dispatch_notices: dispatchNotices,
        }),
      });
      setBanner({ type: "ok", text: res.message || "Monthly CL deduction ledger generated." });
      await loadActiveTab();
    } catch (err) {
      setBanner({ type: "err", text: err instanceof ApiError ? err.message : "Ledger generation failed." });
    }
  }

  async function submitLeaveStatus(
    leaveId: number,
    status: "APPROVED" | "REJECTED" | "CANCELLED",
    decisionNote: string | null
  ) {
    setBanner(null);
    try {
      const res = await apiRequest<{ message?: string }>(`/governance/leaves/${leaveId}/status`, {
        method: "PUT",
        body: JSON.stringify({ status, decision_note: decisionNote }),
      });
      setBanner({ type: "ok", text: res.message || `Leave marked ${status}.` });
      await loadActiveTab();
    } catch (err) {
      setBanner({ type: "err", text: err instanceof ApiError ? err.message : "Failed to update leave status." });
    }
  }

  async function handleLeaveStatus(leaveId: number, status: "APPROVED" | "REJECTED" | "CANCELLED") {
    if (status === "REJECTED") {
      setPromptDialog({
        mode: "prompt",
        title: "Reject Leave Request",
        message: "Optional note for rejecting this leave request.",
        inputLabel: "Decision note (optional)",
        inputPlaceholder: "Optional reason...",
        required: false,
        confirmLabel: "Reject Leave",
        tone: "danger",
        onConfirm: (note) => submitLeaveStatus(leaveId, status, note.trim() || null),
      });
      return;
    }
    if (status === "CANCELLED") {
      setPromptDialog({
        mode: "confirm",
        title: "Cancel Approved Leave",
        message: "Cancel this approved leave record for the selected date? Audit history is preserved.",
        confirmLabel: "Cancel Leave",
        tone: "warning",
        onConfirm: () => submitLeaveStatus(leaveId, status, null),
      });
      return;
    }
    await submitLeaveStatus(leaveId, status, null);
  }

  async function handleAssignSlotSubstitute(slot: UncoveredTeacherSlotItem, substituteIdOverride?: number | null) {
    const chosenId = substituteIdOverride !== undefined ? substituteIdOverride : (slotSubMap[slot.slot_id] ?? null);
    if (chosenId === 0) {
      setBanner({ type: "err", text: "Select a substitute teacher first." });
      return;
    }
    setBanner(null);
    setSlotSubBusyId(slot.slot_id);
    try {
      const res = await apiRequest<{ message?: string }>(`/ocs/slots/${slot.slot_id}/assign-substitute`, {
        method: "POST",
        body: JSON.stringify({ substitute_faculty_id: chosenId }),
      });
      setSlotSubConflict((prev) => (prev?.slotId === slot.slot_id ? null : prev));
      setBanner({ type: "ok", text: res.message || "Substitute assignment updated." });
      await loadActiveTab();
    } catch (err) {
      if (err instanceof ApiError && err.status === 409 && chosenId) {
        const clashData = (err.data as { data?: ClashDetails } | null)?.data ?? null;
        setSlotSubConflict({
          slotId: slot.slot_id,
          substituteId: chosenId,
          message: err.message,
          clash: clashData,
        });
        return;
      }
      setBanner({ type: "err", text: err instanceof ApiError ? err.message : "Failed to assign substitute." });
    } finally {
      setSlotSubBusyId(null);
    }
  }

  async function openConflictSlotForAdjust(ref: ConflictTargetRef, key: string) {
    if (loadingClashKey) return;
    setLoadingClashKey(key);
    setBanner(null);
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
      setBanner({
        type: "err",
        text: err instanceof Error ? err.message : "Could not load conflicting slot details.",
      });
    } finally {
      setLoadingClashKey(null);
    }
  }

  async function handleAssignStaffCoverage(item: UncoveredStaffLeaveItem) {
    const replacementId = staffReplMap[item.user_id];
    if (!replacementId || !item.campus_id) {
      setBanner({ type: "err", text: "Select a covering backup user first." });
      return;
    }
    setBanner(null);
    try {
      const res = await apiRequest<{ message?: string }>("/governance/staff-coverage", {
        method: "POST",
        body: JSON.stringify({
          coverage_date: item.leave_date,
          role_type: item.coverage_role_type,
          campus_id: item.campus_id,
          building_id: item.building_id || null,
          original_user_id: item.user_id,
          replacement_user_id: replacementId,
        }),
      });
      setBanner({ type: "ok", text: res.message || "Staff coverage assigned." });
      await loadActiveTab();
    } catch (err) {
      setBanner({ type: "err", text: err instanceof ApiError ? err.message : "Failed to assign staff coverage." });
    }
  }

  function handleDeactivateStaffCoverage(overrideId: number, label?: string) {
    setPromptDialog({
      mode: "confirm",
      title: "Revoke Cover Delegation",
      message: label
        ? `Revoke backup cover "${label}"?`
        : "Revoke this backup cover delegation?",
      confirmLabel: "Revoke Cover",
      tone: "warning",
      onConfirm: async () => {
        setBanner(null);
        try {
          const res = await apiRequest<{ message?: string }>(
            `/governance/staff-coverage/${overrideId}/deactivate`,
            { method: "POST" }
          );
          setBanner({ type: "ok", text: res.message || "Staff coverage deactivated." });
          await loadActiveTab();
        } catch (err) {
          setBanner({
            type: "err",
            text: err instanceof ApiError ? err.message : "Failed to deactivate coverage.",
          });
        }
      },
    });
  }

  const pendingDspPlans = useMemo(
    () => dspPlans.filter((p) => p.status === "PENDING_APPROVAL"),
    [dspPlans]
  );
  const pendingChangeReqs = useMemo(
    () => dspChangeReqs.filter((r) => r.status === "PENDING"),
    [dspChangeReqs]
  );
  const resolvedChangeReqs = useMemo(
    () => dspChangeReqs.filter((r) => r.status !== "PENDING"),
    [dspChangeReqs]
  );
  const dspAlertCount = useMemo(
    () =>
      dspAdherence.filter((row) => {
        const planMeta = dspPlans.find((p) => p.id === row.id);
        return (planMeta?.flagged_lectures ?? 0) > 0 || row.status === "BEHIND";
      }).length,
    [dspAdherence, dspPlans]
  );
  const filteredDspAdherence = useMemo(() => {
    const q = dspSearch.trim().toLowerCase();
    return dspAdherence.filter((row) => {
      const planMeta = dspPlans.find((p) => p.id === row.id);
      const flagged = planMeta?.flagged_lectures ?? 0;
      const pct = row.overall_completion_pct ?? planMeta?.overall_completion_pct ?? 0;
      const isAlert = flagged > 0 || row.status === "BEHIND";
      const isDone = pct >= 100 || row.status === "COMPLETED";
      const isRunning = !isDone && pct > 0;
      const isPending = !isDone && !isRunning && !isAlert;
      if (dspStatusFilter === "ALERT" && !isAlert) return false;
      if (dspStatusFilter === "RUNNING" && !isRunning) return false;
      if (dspStatusFilter === "COMPLETED" && !isDone) return false;
      if (dspStatusFilter === "PENDING" && !isPending) return false;
      if (!q) return true;
      return [
        row.campus_code,
        row.batch_display,
        row.subject,
        row.title,
        planMeta?.class_label,
        planMeta?.owner_faculty_code,
        planMeta?.owner_faculty_name,
        planMeta?.master_plan_title,
      ]
        .filter(Boolean)
        .join(" ")
        .toLowerCase()
        .includes(q);
    });
  }, [dspAdherence, dspPlans, dspSearch, dspStatusFilter]);

  const filteredMasterPlans = useMemo(() => {
    const q = masterSearch.trim().toLowerCase();
    if (!q) return masterPlans;
    return masterPlans.filter((mp) =>
      [mp.campus_code, mp.class_label, mp.subject, mp.title]
        .filter(Boolean)
        .join(" ")
        .toLowerCase()
        .includes(q)
    );
  }, [masterPlans, masterSearch]);

  const pendingPenalties = useMemo(
    () => penaltyEntries.filter((pe) => pe.status === "PENDING_APPROVAL"),
    [penaltyEntries]
  );
  const activePenaltyPoints = useMemo(
    () =>
      penaltyEntries
        .filter((pe) => pe.status === "ACTIVE")
        .reduce((sum, pe) => sum + (Number(pe.total_points) || 0), 0),
    [penaltyEntries]
  );
  const totalClDeducted = useMemo(
    () => monthlyLedgers.reduce((sum, l) => sum + (Number(l.cl_deducted) || 0), 0),
    [monthlyLedgers]
  );
  const filteredPenaltyEntries = useMemo(() => {
    const q = penaltySearch.trim().toLowerCase();
    return penaltyEntries.filter((pe) => {
      if (penaltyStatusFilter === "PENDING_APPROVAL" && pe.status !== "PENDING_APPROVAL") return false;
      if (penaltyStatusFilter === "ACTIVE" && pe.status !== "ACTIVE") return false;
      if (
        penaltyStatusFilter === "OTHER" &&
        (pe.status === "PENDING_APPROVAL" || pe.status === "ACTIVE")
      ) {
        return false;
      }
      if (!q) return true;
      return [
        pe.entry_date,
        pe.faculty_code,
        pe.faculty_name,
        pe.rule_name,
        pe.source,
        pe.reason,
        pe.notice_reference_no,
      ]
        .filter(Boolean)
        .join(" ")
        .toLowerCase()
        .includes(q);
    });
  }, [penaltyEntries, penaltySearch, penaltyStatusFilter]);

  const pendingLeaves = useMemo(
    () => leaves.filter((l) => l.status === "PENDING"),
    [leaves]
  );

  const complianceSummary = useMemo(() => {
    let onTime = 0;
    let late = 0;
    let missed = 0;
    for (const log of complianceLogs) {
      if (log.event_type === "MISSED_CUTOFF") {
        missed += 1;
      } else if (log.submission_status === "EARLY" || log.event_type === "PUBLISHED_ON_TIME") {
        onTime += 1;
      } else {
        late += 1;
      }
    }
    return { onTime, late, missed };
  }, [complianceLogs]);

  const filteredComplianceLogs = useMemo(() => {
    const q = complianceSearch.trim().toLowerCase();
    return complianceLogs.filter((log) => {
      const isMissed = log.event_type === "MISSED_CUTOFF";
      const isOnTime = !isMissed && (log.submission_status === "EARLY" || log.event_type === "PUBLISHED_ON_TIME");
      const isLate = !isMissed && !isOnTime;
      if (complianceFilter === "MISSED_CUTOFF" && !isMissed) return false;
      if (complianceFilter === "ON_TIME" && !isOnTime) return false;
      if (complianceFilter === "LATE" && !isLate) return false;
      if (!q) return true;
      return [log.campus_code, log.schedule_date, log.event_type, log.submission_status, log.details, log.actor_name]
        .filter(Boolean)
        .join(" ")
        .toLowerCase()
        .includes(q);
    });
  }, [complianceLogs, complianceSearch, complianceFilter]);

  if (loading || !user) {
    return <LoadingState label="Loading Governance & DSP Hub..." />;
  }

  const dspActionCount = pendingDspPlans.length + pendingChangeReqs.length;
  const leavesActionCount =
    pendingLeaves.length + uncoveredTeacherSlots.length + uncovered.length + uncoveredStaffLeaves.length;

  const tabs: Array<{ id: GovTab; label: string; icon: React.ReactNode; show: boolean; badge?: number; tone?: "amber" | "rose" }> = [
    {
      id: "dsp",
      label: "Lecture Plans",
      icon: <BookOpen className="w-3.5 h-3.5 shrink-0" />,
      show: canAccessDsp,
      badge: dspActionCount > 0 ? dspActionCount : undefined,
      tone: "amber",
    },
    {
      id: "penalties",
      label: "Fault Points & CL",
      icon: <Scale className="w-3.5 h-3.5 shrink-0" />,
      show: canManagePenalties,
      badge: pendingPenalties.length > 0 ? pendingPenalties.length : undefined,
      tone: "amber",
    },
    {
      id: "staff_penalties",
      label: "Staff Faults & CL",
      icon: <ShieldAlert className="w-3.5 h-3.5 shrink-0" />,
      show: canManageStaffPenalties,
    },
    {
      id: "leaves",
      label: "Leaves & Coverage",
      icon: <CalendarOff className="w-3.5 h-3.5 shrink-0" />,
      show: canAccessLeaves,
      badge: leavesActionCount > 0 ? leavesActionCount : undefined,
      tone: "rose",
    },
    {
      id: "compliance",
      label: "Compliance",
      icon: <ClipboardCheck className="w-3.5 h-3.5 shrink-0" />,
      show: canAccessCompliance,
      badge: complianceSummary.missed > 0 ? complianceSummary.missed : undefined,
      tone: "rose",
    },
  ];

  const compSubjects = Array.from(new Set(subjectComparisonGroups.map((g) => g.subject))).sort();
  const compClasses = Array.from(new Set(subjectComparisonGroups.map((g) => g.class_label))).sort();
  const filteredComparisonGroups = subjectComparisonGroups.filter((g) => {
    if (compSubjectFilter !== "ALL" && g.subject !== compSubjectFilter) return false;
    if (compClassFilter !== "ALL" && g.class_label !== compClassFilter) return false;
    return true;
  });

  return (
    <AppShell
      user={user}
      title="Lecture Plans & Faults"
      subtitle="Lecture plans, fault points ledger, leave approvals & scheduler timing"
    >
      <div className="w-full space-y-4">
        {/* Primary Module Tabs — always 2 compact rows on mobile */}
        <div
          role="tablist"
          aria-label="Governance sections"
          className="grid grid-cols-2 sm:flex sm:flex-wrap gap-1.5"
        >
          {tabs
            .filter((t) => t.show)
            .map((t) => {
              const active = tab === t.id;
              return (
                <button
                  key={t.id}
                  role="tab"
                  aria-selected={active}
                  type="button"
                  onClick={() => setTab(t.id)}
                  className={`inline-flex items-center justify-center sm:justify-start gap-1.5 px-3 py-2 sm:py-1.5 rounded-lg border text-xs font-semibold btn-tactile min-w-0 ${
                    active
                      ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                      : "bg-white text-[#010440] border-slate-200 hover:border-[#3B4FBF]/45"
                  }`}
                >
                  {t.icon}
                  <span className="truncate">{t.label}</span>
                  {t.badge !== undefined && (
                    <span
                      className={`px-1.5 py-0.5 rounded-md text-[10px] font-bold tabular-nums leading-none shrink-0 ${
                        active
                          ? "bg-white/20 text-white"
                          : t.tone === "rose"
                            ? "bg-rose-100 text-rose-800"
                            : "bg-amber-100 text-amber-900"
                      }`}
                    >
                      {t.badge}
                    </span>
                  )}
                </button>
              );
            })}
        </div>

        {busy && (
          <div className="h-1 w-full rounded-full bg-[#EEF2FF] overflow-hidden" aria-live="polite" aria-label="Refreshing section data">
            <div className="h-full w-1/3 bg-[#3B4FBF] animate-pulse rounded-full" />
          </div>
        )}

        {banner && (
          <div
            role={banner.type === "err" ? "alert" : "status"}
            className={`px-3.5 py-2.5 rounded-lg border text-xs font-semibold flex items-center justify-between gap-2 ${
              banner.type === "ok"
                ? "bg-[#99A637]/15 border-[#99A637] text-[#010440]"
                : "bg-rose-50 border-rose-200 text-rose-800"
            }`}
          >
            <div className="flex items-center gap-2 min-w-0">
              {banner.type === "ok" ? (
                <CheckCircle2 className="w-4 h-4 shrink-0 text-[#495113]" />
              ) : (
                <AlertTriangle className="w-4 h-4 shrink-0 text-rose-700" />
              )}
              <span>{banner.text}</span>
            </div>
            <button
              type="button"
              onClick={() => setBanner(null)}
              aria-label="Dismiss notification"
              className="p-0.5 rounded-md text-slate-700 hover:text-[#010440] hover:bg-black/5 shrink-0"
            >
              <X className="w-3.5 h-3.5" />
            </button>
          </div>
        )}

        {/* TAB 1: LECTURE PLANS (DSP) */}
        {tab === "dsp" && canAccessDsp && (
          <div className="space-y-4">
            {canCreateDsp && dspDrawerOpen && (
              <DspPlanDrawer
                key={`dsp-drawer-${dspDrawerInitialMode}-${dspDrawerOpen ? "open" : "closed"}`}
                open={dspDrawerOpen}
                onClose={() => setDspDrawerOpen(false)}
                meta={meta}
                defaultCampusId={
                  user.wing_restricted_campus_id ?? user.campus?.id ?? dspCampusId
                }
                restrictedCampusId={user.wing_restricted_campus_id ?? null}
                initialMode={dspDrawerInitialMode}
                masterPlanOptions={masterPlans.filter((m) => m.status === "ACTIVE")}
                classLabelOptions={classLabelOptions}
                subjectOptionsOverride={subjectOptions}
                onSaved={async (msg) => {
                  setBanner({ type: "ok", text: msg });
                  await loadActiveTab();
                }}
              />
            )}

            {/* KPI Summary Strip — clickable shortcuts */}
            <div className="grid grid-cols-2 lg:grid-cols-4 gap-2.5">
              <button
                type="button"
                onClick={() => {
                  setDspView("batches");
                  setDspStatusFilter("ALL");
                }}
                className={`text-left p-3 rounded-md border bg-white transition-colors ${
                  dspView === "batches" && dspStatusFilter === "ALL"
                    ? "border-[#3B4FBF]"
                    : "border-slate-200 hover:border-[#3B4FBF]/45"
                }`}
              >
                <div className="text-[11px] font-medium text-slate-600">Active Batch Plans</div>
                <div className="mt-1 text-xl font-bold text-[#010440] tabular-nums">{dspAdherence.length}</div>
              </button>
              <button
                type="button"
                onClick={() => setDspView("masters")}
                className={`text-left p-3 rounded-md border bg-white transition-colors ${
                  dspView === "masters"
                    ? "border-[#3B4FBF]"
                    : "border-slate-200 hover:border-[#3B4FBF]/45"
                }`}
              >
                <div className="text-[11px] font-medium text-slate-600">Master Plans</div>
                <div className="mt-1 text-xl font-bold text-[#010440] tabular-nums">{masterPlans.length}</div>
              </button>
              <button
                type="button"
                onClick={() => {
                  setDspView("batches");
                  setDspStatusFilter("ALL");
                }}
                className={`text-left p-3 rounded-md border transition-colors ${
                  dspActionCount > 0
                    ? "bg-amber-50/70 border-amber-300 hover:border-amber-400"
                    : "bg-white border-slate-200 hover:border-[#3B4FBF]/45"
                }`}
              >
                <div className={`text-[11px] font-medium ${dspActionCount > 0 ? "text-amber-900" : "text-slate-600"}`}>
                  Pending Approvals
                </div>
                <div className={`mt-1 text-xl font-bold tabular-nums ${dspActionCount > 0 ? "text-amber-950" : "text-[#010440]"}`}>
                  {dspActionCount}
                </div>
              </button>
              <button
                type="button"
                onClick={() => {
                  setDspView("batches");
                  setDspStatusFilter("ALERT");
                }}
                className={`text-left p-3 rounded-md border transition-colors ${
                  dspAlertCount > 0
                    ? "bg-rose-50/70 border-rose-300 hover:border-rose-400"
                    : "bg-white border-slate-200 hover:border-[#3B4FBF]/45"
                }`}
              >
                <div className={`text-[11px] font-medium ${dspAlertCount > 0 ? "text-rose-800" : "text-slate-600"}`}>
                  Behind / Flagged
                </div>
                <div className={`mt-1 text-xl font-bold tabular-nums ${dspAlertCount > 0 ? "text-rose-900" : "text-[#010440]"}`}>
                  {dspAlertCount}
                </div>
              </button>
            </div>

            {/* Lecture Plan Sub-View Switcher + Context Primary Action */}
            <div className="flex flex-wrap items-center justify-between gap-2">
              <div className="inline-flex flex-wrap items-center gap-1 p-1 rounded-md bg-white border border-slate-200">
                {(
                  [
                    ["batches", `Batch Plans (${dspAdherence.length})`],
                    ["masters", `Master Plans (${masterPlans.length})`],
                    ["comparison", `Comparison (${subjectComparisonGroups.length})`],
                  ] as const
                ).map(([viewId, label]) => (
                  <button
                    key={viewId}
                    type="button"
                    onClick={() => setDspView(viewId)}
                    className={`px-2.5 py-1 rounded-lg text-xs font-semibold transition-colors ${
                      dspView === viewId
                        ? "bg-[#EEF2FF] text-[#3B4FBF] border border-[#3B4FBF]/30"
                        : "text-slate-700 hover:text-[#010440] border border-transparent"
                    }`}
                  >
                    {label}
                  </button>
                ))}
              </div>
              <Link
                href="/faculty"
                className="text-xs font-semibold text-[#3B4FBF] hover:underline whitespace-nowrap"
              >
                Teacher-wise plans in Faculty DPR →
              </Link>
            </div>

            {/* SUB-VIEW 1: BATCH PLANS & ACTION QUEUE */}
            {dspView === "batches" && (
              <div className="space-y-4">
                {/* Action Priority 1: Teacher-Submitted Plans Pending Approval */}
                {pendingDspPlans.length > 0 && (
                  <div className="card-clean rounded-xl bg-white overflow-hidden border border-amber-300">
                    <div className="px-4 py-2.5 bg-amber-50 border-b border-amber-300 text-amber-950 text-xs font-semibold flex flex-wrap items-center justify-between gap-2">
                      <span>Pending Teacher-Submitted Plans ({pendingDspPlans.length})</span>
                      <span className="text-[10px] font-medium">Approve to activate auto-tracking</span>
                    </div>
                    <div className="overflow-x-auto ocs-scroll">
                      <table className="w-full text-xs text-left tabular-nums">
                        <thead className="bg-[#F6F8FA] text-[#010440] border-b border-slate-200 text-[11px]">
                          <tr>
                            <th scope="col" className="px-3 py-2">Wing</th>
                            <th scope="col" className="px-3 py-2">Batch / Subject</th>
                            <th scope="col" className="px-3 py-2">Plan &amp; Start</th>
                            <th scope="col" className="px-3 py-2">Submitted By</th>
                            <th scope="col" className="px-3 py-2">Lectures</th>
                            <th scope="col" className="px-3 py-2 text-right">Action</th>
                          </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                          {pendingDspPlans.map((p) => (
                            <tr key={p.id} className="hover:bg-[#F6F8FA]/60">
                              <td className="px-3 py-2 font-mono font-bold">{p.campus_code}</td>
                              <td className="px-3 py-2 font-semibold text-[#010440]">
                                {p.batch_display} · {p.subject}
                              </td>
                              <td className="px-3 py-2">
                                <div>{p.title}</div>
                                <div className="text-[10px] text-slate-600 font-mono">
                                  Starts: {p.start_date}
                                </div>
                              </td>
                              <td className="px-3 py-2">
                                {p.submitted_by_faculty_code
                                  ? `${p.submitted_by_faculty_code} — ${p.submitted_by_faculty_name || ""}`
                                  : p.uploaded_by_name || "Faculty"}
                              </td>
                              <td className="px-3 py-2 font-mono">{p.total_lectures}</td>
                              <td className="px-3 py-2 text-right space-x-1.5 whitespace-nowrap">
                                {canCreateDsp && (
                                  <>
                                    <button
                                      type="button"
                                      onClick={() => void handleApproveDsp(p.id)}
                                      className="px-2.5 py-1 rounded-lg border-0 bg-[#99A637] hover:bg-[#828e2b] text-[#010440] text-[11px] font-bold"
                                    >
                                      Approve
                                    </button>
                                    <button
                                      type="button"
                                      onClick={() => handleArchiveDsp(p.id, `${p.batch_display} · ${p.subject}`)}
                                      className="px-2 py-1 rounded-lg border border-slate-200 bg-white text-[11px] font-semibold text-slate-700 hover:text-rose-700"
                                    >
                                      Archive
                                    </button>
                                  </>
                                )}
                              </td>
                            </tr>
                          ))}
                        </tbody>
                      </table>
                    </div>
                  </div>
                )}

                {/* Action Priority 2: Pending Teacher Revision Requests */}
                {pendingChangeReqs.length > 0 && (
                  <div className="card-clean rounded-xl bg-white overflow-hidden border border-amber-300">
                    <div className="px-4 py-2.5 bg-amber-50 border-b border-amber-300 text-amber-950 text-xs font-semibold">
                      Teacher Revision Requests — Action Needed ({pendingChangeReqs.length})
                    </div>
                    <div className="divide-y divide-amber-100 text-xs">
                      {pendingChangeReqs.map((rq) => (
                        <div
                          key={rq.id}
                          className="p-3 flex flex-wrap items-center justify-between gap-2.5"
                        >
                          <div className="space-y-0.5 min-w-0">
                            <div className="font-semibold text-[#010440]">
                              {rq.batch_display} · {rq.subject}
                              {rq.lecture_label ? ` (${rq.lecture_label})` : ""}
                            </div>
                            <div className="text-[11px] text-slate-700">
                              {rq.faculty_code} · {rq.request_type} (+{rq.requested_extra_sessions}s): {rq.reason}
                            </div>
                          </div>
                          {canCreateDsp && (
                            <div className="flex items-center gap-1.5 shrink-0">
                              <button
                                type="button"
                                onClick={() => void handleReviewChangeRequest(rq.id, "APPROVED")}
                                className="px-2.5 py-1 rounded-lg border-0 bg-[#99A637] hover:bg-[#828e2b] text-[#010440] text-[11px] font-bold"
                              >
                                Approve
                              </button>
                              <button
                                type="button"
                                onClick={() => void handleReviewChangeRequest(rq.id, "REJECTED")}
                                className="px-2.5 py-1 rounded-lg border border-rose-200 bg-rose-50 hover:bg-rose-100 text-rose-800 text-[11px] font-semibold"
                              >
                                Reject
                              </button>
                            </div>
                          )}
                        </div>
                      ))}
                    </div>
                  </div>
                )}

                {/* Main Batch Plan Progress Table */}
                <div className="card-clean rounded-xl bg-white overflow-hidden">
                  <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-xs font-semibold flex flex-wrap items-center justify-between gap-2">
                    <span>Batch Plan Progress ({filteredDspAdherence.length}{filteredDspAdherence.length !== dspAdherence.length ? ` of ${dspAdherence.length}` : ""})</span>
                    {canCreateDsp && (
                      <button
                        type="button"
                        onClick={() => openNewDspDrawer("BATCH")}
                        className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-[11px] font-semibold btn-tactile"
                      >
                        <Plus className="w-3.5 h-3.5" />
                        New Batch Plan
                      </button>
                    )}
                  </div>
                  <div className="px-4 py-2.5 border-b border-slate-100 bg-white grid grid-cols-2 sm:flex sm:flex-wrap items-center gap-2 text-xs">
                    <div className="col-span-2 sm:flex-1 sm:min-w-[220px] relative">
                      <Search className="w-3.5 h-3.5 text-slate-500 absolute left-2.5 top-2" />
                      <input
                        type="text"
                        aria-label="Search batch plans"
                        value={dspSearch}
                        onChange={(e) => setDspSearch(e.target.value)}
                        placeholder="Search batch, subject, teacher, wing..."
                        className="w-full pl-8 pr-2.5 py-1.5 border border-slate-200 rounded-lg bg-[#F6F8FA] focus:bg-white focus:border-[#3B4FBF] outline-none text-[#010440]"
                      />
                    </div>
                    <select
                      aria-label="Filter batch plan status"
                      value={dspStatusFilter}
                      onChange={(e) => setDspStatusFilter(e.target.value as DspStatusFilter)}
                      className="col-span-2 sm:w-auto px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white font-semibold text-[#010440]"
                    >
                      <option value="ALL">All Statuses</option>
                      <option value="ALERT">Behind / Flagged ({dspAlertCount})</option>
                      <option value="RUNNING">Running</option>
                      <option value="COMPLETED">Completed</option>
                      <option value="PENDING">Not Started</option>
                    </select>
                  </div>
                  <div className="overflow-x-auto ocs-scroll">
                    <table className="w-full text-xs text-left tabular-nums">
                      <thead className="bg-[#F6F8FA] text-[#010440] border-b border-slate-200">
                        <tr>
                          <th scope="col" className="px-3 py-2">Wing</th>
                          <th scope="col" className="px-3 py-2">Batch / Subject</th>
                          <th scope="col" className="px-3 py-2">Teacher</th>
                          <th scope="col" className="px-3 py-2">Topic Progress</th>
                          <th scope="col" className="px-3 py-2">Time (Taken / Plan)</th>
                          <th scope="col" className="px-3 py-2">Status</th>
                          <th scope="col" className="px-3 py-2 text-right">Action</th>
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-slate-100">
                        {filteredDspAdherence.map((row) => {
                          const planMeta = dspPlans.find((p) => p.id === row.id);
                          const flagged = planMeta?.flagged_lectures ?? 0;
                          const plannedM = planMeta?.planned_minutes ?? 0;
                          const actualM = planMeta?.actual_minutes ?? 0;
                          const varianceM = actualM > 0 ? actualM - plannedM : 0;
                          const doneCount = row.completed_lectures_count ?? planMeta?.completed_lectures ?? 0;
                          const runningCount = row.running_lectures_count ?? planMeta?.running_lectures ?? 0;
                          const pct = row.overall_completion_pct ?? planMeta?.overall_completion_pct ?? 0;
                          return (
                            <tr key={row.id} className="hover:bg-[#F6F8FA]/60">
                              <td className="px-3 py-2 tabular-nums font-bold">{row.campus_code}</td>
                              <td className="px-3 py-2">
                                <div className="font-semibold text-[#010440]">
                                  {row.batch_display} · {row.subject}
                                  {planMeta?.class_label && (
                                    <span className="ml-1.5 px-1.5 py-0.5 rounded-lg bg-slate-100 text-slate-700 text-[10px] font-semibold">
                                      {planMeta.class_label}
                                    </span>
                                  )}
                                </div>
                                <div className="text-[11px] text-slate-600">
                                  {row.title}
                                  {planMeta?.master_plan_title ? ` · Master: ${planMeta.master_plan_title}` : ""}
                                </div>
                              </td>
                              <td className="px-3 py-2 tabular-nums text-[11px]">
                                {planMeta?.owner_faculty_code ? (
                                  <span title={planMeta.owner_faculty_name || ""}>
                                    {planMeta.owner_faculty_code}
                                  </span>
                                ) : (
                                  <span className="text-slate-500">Any</span>
                                )}
                              </td>
                              <td className="px-3 py-2 min-w-[175px]">
                                <div className="flex items-center justify-between gap-2 text-[11px] mb-1">
                                  <span className="font-semibold text-[#010440]">
                                    {doneCount}/{row.total_lectures} Done
                                    {runningCount > 0 ? ` · ${runningCount} Run` : ""}
                                  </span>
                                  <span className="tabular-nums font-bold text-[#3B4FBF]">{pct}%</span>
                                </div>
                                <div className="h-1.5 w-full rounded-full bg-slate-100 overflow-hidden">
                                  <div
                                    className={pct >= 100 ? "h-full bg-[#99A637]" : pct > 0 ? "h-full bg-[#3B4FBF]" : "h-full bg-slate-200"}
                                    style={{ width: `${pct > 0 ? Math.max(6, pct) : 0}%` }}
                                  />
                                </div>
                              </td>
                              <td className="px-3 py-2 tabular-nums whitespace-nowrap">
                                {actualM}m / {plannedM}m
                                {varianceM > 0 && (
                                  <span className="ml-1 text-rose-700 font-bold">(+{varianceM}m)</span>
                                )}
                              </td>
                              <td className="px-3 py-2">
                                <span
                                  className={`px-2 py-0.5 rounded-lg text-[10px] font-bold border whitespace-nowrap ${
                                    flagged > 0 || row.status === "BEHIND"
                                      ? "bg-rose-50 border-rose-200 text-rose-800"
                                      : pct >= 100 || row.status === "COMPLETED"
                                        ? "bg-[#99A637]/20 border-[#99A637] text-[#495113]"
                                        : pct > 0
                                          ? "bg-[#EEF2FF] border-[#3B4FBF]/40 text-[#3B4FBF]"
                                          : "bg-slate-50 border-slate-200 text-slate-700"
                                  }`}
                                >
                                  {flagged > 0
                                    ? `FLAGGED (${flagged})`
                                    : pct >= 100 || row.status === "COMPLETED"
                                      ? "100% DONE"
                                      : pct > 0
                                        ? `RUNNING ${pct}%`
                                        : row.status === "BEHIND"
                                          ? `BEHIND (-${row.lag_lectures})`
                                          : "PENDING"}
                                </span>
                              </td>
                              <td className="px-3 py-2 text-right whitespace-nowrap space-x-1">
                                <button
                                  type="button"
                                  onClick={() => {
                                    setTopicFilter("ALL");
                                    setInspectPlanId(row.id);
                                  }}
                                  className="px-2.5 py-1 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-[11px] font-semibold"
                                >
                                  Topics
                                </button>
                                {canCreateDsp && (
                                  <>
                                    <button
                                      type="button"
                                      title="Recompute expected timeline from actual sessions"
                                      onClick={() => void handleRecomputeDsp(row.id)}
                                      className="px-2 py-1 rounded-lg border border-slate-200 bg-white text-[11px] font-semibold text-[#3B4FBF] hover:border-[#3B4FBF]"
                                    >
                                      Sync
                                    </button>
                                    <button
                                      type="button"
                                      onClick={() => handleArchiveDsp(row.id, `${row.batch_display} · ${row.subject}`)}
                                      className="px-2 py-1 rounded-lg border border-slate-200 bg-white text-[11px] font-semibold text-slate-700 hover:text-rose-700"
                                    >
                                      Archive
                                    </button>
                                  </>
                                )}
                              </td>
                            </tr>
                          );
                        })}
                        {filteredDspAdherence.length === 0 && (
                          <tr>
                            <td colSpan={7} className="px-3 py-8 text-center text-slate-600">
                              {dspAdherence.length === 0 ? (
                                <div className="space-y-2">
                                  <div>No active batch lecture plans yet.</div>
                                  <div className="flex flex-wrap items-center justify-center gap-2">
                                    {canCreateDsp && (
                                      <button
                                        type="button"
                                        onClick={() => openNewDspDrawer("BATCH")}
                                        className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-[11px] font-semibold"
                                      >
                                        <Plus className="w-3.5 h-3.5" />
                                        Create Batch Plan
                                      </button>
                                    )}
                                    {masterPlans.length > 0 && (
                                      <button
                                        type="button"
                                        onClick={() => setDspView("masters")}
                                        className="px-2.5 py-1 rounded-lg border border-slate-200 bg-white text-[#010440] text-[11px] font-semibold hover:border-[#3B4FBF]"
                                      >
                                        Assign from Master Plans ({masterPlans.length})
                                      </button>
                                    )}
                                  </div>
                                </div>
                              ) : (
                                "No batch plans match your current search or filter."
                              )}
                            </td>
                          </tr>
                        )}
                      </tbody>
                    </table>
                  </div>
                </div>

                {/* Collapsible Revision Request History */}
                {resolvedChangeReqs.length > 0 && (
                  <div className="card-clean rounded-xl bg-white overflow-hidden">
                    <button
                      type="button"
                      onClick={() => setShowResolvedReqs((v) => !v)}
                      className="w-full px-4 py-2.5 bg-[#F6F8FA] text-[#010440] text-xs font-semibold flex items-center justify-between gap-2 hover:bg-slate-100/80"
                    >
                      <span>Resolved Revision Requests History ({resolvedChangeReqs.length})</span>
                      <span className="text-[11px] text-[#3B4FBF]">{showResolvedReqs ? "Hide" : "Show"}</span>
                    </button>
                    {showResolvedReqs && (
                      <div className="divide-y divide-slate-100 text-xs max-h-72 overflow-y-auto ocs-scroll">
                        {resolvedChangeReqs.map((rq) => (
                          <div key={rq.id} className="px-4 py-2.5 flex flex-wrap items-center justify-between gap-2">
                            <div className="min-w-0">
                              <span className="font-semibold text-[#010440]">
                                {rq.batch_display} · {rq.subject}
                                {rq.lecture_label ? ` (${rq.lecture_label})` : ""}
                              </span>
                              <div className="text-[11px] text-slate-600">
                                {rq.faculty_code} · {rq.request_type} (+{rq.requested_extra_sessions}s): {rq.reason}
                              </div>
                            </div>
                            <span className="px-1.5 py-0.5 rounded-lg border border-slate-200 bg-[#F6F8FA] text-[10px] font-bold text-slate-700 shrink-0">
                              {rq.status}
                            </span>
                          </div>
                        ))}
                      </div>
                    )}
                  </div>
                )}
              </div>
            )}

            {/* SUB-VIEW 2: MASTER LECTURE PLANS */}
            {dspView === "masters" && (
              <div className="card-clean rounded-xl bg-white overflow-hidden">
                <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-xs font-semibold flex flex-wrap items-center justify-between gap-2">
                  <div className="inline-flex items-center gap-1.5">
                    <BookOpen className="w-3.5 h-3.5 text-[#3B4FBF]" />
                    <span>Shared Master Lecture Plans ({filteredMasterPlans.length}{filteredMasterPlans.length !== masterPlans.length ? ` of ${masterPlans.length}` : ""})</span>
                    <InfoHint
                      title="Shared Master Plans"
                      text="Create one canonical Master Lecture Plan per Subject + Class (e.g. 11th NEET Physics). Assign it to multiple batches & teachers — each batch gets its own progress tracking & comparison report."
                    />
                  </div>
                  {canCreateDsp && (
                    <button
                      type="button"
                      onClick={() => openNewDspDrawer("MASTER")}
                      className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-[11px] font-semibold btn-tactile"
                    >
                      <Plus className="w-3.5 h-3.5" />
                      New Master Plan
                    </button>
                  )}
                </div>
                {masterPlans.length > 0 && (
                  <div className="px-4 py-2.5 border-b border-slate-100 bg-white">
                    <div className="relative max-w-sm">
                      <Search className="w-3.5 h-3.5 text-slate-500 absolute left-2.5 top-2" />
                      <input
                        type="text"
                        aria-label="Search master plans"
                        value={masterSearch}
                        onChange={(e) => setMasterSearch(e.target.value)}
                        placeholder="Search class, subject, title, wing..."
                        className="w-full pl-8 pr-2.5 py-1.5 border border-slate-200 rounded-lg bg-[#F6F8FA] focus:bg-white focus:border-[#3B4FBF] outline-none text-xs text-[#010440]"
                      />
                    </div>
                  </div>
                )}
                <div className="overflow-x-auto ocs-scroll">
                  <table className="w-full text-xs text-left tabular-nums">
                    <thead className="bg-[#F6F8FA] text-[#010440] border-b border-slate-200">
                      <tr>
                        <th scope="col" className="px-3 py-2">Wing</th>
                        <th scope="col" className="px-3 py-2">Class &amp; Subject</th>
                        <th scope="col" className="px-3 py-2">Master Plan Title</th>
                        <th scope="col" className="px-3 py-2">Lectures</th>
                        <th scope="col" className="px-3 py-2">Linked Batches / Teachers</th>
                        <th scope="col" className="px-3 py-2 text-right">Actions</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                      {filteredMasterPlans.map((mp) => (
                        <tr key={mp.id} className="hover:bg-[#F6F8FA]/60">
                          <td className="px-3 py-2 font-mono font-bold">{mp.campus_code}</td>
                          <td className="px-3 py-2">
                            <span className="inline-flex px-1.5 py-0.5 mr-1.5 rounded-lg bg-[#EEF2FF] border border-[#3B4FBF]/30 text-[#3B4FBF] text-[10px] font-bold">
                              {mp.class_label || "General"}
                            </span>
                            <span className="font-bold text-[#010440]">{mp.subject}</span>
                          </td>
                          <td className="px-3 py-2">
                            <div className="font-semibold text-[#010440]">{mp.title}</div>
                            <div className="text-[10px] text-slate-600">Start: {mp.start_date}</div>
                          </td>
                          <td className="px-3 py-2 font-mono font-bold">{mp.total_lectures}</td>
                          <td className="px-3 py-2">
                            <span className="font-semibold text-[#010440]">
                              {mp.linked_batches_count ?? 0} batch(es)
                            </span>{" "}
                            <span className="text-slate-600">
                              · {mp.distinct_teachers_count ?? 0} teacher(s)
                            </span>
                          </td>
                          <td className="px-3 py-2 text-right whitespace-nowrap space-x-1">
                            <button
                              type="button"
                              onClick={() => {
                                setTopicFilter("ALL");
                                setInspectPlanId(mp.id);
                              }}
                              className="px-2 py-1 rounded-lg border border-slate-200 bg-white text-[11px] font-semibold text-[#010440] hover:border-[#3B4FBF]"
                            >
                              Topics
                            </button>
                            {canCreateDsp && (
                              <>
                                <button
                                  type="button"
                                  onClick={() => {
                                    setAssignMasterPlan(mp);
                                    setAssignRows([{ batch_display: "", owner_faculty_id: "", start_date: mp.start_date || todayIst }]);
                                  }}
                                  className="px-2.5 py-1 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-[11px] font-semibold"
                                >
                                  Assign Batch
                                </button>
                                <button
                                  type="button"
                                  onClick={() => {
                                    setAddLecturePlan(mp);
                                    setAddLecWeek(String(Math.max(1, Math.ceil((mp.total_lectures + 1) / 4))));
                                    setAddLecTopic("");
                                    setAddLecSubtopic("");
                                    setAddLecSessions("1");
                                    setAddLecAutoSync(true);
                                  }}
                                  className="px-2 py-1 rounded-lg border border-[#99A637] bg-[#99A637]/15 text-[#495113] text-[11px] font-semibold"
                                >
                                  + Lecture
                                </button>
                                {(mp.linked_batches_count ?? 0) > 0 && (
                                  <button
                                    type="button"
                                    onClick={() => void handleSyncMasterPlan(mp.id)}
                                    className="px-2 py-1 rounded-lg border border-slate-200 bg-white text-[11px] font-semibold text-[#3B4FBF] hover:border-[#3B4FBF]"
                                    title="Push newly added master lectures to linked batches without overwriting progress"
                                  >
                                    Sync Linked
                                  </button>
                                )}
                                <button
                                  type="button"
                                  onClick={() => handleArchiveDsp(mp.id, mp.title)}
                                  className="px-2 py-1 rounded-lg border border-slate-200 bg-white text-[11px] font-semibold text-slate-700 hover:text-rose-700"
                                >
                                  Archive
                                </button>
                              </>
                            )}
                          </td>
                        </tr>
                      ))}
                      {filteredMasterPlans.length === 0 && (
                        <tr>
                          <td colSpan={6} className="px-3 py-8 text-center text-slate-600">
                            {masterPlans.length === 0 ? (
                              <div className="space-y-2">
                                <div>No Subject + Class Master Plans created yet.</div>
                                {canCreateDsp && (
                                  <button
                                    type="button"
                                    onClick={() => openNewDspDrawer("MASTER")}
                                    className="inline-flex items-center gap-1 px-3 py-1.5 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold"
                                  >
                                    <Plus className="w-3.5 h-3.5" />
                                    New Master Plan
                                  </button>
                                )}
                              </div>
                            ) : (
                              "No master plans match your search."
                            )}
                          </td>
                        </tr>
                      )}
                    </tbody>
                  </table>
                </div>
              </div>
            )}

            {/* SUB-VIEW 3: SUBJECT COMPARISON REPORT */}
            {dspView === "comparison" && (
              <div className="card-clean rounded-xl bg-white overflow-hidden">
                <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-xs font-semibold flex flex-wrap items-center justify-between gap-2">
                  <span>Subject Comparison Report ({filteredComparisonGroups.length})</span>
                  {subjectComparisonGroups.length > 0 && (
                    <div className="grid grid-cols-2 sm:flex sm:items-center gap-2 w-full sm:w-auto text-[11px]">
                      <select
                        aria-label="Filter comparison subject"
                        value={compSubjectFilter}
                        onChange={(e) => setCompSubjectFilter(e.target.value)}
                        className="w-full sm:w-auto px-2 py-1 rounded-lg bg-white text-[#010440] font-semibold border border-slate-200"
                      >
                        <option value="ALL">All Subjects</option>
                        {compSubjects.map((s) => (
                          <option key={s} value={s}>{s}</option>
                        ))}
                      </select>
                      <select
                        aria-label="Filter comparison class"
                        value={compClassFilter}
                        onChange={(e) => setCompClassFilter(e.target.value)}
                        className="w-full sm:w-auto px-2 py-1 rounded-lg bg-white text-[#010440] font-semibold border border-slate-200"
                      >
                        <option value="ALL">All Classes</option>
                        {compClasses.map((c) => (
                          <option key={c} value={c}>{c}</option>
                        ))}
                      </select>
                    </div>
                  )}
                </div>
                {filteredComparisonGroups.length === 0 ? (
                  <div className="p-8 text-center text-xs text-slate-600">
                    {subjectComparisonGroups.length === 0
                      ? "No linked batches to compare yet. Assign a Master Plan to multiple batches to see progress comparison."
                      : "No comparison groups match your selected subject/class filters."}
                  </div>
                ) : (
                  <div className="divide-y divide-slate-200">
                    {filteredComparisonGroups.map((grp) => (
                      <div key={grp.group_key} className="p-3.5 space-y-2.5">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                          <div className="flex flex-wrap items-center gap-2 text-xs">
                            <span className="font-mono font-bold px-1.5 py-0.5 rounded-lg bg-[#F6F8FA] border border-slate-200 text-[#010440]">
                              {grp.campus_code}
                            </span>
                            <span className="font-bold text-[#010440]">
                              {grp.class_label} · {grp.subject}
                            </span>
                            <span className="text-slate-600">{grp.title}</span>
                            {grp.is_linked_to_master && (
                              <span className="px-1.5 py-0.5 rounded-lg bg-[#99A637]/20 border border-[#99A637] text-[#495113] text-[10px] font-bold">
                                Master Plan
                              </span>
                            )}
                          </div>
                          <div className="text-[11px] text-slate-700 tabular-nums">
                            {grp.assigned_batches_count} batch(es) · {grp.distinct_teachers_count} teacher(s) · Avg:{" "}
                            <strong className="text-[#010440]">{grp.avg_completion_pct}%</strong>
                            {grp.assigned_batches_count > 1 && (
                              <span className="ml-1.5 text-slate-600">
                                (Range: {grp.lowest_completion_pct}%–{grp.best_completion_pct}% · Gap {grp.spread_pct}%)
                              </span>
                            )}
                          </div>
                        </div>
                        {grp.batches.length === 0 ? (
                          <div className="text-[11px] text-slate-600 px-2.5 py-2 bg-[#F6F8FA] rounded-lg">
                            No batches linked yet — open Master Plans to assign batches.
                          </div>
                        ) : (
                          <div className="overflow-x-auto ocs-scroll border border-slate-200 rounded-lg">
                            <table className="w-full text-[11px] text-left tabular-nums">
                              <thead className="bg-[#F6F8FA] text-[#010440] border-b border-slate-200">
                                <tr>
                                  <th scope="col" className="px-2.5 py-1.5">Class / Batch</th>
                                  <th scope="col" className="px-2.5 py-1.5">Owner &amp; Teachers Taught</th>
                                  <th scope="col" className="px-2.5 py-1.5">Progress</th>
                                  <th scope="col" className="px-2.5 py-1.5">Time (Actual / Plan)</th>
                                  <th scope="col" className="px-2.5 py-1.5">Forecast</th>
                                  <th scope="col" className="px-2.5 py-1.5">Status</th>
                                </tr>
                              </thead>
                              <tbody className="divide-y divide-slate-100">
                                {grp.batches.map((b) => (
                                  <tr key={b.plan_id} className="hover:bg-[#F6F8FA]/60">
                                    <td className="px-2.5 py-1.5 font-semibold text-[#010440]">
                                      {b.batch_display}
                                      {b.class_label && (
                                        <span className="ml-1 text-[10px] font-normal text-slate-600">
                                          ({b.class_label})
                                        </span>
                                      )}
                                    </td>
                                    <td className="px-2.5 py-1.5">
                                      <div className="font-semibold text-[#010440]">
                                        {b.owner_faculty_code ? `${b.owner_faculty_code} — ${b.owner_faculty_name || ""}` : "Shared / Unassigned"}
                                      </div>
                                      {b.teachers_taught.length > 0 && (
                                        <div className="text-[10px] text-slate-600">
                                          Taught by: {b.teachers_taught.map((t) => `${t.faculty_code} (${t.sessions_count})`).join(", ")}
                                        </div>
                                      )}
                                    </td>
                                    <td className="px-2.5 py-1.5 min-w-[130px]">
                                      <div className="flex items-center justify-between gap-2 mb-0.5">
                                        <span>{b.completed_lectures}/{b.total_lectures}</span>
                                        <span className="font-bold text-[#3B4FBF]">{b.overall_completion_pct}%</span>
                                      </div>
                                      <div className="h-1.5 rounded-full bg-slate-100 overflow-hidden">
                                        <div
                                          className={b.overall_completion_pct >= 100 ? "h-full bg-[#99A637]" : b.overall_completion_pct > 0 ? "h-full bg-[#3B4FBF]" : "h-full bg-slate-200"}
                                          style={{ width: `${b.overall_completion_pct > 0 ? Math.max(6, b.overall_completion_pct) : 0}%` }}
                                        />
                                      </div>
                                    </td>
                                    <td className="px-2.5 py-1.5 font-mono">
                                      {b.actual_minutes}m / {b.planned_minutes}m
                                    </td>
                                    <td className="px-2.5 py-1.5 font-mono text-slate-700">
                                      {b.forecast_end_date || b.target_end_date || "—"}
                                    </td>
                                    <td className="px-2.5 py-1.5">
                                      <span
                                        className={`px-1.5 py-0.5 rounded-lg border text-[10px] font-bold ${
                                          b.status === "BEHIND"
                                            ? "bg-rose-50 border-rose-200 text-rose-800"
                                            : b.status === "COMPLETED"
                                              ? "bg-[#99A637]/20 border-[#99A637] text-[#495113]"
                                              : b.status === "SLIGHT_LAG"
                                                ? "bg-amber-50 border-amber-200 text-amber-900"
                                                : "bg-[#EEF2FF] border-[#3B4FBF]/40 text-[#3B4FBF]"
                                        }`}
                                      >
                                        {b.status === "BEHIND" ? `BEHIND (-${b.lag_lectures})` : b.status}
                                      </span>
                                    </td>
                                  </tr>
                                ))}
                              </tbody>
                            </table>
                          </div>
                        )}
                      </div>
                    ))}
                  </div>
                )}
              </div>
            )}
          </div>
        )}

        {/* TAB 2: PENALTY & CL LEDGER */}
        {tab === "penalties" && canManagePenalties && (
          <div className="space-y-4">
            {!clDeductionEnabled && (
              <div className="px-3.5 py-2.5 rounded-md border border-amber-300 bg-amber-50 text-xs font-semibold text-amber-950">
                CL Deduction: OFF (Teachers Only) — Approved fault points keep tracking normally, with 0 CL deducted and no automatic CL notices. Toggle anytime in Settings &amp; Policies (Section 3).
              </div>
            )}
            {/* KPI Strip */}
            <div className="grid grid-cols-2 lg:grid-cols-4 gap-2.5">
              <button
                type="button"
                onClick={() => setPenaltyStatusFilter("ALL")}
                className={`text-left p-3 rounded-md border bg-white ${
                  penaltyStatusFilter === "ALL" ? "border-[#3B4FBF]" : "border-slate-200 hover:border-[#3B4FBF]/45"
                }`}
              >
                <div className="text-[11px] font-medium text-slate-600">Total Entries ({billingMonth})</div>
                <div className="mt-1 text-xl font-bold text-[#010440] tabular-nums">{penaltyEntries.length}</div>
              </button>
              <button
                type="button"
                onClick={() => setPenaltyStatusFilter("PENDING_APPROVAL")}
                className={`text-left p-3 rounded-md border ${
                  pendingPenalties.length > 0
                    ? "bg-amber-50/70 border-amber-300"
                    : "bg-white border-slate-200 hover:border-[#3B4FBF]/45"
                }`}
              >
                <div className={`text-[11px] font-medium ${pendingPenalties.length > 0 ? "text-amber-900" : "text-slate-600"}`}>
                  Pending Approval
                </div>
                <div className={`mt-1 text-xl font-bold tabular-nums ${pendingPenalties.length > 0 ? "text-amber-950" : "text-[#010440]"}`}>
                  {pendingPenalties.length}
                </div>
              </button>
              <button
                type="button"
                onClick={() => setPenaltyStatusFilter("ACTIVE")}
                className={`text-left p-3 rounded-md border bg-white ${
                  penaltyStatusFilter === "ACTIVE" ? "border-[#3B4FBF]" : "border-slate-200 hover:border-[#3B4FBF]/45"
                }`}
              >
                <div className="text-[11px] font-medium text-slate-600">Active Fault Points</div>
                <div className="mt-1 text-xl font-bold text-[#010440] tabular-nums">{activePenaltyPoints}</div>
              </button>
              <div className="p-3 rounded-md border border-slate-200 bg-white">
                <div className="text-[11px] font-medium text-slate-600">Monthly CL Statements</div>
                <div className="mt-1 text-xl font-bold text-[#010440] tabular-nums">
                  {monthlyLedgers.length}
                  {totalClDeducted > 0 && (
                    <span className="ml-1.5 text-xs font-semibold text-rose-700">({totalClDeducted} CL)</span>
                  )}
                </div>
              </div>
            </div>

            {/* Compact Horizontal Monthly CL Run Bar */}
            <div className="card-clean rounded-xl bg-white overflow-hidden">
              <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-xs font-semibold flex items-center gap-1.5">
                Monthly CL Deduction Run
                <InfoHint
                  title="Monthly CL Calculation"
                  text="Carries forward leftover points from the previous month (example: 17 pts ÷ 9 = 0.5 CL + 8 pts carry)."
                />
              </div>
              <div className="p-4 grid grid-cols-1 md:grid-cols-[170px_1fr_auto] items-center gap-3 text-xs">
                <label className="space-y-1 block">
                  <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Billing Month</span>
                  <input
                    type="month"
                    value={billingMonth}
                    onChange={(e) => setBillingMonth(e.target.value)}
                    className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white font-mono"
                  />
                </label>
                <label className="flex items-center gap-2 cursor-pointer md:pt-4">
                  <input
                    type="checkbox"
                    checked={dispatchNotices}
                    onChange={(e) => setDispatchNotices(e.target.checked)}
                  />
                  <span>Send official CL Deduction notice (CC: Accounts) to affected teachers</span>
                </label>
                <div className="flex flex-wrap items-center gap-2 md:pt-4">
                  <button
                    type="button"
                    onClick={() => void handleGenerateMonthly()}
                    className="px-3.5 py-2 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold whitespace-nowrap btn-tactile"
                  >
                    Generate {billingMonth} Ledger
                  </button>
                  <Link
                    href="/ca"
                    className="inline-flex items-center justify-center px-3 py-2 rounded-lg border border-[#3B4FBF]/35 bg-[#EEF2FF] hover:bg-[#3B4FBF] hover:text-white text-[#010440] text-xs font-semibold whitespace-nowrap btn-tactile"
                  >
                    Review in CA →
                  </Link>
                </div>
              </div>
            </div>

            {monthlyLedgers.length > 0 && (
              <div className="card-clean rounded-xl bg-white overflow-hidden">
                <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-xs font-semibold">
                  Monthly Statements ({billingMonth})
                </div>
                <div className="overflow-x-auto ocs-scroll">
                  <table className="w-full text-xs text-left tabular-nums">
                    <thead className="bg-[#F6F8FA] border-b border-slate-200">
                      <tr>
                        <th scope="col" className="px-3 py-2">Faculty</th>
                        <th scope="col" className="px-3 py-2">Opening</th>
                        <th scope="col" className="px-3 py-2">Month</th>
                        <th scope="col" className="px-3 py-2">Gross</th>
                        <th scope="col" className="px-3 py-2">CL Deducted</th>
                        <th scope="col" className="px-3 py-2">Closing Carry</th>
                        <th scope="col" className="px-3 py-2">Notice</th>
                        <th scope="col" className="px-3 py-2 text-right">PDF</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                      {monthlyLedgers.map((l) => (
                        <tr key={l.id}>
                          <td className="px-3 py-2 font-semibold">{l.faculty_code} — {l.faculty_name}</td>
                          <td className="px-3 py-2 font-mono">{l.opening_carry_forward_points}</td>
                          <td className="px-3 py-2 font-mono">{l.month_fault_points}</td>
                          <td className="px-3 py-2 font-mono font-bold">{l.gross_points}</td>
                          <td className="px-3 py-2 font-mono text-rose-700 font-bold">{l.cl_deducted} CL</td>
                          <td className="px-3 py-2 font-mono">{l.closing_carry_forward_points} pts</td>
                          <td className="px-3 py-2 text-[11px]">
                            {l.notice_sent_at ? "Sent (CC: CA)" : "Pending"}
                          </td>
                          <td className="px-3 py-2 text-right">
                            <button
                              type="button"
                              onClick={() => void downloadClNoticePdf(l.id, l.faculty_code, billingMonth)}
                              className="px-2 py-1 rounded-lg border border-slate-200 bg-white hover:border-[#3B4FBF]/45 text-[11px] font-semibold"
                            >
                              PDF
                            </button>
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              </div>
            )}

            {pendingPenalties.length > 0 && (
              <div className="card-clean rounded-xl bg-white overflow-hidden border border-amber-300">
                <div className="px-4 py-2.5 bg-amber-50 border-b border-amber-300 text-amber-950 text-xs font-semibold flex flex-wrap items-center justify-between gap-2">
                  <span>Pending Academic Head Approval ({pendingPenalties.length})</span>
                  <span className="text-[10px] font-normal">Hidden from teacher ledger &amp; CL until approved</span>
                </div>
                <div className="divide-y divide-amber-100">
                  {pendingPenalties.map((pe) => (
                    <div
                      key={`pend-${pe.id}`}
                      className="p-3 flex flex-wrap items-center justify-between gap-3 text-xs"
                    >
                      <div className="space-y-0.5 min-w-0">
                        <div className="flex flex-wrap items-center gap-1.5">
                          <span className="font-mono font-bold text-[#3B4FBF]">{pe.entry_date}</span>
                          <span className="font-bold text-[#010440]">
                            {pe.faculty_code} · {pe.faculty_name}
                          </span>
                          <span className="px-1.5 py-0.5 rounded-lg bg-amber-100 text-amber-950 text-[10px] font-bold">
                            {pe.source}
                          </span>
                          <span className="px-1.5 py-0.5 rounded-lg bg-rose-50 border border-rose-200 text-rose-800 font-mono text-[10px] font-bold">
                            +{pe.total_points} pt
                          </span>
                        </div>
                        <div className="text-[11px] text-[#010440] font-medium">
                          {pe.rule_name}
                          {pe.reason ? ` — ${pe.reason}` : ""}
                        </div>
                        {pe.notice_reference_no && (
                          <div className="text-[10px] text-[#3B4FBF] font-mono font-semibold">
                            Linked Notice: {pe.notice_reference_no}
                            {pe.notice_reply_status === "OBJECTION_PENDING"
                              ? " · OBJECTION PENDING (Review in Notices)"
                              : ""}
                          </div>
                        )}
                        <div className="text-[10px] text-slate-600">
                          Submitted by: <strong>{pe.recorded_by_name || "System Auto"}</strong>
                        </div>
                      </div>
                      <div className="flex flex-wrap items-center gap-1.5 shrink-0">
                        {pe.notice_reply_status === "OBJECTION_PENDING" ? (
                          <Link
                            href="/notices"
                            className="px-3 py-1.5 rounded-lg bg-[#3B4FBF] hover:bg-[#010440] text-white text-[11px] font-semibold"
                          >
                            Decide in Notices
                          </Link>
                        ) : (
                          <>
                            <button
                              type="button"
                              onClick={() => void handleApprovePenalty(pe.id, false)}
                              className="px-3 py-1.5 rounded-lg bg-[#99A637] hover:bg-[#828e2b] text-[#010440] text-[11px] font-bold"
                            >
                              Approve Only
                            </button>
                            {!pe.teacher_notice_id && (
                              <button
                                type="button"
                                onClick={() => void handleApprovePenalty(pe.id, true)}
                                className="px-3 py-1.5 rounded-lg bg-[#3B4FBF] hover:bg-[#010440] text-white text-[11px] font-semibold"
                              >
                                Approve + Notice
                              </button>
                            )}
                          </>
                        )}
                        <button
                          type="button"
                          onClick={() => void handleRejectPenalty(pe.id)}
                          className="px-2.5 py-1.5 rounded-lg border border-rose-300 bg-rose-50 hover:bg-rose-100 text-rose-800 text-[11px] font-semibold"
                        >
                          Reject
                        </button>
                      </div>
                    </div>
                  ))}
                </div>
              </div>
            )}

            <div className="card-clean rounded-xl bg-white overflow-hidden">
              <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-xs font-semibold flex flex-wrap items-center justify-between gap-2">
                <span>Fault Entries ({filteredPenaltyEntries.length}{filteredPenaltyEntries.length !== penaltyEntries.length ? ` of ${penaltyEntries.length}` : ""})</span>
                <span className="text-[11px] font-normal text-slate-600">All approved, pending &amp; waived entries</span>
              </div>
              <div className="px-4 py-2.5 border-b border-slate-100 bg-white grid grid-cols-2 sm:flex sm:flex-wrap items-center gap-2 text-xs">
                <div className="col-span-2 sm:flex-1 sm:min-w-[220px] relative">
                  <Search className="w-3.5 h-3.5 text-slate-500 absolute left-2.5 top-2" />
                  <input
                    type="text"
                    aria-label="Search fault entries"
                    value={penaltySearch}
                    onChange={(e) => setPenaltySearch(e.target.value)}
                    placeholder="Search faculty, rule, source, notice..."
                    className="w-full pl-8 pr-2.5 py-1.5 border border-slate-200 rounded-lg bg-[#F6F8FA] focus:bg-white focus:border-[#3B4FBF] outline-none text-[#010440]"
                  />
                </div>
                <select
                  aria-label="Filter fault entry status"
                  value={penaltyStatusFilter}
                  onChange={(e) => setPenaltyStatusFilter(e.target.value as PenaltyStatusFilter)}
                  className="col-span-2 sm:w-auto px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white font-semibold text-[#010440]"
                >
                  <option value="ALL">All Statuses</option>
                  <option value="PENDING_APPROVAL">Pending ({pendingPenalties.length})</option>
                  <option value="ACTIVE">Active</option>
                  <option value="OTHER">Waived / Rejected</option>
                </select>
              </div>
              <div className="overflow-x-auto ocs-scroll">
                <table className="w-full text-xs text-left tabular-nums">
                  <thead className="bg-[#F6F8FA] border-b border-slate-200">
                    <tr>
                      <th scope="col" className="px-3 py-2">Date</th>
                      <th scope="col" className="px-3 py-2">Faculty</th>
                      <th scope="col" className="px-3 py-2">Rule / Source</th>
                      <th scope="col" className="px-3 py-2">Submitted / Approved</th>
                      <th scope="col" className="px-3 py-2">Pts</th>
                      <th scope="col" className="px-3 py-2">Status</th>
                      <th scope="col" className="px-3 py-2 text-right">Action</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {filteredPenaltyEntries.map((pe) => (
                      <tr key={pe.id} className="hover:bg-[#F6F8FA]/60">
                        <td className="px-3 py-2 font-mono whitespace-nowrap">{pe.entry_date}</td>
                        <td className="px-3 py-2 font-semibold whitespace-nowrap">{pe.faculty_code} · {pe.faculty_name}</td>
                        <td className="px-3 py-2">
                          <div className="font-medium">{pe.rule_name} ({pe.source})</div>
                          {pe.reason && <div className="text-[11px] text-slate-600">{pe.reason}</div>}
                          {pe.notice_reference_no && (
                            <div className="text-[10px] font-mono font-semibold text-[#3B4FBF]">
                              Notice: {pe.notice_reference_no}
                              {pe.notice_reply_status ? ` · ${pe.notice_reply_status}` : ""}
                            </div>
                          )}
                        </td>
                        <td className="px-3 py-2 text-[10px] text-slate-700 whitespace-nowrap">
                          <div>By: <strong>{pe.recorded_by_name || "System"}</strong></div>
                          {pe.approved_by_name && (
                            <div className="text-[#4E5A14]">Approved: {pe.approved_by_name}</div>
                          )}
                        </td>
                        <td className="px-3 py-2 font-mono font-bold">+{pe.total_points}</td>
                        <td className="px-3 py-2 whitespace-nowrap">
                          <span
                            className={`px-1.5 py-0.5 rounded-lg text-[10px] font-bold ${
                              pe.status === "ACTIVE"
                                ? "bg-[#F3F5E4] text-[#4E5A14]"
                                : pe.status === "PENDING_APPROVAL"
                                  ? "bg-amber-100 text-amber-950"
                                  : "bg-slate-200 text-slate-700"
                            }`}
                          >
                            {pe.status}
                          </span>
                        </td>
                        <td className="px-3 py-2 text-right whitespace-nowrap">
                          {pe.status === "PENDING_APPROVAL" && (
                            <div className="inline-flex items-center gap-1.5">
                              {pe.notice_reply_status === "OBJECTION_PENDING" ? (
                                <Link
                                  href="/notices"
                                  className="px-2 py-1 rounded-lg bg-[#3B4FBF] text-white text-[10px] font-semibold"
                                >
                                  Review Notice
                                </Link>
                              ) : (
                                <>
                                  <button
                                    type="button"
                                    onClick={() => void handleApprovePenalty(pe.id, false)}
                                    className="px-2 py-1 rounded-lg bg-[#99A637] hover:bg-[#828e2b] text-[#010440] text-[10px] font-bold"
                                  >
                                    Approve
                                  </button>
                                  {!pe.teacher_notice_id && (
                                    <button
                                      type="button"
                                      onClick={() => void handleApprovePenalty(pe.id, true)}
                                      className="px-2 py-1 rounded-lg bg-[#3B4FBF] hover:bg-[#010440] text-white text-[10px] font-semibold"
                                    >
                                      + Notice
                                    </button>
                                  )}
                                </>
                              )}
                              <button
                                type="button"
                                onClick={() => void handleRejectPenalty(pe.id)}
                                className="px-2 py-1 rounded-lg border border-rose-300 bg-rose-50 text-rose-800 text-[10px] font-semibold"
                              >
                                Reject
                              </button>
                            </div>
                          )}
                          {pe.status === "ACTIVE" && (
                            <div className="inline-flex items-center gap-1.5">
                              {!pe.teacher_notice_id && (
                                <button
                                  type="button"
                                  onClick={() => void handleGenerateNoticeForEntry(pe.id)}
                                  className="px-2 py-1 rounded-lg bg-[#3B4FBF] hover:bg-[#010440] text-white text-[10px] font-semibold"
                                >
                                  Generate Notice
                                </button>
                              )}
                              {pe.waive_locked ? (
                                <span
                                  title={pe.waive_lock_reason || "Month sent to CA. Waive is locked."}
                                  className="inline-flex items-center gap-1 px-2 py-1 rounded-lg border border-slate-200 bg-slate-100 text-slate-600 text-[10px] font-semibold cursor-not-allowed"
                                >
                                  <Lock className="w-3 h-3" />
                                  Locked (CA)
                                </span>
                              ) : (
                                <button
                                  type="button"
                                  onClick={() => void handleWaivePenalty(pe.id)}
                                  className="px-2 py-1 rounded-lg border border-slate-200 bg-white text-[11px] font-semibold hover:border-rose-300"
                                >
                                  Waive
                                </button>
                              )}
                            </div>
                          )}
                        </td>
                      </tr>
                    ))}
                    {filteredPenaltyEntries.length === 0 && (
                      <tr>
                        <td colSpan={7} className="px-3 py-6 text-center text-slate-600">
                          {penaltyEntries.length === 0
                            ? `No fault entries recorded for ${billingMonth}.`
                            : "No fault entries match your current search or filter."}
                        </td>
                      </tr>
                    )}
                  </tbody>
                </table>
              </div>
            </div>
          </div>
        )}

        {/* TAB 2B: STAFF FAULT POINTS & CL (SEPARATE FROM TEACHERS; DEFAULT OFF) */}
        {tab === "staff_penalties" && canManageStaffPenalties && (
          <StaffPenaltyPanel billingMonth={billingMonth} />
        )}

        {/* TAB 3: LEAVES & FLOOR COVERAGE */}
        {tab === "leaves" && canAccessLeaves && (
          <div className="space-y-4">
            {/* KPI Strip */}
            <div className="grid grid-cols-2 lg:grid-cols-4 gap-2.5">
              <div className="p-3 rounded-md border border-slate-200 bg-white">
                <div className="text-[11px] font-medium text-slate-600">Leaves Marked</div>
                <div className="mt-1 text-xl font-bold text-[#010440] tabular-nums">{leaves.length}</div>
              </div>
              <div
                className={`p-3 rounded-md border ${
                  pendingLeaves.length > 0 ? "bg-amber-50/70 border-amber-300" : "bg-white border-slate-200"
                }`}
              >
                <div className={`text-[11px] font-medium ${pendingLeaves.length > 0 ? "text-amber-900" : "text-slate-600"}`}>
                  Pending Requests
                </div>
                <div className={`mt-1 text-xl font-bold tabular-nums ${pendingLeaves.length > 0 ? "text-amber-950" : "text-[#010440]"}`}>
                  {pendingLeaves.length}
                </div>
              </div>
              <div
                className={`p-3 rounded-md border ${
                  uncoveredTeacherSlots.length > 0 ? "bg-rose-50/70 border-rose-300" : "bg-white border-slate-200"
                }`}
              >
                <div className={`text-[11px] font-medium ${uncoveredTeacherSlots.length > 0 ? "text-rose-800" : "text-slate-600"}`}>
                  Slots Need Sub
                </div>
                <div className={`mt-1 text-xl font-bold tabular-nums ${uncoveredTeacherSlots.length > 0 ? "text-rose-900" : "text-[#010440]"}`}>
                  {uncoveredTeacherSlots.length}
                </div>
              </div>
              <div
                className={`p-3 rounded-md border ${
                  uncovered.length + uncoveredStaffLeaves.length > 0
                    ? "bg-rose-50/70 border-rose-300"
                    : "bg-white border-slate-200"
                }`}
              >
                <div
                  className={`text-[11px] font-medium ${
                    uncovered.length + uncoveredStaffLeaves.length > 0 ? "text-rose-800" : "text-slate-600"
                  }`}
                >
                  Staff Need Cover
                </div>
                <div
                  className={`mt-1 text-xl font-bold tabular-nums ${
                    uncovered.length + uncoveredStaffLeaves.length > 0 ? "text-rose-900" : "text-[#010440]"
                  }`}
                >
                  {uncovered.length + uncoveredStaffLeaves.length}
                </div>
              </div>
            </div>

            {/* Clean Date & Floor Queue Bar */}
            <div className="card-clean rounded-xl bg-white px-4 py-2.5 flex flex-wrap items-center justify-between gap-2 text-xs">
              <label className="inline-flex items-center gap-2 font-semibold text-[#010440]">
                <span>Date:</span>
                <input
                  type="date"
                  value={leaveDate}
                  onChange={(e) => setLeaveDate(e.target.value)}
                  className="px-2.5 py-1.5 border border-slate-200 rounded-lg bg-[#F6F8FA] focus:bg-white focus:border-[#3B4FBF] outline-none font-mono"
                />
              </label>
              <div className="flex flex-wrap items-center gap-2">
                {userHasPermission(
                  user,
                  "ocs_scheduler",
                  "building_incharge",
                  "user_access_management"
                ) && (
                  <button
                    type="button"
                    onClick={() => setApplyTeacherLeaveOpen(true)}
                    className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-amber-300 bg-amber-50 hover:bg-amber-100 text-amber-950 text-xs font-bold btn-tactile"
                  >
                    <CalendarOff className="w-3.5 h-3.5" />
                    Apply Teacher Leave
                  </button>
                )}
                <Link
                  href="/floor"
                  className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-[#3B4FBF]/35 bg-[#EEF2FF] hover:bg-[#3B4FBF] hover:text-white text-[#010440] text-xs font-semibold btn-tactile"
                >
                  <ShieldAlert className="w-3.5 h-3.5" />
                  Assign Floor Coverage →
                </Link>
              </div>
            </div>

            {pendingLeaves.length > 0 && (
              <div className="card-clean rounded-xl border border-amber-300 bg-amber-50/70 p-4 space-y-2.5 text-xs">
                <div className="font-bold text-amber-950 flex items-center gap-1.5">
                  <ShieldAlert className="w-4 h-4 text-amber-700" />
                  Pending Staff Leave Request(s) — Review Required
                </div>
                {pendingLeaves.map((l) => (
                  <div
                    key={`pending-${l.id}`}
                    className="p-2.5 rounded-lg bg-white border border-amber-200 flex flex-wrap items-center justify-between gap-2"
                  >
                    <div>
                      <span className="font-semibold text-[#010440]">
                        {l.faculty_code ? `${l.faculty_code} · ${l.faculty_name}` : l.user_name}
                      </span>{" "}
                      <span className="text-[11px] text-slate-700">
                        ({l.role_snapshot || l.user_role || "TEACHER"}) · {l.leave_type} ·{" "}
                        {l.scope_label || l.leave_scope || "Full Day"}
                        {l.start_time && l.end_time ? ` (${l.start_time}–${l.end_time})` : ""}
                      </span>
                      {l.reason && <div className="text-[11px] text-slate-700 mt-0.5">Reason: {l.reason}</div>}
                    </div>
                    <div className="flex items-center gap-1.5">
                      <button
                        type="button"
                        onClick={() => void handleLeaveStatus(l.id, "APPROVED")}
                        className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border-0 bg-[#99A637] hover:bg-[#828e2b] text-[#010440] font-bold"
                      >
                        <CheckCircle2 className="w-3.5 h-3.5" />
                        Approve
                      </button>
                      <button
                        type="button"
                        onClick={() => void handleLeaveStatus(l.id, "REJECTED")}
                        className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border border-rose-200 bg-rose-50 hover:bg-rose-100 text-rose-800 font-semibold"
                      >
                        <XCircle className="w-3.5 h-3.5" />
                        Reject
                      </button>
                    </div>
                  </div>
                ))}
              </div>
            )}

            {(uncoveredTeacherSlots.length > 0 || coveredTeacherSlots.length > 0) && (
              <div className="card-clean rounded-xl border border-amber-300 bg-white overflow-hidden text-xs">
                <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-xs font-semibold flex flex-wrap items-center justify-between gap-2">
                  <span>
                    Teacher Leave Slot Substitutions ({uncoveredTeacherSlots.length} Uncovered ·{" "}
                    {coveredTeacherSlots.length} Covered)
                  </span>
                </div>
                <div className="divide-y divide-slate-100">
                  {uncoveredTeacherSlots.map((slot) => {
                    const rowConflict =
                      slotSubConflict && slotSubConflict.slotId === slot.slot_id ? slotSubConflict : null;
                    return (
                    <div
                      key={`uncov-slot-${slot.slot_id}`}
                      className="p-3 bg-rose-50/40 space-y-2"
                    >
                      <div className="flex flex-wrap items-center justify-between gap-2">
                        <div>
                          <div className="font-semibold text-[#010440]">
                            <span className="font-mono">{slot.time_key}</span> · {slot.faculty_code} —{" "}
                            {slot.faculty_name}{" "}
                            <span className="px-1.5 py-0.5 rounded-lg bg-rose-100 text-rose-800 text-[10px] font-bold">
                              ON LEAVE ({slot.leave_type})
                            </span>
                          </div>
                          <div className="text-[11px] text-slate-700 mt-0.5">
                            {slot.campus_code} · {slot.building_code || "Bldg"} · Room {slot.room_no} ·{" "}
                            {slot.batch_display}
                            {slot.subject ? ` · ${slot.subject}` : ""}
                          </div>
                        </div>
                        <div className="flex flex-wrap items-center gap-2">
                          <select
                            aria-label={`Select substitute for ${slot.faculty_code} ${slot.time_key}`}
                            value={slotSubMap[slot.slot_id] || 0}
                            onChange={(e) => {
                              const nextId = Number(e.target.value);
                              setSlotSubMap((prev) => ({ ...prev, [slot.slot_id]: nextId }));
                              if (slotSubConflict?.slotId === slot.slot_id) {
                                setSlotSubConflict(null);
                              }
                            }}
                            className="px-2 py-1 border border-slate-200 rounded-lg bg-white min-w-[190px]"
                          >
                            <option value={0}>Select substitute teacher...</option>
                            {(meta?.faculty || [])
                              .filter((f) => f.id !== slot.faculty_id)
                              .map((f) => (
                                <option key={f.id} value={f.id}>
                                  {f.faculty_code} — {f.name}
                                </option>
                              ))}
                          </select>
                          <button
                            type="button"
                            disabled={slotSubBusyId === slot.slot_id}
                            onClick={() => void handleAssignSlotSubstitute(slot)}
                            className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white font-semibold disabled:opacity-60"
                          >
                            <UserCheck className="w-3.5 h-3.5" />
                            {slotSubBusyId === slot.slot_id ? "Saving..." : "Assign Sub"}
                          </button>
                        </div>
                      </div>
                      {rowConflict && (
                        <SubstituteConflictCard
                          keyPrefix={`gov-subc-${slot.slot_id}`}
                          message={rowConflict.message}
                          clash={rowConflict.clash}
                          canUseOcs={canUseOcsScheduler}
                          canManageDpr={canManageDpr}
                          loadingConflictKey={loadingClashKey}
                          retrying={slotSubBusyId === slot.slot_id}
                          onAdjustConflict={openConflictSlotForAdjust}
                          onRetryAssign={() => void handleAssignSlotSubstitute(slot, rowConflict.substituteId)}
                          onDismiss={() => setSlotSubConflict(null)}
                        />
                      )}
                    </div>
                  );
                  })}
                  {coveredTeacherSlots.map((slot) => (
                    <div
                      key={`cov-slot-${slot.slot_id}`}
                      className="p-3 bg-[#99A637]/10 flex flex-wrap items-center justify-between gap-2"
                    >
                      <div>
                        <div className="font-semibold text-[#010440]">
                          <span className="font-mono">{slot.time_key}</span> · {slot.faculty_code} (On Leave) →{" "}
                          <span className="text-[#3B4FBF]">
                            Covered by {slot.substitute_faculty_code} — {slot.substitute_faculty_name}
                          </span>
                        </div>
                        <div className="text-[11px] text-slate-700">
                          {slot.campus_code} · Room {slot.room_no} · {slot.batch_display}
                        </div>
                      </div>
                      <button
                        type="button"
                        onClick={() => void handleAssignSlotSubstitute(slot, null)}
                        className="px-2 py-1 rounded-lg border border-slate-200 bg-white text-slate-700 text-[11px] font-semibold"
                      >
                        Clear Sub
                      </button>
                    </div>
                  ))}
                </div>
              </div>
            )}

            {uncovered.length > 0 && (
              <div className="card-clean rounded-xl border border-rose-300 bg-rose-50/70 p-4 space-y-2.5 text-xs">
                <div className="font-bold text-rose-900 flex items-center gap-1.5">
                  <AlertTriangle className="w-4 h-4" />
                  Uncovered Floor Manager Leave(s) ({uncovered.length})
                </div>
                {uncovered.map((item) => (
                  <div
                    key={item.leave_id}
                    className="p-2.5 rounded-lg bg-white border border-rose-200 flex flex-wrap items-center justify-between gap-2"
                  >
                    <div>
                      <strong>{item.floor_user_name}</strong> ({item.building_code || "Building"} ·{" "}
                      {item.assigned_floor}) is on leave on <span className="font-mono">{item.leave_date}</span>
                    </div>
                    <span className="px-2 py-0.5 rounded-lg bg-rose-100 text-rose-800 text-[10px] font-bold">
                      Needs Coverage
                    </span>
                  </div>
                ))}
              </div>
            )}

            {uncoveredStaffLeaves.length > 0 && (
              <div className="card-clean rounded-xl border border-rose-300 bg-rose-50/70 p-4 space-y-2.5 text-xs">
                <div className="font-bold text-rose-900 flex items-center gap-1.5">
                  <AlertTriangle className="w-4 h-4" />
                  Uncovered Scheduler / Building Incharge Leave(s) — Backup Delegation
                </div>
                {uncoveredStaffLeaves.map((item) => (
                  <div
                    key={`staff-uncov-${item.leave_id}`}
                    className="p-2.5 rounded-lg bg-white border border-rose-200 flex flex-wrap items-center justify-between gap-2"
                  >
                    <div>
                      <strong>{item.user_name}</strong> ({item.role_label} · {item.campus_code || "Wing"}
                      {item.building_code ? ` · ${item.building_code}` : ""}) on {item.leave_type} on{" "}
                      <span className="font-mono">{item.leave_date}</span>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                      <select
                        aria-label={`Select backup staff for ${item.user_name}`}
                        value={staffReplMap[item.user_id] || 0}
                        onChange={(e) =>
                          setStaffReplMap((prev) => ({ ...prev, [item.user_id]: Number(e.target.value) }))
                        }
                        className="px-2 py-1 border border-slate-200 rounded-lg bg-white"
                      >
                        <option value={0}>Select backup staff...</option>
                        {staffUsers
                          .filter(
                            (su) =>
                              su.id !== item.user_id &&
                              (su.role === "SCHEDULER" || su.role === "BUILDING_INCHARGE")
                          )
                          .map((su) => (
                            <option key={su.id} value={su.id}>
                              {su.name} ({su.role_label} · {su.campus_code || "Wing"})
                            </option>
                          ))}
                      </select>
                      <button
                        type="button"
                        onClick={() => void handleAssignStaffCoverage(item)}
                        className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white font-semibold"
                      >
                        <UserCheck className="w-3.5 h-3.5" />
                        Delegate Cover
                      </button>
                    </div>
                  </div>
                ))}
              </div>
            )}

            <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
              <div className="card-clean rounded-xl bg-white overflow-hidden">
                <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-xs font-semibold">
                  Leaves on {leaveDate} ({leaves.length})
                </div>
                <div className="divide-y divide-slate-100 text-xs">
                  {leaves.map((l) => (
                    <div key={l.id} className="p-3 flex flex-wrap items-center justify-between gap-2">
                      <div>
                        <div className="font-semibold text-[#010440] flex flex-wrap items-center gap-1.5">
                          <span>{l.faculty_code ? `${l.faculty_code} · ${l.faculty_name}` : l.user_name}</span>
                          {l.role_snapshot && (
                            <span className="px-1.5 py-0.5 rounded-lg bg-slate-100 text-slate-700 text-[10px] font-semibold">
                              {l.role_snapshot}
                            </span>
                          )}
                          <span
                            className={`px-1.5 py-0.5 rounded-lg text-[10px] font-bold ${
                              l.status === "APPROVED"
                                ? "bg-emerald-50 text-emerald-800 border border-emerald-200"
                                : l.status === "PENDING"
                                  ? "bg-amber-50 text-amber-800 border border-amber-200"
                                  : "bg-slate-100 text-slate-700"
                            }`}
                          >
                            {l.status}
                          </span>
                        </div>
                        <div className="text-[11px] text-slate-600 mt-0.5">
                          {l.leave_type} · {l.scope_label || l.leave_scope || "Full Day"}
                          {l.start_time && l.end_time ? ` (${l.start_time}–${l.end_time})` : ""} ·{" "}
                          {l.campus_code || ""}
                          {l.replacement_user_name ? ` · Covered by ${l.replacement_user_name}` : ""}
                          {(l.affected_slots_count ?? 0) > 0
                            ? ` · ${l.affected_slots_count} slot(s) (${l.uncovered_slots_count ?? 0} uncovered)`
                            : ""}
                        </div>
                      </div>
                      <div className="flex items-center gap-1.5">
                        {l.status === "PENDING" && (
                          <>
                            <button
                              type="button"
                              onClick={() => void handleLeaveStatus(l.id, "APPROVED")}
                              className="px-2 py-0.5 rounded-lg bg-[#99A637] hover:bg-[#828e2b] text-[#010440] text-[10px] font-bold"
                            >
                              Approve
                            </button>
                            <button
                              type="button"
                              onClick={() => void handleLeaveStatus(l.id, "REJECTED")}
                              className="px-2 py-0.5 rounded-lg bg-rose-100 text-rose-800 text-[10px] font-bold"
                            >
                              Reject
                            </button>
                          </>
                        )}
                        {l.status === "APPROVED" && (
                          <button
                            type="button"
                            onClick={() => void handleLeaveStatus(l.id, "CANCELLED")}
                            className="px-2 py-0.5 rounded-lg border border-slate-200 bg-white text-slate-700 text-[10px] font-semibold"
                          >
                            Cancel
                          </button>
                        )}
                        <span className="font-mono text-[10px] text-slate-500">{l.source}</span>
                      </div>
                    </div>
                  ))}
                  {leaves.length === 0 && (
                    <div className="p-6 text-center text-slate-600">No leaves marked for {leaveDate}.</div>
                  )}
                </div>
              </div>

              <div className="space-y-4">
                <div className="card-clean rounded-xl bg-white overflow-hidden">
                  <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-xs font-semibold">
                    Active Floor Replacements ({overrides.length})
                  </div>
                  <div className="divide-y divide-slate-100 text-xs">
                    {overrides.map((ov) => (
                      <div key={ov.id} className="p-3">
                        <div className="font-semibold text-[#010440]">
                          {ov.replacement_floor_user_name} covering {ov.building_code} ({ov.floor_label})
                        </div>
                        <div className="text-[11px] text-slate-600">
                          For {ov.original_floor_user_name} · Assigned by {ov.assigned_by_name}
                        </div>
                      </div>
                    ))}
                    {overrides.length === 0 && (
                      <div className="p-4 text-center text-slate-600">
                        No floor overrides active for {leaveDate}.
                      </div>
                    )}
                  </div>
                </div>

                <div className="card-clean rounded-xl bg-white overflow-hidden">
                  <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-xs font-semibold">
                    Active Scheduler / Building Cover Delegations ({staffOverrides.length})
                  </div>
                  <div className="divide-y divide-slate-100 text-xs">
                    {staffOverrides.map((ov) => (
                      <div key={`staff-ov-${ov.id}`} className="p-3 flex items-center justify-between gap-2">
                        <div>
                          <div className="font-semibold text-[#010440]">
                            {ov.replacement_user_name} covering {ov.campus_code}
                            {ov.building_code ? ` · ${ov.building_code}` : ""} ({ov.role_type})
                          </div>
                          <div className="text-[11px] text-slate-600">
                            For {ov.original_user_name} · By {ov.assigned_by_name}
                          </div>
                        </div>
                        <button
                          type="button"
                          onClick={() => handleDeactivateStaffCoverage(ov.id, `${ov.replacement_user_name} (${ov.role_type})`)}
                          className="px-2 py-1 rounded-lg border border-slate-200 bg-white text-slate-700 hover:text-rose-700 text-[10px] font-semibold"
                        >
                          Revoke
                        </button>
                      </div>
                    ))}
                    {staffOverrides.length === 0 && (
                      <div className="p-4 text-center text-slate-600">
                        No scheduler / building cover active for {leaveDate}.
                      </div>
                    )}
                  </div>
                </div>
              </div>
            </div>
          </div>
        )}

        {/* TAB 4: SCHEDULER COMPLIANCE */}
        {tab === "compliance" && canAccessCompliance && (
          <div className="space-y-4">
            <div className="grid grid-cols-2 lg:grid-cols-4 gap-2.5">
              <button
                type="button"
                onClick={() => setComplianceFilter("ALL")}
                className={`text-left p-3 rounded-md border bg-white ${
                  complianceFilter === "ALL" ? "border-[#3B4FBF]" : "border-slate-200 hover:border-[#3B4FBF]/45"
                }`}
              >
                <div className="text-[11px] font-medium text-slate-600">Total Logs</div>
                <div className="mt-1 text-xl font-bold text-[#010440] tabular-nums">{complianceLogs.length}</div>
              </button>
              <button
                type="button"
                onClick={() => setComplianceFilter("ON_TIME")}
                className={`text-left p-3 rounded-md border bg-white ${
                  complianceFilter === "ON_TIME" ? "border-[#3B4FBF]" : "border-slate-200 hover:border-[#3B4FBF]/45"
                }`}
              >
                <div className="text-[11px] font-medium text-slate-600">Early / On Time</div>
                <div className="mt-1 text-xl font-bold text-[#495113] tabular-nums">{complianceSummary.onTime}</div>
              </button>
              <button
                type="button"
                onClick={() => setComplianceFilter("LATE")}
                className={`text-left p-3 rounded-md border ${
                  complianceSummary.late > 0
                    ? "bg-amber-50/70 border-amber-300"
                    : "bg-white border-slate-200 hover:border-[#3B4FBF]/45"
                }`}
              >
                <div className={`text-[11px] font-medium ${complianceSummary.late > 0 ? "text-amber-900" : "text-slate-600"}`}>
                  Late Publish
                </div>
                <div className={`mt-1 text-xl font-bold tabular-nums ${complianceSummary.late > 0 ? "text-amber-950" : "text-[#010440]"}`}>
                  {complianceSummary.late}
                </div>
              </button>
              <button
                type="button"
                onClick={() => setComplianceFilter("MISSED_CUTOFF")}
                className={`text-left p-3 rounded-md border ${
                  complianceSummary.missed > 0
                    ? "bg-rose-50/70 border-rose-300"
                    : "bg-white border-slate-200 hover:border-[#3B4FBF]/45"
                }`}
              >
                <div className={`text-[11px] font-medium ${complianceSummary.missed > 0 ? "text-rose-800" : "text-slate-600"}`}>
                  Missed Cutoff
                </div>
                <div className={`mt-1 text-xl font-bold tabular-nums ${complianceSummary.missed > 0 ? "text-rose-900" : "text-[#010440]"}`}>
                  {complianceSummary.missed}
                </div>
              </button>
            </div>

            <div className="card-clean rounded-xl bg-white overflow-hidden">
              <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-xs font-semibold flex flex-wrap items-center justify-between gap-2">
                <span>Scheduler Publish Compliance ({filteredComplianceLogs.length}{filteredComplianceLogs.length !== complianceLogs.length ? ` of ${complianceLogs.length}` : ""})</span>
                <Link href="/reports" className="text-[11px] font-semibold text-[#3B4FBF] hover:underline whitespace-nowrap">
                  All-Wings Report →
                </Link>
              </div>
              <div className="px-4 py-2.5 border-b border-slate-100 bg-white grid grid-cols-2 sm:flex sm:flex-wrap items-center gap-2 text-xs">
                <div className="col-span-2 sm:flex-1 sm:min-w-[220px] relative">
                  <Search className="w-3.5 h-3.5 text-slate-500 absolute left-2.5 top-2" />
                  <input
                    type="text"
                    aria-label="Search compliance logs"
                    value={complianceSearch}
                    onChange={(e) => setComplianceSearch(e.target.value)}
                    placeholder="Search wing, date, event, details..."
                    className="w-full pl-8 pr-2.5 py-1.5 border border-slate-200 rounded-lg bg-[#F6F8FA] focus:bg-white focus:border-[#3B4FBF] outline-none text-[#010440]"
                  />
                </div>
                <select
                  aria-label="Filter compliance status"
                  value={complianceFilter}
                  onChange={(e) => setComplianceFilter(e.target.value as ComplianceFilter)}
                  className="col-span-2 sm:w-auto px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white font-semibold text-[#010440]"
                >
                  <option value="ALL">All Events</option>
                  <option value="ON_TIME">Early / On Time ({complianceSummary.onTime})</option>
                  <option value="LATE">Late ({complianceSummary.late})</option>
                  <option value="MISSED_CUTOFF">Missed Cutoff ({complianceSummary.missed})</option>
                </select>
              </div>
              <div className="overflow-x-auto ocs-scroll">
                <table className="w-full text-xs text-left tabular-nums">
                  <thead className="bg-[#F6F8FA] border-b border-slate-200">
                    <tr>
                      <th scope="col" className="px-3 py-2">Wing</th>
                      <th scope="col" className="px-3 py-2">Schedule Date</th>
                      <th scope="col" className="px-3 py-2">Event</th>
                      <th scope="col" className="px-3 py-2">Cutoff</th>
                      <th scope="col" className="px-3 py-2">Early / Late</th>
                      <th scope="col" className="px-3 py-2">Details</th>
                      <th scope="col" className="px-3 py-2">Timestamp</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {filteredComplianceLogs.map((log) => (
                      <tr key={log.id} className="hover:bg-[#F6F8FA]/60">
                        <td className="px-3 py-2 font-mono font-bold">{log.campus_code}</td>
                        <td className="px-3 py-2 font-mono">{log.schedule_date}</td>
                        <td className="px-3 py-2">
                          <span
                            className={`px-2 py-0.5 rounded-lg text-[10px] font-bold border ${
                              log.event_type === "MISSED_CUTOFF"
                                ? "bg-rose-50 border-rose-200 text-rose-800"
                                : log.submission_status === "EARLY" || log.event_type === "PUBLISHED_ON_TIME"
                                  ? "bg-[#99A637]/15 border-[#99A637]/50 text-[#010440]"
                                  : "bg-amber-50 border-amber-200 text-amber-900"
                            }`}
                          >
                            {log.submission_status || log.event_type}
                          </span>
                        </td>
                        <td className="px-3 py-2 font-mono">{log.cutoff_time}</td>
                        <td className="px-3 py-2 font-mono text-[11px] font-semibold">
                          {log.variance_minutes === null || log.variance_minutes === undefined
                            ? "—"
                            : log.variance_minutes < 0
                              ? `${Math.abs(log.variance_minutes)}m Early`
                              : log.variance_minutes === 0
                                ? "Exact"
                                : `+${log.variance_minutes}m Late`}
                        </td>
                        <td className="px-3 py-2 text-slate-700">{log.details}</td>
                        <td className="px-3 py-2 font-mono text-[11px]">{log.submitted_at_ist || log.occurred_at}</td>
                      </tr>
                    ))}
                    {filteredComplianceLogs.length === 0 && (
                      <tr>
                        <td colSpan={7} className="px-3 py-8 text-center text-slate-600">
                          {complianceLogs.length === 0
                            ? "No publish compliance logs recorded yet."
                            : "No compliance logs match your search or filter."}
                        </td>
                      </tr>
                    )}
                  </tbody>
                </table>
              </div>
            </div>
          </div>
        )}
      </div>

      {/* Crystal-Clear Week-by-Week Plan Topics & Progress Drawer */}
      <SideDrawer
        open={assignMasterPlan !== null}
        onClose={() => setAssignMasterPlan(null)}
        title="Assign Master Plan to Batches & Teachers"
        subtitle={assignMasterPlan ? `${assignMasterPlan.class_label ? `${assignMasterPlan.class_label} · ` : ""}${assignMasterPlan.subject} — ${assignMasterPlan.title}` : ""}
        widthClass="max-w-2xl"
      >
        {assignMasterPlan && (
          <form onSubmit={handleAssignMasterSubmit} className="space-y-3 text-xs">
            <div className="p-2.5 rounded-lg border border-[#3B4FBF]/25 bg-[#EEF2FF]/60 text-[#010440] text-[11px]">
              Clones all <strong>{assignMasterPlan.total_lectures}</strong> lecture(s) into each batch below. Every batch &amp; teacher tracks progress independently inside the Subject Comparison Report.
            </div>
            <div className="space-y-2">
              {assignRows.map((row, idx) => {
                const wingBatches = (meta?.batches || []).filter((b) => b.campus_id === assignMasterPlan.campus_id);
                const wingFac = (meta?.faculty || []).filter(
                  (f) =>
                    f.is_active !== false &&
                    (f.home_campus_id === assignMasterPlan.campus_id ||
                      (f.visible_campus_ids || []).includes(assignMasterPlan.campus_id))
                );
                return (
                  <div key={`ar-${idx}`} className="p-2.5 rounded-lg border border-slate-200 bg-[#F6F8FA] grid grid-cols-1 sm:grid-cols-[1.2fr_1.3fr_0.9fr_auto] gap-2 items-end">
                    <label className="space-y-1">
                      <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Batch *</span>
                      <input
                        type="text"
                        list={`wing-batches-${assignMasterPlan.campus_id}`}
                        required
                        value={row.batch_display}
                        onChange={(e) => setAssignRows((prev) => prev.map((r, i) => i === idx ? { ...r, batch_display: e.target.value } : r))}
                        placeholder="e.g. NEET-A1"
                        className="w-full px-2 py-1.5 border border-slate-300 rounded-lg bg-white"
                      />
                      <datalist id={`wing-batches-${assignMasterPlan.campus_id}`}>
                        {wingBatches.map((b) => (
                          <option key={b.id} value={b.name} />
                        ))}
                      </datalist>
                    </label>
                    <label className="space-y-1">
                      <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Assigned Teacher</span>
                      <select
                        value={row.owner_faculty_id}
                        onChange={(e) => setAssignRows((prev) => prev.map((r, i) => i === idx ? { ...r, owner_faculty_id: e.target.value } : r))}
                        className="w-full px-2 py-1.5 border border-slate-300 rounded-lg bg-white"
                      >
                        <option value="">-- Any / Shared --</option>
                        {wingFac.map((f) => (
                          <option key={f.id} value={f.id}>
                            {f.faculty_code} — {f.name} ({f.subject || "General"})
                          </option>
                        ))}
                      </select>
                    </label>
                    <label className="space-y-1">
                      <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Start Date *</span>
                      <input
                        type="date"
                        required
                        value={row.start_date}
                        onChange={(e) => setAssignRows((prev) => prev.map((r, i) => i === idx ? { ...r, start_date: e.target.value } : r))}
                        className="w-full px-2 py-1.5 border border-slate-300 rounded-lg bg-white tabular-nums"
                      />
                    </label>
                    <button
                      type="button"
                      aria-label={`Remove batch row ${idx + 1}`}
                      disabled={assignRows.length <= 1}
                      onClick={() => setAssignRows((prev) => prev.filter((_, i) => i !== idx))}
                      className="px-2 py-1.5 rounded-lg border border-slate-200 bg-white text-slate-600 hover:text-rose-700 disabled:opacity-40"
                    >
                      ×
                    </button>
                  </div>
                );
              })}
            </div>
            <div className="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-slate-200">
              <button
                type="button"
                onClick={() => setAssignRows((prev) => [...prev, { batch_display: "", owner_faculty_id: "", start_date: assignMasterPlan.start_date || todayIst }])}
                className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-dashed border-[#3B4FBF] text-[#3B4FBF] font-semibold"
              >
                <Plus className="w-3.5 h-3.5" />
                Add Another Batch Row
              </button>
              <button
                type="submit"
                disabled={assignBusy}
                className="px-4 py-1.5 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white font-semibold disabled:opacity-60"
              >
                {assignBusy ? "Assigning..." : `Assign ${assignRows.length} Batch(es)`}
              </button>
            </div>
          </form>
        )}
      </SideDrawer>

      <SideDrawer
        open={addLecturePlan !== null}
        onClose={() => setAddLecturePlan(null)}
        title="Add Lecture to Plan"
        subtitle={addLecturePlan ? `${addLecturePlan.title} (${addLecturePlan.subject})` : ""}
        widthClass="max-w-lg"
      >
        {addLecturePlan && (
          <form onSubmit={handleAppendLectureSubmit} className="space-y-3 text-xs">
            <div className="grid grid-cols-2 gap-2.5">
              <label className="space-y-1">
                <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Week No.</span>
                <input
                  type="number"
                  min={1}
                  max={104}
                  value={addLecWeek}
                  onChange={(e) => setAddLecWeek(e.target.value)}
                  className="w-full px-2.5 py-1.5 border border-slate-300 rounded-lg font-mono"
                />
              </label>
              <label className="space-y-1">
                <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Planned Classes</span>
                <input
                  type="number"
                  min={1}
                  max={30}
                  value={addLecSessions}
                  onChange={(e) => setAddLecSessions(e.target.value)}
                  className="w-full px-2.5 py-1.5 border border-slate-300 rounded-lg font-mono"
                />
              </label>
            </div>
            <label className="space-y-1 block">
              <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Topic Name *</span>
              <input
                type="text"
                required
                value={addLecTopic}
                onChange={(e) => setAddLecTopic(e.target.value)}
                placeholder="e.g. Rotational Dynamics"
                className="w-full px-2.5 py-1.5 border border-slate-300 rounded-lg"
              />
            </label>
            <label className="space-y-1 block">
              <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Subtopic (optional)</span>
              <input
                type="text"
                value={addLecSubtopic}
                onChange={(e) => setAddLecSubtopic(e.target.value)}
                placeholder="e.g. Torque & Angular Momentum"
                className="w-full px-2.5 py-1.5 border border-slate-300 rounded-lg"
              />
            </label>
            {addLecturePlan.is_master_plan && (
              <label className="flex items-center gap-2 cursor-pointer font-semibold text-[#010440]">
                <input
                  type="checkbox"
                  checked={addLecAutoSync}
                  onChange={(e) => setAddLecAutoSync(e.target.checked)}
                />
                <span>Auto-sync this new lecture to all linked active batches (existing progress untouched)</span>
              </label>
            )}
            <div className="flex justify-end pt-2 border-t border-slate-200">
              <button
                type="submit"
                disabled={addLecBusy}
                className="px-4 py-1.5 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white font-semibold disabled:opacity-60"
              >
                {addLecBusy ? "Saving..." : "Add Lecture"}
              </button>
            </div>
          </form>
        )}
      </SideDrawer>

      <SideDrawer
        open={inspectPlanId !== null}
        onClose={() => setInspectPlanId(null)}
        title="Assigned Week / Lecture Topics & Progress"
        subtitle={(() => {
          const pl = [...masterPlans, ...dspPlans].find((p) => p.id === inspectPlanId);
          return pl
            ? `${pl.batch_display} · ${pl.subject} — ${pl.title}${pl.owner_faculty_code ? ` (${pl.owner_faculty_code})` : ""}`
            : "";
        })()}
        widthClass="max-w-3xl"
      >
        {(() => {
          const pl = [...masterPlans, ...dspPlans].find((p) => p.id === inspectPlanId);
          if (!pl) return null;
          const lecs = pl.lectures || [];
          const doneCount = lecs.filter((l) => l.status === "COMPLETED" || (l.completion_pct ?? 0) >= 100).length;
          const runningCount = lecs.filter((l) => l.status !== "COMPLETED" && ((l.completion_pct ?? 0) > 0 || l.status === "IN_PROGRESS")).length;
          const pendingCount = Math.max(0, lecs.length - doneCount - runningCount);
          const overallPct =
            pl.overall_completion_pct ??
            (lecs.length > 0
              ? Math.round(lecs.reduce((a, l) => a + (l.completion_pct ?? 0), 0) / lecs.length)
              : 0);

          const weeksMap = new Map<number, DspPlanLectureDetail[]>();
          for (const l of lecs) {
            const wk = l.week_no || 1;
            const list = weeksMap.get(wk) || [];
            list.push(l);
            weeksMap.set(wk, list);
          }
          const sortedWeeks = Array.from(weeksMap.entries()).sort((a, b) => a[0] - b[0]);

          return (
            <div className="space-y-4 text-xs">
              {/* Simple KPI Summary Strip */}
              <div className="grid grid-cols-2 sm:grid-cols-4 gap-2">
                <div className="p-2.5 rounded-lg bg-[#F6F8FA] border border-slate-200">
                  <div className="text-[10px] font-bold uppercase text-slate-600">Overall</div>
                  <div className="tabular-nums font-bold text-base text-[#010440]">{overallPct}%</div>
                </div>
                <div className="p-2.5 rounded-lg bg-[#99A637]/15 border border-[#99A637]/60">
                  <div className="text-[10px] font-bold uppercase text-[#495113]">Done (100%)</div>
                  <div className="tabular-nums font-bold text-base text-[#495113]">{doneCount}</div>
                </div>
                <div className="p-2.5 rounded-lg bg-[#EEF2FF] border border-[#3B4FBF]/30">
                  <div className="text-[10px] font-bold uppercase text-[#3B4FBF]">Running</div>
                  <div className="tabular-nums font-bold text-base text-[#3B4FBF]">{runningCount}</div>
                </div>
                <div className="p-2.5 rounded-lg bg-white border border-slate-200">
                  <div className="text-[10px] font-bold uppercase text-slate-600">Pending</div>
                  <div className="tabular-nums font-bold text-base text-slate-700">{pendingCount}</div>
                </div>
              </div>

              {/* Filter Pills + Assign Next Plan Action */}
              <div className="flex flex-wrap items-center justify-between gap-2">
                <div className="flex flex-wrap items-center gap-1.5">
                  {(
                    [
                      ["ALL", "All Topics"],
                      ["PENDING", "Pending"],
                      ["RUNNING", "Running"],
                      ["DONE", "Done ✓"],
                    ] as const
                  ).map(([k, lbl]) => (
                    <button
                      key={k}
                      type="button"
                      onClick={() => setTopicFilter(k)}
                      className={`px-2.5 py-1 rounded-lg border text-[11px] font-bold ${
                        topicFilter === k
                          ? "bg-[#3B4FBF] border-[#3B4FBF] text-white"
                          : "bg-white border-slate-200 text-slate-700 hover:border-[#3B4FBF]"
                      }`}
                    >
                      {lbl}
                    </button>
                  ))}
                </div>
                {canCreateDsp && (pl.all_lectures_completed || (lecs.length > 0 && doneCount >= lecs.length)) && (
                  <button
                    type="button"
                    onClick={() => {
                      setInspectPlanId(null);
                      setDspCampusId(pl.campus_id);
                      setDspDrawerInitialMode("BATCH");
                      setDspDrawerOpen(true);
                    }}
                    className="inline-flex items-center gap-1 px-3 py-1 rounded-lg border-0 bg-[#99A637] hover:bg-[#828e2b] text-[#010440] text-[11px] font-bold"
                  >
                    <Plus className="w-3.5 h-3.5" />
                    Plan Complete · Assign Next Plan
                  </button>
                )}
              </div>

              {/* Week-by-Week Lecture Cards */}
              {sortedWeeks.length === 0 ? (
                <div className="p-6 text-center text-slate-600 border border-slate-200 rounded-lg">
                  No lectures added in this plan yet.
                </div>
              ) : (
                sortedWeeks.map(([weekNo, wkLecs]) => {
                  const wkPct = Math.round(
                    wkLecs.reduce((a, l) => a + (l.completion_pct ?? 0), 0) / Math.max(1, wkLecs.length)
                  );
                  const wkDone = wkLecs.filter((l) => l.status === "COMPLETED" || (l.completion_pct ?? 0) >= 100).length;
                  return (
                    <div key={weekNo} className="space-y-2.5">
                      <div className="flex flex-wrap items-center justify-between gap-2 px-3 py-2 rounded-lg bg-[#F6F8FA] border border-slate-200 text-[#010440]">
                        <span className="font-bold">Week {weekNo}</span>
                        <span className="tabular-nums text-[11px]">
                          {wkDone}/{wkLecs.length} Lectures Done · {wkPct}%
                        </span>
                      </div>

                      {wkLecs.map((lec) => {
                        const lPct = lec.completion_pct ?? (lec.status === "COMPLETED" ? 100 : 0);
                        const lDone = lec.status === "COMPLETED" || lPct >= 100;
                        return (
                          <div
                            key={lec.id}
                            className="p-3 rounded-lg border border-slate-200 bg-[#F6F8FA]/50 space-y-2"
                          >
                            <div className="flex flex-wrap items-center justify-between gap-2">
                              <div className="min-w-0">
                                <span className="inline-flex px-2 py-0.5 rounded-lg bg-[#010440] text-white tabular-nums font-bold text-[10px] mr-2">
                                  L{lec.lecture_no}
                                </span>
                                <strong className="text-[#010440]">
                                  {lec.lecture_name || lec.topic_name}
                                </strong>
                                <div className="text-[11px] tabular-nums text-slate-600 mt-0.5">
                                  Planned: {lec.planned_start_date || "—"}
                                  {lec.planned_end_date && lec.planned_end_date !== lec.planned_start_date
                                    ? ` → ${lec.planned_end_date}`
                                    : ""}
                                  {` · Time: ${lec.actual_minutes_spent ?? 0}m / ${lec.planned_minutes ?? pl.default_minutes_per_lecture ?? 80}m`}
                                </div>
                              </div>
                              <div className="flex items-center gap-2 shrink-0">
                                <span
                                  className={`px-2 py-0.5 rounded-lg border tabular-nums text-[11px] font-bold ${
                                    lDone
                                      ? "bg-[#99A637]/20 border-[#99A637] text-[#495113]"
                                      : lPct > 0
                                        ? "bg-[#EEF2FF] border-[#3B4FBF]/40 text-[#3B4FBF]"
                                        : "bg-white border-slate-200 text-slate-600"
                                  }`}
                                >
                                  {lDone ? "100% Done" : lPct > 0 ? `${lPct}% Running` : "Pending"}
                                </span>
                              </div>
                            </div>

                            <div className="h-2 w-full rounded-full bg-white border border-slate-200/80 overflow-hidden">
                              <div
                                className={lDone ? "h-full bg-[#99A637]" : lPct > 0 ? "h-full bg-[#3B4FBF]" : "h-full bg-slate-200"}
                                style={{ width: `${lPct > 0 ? Math.max(6, lPct) : 0}%` }}
                              />
                            </div>

                            <TopicProgressList lecture={lec} filter={topicFilter} />

                            {(lec.session_history || []).length > 0 && (
                              <div className="pt-1">
                                <SessionHistoryStrip
                                  history={lec.session_history}
                                  plannedMinutes={lec.planned_minutes}
                                />
                              </div>
                            )}

                            {(lec.actual_minutes_spent ?? 0) > (lec.planned_minutes ?? pl.default_minutes_per_lecture ?? 80) && (
                              <div className="px-2.5 py-1 rounded-lg bg-rose-50 border border-rose-200 text-[11px] font-bold text-rose-800">
                                Extra Time Taken: +{(lec.actual_minutes_spent ?? 0) - (lec.planned_minutes ?? pl.default_minutes_per_lecture ?? 80)}m over plan ({lec.actual_minutes_spent}m / {lec.planned_minutes ?? pl.default_minutes_per_lecture ?? 80}m)
                              </div>
                            )}

                            {lec.remaining_subtopic && !lDone && (
                              <div className="px-2.5 py-1.5 rounded-lg bg-amber-50 border border-amber-200 text-[11px] text-amber-950">
                                <strong>Remaining for Next Class:</strong> {lec.remaining_subtopic}
                              </div>
                            )}
                          </div>
                        );
                      })}
                    </div>
                  );
                })
              )}
            </div>
          );
        })()}
      </SideDrawer>
      <TeacherLeaveFormDrawer
        open={applyTeacherLeaveOpen}
        onClose={() => setApplyTeacherLeaveOpen(false)}
        initialDate={leaveDate}
        facultyOptions={meta?.faculty || []}
        allowStatusChoice={Boolean(user?.is_super_admin || user?.role === "ADMIN_HEAD")}
        onSuccess={async (message, primaryDate) => {
          setBanner({ type: "ok", text: message });
          if (primaryDate && primaryDate !== leaveDate) {
            setLeaveDate(primaryDate);
          } else {
            await loadActiveTab();
          }
        }}
      />
      {slotDrawerOpen && (
        <SlotFormDrawer
          open={slotDrawerOpen}
          onClose={() => {
            setSlotDrawerOpen(false);
            setEditingSlotForDrawer(null);
            setEditingDprTaskForDrawer(null);
            setEditingDateOverride(null);
          }}
          meta={meta}
          scheduleDate={editingDateOverride || leaveDate}
          user={user}
          editingSlot={editingSlotForDrawer}
          editingDprTask={editingDprTaskForDrawer}
          hideGridNavigation
          wingTimeSlots={meta?.wing_time_slots || []}
          onSaved={async (msg) => {
            setBanner({ type: "ok", text: msg });
            await loadActiveTab();
          }}
        />
      )}
      <PromptConfirmDialog config={promptDialog} onClose={() => setPromptDialog(null)} />
    </AppShell>
  );
}
