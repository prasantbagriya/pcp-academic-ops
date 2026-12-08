"use client";

import { useCallback, useEffect, useMemo, useState } from "react";
import {
  BarChart3,
  Building2,
  CalendarRange,
  CheckCircle2,
  Download,
  FileSpreadsheet,
  FileText,
  Filter,
  PieChart,
  Search,
  UserCheck,
  Users,
} from "lucide-react";
import { ResponsiveTabs } from "@/components/ResponsiveTabs";
import {
  apiRequest,
  downloadExcelExport,
  downloadMasterReportPdf,
  downloadReportCsv,
  downloadTeacherReportPdf,
} from "@/lib/api";
import type { AuthUser, ReportsOverviewData } from "@/lib/types";

type TableTabId = "all_faculty" | "daily" | "weekly" | "eod" | "governance";

function DonutMetric({
  pct,
  label,
  sub,
  color = "#3B4FBF",
}: {
  pct: number;
  label: string;
  sub: string;
  color?: string;
}) {
  const clamped = Math.max(0, Math.min(100, pct));
  const r = 30;
  const circ = 2 * Math.PI * r;
  const dash = (clamped / 100) * circ;

  return (
    <div className="p-3 rounded-md bg-[#F6F8FA] border-2 border-[#CCD3D9] flex items-center gap-3">
      <svg width="74" height="74" viewBox="0 0 74 74" className="shrink-0">
        <circle cx="37" cy="37" r={r} fill="none" stroke="#CCD3D9" strokeWidth="8" />
        <circle
          cx="37"
          cy="37"
          r={r}
          fill="none"
          stroke={color}
          strokeWidth="8"
          strokeDasharray={`${dash} ${circ}`}
          strokeLinecap="butt"
          transform="rotate(-90 37 37)"
        />
        <text
          x="37"
          y="41"
          textAnchor="middle"
          fontSize="13"
          fontWeight="700"
          fill="#010440"
        >
          {Math.round(clamped)}%
        </text>
      </svg>
      <div className="min-w-0">
        <div className="text-[11px] font-bold uppercase text-[#4B71BF]">{label}</div>
        <div className="text-xs font-semibold text-[#010440] mt-0.5 break-words">{sub}</div>
      </div>
    </div>
  );
}

