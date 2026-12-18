"use client";

import { useMemo, useState } from "react";
import { ArrowLeft, BookOpenCheck, Check, Clock, Plus, Search } from "lucide-react";
import { SideDrawer } from "@/components/SideDrawer";
import {
  getLectureLeafPaths,
  type DspTopicNode,
} from "@/lib/dspTopics";

export interface TeacherPlanLectureRow {
  id: number;
  lecture_no: number;
  week_no?: number;
  lecture_name?: string | null;
  topic_name: string;
  subtopic?: string | null;
  topics?: DspTopicNode[];
  covered_topic_paths?: string[];
  remaining_subtopic?: string | null;
  planned_sessions?: number;
  planned_minutes?: number;
  planned_start_date?: string | null;
  planned_end_date?: string | null;
  actual_start_date?: string | null;
  actual_end_date?: string | null;
  actual_sessions_count?: number;
  actual_minutes_spent?: number;
  time_variance_minutes?: number;
  completion_pct?: number;
  delay_days?: number;
  status?: string;
  verify_status?: string;
  flag_reason?: string | null;
}

export interface TeacherPlanItem {
  id: number;
  campus_code?: string;
  batch_display: string;
  subject: string;
  title: string;
  start_date: string;
  target_end_date?: string | null;
  forecast_end_date?: string | null;
  total_lectures: number;
  completed_lectures?: number;
  matched_lectures?: number;
  flagged_lectures?: number;
  planned_minutes?: number;
  actual_minutes?: number;
  owner_faculty_code?: string | null;
  owner_faculty_name?: string | null;
  is_owner?: boolean;
  status: string;
  lectures?: TeacherPlanLectureRow[];
}

export interface TeacherPlanRequestItem {
  id: number;
  plan_label: string;
  lecture_label: string | null;
  request_type: string;
  requested_extra_sessions: number;
  reason: string;
  status: string;
  review_note?: string | null;
  created_at?: string;
}

