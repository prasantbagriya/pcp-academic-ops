"use client";

import { useCallback, useEffect, useState } from "react";
import { CheckCircle2, Flag, Lock, Plus, Search } from "lucide-react";
import { AppShell } from "@/components/AppShell";
import { LoadingState } from "@/components/LoadingState";
import { SideDrawer } from "@/components/SideDrawer";
import { apiRequest } from "@/lib/api";
import { clampMaxDateYmd, getTodayIstYmd } from "@/lib/dateIst";
import { userHasPermission, useAuthGuard } from "@/lib/useAuthGuard";
import type { DprTaskItem, ResolutionWindowMeta, TeacherResolutionItem } from "@/lib/types";

export default function ResolutionsPage() {
  const { user, loading } = useAuthGuard({
    permissions: ["resolutions_self", "resolutions_approval"],
  });

  const canApprove = userHasPermission(user, "resolutions_approval");
  const canSubmitSelf = user?.role === "TEACHER" && userHasPermission(user, "resolutions_self");
  const todayIst = getTodayIstYmd();

  // Teacher own submissions state
  const [date, setDate] = useState(() => getTodayIstYmd());
  const [windowMeta, setWindowMeta] = useState<ResolutionWindowMeta | null>(null);
  const [tasks, setTasks] = useState<DprTaskItem[]>([]);
  const [teacherResolutions, setTeacherResolutions] = useState<TeacherResolutionItem[]>([]);

  // Admin approval queue state
  const [adminStatus, setAdminStatus] = useState("ALL");
  const [adminResolutions, setAdminResolutions] = useState<TeacherResolutionItem[]>([]);
  const [search, setSearch] = useState("");
  const [busy, setBusy] = useState(true);
  const [banner, setBanner] = useState<{ type: "ok" | "err"; text: string } | null>(null);

  // Admin Review Side Drawer
  const [reviewObj, setReviewObj] = useState<TeacherResolutionItem | null>(null);
  const [decision, setDecision] = useState<"APPROVE" | "REJECT">("APPROVE");
  const [adjStatus, setAdjStatus] = useState("HELD");
  const [adjIn, setAdjIn] = useState("");
  const [adjOut, setAdjOut] = useState("");
  const [adjNote, setAdjNote] = useState("");
  const [resolveErr, setResolveErr] = useState<string | null>(null);
  const [resolveBusy, setResolveBusy] = useState(false);

  // Teacher Submit Side Drawer
  const [submitDrawerOpen, setSubmitDrawerOpen] = useState(false);
  const [selectedTaskId, setSelectedTaskId] = useState<string>("");
  const [resType, setResType] = useState<
    "TIMING_ERROR" | "SCHEDULE_ERROR" | "STATUS_ERROR" | "CREDIT_DISPUTE"
  >("TIMING_ERROR");
  const [reqStatus, setReqStatus] = useState("HELD");
  const [reqInTime, setReqInTime] = useState("");
  const [reqOutTime, setReqOutTime] = useState("");
  const [resReason, setResReason] = useState("");
  const [resSubmitting, setResSubmitting] = useState(false);
  const [resSubmitErr, setResSubmitErr] = useState<string | null>(null);
  const [autoTaskId, setAutoTaskId] = useState<number>(0);

  useEffect(() => {
    if (typeof window === "undefined") return;
    const sp = new URLSearchParams(window.location.search);
    const tDate = sp.get("date");
    const tId = Number(sp.get("task") || 0);
    if (tDate && /^\d{4}-\d{2}-\d{2}$/.test(tDate)) {
      Promise.resolve().then(() => setDate(tDate));
    }
    if (tId > 0) {
      Promise.resolve().then(() => setAutoTaskId(tId));
    }
  }, []);

  useEffect(() => {
    if (!autoTaskId || tasks.length === 0) return;
    const match = tasks.find((t) => t.id === autoTaskId);
    if (!match) return;
    Promise.resolve().then(() => {
      setSelectedTaskId(String(match.id));
      setResType(match.monitoring_log ? "TIMING_ERROR" : "SCHEDULE_ERROR");
      setResReason("");
      setReqStatus(match.monitoring_log?.status || "HELD");
      setReqInTime(match.monitoring_log?.actual_in_time || match.start_time);
      setReqOutTime(match.monitoring_log?.actual_out_time || match.end_time);
      setSubmitDrawerOpen(true);
      setAutoTaskId(0);
    });
  }, [autoTaskId, tasks]);

  const loadData = useCallback(async () => {
    if (!user) return;
    setBusy(true);
    try {
      if (canApprove) {
        const res = await apiRequest<{ success: boolean; data: TeacherResolutionItem[] }>(
          `/admin/resolutions?status=${encodeURIComponent(adminStatus)}`
        );
        setAdminResolutions(res.data || []);
      }
      if (canSubmitSelf) {
        const [schedRes, listRes] = await Promise.all([
          apiRequest<{
            success: boolean;
            data: { window: ResolutionWindowMeta; tasks: DprTaskItem[] };
          }>(`/teacher/schedule?date=${encodeURIComponent(date)}`),
          apiRequest<{ success: boolean; data: TeacherResolutionItem[] }>("/teacher/resolutions"),
        ]);
        setWindowMeta(schedRes.data.window);
        setTasks(schedRes.data.tasks || []);
        setTeacherResolutions(listRes.data || []);
      }
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to load resolutions.",
      });
    } finally {
      setBusy(false);
    }
  }, [user, canApprove, canSubmitSelf, adminStatus, date]);

  useEffect(() => {
    if (!user) return;
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) void loadData();
    });
    return () => {
      cancelled = true;
    };
  }, [user, loadData]);

  function openAdminReview(o: TeacherResolutionItem) {
    setReviewObj(o);
    setDecision("APPROVE");
    setAdjStatus(o.requested_status || o.current_log?.status || "HELD");
    setAdjIn(o.requested_in_time || o.current_log?.actual_in_time || "");
    setAdjOut(o.requested_out_time || o.current_log?.actual_out_time || "");
    setAdjNote("");
    setResolveErr(null);
  }

  async function submitDecision(e: React.FormEvent) {
    e.preventDefault();
    if (!reviewObj || resolveBusy) return;
    if (decision === "APPROVE" && adjIn && adjOut && adjOut <= adjIn) {
      setResolveErr("Verified Out time must be strictly after Verified In time.");
      return;
    }
    setResolveBusy(true);
    setResolveErr(null);
    try {
      const res = await apiRequest<{
        success: boolean;
        message: string;
        data?: { clash_warning?: { has_clash?: boolean } | null };
      }>(
        `/admin/resolutions/${reviewObj.id}/resolve`,
        {
          method: "POST",
          body: JSON.stringify({
            decision,
            adjusted_status: adjStatus || null,
            adjusted_in_time: adjIn || null,
            adjusted_out_time: adjOut || null,
            ah_resolution_note: adjNote,
          }),
        }
      );
      setReviewObj(null);
      setBanner({
        type: res.data?.clash_warning?.has_clash ? "err" : "ok",
        text: res.message,
      });
      await loadData();
    } catch (err) {
      setResolveErr(err instanceof Error ? err.message : "Resolution save failed.");
    } finally {
      setResolveBusy(false);
    }
  }

  async function submitTeacherResolution(e: React.FormEvent) {
    e.preventDefault();
    setResSubmitErr(null);
    if (reqInTime && reqOutTime && reqOutTime <= reqInTime) {
      setResSubmitErr("Actual Out time must be strictly after Actual In time.");
      return;
    }
    setResSubmitting(true);
    try {
      const res = await apiRequest<{ success: boolean; message: string }>("/teacher/resolutions", {
        method: "POST",
        body: JSON.stringify({
          dpr_task_id: selectedTaskId ? Number(selectedTaskId) : null,
          task_date: date,
          resolution_type: resType,
          reason_text: resReason.trim(),
          requested_status: reqStatus || null,
          requested_in_time: reqInTime || null,
          requested_out_time: reqOutTime || null,
        }),
      });
      setSubmitDrawerOpen(false);
      setResReason("");
      setResSubmitErr(null);
      setBanner({ type: "ok", text: res.message });
      await loadData();
    } catch (err) {
      setResSubmitErr(err instanceof Error ? err.message : "Failed to submit resolution request.");
    } finally {
      setResSubmitting(false);
    }
  }

  if (loading || !user) {
    return <LoadingState label="Loading Resolutions Center..." />;
  }

  const list = canApprove ? adminResolutions : teacherResolutions;
  const filteredList = list.filter((item) => {
    const q = search.trim().toLowerCase();
    if (!q) return true;
    return `${item.faculty_code || ""} ${item.faculty_name || ""} ${item.task_date} ${item.resolution_type} ${item.reason_text} ${item.status}`
      .toLowerCase()
      .includes(q);
  });

  return (
    <AppShell
      user={user}
      title={canApprove ? "Resolutions & Approval Center" : "My Schedule Resolutions"}
      subtitle={
        canApprove
          ? "Review teacher correction requests in side drawer and update attendance credits"
          : "Monday–Sunday correction requests (open through following Monday 11:59 PM IST)"
      }
      headerActions={
        canSubmitSelf ? (
          <div className="flex items-center gap-1.5 w-full sm:w-auto">
            <input
              type="date"
              max={!canApprove ? todayIst : undefined}
              value={date}
              onChange={(e) => setDate(canApprove ? e.target.value : clampMaxDateYmd(e.target.value, todayIst))}
              className="flex-1 sm:flex-none sm:w-auto px-2.5 py-1.5 text-xs border border-slate-200 rounded-[4px] bg-white tabular-nums"
            />
            {windowMeta?.can_submit_resolution && (
              <button
                type="button"
                onClick={() => {
                  const eligible = tasks.find((t) => t.can_raise_resolution);
                  setSelectedTaskId(eligible ? String(eligible.id) : "");
                  setReqInTime(eligible?.start_time || "");
                  setReqOutTime(eligible?.end_time || "");
                  setResSubmitErr(null);
                  setSubmitDrawerOpen(true);
                }}
                className="inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold whitespace-nowrap btn-tactile"
              >
                <Plus className="w-3.5 h-3.5" />
                Request Resolution
              </button>
            )}
          </div>
        ) : undefined
      }
    >
      <div className="w-full space-y-4">
        {banner && (
          <div
            role={banner.type === "err" ? "alert" : "status"}
            className={`px-3.5 py-2.5 rounded-[4px] border text-xs font-semibold ${
              banner.type === "ok"
                ? "bg-[#99A637]/15 border-[#99A637]/50 text-[#010440]"
                : "bg-rose-50 border-rose-200 text-rose-800"
            }`}
          >
            {banner.text}
          </div>
        )}

        {canSubmitSelf && windowMeta && (
          <div
            className={`card-clean rounded-md p-3 text-xs flex flex-wrap items-center justify-between gap-2 ${
              windowMeta.is_finalized ? "bg-rose-50 border-rose-200 text-rose-800" : "bg-[#99A637]/10 border-[#99A637]/40 text-[#010440]"
            }`}
          >
            <div className="flex items-center gap-2">
              {windowMeta.is_finalized ? (
                <Lock className="w-4 h-4 text-rose-600 shrink-0" />
              ) : (
                <CheckCircle2 className="w-4 h-4 text-[#99A637] shrink-0" />
              )}
              <span>
                Week <strong>{windowMeta.week_label}</strong> (Mon–Sun) ·{" "}
                {windowMeta.is_finalized
                  ? `Finalized & Locked (Cutoff passed: ${windowMeta.resolution_deadline_label})`
                  : `Open after slot completes until ${windowMeta.resolution_deadline_label}`}
              </span>
            </div>
          </div>
        )}

        {/* Filters */}
        <div className="card-clean rounded-md p-3 bg-white flex flex-col sm:flex-row sm:items-center justify-between gap-2.5">
          {canApprove ? (
            <div className="flex flex-wrap items-center justify-start gap-1.5">
              {[
                { id: "ALL", label: "All Requests" },
                { id: "PENDING_AH", label: "Pending Review" },
                { id: "CCTV_VERIFIED_APPROVED", label: "Approved" },
                { id: "CCTV_VERIFIED_REJECTED", label: "Rejected" },
              ].map((s) => (
                <button
                  key={s.id}
                  type="button"
                  onClick={() => setAdminStatus(s.id)}
                  className={`px-3 py-1.5 rounded-[4px] text-xs font-semibold border whitespace-nowrap shrink-0 btn-tactile ${
                    adminStatus === s.id
                      ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                      : "bg-[#F6F8FA] text-[#010440] border-slate-200 hover:border-[#3B4FBF]/45"
                  }`}
                >
                  {s.label}
                </button>
              ))}
            </div>
          ) : (
            <div className="text-xs font-bold text-[#010440] flex items-center gap-1.5">
              <Flag className="w-3.5 h-3.5 text-[#3B4FBF]" />
              Your Submitted Resolution Requests ({filteredList.length})
            </div>
          )}

          <div className="relative sm:w-72">
            <Search className="w-3.5 h-3.5 text-[#4B71BF] absolute left-2.5 top-2" />
            <input
              type="text"
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder="Search date, code, reason, status..."
              className="w-full pl-8 pr-3 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-[#F6F8FA] focus:bg-white focus:outline-none"
            />
          </div>
        </div>

        {/* Requests Table (Compact Horizontal-Scroll) */}
        {busy && filteredList.length === 0 ? (
          <LoadingState label="Loading resolution records..." compact />
        ) : filteredList.length === 0 ? (
          <div className="card-clean rounded-md p-8 text-center text-xs text-slate-500">
            No resolution requests match the selected filters.
          </div>
        ) : (
          <div className="card-clean rounded-md overflow-hidden bg-white">
            <div className="overflow-x-auto ocs-scroll">
              <table className="w-full min-w-[600px] lg:min-w-0 text-xs text-left tabular-nums">
                <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                  <tr>
                    <th className="px-3 py-2 whitespace-nowrap">Date &amp; Slot</th>
                    <th className="px-3 py-2 whitespace-nowrap">Faculty</th>
                    <th className="px-3 py-2 whitespace-nowrap">Category</th>
                    <th className="px-3 py-2 whitespace-nowrap">Reason &amp; Admin Note</th>
                    <th className="px-3 py-2 whitespace-nowrap">Status</th>
                    <th className="px-3 py-2 whitespace-nowrap text-right">Action</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[#CCD3D9]/60">
                  {filteredList.map((o) => {
                    const isApp = o.status === "CCTV_VERIFIED_APPROVED";
                    const isRej = o.status === "CCTV_VERIFIED_REJECTED";
                    return (
                      <tr key={o.id} className="hover:bg-[#F6F8FA]">
                        <td className="px-3 py-2 whitespace-nowrap">
                          <div className="font-mono font-semibold text-[#010440]">{o.task_date}</div>
                          {o.task_summary && (
                            <div className="text-[11px] text-slate-500 font-mono">
                              {o.task_summary.time} · {o.task_summary.room_no || "COMMON"}
                            </div>
                          )}
                        </td>
                        <td className="px-3 py-2">
                          <div className="cell-2line max-w-[170px]">
                            <span className="font-mono font-bold text-[#3B4FBF]">
                              {o.faculty_code}
                            </span>{" "}
                            {o.faculty_name}
                          </div>
                        </td>
                        <td className="px-3 py-2 whitespace-nowrap font-semibold text-[#010440]">
                          {o.resolution_type.replace(/_/g, " ")}
                        </td>
                        <td className="px-3 py-2">
                          <div className="cell-2line max-w-[280px] text-[#010440]">
                            {o.reason_text}
                            {o.ah_resolution_note ? ` — Note: ${o.ah_resolution_note}` : ""}
                          </div>
                        </td>
                        <td className="px-3 py-2 whitespace-nowrap">
                          <span
                            className={`px-2 py-0.5 rounded-[4px] border text-[10px] font-bold ${
                              isApp
                                ? "bg-[#99A637]/15 border-[#99A637]/50 text-[#010440]"
                                : isRej
                                ? "bg-rose-50 border-rose-200 text-rose-800"
                                : "bg-amber-50 border-amber-200 text-amber-900"
                            }`}
                          >
                            {o.status}
                          </span>
                        </td>
                        <td className="px-3 py-2 text-right whitespace-nowrap">
                          {canApprove && !o.is_finalized && o.status === "PENDING_AH" ? (
                            <button
                              type="button"
                              onClick={() => openAdminReview(o)}
                              className="px-2.5 py-1 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-[11px] font-semibold btn-tactile"
                            >
                              Review
                            </button>
                          ) : (
                            <span className="text-[11px] text-slate-500">
                              {o.adjusted_credit_minutes !== null
                                ? `${o.adjusted_credit_minutes}m`
                                : "—"}
                            </span>
                          )}
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
          </div>
        )}
      </div>

      {/* Admin Review Right-Side Slide-Over Drawer */}
      <SideDrawer
        open={Boolean(reviewObj)}
        onClose={() => setReviewObj(null)}
        title={reviewObj ? `Resolve ${reviewObj.faculty_code} Request (${reviewObj.task_date})` : "Resolve"}
        subtitle={reviewObj?.reason_text}
      >
        {reviewObj && (
          <form onSubmit={submitDecision} className="card-clean rounded-md p-4 bg-white space-y-4">
            <div className="grid grid-cols-2 gap-2">
              <button
                type="button"
                onClick={() => setDecision("APPROVE")}
                className={`py-2 px-3 rounded-[4px] text-xs font-bold btn-tactile ${
                  decision === "APPROVE"
                    ? "bg-[#99A637] hover:bg-[#88942e] text-[#010440] border-0"
                    : "bg-white text-[#010440] border border-slate-200 hover:border-[#3B4FBF]/45"
                }`}
              >
                Approve &amp; Apply Changes
              </button>
              <button
                type="button"
                onClick={() => setDecision("REJECT")}
                className={`py-2 px-3 rounded-[4px] text-xs font-semibold border btn-tactile ${
                  decision === "REJECT"
                    ? "bg-rose-600 text-white border-rose-600"
                    : "bg-white text-[#010440] border-slate-200 hover:border-rose-400"
                }`}
              >
                Reject Request
              </button>
            </div>

            {decision === "APPROVE" && (
              <div className="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
                <label className="space-y-1">
                  <span className="block text-[11px] font-semibold text-[#010440]">Final Status</span>
                  <select
                    value={adjStatus}
                    onChange={(e) => setAdjStatus(e.target.value)}
                    className="w-full px-2.5 py-2 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white"
                  >
                    <option value="HELD">Held</option>
                    <option value="NAHI_HUA">Not Held</option>
                    <option value="CHHUTTI">On Leave</option>
                    <option value="CANCELLED">Cancelled</option>
                  </select>
                </label>
                <label className="space-y-1">
                  <span className="block text-[11px] font-semibold text-[#010440]">Verified In</span>
                  <input
                    type="time"
                    value={adjIn}
                    onChange={(e) => setAdjIn(e.target.value)}
                    className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-[4px] tabular-nums"
                  />
                </label>
                <label className="space-y-1">
                  <span className="block text-[11px] font-semibold text-[#010440]">Verified Out</span>
                  <input
                    type="time"
                    value={adjOut}
                    onChange={(e) => setAdjOut(e.target.value)}
                    className="w-full px-2.5 py-2 text-xs border border-slate-200 rounded-[4px] tabular-nums"
                  />
                </label>
              </div>
            )}

            <label className="block space-y-1">
              <span className="block text-xs font-semibold text-[#010440]">
                Admin Resolution Note (Required)
              </span>
              <textarea
                required
                minLength={3}
                rows={3}
                value={adjNote}
                onChange={(e) => setAdjNote(e.target.value)}
                placeholder="e.g. Verified against lobby CCTV logs and arrival register."
                className="w-full px-3 py-2 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px]"
              />
            </label>

            {resolveErr && (
              <div role="alert" className="p-2.5 rounded-[4px] bg-rose-50 border border-rose-200 text-xs text-rose-700">
                {resolveErr}
              </div>
            )}

            <div className="flex justify-end gap-2 pt-2">
              <button
                type="button"
                onClick={() => setReviewObj(null)}
                className="px-4 py-2 text-xs font-semibold border border-slate-200 hover:border-[#3B4FBF]/45 bg-white rounded-[4px] btn-tactile"
              >
                Cancel
              </button>
              <button
                type="submit"
                disabled={resolveBusy}
                className="px-4 py-2 text-xs font-semibold bg-[#3B4FBF] hover:bg-[#010440] text-white border-0 rounded-[4px] btn-tactile disabled:opacity-60"
              >
                {resolveBusy ? "Saving..." : "Save & Notify Teacher"}
              </button>
            </div>
          </form>
        )}
      </SideDrawer>

      {/* Teacher Request Resolution Side-Over Drawer */}
      <SideDrawer
        open={submitDrawerOpen}
        onClose={() => setSubmitDrawerOpen(false)}
        title="Submit Resolution / Correction Request"
        subtitle={`Active Date: ${date} · Weekly window stays open through next Monday`}
      >
        <form onSubmit={submitTeacherResolution} className="card-clean rounded-md p-4 bg-white space-y-3.5 text-xs">
          {tasks.length === 0 ? (
            <div className="p-3 rounded-[4px] bg-amber-50 border border-amber-200 text-amber-950 font-medium">
              No scheduled classes or duties found on {date} to raise a resolution against.
            </div>
          ) : (
            <label className="block space-y-1">
              <span className="font-semibold text-[#010440] block">Select Completed Class / Duty Slot *</span>
              <select
                required
                value={selectedTaskId}
                onChange={(e) => {
                  const nextId = e.target.value;
                  setSelectedTaskId(nextId);
                  const matched = tasks.find((t) => String(t.id) === nextId);
                  if (matched) {
                    setReqInTime(matched.start_time || "");
                    setReqOutTime(matched.end_time || "");
                  }
                }}
                className="w-full px-3 py-1.5 border border-slate-200 rounded-[4px] bg-white"
              >
                <option value="">Select completed slot on {date}...</option>
                {tasks.map((t) => (
                  <option key={t.id} value={t.id} disabled={!t.can_raise_resolution}>
                    {t.start_time}–{t.end_time} · {t.campus_code} {t.room_no || ""} ({t.batch_display || t.task_type})
                    {!t.can_raise_resolution && t.resolution_block_reason
                      ? ` — [${t.resolution_block_reason}]`
                      : ""}
                  </option>
                ))}
              </select>
            </label>
          )}

          <label className="block space-y-1">
            <span className="font-semibold text-[#010440] block">Issue Category</span>
            <select
              value={resType}
              onChange={(e) => setResType(e.target.value as typeof resType)}
              className="w-full px-3 py-2 border border-slate-200 rounded-[4px] bg-white"
            >
              <option value="TIMING_ERROR">Wrong Arrival / Exit Timing</option>
              <option value="SCHEDULE_ERROR">Wrong Schedule / Batch / Room</option>
              <option value="STATUS_ERROR">Wrong Class Status (Held / Cancelled)</option>
              <option value="CREDIT_DISPUTE">Duty Credit Hours Issue</option>
            </select>
          </label>

          <div className="grid grid-cols-3 gap-2">
            <label className="space-y-1">
              <span className="font-semibold text-[#010440] block">Correct Status</span>
              <select
                value={reqStatus}
                onChange={(e) => setReqStatus(e.target.value)}
                className="w-full px-2 py-2 border border-slate-200 rounded-[4px] bg-white"
              >
                <option value="HELD">Held</option>
                <option value="NAHI_HUA">Not Held</option>
                <option value="CHHUTTI">On Leave</option>
                <option value="CANCELLED">Cancelled</option>
              </select>
            </label>
            <label className="space-y-1">
              <span className="font-semibold text-[#010440] block">Actual In</span>
              <input
                type="time"
                value={reqInTime}
                onChange={(e) => setReqInTime(e.target.value)}
                className="w-full px-2 py-2 border border-slate-200 rounded-[4px] tabular-nums"
              />
            </label>
            <label className="space-y-1">
              <span className="font-semibold text-[#010440] block">Actual Out</span>
              <input
                type="time"
                value={reqOutTime}
                onChange={(e) => setReqOutTime(e.target.value)}
                className="w-full px-2 py-2 border border-slate-200 rounded-[4px] tabular-nums"
              />
            </label>
          </div>

          <label className="block space-y-1">
            <span className="font-semibold text-[#010440] block">Reason / Details *</span>
            <textarea
              required
              minLength={5}
              rows={3}
              value={resReason}
              onChange={(e) => setResReason(e.target.value)}
              placeholder="Explain exact timing or schedule correction required..."
              className="w-full px-3 py-2 border border-slate-200 rounded-[4px]"
            />
          </label>

          {resSubmitErr && (
            <div role="alert" className="p-2.5 rounded-[4px] bg-rose-50 border border-rose-200 text-xs text-rose-700 font-medium">
              {resSubmitErr}
            </div>
          )}

          <div className="flex justify-end gap-2 pt-1">
            <button
              type="button"
              onClick={() => setSubmitDrawerOpen(false)}
              className="px-4 py-2 border border-slate-200 rounded-[4px] bg-white font-semibold"
            >
              Cancel
            </button>
            <button
              type="submit"
              disabled={resSubmitting}
              className="px-4 py-2 bg-[#3B4FBF] hover:bg-[#010440] text-white border-0 rounded-[4px] font-semibold"
            >
              {resSubmitting ? "Submitting..." : "Submit to Admin"}
            </button>
          </div>
        </form>
      </SideDrawer>
    </AppShell>
  );
}
