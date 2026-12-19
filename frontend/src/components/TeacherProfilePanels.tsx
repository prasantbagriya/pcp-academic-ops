"use client";

import { useCallback, useEffect, useMemo, useState } from "react";
import Link from "next/link";
import {
  AlertTriangle,
  BellRing,
  BookOpenCheck,
  CalendarOff,
  CheckCircle2,
  Download,
  ExternalLink,
  Eye,
  EyeOff,
  FileText,
  Headset,
  KeyRound,
  Plus,
  RefreshCw,
  Shield,
  Smartphone,
} from "lucide-react";
import type { TeacherScopedPlanItem } from "@/components/DspTeacherPlansDrawer";
import { InfoHint } from "@/components/InfoHint";
import { LoadingState } from "@/components/LoadingState";
import { NoticeCompactCard, NoticeDetailDrawer } from "@/components/NoticeDetailDrawer";
import {
  ApiError,
  apiRequest,
  downloadFormalNoticePdf,
  downloadTeacherClNoticePdf,
} from "@/lib/api";
import { getTodayIstYmd } from "@/lib/dateIst";
import { openProfileSupportEnquiry } from "@/support-desk/bugBus";
import type {
  ActiveLeaveBanner,
  AuthUser,
  LeaveScopeType,
  PenaltySummary,
  TeacherNoticeItem,
} from "@/lib/types";

interface CoveringAssignment {
  id: number;
  coverage_date: string;
  role_type: string;
  campus_id: number;
  campus_code?: string | null;
  campus_name?: string | null;
  original_user_name?: string | null;
}

function getCurrentMonthIst(): string {
  return getTodayIstYmd().slice(0, 7);
}

/* -------------------------------------------------------------------------- */
/* 1. Lecture Plans (DSP) Summary Panel (Own Profile & Admin Directory)       */
/* -------------------------------------------------------------------------- */

