"use client";

import { useState } from "react";
import { Check, ChevronDown, Clock, Plus } from "lucide-react";
import {
  getLectureLeafPaths,
  scopedTopicKey,
  type SelectableLectureShape,
} from "@/lib/dspTopics";

export interface DspSelectableLectureItem extends SelectableLectureShape {
  week_no: number;
  planned_days?: number;
  planned_sessions: number;
  planned_minutes: number;
  actual_sessions_count?: number;
  actual_minutes_spent?: number;
  completion_pct: number;
  prev_completion_pct?: number;
  already_covered_paths?: string[];
  remaining_subtopic?: string | null;
}

const RUNNING_PCT_PRESETS = [25, 50, 75, 90] as const;

export function DspLectureTopicPicker({
  lectures,
  selectedLectureIds,
  targetLectureNo,
  coveredTopicKeys,
  sessionOutcome,
  progressPctDelta,
  actualMinutes,
  remainingSubtopic,
  delayReasonCode,
  delayReasons,
  disabled,
  onSelectPrimaryLecture,
  onToggleExtraLecture,
  onToggleTopicKeys,
  onMarkCompleted,
  onSetRunningPct,
  onChangeMeta,
}: {
  lectures: DspSelectableLectureItem[];
  selectedLectureIds: number[];
  targetLectureNo?: number | null;
  coveredTopicKeys: string[];
  sessionOutcome: "COMPLETED" | "PARTIAL" | "CONTINUED" | "NOT_TAKEN";
  progressPctDelta: string;
  actualMinutes: string;
  remainingSubtopic: string;
  delayReasonCode: string;
  delayReasons?: Record<string, string>;
  disabled: boolean;
  onSelectPrimaryLecture: (lecId: number | null) => void;
  onToggleExtraLecture: (lecId: number, checked: boolean) => void;
  onToggleTopicKeys: (keys: string[], checked: boolean) => void;
  onMarkCompleted: () => void;
  onSetRunningPct: (totalPct: number) => void;
  onChangeMeta: (
    field: "actual_minutes" | "remaining_subtopic" | "delay_reason_code" | "session_outcome",
    value: string
  ) => void;
}) {
  const [showMulti, setShowMulti] = useState(() => selectedLectureIds.length > 1);
  const [showExtra, setShowExtra] = useState(false);

  const primaryId = selectedLectureIds[0] ?? 0;
  const chosenLectures = lectures.filter((l) => selectedLectureIds.includes(l.id));
  const primaryLec = chosenLectures[0] || null;
  const coveredSet = new Set(coveredTopicKeys);

  // Total cumulative completion % shown clearly to teacher
  const basePrevPct = chosenLectures.reduce(
    (acc, l) => Math.max(acc, l.prev_completion_pct ?? 0),
    0
  );
  const todayDeltaNum = Math.max(0, Math.min(100, Number(progressPctDelta) || 0));
  const displayPct =
    sessionOutcome === "COMPLETED"
      ? 100
      : sessionOutcome === "NOT_TAKEN"
        ? basePrevPct
        : Math.min(95, basePrevPct + todayDeltaNum);

  const isRunning = sessionOutcome === "PARTIAL" || sessionOutcome === "CONTINUED";
  const isCompleted = sessionOutcome === "COMPLETED";

  const hasSubtopics = chosenLectures.some((l) => getLectureLeafPaths(l).length > 0);
  const totalMinsAllotted = chosenLectures.reduce((a, l) => a + (l.planned_minutes || 80), 0);
  const prevMinsSpent = chosenLectures.reduce((a, l) => a + (l.actual_minutes_spent || 0), 0);

  return (
    <div className="p-2 rounded-[4px] bg-[#F6F8FA] border border-[#3B4FBF]/25 space-y-2 text-[11px]">
      {/* Step 1: Clean single lecture selector */}
      <div className="flex flex-wrap items-center gap-1.5">
        <span className="text-[10px] font-bold text-[#010440] shrink-0">Lecture:</span>
        <select
          aria-label="Select planned lecture"
          disabled={disabled}
          value={primaryId ? String(primaryId) : ""}
          onChange={(ev) => {
            const v = ev.target.value;
            onSelectPrimaryLecture(v ? Number(v) : null);
          }}
          className="flex-1 min-w-[165px] px-2 py-1 text-[11px] font-semibold rounded-[4px] border border-slate-300 focus:border-[#3B4FBF] bg-white text-[#010440] disabled:bg-slate-100"
        >
          <option value="">— Free / Other Topic (No DSP) —</option>
          {lectures.map((lec) => {
            const prev = lec.prev_completion_pct ?? 0;
            const isTgt = targetLectureNo != null && lec.lecture_no === targetLectureNo;
            const tag =
              prev > 0 && prev < 100
                ? ` · ${prev}% Running`
                : isTgt
                  ? " · Target"
                  : "";
            return (
              <option key={lec.id} value={lec.id}>
                L{lec.lecture_no} · {lec.lecture_name || lec.topic_name}
                {tag}
              </option>
            );
          })}
        </select>

        {lectures.length > 1 && primaryLec && !disabled && (
          <button
            type="button"
            onClick={() => setShowMulti((s) => !s)}
            className="inline-flex items-center gap-0.5 px-1.5 py-1 rounded-[4px] border border-slate-200 bg-white hover:border-[#3B4FBF] text-[10px] font-semibold text-[#3B4FBF] whitespace-nowrap"
            title="Combine extra lecture in same slot"
          >
            <Plus className="w-2.5 h-2.5" />
            {selectedLectureIds.length > 1 ? `Multi (${selectedLectureIds.length})` : "Add Lec"}
          </button>
        )}
      </div>

      {/* Optional Multi-Lecture checkboxes (hidden unless requested) */}
      {(showMulti || selectedLectureIds.length > 1) && (
        <div className="flex flex-wrap gap-1 pt-0.5">
          {lectures.map((lec) => {
            const checked = selectedLectureIds.includes(lec.id);
            return (
              <button
                key={`extra-${lec.id}`}
                type="button"
                disabled={disabled}
                onClick={() => onToggleExtraLecture(lec.id, !checked)}
                className={`px-2 py-0.5 rounded-[4px] border text-[10px] font-semibold transition-colors ${
                  checked
                    ? "bg-[#3B4FBF] border-[#3B4FBF] text-white"
                    : "bg-white border-slate-200 text-slate-700 hover:border-[#3B4FBF]"
                }`}
              >
                L{lec.lecture_no}: {(lec.lecture_name || lec.topic_name).slice(0, 22)}
              </button>
            );
          })}
        </div>
      )}

      {/* Step 2: Topic / Subtopic pills + Clear Completed / Running % */}
      {primaryLec && (
        <div className="space-y-2 pt-1 border-t border-slate-200/80">
          {hasSubtopics && (
            <div className="space-y-1.5">
              {chosenLectures.map((lec) => {
                const leaves = getLectureLeafPaths(lec);
                if (leaves.length === 0) return null;
                const prevSet = new Set(lec.already_covered_paths || []);
                const pendingKeys = leaves
                  .filter((p) => !prevSet.has(p))
                  .map((p) => scopedTopicKey(lec.id, p));
                const tickedCount = pendingKeys.filter((k) => coveredSet.has(k)).length;
                const totalItems = leaves.length;
                const prevDoneCount = leaves.filter((p) => prevSet.has(p)).length;

                return (
                  <div key={`sub-${lec.id}`} className="space-y-1">
                    <div className="flex flex-wrap items-center justify-between gap-1 text-[10px]">
                      <span className="font-semibold text-[#010440]">
                        {chosenLectures.length > 1 ? `L${lec.lecture_no} Topics: ` : "Aaj Complete Hua Topic / Subtopic Tick Karein:"}
                        <span className="ml-1 font-mono text-[#3B4FBF]">
                          ({prevDoneCount + tickedCount}/{totalItems})
                        </span>
                      </span>
                      {!disabled && pendingKeys.length > 0 && (
                        <span className="inline-flex items-center gap-1.5">
                          <button
                            type="button"
                            onClick={() => onToggleTopicKeys(pendingKeys, true)}
                            className="font-bold text-[#3B4FBF] hover:underline"
                          >
                            All Done
                          </button>
                          <span className="text-slate-300">|</span>
                          <button
                            type="button"
                            onClick={() => onToggleTopicKeys(pendingKeys, false)}
                            className="font-semibold text-slate-500 hover:underline"
                          >
                            Clear
                          </button>
                        </span>
                      )}
                    </div>

                    <div className="flex flex-wrap gap-1">
                      {leaves.map((leafPath) => {
                        const isPrevDone = prevSet.has(leafPath);
                        const scopedKey = scopedTopicKey(lec.id, leafPath);
                        const isTicked = coveredSet.has(scopedKey);
                        const shortLabel = leafPath.split(" → ").pop() || leafPath;
                        const parentHint = leafPath.includes(" → ")
                          ? leafPath.split(" → ").slice(0, -1).join(" › ")
                          : "";

                        if (isPrevDone) {
                          return (
                            <span
                              key={scopedKey}
                              title={`Already covered earlier: ${leafPath}`}
                              className="inline-flex items-center gap-1 px-2 py-0.5 rounded-[4px] border border-[#99A637]/60 bg-[#99A637]/15 text-[#495113] text-[10px] font-medium"
                            >
                              <Check className="w-2.5 h-2.5 shrink-0" />
                              {shortLabel}
                            </span>
                          );
                        }

                        return (
                          <button
                            key={scopedKey}
                            type="button"
                            disabled={disabled}
                            title={parentHint ? `${parentHint} → ${shortLabel}` : shortLabel}
                            onClick={() => onToggleTopicKeys([scopedKey], !isTicked)}
                            className={`inline-flex items-center gap-1 px-2 py-1 rounded-[4px] border text-[10px] font-semibold transition-colors disabled:opacity-65 disabled:cursor-not-allowed ${
                              isTicked
                                ? "bg-[#010440] border-[#010440] text-white"
                                : "bg-white border-amber-300 text-amber-950 hover:border-[#3B4FBF]"
                            }`}
                          >
                            <span className="font-mono">{isTicked ? "✓" : "○"}</span>
                            <span>{shortLabel}</span>
                          </button>
                        );
                      })}
                    </div>
                  </div>
                );
              })}
            </div>
          )}

          {/* Clean Status & % Done Pills */}
          <div className="flex flex-wrap items-center justify-between gap-1.5 pt-0.5">
            <div className="flex flex-wrap items-center gap-1">
              <button
                type="button"
                disabled={disabled}
                onClick={onMarkCompleted}
                className={`px-2 py-1 rounded-[4px] border text-[10px] font-bold whitespace-nowrap transition-colors disabled:opacity-65 ${
                  isCompleted
                    ? "bg-[#99A637] border-[#99A637] text-[#010440]"
                    : "bg-white border-slate-300 text-slate-700 hover:border-[#99A637]"
                }`}
              >
                ✓ Completed (100%)
              </button>
              <button
                type="button"
                disabled={disabled}
                onClick={() => {
                  const target = isRunning ? displayPct : Math.max(25, basePrevPct > 0 ? Math.min(75, basePrevPct + 25) : 50);
                  onSetRunningPct(target);
                }}
                className={`px-2 py-1 rounded-[4px] border text-[10px] font-bold whitespace-nowrap transition-colors disabled:opacity-65 ${
                  isRunning
                    ? "bg-[#3B4FBF] border-[#3B4FBF] text-white"
                    : "bg-white border-slate-300 text-slate-700 hover:border-[#3B4FBF]"
                }`}
              >
                ● Running ({isRunning ? `${displayPct}%` : "..."})
              </button>
              <button
                type="button"
                disabled={disabled}
                onClick={() => onChangeMeta("session_outcome", "NOT_TAKEN")}
                className={`px-1.5 py-1 rounded-[4px] border text-[10px] font-semibold whitespace-nowrap transition-colors disabled:opacity-65 ${
                  sessionOutcome === "NOT_TAKEN"
                    ? "bg-rose-600 border-rose-600 text-white"
                    : "bg-white border-slate-200 text-slate-500 hover:border-rose-300"
                }`}
              >
                Not Taken
              </button>
            </div>

            {!disabled && (
              <button
                type="button"
                onClick={() => setShowExtra((s) => !s)}
                className="inline-flex items-center gap-0.5 text-[10px] font-semibold text-slate-500 hover:text-[#3B4FBF] whitespace-nowrap"
              >
                <Clock className="w-2.5 h-2.5" />
                {actualMinutes}m
                <ChevronDown className={`w-3 h-3 transition-transform ${showExtra ? "rotate-180" : ""}`} />
              </button>
            )}
          </div>

          {/* Running % Selector + Progress Bar */}
          {isRunning && (
            <div className="p-1.5 rounded-[4px] bg-white border border-[#3B4FBF]/30 space-y-1.5">
              <div className="flex flex-wrap items-center justify-between gap-1.5">
                <span className="text-[10px] font-bold text-[#3B4FBF]">
                  Lecture Kitna Complete Hua? ({displayPct}% Done)
                </span>
                <div className="flex items-center gap-1">
                  {RUNNING_PCT_PRESETS.filter((p) => p > basePrevPct).map((pct) => (
                    <button
                      key={pct}
                      type="button"
                      disabled={disabled}
                      onClick={() => onSetRunningPct(pct)}
                      className={`px-1.5 py-0.5 rounded-[4px] border font-mono text-[10px] font-bold ${
                        displayPct === pct
                          ? "bg-[#3B4FBF] border-[#3B4FBF] text-white"
                          : "bg-[#F6F8FA] border-slate-200 text-[#010440] hover:border-[#3B4FBF]"
                      }`}
                    >
                      {pct}%
                    </button>
                  ))}
                </div>
              </div>
              <div className="h-1.5 w-full rounded-full bg-slate-100 overflow-hidden">
                <div
                  className="h-full bg-[#3B4FBF] transition-all"
                  style={{ width: `${Math.max(4, Math.min(95, displayPct))}%` }}
                />
              </div>
              {remainingSubtopic && (
                <div className="text-[10px] text-amber-900">
                  <strong>Remaining:</strong> {remainingSubtopic}
                </div>
              )}
            </div>
          )}

          {/* Optional Collapsible Time / Delay / Remaining Note */}
          {showExtra && (
            <div className="grid grid-cols-1 sm:grid-cols-3 gap-1.5 pt-1 border-t border-slate-200/70">
              <label className="block">
                <span className="text-[9px] font-bold uppercase text-slate-500 block">
                  Time Taken (min · Plan {totalMinsAllotted}m{prevMinsSpent > 0 ? `, Prev ${prevMinsSpent}m` : ""})
                </span>
                <input
                  type="number"
                  min={0}
                  max={600}
                  step={5}
                  disabled={disabled}
                  value={actualMinutes}
                  onChange={(ev) => onChangeMeta("actual_minutes", ev.target.value)}
                  className="w-full px-2 py-1 text-[10px] font-mono border border-slate-200 rounded-[4px] bg-white"
                />
              </label>
              <label className="block">
                <span className="text-[9px] font-bold uppercase text-slate-500 block">
                  Remaining Topic (Next Class)
                </span>
                <input
                  type="text"
                  disabled={disabled}
                  value={remainingSubtopic}
                  onChange={(ev) => onChangeMeta("remaining_subtopic", ev.target.value)}
                  placeholder="Left topic if running..."
                  className="w-full px-2 py-1 text-[10px] border border-slate-200 rounded-[4px] bg-white"
                />
              </label>
              <label className="block">
                <span className="text-[9px] font-bold uppercase text-slate-500 block">
                  Delay Reason (Optional)
                </span>
                <select
                  disabled={disabled}
                  value={delayReasonCode}
                  onChange={(ev) => onChangeMeta("delay_reason_code", ev.target.value)}
                  className="w-full px-2 py-1 text-[10px] border border-slate-200 rounded-[4px] bg-white"
                >
                  <option value="">None</option>
                  {Object.entries(delayReasons || {}).map(([k, lbl]) => (
                    <option key={k} value={k}>
                      {lbl}
                    </option>
                  ))}
                </select>
              </label>
            </div>
          )}
        </div>
      )}
    </div>
  );
}
