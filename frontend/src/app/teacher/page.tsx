"use client";

import { useCallback, useEffect, useState } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import {
  AlertTriangle,
  BarChart3,
  BookOpenCheck,
  CalendarDays,
  CheckCircle2,
  Clock,
  Download,
  FileText,
  Flag,
  History,
  Lock,
  MapPin,
  X,
} from "lucide-react";
import { AppShell } from "@/components/AppShell";
import { ResponsiveTabs } from "@/components/ResponsiveTabs";
import { SideDrawer } from "@/components/SideDrawer";
import {
  apiRequest,
  downloadTeacherReportPdf,
  IS_STATIC_EXPORT,
  navigateClientHref,
} from "@/lib/api";
import { useAuthGuard, userHasPermission } from "@/lib/useAuthGuard";
import type {
  BootstrapData,
  DprTaskItem,
  FullProfile,
  NotificationLogItem,
  ResolutionWindowMeta,
  TeacherHistoryDay,
  TeacherHistoryWeek,
} from "@/lib/types";

interface TeacherScheduleResponse {
  schedule_date: string;
  is_teacher_owner: boolean;
  window: ResolutionWindowMeta;
  faculty: {
    id: number;
    emp_code: string | null;
    faculty_code: string;
    name: string;
    subject: string | null;
    home_campus?: { code: string; name: string } | null;
  };
  profile?: FullProfile;
  summary: {
    effective_duty_hours: number;
    norm_minutes: number;
    has_clash: boolean;
  } | null;
  notices_count: number;
  tasks: DprTaskItem[];
  alerts: NotificationLogItem[];
}

