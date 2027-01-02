"use client";

import Link from "next/link";
import { useState } from "react";
import {
  AlertTriangle,
  BarChart3,
  Building2,
  CheckCircle2,
  Download,
  FileText,
  Layers,
  PieChart,
  ShieldAlert,
  ShieldCheck,
  TrendingUp,
  X,
} from "lucide-react";
import { SideDrawer } from "@/components/SideDrawer";
import {
  ApiError,
  apiRequest,
  downloadExcelExport,
  downloadFloorBuildingCsv,
  downloadFloorBuildingPdf,
  type FloorOversightCsvSubType,
} from "@/lib/api";
import type { FloorBuildingOversightPayload } from "@/lib/types";

interface FloorBuildingOversightViewProps {
  report: FloorBuildingOversightPayload;
  selectedBuildingId?: number;
  onSelectBuildingId?: (buildingId: number) => void;
  selectedFloorUserId?: number;
  onSelectFloorUserId?: (userId: number) => void;
  selectedBuildingInchargeId?: number;
  onSelectBuildingInchargeId?: (userId: number) => void;
  campusId?: string | number;
  dateFrom?: string;
  dateTo?: string;
  canExportExcel?: boolean;
  canIssueNotices?: boolean;
  canWarnBuildingIncharges?: boolean;
  showLedger?: boolean;
  onWarningIssued?: () => void;
}

interface WarnDraftTarget {
  floorUserId: number;
  floorUserName: string;
  buildingId?: number | null;
  dprTaskId?: number | null;
  category: "MISSED_ENTRY" | "MISSED_EXIT" | "INCOMPLETE_SLOT" | "MANUAL";
  defaultReason: string;
}

const SPLIT_COLORS = ["#99A637", "#F59E0B", "#E11D48", "#3B4FBF"];

