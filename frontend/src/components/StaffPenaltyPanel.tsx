"use client";

import { useCallback, useEffect, useMemo, useState } from "react";
import { Download, Plus, Search, ShieldCheck, X } from "lucide-react";
import {
  PromptConfirmDialog,
  type PromptConfirmDialogConfig,
} from "@/components/PromptConfirmDialog";
import { apiRequest, downloadStaffClNoticePdf } from "@/lib/api";
import { getTodayIstYmd } from "@/lib/dateIst";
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
  const [loadError, setLoadError] = useState<string | null>(null);
  const [banner, setBanner] = useState<{ type: "ok" | "err"; text: string } | null>(null);
  const [search, setSearch] = useState("");
  const [promptDialog, setPromptDialog] = useState<PromptConfirmDialogConfig | null>(null);

  const [recipientId, setRecipientId] = useState("");
  const [ruleId, setRuleId] = useState("");
  const [customRuleName, setCustomRuleName] = useState("");
  const [pointsOverride, setPointsOverride] = useState("");
  const [entryDate, setEntryDate] = useState(() => getTodayIstYmd());
  const [quantity, setQuantity] = useState("1");
  const [reason, setReason] = useState("");
  const [submitting, setSubmitting] = useState(false);

  const loadAll = useCallback(async () => {
    setBusy(true);
    setLoadError(null);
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
      const msg = err instanceof Error ? err.message : "Failed to load staff fault ledger.";
      setLoadError(msg);
      setBanner({ type: "err", text: msg });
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

  const filteredEntries = useMemo(() => {
    const q = search.trim().toLowerCase();
    if (!q) return entries;
    return entries.filter((e) =>
      `${e.recipient_name || ""} ${e.recipient_role_label || ""} ${e.rule_name || ""} ${e.reason || ""} ${e.building_code || ""}`
        .toLowerCase()
        .includes(q)
    );
  }, [entries, search]);

  async function handleAddEntry(e: React.FormEvent) {
    e.preventDefault();
    const isCustom = ruleId === "CUSTOM";
    if (!recipientId || !ruleId || reason.trim().length < 5) {
      setBanner({ type: "err", text: "Select staff member, fault rule (or custom), and enter reason (min 5 chars)." });
      return;
    }
    if (isCustom && customRuleName.trim().length < 3) {
      setBanner({ type: "err", text: "Enter a custom fault name (min 3 chars)." });
      return;
    }
    setSubmitting(true);
    setBanner(null);
    try {
      const payload: Record<string, unknown> = {
        recipient_user_id: Number(recipientId),
        entry_date: entryDate,
        quantity: Math.max(1, Number(quantity) || 1),
        reason: reason.trim(),
      };
      if (isCustom) {
        payload.custom_rule_name = customRuleName.trim();
        payload.points_override = Math.max(1, Math.min(50, Number(pointsOverride) || 1));
      } else {
        payload.staff_penalty_rule_id = Number(ruleId);
        if (pointsOverride.trim() !== "") {
          payload.points_override = Math.max(1, Math.min(50, Number(pointsOverride) || 1));
        }
      }
      await apiRequest("/governance/staff-penalties", {
        method: "POST",
        body: JSON.stringify(payload),
      });
      setReason("");
      setCustomRuleName("");
      setPointsOverride("");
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

  function handleWaive(entry: StaffPenaltyEntryItem) {
    setPromptDialog({
      mode: "prompt",
      title: `Waive Staff Fault (+${entry.total_points} pt)`,
      message: `Enter reason to waive "${entry.rule_name}" for ${entry.recipient_name || "staff member"} (${entry.entry_date}).`,
      inputLabel: "Waive Reason (Required)",
      inputPlaceholder: "e.g. Approved exception / entry recorded in error...",
      required: true,
      minLength: 5,
      confirmLabel: "Confirm Waive",
      tone: "warning",
      onConfirm: async (waiveReason) => {
        setBanner(null);
        try {
          await apiRequest(`/governance/staff-penalties/${entry.id}/waive`, {
            method: "POST",
            body: JSON.stringify({ reason: waiveReason.trim() }),
          });
          setBanner({ type: "ok", text: "Staff fault entry waived." });
          await loadAll();
        } catch (err) {
          setBanner({ type: "err", text: err instanceof Error ? err.message : "Unable to waive entry." });
        }
      },
    });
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
          : "Staff CL Deduction: OFF (Tracking Format Ready) — Floor Incharge, Building Incharge & OCS Scheduler points record cleanly with 0 CL deducted. Super Admin can enable & tune points anytime in Settings & Policies."}
      </div>

      {banner && (
        <div
          role={banner.type === "err" ? "alert" : "status"}
          className={`px-3.5 py-2 rounded-lg border text-xs font-semibold flex items-center justify-between gap-2 ${
            banner.type === "ok"
              ? "bg-[#99A637]/15 border-[#99A637]/50 text-[#010440]"
              : "bg-rose-50 border-rose-200 text-rose-800"
          }`}
        >
          <span>{banner.text}</span>
          <div className="flex items-center gap-2 shrink-0">
            {loadError && (
              <button
                type="button"
                onClick={() => void loadAll()}
                className="px-2.5 py-1 rounded-lg bg-white border border-rose-300 text-rose-800 text-[11px] font-semibold"
              >
                Retry
              </button>
            )}
            <button type="button" onClick={() => setBanner(null)} aria-label="Dismiss message" className="p-1">
              <X className="w-3.5 h-3.5" />
            </button>
          </div>
        </div>
      )}

      {/* KPI & Monthly Run */}
      <div className="card-clean rounded-xl bg-white overflow-hidden">
        <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 flex flex-wrap items-center justify-between gap-2 text-xs font-semibold text-[#010440]">
          <span>Staff Monthly Fault &amp; CL Statement Run ({month})</span>
          <span className="font-mono text-[11px] text-[#3B4FBF] tabular-nums">
            Active: {totalActivePts} pts · CL: {totalCl}
          </span>
        </div>
        <div className="p-4 flex flex-wrap items-end gap-3 text-xs">
          <label className="space-y-1">
            <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Billing Month</span>
            <input
              type="month"
              value={month}
              max={getTodayIstYmd().slice(0, 7)}
              onChange={(e) => setMonth(e.target.value)}
              className="px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white font-mono min-h-[38px] sm:min-h-0"
            />
          </label>
          <button
            type="button"
            onClick={() => void handleGenerateMonthly()}
            className="px-3.5 py-2 rounded-lg bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile min-h-[38px] sm:min-h-0"
          >
            Generate Staff Statements
          </button>
        </div>
      </div>

      {/* Quick Record Staff Fault Form */}
      <form onSubmit={handleAddEntry} className="card-clean rounded-xl bg-white p-4 space-y-3 text-xs">
        <div className="font-semibold text-[#010440] flex items-center gap-1.5">
          <Plus className="w-3.5 h-3.5 text-[#3B4FBF]" />
          <span>Record Staff Fault Point Entry (Floor / Building / OCS)</span>
        </div>
        {recipients.length === 0 && !busy ? (
          <div className="px-3 py-2 rounded-lg border border-amber-200 bg-amber-50 text-amber-900">
            No active Floor Incharge, Building Incharge, or OCS Scheduler accounts found in your scope.
          </div>
        ) : (
          <>
            <div className="grid grid-cols-1 md:grid-cols-4 gap-2.5">
              <select
                value={recipientId}
                onChange={(e) => {
                  setRecipientId(e.target.value);
                  setRuleId("");
                }}
                className="px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white min-h-[38px] sm:min-h-0"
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
                onChange={(e) => {
                  const val = e.target.value;
                  setRuleId(val);
                  if (val !== "CUSTOM") setCustomRuleName("");
                  const matched = rules.find((r) => String(r.id) === val);
                  setPointsOverride(matched ? String(matched.default_points) : val === "CUSTOM" ? "2" : "");
                }}
                className="px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white min-h-[38px] sm:min-h-0"
                required
              >
                <option value="">-- Select Staff Fault Rule --</option>
                {filteredRules.map((rule) => (
                  <option key={rule.id} value={rule.id}>
                    [{rule.code}] {rule.name} (+{rule.default_points} pt)
                  </option>
                ))}
                <option value="CUSTOM">+ Custom Fault Name...</option>
              </select>
              <input
                type="date"
                value={entryDate}
                onChange={(e) => setEntryDate(e.target.value)}
                className="px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white font-mono min-h-[38px] sm:min-h-0"
                required
              />
              <div className="grid grid-cols-2 gap-2">
                <input
                  type="number"
                  min={1}
                  max={100}
                  value={quantity}
                  onChange={(e) => setQuantity(e.target.value)}
                  placeholder="Qty"
                  aria-label="Quantity"
                  className="px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white font-mono min-h-[38px] sm:min-h-0"
                />
                <input
                  type="number"
                  min={1}
                  max={50}
                  value={pointsOverride}
                  onChange={(e) => setPointsOverride(e.target.value)}
                  placeholder="Pts"
                  aria-label="Points per unit"
                  className="px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white font-mono min-h-[38px] sm:min-h-0"
                />
              </div>
            </div>
            {ruleId === "CUSTOM" && (
              <input
                type="text"
                minLength={3}
                maxLength={140}
                value={customRuleName}
                onChange={(e) => setCustomRuleName(e.target.value)}
                placeholder="Custom staff fault title (e.g. Late morning briefing handover)..."
                className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white min-h-[38px] sm:min-h-0"
                required
              />
            )}
            <div className="flex flex-col sm:flex-row gap-2">
              <input
                type="text"
                minLength={5}
                maxLength={500}
                value={reason}
                onChange={(e) => setReason(e.target.value)}
                placeholder="Exact reason / reference (min 5 chars)..."
                className="flex-1 px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white min-h-[38px] sm:min-h-0"
                required
              />
              <button
                type="submit"
                disabled={submitting}
                className="px-4 py-2 sm:py-1.5 rounded-lg bg-[#010440] text-white text-xs font-semibold btn-tactile disabled:opacity-60 min-h-[38px] sm:min-h-0"
              >
                {submitting ? "Saving..." : "Save Staff Fault"}
              </button>
            </div>
          </>
        )}
      </form>

      {/* Monthly Statements Table */}
      {ledgers.length > 0 && (
        <div className="card-clean rounded-xl bg-white overflow-hidden">
          <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-xs font-semibold text-[#010440]">
            Staff Monthly Statements &amp; CL Format PDFs ({month})
          </div>
          <div className="overflow-x-auto ocs-scroll">
            <table className="w-full min-w-[700px] text-xs text-left tabular-nums">
              <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[11px] text-[#010440]">
                <tr>
                  <th scope="col" className="px-3 py-2">Staff</th>
                  <th scope="col" className="px-3 py-2">Role</th>
                  <th scope="col" className="px-3 py-2 text-right">Open</th>
                  <th scope="col" className="px-3 py-2 text-right">Month</th>
                  <th scope="col" className="px-3 py-2 text-right">Gross</th>
                  <th scope="col" className="px-3 py-2 text-right">CL Deducted</th>
                  <th scope="col" className="px-3 py-2 text-right">Next Carry</th>
                  <th scope="col" className="px-3 py-2 text-right">PDF</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-200/70">
                {ledgers.map((l) => (
                  <tr key={l.id}>
                    <td className="px-3 py-2 font-semibold text-[#010440]">{l.recipient_name}</td>
                    <td className="px-3 py-2 text-slate-700">{l.recipient_role_label}</td>
                    <td className="px-3 py-2 text-right">{l.opening_carry_forward_points}</td>
                    <td className="px-3 py-2 text-right font-semibold">+{l.month_fault_points}</td>
                    <td className="px-3 py-2 text-right font-bold">{l.gross_points}</td>
                    <td className="px-3 py-2 text-right font-bold text-rose-700">{l.cl_deducted} CL</td>
                    <td className="px-3 py-2 text-right">{l.closing_carry_forward_points}</td>
                    <td className="px-3 py-2 text-right">
                      <button
                        type="button"
                        onClick={() => void downloadStaffClNoticePdf(l.recipient_user_id, month, l.recipient_role)}
                        className="inline-flex items-center gap-1 px-2.5 py-1.5 sm:py-1 rounded-lg border border-[#3B4FBF]/30 bg-[#EEF2FF] text-[#010440] text-[10px] font-semibold min-h-[34px] sm:min-h-0"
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
      <div className="card-clean rounded-xl bg-white overflow-hidden">
        <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 flex flex-wrap items-center justify-between gap-2 text-xs font-semibold text-[#010440]">
          <span>Itemized Staff Fault Entries ({filteredEntries.length})</span>
          {entries.length > 0 && (
            <div className="relative w-full sm:w-56">
              <Search className="w-3.5 h-3.5 text-slate-500 absolute left-2.5 top-1/2 -translate-y-1/2 pointer-events-none" />
              <input
                type="search"
                value={search}
                onChange={(e) => setSearch(e.target.value)}
                placeholder="Search staff, rule or reason..."
                aria-label="Filter staff fault entries"
                className="w-full pl-8 pr-2.5 py-1 text-xs border border-slate-200 rounded-lg bg-white font-normal"
              />
            </div>
          )}
        </div>
        {busy && entries.length === 0 ? (
          <div className="p-6 text-center text-xs text-slate-600">Loading staff fault entries...</div>
        ) : loadError && entries.length === 0 ? (
          <div className="p-6 text-center space-y-2 text-xs text-rose-800">
            <div>{loadError}</div>
            <button
              type="button"
              onClick={() => void loadAll()}
              className="px-3 py-1.5 rounded-lg border border-rose-300 bg-white font-semibold"
            >
              Retry Load
            </button>
          </div>
        ) : filteredEntries.length === 0 ? (
          <div className="p-6 text-center text-xs text-slate-600">
            {search.trim()
              ? "No staff fault entries match your search."
              : `No staff fault entries recorded for ${month}. Use the form above to record an operational fault when needed.`}
          </div>
        ) : (
          <div className="overflow-x-auto ocs-scroll">
            <table className="w-full min-w-[760px] text-xs text-left tabular-nums">
              <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[11px] text-[#010440]">
                <tr>
                  <th scope="col" className="px-3 py-2">Date</th>
                  <th scope="col" className="px-3 py-2">Staff &amp; Role</th>
                  <th scope="col" className="px-3 py-2">Rule</th>
                  <th scope="col" className="px-3 py-2">Reason</th>
                  <th scope="col" className="px-3 py-2 text-right">Pts</th>
                  <th scope="col" className="px-3 py-2">Status</th>
                  <th scope="col" className="px-3 py-2 text-right">Action</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-200/70">
                {filteredEntries.map((e) => (
                  <tr key={e.id}>
                    <td className="px-3 py-2 font-mono">{e.entry_date}</td>
                    <td className="px-3 py-2">
                      <div className="font-semibold text-[#010440]">{e.recipient_name}</div>
                      <div className="text-[10px] text-slate-600">
                        {e.recipient_role_label}
                        {e.building_code ? ` · ${e.building_code}` : ""}
                      </div>
                    </td>
                    <td className="px-3 py-2 font-medium">{e.rule_name}</td>
                    <td className="px-3 py-2 text-slate-700 max-w-[260px]">{e.reason}</td>
                    <td className="px-3 py-2 text-right font-bold">+{e.total_points}</td>
                    <td className="px-3 py-2">
                      <span
                        className={`px-1.5 py-0.5 rounded-md border text-[10px] font-bold ${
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
                          onClick={() => handleWaive(e)}
                          className="inline-flex items-center gap-1 px-2.5 py-1.5 sm:py-1 rounded-lg border border-slate-200 bg-white hover:border-[#99A637] text-[10px] font-semibold text-[#010440] min-h-[34px] sm:min-h-0"
                        >
                          <ShieldCheck className="w-3 h-3" />
                          Waive
                        </button>
                      ) : (
                        <span className="text-[10px] text-slate-500">{e.waived_reason || "—"}</span>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>

      <PromptConfirmDialog config={promptDialog} onClose={() => setPromptDialog(null)} />
    </div>
  );
}
