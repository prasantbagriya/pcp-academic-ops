"use client";

import dynamic from "next/dynamic";
import { Fragment, useCallback, useEffect, useMemo, useRef, useState } from "react";
import {
  BarChart3,
  Building2,
  CalendarRange,
  CheckCircle2,
  ChevronDown,
  ChevronRight,
  Download,
  FileSpreadsheet,
  FileText,
  PieChart,
  Search,
  TrendingUp,
  UserCheck,
  Users,
} from "lucide-react";
import {
  AdminPunctualityFlagsPanel,
  AdminWingBreakReportPanel,
} from "@/components/AdminBreakAndFlagPanels";
const FloorBuildingOversightView = dynamic(
  () => import("@/components/FloorBuildingOversightView").then((m) => m.FloorBuildingOversightView),
  { ssr: false }
);
import { LoadingState } from "@/components/LoadingState";
import { ResponsiveTabs } from "@/components/ResponsiveTabs";
import { flattenTopicTreeIndented } from "@/lib/dspTopics";
import { getInitialsMonogram, RoleAppHomeHero } from "@/components/RoleAppHomeHero";
import Link from "next/link";
import {
  apiRequest,
  downloadClNoticePdf,
  downloadExcelExport,
  downloadMasterReportPdf,
  downloadQuestionPaperCsv,
  downloadReportCsv,
  downloadTeacherReportPdf,
} from "@/lib/api";
import { clampMaxDateYmd, getTodayIstYmd } from "@/lib/dateIst";
import {
  formatDurationHours,
  formatDurationMinutes,
  formatLateArrival,
} from "@/lib/formatDuration";
import { userHasPermission } from "@/lib/useAuthGuard";
import type { AuthUser, FloorBuildingOversightPayload, ReportsOverviewData } from "@/lib/types";

type ReportSubTab =
  | "visuals"
  | "floor_building"
  | "all_faculty"
  | "daily"
  | "weekly"
  | "monthly"
  | "subject_summary"
  | "batch_summary"
  | "batch_planned_vs_taken"
  | "dsp_tracking"
  | "room_utilization"
  | "punctuality_proxy"
  | "wing_breaks"
  | "late_flags"
  | "eod"
  | "daily_dpr_compliance"
  | "penalty_cl_ledger"
  | "question_papers"
  | "staff_leaves"
  | "holidays"
  | "scheduler_submissions"
  | "governance";

type PeriodPreset = "daily" | "weekly" | "monthly" | "custom";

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
  const r = 28;
  const circ = 2 * Math.PI * r;
  const dash = (clamped / 100) * circ;

  return (
    <div className="py-2.5 first:pt-1 last:pb-1 flex items-center gap-3">
      <svg width="64" height="64" viewBox="0 0 68 68" className="shrink-0">
        <circle cx="34" cy="34" r={r} fill="none" stroke="#E2E8F0" strokeWidth="7" />
        <circle
          cx="34"
          cy="34"
          r={r}
          fill="none"
          stroke={color}
          strokeWidth="7"
          strokeDasharray={`${dash} ${circ}`}
          strokeLinecap="butt"
          transform="rotate(-90 34 34)"
        />
        <text x="34" y="38" textAnchor="middle" fontSize="12" fontWeight="600" fill="#010440">
          {Math.round(clamped)}%
        </text>
      </svg>
      <div className="min-w-0">
        <div className="text-xs font-medium text-slate-600 truncate">{label}</div>
        <div className="text-xs font-semibold text-[#010440] mt-0.5 cell-2line">{sub}</div>
      </div>
    </div>
  );
}

const PIE_PALETTE = [
  "#99A637",
  "#3B4FBF",
  "#010440",
  "#64748B",
  "#94A3B8",
  "#4B71BF",
  "#7B882B",
  "#334155",
];

function MultiSegmentDonut({
  title,
  centerLabel,
  centerValue,
  segments,
}: {
  title: string;
  centerLabel: string;
  centerValue: string;
  segments: Array<{ label: string; value: number; pct: number }>;
}) {
  const r = 46;
  const circ = 2 * Math.PI * r;
  const coloredSegments = segments.map((s, idx) => ({
    ...s,
    color: PIE_PALETTE[idx % PIE_PALETTE.length],
  }));
  const total = Math.max(
    1,
    coloredSegments.reduce((acc, s) => acc + s.value, 0)
  );
  const nonZero = coloredSegments.filter((s) => s.value > 0);

  const arcs = nonZero.reduce<
    Array<{
      label: string;
      value: number;
      pct: number;
      color: string;
      dashArray: string;
      offset: number;
      cumulativeAfter: number;
    }>
  >((acc, seg, idx) => {
    const prevOffset = idx === 0 ? 0 : acc[idx - 1].cumulativeAfter;
    const segLen = (seg.value / total) * circ;
    acc.push({
      ...seg,
      dashArray: `${segLen} ${Math.max(0, circ - segLen)}`,
      offset: -prevOffset,
      cumulativeAfter: prevOffset + segLen,
    });
    return acc;
  }, []);

  return (
    <div className="card-clean rounded-xl p-4 bg-white space-y-3">
      <h3 className="text-[13px] font-semibold text-[#010440] flex items-center gap-1.5">
        <PieChart className="w-3.5 h-3.5 text-slate-600" strokeWidth={1.6} />
        {title}
      </h3>
      <div className="flex flex-col items-center gap-3.5">
        <svg width="124" height="124" viewBox="0 0 124 124" className="shrink-0">
          <circle cx="62" cy="62" r={r} fill="none" stroke="#EEF2F6" strokeWidth="16" />
          {arcs.map((a) => (
            <circle
              key={a.label}
              cx="62"
              cy="62"
              r={r}
              fill="none"
              stroke={a.color}
              strokeWidth="16"
              strokeDasharray={a.dashArray}
              strokeDashoffset={a.offset}
              transform="rotate(-90 62 62)"
            />
          ))}
          <text x="62" y="58" textAnchor="middle" fontSize="14" fontWeight="600" fill="#010440">
            {centerValue}
          </text>
          <text x="62" y="73" textAnchor="middle" fontSize="10" fontWeight="500" fill="#64748b">
            {centerLabel}
          </text>
        </svg>

        <div className="w-full min-w-0 space-y-1.5 text-[11px] sm:text-xs tabular-nums pt-2 border-t border-slate-200/60">
          {coloredSegments.map((s) => (
            <div key={s.label} className="flex items-center justify-between gap-2 min-w-0">
              <span className="inline-flex items-center gap-1.5 font-medium text-[#010440] min-w-0 truncate">
                <span
                  className="w-2 h-2 rounded-full inline-block shrink-0"
                  style={{ backgroundColor: s.color }}
                />
                <span className="truncate">{s.label}</span>
              </span>
              <span className="font-mono font-medium text-slate-700 shrink-0">
                {s.value} ({s.pct}%)
              </span>
            </div>
          ))}
        </div>
      </div>
    </div>
  );
}

function SvgHoursLineChart({
  title,
  points,
}: {
  title: string;
  points: Array<{ label: string; scheduled: number; credited: number }>;
}) {
  const width = 640;
  const height = 200;
  const padL = 44;
  const padR = 18;
  const padT = 18;
  const padB = 34;
  const chartW = width - padL - padR;
  const chartH = height - padT - padB;

  const maxVal = Math.max(
    1,
    ...points.map((p) => Math.max(p.scheduled, p.credited))
  );

  const coords = points.map((p, idx) => {
    const x =
      points.length <= 1
        ? padL + chartW / 2
        : padL + (idx / (points.length - 1)) * chartW;
    const ySched = padT + chartH - (p.scheduled / maxVal) * chartH;
    const yCred = padT + chartH - (p.credited / maxVal) * chartH;
    return { ...p, x, ySched, yCred };
  });

  const schedPath = coords.map((c) => `${c.x.toFixed(1)},${c.ySched.toFixed(1)}`).join(" ");
  const credPath = coords.map((c) => `${c.x.toFixed(1)},${c.yCred.toFixed(1)}`).join(" ");

  return (
    <div className="card-clean rounded-xl p-4 bg-white space-y-2.5">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h3 className="text-[13px] font-semibold text-[#010440] flex items-center gap-1.5">
          <TrendingUp className="w-3.5 h-3.5 text-slate-600" strokeWidth={1.6} />
          {title}
        </h3>
        <div className="flex items-center gap-3 text-[11px] font-medium">
          <span className="inline-flex items-center gap-1.5 text-[#010440]">
            <span className="w-3 h-0.5 bg-[#010440] inline-block" /> Scheduled Hours
          </span>
          <span className="inline-flex items-center gap-1.5 text-[#010440]">
            <span className="w-3 h-0.5 bg-[#99A637] inline-block" /> Credited Hours
          </span>
        </div>
      </div>

      {points.length === 0 ? (
        <div className="py-10 text-center text-xs text-slate-600">
          No trend points available in selected range.
        </div>
      ) : (
        <div className="w-full overflow-x-auto">
          <svg viewBox={`0 0 ${width} ${height}`} className="w-full min-w-[320px] h-48">
            {[0, 0.25, 0.5, 0.75, 1].map((frac) => {
              const y = padT + chartH - frac * chartH;
              return (
                <g key={frac}>
                  <line
                    x1={padL}
                    y1={y}
                    x2={width - padR}
                    y2={y}
                    stroke="#CCD3D9"
                    strokeDasharray="3 3"
                  />
                  <text
                    x={padL - 6}
                    y={y + 3}
                    textAnchor="end"
                    fontSize="10"
                    fill="#64748b"
                  >
                    {formatDurationHours(maxVal * frac)}
                  </text>
                </g>
              );
            })}

            {coords.length > 1 && (
              <>
                <polyline
                  fill="none"
                  stroke="#010440"
                  strokeWidth="2.5"
                  points={schedPath}
                />
                <polyline
                  fill="none"
                  stroke="#99A637"
                  strokeWidth="2.5"
                  points={credPath}
                />
              </>
            )}

            {coords.map((c, idx) => {
              const showTick =
                coords.length <= 7 ||
                idx === 0 ||
                idx === coords.length - 1 ||
                idx % Math.ceil(coords.length / 6) === 0;
              return (
                <g key={`${c.label}-${idx}`}>
                  <circle cx={c.x} cy={c.ySched} r="4.5" fill="#010440" />
                  <circle cx={c.x} cy={c.yCred} r="4" fill="#99A637" stroke="#010440" strokeWidth="1" />
                  {showTick && (
                    <text
                      x={c.x}
                      y={height - 10}
                      textAnchor="middle"
                      fontSize="9.5"
                      fill="#334155"
                    >
                      {c.label}
                    </text>
                  )}
                </g>
              );
            })}
          </svg>
        </div>
      )}
    </div>
  );
}

