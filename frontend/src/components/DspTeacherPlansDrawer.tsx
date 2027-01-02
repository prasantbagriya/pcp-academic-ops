"use client";

import Link from "next/link";
import { useMemo, useState } from "react";
import { BookOpenCheck, ExternalLink, Plus, RefreshCw } from "lucide-react";
import { InfoHint } from "@/components/InfoHint";
import { LoadingState } from "@/components/LoadingState";
import { SideDrawer } from "@/components/SideDrawer";
import { SessionHistoryStrip, TopicProgressList } from "@/components/TopicProgressList";
import { type DspTopicNode } from "@/lib/dspTopics";
import type { DspSessionHistoryItem } from "@/lib/types";

export interface TeacherScopedPlanLecture {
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
  remaining_subtopic?: string | null;
  planned_sessions?: number;
  planned_minutes?: number;
  planned_start_date?: string | null;
  planned_end_date?: string | null;
  actual_start_date?: string | null;
  actual_end_date?: string | null;
  actual_sessions_count?: number;
  actual_minutes_spent?: number;
  completion_pct?: number;
  delay_days?: number;
  status?: string;
}

export interface TeacherScopedPlanItem {
  id: number;
  campus_id: number;
  campus_code?: string | null;
  batch_display: string;
  subject: string;
  title: string;
  owner_faculty_id?: number | null;
  owner_faculty_code?: string | null;
  owner_faculty_name?: string | null;
  default_minutes_per_lecture?: number;
  start_date: string;
  target_end_date?: string | null;
  forecast_end_date?: string | null;
  total_lectures: number;
  completed_lectures?: number;
  running_lectures?: number;
  all_lectures_completed?: boolean;
  overall_completion_pct?: number;
  planned_minutes?: number;
  actual_minutes?: number;
  flagged_lectures?: number;
  status: string;
  lectures?: TeacherScopedPlanLecture[];
}

