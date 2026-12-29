"use client";

import React, { useState } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { AlertTriangle, Building2, CheckCircle2, Flag, Settings } from "lucide-react";
import { ApiError, apiRequest, IS_STATIC_EXPORT, navigateClientHref } from "@/lib/api";
import { formatDurationMinutes } from "@/lib/formatDuration";
import type {
  PunctualityFlagCandidate,
  PunctualityGovernancePayload,
  WingBreakAnalysisPayload,
} from "@/lib/types";

export function AdminWingBreakReportPanel({
  analysis,
  searchQuery,
}: {
  analysis: WingBreakAnalysisPayload;
  searchQuery: string;
}) {
  const q = searchQuery.trim().toLowerCase();
  const rows = (analysis.rows || []).filter((r) => {
    if (!q) return true;
    return `${r.faculty_code} ${r.faculty_name} ${r.home_campus_code} ${r.wings_covered}`
      .toLowerCase()
      .includes(q);
  });
  const s = analysis.summary;
  const stdRoomBreak = analysis.policy?.standard_room_break_minutes ?? 10;

  return (
    <div className="space-y-4">
      <div className="p-3 rounded-[4px] bg-indigo-50/70 border border-indigo-200 text-xs text-[#010440] flex flex-col sm:flex-row sm:items-center justify-between gap-2">
        <div className="flex items-start gap-2">
          <Building2 className="w-4 h-4 shrink-0 text-[#3B4FBF] mt-0.5" />
          <div className="space-y-1">
            <div>
              <strong>Admin Cross-Wing Travel &amp; {stdRoomBreak}m Room Break Report:</strong>{" "}
              Cross-wing travel time and the uniform{" "}
              <span className="font-mono font-semibold text-[#3B4FBF]">{stdRoomBreak}m</span>{" "}
              room/washroom break are tracked <strong>separately</strong> from live class hours.
            </div>
            <ul className="list-disc pl-4 text-[11px] text-slate-700 space-y-0.5">
              <li>Manual teacher <strong>Lunch Break</strong> slot overrides the wing/global lunch break.</li>
              <li>Cross-wing transfer across lunch: the <strong>lunch break time itself</strong> counts as wing travel (no extra travel added).</li>
              <li>Cross-wing transfer outside lunch: the <strong>full gap between classes</strong> counts as wing-to-wing travel time.</li>
              <li>Same-wing class break (washroom/toilet): uniform <strong>{stdRoomBreak}m</strong> applies to all rooms &amp; teachers.</li>
            </ul>
            {analysis.wing_policies && analysis.wing_policies.some((w) => w.is_wing_override) && (
              <div className="flex flex-wrap items-center gap-1.5 pt-1">
                {analysis.wing_policies
                  .filter((w) => w.is_wing_override)
                  .map((w) => (
                    <span
                      key={w.campus_id}
                      className="inline-flex items-center gap-1 px-2 py-0.5 rounded-[4px] bg-white border border-indigo-200 text-[10px] font-semibold text-[#010440] tabular-nums"
                    >
                      <span className="font-bold text-[#3B4FBF]">{w.code}</span>
                      {w.lunch_break_enabled === false ? "Lunch Off" : `Lunch ${w.lunch_window}`}
                    </span>
                  ))}
              </div>
            )}
          </div>
        </div>
      </div>

      {s && (
        <div className="grid grid-cols-2 sm:grid-cols-3 xl:grid-cols-6 gap-2.5 text-xs tabular-nums">
          <div className="card-clean rounded-[4px] p-3 bg-white">
            <div className="text-[10px] font-bold uppercase text-[#4B71BF]">Multi-Wing Teachers</div>
            <div className="text-lg font-bold text-[#010440] mt-0.5">
              {s.multi_wing_faculty_count} / {s.faculty_count}
            </div>
            <div className="text-[10px] text-slate-500">Cross-wing faculty</div>
          </div>
          <div className="card-clean rounded-[4px] p-3 bg-white">
            <div className="text-[10px] font-bold uppercase text-[#4B71BF]">Live Class Time</div>
            <div className="text-lg font-bold text-[#010440] mt-0.5">
              {formatDurationMinutes(s.total_class_minutes)}
            </div>
            <div className="text-[10px] text-slate-500">Separate from travel</div>
          </div>
          <div className="card-clean rounded-[4px] p-3 bg-indigo-50/70 border-indigo-200">
            <div className="text-[10px] font-bold uppercase text-[#3B4FBF]">Lunch as Travel</div>
            <div className="text-lg font-bold text-[#010440] mt-0.5">
              {formatDurationMinutes(s.total_lunch_travel_minutes ?? 0)}
            </div>
            <div className="text-[10px] text-slate-600">Across lunch window</div>
          </div>
          <div className="card-clean rounded-[4px] p-3 bg-sky-50/70 border-sky-200">
            <div className="text-[10px] font-bold uppercase text-sky-800">Between-Class Travel</div>
            <div className="text-lg font-bold text-sky-950 mt-0.5">
              {formatDurationMinutes(s.total_direct_travel_minutes ?? 0)}
            </div>
            <div className="text-[10px] text-sky-800">Full cross-wing gap</div>
          </div>
          <div className="card-clean rounded-[4px] p-3 bg-amber-50/70 border-amber-200">
            <div className="text-[10px] font-bold uppercase text-amber-800">Room Break ({stdRoomBreak}m)</div>
            <div className="text-lg font-bold text-amber-900 mt-0.5">
              {formatDurationMinutes(s.total_room_break_minutes ?? 0)}
            </div>
            <div className="text-[10px] text-amber-800">Uniform for all</div>
          </div>
          <div className="card-clean rounded-[4px] p-3 bg-white">
            <div className="text-[10px] font-bold uppercase text-slate-600">Total Wing Travel</div>
            <div className="text-lg font-bold text-[#3B4FBF] mt-0.5">
              {formatDurationMinutes(s.total_cross_wing_transit_minutes ?? 0)}
            </div>
            <div className="text-[10px] text-slate-500">Tracked separately</div>
          </div>
        </div>
      )}

      <div className="overflow-x-auto ocs-scroll border border-slate-200 rounded-[4px]">
        <table className="w-full min-w-[700px] lg:min-w-0 text-xs text-left tabular-nums">
          <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
            <tr>
              <th className="px-2.5 py-2">Faculty</th>
              <th className="px-2.5 py-2">Wings Covered</th>
              <th className="px-2 py-2 text-center">Live Class Time</th>
              <th className="px-2 py-2 text-center">Lunch as Travel</th>
              <th className="px-2 py-2 text-center">Direct Wing Travel</th>
              <th className="px-2 py-2 text-center">Total Travel</th>
              <th className="px-2 py-2 text-center">Room Break ({stdRoomBreak}m)</th>
              <th className="px-2 py-2 text-center">Free Gap</th>
              <th className="px-2.5 py-2">Gap Breakdown</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-[#CCD3D9]/60">
            {rows.length === 0 ? (
              <tr>
                <td colSpan={9} className="px-3 py-8 text-center text-slate-500">
                  No matching faculty travel or break rows found in selected range.
                </td>
              </tr>
            ) : (
              rows.map((r) => (
                <tr key={r.faculty_id} className="hover:bg-[#F6F8FA]">
                  <td className="px-3 py-2">
                    <div className="max-w-[200px]">
                      <div className="font-bold text-[#010440] truncate">
                        <span className="font-mono text-[#3B4FBF] mr-1">{r.faculty_code}</span>
                        {r.faculty_name}
                      </div>
                      <div className="text-[10px] text-slate-500 truncate">{r.days_count} active day(s)</div>
                    </div>
                  </td>
                  <td className="px-3 py-2">
                    <div className="max-w-[170px]">
                      <div className="font-semibold text-[#010440] truncate">{r.wings_covered}</div>
                      <div className="text-[10px] text-[#3B4FBF] truncate">
                        {r.is_multi_wing ? `${r.cross_wing_hops} wing jump(s)` : "Single wing"}
                      </div>
                    </div>
                  </td>
                  <td className="px-3 py-2 text-center font-semibold">
                    {formatDurationMinutes(r.pure_class_minutes)}
                  </td>
                  <td className="px-3 py-2 text-center font-semibold text-[#3B4FBF]">
                    {formatDurationMinutes(r.lunch_travel_minutes ?? 0)}
                  </td>
                  <td className="px-3 py-2 text-center font-semibold text-sky-800">
                    {formatDurationMinutes(r.direct_travel_minutes ?? 0)}
                  </td>
                  <td className="px-3 py-2 text-center font-bold text-[#010440]">
                    {formatDurationMinutes(r.cross_wing_transit_minutes ?? 0)}
                  </td>
                  <td className="px-3 py-2 text-center font-semibold text-amber-800">
                    {formatDurationMinutes(r.room_break_minutes ?? 0)}
                  </td>
                  <td className="px-3 py-2 text-center font-medium text-slate-600">
                    {formatDurationMinutes(r.free_gap_minutes ?? 0)}
                  </td>
                  <td className="px-3 py-2">
                    <div className="cell-2line max-w-[260px] text-[10px] text-slate-600">
                      {r.gap_samples.length > 0
                        ? r.gap_samples
                            .slice(0, 2)
                            .map((g) => {
                              if (g.cross_wing) {
                                const note =
                                  g.gap_kind === "LUNCH_AS_TRAVEL"
                                    ? "lunch used as travel"
                                    : g.gap_kind === "LUNCH_AND_WING_TRAVEL"
                                      ? `${g.lunch_travel_minutes ?? 0}m lunch + ${g.direct_travel_minutes ?? 0}m travel`
                                      : `${g.direct_travel_minutes ?? g.total_minutes}m travel`;
                                return `${g.window} (${g.from_wing}→${g.to_wing}: ${note})`;
                              }
                              const parts: string[] = [];
                              if ((g.room_break_minutes ?? 0) > 0) parts.push(`${g.room_break_minutes}m room break`);
                              if ((g.lunch_break_gap_minutes ?? 0) > 0) parts.push(`${g.lunch_break_gap_minutes}m lunch`);
                              if ((g.free_gap_minutes ?? 0) > 0) parts.push(`${g.free_gap_minutes}m free`);
                              return `${g.window} (${g.from_wing}: ${parts.join(", ") || `${g.total_minutes}m`})`;
                            })
                            .join(" · ")
                        : "Continuous blocks (no gaps)"}
                    </div>
                  </td>
                </tr>
              ))
            )}
          </tbody>
        </table>
      </div>
    </div>
  );
}

export function AdminPunctualityFlagsPanel({
  governance,
  facultyOptions,
  canEditSettings,
  onReload,
}: {
  governance: PunctualityGovernancePayload;
  facultyOptions: Array<{ id: number; faculty_code: string; name: string; home_campus_code: string | null }>;
  canEditSettings: boolean;
  onReload: () => Promise<void>;
}) {
  const router = useRouter();
  const [busyKey, setBusyKey] = useState<string | null>(null);
  const [statusMsg, setStatusMsg] = useState<string | null>(null);
  const [manualFacId, setManualFacId] = useState(
    facultyOptions[0] ? String(facultyOptions[0].id) : ""
  );
  const [manualScope, setManualScope] = useState<"SINGLE_LATE" | "WEEKLY_LATE" | "LUNCH_LATE" | "MANUAL">(
    "MANUAL"
  );
  const [manualReason, setManualReason] = useState("");
  const [notifyTeacher, setNotifyTeacher] = useState(true);

  const th = governance.thresholds;

  async function confirmCandidateFlag(c: PunctualityFlagCandidate) {
    setBusyKey(c.candidate_key);
    setStatusMsg(null);
    try {
      const res = await apiRequest<{ success: boolean; message?: string }>(
        "/admin/punctuality-flags",
        {
          method: "POST",
          body: JSON.stringify({
            faculty_id: c.faculty_id,
            flag_scope: c.flag_scope,
            flag_date: c.flag_date,
            late_days_count: c.late_days_count,
            late_minutes_total: c.late_minutes_total,
            trigger_reason: c.trigger_reason,
            notify_teacher: true,
          }),
        }
      );
      setStatusMsg(res.message || "Teacher flagged.");
      await onReload();
    } catch (err) {
      setStatusMsg(err instanceof ApiError ? err.message : "Failed to save punctuality flag.");
    } finally {
      setBusyKey(null);
    }
  }

  async function raiseManualFlag(e: React.FormEvent) {
    e.preventDefault();
    if (!manualFacId || !manualReason.trim()) return;
    setBusyKey("MANUAL_FORM");
    setStatusMsg(null);
    try {
      const res = await apiRequest<{ success: boolean; message?: string }>(
        "/admin/punctuality-flags",
        {
          method: "POST",
          body: JSON.stringify({
            faculty_id: Number(manualFacId),
            flag_scope: manualScope,
            trigger_reason: manualReason.trim(),
            notify_teacher: notifyTeacher,
          }),
        }
      );
      setManualReason("");
      setStatusMsg(res.message || "Punctuality flag recorded.");
      await onReload();
    } catch (err) {
      setStatusMsg(err instanceof ApiError ? err.message : "Failed to raise flag.");
    } finally {
      setBusyKey(null);
    }
  }

  async function resolveFlag(id: number, status: "ACKNOWLEDGED" | "DISMISSED") {
    setBusyKey(`RES_${id}`);
    setStatusMsg(null);
    try {
      const res = await apiRequest<{ success: boolean; message?: string }>(
        `/admin/punctuality-flags/${id}/resolve`,
        {
          method: "POST",
          body: JSON.stringify({ status }),
        }
      );
      setStatusMsg(res.message || "Flag updated.");
      await onReload();
    } catch (err) {
      setStatusMsg(err instanceof ApiError ? err.message : "Failed to update flag.");
    } finally {
      setBusyKey(null);
    }
  }

  return (
    <div className="space-y-4">
      <div className="p-3 rounded-[4px] bg-amber-50/80 border border-amber-200 text-xs text-[#010440] flex flex-col sm:flex-row sm:items-center justify-between gap-2">
        <div className="flex items-start gap-2">
          <AlertTriangle className="w-4 h-4 shrink-0 text-amber-700 mt-0.5" />
          <div>
            <strong>Academic Head Late Flag Thresholds:</strong> Single class ≥{" "}
            <strong className="font-mono">{th.single_class_late_flag_minutes}m</strong> · Weekly cumulative{" "}
            <strong className="font-mono">
              {th.weekly_late_days_threshold}d / {th.weekly_late_total_minutes_threshold}m
            </strong>{" "}
            · Post-lunch late alert:{" "}
            {th.lunch_break_enabled === false ? (
              <strong className="font-mono text-slate-600">OFF</strong>
            ) : (
              <>
                ≥ <strong className="font-mono">{th.lunch_break_late_alert_minutes}m</strong>
              </>
            )}{" "}
            (Teachers waiting outside on time are excluded).
          </div>
        </div>
        {canEditSettings && (
          <Link
            href="/settings"
            prefetch={!IS_STATIC_EXPORT}
            onClick={(e) => navigateClientHref("/settings", router, e)}
            className="shrink-0 whitespace-nowrap inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-[4px] bg-white border border-slate-200 hover:border-[#3B4FBF]/45 text-xs font-semibold text-[#010440] btn-tactile"
          >
            <Settings className="w-3.5 h-3.5 text-[#3B4FBF]" />
            Edit Thresholds
          </Link>
        )}
      </div>

      {statusMsg && (
        <div className="p-2.5 rounded-[4px] bg-[#99A637]/15 border border-[#99A637] text-xs font-semibold text-[#010440]">
          {statusMsg}
        </div>
      )}

      {/* Academic Head Manual Flag Form */}
      <form
        onSubmit={raiseManualFlag}
        className="card-clean rounded-[4px] p-3.5 bg-[#F6F8FA] border-slate-200 grid grid-cols-1 md:grid-cols-12 gap-2.5 text-xs items-end"
      >
        <label className="md:col-span-3 space-y-1">
          <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Teacher</span>
          <select
            value={manualFacId}
            onChange={(e) => setManualFacId(e.target.value)}
            className="w-full px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white font-semibold"
          >
            {facultyOptions.map((f) => (
              <option key={f.id} value={f.id}>
                {f.faculty_code} — {f.name}
              </option>
            ))}
          </select>
        </label>
        <label className="md:col-span-2 space-y-1">
          <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Flag Type</span>
          <select
            value={manualScope}
            onChange={(e) => setManualScope(e.target.value as typeof manualScope)}
            className="w-full px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white font-semibold"
          >
            <option value="SINGLE_LATE">Single Late (≥{th.single_class_late_flag_minutes}m)</option>
            <option value="WEEKLY_LATE">Weekly Cumul. ({th.weekly_late_days_threshold}d/{th.weekly_late_total_minutes_threshold}m)</option>
            <option value="LUNCH_LATE">Lunch Break Late</option>
            <option value="MANUAL">Academic Head Flag</option>
          </select>
        </label>
        <label className="md:col-span-4 space-y-1">
          <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Reason / Warning Note</span>
          <input
            type="text"
            required
            value={manualReason}
            onChange={(e) => setManualReason(e.target.value)}
            placeholder="e.g. Repeated 5m+ late entry this week"
            className="w-full px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white"
          />
        </label>
        <div className="md:col-span-3 flex items-center justify-between gap-2">
          <label className="inline-flex items-center gap-1.5 text-[11px] font-medium cursor-pointer">
            <input
              type="checkbox"
              checked={notifyTeacher}
              onChange={(e) => setNotifyTeacher(e.target.checked)}
              className="rounded border-slate-300"
            />
            Notify
          </label>
          <button
            type="submit"
            disabled={busyKey === "MANUAL_FORM"}
            className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] bg-[#010440] hover:bg-[#3B4FBF] text-white text-xs font-semibold whitespace-nowrap shrink-0 btn-tactile"
          >
            <Flag className="w-3.5 h-3.5" />
            Flag Teacher
          </button>
        </div>
      </form>

      {/* Auto-Detected Rule Breaches */}
      <div className="card-clean rounded-[4px] overflow-hidden bg-white">
        <div className="px-4 py-2.5 border-b border-slate-200 bg-[#F6F8FA] text-xs font-bold text-[#010440]">
          Live Rule Breaches ({governance.live_candidates.length})
        </div>
          <div className="overflow-x-auto ocs-scroll">
          <table className="w-full min-w-[600px] md:min-w-0 text-xs text-left tabular-nums">
            <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
              <tr>
                <th className="px-3 py-2 whitespace-nowrap">Faculty</th>
                <th className="px-3 py-2 whitespace-nowrap">Rule</th>
                <th className="px-3 py-2 whitespace-nowrap">Date / Week</th>
                <th className="px-3 py-2 whitespace-nowrap">Breach Detail</th>
                <th className="px-3 py-2 text-right whitespace-nowrap">Action</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-[#CCD3D9]/60">
              {governance.live_candidates.length === 0 ? (
                <tr>
                  <td colSpan={5} className="px-3 py-6 text-center text-slate-500">
                    No late-threshold breaches detected in this range.
                  </td>
                </tr>
              ) : (
                governance.live_candidates.map((c) => (
                  <tr key={c.candidate_key} className="hover:bg-[#F6F8FA]">
                    <td className="px-3 py-2 font-bold text-[#010440]">
                      <div className="cell-2line max-w-[220px]">
                        <span className="font-mono text-[#3B4FBF] mr-1">{c.faculty_code}</span>
                        {c.faculty_name}
                      </div>
                    </td>
                    <td className="px-3 py-2 whitespace-nowrap">
                      <span
                        className={`px-2 py-0.5 rounded-[4px] text-[10px] font-bold border whitespace-nowrap ${
                          c.flag_scope === "LUNCH_LATE"
                            ? "bg-amber-50 border-amber-300 text-amber-900"
                            : "bg-rose-50 border-rose-200 text-rose-800"
                        }`}
                      >
                        {c.flag_scope}
                      </span>
                    </td>
                    <td className="px-3 py-2 font-mono whitespace-nowrap">{c.flag_date}</td>
                    <td className="px-3 py-2">
                      <div className="cell-2line max-w-[300px]">{c.trigger_reason}</div>
                    </td>
                    <td className="px-3 py-2 text-right">
                      <button
                        type="button"
                        disabled={busyKey === c.candidate_key}
                        onClick={() => void confirmCandidateFlag(c)}
                        className="px-2.5 py-1 rounded-[4px] bg-[#3B4FBF] hover:bg-[#010440] text-white text-[11px] font-semibold whitespace-nowrap shrink-0 btn-tactile"
                      >
                        Confirm Flag &amp; Alert
                      </button>
                    </td>
                  </tr>
                ))
              )}
            </tbody>
          </table>
        </div>
      </div>

      {/* Saved / Open Academic Head Flags */}
      {governance.persisted_flags.length > 0 && (
        <div className="card-clean rounded-[4px] overflow-hidden bg-white">
          <div className="px-4 py-2.5 border-b border-slate-200 bg-[#F6F8FA] text-xs font-bold text-[#010440]">
            Academic Head Punctuality Flag Log ({governance.persisted_flags.length})
          </div>
          <div className="overflow-x-auto ocs-scroll">
            <table className="w-full min-w-[600px] md:min-w-0 text-xs text-left tabular-nums">
              <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                <tr>
                  <th className="px-3 py-2 whitespace-nowrap">Faculty</th>
                  <th className="px-3 py-2 whitespace-nowrap">Type</th>
                  <th className="px-3 py-2 whitespace-nowrap">Date</th>
                  <th className="px-3 py-2 whitespace-nowrap">Reason</th>
                  <th className="px-3 py-2 whitespace-nowrap">Status</th>
                  <th className="px-3 py-2 text-right whitespace-nowrap">Resolve</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-[#CCD3D9]/60">
                {governance.persisted_flags.map((f) => (
                  <tr key={f.id} className="hover:bg-[#F6F8FA]">
                    <td className="px-3 py-2 font-bold text-[#010440]">
                      <div className="cell-2line max-w-[220px]">
                        <span className="font-mono text-[#3B4FBF] mr-1">{f.faculty_code}</span>
                        {f.faculty_name}
                      </div>
                    </td>
                    <td className="px-3 py-2 font-mono whitespace-nowrap">{f.flag_scope}</td>
                    <td className="px-3 py-2 font-mono whitespace-nowrap">{f.flag_date}</td>
                    <td className="px-3 py-2">
                      <div className="cell-2line max-w-[260px]">{f.trigger_reason}</div>
                    </td>
                    <td className="px-3 py-2 whitespace-nowrap">
                      <span
                        className={`px-2 py-0.5 rounded-[4px] text-[10px] font-bold border whitespace-nowrap ${
                          f.status === "OPEN"
                            ? "bg-rose-50 border-rose-200 text-rose-800"
                            : "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                        }`}
                      >
                        {f.status}
                      </span>
                    </td>
                    <td className="px-3 py-2 text-right space-x-1.5 whitespace-nowrap">
                      {f.status === "OPEN" ? (
                        <>
                          <button
                            type="button"
                            disabled={busyKey === `RES_${f.id}`}
                            onClick={() => void resolveFlag(f.id, "ACKNOWLEDGED")}
                            className="inline-flex items-center gap-1 px-2.5 py-1 rounded-[4px] bg-[#99A637]/20 border border-[#99A637] text-[11px] font-bold text-[#010440] whitespace-nowrap shrink-0 btn-tactile"
                          >
                            <CheckCircle2 className="w-3 h-3" /> Ack
                          </button>
                          <button
                            type="button"
                            disabled={busyKey === `RES_${f.id}`}
                            onClick={() => void resolveFlag(f.id, "DISMISSED")}
                            className="px-2.5 py-1 rounded-[4px] bg-white border border-slate-200 text-[11px] font-semibold text-slate-600 whitespace-nowrap shrink-0 btn-tactile"
                          >
                            Dismiss
                          </button>
                        </>
                      ) : (
                        <span className="text-[10px] text-slate-500">
                          {f.resolved_by_name || "Resolved"}
                        </span>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      )}
    </div>
  );
}