export function ReportsWorkspace({
  user,
  forcedFacultyId,
}: {
  user: AuthUser;
  forcedFacultyId?: number;
}) {
  const canAllFaculty = userHasPermission(user, "reports_all_faculty");
  const canFloorBuilding = userHasPermission(
    user,
    "building_incharge",
    "reports_all_faculty",
    "floor_manager",
    "audit_alerts"
  );
  const isPureBuildingOversight =
    userHasPermission(user, "building_incharge") && !canAllFaculty && !user.faculty;
  const isPureFloorOversight =
    userHasPermission(user, "floor_manager") &&
    !canAllFaculty &&
    !user.faculty &&
    !userHasPermission(user, "building_incharge");
  const isPureOversightMode = isPureBuildingOversight || isPureFloorOversight;
  const canMasterPdf = userHasPermission(user, "reports_all_faculty") && !isPureOversightMode;
  const canExportExcel = userHasPermission(user, "audit_alerts") && !isPureOversightMode;
  const canSwitchScope = canAllFaculty && !forcedFacultyId;

  const [scope, setScope] = useState<"ALL" | "INDIVIDUAL">(
    !canAllFaculty || forcedFacultyId ? "INDIVIDUAL" : "ALL"
  );
  const [selectedFacultyId, setSelectedFacultyId] = useState<string>(
    forcedFacultyId ? String(forcedFacultyId) : ""
  );
  const lockedWingCampusId = user.wing_restricted_campus_id ?? null;
  const [campusId, setCampusId] = useState<string>(
    lockedWingCampusId ? String(lockedWingCampusId) : ""
  );
  const [periodPreset, setPeriodPreset] = useState<PeriodPreset>("monthly");
  const defaultFacultyPickedRef = useRef(false);
  const reportReqSeqRef = useRef(0);
  const oversightReqSeqRef = useRef(0);
  const reportAbortRef = useRef<AbortController | null>(null);
  const oversightAbortRef = useRef<AbortController | null>(null);
  const [dateFrom, setDateFrom] = useState<string>("");
  const [dateTo, setDateTo] = useState<string>("");

  const [data, setData] = useState<ReportsOverviewData | null>(null);
  const [loading, setLoading] = useState<boolean>(true);
  const [error, setError] = useState<string | null>(null);

  const [activeTab, setActiveTab] = useState<ReportSubTab>(
    isPureOversightMode ? "floor_building" : "visuals"
  );
  const [floorOversight, setFloorOversight] = useState<FloorBuildingOversightPayload | null>(null);
  const [floorOversightLoading, setFloorOversightLoading] = useState(false);
  const [oversightBuildingId, setOversightBuildingId] = useState<number>(0);
  const [oversightFloorUserId, setOversightFloorUserId] = useState<number>(0);
  const [oversightBiUserId, setOversightBiUserId] = useState<number>(0);
  const [tableSearch, setTableSearch] = useState<string>("");
  const [expandedRoomKey, setExpandedRoomKey] = useState<string | null>(null);
  const [debouncedTableSearch, setDebouncedTableSearch] = useState<string>("");
  const [facultyComplianceFilter, setFacultyComplianceFilter] = useState<
    "ALL" | "COMPLIANT" | "NO_TASKS" | "CLASH" | "EXEMPT" | "ON_LEAVE"
  >("ALL");
  const [leaveRoleFilter, setLeaveRoleFilter] = useState<string>("ALL");
  const [leaveCoverageFilter, setLeaveCoverageFilter] = useState<string>("ALL");
  const [selectedLectureBatch, setSelectedLectureBatch] = useState<string>("ALL");
  const [expandedLectureGroupKey, setExpandedLectureGroupKey] = useState<string | null>(null);
  const [dspBatchFilter, setDspBatchFilter] = useState<string>("ALL");
  const [complianceDateFilter, setComplianceDateFilter] = useState<string>("ALL");
  const [complianceBucketFilter, setComplianceBucketFilter] = useState<
    "ALL" | "ON_TIME_FILLED" | "LATE_FILLED" | "PARTIAL" | "NOT_FILLED" | "ON_LEAVE"
  >("ALL");

  useEffect(() => {
    const t = setTimeout(() => setDebouncedTableSearch(tableSearch), 180);
    return () => clearTimeout(t);
  }, [tableSearch]);

  const effectiveFacultyId = forcedFacultyId
    ? String(forcedFacultyId)
    : canAllFaculty && scope === "INDIVIDUAL"
    ? selectedFacultyId
    : "";

  const loadReport = useCallback(async () => {
    if (isPureOversightMode) {
      setLoading(false);
      return;
    }
    const reqSeq = ++reportReqSeqRef.current;
    reportAbortRef.current?.abort();
    const controller = new AbortController();
    reportAbortRef.current = controller;
    setLoading(true);
    setError(null);
    try {
      const qs = new URLSearchParams();
      if (!canAllFaculty || forcedFacultyId || (scope === "INDIVIDUAL" && effectiveFacultyId)) {
        qs.set("scope", "INDIVIDUAL");
      } else {
        qs.set("scope", "ALL");
      }
      if (effectiveFacultyId) qs.set("faculty_id", effectiveFacultyId);
      if (campusId) qs.set("campus_id", campusId);
      if (dateFrom) qs.set("date_from", dateFrom);
      if (dateTo) qs.set("date_to", dateTo);

      const res = await apiRequest<{ success: boolean; data: ReportsOverviewData }>(
        `/reports/overview?${qs.toString()}`,
        { signal: controller.signal }
      );
      if (reqSeq !== reportReqSeqRef.current) return;
      setData(res.data);

      if (!defaultFacultyPickedRef.current && res.data.faculty_options?.[0]) {
        defaultFacultyPickedRef.current = true;
        const rsz = res.data.faculty_options.find((f) => f.faculty_code === "RSZ");
        setSelectedFacultyId((prev) => prev || String(rsz?.id || res.data.faculty_options[0].id));
      }
    } catch (err) {
      if (reqSeq !== reportReqSeqRef.current || controller.signal.aborted) return;
      setError(err instanceof Error ? err.message : "Failed to load report analytics.");
    } finally {
      if (reqSeq === reportReqSeqRef.current) {
        setLoading(false);
      }
    }
  }, [isPureOversightMode, canAllFaculty, forcedFacultyId, scope, effectiveFacultyId, campusId, dateFrom, dateTo]);

  useEffect(() => {
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) void loadReport();
    });
    return () => {
      cancelled = true;
      reportAbortRef.current?.abort();
    };
  }, [loadReport]);

  const loadFloorOversight = useCallback(async () => {
    if (!canFloorBuilding) return;
    const reqSeq = ++oversightReqSeqRef.current;
    oversightAbortRef.current?.abort();
    const controller = new AbortController();
    oversightAbortRef.current = controller;
    setFloorOversightLoading(true);
    try {
      const qs = new URLSearchParams();
      if (dateFrom) qs.set("date_from", dateFrom);
      if (dateTo) qs.set("date_to", dateTo);
      if (campusId) qs.set("campus_id", campusId);
      if (oversightBuildingId > 0) qs.set("building_id", String(oversightBuildingId));
      if (oversightFloorUserId > 0) qs.set("floor_user_id", String(oversightFloorUserId));
      if (oversightBiUserId > 0) qs.set("building_incharge_user_id", String(oversightBiUserId));
      const res = await apiRequest<{
        success: boolean;
        data: FloorBuildingOversightPayload;
      }>(`/reports/floor-building?${qs.toString()}`, {
        signal: controller.signal,
      });
      if (reqSeq !== oversightReqSeqRef.current) return;
      setFloorOversight(res.data);
    } catch (err) {
      if (reqSeq !== oversightReqSeqRef.current || controller.signal.aborted) return;
      setError(err instanceof Error ? err.message : "Failed to load floor & building report.");
    } finally {
      if (reqSeq === oversightReqSeqRef.current) {
        setFloorOversightLoading(false);
      }
    }
  }, [canFloorBuilding, dateFrom, dateTo, campusId, oversightBuildingId, oversightFloorUserId, oversightBiUserId]);

  useEffect(() => {
    if (!canFloorBuilding) return;
    if (activeTab !== "floor_building" && !isPureOversightMode) return;
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) void loadFloorOversight();
    });
    return () => {
      cancelled = true;
      oversightAbortRef.current?.abort();
    };
  }, [canFloorBuilding, activeTab, isPureOversightMode, loadFloorOversight]);

  function applyPreset(preset: PeriodPreset) {
    setPeriodPreset(preset);
    const anchorStr = dateTo || floorOversight?.week_end || data?.date_to || getTodayIstYmd();
    const anchor = new Date(`${anchorStr}T00:00:00Z`);
    if (Number.isNaN(anchor.getTime())) return;

    const fmt = (d: Date) => d.toISOString().slice(0, 10);

    if (preset === "daily") {
      setDateFrom(anchorStr);
      setDateTo(anchorStr);
      if (activeTab !== "visuals" && activeTab !== "floor_building") setActiveTab("daily");
    } else if (preset === "weekly") {
      const start = new Date(anchor);
      start.setUTCDate(anchor.getUTCDate() - 6);
      setDateFrom(fmt(start));
      setDateTo(anchorStr);
      if (activeTab !== "visuals" && activeTab !== "floor_building") setActiveTab("weekly");
    } else if (preset === "monthly") {
      const start = new Date(Date.UTC(anchor.getUTCFullYear(), anchor.getUTCMonth(), 1));
      const end = new Date(Date.UTC(anchor.getUTCFullYear(), anchor.getUTCMonth() + 1, 0));
      setDateFrom(fmt(start));
      setDateTo(fmt(end));
      if (activeTab !== "visuals" && activeTab !== "floor_building") setActiveTab("monthly");
    }
  }

  const queryTerm = debouncedTableSearch.trim().toLowerCase();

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

  const filteredMonthlyRows = useMemo(() => {
    if (!data) return [];
    if (!queryTerm) return data.tables.monthly_summary || [];
    return (data.tables.monthly_summary || []).filter((r) =>
      `${r.period_key} ${r.period_label}`.toLowerCase().includes(queryTerm)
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

  const filteredSubjectRows = useMemo(() => {
    const rows = data?.tables.subject_summary || [];
    if (!queryTerm) return rows;
    return rows.filter((r) => r.subject.toLowerCase().includes(queryTerm));
  }, [data, queryTerm]);

  const filteredBatchRows = useMemo(() => {
    const rows = data?.tables.batch_summary || [];
    if (!queryTerm) return rows;
    return rows.filter((r) =>
      `${r.batch_display} ${r.campus_codes} ${r.subjects}`.toLowerCase().includes(queryTerm)
    );
  }, [data, queryTerm]);

  const batchLectureReport = data?.tables.batch_planned_vs_taken;
  const availableLectureBatches = useMemo(
    () => batchLectureReport?.summary.batches_list || [],
    [batchLectureReport]
  );
  const effectiveLectureBatch =
    selectedLectureBatch !== "ALL" && availableLectureBatches.includes(selectedLectureBatch)
      ? selectedLectureBatch
      : "ALL";

  const filteredLectureRows = useMemo(() => {
    const rows = batchLectureReport?.rows || [];
    return rows.filter((r) => {
      if (effectiveLectureBatch !== "ALL" && r.batch_display !== effectiveLectureBatch) {
        return false;
      }
      if (!queryTerm) return true;
      return `${r.campus_code} ${r.batch_display} ${r.subject} ${r.dsp_title || ""} ${r.planned_source}`
        .toLowerCase()
        .includes(queryTerm);
    });
  }, [batchLectureReport, effectiveLectureBatch, queryTerm]);

  const lectureKpis = useMemo(() => {
    const planned = filteredLectureRows.reduce((acc, r) => acc + r.planned_lectures, 0);
    const ocs = filteredLectureRows.reduce((acc, r) => acc + r.ocs_scheduled_lectures, 0);
    const held = filteredLectureRows.reduce((acc, r) => acc + r.dpr_held_count, 0);
    const heldReg = filteredLectureRows.reduce((acc, r) => acc + r.held_regular_count, 0);
    const heldSub = filteredLectureRows.reduce((acc, r) => acc + r.held_substitute_count, 0);
    const notHeld = filteredLectureRows.reduce((acc, r) => acc + r.dpr_not_held_count, 0);
    const leave = filteredLectureRows.reduce((acc, r) => acc + r.dpr_leave_count, 0);
    const pending = filteredLectureRows.reduce((acc, r) => acc + r.dpr_pending_count, 0);
    const eodDone = filteredLectureRows.reduce((acc, r) => acc + r.eod_completed_count, 0);
    const mismatch = filteredLectureRows.reduce((acc, r) => acc + r.status_mismatch_count, 0);
    const allReconciled = filteredLectureRows.every((r) => r.dpr_reconciled);
    return {
      planned,
      ocs,
      held,
      heldReg,
      heldSub,
      notHeld,
      leave,
      pending,
      eodDone,
      mismatch,
      allReconciled,
      takenPct: planned > 0 ? Math.round((held / planned) * 1000) / 10 : 0,
    };
  }, [filteredLectureRows]);

  const singleBatchEntries = useMemo(() => {
    if (effectiveLectureBatch === "ALL") return [];
    return filteredLectureRows
      .flatMap((r) =>
        r.lecture_entries.map((entry) => ({
          ...entry,
          subject: r.subject,
          campus_code: r.campus_code,
        }))
      )
      .sort((a, b) => `${a.date} ${a.time_slot}`.localeCompare(`${b.date} ${b.time_slot}`));
  }, [effectiveLectureBatch, filteredLectureRows]);

  const complianceReport = data?.tables.daily_dpr_compliance;
  const availableComplianceDates = useMemo(
    () => complianceReport?.summary.available_dates || [],
    [complianceReport]
  );
  const effectiveComplianceDate =
    complianceDateFilter !== "ALL" && availableComplianceDates.includes(complianceDateFilter)
      ? complianceDateFilter
      : "ALL";

  const complianceDateScopedRows = useMemo(() => {
    const rows = complianceReport?.rows || [];
    return rows.filter((r) => {
      if (effectiveComplianceDate !== "ALL" && r.date !== effectiveComplianceDate) {
        return false;
      }
      if (!queryTerm) return true;
      return `${r.date} ${r.campus_code} ${r.faculty_code || ""} ${r.faculty_name} ${r.bucket_label}`
        .toLowerCase()
        .includes(queryTerm);
    });
  }, [complianceReport, effectiveComplianceDate, queryTerm]);

  const complianceKpis = useMemo(() => {
    let onTime = 0;
    let late = 0;
    let partial = 0;
    let notFilled = 0;
    let onLeave = 0;
    for (const r of complianceDateScopedRows) {
      if (r.compliance_bucket === "ON_TIME_FILLED") onTime++;
      else if (r.compliance_bucket === "LATE_FILLED") late++;
      else if (r.compliance_bucket === "PARTIAL") partial++;
      else if (r.compliance_bucket === "NOT_FILLED") notFilled++;
      else if (r.compliance_bucket === "ON_LEAVE") onLeave++;
    }
    const active = Math.max(0, complianceDateScopedRows.length - onLeave);
    return {
      total: complianceDateScopedRows.length,
      active,
      onTime,
      late,
      partial,
      notFilled,
      onLeave,
      onTimeRatePct: active > 0 ? Math.round((onTime / active) * 1000) / 10 : 100,
    };
  }, [complianceDateScopedRows]);

  const filteredComplianceRows = useMemo(() => {
    if (complianceBucketFilter === "ALL") return complianceDateScopedRows;
    return complianceDateScopedRows.filter(
      (r) => r.compliance_bucket === complianceBucketFilter
    );
  }, [complianceDateScopedRows, complianceBucketFilter]);

  const filteredRoomRows = useMemo(() => {
    const rows = data?.tables.room_utilization || [];
    if (!queryTerm) return rows;
    return rows.filter((r) =>
      `${r.campus_code} ${r.building_code} ${r.floor_label} ${r.room_no}`.toLowerCase().includes(queryTerm)
    );
  }, [data, queryTerm]);

  const filteredPunctualityRows = useMemo(() => {
    const rows = data?.tables.punctuality_proxy || [];
    if (!queryTerm) return rows;
    return rows.filter((r) =>
      `${r.date} ${r.faculty_code || ""} ${r.faculty_name || ""} ${r.batch_display} ${r.room_no} ${r.substitute_faculty_code || ""} ${r.status}`
        .toLowerCase()
        .includes(queryTerm)
    );
  }, [data, queryTerm]);

  const filteredWingBreakRows = useMemo(() => {
    const rows = data?.tables.wing_break_analysis?.rows || [];
    if (!queryTerm) return rows;
    return rows.filter((r) =>
      `${r.faculty_code} ${r.faculty_name} ${r.home_campus_code} ${r.wings_covered}`
        .toLowerCase()
        .includes(queryTerm)
    );
  }, [data, queryTerm]);

  const questionPapersReport = data?.tables.question_papers;
  const filteredQuestionPaperFaculty = useMemo(() => {
    const rows = questionPapersReport?.faculty_summary || [];
    if (!queryTerm) return rows;
    return rows.filter((r) =>
      `${r.faculty_code} ${r.faculty_name} ${r.campus_code}`.toLowerCase().includes(queryTerm)
    );
  }, [questionPapersReport, queryTerm]);
  const filteredQuestionPaperTasks = useMemo(() => {
    const rows = questionPapersReport?.tasks || [];
    if (!queryTerm) return rows;
    return rows.filter((r) =>
      `${r.title} ${r.exam_type} ${r.batch_label || ""} ${r.subject || ""} ${r.faculty_code || ""} ${r.faculty_name || ""} ${r.effective_status_label}`
        .toLowerCase()
        .includes(queryTerm)
    );
  }, [questionPapersReport, queryTerm]);

  const dspTracking = data?.tables.dsp_tracking;
  const holidayLeaveReport = data?.tables.holiday_leave_report;
  const schedulerReport = data?.tables.scheduler_submissions;
  const filteredSchedulerRows = useMemo(() => {
    const rows = schedulerReport?.daily_rows || [];
    if (!queryTerm) return rows;
    return rows.filter((r) =>
      `${r.schedule_date} ${r.campus_code} ${r.scheduler_name} ${r.status} ${r.variance_label}`
        .toLowerCase()
        .includes(queryTerm)
    );
  }, [schedulerReport, queryTerm]);
  const filteredHolidayPeople = useMemo(() => {
    const rows = holidayLeaveReport?.staff_summary || [];
    if (!queryTerm) return rows;
    return rows.filter((r) =>
      `${r.code} ${r.name} ${r.role_label} ${r.campus_code}`.toLowerCase().includes(queryTerm)
    );
  }, [holidayLeaveReport, queryTerm]);
  const filteredHolidayDays = useMemo(() => {
    const rows = holidayLeaveReport?.calendar_days || [];
    if (!queryTerm) return rows;
    return rows.filter((d) =>
      `${d.calendar_date} ${d.title} ${d.day_type} ${d.campus_code}`.toLowerCase().includes(queryTerm)
    );
  }, [holidayLeaveReport, queryTerm]);
  const dspBatchesList = useMemo(() => dspTracking?.batches_list || [], [dspTracking]);
  const effectiveDspBatch =
    dspBatchFilter !== "ALL" && dspBatchesList.includes(dspBatchFilter) ? dspBatchFilter : "ALL";
  const filteredDspWeekly = useMemo(() => {
    const rows = dspTracking?.weekly_pace || [];
    return rows.filter((r) => {
      if (effectiveDspBatch !== "ALL" && r.batch_display !== effectiveDspBatch) return false;
      if (!queryTerm) return true;
      return `${r.week_label} ${r.campus_code} ${r.batch_display} ${r.subject} ${r.week_status}`
        .toLowerCase()
        .includes(queryTerm);
    });
  }, [dspTracking, effectiveDspBatch, queryTerm]);
  const filteredDspTopics = useMemo(() => {
    const rows = dspTracking?.topics || [];
    return rows.filter((r) => {
      if (effectiveDspBatch !== "ALL" && r.batch_display !== effectiveDspBatch) return false;
      if (!queryTerm) return true;
      return `${r.batch_display} ${r.subject} ${r.topic_name} ${r.status} ${r.taught_by} ${r.delay_reason_label || ""}`
        .toLowerCase()
        .includes(queryTerm);
    });
  }, [dspTracking, effectiveDspBatch, queryTerm]);

  const filteredClLedgerRows = useMemo(() => {
    const rows = data?.tables.penalty_cl_ledger?.rows || [];
    if (!queryTerm) return rows;
    return rows.filter((r) =>
      `${r.billing_month} ${r.campus_code} ${r.faculty_code || ""} ${r.faculty_name} ${r.reasons_summary} ${r.ca_status}`
        .toLowerCase()
        .includes(queryTerm)
    );
  }, [data, queryTerm]);

  const filteredStaffLeaveRows = useMemo(() => {
    const rows = data?.tables.staff_leave_ledger || [];
    return rows.filter((r) => {
      if (leaveRoleFilter !== "ALL" && r.role !== leaveRoleFilter) return false;
      if (leaveCoverageFilter !== "ALL" && r.coverage_status !== leaveCoverageFilter) return false;
      if (!queryTerm) return true;
      return `${r.date} ${r.person_name} ${r.person_code || ""} ${r.role_label} ${r.campus_code} ${r.leave_type} ${r.replacement_summary}`
        .toLowerCase()
        .includes(queryTerm);
    });
  }, [data, leaveRoleFilter, leaveCoverageFilter, queryTerm]);

  const lateFlagsCount =
    (data?.punctuality_governance?.live_candidates.length || 0) +
    (data?.punctuality_governance?.persisted_flags.filter((f) => f.status === "OPEN").length || 0);

  const k = data?.headline_kpis;
  const maxCampusHrs = Math.max(
    1,
    ...(data?.visual_series.campus_comparison.map((c) => Math.max(c.scheduled_hours, c.credit_hours)) || [1])
  );

  const todayIst = getTodayIstYmd();
  const activeDateFrom = dateFrom || data?.date_from || floorOversight?.week_start || todayIst;
  const activeDateTo = dateTo || data?.date_to || floorOversight?.week_end || todayIst;

  const exportParams = {
    scope: !canAllFaculty || forcedFacultyId || scope === "INDIVIDUAL" ? "INDIVIDUAL" : "ALL",
    facultyId: effectiveFacultyId ? Number(effectiveFacultyId) : undefined,
    campusId: campusId ? Number(campusId) : undefined,
    dateFrom: activeDateFrom,
    dateTo: activeDateTo,
  };

  async function runDownload(task: () => Promise<void>) {
    setError(null);
    try {
      await task();
    } catch (err) {
      setError(err instanceof Error ? err.message : "Failed to download report.");
    }
  }

  const canViewSchedulerCutoff = canAllFaculty || userHasPermission(user, "ocs_scheduler");
  const schedulerLateCount = schedulerReport?.summary.late_count ?? 0;

  const tabOptions = useMemo(() => {
    if (isPureFloorOversight) {
      return [{ id: "floor_building" as ReportSubTab, label: "My Floor Submission & Error Report" }];
    }
    if (isPureBuildingOversight) {
      return [{ id: "floor_building" as ReportSubTab, label: "Building & Floor Oversight" }];
    }
    const items: Array<{ id: ReportSubTab; label: string }> = [
      { id: "visuals", label: "Visual Charts" },
      { id: "daily", label: `Daily (${filteredDailyRows.length})` },
      { id: "weekly", label: `Weekly (${filteredWeeklyRows.length})` },
      { id: "monthly", label: `Monthly (${filteredMonthlyRows.length})` },
      { id: "subject_summary", label: `Subjects (${filteredSubjectRows.length})` },
      { id: "batch_summary", label: `Batches (${filteredBatchRows.length})` },
      { id: "batch_planned_vs_taken", label: `Planned vs Taken (${filteredLectureRows.length})` },
      { id: "dsp_tracking", label: `Lecture Plan Tracking (${filteredDspWeekly.length})` },
      { id: "room_utilization", label: `Rooms (${filteredRoomRows.length})` },
      { id: "punctuality_proxy", label: `Punctuality (${filteredPunctualityRows.length})` },
      { id: "eod", label: `EOD (${filteredEodRows.length})` },
      { id: "daily_dpr_compliance", label: `DPR Compliance (${filteredComplianceRows.length})` },
      { id: "penalty_cl_ledger", label: `CL & Carry-Forward (${filteredClLedgerRows.length})` },
      { id: "question_papers", label: `Question Papers (${filteredQuestionPaperTasks.length})` },
      { id: "staff_leaves", label: `Leaves & Cover (${filteredStaffLeaveRows.length})` },
      { id: "holidays", label: `Holidays & Leaves (${holidayLeaveReport?.summary.total_holiday_days ?? 0}d)` },
      ...(canViewSchedulerCutoff
        ? [
            {
              id: "scheduler_submissions" as ReportSubTab,
              label: `Scheduler Cutoff (${schedulerLateCount} late)`,
            },
          ]
        : []),
      { id: "governance", label: `Governance (${filteredGovernanceRows.length})` },
    ];
    if (canAllFaculty && !forcedFacultyId && scope === "ALL") {
      items.splice(1, 0, {
        id: "all_faculty",
        label: `All Faculty (${filteredFacultyRows.length})`,
      });
    }
    if (canAllFaculty && !forcedFacultyId) {
      items.push(
        {
          id: "wing_breaks",
          label: `Cross-Wing Travel & Breaks (${filteredWingBreakRows.length})`,
        },
        {
          id: "late_flags",
          label: `Late Flags (${lateFlagsCount})`,
        }
      );
    }
    if (canFloorBuilding && !forcedFacultyId) {
      items.push({
        id: "floor_building",
        label: "Floor & Building Oversight",
      });
    }
    return items;
  }, [
    canViewSchedulerCutoff,
    isPureFloorOversight,
    isPureBuildingOversight,
    canFloorBuilding,
    canAllFaculty,
    forcedFacultyId,
    scope,
    filteredFacultyRows.length,
    filteredWingBreakRows.length,
    holidayLeaveReport?.summary.total_holiday_days,
    schedulerLateCount,
    lateFlagsCount,
    filteredDailyRows.length,
    filteredWeeklyRows.length,
    filteredMonthlyRows.length,
    filteredSubjectRows.length,
    filteredBatchRows.length,
    filteredLectureRows.length,
    filteredDspWeekly.length,
    filteredRoomRows.length,
    filteredPunctualityRows.length,
    filteredEodRows.length,
    filteredComplianceRows.length,
    filteredClLedgerRows.length,
    filteredQuestionPaperTasks.length,
    filteredStaffLeaveRows.length,
    filteredGovernanceRows.length,
  ]);

  const currentTab: ReportSubTab = tabOptions.some((o) => o.id === activeTab)
    ? activeTab
    : tabOptions[0]?.id || "visuals";

  const linePoints = useMemo(() => {
    if (!data) return [];
    if (periodPreset === "monthly" && (data.visual_series.monthly_trend?.length || 0) > 1) {
      return data.visual_series.monthly_trend.map((m) => ({
        label: m.period_label,
        scheduled: m.scheduled_hours,
        credited: m.credited_hours,
      }));
    }
    if (periodPreset === "weekly" && (data.visual_series.weekly_trend?.length || 0) > 1) {
      return data.visual_series.weekly_trend.map((w) => ({
        label: w.week_start,
        scheduled: w.scheduled_hours,
        credited: w.credited_hours,
      }));
    }
    return data.visual_series.daily_trend.map((d) => ({
      label: d.date.slice(5),
      scheduled: d.scheduled_hours,
      credited: d.credited_hours,
    }));
  }, [data, periodPreset]);

  const showTeacherIdentity = !canAllFaculty && !isPureOversightMode;
  const showTopActionRow =
    canSwitchScope ||
    showTeacherIdentity ||
    canMasterPdf ||
    canExportExcel ||
    (canAllFaculty && scope === "INDIVIDUAL" && Boolean(data?.selected_faculty));
  const showCampusInline = canAllFaculty && !forcedFacultyId;
  const showIndividualSelect = canSwitchScope && scope === "INDIVIDUAL";

  return (
    <div className="space-y-4">
      {isPureOversightMode && (
        <RoleAppHomeHero
          monogram={getInitialsMonogram(user.name, isPureBuildingOversight ? "BH" : "FLR")}
          eyebrow={
            isPureBuildingOversight ? "Building Incharge Home" : "Floor Incharge Accountability"
          }
          title={user.name}
          subtitle={`${
            isPureBuildingOversight
              ? `${floorOversight?.assigned_buildings.length ? `Assigned: ${floorOversight.assigned_buildings.map((b) => b.code).join(", ")}` : "Assigned Building Oversight"}`
              : `${user.campus?.code || "Campus"} Floor Report`
          } · ${floorOversight?.week_label || todayIst}`}
          badges={[
            ...(user.campus?.code ? [{ label: user.campus.code, accent: "olive" as const }] : []),
            { label: isPureBuildingOversight ? "Building Head" : "Floor Mgr", accent: "cobalt" },
          ]}
          stats={
            floorOversight
              ? [
                  {
                    label: "Assigned Slots",
                    value: `${floorOversight.kpis.total_assigned_slots}`,
                    sub: `Elapsed: ${floorOversight.kpis.elapsed_slots}`,
                  },
                  {
                    label: isPureBuildingOversight ? "Completed Exits" : "Logs Completed",
                    value: `${floorOversight.kpis.completed_submissions_count}`,
                    sub: `${floorOversight.kpis.compliance_rate_pct}% Compliance`,
                    tone: "olive",
                  },
                  {
                    label: "Out-Time Pending",
                    value: `${floorOversight.kpis.missing_exit_count}`,
                    sub: `${floorOversight.kpis.not_submitted_count} Not submitted`,
                    tone: floorOversight.kpis.missing_exit_count > 0 ? "amber" : "default",
                  },
                  {
                    label: "Resolutions / Errors",
                    value: `${floorOversight.kpis.resolutions_raised_count}`,
                    sub: `${floorOversight.kpis.approved_corrections_count} Corrections (${floorOversight.kpis.accuracy_rate_pct}% Acc.)`,
                    tone: floorOversight.kpis.approved_corrections_count > 0 ? "rose" : "default",
                  },
                ]
              : []
          }
        />
      )}

      {/* Compact Controls & Granularity Toolbar (2 lines on mobile >=500px & desktop) */}
      <div className="card-clean rounded-xl bg-white overflow-hidden">
        <div className="p-2.5 sm:p-3 space-y-2 text-xs">
          {/* Row 1: Scope Switcher (+ Desktop Inline Campus) | Export Actions */}
          {showTopActionRow && (
            <div className="flex flex-wrap lg:flex-nowrap items-center justify-between gap-2">
              <div className="flex items-center gap-1.5 min-w-0">
                {canSwitchScope && (
                  <div
                    role="group"
                    aria-label="Report scope"
                    className="inline-flex items-center p-0.5 rounded-lg bg-[#F6F8FA] border border-slate-200 shrink-0 h-[34px]"
                  >
                    <button
                      type="button"
                      onClick={() => setScope("ALL")}
                      className={`inline-flex items-center gap-1 px-2 sm:px-2.5 h-full rounded-md text-[11px] sm:text-xs font-semibold whitespace-nowrap btn-tactile ${
                        scope === "ALL"
                          ? "bg-[#3B4FBF] text-white"
                          : "text-[#010440] hover:bg-white"
                      }`}
                    >
                      <Users className="w-3.5 h-3.5 shrink-0" />
                      <span className="sm:hidden">All</span>
                      <span className="hidden sm:inline">All Faculty</span>
                    </button>
                    <button
                      type="button"
                      onClick={() => setScope("INDIVIDUAL")}
                      className={`inline-flex items-center gap-1 px-2 sm:px-2.5 h-full rounded-md text-[11px] sm:text-xs font-semibold whitespace-nowrap btn-tactile ${
                        scope === "INDIVIDUAL"
                          ? "bg-[#3B4FBF] text-white"
                          : "text-[#010440] hover:bg-white"
                      }`}
                    >
                      <UserCheck className="w-3.5 h-3.5 shrink-0" />
                      <span className="sm:hidden">Teacher</span>
                      <span className="hidden sm:inline">Individual</span>
                    </button>
                  </div>
                )}

                {showTeacherIdentity && (
                  <span className="inline-flex items-center gap-1.5 h-[34px] px-2.5 rounded-lg bg-[#F6F8FA] border border-slate-200 text-[#010440] text-xs font-semibold truncate min-w-0">
                    {data?.selected_faculty
                      ? `${data.selected_faculty.faculty_code} · ${data.selected_faculty.name}`
                      : `${user.faculty?.faculty_code || "TEACHER"} · ${user.name}`}
                  </span>
                )}

                {/* Desktop Campus Selector inline on Row 1 to eliminate extra row */}
                {showCampusInline && (
                  <div className="hidden lg:flex items-center gap-1.5 min-w-0">
                    {lockedWingCampusId ? (
                      <div className="h-[34px] inline-flex items-center px-2.5 text-xs border border-[#3B4FBF]/30 rounded-lg bg-[#F6F8FA] text-[#010440] font-semibold whitespace-nowrap truncate max-w-[220px]">
                        {data?.campuses?.[0]
                          ? `${data.campuses[0].code} — ${data.campuses[0].name}`
                          : user.campus
                            ? `${user.campus.code} — ${user.campus.name}`
                            : "Assigned Wing"}
                      </div>
                    ) : (
                      <select
                        aria-label="Filter campus"
                        value={campusId}
                        onChange={(e) => setCampusId(e.target.value)}
                        className="h-[34px] px-2.5 border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white text-[#010440] text-xs font-medium outline-none max-w-[210px]"
                      >
                        <option value="">All Campuses</option>
                        {(data?.campuses || []).map((c) => (
                          <option key={c.id} value={c.id}>
                            {c.code} — {c.name}
                          </option>
                        ))}
                      </select>
                    )}

                    {showIndividualSelect && (
                      <select
                        aria-label="Select teacher"
                        value={selectedFacultyId}
                        onChange={(e) => setSelectedFacultyId(e.target.value)}
                        className="h-[34px] px-2.5 border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white text-[#010440] text-xs font-semibold outline-none min-w-[200px] max-w-[270px]"
                      >
                        {(data?.faculty_options || []).map((f) => (
                          <option key={f.id} value={f.id}>
                            {f.faculty_code} — {f.name} ({f.home_campus_code || "NA"})
                          </option>
                        ))}
                      </select>
                    )}
                  </div>
                )}
              </div>

              <div className="flex items-center gap-1.5 shrink-0 ml-auto">
                {(showTeacherIdentity || (showIndividualSelect && Boolean(data?.selected_faculty))) && (
                  <button
                    type="button"
                    onClick={() =>
                      void runDownload(() =>
                        downloadTeacherReportPdf(
                          activeDateTo,
                          data?.selected_faculty?.faculty_code ||
                            user.faculty?.faculty_code ||
                            "REPORT",
                          canAllFaculty && data?.selected_faculty
                            ? data.selected_faculty.id
                            : undefined,
                          activeDateFrom,
                          activeDateTo
                        )
                      )
                    }
                    className="h-[34px] inline-flex items-center gap-1.5 px-2.5 rounded-lg bg-[#99A637] hover:bg-[#828e2b] text-[#010440] border-0 text-[11px] sm:text-xs font-bold whitespace-nowrap btn-tactile"
                  >
                    <FileText className="w-3.5 h-3.5 shrink-0" />
                    <span className="sm:hidden">PDF</span>
                    <span className="hidden sm:inline">Individual PDF</span>
                  </button>
                )}

                {canMasterPdf && (
                  <button
                    type="button"
                    onClick={() =>
                      void runDownload(() =>
                        downloadMasterReportPdf({
                          ...exportParams,
                          scope: "ALL",
                          facultyId: undefined,
                        })
                      )
                    }
                    className="h-[34px] inline-flex items-center gap-1.5 px-2.5 rounded-lg bg-[#3B4FBF] hover:bg-[#010440] text-white border-0 text-[11px] sm:text-xs font-semibold whitespace-nowrap shrink-0 btn-tactile"
                  >
                    <Download className="w-3.5 h-3.5 shrink-0" />
                    <span className="sm:hidden">PDF</span>
                    <span className="hidden sm:inline">Master PDF</span>
                  </button>
                )}

                {canExportExcel && (
                  <button
                    type="button"
                    onClick={() =>
                      void runDownload(() =>
                        downloadExcelExport(activeDateTo, activeDateFrom, activeDateTo, {
                          ...exportParams,
                          buildingId: oversightBuildingId > 0 ? oversightBuildingId : undefined,
                          buildingInchargeUserId: oversightBiUserId > 0 ? oversightBiUserId : undefined,
                        })
                      )
                    }
                    className="h-[34px] inline-flex items-center gap-1.5 px-2.5 rounded-lg bg-white hover:bg-[#F6F8FA] text-[#010440] border border-slate-200 hover:border-[#3B4FBF]/45 text-[11px] sm:text-xs font-semibold whitespace-nowrap shrink-0 btn-tactile"
                  >
                    <FileSpreadsheet className="w-3.5 h-3.5 text-[#495113] shrink-0" />
                    <span className="sm:hidden">Excel</span>
                    <span className="hidden sm:inline">Excel .xlsx</span>
                  </button>
                )}
              </div>
            </div>
          )}

          {/* Mobile/Tablet Teacher Picker (only when Individual mode active on <lg) */}
          {showIndividualSelect && (
            <div className="lg:hidden">
              <select
                aria-label="Select teacher"
                value={selectedFacultyId}
                onChange={(e) => setSelectedFacultyId(e.target.value)}
                className="w-full h-[34px] px-2.5 border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white text-[#010440] text-xs font-semibold outline-none"
              >
                {(data?.faculty_options || []).map((f) => (
                  <option key={f.id} value={f.id}>
                    {f.faculty_code} — {f.name} ({f.home_campus_code || "NA"})
                  </option>
                ))}
              </select>
            </div>
          )}

          {/* Row 2: Period + Date Range (Mobile 1 row on >=500px w/ Campus+Period selects, Desktop Pills + Inline Dates) */}
          <div
            className={`flex flex-col lg:flex-row lg:items-center lg:justify-between gap-2 ${
              showTopActionRow ? "pt-2 border-t border-slate-100" : ""
            }`}
          >
            {/* Mobile / Tablet (<lg): Campus + Period + From + To — 1 line on >=500px (e.g. 556px), 2×2 on narrow phones */}
            <div
              className={`lg:hidden grid gap-1.5 ${
                showCampusInline ? "grid-cols-2 min-[500px]:grid-cols-[1.1fr_0.85fr_1fr_1fr]" : "grid-cols-2 min-[500px]:grid-cols-[0.9fr_1fr_1fr]"
              }`}
            >
              {showCampusInline && (
                lockedWingCampusId ? (
                  <div className="h-[34px] inline-flex items-center px-2 text-[11px] border border-[#3B4FBF]/30 rounded-lg bg-[#F6F8FA] text-[#010440] font-semibold truncate">
                    {data?.campuses?.[0]?.code || user.campus?.code || "Wing"}
                  </div>
                ) : (
                  <select
                    aria-label="Filter campus"
                    value={campusId}
                    onChange={(e) => setCampusId(e.target.value)}
                    className="w-full min-w-0 h-[34px] px-2 border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white text-[#010440] text-xs font-medium outline-none"
                  >
                    <option value="">All Campuses</option>
                    {(data?.campuses || []).map((c) => (
                      <option key={c.id} value={c.id}>
                        {c.code} — {c.name}
                      </option>
                    ))}
                  </select>
                )
              )}

              <select
                aria-label="Report period"
                value={periodPreset}
                onChange={(e) => applyPreset(e.target.value as PeriodPreset)}
                className="w-full min-w-0 h-[34px] px-2 border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-[#F6F8FA] text-[#010440] text-xs font-semibold outline-none"
              >
                <option value="daily">Daily</option>
                <option value="weekly">Weekly</option>
                <option value="monthly">Monthly</option>
                <option value="custom">Custom</option>
              </select>

              <input
                type="date"
                aria-label="From Date"
                title="From Date"
                max={!canAllFaculty ? todayIst : undefined}
                value={dateFrom || data?.date_from || ""}
                onChange={(e) => {
                  setPeriodPreset("custom");
                  setDateFrom(canAllFaculty ? e.target.value : clampMaxDateYmd(e.target.value, todayIst));
                }}
                className="w-full min-w-0 h-[34px] px-2 border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white tabular-nums text-xs outline-none"
              />

              <input
                type="date"
                aria-label="To Date"
                title="To Date"
                max={!canAllFaculty ? todayIst : undefined}
                value={dateTo || data?.date_to || ""}
                onChange={(e) => {
                  setPeriodPreset("custom");
                  setDateTo(canAllFaculty ? e.target.value : clampMaxDateYmd(e.target.value, todayIst));
                }}
                className="w-full min-w-0 h-[34px] px-2 border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white tabular-nums text-xs outline-none"
              />
            </div>

            {/* Desktop (>=lg): Crisp Segmented Period Pills */}
            <div className="hidden lg:flex items-center gap-2 shrink-0">
              <span className="text-xs font-medium text-slate-600 whitespace-nowrap">Period</span>
              <div
                role="group"
                aria-label="Report period"
                className="inline-flex items-center p-0.5 rounded-lg bg-[#F6F8FA] border border-slate-200 h-[34px]"
              >
                {(["daily", "weekly", "monthly", "custom"] as PeriodPreset[]).map((p) => (
                  <button
                    key={p}
                    type="button"
                    onClick={() => applyPreset(p)}
                    className={`px-3 h-full rounded-md text-xs font-semibold capitalize whitespace-nowrap btn-tactile ${
                      periodPreset === p
                        ? "bg-[#3B4FBF] text-white"
                        : "text-[#010440] hover:bg-white"
                    }`}
                  >
                    {p}
                  </button>
                ))}
              </div>
            </div>

            {/* Desktop (>=lg): Inline Date Range (auto-refreshes immediately on change) */}
            <div className="hidden lg:flex items-center gap-2 shrink-0">
              <CalendarRange className="w-3.5 h-3.5 text-slate-500 shrink-0" />
              <label className="inline-flex items-center gap-1.5">
                <span className="text-xs font-medium text-slate-600 whitespace-nowrap">From</span>
                <input
                  type="date"
                  aria-label="From Date"
                  max={!canAllFaculty ? todayIst : undefined}
                  value={dateFrom || data?.date_from || ""}
                  onChange={(e) => {
                    setPeriodPreset("custom");
                    setDateFrom(canAllFaculty ? e.target.value : clampMaxDateYmd(e.target.value, todayIst));
                  }}
                  className="w-[132px] h-[34px] px-2 border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white tabular-nums text-xs outline-none"
                />
              </label>
              <span className="text-slate-500">—</span>
              <label className="inline-flex items-center gap-1.5">
                <span className="text-xs font-medium text-slate-600 whitespace-nowrap">To</span>
                <input
                  type="date"
                  aria-label="To Date"
                  max={!canAllFaculty ? todayIst : undefined}
                  value={dateTo || data?.date_to || ""}
                  onChange={(e) => {
                    setPeriodPreset("custom");
                    setDateTo(canAllFaculty ? e.target.value : clampMaxDateYmd(e.target.value, todayIst));
                  }}
                  className="w-[132px] h-[34px] px-2 border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white tabular-nums text-xs outline-none"
                />
              </label>
            </div>
          </div>
        </div>

        {(loading || floorOversightLoading) && (
          <div
            className="h-0.5 w-full bg-[#EEF2FF] overflow-hidden"
            aria-live="polite"
            aria-label="Updating report"
          >
            <div className="h-full w-1/3 bg-[#3B4FBF] animate-pulse" />
          </div>
        )}
      </div>

      {error && (
        <div role="alert" className="p-3 rounded-md bg-rose-50 border border-rose-200 text-xs font-semibold text-rose-800">
          {error}
        </div>
      )}

      {loading && !data && !isPureOversightMode ? (
        <LoadingState label="Building visual and tabular reports" compact />
      ) : (
        ((data && k) || isPureOversightMode) && (
          <>
            {/* Headline KPI Grid */}
            {!isPureOversightMode && k && (
            <div className="grid grid-cols-2 sm:grid-cols-3 xl:grid-cols-6 gap-2.5 tabular-nums">
              <div className="card-clean rounded-xl p-3 bg-white">
                <div className="text-xs font-medium text-slate-600">Scope</div>
                <div className="text-lg font-semibold text-[#010440] mt-0.5">
                  {k.faculty_count} Faculty
                </div>
                <div className="text-[11px] text-slate-600">{k.total_tasks} total slots</div>
              </div>
              <div className="card-clean rounded-xl p-3 bg-white">
                <div className="text-xs font-medium text-slate-600">Scheduled</div>
                <div className="text-lg font-semibold text-[#010440] mt-0.5">
                  {formatDurationMinutes(k.scheduled_minutes ?? Math.round(k.scheduled_hours * 60))}
                </div>
                <div className="text-[11px] text-slate-600">{k.offline_classes} classes</div>
              </div>
              <div className="card-clean rounded-xl p-3 bg-white">
                <div className="text-xs font-medium text-slate-600 flex items-center gap-1.5">
                  <span className="w-1.5 h-1.5 rounded-full bg-[#3B4FBF]" /> Credited
                </div>
                <div className="text-lg font-semibold text-[#010440] mt-0.5">
                  {formatDurationMinutes(k.credited_minutes ?? Math.round(k.credited_hours * 60))}
                </div>
                <div className="text-[11px] text-slate-600">
                  {k.duty_attainment_pct}% · {k.late_arrivals_count || 0} late
                </div>
              </div>
              <div className="card-clean rounded-xl p-3 bg-white">
                <div className="text-xs font-medium text-slate-600 flex items-center gap-1.5">
                  <span className="w-1.5 h-1.5 rounded-full bg-[#99A637]" /> Classes Held
                </div>
                <div className="text-lg font-semibold text-[#010440] mt-0.5">
                  {k.held_tasks} / {k.total_tasks}
                </div>
                <div className="text-[11px] text-slate-700 font-medium">
                  {k.held_rate_pct}% verified
                </div>
              </div>
              <div className="card-clean rounded-xl p-3 bg-white">
                <div className="text-xs font-medium text-slate-600">EOD Logs</div>
                <div className="text-lg font-semibold text-[#010440] mt-0.5">
                  {k.eod_submitted_count} / {k.offline_classes}
                </div>
                <div className="text-[11px] text-slate-600">{k.eod_coverage_pct}% logged</div>
              </div>
              <div className="card-clean rounded-xl p-3 bg-white">
                <div className="text-xs font-medium text-slate-600">Governance</div>
                <div className="text-lg font-semibold text-[#010440] mt-0.5">
                  {k.notices_total}N · {k.resolutions_total}R
                </div>
                <div className="text-[11px] text-slate-600">
                  {k.resolutions_pending} pending · {k.clash_count} clashes
                  {(k.staff_leaves_count ?? 0) > 0 ? ` · ${k.staff_leaves_count} leaves` : ""}
                </div>
              </div>
            </div>
            )}

            {/* Organized Sub-Tabs: Visual Charts vs Tabular Views */}
            <div className="card-clean rounded-xl overflow-hidden bg-white">
              <ResponsiveTabs
                variant="underline"
                activeId={currentTab}
                onChange={setActiveTab}
                items={tabOptions}
              />

              <div className="p-3.5 sm:p-4 space-y-4">
                {currentTab === "floor_building" ? (
                  floorOversightLoading && !floorOversight ? (
                    <LoadingState
                      label={
                        isPureFloorOversight
                          ? "Computing Floor Submission and Error Report"
                          : "Computing Building and Floor Oversight Report"
                      }
                      compact
                    />
                  ) : floorOversight ? (
                    <FloorBuildingOversightView
                      report={floorOversight}
                      selectedBuildingId={oversightBuildingId}
                      onSelectBuildingId={setOversightBuildingId}
                      selectedFloorUserId={oversightFloorUserId}
                      onSelectFloorUserId={setOversightFloorUserId}
                      selectedBuildingInchargeId={oversightBiUserId}
                      onSelectBuildingInchargeId={setOversightBiUserId}
                      campusId={campusId}
                      dateFrom={activeDateFrom}
                      dateTo={activeDateTo}
                      canExportExcel={canExportExcel}
                      canIssueNotices={Boolean(user?.is_super_admin || user?.role === "ADMIN_HEAD" || user?.role === "ACADEMIC_HEAD")}
                      canWarnBuildingIncharges={Boolean(user?.is_super_admin || user?.role === "ADMIN_HEAD" || user?.role === "ACADEMIC_HEAD")}
                      onWarningIssued={() => void loadFloorOversight()}
                    />
                  ) : (
                    <div className="p-6 text-center text-xs text-slate-600">
                      {isPureFloorOversight
                        ? "Select a period to view your floor submission and error breakdown."
                        : "Select a period to inspect Building & Floor oversight data."}
                    </div>
                  )
                ) : !data || !k ? null : currentTab === "late_flags" ? (
                  data.punctuality_governance ? (
                    <div className="space-y-3">
                      <div className="flex justify-end">
                        <button
                          type="button"
                          onClick={() =>
                            void runDownload(() => downloadReportCsv("late_flags", exportParams))
                          }
                          className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-[#010440] hover:bg-[#3B4FBF] text-white border-0 text-xs font-semibold whitespace-nowrap shrink-0 btn-tactile"
                        >
                          <Download className="w-3.5 h-3.5" />
                          Export Late Flags CSV
                        </button>
                      </div>
                      <AdminPunctualityFlagsPanel
                        governance={data.punctuality_governance}
                        facultyOptions={data.faculty_options || []}
                        canEditSettings={Boolean(user && (user.is_super_admin || user.role === "ADMIN_HEAD"))}
                        onReload={loadReport}
                      />
                    </div>
                  ) : null
                ) : currentTab === "visuals" ? (
                  <div className="space-y-4">
                    {/* Row 1: Compliance Ring Gauges + Two Multi-Segment Circle Pie Charts */}
                    <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4">
                      <div className="card-clean rounded-xl p-4 bg-white space-y-2">
                        <h3 className="text-[13px] font-semibold text-[#010440] flex items-center gap-1.5">
                          <CheckCircle2 className="w-3.5 h-3.5 text-slate-600" strokeWidth={1.6} />
                          Rate Gauges
                        </h3>
                        <div className="divide-y divide-slate-200/70">
                          <DonutMetric
                            pct={k.held_rate_pct}
                            label="Attendance Held Rate"
                            sub={`${k.held_tasks} held / ${k.total_tasks} slots`}
                            color="#99A637"
                          />
                          <DonutMetric
                            pct={k.duty_attainment_pct}
                            label="Credit Attainment"
                            sub={`${formatDurationMinutes(
                              k.credited_minutes ?? Math.round(k.credited_hours * 60)
                            )} cred / ${formatDurationMinutes(
                              k.scheduled_minutes ?? Math.round(k.scheduled_hours * 60)
                            )} sched`}
                            color="#3B4FBF"
                          />
                          <DonutMetric
                            pct={k.eod_coverage_pct}
                            label="EOD Syllabus Coverage"
                            sub={`${k.eod_submitted_count} logged / ${k.offline_classes} classes`}
                            color="#010440"
                          />
                        </div>
                      </div>

                      <MultiSegmentDonut
                        title="Attendance Status"
                        centerValue={String(k.total_tasks)}
                        centerLabel="Total Slots"
                        segments={data.visual_series.status_breakdown.map((s) => ({
                          label: s.label,
                          value: s.count,
                          pct: s.pct,
                        }))}
                      />

                      <MultiSegmentDonut
                        title="Work-Type Split"
                        centerValue={formatDurationMinutes(
                          k.scheduled_minutes ?? Math.round(k.scheduled_hours * 60)
                        )}
                        centerLabel="Scheduled"
                        segments={data.visual_series.task_type_breakdown.map((t) => ({
                          label: t.label,
                          value: t.hours,
                          pct: t.pct,
                        }))}
                      />
                    </div>

                    {/* Row 2: Multi-Series SVG Trend Line Chart */}
                    <SvgHoursLineChart
                      title={`Duty Duration Trend (${periodPreset.charAt(0).toUpperCase() + periodPreset.slice(1)})`}
                      points={linePoints}
                    />

                    {/* Row 3: Bar Charts (Work-Type Bars + Campus Comparison Bars + Subject Load & Punctuality) */}
                    <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                      <div className="card-clean rounded-xl p-4 bg-white space-y-3">
                        <h3 className="text-[13px] font-semibold text-[#010440] flex items-center gap-1.5">
                          <BarChart3 className="w-3.5 h-3.5 text-slate-600" strokeWidth={1.6} />
                          Work-Type Load
                        </h3>
                        <div className="space-y-2.5 tabular-nums">
                          {data.visual_series.task_type_breakdown.map((item) => (
                            <div key={item.task_type} className="space-y-1">
                              <div className="flex items-center justify-between gap-2 text-xs">
                                <span className="font-semibold text-[#010440] cell-2line min-w-0">
                                  {item.label}
                                </span>
                                <span className="font-mono text-[#3B4FBF] font-semibold shrink-0">
                                  {formatDurationMinutes(item.minutes)} ({item.pct}%)
                                </span>
                              </div>
                              <div className="h-2 rounded-full overflow-hidden bg-[#F6F8FA] border border-slate-200">
                                <div
                                  className="h-full bg-[#3B4FBF]"
                                  style={{ width: `${Math.max(3, item.pct)}%` }}
                                />
                              </div>
                            </div>
                          ))}
                        </div>
                      </div>

                      <div className="card-clean rounded-xl p-4 bg-white space-y-3">
                        <h3 className="text-[13px] font-semibold text-[#010440] flex items-center gap-1.5">
                          <Building2 className="w-3.5 h-3.5 text-slate-600" strokeWidth={1.6} />
                          Campus Duty Comparison
                        </h3>
                        <div className="space-y-2.5 tabular-nums">
                          {data.visual_series.campus_comparison.map((c) => (
                            <div key={c.campus_code} className="space-y-1">
                              <div className="flex items-center justify-between gap-2 text-xs">
                                <span className="font-semibold text-[#010440] cell-2line min-w-0">
                                  {c.campus_code} ({c.faculty_count} fac · {c.tasks_count} slots)
                                </span>
                                <span className="font-mono text-[#3B4FBF] font-semibold shrink-0">
                                  {formatDurationHours(c.scheduled_hours)} /{" "}
                                  {formatDurationHours(c.credit_hours)} cred
                                </span>
                              </div>
                              <div className="h-2 rounded-full overflow-hidden bg-[#F6F8FA] border border-slate-200">
                                <div
                                  className="h-full bg-[#010440]"
                                  style={{
                                    width: `${Math.max(3, (c.scheduled_hours / maxCampusHrs) * 100)}%`,
                                  }}
                                />
                              </div>
                            </div>
                          ))}
                        </div>

                        {data.scope === "ALL" && (
                          <div className="pt-2 border-t border-slate-200/60 grid grid-cols-2 sm:grid-cols-3 gap-1.5 tabular-nums">
                            {data.visual_series.compliance_buckets.map((b) => (
                              <div
                                key={b.key}
                                className="p-2 rounded-md border border-slate-200 bg-[#F6F8FA]"
                              >
                                <div className="flex items-center gap-1.5 text-[11px] font-medium text-slate-700">
                                  <span
                                    className={`w-1.5 h-1.5 rounded-full shrink-0 ${
                                      b.key === "COMPLIANT"
                                        ? "bg-[#99A637]"
                                        : b.key === "CLASH"
                                          ? "bg-rose-600"
                                          : b.key === "ON_LEAVE"
                                            ? "bg-amber-500"
                                            : "bg-slate-400"
                                    }`}
                                  />
                                  <span className="cell-2line">{b.bucket}</span>
                                </div>
                                <div className="text-sm font-semibold text-[#010440] mt-0.5">{b.count}</div>
                              </div>
                            ))}
                          </div>
                        )}
                      </div>
                    </div>

                    {/* Row 4: Subject-Wise Load Bars + Punctuality & Proxy Quick Summary */}
                    {(data.visual_series.subject_breakdown?.length || 0) > 0 && (
                      <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                        <div className="card-clean rounded-xl p-4 bg-white space-y-3">
                          <h3 className="text-[13px] font-semibold text-[#010440] flex items-center gap-1.5">
                            <BarChart3 className="w-3.5 h-3.5 text-slate-600" strokeWidth={1.6} />
                            Subject Delivery Load
                          </h3>
                          <div className="space-y-2 tabular-nums">
                            {(data.visual_series.subject_breakdown || []).slice(0, 7).map((sub) => (
                              <div key={sub.subject} className="space-y-1">
                                <div className="flex items-center justify-between gap-2 text-xs">
                                  <span className="font-semibold text-[#010440] truncate">
                                    {sub.subject} ({sub.held_count}/{sub.tasks_count} held)
                                  </span>
                                  <span className="font-mono text-[#3B4FBF] font-semibold shrink-0">
                                    {formatDurationMinutes(sub.scheduled_minutes)} ({sub.share_pct}%)
                                  </span>
                                </div>
                                <div className="h-2 rounded-full overflow-hidden bg-[#F6F8FA] border border-slate-200">
                                  <div
                                    className="h-full bg-[#99A637]"
                                    style={{ width: `${Math.max(3, sub.share_pct)}%` }}
                                  />
                                </div>
                              </div>
                            ))}
                          </div>
                        </div>

                        <div className="card-clean rounded-xl p-4 bg-white space-y-3">
                          <h3 className="text-[13px] font-semibold text-[#010440] flex items-center gap-1.5">
                            <TrendingUp className="w-3.5 h-3.5 text-slate-600" strokeWidth={1.6} />
                            Punctuality &amp; Proxy (Under 1h in Minutes)
                          </h3>
                          <div className="grid grid-cols-3 gap-2 text-xs tabular-nums">
                            <div className="p-3 rounded-md bg-[#F6F8FA] border border-slate-200">
                              <div className="text-xs font-medium text-slate-700 flex items-center gap-1.5">
                                <span className="w-1.5 h-1.5 rounded-full bg-rose-600" /> Late Arrivals
                              </div>
                              <div className="text-lg font-semibold text-[#010440] mt-0.5">
                                {k.late_arrivals_count ?? 0}
                              </div>
                              <div className="text-[11px] text-slate-600">Logged slots</div>
                            </div>
                            <div className="p-3 rounded-md bg-[#F6F8FA] border border-slate-200">
                              <div className="text-xs font-medium text-slate-700 flex items-center gap-1.5">
                                <span className="w-1.5 h-1.5 rounded-full bg-[#3B4FBF]" /> Avg Late
                              </div>
                              <div className="text-lg font-semibold text-[#010440] mt-0.5">
                                {formatDurationMinutes(k.avg_late_minutes ?? 0)}
                              </div>
                              <div className="text-[11px] text-slate-600">Minutes under 1h</div>
                            </div>
                            <div className="p-3 rounded-md bg-[#F6F8FA] border border-slate-200">
                              <div className="text-xs font-medium text-slate-700 flex items-center gap-1.5">
                                <span className="w-1.5 h-1.5 rounded-full bg-[#99A637]" /> Proxy / Sub
                              </div>
                              <div className="text-lg font-semibold text-[#010440] mt-0.5">
                                {k.substitute_classes_count ?? 0}
                              </div>
                              <div className="text-[11px] text-slate-600">Substitute classes</div>
                            </div>
                          </div>
                        </div>
                      </div>
                    )}
                  </div>
                ) : (
                  <div className="space-y-3">
                    {/* Search + Export Row for Tabular Modes */}
                    <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                      <div className="relative flex-1">
                        <Search className="w-3.5 h-3.5 text-slate-500 absolute left-3 top-2.5" strokeWidth={1.6} />
                        <input
                          type="text"
                          value={tableSearch}
                          onChange={(e) => setTableSearch(e.target.value)}
                          placeholder="Search rows in this table"
                          className="w-full pl-8 pr-3 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-md bg-[#F6F8FA] focus:bg-white focus:outline-none"
                        />
                      </div>

                      <div className="flex flex-wrap items-center gap-1.5">
                        {currentTab === "all_faculty" && (
                          <select
                            value={facultyComplianceFilter}
                            onChange={(e) =>
                              setFacultyComplianceFilter(
                                e.target.value as typeof facultyComplianceFilter
                              )
                            }
                            className="px-2.5 py-1.5 text-xs border border-slate-200 rounded-lg bg-white font-semibold"
                          >
                            <option value="ALL">All Statuses</option>
                            <option value="COMPLIANT">Compliant</option>
                            <option value="NO_TASKS">No Classes</option>
                            <option value="ON_LEAVE">On Leave</option>
                            <option value="CLASH">Clash Flagged</option>
                            <option value="EXEMPT">Exempt / HOD</option>
                          </select>
                        )}

                    {currentTab === "staff_leaves" && (
                          <>
                            <select
                              value={leaveRoleFilter}
                              onChange={(e) => setLeaveRoleFilter(e.target.value)}
                              className="px-2.5 py-1.5 text-xs border border-slate-200 rounded-lg bg-white font-semibold"
                            >
                              <option value="ALL">All Roles</option>
                              <option value="TEACHER">Teacher / Faculty</option>
                              <option value="FLOOR_INCHARGE">Floor Person</option>
                              <option value="SCHEDULER">Scheduler</option>
                              <option value="BUILDING_INCHARGE">Building Incharge</option>
                            </select>
                            <select
                              value={leaveCoverageFilter}
                              onChange={(e) => setLeaveCoverageFilter(e.target.value)}
                              className="px-2.5 py-1.5 text-xs border border-slate-200 rounded-lg bg-white font-semibold"
                            >
                              <option value="ALL">All Coverage</option>
                              <option value="COVERED">Covered</option>
                              <option value="PARTIAL">Partial</option>
                              <option value="UNCOVERED">Uncovered</option>
                            </select>
                          </>
                        )}

                        {currentTab === "batch_planned_vs_taken" && (
                          <select
                            value={effectiveLectureBatch}
                            onChange={(e) => {
                              setSelectedLectureBatch(e.target.value);
                              setExpandedLectureGroupKey(null);
                            }}
                            className="px-2.5 py-1.5 text-xs border border-slate-200 rounded-lg bg-white font-semibold"
                          >
                            <option value="ALL">All Batches ({availableLectureBatches.length})</option>
                            {availableLectureBatches.map((b) => (
                              <option key={b} value={b}>
                                {b}
                              </option>
                            ))}
                          </select>
                        )}

                        {currentTab === "daily_dpr_compliance" && (
                          <>
                            <select
                              value={effectiveComplianceDate}
                              onChange={(e) => setComplianceDateFilter(e.target.value)}
                              className="px-2.5 py-1.5 text-xs border border-slate-200 rounded-lg bg-white font-semibold font-mono"
                            >
                              <option value="ALL">All Days ({availableComplianceDates.length})</option>
                              {availableComplianceDates.map((d) => (
                                <option key={d} value={d}>
                                  {d}
                                </option>
                              ))}
                            </select>
                            <select
                              value={complianceBucketFilter}
                              onChange={(e) =>
                                setComplianceBucketFilter(
                                  e.target.value as typeof complianceBucketFilter
                                )
                              }
                              className="px-2.5 py-1.5 text-xs border border-slate-200 rounded-lg bg-white font-semibold"
                            >
                              <option value="ALL">All Statuses</option>
                              <option value="ON_TIME_FILLED">On Time Filled</option>
                              <option value="LATE_FILLED">Late Filled</option>
                              <option value="PARTIAL">Some Entries Filled</option>
                              <option value="NOT_FILLED">Not Filled at All</option>
                              <option value="ON_LEAVE">On Leave</option>
                            </select>
                          </>
                        )}

                        {currentTab === "dsp_tracking" && (
                          <select
                            value={effectiveDspBatch}
                            onChange={(e) => setDspBatchFilter(e.target.value)}
                            className="px-2.5 py-1.5 text-xs border border-slate-200 rounded-lg bg-white font-semibold"
                          >
                            <option value="ALL">All Batches ({dspBatchesList.length})</option>
                            {dspBatchesList.map((b) => (
                              <option key={b} value={b}>
                                {b}
                              </option>
                            ))}
                          </select>
                        )}

                        <button
                          type="button"
                          onClick={() =>
                            void runDownload(() =>
                              currentTab === "question_papers"
                                ? downloadQuestionPaperCsv({
                                    dateFrom: exportParams.dateFrom,
                                    dateTo: exportParams.dateTo,
                                    campusId: exportParams.campusId,
                                    facultyId: exportParams.facultyId,
                                  })
                                : downloadReportCsv(
                                    currentTab === "dsp_tracking"
                                      ? "dsp_weekly_pace"
                                      : currentTab === "holidays"
                                      ? "holiday_leave_summary"
                                      : currentTab,
                                    {
                                      ...exportParams,
                                      ...(currentTab === "batch_planned_vs_taken" &&
                                      effectiveLectureBatch !== "ALL"
                                        ? { batchDisplay: effectiveLectureBatch }
                                        : {}),
                                      ...(currentTab === "daily_dpr_compliance"
                                        ? {
                                            ...(effectiveComplianceDate !== "ALL"
                                              ? { complianceDate: effectiveComplianceDate }
                                              : {}),
                                            ...(complianceBucketFilter !== "ALL"
                                              ? { bucket: complianceBucketFilter }
                                              : {}),
                                          }
                                        : {}),
                                    }
                                  )
                            )
                          }
                          className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-[#010440] hover:bg-[#3B4FBF] text-white border-0 text-xs font-semibold whitespace-nowrap shrink-0 btn-tactile"
                        >
                          <Download className="w-3.5 h-3.5" />
                          Export CSV
                        </button>
                      </div>
                    </div>

                    {currentTab === "all_faculty" && (
                      <div className="overflow-x-auto ocs-scroll border border-slate-200 rounded-lg">
                        <table className="w-full min-w-[680px] lg:min-w-0 text-xs text-left tabular-nums">
                          <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                            <tr>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Faculty</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">EMP</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Campus / Dept</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Held / Slots</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Sched / Cred</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Norm</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Leave / Sub</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">EOD</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Notices</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Status</th>
                              {canSwitchScope && <th scope="col" className="px-3 py-2 whitespace-nowrap">Action</th>}
                            </tr>
                          </thead>
                          <tbody className="divide-y divide-[#CCD3D9]/60">
                            {filteredFacultyRows.slice(0, 120).map((r) => (
                              <tr key={r.faculty_id} className="hover:bg-[#F6F8FA]">
                                <td className="px-3 py-2">
                                  <div className="cell-2line max-w-[240px]">
                                    <span className="font-mono font-bold text-[#3B4FBF]">
                                      {r.faculty_code}
                                    </span>{" "}
                                    <span className="font-semibold text-[#010440]">{r.name}</span>
                                  </div>
                                </td>
                                <td className="px-3 py-2 font-mono whitespace-nowrap">{r.emp_code || "—"}</td>
                                <td className="px-3 py-2">
                                  <div className="cell-2line max-w-[210px]">
                                    {r.home_campus_code} · {r.department}
                                  </div>
                                </td>
                                <td className="px-3 py-2 whitespace-nowrap">
                                  {r.held_count} / {r.tasks_count}
                                </td>
                                <td className="px-3 py-2 font-semibold whitespace-nowrap">
                                  {formatDurationHours(r.scheduled_hours)} /{" "}
                                  {formatDurationHours(r.credited_hours)}
                                </td>
                                <td className="px-3 py-2 whitespace-nowrap">
                                  {formatDurationHours(r.norm_hours)}
                                </td>
                                <td className="px-3 py-2 text-[11px] whitespace-nowrap">
                                  {(r.approved_leave_days ?? 0) > 0 && (
                                    <div className="text-amber-900 font-semibold">
                                      {r.approved_leave_days}L{" "}
                                      {r.leave_dates_summary ? `(${r.leave_dates_summary})` : ""}
                                    </div>
                                  )}
                                  {(r.covered_in_count ?? 0) > 0 && (
                                    <div className="text-[#3B4FBF] font-semibold">
                                      +{r.covered_in_count} covered
                                    </div>
                                  )}
                                  {(r.approved_leave_days ?? 0) === 0 && (r.covered_in_count ?? 0) === 0 && (
                                    <span className="text-slate-500">—</span>
                                  )}
                                </td>
                                <td className="px-3 py-2 whitespace-nowrap">{r.eod_count}</td>
                                <td className="px-3 py-2 whitespace-nowrap font-mono">
                                  {(r.notices_count ?? 0) > 0 ? (
                                    <span className="px-1.5 py-0.5 rounded-md bg-[#EEF2FF] border border-[#3B4FBF]/30 text-[#010440] text-[10px] font-bold">
                                      {r.notices_count}
                                    </span>
                                  ) : (
                                    <span className="text-slate-500">0</span>
                                  )}
                                </td>
                                <td className="px-3 py-2 whitespace-nowrap">
                                  <span
                                    className={`px-2 py-0.5 rounded-lg border text-[10px] font-bold whitespace-nowrap ${
                                      r.compliance_status === "ON_LEAVE"
                                        ? "bg-amber-50 border-amber-300 text-amber-900"
                                        : r.compliance_status === "CLASH"
                                          ? "bg-rose-50 border-rose-200 text-rose-800"
                                          : r.compliance_status === "NO_TASKS"
                                            ? "bg-slate-50 border-slate-200 text-slate-700"
                                            : "border-slate-200"
                                    }`}
                                  >
                                    {r.compliance_status === "ON_LEAVE"
                                      ? "ON LEAVE"
                                      : r.compliance_status === "NO_TASKS"
                                        ? "NO CLASSES"
                                        : r.compliance_status}
                                  </span>
                                </td>
                                {canSwitchScope && (
                                  <td className="px-3 py-2 whitespace-nowrap">
                                    <button
                                      type="button"
                                      onClick={() => {
                                        setSelectedFacultyId(String(r.faculty_id));
                                        setScope("INDIVIDUAL");
                                        setActiveTab("visuals");
                                      }}
                                      className="px-3 py-1 rounded-lg bg-[#3B4FBF] hover:bg-[#010440] text-white border-0 text-xs font-semibold whitespace-nowrap shrink-0 btn-tactile"
                                    >
                                      Individual
                                    </button>
                                  </td>
                                )}
                              </tr>
                            ))}
                          </tbody>
                        </table>
                      </div>
                    )}

                    {currentTab === "daily" && (
                      <div className="overflow-x-auto ocs-scroll border border-slate-200 rounded-lg">
                        <table className="w-full min-w-[620px] lg:min-w-0 text-xs text-left tabular-nums">
                          <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                            <tr>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Date</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Faculty</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Campus / Room</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Work Type</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Scheduled</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Actual In–Out</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Status</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Credit</th>
                            </tr>
                          </thead>
                          <tbody className="divide-y divide-[#CCD3D9]/60">
                            {filteredDailyRows.slice(0, 150).map((r) => {
                              const lateInfo = formatLateArrival(
                                r.time_slot.split("–")[0],
                                r.actual_in
                              );
                              return (
                                <tr
                                  key={r.task_id}
                                  className={r.faculty_on_leave ? "bg-amber-50/40 hover:bg-amber-50/70" : "hover:bg-[#F6F8FA]"}
                                >
                                  <td className="px-3 py-2 font-mono whitespace-nowrap">
                                    {r.date} ({r.day})
                                  </td>
                                  <td className="px-3 py-2">
                                    <div className="cell-2line max-w-[220px]">
                                      <span className="font-mono font-bold text-[#3B4FBF]">
                                        {r.faculty_code}
                                      </span>{" "}
                                      {r.faculty_name}
                                    </div>
                                    {r.is_substitute_duty && (
                                      <span className="inline-block mt-0.5 px-1.5 py-0.5 rounded bg-[#99A637]/25 text-[#010440] text-[10px] font-bold">
                                        Substitute Duty
                                      </span>
                                    )}
                                  </td>
                                  <td className="px-3 py-2">
                                    <div className="cell-2line max-w-[160px]">
                                      {r.campus_code} · {r.room_no}
                                    </div>
                                  </td>
                                  <td className="px-3 py-2 whitespace-nowrap">{r.task_type}</td>
                                  <td className="px-3 py-2 font-mono whitespace-nowrap">{r.time_slot}</td>
                                  <td className="px-3 py-2 font-mono whitespace-nowrap">
                                    <div>
                                      {r.actual_in || "—"} – {r.actual_out || "—"}
                                    </div>
                                    {lateInfo.lateMinutes > 0 && (
                                      <div className="text-[10px] font-bold text-rose-700">
                                        {lateInfo.label}
                                      </div>
                                    )}
                                  </td>
                                  <td className="px-3 py-2 whitespace-nowrap">
                                    <span
                                      className={`px-2 py-0.5 rounded-lg border text-[10px] font-bold whitespace-nowrap ${
                                        r.log_status === "CHHUTTI" || r.faculty_on_leave
                                          ? "bg-amber-50 border-amber-300 text-amber-900"
                                          : "border-slate-200 bg-[#F6F8FA]"
                                      }`}
                                    >
                                      {r.log_status === "NAHI_HUA"
                                        ? "NOT ATTENDED"
                                        : r.log_status === "CHHUTTI"
                                        ? "ON LEAVE"
                                        : r.log_status}
                                    </span>
                                    {r.coverage_note && (
                                      <div className="text-[10px] text-slate-700 mt-0.5">{r.coverage_note}</div>
                                    )}
                                  </td>
                                  <td className="px-3 py-2 font-mono font-bold text-[#3B4FBF] whitespace-nowrap">
                                    {formatDurationMinutes(r.credited_minutes)} /{" "}
                                    {formatDurationMinutes(r.scheduled_minutes)}
                                  </td>
                                </tr>
                              );
                            })}
                          </tbody>
                        </table>
                      </div>
                    )}

                    {currentTab === "weekly" && (
                      <div className="overflow-x-auto ocs-scroll border border-slate-200 rounded-lg">
                        <table className="w-full min-w-[600px] lg:min-w-0 text-xs text-left tabular-nums">
                          <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                            <tr>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Week Cycle (Mon–Sun)</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Days</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Held / Tasks</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">EOD</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Scheduled</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Credited</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Compliance</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Window</th>
                            </tr>
                          </thead>
                          <tbody className="divide-y divide-[#CCD3D9]/60">
                            {filteredWeeklyRows.map((w) => (
                              <tr key={w.week_start} className="hover:bg-[#F6F8FA]">
                                <td className="px-3 py-2 font-bold text-[#010440] whitespace-nowrap">
                                  {w.week_label}
                                </td>
                                <td className="px-3 py-2 whitespace-nowrap">{w.days_count}</td>
                                <td className="px-3 py-2 whitespace-nowrap">
                                  {w.held_count} / {w.tasks_count}
                                </td>
                                <td className="px-3 py-2 whitespace-nowrap">{w.eod_count}</td>
                                <td className="px-3 py-2 whitespace-nowrap">
                                  {formatDurationHours(w.scheduled_hours)}
                                </td>
                                <td className="px-3 py-2 font-bold text-[#3B4FBF] whitespace-nowrap">
                                  {formatDurationHours(w.credited_hours)}
                                </td>
                                <td className="px-3 py-2 font-mono whitespace-nowrap">{w.compliance_pct}%</td>
                                <td className="px-3 py-2 whitespace-nowrap">{w.window_status}</td>
                              </tr>
                            ))}
                          </tbody>
                        </table>
                      </div>
                    )}

                    {currentTab === "monthly" && (
                      <div className="overflow-x-auto ocs-scroll border border-slate-200 rounded-lg">
                        <table className="w-full min-w-[600px] lg:min-w-0 text-xs text-left tabular-nums">
                          <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                            <tr>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Month</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Active Days</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Held / Tasks</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">EOD Logs</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Scheduled</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Credited</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Compliance %</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Notices / Res</th>
                            </tr>
                          </thead>
                          <tbody className="divide-y divide-[#CCD3D9]/60">
                            {filteredMonthlyRows.map((row) => (
                              <tr key={row.period_key} className="hover:bg-[#F6F8FA]">
                                <td className="px-3 py-2 font-bold text-[#010440] whitespace-nowrap">
                                  {row.period_label}
                                </td>
                                <td className="px-3 py-2 whitespace-nowrap">{row.days_count}</td>
                                <td className="px-3 py-2 whitespace-nowrap">
                                  {row.held_count} / {row.tasks_count}
                                </td>
                                <td className="px-3 py-2 whitespace-nowrap">{row.eod_count}</td>
                                <td className="px-3 py-2 whitespace-nowrap">
                                  {formatDurationHours(row.scheduled_hours)}
                                </td>
                                <td className="px-3 py-2 font-bold text-[#3B4FBF] whitespace-nowrap">
                                  {formatDurationHours(row.credited_hours)}
                                </td>
                                <td className="px-3 py-2 font-mono whitespace-nowrap">{row.compliance_pct}%</td>
                                <td className="px-3 py-2 whitespace-nowrap">
                                  {row.notices_count}N · {row.resolutions_count}R
                                </td>
                              </tr>
                            ))}
                          </tbody>
                        </table>
                      </div>
                    )}

                    {currentTab === "subject_summary" && (
                      <div className="overflow-x-auto ocs-scroll border border-slate-200 rounded-lg">
                        <table className="w-full min-w-[600px] lg:min-w-0 text-xs text-left tabular-nums">
                          <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                            <tr>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Subject</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Faculty</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Batches</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Held / Tasks</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Scheduled</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Credited</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">EOD %</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Attainment</th>
                            </tr>
                          </thead>
                          <tbody className="divide-y divide-[#CCD3D9]/60">
                            {filteredSubjectRows.map((sub) => (
                              <tr key={sub.subject} className="hover:bg-[#F6F8FA]">
                                <td className="px-3 py-2 font-bold text-[#010440]">
                                  <div className="cell-2line max-w-[220px]">{sub.subject}</div>
                                </td>
                                <td className="px-3 py-2 whitespace-nowrap">{sub.faculty_count}</td>
                                <td className="px-3 py-2 whitespace-nowrap">{sub.batches_count}</td>
                                <td className="px-3 py-2 whitespace-nowrap">
                                  {sub.held_count} / {sub.tasks_count}
                                </td>
                                <td className="px-3 py-2 font-mono whitespace-nowrap">
                                  {formatDurationMinutes(sub.scheduled_minutes)}
                                </td>
                                <td className="px-3 py-2 font-mono font-bold text-[#3B4FBF] whitespace-nowrap">
                                  {formatDurationMinutes(sub.credited_minutes)}
                                </td>
                                <td className="px-3 py-2 font-mono whitespace-nowrap">{sub.eod_coverage_pct}%</td>
                                <td className="px-3 py-2 font-mono font-bold whitespace-nowrap">{sub.attainment_pct}%</td>
                              </tr>
                            ))}
                          </tbody>
                        </table>
                      </div>
                    )}

                    {currentTab === "batch_summary" && (
                      <div className="overflow-x-auto ocs-scroll border border-slate-200 rounded-lg">
                        <table className="w-full min-w-[600px] lg:min-w-0 text-xs text-left tabular-nums">
                          <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                            <tr>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Batch / Division</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Campuses</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Subjects</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Held / Tasks</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Scheduled</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Credited</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">EOD %</th>
                            </tr>
                          </thead>
                          <tbody className="divide-y divide-[#CCD3D9]/60">
                            {filteredBatchRows.map((bat) => (
                              <tr key={bat.batch_display} className="hover:bg-[#F6F8FA]">
                                <td className="px-3 py-2 font-bold text-[#010440]">
                                  <div className="cell-2line max-w-[220px]">{bat.batch_display}</div>
                                </td>
                                <td className="px-3 py-2 font-mono">
                                  <div className="cell-2line max-w-[160px]">{bat.campus_codes}</div>
                                </td>
                                <td className="px-3 py-2">
                                  <div className="cell-2line max-w-[240px]">{bat.subjects}</div>
                                </td>
                                <td className="px-3 py-2 whitespace-nowrap">
                                  {bat.held_count} / {bat.tasks_count}
                                </td>
                                <td className="px-3 py-2 font-mono whitespace-nowrap">
                                  {formatDurationMinutes(bat.scheduled_minutes)}
                                </td>
                                <td className="px-3 py-2 font-mono font-bold text-[#3B4FBF] whitespace-nowrap">
                                  {formatDurationMinutes(bat.credited_minutes)}
                                </td>
                                <td className="px-3 py-2 font-mono whitespace-nowrap">{bat.eod_coverage_pct}%</td>
                              </tr>
                            ))}
                          </tbody>
                        </table>
                      </div>
                    )}

                    {currentTab === "batch_planned_vs_taken" && (
                      <div className="space-y-3">
                        <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-2 text-xs tabular-nums">
                          <div className="p-2.5 rounded-lg bg-[#F6F8FA] border border-slate-200">
                            <div className="text-[10px] font-bold uppercase text-[#4B71BF]">
                              Planned Lectures
                            </div>
                            <div className="text-base font-bold text-[#010440] mt-0.5">
                              {lectureKpis.planned}
                            </div>
                            <div className="text-[10px] text-slate-600">
                              OCS scheduled: {lectureKpis.ocs}
                            </div>
                          </div>
                          <div className="p-2.5 rounded-lg bg-white border border-slate-200">
                            <div className="text-[10px] font-bold uppercase text-[#495113]">
                              Taken (DPR Held)
                            </div>
                            <div className="text-base font-bold text-[#010440] mt-0.5">
                              {lectureKpis.held}{" "}
                              <span className="text-xs font-semibold text-[#495113]">
                                ({lectureKpis.takenPct}%)
                              </span>
                            </div>
                            <div className="text-[10px] text-slate-600">
                              {lectureKpis.heldReg} Reg · {lectureKpis.heldSub} Sub
                            </div>
                          </div>
                          <div className="p-2.5 rounded-lg bg-white border border-slate-200">
                            <div className="text-[10px] font-bold uppercase text-rose-700">
                              Not Held / Leave
                            </div>
                            <div className="text-base font-bold text-[#010440] mt-0.5">
                              {lectureKpis.notHeld} / {lectureKpis.leave}
                            </div>
                            <div className="text-[10px] text-slate-600">DPR status entries</div>
                          </div>
                          <div className="p-2.5 rounded-lg bg-white border border-slate-200">
                            <div className="text-[10px] font-bold uppercase text-amber-800">
                              DPR Pending
                            </div>
                            <div className="text-base font-bold text-[#010440] mt-0.5">
                              {lectureKpis.pending}
                            </div>
                            <div className="text-[10px] text-slate-600">Awaiting floor log</div>
                          </div>
                          <div className="p-2.5 rounded-lg bg-white border border-slate-200">
                            <div className="text-[10px] font-bold uppercase text-[#3B4FBF]">
                              EOD Completed
                            </div>
                            <div className="text-base font-bold text-[#010440] mt-0.5">
                              {lectureKpis.eodDone}
                            </div>
                            <div className="text-[10px] text-slate-600">Faculty self-logs</div>
                          </div>
                          <div
                            className={`p-2.5 rounded-lg bg-white border ${
                              lectureKpis.mismatch > 0
                                ? "border-rose-300"
                                : "border-slate-200"
                            }`}
                          >
                            <div
                              className={`text-[10px] font-bold uppercase ${
                                lectureKpis.mismatch > 0 ? "text-rose-700" : "text-[#495113]"
                              }`}
                            >
                              DPR ↔ EOD Audit
                            </div>
                            <div className="text-base font-bold text-[#010440] mt-0.5">
                              {lectureKpis.mismatch === 0 ? "Exact" : `${lectureKpis.mismatch} Diff`}
                            </div>
                            <div className="text-[10px] text-slate-600">
                              {lectureKpis.allReconciled
                                ? "Counts sum to OCS"
                                : "Check status sum"}
                            </div>
                          </div>
                        </div>

                        <div className="overflow-x-auto ocs-scroll border border-slate-200 rounded-lg">
                          <table className="w-full min-w-[760px] lg:min-w-0 text-xs text-left tabular-nums">
                            <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                              <tr>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">Batch</th>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">Wing · Subject</th>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">Planned Source</th>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">Planned / OCS</th>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">DPR Held (Reg/Sub)</th>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">Not Held / Leave / Pend</th>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">EOD Done</th>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">Check</th>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">Taken %</th>
                              </tr>
                            </thead>
                            <tbody className="divide-y divide-[#CCD3D9]/60">
                              {filteredLectureRows.length === 0 ? (
                                <tr>
                                  <td colSpan={9} className="px-3 py-8 text-center text-slate-600">
                                    No offline class lectures or active DSP plans found in this date range.
                                  </td>
                                </tr>
                              ) : (
                                filteredLectureRows.slice(0, 200).map((row) => {
                                  const isExpanded = expandedLectureGroupKey === row.group_key;
                                  return (
                                    <Fragment key={row.group_key}>
                                      <tr
                                        onClick={() =>
                                          setExpandedLectureGroupKey((prev) =>
                                            prev === row.group_key ? null : row.group_key
                                          )
                                        }
                                        className="hover:bg-[#F6F8FA] cursor-pointer"
                                      >
                                        <td className="px-3 py-2 font-bold text-[#010440]">
                                          <div className="flex items-center gap-1.5">
                                            {isExpanded ? (
                                              <ChevronDown className="w-3.5 h-3.5 text-[#3B4FBF] shrink-0" />
                                            ) : (
                                              <ChevronRight className="w-3.5 h-3.5 text-slate-500 shrink-0" />
                                            )}
                                            <span className="cell-2line max-w-[180px]">
                                              {row.batch_display}
                                            </span>
                                          </div>
                                        </td>
                                        <td className="px-3 py-2">
                                          <span className="font-mono font-bold text-[#3B4FBF]">
                                            {row.campus_code}
                                          </span>{" "}
                                          · {row.subject}
                                          {row.dsp_title && (
                                            <div className="text-[10px] text-slate-600 truncate max-w-[200px]">
                                              DSP: {row.dsp_title} (L{row.dsp_completed_lecture_no}/L
                                              {row.dsp_target_lecture_no})
                                            </div>
                                          )}
                                        </td>
                                        <td className="px-3 py-2 whitespace-nowrap">
                                          <span
                                            className={`px-1.5 py-0.5 rounded-lg border text-[10px] font-bold ${
                                              row.planned_source === "DSP"
                                                ? "bg-[#3B4FBF]/10 border-[#3B4FBF]/40 text-[#3B4FBF]"
                                                : "bg-[#F6F8FA] border-slate-200 text-slate-700"
                                            }`}
                                          >
                                            {row.planned_source}
                                          </span>
                                        </td>
                                        <td className="px-3 py-2 font-mono whitespace-nowrap">
                                          <strong>{row.planned_lectures}</strong> /{" "}
                                          {row.ocs_scheduled_lectures}
                                        </td>
                                        <td className="px-3 py-2 font-mono whitespace-nowrap">
                                          <strong className="text-[#010440]">
                                            {row.dpr_held_count}
                                          </strong>{" "}
                                          <span className="text-slate-600">
                                            ({row.held_regular_count}/{row.held_substitute_count})
                                          </span>
                                        </td>
                                        <td className="px-3 py-2 font-mono whitespace-nowrap">
                                          {row.dpr_not_held_count} / {row.dpr_leave_count} /{" "}
                                          {row.dpr_pending_count}
                                        </td>
                                        <td className="px-3 py-2 font-mono whitespace-nowrap">
                                          {row.eod_completed_count}
                                        </td>
                                        <td className="px-3 py-2 whitespace-nowrap">
                                          {row.status_mismatch_count > 0 ? (
                                            <span className="px-2 py-0.5 rounded-lg border bg-rose-50 border-rose-300 text-rose-800 text-[10px] font-bold">
                                              {row.status_mismatch_count} Diff
                                            </span>
                                          ) : row.dpr_reconciled ? (
                                            <span className="px-2 py-0.5 rounded-lg border bg-[#99A637]/15 border-[#99A637]/60 text-[#010440] text-[10px] font-bold">
                                              Match
                                            </span>
                                          ) : (
                                            <span className="px-2 py-0.5 rounded-lg border bg-amber-50 border-amber-300 text-amber-900 text-[10px] font-bold">
                                              Check
                                            </span>
                                          )}
                                        </td>
                                        <td className="px-3 py-2 font-mono font-bold text-[#3B4FBF] whitespace-nowrap">
                                          {row.taken_pct}%
                                        </td>
                                      </tr>
                                      {isExpanded && (
                                        <tr className="bg-[#F6F8FA]/80">
                                          <td colSpan={9} className="px-3 py-2.5">
                                            {row.lecture_entries.length === 0 ? (
                                              <div className="text-[11px] text-slate-600">
                                                DSP lectures planned in this range, but no OCS slots scheduled yet.
                                              </div>
                                            ) : (
                                              <div className="overflow-x-auto ocs-scroll border border-slate-200 rounded-lg bg-white">
                                                <table className="w-full min-w-[640px] text-[11px] text-left tabular-nums">
                                                  <thead className="bg-slate-100 text-[#010440] font-semibold">
                                                    <tr>
                                                      <th scope="col" className="px-2.5 py-1.5">Date</th>
                                                      <th scope="col" className="px-2.5 py-1.5">Slot</th>
                                                      <th scope="col" className="px-2.5 py-1.5">Room</th>
                                                      <th scope="col" className="px-2.5 py-1.5">Faculty</th>
                                                      <th scope="col" className="px-2.5 py-1.5">DPR Status</th>
                                                      <th scope="col" className="px-2.5 py-1.5">EOD Status</th>
                                                      <th scope="col" className="px-2.5 py-1.5">Topic / Lec #</th>
                                                      <th scope="col" className="px-2.5 py-1.5">Audit</th>
                                                    </tr>
                                                  </thead>
                                                  <tbody className="divide-y divide-slate-100">
                                                    {row.lecture_entries.map((en) => (
                                                      <tr key={en.task_id}>
                                                        <td className="px-2.5 py-1.5 font-mono whitespace-nowrap">
                                                          {en.date}
                                                        </td>
                                                        <td className="px-2.5 py-1.5 font-mono whitespace-nowrap">
                                                          {en.time_slot}
                                                        </td>
                                                        <td className="px-2.5 py-1.5 font-mono whitespace-nowrap">
                                                          {en.room_no}
                                                        </td>
                                                        <td className="px-2.5 py-1.5 whitespace-nowrap">
                                                          <span className="font-mono font-bold text-[#3B4FBF]">
                                                            {en.faculty_code || "—"}
                                                          </span>
                                                          {en.substitute_faculty_code
                                                            ? ` (Sub: ${en.substitute_faculty_code})`
                                                            : ""}
                                                        </td>
                                                        <td className="px-2.5 py-1.5 font-mono font-bold whitespace-nowrap">
                                                          {en.dpr_status}
                                                        </td>
                                                        <td className="px-2.5 py-1.5 font-mono whitespace-nowrap">
                                                          {en.eod_status}
                                                        </td>
                                                        <td className="px-2.5 py-1.5">
                                                          {[en.lecture_no, en.topic_name]
                                                            .filter(Boolean)
                                                            .join(" · ") || "—"}
                                                        </td>
                                                        <td className="px-2.5 py-1.5 whitespace-nowrap">
                                                          {en.mismatch_flag ? (
                                                            <span className="px-1.5 py-0.5 rounded bg-rose-50 border border-rose-300 text-rose-800 text-[10px] font-bold">
                                                              {en.mismatch_flag === "HELD_NO_EOD"
                                                                ? "Held / No EOD"
                                                                : "EOD / Not Held"}
                                                            </span>
                                                          ) : (
                                                            <span className="text-[#495113] font-semibold">
                                                              OK
                                                            </span>
                                                          )}
                                                        </td>
                                                      </tr>
                                                    ))}
                                                  </tbody>
                                                </table>
                                              </div>
                                            )}
                                          </td>
                                        </tr>
                                      )}
                                    </Fragment>
                                  );
                                })
                              )}
                            </tbody>
                          </table>
                        </div>

                        {effectiveLectureBatch !== "ALL" && singleBatchEntries.length > 0 && (
                          <div className="border border-slate-200 rounded-lg overflow-hidden bg-white">
                            <div className="px-3 py-2 bg-[#F6F8FA] border-b border-slate-200 text-xs font-bold text-[#010440]">
                              DPR Lecture-by-Lecture Verification Ledger — {effectiveLectureBatch} (
                              {singleBatchEntries.length} entries)
                            </div>
                            <div className="overflow-x-auto ocs-scroll">
                              <table className="w-full min-w-[680px] text-xs text-left tabular-nums">
                                <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                                  <tr>
                                    <th scope="col" className="px-3 py-2">Date</th>
                                    <th scope="col" className="px-3 py-2">Slot</th>
                                    <th scope="col" className="px-3 py-2">Subject</th>
                                    <th scope="col" className="px-3 py-2">Room</th>
                                    <th scope="col" className="px-3 py-2">Faculty</th>
                                    <th scope="col" className="px-3 py-2">DPR Status</th>
                                    <th scope="col" className="px-3 py-2">EOD Status</th>
                                    <th scope="col" className="px-3 py-2">Audit</th>
                                  </tr>
                                </thead>
                                <tbody className="divide-y divide-[#CCD3D9]/60">
                                  {singleBatchEntries.map((en) => (
                                    <tr key={`sb-${en.task_id}`} className="hover:bg-[#F6F8FA]">
                                      <td className="px-3 py-1.5 font-mono whitespace-nowrap">
                                        {en.date}
                                      </td>
                                      <td className="px-3 py-1.5 font-mono whitespace-nowrap">
                                        {en.time_slot}
                                      </td>
                                      <td className="px-3 py-1.5 whitespace-nowrap">
                                        {en.campus_code} · {en.subject}
                                      </td>
                                      <td className="px-3 py-1.5 font-mono whitespace-nowrap">
                                        {en.room_no}
                                      </td>
                                      <td className="px-3 py-1.5 whitespace-nowrap">
                                        <span className="font-mono font-bold text-[#3B4FBF]">
                                          {en.faculty_code || "—"}
                                        </span>
                                        {en.substitute_faculty_code
                                          ? ` (Sub: ${en.substitute_faculty_code})`
                                          : ""}
                                      </td>
                                      <td className="px-3 py-1.5 font-mono font-bold whitespace-nowrap">
                                        {en.dpr_status}
                                      </td>
                                      <td className="px-3 py-1.5 font-mono whitespace-nowrap">
                                        {en.eod_status}
                                      </td>
                                      <td className="px-3 py-1.5 whitespace-nowrap">
                                        {en.mismatch_flag ? (
                                          <span className="px-2 py-0.5 rounded-lg border bg-rose-50 border-rose-300 text-rose-800 text-[10px] font-bold">
                                            {en.mismatch_flag === "HELD_NO_EOD"
                                              ? "Held / No EOD"
                                              : "EOD / Not Held"}
                                          </span>
                                        ) : (
                                          <span className="text-[#495113] font-semibold">OK</span>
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
                    )}

                    {currentTab === "dsp_tracking" && (
                      <div className="space-y-3">
                        <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-2 text-xs tabular-nums">
                          <div className="p-2.5 rounded-lg bg-white border border-slate-200">
                            <div className="text-[10px] font-bold uppercase text-[#4B71BF]">Active Plans</div>
                            <div className="text-base font-bold text-[#010440] mt-0.5">
                              {dspTracking?.summary.active_plans_count ?? 0}
                            </div>
                          </div>
                          <div className="p-2.5 rounded-lg bg-white border border-slate-200">
                            <div className="text-[10px] font-bold uppercase text-[#495113]">On Track / Done</div>
                            <div className="text-base font-bold text-[#010440] mt-0.5">
                              {(dspTracking?.summary.on_track_count ?? 0) +
                                (dspTracking?.summary.completed_count ?? 0)}
                            </div>
                          </div>
                          <div className="p-2.5 rounded-lg bg-white border border-slate-200">
                            <div className="text-[10px] font-bold uppercase text-amber-800">Behind Pace</div>
                            <div className="text-base font-bold text-[#010440] mt-0.5">
                              {dspTracking?.summary.behind_count ?? 0}
                            </div>
                          </div>
                          <div className="p-2.5 rounded-lg bg-white border border-slate-200">
                            <div className="text-[10px] font-bold uppercase text-[#4B71BF]">Lectures Done</div>
                            <div className="text-base font-bold text-[#010440] mt-0.5">
                              {dspTracking?.summary.total_completed_lectures ?? 0} /{" "}
                              {dspTracking?.summary.total_planned_lectures ?? 0}
                            </div>
                          </div>
                          <div className="p-2.5 rounded-lg bg-white border border-slate-200">
                            <div className="text-[10px] font-bold uppercase text-[#3B4FBF]">Time Variance</div>
                            <div className="text-base font-bold text-[#010440] mt-0.5">
                              {(dspTracking?.summary.time_variance_minutes ?? 0) > 0 ? "+" : ""}
                              {dspTracking?.summary.time_variance_minutes ?? 0}m
                            </div>
                          </div>
                          <div
                            className={`p-2.5 rounded-lg bg-white border ${
                              (dspTracking?.summary.flagged_count ?? dspTracking?.summary.mismatch_count ?? 0) > 0
                                ? "border-rose-300"
                                : "border-slate-200"
                            }`}
                          >
                            <div
                              className={`text-[10px] font-bold uppercase ${
                                (dspTracking?.summary.flagged_count ?? dspTracking?.summary.mismatch_count ?? 0) > 0
                                  ? "text-rose-700"
                                  : "text-[#495113]"
                              }`}
                            >
                              Flagged / Mismatches
                            </div>
                            <div className="text-base font-bold text-[#010440] mt-0.5">
                              {dspTracking?.summary.flagged_count ?? dspTracking?.summary.mismatch_count ?? 0}
                            </div>
                          </div>
                        </div>

                        {/* Visual Pace Overview (Pure CSS Flat Bars matching OCS/DPR palette) */}
                        {filteredDspTopics.length > 0 && (() => {
                          const totalT = filteredDspTopics.length;
                          const cntEarly = filteredDspTopics.filter((t) => t.pace_verdict === "EARLY").length;
                          const cntOnTime = filteredDspTopics.filter((t) => t.pace_verdict === "ON_TIME").length;
                          const cntInProg = filteredDspTopics.filter((t) => t.pace_verdict === "IN_PROGRESS").length;
                          const cntExtra = filteredDspTopics.filter(
                            (t) => t.pace_verdict === "EXTRA_TIME" || t.pace_verdict === "DPR_MISMATCH"
                          ).length;
                          const cntPend = Math.max(0, totalT - cntEarly - cntOnTime - cntInProg - cntExtra);
                          const pct = (n: number) => (totalT > 0 ? Math.round((n / totalT) * 1000) / 10 : 0);
                          const tSummary = dspTracking?.teacher_summary || [];
                          const maxPlanOrAct = Math.max(
                            1,
                            ...filteredDspTopics.map((t) => Math.max(t.planned_minutes, t.actual_minutes))
                          );
                          return (
                            <div className="grid grid-cols-1 lg:grid-cols-2 gap-3 text-xs tabular-nums">
                              <div className="border border-slate-200 rounded-lg bg-white p-3 space-y-2.5">
                                <div className="flex items-center justify-between gap-2">
                                  <span className="font-bold text-[#010440]">
                                    Lecture Pace Distribution ({totalT} lectures)
                                  </span>
                                  <span className="text-[10px] font-mono text-[#4B71BF]">
                                    {Math.round(((cntEarly + cntOnTime) / Math.max(1, totalT)) * 100)}% On/Early
                                  </span>
                                </div>
                                <div className="h-4 w-full rounded-lg overflow-hidden flex bg-[#F1F4F7] border border-slate-200">
                                  {cntEarly > 0 && (
                                    <div
                                      style={{ width: `${pct(cntEarly)}%` }}
                                      className="bg-[#99A637]"
                                      title={`Early: ${cntEarly}`}
                                    />
                                  )}
                                  {cntOnTime > 0 && (
                                    <div
                                      style={{ width: `${pct(cntOnTime)}%` }}
                                      className="bg-[#3B4FBF]"
                                      title={`On Time: ${cntOnTime}`}
                                    />
                                  )}
                                  {cntInProg > 0 && (
                                    <div
                                      style={{ width: `${pct(cntInProg)}%` }}
                                      className="bg-[#4B71BF]/70"
                                      title={`In Progress: ${cntInProg}`}
                                    />
                                  )}
                                  {cntExtra > 0 && (
                                    <div
                                      style={{ width: `${pct(cntExtra)}%` }}
                                      className="bg-rose-600"
                                      title={`Extra Time / Flagged: ${cntExtra}`}
                                    />
                                  )}
                                  {cntPend > 0 && (
                                    <div
                                      style={{ width: `${pct(cntPend)}%` }}
                                      className="bg-[#CCD3D9]"
                                      title={`Pending: ${cntPend}`}
                                    />
                                  )}
                                </div>
                                <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-[10px] text-slate-700">
                                  <span className="inline-flex items-center gap-1">
                                    <span className="w-2.5 h-2.5 rounded-xs bg-[#99A637]" />
                                    Early: <strong>{cntEarly}</strong>
                                  </span>
                                  <span className="inline-flex items-center gap-1">
                                    <span className="w-2.5 h-2.5 rounded-xs bg-[#3B4FBF]" />
                                    On Time: <strong>{cntOnTime}</strong>
                                  </span>
                                  <span className="inline-flex items-center gap-1">
                                    <span className="w-2.5 h-2.5 rounded-xs bg-[#4B71BF]/70" />
                                    In Progress: <strong>{cntInProg}</strong>
                                  </span>
                                  <span className="inline-flex items-center gap-1">
                                    <span className="w-2.5 h-2.5 rounded-xs bg-rose-600" />
                                    Extra / Flag: <strong>{cntExtra}</strong>
                                  </span>
                                  <span className="inline-flex items-center gap-1">
                                    <span className="w-2.5 h-2.5 rounded-xs bg-[#CCD3D9]" />
                                    Pending: <strong>{cntPend}</strong>
                                  </span>
                                </div>
                              </div>

                              <div className="border border-slate-200 rounded-lg bg-white p-3 space-y-2">
                                <div className="flex items-center justify-between gap-2">
                                  <span className="font-bold text-[#010440]">
                                    Allotted vs Taken Minutes (Visual)
                                  </span>
                                  <span className="text-[10px] font-mono text-slate-600">
                                    {tSummary.length} teacher track(s)
                                  </span>
                                </div>
                                <div className="space-y-1.5 max-h-28 overflow-y-auto ocs-scroll">
                                  {filteredDspTopics.slice(0, 8).map((tp) => {
                                    const planW = Math.min(100, Math.round((tp.planned_minutes / maxPlanOrAct) * 100));
                                    const actW = Math.min(100, Math.round((tp.actual_minutes / maxPlanOrAct) * 100));
                                    const over = tp.actual_minutes > tp.planned_minutes;
                                    return (
                                      <div key={`viz-${tp.dsp_lecture_id}`} className="space-y-0.5 text-[10px]">
                                        <div className="flex items-center justify-between gap-2">
                                          <span className="font-semibold text-[#010440] truncate">
                                            W{tp.week_no}·L{tp.lecture_no} {tp.lecture_name || tp.topic_name} ({tp.taught_by})
                                          </span>
                                          <span className={`font-mono shrink-0 ${over ? "text-rose-700 font-bold" : "text-slate-700"}`}>
                                            {tp.actual_minutes}m / {tp.planned_minutes}m
                                          </span>
                                        </div>
                                        <div className="space-y-0.5">
                                          <div className="h-1.5 w-full bg-[#F1F4F7] rounded-xs overflow-hidden">
                                            <div style={{ width: `${planW}%` }} className="h-full bg-[#010440]/35" />
                                          </div>
                                          <div className="h-1.5 w-full bg-[#F1F4F7] rounded-xs overflow-hidden">
                                            <div
                                              style={{ width: `${actW}%` }}
                                              className={`h-full ${over ? "bg-rose-600" : "bg-[#99A637]"}`}
                                            />
                                          </div>
                                        </div>
                                      </div>
                                    );
                                  })}
                                </div>
                              </div>
                            </div>
                          );
                        })()}

                        <div className="border border-slate-200 rounded-lg overflow-hidden bg-white">
                          <div className="px-3 py-2 bg-[#F6F8FA] border-b border-slate-200 flex flex-wrap items-center justify-between gap-2 text-xs">
                            <span className="font-bold text-[#010440]">
                              Weekly Pace &amp; Delay Report ({filteredDspWeekly.length})
                            </span>
                            <div className="flex flex-wrap items-center gap-1.5">
                              <button
                                type="button"
                                onClick={() =>
                                  void runDownload(() =>
                                    downloadReportCsv("dsp_weekly_pace", exportParams)
                                  )
                                }
                                className="px-2.5 py-1 rounded-lg border border-slate-200 bg-white hover:border-[#3B4FBF]/45 text-[11px] font-semibold"
                              >
                                Weekly CSV
                              </button>
                              <button
                                type="button"
                                onClick={() =>
                                  void runDownload(() =>
                                    downloadReportCsv("dsp_teacher_pace", exportParams)
                                  )
                                }
                                className="px-2.5 py-1 rounded-lg border border-slate-200 bg-white hover:border-[#3B4FBF]/45 text-[11px] font-semibold"
                              >
                                Teacher Pace CSV
                              </button>
                              <button
                                type="button"
                                onClick={() =>
                                  void runDownload(() =>
                                    downloadReportCsv("dsp_topic_drift", exportParams)
                                  )
                                }
                                className="px-2.5 py-1 rounded-lg border border-slate-200 bg-white hover:border-[#3B4FBF]/45 text-[11px] font-semibold"
                              >
                                Topic Drift CSV
                              </button>
                            </div>
                          </div>
                          <div className="overflow-x-auto ocs-scroll">
                            <table className="w-full min-w-[760px] lg:min-w-0 text-xs text-left tabular-nums">
                              <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                                <tr>
                                  <th scope="col" className="px-3 py-2">Week</th>
                                  <th scope="col" className="px-3 py-2">Batch · Subject</th>
                                  <th scope="col" className="px-3 py-2">Teacher</th>
                                  <th scope="col" className="px-3 py-2">Done / Planned</th>
                                  <th scope="col" className="px-3 py-2">Allotted</th>
                                  <th scope="col" className="px-3 py-2">Taken</th>
                                  <th scope="col" className="px-3 py-2">Variance</th>
                                  <th scope="col" className="px-3 py-2">Flagged</th>
                                  <th scope="col" className="px-3 py-2">Verify Status</th>
                                </tr>
                              </thead>
                              <tbody className="divide-y divide-[#CCD3D9]/60">
                                {filteredDspWeekly.length === 0 ? (
                                  <tr>
                                    <td colSpan={9} className="px-3 py-6 text-center text-slate-600">
                                      No active Lecture Plan (DSP) weekly records yet.
                                    </td>
                                  </tr>
                                ) : (
                                  filteredDspWeekly.slice(0, 200).map((wp) => (
                                    <tr key={wp.week_key} className="hover:bg-[#F6F8FA]">
                                      <td className="px-3 py-2 font-mono whitespace-nowrap">
                                        {wp.week_label}
                                      </td>
                                      <td className="px-3 py-2">
                                        <strong className="text-[#010440]">{wp.batch_display}</strong>{" "}
                                        · {wp.campus_code} · {wp.subject}
                                      </td>
                                      <td className="px-3 py-2 font-mono text-[11px]">
                                        {wp.owner_faculty_code || "—"}
                                      </td>
                                      <td className="px-3 py-2 font-mono">
                                        {wp.completed_lectures} / {wp.planned_lectures}
                                      </td>
                                      <td className="px-3 py-2 font-mono whitespace-nowrap">
                                        {wp.planned_sessions}s · {wp.planned_minutes}m
                                      </td>
                                      <td className="px-3 py-2 font-mono whitespace-nowrap">
                                        {wp.actual_sessions}s · {wp.actual_minutes}m
                                      </td>
                                      <td
                                        className={`px-3 py-2 font-mono font-bold whitespace-nowrap ${
                                          wp.time_variance_minutes > 0
                                            ? "text-rose-700"
                                            : wp.time_variance_minutes < 0
                                              ? "text-[#495113]"
                                              : "text-slate-700"
                                        }`}
                                      >
                                        {wp.time_variance_minutes > 0 ? "+" : ""}
                                        {wp.time_variance_minutes}m
                                      </td>
                                      <td className="px-3 py-2 font-mono">
                                        {wp.flagged_count ?? wp.mismatch_count}
                                      </td>
                                      <td className="px-3 py-2">
                                        <span
                                          className={`px-2 py-0.5 rounded-lg border text-[10px] font-bold whitespace-nowrap ${
                                            wp.week_status === "COMPLETED" ||
                                            wp.week_status === "ON_TRACK"
                                              ? "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                                              : wp.week_status === "MISMATCH" ||
                                                  wp.week_status === "FLAGGED"
                                                ? "bg-rose-50 border-rose-300 text-rose-800"
                                                : "bg-amber-100 border-amber-300 text-amber-950"
                                          }`}
                                        >
                                          {wp.week_status === "ON_TRACK"
                                            ? "MATCHED"
                                            : wp.week_status}
                                        </span>
                                      </td>
                                    </tr>
                                  ))
                                )}
                              </tbody>
                            </table>
                          </div>
                        </div>

                        {(dspTracking?.teacher_summary?.length ?? 0) > 0 && (
                          <div className="border border-slate-200 rounded-lg overflow-hidden bg-white">
                            <div className="px-3 py-2 bg-[#F6F8FA] border-b border-slate-200 text-xs font-bold text-[#010440]">
                              Teacher Pace Analysis — Early / On Time / Extra Time ({dspTracking?.teacher_summary?.length})
                            </div>
                            <div className="overflow-x-auto ocs-scroll">
                              <table className="w-full min-w-[780px] lg:min-w-0 text-xs text-left tabular-nums">
                                <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                                  <tr>
                                    <th scope="col" className="px-3 py-2">Teacher</th>
                                    <th scope="col" className="px-3 py-2">Batch · Subject</th>
                                    <th scope="col" className="px-3 py-2">Early</th>
                                    <th scope="col" className="px-3 py-2">On Time</th>
                                    <th scope="col" className="px-3 py-2">Extra Time</th>
                                    <th scope="col" className="px-3 py-2">Days Var</th>
                                    <th scope="col" className="px-3 py-2">Classes Var</th>
                                    <th scope="col" className="px-3 py-2">Min Var</th>
                                    <th scope="col" className="px-3 py-2">Topics With Extra Time</th>
                                  </tr>
                                </thead>
                                <tbody className="divide-y divide-[#CCD3D9]/60">
                                  {(dspTracking?.teacher_summary || []).map((ts) => (
                                    <tr key={ts.key} className="hover:bg-[#F6F8FA]">
                                      <td className="px-3 py-2 whitespace-nowrap">
                                        <span className="font-mono font-bold text-[#3B4FBF]">
                                          {ts.teacher_code}
                                        </span>{" "}
                                        <span className="text-[11px] text-slate-700">
                                          {ts.teacher_name}
                                        </span>
                                      </td>
                                      <td className="px-3 py-2 whitespace-nowrap">
                                        <strong className="text-[#010440]">{ts.batch_display}</strong>{" "}
                                        · {ts.subject}
                                      </td>
                                      <td className="px-3 py-2 font-mono text-[#495113] font-bold">
                                        {ts.early_count}
                                      </td>
                                      <td className="px-3 py-2 font-mono">{ts.on_time_count}</td>
                                      <td className="px-3 py-2 font-mono text-rose-700 font-bold">
                                        {ts.extra_time_count}
                                      </td>
                                      <td className="px-3 py-2 font-mono">
                                        {ts.days_variance > 0 ? `+${ts.days_variance}d` : `${ts.days_variance}d`}
                                      </td>
                                      <td className="px-3 py-2 font-mono">
                                        {ts.classes_variance > 0
                                          ? `+${ts.classes_variance}c`
                                          : `${ts.classes_variance}c`}
                                      </td>
                                      <td className="px-3 py-2 font-mono font-bold">
                                        {ts.time_variance_minutes > 0
                                          ? `+${ts.time_variance_minutes}m`
                                          : `${ts.time_variance_minutes}m`}
                                      </td>
                                      <td className="px-3 py-2 text-[11px] text-slate-700 max-w-[260px]">
                                        {ts.extra_topics.length > 0
                                          ? ts.extra_topics.slice(0, 4).join(", ")
                                          : "—"}
                                      </td>
                                    </tr>
                                  ))}
                                </tbody>
                              </table>
                            </div>
                          </div>
                        )}

                        <div className="border border-slate-200 rounded-lg overflow-hidden bg-white">
                          <div className="px-3 py-2 bg-[#F6F8FA] border-b border-slate-200 text-xs font-bold text-[#010440]">
                            Topic-by-Topic Drift &amp; Verification Ledger ({filteredDspTopics.length})
                          </div>
                          <div className="overflow-x-auto ocs-scroll">
                            <table className="w-full min-w-[820px] lg:min-w-0 text-xs text-left tabular-nums">
                              <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                                <tr>
                                  <th scope="col" className="px-3 py-2">Wk · Lec</th>
                                  <th scope="col" className="px-3 py-2">Batch · Topic / Subtopic</th>
                                  <th scope="col" className="px-3 py-2">Teacher</th>
                                  <th scope="col" className="px-3 py-2">Days (Act/Plan)</th>
                                  <th scope="col" className="px-3 py-2">Classes (Tkn/OCS/Pln)</th>
                                  <th scope="col" className="px-3 py-2">Min (Act/Plan)</th>
                                  <th scope="col" className="px-3 py-2">Variance</th>
                                  <th scope="col" className="px-3 py-2">Pace / Reason</th>
                                </tr>
                              </thead>
                              <tbody className="divide-y divide-[#CCD3D9]/60">
                                {filteredDspTopics.slice(0, 150).map((tp) => {
                                  const varMin = tp.time_variance_minutes ?? (tp.actual_minutes > 0 ? tp.actual_minutes - tp.planned_minutes : 0);
                                  const verdict = tp.pace_verdict || tp.verify_status || "PENDING";
                                  return (
                                  <tr key={tp.dsp_lecture_id} className="hover:bg-[#F6F8FA]">
                                    <td className="px-3 py-1.5 font-mono whitespace-nowrap">
                                      W{tp.week_no} · L{tp.lecture_no}
                                    </td>
                                    <td className="px-3 py-1.5">
                                      <div className="font-semibold text-[#010440]">
                                        {tp.batch_display} · {tp.subject} —{" "}
                                        {tp.lecture_name || tp.topic_name}
                                      </div>
                                      {tp.topics && tp.topics.length > 0 ? (
                                        <div className="space-y-0.5 mt-0.5">
                                          {flattenTopicTreeIndented(tp.topics).map((nd, ti) => {
                                            const nodePct =
                                              tp.completion_pct >= 100
                                                ? 100
                                                : typeof tp.topic_progress?.[nd.path] === "number"
                                                  ? tp.topic_progress[nd.path]
                                                  : null;
                                            return (
                                              <div
                                                key={ti}
                                                style={{ paddingLeft: `${nd.depth * 10}px` }}
                                                className={`flex items-center justify-between gap-2 text-[10px] ${
                                                  nd.depth === 0
                                                    ? "font-semibold text-[#010440]"
                                                    : "text-slate-700"
                                                }`}
                                              >
                                                <span className="truncate">
                                                  {nd.depth > 0 ? "↳ " : ""}
                                                  {nd.label}
                                                </span>
                                                {nodePct !== null && (
                                                  <span
                                                    className={`shrink-0 px-1 py-0.5 rounded font-mono text-[10px] font-bold ${
                                                      nodePct >= 100
                                                        ? "bg-[#99A637]/20 text-[#495113]"
                                                        : nodePct > 0
                                                          ? "bg-[#EEF2FF] text-[#3B4FBF]"
                                                          : "bg-slate-100 text-slate-600"
                                                    }`}
                                                  >
                                                    {nodePct}%
                                                  </span>
                                                )}
                                              </div>
                                            );
                                          })}
                                        </div>
                                      ) : (
                                        tp.subtopic && (
                                          <div className="text-[10px] text-slate-600">
                                            {tp.subtopic}
                                          </div>
                                        )
                                      )}
                                    </td>
                                    <td className="px-3 py-1.5 font-mono text-[11px] whitespace-nowrap">
                                      {tp.taught_by}
                                    </td>
                                    <td className="px-3 py-1.5 font-mono whitespace-nowrap">
                                      {tp.actual_days ?? 0}d / {tp.planned_days ?? tp.planned_sessions}d
                                    </td>
                                    <td className="px-3 py-1.5 font-mono whitespace-nowrap">
                                      {tp.actual_sessions} / {tp.ocs_scheduled_classes ?? 0} / {tp.planned_sessions}
                                    </td>
                                    <td className="px-3 py-1.5 font-mono whitespace-nowrap">
                                      {tp.actual_minutes}m / {tp.planned_minutes}m
                                    </td>
                                    <td
                                      className={`px-3 py-1.5 font-mono font-bold whitespace-nowrap ${
                                        varMin > 0
                                          ? "text-rose-700"
                                          : varMin < 0
                                            ? "text-[#495113]"
                                            : "text-slate-600"
                                      }`}
                                    >
                                      {tp.actual_minutes > 0 ? `${varMin > 0 ? "+" : ""}${varMin}m` : "—"}
                                    </td>
                                    <td className="px-3 py-1.5">
                                      <span
                                        className={`px-1.5 py-0.5 rounded-lg border font-bold text-[10px] whitespace-nowrap ${
                                          verdict === "EXTRA_TIME" || verdict === "DPR_MISMATCH" || verdict === "FLAGGED"
                                            ? "bg-rose-50 border-rose-300 text-rose-800"
                                            : verdict === "EARLY" || verdict === "ON_TIME" || verdict === "MATCHED"
                                              ? "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                                              : "bg-[#F6F8FA] border-slate-200 text-slate-700"
                                        }`}
                                      >
                                        {verdict.replace(/_/g, " ")} ({tp.completion_pct}%)
                                      </span>
                                      {tp.flag_reason && (
                                        <div className="text-[10px] text-rose-700 font-semibold mt-0.5">
                                          {tp.flag_reason}
                                        </div>
                                      )}
                                      {tp.delay_reason_label && (
                                        <div className="text-[10px] text-amber-800">
                                          {tp.delay_reason_label}
                                        </div>
                                      )}
                                    </td>
                                  </tr>
                                  );
                                })}
                              </tbody>
                            </table>
                          </div>
                        </div>

                        {(dspTracking?.mismatches.length ?? 0) > 0 && (
                          <div className="border border-slate-200 rounded-lg overflow-hidden bg-white">
                            <div className="px-3 py-2 bg-[#010440] text-white text-xs font-semibold flex items-center justify-between gap-2">
                              <span>Flagged Verification Queue ({dspTracking?.mismatches.length})</span>
                              <span className="text-[10px] text-[#CCD3D9]">DPR Mismatch · Over Time · Delayed</span>
                            </div>
                            <div className="divide-y divide-slate-100 text-xs">
                              {dspTracking?.mismatches.map((mm) => (
                                <div key={mm.session_id} className="px-3 py-2 flex flex-wrap items-center justify-between gap-2 hover:bg-[#F6F8FA]">
                                  <div>
                                    <span className="px-1.5 py-0.5 rounded-lg border border-rose-300 bg-rose-50 text-rose-800 text-[10px] font-bold mr-1.5">
                                      {(mm.flag_type || "DPR_MISMATCH").replace(/_/g, " ")}
                                    </span>
                                    <span className="font-mono font-bold text-[#3B4FBF] mr-1.5">{mm.date}</span>
                                    <strong className="text-[#010440]">{mm.batch_display}</strong> · {mm.subject} — {mm.lecture_label}
                                  </div>
                                  <div className="font-mono text-[11px] text-rose-700">
                                    {mm.teacher_claim} ({mm.taught_by})
                                    {mm.remarks ? ` · ${mm.remarks}` : ""}
                                  </div>
                                </div>
                              ))}
                            </div>
                          </div>
                        )}
                      </div>
                    )}

                    {currentTab === "room_utilization" && (
                      <div className="space-y-3">
                        <div className="flex flex-wrap items-center justify-between gap-2 text-xs">
                          <div className="flex flex-wrap items-center gap-2 text-slate-700">
                            <span>
                              <strong className="text-[#010440]">
                                {data?.tables.room_breaks_report?.summary.rooms_with_breaks ?? 0}
                              </strong>{" "}
                              / {data?.tables.room_breaks_report?.summary.rooms_total ?? filteredRoomRows.length} rooms with break slots
                            </span>
                            {(data?.tables.room_breaks_report?.summary.total_break_overlaps ?? 0) > 0 && (
                              <span className="px-2 py-0.5 rounded bg-amber-100 border border-amber-300 text-amber-950 font-semibold text-[11px]">
                                {data?.tables.room_breaks_report?.summary.total_break_overlaps} Break Overlap(s)
                              </span>
                            )}
                            <span className="text-[11px] text-slate-600">
                              Click any room row for deep-down break &amp; session drilldown.
                            </span>
                          </div>
                          <button
                            type="button"
                            onClick={() =>
                              void runDownload(() =>
                                downloadReportCsv("room_breaks", exportParams)
                              )
                            }
                            className="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-[#010440] text-xs font-semibold whitespace-nowrap btn-tactile"
                          >
                            <Download className="w-3.5 h-3.5 text-[#3B4FBF]" />
                            Room Breaks CSV
                          </button>
                        </div>

                        <div className="overflow-x-auto ocs-scroll border border-slate-200 rounded-lg">
                          <table className="w-full min-w-[760px] lg:min-w-0 text-xs text-left tabular-nums">
                            <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                              <tr>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">Room</th>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">Building · Floor</th>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">Configured Breaks</th>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">Overlaps</th>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">Held / Tasks</th>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">Not Held / Proxy</th>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">Scheduled</th>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">Credited</th>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">Utilization</th>
                              </tr>
                            </thead>
                            <tbody className="divide-y divide-[#CCD3D9]/60">
                              {filteredRoomRows.slice(0, 200).map((rm) => {
                                const rowKey = `${rm.campus_code}-${rm.building_code}-${rm.room_no}`;
                                const isExpanded = expandedRoomKey === rowKey;
                                const deepRoom = data?.tables.room_breaks_report?.rooms.find(
                                  (r) =>
                                    (rm.room_id && r.room_id === rm.room_id) ||
                                    (r.campus_code === rm.campus_code &&
                                      r.building_code === rm.building_code &&
                                      r.room_no === rm.room_no)
                                );
                                return (
                                  <tr key={rowKey} className="hover:bg-[#F6F8FA] align-top">
                                    <td colSpan={9} className="p-0">
                                      <button
                                        type="button"
                                        onClick={() =>
                                          setExpandedRoomKey(isExpanded ? null : rowKey)
                                        }
                                        className="w-full grid grid-cols-9 text-left items-center hover:bg-[#F6F8FA]"
                                      >
                                        <span className="px-3 py-2 font-bold text-[#010440] whitespace-nowrap inline-flex items-center gap-1">
                                          {isExpanded ? (
                                            <ChevronDown className="w-3.5 h-3.5 text-[#3B4FBF] shrink-0" />
                                          ) : (
                                            <ChevronRight className="w-3.5 h-3.5 text-slate-500 shrink-0" />
                                          )}
                                          {rm.campus_code} · {rm.room_no}
                                        </span>
                                        <span className="px-3 py-2 truncate">
                                          {rm.building_code} · {rm.floor_label}
                                        </span>
                                        <span className="px-3 py-2 text-[11px] text-amber-950 truncate">
                                          {rm.configured_breaks || "—"}
                                        </span>
                                        <span className="px-3 py-2 whitespace-nowrap">
                                          {(rm.break_overlap_count ?? 0) > 0 ? (
                                            <span className="px-1.5 py-0.5 rounded bg-amber-100 border border-amber-300 text-amber-950 font-bold text-[10px]">
                                              {rm.break_overlap_count}
                                            </span>
                                          ) : (
                                            <span className="text-slate-500">0</span>
                                          )}
                                        </span>
                                        <span className="px-3 py-2 whitespace-nowrap">
                                          {rm.held_count} / {rm.tasks_count}
                                        </span>
                                        <span className="px-3 py-2 whitespace-nowrap">
                                          {rm.not_held_count} NH · {rm.substitute_count} Sub
                                        </span>
                                        <span className="px-3 py-2 font-mono whitespace-nowrap">
                                          {formatDurationMinutes(rm.scheduled_minutes)}
                                        </span>
                                        <span className="px-3 py-2 font-mono font-bold text-[#3B4FBF] whitespace-nowrap">
                                          {formatDurationMinutes(rm.credited_minutes)}
                                        </span>
                                        <span className="px-3 py-2 font-mono font-bold whitespace-nowrap">
                                          {rm.utilization_pct}%
                                        </span>
                                      </button>

                                      {isExpanded && (
                                        <div className="bg-[#F6F8FA] border-t border-slate-200 px-4 py-3 space-y-2.5">
                                          <div className="flex flex-wrap items-center gap-1.5">
                                            <span className="text-[10px] font-bold uppercase text-[#4B71BF] mr-1">
                                              Room Break Windows:
                                            </span>
                                            {deepRoom && deepRoom.break_slots.length > 0 ? (
                                              deepRoom.break_slots.map((bs) => (
                                                <span
                                                  key={`${rowKey}-b-${bs.id}-${bs.scope}`}
                                                  className="px-2 py-0.5 rounded bg-amber-100 border border-amber-300 text-amber-950 text-[11px] font-mono"
                                                >
                                                  {bs.label} · {bs.window} ({bs.duration_minutes}m · {bs.scope})
                                                </span>
                                              ))
                                            ) : (
                                              <span className="text-[11px] text-slate-600">
                                                No room-specific break slots set (uses wing default).
                                              </span>
                                            )}
                                          </div>

                                          {deepRoom && deepRoom.sessions.length > 0 ? (
                                            <div className="overflow-x-auto border border-slate-200 rounded-lg bg-white">
                                              <table className="w-full text-[11px] text-left">
                                                <thead className="bg-slate-100 text-[#010440] font-semibold">
                                                  <tr>
                                                    <th scope="col" className="px-2.5 py-1.5">Date</th>
                                                    <th scope="col" className="px-2.5 py-1.5">Time</th>
                                                    <th scope="col" className="px-2.5 py-1.5">Faculty</th>
                                                    <th scope="col" className="px-2.5 py-1.5">Batch / Type</th>
                                                    <th scope="col" className="px-2.5 py-1.5">In / Out</th>
                                                    <th scope="col" className="px-2.5 py-1.5">Status / Break Check</th>
                                                  </tr>
                                                </thead>
                                                <tbody className="divide-y divide-slate-100">
                                                  {deepRoom.sessions.map((s) => (
                                                    <tr
                                                      key={s.task_id}
                                                      className={s.break_overlap ? "bg-amber-50/70" : ""}
                                                    >
                                                      <td className="px-2.5 py-1.5 font-mono whitespace-nowrap">
                                                        {s.date}
                                                      </td>
                                                      <td className="px-2.5 py-1.5 font-mono whitespace-nowrap">
                                                        {s.time} ({s.duration_minutes}m)
                                                      </td>
                                                      <td className="px-2.5 py-1.5 whitespace-nowrap">
                                                        <strong className="text-[#3B4FBF]">
                                                          {s.faculty_code || "—"}
                                                        </strong>{" "}
                                                        {s.faculty_name}
                                                      </td>
                                                      <td className="px-2.5 py-1.5">
                                                        {s.batch_display} · {s.task_label}
                                                      </td>
                                                      <td className="px-2.5 py-1.5 font-mono whitespace-nowrap">
                                                        {s.actual_in || "—"} / {s.actual_out || "—"}
                                                      </td>
                                                      <td className="px-2.5 py-1.5 whitespace-nowrap">
                                                        <span className="font-semibold">{s.status}</span>
                                                        {s.break_overlap && (
                                                          <span className="ml-1.5 px-1.5 py-0.5 rounded bg-amber-100 border border-amber-300 text-amber-950 font-bold text-[10px]">
                                                            Overlaps {s.break_overlap_details}
                                                          </span>
                                                        )}
                                                      </td>
                                                    </tr>
                                                  ))}
                                                </tbody>
                                              </table>
                                            </div>
                                          ) : (
                                            <div className="text-[11px] text-slate-600">
                                              No session rows recorded for this room in selected range.
                                            </div>
                                          )}
                                        </div>
                                      )}
                                    </td>
                                  </tr>
                                );
                              })}
                            </tbody>
                          </table>
                        </div>
                      </div>
                    )}

                    {currentTab === "punctuality_proxy" && (
                      <div className="overflow-x-auto ocs-scroll border border-slate-200 rounded-lg">
                        <table className="w-full min-w-[620px] lg:min-w-0 text-xs text-left tabular-nums">
                          <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                            <tr>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Date</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Faculty</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Room · Batch</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Scheduled</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Actual In / Out</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Late / Early Exit</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Proxy / Status</th>
                            </tr>
                          </thead>
                          <tbody className="divide-y divide-[#CCD3D9]/60">
                            {filteredPunctualityRows.slice(0, 150).map((p) => (
                              <tr key={p.task_id} className="hover:bg-[#F6F8FA]">
                                <td className="px-3 py-2 font-mono whitespace-nowrap">{p.date}</td>
                                <td className="px-3 py-2">
                                  <div className="cell-2line max-w-[200px]">
                                    <span className="font-mono font-bold text-[#3B4FBF]">
                                      {p.faculty_code}
                                    </span>{" "}
                                    {p.faculty_name}
                                  </div>
                                </td>
                                <td className="px-3 py-2">
                                  <div className="cell-2line max-w-[190px]">
                                    {p.room_no} · {p.batch_display}
                                  </div>
                                </td>
                                <td className="px-3 py-2 font-mono whitespace-nowrap">{p.scheduled_slot}</td>
                                <td className="px-3 py-2 font-mono whitespace-nowrap">
                                  {p.actual_in || "—"} / {p.actual_out || "—"}
                                </td>
                                <td className="px-3 py-2 whitespace-nowrap">
                                  {p.late_minutes > 0 ? (
                                    <span className="px-2 py-0.5 rounded-lg bg-rose-50 border border-rose-200 text-rose-700 font-bold text-[10px]">
                                      +{formatDurationMinutes(p.late_minutes)} late
                                    </span>
                                  ) : (
                                    <span className="px-2 py-0.5 rounded-lg bg-[#99A637]/15 border border-[#99A637]/50 text-[#010440] font-semibold text-[10px]">
                                      On Time
                                    </span>
                                  )}
                                  {p.early_exit_minutes > 0 && (
                                    <span className="ml-1 text-[10px] text-amber-700 font-semibold">
                                      (-{formatDurationMinutes(p.early_exit_minutes)})
                                    </span>
                                  )}
                                </td>
                                <td className="px-3 py-2 whitespace-nowrap">
                                  {p.is_substitute
                                    ? `Proxy: ${p.substitute_faculty_code || "SUB"}`
                                    : p.missed_before_next_class
                                    ? "Missed Exit"
                                    : p.status}
                                </td>
                              </tr>
                            ))}
                          </tbody>
                        </table>
                      </div>
                    )}

                    {currentTab === "wing_breaks" && data.tables.wing_break_analysis && (
                      <AdminWingBreakReportPanel
                        analysis={data.tables.wing_break_analysis}
                        searchQuery={tableSearch}
                      />
                    )}

                    {currentTab === "eod" && (
                      <div className="overflow-x-auto ocs-scroll border border-slate-200 rounded-lg">
                        <table className="w-full min-w-[640px] lg:min-w-0 text-xs text-left tabular-nums">
                          <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                            <tr>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Date</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Faculty</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Task &amp; Batch</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Slot</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Topic / Work Done</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Lect / Test</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Submitted At</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Status @ EOD</th>
                            </tr>
                          </thead>
                          <tbody className="divide-y divide-[#CCD3D9]/60">
                            {filteredEodRows.slice(0, 150).map((r) => (
                              <tr key={r.task_id} className="hover:bg-[#F6F8FA]">
                                <td className="px-3 py-2 font-mono whitespace-nowrap">{r.date}</td>
                                <td className="px-3 py-2">
                                  <div className="cell-2line max-w-[200px]">
                                    <span className="font-mono font-bold text-[#3B4FBF]">
                                      {r.faculty_code}
                                    </span>{" "}
                                    {r.faculty_name}
                                  </div>
                                </td>
                                <td className="px-3 py-2">
                                  <div className="cell-2line max-w-[220px]">
                                    {r.task_type ? `${r.task_type} · ` : ""}
                                    {r.batch_display} · {r.subject}
                                  </div>
                                </td>
                                <td className="px-3 py-2 font-mono whitespace-nowrap">{r.time_slot}</td>
                                <td className="px-3 py-2 font-semibold text-[#010440]">
                                  <div className="cell-2line max-w-[240px]">
                                    {r.topic_name ||
                                      r.test_name ||
                                      r.remarks ||
                                      (r.eod_status && r.eod_status !== "PENDING"
                                        ? "Logged @ EOD"
                                        : "Pending EOD Entry")}
                                  </div>
                                  {r.remarks && (r.topic_name || r.test_name) && (
                                    <div className="text-[10px] font-normal italic text-slate-600 truncate max-w-[240px]" title={r.remarks}>
                                      Remark: {r.remarks}
                                    </div>
                                  )}
                                  {r.daily_remark && (
                                    <div className="text-[10px] font-normal text-[#3B4FBF] truncate max-w-[240px]" title={r.daily_remark}>
                                      Day Remark: {r.daily_remark}
                                    </div>
                                  )}
                                </td>
                                <td className="px-3 py-2">
                                  <div className="cell-2line max-w-[200px]">
                                    {[
                                      r.lecture_no,
                                      r.test_name ? `Test: ${r.test_name}` : null,
                                    ]
                                      .filter(Boolean)
                                      .join(" · ") || "—"}
                                  </div>
                                </td>
                                <td className="px-3 py-2 font-mono text-[11px] text-slate-700 whitespace-nowrap">
                                  {r.submitted_at_label || "—"}
                                </td>
                                <td className="px-3 py-2 whitespace-nowrap">
                                  <div className="inline-flex items-center gap-1">
                                    <span
                                      className={`px-2 py-0.5 rounded-lg text-[10px] font-bold border ${
                                        r.eod_status === "COMPLETED" || r.eod_status === "SUBMITTED"
                                          ? "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                                          : r.eod_status === "IN_PROCESS"
                                            ? "bg-[#3B4FBF]/10 border-[#3B4FBF] text-[#3B4FBF]"
                                            : r.eod_status === "NOT_COMPLETED"
                                              ? "bg-rose-50 border-rose-300 text-rose-700"
                                              : "bg-[#F6F8FA] border-slate-200 text-slate-700"
                                      }`}
                                    >
                                      {String(r.eod_status).replace(/_/g, " ")}
                                    </span>
                                    {r.is_late_submission && (
                                      <span
                                        className="px-1.5 py-0.5 rounded-lg text-[10px] font-bold border border-amber-400 bg-amber-100 text-amber-950"
                                        title="Submitted after 12:00 AM midnight IST — linked to DPR_PENDING"
                                      >
                                        LATE +{r.late_by_minutes ?? 0}m
                                      </span>
                                    )}
                                  </div>
                                </td>
                              </tr>
                            ))}
                          </tbody>
                        </table>
                        {filteredEodRows.length > 150 && (
                          <div className="px-3 py-2 bg-[#F6F8FA] border-t border-slate-200 text-[11px] text-slate-700">
                            Showing first 150 of {filteredEodRows.length} rows — narrow date/search filters or export CSV for the full dataset.
                          </div>
                        )}
                      </div>
                    )}

                    {currentTab === "daily_dpr_compliance" && (
                      <div className="space-y-3">
                        <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-2 text-xs tabular-nums">
                          <button
                            type="button"
                            onClick={() => setComplianceBucketFilter("ALL")}
                            className={`text-left p-2.5 rounded-lg border btn-tactile ${
                              complianceBucketFilter === "ALL"
                                ? "bg-[#3B4FBF]/[0.10] text-[#010440] border-[#3B4FBF]/35"
                                : "bg-[#F6F8FA] text-[#010440] border-slate-200"
                            }`}
                          >
                            <div
                              className={`text-[10px] font-bold uppercase ${
                                complianceBucketFilter === "ALL"
                                  ? "text-[#CCD3D9]"
                                  : "text-[#4B71BF]"
                              }`}
                            >
                              On-Time Rate
                            </div>
                            <div className="text-base font-bold mt-0.5">
                              {complianceKpis.onTimeRatePct}%
                            </div>
                            <div
                              className={`text-[10px] ${
                                complianceBucketFilter === "ALL"
                                  ? "text-[#CCD3D9]"
                                  : "text-slate-600"
                              }`}
                            >
                              Cutoff: {complianceReport?.summary.cutoff_label || "11:59 PM IST"}
                            </div>
                          </button>

                          <button
                            type="button"
                            onClick={() => setComplianceBucketFilter("ON_TIME_FILLED")}
                            className={`text-left p-2.5 rounded-lg border btn-tactile ${
                              complianceBucketFilter === "ON_TIME_FILLED"
                                ? "bg-[#3B4FBF]/[0.10] text-[#010440] border-[#3B4FBF]/35"
                                : "bg-white text-[#010440] border-slate-200 hover:border-[#3B4FBF]/45"
                            }`}
                          >
                            <div
                              className={`text-[10px] font-bold uppercase ${
                                complianceBucketFilter === "ON_TIME_FILLED"
                                  ? "text-[#CCD3D9]"
                                  : "text-[#495113]"
                              }`}
                            >
                              On Time Filled
                            </div>
                            <div className="text-base font-bold mt-0.5">
                              {complianceKpis.onTime}
                            </div>
                            <div
                              className={`text-[10px] ${
                                complianceBucketFilter === "ON_TIME_FILLED"
                                  ? "text-[#CCD3D9]"
                                  : "text-slate-600"
                              }`}
                            >
                              All entries before cutoff
                            </div>
                          </button>

                          <button
                            type="button"
                            onClick={() => setComplianceBucketFilter("LATE_FILLED")}
                            className={`text-left p-2.5 rounded-lg border btn-tactile ${
                              complianceBucketFilter === "LATE_FILLED"
                                ? "bg-[#3B4FBF]/[0.10] text-[#010440] border-[#3B4FBF]/35"
                                : "bg-white text-[#010440] border-slate-200 hover:border-[#3B4FBF]/45"
                            }`}
                          >
                            <div
                              className={`text-[10px] font-bold uppercase ${
                                complianceBucketFilter === "LATE_FILLED"
                                  ? "text-[#CCD3D9]"
                                  : "text-[#3B4FBF]"
                              }`}
                            >
                              Late Filled
                            </div>
                            <div className="text-base font-bold mt-0.5">
                              {complianceKpis.late}
                            </div>
                            <div
                              className={`text-[10px] ${
                                complianceBucketFilter === "LATE_FILLED"
                                  ? "text-[#CCD3D9]"
                                  : "text-slate-600"
                              }`}
                            >
                              All entries after cutoff
                            </div>
                          </button>

                          <button
                            type="button"
                            onClick={() => setComplianceBucketFilter("PARTIAL")}
                            className={`text-left p-2.5 rounded-lg border btn-tactile ${
                              complianceBucketFilter === "PARTIAL"
                                ? "bg-[#3B4FBF]/[0.10] text-[#010440] border-[#3B4FBF]/35"
                                : "bg-white text-[#010440] border-slate-200 hover:border-[#3B4FBF]/45"
                            }`}
                          >
                            <div
                              className={`text-[10px] font-bold uppercase ${
                                complianceBucketFilter === "PARTIAL"
                                  ? "text-[#CCD3D9]"
                                  : "text-amber-800"
                              }`}
                            >
                              Some Filled
                            </div>
                            <div className="text-base font-bold mt-0.5">
                              {complianceKpis.partial}
                            </div>
                            <div
                              className={`text-[10px] ${
                                complianceBucketFilter === "PARTIAL"
                                  ? "text-[#CCD3D9]"
                                  : "text-slate-600"
                              }`}
                            >
                              Partial entries only
                            </div>
                          </button>

                          <button
                            type="button"
                            onClick={() => setComplianceBucketFilter("NOT_FILLED")}
                            className={`text-left p-2.5 rounded-lg border btn-tactile ${
                              complianceBucketFilter === "NOT_FILLED"
                                ? "bg-[#3B4FBF]/[0.10] text-[#010440] border-[#3B4FBF]/35"
                                : "bg-white text-[#010440] border-slate-200 hover:border-[#3B4FBF]/45"
                            }`}
                          >
                            <div
                              className={`text-[10px] font-bold uppercase ${
                                complianceBucketFilter === "NOT_FILLED"
                                  ? "text-[#CCD3D9]"
                                  : "text-rose-700"
                              }`}
                            >
                              Not Filled
                            </div>
                            <div className="text-base font-bold mt-0.5">
                              {complianceKpis.notFilled}
                            </div>
                            <div
                              className={`text-[10px] ${
                                complianceBucketFilter === "NOT_FILLED"
                                  ? "text-[#CCD3D9]"
                                  : "text-slate-600"
                              }`}
                            >
                              0 entries submitted
                            </div>
                          </button>

                          <button
                            type="button"
                            onClick={() => setComplianceBucketFilter("ON_LEAVE")}
                            className={`text-left p-2.5 rounded-lg border btn-tactile ${
                              complianceBucketFilter === "ON_LEAVE"
                                ? "bg-[#3B4FBF]/[0.10] text-[#010440] border-[#3B4FBF]/35"
                                : "bg-white text-[#010440] border-slate-200 hover:border-[#3B4FBF]/45"
                            }`}
                          >
                            <div
                              className={`text-[10px] font-bold uppercase ${
                                complianceBucketFilter === "ON_LEAVE"
                                  ? "text-[#CCD3D9]"
                                  : "text-slate-700"
                              }`}
                            >
                              On Leave
                            </div>
                            <div className="text-base font-bold text-[#010440] mt-0.5">
                              {complianceKpis.onLeave}
                            </div>
                            <div className="text-[10px] text-slate-600">Approved full-day off</div>
                          </button>
                        </div>

                        <div className="overflow-x-auto ocs-scroll border border-slate-200 rounded-lg">
                          <table className="w-full min-w-[720px] lg:min-w-0 text-xs text-left tabular-nums">
                            <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                              <tr>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">Date</th>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">Faculty</th>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">Wing</th>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">Filled / Expected</th>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">Done / In Proc / Inc</th>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">Submitted At (IST)</th>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">Status @ EOD</th>
                              </tr>
                            </thead>
                            <tbody className="divide-y divide-[#CCD3D9]/60">
                              {filteredComplianceRows.length === 0 ? (
                                <tr>
                                  <td colSpan={7} className="px-3 py-8 text-center text-slate-600">
                                    No DPR compliance records match the selected date or status filter.
                                  </td>
                                </tr>
                              ) : (
                                filteredComplianceRows.slice(0, 200).map((r) => (
                                  <tr key={r.row_key} className="hover:bg-[#F6F8FA]">
                                    <td className="px-3 py-2 font-mono whitespace-nowrap">
                                      {r.date}
                                    </td>
                                    <td className="px-3 py-2">
                                      <div className="cell-2line max-w-[220px]">
                                        <span className="font-mono font-bold text-[#3B4FBF]">
                                          {r.faculty_code || "—"}
                                        </span>{" "}
                                        <span className="font-semibold text-[#010440]">
                                          {r.faculty_name}
                                        </span>
                                      </div>
                                    </td>
                                    <td className="px-3 py-2 font-mono whitespace-nowrap">
                                      {r.campus_code}
                                    </td>
                                    <td className="px-3 py-2 font-mono whitespace-nowrap">
                                      <strong>{r.filled_count}</strong> / {r.expected_count}{" "}
                                      <span className="text-slate-600">({r.filled_pct}%)</span>
                                    </td>
                                    <td className="px-3 py-2 font-mono whitespace-nowrap">
                                      {r.completed_count} / {r.in_process_count} /{" "}
                                      {r.not_completed_count}
                                    </td>
                                    <td className="px-3 py-2 font-mono text-[11px] whitespace-nowrap">
                                      {r.submitted_at_label || "—"}
                                      {r.late_by_minutes > 0 && (
                                        <span className="ml-1.5 text-rose-700 font-bold">
                                          +{r.late_by_minutes}m
                                        </span>
                                      )}
                                      {r.daily_signoff_submitted && (
                                        <span className="ml-1.5 text-[10px] text-[#495113] font-semibold">
                                          Signed
                                        </span>
                                      )}
                                    </td>
                                    <td className="px-3 py-2 whitespace-nowrap">
                                      <span
                                        className={`px-2 py-0.5 rounded-lg border text-[10px] font-bold whitespace-nowrap ${
                                          r.compliance_bucket === "ON_TIME_FILLED"
                                            ? "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                                            : r.compliance_bucket === "LATE_FILLED"
                                              ? "bg-[#3B4FBF]/10 border-[#3B4FBF] text-[#3B4FBF]"
                                              : r.compliance_bucket === "PARTIAL"
                                                ? "bg-amber-100 border-amber-300 text-amber-950"
                                                : r.compliance_bucket === "NOT_FILLED"
                                                  ? "bg-rose-50 border-rose-300 text-rose-800"
                                                  : "bg-[#F6F8FA] border-slate-200 text-slate-700"
                                        }`}
                                      >
                                        {r.bucket_label}
                                      </span>
                                    </td>
                                  </tr>
                                ))
                              )}
                            </tbody>
                          </table>
                        </div>
                      </div>
                    )}

                    {currentTab === "penalty_cl_ledger" && (
                      <div className="space-y-3">
                        <div className="flex flex-wrap items-center justify-between gap-2 text-xs">
                          <div className="text-slate-700">
                            Month:{" "}
                            <strong className="font-mono text-[#010440]">
                              {data?.tables.penalty_cl_ledger?.billing_month || activeDateTo.slice(0, 7)}
                            </strong>{" "}
                            · Rule:{" "}
                            <strong>
                              {data?.tables.penalty_cl_ledger?.summary.points_per_half_cl ?? 9} pts ={" "}
                              {data?.tables.penalty_cl_ledger?.summary.cl_step ?? 0.5} CL
                            </strong>{" "}
                            · Total CL:{" "}
                            <strong className="text-rose-700">
                              {data?.tables.penalty_cl_ledger?.summary.total_cl_deducted ?? 0} CL
                            </strong>{" "}
                            · Carry-Forward:{" "}
                            <strong className="text-[#010440]">
                              {data?.tables.penalty_cl_ledger?.summary.total_closing_carry ?? 0} pts
                            </strong>
                          </div>
                          {canAllFaculty && (
                            <Link
                              href="/ca"
                              className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white hover:border-[#3B4FBF]/45 text-xs font-semibold text-[#3B4FBF]"
                            >
                              Open CA / Accounts Portal →
                            </Link>
                          )}
                        </div>
                        <div className="overflow-x-auto ocs-scroll border border-slate-200 rounded-lg">
                          <table className="w-full min-w-[760px] lg:min-w-0 text-xs text-left tabular-nums">
                            <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                              <tr>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">Faculty</th>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">Wing</th>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">Open Carry</th>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">Month Pts</th>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">Gross</th>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">CL Deducted</th>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">Next Carry</th>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">Reasons Breakdown</th>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">CA Status</th>
                                <th scope="col" className="px-3 py-2 text-right whitespace-nowrap">Notice</th>
                              </tr>
                            </thead>
                            <tbody className="divide-y divide-[#CCD3D9]/60">
                              {filteredClLedgerRows.length === 0 ? (
                                <tr>
                                  <td colSpan={10} className="px-3 py-8 text-center text-slate-600">
                                    No CL deduction statements generated for this month yet.
                                  </td>
                                </tr>
                              ) : (
                                filteredClLedgerRows.slice(0, 200).map((cl) => (
                                  <tr key={cl.id} className="hover:bg-[#F6F8FA]">
                                    <td className="px-3 py-2">
                                      <span className="font-mono font-bold text-[#3B4FBF]">
                                        {cl.faculty_code}
                                      </span>{" "}
                                      <span className="font-semibold text-[#010440]">
                                        {cl.faculty_name}
                                      </span>
                                    </td>
                                    <td className="px-3 py-2 font-mono whitespace-nowrap">
                                      {cl.campus_code}
                                    </td>
                                    <td className="px-3 py-2 font-mono whitespace-nowrap">
                                      {cl.opening_carry_forward_points}
                                    </td>
                                    <td className="px-3 py-2 font-mono whitespace-nowrap">
                                      +{cl.month_fault_points}
                                    </td>
                                    <td className="px-3 py-2 font-mono font-bold whitespace-nowrap">
                                      {cl.gross_points}
                                    </td>
                                    <td className="px-3 py-2 font-mono font-bold text-rose-700 whitespace-nowrap">
                                      {cl.cl_deducted} CL
                                    </td>
                                    <td className="px-3 py-2 font-mono whitespace-nowrap">
                                      {cl.closing_carry_forward_points} pts
                                    </td>
                                    <td className="px-3 py-2 max-w-[220px]">
                                      <div className="cell-2line text-[11px]">{cl.reasons_summary}</div>
                                    </td>
                                    <td className="px-3 py-2 whitespace-nowrap">
                                      <span
                                        className={`px-2 py-0.5 rounded-lg border text-[10px] font-bold ${
                                          cl.ca_status === "APPROVED"
                                            ? "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                                            : cl.ca_status === "RETURNED"
                                              ? "bg-rose-50 border-rose-300 text-rose-800"
                                              : "bg-[#3B4FBF]/10 border-[#3B4FBF] text-[#3B4FBF]"
                                        }`}
                                      >
                                        {cl.ca_status.replace(/_/g, " ")}
                                      </span>
                                    </td>
                                    <td className="px-3 py-2 text-right whitespace-nowrap">
                                      <button
                                        type="button"
                                        onClick={() =>
                                          void runDownload(() =>
                                            downloadClNoticePdf(
                                              cl.id,
                                              cl.faculty_code || undefined,
                                              cl.billing_month
                                            )
                                          )
                                        }
                                        className="px-2 py-1 rounded-lg border border-slate-200 bg-white hover:border-[#3B4FBF]/45 text-[11px] font-semibold"
                                      >
                                        PDF
                                      </button>
                                    </td>
                                  </tr>
                                ))
                              )}
                            </tbody>
                          </table>
                        </div>
                      </div>
                    )}

                    {currentTab === "staff_leaves" && (
                      <div className="overflow-x-auto ocs-scroll border border-slate-200 rounded-lg">
                        <table className="w-full min-w-[680px] lg:min-w-0 text-xs text-left tabular-nums">
                          <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                            <tr>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Date</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Person</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Role</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Wing</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Leave &amp; Scope</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Leave Status</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Coverage</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Substitute / Replacement</th>
                            </tr>
                          </thead>
                          <tbody className="divide-y divide-[#CCD3D9]/60">
                            {filteredStaffLeaveRows.slice(0, 200).map((lv) => (
                              <tr key={lv.leave_id} className="hover:bg-[#F6F8FA]">
                                <td className="px-3 py-2 font-mono whitespace-nowrap">{lv.date}</td>
                                <td className="px-3 py-2">
                                  <div className="font-semibold text-[#010440]">
                                    {lv.person_code ? (
                                      <span className="font-mono text-[#3B4FBF] mr-1">{lv.person_code}</span>
                                    ) : null}
                                    {lv.person_name}
                                  </div>
                                  {lv.reason && (
                                    <div className="text-[10px] text-slate-600 truncate max-w-[200px]">
                                      {lv.reason}
                                    </div>
                                  )}
                                </td>
                                <td className="px-3 py-2 whitespace-nowrap">{lv.role_label}</td>
                                <td className="px-3 py-2 font-mono whitespace-nowrap">{lv.campus_code}</td>
                                <td className="px-3 py-2 whitespace-nowrap">
                                  {lv.leave_type} · {lv.scope_label}
                                </td>
                                <td className="px-3 py-2 whitespace-nowrap">
                                  <span
                                    className={`px-2 py-0.5 rounded-lg border text-[10px] font-bold ${
                                      lv.status === "APPROVED"
                                        ? "bg-emerald-50 border-emerald-200 text-emerald-800"
                                        : lv.status === "PENDING"
                                        ? "bg-amber-50 border-amber-200 text-amber-800"
                                        : "bg-slate-100 border-slate-200 text-slate-700"
                                    }`}
                                  >
                                    {lv.status}
                                  </span>
                                </td>
                                <td className="px-3 py-2 whitespace-nowrap">
                                  <span
                                    className={`px-2 py-0.5 rounded-lg border text-[10px] font-bold ${
                                      lv.coverage_status === "COVERED"
                                        ? "bg-[#99A637]/20 border-[#99A637]/50 text-[#010440]"
                                        : lv.coverage_status === "UNCOVERED"
                                        ? "bg-rose-50 border-rose-200 text-rose-800"
                                        : lv.coverage_status === "PARTIAL"
                                        ? "bg-amber-50 border-amber-200 text-amber-900"
                                        : "bg-slate-50 border-slate-200 text-slate-700"
                                    }`}
                                  >
                                    {lv.coverage_status}
                                  </span>
                                  {lv.affected_count > 0 && (
                                    <span className="ml-1 text-[10px] text-slate-600">
                                      ({lv.affected_count - lv.uncovered_count}/{lv.affected_count})
                                    </span>
                                  )}
                                </td>
                                <td className="px-3 py-2 text-[#010440]">{lv.replacement_summary}</td>
                              </tr>
                            ))}
                            {filteredStaffLeaveRows.length === 0 && (
                              <tr>
                                <td colSpan={8} className="px-3 py-8 text-center text-slate-600">
                                  No staff leaves recorded in this range.
                                </td>
                              </tr>
                            )}
                          </tbody>
                        </table>
                      </div>
                    )}

                    {currentTab === "holidays" && (
                      <div className="space-y-4">
                        <div className="grid grid-cols-2 lg:grid-cols-4 gap-3 text-xs tabular-nums">
                          <div className="p-3 rounded-lg border border-slate-200 bg-[#F6F8FA]">
                            <p className="text-[10px] font-bold uppercase text-[#4B71BF]">Working / Calendar</p>
                            <p className="text-lg font-bold text-[#010440] mt-0.5">
                              {holidayLeaveReport?.summary.net_working_days ?? 0}d /{" "}
                              {holidayLeaveReport?.summary.total_calendar_days ?? 0}d
                            </p>
                          </div>
                          <div className="p-3 rounded-lg border border-amber-200 bg-amber-50/70">
                            <p className="text-[10px] font-bold uppercase text-amber-800">Institute Holidays</p>
                            <p className="text-lg font-bold text-amber-950 mt-0.5">
                              {holidayLeaveReport?.summary.total_holiday_days ?? 0}d
                              <span className="text-[11px] font-normal ml-1">
                                ({holidayLeaveReport?.summary.exam_days_count ?? 0} exam)
                              </span>
                            </p>
                          </div>
                          <div className="p-3 rounded-lg border border-slate-200 bg-[#F6F8FA]">
                            <p className="text-[10px] font-bold uppercase text-[#4B71BF]">Approved Leave Days</p>
                            <p className="text-lg font-bold text-[#010440] mt-0.5">
                              {holidayLeaveReport?.summary.total_personal_leave_days ?? 0}d
                              <span className="text-[11px] font-normal text-slate-600 ml-1">
                                ({holidayLeaveReport?.summary.people_with_leaves_count ?? 0} staff)
                              </span>
                            </p>
                          </div>
                          <div className="p-3 rounded-lg border border-[#99A637]/40 bg-[#F3F5E4]/60">
                            <p className="text-[10px] font-bold uppercase text-[#4E5A14]">Preserved Schedules</p>
                            <p className="text-lg font-bold text-[#4E5A14] mt-0.5">
                              {holidayLeaveReport?.summary.preserved_ocs_slots ?? 0} OCS
                              <span className="text-[11px] font-normal ml-1">
                                / {holidayLeaveReport?.summary.preserved_dpr_tasks ?? 0} DPR
                              </span>
                            </p>
                          </div>
                        </div>

                        {(holidayLeaveReport?.monthly_summary?.length || 0) > 0 && (
                          <div className="border border-slate-200 rounded-lg p-3 bg-white space-y-2">
                            <div className="flex flex-wrap items-center justify-between gap-2 text-[11px]">
                              <span className="font-bold text-[#010440]">
                                Monthly Holiday vs Exam vs Personal Leave Days
                              </span>
                              <div className="flex items-center gap-3 text-[10px] text-slate-700">
                                <span className="inline-flex items-center gap-1">
                                  <span className="w-2.5 h-2.5 rounded-sm bg-amber-400" /> Holidays
                                </span>
                                <span className="inline-flex items-center gap-1">
                                  <span className="w-2.5 h-2.5 rounded-sm bg-[#3B4FBF]" /> Exams
                                </span>
                                <span className="inline-flex items-center gap-1">
                                  <span className="w-2.5 h-2.5 rounded-sm bg-[#99A637]" /> Staff Leaves
                                </span>
                              </div>
                            </div>
                            <div className="space-y-1.5">
                              {(holidayLeaveReport?.monthly_summary || []).map((m) => {
                                const tot = Math.max(
                                  1,
                                  m.holiday_days + m.exam_days + m.personal_leave_days
                                );
                                return (
                                  <div key={m.month} className="flex items-center gap-2 text-[11px] tabular-nums">
                                    <span className="w-16 font-semibold text-[#010440] shrink-0">{m.label}</span>
                                    <div className="flex-1 h-4 bg-slate-100 rounded-sm overflow-hidden flex">
                                      <div
                                        className="bg-amber-400 h-full"
                                        style={{ width: `${(m.holiday_days / tot) * 100}%` }}
                                        title={`Holidays: ${m.holiday_days}d`}
                                      />
                                      <div
                                        className="bg-[#3B4FBF] h-full"
                                        style={{ width: `${(m.exam_days / tot) * 100}%` }}
                                        title={`Exams: ${m.exam_days}d`}
                                      />
                                      <div
                                        className="bg-[#99A637] h-full"
                                        style={{ width: `${(m.personal_leave_days / tot) * 100}%` }}
                                        title={`Staff Leaves: ${m.personal_leave_days}d`}
                                      />
                                    </div>
                                    <span className="w-36 text-right text-[10px] text-slate-700 shrink-0">
                                      {m.holiday_days}H · {m.exam_days}E · {m.personal_leave_days}L
                                    </span>
                                  </div>
                                );
                              })}
                            </div>
                          </div>
                        )}

                        <div className="flex flex-wrap items-center justify-between gap-2">
                          <h4 className="text-xs font-bold text-[#010440]">
                            Per-Person Holiday, Sunday Off &amp; Leave Summary ({filteredHolidayPeople.length})
                          </h4>
                          <div className="flex flex-wrap items-center gap-1.5">
                            <button
                              type="button"
                              onClick={() =>
                                void runDownload(() => downloadReportCsv("holiday_register", exportParams))
                              }
                              className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border border-slate-200 bg-white text-[#010440] text-[11px] font-semibold hover:bg-slate-50"
                            >
                              <Download className="w-3 h-3" />
                              Holiday Register CSV
                            </button>
                            <button
                              type="button"
                              onClick={() =>
                                void runDownload(() => downloadReportCsv("holiday_leave_summary", exportParams))
                              }
                              className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-[#3B4FBF] text-white text-[11px] font-semibold hover:bg-[#2E3FA0]"
                            >
                              <Download className="w-3 h-3" />
                              Leave Summary CSV
                            </button>
                            <button
                              type="button"
                              onClick={() =>
                                void runDownload(() => downloadReportCsv("sunday_duty_log", exportParams))
                              }
                              className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border border-[#3B4FBF]/40 bg-[#EEF1FA] text-[#010440] text-[11px] font-semibold hover:bg-[#E1E7F7]"
                            >
                              <Download className="w-3 h-3" />
                              Sunday Duty CSV
                            </button>
                          </div>
                        </div>

                        <div className="overflow-x-auto ocs-scroll border border-slate-200 rounded-lg">
                          <table className="w-full min-w-[780px] lg:min-w-0 text-xs text-left tabular-nums">
                            <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                              <tr>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">Staff / Teacher</th>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">Role · Wing</th>
                                <th scope="col" className="px-3 py-2 text-right whitespace-nowrap">Wing Hol.</th>
                                <th scope="col" className="px-3 py-2 text-right whitespace-nowrap">Approved</th>
                                <th scope="col" className="px-3 py-2 text-right whitespace-nowrap">CL/SL/EL/OD</th>
                                <th scope="col" className="px-3 py-2 text-right whitespace-nowrap">Pending</th>
                                <th scope="col" className="px-3 py-2 text-right whitespace-nowrap">Total Off</th>
                                <th scope="col" className="px-3 py-2 text-right whitespace-nowrap">Sun Off</th>
                                <th scope="col" className="px-3 py-2 text-right whitespace-nowrap">Sun Duty</th>
                                <th scope="col" className="px-3 py-2 text-right whitespace-nowrap">Net Working</th>
                                <th scope="col" className="px-3 py-2 whitespace-nowrap">Leave Dates</th>
                              </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                              {filteredHolidayPeople.slice(0, 200).map((p) => (
                                <tr key={p.person_key} className="hover:bg-[#F6F8FA]">
                                  <td className="px-3 py-2 whitespace-nowrap">
                                    <span className="font-semibold text-[#010440]">{p.name}</span>{" "}
                                    <span className="text-[10px] font-mono text-slate-600">({p.code})</span>
                                  </td>
                                  <td className="px-3 py-2 whitespace-nowrap text-[11px] text-slate-700">
                                    {p.role_label} · {p.campus_code}
                                  </td>
                                  <td className="px-3 py-2 text-right text-amber-800 font-semibold">
                                    {p.wing_holiday_days}d
                                  </td>
                                  <td className="px-3 py-2 text-right font-bold text-[#010440]">
                                    {p.approved_leave_days}d
                                  </td>
                                  <td className="px-3 py-2 text-right text-[11px] text-slate-700">
                                    {p.cl_days}/{p.sl_days}/{p.el_days}/{p.od_days}
                                  </td>
                                  <td className="px-3 py-2 text-right text-amber-700">{p.pending_leave_days}d</td>
                                  <td className="px-3 py-2 text-right font-bold text-rose-700">{p.total_days_off}d</td>
                                  <td className="px-3 py-2 text-right text-slate-700">{p.sunday_off_days ?? 0}</td>
                                  <td className="px-3 py-2 text-right font-bold text-[#3B4FBF]">
                                    {(p.sunday_duty_days ?? 0) > 0 ? `${p.sunday_duty_days}d (${Math.round(((p.sunday_duty_minutes ?? 0) / 60) * 10) / 10}h)` : "—"}
                                  </td>
                                  <td className="px-3 py-2 text-right font-bold text-[#4E5A14]">
                                    {p.net_working_days}d
                                  </td>
                                  <td className="px-3 py-2 text-[10px] text-slate-700 max-w-[220px]">
                                    {p.leave_dates.length > 0 ? p.leave_dates.join(", ") : "—"}
                                  </td>
                                </tr>
                              ))}
                              {filteredHolidayPeople.length === 0 && (
                                <tr>
                                  <td colSpan={11} className="px-3 py-6 text-center text-slate-600">
                                    No staff holiday/leave records found in this date range.
                                  </td>
                                </tr>
                              )}
                            </tbody>
                          </table>
                        </div>

                        <div className="space-y-1.5">
                          <h4 className="text-xs font-bold text-[#010440]">
                            Sunday Duty Log — Faculty Called on Weekly Off ({holidayLeaveReport?.sunday_duty_records?.length ?? 0})
                          </h4>
                          <div className="overflow-x-auto ocs-scroll border border-slate-200 rounded-lg">
                            <table className="w-full min-w-[680px] lg:min-w-0 text-xs text-left tabular-nums">
                              <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                                <tr>
                                  <th scope="col" className="px-3 py-2 whitespace-nowrap">Sunday Date</th>
                                  <th scope="col" className="px-3 py-2 whitespace-nowrap">Faculty</th>
                                  <th scope="col" className="px-3 py-2 whitespace-nowrap">Wing</th>
                                  <th scope="col" className="px-3 py-2 text-right whitespace-nowrap">Slots</th>
                                  <th scope="col" className="px-3 py-2 text-right whitespace-nowrap">Duty Hours</th>
                                  <th scope="col" className="px-3 py-2 whitespace-nowrap">Task Types</th>
                                  <th scope="col" className="px-3 py-2">Note</th>
                                </tr>
                              </thead>
                              <tbody className="divide-y divide-slate-100">
                                {(holidayLeaveReport?.sunday_duty_records || []).map((sd, idx) => (
                                  <tr key={`${sd.schedule_date}-${sd.faculty_id}-${idx}`} className="hover:bg-[#F6F8FA]">
                                    <td className="px-3 py-2 font-mono font-semibold whitespace-nowrap">{sd.schedule_date}</td>
                                    <td className="px-3 py-2 whitespace-nowrap font-semibold text-[#010440]">
                                      {sd.faculty_code} · {sd.faculty_name}
                                    </td>
                                    <td className="px-3 py-2 whitespace-nowrap font-semibold text-[#4B71BF]">{sd.campus_code}</td>
                                    <td className="px-3 py-2 text-right">{sd.slots_count}</td>
                                    <td className="px-3 py-2 text-right font-bold text-[#3B4FBF]">{sd.duty_hours}h ({sd.duty_minutes}m)</td>
                                    <td className="px-3 py-2 whitespace-nowrap text-[11px]">{sd.task_types}</td>
                                    <td className="px-3 py-2 text-[11px] text-slate-700">{sd.override_note}</td>
                                  </tr>
                                ))}
                                {(holidayLeaveReport?.sunday_duty_records?.length ?? 0) === 0 && (
                                  <tr>
                                    <td colSpan={7} className="px-3 py-5 text-center text-slate-600">
                                      No faculty called for Sunday duty in this date range.
                                    </td>
                                  </tr>
                                )}
                              </tbody>
                            </table>
                          </div>
                        </div>

                        <div className="space-y-1.5">
                          <h4 className="text-xs font-bold text-[#010440]">
                            Academic Calendar Register ({filteredHolidayDays.length})
                          </h4>
                          <div className="overflow-x-auto ocs-scroll border border-slate-200 rounded-lg">
                            <table className="w-full min-w-[680px] lg:min-w-0 text-xs text-left tabular-nums">
                              <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                                <tr>
                                  <th scope="col" className="px-3 py-2 whitespace-nowrap">Date</th>
                                  <th scope="col" className="px-3 py-2 whitespace-nowrap">Wing</th>
                                  <th scope="col" className="px-3 py-2 whitespace-nowrap">Type</th>
                                  <th scope="col" className="px-3 py-2">Title</th>
                                  <th scope="col" className="px-3 py-2 whitespace-nowrap">Applies To</th>
                                  <th scope="col" className="px-3 py-2 text-right whitespace-nowrap">Weight</th>
                                  <th scope="col" className="px-3 py-2 whitespace-nowrap">Lock</th>
                                  <th scope="col" className="px-3 py-2 whitespace-nowrap">Preserved (OCS/DPR)</th>
                                </tr>
                              </thead>
                              <tbody className="divide-y divide-slate-100">
                                {filteredHolidayDays.slice(0, 200).map((d) => (
                                  <tr key={d.id} className="hover:bg-[#F6F8FA]">
                                    <td className="px-3 py-2 font-mono font-semibold whitespace-nowrap">
                                      {d.calendar_date}
                                    </td>
                                    <td className="px-3 py-2 whitespace-nowrap font-semibold text-[#4B71BF]">
                                      {d.campus_code}
                                    </td>
                                    <td className="px-3 py-2 whitespace-nowrap font-bold">{d.day_type}</td>
                                    <td className="px-3 py-2 font-semibold text-[#010440]">{d.title}</td>
                                    <td className="px-3 py-2 whitespace-nowrap text-[11px]">{d.applies_to}</td>
                                    <td className="px-3 py-2 text-right font-semibold">{d.day_weight}d</td>
                                    <td className="px-3 py-2 whitespace-nowrap text-[10px] font-bold">
                                      {d.blocks_schedule ? "LOCKED" : "OPEN"}
                                    </td>
                                    <td className="px-3 py-2 whitespace-nowrap text-[11px]">
                                      {d.preserved_ocs_slots} / {d.preserved_dpr_tasks}
                                    </td>
                                  </tr>
                                ))}
                                {filteredHolidayDays.length === 0 && (
                                  <tr>
                                    <td colSpan={8} className="px-3 py-6 text-center text-slate-600">
                                      No holidays or exam days declared in this range.
                                    </td>
                                  </tr>
                                )}
                              </tbody>
                            </table>
                          </div>
                        </div>
                      </div>
                    )}

                    {currentTab === "scheduler_submissions" && (
                      <div className="space-y-4">
                        <div className="px-3.5 py-2 rounded-lg border border-[#3B4FBF]/30 bg-[#EEF1FA] text-[#010440] text-[11px] flex flex-wrap items-center justify-between gap-2">
                          <span>
                            <strong>Fixed Scheduler Submission Cutoff:</strong>{" "}
                            <span className="font-mono font-bold">
                              {schedulerReport?.cutoff_label || "05:00 PM IST (Prev Day)"}
                            </span>{" "}
                            — {schedulerReport?.no_cap_note || "Late submissions are never blocked; Early / Late minutes are logged for Academic Head."}
                          </span>
                          <div className="flex flex-wrap items-center gap-1.5">
                            <button
                              type="button"
                              onClick={() =>
                                void runDownload(() => downloadReportCsv("scheduler_wing_summary", exportParams))
                              }
                              className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border border-slate-200 bg-white text-[#010440] text-[11px] font-semibold hover:bg-slate-50"
                            >
                              <Download className="w-3 h-3" />
                              Wings CSV
                            </button>
                            <button
                              type="button"
                              onClick={() =>
                                void runDownload(() => downloadReportCsv("scheduler_submissions", exportParams))
                              }
                              className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-[#3B4FBF] text-white text-[11px] font-semibold hover:bg-[#2E3FA0]"
                            >
                              <Download className="w-3 h-3" />
                              Daily Log CSV
                            </button>
                          </div>
                        </div>

                        <div className="grid grid-cols-2 lg:grid-cols-4 gap-3 text-xs tabular-nums">
                          <div className="p-3 rounded-lg border border-slate-200 bg-[#F6F8FA]">
                            <p className="text-[10px] font-bold uppercase text-[#4B71BF]">On-Time Rate</p>
                            <p className="text-lg font-bold text-[#4E5A14] mt-0.5">
                              {schedulerReport?.summary.on_time_rate_pct ?? 0}%
                              <span className="text-[11px] font-normal text-slate-600 ml-1">
                                ({schedulerReport?.summary.total_expected ?? 0} exp.)
                              </span>
                            </p>
                          </div>
                          <div className="p-3 rounded-lg border border-[#99A637]/40 bg-[#F3F5E4]/70">
                            <p className="text-[10px] font-bold uppercase text-[#4E5A14]">Early / Exact On-Time</p>
                            <p className="text-lg font-bold text-[#4E5A14] mt-0.5">
                              {schedulerReport?.summary.early_count ?? 0}
                              <span className="text-[11px] font-normal ml-1">
                                early · {schedulerReport?.summary.on_time_count ?? 0} exact
                              </span>
                            </p>
                          </div>
                          <div className="p-3 rounded-lg border border-amber-200 bg-amber-50/70">
                            <p className="text-[10px] font-bold uppercase text-amber-800">Late Submitted</p>
                            <p className="text-lg font-bold text-amber-950 mt-0.5">
                              {schedulerReport?.summary.late_count ?? 0}
                              <span className="text-[11px] font-normal ml-1">
                                ({schedulerReport?.summary.post_cutoff_edits_count ?? 0} post-edits)
                              </span>
                            </p>
                          </div>
                          <div className="p-3 rounded-lg border border-rose-200 bg-rose-50/70">
                            <p className="text-[10px] font-bold uppercase text-rose-800">Not Sub. / Auto-Only</p>
                            <p className="text-lg font-bold text-rose-800 mt-0.5">
                              {schedulerReport?.summary.not_submitted_count ?? 0}
                              <span className="text-[11px] font-normal ml-1">
                                pending · {schedulerReport?.summary.auto_only_count ?? 0} auto
                              </span>
                            </p>
                          </div>
                        </div>

                        {(schedulerReport?.wing_summary?.length || 0) > 0 && (
                          <div className="border border-slate-200 rounded-lg p-3 bg-white space-y-2">
                            <div className="flex flex-wrap items-center justify-between gap-2 text-[11px]">
                              <span className="font-bold text-[#010440]">
                                All-Wings Submission Punctuality Comparison
                              </span>
                              <div className="flex flex-wrap items-center gap-3 text-[10px] text-slate-700">
                                <span className="inline-flex items-center gap-1">
                                  <span className="w-2.5 h-2.5 rounded-sm bg-[#99A637]" /> Early / On-Time
                                </span>
                                <span className="inline-flex items-center gap-1">
                                  <span className="w-2.5 h-2.5 rounded-sm bg-amber-400" /> Late
                                </span>
                                <span className="inline-flex items-center gap-1">
                                  <span className="w-2.5 h-2.5 rounded-sm bg-rose-400" /> Auto / Not Submitted
                                </span>
                              </div>
                            </div>
                            <div className="space-y-1.5">
                              {(schedulerReport?.wing_summary || []).map((ws) => {
                                const good = ws.early_count + ws.on_time_count;
                                const miss = ws.auto_only_count + ws.not_submitted_count;
                                const tot = Math.max(1, ws.expected);
                                return (
                                  <div key={ws.campus_id} className="flex items-center gap-2 text-[11px] tabular-nums">
                                    <span className="w-16 font-bold text-[#010440] shrink-0">{ws.campus_code}</span>
                                    <div className="flex-1 h-4 bg-slate-100 rounded-sm overflow-hidden flex">
                                      <div
                                        className="bg-[#99A637] h-full"
                                        style={{ width: `${(good / tot) * 100}%` }}
                                      />
                                      <div
                                        className="bg-amber-400 h-full"
                                        style={{ width: `${(ws.late_count / tot) * 100}%` }}
                                      />
                                      <div
                                        className="bg-rose-400 h-full"
                                        style={{ width: `${(miss / tot) * 100}%` }}
                                      />
                                    </div>
                                    <span className="w-44 text-right text-[10px] text-slate-700 shrink-0">
                                      {ws.on_time_rate_pct}% · {good}E · {ws.late_count}L · {miss}M
                                    </span>
                                  </div>
                                );
                              })}
                            </div>
                          </div>
                        )}

                        {(schedulerReport?.scheduler_summary?.length || 0) > 0 && (
                          <div className="space-y-1.5">
                            <h4 className="text-xs font-bold text-[#010440]">
                              Scheduler-Wise Early vs Late Summary
                            </h4>
                            <div className="overflow-x-auto ocs-scroll border border-slate-200 rounded-lg">
                              <table className="w-full min-w-[640px] lg:min-w-0 text-xs text-left tabular-nums">
                                <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                                  <tr>
                                    <th scope="col" className="px-3 py-2">Scheduler</th>
                                    <th scope="col" className="px-3 py-2">Wings</th>
                                    <th scope="col" className="px-3 py-2 text-right">Total</th>
                                    <th scope="col" className="px-3 py-2 text-right">Early</th>
                                    <th scope="col" className="px-3 py-2 text-right">On Time</th>
                                    <th scope="col" className="px-3 py-2 text-right">Late</th>
                                    <th scope="col" className="px-3 py-2 text-right">Avg Var</th>
                                    <th scope="col" className="px-3 py-2 text-right">Max Late</th>
                                    <th scope="col" className="px-3 py-2 text-right">On-Time %</th>
                                  </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100">
                                  {(schedulerReport?.scheduler_summary || []).map((ss) => (
                                    <tr key={ss.scheduler_name} className="hover:bg-[#F6F8FA]">
                                      <td className="px-3 py-2 font-semibold text-[#010440]">{ss.scheduler_name}</td>
                                      <td className="px-3 py-2 font-mono text-[#4B71BF]">{ss.wings}</td>
                                      <td className="px-3 py-2 text-right font-semibold">{ss.total_submissions}</td>
                                      <td className="px-3 py-2 text-right text-[#4E5A14] font-semibold">{ss.early_count}</td>
                                      <td className="px-3 py-2 text-right">{ss.on_time_count}</td>
                                      <td className="px-3 py-2 text-right text-amber-800 font-bold">{ss.late_count}</td>
                                      <td className="px-3 py-2 text-right font-mono">
                                        {ss.avg_variance_minutes > 0 ? `+${ss.avg_variance_minutes}m` : `${ss.avg_variance_minutes}m`}
                                      </td>
                                      <td className="px-3 py-2 text-right font-mono text-rose-700">
                                        {ss.max_late_minutes > 0 ? `+${ss.max_late_minutes}m` : "—"}
                                      </td>
                                      <td className="px-3 py-2 text-right font-bold">{ss.on_time_rate_pct}%</td>
                                    </tr>
                                  ))}
                                </tbody>
                              </table>
                            </div>
                          </div>
                        )}

                        <div className="space-y-1.5">
                          <h4 className="text-xs font-bold text-[#010440]">
                            Date × Wing Submission Audit ({filteredSchedulerRows.length})
                          </h4>
                          <div className="overflow-x-auto ocs-scroll border border-slate-200 rounded-lg">
                            <table className="w-full min-w-[760px] lg:min-w-0 text-xs text-left tabular-nums">
                              <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                                <tr>
                                  <th scope="col" className="px-3 py-2 whitespace-nowrap">Schedule Date</th>
                                  <th scope="col" className="px-3 py-2 whitespace-nowrap">Wing</th>
                                  <th scope="col" className="px-3 py-2 whitespace-nowrap">Deadline (IST)</th>
                                  <th scope="col" className="px-3 py-2 whitespace-nowrap">Submitted At</th>
                                  <th scope="col" className="px-3 py-2 whitespace-nowrap">Scheduler</th>
                                  <th scope="col" className="px-3 py-2 text-right whitespace-nowrap">Slots</th>
                                  <th scope="col" className="px-3 py-2 whitespace-nowrap">Status</th>
                                  <th scope="col" className="px-3 py-2 whitespace-nowrap">Early / Late</th>
                                  <th scope="col" className="px-3 py-2 text-right whitespace-nowrap">Post-Edits</th>
                                </tr>
                              </thead>
                              <tbody className="divide-y divide-slate-100">
                                {filteredSchedulerRows.slice(0, 200).map((dr, idx) => (
                                  <tr key={`${dr.schedule_date}-${dr.campus_id}-${idx}`} className="hover:bg-[#F6F8FA]">
                                    <td className="px-3 py-2 font-mono font-semibold whitespace-nowrap">{dr.schedule_date}</td>
                                    <td className="px-3 py-2 font-bold text-[#4B71BF] whitespace-nowrap">{dr.campus_code}</td>
                                    <td className="px-3 py-2 font-mono text-[11px] whitespace-nowrap">{dr.deadline_ist}</td>
                                    <td className="px-3 py-2 font-mono text-[11px] whitespace-nowrap">{dr.submitted_at_ist}</td>
                                    <td className="px-3 py-2 whitespace-nowrap">{dr.scheduler_name}</td>
                                    <td className="px-3 py-2 text-right">{dr.slots_count}</td>
                                    <td className="px-3 py-2 whitespace-nowrap">
                                      <span
                                        className={`px-1.5 py-0.5 rounded-md text-[10px] font-bold ${
                                          dr.status === "EARLY" || dr.status === "ON_TIME"
                                            ? "bg-[#F3F5E4] text-[#4E5A14]"
                                            : dr.status === "LATE"
                                            ? "bg-amber-100 text-amber-950"
                                            : dr.status === "HOLIDAY_EXEMPT"
                                            ? "bg-slate-100 text-slate-700"
                                            : "bg-rose-100 text-rose-800"
                                        }`}
                                      >
                                        {dr.status}
                                      </span>
                                    </td>
                                    <td className="px-3 py-2 font-semibold whitespace-nowrap">{dr.variance_label}</td>
                                    <td className="px-3 py-2 text-right">{dr.post_cutoff_edits_count}</td>
                                  </tr>
                                ))}
                                {filteredSchedulerRows.length === 0 && (
                                  <tr>
                                    <td colSpan={9} className="px-3 py-6 text-center text-slate-600">
                                      No scheduled days found in this date range.
                                    </td>
                                  </tr>
                                )}
                              </tbody>
                            </table>
                          </div>
                        </div>
                      </div>
                    )}

                    {currentTab === "governance" && (
                      <div className="overflow-x-auto ocs-scroll border border-slate-200 rounded-lg">
                        <table className="w-full min-w-[620px] lg:min-w-0 text-xs text-left tabular-nums">
                          <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                            <tr>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Date</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Type</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Faculty</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Category</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Subject / Reason</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Status</th>
                              <th scope="col" className="px-3 py-2 whitespace-nowrap">Delivery / Outcome</th>
                            </tr>
                          </thead>
                          <tbody className="divide-y divide-[#CCD3D9]/60">
                            {filteredGovernanceRows.slice(0, 200).map((r) => (
                              <tr key={r.record_key} className="hover:bg-[#F6F8FA]">
                                <td className="px-3 py-2 font-mono whitespace-nowrap">{r.date}</td>
                                <td className="px-3 py-2 font-bold whitespace-nowrap">{r.kind}</td>
                                <td className="px-3 py-2">
                                  <div className="cell-2line max-w-[190px]">
                                    <span className="font-mono font-bold text-[#3B4FBF]">
                                      {r.faculty_code}
                                    </span>{" "}
                                    {r.faculty_name}
                                  </div>
                                </td>
                                <td className="px-3 py-2 whitespace-nowrap">
                                  {r.category} ({r.severity})
                                </td>
                                <td className="px-3 py-2 font-semibold text-[#010440]">
                                  <div className="cell-2line max-w-[220px]">{r.title}</div>
                                </td>
                                <td className="px-3 py-2 font-mono whitespace-nowrap">{r.status}</td>
                                <td className="px-3 py-2 text-slate-700">
                                  <div className="cell-2line max-w-[220px]">{r.outcome_note}</div>
                                </td>
                              </tr>
                            ))}
                          </tbody>
                        </table>
                      </div>
                    )}
                  </div>
                )}

                {currentTab === "question_papers" && questionPapersReport && (
                  <div className="space-y-4">
                    <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-7 gap-2.5 text-xs tabular-nums">
                      <div className="p-3 rounded-lg border border-slate-200 bg-[#F6F8FA]">
                        <div className="text-[10px] font-bold uppercase text-[#4B71BF]">Total Assigned</div>
                        <div className="text-lg font-bold text-[#010440] mt-0.5">
                          {questionPapersReport.summary.total_assigned}
                        </div>
                        <div className="text-[10px] text-slate-600">
                          {questionPapersReport.summary.pending_upcoming} upcoming
                        </div>
                      </div>
                      <div className="p-3 rounded-lg border border-[#99A637]/60 bg-[#99A637]/15">
                        <div className="text-[10px] font-bold uppercase text-[#495113]">On Time</div>
                        <div className="text-lg font-bold text-[#010440] mt-0.5">
                          {questionPapersReport.summary.submitted_on_time}
                        </div>
                        <div className="text-[10px] text-slate-700">
                          {questionPapersReport.summary.on_time_rate_pct}% rate
                        </div>
                      </div>
                      <div className="p-3 rounded-lg border border-amber-300 bg-amber-50">
                        <div className="text-[10px] font-bold uppercase text-amber-900">Submitted Late</div>
                        <div className="text-lg font-bold text-amber-950 mt-0.5">
                          {questionPapersReport.summary.submitted_late}
                        </div>
                        <div className="text-[10px] text-amber-800">PAPER_DELAY queue</div>
                      </div>
                      <div className="p-3 rounded-lg border border-rose-300 bg-rose-50">
                        <div className="text-[10px] font-bold uppercase text-rose-800">Overdue / Missing</div>
                        <div className="text-lg font-bold text-rose-900 mt-0.5">
                          {questionPapersReport.summary.overdue_not_submitted}
                        </div>
                        <div className="text-[10px] text-rose-700">Past deadline</div>
                      </div>
                      <div className="p-3 rounded-lg border border-indigo-200 bg-indigo-50">
                        <div className="text-[10px] font-bold uppercase text-indigo-800">Awaiting Q &amp; A</div>
                        <div className="text-lg font-bold text-indigo-950 mt-0.5">
                          {questionPapersReport.summary.awaiting_qa_approval ?? 0}
                        </div>
                        <div className="text-[10px] text-indigo-700">
                          {questionPapersReport.summary.changes_requested ?? 0} revision req.
                        </div>
                      </div>
                      <div className="p-3 rounded-lg border border-slate-200 bg-[#F6F8FA]">
                        <div className="text-[10px] font-bold uppercase text-[#4B71BF]">Final Approved</div>
                        <div className="text-lg font-bold text-[#010440] mt-0.5">
                          {questionPapersReport.summary.approved_final ?? questionPapersReport.summary.verified_count}
                        </div>
                        <div className="text-[10px] text-slate-600">Q &amp; A Manager OK</div>
                      </div>
                      <div className="p-3 rounded-lg border border-slate-200 bg-[#F6F8FA]">
                        <div className="text-[10px] font-bold uppercase text-[#4B71BF]">Corrections / Notices</div>
                        <div className="text-lg font-bold text-[#010440] mt-0.5">
                          {questionPapersReport.summary.total_corrections} / {questionPapersReport.summary.notices_linked}
                        </div>
                        <div className="text-[10px] text-slate-600">Errors · Notices</div>
                      </div>
                    </div>

                    {filteredQuestionPaperFaculty.length > 0 && (
                      <div className="overflow-x-auto ocs-scroll border border-slate-200 rounded-lg">
                        <table className="w-full min-w-[680px] text-xs text-left tabular-nums">
                          <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                            <tr>
                              <th scope="col" className="px-3 py-2">Faculty</th>
                              <th scope="col" className="px-3 py-2">Wing</th>
                              <th scope="col" className="px-3 py-2 text-right">Assigned</th>
                              <th scope="col" className="px-3 py-2 text-right">On Time</th>
                              <th scope="col" className="px-3 py-2 text-right">Late</th>
                              <th scope="col" className="px-3 py-2 text-right">Not Submitted</th>
                              <th scope="col" className="px-3 py-2 text-right">Verified</th>
                              <th scope="col" className="px-3 py-2 text-right">Corrections</th>
                              <th scope="col" className="px-3 py-2 text-right">Rules / Notices</th>
                              <th scope="col" className="px-3 py-2 text-right">On-Time %</th>
                            </tr>
                          </thead>
                          <tbody className="divide-y divide-[#CCD3D9]/60">
                            {filteredQuestionPaperFaculty.slice(0, 200).map((f) => (
                              <tr key={f.faculty_id} className="hover:bg-[#F6F8FA]">
                                <td className="px-3 py-2 font-semibold text-[#010440]">
                                  <span className="font-mono text-[#3B4FBF] font-bold">{f.faculty_code}</span>{" "}
                                  {f.faculty_name}
                                </td>
                                <td className="px-3 py-2 font-mono">{f.campus_code}</td>
                                <td className="px-3 py-2 text-right font-bold">{f.assigned}</td>
                                <td className="px-3 py-2 text-right text-[#495113] font-bold">{f.on_time}</td>
                                <td className="px-3 py-2 text-right text-amber-800 font-bold">{f.late}</td>
                                <td className="px-3 py-2 text-right text-rose-700 font-bold">{f.overdue_not_submitted}</td>
                                <td className="px-3 py-2 text-right">{f.verified}</td>
                                <td className="px-3 py-2 text-right">{f.corrections}</td>
                                <td className="px-3 py-2 text-right">{f.notices_linked}</td>
                                <td className="px-3 py-2 text-right font-mono font-bold">{f.on_time_rate_pct}%</td>
                              </tr>
                            ))}
                          </tbody>
                        </table>
                      </div>
                    )}

                    <div className="overflow-x-auto ocs-scroll border border-slate-200 rounded-lg">
                      <table className="w-full min-w-[780px] text-xs text-left tabular-nums">
                        <thead className="bg-[#F6F8FA] text-[#010440] border-b border-slate-200 text-[11px] font-semibold">
                          <tr>
                            <th scope="col" className="px-3 py-2">Paper Title &amp; Batch</th>
                            <th scope="col" className="px-3 py-2">Faculty</th>
                            <th scope="col" className="px-3 py-2">Exam Type</th>
                            <th scope="col" className="px-3 py-2">Deadline (IST)</th>
                            <th scope="col" className="px-3 py-2">Submitted (IST)</th>
                            <th scope="col" className="px-3 py-2">Delay</th>
                            <th scope="col" className="px-3 py-2">Status</th>
                            <th scope="col" className="px-3 py-2 text-right">Corrections</th>
                            <th scope="col" className="px-3 py-2">Fault Rule &amp; Notice</th>
                          </tr>
                        </thead>
                        <tbody className="divide-y divide-[#CCD3D9]/60">
                          {filteredQuestionPaperTasks.length === 0 ? (
                            <tr>
                              <td colSpan={9} className="px-3 py-6 text-center text-slate-600">
                                No question paper tasks match this date range or search filter.
                              </td>
                            </tr>
                          ) : (
                            filteredQuestionPaperTasks.slice(0, 200).map((t) => (
                              <tr key={t.id} className="hover:bg-[#F6F8FA]">
                                <td className="px-3 py-2">
                                  <div className="font-semibold text-[#010440]">{t.title}</div>
                                  <div className="text-[10px] text-slate-600">
                                    {[t.batch_label, t.subject, t.question_count ? `${t.question_count} Qs` : null]
                                      .filter(Boolean)
                                      .join(" · ") || "—"}
                                  </div>
                                </td>
                                <td className="px-3 py-2 whitespace-nowrap">
                                  <span className="font-mono font-bold text-[#3B4FBF]">{t.faculty_code}</span>{" "}
                                  {t.faculty_name}
                                </td>
                                <td className="px-3 py-2 whitespace-nowrap">{t.exam_type}</td>
                                <td className="px-3 py-2 font-mono text-[11px] whitespace-nowrap">{t.due_at_label}</td>
                                <td className="px-3 py-2 font-mono text-[11px] whitespace-nowrap">
                                  {t.submitted_at_label || "—"}
                                </td>
                                <td className="px-3 py-2 font-mono text-[11px] text-rose-700 font-bold whitespace-nowrap">
                                  {t.late_by_label ? `+${t.late_by_label}` : "On Time"}
                                </td>
                                <td className="px-3 py-2 whitespace-nowrap">
                                  <span
                                    className={`px-2 py-0.5 rounded-lg border text-[10px] font-bold ${
                                      t.effective_status === "OVERDUE"
                                        ? "bg-rose-50 border-rose-300 text-rose-800"
                                        : t.effective_status === "CHANGES_REQUESTED"
                                          ? "bg-orange-50 border-orange-300 text-orange-900"
                                          : t.effective_status === "SUBMITTED_LATE"
                                            ? "bg-amber-50 border-amber-300 text-amber-900"
                                            : t.effective_status === "SUBMITTED_ON_TIME"
                                              ? "bg-indigo-50 border-indigo-300 text-indigo-900"
                                              : t.effective_status === "VERIFIED"
                                                ? "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                                                : "bg-[#3B4FBF]/10 border-[#3B4FBF]/40 text-[#3B4FBF]"
                                    }`}
                                  >
                                    {t.effective_status_label}
                                  </span>
                                </td>
                                <td className="px-3 py-2 text-right font-mono font-bold">
                                  {t.correction_count || 0}
                                </td>
                                <td className="px-3 py-2 text-[11px]">
                                  <div className="space-y-0.5">
                                    {t.delay_penalty && (
                                      <div className="font-mono text-amber-900 font-semibold">
                                        {t.delay_penalty.rule_code} (+{t.delay_penalty.total_points} pt)
                                      </div>
                                    )}
                                    {t.correction_penalty && (
                                      <div className="font-mono text-rose-800 font-semibold">
                                        {t.correction_penalty.rule_code} (+{t.correction_penalty.total_points} pt)
                                      </div>
                                    )}
                                    {t.linked_notice && (
                                      <div className="text-[#3B4FBF] font-semibold">
                                        {t.linked_notice.reference_no || `Notice #${t.linked_notice.id}`}
                                      </div>
                                    )}
                                    {!t.delay_penalty && !t.correction_penalty && !t.linked_notice && "—"}
                                  </div>
                                </td>
                              </tr>
                            ))
                          )}
                        </tbody>
                      </table>
                    </div>
                  </div>
                )}
              </div>
            </div>
          </>
        )
      )}
    </div>
  );
}
