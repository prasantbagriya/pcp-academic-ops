"use client";

import { useMemo, useState } from "react";
import { ArrowLeft, BookOpenCheck, Plus, Search } from "lucide-react";
import { InfoHint } from "@/components/InfoHint";
import { SideDrawer } from "@/components/SideDrawer";
import { SessionHistoryStrip, TopicProgressList } from "@/components/TopicProgressList";
import { type DspTopicNode } from "@/lib/dspTopics";
import type { DspSessionHistoryItem } from "@/lib/types";

export interface TeacherPlanLectureRow {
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
  class_label?: string | null;
  master_plan_id?: number | null;
  master_plan_title?: string | null;
  subject: string;
  title: string;
  default_minutes_per_lecture?: number;
  start_date: string;
  target_end_date?: string | null;
  forecast_end_date?: string | null;
  total_lectures: number;
  completed_lectures?: number;
  all_lectures_completed?: boolean;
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
  headerTitle,
  headerSubtitle,
  backLabel,
  hideBackButton = false,
  canRequestRevision = true,
  emptyText,
  extraHeaderActions,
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
  headerTitle?: string;
  headerSubtitle?: string;
  backLabel?: string;
  hideBackButton?: boolean;
  canRequestRevision?: boolean;
  emptyText?: string;
  extraHeaderActions?: React.ReactNode;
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
    lectures.length > 0
      ? Math.round(
          lectures.reduce((acc, l) => acc + (l.completion_pct ?? (l.status === "COMPLETED" ? 100 : 0)), 0) /
            lectures.length
        )
      : 0;