export default function TeacherPortalPage() {
  const router = useRouter();
  const { user, loading } = useAuthGuard({
    permissions: ["teacher_portal", "faculty_dpr", "ocs_scheduler"],
  });
  const [tab, setTab] = useState<"schedule" | "history">("schedule");
  const [date, setDate] = useState("2026-12-08");
  const [meta, setMeta] = useState<BootstrapData | null>(null);
  const [previewFacultyId, setPreviewFacultyId] = useState<number>(0);

  const [schedule, setSchedule] = useState<TeacherScheduleResponse | null>(null);
  const [historyDays, setHistoryDays] = useState<TeacherHistoryDay[]>([]);
  const [historyWeeks, setHistoryWeeks] = useState<TeacherHistoryWeek[]>([]);
  const [busy, setBusy] = useState(false);

  // EOD Drawer state
  const [eodTask, setEodTask] = useState<DprTaskItem | null>(null);
  const [topicName, setTopicName] = useState("");
  const [lectureNo, setLectureNo] = useState("");

  // Resolution Request Drawer state (Teacher only)
  const [resTask, setResTask] = useState<DprTaskItem | null>(null);
  const [resType, setResType] = useState<
    "TIMING_ERROR" | "SCHEDULE_ERROR" | "CREDIT_DISPUTE" | "STATUS_ERROR"
  >("TIMING_ERROR");
  const [resReason, setResReason] = useState("");
  const [reqStatus, setReqStatus] = useState("");
  const [reqInTime, setReqInTime] = useState("");
  const [reqOutTime, setReqOutTime] = useState("");
  const [resSubmitting, setResSubmitting] = useState(false);

  const [banner, setBanner] = useState<{ type: "ok" | "err"; text: string } | null>(null);

  const canPreviewFaculty = user
    ? userHasPermission(user, "faculty_dpr", "ocs_scheduler")
    : false;

  useEffect(() => {
    if (typeof window === "undefined") return;
    const params = new URLSearchParams(window.location.search);
    const t = params.get("tab");
    const d = params.get("date");
    if (t === "resolutions") {
      navigateClientHref("/resolutions", router);
      return;
    }
    if (t === "notices") {
      navigateClientHref("/notices", router);
      return;
    }
    if (t === "reports") {
      navigateClientHref("/reports", router);
      return;
    }
    if (t === "profile") {
      navigateClientHref("/profile", router);
      return;
    }
    Promise.resolve().then(() => {
      if (t === "history" || t === "schedule") {
        setTab(t);
      }
      if (d) setDate(d);
    });
  }, [router]);

  useEffect(() => {
    if (!user || !canPreviewFaculty) return;
    apiRequest<{ success: boolean; data: BootstrapData }>("/meta/bootstrap")
      .then((res) => {
        setMeta(res.data);
        const rsz = res.data.faculty.find((f) => f.faculty_code === "RSZ");
        setPreviewFacultyId((prev) => prev || rsz?.id || res.data.faculty[0]?.id || 0);
      })
      .catch(() => {});
  }, [user, canPreviewFaculty]);

  const facultyQuerySuffix =
    canPreviewFaculty && previewFacultyId > 0 ? `&faculty_id=${previewFacultyId}` : "";

  const loadAll = useCallback(async () => {
    if (!user) return;
    if (canPreviewFaculty && !user.faculty && previewFacultyId <= 0) return;

    setBusy(true);
    try {
      const fidParam =
        canPreviewFaculty && previewFacultyId > 0 ? `?faculty_id=${previewFacultyId}` : "";
      const [schedRes, histRes] = await Promise.all([
        apiRequest<{ success: boolean; data: TeacherScheduleResponse }>(
          `/teacher/schedule?date=${encodeURIComponent(date)}${facultyQuerySuffix}`
        ),
        apiRequest<{
          success: boolean;
          data: {
            daily_history: TeacherHistoryDay[];
            weekly_summaries: TeacherHistoryWeek[];
          };
        }>(`/teacher/history${fidParam}`),
      ]);

      setSchedule(schedRes.data);
      setHistoryDays(histRes.data.daily_history || []);
      setHistoryWeeks(histRes.data.weekly_summaries || []);
    } catch {
      setSchedule(null);
    } finally {
      setBusy(false);
    }
  }, [user, canPreviewFaculty, date, previewFacultyId, facultyQuerySuffix]);

  useEffect(() => {
    if (!user) return;
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) void loadAll();
    });
    return () => {
      cancelled = true;
    };
  }, [user, loadAll]);

  async function submitEod(e: React.FormEvent) {
    e.preventDefault();
    if (!eodTask) return;
    setBanner(null);
    try {
      await apiRequest(`/teacher/dpr-tasks/${eodTask.id}/eod`, {
        method: "POST",
        body: JSON.stringify({
          topic_name: topicName,
          lecture_no: lectureNo,
        }),
      });
      setEodTask(null);
      setTopicName("");
      setLectureNo("");
      setBanner({ type: "ok", text: "Topic & Lecture No. saved (Auto-Accepted)." });
      await loadAll();
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to submit EOD log.",
      });
    }
  }

  function openResolutionModal(t: DprTaskItem) {
    setResTask(t);
    setResType(t.monitoring_log ? "TIMING_ERROR" : "SCHEDULE_ERROR");
    setResReason("");
    setReqStatus(t.monitoring_log?.status || "HELD");
    setReqInTime(t.monitoring_log?.actual_in_time || t.start_time);
    setReqOutTime(t.monitoring_log?.actual_out_time || t.end_time);
    setBanner(null);
  }

  async function submitResolution(e: React.FormEvent) {
    e.preventDefault();
    if (!resTask) return;
    setResSubmitting(true);
    setBanner(null);
    try {
      const res = await apiRequest<{ success: boolean; message: string }>(
        "/teacher/resolutions",
        {
          method: "POST",
          body: JSON.stringify({
            dpr_task_id: resTask.id,
            resolution_type: resType,
            reason_text: resReason,
            requested_status: reqStatus || null,
            requested_in_time: reqInTime || null,
            requested_out_time: reqOutTime || null,
          }),
        }
      );
      setResTask(null);
      setBanner({ type: "ok", text: res.message });
      await loadAll();
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof Error ? err.message : "Could not submit resolution request.",
      });
    } finally {
      setResSubmitting(false);
    }
  }

  if (loading || !user) {
    return <div className="p-8 text-sm text-slate-500">Loading Teacher Portal...</div>;
  }

  const classTasks = (schedule?.tasks || []).filter((t) => t.task_type === "OFFLINE_CLASS");
  const eodDoneCount = classTasks.filter((t) => Boolean(t.eod_teaching_log)).length;
  const win = schedule?.window;
  const canRaiseResolution = Boolean(schedule?.is_teacher_owner && win?.can_submit_resolution);

  return (
    <AppShell
      user={user}
      title="Schedule, EOD Topics & History"
      subtitle="Daily classes, EOD teaching submissions, past schedule history & direct correction triggers"
      headerActions={
        <div className="flex flex-col sm:flex-row sm:items-center gap-2 w-full sm:w-auto">
          {canPreviewFaculty && meta && (
            <select
              value={previewFacultyId}
              onChange={(e) => setPreviewFacultyId(Number(e.target.value))}
              className="w-full sm:w-auto px-2.5 py-1.5 text-xs border-[2.5px] border-[#CCD3D9] focus:border-[#3B4FBF] rounded-[4px] bg-white text-[#010440] font-medium sm:max-w-[180px]"
            >
              {meta.faculty.map((f) => (
                <option key={f.id} value={f.id}>
                  {f.faculty_code} — {f.name}
                </option>
              ))}
            </select>
          )}
          <div className="grid grid-cols-2 sm:flex sm:items-center gap-2 w-full sm:w-auto">
            <input
              type="date"
              value={date}
              onChange={(e) => setDate(e.target.value)}
              className="w-full sm:w-auto px-2.5 py-1.5 text-xs font-medium border-[2.5px] border-[#CCD3D9] focus:border-[#3B4FBF] rounded-[4px] bg-white text-[#010440] tabular-nums"
            />
            {schedule?.faculty && (
              <button
                type="button"
                onClick={() =>
                  void downloadTeacherReportPdf(
                    date,
                    schedule.faculty.faculty_code,
                    canPreviewFaculty ? schedule.faculty.id : undefined
                  )
                }
                className="w-full sm:w-auto inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-[4px] border-0 bg-[#99A637] hover:bg-[#88942e] text-[#010440] text-xs font-bold btn-tactile"
              >
                <Download className="w-3.5 h-3.5" />
                PDF Report
              </button>
            )}
          </div>
        </div>
      }
    >
      <div className="max-w-4xl mx-auto space-y-4">
        {/* Clean Faculty Identity Header */}
        <div className="card-clean rounded-xl p-5 bg-white">
          {schedule?.faculty ? (
            <div className="flex flex-wrap items-center justify-between gap-4">
              <div>
                <div className="flex flex-wrap items-center gap-2">
                  <span className="font-mono text-xs font-bold px-2.5 py-0.5 rounded bg-[#3B4FBF] text-white">
                    {schedule.faculty.faculty_code}
                  </span>
                  {schedule.faculty.emp_code && (
                    <span className="font-mono text-xs text-[#4B71BF] font-semibold tabular-nums">
                      EMP {schedule.faculty.emp_code}
                    </span>
                  )}
                  <span className="text-[11px] font-medium px-2 py-0.5 rounded bg-[#F6F8FA] border border-[#CCD3D9] text-[#010440]">
                    {schedule.faculty.home_campus?.name || "Campus"}
                  </span>
                </div>
                <h2 className="text-lg font-bold text-[#010440] mt-2">
                  {schedule.faculty.name}
                </h2>
                <p className="text-xs text-slate-500 mt-0.5">
                  {schedule.faculty.subject || "Faculty"} · Active Date:{" "}
                  <span className="font-mono font-semibold text-[#010440]">{date}</span>
                </p>
              </div>

              <div className="grid grid-cols-3 w-full sm:w-auto items-center gap-2 tabular-nums">
                <div className="px-3 py-2 rounded-xl bg-[#F6F8FA] border border-[#CCD3D9] text-center">
                  <div className="text-[10px] uppercase text-[#4B71BF] font-bold">Duty</div>
                  <div className="text-sm sm:text-base font-bold text-[#010440]">
                    {schedule.summary?.effective_duty_hours ?? 0}h
                  </div>
                </div>
                <div className="px-3 py-2 rounded-xl bg-[#99A637]/15 border border-[#99A637] text-center">
                  <div className="text-[10px] uppercase text-[#010440] font-bold">EOD</div>
                  <div className="text-sm sm:text-base font-bold text-[#010440]">
                    {eodDoneCount}/{classTasks.length}
                  </div>
                </div>
                <div className="px-3 py-2 rounded-xl bg-[#F6F8FA] border border-[#CCD3D9] text-center">
                  <div className="text-[10px] uppercase text-[#4B71BF] font-bold">Notices</div>
                  <div className="text-sm sm:text-base font-bold text-[#010440]">
                    {schedule.notices_count ?? 0}
                  </div>
                </div>
              </div>
            </div>
          ) : (
            <div className="text-xs text-slate-600">
              Select a faculty member above or sign in as a Teacher account (e.g.{" "}
              <code className="font-mono text-[#3B4FBF]">RSZ</code> or{" "}
              <code className="font-mono text-[#3B4FBF]">MKPC</code>).
            </div>
          )}

          {/* Monday-Sunday Resolution Cutoff Banner */}
          {win && (
            <div
              className={`mt-4 pt-3 border-t border-[#CCD3D9]/70 flex flex-wrap items-center justify-between gap-2 text-xs ${
                win.is_finalized ? "text-rose-700" : "text-[#010440]"
              }`}
            >
              <div className="flex items-center gap-2">
                {win.is_finalized ? (
                  <Lock className="w-3.5 h-3.5 shrink-0 text-rose-600" />
                ) : (
                  <CheckCircle2 className="w-3.5 h-3.5 shrink-0 text-[#99A637]" />
                )}
                <span>
                  Week <strong>{win.week_label}</strong> (Mon–Sun) ·{" "}
                  {win.is_finalized ? (
                    <strong>Finalized & Locked (Cutoff passed: {win.resolution_deadline_label})</strong>
                  ) : (
                    <span>
                      Resolution requests open until{" "}
                      <strong>{win.resolution_deadline_label}</strong>
                    </span>
                  )}
                </span>
              </div>

              {!schedule?.is_teacher_owner && (
                <span className="px-2 py-0.5 rounded bg-[#F6F8FA] border border-[#CCD3D9] text-[11px] font-medium text-[#4B71BF]">
                  Admin Preview (Only Teacher submits resolutions)
                </span>
              )}
            </div>
          )}
        </div>

        {/* Mobile-Responsive Section Tabs & Dedicated Module Links */}
        <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2.5">
          <ResponsiveTabs
            activeId={tab}
            onChange={setTab}
            items={[
              {
                id: "schedule",
                label: "Daily Schedule",
                icon: <CalendarDays className="w-3.5 h-3.5" />,
              },
              {
                id: "history",
                label: `Past History (${historyDays.length})`,
                icon: <History className="w-3.5 h-3.5" />,
              },
            ]}
          />

          <div className="grid grid-cols-3 sm:flex sm:flex-wrap items-center gap-1.5">
            {userHasPermission(user, "resolutions_self", "resolutions_approval") && (
              <Link
                href="/resolutions"
                prefetch={!IS_STATIC_EXPORT}
                onClick={(e) => navigateClientHref("/resolutions", router, e)}
                className="inline-flex items-center justify-center gap-1.5 px-2.5 py-1.5 rounded-[4px] border-[2.5px] border-[#CCD3D9] hover:border-[#3B4FBF] bg-white text-[11px] font-semibold text-[#010440] btn-tactile"
              >
                <Flag className="w-3.5 h-3.5 text-[#3B4FBF]" />
                Resolutions
              </Link>
            )}
            {userHasPermission(user, "notices_self", "notices_dispatch") && (
              <Link
                href="/notices"
                prefetch={!IS_STATIC_EXPORT}
                onClick={(e) => navigateClientHref("/notices", router, e)}
                className="inline-flex items-center justify-center gap-1.5 px-2.5 py-1.5 rounded-[4px] border-[2.5px] border-[#CCD3D9] hover:border-[#3B4FBF] bg-white text-[11px] font-semibold text-[#010440] btn-tactile"
              >
                <FileText className="w-3.5 h-3.5 text-[#3B4FBF]" />
                Notices &amp; PDF
              </Link>
            )}
            {userHasPermission(user, "reports_self", "reports_all_faculty") && (
              <Link
                href="/reports"
                prefetch={!IS_STATIC_EXPORT}
                onClick={(e) => navigateClientHref("/reports", router, e)}
                className="inline-flex items-center justify-center gap-1.5 px-2.5 py-1.5 rounded-[4px] border-[2.5px] border-[#CCD3D9] hover:border-[#3B4FBF] bg-white text-[11px] font-semibold text-[#010440] btn-tactile"
              >
                <BarChart3 className="w-3.5 h-3.5 text-[#3B4FBF]" />
                Reports &amp; Charts
              </Link>
            )}
          </div>
        </div>

        {banner && (
          <div
            className={`px-4 py-2.5 rounded-xl border text-xs font-semibold flex items-center justify-between gap-2 ${
              banner.type === "ok"
                ? "bg-[#99A637]/15 border-[#99A637] text-[#010440]"
                : "bg-rose-50 border-rose-300 text-rose-800"
            }`}
          >
            <span>{banner.text}</span>
            <button type="button" onClick={() => setBanner(null)}>
              <X className="w-3.5 h-3.5" />
            </button>
          </div>
        )}

        {/* TAB 1: DAILY SCHEDULE & EOD + RESOLUTION TRIGGER */}
        {tab === "schedule" && (
          <>
            {busy && !schedule ? (
              <div className="card-clean rounded-xl p-10 text-center text-sm text-slate-500">
                Loading daily schedule...
              </div>
            ) : !schedule || schedule.tasks.length === 0 ? (
              <div className="card-clean rounded-xl p-10 text-center text-sm text-slate-500">
                No scheduled classes or duties found for {date}. Check{" "}
                <button
                  type="button"
                  onClick={() => setTab("history")}
                  className="text-[#3B4FBF] font-semibold underline"
                >
                  Past History
                </button>{" "}
                to view earlier scheduled days.
              </div>
            ) : (
              <div className="space-y-3">
                {schedule.tasks.map((t) => {
                  const clash = t.has_fac_clash || t.has_room_clash;
                  const latestObj = t.objections?.[0];

                  return (
                    <div
                      key={t.id}
                      className={`card-clean rounded-xl p-4 space-y-2.5 ${
                        clash ? "border-rose-300 bg-rose-50/40" : ""
                      }`}
                    >
                      <div className="flex flex-wrap items-center justify-between gap-2">
                        <span className="inline-flex items-center gap-1.5 font-mono font-bold text-sm text-[#3B4FBF] tabular-nums">
                          <Clock className="w-3.5 h-3.5" />
                          {t.start_time} – {t.end_time}
                        </span>
                        <div className="flex flex-wrap items-center gap-1.5">
                          <span className="inline-flex items-center gap-1 text-[11px] font-semibold px-2.5 py-0.5 rounded bg-[#F6F8FA] border border-[#CCD3D9] text-[#010440]">
                            <MapPin className="w-3 h-3 text-[#4B71BF]" />
                            {t.campus_code} {t.room_no ? `· ${t.room_no}` : ""}
                          </span>
                          {t.short_class_label && (
                            <span className="text-[11px] font-bold px-2.5 py-0.5 rounded bg-[#99A637]/20 text-[#010440]">
                              {t.short_class_label}
                            </span>
                          )}
                          {t.monitoring_log && (
                            <span className="text-[11px] font-semibold px-2.5 py-0.5 rounded bg-[#3B4FBF]/10 border border-[#3B4FBF]/30 text-[#010440] tabular-nums">
                              {t.monitoring_log.status} · In {t.monitoring_log.actual_in_time || "—"} ({t.monitoring_log.credit_minutes}m)
                            </span>
                          )}
                        </div>
                      </div>

                      <div className="text-xs font-semibold text-[#010440]">
                        {t.task_label || t.task_type} — {t.batch_display || "—"}{" "}
                        <span className="text-slate-500 font-normal tabular-nums">
                          ({t.duration_minutes} min)
                        </span>
                      </div>

                      {clash && (
                        <div className="text-xs font-semibold text-rose-700 flex items-center gap-1.5">
                          <AlertTriangle className="w-3.5 h-3.5" />
                          Cross-campus conflict detected — verify with Academic Coordinator.
                        </div>
                      )}

                      {latestObj && (
                        <div className="rounded-lg bg-[#F6F8FA] border border-[#CCD3D9] p-2.5 text-xs">
                          <div className="flex flex-wrap items-center justify-between gap-2">
                            <span className="font-semibold text-[#010440]">
                              Resolution ({latestObj.resolution_type}): {latestObj.reason_text}
                            </span>
                            <span className="font-mono text-[10px] font-bold px-2 py-0.5 rounded bg-white border border-[#CCD3D9] text-[#3B4FBF]">
                              {latestObj.status}
                            </span>
                          </div>
                          {latestObj.ah_resolution_note && (
                            <div className="text-[11px] text-slate-600 mt-1">
                              Admin Note: {latestObj.ah_resolution_note}
                            </div>
                          )}
                        </div>
                      )}

                      <div className="pt-2.5 border-t border-[#CCD3D9]/50 flex flex-wrap items-center justify-between gap-2">
                        <div className="flex items-center gap-2">
                          {t.task_type === "OFFLINE_CLASS" &&
                            (t.eod_teaching_log ? (
                              <span className="inline-flex items-center gap-1.5 text-xs font-semibold text-[#010440]">
                                <CheckCircle2 className="w-4 h-4 text-[#99A637]" />
                                EOD: {t.eod_teaching_log.topic_name} ({t.eod_teaching_log.lecture_no})
                              </span>
                            ) : (
                              <span className="text-[11px] text-[#4B71BF] font-semibold">
                                EOD Topic Pending
                              </span>
                            ))}
                        </div>

                        <div className="flex flex-wrap items-center gap-2">
                          {canRaiseResolution ? (
                            <button
                              type="button"
                              onClick={() => openResolutionModal(t)}
                              className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] border-2 border-[#CCD3D9] hover:border-[#3B4FBF] bg-white text-[#010440] text-xs font-semibold btn-tactile"
                            >
                              <Flag className="w-3.5 h-3.5 text-[#3B4FBF]" />
                              Request Resolution
                            </button>
                          ) : win?.is_finalized ? (
                            <span className="inline-flex items-center gap-1 text-[11px] text-slate-500 font-medium">
                              <Lock className="w-3 h-3" /> Week Finalized
                            </span>
                          ) : null}

                          {t.task_type === "OFFLINE_CLASS" && (
                            <button
                              type="button"
                              onClick={() => {
                                setEodTask(t);
                                setTopicName(t.eod_teaching_log?.topic_name || "");
                                setLectureNo(t.eod_teaching_log?.lecture_no || "");
                              }}
                              className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] border-2 border-[#3B4FBF] hover:border-[#010440] bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile"
                            >
                              <BookOpenCheck className="w-3.5 h-3.5" />
                              {t.eod_teaching_log ? "Edit EOD Topic" : "Submit EOD Topic"}
                            </button>
                          )}
                        </div>
                      </div>
                    </div>
                  );
                })}
              </div>
            )}
          </>
        )}

        {/* TAB 2: PAST HISTORY (DAILY & WEEKLY ARCHIVE) */}
        {tab === "history" && (
          <div className="space-y-4">
            {historyWeeks.length > 0 && (
              <div className="grid sm:grid-cols-2 gap-3">
                {historyWeeks.map((wk) => (
                  <div key={wk.week_start} className="card-clean rounded-xl p-4 space-y-2">
                    <div className="flex items-center justify-between gap-2">
                      <span className="text-xs font-bold text-[#010440]">{wk.week_label}</span>
                      <span
                        className={`px-2 py-0.5 rounded text-[10px] font-bold border ${
                          wk.is_finalized
                            ? "bg-[#F6F8FA] border-[#CCD3D9] text-slate-600"
                            : "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                        }`}
                      >
                        {wk.is_finalized ? "FINALIZED" : "OPEN UNTIL MONDAY"}
                      </span>
                    </div>
                    <div className="grid grid-cols-3 gap-2 text-xs tabular-nums pt-1">
                      <div>
                        <div className="text-[10px] text-slate-500">Scheduled</div>
                        <div className="font-bold text-[#010440]">{wk.scheduled_hours}h</div>
                      </div>
                      <div>
                        <div className="text-[10px] text-slate-500">Credited</div>
                        <div className="font-bold text-[#3B4FBF]">{wk.credited_hours}h</div>
                      </div>
                      <div>
                        <div className="text-[10px] text-slate-500">Held / Total</div>
                        <div className="font-bold text-[#010440]">
                          {wk.held_count}/{wk.tasks_count}
                        </div>
                      </div>
                    </div>
                    <div className="text-[11px] text-slate-500 pt-1 border-t border-[#CCD3D9]/50">
                      Cutoff: {wk.resolution_deadline_label} · Resolutions: {wk.objections_count}
                    </div>
                  </div>
                ))}
              </div>
            )}

            <div className="card-clean rounded-xl overflow-hidden">
              <div className="px-4 py-3 border-b border-[#CCD3D9]/70 bg-[#F6F8FA] text-xs font-bold text-[#010440]">
                Daily Schedule History (Click any date to inspect slots & request resolution)
              </div>
              <div className="overflow-x-auto ocs-scroll">
                <table className="w-full min-w-[780px] text-xs text-left tabular-nums">
                  <thead className="bg-[#F6F8FA] text-slate-500 text-[10px] uppercase tracking-wider">
                    <tr>
                      <th className="px-3.5 py-2.5 whitespace-nowrap">Date</th>
                      <th className="px-3.5 py-2.5 whitespace-nowrap">Week Cycle</th>
                      <th className="px-3.5 py-2.5 whitespace-nowrap">Tasks / Held</th>
                      <th className="px-3.5 py-2.5 whitespace-nowrap">Scheduled / Credited</th>
                      <th className="px-3.5 py-2.5 whitespace-nowrap">Resolution Window</th>
                      <th className="px-3.5 py-2.5 whitespace-nowrap">Action</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-[#CCD3D9]/50">
                    {historyDays.map((day) => (
                      <tr key={day.date} className="hover:bg-[#F6F8FA]">
                        <td className="px-3.5 py-2.5 font-mono font-semibold text-[#010440] whitespace-nowrap">
                          {day.date} <span className="text-slate-500 font-sans">({day.day_name.slice(0, 3)})</span>
                        </td>
                        <td className="px-3.5 py-2.5 text-slate-600">
                          <div className="cell-2line max-w-[200px]">{day.week_label}</div>
                        </td>
                        <td className="px-3.5 py-2.5 whitespace-nowrap">
                          {day.held_count} held / {day.tasks_count} tasks
                        </td>
                        <td className="px-3.5 py-2.5 whitespace-nowrap">
                          {day.scheduled_hours}h / <strong className="text-[#3B4FBF]">{day.credited_hours}h</strong>
                        </td>
                        <td className="px-3.5 py-2.5 whitespace-nowrap">
                          <span
                            className={`px-2 py-0.5 rounded-[4px] text-[10px] font-bold border whitespace-nowrap ${
                              day.is_finalized
                                ? "bg-[#F6F8FA] border-[#CCD3D9] text-slate-600"
                                : "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                            }`}
                          >
                            {day.is_finalized ? "Finalized" : "Open"}
                          </span>
                        </td>
                        <td className="px-3.5 py-2.5 whitespace-nowrap">
                          <button
                            type="button"
                            onClick={() => {
                              setDate(day.date);
                              setTab("schedule");
                            }}
                            className="px-2.5 py-1 rounded-[4px] border-[2.5px] border-[#3B4FBF] hover:border-[#010440] bg-[#3B4FBF] hover:bg-[#010440] text-white text-[11px] font-semibold btn-tactile"
                          >
                            View Day
                          </button>
                        </td>
                      </tr>
                    ))}
                    {historyDays.length === 0 && (
                      <tr>
                        <td colSpan={6} className="py-8 text-center text-slate-500">
                          No historical records found yet.
                        </td>
                      </tr>
                    )}
                  </tbody>
                </table>
              </div>
            </div>
          </div>
        )}

      </div>

      {/* EOD Teaching Log Right-Side Drawer */}
      <SideDrawer
        open={Boolean(eodTask)}
        onClose={() => setEodTask(null)}
        title="Submit EOD Teaching Log"
        subtitle={
          eodTask ? `${eodTask.batch_display} (${eodTask.start_time}–${eodTask.end_time})` : ""
        }
        widthClass="max-w-md"
      >
        {eodTask && (
          <form onSubmit={submitEod} className="space-y-3.5">
            <div>
              <label className="block text-xs font-semibold text-[#010440] mb-1">
                Topic Name
              </label>
              <input
                type="text"
                required
                value={topicName}
                onChange={(e) => setTopicName(e.target.value)}
                placeholder="e.g. Biomolecules / Electrostatics"
                className="w-full px-3 py-2 text-xs border-2 border-[#CCD3D9] focus:border-[#3B4FBF] rounded-[4px] bg-white"
              />
            </div>
            <div>
              <label className="block text-xs font-semibold text-[#010440] mb-1">
                Lecture No.
              </label>
              <input
                type="text"
                required
                value={lectureNo}
                onChange={(e) => setLectureNo(e.target.value)}
                placeholder="e.g. Lecture 5"
                className="w-full px-3 py-2 text-xs border-2 border-[#CCD3D9] focus:border-[#3B4FBF] rounded-[4px] bg-white"
              />
            </div>
            <div className="flex justify-end gap-2 pt-2">
              <button
                type="button"
                onClick={() => setEodTask(null)}
                className="px-3.5 py-2 text-xs font-semibold border-[2.5px] border-[#CCD3D9] hover:border-[#010440] bg-white rounded-[4px] btn-tactile"
              >
                Cancel
              </button>
              <button
                type="submit"
                className="px-4 py-2 text-xs font-bold bg-[#99A637] hover:bg-[#88942e] border-0 text-[#010440] rounded-[4px] btn-tactile"
              >
                Save (Auto-Accept)
              </button>
            </div>
          </form>
        )}
      </SideDrawer>

      {/* Teacher Resolution Request Right-Side Drawer */}
      <SideDrawer
        open={Boolean(resTask)}
        onClose={() => setResTask(null)}
        title="Request Correction / Resolution"
        subtitle={
          resTask
            ? `${date} · ${resTask.start_time}–${resTask.end_time} · ${resTask.campus_code} ${
                resTask.room_no || ""
              }`
            : ""
        }
        widthClass="max-w-md"
      >
        {resTask && (
          <form onSubmit={submitResolution} className="space-y-3.5">
            <div>
              <label className="block text-xs font-semibold text-[#010440] mb-1">
                Error Type
              </label>
              <select
                value={resType}
                onChange={(e) => setResType(e.target.value as typeof resType)}
                className="w-full px-3 py-2 text-xs border-2 border-[#CCD3D9] focus:border-[#3B4FBF] rounded-[4px] bg-white"
              >
                <option value="TIMING_ERROR">Wrong Arrival / Exit Timing</option>
                <option value="SCHEDULE_ERROR">Wrong Schedule / Batch / Room</option>
                <option value="STATUS_ERROR">Wrong Class Status (Held / Cancelled)</option>
                <option value="CREDIT_DISPUTE">Duty Credit Hours Issue</option>
              </select>
            </div>

            <div className="grid grid-cols-3 gap-2">
              <div>
                <label className="block text-[11px] font-semibold text-[#010440] mb-1">
                  Correct Status
                </label>
                <select
                  value={reqStatus}
                  onChange={(e) => setReqStatus(e.target.value)}
                  className="w-full px-2 py-2 text-xs border-2 border-[#CCD3D9] focus:border-[#3B4FBF] rounded-[4px] bg-white"
                >
                  <option value="HELD">Held</option>
                  <option value="NAHI_HUA">Not Held</option>
                  <option value="CHHUTTI">On Leave</option>
                  <option value="CANCELLED">Cancelled</option>
                </select>
              </div>
              <div>
                <label className="block text-[11px] font-semibold text-[#010440] mb-1">
                  Actual In
                </label>
                <input
                  type="time"
                  value={reqInTime}
                  onChange={(e) => setReqInTime(e.target.value)}
                  className="w-full px-2 py-2 text-xs border-2 border-[#CCD3D9] focus:border-[#3B4FBF] rounded-[4px] bg-white tabular-nums"
                />
              </div>
              <div>
                <label className="block text-[11px] font-semibold text-[#010440] mb-1">
                  Actual Out
                </label>
                <input
                  type="time"
                  value={reqOutTime}
                  onChange={(e) => setReqOutTime(e.target.value)}
                  className="w-full px-2 py-2 text-xs border-2 border-[#CCD3D9] focus:border-[#3B4FBF] rounded-[4px] bg-white tabular-nums"
                />
              </div>
            </div>

            <div>
              <label className="block text-xs font-semibold text-[#010440] mb-1">
                Explanation / Error Details
              </label>
              <textarea
                required
                minLength={5}
                rows={4}
                value={resReason}
                onChange={(e) => setResReason(e.target.value)}
                placeholder="e.g. Floor monitor marked late/absent by mistake; I was in Principal meeting / took class on time."
                className="w-full px-3 py-2 text-xs border-2 border-[#CCD3D9] focus:border-[#3B4FBF] rounded-[4px] bg-white"
              />
            </div>

            <div className="flex justify-end gap-2 pt-2">
              <button
                type="button"
                onClick={() => setResTask(null)}
                className="px-3.5 py-2 text-xs font-semibold border-2 border-[#CCD3D9] hover:border-[#010440] bg-white rounded-[4px] btn-tactile"
              >
                Cancel
              </button>
              <button
                type="submit"
                disabled={resSubmitting}
                className="px-4 py-2 text-xs font-semibold bg-[#3B4FBF] hover:bg-[#2d3fa6] border-2 border-[#3B4FBF] hover:border-[#010440] text-white rounded-[4px] btn-tactile disabled:opacity-60"
              >
                {resSubmitting ? "Submitting..." : "Send to Admin Incharge"}
              </button>
            </div>
          </form>
        )}
      </SideDrawer>
    </AppShell>
  );
}