export function ProfilePlansPanel({
  mode,
  facultyId,
  facultyCode,
  canManageInDpr = false,
}: {
  mode: "self" | "admin";
  facultyId: number | null;
  facultyCode?: string | null;
  canManageInDpr?: boolean;
}) {
  const [plans, setPlans] = useState<TeacherScopedPlanItem[]>([]);
  const [loading, setLoading] = useState(true);
  const [err, setErr] = useState<string | null>(null);

  const loadPlans = useCallback(async () => {
    setLoading(true);
    setErr(null);
    try {
      const url =
        mode === "admin" && facultyId
          ? `/governance/dsp?owner_faculty_id=${facultyId}`
          : "/teacher/dsp-plans?only_owned=1";
      const res = await apiRequest<{
        success: boolean;
        data?: { plans?: TeacherScopedPlanItem[] };
      }>(url);
      setPlans(res.data?.plans || []);
    } catch (error) {
      setErr(error instanceof ApiError ? error.message : "Failed to load lecture plans.");
      setPlans([]);
    } finally {
      setLoading(false);
    }
  }, [mode, facultyId]);

  useEffect(() => {
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) void loadPlans();
    });
    return () => {
      cancelled = true;
    };
  }, [loadPlans]);

  const metrics = useMemo(() => {
    const active = plans.filter((p) => p.status === "ACTIVE");
    const totalLecs = active.reduce((a, p) => a + (p.total_lectures || 0), 0);
    const doneLecs = active.reduce((a, p) => a + (p.completed_lectures ?? 0), 0);
    const flagged = active.reduce((a, p) => a + (p.flagged_lectures ?? 0), 0);
    const avgPct =
      active.length > 0
        ? Math.round(
            active.reduce((a, p) => {
              if (typeof p.overall_completion_pct === "number") return a + p.overall_completion_pct;
              const pct =
                p.total_lectures > 0
                  ? Math.round(((p.completed_lectures ?? 0) / p.total_lectures) * 100)
                  : 0;
              return a + pct;
            }, 0) / active.length
          )
        : 0;
    return {
      totalPlans: plans.length,
      activePlans: active.length,
      totalLecs,
      doneLecs,
      flagged,
      avgPct,
    };
  }, [plans]);

  if (loading) {
    return <LoadingState label="Loading assigned lecture plans..." compact />;
  }

  return (
    <div className="space-y-4">
      <div className="card-clean rounded-lg p-4 bg-white flex flex-wrap items-center justify-between gap-3">
        <div>
          <h3 className="text-sm font-bold text-[#010440] flex items-center gap-1.5">
            <BookOpenCheck className="w-4 h-4 text-[#3B4FBF]" />
            {mode === "admin"
              ? `Assigned Lecture Plans (${facultyCode || "Teacher"})`
              : "My Lecture Plans"}
            <InfoHint
              title="Lecture Plans"
              text="Shows completion %, target vs forecast end dates, and flagged lectures."
            />
          </h3>
        </div>

        <div className="flex flex-wrap items-center gap-2">
          <button
            type="button"
            onClick={() => void loadPlans()}
            className="inline-flex items-center gap-1 min-h-[36px] px-2.5 py-1.5 rounded-[4px] border border-slate-200 bg-white hover:border-[#3B4FBF]/45 text-xs font-semibold text-[#010440] btn-tactile"
          >
            <RefreshCw className="w-3.5 h-3.5 text-[#3B4FBF]" />
            Refresh
          </button>
          <Link
            href={mode === "admin" && facultyId ? `/my-plan?faculty_id=${facultyId}` : "/my-plan"}
            className="inline-flex items-center gap-1.5 min-h-[36px] px-3 py-1.5 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] !text-white text-xs font-semibold btn-tactile"
          >
            <ExternalLink className="w-3.5 h-3.5" />
            Open Full Sheet
          </Link>
          {mode === "admin" && canManageInDpr && facultyCode && (
            <Link
              href={`/faculty?code=${encodeURIComponent(facultyCode)}&open=plan`}
              className="inline-flex items-center gap-1.5 min-h-[36px] px-3 py-1.5 rounded-[4px] border-0 bg-[#010440] hover:bg-[#3B4FBF] !text-white text-xs font-semibold btn-tactile"
            >
              <Plus className="w-3.5 h-3.5 text-[#99A637]" />
              Manage in DPR
            </Link>
          )}
        </div>
      </div>

      {err && (
        <div className="p-3 rounded-[4px] bg-rose-50 border border-rose-200 text-xs font-semibold text-rose-800">
          {err}
        </div>
      )}

      {plans.length > 0 && (
        <div className="grid grid-cols-2 lg:grid-cols-4 gap-2.5 tabular-nums">
          <div className="card-clean rounded-md p-3 bg-white">
            <div className="text-[11px] font-medium text-slate-500">Active Plans</div>
            <div className="text-lg font-bold text-[#010440] mt-0.5">{metrics.activePlans}</div>
            <div className="text-[10px] text-slate-500">{metrics.totalPlans} total</div>
          </div>
          <div className="card-clean rounded-md p-3 bg-white">
            <div className="text-[11px] font-medium text-slate-500">Avg Progress</div>
            <div className="text-lg font-bold text-[#3B4FBF] mt-0.5">{metrics.avgPct}%</div>
            <div className="text-[10px] text-slate-500">Across active plans</div>
          </div>
          <div className="card-clean rounded-md p-3 bg-white">
            <div className="text-[11px] font-medium text-slate-500">Lectures Done</div>
            <div className="text-lg font-bold text-[#495113] mt-0.5">
              {metrics.doneLecs}/{metrics.totalLecs}
            </div>
            <div className="text-[10px] text-slate-500">Completed lectures</div>
          </div>
          <div className="card-clean rounded-md p-3 bg-white">
            <div className="text-[11px] font-medium text-slate-500">Flagged Lectures</div>
            <div
              className={`text-lg font-bold mt-0.5 ${
                metrics.flagged > 0 ? "text-rose-700" : "text-[#010440]"
              }`}
            >
              {metrics.flagged}
            </div>
            <div className="text-[10px] text-slate-500">Overtime / delayed</div>
          </div>
        </div>
      )}

      {plans.length === 0 ? (
        <div className="card-clean rounded-lg p-8 bg-white text-center space-y-2">
          <BookOpenCheck className="w-7 h-7 text-[#3B4FBF] mx-auto opacity-80" />
          <div className="text-sm font-semibold text-[#010440]">No lecture plan assigned yet</div>
          <p className="text-xs text-slate-500 max-w-md mx-auto">
            {mode === "admin"
              ? "Use 'Manage in DPR' above to create this teacher's Master Lecture Plan and connect it to OCS & EOD tracking."
              : "Once your Academic Head publishes a Master Lecture Plan for your batches, progress will appear here automatically."}
          </p>
        </div>
      ) : (
        <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
          {plans.map((p) => {
            const pct =
              typeof p.overall_completion_pct === "number"
                ? p.overall_completion_pct
                : p.total_lectures > 0
                ? Math.round(((p.completed_lectures ?? 0) / p.total_lectures) * 100)
                : 0;
            const isDone = p.all_lectures_completed || (p.total_lectures > 0 && pct >= 100);
            const activeLec =
              (p.lectures || []).find((l) => l.status === "IN_PROGRESS") ||
              (p.lectures || []).find((l) => l.status !== "COMPLETED");

            return (
              <div
                key={p.id}
                className="card-clean rounded-lg p-4 bg-white space-y-3 flex flex-col justify-between"
              >
                <div className="space-y-2">
                  <div className="flex flex-wrap items-start justify-between gap-2">
                    <div className="min-w-0">
                      <div className="flex flex-wrap items-center gap-1.5">
                        {p.campus_code && (
                          <span className="font-mono text-[10px] font-bold px-1.5 py-0.5 rounded-[3px] bg-[#010440] text-white">
                            {p.campus_code}
                          </span>
                        )}
                        <span className="text-[10px] font-bold px-1.5 py-0.5 rounded-[3px] bg-[#EEF2FF] border border-[#3B4FBF]/25 text-[#3B4FBF]">
                          {p.batch_display} · {p.subject}
                        </span>
                      </div>
                      <h4 className="text-sm font-bold text-[#010440] mt-1 break-words">
                        {p.title}
                      </h4>
                    </div>
                    <span
                      className={`px-2 py-0.5 rounded-[4px] border text-[10px] font-bold shrink-0 ${
                        p.status === "ACTIVE"
                          ? isDone
                            ? "bg-[#99A637]/20 border-[#99A637] text-[#495113]"
                            : "bg-[#EEF2FF] border-[#3B4FBF]/30 text-[#3B4FBF]"
                          : "bg-slate-100 border-slate-200 text-slate-600"
                      }`}
                    >
                      {isDone ? "COMPLETE" : p.status}
                    </span>
                  </div>

                  <div className="space-y-1 tabular-nums">
                    <div className="flex items-center justify-between text-[11px]">
                      <span className="text-slate-600 font-medium">
                        {p.completed_lectures ?? 0}/{p.total_lectures} Lectures Done
                      </span>
                      <span className="font-bold text-[#010440]">{pct}%</span>
                    </div>
                    <div className="h-2 w-full rounded-full bg-slate-100 overflow-hidden">
                      <div
                        className={`h-full ${isDone ? "bg-[#99A637]" : "bg-[#3B4FBF]"}`}
                        style={{ width: `${pct > 0 ? Math.max(5, pct) : 0}%` }}
                      />
                    </div>
                  </div>

                  <div className="text-[11px] text-slate-500 tabular-nums flex flex-wrap gap-x-3 gap-y-0.5">
                    <span>Start: {p.start_date}</span>
                    {p.target_end_date && <span>Target: {p.target_end_date}</span>}
                    {p.forecast_end_date && <span>Forecast: {p.forecast_end_date}</span>}
                  </div>

                  {activeLec && !isDone && (
                    <div className="p-2.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200/80 text-[11px] text-[#010440]">
                      <span className="font-mono font-bold text-[#3B4FBF] mr-1">
                        Next W{activeLec.week_no || 1}·L{activeLec.lecture_no}:
                      </span>
                      {activeLec.lecture_name || activeLec.topic_name}
                      {(activeLec.completion_pct ?? 0) > 0 && (
                        <span className="ml-1.5 text-slate-500 tabular-nums">
                          ({activeLec.completion_pct}%)
                        </span>
                      )}
                    </div>
                  )}

                  {(p.flagged_lectures ?? 0) > 0 && (
                    <div className="text-[11px] font-semibold text-rose-700 flex items-center gap-1">
                      <AlertTriangle className="w-3.5 h-3.5 shrink-0" />
                      {p.flagged_lectures} lecture(s) flagged overtime or delayed
                    </div>
                  )}
                </div>

                <div className="pt-2 border-t border-slate-100 flex items-center justify-end">
                  <Link
                    href={mode === "admin" && facultyId ? `/my-plan?faculty_id=${facultyId}` : "/my-plan"}
                    className="inline-flex items-center gap-1 text-[11px] font-semibold text-[#3B4FBF] hover:underline"
                  >
                    View lecture-by-lecture breakdown
                    <ExternalLink className="w-3 h-3" />
                  </Link>
                </div>
              </div>
            );
          })}
        </div>
      )}
    </div>
  );
}

