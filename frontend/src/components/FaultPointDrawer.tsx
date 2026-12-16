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
}

export function FaultPointDrawer({
  open,
  onClose,
  facultyId,
  facultyCode,
  facultyName,
  defaultDate,
  isAcademicHead,
  onSaved,
}: {
  open: boolean;
  onClose: () => void;
  facultyId: number;
  facultyCode: string;
  facultyName: string;
  defaultDate: string;
  isAcademicHead: boolean;
  onSaved: (message: string) => void;
}) {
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
    if (!open) return;
    let active = true;
    void apiRequest<{ success: boolean; data: SelectableRule[] }>("/governance/penalty-rules/selectable")
      .then((res) => {
        if (!active) return;
        const list = res.data || [];
        setRules(list);
        if (list.length > 0 && !ruleId) {
          const firstManual = list.find((r) => !r.is_automated) || list[0];
          setRuleId(String(firstManual.id));
          setPointsOverride(String(firstManual.default_points));
        }
      })
      .catch(() => {
        if (active) setRules([]);
      });
    return () => {
      active = false;
    };
  }, [open, ruleId]);

  const selectedRule = rules.find((r) => String(r.id) === ruleId);
  const unitPts =
    pointsOverride.trim() !== ""
      ? Math.max(1, Math.min(50, Number(pointsOverride) || 1))
      : selectedRule?.default_points || 2;
  const totalPts = unitPts * Math.max(1, Number(qty) || 1);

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
            penalty_rule_id: mode === "RULE" ? Number(ruleId) : null,
            custom_rule_name: mode === "CUSTOM" ? customRuleName.trim() : null,
            quantity: Math.max(1, Number(qty) || 1),
            points_override: pointsOverride.trim() !== "" ? Number(pointsOverride) : undefined,
            entry_date: entryDate || defaultDate,
            reason: reason.trim() || null,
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
      <form onSubmit={handleSubmit} className="space-y-4 text-xs">
        <div
          className={`px-3 py-2 rounded-[4px] border flex items-start gap-2 text-[11px] ${
            isAcademicHead
              ? "bg-[#F3F5E4] border-[#99A637]/60 text-[#3F4A0E]"
              : "bg-amber-50 border-amber-300 text-amber-950"
          }`}
        >
          <ShieldAlert className="w-4 h-4 shrink-0 mt-0.5" />
          <span>
            {isAcademicHead
              ? "As Academic Head / Super Admin, this fault point will be immediately approved and linked to the teacher's Fault Point Ledger."
              : "Your submission will be sent to the Academic Head Approval Queue with your name attached. It only counts toward CL and the teacher's portal after approval."}
          </span>
        </div>

        {err && (
          <div className="px-3 py-2 rounded-[4px] border border-rose-200 bg-rose-50 text-rose-800 font-semibold">
            {err}
          </div>
        )}

        <div className="grid grid-cols-2 gap-2">
          <button
            type="button"
            onClick={() => setMode("RULE")}
            className={`px-3 py-2 rounded-[4px] border text-xs font-semibold ${
              mode === "RULE"
                ? "bg-[#010440] text-white border-[#010440]"
                : "bg-white text-[#010440] border-slate-200"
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
            className={`px-3 py-2 rounded-[4px] border text-xs font-semibold ${
              mode === "CUSTOM"
                ? "bg-[#010440] text-white border-[#010440]"
                : "bg-white text-[#010440] border-slate-200"
            }`}
          >
            Custom Discipline Fault
          </button>
        </div>

        <div className="card-clean rounded-[4px] bg-white p-4 space-y-3">
          {mode === "RULE" ? (
            <div className="space-y-1">
              <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                Fault Rule *
              </span>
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
            <label className="space-y-1 block">
              <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                Custom Fault / Discipline Reason *
              </span>
              <input
                type="text"
                required
                maxLength={120}
                value={customRuleName}
                onChange={(e) => setCustomRuleName(e.target.value)}
                placeholder="e.g. Mobile phone use in class / Late dress compliance"
                className="w-full px-2.5 py-2 border border-slate-200 rounded-[4px] bg-white"
              />
            </label>
          )}

          <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
            <label className="space-y-1 block">
              <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Date *</span>
              <input
                type="date"
                required
                value={entryDate}
                onChange={(e) => setEntryDate(e.target.value)}
                className="w-full px-2.5 py-2 border border-slate-200 rounded-[4px] bg-white font-mono"
              />
            </label>
            <label className="space-y-1 block">
              <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Quantity</span>
              <input
                type="number"
                min={1}
                max={100}
                value={qty}
                onChange={(e) => setQty(e.target.value)}
                className="w-full px-2.5 py-2 border border-slate-200 rounded-[4px] bg-white font-mono"
              />
            </label>
            <label className="space-y-1 block">
              <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                Points / Unit
              </span>
              <input
                type="number"
                min={1}
                max={50}
                value={pointsOverride}
                onChange={(e) => setPointsOverride(e.target.value)}
                className="w-full px-2.5 py-2 border border-[#3B4FBF]/50 rounded-[4px] bg-white font-mono font-bold text-[#010440]"
              />
            </label>
          </div>

          <label className="space-y-1 block">
            <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
              Remarks / Evidence Note
            </span>
            <textarea
              rows={2}
              maxLength={1000}
              value={reason}
              onChange={(e) => setReason(e.target.value)}
              placeholder="Explain exact incident, batch/room, or error count..."
              className="w-full px-2.5 py-2 border border-slate-200 rounded-[4px] bg-white"
            />
          </label>
        </div>

        <div className="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-slate-200">
          <span className="text-xs text-slate-600 tabular-nums">
            Total Points: <strong className="font-mono text-rose-700">+{totalPts} pt</strong>
          </span>
          <div className="flex items-center gap-2">
            <button
              type="button"
              onClick={onClose}
              className="px-3 py-1.5 rounded-[4px] border border-slate-200 bg-white text-[#010440] font-semibold"
            >
              Cancel
            </button>
            <button
              type="submit"
              disabled={saving}
              className="px-4 py-1.5 rounded-[4px] bg-[#3B4FBF] hover:bg-[#010440] text-white font-semibold disabled:opacity-60"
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
    </SideDrawer>
  );
}
