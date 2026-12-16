"use client";

import React, { useCallback, useEffect, useState } from "react";
import {
  AlertTriangle,
  BookOpen,
  Cake,
  CalendarOff,
  CheckCircle2,
  ClipboardCheck,
  Plus,
  RefreshCw,
  Scale,
  ShieldAlert,
  UserCheck,
  XCircle,
} from "lucide-react";
import { AppShell } from "@/components/AppShell";
import { LoadingState } from "@/components/LoadingState";
import { ApiError, apiRequest, downloadClNoticePdf } from "@/lib/api";
import { getTodayIstYmd } from "@/lib/dateIst";
import { useAuthGuard, userHasPermission } from "@/lib/useAuthGuard";
import type {
  BootstrapData,
  LeaveScopeType,
  PenaltyEntryItem,
  StaffCoverageOverrideItem,
  UncoveredStaffLeaveItem,
  UncoveredTeacherSlotItem,
} from "@/lib/types";

interface DspDraftRow {
  week_no: number;
  lecture_no: number;
  topic_name: string;
  subtopic: string;
  planned_sessions: number;
  planned_minutes: number;
}

interface DspPlanItem {
  id: number;
  campus_id: number;
  campus_code?: string;
  batch_display: string;
  subject: string;
  title: string;
  owner_faculty_id?: number | null;
  owner_faculty_code?: string | null;
  owner_faculty_name?: string | null;
  default_minutes_per_lecture?: number;
  start_date: string;
  total_lectures: number;
  completed_lectures?: number;
  planned_minutes?: number;
  actual_minutes?: number;
  flagged_lectures?: number;
  status: string;
  uploaded_by_name?: string | null;
  submitted_by_faculty_code?: string | null;
  submitted_by_faculty_name?: string | null;
  approved_by_name?: string | null;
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
  leave_shifted_days: number;
  lag_lectures: number;
  status: string;
}

interface PenaltyRuleItem {
  id: number;
  code: string;
  name: string;
  category: string;
  default_points: number;
  is_automated: boolean;
  is_active: boolean;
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
  actor_name?: string | null;
  details?: string | null;
  occurred_at: string;
}

interface BirthdayItem {
  id: string;
  kind: string;
  name: string;
  code?: string | null;
  role: string;
  campus_code?: string | null;
  birth_day_label: string;
  days_away: number;
  is_today: boolean;
}