/* -------------------------------------------------------------------------- */
/* 2. Leaves, Coverage & Monthly Fault / CL Deduction Panel                   */
/* -------------------------------------------------------------------------- */

export function ProfileLeavesAndFaultsPanel({
  hasFacultyProfile,
}: {
  hasFacultyProfile: boolean;
}) {
  const todayIst = getTodayIstYmd();
  const [leaves, setLeaves] = useState<ActiveLeaveBanner[]>([]);
  const [covering, setCovering] = useState<CoveringAssignment[]>([]);
  const [loadingLeaves, setLoadingLeaves] = useState(true);
  const [leaveErr, setLeaveErr] = useState<string | null>(null);
  const [leaveOk, setLeaveOk] = useState<string | null>(null);

  const [showLeaveForm, setShowLeaveForm] = useState(false);
  const [fromDate, setFromDate] = useState(todayIst);
  const [toDate, setToDate] = useState(todayIst);
  const [leaveType, setLeaveType] = useState("CL");
  const [leaveScope, setLeaveScope] = useState<LeaveScopeType>("FULL_DAY");
  const [startTime, setStartTime] = useState("08:00");
  const [endTime, setEndTime] = useState("13:00");
  const [reason, setReason] = useState("");
  const [submittingLeave, setSubmittingLeave] = useState(false);

  const [billingMonth, setBillingMonth] = useState(getCurrentMonthIst);
  const [penalty, setPenalty] = useState<PenaltySummary | null>(null);
  const [loadingPenalty, setLoadingPenalty] = useState(hasFacultyProfile);
  const [penaltyErr, setPenaltyErr] = useState<string | null>(null);
  const [downloadingPdf, setDownloadingPdf] = useState(false);

  const loadLeaves = useCallback(async () => {
    setLoadingLeaves(true);
    setLeaveErr(null);
    try {
      const res = await apiRequest<{
        success: boolean;
        data?: { leaves?: ActiveLeaveBanner[]; covering_assignments?: CoveringAssignment[] };
      }>("/my-leaves");
      setLeaves(res.data?.leaves || []);
      setCovering(res.data?.covering_assignments || []);
    } catch (error) {
      setLeaveErr(error instanceof ApiError ? error.message : "Failed to load leave records.");
    } finally {
      setLoadingLeaves(false);
    }
  }, []);

  const loadPenalty = useCallback(
    async (month: string) => {
      if (!hasFacultyProfile) return;
      setLoadingPenalty(true);
      setPenaltyErr(null);
      try {
        const res = await apiRequest<{ success: boolean; data: PenaltySummary }>(
          `/teacher/penalties?billing_month=${encodeURIComponent(month)}`
        );
        setPenalty(res.data);
      } catch (error) {
        setPenaltyErr(error instanceof ApiError ? error.message : "Failed to load fault/CL summary.");
        setPenalty(null);
      } finally {
        setLoadingPenalty(false);
      }
    },
    [hasFacultyProfile]
  );

  useEffect(() => {
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) void loadLeaves();
    });
    return () => {
      cancelled = true;
    };
  }, [loadLeaves]);

  useEffect(() => {
    if (!hasFacultyProfile) return;
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) void loadPenalty(billingMonth);
    });
    return () => {
      cancelled = true;
    };
  }, [hasFacultyProfile, billingMonth, loadPenalty]);

  async function handleSubmitLeave(e: React.FormEvent) {
    e.preventDefault();
    setSubmittingLeave(true);
    setLeaveErr(null);
    setLeaveOk(null);
    try {
      const payload: Record<string, unknown> = {
        from_date: fromDate,
        to_date: toDate >= fromDate ? toDate : fromDate,
        leave_type: leaveType,
        leave_scope: leaveScope,
        reason: reason.trim(),
      };
      if (leaveScope === "CUSTOM_WINDOW") {
        payload.start_time = startTime;
        payload.end_time = endTime;
      }
      const res = await apiRequest<{ message?: string }>("/my-leaves", {
        method: "POST",
        body: JSON.stringify(payload),
      });
      setLeaveOk(res.message || "Leave request submitted.");
      setReason("");
      setShowLeaveForm(false);
      await loadLeaves();
    } catch (error) {
      setLeaveErr(error instanceof ApiError ? error.message : "Unable to submit leave request.");
    } finally {
      setSubmittingLeave(false);
    }
  }

  async function handleDownloadClPdf() {
    setDownloadingPdf(true);
    setPenaltyErr(null);
    try {
      await downloadTeacherClNoticePdf(billingMonth);
    } catch (error) {
      setPenaltyErr(error instanceof Error ? error.message : "Failed to download CL Notice PDF.");
    } finally {
      setDownloadingPdf(false);
    }
  }

  return (
    <div className="space-y-4">
      {/* Section A: Leaves & Coverage */}
      <section className="card-clean rounded-lg p-4 sm:p-5 bg-white space-y-3">
        <div className="flex flex-wrap items-center justify-between gap-2 pb-2 border-b border-slate-200/70">
          <div>
            <h3 className="text-sm font-bold text-[#010440] flex items-center gap-1.5">
              <CalendarOff className="w-4 h-4 text-[#3B4FBF]" />
              My Leaves &amp; Coverage
              <InfoHint
                title="Leaves & Coverage"
                text="View your leave history, approval status, and apply for a new leave request from here."
              />
            </h3>
          </div>
          <button
            type="button"
            onClick={() => setShowLeaveForm((v) => !v)}
            className="inline-flex items-center gap-1.5 min-h-[36px] px-3 py-1.5 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile"
          >
            <Plus className="w-3.5 h-3.5" />
            {showLeaveForm ? "Close Form" : "Apply Leave"}
          </button>
        </div>

        {leaveOk && (
          <div className="px-3 py-2 rounded-[4px] bg-[#99A637]/15 border border-[#99A637] text-xs font-semibold text-[#010440]">
            {leaveOk}
          </div>
        )}
        {leaveErr && (
          <div className="px-3 py-2 rounded-[4px] bg-rose-50 border border-rose-200 text-xs font-semibold text-rose-800">
            {leaveErr}
          </div>
        )}

        {showLeaveForm && (
          <form
            onSubmit={handleSubmitLeave}
            className="p-3.5 rounded-md bg-[#F6F8FA] border border-slate-200 space-y-3 text-xs"
          >
            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2.5">
              <label className="space-y-1">
                <span className="text-[11px] font-semibold text-[#010440] block">From Date *</span>
                <input
                  type="date"
                  required
                  value={fromDate}
                  onChange={(e) => {
                    const v = e.target.value;
                    setFromDate(v);
                    if (toDate < v) setToDate(v);
                  }}
                  className="w-full px-2.5 py-2 border border-slate-200 rounded-[4px] bg-white tabular-nums"
                />
              </label>
              <label className="space-y-1">
                <span className="text-[11px] font-semibold text-[#010440] block">To Date *</span>
                <input
                  type="date"
                  required
                  min={fromDate}
                  value={toDate}
                  onChange={(e) => setToDate(e.target.value)}
                  className="w-full px-2.5 py-2 border border-slate-200 rounded-[4px] bg-white tabular-nums"
                />
              </label>
              <label className="space-y-1">
                <span className="text-[11px] font-semibold text-[#010440] block">Leave Type</span>
                <select
                  value={leaveType}
                  onChange={(e) => setLeaveType(e.target.value)}
                  className="w-full px-2.5 py-2 border border-slate-200 rounded-[4px] bg-white"
                >
                  <option value="CL">CL (Casual Leave)</option>
                  <option value="HALF_CL">Half CL</option>
                  <option value="SL">SL (Sick Leave)</option>
                  <option value="EL">EL (Earned Leave)</option>
                  <option value="LWP">LWP</option>
                  <option value="OTHER">Other</option>
                </select>
              </label>
              <label className="space-y-1">
                <span className="text-[11px] font-semibold text-[#010440] block">Scope</span>
                <select
                  value={leaveScope}
                  onChange={(e) => setLeaveScope(e.target.value as LeaveScopeType)}
                  className="w-full px-2.5 py-2 border border-slate-200 rounded-[4px] bg-white"
                >
                  <option value="FULL_DAY">Full Day</option>
                  <option value="HALF_FIRST">1st Half</option>
                  <option value="HALF_SECOND">2nd Half</option>
                  <option value="CUSTOM_WINDOW">Custom Time Window</option>
                </select>
              </label>
            </div>

            {leaveScope === "CUSTOM_WINDOW" && (
              <div className="grid grid-cols-2 gap-2.5 max-w-sm">
                <label className="space-y-1">
                  <span className="text-[11px] font-semibold text-[#010440] block">Start Time</span>
                  <input
                    type="time"
                    required
                    value={startTime}
                    onChange={(e) => setStartTime(e.target.value)}
                    className="w-full px-2.5 py-2 border border-slate-200 rounded-[4px] bg-white tabular-nums"
                  />
                </label>
                <label className="space-y-1">
                  <span className="text-[11px] font-semibold text-[#010440] block">End Time</span>
                  <input
                    type="time"
                    required
                    value={endTime}
                    onChange={(e) => setEndTime(e.target.value)}
                    className="w-full px-2.5 py-2 border border-slate-200 rounded-[4px] bg-white tabular-nums"
                  />
                </label>
              </div>
            )}

            <label className="block space-y-1">
              <span className="text-[11px] font-semibold text-[#010440] block">Reason *</span>
              <textarea
                required
                minLength={3}
                rows={2}
                value={reason}
                onChange={(e) => setReason(e.target.value)}
                placeholder="Explain reason for leave (min 3 characters)..."
                className="w-full px-2.5 py-2 border border-slate-200 rounded-[4px] bg-white"
              />
            </label>

            <div className="flex justify-end gap-2">
              <button
                type="button"
                onClick={() => setShowLeaveForm(false)}
                className="min-h-[36px] px-3 py-1.5 rounded-[4px] border border-slate-200 bg-white text-[#010440] font-semibold"
              >
                Cancel
              </button>
              <button
                type="submit"
                disabled={submittingLeave}
                className="min-h-[36px] px-4 py-1.5 rounded-[4px] border-0 bg-[#010440] hover:bg-[#3B4FBF] text-white font-semibold disabled:opacity-60"
              >
                {submittingLeave ? "Submitting..." : "Submit Leave Request"}
              </button>
            </div>
          </form>
        )}

        {covering.length > 0 && (
          <div className="p-3 rounded-md bg-[#EEF2FF]/60 border border-[#3B4FBF]/20 space-y-1.5 text-xs">
            <div className="text-[11px] font-bold uppercase text-[#3B4FBF]">
              Upcoming Coverage Duties Assigned to You ({covering.length})
            </div>
            <div className="flex flex-wrap gap-2">
              {covering.map((c) => (
                <span
                  key={c.id}
                  className="px-2.5 py-1 rounded-[4px] bg-white border border-slate-200 text-[11px] font-medium text-[#010440]"
                >
                  <strong className="font-mono">{c.coverage_date}</strong> · {c.campus_code || "Wing"} ·{" "}
                  Covering {c.original_user_name || "Staff"} ({c.role_type})
                </span>
              ))}
            </div>
          </div>
        )}

        {loadingLeaves ? (
          <LoadingState label="Loading leave records..." compact />
        ) : leaves.length === 0 ? (
          <div className="p-6 text-center text-xs text-slate-500 border border-slate-200/80 rounded-md bg-[#F6F8FA]/60">
            No leave requests recorded yet.
          </div>
        ) : (
          <div className="overflow-x-auto ocs-scroll rounded-md border border-slate-200">
            <table className="w-full text-xs text-left">
              <thead className="bg-[#F6F8FA] text-[11px] font-semibold text-slate-600 border-b border-slate-200">
                <tr>
                  <th className="px-3 py-2">Date</th>
                  <th className="px-3 py-2">Type</th>
                  <th className="px-3 py-2">Scope</th>
                  <th className="px-3 py-2">Status</th>
                  <th className="px-3 py-2">Reason / Decision Note</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {leaves.slice(0, 30).map((lv) => (
                  <tr key={lv.id} className="hover:bg-[#F6F8FA]/50">
                    <td className="px-3 py-2 font-mono tabular-nums whitespace-nowrap text-[#010440]">
                      {lv.leave_date}
                    </td>
                    <td className="px-3 py-2 font-semibold whitespace-nowrap">{lv.leave_type}</td>
                    <td className="px-3 py-2 whitespace-nowrap text-slate-600">
                      {lv.scope_label}
                      {lv.start_time && lv.end_time ? ` (${lv.start_time}–${lv.end_time})` : ""}
                    </td>
                    <td className="px-3 py-2 whitespace-nowrap">
                      <span
                        className={`px-2 py-0.5 rounded-[3px] border text-[10px] font-bold ${
                          lv.status === "APPROVED"
                            ? "bg-[#99A637]/20 border-[#99A637] text-[#495113]"
                            : lv.status === "REJECTED"
                            ? "bg-rose-50 border-rose-200 text-rose-800"
                            : "bg-amber-50 border-amber-200 text-amber-900"
                        }`}
                      >
                        {lv.status}
                      </span>
                    </td>
                    <td className="px-3 py-2 text-slate-600 max-w-xs">
                      <div className="truncate">{lv.reason || "—"}</div>
                      {lv.decision_note && (
                        <div className="text-[10px] text-[#3B4FBF] truncate">
                          Note: {lv.decision_note}
                        </div>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>

      {/* Section B: Fault Points & Monthly CL Deduction Statement */}
      {hasFacultyProfile && (
        <section className="card-clean rounded-lg p-4 sm:p-5 bg-white space-y-3">
          <div className="flex flex-wrap items-center justify-between gap-2 pb-2 border-b border-slate-200/70">
            <div>
              <h3 className="text-sm font-bold text-[#010440] flex items-center gap-1.5">
                <FileText className="w-4 h-4 text-[#3B4FBF]" />
                Monthly Fault Points &amp; CL Statement
                <InfoHint
                  title="CL Statement"
                  text="View active and pending fault points, carry-forward balance, and download your official CL Notice PDF."
                />
              </h3>
            </div>

            <div className="flex flex-wrap items-center gap-2">
              <input
                type="month"
                aria-label="Billing month"
                value={billingMonth}
                onChange={(e) => setBillingMonth(e.target.value)}
                className="min-h-[36px] px-2.5 py-1.5 text-xs border border-slate-200 rounded-[4px] bg-white font-mono tabular-nums text-[#010440]"
              />
              <button
                type="button"
                disabled={downloadingPdf}
                onClick={() => void handleDownloadClPdf()}
                className="inline-flex items-center gap-1.5 min-h-[36px] px-3 py-1.5 rounded-[4px] border border-[#3B4FBF]/35 bg-[#EEF2FF] hover:bg-[#3B4FBF] hover:text-white text-[#010440] text-xs font-semibold btn-tactile disabled:opacity-60"
              >
                <Download className="w-3.5 h-3.5" />
                {downloadingPdf ? "Preparing..." : "CL Notice PDF"}
              </button>
            </div>
          </div>

          {penaltyErr && (
            <div className="px-3 py-2 rounded-[4px] bg-rose-50 border border-rose-200 text-xs font-semibold text-rose-800">
              {penaltyErr}
            </div>
          )}

          {loadingPenalty ? (
            <LoadingState label="Loading monthly fault ledger..." compact />
          ) : penalty ? (
            <>
              <div className="grid grid-cols-2 lg:grid-cols-4 gap-2.5 tabular-nums">
                <div className="p-3 rounded-md bg-[#F6F8FA] border border-slate-200">
                  <div className="text-[11px] text-slate-500 font-medium">Opening Carry-Fwd</div>
                  <div className="text-base font-bold text-[#010440] mt-0.5">
                    {penalty.opening_carry_forward_points} pt
                  </div>
                </div>
                <div className="p-3 rounded-md bg-[#F6F8FA] border border-slate-200">
                  <div className="text-[11px] text-slate-500 font-medium">Month Fault Points</div>
                  <div className="text-base font-bold text-[#010440] mt-0.5">
                    {penalty.month_fault_points} pt
                  </div>
                </div>
                <div className="p-3 rounded-md bg-[#EEF2FF] border border-[#3B4FBF]/25">
                  <div className="text-[11px] text-[#3B4FBF] font-medium">Gross Total</div>
                  <div className="text-base font-bold text-[#010440] mt-0.5">
                    {penalty.gross_points} pt
                  </div>
                  <div className="text-[10px] text-slate-500">
                    Next carry: {penalty.projected_carry_forward_points} pt
                  </div>
                </div>
                <div className="p-3 rounded-md bg-white border border-slate-200">
                  <div className="text-[11px] text-slate-500 font-medium">Projected CL Cut</div>
                  <div
                    className={`text-base font-bold mt-0.5 ${
                      penalty.projected_cl_deduction > 0 ? "text-rose-700" : "text-[#495113]"
                    }`}
                  >
                    {penalty.projected_cl_deduction} CL
                  </div>
                  <div className="text-[10px] text-slate-500">
                    CA: {penalty.monthly_ledger?.ca_status || "DRAFT"}
                  </div>
                </div>
              </div>

              {penalty.entries.length === 0 ? (
                <div className="p-5 text-center text-xs text-slate-500 border border-slate-200/80 rounded-md bg-[#F6F8FA]/60">
                  Clean record — no fault entries for {billingMonth}.
                </div>
              ) : (
                <div className="overflow-x-auto ocs-scroll rounded-md border border-slate-200">
                  <table className="w-full text-xs text-left">
                    <thead className="bg-[#F6F8FA] text-[11px] font-semibold text-slate-600 border-b border-slate-200">
                      <tr>
                        <th className="px-3 py-2">Date</th>
                        <th className="px-3 py-2">Rule / Reason</th>
                        <th className="px-3 py-2 text-right">Pts</th>
                        <th className="px-3 py-2">Status</th>
                        <th className="px-3 py-2">Source</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                      {penalty.entries.map((entry) => (
                        <tr key={entry.id} className="hover:bg-[#F6F8FA]/50">
                          <td className="px-3 py-2 font-mono tabular-nums whitespace-nowrap text-[#010440]">
                            {entry.entry_date}
                          </td>
                          <td className="px-3 py-2 max-w-sm">
                            <div className="font-semibold text-[#010440]">{entry.rule_name}</div>
                            {entry.reason && (
                              <div className="text-[10px] text-slate-500 truncate">{entry.reason}</div>
                            )}
                          </td>
                          <td className="px-3 py-2 font-mono tabular-nums font-bold text-right text-rose-700">
                            +{entry.total_points}
                          </td>
                          <td className="px-3 py-2 whitespace-nowrap">
                            <span
                              className={`px-2 py-0.5 rounded-[3px] border text-[10px] font-bold ${
                                entry.status === "ACTIVE"
                                  ? "bg-rose-50 border-rose-200 text-rose-800"
                                  : entry.status === "WAIVED" || entry.status === "REJECTED"
                                  ? "bg-slate-100 border-slate-200 text-slate-500 line-through"
                                  : "bg-amber-50 border-amber-200 text-amber-900"
                              }`}
                            >
                              {entry.status}
                            </span>
                          </td>
                          <td className="px-3 py-2 whitespace-nowrap text-[10px] text-slate-500 font-mono">
                            {entry.notice_reference_no || entry.source}
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </>
          ) : null}
        </section>
      )}
    </div>
  );
}

/* -------------------------------------------------------------------------- */
/* 3. Account Security, Push Test & Support Panel                             */
/* -------------------------------------------------------------------------- */

export function ProfileSecurityAndSupportPanel({ user }: { user: AuthUser }) {
  const [currentPassword, setCurrentPassword] = useState("");
  const [newPassword, setNewPassword] = useState("");
  const [confirmPassword, setConfirmPassword] = useState("");
  const [showPass, setShowPass] = useState(false);
  const [savingPass, setSavingPass] = useState(false);
  const [passMsg, setPassMsg] = useState<{ type: "ok" | "err"; text: string } | null>(null);

  const [testingPush, setTestingPush] = useState(false);
  const [pushMsg, setPushMsg] = useState<{ type: "ok" | "err"; text: string } | null>(null);

  async function handleChangePassword(e: React.FormEvent) {
    e.preventDefault();
    setPassMsg(null);
    if (newPassword.length < 8) {
      setPassMsg({ type: "err", text: "New password must be at least 8 characters long." });
      return;
    }
    if (newPassword !== confirmPassword) {
      setPassMsg({ type: "err", text: "New password and confirmation do not match." });
      return;
    }
    setSavingPass(true);
    try {
      const res = await apiRequest<{ message?: string }>("/auth/change-password", {
        method: "POST",
        body: JSON.stringify({
          current_password: currentPassword,
          password: newPassword,
          password_confirmation: confirmPassword,
        }),
      });
      setCurrentPassword("");
      setNewPassword("");
      setConfirmPassword("");
      setPassMsg({ type: "ok", text: res.message || "Password updated successfully." });
    } catch (error) {
      setPassMsg({
        type: "err",
        text: error instanceof ApiError ? error.message : "Failed to change password.",
      });
    } finally {
      setSavingPass(false);
    }
  }

  async function handleTestPush() {
    setTestingPush(true);
    setPushMsg(null);
    try {
      const res = await apiRequest<{ message?: string }>("/push-subscriptions/test", {
        method: "POST",
      });
      setPushMsg({
        type: "ok",
        text: res.message || "Test push notification triggered.",
      });
    } catch (error) {
      setPushMsg({
        type: "err",
        text: error instanceof ApiError ? error.message : "Unable to trigger test push alert.",
      });
    } finally {
      setTestingPush(false);
    }
  }

  return (
    <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
      {/* Password & Security Card */}
      <section className="card-clean rounded-lg p-4 sm:p-5 bg-white space-y-3">
        <div className="flex items-center justify-between gap-2 pb-2 border-b border-slate-200/70">
          <h3 className="text-sm font-bold text-[#010440] flex items-center gap-1.5">
            <KeyRound className="w-4 h-4 text-[#3B4FBF]" />
            Change Account Password
          </h3>
          <button
            type="button"
            onClick={() => setShowPass((v) => !v)}
            className="inline-flex items-center gap-1 text-[11px] font-semibold text-slate-500 hover:text-[#3B4FBF]"
          >
            {showPass ? <EyeOff className="w-3.5 h-3.5" /> : <Eye className="w-3.5 h-3.5" />}
            {showPass ? "Hide" : "Show"}
          </button>
        </div>

        {passMsg && (
          <div
            className={`px-3 py-2 rounded-[4px] border text-xs font-semibold ${
              passMsg.type === "ok"
                ? "bg-[#99A637]/15 border-[#99A637] text-[#010440]"
                : "bg-rose-50 border-rose-200 text-rose-800"
            }`}
          >
            {passMsg.text}
          </div>
        )}

        <form onSubmit={handleChangePassword} className="space-y-3 text-xs">
          <label className="block space-y-1">
            <span className="font-semibold text-[#010440] block">Current Password</span>
            <input
              type={showPass ? "text" : "password"}
              required
              value={currentPassword}
              onChange={(e) => setCurrentPassword(e.target.value)}
              className="w-full px-3 py-2 border border-slate-200 rounded-[4px] bg-white"
            />
          </label>
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
            <label className="block space-y-1">
              <span className="font-semibold text-[#010440] block">New Password (min 8)</span>
              <input
                type={showPass ? "text" : "password"}
                required
                minLength={8}
                value={newPassword}
                onChange={(e) => setNewPassword(e.target.value)}
                className="w-full px-3 py-2 border border-slate-200 rounded-[4px] bg-white"
              />
            </label>
            <label className="block space-y-1">
              <span className="font-semibold text-[#010440] block">Confirm New Password</span>
              <input
                type={showPass ? "text" : "password"}
                required
                minLength={8}
                value={confirmPassword}
                onChange={(e) => setConfirmPassword(e.target.value)}
                className="w-full px-3 py-2 border border-slate-200 rounded-[4px] bg-white"
              />
            </label>
          </div>
          <div className="flex justify-end">
            <button
              type="submit"
              disabled={savingPass}
              className="inline-flex items-center gap-1.5 min-h-[38px] px-4 py-1.5 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile disabled:opacity-60"
            >
              <CheckCircle2 className="w-3.5 h-3.5" />
              {savingPass ? "Updating..." : "Update Password"}
            </button>
          </div>
        </form>
      </section>

      {/* Account Summary, Push Alerts & Technical Support */}
      <div className="space-y-4">
        <section className="card-clean rounded-lg p-4 sm:p-5 bg-white space-y-3">
          <h3 className="text-sm font-bold text-[#010440] flex items-center gap-1.5 pb-2 border-b border-slate-200/70">
            <Shield className="w-4 h-4 text-[#3B4FBF]" />
            Account &amp; Alert Settings
          </h3>

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5 text-xs">
            <div className="p-3 rounded-md bg-[#F6F8FA] border border-slate-200/80">
              <div className="text-[11px] text-slate-500">Login Email</div>
              <div className="font-semibold text-[#010440] mt-0.5 break-all">{user.email}</div>
            </div>
            <div className="p-3 rounded-md bg-[#F6F8FA] border border-slate-200/80">
              <div className="text-[11px] text-slate-500">Account Role</div>
              <div className="font-semibold text-[#010440] mt-0.5">{user.role_label}</div>
            </div>
            <div className="p-3 rounded-md bg-[#F6F8FA] border border-slate-200/80">
              <div className="text-[11px] text-slate-500">Two-Factor Login OTP</div>
              <div className="font-semibold text-[#010440] mt-0.5">
                {user.two_factor_otp_enabled ? "Enabled" : "Disabled"}
              </div>
            </div>
            <div className="p-3 rounded-md bg-[#F6F8FA] border border-slate-200/80">
              <div className="text-[11px] text-slate-500">Assigned Campus</div>
              <div className="font-semibold text-[#010440] mt-0.5">
                {user.campus ? `${user.campus.code} — ${user.campus.name}` : "All Wings"}
              </div>
            </div>
          </div>

          <div className="pt-2 border-t border-slate-100 space-y-2">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <div className="text-xs text-slate-600 flex items-center gap-1.5">
                <Smartphone className="w-3.5 h-3.5 text-[#3B4FBF]" />
                Verify push notifications on this device
              </div>
              <button
                type="button"
                disabled={testingPush}
                onClick={() => void handleTestPush()}
                className="inline-flex items-center gap-1.5 min-h-[36px] px-3 py-1.5 rounded-[4px] border border-[#3B4FBF]/35 bg-[#EEF2FF] hover:bg-[#3B4FBF] hover:text-white text-[#010440] text-xs font-semibold btn-tactile disabled:opacity-60"
              >
                <BellRing className="w-3.5 h-3.5" />
                {testingPush ? "Sending..." : "Send Test Alert"}
              </button>
            </div>
            {pushMsg && (
              <div
                className={`px-3 py-2 rounded-[4px] border text-[11px] font-semibold ${
                  pushMsg.type === "ok"
                    ? "bg-[#99A637]/15 border-[#99A637] text-[#010440]"
                    : "bg-rose-50 border-rose-200 text-rose-800"
                }`}
              >
                {pushMsg.text}
              </div>
            )}
          </div>
        </section>

        <section className="card-clean rounded-lg p-4 bg-white flex flex-wrap items-center justify-between gap-3 text-xs">
          <div className="flex items-start gap-2.5 min-w-0 flex-1">
            <Headset className="w-4 h-4 text-[#3B4FBF] shrink-0 mt-0.5" />
            <div>
              <div className="font-semibold text-[#010440]">Technical Support / Enquiry</div>
              <div className="text-[11px] text-slate-500 mt-0.5">
                Report any schedule mismatch, bug, or share a screenshot directly with Support.
              </div>
            </div>
          </div>
          <button
            type="button"
            onClick={openProfileSupportEnquiry}
            className="inline-flex items-center gap-1.5 min-h-[36px] px-3.5 py-1.5 rounded-[4px] bg-[#010440] hover:bg-[#3B4FBF] !text-white border-0 text-xs font-semibold whitespace-nowrap shrink-0 btn-tactile"
          >
            <Headset className="w-3.5 h-3.5 text-[#99A637]" />
            Open Support
          </button>
        </section>
      </div>
    </div>
  );
}

/* -------------------------------------------------------------------------- */
/* 4. Admin Directory Drawer — Notices & Objection History Panel              */
/* -------------------------------------------------------------------------- */

export function AdminDirectoryNoticesPanel({
  facultyId,
  canReviewObjections,
}: {
  facultyId: number;
  canReviewObjections: boolean;
}) {
  const [notices, setNotices] = useState<TeacherNoticeItem[]>([]);
  const [loading, setLoading] = useState(true);
  const [err, setErr] = useState<string | null>(null);
  const [okMsg, setOkMsg] = useState<string | null>(null);
  const [selectedId, setSelectedId] = useState<number | null>(null);
  const [reviewBusyId, setReviewBusyId] = useState<number | null>(null);

  const loadNotices = useCallback(async () => {
    setLoading(true);
    setErr(null);
    try {
      const res = await apiRequest<{ success: boolean; data: TeacherNoticeItem[] }>(
        `/admin/notices?faculty_id=${facultyId}&reply_status=ALL`
      );
      setNotices(res.data || []);
    } catch (error) {
      setErr(error instanceof ApiError ? error.message : "Failed to load faculty notices.");
    } finally {
      setLoading(false);
    }
  }, [facultyId]);

  useEffect(() => {
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) void loadNotices();
    });
    return () => {
      cancelled = true;
    };
  }, [loadNotices]);

  const selectedNotice = useMemo(
    () => (selectedId === null ? null : notices.find((n) => n.id === selectedId) || null),
    [notices, selectedId]
  );

  async function handleDownload(n: TeacherNoticeItem) {
    try {
      await downloadFormalNoticePdf(n.id, n.reference_no || n.faculty?.faculty_code || String(n.id));
    } catch (error) {
      setErr(error instanceof Error ? error.message : "Failed to download notice PDF.");
    }
  }

  async function handleReview(
    noticeId: number,
    decision: "APPROVE_NOTICE" | "REJECT_NOTICE",
    note: string
  ): Promise<boolean> {
    setReviewBusyId(noticeId);
    setErr(null);
    setOkMsg(null);
    try {
      const res = await apiRequest<{ message?: string }>(`/admin/notices/${noticeId}/review-reply`, {
        method: "POST",
        body: JSON.stringify({ decision, ah_review_note: note.trim() }),
      });
      setOkMsg(res.message || "Notice objection decision saved.");
      await loadNotices();
      return true;
    } catch (error) {
      setErr(error instanceof ApiError ? error.message : "Failed to record decision.");
      return false;
    } finally {
      setReviewBusyId(null);
    }
  }

  if (loading) {
    return <LoadingState label="Loading teacher notices..." compact />;
  }

  return (
    <div className="space-y-3">
      {okMsg && (
        <div className="px-3 py-2 rounded-[4px] bg-[#99A637]/15 border border-[#99A637] text-xs font-semibold text-[#010440]">
          {okMsg}
        </div>
      )}
      {err && (
        <div className="px-3 py-2 rounded-[4px] bg-rose-50 border border-rose-200 text-xs font-semibold text-rose-800">
          {err}
        </div>
      )}

      {notices.length === 0 ? (
        <div className="card-clean rounded-lg p-8 bg-white text-center text-xs text-slate-500">
          No official notices issued for this faculty member yet.
        </div>
      ) : (
        <div className="space-y-2.5">
          {notices.map((n) => (
            <NoticeCompactCard
              key={n.id}
              notice={n}
              mode="admin"
              canReviewObjections={canReviewObjections}
              busy={reviewBusyId === n.id}
              onView={(item) => setSelectedId(item.id)}
              onDownloadPdf={(item) => void handleDownload(item)}
              onReviewClick={(item) => setSelectedId(item.id)}
            />
          ))}
        </div>
      )}

      <NoticeDetailDrawer
        notice={selectedNotice}
        mode="admin"
        canReviewObjections={canReviewObjections}
        busy={reviewBusyId !== null}
        onClose={() => setSelectedId(null)}
        onDownloadPdf={(item) => void handleDownload(item)}
        onSubmitAhReview={handleReview}
      />
    </div>
  );
}