export function DspTeacherPlansDrawer({
  open,
  onClose,
  facultyId,
  facultyCode,
  facultyName,
  plans,
  loading,
  canCreate,
  onOpenCreate,
  onRecompute,
  recomputingId = null,
}: {
  open: boolean;
  onClose: () => void;
  facultyId: number;
  facultyCode: string;
  facultyName: string;
  plans: TeacherScopedPlanItem[];
  loading: boolean;
  canCreate: boolean;
  onOpenCreate: () => void;
  onRecompute?: (planId: number) => void;
  recomputingId?: number | null;
}) {
  const [selectedPlanId, setSelectedPlanId] = useState<number>(0);
  const [topicFilter, setTopicFilter] = useState<"ALL" | "PENDING" | "RUNNING" | "DONE">("ALL");

  const activePlan = useMemo(
    () => plans.find((p) => p.id === selectedPlanId) || plans[0] || null,
    [plans, selectedPlanId]
  );

  const lectures = useMemo(() => activePlan?.lectures || [], [activePlan]);
  const doneCount = lectures.filter(
    (l) => l.status === "COMPLETED" || (l.completion_pct ?? 0) >= 100
  ).length;
  const runningCount = lectures.filter(
    (l) => l.status !== "COMPLETED" && ((l.completion_pct ?? 0) > 0 || l.status === "IN_PROGRESS")
  ).length;
  const pendingCount = Math.max(0, lectures.length - doneCount - runningCount);
  const overallPct =
    activePlan?.overall_completion_pct ??
    (lectures.length > 0
      ? Math.round(lectures.reduce((a, l) => a + (l.completion_pct ?? 0), 0) / lectures.length)
      : 0);

  const sortedWeeks = useMemo(() => {
    const map = new Map<number, TeacherScopedPlanLecture[]>();
    for (const l of lectures) {
      const wk = l.week_no || 1;
      const list = map.get(wk) || [];
      list.push(l);
      map.set(wk, list);
    }
    return Array.from(map.entries()).sort((a, b) => a[0] - b[0]);
  }, [lectures]);

  return (
    <SideDrawer
      open={open}
      onClose={onClose}
      widthClass="max-w-3xl"
      title={`Lecture Plans — ${facultyCode}`}
      subtitle={`${facultyName} · ${plans.length} plan${plans.length === 1 ? "" : "s"} linked to this teacher`}
    >
      <div className="space-y-4 text-xs">
        <div className="flex flex-wrap items-center justify-between gap-2 pb-2.5 border-b border-slate-200">
          <Link
            href={`/my-plan?faculty_id=${facultyId}`}
            className="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white hover:border-[#3B4FBF] text-[#010440] text-xs font-semibold"
          >
            <ExternalLink className="w-3.5 h-3.5 text-[#3B4FBF]" />
            Open Full-Page Plan
          </Link>
          <div className="flex flex-wrap items-center gap-2">
            {activePlan && onRecompute && (
              <button
                type="button"
                disabled={recomputingId === activePlan.id}
                onClick={() => onRecompute(activePlan.id)}
                className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white hover:border-[#3B4FBF] text-[#010440] font-semibold disabled:opacity-60"
              >
                <RefreshCw
                  className={`w-3.5 h-3.5 text-[#3B4FBF] ${recomputingId === activePlan.id ? "animate-spin" : ""}`}
                />
                Sync Dates
              </button>
            )}
            {canCreate && (
              <button
                type="button"
                onClick={onOpenCreate}
                className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white font-bold btn-tactile"
              >
                <Plus className="w-3.5 h-3.5" />
                Add Lecture Plan
              </button>
            )}
          </div>
        </div>

        {loading ? (
          <LoadingState label="Loading teacher lecture plans..." compact />
        ) : plans.length === 0 ? (
          <div className="p-8 rounded-lg border border-slate-200 bg-[#F6F8FA] text-center space-y-3">
            <BookOpenCheck className="w-7 h-7 text-[#3B4FBF] mx-auto" />
            <div className="text-sm font-bold text-[#010440] inline-flex items-center justify-center gap-1.5">
              <span>No Lecture Plan assigned to {facultyCode} yet</span>
              <InfoHint
                title="Lecture Plans"
                text="Lecture Plans connect automatically with Teacher EOD updates, My Lecture Plan, and Daily Record tracking."
              />
            </div>
            {canCreate ? (
              <button
                type="button"
                onClick={onOpenCreate}
                className="inline-flex items-center gap-1.5 px-4 py-2 rounded-lg border-0 bg-[#010440] hover:bg-[#3B4FBF] text-white font-bold btn-tactile"
              >
                <Plus className="w-3.5 h-3.5" />
                Create First Lecture Plan for {facultyCode}
              </button>
            ) : (
              <Link
                href="/governance?tab=dsp"
                className="inline-flex items-center gap-1.5 px-4 py-2 rounded-lg border border-[#3B4FBF]/40 bg-[#EEF2FF] hover:bg-[#3B4FBF] hover:text-white text-[#010440] font-bold btn-tactile"
              >
                Manage in Lecture Plans →
              </Link>
            )}
          </div>
        ) : (
          <>
            {plans.length > 1 && (
              <div className="flex flex-wrap gap-2">
                {plans.map((p) => {
                  const isSel = activePlan?.id === p.id;
                  return (
                    <button
                      key={p.id}
                      type="button"
                      onClick={() => setSelectedPlanId(p.id)}
                      className={`px-3.5 py-2 rounded-xl border-[0.5px] text-left transition-colors ${
                        isSel
                          ? "bg-[#3B4FBF]/[0.09] border-[#3B4FBF]/40 text-[#010440]"
                          : "bg-white border-[#CCD3D9]/65 text-[#010440] hover:border-[#3B4FBF]/35 hover:bg-[#F6F8FA]"
                      }`}
                    >
                      <div className="font-semibold text-xs">
                        {p.batch_display} · {p.subject}
                      </div>
                      <div className={`text-[10.5px] tabular-nums ${isSel ? "text-[#3B4FBF]" : "text-slate-600"}`}>
                        {p.completed_lectures ?? 0}/{p.total_lectures} done · {p.status} · {p.title}
                      </div>
                    </button>
                  );
                })}
              </div>
            )}

            {activePlan && (
              <div className="space-y-4">
                <div className="p-3 rounded-lg bg-[#010440] text-white flex flex-wrap items-center justify-between gap-2">
                  <div className="min-w-0">
                    <div className="font-bold text-xs truncate">
                      {activePlan.batch_display} · {activePlan.subject} — {activePlan.title}
                    </div>
                    <div className="text-[11px] text-[#CCD3D9] tabular-nums">
                      Start: {activePlan.start_date}
                      {activePlan.target_end_date ? ` · Target: ${activePlan.target_end_date}` : ""}
                      {activePlan.forecast_end_date ? ` · Forecast: ${activePlan.forecast_end_date}` : ""}
                      {activePlan.campus_code ? ` · ${activePlan.campus_code}` : ""}
                    </div>
                  </div>
                  <span
                    className={`px-2 py-0.5 rounded-lg text-[10px] font-bold ${
                      activePlan.status === "ACTIVE"
                        ? "bg-[#99A637] text-[#010440]"
                        : "bg-white/15 text-white"
                    }`}
                  >
                    {activePlan.status}
                  </span>
                </div>

                <div className="grid grid-cols-2 sm:grid-cols-4 gap-2">
                  <div className="p-2.5 rounded-lg bg-[#F6F8FA] border border-slate-200">
                    <div className="text-[10px] font-bold uppercase text-slate-600">Overall</div>
                    <div className="tabular-nums font-bold text-base text-[#010440]">{overallPct}%</div>
                  </div>
                  <div className="p-2.5 rounded-lg bg-[#99A637]/15 border border-[#99A637]/60">
                    <div className="text-[10px] font-bold uppercase text-[#495113]">Done (100%)</div>
                    <div className="tabular-nums font-bold text-base text-[#495113]">{doneCount}</div>
                  </div>
                  <div className="p-2.5 rounded-lg bg-[#EEF2FF] border border-[#3B4FBF]/30">
                    <div className="text-[10px] font-bold uppercase text-[#3B4FBF]">Running</div>
                    <div className="tabular-nums font-bold text-base text-[#3B4FBF]">{runningCount}</div>
                  </div>
                  <div className="p-2.5 rounded-lg bg-white border border-slate-200">
                    <div className="text-[10px] font-bold uppercase text-slate-600">Pending</div>
                    <div className="tabular-nums font-bold text-base text-slate-700">{pendingCount}</div>
                  </div>
                </div>

                <div className="flex flex-wrap items-center justify-between gap-2">
                  <div className="flex flex-wrap items-center gap-1.5">
                    {(
                      [
                        ["ALL", "All Topics"],
                        ["PENDING", "Pending"],
                        ["RUNNING", "Running"],
                        ["DONE", "Done ✓"],
                      ] as const
                    ).map(([k, lbl]) => (
                      <button
                        key={k}
                        type="button"
                        onClick={() => setTopicFilter(k)}
                        className={`px-2.5 py-1 rounded-lg border text-[11px] font-bold ${
                          topicFilter === k
                            ? "bg-[#010440] border-[#010440] text-white"
                            : "bg-white border-slate-200 text-slate-700 hover:border-[#3B4FBF]"
                        }`}
                      >
                        {lbl}
                      </button>
                    ))}
                  </div>
                  {canCreate &&
                    (activePlan.all_lectures_completed ||
                      (lectures.length > 0 && doneCount >= lectures.length)) && (
                      <button
                        type="button"
                        onClick={onOpenCreate}
                        className="inline-flex items-center gap-1 px-3 py-1 rounded-lg border-0 bg-[#99A637] hover:bg-[#828e2b] text-[#010440] text-[11px] font-bold"
                      >
                        <Plus className="w-3.5 h-3.5" />
                        Plan Complete · Assign Next Plan
                      </button>
                    )}
                </div>

                {sortedWeeks.length === 0 ? (
                  <div className="p-6 text-center text-slate-600 border border-slate-200 rounded-lg">
                    No lectures added in this plan yet.
                  </div>
                ) : (
                  sortedWeeks.map(([weekNo, wkLecs]) => {
                    const wkPct = Math.round(
                      wkLecs.reduce((a, l) => a + (l.completion_pct ?? 0), 0) /
                        Math.max(1, wkLecs.length)
                    );
                    const wkDone = wkLecs.filter(
                      (l) => l.status === "COMPLETED" || (l.completion_pct ?? 0) >= 100
                    ).length;
                    return (
                      <div key={weekNo} className="space-y-2.5">
                        <div className="flex flex-wrap items-center justify-between gap-2 px-3.5 py-2.5 rounded-xl bg-[#F1F4F7] text-[#010440]">
                          <span className="font-semibold">Week {weekNo}</span>
                          <span className="tabular-nums text-[11px] font-medium text-slate-700">
                            {wkDone}/{wkLecs.length} Lectures Done · {wkPct}%
                          </span>
                        </div>

                        {wkLecs.map((lec) => {
                          const lPct = lec.completion_pct ?? (lec.status === "COMPLETED" ? 100 : 0);
                          const lDone = lec.status === "COMPLETED" || lPct >= 100;
                          return (
                            <div
                              key={lec.id}
                              className="p-3 rounded-lg border border-slate-200 bg-[#F6F8FA]/50 space-y-2"
                            >
                              <div className="flex flex-wrap items-center justify-between gap-2">
                                <div className="min-w-0">
                                  <span className="inline-flex px-2 py-0.5 rounded-lg bg-[#010440] text-white tabular-nums font-bold text-[10px] mr-2">
                                    L{lec.lecture_no}
                                  </span>
                                  <strong className="text-[#010440]">
                                    {lec.lecture_name || lec.topic_name}
                                  </strong>
                                  <div className="text-[11px] tabular-nums text-slate-600 mt-0.5">
                                    Planned: {lec.planned_start_date || "—"}
                                    {lec.planned_end_date && lec.planned_end_date !== lec.planned_start_date
                                      ? ` → ${lec.planned_end_date}`
                                      : ""}
                                    {` · Time: ${lec.actual_minutes_spent ?? 0}m / ${lec.planned_minutes ?? activePlan.default_minutes_per_lecture ?? 80}m`}
                                  </div>
                                </div>
                                <span
                                  className={`px-2 py-0.5 rounded-lg border tabular-nums text-[11px] font-bold ${
                                    lDone
                                      ? "bg-[#99A637]/20 border-[#99A637] text-[#495113]"
                                      : lPct > 0
                                        ? "bg-[#EEF2FF] border-[#3B4FBF]/40 text-[#3B4FBF]"
                                        : "bg-white border-slate-200 text-slate-600"
                                  }`}
                                >
                                  {lDone ? "100% Done" : lPct > 0 ? `${lPct}% Running` : "Pending"}
                                </span>
                              </div>

                              <div className="h-2 w-full rounded-full bg-white border border-slate-200/80 overflow-hidden">
                                <div
                                  className={
                                    lDone
                                      ? "h-full bg-[#99A637]"
                                      : lPct > 0
                                        ? "h-full bg-[#3B4FBF]"
                                        : "h-full bg-slate-200"
                                  }
                                  style={{ width: `${lPct > 0 ? Math.max(6, lPct) : 0}%` }}
                                />
                              </div>

                              <TopicProgressList lecture={lec} filter={topicFilter} />

                              {(lec.session_history || []).length > 0 && (
                                <div className="pt-1">
                                  <SessionHistoryStrip
                                    history={lec.session_history}
                                    plannedMinutes={lec.planned_minutes}
                                  />
                                </div>
                              )}

                              {(lec.actual_minutes_spent ?? 0) > (lec.planned_minutes ?? activePlan.default_minutes_per_lecture ?? 80) && (
                                <div className="px-2.5 py-1 rounded-lg bg-rose-50 border border-rose-200 text-[11px] font-bold text-rose-800">
                                  Extra Time Taken: +
                                  {(lec.actual_minutes_spent ?? 0) - (lec.planned_minutes ?? activePlan.default_minutes_per_lecture ?? 80)}m
                                  over plan ({lec.actual_minutes_spent}m /{" "}
                                  {lec.planned_minutes ?? activePlan.default_minutes_per_lecture ?? 80}m)
                                </div>
                              )}

                              {lec.remaining_subtopic && !lDone && (
                                <div className="px-2.5 py-1.5 rounded-lg bg-amber-50 border border-amber-200 text-[11px] text-amber-950">
                                  <strong>Remaining for Next Class:</strong> {lec.remaining_subtopic}
                                </div>
                              )}
                            </div>
                          );
                        })}
                      </div>
                    );
                  })
                )}
              </div>
            )}
          </>
        )}
      </div>
    </SideDrawer>
  );
}