export function TeacherMyPlanView({
  plans,
  requests,
  savingRequest,
  onBack,
  onSubmitRevisionRequest,
}: {
  plans: TeacherPlanItem[];
  requests: TeacherPlanRequestItem[];
  savingRequest: boolean;
  onBack: () => void;
  onSubmitRevisionRequest: (payload: {
    dsp_plan_id: number;
    dsp_lecture_id: number | null;
    request_type: "EXTENSION" | "REORDER" | "PACE_ADJUST" | "OTHER";
    requested_extra_sessions: number;
    reason: string;
  }) => Promise<boolean>;
}) {
  const [scopeFilter, setScopeFilter] = useState<"MINE" | "ALL">(() =>
    plans.some((p) => p.is_owner) ? "MINE" : "ALL"
  );
  const visiblePlans = useMemo(() => {
    const mine = plans.filter((p) => p.is_owner);
    if (scopeFilter === "MINE" && mine.length > 0) return mine;
    return plans;
  }, [plans, scopeFilter]);

  const [selectedPlanId, setSelectedPlanId] = useState<number>(() => visiblePlans[0]?.id || 0);
  const activePlan =
    visiblePlans.find((p) => p.id === selectedPlanId) || visiblePlans[0] || null;

  const [statusFilter, setStatusFilter] = useState<"ALL" | "IN_PROGRESS" | "PENDING" | "COMPLETED">("ALL");
  const [searchTerm, setSearchTerm] = useState("");
  const [reqDrawerOpen, setReqDrawerOpen] = useState(false);
  const [reqPlanId, setReqPlanId] = useState<number>(0);
  const [reqLecId, setReqLecId] = useState<string>("");
  const [reqType, setReqType] = useState<"EXTENSION" | "REORDER" | "PACE_ADJUST" | "OTHER">("EXTENSION");
  const [reqExtraSessions, setReqExtraSessions] = useState("1");
  const [reqReason, setReqReason] = useState("");

  const lectures = useMemo(() => activePlan?.lectures || [], [activePlan]);
  const counts = useMemo(() => {
    const completed = lectures.filter((l) => l.status === "COMPLETED").length;
    const running = lectures.filter((l) => l.status === "IN_PROGRESS").length;
    const pending = lectures.length - completed - running;
    return { all: lectures.length, running, pending, completed };
  }, [lectures]);

  const filteredLectures = useMemo(() => {
    const q = searchTerm.trim().toLowerCase();
    return lectures.filter((l) => {
      if (statusFilter !== "ALL") {
        const st = (l.status || "PENDING").toUpperCase();
        if (st !== statusFilter) return false;
      }
      if (!q) return true;
      const hay = `l${l.lecture_no} ${l.lecture_name || ""} ${l.topic_name} ${l.subtopic || ""}`.toLowerCase();
      return hay.includes(q);
    });
  }, [lectures, statusFilter, searchTerm]);

  const overallPct =
    counts.all > 0 ? Math.round((counts.completed / counts.all) * 100) : 0;

  function openRevisionModal(planId: number, lecId?: number) {
    setReqPlanId(planId);
    setReqLecId(lecId ? String(lecId) : "");
    setReqReason("");
    setReqDrawerOpen(true);
  }

  async function handleFormSubmit(e: React.FormEvent) {
    e.preventDefault();
    const targetPlanId = reqPlanId || activePlan?.id || plans[0]?.id;
    if (!targetPlanId) return;
    const ok = await onSubmitRevisionRequest({
      dsp_plan_id: targetPlanId,
      dsp_lecture_id: reqLecId ? Number(reqLecId) : null,
      request_type: reqType,
      requested_extra_sessions: Number(reqExtraSessions || 1),
      reason: reqReason.trim(),
    });
    if (ok) {
      setReqDrawerOpen(false);
      setReqReason("");
    }
  }

  const hasOwnedPlans = plans.some((p) => p.is_owner);
  const hasOtherPlans = plans.some((p) => !p.is_owner);

  return (
    <div className="space-y-4">
      {/* Top Full-Page Plan Header Bar */}
      <div className="card-clean rounded-xl p-4 bg-white flex flex-wrap items-center justify-between gap-3">
        <div className="flex flex-wrap items-center gap-3">
          <button
            type="button"
            onClick={onBack}
            className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] border border-slate-300 bg-[#F6F8FA] hover:bg-white text-xs font-bold text-[#010440] btn-tactile"
          >
            <ArrowLeft className="w-3.5 h-3.5" />
            Back to Schedule &amp; EOD
          </button>
          <div>
            <h2 className="text-sm font-bold text-[#010440] flex items-center gap-1.5">
              <BookOpenCheck className="w-4 h-4 text-[#3B4FBF]" />
              My Lecture Plan (Lecture-by-Lecture Sheet)
            </h2>
            <p className="text-[11px] text-slate-500">
              View all planned lectures cleanly on one page with subtopic status, completion % &amp; planned dates.
            </p>
          </div>
        </div>

        <div className="flex flex-wrap items-center gap-2">
          {hasOwnedPlans && hasOtherPlans && (
            <div className="inline-flex rounded-[4px] border border-slate-200 bg-[#F6F8FA] p-0.5 text-[11px]">
              <button
                type="button"
                onClick={() => setScopeFilter("MINE")}
                className={`px-2.5 py-1 rounded-[3px] font-bold ${
                  scopeFilter === "MINE"
                    ? "bg-[#010440] text-white"
                    : "text-slate-600 hover:text-[#010440]"
                }`}
              >
                My Plans
              </button>
              <button
                type="button"
                onClick={() => setScopeFilter("ALL")}
                className={`px-2.5 py-1 rounded-[3px] font-bold ${
                  scopeFilter === "ALL"
                    ? "bg-[#010440] text-white"
                    : "text-slate-600 hover:text-[#010440]"
                }`}
              >
                All Wing ({plans.length})
              </button>
            </div>
          )}

          {plans.length > 0 && (
            <button
              type="button"
              onClick={() => openRevisionModal(activePlan?.id || plans[0].id)}
              className="inline-flex items-center gap-1 px-3 py-1.5 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile"
            >
              <Plus className="w-3.5 h-3.5" />
              Request Extra Session{requests.length > 0 ? ` (${requests.length})` : ""}
            </button>
          )}
        </div>
      </div>

      {visiblePlans.length === 0 ? (
        <div className="card-clean rounded-xl p-10 bg-white text-center text-xs text-slate-500">
          Academy Head has not published an active Master Lecture Plan for you yet.
        </div>
      ) : (
        <>
          {/* Clean Batch / Plan Selector Pills */}
          {visiblePlans.length > 1 && (
            <div className="flex flex-wrap gap-2">
              {visiblePlans.map((p) => {
                const isSel = activePlan?.id === p.id;
                return (
                  <button
                    key={p.id}
                    type="button"
                    onClick={() => setSelectedPlanId(p.id)}
                    className={`px-3 py-2 rounded-[6px] border text-left text-xs transition-all ${
                      isSel
                        ? "bg-[#010440] border-[#010440] text-white shadow-sm"
                        : "bg-white border-slate-200 text-[#010440] hover:border-[#3B4FBF]"
                    }`}
                  >
                    <div className="font-bold">
                      {p.batch_display} · {p.subject}
                    </div>
                    <div className={`text-[10px] font-mono ${isSel ? "text-[#CCD3D9]" : "text-slate-500"}`}>
                      {p.completed_lectures ?? 0}/{p.total_lectures} done · {p.title}
                    </div>
                  </button>
                );
              })}
            </div>
          )}

          {activePlan && (
            <div className="card-clean rounded-xl bg-white overflow-hidden">
              {/* Plan Summary Header */}
              <div className="px-4 py-3 bg-[#010440] text-white flex flex-wrap items-center justify-between gap-3">
                <div className="space-y-0.5">
                  <div className="text-sm font-bold">
                    {activePlan.batch_display} · {activePlan.subject} — {activePlan.title}
                  </div>
                  <div className="text-[11px] text-[#CCD3D9] font-mono">
                    Start: {activePlan.start_date}
                    {activePlan.target_end_date ? ` · Target End: ${activePlan.target_end_date}` : ""}
                    {activePlan.forecast_end_date ? ` · Forecast: ${activePlan.forecast_end_date}` : ""}
                    {activePlan.owner_faculty_code ? ` · Faculty: ${activePlan.owner_faculty_code}` : ""}
                  </div>
                </div>
                <div className="flex flex-wrap items-center gap-2">
                  <div className="px-3 py-1 rounded-[4px] bg-white/10 text-xs font-mono font-bold">
                    {counts.completed}/{counts.all} Lectures ({overallPct}%)
                  </div>
                  {(activePlan.flagged_lectures ?? 0) > 0 && (
                    <div className="px-2.5 py-1 rounded-[4px] bg-rose-100 text-rose-800 text-[11px] font-bold">
                      {activePlan.flagged_lectures} Flagged
                    </div>
                  )}
                </div>
              </div>

              {/* Filter & Search Bar */}
              <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 flex flex-wrap items-center justify-between gap-2">
                <div className="flex flex-wrap items-center gap-1.5 text-[11px]">
                  {(
                    [
                      ["ALL", `All (${counts.all})`],
                      ["IN_PROGRESS", `Running (${counts.running})`],
                      ["PENDING", `Pending (${counts.pending})`],
                      ["COMPLETED", `Completed (${counts.completed})`],
                    ] as const
                  ).map(([key, label]) => (
                    <button
                      key={key}
                      type="button"
                      onClick={() => setStatusFilter(key)}
                      className={`px-2.5 py-1 rounded-[4px] border font-bold ${
                        statusFilter === key
                          ? "bg-[#3B4FBF] border-[#3B4FBF] text-white"
                          : "bg-white border-slate-200 text-slate-700 hover:border-[#3B4FBF]"
                      }`}
                    >
                      {label}
                    </button>
                  ))}
                </div>
                <div className="relative min-w-[200px]">
                  <Search className="w-3.5 h-3.5 text-slate-400 absolute left-2.5 top-1/2 -translate-y-1/2" />
                  <input
                    type="text"
                    value={searchTerm}
                    onChange={(e) => setSearchTerm(e.target.value)}
                    placeholder="Search L#, topic, subtopic..."
                    className="w-full pl-8 pr-2.5 py-1 text-xs rounded-[4px] border border-slate-200 bg-white focus:border-[#3B4FBF] outline-none"
                  />
                </div>
              </div>

              {/* Full-Page Lecture Table (Desktop) */}
              <div className="hidden md:block overflow-x-auto ocs-scroll">
                <table className="w-full text-xs text-left tabular-nums">
                  <thead className="bg-[#F6F8FA] text-[#010440] border-b border-slate-200 text-[11px]">
                    <tr className="whitespace-nowrap">
                      <th className="px-3 py-2">Lect</th>
                      <th className="px-3 py-2">Planned Date</th>
                      <th className="px-3 py-2">Topic &amp; Subtopics Status</th>
                      <th className="px-3 py-2">Completion</th>
                      <th className="px-3 py-2">Classes &amp; Time</th>
                      <th className="px-3 py-2 text-right">Action</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {filteredLectures.map((l) => {
                      const pct = l.completion_pct ?? (l.status === "COMPLETED" ? 100 : 0);
                      const isDone = l.status === "COMPLETED" || pct >= 100;
                      const isRunning = !isDone && (l.status === "IN_PROGRESS" || pct > 0);
                      const leaves = getLectureLeafPaths({
                        id: l.id,
                        lecture_no: l.lecture_no,
                        lecture_name: l.lecture_name,
                        topic_name: l.topic_name,
                        subtopic: l.subtopic,
                        topics: l.topics,
                      });
                      const coveredSet = new Set(l.covered_topic_paths || []);

                      return (
                        <tr
                          key={l.id}
                          className={`align-top hover:bg-[#F6F8FA]/80 ${
                            isRunning ? "bg-[#EEF2FF]/35" : ""
                          }`}
                        >
                          <td className="px-3 py-2.5 whitespace-nowrap">
                            <span className="inline-flex items-center px-2 py-0.5 rounded-[4px] bg-[#010440] text-white font-mono font-bold text-[11px]">
                              L{l.lecture_no}
                            </span>
                            <div className="text-[10px] font-mono text-slate-500 mt-0.5">
                              Wk {l.week_no ?? 1}
                            </div>
                          </td>

                          <td className="px-3 py-2.5 whitespace-nowrap text-[11px] font-mono text-slate-700">
                            <div>
                              {l.planned_start_date
                                ? l.planned_end_date && l.planned_end_date !== l.planned_start_date
                                  ? `${l.planned_start_date} → ${l.planned_end_date}`
                                  : l.planned_start_date
                                : "—"}
                            </div>
                            {l.actual_start_date && (
                              <div className="text-[10px] text-[#3B4FBF] mt-0.5">
                                Taken: {l.actual_start_date}
                                {l.actual_end_date && l.actual_end_date !== l.actual_start_date
                                  ? `..${l.actual_end_date}`
                                  : ""}
                              </div>
                            )}
                          </td>

                          <td className="px-3 py-2.5 min-w-[260px]">
                            <div className="font-bold text-[#010440] text-xs">
                              {l.lecture_name || l.topic_name}
                            </div>
                            {l.lecture_name && l.topic_name && l.lecture_name !== l.topic_name && (
                              <div className="text-[11px] text-slate-600">{l.topic_name}</div>
                            )}
                            {leaves.length > 0 ? (
                              <div className="flex flex-wrap gap-1 mt-1.5">
                                {leaves.map((leaf) => {
                                  const leafDone = isDone || coveredSet.has(leaf);
                                  const short = leaf.split(" → ").pop() || leaf;
                                  return (
                                    <span
                                      key={leaf}
                                      title={leaf}
                                      className={`inline-flex items-center gap-1 px-1.5 py-0.5 rounded-[4px] border text-[10px] font-medium ${
                                        leafDone
                                          ? "bg-[#99A637]/20 border-[#99A637] text-[#495113]"
                                          : isRunning
                                            ? "bg-amber-50 border-amber-300 text-amber-950"
                                            : "bg-white border-slate-200 text-slate-600"
                                      }`}
                                    >
                                      {leafDone ? (
                                        <Check className="w-2.5 h-2.5 shrink-0" />
                                      ) : (
                                        <Clock className="w-2.5 h-2.5 shrink-0 text-slate-400" />
                                      )}
                                      {short}
                                    </span>
                                  );
                                })}
                              </div>
                            ) : (
                              l.subtopic && (
                                <div className="text-[11px] text-slate-500 mt-0.5">{l.subtopic}</div>
                              )
                            )}
                          </td>

                          <td className="px-3 py-2.5 min-w-[155px]">
                            <div className="flex items-center justify-between gap-2 text-[10px] font-bold mb-1">
                              <span
                                className={
                                  isDone
                                    ? "text-[#495113]"
                                    : isRunning
                                      ? "text-[#3B4FBF]"
                                      : "text-slate-500"
                                }
                              >
                                {isDone ? "✓ Completed" : isRunning ? "● Running" : "Pending"}
                              </span>
                              <span className="font-mono">{pct}%</span>
                            </div>
                            <div className="h-2 w-full rounded-full bg-slate-100 overflow-hidden">
                              <div
                                className={`h-full transition-all ${
                                  isDone
                                    ? "bg-[#99A637]"
                                    : isRunning
                                      ? "bg-[#3B4FBF]"
                                      : "bg-slate-200"
                                }`}
                                style={{ width: `${Math.max(isDone || isRunning ? 6 : 0, pct)}%` }}
                              />
                            </div>
                            {l.remaining_subtopic && !isDone && (
                              <div className="text-[10px] text-amber-900 mt-1">
                                Left: {l.remaining_subtopic}
                              </div>
                            )}
                          </td>

                          <td className="px-3 py-2.5 whitespace-nowrap text-[11px] font-mono">
                            <div className="text-[#010440] font-semibold">
                              {l.actual_sessions_count ?? 0}/{l.planned_sessions ?? 1} cls
                            </div>
                            <div className="text-slate-500">
                              {l.actual_minutes_spent ?? 0}/{l.planned_minutes ?? 80}m
                            </div>
                            {l.flag_reason && (
                              <div className="text-[10px] font-sans font-bold text-rose-700 mt-0.5">
                                {l.flag_reason}
                              </div>
                            )}
                          </td>

                          <td className="px-3 py-2.5 text-right whitespace-nowrap">
                            {!isDone && (
                              <button
                                type="button"
                                onClick={() => openRevisionModal(activePlan.id, l.id)}
                                className="px-2 py-1 rounded-[4px] border border-slate-200 hover:border-[#3B4FBF] bg-white text-[10px] font-semibold text-[#3B4FBF]"
                              >
                                + Extra Class
                              </button>
                            )}
                          </td>
                        </tr>
                      );
                    })}
                  </tbody>
                </table>
              </div>

              {/* Mobile Lecture Cards */}
              <div className="md:hidden divide-y divide-slate-100">
                {filteredLectures.map((l) => {
                  const pct = l.completion_pct ?? (l.status === "COMPLETED" ? 100 : 0);
                  const isDone = l.status === "COMPLETED" || pct >= 100;
                  const isRunning = !isDone && (l.status === "IN_PROGRESS" || pct > 0);
                  const leaves = getLectureLeafPaths({
                    id: l.id,
                    lecture_no: l.lecture_no,
                    lecture_name: l.lecture_name,
                    topic_name: l.topic_name,
                    subtopic: l.subtopic,
                    topics: l.topics,
                  });
                  const coveredSet = new Set(l.covered_topic_paths || []);

                  return (
                    <div key={`mob-${l.id}`} className="p-3.5 space-y-2 text-xs">
                      <div className="flex items-start justify-between gap-2">
                        <div>
                          <span className="inline-flex px-1.5 py-0.5 rounded-[4px] bg-[#010440] text-white font-mono font-bold text-[10px] mr-1.5">
                            L{l.lecture_no} · W{l.week_no ?? 1}
                          </span>
                          <strong className="text-[#010440]">{l.lecture_name || l.topic_name}</strong>
                        </div>
                        <span
                          className={`px-2 py-0.5 rounded-[4px] border text-[10px] font-bold shrink-0 ${
                            isDone
                              ? "bg-[#99A637]/20 border-[#99A637] text-[#495113]"
                              : isRunning
                                ? "bg-[#EEF2FF] border-[#3B4FBF] text-[#3B4FBF]"
                                : "bg-slate-50 border-slate-200 text-slate-500"
                          }`}
                        >
                          {isDone ? "100% Done" : isRunning ? `${pct}% Running` : "Pending"}
                        </span>
                      </div>

                      <div className="h-1.5 w-full rounded-full bg-slate-100 overflow-hidden">
                        <div
                          className={isDone ? "h-full bg-[#99A637]" : isRunning ? "h-full bg-[#3B4FBF]" : "h-full bg-slate-200"}
                          style={{ width: `${Math.max(isDone || isRunning ? 6 : 0, pct)}%` }}
                        />
                      </div>

                      {leaves.length > 0 && (
                        <div className="flex flex-wrap gap-1">
                          {leaves.map((leaf) => {
                            const leafDone = isDone || coveredSet.has(leaf);
                            const short = leaf.split(" → ").pop() || leaf;
                            return (
                              <span
                                key={leaf}
                                className={`px-1.5 py-0.5 rounded-[4px] border text-[10px] ${
                                  leafDone
                                    ? "bg-[#99A637]/20 border-[#99A637] text-[#495113]"
                                    : "bg-white border-slate-200 text-slate-600"
                                }`}
                              >
                                {leafDone ? "✓ " : "○ "}
                                {short}
                              </span>
                            );
                          })}
                        </div>
                      )}

                      <div className="flex items-center justify-between text-[10px] font-mono text-slate-500">
                        <span>
                          Plan: {l.planned_start_date || "—"} · {l.actual_minutes_spent ?? 0}/{l.planned_minutes ?? 80}m
                        </span>
                        {!isDone && (
                          <button
                            type="button"
                            onClick={() => openRevisionModal(activePlan.id, l.id)}
                            className="font-sans font-bold text-[#3B4FBF]"
                          >
                            + Extra Class
                          </button>
                        )}
                      </div>
                    </div>
                  );
                })}
              </div>
            </div>
          )}
        </>
      )}

      {/* Clean On-Demand Revision Request Drawer */}
      <SideDrawer
        open={reqDrawerOpen}
        onClose={() => setReqDrawerOpen(false)}
        title="Request Extra Class / Revision"
        subtitle="Send request to Academic Head if a topic needs extra time or classes."
        widthClass="max-w-md"
      >
        <form onSubmit={handleFormSubmit} className="space-y-3 text-xs">
          <label className="block space-y-1">
            <span className="text-[11px] font-bold text-[#010440]">Master Plan</span>
            <select
              required
              value={reqPlanId || activePlan?.id || 0}
              onChange={(e) => {
                setReqPlanId(Number(e.target.value));
                setReqLecId("");
              }}
              className="w-full px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white"
            >
              {plans.map((p) => (
                <option key={p.id} value={p.id}>
                  {p.batch_display} · {p.subject} — {p.title}
                </option>
              ))}
            </select>
          </label>
          <label className="block space-y-1">
            <span className="text-[11px] font-bold text-[#010440]">Specific Lecture (Optional)</span>
            <select
              value={reqLecId}
              onChange={(e) => setReqLecId(e.target.value)}
              className="w-full px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white"
            >
              <option value="">Entire plan</option>
              {(plans.find((p) => p.id === (reqPlanId || activePlan?.id))?.lectures || []).map((l) => (
                <option key={l.id} value={l.id}>
                  L{l.lecture_no} · {l.topic_name} ({l.status || "PENDING"})
                </option>
              ))}
            </select>
          </label>
          <div className="grid grid-cols-2 gap-2">
            <select
              value={reqType}
              onChange={(e) =>
                setReqType(e.target.value as "EXTENSION" | "REORDER" | "PACE_ADJUST" | "OTHER")
              }
              className="px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white"
            >
              <option value="EXTENSION">Extra Class Needed</option>
              <option value="PACE_ADJUST">Pace Adjustment</option>
              <option value="REORDER">Reorder Topics</option>
              <option value="OTHER">Other</option>
            </select>
            <input
              type="number"
              min={1}
              max={20}
              value={reqExtraSessions}
              onChange={(e) => setReqExtraSessions(e.target.value)}
              placeholder="Extra classes"
              className="px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white font-mono"
            />
          </div>
          <textarea
            required
            rows={3}
            value={reqReason}
            onChange={(e) => setReqReason(e.target.value)}
            placeholder="Reason (e.g. numerical doubts required 1 more class)..."
            className="w-full px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white"
          />
          <button
            type="submit"
            disabled={savingRequest}
            className="w-full px-3 py-2 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white font-bold disabled:opacity-60"
          >
            {savingRequest ? "Sending..." : "Submit Request"}
          </button>

          {requests.length > 0 && (
            <div className="pt-3 border-t border-slate-200 space-y-1.5">
              <div className="text-[11px] font-bold text-[#010440]">
                Recent Requests ({requests.length})
              </div>
              {requests.slice(0, 6).map((rq) => (
                <div
                  key={rq.id}
                  className="p-2 rounded-[4px] border border-slate-200 bg-[#F6F8FA] flex items-center justify-between gap-2 text-[11px]"
                >
                  <div className="min-w-0">
                    <div className="font-semibold truncate">
                      {rq.plan_label}
                      {rq.lecture_label ? ` · ${rq.lecture_label}` : ""}
                    </div>
                    <div className="text-slate-500 truncate">{rq.reason}</div>
                  </div>
                  <span className="px-1.5 py-0.5 rounded border text-[10px] font-bold shrink-0 bg-white">
                    {rq.status}
                  </span>
                </div>
              ))}
            </div>
          )}
        </form>
      </SideDrawer>
    </div>
  );
}
