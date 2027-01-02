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
  downloadFormalNoticePdf,
  downloadStaffClNoticePdf,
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
  const [activeTab, setActiveTab] = useState<"teacher" | "staff">("teacher");
  const [campusId, setCampusId] = useState<string>("");
  const [caStatus, setCaStatus] = useState<string>("ALL");
  const [search, setSearch] = useState<string>("");
  const [campuses, setCampuses] = useState<Campus[]>([]);
  const [overview, setOverview] = useState<CaMonthlyOverview | null>(null);
  const [staffOverview, setStaffOverview] = useState<{
    billing_month: string;
    staff_cl_deduction_enabled: boolean;
    points_per_half_cl: number;
    summary: {
      total_staff: number;
      sent_to_ca_count: number;
      approved_count: number;
      returned_count: number;
      draft_count: number;
      total_cl_deducted: number;
    };
    rows: Array<{
      id: number;
      recipient_user_id: number;
      recipient_name: string;
      recipient_role: string;
      recipient_role_label: string;
      campus_code: string;
      building_codes: string;
      billing_month: string;
      opening_carry_forward_points: number;
      month_fault_points: number;
      gross_points: number;
      points_per_half_cl: number;
      cl_deducted: number;
      closing_carry_forward_points: number;
      ca_status: string;
      sent_to_ca_at: string;
      ca_reviewed_at: string;
      ca_reviewed_by_name: string | null;
      ca_remarks: string | null;
      custom_ah_note: string | null;
      reasons_summary: string;
    }>;
  } | null>(null);
  const [staffReviewTarget, setStaffReviewTarget] = useState<{
    row: {
      id: number;
      recipient_name: string;
      recipient_role_label: string;
      billing_month: string;
      cl_deducted: number;
      closing_carry_forward_points: number;
    };
    decision: "APPROVED" | "RETURNED";
  } | null>(null);
  const [staffReviewRemarks, setStaffReviewRemarks] = useState("");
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
    }
  }, [user, billingMonth, campusId, caStatus]);

  const loadStaffLedgers = useCallback(async () => {
    if (!user) return;
    try {
      const qs = new URLSearchParams({ billing_month: billingMonth });
      if (campusId) qs.set("campus_id", campusId);
      if (caStatus && caStatus !== "ALL") qs.set("ca_status", caStatus);
      const res = await apiRequest<{
        success: boolean;
        data: NonNullable<typeof staffOverview>;
      }>(`/ca/staff-ledgers?${qs.toString()}`);
      setStaffOverview(res.data);
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to load Staff CL statements.",
      });
    }
  }, [user, billingMonth, campusId, caStatus]);

  useEffect(() => {
    if (!user) return;
    let active = true;
    const t = setTimeout(() => {
      if (!active) return;
      void loadCampuses();
      void loadLedgers();
      void loadStaffLedgers();
    }, 0);
    return () => {
      active = false;
      clearTimeout(t);
    };
  }, [user, loadCampuses, loadLedgers, loadStaffLedgers]);

  async function handleSendStaffToCa() {
    setActionBusy(true);
    setBanner(null);
    try {
      const res = await apiRequest<{ message?: string }>("/ca/staff-ledgers/send-to-ca", {
        method: "POST",
        body: JSON.stringify({
          billing_month: billingMonth,
          campus_id: campusId ? Number(campusId) : null,
        }),
      });
      setBanner({ type: "ok", text: res.message || `Sent ${billingMonth} staff statements to CA.` });
      await loadStaffLedgers();
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to dispatch staff statements to CA.",
      });
    } finally {
      setActionBusy(false);
    }
  }

  async function handleSubmitStaffReview() {
    if (!staffReviewTarget) return;
    setActionBusy(true);
    setBanner(null);
    try {
      const res = await apiRequest<{ message?: string }>(
        `/ca/staff-ledgers/${staffReviewTarget.row.id}/review`,
        {
          method: "POST",
          body: JSON.stringify({
            decision: staffReviewTarget.decision,
            remarks: staffReviewRemarks.trim(),
          }),
        }
      );
      setBanner({ type: "ok", text: res.message || "Staff statement updated." });
      setStaffReviewTarget(null);
      setStaffReviewRemarks("");
      await loadStaffLedgers();
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to review staff statement.",
      });
    } finally {
      setActionBusy(false);
    }
  }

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
          {activeTab === "teacher" && canApprove && (s?.sent_to_ca_count ?? 0) > 0 && (
            <button
              type="button"
              disabled={actionBusy}
              onClick={() => void handleApproveMonth()}
              className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border-0 bg-[#99A637] hover:bg-[#88942e] text-[#010440] text-xs font-bold btn-tactile disabled:opacity-60"
            >
              <ShieldCheck className="w-3.5 h-3.5" />
              Approve All Pending ({s?.sent_to_ca_count})
            </button>
          )}
          {activeTab === "staff" && canSendToCa && (
            <button
              type="button"
              disabled={actionBusy}
              onClick={() => void handleSendStaffToCa()}
              className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#2f41a3] text-white text-xs font-bold btn-tactile disabled:opacity-60"
            >
              <Send className="w-3.5 h-3.5" />
              Send Staff to CA ({billingMonth})
            </button>
          )}
        </div>
      }
    >
      <div className="w-full space-y-4">
        {banner && (
          <div
            role={banner.type === "err" ? "alert" : "status"}
            className={`px-3.5 py-2.5 rounded-lg border text-xs font-semibold flex items-center gap-2 ${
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

        {/* Portal Switcher: Teacher vs Staff (Floor / Bldg / OCS) */}
        <div className="flex flex-wrap items-center gap-1.5 border-b border-slate-200 pb-2">
          <button
            type="button"
            onClick={() => setActiveTab("teacher")}
            className={`px-3 py-1.5 rounded-lg text-xs font-bold border transition-colors ${
              activeTab === "teacher"
                ? "bg-[#3B4FBF]/[0.10] text-[#010440] border-[#3B4FBF]/35"
                : "bg-white text-[#010440] border-slate-200 hover:border-[#3B4FBF]/40"
            }`}
          >
            Teacher CL Statements ({overview?.summary?.total_faculty ?? 0})
          </button>
          <button
            type="button"
            onClick={() => setActiveTab("staff")}
            className={`px-3 py-1.5 rounded-lg text-xs font-bold border transition-colors ${
              activeTab === "staff"
                ? "bg-[#3B4FBF]/[0.10] text-[#010440] border-[#3B4FBF]/35"
                : "bg-white text-[#010440] border-slate-200 hover:border-[#3B4FBF]/40"
            }`}
          >
            Staff CL Statements — Floor / Bldg / OCS ({staffOverview?.summary?.total_staff ?? 0})
          </button>
        </div>

        {activeTab === "staff" && (
          <div className="space-y-3 text-xs">
            {staffOverview && !staffOverview.staff_cl_deduction_enabled && (
              <div className="px-3.5 py-2.5 rounded-lg border border-amber-300 bg-amber-50 text-amber-950 font-medium">
                <strong>Staff CL Deduction is currently OFF (Tracking Only):</strong> Fault points are recorded and totaled for Floor Incharge, Building Incharge &amp; OCS Scheduler accounts with <strong>0 CL deducted</strong>.
              </div>
            )}

            <div className="card-clean rounded-xl bg-white p-3.5 grid grid-cols-1 sm:grid-cols-3 gap-2.5">
              <label className="space-y-1">
                <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Billing Month</span>
                <input
                  type="month"
                  value={billingMonth}
                  onChange={(e) => setBillingMonth(e.target.value)}
                  className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white font-mono"
                />
              </label>
              <label className="space-y-1">
                <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Wing / Campus</span>
                <select
                  value={campusId}
                  onChange={(e) => setCampusId(e.target.value)}
                  className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white"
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
                  className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white font-semibold"
                >
                  <option value="ALL">All Statuses</option>
                  <option value="SENT_TO_CA">Sent to CA (Pending)</option>
                  <option value="APPROVED">Approved by CA</option>
                  <option value="RETURNED">Returned / Query</option>
                  <option value="DRAFT">Draft</option>
                </select>
              </label>
            </div>

            <div className="card-clean rounded-xl bg-white overflow-x-auto">
              <table className="w-full text-left border-collapse text-xs">
                <thead>
                  <tr className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[10px] uppercase whitespace-nowrap">
                    <th scope="col" className="px-3 py-2 font-bold">Staff Member</th>
                    <th scope="col" className="px-3 py-2 font-bold">Role / Wing</th>
                    <th scope="col" className="px-3 py-2 font-bold text-right">Carry In</th>
                    <th scope="col" className="px-3 py-2 font-bold text-right">Month Pts</th>
                    <th scope="col" className="px-3 py-2 font-bold text-right">Total Pts</th>
                    <th scope="col" className="px-3 py-2 font-bold text-right">CL</th>
                    <th scope="col" className="px-3 py-2 font-bold text-right">Carry Out</th>
                    <th scope="col" className="px-3 py-2 font-bold">Status</th>
                    <th scope="col" className="px-3 py-2 font-bold text-right">Actions</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {(!staffOverview || staffOverview.rows.length === 0) ? (
                    <tr>
                      <td colSpan={9} className="px-4 py-8 text-center text-slate-600">
                        No staff monthly statements found for {billingMonth}.
                      </td>
                    </tr>
                  ) : (
                    staffOverview.rows.map((row) => (
                      <tr key={row.id} className="hover:bg-[#F6F8FA]/60">
                        <td className="px-3 py-2">
                          <div className="font-semibold text-[#010440]">{row.recipient_name}</div>
                          {row.reasons_summary && (
                            <div className="text-[10px] text-slate-600 max-w-xs truncate" title={row.reasons_summary}>
                              {row.reasons_summary}
                            </div>
                          )}
                        </td>
                        <td className="px-3 py-2 whitespace-nowrap">
                          <div>{row.recipient_role_label}</div>
                          <div className="text-[10px] text-slate-600 font-mono">
                            {row.campus_code}{row.building_codes ? ` · ${row.building_codes}` : ""}
                          </div>
                        </td>
                        <td className="px-3 py-2 text-right font-mono">{row.opening_carry_forward_points}</td>
                        <td className="px-3 py-2 text-right font-mono font-semibold">{row.month_fault_points}</td>
                        <td className="px-3 py-2 text-right font-mono font-bold text-[#010440]">{row.gross_points}</td>
                        <td className="px-3 py-2 text-right font-mono font-bold text-rose-700">{row.cl_deducted} CL</td>
                        <td className="px-3 py-2 text-right font-mono">{row.closing_carry_forward_points}</td>
                        <td className="px-3 py-2 whitespace-nowrap">
                          <span className={`px-2 py-0.5 rounded-lg font-mono text-[10px] font-bold border ${
                            row.ca_status === "APPROVED"
                              ? "bg-[#99A637]/15 border-[#99A637]/50 text-[#3F4A0E]"
                              : row.ca_status === "RETURNED"
                                ? "bg-rose-50 border-rose-200 text-rose-800"
                                : row.ca_status === "SENT_TO_CA"
                                  ? "bg-[#3B4FBF]/10 border-[#3B4FBF]/30 text-[#010440]"
                                  : "bg-slate-100 border-slate-200 text-slate-700"
                          }`}>
                            {row.ca_status}
                          </span>
                          {row.ca_remarks && (
                            <div className="text-[10px] text-slate-600 max-w-[160px] truncate" title={row.ca_remarks}>
                              {row.ca_remarks}
                            </div>
                          )}
                        </td>
                        <td className="px-3 py-2 text-right whitespace-nowrap">
                          <div className="inline-flex items-center gap-1">
                            <button
                              type="button"
                              onClick={() => void runDownload(() => downloadStaffClNoticePdf(row.recipient_user_id, row.billing_month, row.recipient_role))}
                              className="px-2 py-1 rounded-lg border border-slate-200 bg-white text-[10px] font-semibold hover:border-[#3B4FBF]/40 inline-flex items-center gap-1"
                            >
                              <FileText className="w-3 h-3" /> PDF
                            </button>
                            {canApprove && row.ca_status === "SENT_TO_CA" && (
                              <>
                                <button
                                  type="button"
                                  disabled={actionBusy}
                                  onClick={() => {
                                    setStaffReviewRemarks("");
                                    setStaffReviewTarget({ row, decision: "APPROVED" });
                                  }}
                                  className="px-2 py-1 rounded-lg border-0 bg-[#99A637] text-[#010440] text-[10px] font-bold"
                                >
                                  Approve
                                </button>
                                <button
                                  type="button"
                                  disabled={actionBusy}
                                  onClick={() => {
                                    setStaffReviewRemarks("");
                                    setStaffReviewTarget({ row, decision: "RETURNED" });
                                  }}
                                  className="px-2 py-1 rounded-lg border-0 bg-rose-700 text-white text-[10px] font-bold"
                                >
                                  Query
                                </button>
                              </>
                            )}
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

        {activeTab === "teacher" && (
        <>
        {/* Filter & Export Controls */}
        <div className="card-clean rounded-xl bg-white p-3.5 space-y-3 text-xs">
          <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2.5">
            <label className="space-y-1">
              <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Billing Month</span>
              <input
                type="month"
                value={billingMonth}
                onChange={(e) => setBillingMonth(e.target.value)}
                className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white font-mono"
              />
            </label>
            <label className="space-y-1">
              <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Wing / Campus</span>
              <select
                value={campusId}
                onChange={(e) => setCampusId(e.target.value)}
                className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white"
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
                className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white font-semibold"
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
                className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white"
              />
            </label>
          </div>

          <div className="pt-2 border-t border-slate-100 flex flex-wrap items-center justify-between gap-2.5">
            <div className="flex flex-wrap items-center gap-3 text-[11px] text-slate-700">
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
                className="px-2 py-1 border border-slate-200 rounded-lg bg-[#F6F8FA] text-[11px] w-56"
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
                className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-slate-200 bg-white hover:border-[#3B4FBF]/45 text-[#010440] text-xs font-semibold btn-tactile"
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
                className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border-0 bg-[#010440] hover:bg-[#3B4FBF] text-white text-xs font-semibold btn-tactile"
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
                className="flex-1 px-2.5 py-1.5 border border-slate-200 rounded-lg bg-[#F6F8FA]"
              />
              <button
                type="button"
                disabled={actionBusy}
                onClick={() => void handleSendMonthToCa()}
                className="inline-flex items-center justify-center gap-1.5 px-3.5 py-1.5 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold whitespace-nowrap btn-tactile disabled:opacity-60"
              >
                <Send className="w-3.5 h-3.5" />
                Generate &amp; Send {billingMonth} to CA
              </button>
            </div>
          )}
        </div>

        {s?.cl_deduction_enabled === false && (
          <div className="px-3.5 py-2.5 rounded-md border border-amber-300 bg-amber-50 text-xs font-semibold text-amber-950">
            CL Deduction: OFF (Points tracked only) — New and draft monthly calculations record 0 CL and skip automatic CL deduction notices until re-enabled in Settings &amp; Policies.
          </div>
        )}

        {/* KPI Cards */}
        <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-2.5 text-xs tabular-nums">
          <button
            type="button"
            onClick={() => setCaStatus("ALL")}
            className={`text-left p-3 card-clean rounded-xl bg-white hover:border-[#3B4FBF]/45 btn-tactile ${
              caStatus === "ALL" ? "border-[#010440]" : ""
            }`}
          >
            <div className="text-[10px] font-bold uppercase text-[#4B71BF]">Statements</div>
            <div className="text-lg font-bold text-[#010440] mt-0.5">{s?.total_faculty ?? 0}</div>
            <div className="text-[10px] text-slate-600">
              Rule: {s?.points_per_half_cl ?? 9} pts = {s?.cl_step ?? 0.5} CL
            </div>
          </button>
          <div className="p-3 card-clean rounded-xl bg-white">
            <div className="text-[10px] font-bold uppercase text-[#4B71BF]">Total CL Deducted</div>
            <div className="text-lg font-bold text-rose-700 mt-0.5">{s?.total_cl_deducted ?? 0} CL</div>
            <div className="text-[10px] text-slate-600">
              Gross: {s?.total_gross_points ?? 0} pts
            </div>
          </div>
          <div className="p-3 card-clean rounded-xl bg-white">
            <div className="text-[10px] font-bold uppercase text-[#4B71BF]">Next Carry-Forward</div>
            <div className="text-lg font-bold text-[#010440] mt-0.5">{s?.total_closing_carry ?? 0} pts</div>
            <div className="text-[10px] text-slate-600">
              Auto-send: Day {s?.ca_dispatch_day ?? 1} · {s?.ca_dispatch_time ?? "09:00"} IST
            </div>
          </div>
          <button
            type="button"
            onClick={() => setCaStatus("SENT_TO_CA")}
            className={`text-left p-3 card-clean rounded-xl bg-white hover:border-[#3B4FBF]/45 btn-tactile ${
              caStatus === "SENT_TO_CA" ? "border-[#3B4FBF]" : ""
            }`}
          >
            <div className="text-[10px] font-bold uppercase text-[#3B4FBF]">Pending Review</div>
            <div className="text-lg font-bold text-[#010440] mt-0.5">{s?.sent_to_ca_count ?? 0}</div>
            <div className="text-[10px] text-slate-600">Sent to CA</div>
          </button>
          <button
            type="button"
            onClick={() => setCaStatus("APPROVED")}
            className={`text-left p-3 card-clean rounded-xl bg-white hover:border-[#3B4FBF]/45 btn-tactile ${
              caStatus === "APPROVED" ? "border-[#99A637]" : ""
            }`}
          >
            <div className="text-[10px] font-bold uppercase text-[#495113]">Approved</div>
            <div className="text-lg font-bold text-[#010440] mt-0.5">{s?.approved_count ?? 0}</div>
            <div className="text-[10px] text-slate-600">CA complete</div>
          </button>
          <button
            type="button"
            onClick={() => setCaStatus("RETURNED")}
            className={`text-left p-3 card-clean rounded-xl bg-white hover:border-[#3B4FBF]/45 btn-tactile ${
              caStatus === "RETURNED" ? "border-amber-400" : ""
            }`}
          >
            <div className="text-[10px] font-bold uppercase text-amber-800">Returned / Query</div>
            <div className="text-lg font-bold text-[#010440] mt-0.5">{s?.returned_count ?? 0}</div>
            <div className="text-[10px] text-slate-600">Draft: {s?.draft_count ?? 0}</div>
          </button>
        </div>

        {/* Main Statement Table */}
        <div className="card-clean rounded-xl bg-white overflow-hidden">
          <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-xs font-semibold flex flex-wrap items-center justify-between gap-2">
            <span>
              Teacher Monthly CL Deduction Statements — {billingMonth} ({filteredRows.length} faculty · {s?.total_notices ?? 0} official notices)
            </span>
            <span className="text-[10px] font-medium text-slate-600">Click any row to inspect official notice PDFs &amp; exact fault reasons</span>
          </div>
          <div className="overflow-x-auto ocs-scroll">
            <table className="w-full min-w-[900px] text-xs text-left tabular-nums">
              <thead className="bg-[#F6F8FA] text-[#010440] border-b border-slate-200 text-[11px]">
                <tr>
                  <th scope="col" className="px-3 py-2">Faculty</th>
                  <th scope="col" className="px-3 py-2">Open</th>
                  <th scope="col" className="px-3 py-2">Month</th>
                  <th scope="col" className="px-3 py-2">Gross</th>
                  <th scope="col" className="px-3 py-2">CL Deducted</th>
                  <th scope="col" className="px-3 py-2">Next Carry</th>
                  <th scope="col" className="px-3 py-2">Notices</th>
                  <th scope="col" className="px-3 py-2">Reasons Summary</th>
                  <th scope="col" className="px-3 py-2">CA Status</th>
                  <th scope="col" className="px-3 py-2 text-right">Actions</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {filteredRows.length === 0 ? (
                  <tr>
                    <td colSpan={10} className="px-3 py-10 text-center text-slate-600">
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
                                <ChevronRight className="w-3.5 h-3.5 text-slate-500 shrink-0" />
                              )}
                              <div>
                                <div className="font-semibold text-[#010440]">
                                  <span className="font-mono text-[#3B4FBF]">{r.faculty_code}</span> ·{" "}
                                  {r.faculty_name}
                                </div>
                                <div className="text-[10px] text-slate-600">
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
                          <td className="px-3 py-2 whitespace-nowrap">
                            {(r.notices_count ?? r.notices?.length ?? 0) > 0 ? (
                              <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-lg bg-[#EEF2FF] border border-[#3B4FBF]/30 text-[#010440] text-[10px] font-bold font-mono">
                                <FileText className="w-3 h-3 text-[#3B4FBF]" />
                                {r.notices_count ?? r.notices?.length ?? 0}
                              </span>
                            ) : (
                              <span className="text-slate-500 text-[11px]">—</span>
                            )}
                          </td>
                          <td className="px-3 py-2 max-w-[240px]">
                            <div className="cell-2line text-[11px] text-slate-700">
                              {r.reasons_summary}
                            </div>
                          </td>
                          <td className="px-3 py-2 whitespace-nowrap">
                            <span
                              className={`px-2 py-0.5 rounded-lg border text-[10px] font-bold ${
                                r.ca_status === "APPROVED"
                                  ? "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                                  : r.ca_status === "RETURNED"
                                    ? "bg-rose-50 border-rose-300 text-rose-800"
                                    : r.ca_status === "SENT_TO_CA"
                                      ? "bg-[#3B4FBF]/10 border-[#3B4FBF] text-[#3B4FBF]"
                                      : "bg-[#F6F8FA] border-slate-200 text-slate-700"
                              }`}
                            >
                              {r.ca_status.replace(/_/g, " ")}
                            </span>
                            {r.ca_reviewed_by_name && (
                              <div className="text-[10px] text-slate-600 mt-0.5">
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
                                className="inline-flex items-center gap-1 px-2 py-1 rounded-lg border border-slate-200 bg-white hover:border-[#3B4FBF]/45 text-[11px] font-semibold text-[#010440]"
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
                                    className="px-2 py-1 rounded-lg border-0 bg-[#99A637] hover:bg-[#88942e] text-[#010440] text-[11px] font-bold"
                                  >
                                    Approve
                                  </button>
                                  <button
                                    type="button"
                                    onClick={() => {
                                      setReviewTarget({ row: r, decision: "RETURNED" });
                                      setReviewRemarks("");
                                    }}
                                    className="px-2 py-1 rounded-lg border border-rose-200 bg-rose-50 hover:bg-rose-100 text-rose-800 text-[11px] font-semibold"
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
                            <td colSpan={10} className="px-4 py-3 space-y-2.5">
                              {(r.custom_ah_note || r.ca_remarks) && (
                                <div className="p-2.5 rounded-lg bg-white border border-slate-200 text-[11px] space-y-1">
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

                              {/* Official Notices Issued for this Teacher */}
                              <div className="overflow-x-auto ocs-scroll border border-slate-200 rounded-lg bg-white">
                                <div className="px-3 py-1.5 bg-[#EEF2FF] border-b border-slate-200 text-[11px] font-bold text-[#010440] flex items-center justify-between gap-2">
                                  <span className="inline-flex items-center gap-1.5">
                                    <FileText className="w-3.5 h-3.5 text-[#3B4FBF]" />
                                    Official Notices Issued — {r.billing_month} ({r.notices?.length ?? 0})
                                  </span>
                                  <span className="text-[10px] font-normal text-slate-700">
                                    Approved/active notices only (rejected notices excluded)
                                  </span>
                                </div>
                                {!r.notices || r.notices.length === 0 ? (
                                  <div className="px-3 py-3 text-[11px] text-slate-600">
                                    No active official notice letters recorded for {r.faculty_code} in {r.billing_month}.
                                  </div>
                                ) : (
                                  <div className="overflow-x-auto ocs-scroll">
                                  <table className="w-full min-w-[600px] text-[11px] text-left tabular-nums">
                                    <thead className="bg-[#F6F8FA] text-[#010440] border-b border-slate-200 font-semibold">
                                      <tr>
                                        <th scope="col" className="px-2.5 py-1.5">Ref. No.</th>
                                        <th scope="col" className="px-2.5 py-1.5">Date</th>
                                        <th scope="col" className="px-2.5 py-1.5">Notice Title</th>
                                        <th scope="col" className="px-2.5 py-1.5">Status</th>
                                        <th scope="col" className="px-2.5 py-1.5">Points</th>
                                        <th scope="col" className="px-2.5 py-1.5 text-right">PDF</th>
                                      </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100">
                                      {r.notices.map((nt) => (
                                        <tr key={nt.id}>
                                          <td className="px-2.5 py-1.5 font-mono font-semibold text-[#010440] whitespace-nowrap">
                                            {nt.reference_no || `#${nt.id}`}
                                          </td>
                                          <td className="px-2.5 py-1.5 font-mono whitespace-nowrap">
                                            {nt.notice_date || "—"}
                                          </td>
                                          <td className="px-2.5 py-1.5">
                                            <div className="font-semibold text-[#010440]">{nt.title}</div>
                                            <div className="text-[10px] text-slate-600">
                                              {nt.campus_code || r.campus_code} · {nt.custom_type_label || nt.category}
                                            </div>
                                          </td>
                                          <td className="px-2.5 py-1.5 text-[10px] font-semibold text-[#010440]">
                                            {nt.final_validity_label}
                                          </td>
                                          <td className="px-2.5 py-1.5 font-mono whitespace-nowrap">
                                            {nt.fault_total_points > 0 ? `+${nt.fault_total_points} pt` : "—"}
                                          </td>
                                          <td className="px-2.5 py-1.5 text-right whitespace-nowrap">
                                            <button
                                              type="button"
                                              onClick={() =>
                                                void runDownload(() =>
                                                  downloadFormalNoticePdf(
                                                    nt.id,
                                                    nt.reference_no || r.faculty_code || String(nt.id)
                                                  )
                                                )
                                              }
                                              className="inline-flex items-center gap-1 px-2 py-1 rounded-lg border border-[#3B4FBF]/35 bg-[#EEF2FF] hover:bg-[#3B4FBF] hover:text-white text-[#010440] text-[10px] font-semibold btn-tactile"
                                            >
                                              <Download className="w-3 h-3" />
                                              Notice PDF
                                            </button>
                                          </td>
                                        </tr>
                                      ))}
                                    </tbody>
                                  </table>
                                  </div>
                                )}
                              </div>

                              <div className="overflow-x-auto ocs-scroll border border-slate-200 rounded-lg bg-white">
                                <table className="w-full min-w-[600px] text-[11px] text-left tabular-nums">
                                  <thead className="bg-[#F6F8FA] text-[#010440] border-b border-slate-200 font-semibold">
                                    <tr>
                                      <th scope="col" className="px-2.5 py-1.5">Date</th>
                                      <th scope="col" className="px-2.5 py-1.5">Rule / Source</th>
                                      <th scope="col" className="px-2.5 py-1.5">Exact Reason</th>
                                      <th scope="col" className="px-2.5 py-1.5">Qty × Pt</th>
                                      <th scope="col" className="px-2.5 py-1.5">Total</th>
                                      <th scope="col" className="px-2.5 py-1.5">Status</th>
                                    </tr>
                                  </thead>
                                  <tbody className="divide-y divide-slate-100">
                                    {r.entries.length === 0 ? (
                                      <tr>
                                        <td colSpan={6} className="px-2.5 py-4 text-center text-slate-600">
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
                                            <span className="text-slate-600">({en.source})</span>
                                          </td>
                                          <td className="px-2.5 py-1.5">
                                            {en.reason || "—"}
                                            {en.teacher_notice_id && en.notice_reference_no && (
                                              <div className="mt-0.5">
                                                <button
                                                  type="button"
                                                  onClick={() =>
                                                    void runDownload(() =>
                                                      downloadFormalNoticePdf(
                                                        en.teacher_notice_id!,
                                                        en.notice_reference_no || r.faculty_code || String(en.teacher_notice_id)
                                                      )
                                                    )
                                                  }
                                                  className="inline-flex items-center gap-1 font-mono text-[10px] font-semibold text-[#3B4FBF] hover:underline"
                                                >
                                                  <FileText className="w-2.5 h-2.5" />
                                                  {en.notice_reference_no} (PDF)
                                                </button>
                                              </div>
                                            )}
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
        </>
        )}

        {/* Staff Approve / Query Modal */}
        {staffReviewTarget && (
          <div className="fixed inset-0 z-50 bg-slate-950/50 flex items-center justify-center p-4">
            <div className="w-full max-w-md bg-white rounded-md border border-slate-200 overflow-hidden">
              <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-xs font-semibold">
                {staffReviewTarget.decision === "APPROVED"
                  ? "Approve Staff Monthly Statement"
                  : "Return Staff Statement with Query"}
              </div>
              <div className="p-4 space-y-3 text-xs">
                <div className="p-2.5 rounded-lg bg-[#F6F8FA] border border-slate-200">
                  <strong>{staffReviewTarget.row.recipient_name}</strong> — {staffReviewTarget.row.recipient_role_label}
                  <div className="text-[11px] text-slate-700 mt-0.5">
                    Month: {staffReviewTarget.row.billing_month} · CL:{" "}
                    <strong className="text-rose-700">{staffReviewTarget.row.cl_deducted} CL</strong> · Carry:{" "}
                    <strong>{staffReviewTarget.row.closing_carry_forward_points} pts</strong>
                  </div>
                </div>
                <label className="space-y-1 block">
                  <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                    {staffReviewTarget.decision === "APPROVED" ? "Approval Remark (Optional)" : "Query Reason (Required)"}
                  </span>
                  <textarea
                    rows={3}
                    value={staffReviewRemarks}
                    onChange={(e) => setStaffReviewRemarks(e.target.value)}
                    placeholder={
                      staffReviewTarget.decision === "APPROVED"
                        ? "Verified against staff tracking sheet."
                        : "Explain which staff fault entry or CL value needs review..."
                    }
                    className="w-full px-2.5 py-2 border border-slate-200 rounded-lg bg-white"
                  />
                </label>
                <div className="flex justify-end gap-2">
                  <button
                    type="button"
                    onClick={() => {
                      setStaffReviewTarget(null);
                      setStaffReviewRemarks("");
                    }}
                    className="px-3 py-1.5 rounded-lg border border-slate-200 bg-white text-xs font-semibold"
                  >
                    Cancel
                  </button>
                  <button
                    type="button"
                    disabled={actionBusy}
                    onClick={() => void handleSubmitStaffReview()}
                    className={`px-3.5 py-1.5 rounded-lg border-0 text-white text-xs font-semibold disabled:opacity-60 ${
                      staffReviewTarget.decision === "APPROVED"
                        ? "bg-[#99A637] hover:bg-[#7d882c]"
                        : "bg-rose-700 hover:bg-rose-800"
                    }`}
                  >
                    {staffReviewTarget.decision === "APPROVED" ? "Confirm Approve" : "Send Query"}
                  </button>
                </div>
              </div>
            </div>
          </div>
        )}

        {/* Approve / Query Modal */}
        {reviewTarget && (
          <div className="fixed inset-0 z-50 bg-slate-950/50 flex items-center justify-center p-4">
            <div className="w-full max-w-md bg-white rounded-md border border-slate-200 overflow-hidden">
              <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-xs font-semibold">
                {reviewTarget.decision === "APPROVED"
                  ? "Approve Monthly CL Deduction"
                  : "Return Statement with Query"}
              </div>
              <div className="p-4 space-y-3 text-xs">
                <div className="p-2.5 rounded-lg bg-[#F6F8FA] border border-slate-200">
                  <strong>{reviewTarget.row.faculty_code}</strong> — {reviewTarget.row.faculty_name}
                  <div className="text-[11px] text-slate-700 mt-0.5">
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
                    className="w-full px-2.5 py-2 border border-slate-200 rounded-lg bg-white"
                  />
                </label>
                <div className="flex justify-end gap-2">
                  <button
                    type="button"
                    onClick={() => {
                      setReviewTarget(null);
                      setReviewRemarks("");
                    }}
                    className="px-3 py-1.5 rounded-lg border border-slate-200 bg-white text-xs font-semibold"
                  >
                    Cancel
                  </button>
                  <button
                    type="button"
                    disabled={actionBusy}
                    onClick={() => void handleSubmitReview()}
                    className={`px-3.5 py-1.5 rounded-lg border-0 text-white text-xs font-semibold disabled:opacity-60 ${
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
