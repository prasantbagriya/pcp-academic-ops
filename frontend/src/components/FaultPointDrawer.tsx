"use client";

import React, { useEffect, useState } from "react";
import { ShieldAlert } from "lucide-react";
import { FlatSelect } from "@/components/FlatSelect";
import { SideDrawer } from "@/components/SideDrawer";
import { ApiError, apiRequest } from "@/lib/api";

interface SelectableRule {
  id: number;
  code: string;
  name: string;
  category: string;
  default_points: number;
  is_automated: boolean;
  description?: string | null;
}

interface FaultPointDrawerProps {
  open: boolean;
  onClose: () => void;
  facultyId: number;
  facultyCode: string;
  facultyName: string;
  defaultDate: string;
  isAcademicHead: boolean;
  onSaved: (message: string) => void;
}

export function FaultPointDrawer(props: FaultPointDrawerProps) {
  const { open, onClose, facultyId, facultyCode, facultyName, defaultDate, isAcademicHead } = props;
  return (
    <SideDrawer
      open={open}
      onClose={onClose}
      title={`Submit Fault / Discipline Point — ${facultyCode}`}
      subtitle={
        isAcademicHead
          ? `${facultyName} · Directly approved as Academic Head (links immediately to teacher ledger & CL)`
          : `${facultyName} · Submitted for Academic Head approval (does not affect teacher ledger until approved)`
      }
    >
      {open ? <FaultPointDrawerBody key={`${facultyId}-${defaultDate}`} {...props} /> : null}
    </SideDrawer>
  );
}

