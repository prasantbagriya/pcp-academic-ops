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
import { LoadingState } from "@/components/LoadingState";
import { ApiError, apiRequest } from "@/lib/api";
import { useAuthGuard } from "@/lib/useAuthGuard";
import type {
  OperationalPolicySettings,
  WingPolicyOverride,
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
  global_lunch_window_start: string;
  global_lunch_window_end: string;
  global_lunch_break_enabled?: boolean;
  is_wing_override: boolean;
  time_slots: WingTimeSlotItem[];
}

export default function SettingsPage() {
  const { user, loading } = useAuthGuard({
    permissions: ["ocs_scheduler", "user_access_management"],
  });
  const isSuperAdmin = Boolean(user?.is_super_admin || user?.role === "ADMIN_HEAD");

  const [policy, setPolicy] = useState<OperationalPolicySettings | null>(null);
  const [busy, setBusy] = useState(true);
  const [saving, setSaving] = useState(false);
  const [bannerMsg, setBannerMsg] = useState<{ type: "ok" | "err"; text: string } | null>(null);

  // Global Operational Policy + Super Admin Daily Publish Time
  const [dailyPublishTime, setDailyPublishTime] = useState("18:00");
  const [autoPublishEnabled, setAutoPublishEnabled] = useState(true);
  const [lunchStart, setLunchStart] = useState("13:00");
  const [lunchEnd, setLunchEnd] = useState("13:40");
  const [midBreakMax, setMidBreakMax] = useState("40");
  const [crossWingTransitMax, setCrossWingTransitMax] = useState("20");
  const [lunchLateAlert, setLunchLateAlert] = useState("5");
  const [singleLateFlag, setSingleLateFlag] = useState("5");
  const [weeklyLateDays, setWeeklyLateDays] = useState("3");
  const [weeklyLateMins, setWeeklyLateMins] = useState("8");
  const [weeklyRequireBoth, setWeeklyRequireBoth] = useState(false);
  const [floorWindowMinutes, setFloorWindowMinutes] = useState("30");
  const [penaltyPointsPerHalfCl, setPenaltyPointsPerHalfCl] = useState("9");
  const [penaltyCycleDay, setPenaltyCycleDay] = useState("10");
  const [showEmpInPdf, setShowEmpInPdf] = useState(false);
  const [requireRoomToPublish, setRequireRoomToPublish] = useState(true);
  const [wingPolicies, setWingPolicies] = useState<WingPolicyOverride[]>([]);

  // Per-Wing Time Slots & Wing Lunch Break (moved out of OCS into Settings)
  const [wingConfigs, setWingConfigs] = useState<WingConfigCampus[]>([]);
  const [activeWingId, setActiveWingId] = useState<number>(0);
  const [wingSlotsBusy, setWingSlotsBusy] = useState(false);
  const [wingSlotMsg, setWingSlotMsg] = useState<{ type: "ok" | "err"; text: string } | null>(null);
  const [newSlotStart, setNewSlotStart] = useState("08:00");
  const [newSlotEnd, setNewSlotEnd] = useState("09:20");
  const [newSlotLabel, setNewSlotLabel] = useState("");
  const [wingLunchStart, setWingLunchStart] = useState("13:15");
  const [wingLunchEnd, setWingLunchEnd] = useState("14:00");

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
  }, []);

  const restrictedWingId = user?.wing_restricted_campus_id ?? undefined;

  const loadSettings = useCallback(async () => {
    setBusy(true);
    try {
      const [polRes, wingRes] = await Promise.all([
        apiRequest<{ success: boolean; data: OperationalPolicySettings }>("/meta/policies"),
        apiRequest<{ success: boolean; data: { campuses: WingConfigCampus[] } }>("/ocs/wing-config"),
      ]);
      const p = polRes.data;
      setPolicy(p);
      setDailyPublishTime(p.daily_publish_time || "18:00");
      setAutoPublishEnabled(p.auto_publish_enabled !== false);
      setLunchStart(p.lunch_window_start);
      setLunchEnd(p.lunch_window_end);
      setMidBreakMax(String(p.mid_break_max_minutes));
      setCrossWingTransitMax(String(p.cross_wing_transit_max_minutes ?? 20));
      setLunchLateAlert(String(p.lunch_break_late_alert_minutes));
      setSingleLateFlag(String(p.single_class_late_flag_minutes));
      setWeeklyLateDays(String(p.weekly_late_days_threshold));
      setWeeklyLateMins(String(p.weekly_late_total_minutes_threshold));
      setWeeklyRequireBoth(Boolean(p.weekly_flag_require_both));
      setFloorWindowMinutes(String(p.floor_submission_window_minutes ?? 30));
      setPenaltyPointsPerHalfCl(String(p.penalty_points_per_half_cl ?? 9));
      setPenaltyCycleDay(String(p.penalty_cycle_day ?? 10));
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
      }>("/ocs/wing-config");
      const list = res.data.campuses || [];
      setWingConfigs(list);
      syncActiveWingState(list, keepCampusId ?? activeWingId);
    },
    [activeWingId, syncActiveWingState]
  );

  useEffect(() => {
    if (!user) return;
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) void loadSettings();
    });
    return () => {
      cancelled = true;
    };
  }, [user, loadSettings]);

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
            next.lunch_break_late_alert_minutes !== null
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
          daily_publish_time: dailyPublishTime,
          auto_publish_enabled: autoPublishEnabled,
          lunch_window_start: lunchStart,
          lunch_window_end: lunchEnd,
          mid_break_max_minutes: Number(midBreakMax),
          cross_wing_transit_max_minutes: Number(crossWingTransitMax),
          lunch_break_late_alert_minutes: Number(lunchLateAlert),
          single_class_late_flag_minutes: Number(singleLateFlag),
          weekly_late_days_threshold: Number(weeklyLateDays),
          weekly_late_total_minutes_threshold: Number(weeklyLateMins),
          weekly_flag_require_both: weeklyRequireBoth,
          floor_submission_window_minutes: Number(floorWindowMinutes),
          penalty_points_per_half_cl: Number(penaltyPointsPerHalfCl || 9),
          penalty_cycle_day: Number(penaltyCycleDay || 10),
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
          })),
        }),
      });
      setPolicy(res.data);
      setWingPolicies(res.data.wing_policies || []);
      await reloadWingConfig();
      setBannerMsg({
        type: "ok",
        text: res.message || "Policy, daily publish schedule & threshold settings saved cleanly.",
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

  async function handleAddWingTimeSlot(e: React.FormEvent) {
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
          start_time: newSlotStart,
          end_time: newSlotEnd,
          label: newSlotLabel.trim() || null,
        }),
      });
      setNewSlotLabel("");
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

  async function handleDeleteWingTimeSlot(slotId: number) {
    if (!activeWingCfg || wingSlotsBusy) return;
    setWingSlotsBusy(true);
    setWingSlotMsg(null);
    try {
      const res = await apiRequest<{ success: boolean; message?: string }>(
        `/ocs/wing-time-slots/${slotId}`,
        { method: "DELETE" }
      );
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

  async function handleSaveWingLunch(useGlobalDefault = false) {
    if (!activeWingCfg || wingSlotsBusy) return;
    if (!useGlobalDefault && wingLunchEnd <= wingLunchStart) {
      setWingSlotMsg({ type: "err", text: "Lunch End must be strictly after Lunch Start." });
      return;
    }
    setWingSlotsBusy(true);
    setWingSlotMsg(null);
    try {
      const res = await apiRequest<{ success: boolean; message?: string }>("/ocs/wing-lunch", {
        method: "PUT",
        body: JSON.stringify({
          campus_id: activeWingCfg.campus_id,
          lunch_window_start: useGlobalDefault ? null : wingLunchStart,
          lunch_window_end: useGlobalDefault ? null : wingLunchEnd,
        }),
      });
      setWingSlotMsg({ type: "ok", text: res.message || "Wing lunch break updated." });
      await reloadWingConfig(activeWingCfg.campus_id);
    } catch (err) {
      setWingSlotMsg({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to update wing lunch break.",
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
      title="Settings, Wing Slots & Policies"
      subtitle={
        isSuperAdmin
          ? "Super Admin configuration for daily publish schedule, per-wing time slots, lunch breaks, and late flags"
          : "Configure your wing's independent standard class time slots and lunch break window"
      }
      headerActions={
        !busy && isSuperAdmin ? (
          <button
            type="submit"
            form="policy-settings-form"
            disabled={saving}
            className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold whitespace-nowrap btn-tactile disabled:opacity-50"
          >
            <Save className="w-3.5 h-3.5" />
            {saving ? "Saving..." : "Save Policy"}
          </button>
        ) : undefined
      }
    >
      {busy ? (
        <LoadingState label="Fetching live settings & wing slots..." compact />
      ) : (
        <div className="w-full space-y-4">
          {bannerMsg && (
            <div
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
            <div className="px-4 py-2.5 bg-[#010440] text-white flex flex-wrap items-center justify-between gap-2">
              <div className="text-xs font-semibold inline-flex items-center gap-1.5">
                <Settings className="w-3.5 h-3.5 text-[#99A637]" />
                Active Operational Policy Summary
              </div>
              {policy?.updated_at && (
                <span className="text-[10px] font-medium px-2 py-0.5 rounded-[4px] bg-white/10 text-[#CCD3D9]">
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
                    {autoPublishEnabled ? "Auto-dispatches all wings" : "Manual trigger only"}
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
                    Floor Entry / Exit Window
                  </div>
                  <div className="font-mono font-bold text-sm text-[#010440] mt-0.5 tabular-nums">
                    {floorWindowMinutes || 30} min
                  </div>
                  <div className="text-[11px] text-slate-500">
                    {wingConfigs.length} wing(s) configured here
                  </div>
                </div>
              </div>
            </div>
          </div>

          {/* Wing Slots & Lunch Configuration (Moved out of OCS into Settings) */}
          <div id="wing-slots" className="card-clean rounded-md bg-white overflow-hidden">
            <div className="px-4 py-2.5 bg-[#010440] text-white flex flex-wrap items-center justify-between gap-2">
              <div className="text-xs font-semibold inline-flex items-center gap-1.5">
                <Clock className="w-3.5 h-3.5 text-[#99A637]" />
                Wing Slots &amp; Wing Lunch Break Configuration
              </div>
              <span className="text-[10px] text-[#CCD3D9]">
                Each wing keeps independent class slots &amp; lunch breaks (never global)
              </span>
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
                        {wc.code} ({wc.time_slots.length} slots)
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
                <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                  {/* Standard Wing Time Slots */}
                  <div className="p-3.5 rounded-md border border-slate-200 bg-[#F6F8FA]/50 space-y-3">
                    <div className="flex items-center justify-between gap-2">
                      <span className="font-bold text-[#010440]">
                        {activeWingCfg.code} Standard Time Slots ({activeWingCfg.time_slots.length})
                      </span>
                      <span className="text-[10px] font-semibold px-2 py-0.5 rounded bg-white border border-slate-200 text-[#4B71BF]">
                        Wing Only
                      </span>
                    </div>

                    {activeWingCfg.time_slots.length === 0 ? (
                      <div className="p-3 rounded-[4px] bg-white border border-dashed border-slate-200 text-slate-500 text-[11px]">
                        No fixed periods added yet for {activeWingCfg.code}. Add your wing&apos;s period timings below.
                      </div>
                    ) : (
                      <div className="space-y-1.5 max-h-56 overflow-y-auto pr-1">
                        {activeWingCfg.time_slots.map((wts) => (
                          <div
                            key={wts.id}
                            className="flex items-center justify-between gap-2 px-2.5 py-1.5 rounded-[4px] bg-white border border-slate-200"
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
                              disabled={wingSlotsBusy}
                              onClick={() => void handleDeleteWingTimeSlot(wts.id)}
                              title="Remove time slot cleanly (keeps past schedule records intact)"
                              className="p-1 rounded border border-slate-200 bg-[#F6F8FA] text-slate-500 hover:text-rose-700 hover:border-rose-300 btn-tactile disabled:opacity-50"
                            >
                              <Trash2 className="w-3.5 h-3.5" />
                            </button>
                          </div>
                        ))}
                      </div>
                    )}

                    <form onSubmit={handleAddWingTimeSlot} className="pt-2 border-t border-slate-200 space-y-2">
                      <div className="grid grid-cols-3 gap-2">
                        <label className="space-y-1">
                          <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Start</span>
                          <input
                            type="time"
                            value={newSlotStart}
                            onChange={(e) => setNewSlotStart(e.target.value)}
                            required
                            className="w-full px-2 py-1.5 text-xs border border-slate-200 rounded-[4px] bg-white tabular-nums"
                          />
                        </label>
                        <label className="space-y-1">
                          <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">End</span>
                          <input
                            type="time"
                            value={newSlotEnd}
                            onChange={(e) => setNewSlotEnd(e.target.value)}
                            required
                            className="w-full px-2 py-1.5 text-xs border border-slate-200 rounded-[4px] bg-white tabular-nums"
                          />
                        </label>
                        <label className="space-y-1">
                          <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Label</span>
                          <input
                            type="text"
                            value={newSlotLabel}
                            onChange={(e) => setNewSlotLabel(e.target.value)}
                            placeholder="Slot 1"
                            className="w-full px-2 py-1.5 text-xs border border-slate-200 rounded-[4px] bg-white"
                          />
                        </label>
                      </div>
                      <button
                        type="submit"
                        disabled={wingSlotsBusy}
                        className="w-full inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile disabled:opacity-60"
                      >
                        <Plus className="w-3.5 h-3.5" />
                        Add Time Slot to {activeWingCfg.code}
                      </button>
                    </form>
                  </div>

                  {/* Wing Independent Lunch Window */}
                  <div className="p-3.5 rounded-md border border-amber-200 bg-amber-50/40 space-y-3 flex flex-col justify-between">
                    <div className="space-y-3">
                      <div className="flex items-center justify-between gap-2">
                        <span className="font-bold text-[#010440]">
                          {activeWingCfg.code} Lunch Break Window
                        </span>
                        <span className="text-[10px] font-semibold px-2 py-0.5 rounded bg-white border border-amber-300 text-amber-950">
                          {activeWingCfg.is_wing_override ? "Custom Wing Lunch" : "Using Global Default"}
                        </span>
                      </div>
                      <p className="text-[11px] text-slate-600">
                        Default lunch window for {activeWingCfg.code} (only applies to teachers who do <strong>not</strong> have an individual <strong>Lunch / Break</strong> slot assigned in the OCS table).
                      </p>

                      <div className="grid grid-cols-2 gap-3">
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
                      </div>
                    </div>

                    <div className="flex flex-wrap items-center justify-end gap-2 pt-2">
                      {activeWingCfg.is_wing_override && (
                        <button
                          type="button"
                          disabled={wingSlotsBusy}
                          onClick={() => void handleSaveWingLunch(true)}
                          className="px-3 py-1.5 rounded-[4px] border border-slate-200 bg-white hover:border-[#3B4FBF]/45 text-xs font-semibold text-slate-700 btn-tactile disabled:opacity-60"
                        >
                          Use Global ({activeWingCfg.global_lunch_window_start}–{activeWingCfg.global_lunch_window_end})
                        </button>
                      )}
                      <button
                        type="button"
                        disabled={wingSlotsBusy}
                        onClick={() => void handleSaveWingLunch(false)}
                        className="px-3.5 py-1.5 rounded-[4px] border-0 bg-[#010440] hover:bg-[#3B4FBF] text-white text-xs font-semibold btn-tactile disabled:opacity-60"
                      >
                        Save {activeWingCfg.code} Lunch
                      </button>
                    </div>
                  </div>
                </div>
              )}
            </div>
          </div>

          {isSuperAdmin && (
            <form id="policy-settings-form" onSubmit={savePolicy} className="space-y-4">
              {/* Super Admin Daily Scheduled Publish Dispatch Time */}
              <div className="card-clean rounded-md bg-white overflow-hidden">
                <div className="px-4 py-2.5 bg-[#010440] text-white flex flex-wrap items-center justify-between gap-2">
                  <div className="text-xs font-semibold inline-flex items-center gap-1.5">
                    <Send className="w-3.5 h-3.5 text-[#99A637]" />
                    Daily Schedule Publish &amp; Auto-Dispatch Time (Super Admin Decide)
                  </div>
                  <span className="text-[10px] font-mono text-[#99A637]">
                    No fixed 5 PM / 10 PM stages
                  </span>
                </div>

                <div className="p-4 grid grid-cols-1 md:grid-cols-2 gap-4 text-xs items-center">
                  <div className="space-y-3">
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
                      • When a wing finishes adding slots early and clicks <strong>Publish</strong>, its publish timestamp is recorded immediately while initial notifications hold until <strong>{dailyPublishTime} IST</strong>.
                      <br />• At <strong>{dailyPublishTime} IST</strong>, every wing&apos;s schedule dispatches to all teachers at once.
                      <br />• If any class is edited later and republished, notifications go <strong>strictly only to the edited teachers</strong>.
                    </p>
                  </div>
                </div>
              </div>

              <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                {/* Section 1: Cross-Wing Break & Lunch Window */}
                <div className="card-clean rounded-md bg-white overflow-hidden">
                  <div className="px-4 py-2.5 bg-[#010440] text-white flex items-center justify-between gap-2">
                    <h2 className="text-xs font-semibold flex items-center gap-1.5">
                      <Clock className="w-3.5 h-3.5 text-[#99A637]" />
                      1. Cross-Wing Mid-Break &amp; Lunch Rules
                    </h2>
                    <span className="text-[10px] text-[#CCD3D9]">Global Defaults</span>
                  </div>

                  <div className="p-4 space-y-3">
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
                  <div className="px-4 py-2.5 bg-[#010440] text-white flex items-center justify-between gap-2">
                    <h2 className="text-xs font-semibold flex items-center gap-1.5">
                      <Bell className="w-3.5 h-3.5 text-[#99A637]" />
                      2. Academic Head Late Flags &amp; Lunch Late Alert
                    </h2>
                    <span className="text-[10px] text-[#CCD3D9]">Punctuality Rules</span>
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

              {/* Section 3: Floor Manager Submission Window & Monthly Penalty Cycle */}
              <div className="card-clean rounded-md bg-white overflow-hidden">
                <div className="px-4 py-2.5 bg-[#010440] text-white flex flex-wrap items-center justify-between gap-2">
                  <div className="text-xs font-semibold">
                    3. Floor Window &amp; Negative Penalty Credit Cycle
                  </div>
                  <span className="text-[10px] font-mono text-[#99A637]">
                    {penaltyPointsPerHalfCl || 9} pts = 0.5 CL · Cycle Day {penaltyCycleDay || 10}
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
                      max={120}
                      value={floorWindowMinutes}
                      onChange={(e) => setFloorWindowMinutes(e.target.value)}
                      required
                      className="w-full px-2.5 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white tabular-nums font-mono font-bold text-[#010440]"
                    />
                  </label>
                  <label className="space-y-1 block">
                    <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                      Fault Points per 0.5 CL
                    </span>
                    <input
                      type="number"
                      min={1}
                      max={50}
                      value={penaltyPointsPerHalfCl}
                      onChange={(e) => setPenaltyPointsPerHalfCl(e.target.value)}
                      required
                      className="w-full px-2.5 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white tabular-nums font-mono font-bold text-[#010440]"
                    />
                  </label>
                  <label className="space-y-1 block">
                    <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                      Monthly Penalty Cycle Day (1–28)
                    </span>
                    <input
                      type="number"
                      min={1}
                      max={28}
                      value={penaltyCycleDay}
                      onChange={(e) => setPenaltyCycleDay(e.target.value)}
                      required
                      className="w-full px-2.5 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white tabular-nums font-mono font-bold text-[#010440]"
                    />
                  </label>
                  <div className="md:col-span-3 pt-3 border-t border-slate-200/70 grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <label className="flex items-start gap-2 text-xs cursor-pointer">
                      <input
                        type="checkbox"
                        checked={requireRoomToPublish}
                        onChange={(e) => setRequireRoomToPublish(e.target.checked)}
                        className="mt-0.5 rounded border-slate-300 text-[#3B4FBF] focus:ring-[#3B4FBF]"
                      />
                      <span>
                        <strong className="text-[#010440]">Require Room to Publish OCS</strong>
                        <span className="block text-[11px] text-slate-500">
                          Block manual publish if any classroom/duty slot (excluding Lunch/Transit/Biometric SR) has no room assigned.
                        </span>
                      </span>
                    </label>
                    <label className="flex items-start gap-2 text-xs cursor-pointer">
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
                  </div>
                </div>
              </div>

              {/* Section 4: Per-Wing Threshold Overrides */}
              <div className="card-clean rounded-md bg-white overflow-hidden">
                <div className="px-4 py-2.5 bg-[#010440] text-white flex flex-wrap items-center justify-between gap-2">
                  <div className="text-xs font-semibold inline-flex items-center gap-1.5">
                    <Building2 className="w-3.5 h-3.5 text-[#99A637]" />
                    4. Per-Wing Lunch &amp; Break Threshold Overrides
                  </div>
                  <span className="text-[10px] text-[#CCD3D9]">
                    Leave blank to inherit Global ({lunchStart}–{lunchEnd}, {midBreakMax}m)
                  </span>
                </div>
                <div className="divide-y divide-[#CCD3D9]/60">
                  {wingPolicies.map((w) => (
                    <div
                      key={w.campus_id}
                      className="p-4 grid grid-cols-1 lg:grid-cols-12 gap-3 items-end text-xs"
                    >
                      <div className="lg:col-span-3 space-y-1">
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

                      <label className="lg:col-span-2 space-y-1">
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

                      <label className="lg:col-span-2 space-y-1">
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

                      <label className="lg:col-span-2 space-y-1">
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

                      <label className="lg:col-span-2 space-y-1">
                        <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                          Transit Max (m)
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

                      <label className="lg:col-span-1 space-y-1">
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
              </div>

              <div className="flex items-center justify-end gap-2">
                <button
                  type="submit"
                  disabled={saving}
                  className="inline-flex items-center gap-1.5 px-4 py-2 rounded-[4px] bg-[#3B4FBF] hover:bg-[#010440] text-white border-0 text-xs font-semibold btn-tactile disabled:opacity-50"
                >
                  <Save className="w-4 h-4" />
                  {saving ? "Saving Settings..." : "Save Policy Settings"}
                </button>
              </div>
            </form>
          )}
        </div>
      )}
    </AppShell>
  );
}
