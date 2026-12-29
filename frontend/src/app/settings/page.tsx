"use client";

import React, { useCallback, useEffect, useState } from "react";
import {
  AlertTriangle,
  Bell,
  Building2,
  CheckCircle2,
  Clock,
  Plus,
  RotateCcw,
  Save,
  Send,
  Settings,
  Trash2,
} from "lucide-react";
import { AppShell } from "@/components/AppShell";
import { InfoHint } from "@/components/InfoHint";
import { LoadingState } from "@/components/LoadingState";
import { ApiError, apiRequest } from "@/lib/api";
import { getTodayIstYmd } from "@/lib/dateIst";
import { useAuthGuard } from "@/lib/useAuthGuard";
import type {
  OperationalPolicySettings,
  WingPolicyOverride,
  WingSlotReplacementItem,
  WingTimeSlotItem,
} from "@/lib/types";

interface WingConfigCampus {
  campus_id: number;
  code: string;
  name: string;
  short_name: string;
  lunch_window_start: string | null;
  lunch_window_end: string | null;
  lunch_break_enabled?: boolean | null;
  effective_lunch_window_start: string;
  effective_lunch_window_end: string;
  effective_lunch_break_enabled?: boolean;
  default_period_minutes?: number | null;
  effective_default_period_minutes?: number;
  global_lunch_window_start: string;
  global_lunch_window_end: string;
  global_lunch_break_enabled?: boolean;
  global_default_period_minutes?: number;
  is_wing_override: boolean;
  time_slots: WingTimeSlotItem[];
  slot_replacements?: WingSlotReplacementItem[];
}

function getSlotDurationMins(start: string, end: string): number {
  const [sh, sm] = (start || "0:0").split(":").map(Number);
  const [eh, em] = (end || "0:0").split(":").map(Number);
  const diff = (eh * 60 + em) - (sh * 60 + sm);
  return diff > 0 ? diff : 0;
}

function getTomorrowIstYmd(): string {
  const today = getTodayIstYmd();
  const [y, m, d] = today.split("-").map(Number);
  const dt = new Date(Date.UTC(y, (m || 1) - 1, (d || 1) + 1));
  return dt.toISOString().slice(0, 10);
}