type GovTab = "dsp" | "penalties" | "leaves" | "compliance" | "birthdays";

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
  const canCreateDsp = user ? userHasPermission(user, "ocs_scheduler", "user_access_management") : false;
  const canAccessLeaves = user
    ? userHasPermission(user, "ocs_scheduler", "building_incharge", "user_access_management", "reports_all_faculty")
    : false;

  const [tab, setTab] = useState<GovTab>("dsp");
  const [meta, setMeta] = useState<BootstrapData | null>(null);
  const [busy, setBusy] = useState(false);
  const [banner, setBanner] = useState<{ type: "ok" | "err"; text: string } | null>(null);

  const todayIst = getTodayIstYmd();
  const [billingMonth, setBillingMonth] = useState(todayIst.slice(0, 7));
  const [leaveDate, setLeaveDate] = useState(todayIst);

  // DSP state
  const [dspPlans, setDspPlans] = useState<DspPlanItem[]>([]);
  const [dspAdherence, setDspAdherence] = useState<DspAdherenceItem[]>([]);
  const [dspCampusId, setDspCampusId] = useState<number>(0);
  const [dspOwnerFacultyId, setDspOwnerFacultyId] = useState<string>("");
  const [dspBatchDisplay, setDspBatchDisplay] = useState("");
  const [dspSubject, setDspSubject] = useState("");
  const [dspTitle, setDspTitle] = useState("");
  const [dspStartDate, setDspStartDate] = useState(todayIst);
  const [dspDefaultMins, setDspDefaultMins] = useState("80");
  const [dspInputMode, setDspInputMode] = useState<"grid" | "paste">("grid");
  const [dspRawText, setDspRawText] = useState("");
  const [dspRows, setDspRows] = useState<DspDraftRow[]>([
    { week_no: 1, lecture_no: 1, topic_name: "", subtopic: "", planned_sessions: 1, planned_minutes: 80 },
    { week_no: 1, lecture_no: 2, topic_name: "", subtopic: "", planned_sessions: 1, planned_minutes: 80 },
  ]);
  const [calendarDays, setCalendarDays] = useState<
    Array<{ id: number; calendar_date: string; campus_code: string; day_type: string; title: string }>
  >([]);
  const [calDate, setCalDate] = useState(todayIst);
  const [calType, setCalType] = useState<"HOLIDAY" | "EXAM_DAY" | "EVENT" | "WORKING_OVERRIDE">("HOLIDAY");
  const [calTitle, setCalTitle] = useState("");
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
  const [penaltyRules, setPenaltyRules] = useState<PenaltyRuleItem[]>([]);
  const [penaltyEntries, setPenaltyEntries] = useState<PenaltyEntryItem[]>([]);
  const [monthlyLedgers, setMonthlyLedgers] = useState<MonthlyLedgerItem[]>([]);
  const [penFacultyId, setPenFacultyId] = useState<number>(0);
  const [penRuleId, setPenRuleId] = useState<number>(0);
  const [penQty, setPenQty] = useState("1");
  const [penDate, setPenDate] = useState(todayIst);
  const [penReason, setPenReason] = useState("");
  const [dispatchNotices, setDispatchNotices] = useState(false);

  // Leaves & Coverage state
  const [leaves, setLeaves] = useState<LeaveItem[]>([]);
  const [uncovered, setUncovered] = useState<UncoveredFloorItem[]>([]);
  const [overrides, setOverrides] = useState<FloorCoverageOverrideItem[]>([]);
  const [floorIncharges, setFloorIncharges] = useState<FloorInchargeOption[]>([]);
  const [uncoveredStaffLeaves, setUncoveredStaffLeaves] = useState<UncoveredStaffLeaveItem[]>([]);
  const [uncoveredTeacherSlots, setUncoveredTeacherSlots] = useState<UncoveredTeacherSlotItem[]>([]);
  const [coveredTeacherSlots, setCoveredTeacherSlots] = useState<UncoveredTeacherSlotItem[]>([]);
  const [staffOverrides, setStaffOverrides] = useState<StaffCoverageOverrideItem[]>([]);
  const [staffUsers, setStaffUsers] = useState<StaffUserOption[]>([]);
  const [leaveKind, setLeaveKind] = useState<"FACULTY" | "FLOOR" | "STAFF">("FACULTY");
  const [leaveToDate, setLeaveToDate] = useState(todayIst);
  const [leaveScope, setLeaveScope] = useState<LeaveScopeType>("FULL_DAY");
  const [leaveStartTime, setLeaveStartTime] = useState("08:00");
  const [leaveEndTime, setLeaveEndTime] = useState("13:00");
  const [leaveFacultyId, setLeaveFacultyId] = useState<number>(0);
  const [leaveFloorUserId, setLeaveFloorUserId] = useState<number>(0);
  const [leaveStaffUserId, setLeaveStaffUserId] = useState<number>(0);
  const [leaveType, setLeaveType] = useState("CL");
  const [leaveReason, setLeaveReason] = useState("");
  const [replMap, setReplMap] = useState<Record<number, number>>({});
  const [staffReplMap, setStaffReplMap] = useState<Record<number, number>>({});
  const [slotSubMap, setSlotSubMap] = useState<Record<number, number>>({});

  // Compliance & Birthdays
  const [complianceLogs, setComplianceLogs] = useState<ComplianceLogItem[]>([]);
  const [birthdays, setBirthdays] = useState<BirthdayItem[]>([]);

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

  const loadActiveTab = useCallback(async () => {
    if (!user) return;
    setBusy(true);
    try {
      if (tab === "dsp") {
        const [res, calRes, crRes] = await Promise.all([
          apiRequest<{
            success: boolean;
            data: { plans: DspPlanItem[]; adherence: DspAdherenceItem[] };
          }>("/governance/dsp"),
          apiRequest<{
            success: boolean;
            data: Array<{ id: number; calendar_date: string; campus_code: string; day_type: string; title: string }>;
          }>("/governance/calendar-days"),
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
        setDspPlans(res.data.plans || []);
        setDspAdherence(res.data.adherence || []);
        setCalendarDays(calRes.data || []);
        setDspChangeReqs(crRes.data || []);
      } else if (tab === "penalties" && canManagePenalties) {
        const res = await apiRequest<{
          success: boolean;
          data: {
            rules: PenaltyRuleItem[];
            entries: PenaltyEntryItem[];
            monthly_ledgers: MonthlyLedgerItem[];
          };
        }>(`/governance/penalties?billing_month=${encodeURIComponent(billingMonth)}`);
        setPenaltyRules(res.data.rules || []);
        setPenaltyEntries(res.data.entries || []);
        setMonthlyLedgers(res.data.monthly_ledgers || []);
        if (!penRuleId && res.data.rules?.length) {
          setPenRuleId(res.data.rules[0].id);
        }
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
        setFloorIncharges(covRes.data.floor_incharges || []);
        setUncoveredStaffLeaves(lvRes.data.uncovered_staff_leaves || []);
        setUncoveredTeacherSlots(lvRes.data.uncovered_teacher_slots || []);
        setCoveredTeacherSlots(lvRes.data.covered_teacher_slots || []);
        setStaffOverrides(lvRes.data.staff_overrides || []);
        setStaffUsers(lvRes.data.staff_users || []);
      } else if (tab === "compliance") {
        const res = await apiRequest<{ success: boolean; data: ComplianceLogItem[] }>(
          "/governance/scheduler-compliance"
        );
        setComplianceLogs(res.data || []);
      } else if (tab === "birthdays") {
        const res = await apiRequest<{ success: boolean; data: { items: BirthdayItem[] } }>(
          "/governance/birthdays"
        );
        setBirthdays(res.data.items || []);
      }
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to load governance data.",
      });
    } finally {
      setBusy(false);
    }
  }, [user, tab, canManagePenalties, canAccessLeaves, billingMonth, leaveDate, penRuleId]);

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

  function parseLinesToGrid() {
    const defMin = Math.max(20, Math.min(240, Number(dspDefaultMins) || 80));
    const parsed: DspDraftRow[] = [];
    let autoNo = 1;
    for (const line of dspRawText.split(/\r\n|\r|\n/)) {
      const t = line.trim();
      if (!t || t.startsWith("#")) continue;
      const parts = t.split(t.includes("|") ? "|" : ",").map((s) => s.trim());
      if (parts.length < 2) continue;
      const isNum = /^\d+$/.test(parts[0]);
      const lecNo = isNum ? Number(parts[0]) : autoNo;
      const topic = isNum ? parts[1] || "" : parts[0];
      const subtopic = isNum ? parts[2] || "" : parts[1] || "";
      const sess = Math.max(1, Number((isNum ? parts[3] : parts[2])?.replace(/\D+/g, "") || "1") || 1);
      const minsRaw = (isNum ? parts[4] : parts[3])?.replace(/\D+/g, "") || "";
      const wkRaw = (isNum ? parts[5] : parts[4])?.replace(/\D+/g, "") || "";
      if (!topic) continue;
      parsed.push({
        week_no: wkRaw ? Math.max(1, Number(wkRaw)) : Math.max(1, Math.ceil(autoNo / 6)),
        lecture_no: lecNo,
        topic_name: topic,
        subtopic,
        planned_sessions: sess,
        planned_minutes: minsRaw ? Math.max(20, Math.min(600, Number(minsRaw))) : sess * defMin,
      });
      autoNo = Math.max(autoNo + 1, lecNo + 1);
    }
    if (parsed.length === 0) {
      setBanner({ type: "err", text: "No valid lines found. Format: LecNo | Topic | Subtopic | Sessions | Minutes | Week" });
      return;
    }
    setDspRows(parsed);
    setDspInputMode("grid");
    setBanner({ type: "ok", text: `Loaded ${parsed.length} row(s) into the week plan grid. Review & click Save DSP Plan.` });
  }

  async function handleCreateDsp(e: React.FormEvent) {
    e.preventDefault();
    setBanner(null);
    const defMin = Math.max(20, Math.min(240, Number(dspDefaultMins) || 80));
    const gridLectures = dspRows
      .filter((r) => r.topic_name.trim().length > 0)
      .map((r) => ({
        lecture_no: Math.max(1, Number(r.lecture_no) || 1),
        week_no: Math.max(1, Number(r.week_no) || 1),
        topic_name: r.topic_name.trim(),
        subtopic: r.subtopic.trim() || null,
        planned_sessions: Math.max(1, Number(r.planned_sessions) || 1),
        topic_planned_days: Math.max(1, Number(r.planned_sessions) || 1),
        planned_minutes: Math.max(20, Number(r.planned_minutes) || defMin),
      }));

    if (dspInputMode === "grid" && gridLectures.length === 0) {
      setBanner({ type: "err", text: "Please fill at least one lecture row with a Topic." });
      return;
    }

    try {
      const res = await apiRequest<{ message?: string }>("/governance/dsp", {
        method: "POST",
        body: JSON.stringify({
          campus_id: dspCampusId,
          owner_faculty_id: dspOwnerFacultyId ? Number(dspOwnerFacultyId) : null,
          batch_display: dspBatchDisplay,
          subject: dspSubject,
          title: dspTitle,
          start_date: dspStartDate,
          default_minutes_per_lecture: defMin,
          ...(dspInputMode === "grid" ? { lectures: gridLectures } : { raw_text: dspRawText }),
        }),
      });
      setDspOwnerFacultyId("");
      setDspBatchDisplay("");
      setDspSubject("");
      setDspTitle("");
      setDspRawText("");
      setDspRows([
        { week_no: 1, lecture_no: 1, topic_name: "", subtopic: "", planned_sessions: 1, planned_minutes: defMin },
        { week_no: 1, lecture_no: 2, topic_name: "", subtopic: "", planned_sessions: 1, planned_minutes: defMin },
      ]);
      setBanner({ type: "ok", text: res.message || "Master Lecture Plan (DSP) created." });
      await loadActiveTab();
    } catch (err) {
      setBanner({ type: "err", text: err instanceof ApiError ? err.message : "Failed to create DSP plan." });
    }
  }

  async function handleArchiveDsp(planId: number) {
    try {
      const res = await apiRequest<{ message?: string }>(`/governance/dsp/${planId}/archive`, {
        method: "PUT",
      });
      setBanner({ type: "ok", text: res.message || "Plan archived." });
      await loadActiveTab();
    } catch (err) {
      setBanner({ type: "err", text: err instanceof ApiError ? err.message : "Archive failed." });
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

  async function handleSendMonthToCa() {
    setBanner(null);
    try {
      const res = await apiRequest<{ message?: string }>("/governance/penalties/send-to-ca", {
        method: "POST",
        body: JSON.stringify({
          billing_month: billingMonth,
          dispatch_notices: dispatchNotices,
        }),
      });
      setBanner({ type: "ok", text: res.message || `Sent ${billingMonth} statements to CA.` });
      await loadActiveTab();
    } catch (err) {
      setBanner({ type: "err", text: err instanceof ApiError ? err.message : "Failed to send to CA." });
    }
  }

  async function handleRecordPenalty(e: React.FormEvent) {
    e.preventDefault();
    if (!penFacultyId || !penRuleId) return;
    setBanner(null);
    try {
      const res = await apiRequest<{ message?: string }>("/governance/penalties", {
        method: "POST",
        body: JSON.stringify({
          faculty_id: penFacultyId,
          penalty_rule_id: penRuleId,
          quantity: Number(penQty || 1),
          entry_date: penDate,
          reason: penReason || null,
        }),
      });
      setPenReason("");
      setPenQty("1");
      setBanner({ type: "ok", text: res.message || "Fault point recorded." });
      await loadActiveTab();
    } catch (err) {
      setBanner({ type: "err", text: err instanceof ApiError ? err.message : "Failed to record fault." });
    }
  }

  async function handleWaivePenalty(entryId: number) {
    const reason = window.prompt("Enter reason for waiving this fault entry (retained in audit trail):");
    if (!reason || reason.trim().length < 3) return;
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

  async function handleStoreLeave(e: React.FormEvent) {
    e.preventDefault();
    setBanner(null);
    const selectedUserId = leaveKind === "FLOOR" ? leaveFloorUserId : leaveStaffUserId;
    if (leaveKind === "FACULTY" && !leaveFacultyId) {
      setBanner({ type: "err", text: "Select a teacher/faculty first." });
      return;
    }
    if (leaveKind !== "FACULTY" && !selectedUserId) {
      setBanner({ type: "err", text: "Select a staff member first." });
      return;
    }
    try {
      const baseScope: Record<string, unknown> = {
        from_date: leaveDate,
        to_date: leaveToDate && leaveToDate >= leaveDate ? leaveToDate : leaveDate,
        leave_type: leaveType,
        leave_scope: leaveScope,
        reason: leaveReason || null,
      };
      if (leaveScope === "CUSTOM_WINDOW") {
        baseScope.start_time = leaveStartTime;
        baseScope.end_time = leaveEndTime;
      }
      const payload =
        leaveKind === "FACULTY"
          ? { ...baseScope, faculty_id: leaveFacultyId }
          : { ...baseScope, user_id: selectedUserId };
      const res = await apiRequest<{ message?: string }>("/governance/leaves", {
        method: "POST",
        body: JSON.stringify(payload),
      });
      setLeaveReason("");
      setBanner({ type: "ok", text: res.message || "Leave recorded." });
      await loadActiveTab();
    } catch (err) {
      setBanner({ type: "err", text: err instanceof ApiError ? err.message : "Failed to mark leave." });
    }
  }

  async function handleLeaveStatus(leaveId: number, status: "APPROVED" | "REJECTED" | "CANCELLED") {
    let decisionNote: string | null = null;
    if (status === "REJECTED") {
      const note = window.prompt("Optional note for rejecting this leave request:", "");
      if (note === null) return;
      decisionNote = note.trim() || null;
    }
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

  async function handleAssignSlotSubstitute(slot: UncoveredTeacherSlotItem, substituteIdOverride?: number | null, allowClash = false) {
    const chosenId = substituteIdOverride !== undefined ? substituteIdOverride : (slotSubMap[slot.slot_id] ?? null);
    if (chosenId === 0) {
      setBanner({ type: "err", text: "Select a substitute teacher first." });
      return;
    }
    setBanner(null);
    try {
      const res = await apiRequest<{ message?: string }>(`/ocs/slots/${slot.slot_id}/assign-substitute`, {
        method: "POST",
        body: JSON.stringify({ substitute_faculty_id: chosenId, allow_clash: allowClash }),
      });
      setBanner({ type: "ok", text: res.message || "Substitute assignment updated." });
      await loadActiveTab();
    } catch (err) {
      if (err instanceof ApiError && err.status === 409 && !allowClash) {
        if (window.confirm(`${err.message}\n\nAssign anyway and log clash?`)) {
          await handleAssignSlotSubstitute(slot, chosenId, true);
        }
        return;
      }
      setBanner({ type: "err", text: err instanceof ApiError ? err.message : "Failed to assign substitute." });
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

  async function handleDeactivateStaffCoverage(overrideId: number) {
    setBanner(null);
    try {
      const res = await apiRequest<{ message?: string }>(`/governance/staff-coverage/${overrideId}/deactivate`, {
        method: "POST",
      });
      setBanner({ type: "ok", text: res.message || "Staff coverage deactivated." });
      await loadActiveTab();
    } catch (err) {
      setBanner({ type: "err", text: err instanceof ApiError ? err.message : "Failed to deactivate coverage." });
    }
  }

  async function handleAssignReplacement(item: UncoveredFloorItem) {
    const replacementId = replMap[item.floor_user_id];
    if (!replacementId || !item.building_id) {
      setBanner({ type: "err", text: "Select a replacement Floor Incharge first." });
      return;
    }
    try {
      const res = await apiRequest<{ message?: string }>("/governance/floor-coverage", {
        method: "POST",
        body: JSON.stringify({
          coverage_date: item.leave_date,
          building_id: item.building_id,
          floor_label: item.assigned_floor || "ALL",
          original_floor_user_id: item.floor_user_id,
          replacement_floor_user_id: replacementId,
        }),
      });
      setBanner({ type: "ok", text: res.message || "Floor replacement assigned." });
      await loadActiveTab();
    } catch (err) {
      setBanner({ type: "err", text: err instanceof ApiError ? err.message : "Replacement assignment failed." });
    }
  }

  async function handleFlagUncovered() {
    try {
      const res = await apiRequest<{ message?: string }>("/governance/floor-coverage/flag-uncovered", {
        method: "POST",
        body: JSON.stringify({ date: leaveDate }),
      });
      setBanner({ type: "ok", text: res.message || "Checked uncovered floor leaves." });
    } catch (err) {
      setBanner({ type: "err", text: err instanceof ApiError ? err.message : "Alert trigger failed." });
    }
  }

  if (loading || !user) {
    return <LoadingState label="Loading Governance & DSP Hub..." />;
  }

  const tabs: Array<{ id: GovTab; label: string; icon: React.ReactNode; show: boolean }> = [
    { id: "dsp", label: "DSP Plans", icon: <BookOpen className="w-3.5 h-3.5" />, show: true },
    {
      id: "penalties",
      label: "Penalty & CL Ledger",
      icon: <Scale className="w-3.5 h-3.5" />,
      show: canManagePenalties,
    },
    {
      id: "leaves",
      label: "Leaves & Floor Coverage",
      icon: <CalendarOff className="w-3.5 h-3.5" />,
      show: canAccessLeaves,
    },
    {
      id: "compliance",
      label: "Scheduler Compliance",
      icon: <ClipboardCheck className="w-3.5 h-3.5" />,
      show: true,
    },
    { id: "birthdays", label: "Birthdays", icon: <Cake className="w-3.5 h-3.5" />, show: true },
  ];

  return (
    <AppShell
      user={user}
      title="Governance, DSP & Penalty Hub"
      subtitle="Detailed Study Plans, Negative-Only Fault Ledger (9 pts = 0.5 CL), Leave Locks, Floor Coverage & Publish Compliance"
      headerActions={
        <button
          type="button"
          onClick={() => void loadActiveTab()}
          className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] border border-slate-200 bg-white hover:border-[#3B4FBF]/45 text-xs font-semibold text-[#010440] btn-tactile"
        >
          <RefreshCw className={`w-3.5 h-3.5 ${busy ? "animate-spin" : ""}`} />
          Refresh
        </button>
      }
    >
      <div className="w-full space-y-4">
        <div className="flex flex-wrap gap-1.5">
          {tabs
            .filter((t) => t.show)
            .map((t) => (
              <button
                key={t.id}
                type="button"
                onClick={() => setTab(t.id)}
                className={`inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] border text-xs font-semibold btn-tactile ${
                  tab === t.id
                    ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                    : "bg-white text-[#010440] border-slate-200 hover:border-[#3B4FBF]/45"
                }`}
              >
                {t.icon}
                {t.label}
              </button>
            ))}
        </div>

        {banner && (
          <div
            className={`px-3.5 py-2.5 rounded-[4px] border text-xs font-semibold flex items-center gap-2 ${
              banner.type === "ok"
                ? "bg-[#99A637]/15 border-[#99A637] text-[#010440]"
                : "bg-rose-50 border-rose-200 text-rose-800"
            }`}
          >
            {banner.type === "ok" ? (
              <CheckCircle2 className="w-4 h-4 shrink-0 text-[#495113]" />
            ) : (
              <AlertTriangle className="w-4 h-4 shrink-0 text-rose-700" />
            )}
            <span>{banner.text}</span>
          </div>
        )}

        {/* TAB 1: DSP PLANS */}
        {tab === "dsp" && (
          <div className="space-y-4">
            {canCreateDsp && (
              <form onSubmit={handleCreateDsp} className="card-clean rounded-md bg-white overflow-hidden">
                <div className="px-4 py-2.5 bg-[#010440] text-white text-xs font-semibold flex flex-wrap items-center justify-between gap-2">
                  <span>Create Master Lecture Plan (Week-wise DSP)</span>
                  <span className="text-[10px] text-[#CCD3D9]">
                    Assign Teacher · Set Allotted Time per Topic · Auto-Verify vs EOD &amp; DPR
                  </span>
                </div>
                <div className="p-4 space-y-3 text-xs">
                  <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2.5">
                    <label className="space-y-1">
                      <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Wing</span>
                      <select
                        value={dspCampusId}
                        onChange={(e) => {
                          setDspCampusId(Number(e.target.value));
                          setDspOwnerFacultyId("");
                        }}
                        required
                        className="w-full px-2 py-1.5 border border-slate-200 rounded-[4px] bg-white"
                      >
                        {(meta?.campuses || []).map((c) => (
                          <option key={c.id} value={c.id}>
                            {c.code} — {c.name}
                          </option>
                        ))}
                      </select>
                    </label>
                    <label className="space-y-1">
                      <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                        Assigned Teacher
                      </span>
                      <select
                        value={dspOwnerFacultyId}
                        onChange={(e) => {
                          setDspOwnerFacultyId(e.target.value);
                          const f = (meta?.faculty || []).find((x) => String(x.id) === e.target.value);
                          if (f?.subject && !dspSubject.trim()) {
                            setDspSubject(f.subject);
                          }
                        }}
                        className="w-full px-2 py-1.5 border border-slate-200 rounded-[4px] bg-white"
                      >
                        <option value="">Any / Subject Teacher</option>
                        {(meta?.faculty || [])
                          .filter(
                            (f) =>
                              f.is_active !== false &&
                              (dspCampusId <= 0 ||
                                f.home_campus_id === dspCampusId ||
                                (f.visible_campus_ids || []).includes(dspCampusId))
                          )
                          .map((f) => (
                            <option key={f.id} value={f.id}>
                              {f.faculty_code} — {f.name}
                              {f.subject ? ` (${f.subject})` : ""}
                            </option>
                          ))}
                      </select>
                    </label>
                    <label className="space-y-1">
                      <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Batch</span>
                      <input
                        type="text"
                        list="dsp-batch-options"
                        required
                        value={dspBatchDisplay}
                        onChange={(e) => setDspBatchDisplay(e.target.value)}
                        placeholder="NEET-A1"
                        className="w-full px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white"
                      />
                      <datalist id="dsp-batch-options">
                        {(meta?.batches || [])
                          .filter((b) => dspCampusId <= 0 || b.campus_id === dspCampusId)
                          .map((b) => (
                            <option key={b.id} value={b.name} />
                          ))}
                      </datalist>
                    </label>
                    <label className="space-y-1">
                      <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Subject</span>
                      <input
                        type="text"
                        required
                        value={dspSubject}
                        onChange={(e) => setDspSubject(e.target.value)}
                        placeholder="Physics"
                        className="w-full px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white"
                      />
                    </label>
                  </div>

                  <div className="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
                    <label className="space-y-1 sm:col-span-1">
                      <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Plan Title</span>
                      <input
                        type="text"
                        required
                        value={dspTitle}
                        onChange={(e) => setDspTitle(e.target.value)}
                        placeholder="Mechanics DSP Q4"
                        className="w-full px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white"
                      />
                    </label>
                    <label className="space-y-1">
                      <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Start Date</span>
                      <input
                        type="date"
                        required
                        value={dspStartDate}
                        onChange={(e) => setDspStartDate(e.target.value)}
                        className="w-full px-2 py-1.5 border border-slate-200 rounded-[4px] bg-white font-mono"
                      />
                    </label>
                    <label className="space-y-1">
                      <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                        Default Min / Session
                      </span>
                      <input
                        type="number"
                        min={20}
                        max={240}
                        step={5}
                        value={dspDefaultMins}
                        onChange={(e) => setDspDefaultMins(e.target.value)}
                        className="w-full px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white font-mono"
                      />
                    </label>
                  </div>

                  <div className="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-slate-100">
                    <div className="inline-flex rounded-[4px] border border-slate-200 overflow-hidden">
                      <button
                        type="button"
                        onClick={() => setDspInputMode("grid")}
                        className={`px-3 py-1 text-[11px] font-semibold ${
                          dspInputMode === "grid"
                            ? "bg-[#010440] text-white"
                            : "bg-white text-slate-600 hover:bg-[#F6F8FA]"
                        }`}
                      >
                        Week Plan Table ({dspRows.length})
                      </button>
                      <button
                        type="button"
                        onClick={() => setDspInputMode("paste")}
                        className={`px-3 py-1 text-[11px] font-semibold ${
                          dspInputMode === "paste"
                            ? "bg-[#010440] text-white"
                            : "bg-white text-slate-600 hover:bg-[#F6F8FA]"
                        }`}
                      >
                        Paste Bulk Lines
                      </button>
                    </div>
                    {dspInputMode === "grid" && (
                      <button
                        type="button"
                        onClick={() => {
                          const defMin = Math.max(20, Math.min(240, Number(dspDefaultMins) || 80));
                          const nextLec =
                            dspRows.length > 0
                              ? Math.max(...dspRows.map((r) => Number(r.lecture_no) || 0)) + 1
                              : 1;
                          const lastWk =
                            dspRows.length > 0 ? Math.max(1, Number(dspRows[dspRows.length - 1].week_no) || 1) : 1;
                          setDspRows((prev) => [
                            ...prev,
                            {
                              week_no: lastWk,
                              lecture_no: nextLec,
                              topic_name: "",
                              subtopic: "",
                              planned_sessions: 1,
                              planned_minutes: defMin,
                            },
                          ]);
                        }}
                        className="inline-flex items-center gap-1 px-2.5 py-1 rounded-[4px] border border-slate-200 bg-white hover:border-[#3B4FBF]/45 text-[11px] font-semibold text-[#010440]"
                      >
                        <Plus className="w-3 h-3 text-[#3B4FBF]" />
                        Add Lecture Row
                      </button>
                    )}
                  </div>

                  {dspInputMode === "grid" ? (
                    <div className="overflow-x-auto ocs-scroll border border-slate-200 rounded-[4px]">
                      <table className="w-full min-w-[680px] text-xs text-left tabular-nums">
                        <thead className="bg-[#F6F8FA] text-[#010440] border-b border-slate-200 text-[11px]">
                          <tr>
                            <th className="px-2 py-1.5 w-16">Week</th>
                            <th className="px-2 py-1.5 w-16">Lec #</th>
                            <th className="px-2 py-1.5">Topic</th>
                            <th className="px-2 py-1.5">Subtopic</th>
                            <th className="px-2 py-1.5 w-24">Sessions</th>
                            <th className="px-2 py-1.5 w-28">Allotted Min</th>
                            <th className="px-2 py-1.5 w-10" />
                          </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                          {dspRows.map((row, idx) => (
                            <tr key={idx}>
                              <td className="px-2 py-1.5">
                                <input
                                  type="number"
                                  min={1}
                                  max={104}
                                  value={row.week_no}
                                  onChange={(e) => {
                                    const v = Math.max(1, Number(e.target.value) || 1);
                                    setDspRows((prev) =>
                                      prev.map((r, i) => (i === idx ? { ...r, week_no: v } : r))
                                    );
                                  }}
                                  className="w-full px-1.5 py-1 border border-slate-200 rounded-[4px] font-mono bg-white"
                                />
                              </td>
                              <td className="px-2 py-1.5">
                                <input
                                  type="number"
                                  min={1}
                                  value={row.lecture_no}
                                  onChange={(e) => {
                                    const v = Math.max(1, Number(e.target.value) || 1);
                                    setDspRows((prev) =>
                                      prev.map((r, i) => (i === idx ? { ...r, lecture_no: v } : r))
                                    );
                                  }}
                                  className="w-full px-1.5 py-1 border border-slate-200 rounded-[4px] font-mono bg-white"
                                />
                              </td>
                              <td className="px-2 py-1.5">
                                <input
                                  type="text"
                                  value={row.topic_name}
                                  onChange={(e) => {
                                    const v = e.target.value;
                                    setDspRows((prev) =>
                                      prev.map((r, i) => (i === idx ? { ...r, topic_name: v } : r))
                                    );
                                  }}
                                  placeholder="Kinematics"
                                  className="w-full px-2 py-1 border border-slate-200 rounded-[4px] bg-white"
                                />
                              </td>
                              <td className="px-2 py-1.5">
                                <input
                                  type="text"
                                  value={row.subtopic}
                                  onChange={(e) => {
                                    const v = e.target.value;
                                    setDspRows((prev) =>
                                      prev.map((r, i) => (i === idx ? { ...r, subtopic: v } : r))
                                    );
                                  }}
                                  placeholder="1D Motion / Graphs"
                                  className="w-full px-2 py-1 border border-slate-200 rounded-[4px] bg-white"
                                />
                              </td>
                              <td className="px-2 py-1.5">
                                <input
                                  type="number"
                                  min={1}
                                  max={30}
                                  value={row.planned_sessions}
                                  onChange={(e) => {
                                    const sess = Math.max(1, Number(e.target.value) || 1);
                                    const defMin = Math.max(20, Math.min(240, Number(dspDefaultMins) || 80));
                                    setDspRows((prev) =>
                                      prev.map((r, i) =>
                                        i === idx
                                          ? { ...r, planned_sessions: sess, planned_minutes: sess * defMin }
                                          : r
                                      )
                                    );
                                  }}
                                  className="w-full px-1.5 py-1 border border-slate-200 rounded-[4px] font-mono bg-white"
                                />
                              </td>
                              <td className="px-2 py-1.5">
                                <input
                                  type="number"
                                  min={20}
                                  max={600}
                                  step={5}
                                  value={row.planned_minutes}
                                  onChange={(e) => {
                                    const v = Math.max(20, Math.min(600, Number(e.target.value) || 80));
                                    setDspRows((prev) =>
                                      prev.map((r, i) => (i === idx ? { ...r, planned_minutes: v } : r))
                                    );
                                  }}
                                  className="w-full px-1.5 py-1 border border-slate-200 rounded-[4px] font-mono bg-white"
                                />
                              </td>
                              <td className="px-2 py-1.5 text-center">
                                {dspRows.length > 1 && (
                                  <button
                                    type="button"
                                    onClick={() =>
                                      setDspRows((prev) => prev.filter((_, i) => i !== idx))
                                    }
                                    className="text-slate-400 hover:text-rose-700 font-bold text-sm"
                                    title="Remove row"
                                  >
                                    ×
                                  </button>
                                )}
                              </td>
                            </tr>
                          ))}
                        </tbody>
                      </table>
                    </div>
                  ) : (
                    <div className="space-y-2">
                      <label className="space-y-1 block">
                        <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                          Format: LectureNo | Topic | Subtopic | Sessions | Minutes (opt) | Week (opt)
                        </span>
                        <textarea
                          rows={4}
                          required={dspInputMode === "paste"}
                          value={dspRawText}
                          onChange={(e) => setDspRawText(e.target.value)}
                          placeholder={"1 | Kinematics | 1D Motion | 1 | 80 | 1\n2 | Kinematics | Projectile | 2 | 160 | 1\n3 | Newton Laws | Free Body Diagram | 1 | 80 | 2"}
                          className="w-full px-2.5 py-2 border border-slate-200 rounded-[4px] font-mono text-[11px] bg-white"
                        />
                      </label>
                      <button
                        type="button"
                        onClick={parseLinesToGrid}
                        className="px-3 py-1 rounded-[4px] border border-slate-200 bg-[#F6F8FA] hover:border-[#3B4FBF]/45 text-[11px] font-semibold text-[#010440]"
                      >
                        Load into Week Table →
                      </button>
                    </div>
                  )}

                  <div className="flex flex-wrap items-center justify-between gap-2 pt-1">
                    <span className="text-[11px] text-slate-500 tabular-nums">
                      {dspInputMode === "grid"
                        ? `Total: ${dspRows.filter((r) => r.topic_name.trim()).length} lecture(s) · ${dspRows
                            .filter((r) => r.topic_name.trim())
                            .reduce((a, r) => a + (Number(r.planned_sessions) || 1), 0)} session(s) · ${dspRows
                            .filter((r) => r.topic_name.trim())
                            .reduce((a, r) => a + (Number(r.planned_minutes) || 0), 0)} min allotted`
                        : "Backwards compatible with 4-column format (LecNo | Topic | Subtopic | Days)."}
                    </span>
                    <button
                      type="submit"
                      className="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile"
                    >
                      <Plus className="w-3.5 h-3.5" />
                      Save Master Lecture Plan
                    </button>
                  </div>
                </div>
              </form>
            )}

            {dspPlans.some((p) => p.status === "PENDING_APPROVAL") && (
              <div className="card-clean rounded-md bg-white overflow-hidden">
                <div className="px-4 py-2.5 bg-[#010440] text-white text-xs font-semibold flex items-center justify-between gap-2">
                  <span>
                    Teacher-Submitted Lecture Plans — Pending Approval (
                    {dspPlans.filter((p) => p.status === "PENDING_APPROVAL").length})
                  </span>
                  <span className="text-[10px] text-[#CCD3D9]">Approve to activate auto-tracking</span>
                </div>
                <div className="overflow-x-auto ocs-scroll">
                  <table className="w-full text-xs text-left tabular-nums">
                    <thead className="bg-[#F6F8FA] text-[#010440] border-b border-slate-200 text-[11px]">
                      <tr>
                        <th className="px-3 py-2">Wing</th>
                        <th className="px-3 py-2">Batch / Subject</th>
                        <th className="px-3 py-2">Plan &amp; Start</th>
                        <th className="px-3 py-2">Submitted By</th>
                        <th className="px-3 py-2">Lectures</th>
                        <th className="px-3 py-2 text-right">Action</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                      {dspPlans
                        .filter((p) => p.status === "PENDING_APPROVAL")
                        .map((p) => (
                          <tr key={p.id}>
                            <td className="px-3 py-2 font-mono font-bold">{p.campus_code}</td>
                            <td className="px-3 py-2 font-semibold text-[#010440]">
                              {p.batch_display} · {p.subject}
                            </td>
                            <td className="px-3 py-2">
                              <div>{p.title}</div>
                              <div className="text-[10px] text-slate-500 font-mono">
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
                                    className="px-2.5 py-1 rounded-[4px] border-0 bg-[#99A637] hover:bg-[#7d882c] text-white text-[11px] font-semibold"
                                  >
                                    Approve
                                  </button>
                                  <button
                                    type="button"
                                    onClick={() => void handleArchiveDsp(p.id)}
                                    className="px-2 py-1 rounded-[4px] border border-slate-200 text-[11px] font-semibold text-slate-600 hover:text-rose-700"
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

            <div className="card-clean rounded-md bg-white overflow-hidden">
              <div className="px-4 py-2.5 bg-[#010440] text-white text-xs font-semibold">
                DSP Adherence Overview ({dspAdherence.length})
              </div>
              <div className="overflow-x-auto">
                <table className="w-full text-xs text-left tabular-nums">
                  <thead className="bg-[#F6F8FA] text-[#010440] border-b border-slate-200">
                    <tr>
                      <th className="px-3 py-2">Wing</th>
                      <th className="px-3 py-2">Batch / Subject</th>
                      <th className="px-3 py-2">Teacher</th>
                      <th className="px-3 py-2">System Target</th>
                      <th className="px-3 py-2">Completed</th>
                      <th className="px-3 py-2">Allotted / Taken</th>
                      <th className="px-3 py-2">Verify Status</th>
                      <th className="px-3 py-2 text-right">Action</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {dspAdherence.map((row) => {
                      const planMeta = dspPlans.find((p) => p.id === row.id);
                      const flagged = planMeta?.flagged_lectures ?? 0;
                      const plannedM = planMeta?.planned_minutes ?? 0;
                      const actualM = planMeta?.actual_minutes ?? 0;
                      const varianceM = actualM > 0 ? actualM - plannedM : 0;
                      return (
                      <tr key={row.id}>
                        <td className="px-3 py-2 font-mono font-bold">{row.campus_code}</td>
                        <td className="px-3 py-2">
                          <div className="font-semibold text-[#010440]">{row.batch_display} · {row.subject}</div>
                          <div className="text-[11px] text-slate-500">{row.title}</div>
                        </td>
                        <td className="px-3 py-2 font-mono text-[11px]">
                          {planMeta?.owner_faculty_code ? (
                            <span title={planMeta.owner_faculty_name || ""}>
                              {planMeta.owner_faculty_code}
                            </span>
                          ) : (
                            <span className="text-slate-400">Any</span>
                          )}
                        </td>
                        <td className="px-3 py-2 font-mono">L{row.expected_lecture_no} / {row.total_lectures}</td>
                        <td className="px-3 py-2 font-mono">L{row.completed_lecture_no}</td>
                        <td className="px-3 py-2 font-mono whitespace-nowrap">
                          {actualM}m / {plannedM}m
                          {varianceM > 0 && (
                            <span className="ml-1 text-rose-700 font-bold">(+{varianceM}m)</span>
                          )}
                        </td>
                        <td className="px-3 py-2">
                          <span
                            className={`px-2 py-0.5 rounded-[4px] text-[10px] font-bold border whitespace-nowrap ${
                              flagged > 0 || row.status === "BEHIND"
                                ? "bg-rose-50 border-rose-200 text-rose-800"
                                : "bg-[#99A637]/15 border-[#99A637]/50 text-[#010440]"
                            }`}
                          >
                            {flagged > 0
                              ? `FLAGGED (${flagged})`
                              : row.status === "BEHIND"
                                ? `BEHIND (-${row.lag_lectures})`
                                : row.status === "COMPLETED"
                                  ? "MATCHED · DONE"
                                  : "MATCHED"}
                          </span>
                        </td>
                        <td className="px-3 py-2 text-right whitespace-nowrap space-x-1">
                          {canCreateDsp && (
                            <>
                              <button
                                type="button"
                                onClick={async () => {
                                  try {
                                    const r = await apiRequest<{ message?: string }>(
                                      `/governance/dsp/${row.id}/recompute`,
                                      { method: "POST" }
                                    );
                                    setBanner({
                                      type: "ok",
                                      text: r.message || "Timeline recomputed.",
                                    });
                                    await loadActiveTab();
                                  } catch (err) {
                                    setBanner({
                                      type: "err",
                                      text: err instanceof ApiError ? err.message : "Recompute failed.",
                                    });
                                  }
                                }}
                                className="px-2 py-1 rounded border border-slate-200 text-[11px] font-semibold text-[#3B4FBF] hover:border-[#3B4FBF]"
                              >
                                Sync
                              </button>
                              <button
                                type="button"
                                onClick={() => void handleArchiveDsp(row.id)}
                                className="px-2 py-1 rounded border border-slate-200 text-[11px] font-semibold text-slate-600 hover:text-rose-700"
                              >
                                Archive
                              </button>
                            </>
                          )}
                        </td>
                      </tr>
                      );
                    })}
                    {dspAdherence.length === 0 && (
                      <tr>
                        <td colSpan={8} className="px-3 py-8 text-center text-slate-500">
                          No active DSP plans yet ({dspPlans.length} total).
                        </td>
                      </tr>
                    )}
                  </tbody>
                </table>
              </div>
            </div>

            <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
              {/* Teacher Revision / Extension Requests Queue */}
              <div className="card-clean rounded-md bg-white overflow-hidden">
                <div className="px-4 py-2.5 bg-[#010440] text-white text-xs font-semibold">
                  Teacher Revision Requests ({dspChangeReqs.filter((r) => r.status === "PENDING").length} Pending)
                </div>
                <div className="p-3 space-y-2 text-xs max-h-72 overflow-y-auto ocs-scroll">
                  {dspChangeReqs.length === 0 ? (
                    <div className="text-slate-500 text-[11px] py-4 text-center">
                      No revision requests from teachers yet.
                    </div>
                  ) : (
                    dspChangeReqs.map((rq) => (
                      <div
                        key={rq.id}
                        className="p-2.5 rounded-[4px] border border-slate-200 bg-[#F6F8FA] space-y-1.5"
                      >
                        <div className="flex items-center justify-between gap-2">
                          <span className="font-semibold text-[#010440]">
                            {rq.batch_display} · {rq.subject}
                            {rq.lecture_label ? ` (${rq.lecture_label})` : ""}
                          </span>
                          <span className="px-1.5 py-0.5 rounded border text-[10px] font-bold bg-white border-slate-200">
                            {rq.status}
                          </span>
                        </div>
                        <div className="text-[11px] text-slate-600">
                          {rq.faculty_code} · {rq.request_type} (+{rq.requested_extra_sessions}s): {rq.reason}
                        </div>
                        {canCreateDsp && rq.status === "PENDING" && (
                          <div className="flex gap-1.5">
                            <button
                              type="button"
                              onClick={async () => {
                                await apiRequest(`/governance/dsp-change-requests/${rq.id}/review`, {
                                  method: "POST",
                                  body: JSON.stringify({ decision: "APPROVED" }),
                                });
                                setBanner({ type: "ok", text: "Request approved & timeline updated." });
                                await loadActiveTab();
                              }}
                              className="px-2.5 py-1 rounded border-0 bg-[#99A637] text-white text-[11px] font-semibold"
                            >
                              Approve
                            </button>
                            <button
                              type="button"
                              onClick={async () => {
                                await apiRequest(`/governance/dsp-change-requests/${rq.id}/review`, {
                                  method: "POST",
                                  body: JSON.stringify({ decision: "REJECTED" }),
                                });
                                setBanner({ type: "ok", text: "Request rejected." });
                                await loadActiveTab();
                              }}
                              className="px-2.5 py-1 rounded border border-rose-200 bg-rose-50 text-rose-800 text-[11px] font-semibold"
                            >
                              Reject
                            </button>
                          </div>
                        )}
                      </div>
                    ))
                  )}
                </div>
              </div>

              {/* Academic Calendar (Holidays & Exam Days) */}
              <div className="card-clean rounded-md bg-white overflow-hidden">
                <div className="px-4 py-2.5 bg-[#010440] text-white text-xs font-semibold">
                  Academic Calendar — Holidays &amp; Exam Days ({calendarDays.length})
                </div>
                <div className="p-3 space-y-2.5 text-xs">
                  {canCreateDsp && (
                    <form
                      onSubmit={async (e) => {
                        e.preventDefault();
                        if (!calTitle.trim()) return;
                        await apiRequest("/governance/calendar-days", {
                          method: "POST",
                          body: JSON.stringify({
                            calendar_date: calDate,
                            campus_id: dspCampusId || null,
                            day_type: calType,
                            title: calTitle.trim(),
                          }),
                        });
                        setCalTitle("");
                        setBanner({ type: "ok", text: "Calendar day saved & DSP timelines shifted." });
                        await loadActiveTab();
                      }}
                      className="grid grid-cols-1 sm:grid-cols-4 gap-2"
                    >
                      <input
                        type="date"
                        required
                        value={calDate}
                        onChange={(e) => setCalDate(e.target.value)}
                        className="px-2 py-1.5 border border-slate-200 rounded-[4px] font-mono text-[11px]"
                      />
                      <select
                        value={calType}
                        onChange={(e) =>
                          setCalType(e.target.value as "HOLIDAY" | "EXAM_DAY" | "EVENT" | "WORKING_OVERRIDE")
                        }
                        className="px-2 py-1.5 border border-slate-200 rounded-[4px] bg-white text-[11px]"
                      >
                        <option value="HOLIDAY">Holiday</option>
                        <option value="EXAM_DAY">Exam Day</option>
                        <option value="EVENT">Event</option>
                        <option value="WORKING_OVERRIDE">Working Day</option>
                      </select>
                      <input
                        type="text"
                        required
                        value={calTitle}
                        onChange={(e) => setCalTitle(e.target.value)}
                        placeholder="Title (e.g. Diwali)"
                        className="px-2 py-1.5 border border-slate-200 rounded-[4px] text-[11px]"
                      />
                      <button
                        type="submit"
                        className="px-2.5 py-1.5 rounded-[4px] border-0 bg-[#3B4FBF] text-white text-[11px] font-semibold"
                      >
                        + Add Day
                      </button>
                    </form>
                  )}
                  <div className="divide-y divide-slate-100 max-h-48 overflow-y-auto ocs-scroll">
                    {calendarDays.map((cd) => (
                      <div key={cd.id} className="py-1.5 flex items-center justify-between gap-2 text-[11px]">
                        <div>
                          <span className="font-mono font-bold text-[#3B4FBF] mr-1.5">
                            {cd.calendar_date}
                          </span>
                          <span className="font-semibold text-[#010440]">{cd.title}</span>
                          <span className="text-slate-500 ml-1">
                            ({cd.day_type} · {cd.campus_code})
                          </span>
                        </div>
                        {canCreateDsp && (
                          <button
                            type="button"
                            onClick={async () => {
                              await apiRequest(`/governance/calendar-days/${cd.id}`, {
                                method: "DELETE",
                              });
                              await loadActiveTab();
                            }}
                            className="text-rose-600 hover:underline text-[10px] font-semibold"
                          >
                            Remove
                          </button>
                        )}
                      </div>
                    ))}
                  </div>
                </div>
              </div>
            </div>
          </div>
        )}

        {/* TAB 2: PENALTY & CL LEDGER */}
        {tab === "penalties" && canManagePenalties && (
          <div className="space-y-4">
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
              <form onSubmit={handleRecordPenalty} className="card-clean rounded-md bg-white overflow-hidden">
                <div className="px-4 py-2.5 bg-[#010440] text-white text-xs font-semibold">
                  Record Negative Fault Point (AH / Super Admin Only)
                </div>
                <div className="p-4 space-y-3 text-xs">
                  <div className="grid grid-cols-2 gap-2.5">
                    <label className="space-y-1">
                      <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Faculty</span>
                      <select
                        required
                        value={penFacultyId}
                        onChange={(e) => setPenFacultyId(Number(e.target.value))}
                        className="w-full px-2 py-1.5 border border-slate-200 rounded-[4px] bg-white"
                      >
                        <option value={0}>Select faculty...</option>
                        {(meta?.faculty || []).map((f) => (
                          <option key={f.id} value={f.id}>
                            {f.faculty_code} — {f.name}
                          </option>
                        ))}
                      </select>
                    </label>
                    <label className="space-y-1">
                      <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Fault Rule</span>
                      <select
                        required
                        value={penRuleId}
                        onChange={(e) => setPenRuleId(Number(e.target.value))}
                        className="w-full px-2 py-1.5 border border-slate-200 rounded-[4px] bg-white"
                      >
                        {penaltyRules.map((r) => (
                          <option key={r.id} value={r.id}>
                            {r.name} (+{r.default_points} pt)
                          </option>
                        ))}
                      </select>
                    </label>
                    <label className="space-y-1">
                      <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Date</span>
                      <input
                        type="date"
                        required
                        value={penDate}
                        onChange={(e) => setPenDate(e.target.value)}
                        className="w-full px-2 py-1.5 border border-slate-200 rounded-[4px] bg-white"
                      />
                    </label>
                    <label className="space-y-1">
                      <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Quantity</span>
                      <input
                        type="number"
                        min={1}
                        max={100}
                        value={penQty}
                        onChange={(e) => setPenQty(e.target.value)}
                        className="w-full px-2 py-1.5 border border-slate-200 rounded-[4px] bg-white font-mono"
                      />
                    </label>
                  </div>
                  <input
                    type="text"
                    value={penReason}
                    onChange={(e) => setPenReason(e.target.value)}
                    placeholder="Reason / remarks (e.g. 2 paper correction errors)"
                    className="w-full px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white"
                  />
                  <button
                    type="submit"
                    className="w-full px-3 py-1.5 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile"
                  >
                    Record Fault Point
                  </button>
                </div>
              </form>

              <div className="card-clean rounded-md bg-white overflow-hidden flex flex-col justify-between">
                <div className="px-4 py-2.5 bg-[#010440] text-white text-xs font-semibold">
                  Monthly Half-CL Deduction &amp; Carry-Forward Run
                </div>
                <div className="p-4 space-y-3 text-xs">
                  <label className="space-y-1 block">
                    <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Billing Month</span>
                    <input
                      type="month"
                      value={billingMonth}
                      onChange={(e) => setBillingMonth(e.target.value)}
                      className="w-full px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white font-mono"
                    />
                  </label>
                  <label className="flex items-center gap-2 cursor-pointer">
                    <input
                      type="checkbox"
                      checked={dispatchNotices}
                      onChange={(e) => setDispatchNotices(e.target.checked)}
                    />
                    <span>Send official CL Deduction notice (CC: Accounts) to affected teachers</span>
                  </label>
                  <p className="text-[11px] text-slate-500">
                    Carries forward previous month remainder (e.g. 17 pts / 9 = <strong>0.5 CL</strong> + <strong>8 pts carry</strong>).
                  </p>
                  <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
                    <button
                      type="button"
                      onClick={() => void handleGenerateMonthly()}
                      className="w-full px-3 py-2 rounded-[4px] border-0 bg-[#010440] hover:bg-[#3B4FBF] text-white text-xs font-semibold btn-tactile"
                    >
                      Generate {billingMonth} Ledger
                    </button>
                    <button
                      type="button"
                      onClick={() => void handleSendMonthToCa()}
                      className="w-full px-3 py-2 rounded-[4px] border-0 bg-[#99A637] hover:bg-[#7d882c] text-white text-xs font-semibold btn-tactile"
                    >
                      Send {billingMonth} to CA
                    </button>
                  </div>
                </div>
              </div>
            </div>

            {monthlyLedgers.length > 0 && (
              <div className="card-clean rounded-md bg-white overflow-hidden">
                <div className="px-4 py-2.5 bg-[#010440] text-white text-xs font-semibold">
                  Monthly Statements ({billingMonth})
                </div>
                <div className="overflow-x-auto">
                  <table className="w-full text-xs text-left tabular-nums">
                    <thead className="bg-[#F6F8FA] border-b border-slate-200">
                      <tr>
                        <th className="px-3 py-2">Faculty</th>
                        <th className="px-3 py-2">Opening</th>
                        <th className="px-3 py-2">Month</th>
                        <th className="px-3 py-2">Gross</th>
                        <th className="px-3 py-2">CL Deducted</th>
                        <th className="px-3 py-2">Closing Carry</th>
                        <th className="px-3 py-2">Notice</th>
                        <th className="px-3 py-2 text-right">PDF</th>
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
                              className="px-2 py-1 rounded-[4px] border border-slate-200 bg-white hover:border-[#3B4FBF]/45 text-[11px] font-semibold"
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

            <div className="card-clean rounded-md bg-white overflow-hidden">
              <div className="px-4 py-2.5 bg-[#010440] text-white text-xs font-semibold">
                Fault Entries ({penaltyEntries.length})
              </div>
              <div className="overflow-x-auto">
                <table className="w-full text-xs text-left tabular-nums">
                  <thead className="bg-[#F6F8FA] border-b border-slate-200">
                    <tr>
                      <th className="px-3 py-2">Date</th>
                      <th className="px-3 py-2">Faculty</th>
                      <th className="px-3 py-2">Rule / Source</th>
                      <th className="px-3 py-2">Pts</th>
                      <th className="px-3 py-2">Status</th>
                      <th className="px-3 py-2 text-right">Action</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {penaltyEntries.map((pe) => (
                      <tr key={pe.id}>
                        <td className="px-3 py-2 font-mono">{pe.entry_date}</td>
                        <td className="px-3 py-2 font-semibold">{pe.faculty_code} · {pe.faculty_name}</td>
                        <td className="px-3 py-2">
                          <div className="font-medium">{pe.rule_name} ({pe.source})</div>
                          {pe.reason && <div className="text-[11px] text-slate-500">{pe.reason}</div>}
                        </td>
                        <td className="px-3 py-2 font-mono font-bold">+{pe.total_points}</td>
                        <td className="px-3 py-2">{pe.status}</td>
                        <td className="px-3 py-2 text-right">
                          {pe.status === "ACTIVE" && (
                            <button
                              type="button"
                              onClick={() => void handleWaivePenalty(pe.id)}
                              className="px-2 py-1 rounded border border-slate-200 text-[11px] font-semibold hover:border-rose-300"
                            >
                              Waive
                            </button>
                          )}
                        </td>
                      </tr>
                    ))}
                    {penaltyEntries.length === 0 && (
                      <tr>
                        <td colSpan={6} className="px-3 py-6 text-center text-slate-500">
                          No fault entries recorded for {billingMonth}.
                        </td>
                      </tr>
                    )}
                  </tbody>
                </table>
              </div>
            </div>
          </div>
        )}

        {/* TAB 3: LEAVES & FLOOR COVERAGE */}
        {tab === "leaves" && canAccessLeaves && (
          <div className="space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <div className="flex flex-wrap items-center gap-2">
                <label className="inline-flex items-center gap-2 text-xs font-semibold text-[#010440]">
                  <span>Date:</span>
                  <input
                    type="date"
                    value={leaveDate}
                    onChange={(e) => {
                      const next = e.target.value;
                      setLeaveDate(next);
                      setLeaveToDate((prev) => (prev === leaveDate || prev < next ? next : prev));
                    }}
                    className="px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white font-mono"
                  />
                </label>
                {leaves.filter((l) => l.status === "PENDING").length > 0 && (
                  <span className="px-2 py-1 rounded-[4px] bg-amber-50 border border-amber-300 text-amber-900 text-[11px] font-semibold">
                    {leaves.filter((l) => l.status === "PENDING").length} Pending Request(s)
                  </span>
                )}
                {uncoveredTeacherSlots.length > 0 && (
                  <span className="px-2 py-1 rounded-[4px] bg-rose-50 border border-rose-300 text-rose-900 text-[11px] font-semibold">
                    {uncoveredTeacherSlots.length} Slot(s) Need Sub
                  </span>
                )}
                {(uncovered.length > 0 || uncoveredStaffLeaves.length > 0) && (
                  <span className="px-2 py-1 rounded-[4px] bg-rose-50 border border-rose-300 text-rose-900 text-[11px] font-semibold">
                    {uncovered.length + uncoveredStaffLeaves.length} Staff Cover Needed
                  </span>
                )}
              </div>
              <button
                type="button"
                onClick={() => void handleFlagUncovered()}
                className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] border border-amber-300 bg-amber-50 text-amber-950 text-xs font-semibold btn-tactile"
              >
                <ShieldAlert className="w-3.5 h-3.5" />
                Check &amp; Alert Uncovered Floors
              </button>
            </div>

            {leaves.some((l) => l.status === "PENDING") && (
              <div className="card-clean rounded-md border-amber-300 bg-amber-50/70 p-4 space-y-2.5 text-xs">
                <div className="font-bold text-amber-950 flex items-center gap-1.5">
                  <ShieldAlert className="w-4 h-4 text-amber-700" />
                  Pending Staff Leave Request(s) — Review Required
                </div>
                {leaves
                  .filter((l) => l.status === "PENDING")
                  .map((l) => (
                    <div
                      key={`pending-${l.id}`}
                      className="p-2.5 rounded-[4px] bg-white border border-amber-200 flex flex-wrap items-center justify-between gap-2"
                    >
                      <div>
                        <span className="font-semibold text-[#010440]">
                          {l.faculty_code ? `${l.faculty_code} · ${l.faculty_name}` : l.user_name}
                        </span>{" "}
                        <span className="text-[11px] text-slate-600">
                          ({l.role_snapshot || l.user_role || "TEACHER"}) · {l.leave_type} ·{" "}
                          {l.scope_label || l.leave_scope || "Full Day"}
                          {l.start_time && l.end_time ? ` (${l.start_time}–${l.end_time})` : ""}
                        </span>
                        {l.reason && <div className="text-[11px] text-slate-600 mt-0.5">Reason: {l.reason}</div>}
                      </div>
                      <div className="flex items-center gap-1.5">
                        <button
                          type="button"
                          onClick={() => void handleLeaveStatus(l.id, "APPROVED")}
                          className="inline-flex items-center gap-1 px-2.5 py-1 rounded-[4px] border-0 bg-[#99A637] text-[#010440] font-semibold"
                        >
                          <CheckCircle2 className="w-3.5 h-3.5" />
                          Approve
                        </button>
                        <button
                          type="button"
                          onClick={() => void handleLeaveStatus(l.id, "REJECTED")}
                          className="inline-flex items-center gap-1 px-2.5 py-1 rounded-[4px] border border-rose-200 bg-rose-50 text-rose-800 font-semibold"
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
              <div className="card-clean rounded-md border-amber-300 bg-white overflow-hidden text-xs">
                <div className="px-4 py-2.5 bg-[#010440] text-white text-xs font-semibold flex flex-wrap items-center justify-between gap-2">
                  <span>
                    Teacher Leave Slot Substitutions ({uncoveredTeacherSlots.length} Uncovered ·{" "}
                    {coveredTeacherSlots.length} Covered)
                  </span>
                </div>
                <div className="divide-y divide-slate-100">
                  {uncoveredTeacherSlots.map((slot) => (
                    <div
                      key={`uncov-slot-${slot.slot_id}`}
                      className="p-3 bg-rose-50/40 flex flex-wrap items-center justify-between gap-2"
                    >
                      <div>
                        <div className="font-semibold text-[#010440]">
                          <span className="font-mono">{slot.time_key}</span> · {slot.faculty_code} —{" "}
                          {slot.faculty_name}{" "}
                          <span className="px-1.5 py-0.5 rounded bg-rose-100 text-rose-800 text-[10px] font-bold">
                            ON LEAVE ({slot.leave_type})
                          </span>
                        </div>
                        <div className="text-[11px] text-slate-600 mt-0.5">
                          {slot.campus_code} · {slot.building_code || "Bldg"} · Room {slot.room_no} ·{" "}
                          {slot.batch_display}
                          {slot.subject ? ` · ${slot.subject}` : ""}
                        </div>
                      </div>
                      <div className="flex flex-wrap items-center gap-2">
                        <select
                          value={slotSubMap[slot.slot_id] || 0}
                          onChange={(e) =>
                            setSlotSubMap((prev) => ({ ...prev, [slot.slot_id]: Number(e.target.value) }))
                          }
                          className="px-2 py-1 border border-slate-200 rounded-[4px] bg-white min-w-[190px]"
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
                          onClick={() => void handleAssignSlotSubstitute(slot)}
                          className="inline-flex items-center gap-1 px-2.5 py-1 rounded-[4px] border-0 bg-[#3B4FBF] text-white font-semibold"
                        >
                          <UserCheck className="w-3.5 h-3.5" />
                          Assign Sub
                        </button>
                      </div>
                    </div>
                  ))}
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
                        <div className="text-[11px] text-slate-600">
                          {slot.campus_code} · Room {slot.room_no} · {slot.batch_display}
                        </div>
                      </div>
                      <button
                        type="button"
                        onClick={() => void handleAssignSlotSubstitute(slot, null)}
                        className="px-2 py-1 rounded-[4px] border border-slate-200 bg-white text-slate-700 text-[11px] font-semibold"
                      >
                        Clear Sub
                      </button>
                    </div>
                  ))}
                </div>
              </div>
            )}

            {uncovered.length > 0 && (
              <div className="card-clean rounded-md border-rose-300 bg-rose-50/70 p-4 space-y-2.5 text-xs">
                <div className="font-bold text-rose-900 flex items-center gap-1.5">
                  <AlertTriangle className="w-4 h-4" />
                  Uncovered Floor Incharge Leave(s) — Replacement Mandatory
                </div>
                {uncovered.map((item) => (
                  <div
                    key={item.leave_id}
                    className="p-2.5 rounded-[4px] bg-white border border-rose-200 flex flex-wrap items-center justify-between gap-2"
                  >
                    <div>
                      <strong>{item.floor_user_name}</strong> ({item.building_code || "Building"} ·{" "}
                      {item.assigned_floor}) is on leave on <span className="font-mono">{item.leave_date}</span>
                    </div>
                    <div className="flex items-center gap-2">
                      <select
                        value={replMap[item.floor_user_id] || 0}
                        onChange={(e) =>
                          setReplMap((prev) => ({
                            ...prev,
                            [item.floor_user_id]: Number(e.target.value),
                          }))
                        }
                        className="px-2 py-1 border border-slate-200 rounded-[4px] bg-white"
                      >
                        <option value={0}>Select replacement FI...</option>
                        {floorIncharges
                          .filter((fi) => fi.id !== item.floor_user_id)
                          .map((fi) => (
                            <option key={fi.id} value={fi.id}>
                              {fi.name} ({fi.building_code || ""} {fi.assigned_floor})
                            </option>
                          ))}
                      </select>
                      <button
                        type="button"
                        onClick={() => void handleAssignReplacement(item)}
                        className="inline-flex items-center gap-1 px-2.5 py-1 rounded-[4px] border-0 bg-[#3B4FBF] text-white font-semibold"
                      >
                        <UserCheck className="w-3.5 h-3.5" />
                        Assign
                      </button>
                    </div>
                  </div>
                ))}
              </div>
            )}

            {uncoveredStaffLeaves.length > 0 && (
              <div className="card-clean rounded-md border-rose-300 bg-rose-50/70 p-4 space-y-2.5 text-xs">
                <div className="font-bold text-rose-900 flex items-center gap-1.5">
                  <AlertTriangle className="w-4 h-4" />
                  Uncovered Scheduler / Building Incharge Leave(s) — Backup Delegation
                </div>
                {uncoveredStaffLeaves.map((item) => (
                  <div
                    key={`staff-uncov-${item.leave_id}`}
                    className="p-2.5 rounded-[4px] bg-white border border-rose-200 flex flex-wrap items-center justify-between gap-2"
                  >
                    <div>
                      <strong>{item.user_name}</strong> ({item.role_label} · {item.campus_code || "Wing"}
                      {item.building_code ? ` · ${item.building_code}` : ""}) on {item.leave_type} on{" "}
                      <span className="font-mono">{item.leave_date}</span>
                    </div>
                    <div className="flex items-center gap-2">
                      <select
                        value={staffReplMap[item.user_id] || 0}
                        onChange={(e) =>
                          setStaffReplMap((prev) => ({ ...prev, [item.user_id]: Number(e.target.value) }))
                        }
                        className="px-2 py-1 border border-slate-200 rounded-[4px] bg-white"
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
                        className="inline-flex items-center gap-1 px-2.5 py-1 rounded-[4px] border-0 bg-[#3B4FBF] text-white font-semibold"
                      >
                        <UserCheck className="w-3.5 h-3.5" />
                        Delegate Cover
                      </button>
                    </div>
                  </div>
                ))}
              </div>
            )}

            <form onSubmit={handleStoreLeave} className="card-clean rounded-md bg-white overflow-hidden">
              <div className="px-4 py-2.5 bg-[#010440] text-white text-xs font-semibold">
                Mark Approved Leave (Teachers, Floor Persons, Schedulers &amp; Building Incharges)
              </div>
              <div className="p-4 grid grid-cols-1 md:grid-cols-6 gap-2.5 text-xs items-end">
                <label className="space-y-1">
                  <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Staff Type</span>
                  <select
                    value={leaveKind}
                    onChange={(e) => setLeaveKind(e.target.value as "FACULTY" | "FLOOR" | "STAFF")}
                    className="w-full px-2 py-1.5 border border-slate-200 rounded-[4px] bg-white"
                  >
                    <option value="FACULTY">Teacher / Faculty</option>
                    <option value="FLOOR">Floor Incharge</option>
                    <option value="STAFF">Scheduler / Building Incharge</option>
                  </select>
                </label>

                {leaveKind === "FACULTY" ? (
                  <label className="space-y-1 md:col-span-2">
                    <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Faculty</span>
                    <select
                      required
                      value={leaveFacultyId}
                      onChange={(e) => setLeaveFacultyId(Number(e.target.value))}
                      className="w-full px-2 py-1.5 border border-slate-200 rounded-[4px] bg-white"
                    >
                      <option value={0}>Select faculty...</option>
                      {(meta?.faculty || []).map((f) => (
                        <option key={f.id} value={f.id}>
                          {f.faculty_code} — {f.name}
                        </option>
                      ))}
                    </select>
                  </label>
                ) : leaveKind === "FLOOR" ? (
                  <label className="space-y-1 md:col-span-2">
                    <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Floor Incharge</span>
                    <select
                      required
                      value={leaveFloorUserId}
                      onChange={(e) => setLeaveFloorUserId(Number(e.target.value))}
                      className="w-full px-2 py-1.5 border border-slate-200 rounded-[4px] bg-white"
                    >
                      <option value={0}>Select floor incharge...</option>
                      {floorIncharges.map((fi) => (
                        <option key={fi.id} value={fi.id}>
                          {fi.name} ({fi.building_code || fi.campus_code || ""} · {fi.assigned_floor})
                        </option>
                      ))}
                    </select>
                  </label>
                ) : (
                  <label className="space-y-1 md:col-span-2">
                    <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                      Scheduler / Building Incharge
                    </span>
                    <select
                      required
                      value={leaveStaffUserId}
                      onChange={(e) => setLeaveStaffUserId(Number(e.target.value))}
                      className="w-full px-2 py-1.5 border border-slate-200 rounded-[4px] bg-white"
                    >
                      <option value={0}>Select scheduler / BI...</option>
                      {staffUsers
                        .filter((su) => su.role === "SCHEDULER" || su.role === "BUILDING_INCHARGE")
                        .map((su) => (
                          <option key={su.id} value={su.id}>
                            {su.name} ({su.role_label} · {su.building_code || su.campus_code || "Wing"})
                          </option>
                        ))}
                    </select>
                  </label>
                )}

                <label className="space-y-1">
                  <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">To Date</span>
                  <input
                    type="date"
                    min={leaveDate}
                    value={leaveToDate}
                    onChange={(e) => setLeaveToDate(e.target.value)}
                    className="w-full px-2 py-1.5 border border-slate-200 rounded-[4px] bg-white font-mono"
                  />
                </label>

                <label className="space-y-1">
                  <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Scope</span>
                  <select
                    value={leaveScope}
                    onChange={(e) => setLeaveScope(e.target.value as LeaveScopeType)}
                    className="w-full px-2 py-1.5 border border-slate-200 rounded-[4px] bg-white"
                  >
                    <option value="FULL_DAY">Full Day</option>
                    <option value="HALF_FIRST">1st Half (till 13:30)</option>
                    <option value="HALF_SECOND">2nd Half (from 13:30)</option>
                    <option value="CUSTOM_WINDOW">Custom Time Window</option>
                  </select>
                </label>

                <label className="space-y-1">
                  <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Type</span>
                  <select
                    value={leaveType}
                    onChange={(e) => setLeaveType(e.target.value)}
                    className="w-full px-2 py-1.5 border border-slate-200 rounded-[4px] bg-white"
                  >
                    <option value="CL">CL</option>
                    <option value="HALF_CL">Half CL</option>
                    <option value="SL">SL</option>
                    <option value="EL">EL</option>
                    <option value="LWP">LWP</option>
                    <option value="OTHER">Other</option>
                  </select>
                </label>

                {leaveScope === "CUSTOM_WINDOW" && (
                  <>
                    <label className="space-y-1">
                      <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">From Time</span>
                      <input
                        type="time"
                        required
                        value={leaveStartTime}
                        onChange={(e) => setLeaveStartTime(e.target.value)}
                        className="w-full px-2 py-1.5 border border-slate-200 rounded-[4px] bg-white font-mono"
                      />
                    </label>
                    <label className="space-y-1">
                      <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">To Time</span>
                      <input
                        type="time"
                        required
                        value={leaveEndTime}
                        onChange={(e) => setLeaveEndTime(e.target.value)}
                        className="w-full px-2 py-1.5 border border-slate-200 rounded-[4px] bg-white font-mono"
                      />
                    </label>
                  </>
                )}

                <input
                  type="text"
                  value={leaveReason}
                  onChange={(e) => setLeaveReason(e.target.value)}
                  placeholder="Optional reason / HRMS reference"
                  className={`${
                    leaveScope === "CUSTOM_WINDOW" ? "md:col-span-3" : "md:col-span-5"
                  } px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white`}
                />

                <button
                  type="submit"
                  className="px-3 py-1.5 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white font-semibold btn-tactile"
                >
                  Record Leave
                </button>
              </div>
            </form>

            <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
              <div className="card-clean rounded-md bg-white overflow-hidden">
                <div className="px-4 py-2.5 bg-[#010440] text-white text-xs font-semibold">
                  Leaves on {leaveDate} ({leaves.length})
                </div>
                <div className="divide-y divide-slate-100 text-xs">
                  {leaves.map((l) => (
                    <div key={l.id} className="p-3 flex flex-wrap items-center justify-between gap-2">
                      <div>
                        <div className="font-semibold text-[#010440] flex flex-wrap items-center gap-1.5">
                          <span>{l.faculty_code ? `${l.faculty_code} · ${l.faculty_name}` : l.user_name}</span>
                          {l.role_snapshot && (
                            <span className="px-1.5 py-0.5 rounded bg-slate-100 text-slate-700 text-[10px] font-semibold">
                              {l.role_snapshot}
                            </span>
                          )}
                          <span
                            className={`px-1.5 py-0.5 rounded text-[10px] font-bold ${
                              l.status === "APPROVED"
                                ? "bg-emerald-50 text-emerald-800 border border-emerald-200"
                                : l.status === "PENDING"
                                ? "bg-amber-50 text-amber-800 border border-amber-200"
                                : "bg-slate-100 text-slate-600"
                            }`}
                          >
                            {l.status}
                          </span>
                        </div>
                        <div className="text-[11px] text-slate-500 mt-0.5">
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
                              className="px-2 py-0.5 rounded-[4px] bg-[#99A637] text-[#010440] text-[10px] font-bold"
                            >
                              Approve
                            </button>
                            <button
                              type="button"
                              onClick={() => void handleLeaveStatus(l.id, "REJECTED")}
                              className="px-2 py-0.5 rounded-[4px] bg-rose-100 text-rose-800 text-[10px] font-bold"
                            >
                              Reject
                            </button>
                          </>
                        )}
                        {l.status === "APPROVED" && (
                          <button
                            type="button"
                            onClick={() => void handleLeaveStatus(l.id, "CANCELLED")}
                            className="px-2 py-0.5 rounded-[4px] border border-slate-200 bg-white text-slate-600 text-[10px] font-semibold"
                          >
                            Cancel
                          </button>
                        )}
                        <span className="font-mono text-[10px] text-slate-400">{l.source}</span>
                      </div>
                    </div>
                  ))}
                  {leaves.length === 0 && (
                    <div className="p-6 text-center text-slate-500">No leaves marked for {leaveDate}.</div>
                  )}
                </div>
              </div>

              <div className="space-y-4">
                <div className="card-clean rounded-md bg-white overflow-hidden">
                  <div className="px-4 py-2.5 bg-[#010440] text-white text-xs font-semibold">
                    Active Floor Replacements ({overrides.length})
                  </div>
                  <div className="divide-y divide-slate-100 text-xs">
                    {overrides.map((ov) => (
                      <div key={ov.id} className="p-3">
                        <div className="font-semibold text-[#010440]">
                          {ov.replacement_floor_user_name} covering {ov.building_code} ({ov.floor_label})
                        </div>
                        <div className="text-[11px] text-slate-500">
                          For {ov.original_floor_user_name} · Assigned by {ov.assigned_by_name}
                        </div>
                      </div>
                    ))}
                    {overrides.length === 0 && (
                      <div className="p-4 text-center text-slate-500">
                        No floor overrides active for {leaveDate}.
                      </div>
                    )}
                  </div>
                </div>

                <div className="card-clean rounded-md bg-white overflow-hidden">
                  <div className="px-4 py-2.5 bg-[#010440] text-white text-xs font-semibold">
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
                          <div className="text-[11px] text-slate-500">
                            For {ov.original_user_name} · By {ov.assigned_by_name}
                          </div>
                        </div>
                        <button
                          type="button"
                          onClick={() => void handleDeactivateStaffCoverage(ov.id)}
                          className="px-2 py-1 rounded-[4px] border border-slate-200 bg-white text-slate-700 text-[10px] font-semibold"
                        >
                          Revoke
                        </button>
                      </div>
                    ))}
                    {staffOverrides.length === 0 && (
                      <div className="p-4 text-center text-slate-500">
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
        {tab === "compliance" && (
          <div className="card-clean rounded-md bg-white overflow-hidden">
            <div className="px-4 py-2.5 bg-[#010440] text-white text-xs font-semibold">
              Scheduler Publish Compliance &amp; Post-Cutoff Audit ({complianceLogs.length})
            </div>
            <div className="overflow-x-auto">
              <table className="w-full text-xs text-left tabular-nums">
                <thead className="bg-[#F6F8FA] border-b border-slate-200">
                  <tr>
                    <th className="px-3 py-2">Wing</th>
                    <th className="px-3 py-2">Schedule Date</th>
                    <th className="px-3 py-2">Event</th>
                    <th className="px-3 py-2">Cutoff</th>
                    <th className="px-3 py-2">Details</th>
                    <th className="px-3 py-2">Timestamp</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {complianceLogs.map((log) => (
                    <tr key={log.id}>
                      <td className="px-3 py-2 font-mono font-bold">{log.campus_code}</td>
                      <td className="px-3 py-2 font-mono">{log.schedule_date}</td>
                      <td className="px-3 py-2">
                        <span
                          className={`px-2 py-0.5 rounded text-[10px] font-bold border ${
                            log.event_type === "MISSED_CUTOFF"
                              ? "bg-rose-50 border-rose-200 text-rose-800"
                              : log.event_type === "PUBLISHED_ON_TIME"
                              ? "bg-[#99A637]/15 border-[#99A637]/50 text-[#010440]"
                              : "bg-amber-50 border-amber-200 text-amber-900"
                          }`}
                        >
                          {log.event_type}
                        </span>
                      </td>
                      <td className="px-3 py-2 font-mono">{log.cutoff_time}</td>
                      <td className="px-3 py-2 text-slate-600">{log.details}</td>
                      <td className="px-3 py-2 font-mono text-[11px]">{log.occurred_at}</td>
                    </tr>
                  ))}
                  {complianceLogs.length === 0 && (
                    <tr>
                      <td colSpan={6} className="px-3 py-8 text-center text-slate-500">
                        No publish compliance logs recorded yet.
                      </td>
                    </tr>
                  )}
                </tbody>
              </table>
            </div>
          </div>
        )}

        {/* TAB 5: BIRTHDAYS */}
        {tab === "birthdays" && (
          <div className="card-clean rounded-md bg-white overflow-hidden">
            <div className="px-4 py-2.5 bg-[#010440] text-white text-xs font-semibold flex items-center gap-1.5">
              <Cake className="w-3.5 h-3.5 text-[#99A637]" />
              Today &amp; Upcoming 7 Days Birthdays ({birthdays.length})
            </div>
            <div className="divide-y divide-slate-100 text-xs">
              {birthdays.map((b) => (
                <div
                  key={b.id}
                  className={`p-3.5 flex flex-wrap items-center justify-between gap-2 ${
                    b.is_today ? "bg-[#99A637]/10" : ""
                  }`}
                >
                  <div>
                    <div className="font-semibold text-[#010440]">
                      {b.code ? `${b.code} · ` : ""}
                      {b.name}
                    </div>
                    <div className="text-[11px] text-slate-500">
                      {b.kind} · {b.role} {b.campus_code ? `· ${b.campus_code}` : ""}
                    </div>
                  </div>
                  <div className="flex items-center gap-2">
                    <span className="font-mono font-bold text-[#3B4FBF]">{b.birth_day_label}</span>
                    <span
                      className={`px-2 py-0.5 rounded text-[10px] font-bold border ${
                        b.is_today
                          ? "bg-[#99A637] text-[#010440] border-[#99A637]"
                          : "bg-[#F6F8FA] text-slate-600 border-slate-200"
                      }`}
                    >
                      {b.is_today ? "Today!" : `In ${b.days_away}d`}
                    </span>
                  </div>
                </div>
              ))}
              {birthdays.length === 0 && (
                <div className="p-8 text-center text-slate-500">
                  No birthdays in the next 7 days (add Date of Birth in Profile Bio-Data to populate).
                </div>
              )}
            </div>
          </div>
        )}
      </div>
    </AppShell>
  );
}
