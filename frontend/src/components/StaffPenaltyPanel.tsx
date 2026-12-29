"use client";

import { useCallback, useEffect, useMemo, useState } from "react";
import { Download, Plus, ShieldCheck, X } from "lucide-react";
import { apiRequest, downloadStaffClNoticePdf } from "@/lib/api";
import type {
  StaffNoticeRecipient,
  StaffPenaltyEntryItem,
  StaffPenaltyMonthlyLedgerItem,
  StaffPenaltyRuleItem,
} from "@/lib/types";

export function StaffPenaltyPanel({ billingMonth }: { billingMonth: string }) {
  const [month, setMonth] = useState(billingMonth);
  const [entries, setEntries] = useState<StaffPenaltyEntryItem[]>([]);
  const [ledgers, setLedgers] = useState<StaffPenaltyMonthlyLedgerItem[]>([]);
  const [rules, setRules] = useState<StaffPenaltyRuleItem[]>([]);
  const [recipients, setRecipients] = useState<StaffNoticeRecipient[]>([]);
  const [clEnabled, setClEnabled] = useState(false);
  const [policyMeta, setPolicyMeta] = useState({ points_per_half_cl: 9, cl_step: 0.5, cycle_day: 10 });
  const [busy, setBusy] = useState(true);
  const [banner, setBanner] = useState<{ type: "ok" | "err"; text: string } | null>(null);

  const [recipientId, setRecipientId] = useState("");
  const [ruleId, setRuleId] = useState("");
  const [entryDate, setEntryDate] = useState(() => new Date().toISOString().slice(0, 10));
  const [quantity, setQuantity] = useState("1");
  const [reason, setReason] = useState("");
  const [submitting, setSubmitting] = useState(false);

  const loadAll = useCallback(async () => {
    setBusy(true);
    try {
      const [pRes, rRes, recRes] = await Promise.all([
        apiRequest<{
          success: boolean;
          data: {
            entries: StaffPenaltyEntryItem[];
            monthly_ledgers: StaffPenaltyMonthlyLedgerItem[];
            policy: {
              enabled: boolean;
              points_per_half_cl: number;
              cl_step: number;
              cycle_day: number;
            };
          };
        }>(`/governance/staff-penalties?billing_month=${encodeURIComponent(month)}`),
        apiRequest<{ success: boolean; data: StaffPenaltyRuleItem[] }>("/governance/staff-penalty-rules"),
        apiRequest<{ success: boolean; data: StaffNoticeRecipient[] }>("/admin/staff-notice-recipients").catch(() => ({
          success: true,
          data: [] as StaffNoticeRecipient[],
        })),
      ]);
      setEntries(pRes.data.entries || []);
      setLedgers(pRes.data.monthly_ledgers || []);
      setClEnabled(Boolean(pRes.data.policy?.enabled));
      setPolicyMeta({
        points_per_half_cl: pRes.data.policy?.points_per_half_cl ?? 9,
        cl_step: pRes.data.policy?.cl_step ?? 0.5,
        cycle_day: pRes.data.policy?.cycle_day ?? 10,
      });
      setRules(rRes.data || []);
      setRecipients(recRes.data || []);
    } catch (err) {
      setBanner({ type: "err", text: err instanceof Error ? err.message : "Failed to load staff fault ledger." });
    } finally {
      setBusy(false);
    }
  }, [month]);

  useEffect(() => {
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) void loadAll();
    });
    return () => {
      cancelled = true;
    };
  }, [loadAll]);

  const selectedRecipient = useMemo(
    () => recipients.find((r) => String(r.id) === recipientId) || null,
    [recipients, recipientId]
  );

  const filteredRules = useMemo(() => {
    const active = rules.filter((r) => r.is_active);
    if (!selectedRecipient) return active;
    return active.filter((r) => r.target_role === "ALL" || r.target_role === selectedRecipient.role);
  }, [rules, selectedRecipient]);

  async function handleAddEntry(e: React.FormEvent) {
    e.preventDefault();
    if (!recipientId || !ruleId || reason.trim().length < 5) {
      setBanner({ type: "err", text: "Select staff member, fault rule, and enter reason (min 5 chars)." });
      return;
    }
    setSubmitting(true);
    setBanner(null);
    try {
      await apiRequest("/governance/staff-penalties", {
        method: "POST",
        body: JSON.stringify({
          recipient_user_id: Number(recipientId),
          staff_penalty_rule_id: Number(ruleId),
          entry_date: entryDate,
          quantity: Math.max(1, Number(quantity) || 1),
          reason: reason.trim(),
        }),
      });
      setReason("");
      setQuantity("1");
      setBanner({ type: "ok", text: "Staff fault point entry saved." });
      await loadAll();
    } catch (err) {
      setBanner({ type: "err", text: err instanceof Error ? err.message : "Failed to save fault entry." });
    } finally {
      setSubmitting(false);
    }
  }

  async function handleGenerateMonthly() {
    setBanner(null);
    try {
      const res = await apiRequest<{ success: boolean; message?: string }>("/governance/staff-penalties/generate-monthly", {
        method: "POST",
        body: JSON.stringify({ billing_month: month }),
      });
      setBanner({ type: "ok", text: res.message || "Staff monthly statements generated." });
      await loadAll();
    } catch (err) {
      setBanner({ type: "err", text: err instanceof Error ? err.message : "Failed to generate staff monthly statements." });
    }
  }

  async function handleWaive(entryId: number) {
    const waiveReason = window.prompt("Enter reason to waive this staff fault entry (min 5 chars):");
    if (!waiveReason || waiveReason.trim().length < 5) return;
    setBanner(null);
    try {
      await apiRequest(`/governance/staff-penalties/${entryId}/waive`, {
        method: "POST",
        body: JSON.stringify({ reason: waiveReason.trim() }),
      });
      setBanner({ type: "ok", text: "Staff fault entry waived." });
      await loadAll();
    } catch (err) {
      setBanner({ type: "err", text: err instanceof Error ? err.message : "Unable to waive entry." });
    }
  }

  const totalActivePts = entries
    .filter((e) => e.status === "ACTIVE")
    .reduce((sum, e) => sum + e.total_points, 0);
  const totalCl = ledgers.reduce((sum, l) => sum + Number(l.cl_deducted || 0), 0);

  return (
    <div className="space-y-4">
      <div
        className={`px-3.5 py-2.5 rounded-md border text-xs font-semibold ${
          clEnabled
            ? "bg-[#EEF2FF] border-[#3B4FBF]/40 text-[#010440]"
            : "bg-amber-50 border-amber-300 text-amber-950"
        }`}
      >
        {clEnabled
          ? `Staff CL Deduction: ON — ${policyMeta.points_per_half_cl} pts = ${policyMeta.cl_step} CL · Cycle Day ${policyMeta.cycle_day} (Separate from Teachers).`
          : "Staff CL Deduction: OFF (Tracking Format Ready) — Floor Incharge, Building Incharge & OCS Scheduler points record cleanly with 0 CL deducted. Enable & tune points anytime in Settings & Policies (Section 4)."}
      </div>

      {banner && (
        <div
          role={banner.type === "err" ? "alert" : "status"}
          className={`px-3.5 py-2 rounded-[4px] border text-xs font-semibold flex items-center justify-between gap-2 ${
            banner.type === "ok"
              ? "bg-[#99A637]/15 border-[#99A637]/50 text-[#010440]"
              : "bg-rose-50 border-rose-200 text-rose-800"
          }`}
        >
          <span>{banner.text}</span>
          <button type="button" onClick={() => setBanner(null)} aria-label="Dismiss message">
            <X className="w-3.5 h-3.5" />
          </button>
        </div>
      )}

      {/* KPI & Monthly Run */}
      <div className="card-clean rounded-md bg-white overflow-hidden">
        <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 flex flex-wrap items-center justify-between gap-2 text-xs font-semibold text-[#010440]">
          <span>Staff Monthly Fault &amp; CL Statement Run ({month})</span>
          <span className="font-mono text-[11px] text-[#3B4FBF]">
            Active: {totalActivePts} pts · CL: {totalCl}
          </span>
        </div>
        <div className="p-4 flex flex-wrap items-end gap-3 text-xs">
          <label className="space-y-1">
            <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Billing Month</span>
            <input
              type="month"
              value={month}
              onChange={(e) => setMonth(e.target.value)}
              className="px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white font-mono"
            />
          </label>
          <button
            type="button"
            onClick={() => void handleGenerateMonthly()}
            className="px-3.5 py-2 rounded-[4px] bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile"
          >
            Generate Staff Statements
          </button>
        </div>
      </div>

      {/* Quick Record Staff Fault Form */}
      <form onSubmit={handleAddEntry} className="card-clean rounded-md bg-white p-4 space-y-3 text-xs">
        <div className="font-semibold text-[#010440] flex items-center gap-1.5">
          <Plus className="w-3.5 h-3.5 text-[#3B4FBF]" />
          <span>Record Staff Fault Point Entry (Floor / Building / OCS)</span>
        </div>
        <div className="grid grid-cols-1 md:grid-cols-4 gap-2.5">
          <select
            value={recipientId}
            onChange={(e) => {
              setRecipientId(e.target.value);
              setRuleId("");
            }}
            className="px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white"
            required
          >
            <option value="">-- Select Staff Member --</option>
            {recipients.map((r) => (
              <option key={r.id} value={r.id}>
                {r.name} ({r.role_label})
              </option>
            ))}
          </select>
          <select
            value={ruleId}
            onChange={(e) => setRuleId(e.target.value)}
            className="px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white"
            required
          >
            <option value="">-- Select Staff Fault Rule --</option>
            {filteredRules.map((rule) => (
              <option key={rule.id} value={rule.id}>
                [{rule.code}] {rule.name} (+{rule.default_points} pt)
              </option>
            ))}
          </select>
          <input
            type="date"
            value={entryDate}
            onChange={(e) => setEntryDate(e.target.value)}
            className="px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white font-mono"
            required
          />
          <input
            type="number"
            min={1}
            max={100}
            value={quantity}
            onChange={(e) => setQuantity(e.target.value)}
            placeholder="Qty"
            className="px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white font-mono"
          />
        </div>
        <div className="flex flex-col sm:flex-row gap-2">
          <input
            type="text"
            minLength={5}
            maxLength={500}
            value={reason}
            onChange={(e) => setReason(e.target.value)}
            placeholder="Exact reason / reference (min 5 chars)..."
            className="flex-1 px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white"
            required
          />
          <button
            type="submit"
            disabled={submitting}
            className="px-4 py-1.5 rounded-[4px] bg-[#010440] text-white text-xs font-semibold btn-tactile disabled:opacity-60"
          >
            {submitting ? "Saving..." : "Save Staff Fault"}
          </button>
        </div>
      </form>

      {/* Monthly Statements Table */}
      {ledgers.length > 0 && (
        <div className="card-clean rounded-md bg-white overflow-hidden">
          <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-xs font-semibold text-[#010440]">
            Staff Monthly Statements &amp; CL Format PDFs ({month})
          </div>
          <div className="overflow-x-auto ocs-scroll">
            <table className="w-full min-w-[700px] text-xs text-left tabular-nums">
              <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[11px] text-[#010440]">
                <tr>
                  <th className="px-3 py-2">Staff</th>
                  <th className="px-3 py-2">Role</th>
                  <th className="px-3 py-2 text-right">Open</th>
                  <th className="px-3 py-2 text-right">Month</th>
                  <th className="px-3 py-2 text-right">Gross</th>
                  <th className="px-3 py-2 text-right">CL Deducted</th>
                  <th className="px-3 py-2 text-right">Next Carry</th>
                  <th className="px-3 py-2 text-right">PDF</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-200/70">
                {ledgers.map((l) => (
                  <tr key={l.id}>
                    <td className="px-3 py-2 font-semibold text-[#010440]">{l.recipient_name}</td>
                    <td className="px-3 py-2 text-slate-600">{l.recipient_role_label}</td>
                    <td className="px-3 py-2 text-right">{l.opening_carry_forward_points}</td>
                    <td className="px-3 py-2 text-right font-semibold">+{l.month_fault_points}</td>
                    <td className="px-3 py-2 text-right font-bold">{l.gross_points}</td>
                    <td className="px-3 py-2 text-right font-bold text-rose-700">{l.cl_deducted} CL</td>
                    <td className="px-3 py-2 text-right">{l.closing_carry_forward_points}</td>
                    <td className="px-3 py-2 text-right">
                      <button
                        type="button"
                        onClick={() => void downloadStaffClNoticePdf(l.recipient_user_id, month, l.recipient_role)}
                        className="inline-flex items-center gap-1 px-2 py-1 rounded-[4px] border border-[#3B4FBF]/30 bg-[#EEF2FF] text-[#010440] text-[10px] font-semibold"
                      >
                        <Download className="w-3 h-3" />
                        CL Format PDF
                      </button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {/* Entries Ledger */}
      <div className="card-clean rounded-md bg-white overflow-hidden">
        <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-xs font-semibold text-[#010440]">
          Itemized Staff Fault Entries ({entries.length})
        </div>
        {busy && entries.length === 0 ? (
          <div className="p-6 text-center text-xs text-slate-500">Loading staff fault entries...</div>
        ) : entries.length === 0 ? (
          <div className="p-6 text-center text-xs text-slate-500">No staff fault entries recorded for {month}.</div>
        ) : (
          <div className="overflow-x-auto ocs-scroll">
            <table className="w-full min-w-[760px] text-xs text-left tabular-nums">
              <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[11px] text-[#010440]">
                <tr>
                  <th className="px-3 py-2">Date</th>
                  <th className="px-3 py-2">Staff &amp; Role</th>
                  <th className="px-3 py-2">Rule</th>
                  <th className="px-3 py-2">Reason</th>
                  <th className="px-3 py-2 text-right">Pts</th>
                  <th className="px-3 py-2">Status</th>
                  <th className="px-3 py-2 text-right">Action</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-200/70">
                {entries.map((e) => (
                  <tr key={e.id}>
                    <td className="px-3 py-2 font-mono">{e.entry_date}</td>
                    <td className="px-3 py-2">
                      <div className="font-semibold text-[#010440]">{e.recipient_name}</div>
                      <div className="text-[10px] text-slate-500">
                        {e.recipient_role_label}
                        {e.building_code ? ` · ${e.building_code}` : ""}
                      </div>
                    </td>
                    <td className="px-3 py-2 font-medium">{e.rule_name}</td>
                    <td className="px-3 py-2 text-slate-600 max-w-[260px]">{e.reason}</td>
                    <td className="px-3 py-2 text-right font-bold">+{e.total_points}</td>
                    <td className="px-3 py-2">
                      <span
                        className={`px-1.5 py-0.5 rounded-[3px] border text-[10px] font-bold ${
                          e.status === "ACTIVE"
                            ? "bg-rose-50 border-rose-200 text-rose-800"
                            : "bg-[#EEF3D3] border-[#99A637] text-[#010440]"
                        }`}
                      >
                        {e.status}
                      </span>
                    </td>
                    <td className="px-3 py-2 text-right">
                      {e.status === "ACTIVE" ? (
                        <button
                          type="button"
                          onClick={() => void handleWaive(e.id)}
                          className="inline-flex items-center gap-1 px-2 py-1 rounded-[4px] border border-slate-200 bg-white hover:border-[#99A637] text-[10px] font-semibold text-[#010440]"
                        >
                          <ShieldCheck className="w-3 h-3" />
                          Waive
                        </button>
                      ) : (
                        <span className="text-[10px] text-slate-400">{e.waived_reason || "—"}</span>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>
    </div>
  );
}
