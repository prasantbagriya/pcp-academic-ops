"use client";

import React, { useCallback, useEffect, useState } from "react";
import { AlertTriangle, Bell, CheckCircle2, Clock, Save, Settings } from "lucide-react";
import { AppShell } from "@/components/AppShell";
import { LoadingState } from "@/components/LoadingState";
import { ApiError, apiRequest } from "@/lib/api";
import { useAuthGuard } from "@/lib/useAuthGuard";
import type { OperationalPolicySettings } from "@/lib/types";

export default function SettingsPage() {
  const { user, loading } = useAuthGuard({ permissions: ["user_access_management"] });
  const [policy, setPolicy] = useState<OperationalPolicySettings | null>(null);
  const [busy, setBusy] = useState(true);
  const [saving, setSaving] = useState(false);
  const [bannerMsg, setBannerMsg] = useState<{ type: "ok" | "err"; text: string } | null>(null);

  const [lunchStart, setLunchStart] = useState("13:00");
  const [lunchEnd, setLunchEnd] = useState("13:40");
  const [midBreakMax, setMidBreakMax] = useState("40");
  const [lunchLateAlert, setLunchLateAlert] = useState("5");
  const [singleLateFlag, setSingleLateFlag] = useState("5");
  const [weeklyLateDays, setWeeklyLateDays] = useState("3");
  const [weeklyLateMins, setWeeklyLateMins] = useState("8");
  const [weeklyRequireBoth, setWeeklyRequireBoth] = useState(false);
  const [floorWindowMinutes, setFloorWindowMinutes] = useState("30");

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
      setLunchLateAlert(String(p.lunch_break_late_alert_minutes));
      setSingleLateFlag(String(p.single_class_late_flag_minutes));
      setWeeklyLateDays(String(p.weekly_late_days_threshold));
      setWeeklyLateMins(String(p.weekly_late_total_minutes_threshold));
      setWeeklyRequireBoth(Boolean(p.weekly_flag_require_both));
      setFloorWindowMinutes(String(p.floor_submission_window_minutes ?? 30));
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
          lunch_break_late_alert_minutes: Number(lunchLateAlert),
          single_class_late_flag_minutes: Number(singleLateFlag),
          weekly_late_days_threshold: Number(weeklyLateDays),
          weekly_late_total_minutes_threshold: Number(weeklyLateMins),
          weekly_flag_require_both: weeklyRequireBoth,
          floor_submission_window_minutes: Number(floorWindowMinutes),
        }),
      });
      setPolicy(res.data);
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
              <strong>Cross-Wing Working Hours (Admin Only):</strong> Free time before{" "}
              <span className="font-mono font-semibold text-[#010440]">{lunchStart}</span> gets{" "}
              <strong>0m</strong> credit; mid-shift / lunch breaks between two lectures up to{" "}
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

              <label className="space-y-1 block text-xs pt-1">
                <span className="font-semibold text-[#010440] block">
                  Max Mid-Break Working Time Between Lectures (Minutes)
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
                  Break between two scheduled lectures (e.g. 40 min across wings) counted inside Admin Incharge Working Hours Report.
                </span>
              </label>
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
              <div className="text-xs font-bold tracking-wide">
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