  const groupedByWeek = useMemo(() => {
    const m = new Map<number, TeacherPlanLectureRow[]>();
    for (const l of filteredLectures) {
      const wk = l.week_no ?? 1;
      const list = m.get(wk) || [];
      list.push(l);
      m.set(wk, list);
    }
    return Array.from(m.entries()).sort((a, b) => a[0] - b[0]);
  }, [filteredLectures]);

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
          {!hideBackButton && (
            <button
              type="button"
              onClick={onBack}
              className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-slate-300 bg-[#F6F8FA] hover:bg-white text-xs font-bold text-[#010440] btn-tactile"
            >
              <ArrowLeft className="w-3.5 h-3.5" />
              {backLabel || "Back to Faculty Home"}
            </button>
          )}
          <div>
            <h2 className="text-sm font-bold text-[#010440] flex items-center gap-1.5">
              <BookOpenCheck className="w-4 h-4 text-[#3B4FBF]" />
              {headerTitle || "My Lecture Plan"}
              <InfoHint
                title="Lecture Plan"
                text={
                  headerSubtitle ||
                  "Shows all planned lectures on one page with topic progress, completion %, and planned dates."
                }
              />
            </h2>
          </div>
        </div>

        <div className="flex flex-wrap items-center gap-2">
          {extraHeaderActions}
          {hasOwnedPlans && hasOtherPlans && (
            <div className="inline-flex rounded-lg border border-slate-200 bg-[#F6F8FA] p-0.5 text-[11px]">
              <button
                type="button"
                onClick={() => setScopeFilter("MINE")}
                className={`px-2.5 py-1 rounded-md font-bold ${
                  scopeFilter === "MINE"
                    ? "bg-[#3B4FBF]/[0.10] text-[#010440]"
                    : "text-slate-600 hover:text-[#010440]"
                }`}
              >
                My Plans
              </button>
              <button
                type="button"
                onClick={() => setScopeFilter("ALL")}
                className={`px-2.5 py-1 rounded-md font-bold ${
                  scopeFilter === "ALL"
                    ? "bg-[#3B4FBF]/[0.10] text-[#010440]"
                    : "text-slate-600 hover:text-[#010440]"
                }`}
              >
                All Wing ({plans.length})
              </button>
            </div>
          )}

          {canRequestRevision && plans.length > 0 && (
            <button
              type="button"
              onClick={() => openRevisionModal(activePlan?.id || plans[0].id)}
              className="inline-flex items-center gap-1 px-3 py-1.5 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile"
            >
              <Plus className="w-3.5 h-3.5" />
              Request Extra Session{requests.length > 0 ? ` (${requests.length})` : ""}
            </button>
          )}
        </div>
      </div>

      {visiblePlans.length === 0 ? (
        <div className="card-clean rounded-xl p-10 bg-white text-center text-xs text-slate-500">
          {emptyText || "Academy Head has not published an active Master Lecture Plan for you yet."}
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
                    className={`px-3.5 py-2 rounded-xl border-[0.5px] text-left text-xs transition-colors ${
                      isSel
                        ? "bg-[#3B4FBF]/[0.09] border-[#3B4FBF]/40 text-[#010440]"
                        : "bg-white border-[#CCD3D9]/65 text-[#010440] hover:border-[#3B4FBF]/35 hover:bg-[#F6F8FA]"
                    }`}
                  >
                    <div className="font-semibold">
                      {p.batch_display} · {p.subject}
                    </div>
                    <div className={`text-[10.5px] tabular-nums ${isSel ? "text-[#3B4FBF]" : "text-slate-500"}`}>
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
                  <div className="text-sm font-bold flex flex-wrap items-center gap-2">
                    <span>
                      {activePlan.batch_display} · {activePlan.subject} — {activePlan.title}
                    </span>
                    {activePlan.class_label && (
                      <span className="px-1.5 py-0.5 rounded-lg bg-white/15 text-[10px] font-semibold text-white">
                        {activePlan.class_label}
                      </span>
                    )}
                    {activePlan.master_plan_id && (
                      <span className="px-1.5 py-0.5 rounded-lg bg-[#99A637]/30 border border-[#99A637]/70 text-[10px] font-semibold text-white">
                        Linked Master Plan
                      </span>
                    )}
                  </div>
                  <div className="text-[11px] text-[#CCD3D9] tabular-nums">
                    Start: {activePlan.start_date}
                    {activePlan.target_end_date ? ` · Target End: ${activePlan.target_end_date}` : ""}
                    {activePlan.forecast_end_date ? ` · Forecast: ${activePlan.forecast_end_date}` : ""}
                    {activePlan.owner_faculty_code ? ` · Faculty: ${activePlan.owner_faculty_code}` : ""}
                  </div>
                </div>
                <div className="flex flex-wrap items-center gap-2">
                  <div className="px-3 py-1 rounded-lg bg-white/10 text-xs tabular-nums font-bold">
                    {counts.completed}/{counts.all} Lectures ({overallPct}%)
                  </div>
                  {(activePlan.all_lectures_completed || (counts.all > 0 && counts.completed >= counts.all)) && (
                    <div className="px-2.5 py-1 rounded-lg bg-[#99A637] text-[#010440] text-[11px] font-bold">
                      ✓ Plan Complete — Next Plan Ready
                    </div>
                  )}
                  {(activePlan.flagged_lectures ?? 0) > 0 && (
                    <div className="px-2.5 py-1 rounded-lg bg-rose-100 text-rose-800 text-[11px] font-bold">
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
                      className={`px-2.5 py-1 rounded-lg border font-bold ${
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
                    className="w-full pl-8 pr-2.5 py-1 text-xs rounded-lg border border-slate-200 bg-white focus:border-[#3B4FBF] outline-none"
                  />
                </div>
              </div>

              {/* Week-by-Week Lecture Cards (Matches Admin Governance View Identically) */}
              <div className="p-4 space-y-4">
                {groupedByWeek.length === 0 ? (
                  <div className="py-8 text-center text-xs text-slate-500 border border-slate-200 rounded-lg">
                    No lectures match this filter or search.
                  </div>
                ) : (
                  groupedByWeek.map(([weekNo, wkLecs]) => {
                    const wkDone = wkLecs.filter(
                      (l) => l.status === "COMPLETED" || (l.completion_pct ?? 0) >= 100
                    ).length;
                    const wkPct = Math.round(
                      wkLecs.reduce(
                        (a, l) => a + (l.completion_pct ?? (l.status === "COMPLETED" ? 100 : 0)),
                        0
                      ) / Math.max(1, wkLecs.length)
                    );
                    return (
                      <div key={weekNo} className="space-y-2.5">
                        <div className="px-3.5 py-2.5 rounded-xl bg-[#F1F4F7] text-[#010440] flex flex-wrap items-center justify-between gap-2 text-xs">
                          <span className="font-semibold">Week {weekNo}</span>
                          <span className="tabular-nums text-[11px] font-medium text-slate-600">
                            {wkDone}/{wkLecs.length} Lectures Done · {wkPct}%
                          </span>
                        </div>

                        {wkLecs.map((l) => {
                          const pct = l.completion_pct ?? (l.status === "COMPLETED" ? 100 : 0);
                          const isDone = l.status === "COMPLETED" || pct >= 100;
                          const isRunning = !isDone && (l.status === "IN_PROGRESS" || pct > 0);
                          const nodeFilter =
                            statusFilter === "COMPLETED"
                              ? "DONE"
                              : statusFilter === "IN_PROGRESS"
                                ? "RUNNING"
                                : statusFilter === "PENDING"
                                  ? "PENDING"
                                  : "ALL";

                          return (
                            <div
                              key={l.id}
                              className="p-3.5 rounded-lg border border-slate-200 bg-[#F6F8FA]/50 space-y-2.5 text-xs"
                            >
                              <div className="flex flex-wrap items-start justify-between gap-2">
                                <div className="min-w-0">
                                  <div className="flex flex-wrap items-center gap-2">
                                    <span className="inline-flex px-2 py-0.5 rounded-lg bg-[#010440] text-white tabular-nums font-bold text-[10px]">
                                      L{l.lecture_no}
                                    </span>
                                    <strong className="text-[#010440]">
                                      {l.lecture_name || l.topic_name}
                                    </strong>
                                  </div>
                                  <div className="text-[11px] tabular-nums text-slate-500 mt-1">
                                    Planned:{" "}
                                    {l.planned_start_date
                                      ? l.planned_end_date && l.planned_end_date !== l.planned_start_date
                                        ? `${l.planned_start_date} → ${l.planned_end_date}`
                                        : l.planned_start_date
                                      : "—"}
                                    {` · Classes: ${l.actual_sessions_count ?? 0}/${l.planned_sessions ?? 1}`}
                                    {` · Time: ${l.actual_minutes_spent ?? 0}/${l.planned_minutes ?? activePlan.default_minutes_per_lecture ?? 80}m`}
                                    {l.actual_start_date ? ` · Taken: ${l.actual_start_date}` : ""}
                                  </div>
                                </div>

                                <div className="flex items-center gap-2 shrink-0">
                                  <span
                                    className={`px-2 py-0.5 rounded-lg border tabular-nums text-[11px] font-bold ${
                                      isDone
                                        ? "bg-[#99A637]/20 border-[#99A637] text-[#495113]"
                                        : isRunning
                                          ? "bg-[#EEF2FF] border-[#3B4FBF]/40 text-[#3B4FBF]"
                                          : "bg-white border-slate-200 text-slate-500"
                                    }`}
                                  >
                                    {isDone ? "100% Done" : isRunning ? `${pct}% Running` : "Pending"}
                                  </span>
                                  {canRequestRevision && !isDone && (
                                    <button
                                      type="button"
                                      onClick={() => openRevisionModal(activePlan.id, l.id)}
                                      className="px-2 py-1 rounded-lg border border-slate-200 hover:border-[#3B4FBF] bg-white text-[10px] font-semibold text-[#3B4FBF]"
                                    >
                                      + Extra Class
                                    </button>
                                  )}
                                </div>
                              </div>

                              <div className="h-2 w-full rounded-full bg-white border border-slate-200/80 overflow-hidden">
                                <div
                                  className={
                                    isDone
                                      ? "h-full bg-[#99A637]"
                                      : isRunning
                                        ? "h-full bg-[#3B4FBF]"
                                        : "h-full bg-slate-200"
                                  }
                                  style={{ width: `${pct > 0 ? Math.max(6, pct) : 0}%` }}
                                />
                              </div>

                              <TopicProgressList lecture={l} filter={nodeFilter} />

                              {(l.session_history || []).length > 0 && (
                                <div className="pt-1">
                                  <SessionHistoryStrip
                                    history={l.session_history}
                                    plannedMinutes={l.planned_minutes}
                                  />
                                </div>
                              )}

                              {(l.actual_minutes_spent ?? 0) > (l.planned_minutes ?? activePlan.default_minutes_per_lecture ?? 80) && (
                                <div className="text-[11px] font-bold text-rose-700">
                                  Extra Time Taken: +{(l.actual_minutes_spent ?? 0) - (l.planned_minutes ?? activePlan.default_minutes_per_lecture ?? 80)}m over plan ({l.actual_minutes_spent}m / {l.planned_minutes ?? activePlan.default_minutes_per_lecture ?? 80}m)
                                </div>
                              )}

                              {l.remaining_subtopic && !isDone && (
                                <div className="px-2.5 py-1.5 rounded-lg bg-amber-50 border border-amber-200 text-[11px] text-amber-950">
                                  <strong>Remaining for Next Class:</strong> {l.remaining_subtopic}
                                </div>
                              )}
                              {l.flag_reason && (
                                <div className="text-[11px] font-bold text-rose-700">
                                  {l.flag_reason}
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
              className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white"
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
              className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white"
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
              className="px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white"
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
              className="px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white tabular-nums"
            />
          </div>
          <textarea
            required
            rows={3}
            value={reqReason}
            onChange={(e) => setReqReason(e.target.value)}
            placeholder="Reason (e.g. numerical doubts required 1 more class)..."
            className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white"
          />
          <button
            type="submit"
            disabled={savingRequest}
            className="w-full px-3 py-2 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white font-bold disabled:opacity-60"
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
                  className="p-2 rounded-lg border border-slate-200 bg-[#F6F8FA] flex items-center justify-between gap-2 text-[11px]"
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