export function ReportsWorkspace({
  user,
  forcedFacultyId,
  compactMode = false,
}: {
  user: AuthUser;
  forcedFacultyId?: number;
  compactMode?: boolean;
}) {
  const isTeacher = user.role === "TEACHER";
  const canSwitchScope = !isTeacher && !forcedFacultyId;

  const [scope, setScope] = useState<"ALL" | "INDIVIDUAL">(
    isTeacher || forcedFacultyId ? "INDIVIDUAL" : "ALL"
  );
  const [selectedFacultyId, setSelectedFacultyId] = useState<string>(
    forcedFacultyId ? String(forcedFacultyId) : ""
  );
  const [campusId, setCampusId] = useState<string>("");
  const [dateFrom, setDateFrom] = useState<string>("");
  const [dateTo, setDateTo] = useState<string>("");

  const [data, setData] = useState<ReportsOverviewData | null>(null);
  const [loading, setLoading] = useState<boolean>(true);
  const [error, setError] = useState<string | null>(null);

  const [sectionView, setSectionView] = useState<"both" | "visual" | "tables">("both");
  const [tableTab, setTableTab] = useState<TableTabId>(
    isTeacher || forcedFacultyId ? "daily" : "all_faculty"
  );
  const [tableSearch, setTableSearch] = useState<string>("");
  const [facultyComplianceFilter, setFacultyComplianceFilter] = useState<
    "ALL" | "COMPLIANT" | "LOW_DUTY" | "CLASH" | "EXEMPT"
  >("ALL");

  const effectiveFacultyId = forcedFacultyId
    ? String(forcedFacultyId)
    : scope === "INDIVIDUAL"
    ? selectedFacultyId
    : "";

  const loadReport = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const qs = new URLSearchParams();
      if (isTeacher || forcedFacultyId || (scope === "INDIVIDUAL" && effectiveFacultyId)) {
        qs.set("scope", "INDIVIDUAL");
      } else {
        qs.set("scope", "ALL");
      }
      if (effectiveFacultyId) qs.set("faculty_id", effectiveFacultyId);
      if (campusId) qs.set("campus_id", campusId);
      if (dateFrom) qs.set("date_from", dateFrom);
      if (dateTo) qs.set("date_to", dateTo);

      const res = await apiRequest<{ success: boolean; data: ReportsOverviewData }>(
        `/reports/overview?${qs.toString()}`
      );
      setData(res.data);

      if (!dateFrom && res.data.date_from) setDateFrom(res.data.date_from);
      if (!dateTo && res.data.date_to) setDateTo(res.data.date_to);
      if (!selectedFacultyId && res.data.faculty_options?.[0]) {
        const rsz = res.data.faculty_options.find((f) => f.faculty_code === "RSZ");
        setSelectedFacultyId(String(rsz?.id || res.data.faculty_options[0].id));
      }
    } catch (err) {
      setError(err instanceof Error ? err.message : "Failed to load report analytics.");
    } finally {
      setLoading(false);
    }
  }, [isTeacher, forcedFacultyId, scope, effectiveFacultyId, campusId, dateFrom, dateTo, selectedFacultyId]);

  useEffect(() => {
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) void loadReport();
    });
    return () => {
      cancelled = true;
    };
  }, [loadReport]);

  const queryTerm = tableSearch.trim().toLowerCase();

  const filteredFacultyRows = useMemo(() => {
    if (!data) return [];
    return data.tables.all_faculty_summary.filter((r) => {
      if (facultyComplianceFilter !== "ALL" && r.compliance_status !== facultyComplianceFilter) {
        return false;
      }
      if (!queryTerm) return true;
      return `${r.faculty_code} ${r.emp_code || ""} ${r.name} ${r.department} ${r.home_campus_code}`
        .toLowerCase()
        .includes(queryTerm);
    });
  }, [data, facultyComplianceFilter, queryTerm]);

  const filteredDailyRows = useMemo(() => {
    if (!data) return [];
    if (!queryTerm) return data.tables.daily_attendance;
    return data.tables.daily_attendance.filter((r) =>
      `${r.date} ${r.faculty_code || ""} ${r.faculty_name || ""} ${r.campus_code || ""} ${r.room_no} ${r.batch_display} ${r.task_type} ${r.log_status}`
        .toLowerCase()
        .includes(queryTerm)
    );
  }, [data, queryTerm]);

  const filteredWeeklyRows = useMemo(() => {
    if (!data) return [];
    if (!queryTerm) return data.tables.weekly_summary;
    return data.tables.weekly_summary.filter((r) =>
      `${r.week_label} ${r.window_status}`.toLowerCase().includes(queryTerm)
    );
  }, [data, queryTerm]);

  const filteredEodRows = useMemo(() => {
    if (!data) return [];
    if (!queryTerm) return data.tables.eod_coverage;
    return data.tables.eod_coverage.filter((r) =>
      `${r.date} ${r.faculty_code || ""} ${r.faculty_name || ""} ${r.batch_display} ${r.subject} ${r.topic_name || ""} ${r.eod_status}`
        .toLowerCase()
        .includes(queryTerm)
    );
  }, [data, queryTerm]);

  const filteredGovernanceRows = useMemo(() => {
    if (!data) return [];
    if (!queryTerm) return data.tables.governance_log;
    return data.tables.governance_log.filter((r) =>
      `${r.date} ${r.kind} ${r.faculty_code || ""} ${r.faculty_name || ""} ${r.category} ${r.title} ${r.status}`
        .toLowerCase()
        .includes(queryTerm)
    );
  }, [data, queryTerm]);

  const k = data?.headline_kpis;
  const maxDailyHrs = Math.max(
    1,
    ...(data?.visual_series.daily_trend.map((d) => Math.max(d.scheduled_hours, d.credited_hours)) || [1])
  );
  const maxCampusHrs = Math.max(
    1,
    ...(data?.visual_series.campus_comparison.map((c) => Math.max(c.scheduled_hours, c.credit_hours)) || [1])
  );

  const exportParams = {
    scope: isTeacher || forcedFacultyId || scope === "INDIVIDUAL" ? "INDIVIDUAL" : "ALL",
    facultyId: effectiveFacultyId ? Number(effectiveFacultyId) : undefined,
    campusId: campusId ? Number(campusId) : undefined,
    dateFrom: data?.date_from || dateFrom || undefined,
    dateTo: data?.date_to || dateTo || undefined,
  };

  const tableTabOptions = useMemo(() => {
    const base: Array<{ id: TableTabId; label: string }> = [
      { id: "daily", label: `Daily Log (${filteredDailyRows.length})` },
      { id: "weekly", label: `Weekly Mon–Sun (${filteredWeeklyRows.length})` },
      { id: "eod", label: `EOD Syllabus (${filteredEodRows.length})` },
      { id: "governance", label: `Notices & Resolutions (${filteredGovernanceRows.length})` },
    ];
    if (!isTeacher && !forcedFacultyId && scope === "ALL") {
      return [
        { id: "all_faculty" as TableTabId, label: `All Faculty (${filteredFacultyRows.length})` },
        ...base,
      ];
    }
    return base;
  }, [
    isTeacher,
    forcedFacultyId,
    scope,
    filteredFacultyRows.length,
    filteredDailyRows.length,
    filteredWeeklyRows.length,
    filteredEodRows.length,
    filteredGovernanceRows.length,
  ]);

  const activeTableTab: TableTabId = tableTabOptions.some((o) => o.id === tableTab)
    ? tableTab
    : tableTabOptions[0].id;

  return (
    <div className="space-y-4">
      {/* Scope, Date Range & Export Control Bar */}
      <div className="card-clean rounded-md p-3.5 bg-white space-y-3">
        <div className="flex flex-col lg:flex-row lg:items-center justify-between gap-2.5">
          <div className="flex flex-wrap items-center gap-1.5">
            {canSwitchScope && (
              <>
                <button
                  type="button"
                  onClick={() => {
                    setScope("ALL");
                    setTableTab("all_faculty");
                  }}
                  className={`inline-flex items-center gap-1.5 px-3 min-h-[36px] py-1.5 rounded-[4px] text-xs font-semibold border-2 btn-tactile ${
                    scope === "ALL"
                      ? "bg-[#3B4FBF] text-white border-[#3B4FBF] hover:border-[#010440]"
                      : "bg-[#F6F8FA] text-[#010440] border-[#CCD3D9] hover:border-[#3B4FBF]"
                  }`}
                >
                  <Users className="w-3.5 h-3.5" />
                  All Faculty Combined
                </button>
                <button
                  type="button"
                  onClick={() => {
                    setScope("INDIVIDUAL");
                    if (tableTab === "all_faculty") setTableTab("daily");
                  }}
                  className={`inline-flex items-center gap-1.5 px-3 min-h-[36px] py-1.5 rounded-[4px] text-xs font-semibold border-2 btn-tactile ${
                    scope === "INDIVIDUAL"
                      ? "bg-[#3B4FBF] text-white border-[#3B4FBF] hover:border-[#010440]"
                      : "bg-[#F6F8FA] text-[#010440] border-[#CCD3D9] hover:border-[#3B4FBF]"
                  }`}
                >
                  <UserCheck className="w-3.5 h-3.5" />
                  Individual Teacher Report
                </button>
              </>
            )}

            {data?.selected_faculty && (
              <span className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-[4px] bg-[#010440] text-white text-xs font-semibold">
                {data.selected_faculty.faculty_code} · {data.selected_faculty.name}
              </span>
            )}
          </div>

          {/* Display Mode & Exports */}
          <div className="flex flex-wrap items-center gap-1.5">
            {!compactMode && (
              <div className="inline-flex items-center gap-1">
                {[
                  { id: "both", label: "Visual + Tables" },
                  { id: "visual", label: "Visual Only" },
                  { id: "tables", label: "Tables Only" },
                ].map((m) => (
                  <button
                    key={m.id}
                    type="button"
                    onClick={() => setSectionView(m.id as typeof sectionView)}
                    className={`px-2.5 min-h-[34px] py-1 rounded-[4px] text-[11px] font-semibold border-2 btn-tactile ${
                      sectionView === m.id
                        ? "bg-[#010440] text-white border-[#010440]"
                        : "bg-white text-[#010440] border-[#CCD3D9] hover:border-[#3B4FBF]"
                    }`}
                  >
                    {m.label}
                  </button>
                ))}
              </div>
            )}

            {(isTeacher || data?.selected_faculty) && (
              <button
                type="button"
                onClick={() =>
                  void downloadTeacherReportPdf(
                    data?.date_to || "2026-12-08",
                    data?.selected_faculty?.faculty_code || user.faculty?.faculty_code || "TEACHER",
                    !isTeacher && data?.selected_faculty ? data.selected_faculty.id : undefined
                  )
                }
                className="inline-flex items-center gap-1.5 px-3 min-h-[34px] py-1 rounded-[4px] bg-[#99A637] hover:bg-[#88942e] text-[#010440] border-2 border-[#99A637] hover:border-[#010440] text-xs font-bold btn-tactile"
              >
                <FileText className="w-3.5 h-3.5" />
                Individual PDF
              </button>
            )}

            {!isTeacher && (
              <button
                type="button"
                onClick={() => void downloadMasterReportPdf(exportParams)}
                className="inline-flex items-center gap-1.5 px-3 min-h-[34px] py-1 rounded-[4px] bg-[#3B4FBF] hover:bg-[#010440] text-white border-2 border-[#3B4FBF] hover:border-[#010440] text-xs font-semibold btn-tactile"
              >
                <Download className="w-3.5 h-3.5" />
                Master PDF
              </button>
            )}

            {user.role === "ADMIN_HEAD" && (
              <button
                type="button"
                onClick={() => void downloadExcelExport(data?.date_to || "2026-12-08")}
                className="inline-flex items-center gap-1.5 px-3 min-h-[34px] py-1 rounded-[4px] bg-white hover:bg-[#F6F8FA] text-[#010440] border-2 border-[#CCD3D9] hover:border-[#3B4FBF] text-xs font-semibold btn-tactile"
              >
                <FileSpreadsheet className="w-3.5 h-3.5 text-[#495113]" />
                Excel .xlsx
              </button>
            )}
          </div>
        </div>

        {/* Selectors Row */}
        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-2 pt-2 border-t border-[#CCD3D9]/60 text-xs">
          {canSwitchScope && scope === "INDIVIDUAL" && (
            <label className="space-y-1">
              <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                Select Individual Teacher
              </span>
              <select
                value={selectedFacultyId}
                onChange={(e) => setSelectedFacultyId(e.target.value)}
                className="w-full px-2.5 py-2 border-2 border-[#CCD3D9] focus:border-[#3B4FBF] rounded-[4px] bg-white text-[#010440] font-semibold"
              >
                {(data?.faculty_options || []).map((f) => (
                  <option key={f.id} value={f.id}>
                    {f.faculty_code} — {f.name} ({f.home_campus_code || "NA"})
                  </option>
                ))}
              </select>
            </label>
          )}

          {user.role === "ADMIN_HEAD" && !forcedFacultyId && (
            <label className="space-y-1">
              <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                Campus Filter
              </span>
              <select
                value={campusId}
                onChange={(e) => setCampusId(e.target.value)}
                className="w-full px-2.5 py-2 border-2 border-[#CCD3D9] focus:border-[#3B4FBF] rounded-[4px] bg-white text-[#010440] font-medium"
              >
                <option value="">All Campuses</option>
                {(data?.campuses || []).map((c) => (
                  <option key={c.id} value={c.id}>
                    {c.code} — {c.name}
                  </option>
                ))}
              </select>
            </label>
          )}

          <label className="space-y-1">
            <span className="text-[10px] font-bold uppercase text-[#4B71BF] flex items-center gap-1">
              <CalendarRange className="w-3 h-3" />
              From Date
            </span>
            <input
              type="date"
              value={dateFrom}
              onChange={(e) => setDateFrom(e.target.value)}
              className="w-full px-2.5 py-1.5 border-2 border-[#CCD3D9] focus:border-[#3B4FBF] rounded-[4px] bg-white text-[#010440] tabular-nums"
            />
          </label>

          <label className="space-y-1">
            <span className="text-[10px] font-bold uppercase text-[#4B71BF] flex items-center gap-1">
              <CalendarRange className="w-3 h-3" />
              To Date
            </span>
            <input
              type="date"
              value={dateTo}
              onChange={(e) => setDateTo(e.target.value)}
              className="w-full px-2.5 py-1.5 border-2 border-[#CCD3D9] focus:border-[#3B4FBF] rounded-[4px] bg-white text-[#010440] tabular-nums"
            />
          </label>

          <div className="flex items-end">
            <button
              type="button"
              onClick={() => void loadReport()}
              className="w-full inline-flex items-center justify-center gap-1.5 px-3 py-2 rounded-[4px] bg-[#010440] hover:bg-[#3B4FBF] text-white border-2 border-[#010440] hover:border-[#3B4FBF] text-xs font-semibold btn-tactile"
            >
              <Filter className="w-3.5 h-3.5" />
              Apply Report Range
            </button>
          </div>
        </div>
      </div>

      {error && (
        <div className="p-3 rounded-[4px] bg-rose-50 border-2 border-rose-300 text-xs font-semibold text-rose-800">
          {error}
        </div>
      )}

      {loading && !data ? (
        <div className="card-clean rounded-md p-10 text-center text-xs text-slate-500">
          Generating visual &amp; tabular reports...
        </div>
      ) : (
        data &&
        k && (
          <>
            {/* Headline KPI Grid */}
            <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-2.5 tabular-nums">
              <div className="card-clean rounded-md p-3 bg-white">
                <div className="text-[10px] font-bold uppercase text-[#4B71BF]">
                  Covered Scope
                </div>
                <div className="text-lg font-bold text-[#010440] mt-0.5">
                  {k.faculty_count} Faculty
                </div>
                <div className="text-[11px] text-slate-500">{k.total_tasks} total slots</div>
              </div>

              <div className="card-clean rounded-md p-3 bg-white">
                <div className="text-[10px] font-bold uppercase text-[#4B71BF]">
                  Scheduled Hours
                </div>
                <div className="text-lg font-bold text-[#010440] mt-0.5">{k.scheduled_hours}h</div>
                <div className="text-[11px] text-slate-500">{k.offline_classes} classes</div>
              </div>

              <div className="card-clean rounded-md p-3 bg-white">
                <div className="text-[10px] font-bold uppercase text-[#4B71BF]">
                  Credited Hours
                </div>
                <div className="text-lg font-bold text-[#3B4FBF] mt-0.5">{k.credited_hours}h</div>
                <div className="text-[11px] text-slate-500">{k.duty_attainment_pct}% credit ratio</div>
              </div>

              <div className="card-clean rounded-md p-3 bg-[#99A637]/10 border-[#99A637]">
                <div className="text-[10px] font-bold uppercase text-[#010440]">
                  Classes Held
                </div>
                <div className="text-lg font-bold text-[#010440] mt-0.5">
                  {k.held_tasks} / {k.total_tasks}
                </div>
                <div className="text-[11px] text-[#495113] font-semibold">
                  {k.held_rate_pct}% verified
                </div>
              </div>

              <div className="card-clean rounded-md p-3 bg-white">
                <div className="text-[10px] font-bold uppercase text-[#4B71BF]">
                  EOD Syllabus
                </div>
                <div className="text-lg font-bold text-[#010440] mt-0.5">
                  {k.eod_submitted_count} / {k.offline_classes}
                </div>
                <div className="text-[11px] text-slate-500">{k.eod_coverage_pct}% coverage</div>
              </div>

              <div className="card-clean rounded-md p-3 bg-white">
                <div className="text-[10px] font-bold uppercase text-[#4B71BF]">
                  Notices &amp; Disputes
                </div>
                <div className="text-lg font-bold text-[#010440] mt-0.5">
                  {k.notices_total}N · {k.resolutions_total}R
                </div>
                <div className="text-[11px] text-slate-500">
                  {k.resolutions_pending} pending · {k.clash_count} clashes
                </div>
              </div>
            </div>

            {/* VISUAL CHARTS SECTION */}
            {(sectionView === "both" || sectionView === "visual") && (
              <div className="space-y-4">
                <div className="grid grid-cols-1 lg:grid-cols-3 gap-4">
                  {/* Donut Visual Metrics */}
                  <div className="card-clean rounded-md p-4 bg-white space-y-3">
                    <h3 className="text-xs font-bold uppercase tracking-wider text-[#010440] flex items-center gap-1.5">
                      <PieChart className="w-3.5 h-3.5 text-[#3B4FBF]" />
                      Visual Compliance Gauges
                    </h3>
                    <div className="space-y-2.5">
                      <DonutMetric
                        pct={k.held_rate_pct}
                        label="Attendance Held Rate"
                        sub={`${k.held_tasks} held out of ${k.total_tasks} slots`}
                        color="#99A637"
                      />
                      <DonutMetric
                        pct={k.duty_attainment_pct}
                        label="Credit Attainment"
                        sub={`${k.credited_hours}h credited / ${k.scheduled_hours}h scheduled`}
                        color="#3B4FBF"
                      />
                      <DonutMetric
                        pct={k.eod_coverage_pct}
                        label="EOD Syllabus Logs"
                        sub={`${k.eod_submitted_count} logged / ${k.offline_classes} classes`}
                        color="#010440"
                      />
                    </div>
                  </div>

                  {/* Work-Type Load Distribution Visual Bars */}
                  <div className="card-clean rounded-md p-4 bg-white space-y-3">
                    <h3 className="text-xs font-bold uppercase tracking-wider text-[#010440] flex items-center gap-1.5">
                      <BarChart3 className="w-3.5 h-3.5 text-[#3B4FBF]" />
                      Work-Type Visual Breakdown
                    </h3>
                    <div className="space-y-2.5 tabular-nums">
                      {data.visual_series.task_type_breakdown.length === 0 ? (
                        <div className="text-xs text-slate-500 py-6 text-center">
                          No scheduled work in selected date range.
                        </div>
                      ) : (
                        data.visual_series.task_type_breakdown.map((item) => (
                          <div key={item.task_type} className="space-y-1">
                            <div className="flex items-center justify-between text-xs">
                              <span className="font-semibold text-[#010440]">{item.label}</span>
                              <span className="font-mono text-[#3B4FBF] font-bold">
                                {item.hours}h ({item.pct}%)
                              </span>
                            </div>
                            <div className="h-2.5 bg-[#F6F8FA] border border-[#CCD3D9] rounded-[2px] overflow-hidden">
                              <div
                                className="h-full bg-[#3B4FBF]"
                                style={{ width: `${Math.max(3, item.pct)}%` }}
                              />
                            </div>
                          </div>
                        ))
                      )}
                    </div>
                  </div>

                  {/* Floor Status & All-Staff Compliance Visual */}
                  <div className="card-clean rounded-md p-4 bg-white space-y-3">
                    <h3 className="text-xs font-bold uppercase tracking-wider text-[#010440] flex items-center gap-1.5">
                      <CheckCircle2 className="w-3.5 h-3.5 text-[#99A637]" />
                      Execution &amp; Compliance Mix
                    </h3>

                    <div className="space-y-2 tabular-nums">
                      {data.visual_series.status_breakdown.map((s) => (
                        <div key={s.status} className="space-y-1">
                          <div className="flex items-center justify-between text-xs">
                            <span className="font-semibold text-[#010440]">{s.label}</span>
                            <span className="font-mono text-slate-600">
                              {s.count} ({s.pct}%)
                            </span>
                          </div>
                          <div className="h-2 bg-[#F6F8FA] border border-[#CCD3D9] rounded-[2px] overflow-hidden">
                            <div
                              className={`h-full ${
                                s.status === "HELD"
                                  ? "bg-[#99A637]"
                                  : s.status === "PENDING"
                                  ? "bg-[#4B71BF]"
                                  : "bg-[#010440]"
                              }`}
                              style={{ width: `${s.count > 0 ? Math.max(4, s.pct) : 0}%` }}
                            />
                          </div>
                        </div>
                      ))}
                    </div>

                    {data.scope === "ALL" && (
                      <div className="pt-2.5 border-t border-[#CCD3D9]/60 grid grid-cols-2 gap-1.5 tabular-nums">
                        {data.visual_series.compliance_buckets.map((b) => (
                          <div
                            key={b.key}
                            className="p-2 rounded-[4px] bg-[#F6F8FA] border border-[#CCD3D9]"
                          >
                            <div className="text-[10px] font-semibold text-slate-500">
                              {b.bucket}
                            </div>
                            <div className="text-sm font-bold text-[#010440]">{b.count}</div>
                          </div>
                        ))}
                      </div>
                    )}
                  </div>
                </div>

                {/* Daily Trend & Campus Comparison Paired Charts */}
                <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                  <div className="card-clean rounded-md p-4 bg-white space-y-3">
                    <div className="flex items-center justify-between gap-2">
                      <h3 className="text-xs font-bold uppercase tracking-wider text-[#010440]">
                        Daily Scheduled vs Credited Hours Chart
                      </h3>
                      <div className="flex items-center gap-3 text-[10px] font-semibold">
                        <span className="inline-flex items-center gap-1">
                          <span className="w-2.5 h-2.5 bg-[#010440] inline-block" /> Scheduled
                        </span>
                        <span className="inline-flex items-center gap-1">
                          <span className="w-2.5 h-2.5 bg-[#99A637] inline-block" /> Credited
                        </span>
                      </div>
                    </div>

                    <div className="space-y-2 tabular-nums max-h-64 overflow-y-auto ocs-scroll">
                      {data.visual_series.daily_trend.length === 0 ? (
                        <div className="text-xs text-slate-500 py-6 text-center">
                          No daily trend points in selected range.
                        </div>
                      ) : (
                        data.visual_series.daily_trend.map((d) => (
                          <div key={d.date} className="space-y-1">
                            <div className="flex items-center justify-between text-[11px]">
                              <span className="font-mono font-semibold text-[#010440]">
                                {d.date}
                              </span>
                              <span className="font-mono text-slate-600">
                                {d.scheduled_hours}h sched · {d.credited_hours}h cred ({d.held_count}/{d.tasks_count} held)
                              </span>
                            </div>
                            <div className="space-y-1">
                              <div className="h-2 bg-[#F6F8FA] border border-[#CCD3D9]">
                                <div
                                  className="h-full bg-[#010440]"
                                  style={{
                                    width: `${Math.max(2, (d.scheduled_hours / maxDailyHrs) * 100)}%`,
                                  }}
                                />
                              </div>
                              <div className="h-2 bg-[#F6F8FA] border border-[#CCD3D9]">
                                <div
                                  className="h-full bg-[#99A637]"
                                  style={{
                                    width: `${d.credited_hours > 0 ? Math.max(2, (d.credited_hours / maxDailyHrs) * 100) : 0}%`,
                                  }}
                                />
                              </div>
                            </div>
                          </div>
                        ))
                      )}
                    </div>
                  </div>

                  <div className="card-clean rounded-md p-4 bg-white space-y-3">
                    <h3 className="text-xs font-bold uppercase tracking-wider text-[#010440] flex items-center gap-1.5">
                      <Building2 className="w-3.5 h-3.5 text-[#3B4FBF]" />
                      Campus-Wise Duty Hours Visual Comparison
                    </h3>
                    <div className="space-y-2.5 tabular-nums">
                      {data.visual_series.campus_comparison.length === 0 ? (
                        <div className="text-xs text-slate-500 py-6 text-center">
                          No campus activity in selected range.
                        </div>
                      ) : (
                        data.visual_series.campus_comparison.map((c) => (
                          <div key={c.campus_code} className="space-y-1">
                            <div className="flex items-center justify-between text-xs">
                              <span className="font-bold text-[#010440]">
                                {c.campus_code} ({c.faculty_count} fac · {c.tasks_count} slots)
                              </span>
                              <span className="font-mono text-[#3B4FBF] font-semibold">
                                {c.scheduled_hours}h / {c.credit_hours}h cred
                              </span>
                            </div>
                            <div className="h-2.5 bg-[#F6F8FA] border border-[#CCD3D9]">
                              <div
                                className="h-full bg-[#3B4FBF]"
                                style={{
                                  width: `${Math.max(3, (c.scheduled_hours / maxCampusHrs) * 100)}%`,
                                }}
                              />
                            </div>
                          </div>
                        ))
                      )}
                    </div>
                  </div>
                </div>
              </div>
            )}

            {/* TABULAR REPORTS SECTION */}
            {(sectionView === "both" || sectionView === "tables") && (
              <div className="card-clean rounded-md overflow-hidden bg-white">
                <ResponsiveTabs
                  variant="underline"
                  activeId={activeTableTab}
                  onChange={setTableTab}
                  items={tableTabOptions}
                />

                <div className="p-3.5 space-y-3">
                  <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                    <div className="relative flex-1">
                      <Search className="w-3.5 h-3.5 text-[#4B71BF] absolute left-3 top-2.5" />
                      <input
                        type="text"
                        value={tableSearch}
                        onChange={(e) => setTableSearch(e.target.value)}
                        placeholder="Search report table rows by code, name, campus, topic, status..."
                        className="w-full pl-8 pr-3 py-1.5 text-xs border-2 border-[#CCD3D9] focus:border-[#3B4FBF] rounded-[4px] bg-[#F6F8FA] focus:bg-white focus:outline-none"
                      />
                    </div>

                    <div className="flex flex-wrap items-center gap-1.5">
                      {activeTableTab === "all_faculty" && (
                        <select
                          value={facultyComplianceFilter}
                          onChange={(e) =>
                            setFacultyComplianceFilter(e.target.value as typeof facultyComplianceFilter)
                          }
                          className="px-2.5 py-1.5 text-xs border-2 border-[#CCD3D9] rounded-[4px] bg-white font-semibold text-[#010440]"
                        >
                          <option value="ALL">All Statuses</option>
                          <option value="COMPLIANT">Compliant</option>
                          <option value="LOW_DUTY">Low Duty</option>
                          <option value="CLASH">Clash Flagged</option>
                          <option value="EXEMPT">Exempt / HOD</option>
                        </select>
                      )}

                      <button
                        type="button"
                        onClick={() => void downloadReportCsv(activeTableTab, exportParams)}
                        className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] bg-[#010440] hover:bg-[#3B4FBF] text-white border-2 border-[#010440] hover:border-[#3B4FBF] text-xs font-semibold btn-tactile"
                      >
                        <Download className="w-3.5 h-3.5" />
                        Export Table CSV
                      </button>
                    </div>
                  </div>

                  {/* Table 1: All Faculty Comparative Table */}
                  {activeTableTab === "all_faculty" && (
                    <div className="overflow-x-auto border border-[#CCD3D9] rounded-[4px]">
                      <table className="w-full text-xs text-left tabular-nums">
                        <thead className="bg-[#010440] text-white text-[10px] uppercase tracking-wider">
                          <tr>
                            <th className="px-3 py-2">Faculty</th>
                            <th className="px-3 py-2">EMP</th>
                            <th className="px-3 py-2">Campus / Dept</th>
                            <th className="px-3 py-2">Held / Slots</th>
                            <th className="px-3 py-2">Sched / Cred</th>
                            <th className="px-3 py-2">Norm</th>
                            <th className="px-3 py-2">EOD</th>
                            <th className="px-3 py-2">Notices / Res</th>
                            <th className="px-3 py-2">Status</th>
                            {canSwitchScope && <th className="px-3 py-2">Action</th>}
                          </tr>
                        </thead>
                        <tbody className="divide-y divide-[#CCD3D9]/60">
                          {filteredFacultyRows.slice(0, 120).map((r) => (
                            <tr key={r.faculty_id} className="hover:bg-[#F6F8FA]">
                              <td className="px-3 py-2">
                                <span className="font-mono font-bold text-[#3B4FBF]">
                                  {r.faculty_code}
                                </span>{" "}
                                <span className="font-semibold text-[#010440]">{r.name}</span>
                              </td>
                              <td className="px-3 py-2 font-mono">{r.emp_code || "—"}</td>
                              <td className="px-3 py-2">
                                {r.home_campus_code} · {r.department}
                              </td>
                              <td className="px-3 py-2">
                                {r.held_count} / {r.tasks_count}
                              </td>
                              <td className="px-3 py-2 font-semibold">
                                {r.scheduled_hours}h / {r.credited_hours}h
                              </td>
                              <td className="px-3 py-2">{r.norm_hours}h</td>
                              <td className="px-3 py-2">{r.eod_count}</td>
                              <td className="px-3 py-2">
                                {r.notices_count}N · {r.open_resolutions}R
                              </td>
                              <td className="px-3 py-2">
                                <span
                                  className={`px-2 py-0.5 rounded-[4px] border text-[10px] font-bold ${
                                    r.compliance_status === "COMPLIANT"
                                      ? "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                                      : r.compliance_status === "EXEMPT"
                                      ? "bg-[#F6F8FA] border-[#CCD3D9] text-slate-600"
                                      : "bg-rose-50 border-rose-300 text-rose-800"
                                  }`}
                                >
                                  {r.compliance_status}
                                </span>
                              </td>
                              {canSwitchScope && (
                                <td className="px-3 py-2">
                                  <button
                                    type="button"
                                    onClick={() => {
                                      setSelectedFacultyId(String(r.faculty_id));
                                      setScope("INDIVIDUAL");
                                      setTableTab("daily");
                                    }}
                                    className="px-2 py-1 rounded-[4px] bg-[#3B4FBF] hover:bg-[#010440] text-white border-2 border-[#3B4FBF] hover:border-[#010440] text-[10px] font-semibold btn-tactile"
                                  >
                                    Individual Report
                                  </button>
                                </td>
                              )}
                            </tr>
                          ))}
                        </tbody>
                      </table>
                    </div>
                  )}

                  {/* Table 2: Daily Attendance & Timing Table */}
                  {activeTableTab === "daily" && (
                    <div className="overflow-x-auto border border-[#CCD3D9] rounded-[4px]">
                      <table className="w-full text-xs text-left tabular-nums">
                        <thead className="bg-[#010440] text-white text-[10px] uppercase tracking-wider">
                          <tr>
                            <th className="px-3 py-2">Date</th>
                            <th className="px-3 py-2">Faculty</th>
                            <th className="px-3 py-2">Campus / Room</th>
                            <th className="px-3 py-2">Work Type</th>
                            <th className="px-3 py-2">Batch</th>
                            <th className="px-3 py-2">Scheduled</th>
                            <th className="px-3 py-2">Actual In–Out</th>
                            <th className="px-3 py-2">Status</th>
                            <th className="px-3 py-2">Credit</th>
                          </tr>
                        </thead>
                        <tbody className="divide-y divide-[#CCD3D9]/60">
                          {filteredDailyRows.slice(0, 150).map((r) => (
                            <tr key={r.task_id} className="hover:bg-[#F6F8FA]">
                              <td className="px-3 py-2 font-mono">
                                {r.date} ({r.day})
                              </td>
                              <td className="px-3 py-2">
                                <span className="font-mono font-bold text-[#3B4FBF]">
                                  {r.faculty_code}
                                </span>{" "}
                                <span className="text-[#010440]">{r.faculty_name}</span>
                              </td>
                              <td className="px-3 py-2">
                                {r.campus_code} · {r.room_no}
                              </td>
                              <td className="px-3 py-2">{r.task_type}</td>
                              <td className="px-3 py-2">{r.batch_display}</td>
                              <td className="px-3 py-2 font-mono">{r.time_slot}</td>
                              <td className="px-3 py-2 font-mono">
                                {r.actual_in || "—"} – {r.actual_out || "—"}
                              </td>
                              <td className="px-3 py-2">
                                <span className="px-2 py-0.5 rounded-[4px] border border-[#CCD3D9] bg-[#F6F8FA] text-[10px] font-bold text-[#010440]">
                                  {r.log_status === "NAHI_HUA"
                                    ? "NOT HELD"
                                    : r.log_status === "CHHUTTI"
                                    ? "ON LEAVE"
                                    : r.log_status}
                                </span>
                              </td>
                              <td className="px-3 py-2 font-mono font-bold text-[#3B4FBF]">
                                {r.credited_minutes}m / {r.scheduled_minutes}m
                              </td>
                            </tr>
                          ))}
                          {filteredDailyRows.length === 0 && (
                            <tr>
                              <td colSpan={9} className="py-8 text-center text-slate-500">
                                No daily schedule entries match your filters.
                              </td>
                            </tr>
                          )}
                        </tbody>
                      </table>
                    </div>
                  )}

                  {/* Table 3: Weekly Mon-Sun Rollup Table */}
                  {activeTableTab === "weekly" && (
                    <div className="overflow-x-auto border border-[#CCD3D9] rounded-[4px]">
                      <table className="w-full text-xs text-left tabular-nums">
                        <thead className="bg-[#010440] text-white text-[10px] uppercase tracking-wider">
                          <tr>
                            <th className="px-3 py-2">Week Cycle (Mon–Sun)</th>
                            <th className="px-3 py-2">Days</th>
                            <th className="px-3 py-2">Held / Tasks</th>
                            <th className="px-3 py-2">EOD Logs</th>
                            <th className="px-3 py-2">Scheduled Hours</th>
                            <th className="px-3 py-2">Credited Hours</th>
                            <th className="px-3 py-2">Compliance</th>
                            <th className="px-3 py-2">Notices / Res</th>
                            <th className="px-3 py-2">Window</th>
                          </tr>
                        </thead>
                        <tbody className="divide-y divide-[#CCD3D9]/60">
                          {filteredWeeklyRows.map((w) => (
                            <tr key={w.week_start} className="hover:bg-[#F6F8FA]">
                              <td className="px-3 py-2 font-bold text-[#010440]">{w.week_label}</td>
                              <td className="px-3 py-2">{w.days_count}</td>
                              <td className="px-3 py-2">
                                {w.held_count} / {w.tasks_count}
                              </td>
                              <td className="px-3 py-2">{w.eod_count}</td>
                              <td className="px-3 py-2">{w.scheduled_hours}h</td>
                              <td className="px-3 py-2 font-bold text-[#3B4FBF]">
                                {w.credited_hours}h
                              </td>
                              <td className="px-3 py-2 font-mono">{w.compliance_pct}%</td>
                              <td className="px-3 py-2">
                                {w.notices_count}N · {w.resolutions_count}R
                              </td>
                              <td className="px-3 py-2">
                                <span className="px-2 py-0.5 rounded-[4px] border border-[#99A637] bg-[#99A637]/15 text-[10px] font-bold text-[#010440]">
                                  {w.window_status}
                                </span>
                              </td>
                            </tr>
                          ))}
                          {filteredWeeklyRows.length === 0 && (
                            <tr>
                              <td colSpan={9} className="py-8 text-center text-slate-500">
                                No weekly rollups in selected range.
                              </td>
                            </tr>
                          )}
                        </tbody>
                      </table>
                    </div>
                  )}

                  {/* Table 4: EOD Syllabus Coverage Table */}
                  {activeTableTab === "eod" && (
                    <div className="overflow-x-auto border border-[#CCD3D9] rounded-[4px]">
                      <table className="w-full text-xs text-left tabular-nums">
                        <thead className="bg-[#010440] text-white text-[10px] uppercase tracking-wider">
                          <tr>
                            <th className="px-3 py-2">Date</th>
                            <th className="px-3 py-2">Faculty</th>
                            <th className="px-3 py-2">Batch &amp; Subject</th>
                            <th className="px-3 py-2">Slot</th>
                            <th className="px-3 py-2">Topic Taught</th>
                            <th className="px-3 py-2">Lecture No.</th>
                            <th className="px-3 py-2">Status</th>
                          </tr>
                        </thead>
                        <tbody className="divide-y divide-[#CCD3D9]/60">
                          {filteredEodRows.slice(0, 150).map((r) => (
                            <tr key={r.task_id} className="hover:bg-[#F6F8FA]">
                              <td className="px-3 py-2 font-mono">{r.date}</td>
                              <td className="px-3 py-2">
                                <span className="font-mono font-bold text-[#3B4FBF]">
                                  {r.faculty_code}
                                </span>{" "}
                                {r.faculty_name}
                              </td>
                              <td className="px-3 py-2">
                                {r.batch_display} · {r.subject}
                              </td>
                              <td className="px-3 py-2 font-mono">{r.time_slot}</td>
                              <td className="px-3 py-2 font-semibold text-[#010440]">
                                {r.topic_name || "Pending EOD Entry"}
                              </td>
                              <td className="px-3 py-2">{r.lecture_no || "—"}</td>
                              <td className="px-3 py-2">
                                <span
                                  className={`px-2 py-0.5 rounded-[4px] border text-[10px] font-bold ${
                                    r.eod_status === "SUBMITTED"
                                      ? "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                                      : "bg-[#F6F8FA] border-[#CCD3D9] text-slate-500"
                                  }`}
                                >
                                  {r.eod_status}
                                </span>
                              </td>
                            </tr>
                          ))}
                          {filteredEodRows.length === 0 && (
                            <tr>
                              <td colSpan={7} className="py-8 text-center text-slate-500">
                                No classroom EOD entries found.
                              </td>
                            </tr>
                          )}
                        </tbody>
                      </table>
                    </div>
                  )}

                  {/* Table 5: Resolutions & Official Notices Governance Table */}
                  {activeTableTab === "governance" && (
                    <div className="overflow-x-auto border border-[#CCD3D9] rounded-[4px]">
                      <table className="w-full text-xs text-left tabular-nums">
                        <thead className="bg-[#010440] text-white text-[10px] uppercase tracking-wider">
                          <tr>
                            <th className="px-3 py-2">Date</th>
                            <th className="px-3 py-2">Type</th>
                            <th className="px-3 py-2">Faculty</th>
                            <th className="px-3 py-2">Category</th>
                            <th className="px-3 py-2">Subject / Reason</th>
                            <th className="px-3 py-2">Status</th>
                            <th className="px-3 py-2">Outcome / Delivery</th>
                          </tr>
                        </thead>
                        <tbody className="divide-y divide-[#CCD3D9]/60">
                          {filteredGovernanceRows.map((r) => (
                            <tr key={r.record_key} className="hover:bg-[#F6F8FA]">
                              <td className="px-3 py-2 font-mono">{r.date}</td>
                              <td className="px-3 py-2">
                                <span className="px-2 py-0.5 rounded-[4px] bg-[#3B4FBF] text-white text-[10px] font-bold">
                                  {r.kind}
                                </span>
                              </td>
                              <td className="px-3 py-2">
                                <span className="font-mono font-bold text-[#3B4FBF]">
                                  {r.faculty_code}
                                </span>{" "}
                                {r.faculty_name}
                              </td>
                              <td className="px-3 py-2">
                                {r.category} ({r.severity})
                              </td>
                              <td className="px-3 py-2 font-semibold text-[#010440]">{r.title}</td>
                              <td className="px-3 py-2 font-mono font-bold">{r.status}</td>
                              <td className="px-3 py-2 text-slate-600">{r.outcome_note}</td>
                            </tr>
                          ))}
                          {filteredGovernanceRows.length === 0 && (
                            <tr>
                              <td colSpan={7} className="py-8 text-center text-slate-500">
                                No notices or resolution requests in selected range.
                              </td>
                            </tr>
                          )}
                        </tbody>
                      </table>
                    </div>
                  )}
                </div>
              </div>
            )}
          </>
        )
      )}
    </div>
  );
}
