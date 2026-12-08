"use client";

import { useCallback, useEffect, useMemo, useState } from "react";
import { CheckCircle2, Lock, Search, X } from "lucide-react";
import { AppShell } from "@/components/AppShell";
import { ApiError, apiRequest } from "@/lib/api";
import { useAuthGuard } from "@/lib/useAuthGuard";
import type { BootstrapData } from "@/lib/types";

interface FloorTaskItem {
  id: number;
  faculty_id: number;
  faculty_code: string;
  faculty_name: string;
  campus_code: string;
  building_code: string | null;
  room_no: string | null;
  batch_display: string | null;
  short_class_label: string | null;
  subject: string | null;
  task_type: string;
  start_time: string;
  end_time: string;
  duration_minutes: number;
  monitoring_log: {
    id: number;
    status: string;
    hui_activity: string;
    actual_in_time: string | null;
    actual_out_time: string | null;
    substitute_faculty_code: string | null;
    credit_minutes: number;
    remark: string | null;
    is_locked: boolean;
  } | null;
}

export default function FloorQueuePage() {
  const { user, loading } = useAuthGuard(["ADMIN_HEAD", "FLOOR_INCHARGE"]);
  const [meta, setMeta] = useState<BootstrapData | null>(null);
  const [campusId, setCampusId] = useState<number>(0);
  const [date, setDate] = useState("2026-12-08");
  const [search, setSearch] = useState("");
  const [queueFilter, setQueueFilter] = useState<"ALL" | "PENDING" | "LOGGED" | "LOCKED">("ALL");
  const [tasks, setTasks] = useState<FloorTaskItem[]>([]);
  const [busy, setBusy] = useState(false);

  const [selectedTask, setSelectedTask] = useState<FloorTaskItem | null>(null);
  const [status, setStatus] = useState("HELD");
  const [huiActivity, setHuiActivity] = useState("AS_SCHEDULED");
  const [inTime, setInTime] = useState("");
  const [outTime, setOutTime] = useState("");
  const [substituteId, setSubstituteId] = useState("");
  const [remark, setRemark] = useState("");
  const [feedback, setFeedback] = useState<string | null>(null);

  useEffect(() => {
    if (!user) return;
    apiRequest<{ success: boolean; data: BootstrapData }>("/meta/bootstrap")
      .then((res) => {
        setMeta(res.data);
        if (user.campus) {
          setCampusId(user.campus.id);
        } else if (res.data.campuses[0]) {
          setCampusId(res.data.campuses[0].id);
        }
      })
      .catch(() => {});
  }, [user]);

  const loadQueue = useCallback(async () => {
    setBusy(true);
    try {
      const qs = new URLSearchParams({ date });
      if (campusId > 0 && user?.role === "ADMIN_HEAD") qs.set("campus_id", String(campusId));
      if (search.trim()) qs.set("search", search.trim());

      const res = await apiRequest<{
        success: boolean;
        data: { tasks: FloorTaskItem[] };
      }>(`/floor/queue?${qs.toString()}`);
      setTasks(res.data.tasks);
    } finally {
      setBusy(false);
    }
  }, [date, campusId, search, user?.role]);

  useEffect(() => {
    if (!user) return;
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) void loadQueue();
    });
    return () => {
      cancelled = true;
    };
  }, [user, loadQueue]);

  const stats = useMemo(() => {
    let logged = 0;
    let locked = 0;
    for (const t of tasks) {
      if (t.monitoring_log) {
        logged++;
        if (t.monitoring_log.is_locked) locked++;
      }
    }
    return { total: tasks.length, logged, pending: tasks.length - logged, locked };
  }, [tasks]);

  const visibleTasks = useMemo(() => {
    return tasks.filter((t) => {
      if (queueFilter === "PENDING") return !t.monitoring_log;
      if (queueFilter === "LOGGED") return Boolean(t.monitoring_log);
      if (queueFilter === "LOCKED") return Boolean(t.monitoring_log?.is_locked);
      return true;
    });
  }, [tasks, queueFilter]);

  function openLogger(task: FloorTaskItem) {
    setSelectedTask(task);
    setStatus(task.monitoring_log?.status || "HELD");
    setHuiActivity(task.monitoring_log?.hui_activity || "AS_SCHEDULED");
    setInTime(task.monitoring_log?.actual_in_time || task.start_time);
    setOutTime(task.monitoring_log?.actual_out_time || task.end_time);
    setSubstituteId("");
    setRemark(task.monitoring_log?.remark || "");
    setFeedback(null);
  }

  async function submitLog(e: React.FormEvent) {
    e.preventDefault();
    if (!selectedTask) return;
    setFeedback(null);
    try {
      await apiRequest(`/floor/dpr-tasks/${selectedTask.id}/log`, {
        method: "POST",
        body: JSON.stringify({
          status,
          hui_activity: huiActivity,
          actual_in_time: inTime || null,
          actual_out_time: outTime || null,
          substitute_faculty_id: substituteId ? Number(substituteId) : null,
          remark: remark || null,
        }),
      });
      setSelectedTask(null);
      await loadQueue();
    } catch (err) {
      if (err instanceof ApiError) {
        setFeedback(err.message);
      } else {
        setFeedback("Failed to save monitoring entry.");
      }
    }
  }

  if (loading || !user) {
    return <div className="p-8 text-sm text-slate-500">Loading Floor Incharge Queue...</div>;
  }

  return (
    <AppShell
      user={user}
      title="Floor Incharge Live Queue"
      subtitle="Campus-scoped monitoring with Short Class Labels (11th NEET), instant credit transfer & 10m edit lock"
      headerActions={
        <input
          type="date"
          value={date}
          onChange={(e) => setDate(e.target.value)}
          className="px-2.5 py-1.5 text-xs font-medium border border-[#CCD3D9] rounded-lg bg-white text-[#010440] tabular-nums"
        />
      }
    >
      <div className="card-clean rounded-xl p-3.5 mb-4 space-y-3">
        <div className="flex flex-wrap items-center gap-3">
          {user.role === "ADMIN_HEAD" ? (
            <select
              value={campusId}
              onChange={(e) => setCampusId(Number(e.target.value))}
              className="px-3 py-2 text-xs border border-[#CCD3D9] rounded-lg bg-white font-semibold text-[#010440]"
            >
              {(meta?.campuses || []).map((c) => (
                <option key={c.id} value={c.id}>
                  {c.code} — {c.name}
                </option>
              ))}
            </select>
          ) : (
            <span className="px-3 py-1.5 rounded-lg bg-[#010440] text-white text-xs font-bold">
              Campus: {user.campus?.code}
            </span>
          )}

          <div className="relative flex-1 min-w-[200px]">
            <Search className="w-3.5 h-3.5 text-[#4B71BF] absolute left-3 top-2.5" />
            <input
              type="text"
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder="Search Faculty Code (RSZ), Room, or Batch..."
              className="w-full pl-8 pr-3 py-2 text-xs border border-[#CCD3D9] rounded-lg bg-[#F6F8FA] focus:bg-white focus:outline-none"
            />
          </div>
        </div>

        <div className="flex flex-wrap gap-2 pt-2 border-t border-[#CCD3D9]/50 tabular-nums">
          {[
            { id: "ALL", label: `All (${stats.total})` },
            { id: "PENDING", label: `Pending (${stats.pending})` },
            { id: "LOGGED", label: `Logged (${stats.logged})` },
            { id: "LOCKED", label: `Locked (${stats.locked})` },
          ].map((f) => (
            <button
              key={f.id}
              type="button"
              onClick={() => setQueueFilter(f.id as typeof queueFilter)}
              className={`px-3 py-1.5 rounded-lg text-xs font-semibold border btn-tactile ${
                queueFilter === f.id
                  ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                  : "bg-white text-slate-600 border-[#CCD3D9] hover:border-[#4B71BF]"
              }`}
            >
              {f.label}
            </button>
          ))}
        </div>
      </div>

      {busy ? (
        <div className="p-10 text-center text-sm text-slate-500">Loading campus queue...</div>
      ) : (
        <div className="grid sm:grid-cols-2 lg:grid-cols-3 gap-3.5">
          {visibleTasks.slice(0, 60).map((t) => {
            const locked = Boolean(t.monitoring_log?.is_locked);
            return (
              <div
                key={t.id}
                className={`card-clean rounded-xl p-4 flex flex-col justify-between gap-3 ${
                  t.monitoring_log ? "border-[#99A637]/50" : ""
                }`}
              >
                <div>
                  <div className="flex items-center justify-between gap-2">
                    <span className="font-mono text-xs font-bold text-[#3B4FBF] tabular-nums">
                      {t.start_time} – {t.end_time}
                    </span>
                    <span className="text-[11px] font-bold px-2 py-0.5 rounded bg-[#99A637]/15 text-[#495113]">
                      {t.short_class_label || t.task_type}
                    </span>
                  </div>

                  <div className="mt-2.5 flex items-center gap-2">
                    <span className="font-mono font-bold text-sm px-2 py-0.5 rounded bg-[#F6F8FA] border border-[#CCD3D9]/70 text-[#010440]">
                      {t.faculty_code}
                    </span>
                    <span className="text-xs font-semibold text-[#010440] truncate">
                      {t.faculty_name}
                    </span>
                  </div>

                  <div className="text-xs text-slate-500 mt-1.5">
                    {t.campus_code} · {t.building_code || "—"} · Room{" "}
                    <strong className="text-[#010440]">{t.room_no || "COMMON"}</strong>
                  </div>
                  <div className="text-xs text-slate-700 mt-1 truncate font-medium">
                    {t.batch_display || t.task_type}
                  </div>
                </div>

                <div className="pt-3 border-t border-[#CCD3D9]/45 flex items-center justify-between gap-2">
                  {t.monitoring_log ? (
                    <span className="inline-flex items-center gap-1 text-[11px] font-semibold text-[#495113] tabular-nums">
                      {locked ? (
                        <Lock className="w-3.5 h-3.5 text-[#010440]" />
                      ) : (
                        <CheckCircle2 className="w-3.5 h-3.5 text-[#99A637]" />
                      )}
                      {t.monitoring_log.status} · {t.monitoring_log.hui_activity} (
                      {t.monitoring_log.credit_minutes}m)
                    </span>
                  ) : (
                    <span className="text-[11px] text-[#4B71BF] font-semibold">Pending Log</span>
                  )}

                  <button
                    type="button"
                    onClick={() => openLogger(t)}
                    className="min-h-[40px] px-3.5 py-2 rounded-lg bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile"
                  >
                    {locked && user.role !== "ADMIN_HEAD" ? "Locked" : "Log Entry"}
                  </button>
                </div>
              </div>
            );
          })}
        </div>
      )}

      {selectedTask && (
        <div
          className="fixed inset-0 z-50 bg-[#010440]/50 backdrop-blur-[1px] flex items-end sm:items-center justify-center p-0 sm:p-4"
          onClick={() => setSelectedTask(null)}
        >
          <form
            onSubmit={submitLog}
            onClick={(e) => e.stopPropagation()}
            className="bg-white rounded-t-2xl sm:rounded-2xl border border-[#CCD3D9] shadow-2xl max-w-md w-full p-5 space-y-4"
          >
            <div className="flex items-start justify-between gap-3">
              <div>
                <h3 className="text-sm font-bold text-[#010440]">
                  {selectedTask.faculty_code} ·{" "}
                  {selectedTask.short_class_label || selectedTask.task_type}
                </h3>
                <p className="text-xs text-slate-500 mt-0.5 tabular-nums">
                  Room {selectedTask.room_no || "COMMON"} · {selectedTask.start_time}–
                  {selectedTask.end_time}
                </p>
              </div>
              <button
                type="button"
                onClick={() => setSelectedTask(null)}
                className="p-1.5 rounded-lg text-slate-400 hover:bg-[#F6F8FA]"
              >
                <X className="w-4 h-4" />
              </button>
            </div>

            <div>
              <label className="block text-xs font-semibold text-[#010440] mb-1.5">
                Class Status
              </label>
              <div className="grid grid-cols-2 gap-2">
                {[
                  { id: "HELD", label: "HELD (Hua)" },
                  { id: "NAHI_HUA", label: "Nahi Hua" },
                  { id: "CHHUTTI", label: "Chhutti" },
                  { id: "CANCELLED", label: "Cancelled" },
                ].map((opt) => (
                  <button
                    key={opt.id}
                    type="button"
                    onClick={() => setStatus(opt.id)}
                    className={`min-h-[42px] px-3 py-2 rounded-lg text-xs font-semibold border btn-tactile ${
                      status === opt.id
                        ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                        : "bg-[#F6F8FA] text-[#010440] border-[#CCD3D9]"
                    }`}
                  >
                    {opt.label}
                  </button>
                ))}
              </div>
            </div>

            <div>
              <label className="block text-xs font-semibold text-[#010440] mb-1.5">
                Hui Activity
              </label>
              <select
                value={huiActivity}
                onChange={(e) => setHuiActivity(e.target.value)}
                className="w-full min-h-[42px] px-3 py-2 text-xs border border-[#CCD3D9] rounded-lg bg-white"
              >
                <option value="AS_SCHEDULED">As Scheduled</option>
                <option value="ARRANGEMENT">Arrangement (Substitute Credit Transfer)</option>
                <option value="TEST">Test</option>
                <option value="SELF_STUDY">Self Study</option>
                <option value="OTHER">Other</option>
              </select>
            </div>

            {huiActivity === "ARRANGEMENT" && (
              <div>
                <label className="block text-xs font-semibold text-[#010440] mb-1.5">
                  Substitute Faculty (Kisne liya)
                </label>
                <select
                  value={substituteId}
                  onChange={(e) => setSubstituteId(e.target.value)}
                  required
                  className="w-full min-h-[42px] px-3 py-2 text-xs border border-[#CCD3D9] rounded-lg bg-white"
                >
                  <option value="">-- Select Substitute Faculty --</option>
                  {(meta?.faculty || []).map((f) => (
                    <option key={f.id} value={f.id}>
                      {f.faculty_code} — {f.name}
                    </option>
                  ))}
                </select>
              </div>
            )}

            <div className="grid grid-cols-2 gap-3">
              <div>
                <label className="block text-xs font-semibold text-[#010440] mb-1">
                  Actual In Time
                </label>
                <input
                  type="time"
                  value={inTime}
                  onChange={(e) => setInTime(e.target.value)}
                  className="w-full min-h-[42px] px-3 py-2 text-xs border border-[#CCD3D9] rounded-lg tabular-nums"
                />
              </div>
              <div>
                <label className="block text-xs font-semibold text-[#010440] mb-1">
                  Actual Out Time
                </label>
                <input
                  type="time"
                  value={outTime}
                  onChange={(e) => setOutTime(e.target.value)}
                  className="w-full min-h-[42px] px-3 py-2 text-xs border border-[#CCD3D9] rounded-lg tabular-nums"
                />
              </div>
            </div>

            <input
              type="text"
              value={remark}
              onChange={(e) => setRemark(e.target.value)}
              placeholder="Optional remark / CCTV verification note"
              className="w-full min-h-[42px] px-3 py-2 text-xs border border-[#CCD3D9] rounded-lg"
            />

            {feedback && (
              <div className="p-3 rounded-lg bg-rose-50 border border-rose-300 text-xs font-medium text-rose-800">
                {feedback}
              </div>
            )}

            <div className="flex justify-end gap-2 pt-2">
              <button
                type="button"
                onClick={() => setSelectedTask(null)}
                className="min-h-[42px] px-4 py-2 text-xs font-semibold border border-[#CCD3D9] rounded-lg btn-tactile"
              >
                Cancel
              </button>
              <button
                type="submit"
                className="min-h-[42px] px-4 py-2 text-xs font-semibold bg-[#3B4FBF] hover:bg-[#010440] text-white rounded-lg btn-tactile"
              >
                Save Monitoring Log
              </button>
            </div>
          </form>
        </div>
      )}
    </AppShell>
  );
}
