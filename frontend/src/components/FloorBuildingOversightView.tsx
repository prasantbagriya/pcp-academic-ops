"use client";

import { Building2, Layers, ShieldCheck, X } from "lucide-react";
import type { FloorBuildingOversightPayload } from "@/lib/types";

interface FloorBuildingOversightViewProps {
  report: FloorBuildingOversightPayload;
  selectedBuildingId?: number;
  onSelectBuildingId?: (buildingId: number) => void;
  selectedFloorUserId?: number;
  onSelectFloorUserId?: (userId: number) => void;
  showLedger?: boolean;
}

export function FloorBuildingOversightView({
  report,
  selectedBuildingId = 0,
  onSelectBuildingId,
  selectedFloorUserId = 0,
  onSelectFloorUserId,
  showLedger = true,
}: FloorBuildingOversightViewProps) {
  const isAnonymousSelf = report.viewer_mode === "FLOOR_INCHARGE_ANONYMOUS";

  return (
    <div className="space-y-4">
      {/* Scope & Redaction Banner */}
      <div className="p-3 rounded-[4px] bg-indigo-50/70 border border-indigo-200 text-xs text-[#010440] flex flex-col sm:flex-row sm:items-center justify-between gap-2">
        <div className="flex items-start gap-2">
          <ShieldCheck className="w-4 h-4 shrink-0 text-[#3B4FBF] mt-0.5" />
          <div>
            <strong>
              {isAnonymousSelf
                ? "My Floor Submission & Error Report:"
                : report.viewer_mode === "BUILDING_INCHARGE_OVERSIGHT"
                ? "Building Incharge Floor Oversight:"
                : "Admin Building & Floor Oversight:"}
            </strong>{" "}
            {isAnonymousSelf
              ? "Tracks slots submitted by you — completed logs, missed submissions, out-time pending entries, submitted mistakes (wrong time, status, or room), and total resolutions received. Teacher names and other floors stay hidden."
              : "Compare Floor Incharges, building submission compliance, missed out-times, and resolution error counts across buildings (teacher identities stay redacted)."}
          </div>
        </div>

        {report.assigned_buildings.length > 0 && (
          <div className="flex flex-wrap items-center gap-1 shrink-0">
            <span className="text-[10px] font-bold uppercase text-[#4B71BF] mr-1">
              Buildings ({report.assigned_buildings.length}):
            </span>
            {report.assigned_buildings.slice(0, 6).map((b) => (
              <span
                key={b.id}
                className="px-2 py-0.5 rounded-[4px] bg-white border border-slate-200 text-[10px] font-bold text-[#010440]"
              >
                {b.campus_code ? `${b.campus_code}·` : ""}
                {b.code}
              </span>
            ))}
            {report.assigned_buildings.length > 6 && (
              <span className="text-[10px] font-semibold text-slate-600">
                +{report.assigned_buildings.length - 6} more
              </span>
            )}
          </div>
        )}
      </div>

      {/* Building & Active Incharge Filter Pills */}
      {!isAnonymousSelf &&
        (report.assigned_buildings.length > 1 ||
          (selectedFloorUserId > 0 && report.selected_incharge)) && (
          <div className="flex flex-wrap items-center justify-between gap-2">
            {onSelectBuildingId && report.assigned_buildings.length > 1 ? (
              <div className="flex flex-nowrap overflow-x-auto ocs-scroll sm:flex-wrap items-center gap-1.5 pb-0.5">
                <button
                  type="button"
                  onClick={() => onSelectBuildingId(0)}
                  className={`px-2.5 py-1 rounded-[4px] border text-[11px] font-semibold whitespace-nowrap shrink-0 btn-tactile ${
                    selectedBuildingId === 0
                      ? "bg-[#010440] !text-white border-[#010440]"
                      : "bg-[#F6F8FA] text-[#010440] border-slate-200 hover:border-[#3B4FBF]/45"
                  }`}
                >
                  All Buildings ({report.assigned_buildings.length})
                </button>
                {report.assigned_buildings.map((b) => (
                  <button
                    key={b.id}
                    type="button"
                    onClick={() => onSelectBuildingId(b.id)}
                    className={`px-2.5 py-1 rounded-[4px] border text-[11px] font-semibold whitespace-nowrap shrink-0 btn-tactile ${
                      selectedBuildingId === b.id
                        ? "bg-[#3B4FBF] !text-white border-[#3B4FBF]"
                        : "bg-white text-[#010440] border-slate-200 hover:border-[#3B4FBF]/45"
                    }`}
                  >
                    {b.campus_code ? `${b.campus_code} · ` : ""}
                    {b.code}
                  </button>
                ))}
              </div>
            ) : (
              <div />
            )}

            {selectedFloorUserId > 0 && report.selected_incharge && onSelectFloorUserId && (
              <button
                type="button"
                onClick={() => onSelectFloorUserId(0)}
                className="inline-flex items-center gap-1 px-2.5 py-1 rounded-[4px] bg-amber-50 border border-amber-300 text-[11px] font-bold text-[#010440] whitespace-nowrap shrink-0 btn-tactile"
              >
                <span>Filtered: {report.selected_incharge.name}</span>
                <X className="w-3 h-3" />
              </button>
            )}
          </div>
        )}

      {/* 6 Accountability KPI Cards */}
      <div className="grid grid-cols-2 md:grid-cols-3 xl:grid-cols-6 gap-2.5 text-xs">
        <div className="card-clean rounded-[4px] p-3 bg-white">
          <div className="text-[10px] font-bold uppercase text-[#4B71BF]">Assigned Slots</div>
          <div className="text-xl font-bold text-[#010440] mt-1 tabular-nums">
            {report.kpis.total_assigned_slots}
          </div>
          <div className="text-[10px] text-slate-500">
            Elapsed: {report.kpis.elapsed_slots}
          </div>
        </div>

        <div className="card-clean rounded-[4px] p-3 bg-white">
          <div className="text-[10px] font-bold uppercase text-emerald-700">
            {isAnonymousSelf ? "Logs Completed" : "Completed Exits"}
          </div>
          <div className="text-xl font-bold text-[#010440] mt-1 tabular-nums">
            {report.kpis.completed_submissions_count}
          </div>
          <div className="text-[10px] text-emerald-700 font-semibold">
            {report.kpis.compliance_rate_pct}% Compliance
          </div>
        </div>

        <div className="card-clean rounded-[4px] p-3 bg-white">
          <div className="text-[10px] font-bold uppercase text-rose-700">Not Submitted</div>
          <div className="text-xl font-bold text-rose-700 mt-1 tabular-nums">
            {report.kpis.not_submitted_count}
          </div>
          <div className="text-[10px] text-slate-500">Missed · zero log</div>
        </div>

        <div className="card-clean rounded-[4px] p-3 bg-white">
          <div className="text-[10px] font-bold uppercase text-amber-700">Out-Time Pending</div>
          <div className="text-xl font-bold text-amber-700 mt-1 tabular-nums">
            {report.kpis.missing_exit_count}
          </div>
          <div className="text-[10px] text-slate-500">Class exit not submitted</div>
        </div>

        <div className="card-clean rounded-[4px] p-3 bg-white">
          <div className="text-[10px] font-bold uppercase text-rose-700">Submitted Late</div>
          <div className="text-xl font-bold text-[#010440] mt-1 tabular-nums">
            {report.kpis.missed_before_next_class_count}
          </div>
          <div className="text-[10px] text-slate-500">
            Past next start · {(report.kpis.delayed_room_joins_count ?? 0) > 0
              ? `${report.kpis.delayed_room_joins_count} wait delays (${report.kpis.delayed_room_join_minutes_total ?? 0}m)`
              : "0 wait delays"}
          </div>
        </div>

        <div className="card-clean rounded-[4px] p-3 bg-white">
          <div className="text-[10px] font-bold uppercase text-[#3B4FBF]">Resolutions Received</div>
          <div className="text-xl font-bold text-[#010440] mt-1 tabular-nums">
            {report.kpis.resolutions_raised_count}
          </div>
          <div className="text-[10px] text-[#3B4FBF] font-bold">
            Wrong Time: {report.kpis.timing_objections_count} · Errors: {report.kpis.approved_corrections_count}
          </div>
        </div>
      </div>

      {/* Submitted Error Breakdown & Accuracy */}
      <div className="card-clean rounded-[4px] p-3.5 bg-white grid grid-cols-1 md:grid-cols-2 gap-4 text-xs">
        <div className="space-y-2">
          <div className="font-bold text-[#010440]">
            {isAnonymousSelf
              ? "Submitted Data Error Breakdown"
              : "Submitted Error Categories (Redacted)"}
          </div>
          <div className="grid grid-cols-2 gap-2">
            <div className="p-2.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200 flex items-center justify-between">
              <span className="font-medium text-slate-700">Wrong Time Logged</span>
              <strong className="text-[#3B4FBF] tabular-nums">{report.kpis.timing_objections_count}</strong>
            </div>
            <div className="p-2.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200 flex items-center justify-between">
              <span className="font-medium text-slate-700">Wrong Status Logged</span>
              <strong className="text-[#010440] tabular-nums">{report.kpis.status_objections_count}</strong>
            </div>
            <div className="p-2.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200 flex items-center justify-between">
              <span className="font-medium text-slate-700">Slot / Room Errors</span>
              <strong className="text-[#010440] tabular-nums">{report.kpis.schedule_objections_count}</strong>
            </div>
            <div className="p-2.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200 flex items-center justify-between">
              <span className="font-medium text-slate-700">Duration Errors</span>
              <strong className="text-[#010440] tabular-nums">{report.kpis.credit_disputes_count}</strong>
            </div>
          </div>
        </div>

        <div className="space-y-2">
          <div className="font-bold text-[#010440]">Submission Accuracy &amp; Review Status</div>
          <div className="grid grid-cols-3 gap-2">
            <div className="p-2.5 rounded-[4px] bg-emerald-50 border border-emerald-200 text-center">
              <div className="text-[10px] font-bold text-emerald-800 uppercase">Accuracy</div>
              <div className="text-base font-bold text-emerald-900 tabular-nums mt-0.5">
                {report.kpis.accuracy_rate_pct}%
              </div>
            </div>
            <div className="p-2.5 rounded-[4px] bg-amber-50 border border-amber-200 text-center">
              <div className="text-[10px] font-bold text-amber-800 uppercase">Under Review</div>
              <div className="text-base font-bold text-amber-900 tabular-nums mt-0.5">
                {report.kpis.pending_objections_count}
              </div>
            </div>
            <div className="p-2.5 rounded-[4px] bg-rose-50 border border-rose-200 text-center">
              <div className="text-[10px] font-bold text-rose-800 uppercase">Confirmed Errors</div>
              <div className="text-base font-bold text-rose-900 tabular-nums mt-0.5">
                {report.kpis.approved_corrections_count}
              </div>
            </div>
          </div>
        </div>
      </div>

      {/* Building Incharges Comparison (Admin Head sees all Building Incharges; BI sees self scope) */}
      {report.building_incharges_comparison.length > 0 && (
        <div className="card-clean rounded-[4px] overflow-hidden bg-white">
          <div className="px-4 py-2.5 border-b border-slate-200 bg-[#F6F8FA] text-xs font-bold text-[#010440] flex items-center gap-1.5">
            <Building2 className="w-3.5 h-3.5 text-[#3B4FBF]" />
            <span>Building Incharge Supervision Summary</span>
          </div>
          <div className="overflow-x-auto ocs-scroll">
            <table className="w-full min-w-[920px] text-xs text-left tabular-nums">
              <thead className="bg-[#010440] text-white text-[10px] uppercase tracking-wider">
                <tr>
                  <th className="px-3 py-2 whitespace-nowrap">Building Incharge</th>
                  <th className="px-3 py-2 whitespace-nowrap">Assigned Buildings</th>
                  <th className="px-3 py-2 text-center whitespace-nowrap">Floor Team</th>
                  <th className="px-3 py-2 text-center whitespace-nowrap">Assigned Slots</th>
                  <th className="px-3 py-2 text-center whitespace-nowrap">Completed</th>
                  <th className="px-3 py-2 text-center whitespace-nowrap">Not Submitted</th>
                  <th className="px-3 py-2 text-center whitespace-nowrap">Out-Time Pending</th>
                  <th className="px-3 py-2 text-center whitespace-nowrap">Resolutions (Time)</th>
                  <th className="px-3 py-2 text-right whitespace-nowrap">Compliance</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-[#CCD3D9]/60">
                {report.building_incharges_comparison.map((row) => (
                  <tr key={row.incharge.id} className="hover:bg-[#F6F8FA]">
                    <td className="px-3 py-2">
                      <div className="max-w-[200px]">
                        <div className="font-bold text-[#010440] truncate">{row.incharge.name}</div>
                        <div className="text-[10px] text-slate-500 truncate">
                          {row.incharge.is_active ? "Active Building Incharge" : "Inactive"}
                        </div>
                      </div>
                    </td>
                    <td className="px-3 py-2">
                      <div className="max-w-[220px]">
                        <div className="font-semibold text-[#3B4FBF] truncate">
                          {row.assigned_buildings.length > 0
                            ? row.assigned_buildings.map((b) => b.code).join(", ")
                            : "No buildings assigned"}
                        </div>
                        <div className="text-[10px] text-slate-500 truncate">
                          {row.assigned_buildings.length} building(s)
                        </div>
                      </div>
                    </td>
                    <td className="px-3 py-2 text-center font-semibold">{row.floor_incharges_count}</td>
                    <td className="px-3 py-2 text-center font-semibold">{row.kpis.total_assigned_slots}</td>
                    <td className="px-3 py-2 text-center text-emerald-700 font-bold">
                      {row.kpis.completed_submissions_count}
                    </td>
                    <td className="px-3 py-2 text-center text-rose-700 font-bold">
                      {row.kpis.not_submitted_count}
                    </td>
                    <td className="px-3 py-2 text-center text-amber-700 font-bold">
                      {row.kpis.missing_exit_count}
                    </td>
                    <td className="px-3 py-2 text-center">
                      <span className="font-bold text-[#010440]">{row.kpis.resolutions_raised_count}</span>{" "}
                      <span className="text-[#3B4FBF]">({row.kpis.timing_objections_count}T)</span>
                    </td>
                    <td className="px-3 py-2 text-right font-bold text-[#010440]">
                      {row.kpis.compliance_rate_pct}%
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {/* Building-Wise Summary Table */}
      {report.building_summary.length > 0 && (
        <div className="card-clean rounded-[4px] overflow-hidden bg-white">
          <div className="px-4 py-2.5 border-b border-slate-200 bg-[#F6F8FA] text-xs font-bold text-[#010440] flex items-center gap-1.5">
            <Layers className="w-3.5 h-3.5 text-[#3B4FBF]" />
            <span>Building-Wise Floor Accountability</span>
          </div>
          <div className="overflow-x-auto ocs-scroll">
            <table className="w-full min-w-[880px] text-xs text-left tabular-nums">
              <thead className="bg-[#010440] text-white text-[10px] uppercase tracking-wider">
                <tr>
                  <th className="px-3 py-2 whitespace-nowrap">Building / Block</th>
                  <th className="px-3 py-2 text-center whitespace-nowrap">Floor Incharges</th>
                  <th className="px-3 py-2 text-center whitespace-nowrap">Assigned Slots</th>
                  <th className="px-3 py-2 text-center whitespace-nowrap">Completed</th>
                  <th className="px-3 py-2 text-center whitespace-nowrap">Not Submitted</th>
                  <th className="px-3 py-2 text-center whitespace-nowrap">Out-Time Pending</th>
                  <th className="px-3 py-2 text-center whitespace-nowrap">Resolutions</th>
                  <th className="px-3 py-2 text-right whitespace-nowrap">Compliance</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-[#CCD3D9]/60">
                {report.building_summary.map((b) => {
                  const active = selectedBuildingId === b.building_id;
                  return (
                    <tr
                      key={b.building_id}
                      onClick={() =>
                        onSelectBuildingId &&
                        onSelectBuildingId(active ? 0 : b.building_id)
                      }
                      className={`${onSelectBuildingId ? "cursor-pointer" : ""} ${
                        active ? "bg-indigo-50/70" : "hover:bg-[#F6F8FA]"
                      }`}
                    >
                      <td className="px-3 py-2">
                        <div className="max-w-[220px]">
                          <div className="font-bold text-[#010440] truncate">
                            {b.campus_code ? `${b.campus_code} · ` : ""}
                            {b.building_code}
                          </div>
                          <div className="text-[10px] text-slate-500 truncate">{b.building_name}</div>
                        </div>
                      </td>
                      <td className="px-3 py-2 text-center font-semibold">{b.floor_incharges_count}</td>
                      <td className="px-3 py-2 text-center font-semibold">{b.kpis.total_assigned_slots}</td>
                      <td className="px-3 py-2 text-center text-emerald-700 font-bold">
                        {b.kpis.completed_submissions_count}
                      </td>
                      <td className="px-3 py-2 text-center text-rose-700 font-bold">
                        {b.kpis.not_submitted_count}
                      </td>
                      <td className="px-3 py-2 text-center text-amber-700 font-bold">
                        {b.kpis.missing_exit_count}
                      </td>
                      <td className="px-3 py-2 text-center">
                        <span className="font-bold text-[#010440]">{b.kpis.resolutions_raised_count}</span>{" "}
                        <span className="text-[#3B4FBF]">({b.kpis.timing_objections_count}T)</span>
                      </td>
                      <td className="px-3 py-2 text-right font-bold text-[#010440]">
                        {b.kpis.compliance_rate_pct}%
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {/* Floor Incharges Comparison Table */}
      {report.floor_incharges_comparison.length > 0 && (
        <div className="card-clean rounded-[4px] overflow-hidden bg-white">
          <div className="px-4 py-2.5 border-b border-slate-200 bg-[#F6F8FA] text-xs font-bold text-[#010440]">
            Floor Incharges Summary (Click row to inspect individual Floor Incharge logs)
          </div>
          <div className="overflow-x-auto ocs-scroll">
            <table className="w-full min-w-[760px] text-xs text-left tabular-nums">
              <thead className="bg-[#010440] text-white text-[10px] uppercase tracking-wider">
                <tr>
                  <th className="px-3 py-2">Floor Incharge</th>
                  <th className="px-3 py-2 text-center">Assigned</th>
                  <th className="px-3 py-2 text-center">Completed</th>
                  <th className="px-3 py-2 text-center">Not Submitted</th>
                  <th className="px-3 py-2 text-center">Out-Time Pending</th>
                  <th className="px-3 py-2 text-center">Submitted Late</th>
                  <th className="px-3 py-2 text-center">Resolutions (Time)</th>
                  <th className="px-3 py-2 text-right">Compliance</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-[#CCD3D9]/60">
                {report.floor_incharges_comparison.map((row) => {
                  const selected = report.selected_incharge?.id === row.incharge.id;
                  return (
                    <tr
                      key={row.incharge.id}
                      onClick={() =>
                        onSelectFloorUserId &&
                        onSelectFloorUserId(selected ? 0 : row.incharge.id)
                      }
                      className={`${onSelectFloorUserId ? "cursor-pointer" : ""} ${
                        selected ? "bg-indigo-50/70" : "hover:bg-[#F6F8FA]"
                      }`}
                    >
                      <td className="px-3 py-2">
                        <div className="max-w-[220px]">
                          <div className="font-bold text-[#010440] truncate">{row.incharge.name}</div>
                          <div className="text-[10px] text-slate-500 truncate">
                            {[row.incharge.campus_code, row.incharge.building_code, row.incharge.floor_label]
                              .filter(Boolean)
                              .join(" · ")}
                          </div>
                        </div>
                      </td>
                      <td className="px-3 py-2 text-center font-semibold">{row.kpis.total_assigned_slots}</td>
                      <td className="px-3 py-2 text-center text-emerald-700 font-bold">
                        {row.kpis.completed_submissions_count}
                      </td>
                      <td className="px-3 py-2 text-center text-rose-700 font-bold">
                        {row.kpis.not_submitted_count}
                      </td>
                      <td className="px-3 py-2 text-center text-amber-700 font-bold">
                        {row.kpis.missing_exit_count}
                      </td>
                      <td className="px-3 py-2 text-center font-semibold">
                        {row.kpis.missed_before_next_class_count}
                      </td>
                      <td className="px-3 py-2 text-center">
                        <span className="font-bold text-[#010440]">{row.kpis.resolutions_raised_count}</span>{" "}
                        <span className="text-[#3B4FBF]">({row.kpis.timing_objections_count}T)</span>
                      </td>
                      <td className="px-3 py-2 text-right font-bold text-[#010440]">
                        {row.kpis.compliance_rate_pct}%
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {/* Day-Wise Breakdown Table */}
      <div className="card-clean rounded-[4px] overflow-hidden bg-white">
        <div className="px-4 py-2.5 border-b border-slate-200 bg-[#F6F8FA] text-xs font-bold text-[#010440]">
          {isAnonymousSelf
            ? `Day-Wise Floor Submission & Error Summary (${report.week_label})`
            : `Day-Wise Floor Log & Error Counts (${report.week_label})`}
        </div>
        <div className="overflow-x-auto ocs-scroll">
          <table className="w-full min-w-[680px] text-xs text-left tabular-nums">
            <thead className="bg-[#010440] text-white text-[10px] uppercase tracking-wider">
              <tr>
                <th className="px-3 py-2">Day &amp; Date</th>
                <th className="px-3 py-2 text-center">Assigned</th>
                <th className="px-3 py-2 text-center">Submitted</th>
                <th className="px-3 py-2 text-center">Not Submitted</th>
                <th className="px-3 py-2 text-center">Out-Time Pending</th>
                <th className="px-3 py-2 text-center">Submitted Late</th>
                <th className="px-3 py-2 text-center">Resolutions</th>
                <th className="px-3 py-2 text-center">Wrong Time</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-[#CCD3D9]/60">
              {report.daily_rows.map((d) => (
                <tr key={d.date} className="hover:bg-[#F6F8FA]">
                  <td className="px-3 py-2 font-semibold text-[#010440] whitespace-nowrap">
                    {d.day_name} · <span className="font-mono">{d.date}</span>
                  </td>
                  <td className="px-3 py-2 text-center">{d.assigned_slots}</td>
                  <td className="px-3 py-2 text-center text-emerald-700 font-semibold">
                    {d.submitted_complete}
                  </td>
                  <td className="px-3 py-2 text-center text-rose-700 font-semibold">{d.not_submitted}</td>
                  <td className="px-3 py-2 text-center text-amber-700 font-semibold">{d.missing_exit}</td>
                  <td className="px-3 py-2 text-center">{d.missed_before_next_class}</td>
                  <td className="px-3 py-2 text-center font-semibold">{d.resolutions_count}</td>
                  <td className="px-3 py-2 text-center font-bold text-[#3B4FBF]">
                    {d.timing_objections_count}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>

      {/* Room-by-Room Submissions Ledger (Strict for Building Incharge / Admin Head; always redacted of teacher names) */}
      {showLedger && !isAnonymousSelf && report.floor_logs_ledger.length > 0 && (
        <div className="card-clean rounded-[4px] overflow-hidden bg-white">
          <div className="px-4 py-2.5 border-b border-slate-200 bg-[#F6F8FA] text-xs font-bold text-[#010440]">
            Floor Submissions &amp; Out-Time Ledger (Latest {report.floor_logs_ledger.length} entries)
          </div>
          <div className="overflow-x-auto ocs-scroll">
            <table className="w-full min-w-[940px] text-xs text-left tabular-nums">
              <thead className="bg-[#010440] text-white text-[10px] uppercase tracking-wider">
                <tr>
                  <th className="px-3 py-2 whitespace-nowrap">Date &amp; Slot</th>
                  <th className="px-3 py-2 whitespace-nowrap">Building · Room · Floor</th>
                  <th className="px-3 py-2 whitespace-nowrap">Batch / Activity</th>
                  <th className="px-3 py-2 whitespace-nowrap">Floor Incharge</th>
                  <th className="px-3 py-2 whitespace-nowrap">Entry / Exit Log</th>
                  <th className="px-3 py-2 text-right whitespace-nowrap">Errors (Time)</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-[#CCD3D9]/60">
                {report.floor_logs_ledger.map((item) => (
                  <tr key={item.task_id} className="hover:bg-[#F6F8FA]">
                    <td className="px-3 py-2 whitespace-nowrap">
                      <div className="font-mono font-semibold text-[#010440]">{item.date}</div>
                      <div className="text-[10px] font-mono text-slate-500">{item.time}</div>
                    </td>
                    <td className="px-3 py-2">
                      <div className="max-w-[190px]">
                        <div className="font-bold text-[#010440] truncate">
                          {item.building_code ? `${item.building_code} · ` : ""}
                          {item.room_no}
                        </div>
                        <div className="text-[10px] text-slate-500 truncate">{item.floor_label}</div>
                      </div>
                    </td>
                    <td className="px-3 py-2 max-w-[190px]">
                      <div className="font-medium text-[#010440] cell-2line">{item.batch_display}</div>
                    </td>
                    <td className="px-3 py-2 whitespace-nowrap">
                      <div className="font-semibold text-[#3B4FBF] truncate max-w-[170px]">
                        {item.logged_by_name}
                      </div>
                    </td>
                    <td className="px-3 py-2 whitespace-nowrap">
                      <div className="max-w-[260px]">
                        <div
                          className={`text-[11px] font-bold truncate ${
                            item.status === "UNLOGGED"
                              ? "text-rose-700"
                              : item.exit_pending
                              ? "text-amber-700"
                              : "text-emerald-700"
                          }`}
                        >
                          {item.exit_pending ? "EXIT PENDING" : item.status} ·{" "}
                          <span className="font-mono font-semibold text-[#010440]">
                            {item.actual_in_time || "--:--"} → {item.actual_out_time || "--:--"}
                          </span>
                        </div>
                        <div className="text-[10px] truncate text-slate-500">
                          {item.teacher_arrived_on_time && (item.late_room_join_minutes ?? 0) > 0
                            ? `+${item.late_room_join_minutes}m wait · ${item.delay_reason || "Room wait"}`
                            : item.missed_before_next_class
                            ? "Submitted after next class start"
                            : "Logged within window"}
                        </div>
                      </div>
                    </td>
                    <td className="px-3 py-2 text-right whitespace-nowrap">
                      {item.objections_count > 0 ? (
                        <span className="px-2 py-0.5 rounded-[4px] bg-indigo-50 border border-indigo-200 text-[10px] font-bold text-[#3B4FBF]">
                          {item.objections_count} ({item.timing_objections_count}T)
                        </span>
                      ) : (
                        <span className="text-slate-400">0</span>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {/* Room Transition Delays (Teacher On Time, Classroom Joined Later) — Redacted of Teacher Names */}
      {(report.room_delay_events?.length ?? 0) > 0 && (
        <div className="card-clean rounded-[4px] overflow-hidden bg-white">
          <div className="px-4 py-2.5 border-b border-slate-200 bg-[#F6F8FA] text-xs font-bold text-[#010440]">
            Delayed Room Joins — Teacher Arrived On Time ({report.room_delay_events?.length})
          </div>
          <div className="overflow-x-auto ocs-scroll">
            <table className="w-full min-w-[780px] text-xs text-left tabular-nums">
              <thead className="bg-[#010440] text-white text-[10px] uppercase tracking-wider">
                <tr>
                  <th className="px-3 py-2 whitespace-nowrap">Date &amp; Slot</th>
                  <th className="px-3 py-2 whitespace-nowrap">Building · Room · Floor</th>
                  <th className="px-3 py-2 whitespace-nowrap">Teacher Arrival</th>
                  <th className="px-3 py-2 whitespace-nowrap">Room Joined (+Delay)</th>
                  <th className="px-3 py-2 whitespace-nowrap">Floor Delay Reason</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-[#CCD3D9]/60">
                {(report.room_delay_events || []).map((ev) => (
                  <tr key={ev.task_id} className="hover:bg-[#F6F8FA]">
                    <td className="px-3 py-2 whitespace-nowrap">
                      <div className="font-mono font-semibold text-[#010440]">{ev.date}</div>
                      <div className="text-[10px] font-mono text-slate-500">{ev.scheduled_slot}</div>
                    </td>
                    <td className="px-3 py-2">
                      <div className="max-w-[180px]">
                        <div className="font-bold text-[#010440] truncate">
                          {ev.building_code ? `${ev.building_code} · ` : ""}
                          {ev.room_no}
                        </div>
                        <div className="text-[10px] text-slate-500 truncate">{ev.floor_label}</div>
                      </div>
                    </td>
                    <td className="px-3 py-2 whitespace-nowrap">
                      <span className="px-2 py-0.5 rounded-[4px] bg-[#99A637]/15 border border-[#99A637]/50 text-[10px] font-bold text-[#010440]">
                        On Time ({ev.teacher_arrived_at || ev.scheduled_start})
                      </span>
                    </td>
                    <td className="px-3 py-2 whitespace-nowrap">
                      <span className="font-mono font-bold text-[#3B4FBF]">
                        {ev.actual_in_time || "—"} (+{ev.late_room_join_minutes}m)
                      </span>
                    </td>
                    <td className="px-3 py-2">
                      <div className="cell-2line max-w-[260px] text-[#010440]">
                        {ev.delay_reason || "Waiting for previous class exit"}
                      </div>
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