function FaultPointDrawerBody({
  onClose,
  facultyId,
  facultyCode,
  defaultDate,
  isAcademicHead,
  onSaved,
}: FaultPointDrawerProps) {
  const [rules, setRules] = useState<SelectableRule[]>([]);
  const [mode, setMode] = useState<"RULE" | "CUSTOM">("RULE");
  const [ruleId, setRuleId] = useState<string>("");
  const [customRuleName, setCustomRuleName] = useState<string>("");
  const [pointsOverride, setPointsOverride] = useState<string>("");
  const [qty, setQty] = useState<string>("1");
  const [entryDate, setEntryDate] = useState<string>(defaultDate);
  const [reason, setReason] = useState<string>("");
  const [saving, setSaving] = useState<boolean>(false);
  const [err, setErr] = useState<string | null>(null);

  useEffect(() => {
    let active = true;
    void apiRequest<{ success: boolean; data: SelectableRule[] }>("/governance/penalty-rules/selectable")
      .then((res) => {
        if (!active) return;
        const list = res.data || [];
        setRules(list);
        if (list.length > 0) {
          const firstManual = list.find((r) => !r.is_automated) || list[0];
          setRuleId((prev) => prev || String(firstManual.id));
          setPointsOverride((prev) => prev || String(firstManual.default_points));
        }
      })
      .catch(() => {
        if (active) setRules([]);
      });
    return () => {
      active = false;
    };
  }, []);

  const selectedRule = rules.find((r) => String(r.id) === ruleId);
  const safeQty = Math.max(1, Math.min(100, Number(qty) || 1));
  const isPaperCorrectionTier = Boolean(selectedRule?.code?.startsWith("PAPER_CORRECTION"));
  const resolvedPaperTierRule = isPaperCorrectionTier
    ? rules.find(
        (r) =>
          r.code ===
          (safeQty >= 5
            ? "PAPER_CORRECTION_5_PLUS"
            : safeQty === 4
              ? "PAPER_CORRECTION_4"
              : safeQty === 3
                ? "PAPER_CORRECTION_3"
                : safeQty === 2
                  ? "PAPER_CORRECTION_2"
                  : "PAPER_CORRECTION")
      ) || selectedRule
    : null;
  const effectiveRule = resolvedPaperTierRule || selectedRule;
  const unitPts = isPaperCorrectionTier
    ? resolvedPaperTierRule?.default_points || selectedRule?.default_points || 2
    : pointsOverride.trim() !== ""
      ? Math.max(1, Math.min(50, Number(pointsOverride) || 1))
      : selectedRule?.default_points || 2;
  const totalPts = isPaperCorrectionTier ? unitPts : unitPts * safeQty;

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setErr(null);
    if (mode === "RULE" && !ruleId) {
      setErr("Please select a fault rule.");
      return;
    }
    if (mode === "CUSTOM" && !customRuleName.trim()) {
      setErr("Please enter a custom discipline fault name.");
      return;
    }
    setSaving(true);
    try {
      const res = await apiRequest<{ success: boolean; message?: string }>(
        "/governance/penalties/submit-from-dpr",
        {
          method: "POST",
          body: JSON.stringify({
            faculty_id: facultyId,
            penalty_rule_id: mode === "RULE" ? Number(effectiveRule?.id || ruleId) : null,
            custom_rule_name: mode === "CUSTOM" ? customRuleName.trim() : null,
            quantity: isPaperCorrectionTier ? 1 : safeQty,
            points_override: isPaperCorrectionTier
              ? unitPts
              : pointsOverride.trim() !== ""
                ? unitPts
                : undefined,
            entry_date: entryDate || defaultDate,
            reason: isPaperCorrectionTier
              ? `${safeQty} correction(s) in question paper${reason.trim() ? ` — ${reason.trim()}` : ""}`
              : reason.trim() || null,
          }),
        }
      );
      setReason("");
      setQty("1");
      setCustomRuleName("");
      onSaved(
        res.message ||
          (isAcademicHead
            ? `Recorded +${totalPts} approved fault point(s) for ${facultyCode}.`
            : `Submitted +${totalPts} fault point(s) for Academic Head approval.`)
      );
      onClose();
    } catch (error) {
      setErr(error instanceof ApiError ? error.message : "Failed to submit fault point.");
    } finally {
      setSaving(false);
    }
  };

  return (
    <div className="space-y-4">
        <form onSubmit={handleSubmit} className="card-clean rounded-md p-4 bg-white space-y-4">
          <div
            className={`px-3 py-2 rounded-[4px] border flex items-start gap-2 text-[11px] font-medium ${
              isAcademicHead
                ? "bg-[#F3F5E4] border-[#99A637]/60 text-[#3F4A0E]"
                : "bg-amber-50 border-amber-300 text-amber-950"
            }`}
          >
            <ShieldAlert className="w-4 h-4 shrink-0 mt-0.5" />
            <span>
              {isAcademicHead
                ? "As Academic Head / Super Admin, this entry is immediately approved and linked to the teacher's Fault Point Ledger."
                : "Sent to the Academic Head Approval Queue with your name attached. Counts toward CL and the teacher portal only after approval."}
            </span>
          </div>

          {err && (
            <div className="px-3 py-2 rounded-[4px] border border-rose-200 bg-rose-50 text-xs font-medium text-rose-800">
              {err}
            </div>
          )}

          <div>
            <label className="block text-xs font-semibold text-[#010440] mb-1">Entry Type</label>
            <div className="grid grid-cols-2 gap-2">
              <button
                type="button"
                onClick={() => setMode("RULE")}
                className={`px-3 py-2 rounded-[4px] border text-xs font-semibold btn-tactile ${
                  mode === "RULE"
                    ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                    : "bg-[#F6F8FA] text-[#010440] border-slate-200 hover:border-[#3B4FBF]/45"
                }`}
              >
                Select Catalog Rule
              </button>
              <button
                type="button"
                onClick={() => {
                  setMode("CUSTOM");
                  if (!pointsOverride) setPointsOverride("2");
                }}
                className={`px-3 py-2 rounded-[4px] border text-xs font-semibold btn-tactile ${
                  mode === "CUSTOM"
                    ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                    : "bg-[#F6F8FA] text-[#010440] border-slate-200 hover:border-[#3B4FBF]/45"
                }`}
              >
                Custom Discipline Fault
              </button>
            </div>
          </div>

          {mode === "RULE" ? (
            <div>
              <label className="block text-xs font-semibold text-[#010440] mb-1">
                Fault Rule <span className="text-rose-600">*</span>
              </label>
              <FlatSelect
                value={ruleId}
                options={rules.map((r) => ({
                  value: String(r.id),
                  code: `+${r.default_points}pt`,
                  label: r.name,
                  sublabel: `${r.category}${r.is_automated ? " · AUTO" : " · MANUAL"}`,
                }))}
                placeholder="Select fault rule..."
                searchPlaceholder="Search fault rule..."
                searchable
                required
                onChange={(val) => {
                  setRuleId(val);
                  const found = rules.find((r) => String(r.id) === val);
                  if (found) setPointsOverride(String(found.default_points));
                }}
              />
            </div>
          ) : (
            <div>
              <label className="block text-xs font-semibold text-[#010440] mb-1">
                Custom Fault / Discipline Reason <span className="text-rose-600">*</span>
              </label>
              <input
                type="text"
                required
                maxLength={120}
                value={customRuleName}
                onChange={(e) => setCustomRuleName(e.target.value)}
                placeholder="e.g. Mobile phone use in class / Late dress compliance"
                className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-[4px] bg-white"
              />
            </div>
          )}

          <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
            <div>
              <label className="block text-xs font-semibold text-[#010440] mb-1">
                Date <span className="text-rose-600">*</span>
              </label>
              <input
                type="date"
                required
                value={entryDate}
                onChange={(e) => setEntryDate(e.target.value)}
                className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-[4px] bg-white tabular-nums"
              />
            </div>
            <div>
              <label className="block text-xs font-semibold text-[#010440] mb-1">
                Quantity (Times)
              </label>
              <input
                type="number"
                min={1}
                max={100}
                value={qty}
                onChange={(e) => setQty(e.target.value)}
                className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-[4px] bg-white tabular-nums"
              />
              <p className="text-[10px] text-slate-500 mt-1">
                {isPaperCorrectionTier
                  ? "PDF Tier: 1→2, 2→3, 3→4, 4→5, 5+→10 pts total."
                  : "Count of errors or times (e.g., 3 times)."}
              </p>
            </div>
            <div>
              <label className="block text-xs font-semibold text-[#010440] mb-1">
                Points (This Entry)
              </label>
              <input
                type="number"
                min={1}
                max={50}
                value={pointsOverride}
                onChange={(e) => setPointsOverride(e.target.value)}
                className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-[4px] bg-white tabular-nums font-semibold text-[#010440]"
              />
              <p className="text-[10px] text-slate-500 mt-1">
                This entry only — master rule stays unchanged.
              </p>
            </div>
          </div>

          <div>
            <label className="block text-xs font-semibold text-[#010440] mb-1">
              Remarks / Evidence Note <span className="text-slate-400 font-normal">(optional)</span>
            </label>
            <textarea
              rows={2}
              maxLength={1000}
              value={reason}
              onChange={(e) => setReason(e.target.value)}
              placeholder="Explain exact incident, batch/room, or error count..."
              className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-[4px] bg-white"
            />
          </div>

          <div className="flex flex-wrap items-center justify-between gap-3 pt-4 border-t border-slate-200/60">
            <span className="text-xs text-slate-600 tabular-nums">
              Total: {safeQty} × {unitPts} pt ={" "}
              <strong className="font-mono text-rose-700">+{totalPts} pt</strong>
            </span>
            <div className="flex items-center gap-2">
              <button
                type="button"
                onClick={onClose}
                className="px-3.5 py-2 rounded-[4px] border border-slate-200 hover:border-[#3B4FBF]/45 text-xs font-semibold text-slate-700 hover:bg-[#F6F8FA] btn-tactile"
              >
                Cancel
              </button>
              <button
                type="submit"
                disabled={saving}
                className="px-4 py-2 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold disabled:opacity-60 btn-tactile"
              >
                {saving
                  ? "Submitting..."
                  : isAcademicHead
                    ? "Record & Approve"
                    : "Submit for AH Approval"}
              </button>
            </div>
          </div>
        </form>
      </div>
  );
}
