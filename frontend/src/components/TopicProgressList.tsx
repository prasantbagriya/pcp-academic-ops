"use client";

import { CheckCircle2, Circle, Clock } from "lucide-react";
import {
  flattenTopicTreeIndented,
  getLectureLeafPaths,
  type DspTopicNode,
} from "@/lib/dspTopics";
import type { DspSessionHistoryItem } from "@/lib/types";

export function SessionHistoryStrip({
  history,
  plannedMinutes,
  hideCurrentTask = false,
}: {
  history?: DspSessionHistoryItem[];
  plannedMinutes?: number;
  hideCurrentTask?: boolean;
}) {
  const rows = (history || []).filter((h) => !(hideCurrentTask && h.is_current_task));
  if (rows.length === 0) return null;

  return (
    <div className="flex flex-wrap items-center gap-1.5 text-[10px]">
      <span className="font-bold text-slate-500 uppercase tracking-wide">
        Day-by-Day Log:
      </span>
      {rows.map((h, i) => {
        const isOver = h.extra_minutes > 0 || (plannedMinutes !== undefined && h.cumulative_minutes > plannedMinutes);
        return (
          <span
            key={h.session_id}
            className={`inline-flex items-center gap-1 px-2 py-0.5 rounded-[4px] border tabular-nums ${
              h.mismatch_flag
                ? "bg-rose-50 border-rose-300 text-rose-800"
                : h.cumulative_pct >= 100
                  ? "bg-[#99A637]/15 border-[#99A637] text-[#495113]"
                  : "bg-white border-slate-200 text-[#010440]"
            }`}
            title={`DPR: ${h.dpr_status}${h.remaining_subtopic ? ` · Left: ${h.remaining_subtopic}` : ""}`}
          >
            <strong>{h.date_label}</strong>:
            <span className="text-[#3B4FBF] font-bold">
              {h.progress_pct_delta > 0 ? `+${h.progress_pct_delta}%` : "0%"}
            </span>
            <span className="text-slate-400">→{h.cumulative_pct}%</span>
            <span className={isOver ? "text-rose-700 font-bold" : "text-slate-600"}>
              ({h.actual_minutes}m)
            </span>
            {i < rows.length - 1 && <span className="text-slate-300 ml-0.5">›</span>}
          </span>
        );
      })}
    </div>
  );
}

export interface TopicProgressLectureInput {
  id: number;
  lecture_no: number;
  week_no?: number;
  lecture_name?: string | null;
  topic_name: string;
  subtopic?: string | null;
  topics?: DspTopicNode[];
  topic_progress?: Record<string, number>;
  covered_topic_paths?: string[];
  session_history?: DspSessionHistoryItem[];
  completion_pct?: number;
  status?: string;
}

/**
 * Shared crystal-clear topic progress tree used identically in Admin Governance Drawer & Teacher My Plan.
 */
export function TopicProgressList({
  lecture,
  filter = "ALL",
}: {
  lecture: TopicProgressLectureInput;
  filter?: "ALL" | "DONE" | "RUNNING" | "PENDING";
}) {
  const pct = lecture.completion_pct ?? (lecture.status === "COMPLETED" ? 100 : 0);
  const isLectureDone = lecture.status === "COMPLETED" || pct >= 100;
  const coveredSet = new Set(lecture.covered_topic_paths || []);
  const progMap = lecture.topic_progress || {};

  const indented = flattenTopicTreeIndented(lecture.topics);
  const rows =
    indented.length > 0
      ? indented
      : getLectureLeafPaths({
          id: lecture.id,
          lecture_no: lecture.lecture_no,
          lecture_name: lecture.lecture_name,
          topic_name: lecture.topic_name,
          subtopic: lecture.subtopic,
          topics: lecture.topics,
        }).map((p) => ({
          label: p.split(" → ").pop() || p,
          path: p,
          depth: 0,
        }));

  if (rows.length === 0) {
    return lecture.subtopic ? (
      <div className="text-[11px] text-slate-500 mt-1">{lecture.subtopic}</div>
    ) : null;
  }

  const enriched = rows.map((nd) => {
    const rawPct = isLectureDone
      ? 100
      : typeof progMap[nd.path] === "number"
        ? Math.max(0, Math.min(100, Math.round(progMap[nd.path])))
        : coveredSet.has(nd.path)
          ? 100
          : 0;
    const state: "DONE" | "RUNNING" | "PENDING" =
      rawPct >= 100 ? "DONE" : rawPct > 0 ? "RUNNING" : "PENDING";
    return { ...nd, pct: rawPct, state };
  });

  const visible =
    filter === "ALL" ? enriched : enriched.filter((r) => r.state === filter);

  if (visible.length === 0) {
    return (
      <div className="text-[11px] text-slate-400 italic py-1">
        No topics match this filter in L{lecture.lecture_no}.
      </div>
    );
  }

  return (
    <div className="divide-y divide-slate-100 rounded-[5px] border border-slate-200/80 bg-white overflow-hidden">
      {visible.map((row) => (
        <div
          key={row.path}
          className={`flex items-center justify-between gap-3 px-2.5 py-1.5 text-[11px] ${
            row.state === "DONE"
              ? "bg-[#99A637]/8"
              : row.state === "RUNNING"
                ? "bg-[#EEF2FF]/50"
                : "bg-white"
          }`}
        >
          <div
            style={{ paddingLeft: `${Math.min(5, row.depth) * 14}px` }}
            className="flex items-center gap-2 min-w-0 flex-1"
          >
            {row.depth > 0 && (
              <span className="h-3.5 w-0.5 bg-slate-200 rounded-full shrink-0" />
            )}
            {row.state === "DONE" ? (
              <CheckCircle2 className="w-3.5 h-3.5 text-[#5c6619] shrink-0" />
            ) : row.state === "RUNNING" ? (
              <Clock className="w-3.5 h-3.5 text-[#3B4FBF] shrink-0" />
            ) : (
              <Circle className="w-3.5 h-3.5 text-slate-300 shrink-0" />
            )}
            <span
              className={`truncate ${
                row.depth === 0 ? "font-semibold text-[#010440]" : "text-slate-700"
              }`}
              title={row.path}
            >
              {row.label}
            </span>
          </div>

          <div className="flex items-center gap-2 shrink-0">
            <div className="hidden sm:block w-16 h-1.5 rounded-full bg-slate-100 overflow-hidden">
              <div
                className={
                  row.state === "DONE"
                    ? "h-full bg-[#99A637]"
                    : row.state === "RUNNING"
                      ? "h-full bg-[#3B4FBF]"
                      : "h-full bg-slate-200"
                }
                style={{ width: `${row.pct > 0 ? Math.max(6, row.pct) : 0}%` }}
              />
            </div>
            <span
              className={`min-w-[68px] text-center px-1.5 py-0.5 rounded-[4px] border tabular-nums text-[10px] font-bold ${
                row.state === "DONE"
                  ? "bg-[#99A637]/20 border-[#99A637] text-[#495113]"
                  : row.state === "RUNNING"
                    ? "bg-[#EEF2FF] border-[#3B4FBF]/40 text-[#3B4FBF]"
                    : "bg-slate-50 border-slate-200 text-slate-500"
              }`}
            >
              {row.state === "DONE"
                ? "100% Done"
                : row.state === "RUNNING"
                  ? `${row.pct}%`
                  : "Pending"}
            </span>
          </div>
        </div>
      ))}
    </div>
  );
}
