"use client";

import { useState } from "react";
import { Check, ChevronDown, Clock, Plus } from "lucide-react";
import {
  computeLectureHierarchyRollup,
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
  prev_topic_progress?: Record<string, number>;
  topic_progress?: Record<string, number>;
  remaining_subtopic?: string | null;
}

const PCT_PRESETS = [25, 50, 75, 100] as const;
const PCT_DROPDOWN_VALUES = [0, 10, 20, 25, 30, 40, 50, 60, 70, 75, 80, 90, 95, 100] as const;
const NODE_PCT_OPTIONS = [0, 20, 25, 40, 50, 60, 75, 80, 100] as const;

export function DspLectureTopicPicker({
  lectures,
  selectedLectureIds,
  targetLectureNo,
  coveredTopicKeys,
  topicProgressMap = {},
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
  onChangeNodeProgress,
  onSelectPercent,
  onChangeMeta,
}: {
  lectures: DspSelectableLectureItem[];
  selectedLectureIds: number[];
  targetLectureNo?: number | null;
  coveredTopicKeys: string[];
  topicProgressMap?: Record<string, number>;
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
  onChangeNodeProgress?: (lecId: number, nodePath: string, targetTotalPct: number) => void;
  onSelectPercent: (totalPct: number) => void;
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

  const rollupsByLec = chosenLectures.map((lec) => ({
    lec,
    rollup: computeLectureHierarchyRollup(lec, coveredTopicKeys, topicProgressMap),
  }));

  const hasAnyNodeInput =
    coveredTopicKeys.some((k) => selectedLectureIds.some((id) => k.startsWith(`L${id}::`))) ||
    Object.keys(topicProgressMap).some((k) => selectedLectureIds.some((id) => k.startsWith(`L${id}::`)));

  const basePrevPct =
    rollupsByLec.length > 0 && rollupsByLec.some((r) => r.rollup.prevOverallPct > 0)
      ? Math.round(
          rollupsByLec.reduce((acc, r) => acc + r.rollup.prevOverallPct, 0) / rollupsByLec.length
        )
      : chosenLectures.reduce((acc, l) => Math.max(acc, l.prev_completion_pct ?? 0), 0);

  const rolledOverallPct =
    rollupsByLec.length > 0
      ? Math.round(
          rollupsByLec.reduce((acc, r) => acc + r.rollup.overallPct, 0) / rollupsByLec.length
        )
      : 0;

  const todayDeltaNum = Math.max(0, Math.min(100, Number(progressPctDelta) || 0));
  const scalarDisplayPct =
    sessionOutcome === "COMPLETED"
      ? 100
      : sessionOutcome === "NOT_TAKEN"
        ? 0
        : Math.min(95, basePrevPct + todayDeltaNum);

  const displayPct = hasAnyNodeInput ? rolledOverallPct : scalarDisplayPct;
  const isCompleted = displayPct >= 100 || (sessionOutcome === "COMPLETED" && !hasAnyNodeInput);
  const totalMinsAllotted = chosenLectures.reduce((a, l) => a + (l.planned_minutes || 80), 0);
  const prevMinsSpent = chosenLectures.reduce((a, l) => a + (l.actual_minutes_spent || 0), 0);

  function triggerNodeChange(lecId: number, nodePath: string, targetTotalPct: number) {
    if (onChangeNodeProgress) {
      onChangeNodeProgress(lecId, nodePath, targetTotalPct);
      return;
    }
    onToggleTopicKeys([scopedTopicKey(lecId, nodePath)], targetTotalPct >= 100);
  }

  return (
    <div className="p-2.5 rounded-[4px] bg-[#F6F8FA] border border-[#3B4FBF]/25 space-y-2.5 text-[11px]">
      {/* Step 1: Select Lecture */}
      <div className="flex flex-wrap items-center gap-1.5">
        <span className="text-[10px] font-bold text-[#010440] shrink-0">1. Lecture:</span>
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

      {/* Optional Multi-Lecture pills */}
      {(showMulti || selectedLectureIds.length > 1) && (
        <div className="flex flex-wrap gap-1">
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

      {/* Step 2: Nested Topic -> Sub-topic Tree with Per-Node % */}
      {primaryLec && (
        <div className="space-y-2.5 pt-1.5 border-t border-slate-200/80">
          <div className="space-y-2">
            {rollupsByLec.map(({ lec, rollup }) => {
              const unfinishedLeafPaths = rollup.nodes
                .filter((n) => n.isLeaf && n.prevPct < 100)
                .map((n) => n.path);
              const unfinishedLeafKeys = unfinishedLeafPaths.map((p) => scopedTopicKey(lec.id, p));

              return (
                <div key={`sub-${lec.id}`} className="space-y-1">
                  <div className="flex flex-wrap items-center justify-between gap-1 text-[10px]">
                    <span className="font-bold text-[#010440]">
                      2. {chosenLectures.length > 1 ? `L${lec.lecture_no} Topics` : "Topic / Sub-Topic Progress:"}
                      <span className="ml-1 font-mono text-[#3B4FBF]">
                        ({rollup.completedLeaves}/{rollup.totalLeaves} done · {rollup.overallPct}%)
                      </span>
                    </span>
                    {!disabled && unfinishedLeafPaths.length > 0 && (
                      <span className="inline-flex items-center gap-1.5">
                        <button
                          type="button"
                          onClick={() => {
                            if (onChangeNodeProgress) {
                              for (const nd of rollup.nodes) {
                                if (nd.depth === 0) onChangeNodeProgress(lec.id, nd.path, 100);
                              }
                            } else {
                              onToggleTopicKeys(unfinishedLeafKeys, true);
                            }
                          }}
                          className="font-bold text-[#3B4FBF] hover:underline"
                        >
                          All 100%
                        </button>
                        <span className="text-slate-300">|</span>
                        <button
                          type="button"
                          onClick={() => {
                            if (onChangeNodeProgress) {
                              for (const nd of rollup.nodes) {
                                if (nd.depth === 0) onChangeNodeProgress(lec.id, nd.path, 0);
                              }
                            } else {
                              onToggleTopicKeys(unfinishedLeafKeys, false);
                            }
                          }}
                          className="font-semibold text-slate-500 hover:underline"
                        >
                          Reset
                        </button>
                      </span>
                    )}
                  </div>

                  <div className="space-y-1 max-h-56 overflow-y-auto ocs-scroll pr-0.5">
                    {rollup.nodes.map((stat) => {
                      const scopedKey = scopedTopicKey(lec.id, stat.path);
                      const isLockedPrev = stat.prevPct >= 100;
                      const isNodeDone = stat.totalPct >= 100;
                      const indentPx = 8 + Math.min(4, stat.depth) * 14;

                      if (!stat.isLeaf) {
                        // Parent Topic / Sub-topic grouping row with auto rolled-up %
                        return (
                          <div
                            key={scopedKey}
                            style={{ paddingLeft: `${indentPx}px` }}
                            className={`flex items-center justify-between gap-2 pr-2 py-1 rounded-[4px] border text-[10px] ${
                              isNodeDone
                                ? "bg-[#99A637]/15 border-[#99A637]/60 text-[#495113]"
                                : stat.totalPct > 0
                                  ? "bg-[#EEF2FF]/70 border-[#3B4FBF]/30 text-[#010440]"
                                  : "bg-slate-100/90 border-slate-200 text-[#010440]"
                            }`}
                          >
                            <label
                              className={`flex items-center gap-1.5 min-w-0 flex-1 ${
                                disabled || isLockedPrev ? "cursor-default" : "cursor-pointer"
                              }`}
                            >
                              <input
                                type="checkbox"
                                disabled={disabled || isLockedPrev}
                                checked={isNodeDone}
                                onChange={(ev) =>
                                  triggerNodeChange(lec.id, stat.path, ev.target.checked ? 100 : 0)
                                }
                                className="shrink-0 accent-[#010440] w-3.5 h-3.5"
                              />
                              <span className="font-bold truncate">{stat.label}</span>
                            </label>
                            <div className="flex items-center gap-1.5 shrink-0">
                              {stat.prevPct > 0 && stat.totalPct < 100 && (
                                <span className="text-[9px] font-semibold px-1 py-0.5 rounded bg-amber-50 border border-amber-200 text-amber-800">
                                  Prev {stat.prevPct}%
                                </span>
                              )}
                              <span
                                className={`font-mono font-bold text-[10px] px-1.5 py-0.5 rounded ${
                                  isNodeDone
                                    ? "bg-[#99A637] text-[#010440]"
                                    : stat.totalPct > 0
                                      ? "bg-[#3B4FBF] text-white"
                                      : "bg-white border border-slate-200 text-slate-600"
                                }`}
                              >
                                {stat.totalPct}%{isLockedPrev ? " ✓" : ""}
                              </span>
                            </div>
                          </div>
                        );
                      }

                      if (isLockedPrev) {
                        return (
                          <div
                            key={scopedKey}
                            style={{ paddingLeft: `${indentPx}px` }}
                            className="flex items-center justify-between gap-2 pr-2 py-1 rounded-[4px] border border-[#99A637]/60 bg-[#99A637]/15 text-[#495113] text-[10px]"
                          >
                            <span className="inline-flex items-center gap-1.5 font-medium min-w-0">
                              <Check className="w-3 h-3 shrink-0" />
                              <span className="truncate">{stat.label}</span>
                            </span>
                            <span className="text-[9px] font-bold uppercase shrink-0">
                              Earlier 100%
                            </span>
                          </div>
                        );
                      }

                      const selectableOptions = Array.from(
                        new Set([
                          ...(stat.prevPct > 0 ? [stat.prevPct] : [0]),
                          ...NODE_PCT_OPTIONS.filter((v) => v >= stat.prevPct),
                          stat.totalPct,
                        ])
                      ).sort((a, b) => a - b);

                      return (
                        <div
                          key={scopedKey}
                          style={{ paddingLeft: `${indentPx}px` }}
                          className={`flex items-center justify-between gap-2 pr-1.5 py-1 rounded-[4px] border text-[11px] transition-colors ${
                            isNodeDone
                              ? "bg-[#99A637]/15 border-[#99A637] text-[#010440] font-semibold"
                              : stat.todayDelta > 0
                                ? "bg-[#EEF2FF]/60 border-[#3B4FBF]/40 text-[#010440]"
                                : "bg-white border-slate-200 text-slate-700 hover:border-[#3B4FBF]"
                          }`}
                        >
                          <label
                            className={`flex items-center gap-2 min-w-0 flex-1 ${
                              disabled ? "cursor-not-allowed opacity-70" : "cursor-pointer"
                            }`}
                          >
                            <input
                              type="checkbox"
                              disabled={disabled}
                              checked={isNodeDone}
                              onChange={(ev) =>
                                triggerNodeChange(lec.id, stat.path, ev.target.checked ? 100 : 0)
                              }
                              className="shrink-0 accent-[#010440] w-3.5 h-3.5"
                            />
                            <span className="truncate">{stat.label}</span>
                          </label>
                          <div className="flex items-center gap-1 shrink-0">
                            {stat.prevPct > 0 && (
                              <span className="text-[9px] font-mono font-semibold px-1 py-0.5 rounded bg-amber-50 border border-amber-200 text-amber-800">
                                Earlier {stat.prevPct}%
                              </span>
                            )}
                            <select
                              aria-label={`${stat.label} completion percentage`}
                              disabled={disabled}
                              value={String(stat.totalPct)}
                              onChange={(ev) =>
                                triggerNodeChange(lec.id, stat.path, Number(ev.target.value))
                              }
                              className={`px-1.5 py-0.5 rounded-[4px] border font-mono text-[10px] font-bold disabled:opacity-60 ${
                                isNodeDone
                                  ? "bg-[#99A637] border-[#99A637] text-[#010440]"
                                  : stat.todayDelta > 0
                                    ? "bg-[#3B4FBF] border-[#3B4FBF] text-white"
                                    : "bg-[#F6F8FA] border-slate-200 text-[#010440]"
                              }`}
                            >
                              {selectableOptions.map((opt) => (
                                <option
                                  key={opt}
                                  value={String(opt)}
                                  className="bg-white text-[#010440]"
                                >
                                  {opt === 100
                                    ? "100% ✓"
                                    : opt === stat.prevPct && stat.prevPct > 0
                                      ? `${opt}% (Prev)`
                                      : `${opt}%`}
                                </option>
                              ))}
                            </select>
                          </div>
                        </div>
                      );
                    })}
                  </div>
                </div>
              );
            })}
          </div>

          {/* Step 3: Overall Rollup Summary Bar + Quick Override */}
          <div className="p-2 rounded-[4px] bg-white border border-slate-200 space-y-1.5">
            <div className="flex flex-wrap items-center justify-between gap-1.5">
              <span className="text-[10px] font-bold text-[#010440]">
                3. Lecture Overall Complete:
              </span>
              <div className="flex items-center gap-1.5">
                <span
                  className={`px-1.5 py-0.5 rounded text-[10px] font-mono font-bold ${
                    isCompleted
                      ? "bg-[#99A637]/20 text-[#495113]"
                      : displayPct > 0
                        ? "bg-[#EEF2FF] text-[#3B4FBF]"
                        : "bg-slate-100 text-slate-600"
                  }`}
                >
                  {isCompleted
                    ? "100% Complete"
                    : displayPct > 0
                      ? `${displayPct}% Running`
                      : "0% Selected"}
                </span>
                {!disabled && (
                  <button
                    type="button"
                    onClick={() => setShowExtra((s) => !s)}
                    className="inline-flex items-center gap-0.5 text-[10px] font-semibold text-slate-500 hover:text-[#3B4FBF]"
                    title="Time / Delay Reason options"
                  >
                    <Clock className="w-2.5 h-2.5" />
                    {actualMinutes}m
                    <ChevronDown className={`w-3 h-3 transition-transform ${showExtra ? "rotate-180" : ""}`} />
                  </button>
                )}
              </div>
            </div>

            <div className="flex flex-wrap items-center gap-1">
              {PCT_PRESETS.filter((p) => p === 100 || p >= basePrevPct).map((pct) => {
                const active = displayPct === pct;
                return (
                  <button
                    key={pct}
                    type="button"
                    disabled={disabled}
                    onClick={() => onSelectPercent(pct)}
                    className={`px-2 py-1 rounded-[4px] border font-mono text-[10px] font-bold transition-colors disabled:opacity-60 ${
                      active
                        ? pct === 100
                          ? "bg-[#99A637] border-[#99A637] text-[#010440]"
                          : "bg-[#3B4FBF] border-[#3B4FBF] text-white"
                        : "bg-[#F6F8FA] border-slate-200 text-[#010440] hover:border-[#3B4FBF]"
                    }`}
                  >
                    {pct === 100 ? "100% Complete" : `${pct}%`}
                  </button>
                );
              })}

              <select
                aria-label="Exact completion percent"
                disabled={disabled}
                value={String(displayPct)}
                onChange={(ev) => onSelectPercent(Number(ev.target.value))}
                className="px-2 py-1 rounded-[4px] border border-slate-200 bg-[#F6F8FA] font-mono text-[10px] font-bold text-[#010440] disabled:opacity-60"
              >
                {PCT_DROPDOWN_VALUES.filter((p) => p === 0 || p === 100 || p >= basePrevPct).map((p) => (
                  <option key={p} value={String(p)}>
                    {p === 0 ? "0% (Not Taken)" : p === 100 ? "100% (Complete)" : `${p}%`}
                  </option>
                ))}
                {!PCT_DROPDOWN_VALUES.includes(displayPct as (typeof PCT_DROPDOWN_VALUES)[number]) && (
                  <option value={String(displayPct)}>{displayPct}%</option>
                )}
              </select>
            </div>

            <div className="h-1.5 w-full rounded-full bg-slate-100 overflow-hidden">
              <div
                className={`h-full transition-all ${
                  isCompleted ? "bg-[#99A637]" : displayPct > 0 ? "bg-[#3B4FBF]" : "bg-slate-200"
                }`}
                style={{ width: `${Math.max(displayPct > 0 ? 4 : 0, Math.min(100, displayPct))}%` }}
              />
            </div>

            {remainingSubtopic && !isCompleted && (
              <div className="text-[10px] text-amber-900">
                <strong>Remaining:</strong> {remainingSubtopic}
              </div>
            )}
          </div>

          {/* Optional Collapsible Time / Delay Reason */}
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