export function FloorBuildingOversightView({
  report,
  selectedBuildingId = 0,
  onSelectBuildingId,
  selectedFloorUserId = 0,
  onSelectFloorUserId,
  selectedBuildingInchargeId = 0,
  onSelectBuildingInchargeId,
  campusId,
  dateFrom,
  dateTo,
  canExportExcel = false,
  canIssueNotices = false,
  canWarnBuildingIncharges = false,
  showLedger = true,
  onWarningIssued,
}: FloorBuildingOversightViewProps) {
  const isAnonymousSelf = report.viewer_mode === "FLOOR_INCHARGE_ANONYMOUS";
  const canIssueWarnings = !isAnonymousSelf;

  const [warnTarget, setWarnTarget] = useState<WarnDraftTarget | null>(null);
  const [warnCategory, setWarnCategory] = useState<WarnDraftTarget["category"]>("MISSED_ENTRY");
  const [warnReason, setWarnReason] = useState("");
  const [warnBusy, setWarnBusy] = useState(false);
  const [warnError, setWarnError] = useState<string | null>(null);
  const [warnBanner, setWarnBanner] = useState<string | null>(null);
  const [ackBusyId, setAckBusyId] = useState<number | null>(null);
  const [csvSubType, setCsvSubType] = useState<FloorOversightCsvSubType>(
    isAnonymousSelf ? "daily_rows" : "floor_incharges"
  );
  const [exportBusy, setExportBusy] = useState(false);

  const resolvedFrom = dateFrom || report.week_start;
  const resolvedTo = dateTo || report.week_end;
  const exportQuery = {
    campusId: campusId && Number(campusId) > 0 ? Number(campusId) : undefined,
    buildingId: selectedBuildingId > 0 ? selectedBuildingId : undefined,
    floorUserId: selectedFloorUserId > 0 ? selectedFloorUserId : undefined,
    buildingInchargeUserId: selectedBuildingInchargeId > 0 ? selectedBuildingInchargeId : undefined,
    dateFrom: resolvedFrom,
    dateTo: resolvedTo,
  };

  async function runOversightExport(task: () => Promise<void>) {
    if (exportBusy) return;
    setExportBusy(true);
    try {
      await task();
    } catch (err) {
      setWarnBanner(err instanceof Error ? err.message : "Failed to generate export.");
    } finally {
      setExportBusy(false);
    }
  }

  function openWarningDrawer(target: WarnDraftTarget) {
    setWarnTarget(target);
    setWarnCategory(target.category);
    setWarnReason(target.defaultReason);
    setWarnError(null);
  }

  async function submitFloorWarning(e: React.FormEvent) {
    e.preventDefault();
    if (!warnTarget || warnBusy) return;
    setWarnBusy(true);
    setWarnError(null);
    try {
      const res = await apiRequest<{ success: boolean; message?: string }>("/floor/warnings", {
        method: "POST",
        body: JSON.stringify({
          floor_user_id: warnTarget.floorUserId,
          building_id: warnTarget.buildingId ?? null,
          dpr_task_id: warnTarget.dprTaskId ?? null,
          category: warnCategory,
          reason: warnReason.trim(),
        }),
      });
      setWarnTarget(null);
      setWarnBanner(res.message || `Warning sent to ${warnTarget.floorUserName}.`);
      setTimeout(() => setWarnBanner(null), 5000);
      onWarningIssued?.();
    } catch (err) {
      setWarnError(err instanceof ApiError ? err.message : "Failed to issue warning.");
    } finally {
      setWarnBusy(false);
    }
  }

  async function acknowledgeFloorWarning(warningId: number) {
    if (ackBusyId !== null) return;
    setAckBusyId(warningId);
    try {
      await apiRequest(`/floor/warnings/${warningId}/acknowledge`, { method: "POST" });
      onWarningIssued?.();
    } catch (err) {
      setWarnBanner(err instanceof Error ? err.message : "Could not acknowledge floor warning.");
    } finally {
      setAckBusyId(null);
    }
  }

  return (
    <div className="space-y-4">
      {warnBanner && (
        <div
          role="status"
          className="p-2.5 rounded-lg bg-[#99A637]/15 border border-[#99A637] text-xs font-semibold text-[#010440] flex items-center justify-between gap-2"
        >
          <span>{warnBanner}</span>
          <button type="button" onClick={() => setWarnBanner(null)} aria-label="Dismiss message" className="text-[#010440] p-1">
            <X className="w-3.5 h-3.5" />
          </button>
        </div>
      )}
      {/* Scope & Redaction Banner */}
      <div className="p-3 rounded-lg bg-indigo-50/70 border border-indigo-200 text-xs text-[#010440] flex flex-col sm:flex-row sm:items-center justify-between gap-2">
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
                className="px-2 py-0.5 rounded-lg bg-white border border-slate-200 text-[10px] font-bold text-[#010440]"
              >
                {b.campus_code ? `${b.campus_code}·` : ""}
                {b.code}
              </span>
            ))}
            {report.assigned_buildings.length > 6 && (
              <span className="text-[10px] font-semibold text-slate-700">
                +{report.assigned_buildings.length - 6} more
              </span>
            )}
          </div>
        )}
      </div>

      {/* Individual Floor/Building Manager Selectors + PDF/CSV Exports Toolbar */}
      <div className="p-3 rounded-lg bg-[#F6F8FA] border border-slate-200 flex flex-col lg:flex-row lg:items-center justify-between gap-2.5 text-xs">
        <div className="flex flex-wrap items-center gap-2">
          {!isAnonymousSelf && report.building_incharges_comparison.length > 0 && onSelectBuildingInchargeId && (
            <select
              value={selectedBuildingInchargeId}
              onChange={(e) => onSelectBuildingInchargeId(Number(e.target.value))}
              aria-label="Filter by Building Manager"
              className="px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white text-[#010440] font-semibold text-xs max-w-[230px]"
            >
              <option value={0}>All Building Managers ({report.building_incharges_comparison.length})</option>
              {report.building_incharges_comparison.map((bi) => (
                <option key={bi.incharge.id} value={bi.incharge.id}>
                  BI: {bi.incharge.name}
                </option>
              ))}
            </select>
          )}
          {!isAnonymousSelf && report.floor_incharges_comparison.length > 0 && onSelectFloorUserId && (
            <select
              value={selectedFloorUserId}
              onChange={(e) => onSelectFloorUserId(Number(e.target.value))}
              aria-label="Filter by Floor Manager"
              className="px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white text-[#010440] font-semibold text-xs max-w-[230px]"
            >
              <option value={0}>All Floor Managers ({report.floor_incharges_comparison.length})</option>
              {report.floor_incharges_comparison.map((fi) => (
                <option key={fi.incharge.id} value={fi.incharge.id}>
                  FI: {fi.incharge.name}
                </option>
              ))}
            </select>
          )}
          {selectedBuildingInchargeId > 0 && report.selected_building_incharge && onSelectBuildingInchargeId && (
            <button
              type="button"
              onClick={() => onSelectBuildingInchargeId(0)}
              className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-indigo-50 border border-[#3B4FBF]/35 text-[11px] font-bold text-[#010440] whitespace-nowrap btn-tactile"
            >
              <span>BI: {report.selected_building_incharge.name}</span>
              <X className="w-3 h-3" />
            </button>
          )}
          {selectedFloorUserId > 0 && report.selected_incharge && onSelectFloorUserId && (
            <button
              type="button"
              onClick={() => onSelectFloorUserId(0)}
              className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-amber-50 border border-amber-300 text-[11px] font-bold text-[#010440] whitespace-nowrap btn-tactile"
            >
              <span>FI: {report.selected_incharge.name}</span>
              <X className="w-3 h-3" />
            </button>
          )}
        </div>

        <div className="flex flex-wrap items-center gap-1.5">
          <button
            type="button"
            disabled={exportBusy}
            onClick={() => void runOversightExport(() => downloadFloorBuildingPdf(exportQuery))}
            className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-[#99A637] hover:bg-[#88942e] text-[#010440] border-0 text-xs font-bold whitespace-nowrap shrink-0 btn-tactile disabled:opacity-60"
          >
            <FileText className="w-3.5 h-3.5" />
            Oversight PDF
          </button>

          <select
            value={csvSubType}
            onChange={(e) => setCsvSubType(e.target.value as FloorOversightCsvSubType)}
            aria-label="Oversight CSV Sheet"
            className="px-2 py-1.5 border border-slate-200 rounded-lg bg-white text-[#010440] text-xs font-semibold shrink-0"
          >
            {!isAnonymousSelf && <option value="floor_incharges">CSV: Floor Managers</option>}
            {!isAnonymousSelf && <option value="building_incharges">CSV: Building Managers</option>}
            {!isAnonymousSelf && <option value="building_summary">CSV: Building Summary</option>}
            <option value="daily_rows">CSV: Daily Trend</option>
            {!isAnonymousSelf && <option value="floor_logs">CSV: Submission Ledger</option>}
            <option value="floor_defaults">CSV: Floor Defaults</option>
            <option value="room_delays">CSV: Delayed Room Joins</option>
            <option value="floor_warnings">CSV: Floor Warnings</option>
          </select>

          <button
            type="button"
            disabled={exportBusy}
            onClick={() => void runOversightExport(() => downloadFloorBuildingCsv(csvSubType, exportQuery))}
            className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-[#010440] hover:bg-[#3B4FBF] text-white border-0 text-xs font-semibold whitespace-nowrap shrink-0 btn-tactile disabled:opacity-60"
          >
            <Download className="w-3.5 h-3.5" />
            Export CSV
          </button>

          {canExportExcel && (
            <button
              type="button"
              disabled={exportBusy}
              onClick={() =>
                void runOversightExport(() =>
                  downloadExcelExport(resolvedTo, resolvedFrom, resolvedTo, {
                    campusId: exportQuery.campusId,
                    buildingId: exportQuery.buildingId,
                    buildingInchargeUserId: exportQuery.buildingInchargeUserId,
                  })
                )
              }
              className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-white hover:bg-slate-50 text-[#010440] border border-slate-200 hover:border-[#3B4FBF]/45 text-xs font-semibold whitespace-nowrap shrink-0 btn-tactile disabled:opacity-60"
            >
              <Download className="w-3.5 h-3.5 text-[#3B4FBF]" />
              Workbook .xlsx
            </button>
          )}
        </div>
      </div>

      {/* Building Filter Pills */}
      {!isAnonymousSelf && report.assigned_buildings.length > 1 && onSelectBuildingId && (
        <div className="flex flex-wrap items-center gap-1.5">
          <button
            type="button"
            onClick={() => onSelectBuildingId(0)}
            className={`px-2.5 py-1 rounded-lg border text-[11px] font-semibold whitespace-nowrap shrink-0 btn-tactile ${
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
              className={`px-2.5 py-1 rounded-lg border text-[11px] font-semibold whitespace-nowrap shrink-0 btn-tactile ${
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
      )}

      {/* 6 Accountability KPI Cards */}
      <div className="grid grid-cols-2 md:grid-cols-3 xl:grid-cols-6 gap-2.5 text-xs">
        <div className="card-clean rounded-xl p-3 bg-white">
          <div className="text-[10px] font-bold uppercase text-[#4B71BF]">Assigned Slots</div>
          <div className="text-xl font-bold text-[#010440] mt-1 tabular-nums">
            {report.kpis.total_assigned_slots}
          </div>
          <div className="text-[10px] text-slate-600">
            Elapsed: {report.kpis.elapsed_slots}
          </div>
        </div>

        <div className="card-clean rounded-xl p-3 bg-white">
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

        <div className="card-clean rounded-xl p-3 bg-white">
          <div className="text-[10px] font-bold uppercase text-rose-700">Not Submitted</div>
          <div className="text-xl font-bold text-rose-700 mt-1 tabular-nums">
            {report.kpis.not_submitted_count}
          </div>
          <div className="text-[10px] text-slate-600">Missed · zero log</div>
        </div>

        <div className="card-clean rounded-xl p-3 bg-white">
          <div className="text-[10px] font-bold uppercase text-amber-700">Out-Time Pending</div>
          <div className="text-xl font-bold text-amber-700 mt-1 tabular-nums">
            {report.kpis.missing_exit_count}
          </div>
          <div className="text-[10px] text-slate-600">Class exit not submitted</div>
        </div>

        <div className="card-clean rounded-xl p-3 bg-white">
          <div className="text-[10px] font-bold uppercase text-rose-700">Floor Defaults ({report.floor_submission_window_minutes ?? 30}m Window)</div>
          <div className="text-xl font-bold text-[#010440] mt-1 tabular-nums">
            {report.kpis.floor_defaults_count ?? 0}
          </div>
          <div className="text-[10px] text-slate-600">
            {report.kpis.missed_entry_defaults_count ?? 0} Entry · {report.kpis.missed_exit_defaults_count ?? 0} Exit · {report.kpis.warnings_issued_count ?? 0} Warn
          </div>
        </div>

        <div className="card-clean rounded-xl p-3 bg-white">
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
      <div className="card-clean rounded-xl p-3.5 bg-white grid grid-cols-1 md:grid-cols-2 gap-4 text-xs">
        <div className="space-y-2">
          <div className="font-bold text-[#010440]">
            {isAnonymousSelf
              ? "Submitted Data Error Breakdown"
              : "Submitted Error Categories (Redacted)"}
          </div>
          <div className="grid grid-cols-2 gap-2">
            <div className="p-2.5 rounded-lg bg-[#F6F8FA] border border-slate-200 flex items-center justify-between">
              <span className="font-medium text-slate-700">Wrong Time Logged</span>
              <strong className="text-[#3B4FBF] tabular-nums">{report.kpis.timing_objections_count}</strong>
            </div>
            <div className="p-2.5 rounded-lg bg-[#F6F8FA] border border-slate-200 flex items-center justify-between">
              <span className="font-medium text-slate-700">Wrong Status Logged</span>
              <strong className="text-[#010440] tabular-nums">{report.kpis.status_objections_count}</strong>
            </div>
            <div className="p-2.5 rounded-lg bg-[#F6F8FA] border border-slate-200 flex items-center justify-between">
              <span className="font-medium text-slate-700">Slot / Room Errors</span>
              <strong className="text-[#010440] tabular-nums">{report.kpis.schedule_objections_count}</strong>
            </div>
            <div className="p-2.5 rounded-lg bg-[#F6F8FA] border border-slate-200 flex items-center justify-between">
              <span className="font-medium text-slate-700">Duration Errors</span>
              <strong className="text-[#010440] tabular-nums">{report.kpis.credit_disputes_count}</strong>
            </div>
          </div>
        </div>

        <div className="space-y-2">
          <div className="font-bold text-[#010440]">Submission Accuracy &amp; Review Status</div>
          <div className="grid grid-cols-3 gap-2">
            <div className="p-2.5 rounded-md bg-[#F6F8FA] border border-slate-200 text-center">
              <div className="text-xs font-medium text-slate-700 inline-flex items-center justify-center gap-1.5">
                <span className="w-1.5 h-1.5 rounded-full bg-[#99A637]" /> Accuracy
              </div>
              <div className="text-base font-semibold text-[#010440] tabular-nums mt-0.5">
                {report.kpis.accuracy_rate_pct}%
              </div>
            </div>
            <div className="p-2.5 rounded-md bg-[#F6F8FA] border border-slate-200 text-center">
              <div className="text-xs font-medium text-slate-700 inline-flex items-center justify-center gap-1.5">
                <span className="w-1.5 h-1.5 rounded-full bg-amber-500" /> Under Review
              </div>
              <div className="text-base font-semibold text-[#010440] tabular-nums mt-0.5">
                {report.kpis.pending_objections_count}
              </div>
            </div>
            <div className="p-2.5 rounded-md bg-[#F6F8FA] border border-slate-200 text-center">
              <div className="text-xs font-medium text-slate-700 inline-flex items-center justify-center gap-1.5">
                <span className="w-1.5 h-1.5 rounded-full bg-rose-600" /> Errors
              </div>
              <div className="text-base font-semibold text-[#010440] tabular-nums mt-0.5">
                {report.kpis.approved_corrections_count}
              </div>
            </div>
          </div>
        </div>
      </div>

      {/* Visual Oversight Charts: Submission Split Donut + Daily Trend + Team & Building Bars */}
      {report.visual_series && (
        <div className="space-y-3">
          <div className="grid grid-cols-1 lg:grid-cols-3 gap-3">
            {/* Status Split Multi-Segment SVG Donut */}
            <div className="card-clean rounded-xl p-3.5 bg-white space-y-2.5">
              <div className="text-xs font-bold text-[#010440] flex items-center gap-1.5">
                <PieChart className="w-3.5 h-3.5 text-[#3B4FBF]" />
                Floor Slot Status Breakdown
              </div>
              {(() => {
                const segs = report.visual_series.status_split || [];
                const totalSeg = Math.max(1, segs.reduce((acc, s) => acc + s.count, 0));
                const r = 42;
                const circ = 2 * Math.PI * r;
                const arcs = segs.reduce<
                  Array<{ label: string; color: string; dash: string; offset: number; cum: number }>
                >((acc, s, idx) => {
                  const prev = idx === 0 ? 0 : acc[idx - 1].cum;
                  const len = (s.count / totalSeg) * circ;
                  acc.push({
                    label: s.label,
                    color: SPLIT_COLORS[idx % SPLIT_COLORS.length],
                    dash: `${len} ${Math.max(0, circ - len)}`,
                    offset: -prev,
                    cum: prev + len,
                  });
                  return acc;
                }, []);
                return (
                  <div className="flex items-center gap-4">
                    <svg width="108" height="108" viewBox="0 0 108 108" className="shrink-0">
                      <circle cx="54" cy="54" r={r} fill="none" stroke="#EEF2F6" strokeWidth="14" />
                      {arcs.map((a) => (
                        <circle
                          key={a.label}
                          cx="54"
                          cy="54"
                          r={r}
                          fill="none"
                          stroke={a.color}
                          strokeWidth="14"
                          strokeDasharray={a.dash}
                          strokeDashoffset={a.offset}
                          transform="rotate(-90 54 54)"
                        />
                      ))}
                      <text x="54" y="52" textAnchor="middle" fontSize="13" fontWeight="700" fill="#010440">
                        {report.kpis.compliance_rate_pct}%
                      </text>
                      <text x="54" y="65" textAnchor="middle" fontSize="8.5" fontWeight="500" fill="#64748B">
                        Compliance
                      </text>
                    </svg>
                    <div className="flex-1 min-w-0 space-y-1 text-[11px] tabular-nums">
                      {segs.map((s, idx) => (
                        <div key={s.label} className="flex items-center justify-between gap-2">
                          <span className="inline-flex items-center gap-1.5 truncate text-[#010440] font-medium">
                            <span
                              className="w-2 h-2 rounded-full shrink-0"
                              style={{ backgroundColor: SPLIT_COLORS[idx % SPLIT_COLORS.length] }}
                            />
                            <span className="truncate">{s.label}</span>
                          </span>
                          <span className="font-mono text-slate-700 shrink-0">
                            {s.count} ({s.pct}%)
                          </span>
                        </div>
                      ))}
                    </div>
                  </div>
                );
              })()}
            </div>

            {/* Daily Compliance Trend SVG Line Chart */}
            <div className="card-clean rounded-xl p-3.5 bg-white space-y-2 lg:col-span-2">
              <div className="flex items-center justify-between gap-2 text-xs">
                <span className="font-bold text-[#010440] flex items-center gap-1.5">
                  <TrendingUp className="w-3.5 h-3.5 text-[#3B4FBF]" />
                  Daily Oversight Compliance &amp; Missed Trend ({report.week_label})
                </span>
                <span className="text-[10px] font-semibold text-slate-600">
                  Olive: Completed · Rose: Missed/Pending
                </span>
              </div>
              {(() => {
                const pts = report.visual_series.daily_trend || [];
                if (pts.length === 0) {
                  return <div className="text-xs text-slate-500 py-8 text-center">No daily oversight points.</div>;
                }
                const W = 540;
                const H = 136;
                const pL = 32;
                const pR = 14;
                const pT = 14;
                const pB = 26;
                const cW = W - pL - pR;
                const cH = H - pT - pB;
                const maxSlot = Math.max(1, ...pts.map((p) => Math.max(p.completed, p.missed, p.assigned)));
                const coords = pts.map((p, idx) => {
                  const x = pts.length <= 1 ? pL + cW / 2 : pL + (idx / (pts.length - 1)) * cW;
                  return {
                    x,
                    yComp: pT + cH - (p.completed / maxSlot) * cH,
                    yMiss: pT + cH - (p.missed / maxSlot) * cH,
                    label: p.day_name,
                  };
                });
                const lineComp = coords.map((c) => `${c.x},${c.yComp}`).join(" ");
                const lineMiss = coords.map((c) => `${c.x},${c.yMiss}`).join(" ");
                return (
                  <svg viewBox={`0 0 ${W} ${H}`} className="w-full h-36">
                    <line x1={pL} y1={pT} x2={pL} y2={pT + cH} stroke="#CBD5E1" strokeWidth="1" />
                    <line x1={pL} y1={pT + cH} x2={W - pR} y2={pT + cH} stroke="#CBD5E1" strokeWidth="1" />
                    {coords.length > 1 && (
                      <>
                        <polyline fill="none" stroke="#99A637" strokeWidth="2" points={lineComp} />
                        <polyline fill="none" stroke="#E11D48" strokeWidth="1.8" strokeDasharray="3 2" points={lineMiss} />
                      </>
                    )}
                    {coords.map((c, idx) => (
                      <g key={`${c.label}-${idx}`}>
                        <circle cx={c.x} cy={c.yComp} r="3" fill="#99A637" />
                        <circle cx={c.x} cy={c.yMiss} r="2.5" fill="#E11D48" />
                        <text x={c.x} y={H - 8} textAnchor="middle" fontSize="9" fill="#475569">
                          {c.label}
                        </text>
                      </g>
                    ))}
                  </svg>
                );
              })()}
            </div>
          </div>

          {!isAnonymousSelf &&
            (report.visual_series.building_bars.length > 0 ||
              report.visual_series.floor_manager_bars.length > 0 ||
              report.visual_series.building_manager_bars.length > 0) && (
              <div className="grid grid-cols-1 lg:grid-cols-3 gap-3">
                {report.visual_series.building_bars.length > 0 && (
                  <div className="card-clean rounded-xl p-3.5 bg-white space-y-2.5 text-xs">
                    <div className="font-bold text-[#010440] flex items-center gap-1.5">
                      <Building2 className="w-3.5 h-3.5 text-[#3B4FBF]" />
                      Building Compliance (%)
                    </div>
                    <div className="space-y-2 tabular-nums">
                      {report.visual_series.building_bars.slice(0, 6).map((b) => (
                        <div key={b.building_id} className="space-y-1">
                          <div className="flex justify-between text-[11px]">
                            <span className="font-semibold text-[#010440] truncate">{b.label}</span>
                            <span className="font-mono text-[#3B4FBF] shrink-0">
                              {b.compliance_pct}% ({b.completed}/{b.assigned})
                            </span>
                          </div>
                          <div className="h-2 rounded-full overflow-hidden bg-[#F6F8FA] border border-slate-200">
                            <div
                              className="h-full bg-[#3B4FBF]"
                              style={{ width: `${Math.max(4, b.compliance_pct)}%` }}
                            />
                          </div>
                        </div>
                      ))}
                    </div>
                  </div>
                )}

                {report.visual_series.floor_manager_bars.length > 0 && (
                  <div className="card-clean rounded-xl p-3.5 bg-white space-y-2.5 text-xs">
                    <div className="font-bold text-[#010440] flex items-center gap-1.5">
                      <BarChart3 className="w-3.5 h-3.5 text-[#3B4FBF]" />
                      Floor Manager Accuracy &amp; Compliance
                    </div>
                    <div className="space-y-2 tabular-nums">
                      {report.visual_series.floor_manager_bars.slice(0, 6).map((f) => (
                        <div key={f.id} className="space-y-1">
                          <div className="flex justify-between text-[11px] gap-2">
                            <span className="font-semibold text-[#010440] truncate">{f.name}</span>
                            <span className="font-mono text-emerald-700 shrink-0">
                              {f.compliance_pct}% · {f.accuracy_pct}% Acc
                            </span>
                          </div>
                          <div className="h-2 rounded-full overflow-hidden bg-[#F6F8FA] border border-slate-200">
                            <div
                              className="h-full bg-[#99A637]"
                              style={{ width: `${Math.max(4, f.compliance_pct)}%` }}
                            />
                          </div>
                        </div>
                      ))}
                    </div>
                  </div>
                )}

                {report.visual_series.building_manager_bars.length > 0 && (
                  <div className="card-clean rounded-xl p-3.5 bg-white space-y-2.5 text-xs">
                    <div className="font-bold text-[#010440] flex items-center gap-1.5">
                      <Layers className="w-3.5 h-3.5 text-[#3B4FBF]" />
                      Building Manager Comparison
                    </div>
                    <div className="space-y-2 tabular-nums">
                      {report.visual_series.building_manager_bars.slice(0, 6).map((bm) => (
                        <div key={bm.id} className="space-y-1">
                          <div className="flex justify-between text-[11px] gap-2">
                            <span className="font-semibold text-[#010440] truncate">
                              {bm.name} ({bm.buildings})
                            </span>
                            <span className="font-mono text-[#010440] shrink-0">
                              {bm.compliance_pct}% · {bm.warnings_issued}W
                            </span>
                          </div>
                          <div className="h-2 rounded-full overflow-hidden bg-[#F6F8FA] border border-slate-200">
                            <div
                              className="h-full bg-[#010440]"
                              style={{ width: `${Math.max(4, bm.compliance_pct)}%` }}
                            />
                          </div>
                        </div>
                      ))}
                    </div>
                  </div>
                )}
              </div>
            )}
        </div>
      )}

      {/* Building Incharges Comparison (Admin Head sees all Building Incharges; BI sees self scope) */}
      {report.building_incharges_comparison.length > 0 && (
        <div className="card-clean rounded-xl overflow-hidden bg-white">
          <div className="px-4 py-2.5 border-b border-slate-200 bg-[#F6F8FA] text-xs font-bold text-[#010440] flex items-center gap-1.5">
            <Building2 className="w-3.5 h-3.5 text-[#3B4FBF]" />
            <span>Building Incharge Supervision Summary</span>
          </div>
          <div className="overflow-x-auto ocs-scroll">
            <table className="w-full min-w-[640px] lg:min-w-0 text-xs text-left tabular-nums">
              <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                <tr>
                  <th scope="col" className="px-2.5 py-2">Building Incharge</th>
                  <th scope="col" className="px-2.5 py-2">Assigned Buildings</th>
                  <th scope="col" className="px-2 py-2 text-center">Floor Team</th>
                  <th scope="col" className="px-2 py-2 text-center">Assigned Slots</th>
                  <th scope="col" className="px-2 py-2 text-center">Completed</th>
                  <th scope="col" className="px-2 py-2 text-center">Not Submitted</th>
                  <th scope="col" className="px-2 py-2 text-center">Out-Time Pending</th>
                  <th scope="col" className="px-2 py-2 text-center">Defaults / Warn</th>
                  <th scope="col" className="px-2 py-2 text-center">Resolutions (Time)</th>
                  <th scope="col" className="px-2.5 py-2 text-right">Compliance</th>
                  {(canWarnBuildingIncharges || canIssueNotices) && (
                    <th scope="col" className="px-2.5 py-2 text-right">Action</th>
                  )}
                </tr>
              </thead>
              <tbody className="divide-y divide-[#CCD3D9]/60">
                {report.building_incharges_comparison.map((row) => {
                  const biSelected = selectedBuildingInchargeId === row.incharge.id;
                  return (
                  <tr
                    key={row.incharge.id}
                    onClick={() =>
                      onSelectBuildingInchargeId &&
                      onSelectBuildingInchargeId(biSelected ? 0 : row.incharge.id)
                    }
                    className={`${onSelectBuildingInchargeId ? "cursor-pointer" : ""} ${
                      biSelected ? "bg-indigo-50/70" : "hover:bg-[#F6F8FA]"
                    }`}
                  >
                    <td className="px-3 py-2">
                      <div className="max-w-[200px]">
                        <div className="font-bold text-[#010440] truncate">{row.incharge.name}</div>
                        <div className="text-[10px] text-slate-600 truncate">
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
                        <div className="text-[10px] text-slate-600 truncate">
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
                    <td className="px-3 py-2 text-center font-semibold whitespace-nowrap">
                      <span className={(row.kpis.floor_defaults_count ?? 0) > 0 ? "text-rose-700 font-bold" : "text-slate-700"}>
                        {row.kpis.floor_defaults_count ?? 0}D
                      </span>{" "}
                      <span className="text-[#3B4FBF]">· {row.kpis.warnings_issued_count ?? 0}W</span>
                      {(row.uncovered_floor_faults_count ?? 0) > 0 && (
                        <span className="block mt-0.5 px-1.5 py-0.5 rounded-md bg-rose-50 border border-rose-200 text-[10px] font-bold text-rose-700">
                          {row.uncovered_floor_faults_count} Uncovered Fault
                        </span>
                      )}
                    </td>
                    <td className="px-3 py-2 text-center">
                      <span className="font-bold text-[#010440]">{row.kpis.resolutions_raised_count}</span>{" "}
                      <span className="text-[#3B4FBF]">({row.kpis.timing_objections_count}T)</span>
                    </td>
                    <td className="px-3 py-2 text-right font-bold text-[#010440]">
                      {row.kpis.compliance_rate_pct}%
                    </td>
                    {(canWarnBuildingIncharges || canIssueNotices) && (
                      <td
                        className="px-3 py-2 text-right whitespace-nowrap"
                        onClick={(e) => e.stopPropagation()}
                      >
                        <div className="inline-flex items-center gap-1">
                          {canWarnBuildingIncharges && (
                            <button
                              type="button"
                              onClick={() =>
                                openWarningDrawer({
                                  floorUserId: row.incharge.id,
                                  floorUserName: row.incharge.name,
                                  buildingId: row.assigned_buildings[0]?.id ?? null,
                                  category:
                                    (row.uncovered_floor_faults_count ?? 0) > 0
                                      ? "INCOMPLETE_SLOT"
                                      : "MANUAL",
                                  defaultReason:
                                    (row.uncovered_floor_faults_count ?? 0) > 0
                                      ? `${row.uncovered_floor_faults_count} uncovered floor leave fault(s) recorded during ${report.week_label}.`
                                      : "",
                                })
                              }
                              className="inline-flex items-center gap-1 px-2 py-1 rounded-lg bg-rose-50 hover:bg-rose-100 border border-rose-200 text-[10px] font-semibold text-rose-700 btn-tactile"
                            >
                              <ShieldAlert className="w-3 h-3" />
                              Warn
                            </button>
                          )}
                          {canIssueNotices && (
                            <Link
                              href={`/notices?compose=1&role=BUILDING_INCHARGE&recipient_user_id=${row.incharge.id}`}
                              className="inline-flex items-center gap-1 px-2 py-1 rounded-lg bg-[#EEF2FF] hover:bg-[#3B4FBF] hover:text-white border border-[#3B4FBF]/30 text-[10px] font-semibold text-[#010440] btn-tactile"
                            >
                              <FileText className="w-3 h-3" />
                              Notice
                            </Link>
                          )}
                        </div>
                      </td>
                    )}
                  </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {/* Building-Wise Summary Table */}
      {report.building_summary.length > 0 && (
        <div className="card-clean rounded-xl overflow-hidden bg-white">
          <div className="px-4 py-2.5 border-b border-slate-200 bg-[#F6F8FA] text-xs font-bold text-[#010440] flex items-center gap-1.5">
            <Layers className="w-3.5 h-3.5 text-[#3B4FBF]" />
            <span>Building-Wise Floor Accountability</span>
          </div>
          <div className="overflow-x-auto ocs-scroll">
            <table className="w-full min-w-[600px] lg:min-w-0 text-xs text-left tabular-nums">
              <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                <tr>
                  <th scope="col" className="px-2.5 py-2">Building / Block</th>
                  <th scope="col" className="px-2 py-2 text-center">Floor Incharges</th>
                  <th scope="col" className="px-2 py-2 text-center">Assigned Slots</th>
                  <th scope="col" className="px-2 py-2 text-center">Completed</th>
                  <th scope="col" className="px-2 py-2 text-center">Not Submitted</th>
                  <th scope="col" className="px-2 py-2 text-center">Out-Time Pending</th>
                  <th scope="col" className="px-2 py-2 text-center">Resolutions</th>
                  <th scope="col" className="px-2.5 py-2 text-right">Compliance</th>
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
                          <div className="text-[10px] text-slate-600 truncate">{b.building_name}</div>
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
        <div className="card-clean rounded-xl overflow-hidden bg-white">
          <div className="px-4 py-2.5 border-b border-slate-200 bg-[#F6F8FA] text-xs font-bold text-[#010440]">
            Floor Incharges Summary (Click row to inspect individual Floor Incharge logs)
          </div>
          <div className="overflow-x-auto ocs-scroll">
            <table className="w-full min-w-[620px] lg:min-w-0 text-xs text-left tabular-nums">
              <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                <tr>
                  <th scope="col" className="px-3 py-2">Floor Incharge</th>
                  <th scope="col" className="px-3 py-2 text-center">Assigned</th>
                  <th scope="col" className="px-3 py-2 text-center">Completed</th>
                  <th scope="col" className="px-3 py-2 text-center">Not Submitted</th>
                  <th scope="col" className="px-3 py-2 text-center">Out-Time Pending</th>
                  <th scope="col" className="px-3 py-2 text-center">Floor Defaults</th>
                  <th scope="col" className="px-3 py-2 text-center">Resolutions (Time)</th>
                  <th scope="col" className="px-3 py-2 text-right">Compliance</th>
                  {canIssueWarnings && <th scope="col" className="px-3 py-2 text-right">Action</th>}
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
                          <div className="font-bold text-[#010440] truncate flex flex-wrap items-center gap-1">
                            <span className="truncate">{row.incharge.name}</span>
                            {(row.kpis.approved_leave_days ?? 0) > 0 && (
                              <span className="px-1 py-0.5 rounded bg-amber-100 text-amber-900 text-[10px] font-bold">
                                {row.kpis.approved_leave_days}L
                              </span>
                            )}
                            {(row.kpis.coverage_days_count ?? 0) > 0 && (
                              <span className="px-1 py-0.5 rounded bg-[#99A637]/25 text-[#010440] text-[10px] font-bold">
                                +{row.kpis.coverage_days_count}C
                              </span>
                            )}
                          </div>
                          <div className="text-[10px] text-slate-600 truncate">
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
                        <span className={(row.kpis.floor_defaults_count ?? 0) > 0 ? "text-rose-700 font-bold" : "text-slate-700"}>
                          {row.kpis.floor_defaults_count ?? 0}
                        </span>
                        {(row.kpis.warnings_issued_count ?? 0) > 0 && (
                          <span className="ml-1 text-[10px] text-rose-700 font-mono">
                            ({row.kpis.warnings_issued_count}W)
                          </span>
                        )}
                      </td>
                      <td className="px-3 py-2 text-center">
                        <span className="font-bold text-[#010440]">{row.kpis.resolutions_raised_count}</span>{" "}
                        <span className="text-[#3B4FBF]">({row.kpis.timing_objections_count}T)</span>
                      </td>
                      <td className="px-3 py-2 text-right font-bold text-[#010440]">
                        {row.kpis.compliance_rate_pct}%
                      </td>
                      {canIssueWarnings && (
                        <td
                          className="px-3 py-2 text-right whitespace-nowrap"
                          onClick={(e) => e.stopPropagation()}
                        >
                          <div className="inline-flex items-center gap-1">
                            <button
                              type="button"
                              onClick={() =>
                                openWarningDrawer({
                                  floorUserId: row.incharge.id,
                                  floorUserName: row.incharge.name,
                                  buildingId:
                                    selectedBuildingId > 0
                                      ? selectedBuildingId
                                      : report.assigned_buildings[0]?.id ?? null,
                                  category:
                                    (row.kpis.floor_defaults_count ?? 0) > 0
                                      ? "MISSED_ENTRY"
                                      : "MANUAL",
                                  defaultReason:
                                    (row.kpis.floor_defaults_count ?? 0) > 0
                                      ? `${row.kpis.floor_defaults_count} missed ${report.floor_submission_window_minutes ?? 30}-min submission window defaults during ${report.week_label}.`
                                      : "",
                                })
                              }
                              className="inline-flex items-center gap-1 px-2 py-1 rounded-lg bg-rose-50 hover:bg-rose-100 border border-rose-200 text-[10px] font-semibold text-rose-700 whitespace-nowrap btn-tactile"
                            >
                              <ShieldAlert className="w-3 h-3" />
                              Warn
                            </button>
                            {canIssueNotices && (
                              <Link
                                href={`/notices?compose=1&role=FLOOR_INCHARGE&recipient_user_id=${row.incharge.id}`}
                                className="inline-flex items-center gap-1 px-2 py-1 rounded-lg bg-[#EEF2FF] hover:bg-[#3B4FBF] hover:text-white border border-[#3B4FBF]/30 text-[10px] font-semibold text-[#010440] whitespace-nowrap btn-tactile"
                              >
                                <FileText className="w-3 h-3" />
                                Notice
                              </Link>
                            )}
                          </div>
                        </td>
                      )}
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {/* Day-Wise Breakdown Table */}
      <div className="card-clean rounded-xl overflow-hidden bg-white">
        <div className="px-4 py-2.5 border-b border-slate-200 bg-[#F6F8FA] text-xs font-bold text-[#010440]">
          {isAnonymousSelf
            ? `Day-Wise Floor Submission & Error Summary (${report.week_label})`
            : `Day-Wise Floor Log & Error Counts (${report.week_label})`}
        </div>
        <div className="overflow-x-auto ocs-scroll">
          <table className="w-full min-w-[560px] md:min-w-0 text-xs text-left tabular-nums">
            <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
              <tr>
                <th scope="col" className="px-3 py-2">Day &amp; Date</th>
                <th scope="col" className="px-3 py-2 text-center">Assigned</th>
                <th scope="col" className="px-3 py-2 text-center">Submitted</th>
                <th scope="col" className="px-3 py-2 text-center">Not Submitted</th>
                <th scope="col" className="px-3 py-2 text-center">Out-Time Pending</th>
                <th scope="col" className="px-3 py-2 text-center">Submitted Late</th>
                <th scope="col" className="px-3 py-2 text-center">Resolutions</th>
                <th scope="col" className="px-3 py-2 text-center">Wrong Time</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-[#CCD3D9]/60">
              {report.daily_rows.map((d) => (
                <tr key={d.date} className={d.on_leave ? "bg-amber-50/40 hover:bg-amber-50/70" : "hover:bg-[#F6F8FA]"}>
                  <td className="px-3 py-2 font-semibold text-[#010440] whitespace-nowrap">
                    <div>
                      {d.day_name} · <span className="font-mono">{d.date}</span>
                      {d.on_leave && (
                        <span className="ml-1.5 px-1.5 py-0.5 rounded bg-amber-100 border border-amber-300 text-amber-900 text-[10px] font-bold">
                          ON LEAVE ({d.leave_type || "LEAVE"})
                        </span>
                      )}
                    </div>
                    {(d.covered_by_name || d.covering_for_names) && (
                      <div className="text-[10px] font-normal text-slate-700">
                        {d.covered_by_name ? `Covered by ${d.covered_by_name}` : ""}
                        {d.covered_by_name && d.covering_for_names ? " · " : ""}
                        {d.covering_for_names ? `Covering ${d.covering_for_names}` : ""}
                      </div>
                    )}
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
        <div className="card-clean rounded-xl overflow-hidden bg-white">
          <div className="px-4 py-2.5 border-b border-slate-200 bg-[#F6F8FA] text-xs font-bold text-[#010440]">
            Floor Submissions &amp; Out-Time Ledger (Latest {report.floor_logs_ledger.length} entries)
          </div>
          <div className="overflow-x-auto ocs-scroll">
            <table className="w-full min-w-[600px] lg:min-w-0 text-xs text-left tabular-nums">
              <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                <tr>
                  <th scope="col" className="px-2.5 py-2 whitespace-nowrap">Date &amp; Slot</th>
                  <th scope="col" className="px-2.5 py-2">Building · Room · Floor</th>
                  <th scope="col" className="px-2.5 py-2">Batch / Activity</th>
                  <th scope="col" className="px-2.5 py-2">Floor Incharge</th>
                  <th scope="col" className="px-2.5 py-2">Entry / Exit Log</th>
                  <th scope="col" className="px-2.5 py-2 text-right">Errors (Time)</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-[#CCD3D9]/60">
                {report.floor_logs_ledger.map((item) => (
                  <tr key={item.task_id} className="hover:bg-[#F6F8FA]">
                    <td className="px-3 py-2 whitespace-nowrap">
                      <div className="font-mono font-semibold text-[#010440]">{item.date}</div>
                      <div className="text-[10px] font-mono text-slate-600">{item.time}</div>
                    </td>
                    <td className="px-3 py-2">
                      <div className="max-w-[190px]">
                        <div className="font-bold text-[#010440] truncate">
                          {item.building_code ? `${item.building_code} · ` : ""}
                          {item.room_no}
                        </div>
                        <div className="text-[10px] text-slate-600 truncate">{item.floor_label}</div>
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
                        <div className="text-[10px] truncate text-slate-600">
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
                        <span className="px-2 py-0.5 rounded-lg bg-indigo-50 border border-indigo-200 text-[10px] font-bold text-[#3B4FBF]">
                          {item.objections_count} ({item.timing_objections_count}T)
                        </span>
                      ) : (
                        <span className="text-slate-500">0</span>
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
        <div className="card-clean rounded-xl overflow-hidden bg-white">
          <div className="px-4 py-2.5 border-b border-slate-200 bg-[#F6F8FA] text-xs font-bold text-[#010440]">
            Delayed Room Joins — Teacher Arrived On Time ({report.room_delay_events?.length})
          </div>
          <div className="overflow-x-auto ocs-scroll">
            <table className="w-full min-w-[600px] md:min-w-0 text-xs text-left tabular-nums">
              <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                <tr>
                  <th scope="col" className="px-2.5 py-2 whitespace-nowrap">Date &amp; Slot</th>
                  <th scope="col" className="px-2.5 py-2">Building · Room · Floor</th>
                  <th scope="col" className="px-2.5 py-2">Teacher Arrival</th>
                  <th scope="col" className="px-2.5 py-2">Room Joined (+Delay)</th>
                  <th scope="col" className="px-2.5 py-2">Floor Delay Reason</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-[#CCD3D9]/60">
                {(report.room_delay_events || []).map((ev) => (
                  <tr key={ev.task_id} className="hover:bg-[#F6F8FA]">
                    <td className="px-3 py-2 whitespace-nowrap">
                      <div className="font-mono font-semibold text-[#010440]">{ev.date}</div>
                      <div className="text-[10px] font-mono text-slate-600">{ev.scheduled_slot}</div>
                    </td>
                    <td className="px-3 py-2">
                      <div className="max-w-[180px]">
                        <div className="font-bold text-[#010440] truncate">
                          {ev.building_code ? `${ev.building_code} · ` : ""}
                          {ev.room_no}
                        </div>
                        <div className="text-[10px] text-slate-600 truncate">{ev.floor_label}</div>
                      </div>
                    </td>
                    <td className="px-3 py-2 whitespace-nowrap">
                      <span className="px-2 py-0.5 rounded-lg bg-[#99A637]/15 border border-[#99A637]/50 text-[10px] font-bold text-[#010440]">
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

      {/* Permanent Floor Defaults Log (Retained even after Building Incharge restores Teacher attendance) */}
      {(report.floor_default_events?.length ?? 0) > 0 && (
        <div className="card-clean rounded-xl overflow-hidden bg-white">
          <div className="px-4 py-2.5 border-b border-slate-200 bg-rose-50/60 text-xs font-bold text-rose-900 flex items-center justify-between gap-2">
            <span className="inline-flex items-center gap-1.5">
              <AlertTriangle className="w-3.5 h-3.5 text-rose-700" />
              Floor Manager Missed Windows &amp; Permanent Defaults ({report.floor_default_events?.length})
            </span>
            <span className="text-[10px] font-medium text-rose-700">
              Teacher data auto-applied (no approval needed) · Floor Default permanently counted
            </span>
          </div>
          <div className="overflow-x-auto ocs-scroll">
            <table className="w-full min-w-[600px] lg:min-w-0 text-xs text-left tabular-nums">
              <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                <tr>
                  <th scope="col" className="px-2.5 py-2 whitespace-nowrap">Date &amp; Slot</th>
                  <th scope="col" className="px-2.5 py-2">Building · Room · Floor</th>
                  <th scope="col" className="px-2.5 py-2">Default Type</th>
                  <th scope="col" className="px-2.5 py-2">Floor Miss Reason</th>
                  <th scope="col" className="px-2.5 py-2">Floor / Fixed By</th>
                  {canIssueWarnings && <th scope="col" className="px-2.5 py-2 text-right whitespace-nowrap">Action</th>}
                </tr>
              </thead>
              <tbody className="divide-y divide-[#CCD3D9]/60">
                {(report.floor_default_events || []).map((ev) => (
                  <tr key={ev.task_id} className="hover:bg-[#F6F8FA]">
                    <td className="px-3 py-2 whitespace-nowrap">
                      <div className="font-mono font-semibold text-[#010440]">{ev.date}</div>
                      <div className="text-[10px] font-mono text-slate-600">{ev.scheduled_slot}</div>
                    </td>
                    <td className="px-3 py-2">
                      <div className="max-w-[180px]">
                        <div className="font-bold text-[#010440] truncate">
                          {ev.building_code ? `${ev.building_code} · ` : ""}
                          {ev.room_no}
                        </div>
                        <div className="text-[10px] text-slate-600 truncate">{ev.floor_label}</div>
                      </div>
                    </td>
                    <td className="px-3 py-2 whitespace-nowrap">
                      <span className="px-2 py-0.5 rounded-lg bg-rose-50 border border-rose-200 text-[10px] font-bold text-rose-800">
                        {ev.floor_default_type === "MISSED_ENTRY" ? "MISSED ENTRY" : "MISSED EXIT"}
                      </span>
                    </td>
                    <td className="px-3 py-2">
                      <div className="cell-2line max-w-[260px] text-[#010440]">
                        {ev.floor_miss_reason || "Floor window expired"}
                      </div>
                    </td>
                    <td className="px-3 py-2 whitespace-nowrap">
                      <div className="font-semibold text-[#3B4FBF] truncate max-w-[160px]">
                        {ev.logged_by_name}
                      </div>
                      {ev.corrected_by_name && (
                        <div className="text-[10px] text-slate-600 truncate max-w-[160px]">
                          Fixed: {ev.corrected_by_name}
                        </div>
                      )}
                    </td>
                    {canIssueWarnings && (
                      <td className="px-3 py-2 text-right whitespace-nowrap">
                        {ev.logged_by_user_id ? (
                          <div className="inline-flex items-center gap-1">
                            <button
                              type="button"
                              onClick={() =>
                                openWarningDrawer({
                                  floorUserId: ev.logged_by_user_id as number,
                                  floorUserName: ev.logged_by_name,
                                  buildingId:
                                    ev.building_id ??
                                    (selectedBuildingId > 0
                                      ? selectedBuildingId
                                      : report.assigned_buildings[0]?.id ?? null),
                                  dprTaskId: ev.task_id,
                                  category: ev.floor_default_type === "MISSED_EXIT" ? "MISSED_EXIT" : "MISSED_ENTRY",
                                  defaultReason: `${ev.date} ${ev.scheduled_slot} (${ev.room_no}): ${ev.floor_miss_reason || ev.floor_default_type}`,
                                })
                              }
                              className="inline-flex items-center gap-1 px-2 py-1 rounded-lg bg-rose-50 hover:bg-rose-100 border border-rose-200 text-[10px] font-semibold text-rose-700 btn-tactile"
                            >
                              <ShieldAlert className="w-3 h-3" />
                              Warn
                            </button>
                            {canIssueNotices && (
                              <Link
                                href={`/notices?compose=1&role=FLOOR_INCHARGE&recipient_user_id=${ev.logged_by_user_id}`}
                                className="inline-flex items-center gap-1 px-2 py-1 rounded-lg bg-[#EEF2FF] hover:bg-[#3B4FBF] hover:text-white border border-[#3B4FBF]/30 text-[10px] font-semibold text-[#010440] btn-tactile"
                              >
                                <FileText className="w-3 h-3" />
                                Notice
                              </Link>
                            )}
                          </div>
                        ) : (
                          <span className="text-[10px] text-slate-500">—</span>
                        )}
                      </td>
                    )}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {/* Issued Floor Incharge Warnings Table */}
      {(report.floor_warnings?.length ?? 0) > 0 && (
        <div className="card-clean rounded-xl overflow-hidden bg-white">
          <div className="px-4 py-2.5 border-b border-slate-200 bg-[#F6F8FA] text-xs font-bold text-[#010440] flex items-center gap-1.5">
            <ShieldAlert className="w-3.5 h-3.5 text-rose-700" />
            Floor Warnings Log ({report.floor_warnings?.length})
          </div>
          <div className="overflow-x-auto ocs-scroll">
            <table className="w-full min-w-[580px] md:min-w-0 text-xs text-left tabular-nums">
              <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                <tr>
                  <th scope="col" className="px-2.5 py-2 whitespace-nowrap">Date &amp; Category</th>
                  <th scope="col" className="px-2.5 py-2">Recipient / Issuer</th>
                  <th scope="col" className="px-2.5 py-2">Warning Reason</th>
                  <th scope="col" className="px-2.5 py-2 text-right whitespace-nowrap">Status</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-[#CCD3D9]/60">
                {(report.floor_warnings || []).map((w) => (
                  <tr key={w.id} className="hover:bg-[#F6F8FA]">
                    <td className="px-3 py-2 whitespace-nowrap">
                      <div className="font-mono font-semibold text-[#010440]">{w.warning_date}</div>
                      <div className="text-[10px] font-semibold text-rose-700">
                        {w.category === "UNCOVERED_FLOOR"
                          ? "UNCOVERED_FLOOR (BI Fault)"
                          : w.category}
                      </div>
                    </td>
                    <td className="px-3 py-2 whitespace-nowrap">
                      <div className="font-semibold text-[#010440]">
                        {isAnonymousSelf ? "Assigned to You" : w.floor_user_name || "Floor Incharge"}
                      </div>
                      <div className="text-[10px] text-slate-600">
                        By {w.issued_by_name || "Building Incharge"} {w.building_code ? `· ${w.building_code}` : ""}
                      </div>
                    </td>
                    <td className="px-3 py-2">
                      <div className="cell-2line max-w-[320px] text-[#010440]">{w.reason}</div>
                    </td>
                    <td className="px-3 py-2 text-right whitespace-nowrap">
                      {w.status === "ACKNOWLEDGED" ? (
                        <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-lg bg-[#99A637]/15 border border-[#99A637]/50 text-[10px] font-bold text-[#010440]">
                          <CheckCircle2 className="w-3 h-3" />
                          Acknowledged
                        </span>
                      ) : isAnonymousSelf ? (
                        <button
                          type="button"
                          disabled={ackBusyId === w.id}
                          onClick={() => void acknowledgeFloorWarning(w.id)}
                          className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-[#3B4FBF] hover:bg-[#010440] text-white border-0 text-[10px] font-semibold btn-tactile disabled:opacity-60"
                        >
                          {ackBusyId === w.id ? "..." : "Acknowledge"}
                        </button>
                      ) : (
                        <span className="px-2 py-0.5 rounded-lg bg-rose-50 border border-rose-200 text-[10px] font-bold text-rose-700">
                          OPEN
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

      <SideDrawer
        open={Boolean(warnTarget)}
        onClose={() => setWarnTarget(null)}
        title={warnTarget ? `Issue Warning — ${warnTarget.floorUserName}` : "Issue Floor Warning"}
        subtitle="Delivered directly to Floor Incharge panel & accountability history"
      >
        {warnTarget && (
          <form onSubmit={submitFloorWarning} className="space-y-4">
            <label className="block space-y-1 text-xs">
              <span className="font-semibold text-[#010440] block">Warning Category</span>
              <select
                value={warnCategory}
                onChange={(e) => setWarnCategory(e.target.value as WarnDraftTarget["category"])}
                className="w-full px-2.5 py-2 border border-slate-200 rounded-lg bg-white font-semibold text-[#010440]"
              >
                <option value="MISSED_ENTRY">MISSED_ENTRY (Missed 30m Class Start)</option>
                <option value="MISSED_EXIT">MISSED_EXIT (Missed 30m Class Exit)</option>
                <option value="INCOMPLETE_SLOT">INCOMPLETE_SLOT</option>
                <option value="MANUAL">MANUAL (Direct Supervision Note)</option>
              </select>
            </label>

            <label className="block space-y-1 text-xs">
              <span className="font-semibold text-[#010440] block">Warning Reason (Min 5 chars) *</span>
              <textarea
                rows={3}
                required
                minLength={5}
                maxLength={500}
                value={warnReason}
                onChange={(e) => setWarnReason(e.target.value)}
                placeholder="Explain the missed submission window or supervision issue..."
                className="w-full px-2.5 py-2 border border-slate-200 rounded-lg bg-white text-[#010440]"
              />
            </label>

            {warnError && (
              <div role="alert" className="p-2 rounded-lg bg-rose-50 border border-rose-200 text-xs text-rose-700 font-medium">
                {warnError}
              </div>
            )}

            <div className="flex justify-end gap-2">
              <button
                type="button"
                onClick={() => setWarnTarget(null)}
                className="px-3.5 py-1.5 rounded-lg border border-slate-200 bg-white text-xs font-semibold text-[#010440] btn-tactile"
              >
                Cancel
              </button>
              <button
                type="submit"
                disabled={warnBusy}
                className="inline-flex items-center gap-1.5 px-4 py-1.5 rounded-lg border-0 bg-rose-600 hover:bg-rose-700 text-white text-xs font-semibold btn-tactile disabled:opacity-60"
              >
                <ShieldAlert className="w-3.5 h-3.5" />
                {warnBusy ? "Sending..." : "Send Floor Warning"}
              </button>
            </div>
          </form>
        )}
      </SideDrawer>
    </div>
  );
}