export default function SettingsPage() {
  const { user, loading } = useAuthGuard({
    superAdminOnly: true,
  });
  const isSuperAdmin = Boolean(
    user && user.role !== "PLATFORM_OWNER" && (user.is_super_admin || user.role === "ADMIN_HEAD")
  );

  const [policy, setPolicy] = useState<OperationalPolicySettings | null>(null);
  const [busy, setBusy] = useState(true);
  const [saving, setSaving] = useState(false);
  const [bannerMsg, setBannerMsg] = useState<{ type: "ok" | "err"; text: string } | null>(null);

  // Global Operational Policy + Super Admin Daily Publish Time
  const [dailyPublishTime, setDailyPublishTime] = useState("18:00");
  const [schedulerSubmissionCutoff, setSchedulerSubmissionCutoff] = useState("17:00");
  const [eodOnTimeCutoff, setEodOnTimeCutoff] = useState("23:59");
  const [eodDeadlineMode, setEodDeadlineMode] = useState<"FIXED_CUTOFF" | "AFTER_LAST_CLASS">("FIXED_CUTOFF");
  const [eodAfterLastClassMinutes, setEodAfterLastClassMinutes] = useState("60");
  const [autoPublishEnabled, setAutoPublishEnabled] = useState(true);
  const [lunchStart, setLunchStart] = useState("13:00");
  const [lunchEnd, setLunchEnd] = useState("13:40");
  const [lunchBreakEnabled, setLunchBreakEnabled] = useState(true);
  const [midBreakMax, setMidBreakMax] = useState("40");
  const [crossWingTransitMax, setCrossWingTransitMax] = useState("20");
  const [lunchLateAlert, setLunchLateAlert] = useState("5");
  const [singleLateFlag, setSingleLateFlag] = useState("5");
  const [weeklyLateDays, setWeeklyLateDays] = useState("3");
  const [weeklyLateMins, setWeeklyLateMins] = useState("8");
  const [weeklyRequireBoth, setWeeklyRequireBoth] = useState(false);
  const [floorWindowMinutes, setFloorWindowMinutes] = useState("30");
  const [effectiveFrom, setEffectiveFrom] = useState(() => getTodayIstYmd());
  const [policyChangeNote, setPolicyChangeNote] = useState("");
  const [clDeductionEnabled, setClDeductionEnabled] = useState(true);
  const [staffClDeductionEnabled, setStaffClDeductionEnabled] = useState(false);
  const [staffPenaltyPointsPerHalfCl, setStaffPenaltyPointsPerHalfCl] = useState("9");
  const [staffPenaltyClStep, setStaffPenaltyClStep] = useState("0.5");
  const [staffPenaltyCarryForwardEnabled, setStaffPenaltyCarryForwardEnabled] = useState(true);
  const [staffPenaltyCycleDay, setStaffPenaltyCycleDay] = useState("10");
  const [staffPenaltyRules, setStaffPenaltyRules] = useState<
    Array<{
      id: number;
      code: string;
      name: string;
      target_role: string;
      default_points: number;
      is_active: boolean;
    }>
  >([]);
  const [penaltyPointsPerHalfCl, setPenaltyPointsPerHalfCl] = useState("9");
  const [penaltyClStep, setPenaltyClStep] = useState("0.5");
  const [penaltyCarryForwardEnabled, setPenaltyCarryForwardEnabled] = useState(true);
  const [penaltyCycleDay, setPenaltyCycleDay] = useState("10");
  const [caDispatchDay, setCaDispatchDay] = useState("1");
  const [caDispatchTime, setCaDispatchTime] = useState("09:00");
  const [autoSendCaEnabled, setAutoSendCaEnabled] = useState(true);
  const [autoNoticeOnLateApproval, setAutoNoticeOnLateApproval] = useState(false);
  const [dspSlipAlertLectures, setDspSlipAlertLectures] = useState("2");
  const [dspSlipAlertDays, setDspSlipAlertDays] = useState("2");
  const [defaultPeriodMinutes, setDefaultPeriodMinutes] = useState("80");
  const [dspRequireDelayReason, setDspRequireDelayReason] = useState(true);
  const [dspAutoShiftHoliday, setDspAutoShiftHoliday] = useState(true);
  const [dspAutoShiftLeave, setDspAutoShiftLeave] = useState(true);
  const [dspPenalizeUnexcusedLag, setDspPenalizeUnexcusedLag] = useState(false);
  const [canEditPenaltyRules, setCanEditPenaltyRules] = useState(false);
  const [penaltyRules, setPenaltyRules] = useState<
    Array<{
      id: number;
      code: string;
      name: string;
      category: string;
      default_points: number;
      is_automated: boolean;
      min_late_minutes?: number | null;
      max_late_minutes?: number | null;
      description: string | null;
      is_active: boolean;
    }>
  >([]);
  const [newRuleCode, setNewRuleCode] = useState("");
  const [newRuleName, setNewRuleName] = useState("");
  const [newRuleCategory, setNewRuleCategory] = useState("ACADEMIC");
  const [newRulePoints, setNewRulePoints] = useState("2");
  const [ruleBusyId, setRuleBusyId] = useState<number | null>(null);
  const [ruleMsg, setRuleMsg] = useState<{ type: "ok" | "err"; text: string } | null>(null);
  const [staffRuleMsg, setStaffRuleMsg] = useState<{ type: "ok" | "err"; text: string } | null>(null);
  const [showEmpInPdf, setShowEmpInPdf] = useState(false);
  const [requireRoomToPublish, setRequireRoomToPublish] = useState(true);
  const [wingPolicies, setWingPolicies] = useState<WingPolicyOverride[]>([]);

  // Per-Wing Time Slots & Wing Lunch Break (moved out of OCS into Settings)
  const [wingConfigs, setWingConfigs] = useState<WingConfigCampus[]>([]);
  const [activeWingId, setActiveWingId] = useState<number>(0);
  const [wingSlotsBusy, setWingSlotsBusy] = useState(false);
  const [wingSlotMsg, setWingSlotMsg] = useState<{ type: "ok" | "err"; text: string } | null>(null);
  const [wingLunchStart, setWingLunchStart] = useState("13:15");
  const [wingLunchEnd, setWingLunchEnd] = useState("14:00");
  const [wingLunchEnabled, setWingLunchEnabled] = useState<boolean | null>(null);
  const [wingPeriodMinutes, setWingPeriodMinutes] = useState("");
  const [wingEffectiveFrom, setWingEffectiveFrom] = useState(() => getTodayIstYmd());
  const [newSlotLabel, setNewSlotLabel] = useState("");
  const [newSlotStart, setNewSlotStart] = useState("08:00");
  const [newSlotEnd, setNewSlotEnd] = useState("09:20");
  const [newSlotEffectiveFrom, setNewSlotEffectiveFrom] = useState("");
  const [replacingSlot, setReplacingSlot] = useState<WingTimeSlotItem | null>(null);
  const [repNewStart, setRepNewStart] = useState("");
  const [repNewEnd, setRepNewEnd] = useState("");
  const [repNewLabel, setRepNewLabel] = useState("");
  const [repEffectiveFrom, setRepEffectiveFrom] = useState(getTomorrowIstYmd());
  const [repReason, setRepReason] = useState("");
  const [repApplyExisting, setRepApplyExisting] = useState(true);

  const syncActiveWingState = useCallback((list: WingConfigCampus[], preferredId?: number) => {
    const picked =
      (preferredId ? list.find((c) => c.campus_id === preferredId) : undefined) || list[0];
    if (!picked) {
      setActiveWingId(0);
      return;
    }
    setActiveWingId(picked.campus_id);
    setWingLunchStart(picked.effective_lunch_window_start || "13:15");
    setWingLunchEnd(picked.effective_lunch_window_end || "14:00");
    setWingLunchEnabled(
      picked.lunch_break_enabled === null || picked.lunch_break_enabled === undefined
        ? null
        : Boolean(picked.lunch_break_enabled)
    );
    setWingPeriodMinutes(
      picked.default_period_minutes != null ? String(picked.default_period_minutes) : ""
    );
  }, []);

  const restrictedWingId = user?.wing_restricted_campus_id ?? undefined;

  const loadSettings = useCallback(async () => {
    setBusy(true);
    try {
      const [polRes, wingRes] = await Promise.all([
        apiRequest<{ success: boolean; data: OperationalPolicySettings }>("/admin/settings"),
        apiRequest<{ success: boolean; data: { campuses: WingConfigCampus[] } }>("/ocs/wing-config?include_history=1"),
      ]);
      const p = polRes.data;
      setPolicy(p);
      setDailyPublishTime(p.daily_publish_time || "18:00");
      setSchedulerSubmissionCutoff(p.scheduler_submission_cutoff || "17:00");
      setEodOnTimeCutoff(p.eod_on_time_cutoff || "23:59");
      setEodDeadlineMode(p.eod_deadline_mode === "AFTER_LAST_CLASS" ? "AFTER_LAST_CLASS" : "FIXED_CUTOFF");
      setEodAfterLastClassMinutes(String(p.eod_after_last_class_minutes ?? 60));
      setAutoPublishEnabled(p.auto_publish_enabled !== false);
      setLunchStart(p.lunch_window_start);
      setLunchEnd(p.lunch_window_end);
      setLunchBreakEnabled(p.lunch_break_enabled !== false);
      setMidBreakMax(String(p.mid_break_max_minutes));
      setCrossWingTransitMax(String(p.cross_wing_transit_max_minutes ?? 20));
      setLunchLateAlert(String(p.lunch_break_late_alert_minutes));
      setSingleLateFlag(String(p.single_class_late_flag_minutes));
      setWeeklyLateDays(String(p.weekly_late_days_threshold));
      setWeeklyLateMins(String(p.weekly_late_total_minutes_threshold));
      setWeeklyRequireBoth(Boolean(p.weekly_flag_require_both));
      setFloorWindowMinutes(String(p.floor_submission_window_minutes ?? 30));
      setClDeductionEnabled(p.cl_deduction_enabled !== false);
      setStaffClDeductionEnabled(Boolean(p.staff_cl_deduction_enabled ?? false));
      setStaffPenaltyPointsPerHalfCl(String(p.staff_penalty_points_per_half_cl ?? 9));
      setStaffPenaltyClStep(String(p.staff_penalty_cl_step ?? 0.5));
      setStaffPenaltyCarryForwardEnabled(p.staff_penalty_carry_forward_enabled !== false);
      setStaffPenaltyCycleDay(String(p.staff_penalty_cycle_day ?? 10));
      setPenaltyPointsPerHalfCl(String(p.penalty_points_per_half_cl ?? 9));
      setPenaltyClStep(String(p.penalty_cl_step ?? 0.5));
      setPenaltyCarryForwardEnabled(p.penalty_carry_forward_enabled !== false);
      setPenaltyCycleDay(String(p.penalty_cycle_day ?? 10));
      setCaDispatchDay(String(p.ca_dispatch_day ?? 1));
      setCaDispatchTime(p.ca_dispatch_time || "09:00");
      setAutoSendCaEnabled(p.auto_send_ca_enabled !== false);
      setAutoNoticeOnLateApproval(Boolean(p.auto_notice_on_late_approval ?? false));
      setDspSlipAlertLectures(String(p.dsp_slip_alert_lectures ?? 2));
      setDspSlipAlertDays(String(p.dsp_slip_alert_days ?? 2));
      setDefaultPeriodMinutes(String(p.default_period_minutes ?? 80));
      setDspRequireDelayReason(p.dsp_require_delay_reason !== false);
      setDspAutoShiftHoliday(p.dsp_auto_shift_holiday !== false);
      setDspAutoShiftLeave(p.dsp_auto_shift_leave !== false);
      setDspPenalizeUnexcusedLag(Boolean(p.dsp_penalize_unexcused_lag ?? false));
      try {
        const rulesRes = await apiRequest<{
          success: boolean;
          data: Array<{
            id: number;
            code: string;
            name: string;
            category: string;
            default_points: number;
            is_automated: boolean;
            min_late_minutes?: number | null;
            max_late_minutes?: number | null;
            description: string | null;
            is_active: boolean;
          }>;
        }>("/governance/penalty-rules");
        setPenaltyRules(rulesRes.data || []);
        setCanEditPenaltyRules(true);
      } catch {
        setCanEditPenaltyRules(false);
        // Non-super-admin users won't edit penalty rules
      }
      try {
        const staffRulesRes = await apiRequest<{
          success: boolean;
          data: Array<{
            id: number;
            code: string;
            name: string;
            target_role: string;
            default_points: number;
            is_active: boolean;
          }>;
        }>("/governance/staff-penalty-rules");
        setStaffPenaltyRules(staffRulesRes.data || []);
      } catch {
        setStaffPenaltyRules([]);
      }
      setShowEmpInPdf(Boolean(p.show_emp_in_pdf ?? false));
      setRequireRoomToPublish(p.require_room_to_publish !== false);
      setWingPolicies(p.wing_policies || []);

      const list = wingRes.data.campuses || [];
      setWingConfigs(list);
      syncActiveWingState(list, restrictedWingId);
    } catch (err) {
      setBannerMsg({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to load settings.",
      });
    } finally {
      setBusy(false);
    }
  }, [syncActiveWingState, restrictedWingId]);

  const reloadWingConfig = useCallback(
    async (keepCampusId?: number) => {
      const res = await apiRequest<{
        success: boolean;
        data: { campuses: WingConfigCampus[] };
      }>("/ocs/wing-config?include_history=1");
      const list = res.data.campuses || [];
      setWingConfigs(list);
      syncActiveWingState(list, keepCampusId ?? activeWingId);
    },
    [activeWingId, syncActiveWingState]
  );

  useEffect(() => {
    if (!user || !isSuperAdmin) return;
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) void loadSettings();
    });
    return () => {
      cancelled = true;
    };
  }, [user, isSuperAdmin, loadSettings]);

  const activeWingCfg = wingConfigs.find((c) => c.campus_id === activeWingId) || wingConfigs[0] || null;

  function updateWingPolicyField(campusId: number, patch: Partial<WingPolicyOverride>) {
    setWingPolicies((prev) =>
      prev.map((w) => {
        if (w.campus_id !== campusId) return w;
        const next = { ...w, ...patch };
        next.is_wing_override = Boolean(
          next.lunch_window_start ||
            next.lunch_window_end ||
            (next.lunch_break_enabled !== null && next.lunch_break_enabled !== undefined) ||
            next.mid_break_max_minutes !== null ||
            (next.cross_wing_transit_max_minutes !== null &&
              next.cross_wing_transit_max_minutes !== undefined) ||
            next.lunch_break_late_alert_minutes !== null ||
            (next.default_period_minutes !== null && next.default_period_minutes !== undefined)
        );
        return next;
      })
    );
  }

  function resetWingPolicyToGlobal(campusId: number) {
    updateWingPolicyField(campusId, {
      lunch_window_start: null,
      lunch_window_end: null,
      lunch_break_enabled: null,
      mid_break_max_minutes: null,
      cross_wing_transit_max_minutes: null,
      lunch_break_late_alert_minutes: null,
      default_period_minutes: null,
      is_wing_override: false,
    });
  }

  async function savePolicy(e: React.FormEvent) {
    e.preventDefault();
    if (!isSuperAdmin) return;
    setSaving(true);
    setBannerMsg(null);
    try {
      const res = await apiRequest<{
        success: boolean;
        message?: string;
        data: OperationalPolicySettings;
      }>("/admin/settings", {
        method: "PUT",
        body: JSON.stringify({
          effective_from: effectiveFrom || getTodayIstYmd(),
          policy_change_note: policyChangeNote.trim() || undefined,
          daily_publish_time: dailyPublishTime,
          scheduler_submission_cutoff: schedulerSubmissionCutoff,
          eod_on_time_cutoff: eodOnTimeCutoff,
          eod_deadline_mode: eodDeadlineMode,
          eod_after_last_class_minutes: Math.max(5, Math.min(720, Number(eodAfterLastClassMinutes || 60))),
          auto_publish_enabled: autoPublishEnabled,
          lunch_window_start: lunchStart,
          lunch_window_end: lunchEnd,
          lunch_break_enabled: lunchBreakEnabled,
          mid_break_max_minutes: Number(midBreakMax),
          cross_wing_transit_max_minutes: Number(crossWingTransitMax),
          lunch_break_late_alert_minutes: Number(lunchLateAlert),
          single_class_late_flag_minutes: Number(singleLateFlag),
          weekly_late_days_threshold: Number(weeklyLateDays),
          weekly_late_total_minutes_threshold: Number(weeklyLateMins),
          weekly_flag_require_both: weeklyRequireBoth,
          floor_submission_window_minutes: Number(floorWindowMinutes),
          cl_deduction_enabled: clDeductionEnabled,
          staff_cl_deduction_enabled: staffClDeductionEnabled,
          staff_penalty_points_per_half_cl:
            Number(staffPenaltyPointsPerHalfCl) >= 1 ? Number(staffPenaltyPointsPerHalfCl) : 9,
          staff_penalty_cl_step:
            Number(staffPenaltyClStep) >= 0.25 ? Number(staffPenaltyClStep) : 0.5,
          staff_penalty_carry_forward_enabled: staffPenaltyCarryForwardEnabled,
          staff_penalty_cycle_day:
            Number(staffPenaltyCycleDay) >= 1 ? Number(staffPenaltyCycleDay) : 10,
          penalty_points_per_half_cl: Number(penaltyPointsPerHalfCl) >= 1 ? Number(penaltyPointsPerHalfCl) : 9,
          penalty_cl_step: Number(penaltyClStep) >= 0.25 ? Number(penaltyClStep) : 0.5,
          penalty_carry_forward_enabled: penaltyCarryForwardEnabled,
          penalty_cycle_day: Number(penaltyCycleDay) >= 1 ? Number(penaltyCycleDay) : 10,
          ca_dispatch_day: Number(caDispatchDay) >= 1 ? Number(caDispatchDay) : 1,
          ca_dispatch_time: caDispatchTime || "09:00",
          auto_send_ca_enabled: autoSendCaEnabled,
          auto_notice_on_late_approval: autoNoticeOnLateApproval,
          dsp_slip_alert_lectures: Number(dspSlipAlertLectures || 2),
          dsp_slip_alert_days: Number(dspSlipAlertDays || 2),
          default_period_minutes: Math.max(20, Math.min(240, Number(defaultPeriodMinutes || 80))),
          dsp_require_delay_reason: dspRequireDelayReason,
          dsp_auto_shift_holiday: dspAutoShiftHoliday,
          dsp_auto_shift_leave: dspAutoShiftLeave,
          dsp_penalize_unexcused_lag: dspPenalizeUnexcusedLag,
          show_emp_in_pdf: showEmpInPdf,
          require_room_to_publish: requireRoomToPublish,
          wing_policies: wingPolicies.map((w) => ({
            campus_id: w.campus_id,
            lunch_window_start: w.lunch_window_start || null,
            lunch_window_end: w.lunch_window_end || null,
            lunch_break_enabled:
              w.lunch_break_enabled === null || w.lunch_break_enabled === undefined
                ? null
                : Boolean(w.lunch_break_enabled),
            mid_break_max_minutes:
              w.mid_break_max_minutes !== null && w.mid_break_max_minutes !== undefined
                ? Number(w.mid_break_max_minutes)
                : null,
            cross_wing_transit_max_minutes:
              w.cross_wing_transit_max_minutes !== null &&
              w.cross_wing_transit_max_minutes !== undefined
                ? Number(w.cross_wing_transit_max_minutes)
                : null,
            lunch_break_late_alert_minutes:
              w.lunch_break_late_alert_minutes !== null &&
              w.lunch_break_late_alert_minutes !== undefined
                ? Number(w.lunch_break_late_alert_minutes)
                : null,
            default_period_minutes:
              w.default_period_minutes !== null &&
              w.default_period_minutes !== undefined
                ? Number(w.default_period_minutes)
                : null,
          })),
        }),
      });
      setPolicy(res.data);
      setWingPolicies(res.data.wing_policies || []);
      setPolicyChangeNote("");
      await reloadWingConfig();
      setBannerMsg({
        type: "ok",
        text: res.message || "Policy and wing settings saved.",
      });
    } catch (err) {
      setBannerMsg({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to save policy settings.",
      });
    } finally {
      setSaving(false);
    }
  }

  async function handleSaveWingLunch(useGlobalDefault = false) {
    if (!activeWingCfg || wingSlotsBusy) return;
    if (!useGlobalDefault && wingLunchEnd <= wingLunchStart) {
      setWingSlotMsg({ type: "err", text: "Lunch End must be strictly after Lunch Start." });
      return;
    }
    if (!useGlobalDefault && wingPeriodMinutes.trim() !== "") {
      const pm = Number(wingPeriodMinutes);
      if (!Number.isFinite(pm) || pm < 20 || pm > 240) {
        setWingSlotMsg({
          type: "err",
          text: "Wing Period Duration must be between 20 and 240 minutes (or leave blank to inherit Global).",
        });
        return;
      }
    }
    setWingSlotsBusy(true);
    setWingSlotMsg(null);
    try {
      const res = await apiRequest<{ success: boolean; message?: string }>("/ocs/wing-lunch", {
        method: "PUT",
        body: JSON.stringify({
          campus_id: activeWingCfg.campus_id,
          effective_from: wingEffectiveFrom || getTodayIstYmd(),
          lunch_window_start: useGlobalDefault ? null : wingLunchStart,
          lunch_window_end: useGlobalDefault ? null : wingLunchEnd,
          lunch_break_enabled: useGlobalDefault ? null : wingLunchEnabled,
          default_period_minutes: useGlobalDefault
            ? null
            : wingPeriodMinutes.trim() === ""
              ? null
              : Math.round(Number(wingPeriodMinutes)),
        }),
      });
      setWingSlotMsg({ type: "ok", text: res.message || "Wing lunch break updated." });
      await reloadWingConfig(activeWingCfg.campus_id);
      if (isSuperAdmin) {
        const polRefresh = await apiRequest<{ success: boolean; data: OperationalPolicySettings }>("/admin/settings");
        setPolicy(polRefresh.data);
        setWingPolicies(polRefresh.data.wing_policies || []);
      }
    } catch (err) {
      setWingSlotMsg({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to update wing lunch break.",
      });
    } finally {
      setWingSlotsBusy(false);
    }
  }

  async function handleAddWingSlot(e: React.FormEvent) {
    e.preventDefault();
    if (!activeWingCfg || wingSlotsBusy) return;
    if (newSlotEnd <= newSlotStart) {
      setWingSlotMsg({ type: "err", text: "End time must be strictly after Start time." });
      return;
    }
    setWingSlotsBusy(true);
    setWingSlotMsg(null);
    try {
      const res = await apiRequest<{ success: boolean; message?: string }>("/ocs/wing-time-slots", {
        method: "POST",
        body: JSON.stringify({
          campus_id: activeWingCfg.campus_id,
          label: newSlotLabel.trim() || null,
          start_time: newSlotStart,
          end_time: newSlotEnd,
          effective_from: newSlotEffectiveFrom || null,
          sort_order: (activeWingCfg.time_slots || []).filter((s) => s.is_active && !s.effective_to).length + 1,
        }),
      });
      setNewSlotLabel("");
      setNewSlotEffectiveFrom("");
      setWingSlotMsg({ type: "ok", text: res.message || "Wing time slot added." });
      await reloadWingConfig(activeWingCfg.campus_id);
    } catch (err) {
      setWingSlotMsg({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to add wing time slot.",
      });
    } finally {
      setWingSlotsBusy(false);
    }
  }

  function startReplaceWingSlot(slot: WingTimeSlotItem) {
    setReplacingSlot(slot);
    setRepNewStart(slot.start_time);
    setRepNewEnd(slot.end_time);
    setRepNewLabel(slot.label || "");
    setRepEffectiveFrom(getTomorrowIstYmd());
    setRepReason("");
    setRepApplyExisting(true);
    setWingSlotMsg(null);
  }

  async function handleConfirmReplaceWingSlot(e: React.FormEvent) {
    e.preventDefault();
    if (!activeWingCfg || !replacingSlot || wingSlotsBusy) return;
    if (repNewEnd <= repNewStart) {
      setWingSlotMsg({ type: "err", text: "New End time must be strictly after New Start time." });
      return;
    }
    if (!repEffectiveFrom) {
      setWingSlotMsg({ type: "err", text: "Select an Effective From date." });
      return;
    }
    setWingSlotsBusy(true);
    setWingSlotMsg(null);
    try {
      const res = await apiRequest<{ success: boolean; message?: string }>(
        `/ocs/wing-time-slots/${replacingSlot.id}/replace`,
        {
          method: "POST",
          body: JSON.stringify({
            new_start_time: repNewStart,
            new_end_time: repNewEnd,
            new_label: repNewLabel.trim() || null,
            effective_from: repEffectiveFrom,
            reason: repReason.trim() || null,
            apply_to_existing_schedules: repApplyExisting,
          }),
        }
      );
      setReplacingSlot(null);
      setWingSlotMsg({
        type: "ok",
        text: res.message || "Slot time replaced from selected date onward.",
      });
      await reloadWingConfig(activeWingCfg.campus_id);
    } catch (err) {
      setWingSlotMsg({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to replace slot time.",
      });
    } finally {
      setWingSlotsBusy(false);
    }
  }

  async function handleDeleteWingSlot(slot: WingTimeSlotItem) {
    if (!activeWingCfg || wingSlotsBusy) return;
    setWingSlotsBusy(true);
    setWingSlotMsg(null);
    try {
      const res = await apiRequest<{ success: boolean; message?: string }>(
        `/ocs/wing-time-slots/${slot.id}`,
        { method: "DELETE" }
      );
      if (replacingSlot?.id === slot.id) setReplacingSlot(null);
      setWingSlotMsg({ type: "ok", text: res.message || "Wing time slot removed." });
      await reloadWingConfig(activeWingCfg.campus_id);
    } catch (err) {
      setWingSlotMsg({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to remove wing time slot.",
      });
    } finally {
      setWingSlotsBusy(false);
    }
  }

  if (loading || !user) {
    return <LoadingState label="Loading Settings & Wing Configuration..." />;
  }

  return (
    <AppShell
      user={user}
      title="Settings & Policies"
      subtitle={
        isSuperAdmin
          ? "Publish timing, lunch breaks, period length, fault rules & wing overrides"
          : "Configure your wing's lunch break and default period duration"
      }
    >
      {busy ? (
        <LoadingState label="Fetching live settings & wing slots..." compact />
      ) : (
        <div className="w-full space-y-4">
          {bannerMsg && (
            <div
              role={bannerMsg.type === "err" ? "alert" : "status"}
              className={`px-3.5 py-2.5 rounded-[4px] border text-xs font-semibold flex items-center gap-2 ${
                bannerMsg.type === "ok"
                  ? "bg-[#99A637]/15 border-[#99A637] text-[#010440]"
                  : "bg-rose-50 border-rose-200 text-rose-800"
              }`}
            >
              {bannerMsg.type === "ok" ? (
                <CheckCircle2 className="w-4 h-4 shrink-0 text-[#495113]" />
              ) : (
                <AlertTriangle className="w-4 h-4 shrink-0 text-rose-700" />
              )}
              <span>{bannerMsg.text}</span>
            </div>
          )}

          {/* Section 0: Live Rule Overview Card */}
          <div className="card-clean rounded-md bg-white overflow-hidden">
            <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] flex flex-wrap items-center justify-between gap-2">
              <div className="text-xs font-semibold inline-flex items-center gap-1.5">
                <Settings className="w-3.5 h-3.5 text-[#3B4FBF]" />
                Active Operational Policy Summary
              </div>
              {policy?.updated_at && (
                <span className="text-[10px] font-medium px-2 py-0.5 rounded-[4px] bg-white border border-slate-200 text-slate-600">
                  Last updated by {policy.updated_by?.name || "System"}
                </span>
              )}
            </div>

            <div className="p-4 space-y-3 text-xs text-[#010440]">
              <div className="grid grid-cols-2 lg:grid-cols-4 gap-2.5">
                <div className="p-2.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200">
                  <div className="text-[10px] font-bold uppercase text-[#4B71BF]">
                    Daily Publish Cutoff
                  </div>
                  <div className="font-mono font-bold text-sm text-[#010440] mt-0.5 tabular-nums">
                    {dailyPublishTime} IST
                  </div>
                  <div className="text-[11px] text-slate-500">
                    Scheduler due: <strong className="font-mono text-[#010440]">{schedulerSubmissionCutoff} IST</strong>
                  </div>
                  <div className="text-[10px] text-slate-500 mt-0.5">
                    DPR Late Rule:{" "}
                    <strong className="text-[#3B4FBF]">
                      {eodDeadlineMode === "AFTER_LAST_CLASS"
                        ? `+${eodAfterLastClassMinutes || 60}m after last class`
                        : `Fixed ${eodOnTimeCutoff} IST`}
                    </strong>
                  </div>
                </div>

                <div className="p-2.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200">
                  <div className="text-[10px] font-bold uppercase text-[#4B71BF]">
                    Lunch &amp; Mid-Break
                  </div>
                  <div className="font-mono font-bold text-sm text-[#010440] mt-0.5 tabular-nums">
                    {lunchStart}–{lunchEnd} · {midBreakMax}m
                  </div>
                  <div className="text-[11px] text-slate-500">Transit credit: {crossWingTransitMax}m</div>
                </div>

                <div className="p-2.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200">
                  <div className="text-[10px] font-bold uppercase text-[#4B71BF]">
                    Late Flags &amp; Lunch Alert
                  </div>
                  <div className="font-mono font-bold text-sm text-[#010440] mt-0.5 tabular-nums">
                    ≥{singleLateFlag}m · {weeklyLateDays}d / {weeklyLateMins}m
                  </div>
                  <div className="text-[11px] text-slate-500">Lunch late alert ≥ {lunchLateAlert}m</div>
                </div>

                <div className="p-2.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200">
                  <div className="text-[10px] font-bold uppercase text-[#4B71BF]">
                    Period &amp; Floor Window
                  </div>
                  <div className="font-mono font-bold text-sm text-[#010440] mt-0.5 tabular-nums">
                    {defaultPeriodMinutes || 80}m / class
                  </div>
                  <div className="text-[11px] text-slate-500">
                    Floor window: {floorWindowMinutes || 30}m · {wingConfigs.length} wing(s)
                  </div>
                </div>
              </div>
            </div>
          </div>

          {/* Wing Admin Single-Wing Config (Super Admin manages all wings inside Per-Wing Rules below — no duplicate card) */}
          {!isSuperAdmin && (
            <div id="wing-slots" className="card-clean rounded-md bg-white overflow-hidden">
              <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] flex flex-wrap items-center justify-between gap-2">
                <div className="text-xs font-semibold inline-flex items-center gap-1.5">
                  <Clock className="w-3.5 h-3.5 text-[#3B4FBF]" />
                  Wing Lunch &amp; Period Defaults
                  <InfoHint
                    title="Wing Defaults"
                    text="Default lunch applies when no Lunch Break slot exists. Period minutes set the default for Lecture Plans and new slots in this wing."
                  />
                </div>
              </div>

              <div className="p-4 space-y-4 text-xs">
                <div className="flex flex-wrap items-center justify-between gap-3">
                  {user.wing_restricted_campus_id ? (
                    <div className="px-3 py-1.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200 font-semibold text-[#010440]">
                      Active Wing: {activeWingCfg ? `${activeWingCfg.code} — ${activeWingCfg.name}` : user.campus?.code || "Assigned Wing"}
                    </div>
                  ) : (
                    <div className="flex flex-wrap items-center gap-1.5">
                      {wingConfigs.map((wc) => (
                        <button
                          key={wc.campus_id}
                          type="button"
                          onClick={() => syncActiveWingState(wingConfigs, wc.campus_id)}
                          className={`px-3 py-1.5 rounded-[4px] border text-xs font-semibold btn-tactile ${
                            activeWingCfg?.campus_id === wc.campus_id
                              ? "bg-[#3B4FBF] !text-white border-[#3B4FBF]"
                              : "bg-white text-[#010440] border-slate-200 hover:border-[#3B4FBF]/45"
                          }`}
                        >
                          {wc.code}
                        </button>
                      ))}
                    </div>
                  )}
                </div>

                {wingSlotMsg && (
                  <div
                    className={`p-2.5 rounded-[4px] border text-xs font-medium ${
                      wingSlotMsg.type === "ok"
                        ? "bg-[#99A637]/15 border-[#99A637]/40 text-[#010440]"
                        : "bg-rose-50 border-rose-200 text-rose-900"
                    }`}
                  >
                    {wingSlotMsg.text}
                  </div>
                )}

                {activeWingCfg && (
                  <div className="max-w-2xl">
                    <div className="p-3.5 rounded-md border border-slate-200 bg-[#F6F8FA]/60 space-y-3 flex flex-col justify-between">
                      <div className="space-y-3">
                        <div className="flex items-center justify-between gap-2">
                          <span className="font-bold text-[#010440]">
                            {activeWingCfg.code} Rules
                          </span>
                          <span className="text-[10px] font-semibold px-2 py-0.5 rounded bg-white border border-slate-200 text-slate-700">
                            {activeWingCfg.is_wing_override ? "Custom Wing Rule" : "Inherits Global"}
                          </span>
                        </div>

                        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3">
                          <label className="space-y-1">
                            <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Lunch Banner</span>
                            <select
                              value={
                                wingLunchEnabled === null
                                  ? "INHERIT"
                                  : wingLunchEnabled
                                  ? "SHOW"
                                  : "HIDE"
                              }
                              onChange={(e) =>
                                setWingLunchEnabled(
                                  e.target.value === "INHERIT"
                                    ? null
                                    : e.target.value === "SHOW"
                                )
                              }
                              className="w-full px-2 py-1.5 text-xs border border-slate-200 rounded-[4px] bg-white text-[#010440] font-semibold"
                            >
                              <option value="INHERIT">
                                Inherit ({activeWingCfg.global_lunch_break_enabled !== false ? "Show" : "Hide"})
                              </option>
                              <option value="SHOW">Show in UI</option>
                              <option value="HIDE">Hide in UI</option>
                            </select>
                          </label>
                          <label className="space-y-1">
                            <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Lunch Start</span>
                            <input
                              type="time"
                              value={wingLunchStart}
                              onChange={(e) => setWingLunchStart(e.target.value)}
                              className="w-full px-2.5 py-1.5 text-xs border border-slate-200 rounded-[4px] bg-white tabular-nums"
                            />
                          </label>
                          <label className="space-y-1">
                            <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Lunch End</span>
                            <input
                              type="time"
                              value={wingLunchEnd}
                              onChange={(e) => setWingLunchEnd(e.target.value)}
                              className="w-full px-2.5 py-1.5 text-xs border border-slate-200 rounded-[4px] bg-white tabular-nums"
                            />
                          </label>
                          <label className="space-y-1">
                            <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Period (Min)</span>
                            <input
                              type="number"
                              min={20}
                              max={240}
                              step={5}
                              placeholder={String(activeWingCfg.global_default_period_minutes ?? (defaultPeriodMinutes || 80))}
                              value={wingPeriodMinutes}
                              onChange={(e) => setWingPeriodMinutes(e.target.value)}
                              className="w-full px-2.5 py-1.5 text-xs border border-slate-200 rounded-[4px] bg-white font-mono font-bold tabular-nums"
                            />
                          </label>
                          <label className="space-y-1">
                            <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Effective From</span>
                            <input
                              type="date"
                              min={getTodayIstYmd()}
                              value={wingEffectiveFrom}
                              onChange={(e) => setWingEffectiveFrom(e.target.value || getTodayIstYmd())}
                              className="w-full px-2 py-1.5 text-xs border border-slate-200 rounded-[4px] bg-white font-mono tabular-nums"
                            />
                          </label>
                        </div>
                      </div>

                      <div className="flex flex-wrap items-center justify-between gap-2 pt-2">
                        <span className="text-[11px] text-[#4B71BF]">
                          Past dates locked — applies forward from <span className="font-mono font-semibold text-[#010440]">{wingEffectiveFrom}</span>.
                        </span>
                        <div className="flex flex-wrap items-center gap-2">
                        {activeWingCfg.is_wing_override && (
                          <button
                            type="button"
                            disabled={wingSlotsBusy}
                            onClick={() => void handleSaveWingLunch(true)}
                            className="px-3 py-1.5 rounded-[4px] border border-slate-200 bg-white hover:border-[#3B4FBF]/45 text-xs font-semibold text-slate-700 btn-tactile disabled:opacity-60"
                          >
                            Use Global ({activeWingCfg.global_lunch_window_start}–{activeWingCfg.global_lunch_window_end} · {activeWingCfg.global_default_period_minutes ?? 80}m)
                          </button>
                        )}
                        <button
                          type="button"
                          disabled={wingSlotsBusy}
                          onClick={() => void handleSaveWingLunch(false)}
                          className="px-3.5 py-1.5 rounded-[4px] border-0 bg-[#010440] hover:bg-[#3B4FBF] text-white text-xs font-semibold btn-tactile disabled:opacity-60"
                        >
                          {wingEffectiveFrom > getTodayIstYmd()
                            ? `Schedule ${activeWingCfg.code} (${wingEffectiveFrom})`
                            : `Save ${activeWingCfg.code} Rules`}
                        </button>
                        </div>
                      </div>
                    </div>
                  </div>
                )}
              </div>
            </div>
          )}

          {/* Per-Wing Standard Time Slots & Effective-Date Replacement (Super Admin & Academic Head) */}
          <div id="wing-time-slots" className="card-clean rounded-md bg-white overflow-hidden">
            <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] flex flex-wrap items-center justify-between gap-2">
              <div className="text-xs font-semibold inline-flex items-center gap-1.5">
                <Clock className="w-3.5 h-3.5 text-[#3B4FBF]" />
                Wing-Wise Time Slots &amp; Date-Effective Slot Replacement
                <InfoHint
                  title="Wing Time Slots"
                  text="Add Slot in OCS strictly uses this wing's configured time slots. Replacing a slot time updates schedules from your chosen date onward while preserving past dates untouched."
                />
              </div>
              {activeWingCfg && (
                <span className="text-[10px] font-mono font-semibold text-[#495113]">
                  {activeWingCfg.code} · {(activeWingCfg.time_slots || []).filter((s) => s.is_active && !s.replaced_by_id).length} active slot(s)
                </span>
              )}
            </div>

            <div className="p-4 space-y-4 text-xs">
              <div className="flex flex-wrap items-center justify-between gap-2">
                {user.wing_restricted_campus_id ? (
                  <div className="px-3 py-1.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200 font-semibold text-[#010440]">
                    Active Wing: {activeWingCfg ? `${activeWingCfg.code} — ${activeWingCfg.name}` : user.campus?.code || "Assigned Wing"}
                  </div>
                ) : (
                  <div className="flex flex-wrap items-center gap-1.5">
                    {wingConfigs.map((wc) => (
                      <button
                        key={`wts-tab-${wc.campus_id}`}
                        type="button"
                        onClick={() => {
                          setReplacingSlot(null);
                          syncActiveWingState(wingConfigs, wc.campus_id);
                        }}
                        className={`px-3 py-1.5 rounded-[4px] border text-xs font-semibold btn-tactile ${
                          activeWingCfg?.campus_id === wc.campus_id
                            ? "bg-[#3B4FBF] !text-white border-[#3B4FBF]"
                            : "bg-white text-[#010440] border-slate-200 hover:border-[#3B4FBF]/45"
                        }`}
                      >
                        {wc.code}
                      </button>
                    ))}
                  </div>
                )}
              </div>

              {wingSlotMsg && (
                <div
                  className={`p-2.5 rounded-[4px] border text-xs font-medium ${
                    wingSlotMsg.type === "ok"
                      ? "bg-[#99A637]/15 border-[#99A637]/40 text-[#010440]"
                      : "bg-rose-50 border-rose-200 text-rose-900"
                  }`}
                >
                  {wingSlotMsg.text}
                </div>
              )}

              {activeWingCfg && (
                <>
                  {/* Add New Wing Slot Form */}
                  <form
                    onSubmit={handleAddWingSlot}
                    className="p-3 rounded-[4px] border border-slate-200 bg-[#F6F8FA] grid grid-cols-1 sm:grid-cols-5 gap-2.5 items-end"
                  >
                    <label className="space-y-1 sm:col-span-1">
                      <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Label</span>
                      <input
                        type="text"
                        value={newSlotLabel}
                        onChange={(e) => setNewSlotLabel(e.target.value)}
                        placeholder="e.g. Slot 1"
                        className="w-full px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white text-[#010440]"
                      />
                    </label>
                    <label className="space-y-1">
                      <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Start Time *</span>
                      <input
                        type="time"
                        required
                        value={newSlotStart}
                        onChange={(e) => setNewSlotStart(e.target.value)}
                        className="w-full px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white tabular-nums font-mono"
                      />
                    </label>
                    <label className="space-y-1">
                      <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">End Time *</span>
                      <input
                        type="time"
                        required
                        value={newSlotEnd}
                        onChange={(e) => setNewSlotEnd(e.target.value)}
                        className="w-full px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white tabular-nums font-mono"
                      />
                    </label>
                    <label className="space-y-1">
                      <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Effective From</span>
                      <input
                        type="date"
                        value={newSlotEffectiveFrom}
                        onChange={(e) => setNewSlotEffectiveFrom(e.target.value)}
                        className="w-full px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white tabular-nums"
                      />
                    </label>
                    <button
                      type="submit"
                      disabled={wingSlotsBusy}
                      className="inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white font-semibold btn-tactile disabled:opacity-60 h-[34px]"
                    >
                      <Plus className="w-3.5 h-3.5" />
                      Add Slot
                    </button>
                  </form>

                  {/* Active Wing Slots Table */}
                  <div className="overflow-x-auto border border-slate-200 rounded-[4px]">
                    <table className="w-full text-xs text-left tabular-nums">
                      <thead className="bg-[#F6F8FA] text-[#010440] border-b border-slate-200 text-[11px]">
                        <tr>
                          <th className="px-3 py-2">Label</th>
                          <th className="px-3 py-2">Time Range</th>
                          <th className="px-3 py-2">Duration</th>
                          <th className="px-3 py-2">Effective Window</th>
                          <th className="px-3 py-2 text-right">Actions</th>
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-slate-100">
                        {(activeWingCfg.time_slots || []).map((slot) => {
                          const dur = slot.duration_minutes ?? getSlotDurationMins(slot.start_time, slot.end_time);
                          const isSuperseded = Boolean(slot.replaced_by_id || slot.effective_to);
                          return (
                            <tr key={slot.id} className={isSuperseded ? "bg-slate-50/70 text-slate-500" : "hover:bg-[#F6F8FA]/60"}>
                              <td className="px-3 py-2 font-semibold text-[#010440]">
                                {slot.label || `Slot #${slot.sort_order}`}
                                {isSuperseded && (
                                  <span className="ml-1.5 px-1.5 py-0.5 rounded bg-amber-100 text-amber-900 text-[10px] font-bold">
                                    Replaced
                                  </span>
                                )}
                              </td>
                              <td className="px-3 py-2 font-mono font-bold text-[#010440]">
                                {slot.start_time}–{slot.end_time}
                              </td>
                              <td className="px-3 py-2 font-mono">{dur}m</td>
                              <td className="px-3 py-2 text-[11px]">
                                {slot.effective_from ? `From ${slot.effective_from}` : "Always"}
                                {slot.effective_to ? ` → ${slot.effective_to}` : ""}
                              </td>
                              <td className="px-3 py-2 text-right whitespace-nowrap space-x-1.5">
                                {!isSuperseded && (
                                  <button
                                    type="button"
                                    disabled={wingSlotsBusy}
                                    onClick={() => startReplaceWingSlot(slot)}
                                    className="px-2.5 py-1 rounded-[4px] border border-[#3B4FBF]/40 bg-[#EEF2FF] text-[#3B4FBF] hover:bg-[#3B4FBF] hover:text-white text-[11px] font-semibold btn-tactile"
                                  >
                                    Replace Time (From Date)
                                  </button>
                                )}
                                <button
                                  type="button"
                                  disabled={wingSlotsBusy}
                                  onClick={() => void handleDeleteWingSlot(slot)}
                                  className="inline-flex items-center gap-1 px-2 py-1 rounded-[4px] border border-slate-200 text-slate-500 hover:text-rose-700 hover:border-rose-300 text-[11px] font-semibold"
                                  title="Remove slot"
                                >
                                  <Trash2 className="w-3 h-3" />
                                </button>
                              </td>
                            </tr>
                          );
                        })}
                        {(activeWingCfg.time_slots || []).length === 0 && (
                          <tr>
                            <td colSpan={5} className="px-3 py-6 text-center text-slate-500">
                              No wing time slots added yet for {activeWingCfg.code}. Add slots above so OCS Add Slot enforces strict wing-slot timing.
                            </td>
                          </tr>
                        )}
                      </tbody>
                    </table>
                  </div>

                  {/* Inline Replace Slot Time From Effective Date Panel */}
                  {replacingSlot && (
                    <form
                      onSubmit={handleConfirmReplaceWingSlot}
                      className="p-3.5 rounded-[4px] border border-[#3B4FBF]/30 bg-[#EEF2FF]/45 space-y-3"
                    >
                      <div className="flex flex-wrap items-center justify-between gap-2">
                        <div className="font-bold text-[#010440]">
                          Replace Slot Time: {replacingSlot.label || "Slot"} ({replacingSlot.start_time}–{replacingSlot.end_time})
                        </div>
                        <button
                          type="button"
                          onClick={() => setReplacingSlot(null)}
                          className="text-[11px] font-semibold text-slate-600 hover:text-[#010440]"
                        >
                          Cancel
                        </button>
                      </div>
                      <div className="grid grid-cols-1 sm:grid-cols-4 gap-2.5">
                        <label className="space-y-1">
                          <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">New Start *</span>
                          <input
                            type="time"
                            required
                            value={repNewStart}
                            onChange={(e) => setRepNewStart(e.target.value)}
                            className="w-full px-2.5 py-1.5 border border-slate-300 rounded-[4px] bg-white font-mono tabular-nums"
                          />
                        </label>
                        <label className="space-y-1">
                          <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">New End *</span>
                          <input
                            type="time"
                            required
                            value={repNewEnd}
                            onChange={(e) => setRepNewEnd(e.target.value)}
                            className="w-full px-2.5 py-1.5 border border-slate-300 rounded-[4px] bg-white font-mono tabular-nums"
                          />
                        </label>
                        <label className="space-y-1">
                          <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">New Label</span>
                          <input
                            type="text"
                            value={repNewLabel}
                            onChange={(e) => setRepNewLabel(e.target.value)}
                            placeholder={replacingSlot.label || "Slot label"}
                            className="w-full px-2.5 py-1.5 border border-slate-300 rounded-[4px] bg-white"
                          />
                        </label>
                        <label className="space-y-1">
                          <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Effective From *</span>
                          <input
                            type="date"
                            required
                            value={repEffectiveFrom}
                            onChange={(e) => setRepEffectiveFrom(e.target.value)}
                            className="w-full px-2.5 py-1.5 border border-slate-300 rounded-[4px] bg-white tabular-nums"
                          />
                        </label>
                      </div>
                      <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5 items-center">
                        <input
                          type="text"
                          value={repReason}
                          onChange={(e) => setRepReason(e.target.value)}
                          placeholder="Reason (optional, e.g. Winter timetable shift)"
                          className="w-full px-2.5 py-1.5 border border-slate-300 rounded-[4px] bg-white"
                        />
                        <label className="flex items-center gap-2 cursor-pointer text-[11px] font-semibold text-[#010440]">
                          <input
                            type="checkbox"
                            checked={repApplyExisting}
                            onChange={(e) => setRepApplyExisting(e.target.checked)}
                          />
                          <span>Update existing OCS slots &amp; DPR tasks from {repEffectiveFrom} onward (history untouched)</span>
                        </label>
                      </div>
                      <div className="flex justify-end">
                        <button
                          type="submit"
                          disabled={wingSlotsBusy}
                          className="px-4 py-1.5 rounded-[4px] border-0 bg-[#010440] hover:bg-[#3B4FBF] text-white text-xs font-semibold btn-tactile disabled:opacity-60"
                        >
                          {wingSlotsBusy ? "Applying..." : `Apply Replacement From ${repEffectiveFrom}`}
                        </button>
                      </div>
                    </form>
                  )}

                  {/* Recent Slot Replacements Audit History */}
                  {(activeWingCfg.slot_replacements || []).length > 0 && (
                    <div className="space-y-1.5">
                      <div className="text-[10px] font-bold uppercase text-[#4B71BF]">
                        Recent Slot Replacements ({activeWingCfg.code})
                      </div>
                      <div className="overflow-x-auto border border-slate-200 rounded-[4px]">
                        <table className="w-full text-[11px] text-left tabular-nums">
                          <thead className="bg-[#F6F8FA] text-[#010440] border-b border-slate-200">
                            <tr>
                              <th className="px-2.5 py-1.5">Old Time</th>
                              <th className="px-2.5 py-1.5">New Time</th>
                              <th className="px-2.5 py-1.5">Effective From</th>
                              <th className="px-2.5 py-1.5">Updated Rows</th>
                              <th className="px-2.5 py-1.5">Reason / By</th>
                            </tr>
                          </thead>
                          <tbody className="divide-y divide-slate-100">
                            {(activeWingCfg.slot_replacements || []).map((rep) => (
                              <tr key={rep.id}>
                                <td className="px-2.5 py-1.5 font-mono text-slate-600">
                                  {rep.old_start_time}–{rep.old_end_time}
                                </td>
                                <td className="px-2.5 py-1.5 font-mono font-bold text-[#010440]">
                                  {rep.new_start_time}–{rep.new_end_time}
                                </td>
                                <td className="px-2.5 py-1.5 font-semibold text-[#3B4FBF]">
                                  {rep.effective_from}
                                </td>
                                <td className="px-2.5 py-1.5">
                                  {rep.affected_ocs_slots_count} OCS · {rep.affected_dpr_tasks_count} DPR
                                </td>
                                <td className="px-2.5 py-1.5 text-slate-600">
                                  {rep.reason || "—"}
                                  {rep.created_by_name ? ` (${rep.created_by_name})` : ""}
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
          </div>

          {isSuperAdmin && (
            <form id="policy-settings-form" onSubmit={savePolicy} className="space-y-4">
              {/* Super Admin Daily Scheduled Publish Dispatch Time */}
              <div className="card-clean rounded-md bg-white overflow-hidden">
                <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] flex flex-wrap items-center justify-between gap-2">
                  <div className="text-xs font-semibold inline-flex items-center gap-1.5">
                    <Send className="w-3.5 h-3.5 text-[#3B4FBF]" />
                    Daily Publish &amp; Submission Timing
                    <InfoHint
                      title="Publish Timing"
                      text="Set when schedulers should submit timetables and when daily auto-publish sends schedules to teachers."
                    />
                  </div>
                </div>

                <div className="p-4 grid grid-cols-1 md:grid-cols-2 gap-4 text-xs items-center">
                  <div className="space-y-3">
                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                      <label className="space-y-1 block">
                        <span className="text-[10px] font-bold uppercase text-[#4B71BF] inline-flex items-center gap-1">
                          Scheduler Due Time (IST)
                          <InfoHint
                            title="Scheduler Due Time"
                            text="Previous-day target time for tracking Early vs Late submissions in reports. Does not lock editing."
                          />
                        </span>
                        <input
                          type="time"
                          value={schedulerSubmissionCutoff}
                          onChange={(e) => setSchedulerSubmissionCutoff(e.target.value)}
                          required
                          className="w-full px-2.5 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white tabular-nums font-mono font-bold text-[#010440]"
                        />
                      </label>

                      <label className="space-y-1 block">
                        <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                          Scheduled Notification Cutoff Time (IST)
                        </span>
                        <input
                          type="time"
                          value={dailyPublishTime}
                          onChange={(e) => setDailyPublishTime(e.target.value)}
                          required
                          className="w-full px-2.5 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white tabular-nums font-mono font-bold text-[#010440]"
                        />
                      </label>

                      <label className="space-y-1 block">
                        <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                          Daily EOD On-Time Cutoff (IST)
                        </span>
                        <input
                          type="time"
                          value={eodOnTimeCutoff}
                          onChange={(e) => setEodOnTimeCutoff(e.target.value)}
                          required
                          className="w-full px-2.5 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white tabular-nums font-mono font-bold text-[#010440]"
                        />
                        <span className="block text-[10px] text-slate-500">
                          {eodDeadlineMode === "AFTER_LAST_CLASS"
                            ? "Fallback cutoff when a teacher has no classes on that day."
                            : "Used by Daily DPR Compliance to classify On Time vs Late Filled."}
                        </span>
                      </label>
                    </div>

                    {/* DPR Filing Deadline Mode (Global: After Last Class Grace vs Fixed Cutoff) */}
                    <div className="p-3 rounded-[4px] border border-[#3B4FBF]/25 bg-[#F6F8FA] space-y-2.5">
                      <div className="text-[10px] font-bold uppercase text-[#4B71BF]">
                        DPR Filing Deadline Mode (Global Late Rule)
                      </div>
                      <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
                        <label
                          className={`flex items-start gap-2 p-2 rounded-[4px] border cursor-pointer ${
                            eodDeadlineMode === "FIXED_CUTOFF"
                              ? "border-[#3B4FBF] bg-white"
                              : "border-slate-200 bg-white/60"
                          }`}
                        >
                          <input
                            type="radio"
                            name="eod_deadline_mode"
                            value="FIXED_CUTOFF"
                            checked={eodDeadlineMode === "FIXED_CUTOFF"}
                            onChange={() => setEodDeadlineMode("FIXED_CUTOFF")}
                            className="mt-0.5"
                          />
                          <span>
                            <strong className="text-[#010440] block">Fixed Daily Time</strong>
                            <span className="text-[10px] text-slate-500">
                              All teachers file before {eodOnTimeCutoff} IST.
                            </span>
                          </span>
                        </label>
                        <label
                          className={`flex items-start gap-2 p-2 rounded-[4px] border cursor-pointer ${
                            eodDeadlineMode === "AFTER_LAST_CLASS"
                              ? "border-[#3B4FBF] bg-white"
                              : "border-slate-200 bg-white/60"
                          }`}
                        >
                          <input
                            type="radio"
                            name="eod_deadline_mode"
                            value="AFTER_LAST_CLASS"
                            checked={eodDeadlineMode === "AFTER_LAST_CLASS"}
                            onChange={() => setEodDeadlineMode("AFTER_LAST_CLASS")}
                            className="mt-0.5"
                          />
                          <span>
                            <strong className="text-[#010440] block">After Teacher&apos;s Last Class</strong>
                            <span className="text-[10px] text-slate-500">
                              File within X min after last class ends, else LATE.
                            </span>
                          </span>
                        </label>
                      </div>
                      {eodDeadlineMode === "AFTER_LAST_CLASS" && (
                        <div className="flex flex-wrap items-center gap-2 pt-1">
                          <label className="text-[11px] font-semibold text-[#010440]">
                            Grace Window After Last Class (Minutes):
                          </label>
                          <input
                            type="number"
                            min={5}
                            max={720}
                            value={eodAfterLastClassMinutes}
                            onChange={(e) => setEodAfterLastClassMinutes(e.target.value)}
                            className="w-20 px-2 py-1 border border-slate-300 rounded-[4px] bg-white font-mono font-bold text-[#010440] tabular-nums"
                          />
                          <span className="text-[10px] text-slate-600">
                            (e.g., last class ends 4:30 PM + {eodAfterLastClassMinutes || 60}m → deadline updates automatically)
                          </span>
                        </div>
                      )}
                    </div>

                    <label className="flex items-start gap-2 cursor-pointer">
                      <input
                        type="checkbox"
                        checked={autoPublishEnabled}
                        onChange={(e) => setAutoPublishEnabled(e.target.checked)}
                        className="mt-0.5 rounded border-slate-300 text-[#3B4FBF] focus:ring-[#3B4FBF]"
                      />
                      <span>
                        <strong className="text-[#010440]">
                          Auto-publish all pending wings at {dailyPublishTime} IST
                        </strong>
                        <span className="block text-[10px] text-slate-500">
                          At {dailyPublishTime} IST every day, tomorrow&apos;s queued wing schedules and any remaining wing drafts automatically release to teachers.
                        </span>
                      </span>
                    </label>
                  </div>

                  <div className="p-3 rounded-[4px] bg-[#F6F8FA] border border-slate-200 text-[11px] text-slate-600 leading-relaxed space-y-1">
                    <div className="font-bold text-[#010440]">How Wing Publish &amp; Notifications Work:</div>
                    <p>
                      • Adding, editing, or deleting individual slots in OCS / DPR sends <strong>zero auto-notifications</strong> to teachers.
                      <br />• To notify a single teacher immediately about a change, open their profile in <strong>Faculty DPR</strong> and click <strong>Notify Schedule</strong>.
                      <br />• When wings finish adding slots and click <strong>Publish</strong>, alerts queue and go out to <strong>all teachers together at {dailyPublishTime} IST</strong> (if already dispatched, republishing alerts only edited teachers).
                    </p>
                  </div>
                </div>
              </div>

              <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                {/* Section 1: Cross-Wing Break & Lunch Window */}
                <div className="card-clean rounded-md bg-white overflow-hidden">
                  <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] flex items-center justify-between gap-2">
                    <h2 className="text-xs font-semibold flex items-center gap-1.5">
                      <Clock className="w-3.5 h-3.5 text-[#3B4FBF]" />
                      1. Cross-Wing Mid-Break &amp; Lunch Rules
                    </h2>
                    <span className="text-[10px] font-medium text-slate-500">Global Defaults</span>
                  </div>

                  <div className="p-4 space-y-3">
                    <label className="flex items-start gap-2.5 p-2.5 rounded-[4px] border border-slate-200 bg-[#F6F8FA] cursor-pointer text-xs">
                      <input
                        type="checkbox"
                        checked={lunchBreakEnabled}
                        onChange={(e) => setLunchBreakEnabled(e.target.checked)}
                        className="mt-0.5 rounded border-slate-300 text-[#3B4FBF] focus:ring-[#3B4FBF]"
                      />
                      <span className="space-y-0.5">
                        <span className="font-bold text-[#010440] block">
                          Show Default Lunch Break Banner in UI &amp; Grids ({lunchStart}–{lunchEnd})
                        </span>
                        <span className="text-[11px] text-slate-600 block">
                          OFF karne par automatic <span className="font-mono">LUNCH BREAK</span> row OCS Matrix, Division PDF aur Teacher Grids se hide ho jayegi (alag se add kiye gaye explicit Lunch / Room Break slots phir bhi dikhenge).
                        </span>
                      </span>
                    </label>

                    <div className="grid grid-cols-2 gap-3 text-xs">
                      <label className="space-y-1 block">
                        <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                          Lunch Window Start
                        </span>
                        <input
                          type="time"
                          value={lunchStart}
                          onChange={(e) => setLunchStart(e.target.value)}
                          required
                          className="w-full px-2.5 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white text-[#010440] tabular-nums"
                        />
                      </label>

                      <label className="space-y-1 block">
                        <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                          Lunch Window End
                        </span>
                        <input
                          type="time"
                          value={lunchEnd}
                          onChange={(e) => setLunchEnd(e.target.value)}
                          required
                          className="w-full px-2.5 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white text-[#010440] tabular-nums"
                        />
                      </label>
                    </div>

                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-1 text-xs">
                      <label className="space-y-1 block">
                        <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                          Max Mid-Break Working Time (Min)
                        </span>
                        <input
                          type="number"
                          min={0}
                          max={180}
                          value={midBreakMax}
                          onChange={(e) => setMidBreakMax(e.target.value)}
                          required
                          className="w-full px-2.5 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white tabular-nums font-mono font-bold text-[#010440]"
                        />
                      </label>

                      <label className="space-y-1 block">
                        <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                          Cross-Wing Transit Time (Min)
                        </span>
                        <input
                          type="number"
                          min={0}
                          max={120}
                          value={crossWingTransitMax}
                          onChange={(e) => setCrossWingTransitMax(e.target.value)}
                          required
                          className="w-full px-2.5 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white tabular-nums font-mono font-bold text-[#3B4FBF]"
                        />
                      </label>
                    </div>
                  </div>
                </div>

                {/* Section 2: Academic Head Punctuality Flag & Lunch Alert */}
                <div className="card-clean rounded-md bg-white overflow-hidden">
                  <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] flex items-center justify-between gap-2">
                    <h2 className="text-xs font-semibold flex items-center gap-1.5">
                      <Bell className="w-3.5 h-3.5 text-[#3B4FBF]" />
                      2. Academic Head Late Flags &amp; Lunch Late Alert
                    </h2>
                    <span className="text-[10px] font-medium text-slate-500">Punctuality Rules</span>
                  </div>

                  <div className="p-4 space-y-3">
                    <div className="grid grid-cols-2 gap-3 text-xs">
                      <label className="space-y-1 block">
                        <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                          Single-Class Late Flag (Min)
                        </span>
                        <input
                          type="number"
                          min={1}
                          max={60}
                          value={singleLateFlag}
                          onChange={(e) => setSingleLateFlag(e.target.value)}
                          required
                          className="w-full px-2.5 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white tabular-nums font-mono font-bold text-[#010440]"
                        />
                      </label>

                      <label className="space-y-1 block">
                        <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                          Lunch Break Late Alert (Min)
                        </span>
                        <input
                          type="number"
                          min={1}
                          max={60}
                          value={lunchLateAlert}
                          onChange={(e) => setLunchLateAlert(e.target.value)}
                          required
                          className="w-full px-2.5 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white tabular-nums font-mono font-bold text-[#010440]"
                        />
                      </label>
                    </div>

                    <div className="grid grid-cols-2 gap-3 text-xs pt-1">
                      <label className="space-y-1 block">
                        <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                          Weekly Late Days Limit
                        </span>
                        <input
                          type="number"
                          min={1}
                          max={7}
                          value={weeklyLateDays}
                          onChange={(e) => setWeeklyLateDays(e.target.value)}
                          required
                          className="w-full px-2.5 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white tabular-nums font-mono font-bold text-[#010440]"
                        />
                      </label>

                      <label className="space-y-1 block">
                        <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                          Weekly Cumulative Late (Min)
                        </span>
                        <input
                          type="number"
                          min={1}
                          max={300}
                          value={weeklyLateMins}
                          onChange={(e) => setWeeklyLateMins(e.target.value)}
                          required
                          className="w-full px-2.5 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white tabular-nums font-mono font-bold text-[#010440]"
                        />
                      </label>
                    </div>

                    <label className="flex items-start gap-2 pt-2 border-t border-slate-200/70 text-xs cursor-pointer">
                      <input
                        type="checkbox"
                        checked={weeklyRequireBoth}
                        onChange={(e) => setWeeklyRequireBoth(e.target.checked)}
                        className="mt-0.5 rounded border-slate-300 text-[#3B4FBF] focus:ring-[#3B4FBF]"
                      />
                      <span>
                        <strong className="text-[#010440]">Require BOTH Days &amp; Total Minutes strictly for Weekly Flag</strong>
                      </span>
                    </label>
                  </div>
                </div>
              </div>

              {/* Section 3: Teacher Fault Points, CL Deduction & CA Cycle (Teachers Only) */}
              <div className="card-clean rounded-md bg-white overflow-hidden">
                <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] flex flex-wrap items-center justify-between gap-2">
                  <div className="text-xs font-semibold">
                    3. Teacher Fault Points, CL Deduction &amp; CA Cycle (Teachers Only)
                  </div>
                  <span className="text-[10px] font-mono font-semibold text-[#495113]">
                    {clDeductionEnabled
                      ? `${penaltyPointsPerHalfCl || 9} pts = ${penaltyClStep || 0.5} CL · Cycle Day ${penaltyCycleDay || 10}`
                      : "CL Deduction: OFF · Fault Points Only"}
                  </span>
                </div>
                <div className="p-4 grid grid-cols-1 md:grid-cols-3 gap-4 text-xs items-end">
                  <div className="md:col-span-3 rounded-[4px] border border-slate-200 bg-[#F6F8FA] px-3 py-2.5">
                    <label className="flex items-start gap-2.5 text-xs cursor-pointer">
                      <input
                        type="checkbox"
                        checked={clDeductionEnabled}
                        onChange={(e) => setClDeductionEnabled(e.target.checked)}
                        className="mt-0.5 rounded border-slate-300 text-[#3B4FBF] focus:ring-[#3B4FBF]"
                      />
                      <span>
                        <strong className="text-[#010440] block">
                          Enable CL Deduction from Fault Points (Teachers Only)
                        </strong>
                        <span className="text-[11px] text-slate-500">
                          When unchecked, teacher fault points keep recording normally with zero CL deduction and no automatic CL notices. Does not affect Floor, Building, or OCS Scheduler notices.
                        </span>
                      </span>
                    </label>
                  </div>
                  <label className={`space-y-1 block ${!clDeductionEnabled ? "opacity-55" : ""}`}>
                    <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                      Fault Points Threshold per CL Step (e.g. 9 = 0.5 CL)
                    </span>
                    <input
                      type="number"
                      min={clDeductionEnabled ? 1 : 0}
                      max={50}
                      value={penaltyPointsPerHalfCl}
                      onChange={(e) => setPenaltyPointsPerHalfCl(e.target.value)}
                      disabled={!clDeductionEnabled}
                      required={clDeductionEnabled}
                      className="w-full px-2.5 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white disabled:bg-slate-100 tabular-nums font-mono font-bold text-[#010440]"
                    />
                    <span className="text-[10px] text-slate-500 block">
                      Approved points from Notices &amp; Auto-Late trigger CL deduction at this total.
                    </span>
                  </label>
                  <label className={`space-y-1 block ${!clDeductionEnabled ? "opacity-55" : ""}`}>
                    <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                      Monthly Penalty Cycle Day (1–28)
                    </span>
                    <input
                      type="number"
                      min={clDeductionEnabled ? 1 : 0}
                      max={28}
                      value={penaltyCycleDay}
                      onChange={(e) => setPenaltyCycleDay(e.target.value)}
                      disabled={!clDeductionEnabled}
                      required={clDeductionEnabled}
                      className="w-full px-2.5 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white disabled:bg-slate-100 tabular-nums font-mono font-bold text-[#010440]"
                    />
                  </label>
                  <label className={`space-y-1 block ${!clDeductionEnabled ? "opacity-55" : ""}`}>
                    <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                      CL Deduction Step (e.g. 0.5 CL)
                    </span>
                    <input
                      type="number"
                      step="0.25"
                      min={clDeductionEnabled ? 0.25 : 0}
                      max={5}
                      value={penaltyClStep}
                      onChange={(e) => setPenaltyClStep(e.target.value)}
                      disabled={!clDeductionEnabled}
                      required={clDeductionEnabled}
                      className="w-full px-2.5 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white disabled:bg-slate-100 tabular-nums font-mono font-bold text-[#010440]"
                    />
                  </label>
                  <div className="md:col-span-3 grid grid-cols-1 sm:grid-cols-3 gap-3 pt-2 border-t border-slate-200/70">
                    <label className={`space-y-1 block ${!autoSendCaEnabled ? "opacity-55" : ""}`}>
                      <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                        CA Auto-Dispatch Day (1–28)
                      </span>
                      <input
                        type="number"
                        min={autoSendCaEnabled ? 1 : 0}
                        max={28}
                        value={caDispatchDay}
                        onChange={(e) => setCaDispatchDay(e.target.value)}
                        disabled={!autoSendCaEnabled}
                        required={autoSendCaEnabled}
                        className="w-full px-2.5 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white disabled:bg-slate-100 tabular-nums font-mono font-bold text-[#010440]"
                      />
                    </label>
                    <label className={`space-y-1 block ${!autoSendCaEnabled ? "opacity-55" : ""}`}>
                      <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                        CA Auto-Dispatch Time (IST)
                      </span>
                      <input
                        type="time"
                        value={caDispatchTime}
                        onChange={(e) => setCaDispatchTime(e.target.value)}
                        disabled={!autoSendCaEnabled}
                        required={autoSendCaEnabled}
                        className="w-full px-2.5 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white disabled:bg-slate-100 tabular-nums font-mono font-bold text-[#010440]"
                      />
                    </label>
                    <div className="flex flex-col justify-end gap-2 pb-1">
                      <label className={`flex items-start gap-2 text-xs ${!clDeductionEnabled ? "opacity-55 cursor-not-allowed" : "cursor-pointer"}`}>
                        <input
                          type="checkbox"
                          checked={clDeductionEnabled && penaltyCarryForwardEnabled}
                          disabled={!clDeductionEnabled}
                          onChange={(e) => setPenaltyCarryForwardEnabled(e.target.checked)}
                          className="mt-0.5 rounded border-slate-300 text-[#3B4FBF] focus:ring-[#3B4FBF]"
                        />
                        <span className="inline-flex items-center gap-1">
                          <strong className="text-[#010440]">Carry forward remaining points</strong>
                          <InfoHint
                            title="Carry Forward"
                            text={`Example: ${penaltyPointsPerHalfCl || 9} pts = ${penaltyClStep || 0.5} CL. Leftover points move to next month's opening balance.`}
                          />
                        </span>
                      </label>
                      <label className="flex items-start gap-2 text-xs cursor-pointer">
                        <input
                          type="checkbox"
                          checked={autoSendCaEnabled}
                          onChange={(e) => setAutoSendCaEnabled(e.target.checked)}
                          className="mt-0.5 rounded border-slate-300 text-[#3B4FBF] focus:ring-[#3B4FBF]"
                        />
                        <span className="inline-flex items-center gap-1">
                          <strong className="text-[#010440]">Auto-send prior month to CA</strong>
                          <InfoHint
                            title="CA Auto-Send"
                            text={`Sends the monthly CL statement to CA on day ${caDispatchDay || 1} at ${caDispatchTime || "09:00"} IST.`}
                          />
                        </span>
                      </label>
                    </div>
                    <label className="flex items-start gap-2 text-xs cursor-pointer sm:col-span-3">
                      <input
                        type="checkbox"
                        checked={autoNoticeOnLateApproval}
                        onChange={(e) => setAutoNoticeOnLateApproval(e.target.checked)}
                        className="mt-0.5 rounded border-slate-300 text-[#3B4FBF] focus:ring-[#3B4FBF]"
                      />
                      <span className="inline-flex items-center gap-1">
                        <strong className="text-[#010440]">Auto-issue Notice when approving Auto-Late</strong>
                        <InfoHint
                          title="Auto Notice"
                          text="When ON, approving an Auto-Late entry creates its official PDF notice automatically. When OFF, issue it manually from Lecture Plans & Faults."
                        />
                      </span>
                    </label>
                  </div>
                </div>
              </div>

              {/* Section 3B: Fault Point Rules Catalog (Academic Head / Super Admin) — collapsed by default */}
              {(canEditPenaltyRules || penaltyRules.length > 0) && (
                <details className="card-clean rounded-md bg-white overflow-hidden group">
                  <summary className="px-4 py-2.5 bg-[#F6F8FA] border-b border-transparent group-open:border-slate-200 text-[#010440] flex flex-wrap items-center justify-between gap-2 cursor-pointer select-none list-none [&::-webkit-details-marker]:hidden min-h-[42px]">
                    <div className="text-xs font-semibold flex items-center gap-2">
                      <span>3B. Teacher Fault / Credit Point Rules Catalog ({penaltyRules.length})</span>
                      <span className="text-[10px] font-semibold px-2 py-1 sm:py-0.5 rounded-[4px] bg-white border border-slate-200 text-[#3B4FBF]">
                        <span className="group-open:hidden">Show Rules</span>
                        <span className="hidden group-open:inline">Hide Rules</span>
                      </span>
                    </div>
                    <span className="text-[10px] font-medium text-slate-500">
                      Click to view/edit Min–Max late minutes &amp; points
                    </span>
                  </summary>
                  <div className="p-4 space-y-3 text-xs">
                    {ruleMsg && (
                      <div
                        role={ruleMsg.type === "err" ? "alert" : "status"}
                        className={`px-3 py-2 rounded-[4px] border text-[11px] font-semibold ${
                          ruleMsg.type === "ok"
                            ? "bg-[#99A637]/15 border-[#99A637] text-[#010440]"
                            : "bg-rose-50 border-rose-200 text-rose-800"
                        }`}
                      >
                        {ruleMsg.text}
                      </div>
                    )}
                    <div className="overflow-x-auto ocs-scroll border border-slate-200 rounded-[4px]">
                      <table className="w-full min-w-[820px] text-xs text-left tabular-nums">
                        <thead className="bg-[#F6F8FA] text-[#010440] border-b border-slate-200 text-[11px]">
                          <tr>
                            <th className="px-3 py-2">Code</th>
                            <th className="px-3 py-2">Rule Name</th>
                            <th className="px-3 py-2">Category</th>
                            <th className="px-3 py-2">Type</th>
                            <th className="px-3 py-2">Minutes Range (Min – Max)</th>
                            <th className="px-3 py-2">Points</th>
                            <th className="px-3 py-2">Status</th>
                            <th className="px-3 py-2 text-right">Action</th>
                          </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                          {penaltyRules.map((rule) => (
                            <tr key={rule.id}>
                              <td className="px-3 py-2 font-mono font-bold text-[#3B4FBF] text-[11px] whitespace-nowrap">
                                {rule.code}
                              </td>
                              <td className="px-3 py-2 min-w-[180px]">
                                <input
                                  type="text"
                                  value={rule.name}
                                  maxLength={120}
                                  onChange={(e) => {
                                    const val = e.target.value;
                                    setPenaltyRules((prev) =>
                                      prev.map((r) => (r.id === rule.id ? { ...r, name: val } : r))
                                    );
                                  }}
                                  className="w-full px-2 py-1 border border-slate-200 rounded-[4px] bg-white text-xs text-[#010440]"
                                />
                                {rule.description && (
                                  <div className="text-[10px] text-slate-500 mt-0.5 leading-snug">
                                    {rule.description}
                                  </div>
                                )}
                              </td>
                              <td className="px-3 py-2">
                                <select
                                  value={rule.category}
                                  onChange={(e) => {
                                    const val = e.target.value;
                                    setPenaltyRules((prev) =>
                                      prev.map((r) =>
                                        r.id === rule.id ? { ...r, category: val } : r
                                      )
                                    );
                                  }}
                                  className="px-2 py-1 border border-slate-200 rounded-[4px] bg-white text-xs text-[#010440]"
                                >
                                  <option value="PUNCTUALITY">PUNCTUALITY</option>
                                  <option value="DISCIPLINE">DISCIPLINE</option>
                                  <option value="ACADEMIC">ACADEMIC</option>
                                  <option value="DUTY">DUTY</option>
                                  <option value="OTHER">OTHER</option>
                                </select>
                              </td>
                              <td className="px-3 py-2 text-[10px] font-mono whitespace-nowrap">
                                {rule.is_automated ? "AUTO" : "MANUAL_AH"}
                              </td>
                              <td className="px-3 py-2 whitespace-nowrap">
                                {rule.is_automated ? (
                                  <div className="inline-flex items-center gap-1">
                                    <input
                                      type="number"
                                      min={1}
                                      max={180}
                                      value={rule.min_late_minutes ?? ""}
                                      placeholder="Min"
                                      aria-label={`${rule.code} min late minutes`}
                                      onChange={(e) => {
                                        const raw = e.target.value;
                                        const val = raw === "" ? null : Math.max(1, Math.min(180, Number(raw) || 1));
                                        setPenaltyRules((prev) =>
                                          prev.map((r) =>
                                            r.id === rule.id ? { ...r, min_late_minutes: val } : r
                                          )
                                        );
                                      }}
                                      className="w-14 px-1.5 py-1 border border-slate-200 rounded-[4px] font-mono bg-white text-xs text-[#010440]"
                                    />
                                    <span className="text-slate-400">–</span>
                                    <input
                                      type="number"
                                      min={1}
                                      max={240}
                                      value={rule.max_late_minutes ?? ""}
                                      placeholder="∞"
                                      aria-label={`${rule.code} max late minutes`}
                                      onChange={(e) => {
                                        const raw = e.target.value;
                                        const val = raw === "" ? null : Math.max(1, Math.min(240, Number(raw) || 1));
                                        setPenaltyRules((prev) =>
                                          prev.map((r) =>
                                            r.id === rule.id ? { ...r, max_late_minutes: val } : r
                                          )
                                        );
                                      }}
                                      className="w-14 px-1.5 py-1 border border-slate-200 rounded-[4px] font-mono bg-white text-xs text-[#010440]"
                                    />
                                    <span className="text-[10px] text-slate-500">m</span>
                                  </div>
                                ) : (
                                  <span className="text-slate-400">—</span>
                                )}
                              </td>
                              <td className="px-3 py-2">
                                <input
                                  type="number"
                                  min={1}
                                  max={50}
                                  value={rule.default_points}
                                  onChange={(e) => {
                                    const val = Math.max(1, Math.min(50, Number(e.target.value || 1)));
                                    setPenaltyRules((prev) =>
                                      prev.map((r) =>
                                        r.id === rule.id ? { ...r, default_points: val } : r
                                      )
                                    );
                                  }}
                                  className="w-16 px-2 py-1 border border-slate-200 rounded-[4px] font-mono font-bold bg-white"
                                />
                              </td>
                              <td className="px-3 py-2 whitespace-nowrap">
                                <label className="inline-flex items-center gap-1.5 cursor-pointer text-[11px]">
                                  <input
                                    type="checkbox"
                                    checked={rule.is_active}
                                    onChange={(e) => {
                                      const checked = e.target.checked;
                                      setPenaltyRules((prev) =>
                                        prev.map((r) =>
                                          r.id === rule.id ? { ...r, is_active: checked } : r
                                        )
                                      );
                                    }}
                                  />
                                  {rule.is_active ? "Active" : "Paused"}
                                </label>
                              </td>
                              <td className="px-3 py-2 text-right whitespace-nowrap">
                                <button
                                  type="button"
                                  disabled={ruleBusyId === rule.id}
                                  onClick={async () => {
                                    if (!rule.name.trim()) {
                                      setRuleMsg({ type: "err", text: "Rule name cannot be empty." });
                                      return;
                                    }
                                    if (
                                      rule.is_automated &&
                                      rule.min_late_minutes != null &&
                                      rule.max_late_minutes != null &&
                                      rule.max_late_minutes < rule.min_late_minutes
                                    ) {
                                      setRuleMsg({
                                        type: "err",
                                        text: "Max late minutes must be greater than or equal to Min late minutes.",
                                      });
                                      return;
                                    }
                                    setRuleBusyId(rule.id);
                                    setRuleMsg(null);
                                    try {
                                      const payload: Record<string, unknown> = {
                                        name: rule.name.trim(),
                                        category: rule.category,
                                        default_points: rule.default_points,
                                        is_active: rule.is_active,
                                      };
                                      if (rule.is_automated) {
                                        payload.min_late_minutes = rule.min_late_minutes ?? null;
                                        payload.max_late_minutes = rule.max_late_minutes ?? null;
                                      }
                                      await apiRequest(`/governance/penalty-rules/${rule.id}`, {
                                        method: "PUT",
                                        body: JSON.stringify(payload),
                                      });
                                      const rangeLabel = rule.is_automated
                                        ? rule.min_late_minutes != null
                                          ? `, ${rule.min_late_minutes}${rule.max_late_minutes != null ? `–${rule.max_late_minutes}` : "+"}m`
                                          : ""
                                        : "";
                                      setRuleMsg({
                                        type: "ok",
                                        text: `Rule '${rule.name.trim()}' saved (${rule.category}${rangeLabel}, ${rule.default_points} pts, ${rule.is_active ? "Active" : "Paused"}).`,
                                      });
                                    } catch (err) {
                                      setRuleMsg({
                                        type: "err",
                                        text:
                                          err instanceof ApiError
                                            ? err.message
                                            : "Failed to update rule.",
                                      });
                                    } finally {
                                      setRuleBusyId(null);
                                    }
                                  }}
                                  className="px-2.5 py-1 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-[11px] font-semibold disabled:opacity-60"
                                >
                                  Save
                                </button>
                              </td>
                            </tr>
                          ))}
                        </tbody>
                      </table>
                    </div>

                    <div className="pt-2 border-t border-slate-100 grid grid-cols-1 sm:grid-cols-5 gap-2 items-end">
                      <input
                        type="text"
                        value={newRuleCode}
                        onChange={(e) => setNewRuleCode(e.target.value.toUpperCase().replace(/[^A-Z0-9_-]/g, ""))}
                        placeholder="CODE (e.g. DRESS_CODE)"
                        className="px-2.5 py-1.5 border border-slate-200 rounded-[4px] font-mono text-[11px]"
                      />
                      <input
                        type="text"
                        value={newRuleName}
                        onChange={(e) => setNewRuleName(e.target.value)}
                        placeholder="Rule Name"
                        className="px-2.5 py-1.5 border border-slate-200 rounded-[4px] text-[11px] sm:col-span-2"
                      />
                      <div className="flex gap-1.5">
                        <select
                          value={newRuleCategory}
                          onChange={(e) => setNewRuleCategory(e.target.value)}
                          className="flex-1 px-2 py-1.5 border border-slate-200 rounded-[4px] bg-white text-[11px]"
                        >
                          <option value="ACADEMIC">ACADEMIC</option>
                          <option value="PUNCTUALITY">PUNCTUALITY</option>
                          <option value="DISCIPLINE">DISCIPLINE</option>
                          <option value="DUTY">DUTY</option>
                          <option value="OTHER">OTHER</option>
                        </select>
                        <input
                          type="number"
                          min={1}
                          max={50}
                          value={newRulePoints}
                          onChange={(e) => setNewRulePoints(e.target.value)}
                          className="w-14 px-2 py-1.5 border border-slate-200 rounded-[4px] font-mono text-[11px]"
                        />
                      </div>
                      <button
                        type="button"
                        onClick={async () => {
                          if (!newRuleCode.trim() || !newRuleName.trim()) {
                            setRuleMsg({ type: "err", text: "Enter both rule code and name." });
                            return;
                          }
                          setRuleMsg(null);
                          try {
                            const res = await apiRequest<{
                              data: {
                                id: number;
                                code: string;
                                name: string;
                                category: string;
                                default_points: number;
                                is_automated: boolean;
                                description: string | null;
                                is_active: boolean;
                              };
                            }>("/governance/penalty-rules", {
                              method: "POST",
                              body: JSON.stringify({
                                code: newRuleCode.trim(),
                                name: newRuleName.trim(),
                                category: newRuleCategory,
                                default_points: Number(newRulePoints || 2),
                              }),
                            });
                            setPenaltyRules((prev) => [...prev, res.data]);
                            setNewRuleCode("");
                            setNewRuleName("");
                            setNewRulePoints("2");
                            setRuleMsg({ type: "ok", text: `Added new rule '${res.data.name}'.` });
                          } catch (err) {
                            setRuleMsg({
                              type: "err",
                              text: err instanceof ApiError ? err.message : "Failed to add rule.",
                            });
                          }
                        }}
                        className="px-3 py-1.5 rounded-[4px] border-0 bg-[#010440] hover:bg-[#3B4FBF] text-white text-xs font-semibold"
                      >
                        + Add Rule
                      </button>
                    </div>
                  </div>
                </details>
              )}

              {/* Section 4: Floor / Building / OCS Global Operations Policy (Separate from Teacher CL) */}
              <div className="card-clean rounded-md bg-white overflow-hidden">
                <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] flex flex-wrap items-center justify-between gap-2">
                  <div className="text-xs font-semibold">
                    4. Floor / Building / OCS Global Operations Policy
                  </div>
                  <span className="text-[10px] font-mono font-semibold text-[#3B4FBF]">
                    Floor Window: {floorWindowMinutes || 30} min · Separate from Teacher CL
                  </span>
                </div>
                <div className="p-4 grid grid-cols-1 md:grid-cols-3 gap-4 text-xs items-end">
                  <label className="space-y-1 block">
                    <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                      Floor Entry &amp; Exit Window (Min)
                    </span>
                    <input
                      type="number"
                      min={5}
                      max={1440}
                      value={floorWindowMinutes}
                      onChange={(e) => setFloorWindowMinutes(e.target.value)}
                      required
                      className="w-full px-2.5 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white tabular-nums font-mono font-bold text-[#010440]"
                    />
                    <span className="text-[10px] text-slate-500 block">
                      5–1440 min (up to 24 hrs). Applies to Floor Manager entry/exit logging &amp; Building oversight defaults.
                    </span>
                  </label>
                  <label className="flex items-start gap-2 text-xs cursor-pointer pb-1">
                    <input
                      type="checkbox"
                      checked={requireRoomToPublish}
                      onChange={(e) => setRequireRoomToPublish(e.target.checked)}
                      className="mt-0.5 rounded border-slate-300 text-[#3B4FBF] focus:ring-[#3B4FBF]"
                    />
                    <span className="inline-flex items-center gap-1">
                      <strong className="text-[#010440]">Require Room to Publish Timetable</strong>
                      <InfoHint
                        title="Room Requirement"
                        text="Blocks OCS Scheduler publish if any class or duty slot (excluding Lunch, Transit, and Biometric) has no room assigned."
                      />
                    </span>
                  </label>
                  <label className="flex items-start gap-2 text-xs cursor-pointer pb-1">
                    <input
                      type="checkbox"
                      checked={showEmpInPdf}
                      onChange={(e) => setShowEmpInPdf(e.target.checked)}
                      className="mt-0.5 rounded border-slate-300 text-[#3B4FBF] focus:ring-[#3B4FBF]"
                    />
                    <span>
                      <strong className="text-[#010440]">Show EMP Code in Faculty PDFs</strong>
                      <span className="block text-[11px] text-slate-500">
                        Hidden by default on printable teacher timetable cards and faculty reports.
                      </span>
                    </span>
                  </label>

                  {/* Separate Staff (Floor / Building / OCS) CL Deduction Policy — Default OFF */}
                  <div className="md:col-span-3 pt-3 border-t border-slate-200/70 space-y-3">
                    <div className="rounded-[4px] border border-slate-200 bg-[#F6F8FA] px-3 py-2.5 flex flex-wrap items-center justify-between gap-2">
                      <label className="flex items-start gap-2.5 text-xs cursor-pointer">
                        <input
                          type="checkbox"
                          checked={staffClDeductionEnabled}
                          onChange={(e) => setStaffClDeductionEnabled(e.target.checked)}
                          className="mt-0.5 rounded border-slate-300 text-[#3B4FBF] focus:ring-[#3B4FBF]"
                        />
                        <span>
                          <strong className="text-[#010440] block">
                            Enable CL Deduction for Staff (Floor / Building / OCS Scheduler)
                          </strong>
                          <span className="text-[11px] text-slate-500">
                            Separate from Teacher CL. Default OFF — fault rules &amp; CL PDF format stay ready so you can decide later whether and how much CL to deduct.
                          </span>
                        </span>
                      </label>
                      <span className="text-[10px] font-mono font-bold px-2 py-0.5 rounded-[4px] bg-white border border-slate-200 text-[#010440]">
                        {staffClDeductionEnabled
                          ? `ON · ${staffPenaltyPointsPerHalfCl || 9} pts = ${staffPenaltyClStep || 0.5} CL`
                          : "OFF · Tracking Format Ready"}
                      </span>
                    </div>

                    <div className="grid grid-cols-1 sm:grid-cols-4 gap-3 items-end">
                      <label className={`space-y-1 block ${!staffClDeductionEnabled ? "opacity-55" : ""}`}>
                        <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                          Staff Pts / CL Step
                        </span>
                        <input
                          type="number"
                          min={staffClDeductionEnabled ? 1 : 0}
                          max={50}
                          value={staffPenaltyPointsPerHalfCl}
                          onChange={(e) => setStaffPenaltyPointsPerHalfCl(e.target.value)}
                          disabled={!staffClDeductionEnabled}
                          required={staffClDeductionEnabled}
                          className="w-full px-2.5 py-2 border border-slate-200 rounded-[4px] bg-white disabled:bg-slate-100 font-mono font-bold text-[#010440]"
                        />
                      </label>
                      <label className={`space-y-1 block ${!staffClDeductionEnabled ? "opacity-55" : ""}`}>
                        <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                          Staff CL Step
                        </span>
                        <input
                          type="number"
                          step="0.25"
                          min={staffClDeductionEnabled ? 0.25 : 0}
                          max={5}
                          value={staffPenaltyClStep}
                          onChange={(e) => setStaffPenaltyClStep(e.target.value)}
                          disabled={!staffClDeductionEnabled}
                          required={staffClDeductionEnabled}
                          className="w-full px-2.5 py-2 border border-slate-200 rounded-[4px] bg-white disabled:bg-slate-100 font-mono font-bold text-[#010440]"
                        />
                      </label>
                      <label className={`space-y-1 block ${!staffClDeductionEnabled ? "opacity-55" : ""}`}>
                        <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                          Staff Cycle Day (1–28)
                        </span>
                        <input
                          type="number"
                          min={staffClDeductionEnabled ? 1 : 0}
                          max={28}
                          value={staffPenaltyCycleDay}
                          onChange={(e) => setStaffPenaltyCycleDay(e.target.value)}
                          disabled={!staffClDeductionEnabled}
                          required={staffClDeductionEnabled}
                          className="w-full px-2.5 py-2 border border-slate-200 rounded-[4px] bg-white disabled:bg-slate-100 font-mono font-bold text-[#010440]"
                        />
                      </label>
                      <label className={`flex items-start gap-2 text-xs pb-2 ${!staffClDeductionEnabled ? "opacity-55 cursor-not-allowed" : "cursor-pointer"}`}>
                        <input
                          type="checkbox"
                          checked={staffClDeductionEnabled && staffPenaltyCarryForwardEnabled}
                          disabled={!staffClDeductionEnabled}
                          onChange={(e) => setStaffPenaltyCarryForwardEnabled(e.target.checked)}
                          className="mt-0.5 rounded border-slate-300 text-[#3B4FBF]"
                        />
                        <span className="font-semibold text-[#010440]">Carry forward staff points</span>
                      </label>
                    </div>

                    {staffPenaltyRules.length > 0 && (
                      <details className="rounded-[4px] border border-slate-200 bg-[#F6F8FA] p-2.5">
                        <summary className="cursor-pointer text-xs font-semibold text-[#010440] py-1">
                          4B. Staff Fault Point Rules Catalog ({staffPenaltyRules.length} rules — separate from Teachers)
                        </summary>
                        {staffRuleMsg && (
                          <div
                            role={staffRuleMsg.type === "err" ? "alert" : "status"}
                            className={`mt-2 px-3 py-2 rounded-[4px] border text-[11px] font-semibold ${
                              staffRuleMsg.type === "ok"
                                ? "bg-[#99A637]/15 border-[#99A637] text-[#010440]"
                                : "bg-rose-50 border-rose-200 text-rose-800"
                            }`}
                          >
                            {staffRuleMsg.text}
                          </div>
                        )}
                        <div className="mt-2.5 overflow-x-auto ocs-scroll">
                          <table className="w-full min-w-[600px] text-[11px] text-left bg-white border border-slate-200">
                            <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440]">
                              <tr>
                                <th className="px-2.5 py-1.5">Code</th>
                                <th className="px-2.5 py-1.5">Role</th>
                                <th className="px-2.5 py-1.5">Rule Name</th>
                                <th className="px-2.5 py-1.5 text-right">Points</th>
                                <th className="px-2.5 py-1.5 text-right">Action</th>
                              </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                              {staffPenaltyRules.map((sr) => (
                                <tr key={sr.id}>
                                  <td className="px-2.5 py-1.5 font-mono font-semibold text-[#3B4FBF]">{sr.code}</td>
                                  <td className="px-2.5 py-1.5 text-slate-600">{sr.target_role.replace(/_/g, " ")}</td>
                                  <td className="px-2.5 py-1.5 font-medium text-[#010440]">{sr.name}</td>
                                  <td className="px-2.5 py-1.5 text-right">
                                    <input
                                      type="number"
                                      min={1}
                                      max={50}
                                      value={sr.default_points}
                                      disabled={!isSuperAdmin}
                                      onChange={(e) => {
                                        const v = Math.max(1, Math.min(50, Number(e.target.value) || 1));
                                        setStaffPenaltyRules((prev) =>
                                          prev.map((x) => (x.id === sr.id ? { ...x, default_points: v } : x))
                                        );
                                      }}
                                      className="w-14 px-1.5 py-0.5 border border-slate-200 rounded-[4px] text-right font-mono font-bold"
                                    />
                                  </td>
                                  <td className="px-2.5 py-1.5 text-right">
                                    {isSuperAdmin && (
                                      <button
                                        type="button"
                                        onClick={async () => {
                                          setStaffRuleMsg(null);
                                          try {
                                            await apiRequest(`/governance/staff-penalty-rules/${sr.id}`, {
                                              method: "PUT",
                                              body: JSON.stringify({ default_points: sr.default_points }),
                                            });
                                            setStaffRuleMsg({ type: "ok", text: `Saved ${sr.code} points (${sr.default_points} pt).` });
                                          } catch (err) {
                                            setStaffRuleMsg({ type: "err", text: err instanceof Error ? err.message : "Failed to save rule." });
                                          }
                                        }}
                                        className="px-2.5 py-1.5 sm:py-0.5 rounded-[4px] bg-[#EEF2FF] border border-[#3B4FBF]/30 text-[#010440] font-semibold min-h-[34px] sm:min-h-0"
                                      >
                                        Save
                                      </button>
                                    )}
                                  </td>
                                </tr>
                              ))}
                            </tbody>
                          </table>
                        </div>
                      </details>
                    )}
                  </div>
                </div>
              </div>

              {/* Section 5: Lecture Plan Tracking Rules */}
              <div className="card-clean rounded-md bg-white overflow-hidden">
                <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] flex flex-wrap items-center justify-between gap-2">
                  <div className="text-xs font-semibold inline-flex items-center gap-1.5">
                    5. Lecture Plan Tracking Rules
                    <InfoHint
                      title="Lecture Plan Rules"
                      text="Controls default period length (20–240 min), slip alert limits, and automatic date shifting on holidays or leave."
                    />
                  </div>
                  <span className="text-[10px] font-semibold text-[#495113]">
                    {defaultPeriodMinutes || 80}m / period · Alert: {dspSlipAlertLectures || 2}L / {dspSlipAlertDays || 2}d
                  </span>
                </div>
                <div className="p-4 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 text-xs">
                  <label className="space-y-1 block">
                    <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                      Default Period Duration (Min)
                    </span>
                    <input
                      type="number"
                      min={20}
                      max={240}
                      step={5}
                      value={defaultPeriodMinutes}
                      onChange={(e) => setDefaultPeriodMinutes(e.target.value)}
                      className="w-full px-2.5 py-2 border border-slate-200 rounded-[4px] font-mono font-bold tabular-nums"
                    />
                  </label>
                  <label className="space-y-1 block">
                    <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                      AH Alert Threshold (Lectures Behind)
                    </span>
                    <input
                      type="number"
                      min={1}
                      max={20}
                      value={dspSlipAlertLectures}
                      onChange={(e) => setDspSlipAlertLectures(e.target.value)}
                      className="w-full px-2.5 py-2 border border-slate-200 rounded-[4px] font-mono font-bold"
                    />
                  </label>
                  <label className="space-y-1 block">
                    <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                      AH Alert Threshold (Days Behind)
                    </span>
                    <input
                      type="number"
                      min={1}
                      max={30}
                      value={dspSlipAlertDays}
                      onChange={(e) => setDspSlipAlertDays(e.target.value)}
                      className="w-full px-2.5 py-2 border border-slate-200 rounded-[4px] font-mono font-bold"
                    />
                  </label>
                  <div className="space-y-1.5 sm:col-span-2 lg:col-span-1">
                    <label className="flex items-center gap-2 cursor-pointer">
                      <input
                        type="checkbox"
                        checked={dspRequireDelayReason}
                        onChange={(e) => setDspRequireDelayReason(e.target.checked)}
                      />
                      <span>Require delay reason when behind</span>
                    </label>
                    <label className="flex items-center gap-2 cursor-pointer">
                      <input
                        type="checkbox"
                        checked={dspAutoShiftHoliday}
                        onChange={(e) => setDspAutoShiftHoliday(e.target.checked)}
                      />
                      <span>Auto-shift on holidays / exam days</span>
                    </label>
                    <label className="flex items-center gap-2 cursor-pointer">
                      <input
                        type="checkbox"
                        checked={dspAutoShiftLeave}
                        onChange={(e) => setDspAutoShiftLeave(e.target.checked)}
                      />
                      <span>Auto-shift on unsubstituted approved leave</span>
                    </label>
                    <label className="flex items-center gap-2 cursor-pointer">
                      <input
                        type="checkbox"
                        checked={dspPenalizeUnexcusedLag}
                        onChange={(e) => setDspPenalizeUnexcusedLag(e.target.checked)}
                      />
                      <span>Optional: flag unexcused lag in penalty ledger</span>
                    </label>
                  </div>
                </div>
              </div>

              <details id="wing-lunch-rules" className="card-clean rounded-md bg-white overflow-hidden group">
                <summary className="px-4 py-2.5 bg-[#F6F8FA] border-b border-transparent group-open:border-slate-200 text-[#010440] flex flex-wrap items-center justify-between gap-2 cursor-pointer select-none list-none [&::-webkit-details-marker]:hidden min-h-[42px]">
                  <div className="text-xs font-semibold inline-flex items-center gap-2 flex-wrap">
                    <Building2 className="w-3.5 h-3.5 text-[#3B4FBF]" />
                    <span>Per-Wing Lunch, Period &amp; Break Rules ({wingPolicies.length})</span>
                    <span className="text-[10px] font-semibold px-2 py-1 sm:py-0.5 rounded-[4px] bg-white border border-slate-200 text-[#3B4FBF]">
                      <span className="group-open:hidden">Show Table</span>
                      <span className="hidden group-open:inline">Hide Table</span>
                    </span>
                    <span className="text-[10px] font-medium text-slate-600">
                      {wingPolicies.filter((w) => w.is_wing_override).length} custom override(s)
                    </span>
                  </div>
                  <div
                    className="inline-flex items-center gap-1.5"
                    onClick={(e) => e.stopPropagation()}
                  >
                    <InfoHint
                      title="Per-Wing Overrides"
                      text={`Leave any field blank to inherit Global defaults (${lunchStart}–${lunchEnd}, ${lunchBreakEnabled ? "Show" : "Hide"}, ${midBreakMax}m break, ${defaultPeriodMinutes || 80}m period).`}
                    />
                  </div>
                </summary>
                <div className="divide-y divide-[#CCD3D9]/60">
                  {wingPolicies.map((w) => (
                    <div
                      key={w.campus_id}
                      className="p-4 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-[minmax(175px,1.4fr)_0.95fr_0.95fr_0.95fr_0.85fr_0.85fr_0.8fr_0.8fr] gap-3 items-end text-xs"
                    >
                      <div className="space-y-1 sm:col-span-2 lg:col-span-1">
                        <div className="flex items-center gap-2">
                          <span className="font-mono font-bold px-2 py-0.5 rounded-[4px] bg-[#3B4FBF]/10 text-[#010440] border border-[#3B4FBF]/25">
                            {w.code}
                          </span>
                          <span className="font-bold text-[#010440] truncate">{w.name}</span>
                        </div>
                        <div className="flex items-center gap-2">
                          <span
                            className={`inline-flex px-1.5 py-0.5 rounded-[4px] text-[10px] font-bold border ${
                              w.is_wing_override
                                ? "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                                : "bg-[#F6F8FA] border-slate-200 text-slate-600"
                            }`}
                          >
                            {w.is_wing_override ? "Custom Wing Rule" : "Inherits Global"}
                          </span>
                          {w.is_wing_override && (
                            <button
                              type="button"
                              onClick={() => resetWingPolicyToGlobal(w.campus_id)}
                              className="inline-flex items-center gap-1 text-[10px] font-semibold text-[#3B4FBF] hover:underline bg-transparent border-0"
                            >
                              <RotateCcw className="w-2.5 h-2.5" />
                              Reset
                            </button>
                          )}
                        </div>
                      </div>

                      <label className="space-y-1">
                        <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                          Lunch UI
                        </span>
                        <select
                          value={
                            w.lunch_break_enabled === null || w.lunch_break_enabled === undefined
                              ? "INHERIT"
                              : w.lunch_break_enabled
                              ? "SHOW"
                              : "HIDE"
                          }
                          onChange={(e) =>
                            updateWingPolicyField(w.campus_id, {
                              lunch_break_enabled:
                                e.target.value === "INHERIT"
                                  ? null
                                  : e.target.value === "SHOW",
                            })
                          }
                          className="w-full px-2 py-1.5 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white text-[#010440] font-semibold"
                        >
                          <option value="INHERIT">Global ({lunchBreakEnabled ? "Show" : "Hide"})</option>
                          <option value="SHOW">Show</option>
                          <option value="HIDE">Hide</option>
                        </select>
                      </label>

                      <label className="space-y-1">
                        <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                          Lunch Start
                        </span>
                        <input
                          type="time"
                          value={w.lunch_window_start || ""}
                          onChange={(e) =>
                            updateWingPolicyField(w.campus_id, {
                              lunch_window_start: e.target.value || null,
                            })
                          }
                          className="w-full px-2 py-1.5 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white text-[#010440] tabular-nums"
                        />
                      </label>

                      <label className="space-y-1">
                        <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                          Lunch End
                        </span>
                        <input
                          type="time"
                          value={w.lunch_window_end || ""}
                          onChange={(e) =>
                            updateWingPolicyField(w.campus_id, {
                              lunch_window_end: e.target.value || null,
                            })
                          }
                          className="w-full px-2 py-1.5 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white text-[#010440] tabular-nums"
                        />
                      </label>

                      <label className="space-y-1">
                        <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                          Period (m)
                        </span>
                        <input
                          type="number"
                          min={20}
                          max={240}
                          step={5}
                          placeholder={defaultPeriodMinutes || "80"}
                          value={w.default_period_minutes ?? ""}
                          onChange={(e) =>
                            updateWingPolicyField(w.campus_id, {
                              default_period_minutes:
                                e.target.value === "" ? null : Number(e.target.value),
                            })
                          }
                          className="w-full px-2 py-1.5 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white text-[#010440] tabular-nums font-mono"
                        />
                      </label>

                      <label className="space-y-1">
                        <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                          Max Break (m)
                        </span>
                        <input
                          type="number"
                          min={0}
                          max={180}
                          placeholder={midBreakMax}
                          value={w.mid_break_max_minutes ?? ""}
                          onChange={(e) =>
                            updateWingPolicyField(w.campus_id, {
                              mid_break_max_minutes:
                                e.target.value === "" ? null : Number(e.target.value),
                            })
                          }
                          className="w-full px-2 py-1.5 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white text-[#010440] tabular-nums font-mono"
                        />
                      </label>

                      <label className="space-y-1">
                        <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                          Transit (m)
                        </span>
                        <input
                          type="number"
                          min={0}
                          max={120}
                          placeholder={crossWingTransitMax}
                          value={w.cross_wing_transit_max_minutes ?? ""}
                          onChange={(e) =>
                            updateWingPolicyField(w.campus_id, {
                              cross_wing_transit_max_minutes:
                                e.target.value === "" ? null : Number(e.target.value),
                            })
                          }
                          className="w-full px-2 py-1.5 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white text-[#010440] tabular-nums font-mono"
                        />
                      </label>

                      <label className="space-y-1">
                        <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                          Late (m)
                        </span>
                        <input
                          type="number"
                          min={1}
                          max={60}
                          placeholder={lunchLateAlert}
                          value={w.lunch_break_late_alert_minutes ?? ""}
                          onChange={(e) =>
                            updateWingPolicyField(w.campus_id, {
                              lunch_break_late_alert_minutes:
                                e.target.value === "" ? null : Number(e.target.value),
                            })
                          }
                          className="w-full px-2 py-1.5 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white text-[#010440] tabular-nums font-mono"
                        />
                      </label>
                    </div>
                  ))}
                </div>
              </details>

              {/* Forward-only effective date bar so rule changes never alter past data */}
              <div className="bg-slate-50 border border-slate-200 rounded-[4px] p-3 space-y-2.5">
                <div className="flex flex-wrap items-start justify-between gap-2">
                  <div>
                    <div className="text-[11px] font-bold uppercase tracking-wider text-[#010440] flex items-center gap-1.5">
                      <Clock className="w-3.5 h-3.5 text-[#3B4FBF]" />
                      Apply Changes Forward Only (Past Data Locked)
                    </div>
                    <p className="text-[11px] text-[#4B71BF] mt-0.5">
                      Pichhli dates aur pichhle months ke records purane rules par hi locked rahenge. Naye rules sirf chuni hui <span className="font-mono font-semibold text-[#010440]">Effective From</span> date se aage apply honge.
                    </p>
                  </div>
                  <div className="flex flex-wrap items-center gap-1.5">
                    <button
                      type="button"
                      onClick={() => setEffectiveFrom(getTodayIstYmd())}
                      className={`px-2 py-1 text-[11px] font-semibold rounded-[4px] border btn-tactile ${
                        effectiveFrom === getTodayIstYmd()
                          ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                          : "bg-white text-[#010440] border-slate-300 hover:bg-slate-100"
                      }`}
                    >
                      From Today
                    </button>
                    <button
                      type="button"
                      onClick={() => setEffectiveFrom(getTomorrowIstYmd())}
                      className={`px-2 py-1 text-[11px] font-semibold rounded-[4px] border btn-tactile ${
                        effectiveFrom === getTomorrowIstYmd()
                          ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                          : "bg-white text-[#010440] border-slate-300 hover:bg-slate-100"
                      }`}
                    >
                      From Tomorrow
                    </button>
                  </div>
                </div>

                <div className="grid grid-cols-1 md:grid-cols-3 gap-2.5 items-end">
                  <label className="space-y-1">
                    <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                      Effective From Date (IST)
                    </span>
                    <input
                      type="date"
                      min={getTodayIstYmd()}
                      value={effectiveFrom}
                      onChange={(e) => setEffectiveFrom(e.target.value || getTodayIstYmd())}
                      className="w-full px-2.5 py-1.5 border border-slate-300 focus:border-[#3B4FBF] rounded-[4px] bg-white text-xs text-[#010440] font-mono tabular-nums"
                    />
                  </label>
                  <label className="space-y-1 md:col-span-2">
                    <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                      Change Note (Optional Audit Reason)
                    </span>
                    <input
                      type="text"
                      maxLength={255}
                      placeholder="e.g. Floor entry window increased for new schedule cycle"
                      value={policyChangeNote}
                      onChange={(e) => setPolicyChangeNote(e.target.value)}
                      className="w-full px-2.5 py-1.5 border border-slate-300 focus:border-[#3B4FBF] rounded-[4px] bg-white text-xs text-[#010440]"
                    />
                  </label>
                </div>

                {policy?.scheduled_changes && policy.scheduled_changes.length > 0 && (
                  <div className="bg-amber-50 border border-amber-200 rounded-[4px] px-2.5 py-2 space-y-1">
                    <div className="text-[10px] font-bold uppercase tracking-wider text-amber-800">
                      Upcoming Scheduled Policy Changes ({policy.scheduled_changes.length})
                    </div>
                    <ul className="space-y-0.5 text-[11px] text-amber-900">
                      {policy.scheduled_changes.map((sc) => (
                        <li key={sc.id} className="flex flex-wrap items-center gap-x-2 gap-y-0.5">
                          <span className="font-mono font-bold tabular-nums">{sc.effective_from}</span>
                          {sc.floor_submission_window_minutes !== null &&
                            sc.floor_submission_window_minutes !== undefined && (
                              <span>Floor Window: {sc.floor_submission_window_minutes}m</span>
                            )}
                          {sc.eod_on_time_cutoff && <span>EOD: {sc.eod_on_time_cutoff}</span>}
                          {sc.scheduler_submission_cutoff && (
                            <span>Scheduler Cutoff: {sc.scheduler_submission_cutoff}</span>
                          )}
                          {sc.note && <span className="text-amber-700">— {sc.note}</span>}
                        </li>
                      ))}
                    </ul>
                  </div>
                )}

                <div className="flex items-center justify-end gap-2 pt-1">
                  <button
                    type="submit"
                    disabled={saving}
                    className="inline-flex items-center gap-1.5 px-4 py-2 rounded-[4px] bg-[#3B4FBF] hover:bg-[#010440] text-white border-0 text-xs font-semibold btn-tactile disabled:opacity-50"
                  >
                    <Save className="w-4 h-4" />
                    {saving
                      ? "Saving Settings..."
                      : effectiveFrom > getTodayIstYmd()
                        ? `Schedule for ${effectiveFrom}`
                        : "Save Policy Settings"}
                  </button>
                </div>
              </div>
            </form>
          )}
        </div>
      )}
    </AppShell>
  );
}
