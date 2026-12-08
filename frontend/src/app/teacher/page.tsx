"use client";

import { useCallback, useEffect, useState } from "react";
import { AlertTriangle, Bell, BookOpenCheck, CheckCircle2, Clock, MapPin, X } from "lucide-react";
import { AppShell } from "@/components/AppShell";
import { apiRequest } from "@/lib/api";
import { useAuthGuard } from "@/lib/useAuthGuard";
import type { DprTaskItem } from "@/lib/types";

interface TeacherScheduleResponse {
  schedule_date: string;
  faculty: {
    id: number;
    emp_code: string | null;
    faculty_code: string;
    name: string;
    subject: string | null;
    home_campus?: { code: string; name: string } | null;
  };
  summary: {
    effective_duty_hours: number;
    norm_minutes: number;
    has_clash: boolean;
  } | null;
  tasks: DprTaskItem[];
  alerts: Array<{
    id: number;
    channel: string;
    title: string;
    body: string;
    sent_at: string;
  }>;
}

export default function TeacherPortalPage() {
  const { user, loading } = useAuthGuard(["TEACHER", "ADMIN_HEAD"]);
  const [date, setDate] = useState("2026-12-08");
  const [schedule, setSchedule] = useState<TeacherScheduleResponse | null>(null);
  const [busy, setBusy] = useState(false);

  const [eodTask, setEodTask] = useState<DprTaskItem | null>(null);
  const [topicName, setTopicName] = useState("");
  const [lectureNo, setLectureNo] = useState("");
  const [eodMsg, setEodMsg] = useState<string | null>(null);

  const loadSchedule = useCallback(async () => {
    setBusy(true);
    try {
      const res = await apiRequest<{ success: boolean; data: TeacherScheduleResponse }>(
        `/teacher/schedule?date=${encodeURIComponent(date)}`
      );
      setSchedule(res.data);
    } catch {
      setSchedule(null);
    } finally {
      setBusy(false);
    }
  }, [date]);

  useEffect(() => {
    if (!user) return;
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) void loadSchedule();
    });
    return () => {
      cancelled = true;
    };
  }, [user, loadSchedule]);

  async function submitEod(e: React.FormEvent) {
    e.preventDefault();
    if (!eodTask) return;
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
    setEodMsg("Topic & Lecture No. saved (Auto-Accepted).");
    await loadSchedule();
  }

  if (loading || !user) {
    return <div className="p-8 text-sm text-slate-500">Loading Teacher Portal...</div>;
  }

  const classTasks = (schedule?.tasks || []).filter((t) => t.task_type === "OFFLINE_CLASS");
  const eodDoneCount = classTasks.filter((t) => Boolean(t.eod_teaching_log)).length;

  return (
    <AppShell
      user={user}
      title="My Daily Schedule & EOD"
      subtitle="Personal cross-campus schedule, Schedule Updated push alerts & EOD logger"
      headerActions={
        <input
          type="date"
          value={date}
          onChange={(e) => setDate(e.target.value)}
          className="px-2.5 py-1.5 text-xs font-medium border border-[#CCD3D9] rounded-lg bg-white text-[#010440] tabular-nums"
        />
      }
    >
      <div className="max-w-3xl mx-auto space-y-4">
        <div className="rounded-2xl bg-[#010440] text-white p-5">
          {schedule?.faculty ? (
            <div className="flex flex-wrap items-center justify-between gap-4">
              <div>
                <div className="flex items-center gap-2">
                  <span className="font-mono text-xs font-bold px-2.5 py-0.5 rounded bg-[#3B4FBF] text-white">
                    {schedule.faculty.faculty_code}
                  </span>
                  {schedule.faculty.emp_code && (
                    <span className="font-mono text-xs text-[#CCD3D9] tabular-nums">
                      EMP {schedule.faculty.emp_code}
                    </span>
                  )}
                </div>
                <h2 className="text-lg font-bold mt-1.5">{schedule.faculty.name}</h2>
                <p className="text-xs text-[#CCD3D9]/80 mt-0.5">
                  {schedule.faculty.subject || "Faculty"} · {schedule.faculty.home_campus?.name}
                </p>
              </div>

              <div className="flex items-center gap-3 tabular-nums">
                <div className="px-3.5 py-2 rounded-xl bg-white/10 border border-white/10 text-center">
                  <div className="text-[10px] uppercase text-[#CCD3D9] font-semibold">Duty</div>
                  <div className="text-base font-bold">
                    {schedule.summary?.effective_duty_hours ?? 0}h
                  </div>
                </div>
                <div className="px-3.5 py-2 rounded-xl bg-[#99A637]/20 border border-[#99A637]/40 text-center">
                  <div className="text-[10px] uppercase text-[#e7f09b] font-semibold">EOD</div>
                  <div className="text-base font-bold text-[#e7f09b]">
                    {eodDoneCount}/{classTasks.length}
                  </div>
                </div>
              </div>
            </div>
          ) : (
            <div className="text-xs text-[#CCD3D9]">
              Admin Preview: Sign in as <code className="font-mono text-white">RSZ</code> or{" "}
              <code className="font-mono text-white">MKPC</code> to inspect live Teacher PWA view.
            </div>
          )}
        </div>

        {eodMsg && (
          <div className="px-4 py-2.5 rounded-xl bg-[#99A637]/15 border border-[#99A637]/40 text-xs font-semibold text-[#010440]">
            {eodMsg}
          </div>
        )}

        {schedule?.alerts && schedule.alerts.length > 0 && (
          <div className="card-clean rounded-xl p-3.5 border-[#3B4FBF]/30 space-y-2">
            <div className="text-xs font-bold text-[#010440] flex items-center gap-1.5">
              <Bell className="w-4 h-4 text-[#3B4FBF]" /> Schedule Updated Alerts
            </div>
            {schedule.alerts.slice(0, 3).map((a) => (
              <div key={a.id} className="text-xs text-slate-700 flex items-start gap-2">
                <span className="font-mono text-[10px] px-1.5 py-0.5 rounded bg-[#4B71BF]/15 text-[#010440] font-semibold shrink-0">
                  {a.channel}
                </span>
                <span>{a.body}</span>
              </div>
            ))}
          </div>
        )}

        {busy ? (
          <div className="card-clean rounded-xl p-10 text-center text-sm text-slate-500">
            Loading your schedule...
          </div>
        ) : !schedule || schedule.tasks.length === 0 ? (
          <div className="card-clean rounded-xl p-10 text-center text-sm text-slate-500">
            No scheduled classes or duties found for {date}.
          </div>
        ) : (
          <div className="space-y-3">
            {schedule.tasks.map((t) => {
              const clash = t.has_fac_clash || t.has_room_clash;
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
                    <div className="flex items-center gap-1.5">
                      <span className="inline-flex items-center gap-1 text-[11px] font-semibold px-2.5 py-0.5 rounded bg-[#4B71BF]/12 text-[#010440]">
                        <MapPin className="w-3 h-3 text-[#4B71BF]" />
                        {t.campus_code} {t.room_no ? `· ${t.room_no}` : ""}
                      </span>
                      {t.short_class_label && (
                        <span className="text-[11px] font-bold px-2.5 py-0.5 rounded bg-[#99A637]/15 text-[#495113]">
                          {t.short_class_label}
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

                  {t.task_type === "OFFLINE_CLASS" && (
                    <div className="pt-2.5 border-t border-[#CCD3D9]/50 flex flex-wrap items-center justify-between gap-2">
                      {t.eod_teaching_log ? (
                        <span className="inline-flex items-center gap-1.5 text-xs font-semibold text-[#495113]">
                          <CheckCircle2 className="w-4 h-4 text-[#99A637]" />
                          EOD: {t.eod_teaching_log.topic_name} ({t.eod_teaching_log.lecture_no})
                        </span>
                      ) : (
                        <span className="text-[11px] text-[#4B71BF] font-semibold">
                          EOD Topic Pending
                        </span>
                      )}

                      <button
                        type="button"
                        onClick={() => {
                          setEodTask(t);
                          setTopicName(t.eod_teaching_log?.topic_name || "");
                          setLectureNo(t.eod_teaching_log?.lecture_no || "");
                        }}
                        className="min-h-[40px] inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile"
                      >
                        <BookOpenCheck className="w-3.5 h-3.5" />
                        {t.eod_teaching_log ? "Edit EOD Topic" : "Submit EOD Topic"}
                      </button>
                    </div>
                  )}
                </div>
              );
            })}
          </div>
        )}
      </div>

      {eodTask && (
        <div
          className="fixed inset-0 z-50 bg-[#010440]/50 backdrop-blur-[1px] flex items-end sm:items-center justify-center p-0 sm:p-4"
          onClick={() => setEodTask(null)}
        >
          <form
            onSubmit={submitEod}
            onClick={(e) => e.stopPropagation()}
            className="bg-white rounded-t-2xl sm:rounded-2xl border border-[#CCD3D9] shadow-2xl max-w-md w-full p-5 space-y-3.5"
          >
            <div className="flex items-start justify-between">
              <div>
                <h3 className="text-sm font-bold text-[#010440]">Submit EOD Teaching Log</h3>
                <p className="text-xs text-slate-500 tabular-nums mt-0.5">
                  {eodTask.batch_display} ({eodTask.start_time}–{eodTask.end_time})
                </p>
              </div>
              <button
                type="button"
                onClick={() => setEodTask(null)}
                className="p-1.5 rounded-lg text-slate-400 hover:bg-[#F6F8FA]"
              >
                <X className="w-4 h-4" />
              </button>
            </div>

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
                className="w-full min-h-[42px] px-3 py-2 text-xs border border-[#CCD3D9] rounded-lg"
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
                className="w-full min-h-[42px] px-3 py-2 text-xs border border-[#CCD3D9] rounded-lg"
              />
            </div>
            <div className="flex justify-end gap-2 pt-2">
              <button
                type="button"
                onClick={() => setEodTask(null)}
                className="min-h-[42px] px-4 py-2 text-xs font-semibold border border-[#CCD3D9] rounded-lg btn-tactile"
              >
                Cancel
              </button>
              <button
                type="submit"
                className="min-h-[42px] px-4 py-2 text-xs font-semibold bg-[#99A637] hover:bg-[#88942e] text-[#010440] rounded-lg btn-tactile"
              >
                Save (Auto-Accept)
              </button>
            </div>
          </form>
        </div>
      )}
    </AppShell>
  );
}
