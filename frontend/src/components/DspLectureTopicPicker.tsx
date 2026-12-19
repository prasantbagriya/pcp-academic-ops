"use client";

import { useState } from "react";
import { CheckCircle2, ChevronDown, Clock, Plus } from "lucide-react";
import { SessionHistoryStrip } from "@/components/TopicProgressList";
import {
  computeLectureHierarchyRollup,
  scopedTopicKey,
  type SelectableLectureShape,
} from "@/lib/dspTopics";
import type { DspSessionHistoryItem } from "@/lib/types";

export interface DspSelectableLectureItem extends SelectableLectureShape {
  week_no: number;
  planned_days?: number;
  planned_sessions: number;
  planned_minutes: number;
  actual_sessions_count?: number;
  actual_minutes_spent?: number;
  prev_sessions_count?: number;
  prev_minutes_spent?: number;
  completion_pct: number;
  prev_completion_pct?: number;
  already_covered_paths?: string[];
  prev_topic_progress?: Record<string, number>;
  topic_progress?: Record<string, number>;
  session_history?: DspSessionHistoryItem[];
  remaining_subtopic?: string | null;
}

const EXACT_PCT_OPTIONS = [0, 25, 50, 75, 100, 10, 20, 30, 40, 60, 70, 80, 90] as const;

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
  dprTimeSource,
  allLecturesCompleted = false,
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
  dprTimeSource?: string;
  allLecturesCompleted?: boolean;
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
  const addedTodayPct = Math.max(0, displayPct - basePrevPct);
  const isCompleted = displayPct >= 100 || (sessionOutcome === "COMPLETED" && !hasAnyNodeInput);
  const totalMinsAllotted = chosenLectures.reduce((a, l) => a + (l.planned_minutes || 80), 0);
  // Use strictly prior minutes (prev_minutes_spent) so re-editing Day 2 NEVER double-counts Day 2!
  const prevMinsSpent = chosenLectures.reduce(
    (a, l) => a + (l.prev_minutes_spent ?? 0),
    0
  );
  const todayMinsNum =
    sessionOutcome === "NOT_TAKEN"
      ? 0
      : Math.max(0, Math.min(600, Number(actualMinutes) || 0));
  const projectedTotalMins = prevMinsSpent + todayMinsNum;
  const extraMinsOverPlan = Math.max(0, projectedTotalMins - totalMinsAllotted);
  const dprTimeBadge =
    dprTimeSource === "FLOOR_DPR_CLOCK"
      ? "DPR Clock"
      : dprTimeSource === "FLOOR_DPR_CREDIT"
        ? "DPR Credit"
        : "Slot Time";

  function triggerNodeChange(lecId: number, nodePath: string, targetTotalPct: number) {
    if (onChangeNodeProgress) {
      onChangeNodeProgress(lecId, nodePath, targetTotalPct);
      return;
    }
    onToggleTopicKeys([scopedTopicKey(lecId, nodePath)], targetTotalPct >= 100);
  }

  return (
    <div className="rounded-lg border border-slate-200 bg-[#F6F8FA] p-3 space-y-3 text-xs">
      {/* Row 1: Pick Assigned Week / Lecture + 1-click All Done */}
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div className="flex flex-wrap items-center gap-2 flex-1 min-w-[210px]">
          <span className="text-[11px] font-bold text-[#010440] shrink-0">
            Assigned Lecture:
          </span>
          <select
            aria-label="Select planned lecture"
            disabled={disabled}
            value={primaryId ? String(primaryId) : ""}
            onChange={(ev) => {
              const v = ev.target.value;
              onSelectPrimaryLecture(v ? Number(v) : null);
            }}
            className="flex-1 min-w-[180px] px-2.5 py-1.5 text-xs font-semibold rounded-[4px] border border-slate-300 focus:border-[#3B4FBF] bg-white text-[#010440] disabled:bg-slate-100"
          >
            <option value="">— No Planned Lecture (Custom Topic) —</option>
            {lectures.map((lec) => {
              const prev = lec.prev_completion_pct ?? 0;
              const isTgt = targetLectureNo != null && lec.lecture_no === targetLectureNo;
              const statusTag =
                prev > 0 && prev < 100
                  ? ` · ${prev}% Done`
                  : isTgt
                    ? " · Current"
                    : "";
              return (
                <option key={lec.id} value={lec.id}>
                  W{lec.week_no || 1} · L{lec.lecture_no} — {lec.lecture_name || lec.topic_name}
                  {statusTag}
                </option>
              );
            })}
          </select>
        </div>

        <div className="flex items-center gap-1.5 shrink-0">
          {primaryLec && !disabled && (
            <button
              type="button"
              onClick={() => onSelectPercent(100)}
              className={`px-2.5 py-1.5 rounded-[4px] border text-[11px] font-bold whitespace-nowrap transition-colors ${
                isCompleted
                  ? "bg-[#99A637] border-[#99A637] text-[#010440]"
                  : "bg-white border-[#99A637] text-[#495113] hover:bg-[#99A637]/15"
              }`}
            >
              ✓ Mark All Done
            </button>
          )}
          {lectures.length > 1 && primaryLec && !disabled && (
            <button
              type="button"
              onClick={() => setShowMulti((s) => !s)}
              className="inline-flex items-center gap-0.5 px-2 py-1.5 rounded-[4px] border border-slate-200 bg-white hover:border-[#3B4FBF] text-[11px] font-semibold text-[#3B4FBF] whitespace-nowrap"
            >
              <Plus className="w-3 h-3" />
              {selectedLectureIds.length > 1 ? `${selectedLectureIds.length} Lecs` : "Extra Lec"}
            </button>
          )}
        </div>
      </div>

      {/* Optional Multi-Lecture pills */}
      {(showMulti || selectedLectureIds.length > 1) && (
        <div className="flex flex-wrap gap-1.5">
          {lectures.map((lec) => {
            const checked = selectedLectureIds.includes(lec.id);
            return (
              <button
                key={`extra-${lec.id}`}
                type="button"
                disabled={disabled}
                onClick={() => onToggleExtraLecture(lec.id, !checked)}
                className={`px-2.5 py-1 rounded-[4px] border text-[11px] font-semibold ${
                  checked
                    ? "bg-[#3B4FBF] border-[#3B4FBF] text-white"
                    : "bg-white border-slate-200 text-slate-700 hover:border-[#3B4FBF]"
                }`}
              >
                W{lec.week_no || 1}·L{lec.lecture_no}: {(lec.lecture_name || lec.topic_name).slice(0, 28)}
              </button>
            );
          })}
        </div>
      )}

      {/* Row 2: Dead-Simple Clean Checklist Table (Topic | Status Bar | % Dropdown) */}
      {primaryLec && (
        <div className="space-y-2.5">
          {allLecturesCompleted && (
            <div className="px-3 py-1.5 rounded-[5px] bg-[#99A637]/15 border border-[#99A637] text-[11px] font-semibold text-[#495113]">
              ✓ Is plan ke saare lectures 100% complete ho gaye hain. Academic Head next plan assign karenge.
            </div>
          )}

          {/* Always-Visible Day-by-Day Progress & DPR Time Strip ("Aaj Ka Hisab") */}
          <div className="grid grid-cols-1 md:grid-cols-12 gap-2 p-2.5 rounded-[6px] bg-white border border-slate-200 items-center">
            <div className="md:col-span-6 flex flex-wrap items-center gap-1.5 text-[11px]">
              <span className="px-2 py-0.5 rounded-[4px] bg-amber-50 border border-amber-200 tabular-nums font-bold text-amber-900">
                Kal Tak: {basePrevPct}%
              </span>
              <span className="text-slate-400">+</span>
              <span className="px-2 py-0.5 rounded-[4px] bg-[#EEF2FF] border border-[#3B4FBF]/30 tabular-nums font-bold text-[#3B4FBF]">
                Aaj: +{addedTodayPct}%
              </span>
              <span className="text-slate-400">=</span>
              <span
                className={`px-2 py-0.5 rounded-[4px] border tabular-nums font-bold ${
                  isCompleted
                    ? "bg-[#99A637]/20 border-[#99A637] text-[#495113]"
                    : "bg-[#010440] border-[#010440] text-white"
                }`}
              >
                Total: {displayPct}%
              </span>
            </div>

            <div className="md:col-span-6 flex flex-wrap items-center md:justify-end gap-1.5 text-[11px]">
              <span className="text-[10px] font-bold uppercase text-slate-500 flex items-center gap-1">
                <Clock className="w-3 h-3" />
                {dprTimeBadge}:
              </span>
              {prevMinsSpent > 0 && (
                <span className="tabular-nums text-slate-600">{prevMinsSpent}m +</span>
              )}
              <input
                type="number"
                aria-label="Today class minutes"
                min={0}
                max={600}
                step={5}
                disabled={disabled || sessionOutcome === "NOT_TAKEN"}
                value={sessionOutcome === "NOT_TAKEN" ? "0" : actualMinutes}
                onChange={(ev) => onChangeMeta("actual_minutes", ev.target.value)}
                className="w-16 px-1.5 py-0.5 text-xs tabular-nums font-bold border border-slate-300 rounded-[4px] bg-white text-[#010440] text-center disabled:bg-slate-100"
              />
              <span className="tabular-nums font-bold text-[#010440]">
                = {projectedTotalMins}m / {totalMinsAllotted}m
              </span>
              {extraMinsOverPlan > 0 && (
                <span className="px-1.5 py-0.5 rounded bg-rose-50 border border-rose-300 tabular-nums text-[10px] font-bold text-rose-800">
                  +{extraMinsOverPlan}m Extra
                </span>
              )}
            </div>
          </div>

          {rollupsByLec.map(({ lec, rollup }) => (
            <div
              key={`sub-${lec.id}`}
              className="rounded-[6px] border border-slate-200 bg-white overflow-hidden"
            >
              <div className="px-3 py-2 bg-[#010440] text-white flex flex-wrap items-center justify-between gap-2 text-[11px]">
                <span className="font-bold">
                  W{lec.week_no || 1} · L{lec.lecture_no}: {lec.lecture_name || lec.topic_name}
                </span>
                <span className="tabular-nums">
                  {rollup.completedLeaves}/{rollup.totalLeaves} Done · {rollup.overallPct}%
                </span>
              </div>

              {(lec.session_history || []).some((h) => !h.is_current_task) && (
                <div className="px-3 py-1.5 bg-amber-50/50 border-b border-amber-200/70">
                  <SessionHistoryStrip
                    history={lec.session_history}
                    plannedMinutes={lec.planned_minutes}
                    hideCurrentTask
                  />
                </div>
              )}

              <div className="hidden sm:grid grid-cols-12 px-3 py-1.5 bg-slate-50 border-b border-slate-200 text-[10px] font-bold uppercase text-slate-500">
                <div className="col-span-6">Topic (Tick = Complete)</div>
                <div className="col-span-3">Progress</div>
                <div className="col-span-3 text-right">Kitna % Hua?</div>
              </div>

              <div className="divide-y divide-slate-100 max-h-80 overflow-y-auto ocs-scroll">
                {rollup.nodes.map((stat) => {
                  const scopedKey = scopedTopicKey(lec.id, stat.path);
                  const isLockedPrev = stat.prevPct >= 100;
                  const isNodeDone = stat.totalPct >= 100;
                  const selectableOptions = Array.from(
                    new Set([
                      ...(stat.prevPct > 0 ? [stat.prevPct] : [0]),
                      ...EXACT_PCT_OPTIONS.filter((v) => v >= stat.prevPct),
                      stat.totalPct,
                    ])
                  ).sort((a, b) => a - b);

                  return (
                    <div
                      key={scopedKey}
                      className={`grid grid-cols-1 sm:grid-cols-12 items-center gap-2 px-3 py-2 transition-colors ${
                        isLockedPrev || isNodeDone
                          ? "bg-[#99A637]/10"
                          : stat.totalPct > 0
                            ? "bg-[#EEF2FF]/45"
                            : !stat.isLeaf
                              ? "bg-slate-50/70"
                              : "bg-white hover:bg-slate-50"
                      }`}
                    >
                      {/* Topic Name + Checkbox */}
                      <div
                        style={{ paddingLeft: `${Math.min(4, stat.depth) * 14}px` }}
                        className="sm:col-span-6 flex items-center gap-2 min-w-0"
                      >
                        {stat.depth > 0 && (
                          <span className="h-4 w-0.5 bg-slate-200 rounded-full shrink-0" />
                        )}
                        {isLockedPrev ? (
                          <CheckCircle2 className="w-4 h-4 text-[#5c6619] shrink-0" />
                        ) : (
                          <input
                            type="checkbox"
                            disabled={disabled}
                            checked={isNodeDone}
                            onChange={(ev) =>
                              triggerNodeChange(lec.id, stat.path, ev.target.checked ? 100 : 0)
                            }
                            aria-label={`Mark ${stat.label} complete`}
                            className="w-4 h-4 shrink-0 accent-[#010440] cursor-pointer disabled:cursor-not-allowed"
                          />
                        )}
                        <div className="min-w-0">
                          <div
                            className={`text-xs truncate ${
                              !stat.isLeaf || stat.depth === 0
                                ? "font-bold text-[#010440]"
                                : "font-medium text-slate-800"
                            }`}
                            title={stat.path}
                          >
                            {stat.label}
                          </div>
                          {stat.prevPct > 0 && stat.prevPct < 100 && (
                            <div className="text-[10px] text-amber-800 font-semibold">
                              Earlier Day: {stat.prevPct}% done
                            </div>
                          )}
                        </div>
                      </div>

                      {/* Clean Visual Progress Bar */}
                      <div className="hidden sm:flex sm:col-span-3 items-center gap-2">
                        <div className="flex-1 h-2 rounded-full bg-slate-100 overflow-hidden">
                          <div
                            className={
                              isNodeDone
                                ? "h-full bg-[#99A637]"
                                : stat.totalPct > 0
                                  ? "h-full bg-[#3B4FBF]"
                                  : "h-full bg-slate-200"
                            }
                            style={{
                              width: `${stat.totalPct > 0 ? Math.max(6, stat.totalPct) : 0}%`,
                            }}
                          />
                        </div>
                        <span className="w-9 text-right tabular-nums text-[10px] font-bold text-slate-600">
                          {stat.totalPct}%
                        </span>
                      </div>

                      {/* Single Clean Control on Right */}
                      <div className="sm:col-span-3 flex items-center justify-end pl-6 sm:pl-0">
                        {isLockedPrev ? (
                          <span className="px-2 py-1 rounded-[4px] bg-[#99A637]/20 border border-[#99A637] text-[10px] font-bold text-[#495113]">
                            Done Earlier
                          </span>
                        ) : (
                          <select
                            aria-label={`${stat.label} completion percent`}
                            disabled={disabled}
                            value={String(stat.totalPct)}
                            onChange={(ev) =>
                              triggerNodeChange(lec.id, stat.path, Number(ev.target.value))
                            }
                            className={`w-full sm:w-auto min-w-[110px] px-2 py-1 rounded-[4px] border text-[11px] font-bold tabular-nums cursor-pointer disabled:opacity-60 ${
                              isNodeDone
                                ? "bg-[#99A637]/20 border-[#99A637] text-[#495113]"
                                : stat.totalPct > 0
                                  ? "bg-[#EEF2FF] border-[#3B4FBF] text-[#3B4FBF]"
                                  : "bg-white border-slate-300 text-slate-700"
                            }`}
                          >
                            {selectableOptions.map((opt) => (
                              <option
                                key={opt}
                                value={String(opt)}
                                className="bg-white text-[#010440]"
                              >
                                {opt === 0
                                  ? "0% Pending"
                                  : opt === 100
                                    ? "100% Done ✓"
                                    : opt === stat.prevPct && stat.prevPct > 0
                                      ? `${opt}% (Prev)`
                                      : `${opt}% Running`}
                              </option>
                            ))}
                          </select>
                        )}
                      </div>
                    </div>
                  );
                })}
              </div>
            </div>
          ))}

          {/* Slim Overall Bar + Optional Class Time / Reason */}
          <div className="flex flex-wrap items-center justify-between gap-2 px-3 py-2 rounded-[5px] bg-white border border-slate-200">
            <div className="flex items-center gap-2.5 flex-1 min-w-[180px]">
              <span className="text-[11px] font-bold text-[#010440] whitespace-nowrap">
                Total: {displayPct}%
              </span>
              <div className="flex-1 h-2 rounded-full bg-slate-100 overflow-hidden max-w-[200px]">
                <div
                  className={
                    isCompleted ? "h-full bg-[#99A637]" : displayPct > 0 ? "h-full bg-[#3B4FBF]" : "h-full bg-slate-200"
                  }
                  style={{ width: `${displayPct > 0 ? Math.max(6, displayPct) : 0}%` }}
                />
              </div>
              <span
                className={`text-[10px] font-bold px-1.5 py-0.5 rounded ${
                  isCompleted
                    ? "bg-[#99A637]/20 text-[#495113]"
                    : displayPct > 0
                      ? "bg-[#EEF2FF] text-[#3B4FBF]"
                      : "bg-slate-100 text-slate-500"
                }`}
              >
                {isCompleted ? "Done ✓" : displayPct > 0 ? "Running" : "Pending"}
              </span>
            </div>

            {!disabled && (
              <button
                type="button"
                onClick={() => setShowExtra((s) => !s)}
                className="inline-flex items-center gap-1 text-[11px] font-semibold text-slate-500 hover:text-[#3B4FBF]"
              >
                Notes / Delay Reason
                <ChevronDown
                  className={`w-3.5 h-3.5 transition-transform ${showExtra ? "rotate-180" : ""}`}
                />
              </button>
            )}
          </div>

          {showExtra && (
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-2 p-2.5 rounded-[5px] bg-white border border-slate-200">
              <label className="block">
                <span className="text-[10px] font-bold uppercase text-slate-500 block mb-0.5">
                  Pending Topic (Next Class)
                </span>
                <input
                  type="text"
                  disabled={disabled}
                  value={remainingSubtopic}
                  onChange={(ev) => onChangeMeta("remaining_subtopic", ev.target.value)}
                  placeholder="Auto-filled from pending topics"
                  className="w-full px-2.5 py-1.5 text-xs border border-slate-200 rounded-[4px] bg-white"
                />
              </label>
              <label className="block">
                <span className="text-[10px] font-bold uppercase text-slate-500 block mb-0.5">
                  Delay Reason (Optional)
                </span>
                <select
                  disabled={disabled}
                  value={delayReasonCode}
                  onChange={(ev) => onChangeMeta("delay_reason_code", ev.target.value)}
                  className="w-full px-2.5 py-1.5 text-xs border border-slate-200 rounded-[4px] bg-white"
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
