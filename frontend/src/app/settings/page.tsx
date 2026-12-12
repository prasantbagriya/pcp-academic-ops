"use client";

import React, { useCallback, useEffect, useState } from "react";
import { AlertTriangle, Bell, Building2, CheckCircle2, Clock, RotateCcw, Save, Settings } from "lucide-react";
import { AppShell } from "@/components/AppShell";
import { LoadingState } from "@/components/LoadingState";
import { ApiError, apiRequest } from "@/lib/api";
import { useAuthGuard } from "@/lib/useAuthGuard";
import type { OperationalPolicySettings, WingPolicyOverride } from "@/lib/types";

export default function SettingsPage() {
  const { user, loading } = useAuthGuard({ permissions: ["user_access_management"] });
  const [policy, setPolicy] = useState<OperationalPolicySettings | null>(null);
  const [busy, setBusy] = useState(true);
  const [saving, setSaving] = useState(false);
  const [bannerMsg, setBannerMsg] = useState<{ type: "ok" | "err"; text: string } | null>(null);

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
  const [wingPolicies, setWingPolicies] = useState<WingPolicyOverride[]>([]);

  const loadSettings = useCallback(async () => {
    setBusy(true);
    try {
      const res = await apiRequest<{ success: boolean; data: OperationalPolicySettings }>(
        "/admin/settings"
      );
      const p = res.data;
      setPolicy(p);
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
      setWingPolicies(p.wing_policies || []);
    } catch (err) {
      setBannerMsg({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to load settings.",
      });
    } finally {
      setBusy(false);
    }
  }, []);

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

  function updateWingPolicyField(campusId: number, patch: Partial<WingPolicyOverride>) {
    setWingPolicies((prev) =>
      prev.map((w) => {
        if (w.campus_id !== campusId) return w;
        const next = { ...w, ...patch };
        next.is_wing_override = Boolean(
          next.lunch_window_start ||
            next.lunch_window_end ||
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
      mid_break_max_minutes: null,
      cross_wing_transit_max_minutes: null,
      lunch_break_late_alert_minutes: null,
      is_wing_override: false,
    });
  }

  async function savePolicy(e: React.FormEvent) {
    e.preventDefault();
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
          wing_policies: wingPolicies.map((w) => ({
            campus_id: w.campus_id,
            lunch_window_start: w.lunch_window_start || null,
            lunch_window_end: w.lunch_window_end || null,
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
      setBannerMsg({
        type: "ok",
        text: res.message || "Policy & threshold settings saved cleanly.",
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

  if (loading || !user) {
    return <LoadingState label="Loading Super Admin Policy Settings..." />;
  }

  return (
    <AppShell
      user={user}
      title="Policy & Threshold Settings"
      subtitle="Super Admin configuration for cross-wing breaks, late flags, and lunch break late alerts"
    >
      {busy ? (
        <LoadingState label="Fetching live policy thresholds..." compact />
      ) : (
        <form onSubmit={savePolicy} className="space-y-4 max-w-5xl">
          {bannerMsg && (
            <div
              className={`p-3 rounded-[4px] border text-xs font-semibold flex items-center gap-2 ${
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

          {/* Live Rule Overview Card */}
          <div className="card-clean rounded-md p-4 bg-[#F6F8FA] border-slate-200 text-xs text-[#010440] space-y-1.5">
            <div className="font-bold flex items-center gap-1.5">
              <Settings className="w-4 h-4 text-[#3B4FBF]" />
              Active Operational Policy Summary
            </div>
            <p className="text-slate-600 leading-relaxed">
              <strong>Cross-Wing Working Hours (Admin Only):</strong> Same-wing free time before{" "}
              <span className="font-mono font-semibold text-[#010440]">{lunchStart}</span> gets{" "}
              <strong>0m</strong> credit; cross-wing continuous transitions earn up to{" "}
              <span className="font-mono font-semibold text-[#3B4FBF]">{crossWingTransitMax}m</span>{" "}
              transit time, and mid-shift / lunch breaks up to{" "}
              <span className="font-mono font-semibold text-[#3B4FBF]">{midBreakMax}m</span> count as{" "}
              <strong>Working Hours</strong> in Admin Reports, while Teacher views show strictly live class time.
              {" · "}
              <strong>Flags:</strong> Single class ≥{" "}
              <span className="font-mono font-semibold text-rose-700">{singleLateFlag}m</span> late; Weekly{" "}
              <span className="font-mono font-semibold text-rose-700">
                ≥{weeklyLateDays}d / ≥{weeklyLateMins}m
              </span>
              ; Lunch late alert ≥{" "}
              <span className="font-mono font-semibold text-amber-800">{lunchLateAlert}m</span>.
            </p>
            {policy?.updated_at && (
              <div className="text-[11px] text-slate-500">
                Last updated by {policy.updated_by?.name || "System"}
              </div>
            )}
          </div>

          <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
            {/* Section 1: Cross-Wing Break & Lunch Window */}
            <div className="card-clean rounded-md p-4 bg-white space-y-3">
              <h2 className="text-sm font-bold text-[#010440] flex items-center gap-2 border-b border-slate-200 pb-2">
                <Clock className="w-4 h-4 text-[#3B4FBF]" />
                1. Cross-Wing Mid-Break &amp; Lunch Rules
              </h2>

              <div className="grid grid-cols-2 gap-3 text-xs">
                <label className="space-y-1 block">
                  <span className="font-semibold text-[#010440] block">Lunch Window Start</span>
                  <input
                    type="time"
                    value={lunchStart}
                    onChange={(e) => setLunchStart(e.target.value)}
                    required
                    className="w-full px-2.5 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white tabular-nums"
                  />
                  <span className="text-[10px] text-slate-500 block">
                    Gaps ending before this give 0m working credit
                  </span>
                </label>

                <label className="space-y-1 block">
                  <span className="font-semibold text-[#010440] block">Lunch Window End</span>
                  <input
                    type="time"
                    value={lunchEnd}
                    onChange={(e) => setLunchEnd(e.target.value)}
                    required
                    className="w-full px-2.5 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white tabular-nums"
                  />
                  <span className="text-[10px] text-slate-500 block">
                    Default lunch cutoff for post-lunch tracking
                  </span>
                </label>
              </div>

              <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-1 text-xs">
                <label className="space-y-1 block">
                  <span className="font-semibold text-[#010440] block">
                    Max Mid-Break Working Time (Minutes)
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
                  <span className="text-[10px] text-slate-500 block">
                    Lunch / post-lunch gap (e.g. 40m) counted in Admin Working Hours Report.
                  </span>
                </label>

                <label className="space-y-1 block">
                  <span className="font-semibold text-[#010440] block">
                    Cross-Wing Transit Time (Minutes)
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
                  <span className="text-[10px] text-slate-500 block">
                    Decided travel credit when jumping across wings before/through lunch with continuous periods.
                  </span>
                </label>
              </div>
            </div>

            {/* Section 2: Academic Head Punctuality Flag & Lunch Alert */}
            <div className="card-clean rounded-md p-4 bg-white space-y-3">
              <h2 className="text-sm font-bold text-[#010440] flex items-center gap-2 border-b border-slate-200 pb-2">
                <Bell className="w-4 h-4 text-rose-700" />
                2. Academic Head Late Flags &amp; Lunch Late Alert
              </h2>

              <div className="grid grid-cols-2 gap-3 text-xs">
                <label className="space-y-1 block">
                  <span className="font-semibold text-[#010440] block">
                    Single-Class Late Flag (Min)
                  </span>
                  <input
                    type="number"
                    min={1}
                    max={60}
                    value={singleLateFlag}
                    onChange={(e) => setSingleLateFlag(e.target.value)}
                    required
                    className="w-full px-2.5 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white tabular-nums font-mono font-bold text-rose-700"
                  />
                  <span className="text-[10px] text-slate-500 block">
                    Default: 5 min (excludes waiting teachers)
                  </span>
                </label>

                <label className="space-y-1 block">
                  <span className="font-semibold text-[#010440] block">
                    Lunch Break Late Alert After (Min)
                  </span>
                  <input
                    type="number"
                    min={1}
                    max={60}
                    value={lunchLateAlert}
                    onChange={(e) => setLunchLateAlert(e.target.value)}
                    required
                    className="w-full px-2.5 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white tabular-nums font-mono font-bold text-amber-800"
                  />
                  <span className="text-[10px] text-slate-500 block">
                    Sends push notification after X min late post-lunch
                  </span>
                </label>
              </div>

              <div className="grid grid-cols-2 gap-3 text-xs pt-1">
                <label className="space-y-1 block">
                  <span className="font-semibold text-[#010440] block">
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
                  <span className="text-[10px] text-slate-500 block">Default: 3 days in Mon–Sun week</span>
                </label>

                <label className="space-y-1 block">
                  <span className="font-semibold text-[#010440] block">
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
                  <span className="text-[10px] text-slate-500 block">Default: 8 total late min</span>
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
                  <strong>Require BOTH Days &amp; Total Minutes strictly for Weekly Flag</strong>
                  <span className="block text-[10px] text-slate-500">
                    Unchecked (default): triggers when ({weeklyLateDays}d AND {weeklyLateMins}m) OR when cumulative total reaches {weeklyLateMins}m.
                  </span>
                </span>
              </label>
            </div>
          </div>

          {/* Floor Manager Submission Window Governance (Rule 2) */}
          <div className="card-clean rounded-[4px] bg-white overflow-hidden">
            <div className="px-4 py-2.5 bg-[#010440] text-white flex items-center justify-between gap-2">
              <div className="text-xs font-semibold">
                Floor / House Manager Entry &amp; Exit Submission Window
              </div>
              <span className="text-[10px] font-mono text-[#99A637]">
                Strict 30-Min Default · Building Incharge Escalation
              </span>
            </div>
            <div className="p-4 grid grid-cols-1 md:grid-cols-2 gap-4 text-xs items-center">
              <label className="space-y-1 block">
                <span className="font-semibold text-[#010440] block">
                  Entry &amp; Exit Submission Window (Minutes)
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
                <span className="text-[10px] text-slate-500 block">
                  Default: 30 min after scheduled start (for Entry) &amp; 30 min after scheduled end (for Exit)
                </span>
              </label>
              <div className="p-3 rounded-[4px] bg-[#F6F8FA] border border-slate-200 text-[11px] text-slate-600 leading-relaxed space-y-1">
                <div className="font-bold text-[#010440]">How this rule works:</div>
                <p>
                  • Completed Floor entries lock immediately (no edits after submission).
                  <br />• Missing the {floorWindowMinutes || 30}-min Entry or Exit deadline allows immediate Teacher submission with a mandatory Floor Miss Reason (no BI approval needed), while permanently counting under Floor Defaults for Warnings.
                  <br />• Building Incharge views all defaults in their report and can issue Warnings or override if needed.
                </p>
              </div>
            </div>
          </div>

          {/* Per-Wing Lunch Window & Break Rules */}
          <div className="card-clean rounded-[4px] bg-white overflow-hidden">
            <div className="px-4 py-2.5 bg-[#010440] text-white flex flex-wrap items-center justify-between gap-2">
              <div className="text-xs font-semibold inline-flex items-center gap-1.5">
                <Building2 className="w-3.5 h-3.5 text-[#99A637]" />
                3. Per-Wing (Campus) Lunch Window &amp; Break Overrides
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
                          Reset to Global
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
                      className="w-full px-2 py-1.5 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white tabular-nums"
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
                      className="w-full px-2 py-1.5 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white tabular-nums"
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
                      className="w-full px-2 py-1.5 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white tabular-nums font-mono"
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
                      className="w-full px-2 py-1.5 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white tabular-nums font-mono"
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
                      className="w-full px-2 py-1.5 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white tabular-nums font-mono"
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
              className="inline-flex items-center gap-1.5 px-4 py-2 rounded-[4px] bg-[#010440] hover:bg-[#3B4FBF] text-white border-0 text-xs font-semibold btn-tactile disabled:opacity-50"
            >
              <Save className="w-4 h-4" />
              {saving ? "Saving Settings..." : "Save Policy Settings"}
            </button>
          </div>
        </form>
      )}
    </AppShell>
  );
}
