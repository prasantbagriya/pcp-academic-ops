"use client";

import { Fragment, useCallback, useEffect, useMemo, useState } from "react";
import {
  AlertTriangle,
  CheckCircle2,
  ChevronDown,
  ChevronRight,
  Download,
  FileSpreadsheet,
  FileText,
  RefreshCw,
  Send,
  ShieldCheck,
} from "lucide-react";
import { AppShell } from "@/components/AppShell";
import { LoadingState } from "@/components/LoadingState";
import {
  ApiError,
  apiRequest,
  downloadCaSummaryCsv,
  downloadCaSummaryPdf,
  downloadClNoticePdf,
} from "@/lib/api";
import type { CaMonthlyLedgerRow, CaMonthlyOverview, Campus } from "@/lib/types";
import { useAuthGuard, userHasPermission } from "@/lib/useAuthGuard";

function getPrevMonthYm(): string {
  const now = new Date();
  const ist = new Date(now.toLocaleString("en-US", { timeZone: "Asia/Kolkata" }));
  ist.setDate(1);
  ist.setMonth(ist.getMonth() - 1);
  const y = ist.getFullYear();
  const m = String(ist.getMonth() + 1).padStart(2, "0");
  return `${y}-${m}`;
}

export default function CaAccountsPortalPage() {
  const { user, loading } = useAuthGuard({ permissions: ["ca_payroll_approval", "reports_all_faculty"] });
  const canSendToCa = user
    ? Boolean(user.is_super_admin || user.role === "ADMIN_HEAD")
    : false;
  const canApprove = user
    ? userHasPermission(user, "ca_payroll_approval")
    : false;

  const [billingMonth, setBillingMonth] = useState<string>(() => getPrevMonthYm());
  const [campusId, setCampusId] = useState<string>("");
  const [caStatus, setCaStatus] = useState<string>("ALL");
  const [search, setSearch] = useState<string>("");
  const [campuses, setCampuses] = useState<Campus[]>([]);
  const [overview, setOverview] = useState<CaMonthlyOverview | null>(null);
  const [busy, setBusy] = useState<boolean>(false);
  const [actionBusy, setActionBusy] = useState<boolean>(false);
  const [banner, setBanner] = useState<{ type: "ok" | "err"; text: string } | null>(null);
  const [expandedId, setExpandedId] = useState<number | null>(null);

  // Customizable report toggles for CA / Academic Head exports
  const [includeReasons, setIncludeReasons] = useState(true);
  const [includeCarry, setIncludeCarry] = useState(true);
  const [includeRemarks, setIncludeRemarks] = useState(true);
  const [customTitle, setCustomTitle] = useState("Monthly CL Deduction & Carry-Forward Statement");
  const [ahDispatchNote, setAhDispatchNote] = useState("");

  // Inline query/return modal state
  const [reviewTarget, setReviewTarget] = useState<{
    row: CaMonthlyLedgerRow;
    decision: "APPROVED" | "RETURNED";
  } | null>(null);
  const [reviewRemarks, setReviewRemarks] = useState("");

  const loadCampuses = useCallback(async () => {
    try {
      const res = await apiRequest<{ success: boolean; data: { campuses: Campus[] } }>("/meta/bootstrap");
      setCampuses(res.data.campuses || []);
    } catch {
      setCampuses([]);
    }
  }, []);

  const loadLedgers = useCallback(async () => {
    if (!user) return;
    setBusy(true);
    try {
      const qs = new URLSearchParams({ billing_month: billingMonth });
      if (campusId) qs.set("campus_id", campusId);
      if (caStatus && caStatus !== "ALL") qs.set("ca_status", caStatus);
      const res = await apiRequest<{ success: boolean; data: CaMonthlyOverview }>(
        `/ca/ledgers?${qs.toString()}`
      );
      setOverview(res.data);
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to load CA statements.",
      });
    } finally {
      setBusy(false);
    }
  }, [user, billingMonth, campusId, caStatus]);

  useEffect(() => {
    if (!user) return;
    let active = true;
    const t = setTimeout(() => {
      if (!active) return;
      void loadCampuses();
      void loadLedgers();
    }, 0);
    return () => {
      active = false;
      clearTimeout(t);
    };
  }, [user, loadCampuses, loadLedgers]);

  const filteredRows = useMemo(() => {
    const rows = overview?.rows || [];
    const q = search.trim().toLowerCase();
    if (!q) return rows;
    return rows.filter((r) =>
      `${r.faculty_code || ""} ${r.faculty_name} ${r.campus_code} ${r.department} ${r.reasons_summary} ${r.ca_status}`
        .toLowerCase()
        .includes(q)
    );
  }, [overview, search]);

  async function handleSendMonthToCa() {
    setActionBusy(true);
    setBanner(null);
    try {
      const res = await apiRequest<{ message?: string }>("/governance/penalties/send-to-ca", {
        method: "POST",
        body: JSON.stringify({
          billing_month: billingMonth,
          campus_id: campusId ? Number(campusId) : null,
          dispatch_notices: true,
          custom_ah_note: ahDispatchNote.trim() || null,
        }),
      });
      setBanner({ type: "ok", text: res.message || `Dispatched ${billingMonth} statements to CA.` });
      setAhDispatchNote("");
      await loadLedgers();
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to send statements to CA.",
      });
    } finally {
      setActionBusy(false);
    }
  }

  async function handleSubmitReview() {
    if (!reviewTarget) return;
    if (reviewTarget.decision === "RETURNED" && !reviewRemarks.trim()) {
      setBanner({ type: "err", text: "Please enter a query remark before returning to Academic Head." });
      return;
    }
    setActionBusy(true);
    setBanner(null);
    try {
      const res = await apiRequest<{ message?: string }>(`/ca/ledgers/${reviewTarget.row.id}/review`, {
        method: "POST",
        body: JSON.stringify({
          decision: reviewTarget.decision,
          remarks: reviewRemarks.trim() || null,
        }),
      });
      setBanner({ type: "ok", text: res.message || "CA decision recorded." });
      setReviewTarget(null);
      setReviewRemarks("");
      await loadLedgers();
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof ApiError ? err.message : "Review submission failed.",
      });
    } finally {
      setActionBusy(false);
    }
  }

  async function handleApproveMonth() {
    setActionBusy(true);
    setBanner(null);
    try {
      const res = await apiRequest<{ message?: string }>("/ca/ledgers/approve-month", {
        method: "POST",
        body: JSON.stringify({
          billing_month: billingMonth,
          campus_id: campusId ? Number(campusId) : null,
          remarks: `Verified and approved for ${billingMonth} payroll.`,
        }),
      });
      setBanner({ type: "ok", text: res.message || `Approved ${billingMonth} statements.` });
      await loadLedgers();
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof ApiError ? err.message : "Bulk approval failed.",
      });
    } finally {
      setActionBusy(false);
    }
  }

  async function runDownload(task: () => Promise<void>) {
    setBanner(null);
    try {
      await task();
    } catch (err) {
      setBanner({ type: "err", text: err instanceof Error ? err.message : "Download failed." });
    }
  }

  if (loading || !user) {
    return <LoadingState label="Loading CA / Accounts CL Portal..." />;
  }

  const s = overview?.summary;

  return (
    <AppShell
      user={user}
      title="CA / Accounts — Monthly CL & Carry-Forward Review"
      subtitle="Verify teacher-wise fault reasons, CL deductions, carry-forward points, download PDF notices & approve monthly payroll"
      headerActions={
        <div className="flex flex-wrap items-center gap-1.5">
          <button
            type="button"
            onClick={() => void loadLedgers()}
            className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] border border-slate-200 bg-white hover:border-[#3B4FBF]/45 text-xs font-semibold text-[#010440] btn-tactile"
          >
            <RefreshCw className={`w-3.5 h-3.5 ${busy ? "animate-spin" : ""}`} />
            Refresh
          </button>
          {canApprove && (s?.sent_to_ca_count ?? 0) > 0 && (
            <button
              type="button"
              disabled={actionBusy}
              onClick={() => void handleApproveMonth()}
              className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] border-0 bg-[#99A637] hover:bg-[#7d882c] text-white text-xs font-semibold btn-tactile disabled:opacity-60"
            >
              <ShieldCheck className="w-3.5 h-3.5" />
              Approve All Pending ({s?.sent_to_ca_count})
            </button>
          )}
        </div>
      }
    >
      <div className="w-full space-y-4">
        {banner && (
          <div
            className={`px-3.5 py-2.5 rounded-[4px] border text-xs font-semibold flex items-center gap-2 ${
              banner.type === "ok"
                ? "bg-[#99A637]/15 border-[#99A637] text-[#010440]"
                : "bg-rose-50 border-rose-200 text-rose-800"
            }`}
          >
            {banner.type === "ok" ? (
              <CheckCircle2 className="w-4 h-4 shrink-0 text-[#495113]" />
            ) : (
              <AlertTriangle className="w-4 h-4 shrink-0 text-rose-700" />
            )}
            <span>{banner.text}</span>
          </div>
        )}

        {/* Filter & Export Controls */}
        <div className="card-clean rounded-md bg-white p-3.5 space-y-3 text-xs">
          <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2.5">
            <label className="space-y-1">
              <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Billing Month</span>
              <input
                type="month"
                value={billingMonth}
                onChange={(e) => setBillingMonth(e.target.value)}
                className="w-full px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white font-mono"
              />
            </label>
            <label className="space-y-1">
              <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Wing / Campus</span>
              <select
                value={campusId}
                onChange={(e) => setCampusId(e.target.value)}
                className="w-full px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white"
              >
                <option value="">All Wings</option>
                {campuses.map((c) => (
                  <option key={c.id} value={c.id}>
                    {c.code} — {c.name}
                  </option>
                ))}
              </select>
            </label>
            <label className="space-y-1">
              <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">CA Status</span>
              <select
                value={caStatus}
                onChange={(e) => setCaStatus(e.target.value)}
                className="w-full px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white font-semibold"
              >
                <option value="ALL">All Statuses</option>
                <option value="SENT_TO_CA">Sent to CA (Pending)</option>
                <option value="APPROVED">Approved by CA</option>
                <option value="RETURNED">Returned / Query</option>
                <option value="DRAFT">Draft (AH Side)</option>
              </select>
            </label>
            <label className="space-y-1">
              <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Search Faculty / Reason</span>
              <input
                type="text"
                value={search}
                onChange={(e) => setSearch(e.target.value)}
                placeholder="Name, code, late, paper..."
                className="w-full px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white"
              />
            </label>
          </div>

          <div className="pt-2 border-t border-slate-100 flex flex-wrap items-center justify-between gap-2.5">
            <div className="flex flex-wrap items-center gap-3 text-[11px] text-slate-600">
              <span className="font-bold text-[#010440]">Customize Export:</span>
              <label className="inline-flex items-center gap-1 cursor-pointer">
                <input
                  type="checkbox"
                  checked={includeReasons}
                  onChange={(e) => setIncludeReasons(e.target.checked)}
                />
                Reasons
              </label>
              <label className="inline-flex items-center gap-1 cursor-pointer">
                <input
                  type="checkbox"
                  checked={includeCarry}
                  onChange={(e) => setIncludeCarry(e.target.checked)}
                />
                Carry-Forward
              </label>
              <label className="inline-flex items-center gap-1 cursor-pointer">
                <input
                  type="checkbox"
                  checked={includeRemarks}
                  onChange={(e) => setIncludeRemarks(e.target.checked)}
                />
                Remarks
              </label>
              <input
                type="text"
                value={customTitle}
                onChange={(e) => setCustomTitle(e.target.value)}
                placeholder="Custom PDF Title"
                className="px-2 py-1 border border-slate-200 rounded-[4px] bg-[#F6F8FA] text-[11px] w-56"
              />
            </div>

            <div className="flex flex-wrap items-center gap-1.5">
              <button
                type="button"
                onClick={() =>
                  void runDownload(() =>
                    downloadCaSummaryCsv({
                      billingMonth,
                      campusId: campusId ? Number(campusId) : undefined,
                      caStatus,
                      includeReasons,
                      includeCarry,
                    })
                  )
                }
                className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] border border-slate-200 bg-white hover:border-[#3B4FBF]/45 text-[#010440] text-xs font-semibold btn-tactile"
              >
                <FileSpreadsheet className="w-3.5 h-3.5 text-[#3B4FBF]" />
                CSV
              </button>
              <button
                type="button"
                onClick={() =>
                  void runDownload(() =>
                    downloadCaSummaryPdf({
                      billingMonth,
                      campusId: campusId ? Number(campusId) : undefined,
                      caStatus,
                      includeReasons,
                      includeCarry,
                      includeRemarks,
                      title: customTitle,
                    })
                  )
                }
                className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] border-0 bg-[#010440] hover:bg-[#3B4FBF] text-white text-xs font-semibold btn-tactile"
              >
                <Download className="w-3.5 h-3.5" />
                Summary PDF
              </button>
            </div>
          </div>

          {canSendToCa && (
            <div className="pt-2 border-t border-slate-100 flex flex-col sm:flex-row sm:items-center gap-2">
              <input
                type="text"
                value={ahDispatchNote}
                onChange={(e) => setAhDispatchNote(e.target.value)}
                placeholder="Optional Academic Head note for CA (appears on PDF notices)"
                className="flex-1 px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-[#F6F8FA]"
              />
              <button
                type="button"
                disabled={actionBusy}
                onClick={() => void handleSendMonthToCa()}
                className="inline-flex items-center justify-center gap-1.5 px-3.5 py-1.5 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold whitespace-nowrap btn-tactile disabled:opacity-60"
              >
                <Send className="w-3.5 h-3.5" />
                Generate &amp; Send {billingMonth} to CA
              </button>
            </div>
          )}
        </div>

        {/* KPI Cards */}
        <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-2.5 text-xs tabular-nums">
          <button
            type="button"
            onClick={() => setCaStatus("ALL")}
            className={`text-left p-3 card-clean rounded-md bg-white hover:border-[#3B4FBF]/45 btn-tactile ${
              caStatus === "ALL" ? "border-[#010440]" : ""
            }`}
          >
            <div className="text-[10px] font-bold uppercase text-[#4B71BF]">Statements</div>
            <div className="text-lg font-bold text-[#010440] mt-0.5">{s?.total_faculty ?? 0}</div>
            <div className="text-[10px] text-slate-500">
              Rule: {s?.points_per_half_cl ?? 9} pts = {s?.cl_step ?? 0.5} CL
            </div>
          </button>
          <div className="p-3 card-clean rounded-md bg-white">
            <div className="text-[10px] font-bold uppercase text-[#4B71BF]">Total CL Deducted</div>
            <div className="text-lg font-bold text-rose-700 mt-0.5">{s?.total_cl_deducted ?? 0} CL</div>
            <div className="text-[10px] text-slate-500">
              Gross: {s?.total_gross_points ?? 0} pts
            </div>
          </div>
          <div className="p-3 card-clean rounded-md bg-white">
            <div className="text-[10px] font-bold uppercase text-[#4B71BF]">Next Carry-Forward</div>
            <div className="text-lg font-bold text-[#010440] mt-0.5">{s?.total_closing_carry ?? 0} pts</div>
            <div className="text-[10px] text-slate-500">
              Auto-send: Day {s?.ca_dispatch_day ?? 1} · {s?.ca_dispatch_time ?? "09:00"} IST
            </div>
          </div>
          <button
            type="button"
            onClick={() => setCaStatus("SENT_TO_CA")}
            className={`text-left p-3 card-clean rounded-md bg-white hover:border-[#3B4FBF]/45 btn-tactile ${
              caStatus === "SENT_TO_CA" ? "border-[#3B4FBF]" : ""
            }`}
          >
            <div className="text-[10px] font-bold uppercase text-[#3B4FBF]">Pending Review</div>
            <div className="text-lg font-bold text-[#010440] mt-0.5">{s?.sent_to_ca_count ?? 0}</div>
            <div className="text-[10px] text-slate-500">Sent to CA</div>
          </button>
          <button
            type="button"
            onClick={() => setCaStatus("APPROVED")}
            className={`text-left p-3 card-clean rounded-md bg-white hover:border-[#3B4FBF]/45 btn-tactile ${
              caStatus === "APPROVED" ? "border-[#99A637]" : ""
            }`}
          >
            <div className="text-[10px] font-bold uppercase text-[#495113]">Approved</div>
            <div className="text-lg font-bold text-[#010440] mt-0.5">{s?.approved_count ?? 0}</div>
            <div className="text-[10px] text-slate-500">CA complete</div>
          </button>
          <button
            type="button"
            onClick={() => setCaStatus("RETURNED")}
            className={`text-left p-3 card-clean rounded-md bg-white hover:border-[#3B4FBF]/45 btn-tactile ${
              caStatus === "RETURNED" ? "border-amber-400" : ""
            }`}
          >
            <div className="text-[10px] font-bold uppercase text-amber-800">Returned / Query</div>
            <div className="text-lg font-bold text-[#010440] mt-0.5">{s?.returned_count ?? 0}</div>
            <div className="text-[10px] text-slate-500">Draft: {s?.draft_count ?? 0}</div>
          </button>
        </div>

        {/* Main Statement Table */}
        <div className="card-clean rounded-md bg-white overflow-hidden">
          <div className="px-4 py-2.5 bg-[#010440] text-white text-xs font-semibold flex items-center justify-between gap-2">
            <span>Teacher Monthly CL Deduction Statements — {billingMonth} ({filteredRows.length})</span>
            <span className="text-[10px] text-[#CCD3D9]">Click any row to inspect exact fault reasons</span>
          </div>
          <div className="overflow-x-auto ocs-scroll">
            <table className="w-full min-w-[820px] text-xs text-left tabular-nums">
              <thead className="bg-[#F6F8FA] text-[#010440] border-b border-slate-200 text-[11px]">
                <tr>
                  <th className="px-3 py-2">Faculty</th>
                  <th className="px-3 py-2">Open</th>
                  <th className="px-3 py-2">Month</th>
                  <th className="px-3 py-2">Gross</th>
                  <th className="px-3 py-2">CL Deducted</th>
                  <th className="px-3 py-2">Next Carry</th>
                  <th className="px-3 py-2">Reasons Summary</th>
                  <th className="px-3 py-2">CA Status</th>
                  <th className="px-3 py-2 text-right">Actions</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {filteredRows.length === 0 ? (
                  <tr>
                    <td colSpan={9} className="px-3 py-10 text-center text-slate-500">
                      No monthly statements generated for {billingMonth} yet.
                    </td>
                  </tr>
                ) : (
                  filteredRows.map((r) => {
                    const isOpen = expandedId === r.id;
                    return (
                      <Fragment key={r.id}>
                        <tr
                          onClick={() => setExpandedId((prev) => (prev === r.id ? null : r.id))}
                          className="hover:bg-[#F6F8FA] cursor-pointer"
                        >
                          <td className="px-3 py-2">
                            <div className="flex items-center gap-1.5">
                              {isOpen ? (
                                <ChevronDown className="w-3.5 h-3.5 text-[#3B4FBF] shrink-0" />
                              ) : (
                                <ChevronRight className="w-3.5 h-3.5 text-slate-400 shrink-0" />
                              )}
                              <div>
                                <div className="font-semibold text-[#010440]">
                                  <span className="font-mono text-[#3B4FBF]">{r.faculty_code}</span> ·{" "}
                                  {r.faculty_name}
                                </div>
                                <div className="text-[10px] text-slate-500">
                                  {r.campus_code} · {r.department}
                                  {r.emp_code ? ` · EMP ${r.emp_code}` : ""}
                                </div>
                              </div>
                            </div>
                          </td>
                          <td className="px-3 py-2 font-mono">{r.opening_carry_forward_points}</td>
                          <td className="px-3 py-2 font-mono">+{r.month_fault_points}</td>
                          <td className="px-3 py-2 font-mono font-bold">{r.gross_points}</td>
                          <td className="px-3 py-2 font-mono font-bold text-rose-700 whitespace-nowrap">
                            {r.cl_deducted} CL
                          </td>
                          <td className="px-3 py-2 font-mono whitespace-nowrap">
                            {r.closing_carry_forward_points} pts
                          </td>
                          <td className="px-3 py-2 max-w-[240px]">
                            <div className="cell-2line text-[11px] text-slate-700">
                              {r.reasons_summary}
                            </div>
                          </td>
                          <td className="px-3 py-2 whitespace-nowrap">
                            <span
                              className={`px-2 py-0.5 rounded-[4px] border text-[10px] font-bold ${
                                r.ca_status === "APPROVED"
                                  ? "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                                  : r.ca_status === "RETURNED"
                                    ? "bg-rose-50 border-rose-300 text-rose-800"
                                    : r.ca_status === "SENT_TO_CA"
                                      ? "bg-[#3B4FBF]/10 border-[#3B4FBF] text-[#3B4FBF]"
                                      : "bg-[#F6F8FA] border-slate-200 text-slate-600"
                              }`}
                            >
                              {r.ca_status.replace(/_/g, " ")}
                            </span>
                            {r.ca_reviewed_by_name && (
                              <div className="text-[9px] text-slate-500 mt-0.5">
                                {r.ca_reviewed_by_name}
                              </div>
                            )}
                          </td>
                          <td
                            className="px-3 py-2 text-right whitespace-nowrap"
                            onClick={(e) => e.stopPropagation()}
                          >
                            <div className="inline-flex items-center gap-1">
                              <button
                                type="button"
                                onClick={() =>
                                  void runDownload(() =>
                                    downloadClNoticePdf(
                                      r.id,
                                      r.faculty_code || undefined,
                                      r.billing_month
                                    )
                                  )
                                }
                                title="Download CL Notice PDF"
                                className="inline-flex items-center gap-1 px-2 py-1 rounded-[4px] border border-slate-200 bg-white hover:border-[#3B4FBF]/45 text-[11px] font-semibold text-[#010440]"
                              >
                                <FileText className="w-3 h-3 text-[#3B4FBF]" />
                                PDF
                              </button>
                              {canApprove && r.ca_status !== "APPROVED" && (
                                <>
                                  <button
                                    type="button"
                                    onClick={() => {
                                      setReviewTarget({ row: r, decision: "APPROVED" });
                                      setReviewRemarks("");
                                    }}
                                    className="px-2 py-1 rounded-[4px] border-0 bg-[#99A637] hover:bg-[#7d882c] text-white text-[11px] font-semibold"
                                  >
                                    Approve
                                  </button>
                                  <button
                                    type="button"
                                    onClick={() => {
                                      setReviewTarget({ row: r, decision: "RETURNED" });
                                      setReviewRemarks("");
                                    }}
                                    className="px-2 py-1 rounded-[4px] border border-rose-200 bg-rose-50 hover:bg-rose-100 text-rose-800 text-[11px] font-semibold"
                                  >
                                    Query
                                  </button>
                                </>
                              )}
                            </div>
                          </td>
                        </tr>
                        {isOpen && (
                          <tr className="bg-[#F6F8FA]/80">
                            <td colSpan={9} className="px-4 py-3 space-y-2">
                              {(r.custom_ah_note || r.ca_remarks) && (
                                <div className="p-2.5 rounded-[4px] bg-white border border-slate-200 text-[11px] space-y-1">
                                  {r.custom_ah_note && (
                                    <div>
                                      <strong className="text-[#010440]">AH Note:</strong>{" "}
                                      {r.custom_ah_note}
                                    </div>
                                  )}
                                  {r.ca_remarks && (
                                    <div>
                                      <strong className="text-[#3B4FBF]">CA Remark:</strong>{" "}
                                      {r.ca_remarks}
                                    </div>
                                  )}
                                </div>
                              )}
                              <div className="overflow-x-auto ocs-scroll border border-slate-200 rounded-[4px] bg-white">
                                <table className="w-full min-w-[600px] text-[11px] text-left tabular-nums">
                                  <thead className="bg-[#F6F8FA] text-[#010440] border-b border-slate-200 font-semibold">
                                    <tr>
                                      <th className="px-2.5 py-1.5">Date</th>
                                      <th className="px-2.5 py-1.5">Rule / Source</th>
                                      <th className="px-2.5 py-1.5">Exact Reason</th>
                                      <th className="px-2.5 py-1.5">Qty × Pt</th>
                                      <th className="px-2.5 py-1.5">Total</th>
                                      <th className="px-2.5 py-1.5">Status</th>
                                    </tr>
                                  </thead>
                                  <tbody className="divide-y divide-slate-100">
                                    {r.entries.length === 0 ? (
                                      <tr>
                                        <td colSpan={6} className="px-2.5 py-4 text-center text-slate-500">
                                          No individual fault entries this month (balance carried forward from previous month).
                                        </td>
                                      </tr>
                                    ) : (
                                      r.entries.map((en) => (
                                        <tr key={en.id}>
                                          <td className="px-2.5 py-1.5 font-mono whitespace-nowrap">
                                            {en.entry_date}
                                          </td>
                                          <td className="px-2.5 py-1.5">
                                            <strong>{en.rule_name}</strong>{" "}
                                            <span className="text-slate-500">({en.source})</span>
                                          </td>
                                          <td className="px-2.5 py-1.5">
                                            {en.reason || "—"}
                                            {en.waived_reason && (
                                              <div className="text-[10px] text-emerald-700">
                                                Waived: {en.waived_reason}
                                              </div>
                                            )}
                                          </td>
                                          <td className="px-2.5 py-1.5 font-mono whitespace-nowrap">
                                            {en.quantity} × {en.points}
                                          </td>
                                          <td className="px-2.5 py-1.5 font-mono font-bold">
                                            +{en.total_points}
                                          </td>
                                          <td className="px-2.5 py-1.5">{en.status}</td>
                                        </tr>
                                      ))
                                    )}
                                  </tbody>
                                </table>
                              </div>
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
        </div>

        {/* Approve / Query Modal */}
        {reviewTarget && (
          <div className="fixed inset-0 z-50 bg-slate-950/50 flex items-center justify-center p-4">
            <div className="w-full max-w-md bg-white rounded-md border border-slate-200 overflow-hidden">
              <div className="px-4 py-2.5 bg-[#010440] text-white text-xs font-semibold">
                {reviewTarget.decision === "APPROVED"
                  ? "Approve Monthly CL Deduction"
                  : "Return Statement with Query"}
              </div>
              <div className="p-4 space-y-3 text-xs">
                <div className="p-2.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200">
                  <strong>{reviewTarget.row.faculty_code}</strong> — {reviewTarget.row.faculty_name}
                  <div className="text-[11px] text-slate-600 mt-0.5">
                    Month: {reviewTarget.row.billing_month} · CL Deducted:{" "}
                    <strong className="text-rose-700">{reviewTarget.row.cl_deducted} CL</strong> ·
                    Next Carry: <strong>{reviewTarget.row.closing_carry_forward_points} pts</strong>
                  </div>
                </div>
                <label className="space-y-1 block">
                  <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                    {reviewTarget.decision === "APPROVED"
                      ? "Approval Remark (Optional)"
                      : "Query Reason for Academic Head (Required)"}
                  </span>
                  <textarea
                    rows={3}
                    value={reviewRemarks}
                    onChange={(e) => setReviewRemarks(e.target.value)}
                    placeholder={
                      reviewTarget.decision === "APPROVED"
                        ? "Verified against payroll sheet."
                        : "Explain which entry or CL count needs re-verification..."
                    }
                    className="w-full px-2.5 py-2 border border-slate-200 rounded-[4px] bg-white"
                  />
                </label>
                <div className="flex justify-end gap-2">
                  <button
                    type="button"
                    onClick={() => {
                      setReviewTarget(null);
                      setReviewRemarks("");
                    }}
                    className="px-3 py-1.5 rounded-[4px] border border-slate-200 bg-white text-xs font-semibold"
                  >
                    Cancel
                  </button>
                  <button
                    type="button"
                    disabled={actionBusy}
                    onClick={() => void handleSubmitReview()}
                    className={`px-3.5 py-1.5 rounded-[4px] border-0 text-white text-xs font-semibold disabled:opacity-60 ${
                      reviewTarget.decision === "APPROVED"
                        ? "bg-[#99A637] hover:bg-[#7d882c]"
                        : "bg-rose-700 hover:bg-rose-800"
                    }`}
                  >
                    {reviewTarget.decision === "APPROVED" ? "Confirm Approve" : "Send Query"}
                  </button>
                </div>
              </div>
            </div>
          </div>
        )}
      </div>
    </AppShell>
  );
}
