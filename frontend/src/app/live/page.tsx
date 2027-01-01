"use client";

import { useCallback, useEffect, useMemo, useState } from "react";
import {
  ArrowLeftRight,
  Building2,
  Clock,
  DoorOpen,
  Search,
} from "lucide-react";
import { AppShell } from "@/components/AppShell";
import { LoadingState } from "@/components/LoadingState";
import { MidLectureShiftDrawer, isSlotShiftWindowOpen, type ShiftTargetSlot } from "@/components/MidLectureShiftDrawer";
import { ApiError, apiRequest } from "@/lib/api";
import { getTodayIstYmd } from "@/lib/dateIst";
import { useAuthGuard } from "@/lib/useAuthGuard";
import type { ShiftSegmentItem } from "@/lib/types";

interface LiveWingSummary {
  campus_id: number;
  campus_code: string;
  campus_name: string;
  live_count: number;
  upcoming_count: number;
  total_day_slots: number;
  occupied_rooms_count: number;
  free_rooms_count: number;
  total_rooms_count: number;
}

interface LiveDspLectureSummary {
  plan_id: number;
  plan_title: string;
  owner_faculty_code: string | null;
  owner_faculty_name: string | null;
  total_lectures: number;
  completed_lectures: number;
  default_minutes_per_lecture: number;
  week_no: number;
  lecture_no: number;
  lecture_name: string | null;
  status: string;
  completion_pct: number;
  planned_sessions: number;
  planned_minutes: number;
  actual_minutes_spent: number;
}

interface LiveBatchSummaryItem {
  campus_id: number;
  campus_code: string | null;
  batch_display: string;
  live_count: number;
  upcoming_count: number;
  total_day_slots: number;
  planned_slots_count: number;
  total_minutes: number;
  subjects: string[];
}

interface LiveSlotItem {
  id: number;
  campus_id: number;
  campus_code: string | null;
  campus_name: string | null;
  building_id: number | null;
  building_code: string | null;
  building_name: string | null;
  floor_number: number;
  floor_label: string;
  room_id: number | null;
  room_no: string;
  division_code: string | null;
  division_name: string | null;
  batch_display: string;
  short_class_label: string | null;
  subject: string | null;
  task_type: string;
  task_label: string;
  task_color: string | null;
  status: string;
  start_time: string;
  end_time: string;
  remaining_minutes: number | null;
  starts_in_minutes: number | null;
  is_live_now: boolean;
  is_upcoming: boolean;
  is_completed_time: boolean;
  faculty_id: number | null;
  faculty_code: string | null;
  faculty_name: string | null;
  substitute_faculty_code: string | null;
  substitute_faculty_name: string | null;
  teacher_on_leave: boolean;
  leave_type: string | null;
  floor_status: string | null;
  actual_in_time: string | null;
  actual_out_time: string | null;
  dsp_lecture?: LiveDspLectureSummary | null;
  dpr_task_id?: number;
  has_mid_lecture_shift?: boolean;
  shift_segments?: ShiftSegmentItem[];
}

interface FreeRoomItem {
  room_id: number;
  room_no: string;
  campus_id: number;
  campus_code: string | null;
  building_id: number | null;
  building_code: string | null;
  building_name: string | null;
  floor_number: number;
  floor_label: string;
}

interface ShiftHistoryEventItem {
  id: number;
  shift_group_uuid: string;
  schedule_date: string;
  effective_time: string;
  reason_code: string;
  reason_note: string | null;
  status: string;
  primary_dpr_task_id: number;
  campus_id: number;
  campus_code: string | null;
  initiated_by_name: string | null;
  created_at: string | null;
}

interface LiveBuildingOption {
  id: number;
  campus_id: number;
  code: string;
  name: string;
}

interface LiveClassesPayload {
  date: string;
  is_today: boolean;
  live_time_ist: string;
  checked_time_ist: string;
  is_custom_time: boolean;
  selected_campus_id: number | null;
  wing_restricted_campus_id: number | null;
  floor_label_lock: string | null;
  latest_scheduled_date: string | null;
  wings: LiveWingSummary[];
  batches_summary?: LiveBatchSummaryItem[];
  buildings: LiveBuildingOption[];
  summary: {
    live_classes_count: number;
    upcoming_classes_count: number;
    total_day_slots: number;
    occupied_rooms_count: number;
    free_rooms_count: number;
    total_rooms_count: number;
  };
  live_slots: LiveSlotItem[];
  upcoming_slots: LiveSlotItem[];
  free_rooms: FreeRoomItem[];
  all_day_slots: LiveSlotItem[];
}

export default function LiveClassesPage() {
  const { user, loading } = useAuthGuard({
    permissions: [
      "ocs_scheduler",
      "floor_manager",
      "building_incharge",
      "faculty_dpr",
      "reports_all_faculty",
    ],
  });

  const [date, setDate] = useState(() => getTodayIstYmd());
  const [customTime, setCustomTime] = useState<string>("");
  const [campusFilter, setCampusFilter] = useState<string>("ALL");
  const [buildingFilter, setBuildingFilter] = useState<string>("ALL");
  const [floorFilter, setFloorFilter] = useState<string>("ALL");
  const [search, setSearch] = useState<string>("");
  const [batchFilter, setBatchFilter] = useState<string>("ALL");
  const [viewTab, setViewTab] = useState<"live" | "upcoming" | "free" | "all" | "batches">("live");

  const [data, setData] = useState<LiveClassesPayload | null>(null);
  const [busy, setBusy] = useState(false);
  const [errMsg, setErrMsg] = useState<string | null>(null);
  const [shiftTarget, setShiftTarget] = useState<ShiftTargetSlot | null>(null);
  const [shiftNotice, setShiftNotice] = useState<string | null>(null);
  const [shiftEvents, setShiftEvents] = useState<ShiftHistoryEventItem[]>([]);
  const [reversingEventId, setReversingEventId] = useState<number | null>(null);
  const [reverseReasonMap, setReverseReasonMap] = useState<Record<number, string>>({});
  const canShiftTeacher = Boolean(
    user?.is_super_admin || user?.role === "ADMIN_HEAD" || user?.role === "ACADEMIC_HEAD"
  );

  const loadShiftHistory = useCallback(async () => {
    if (!user || !canShiftTeacher) return;
    try {
      const qs = new URLSearchParams({ date });
      if (!user.wing_restricted_campus_id && campusFilter !== "ALL") {
        qs.set("campus_id", campusFilter);
      }
      const res = await apiRequest<{ success: boolean; data: { events: ShiftHistoryEventItem[] } }>(
        `/shifts?${qs.toString()}`
      );
      setShiftEvents(res.data?.events || []);
    } catch {
      setShiftEvents([]);
    }
  }, [user, canShiftTeacher, date, campusFilter]);

  const loadLive = useCallback(async () => {
    if (!user) return;
    setBusy(true);
    setErrMsg(null);
    try {
      const qs = new URLSearchParams({ date });
      if (customTime) qs.set("time", customTime);
      if (!user.wing_restricted_campus_id && campusFilter !== "ALL") {
        qs.set("campus_id", campusFilter);
      }
      const res = await apiRequest<{ success: boolean; data: LiveClassesPayload }>(
        `/ocs/live-classes?${qs.toString()}`
      );
      setData(res.data);
    } catch (err) {
      setErrMsg(err instanceof ApiError ? err.message : "Failed to load live classes.");
    } finally {
      setBusy(false);
    }
  }, [user, date, customTime, campusFilter]);

  const handleReverseShift = useCallback(
    async (eventId: number) => {
      const reason = (reverseReasonMap[eventId] || "").trim() || "Reversed from Live Classes panel";
      setReversingEventId(eventId);
      setErrMsg(null);
      try {
        const res = await apiRequest<{ success: boolean; message: string }>(`/shifts/${eventId}/reverse`, {
          method: "POST",
          body: JSON.stringify({ reason }),
        });
        setShiftNotice(res.message || "Shift reversed and timings restored.");
        setTimeout(() => setShiftNotice(null), 5000);
        setReverseReasonMap((prev) => {
          const next = { ...prev };
          delete next[eventId];
          return next;
        });
        await Promise.all([loadLive(), loadShiftHistory()]);
      } catch (err) {
        setErrMsg(err instanceof ApiError ? err.message : "Failed to reverse shift.");
      } finally {
        setReversingEventId(null);
      }
    },
    [reverseReasonMap, loadLive, loadShiftHistory]
  );

  useEffect(() => {
    if (!user) return;
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) {
        void loadLive();
        if (canShiftTeacher) void loadShiftHistory();
      }
    });
    return () => {
      cancelled = true;
    };
  }, [user, loadLive, canShiftTeacher, loadShiftHistory]);

  // Auto-refresh every 60s when watching today's live IST time
  useEffect(() => {
    if (!user || customTime || date !== getTodayIstYmd()) return;
    const id = setInterval(() => {
      void loadLive();
    }, 60_000);
    return () => clearInterval(id);
  }, [user, customTime, date, loadLive]);

  const floorOptions = useMemo(() => {
    const set = new Set<string>();
    const add = (fl?: string | null) => {
      if (fl && fl.trim()) set.add(fl.trim());
    };
    (data?.all_day_slots || []).forEach((s) => {
      if (buildingFilter === "ALL" || String(s.building_id) === buildingFilter) {
        add(s.floor_label);
      }
    });
    (data?.free_rooms || []).forEach((r) => {
      if (buildingFilter === "ALL" || String(r.building_id) === buildingFilter) {
        add(r.floor_label);
      }
    });
    return Array.from(set).sort((a, b) => a.localeCompare(b));
  }, [data, buildingFilter]);

  const filterSlotList = useCallback(
    (list: LiveSlotItem[]) => {
      const q = search.trim().toLowerCase();
      return list.filter((s) => {
        if (buildingFilter !== "ALL" && String(s.building_id) !== buildingFilter) return false;
        if (floorFilter !== "ALL" && s.floor_label !== floorFilter) return false;
        if (batchFilter !== "ALL" && `${s.campus_id}|${s.batch_display}` !== batchFilter) return false;
        if (!q) return true;
        return [
          s.campus_code,
          s.building_code,
          s.floor_label,
          s.room_no,
          s.batch_display,
          s.subject,
          s.division_name,
          s.faculty_code,
          s.faculty_name,
          s.substitute_faculty_code,
          s.substitute_faculty_name,
          s.dsp_lecture?.lecture_name,
          s.dsp_lecture?.plan_title,
        ]
          .filter(Boolean)
          .join(" ")
          .toLowerCase()
          .includes(q);
      });
    },
    [buildingFilter, floorFilter, batchFilter, search]
  );

  const visibleBatches = useMemo(() => {
    const q = search.trim().toLowerCase();
    return (data?.batches_summary || []).filter((b) => {
      if (batchFilter !== "ALL" && `${b.campus_id}|${b.batch_display}` !== batchFilter) return false;
      if (!q) return true;
      return `${b.campus_code || ""} ${b.batch_display} ${b.subjects.join(" ")}`
        .toLowerCase()
        .includes(q);
    });
  }, [data, batchFilter, search]);

  const visibleSlots = useMemo(() => {
    if (!data) return [];
    if (viewTab === "upcoming") return filterSlotList(data.upcoming_slots);
    if (viewTab === "all") return filterSlotList(data.all_day_slots);
    return filterSlotList(data.live_slots);
  }, [data, viewTab, filterSlotList]);

  const visibleFreeRooms = useMemo(() => {
    const q = search.trim().toLowerCase();
    return (data?.free_rooms || []).filter((r) => {
      if (buildingFilter !== "ALL" && String(r.building_id) !== buildingFilter) return false;
      if (floorFilter !== "ALL" && r.floor_label !== floorFilter) return false;
      if (!q) return true;
      return `${r.campus_code || ""} ${r.building_code || ""} ${r.floor_label} ${r.room_no}`
        .toLowerCase()
        .includes(q);
    });
  }, [data, buildingFilter, floorFilter, search]);

  // Group running / filtered slots by Wing -> Building & Floor for super clean scanning
  const groupedSlots = useMemo(() => {
    const groups = new Map<
      string,
      {
        key: string;
        campusCode: string;
        buildingLabel: string;
        floorLabel: string;
        floorNumber: number;
        items: LiveSlotItem[];
      }
    >();
    for (const s of visibleSlots) {
      const campusCode = s.campus_code || "WING";
      const buildingLabel = s.building_code || "General";
      const key = `${campusCode}|${buildingLabel}|${s.floor_label}`;
      const existing = groups.get(key);
      if (existing) {
        existing.items.push(s);
      } else {
        groups.set(key, {
          key,
          campusCode,
          buildingLabel,
          floorLabel: s.floor_label,
          floorNumber: s.floor_number,
          items: [s],
        });
      }
    }
    return Array.from(groups.values()).sort(
      (a, b) =>
        a.campusCode.localeCompare(b.campusCode) ||
        a.buildingLabel.localeCompare(b.buildingLabel) ||
        a.floorNumber - b.floorNumber
    );
  }, [visibleSlots]);

  if (loading || !user) {
    return <LoadingState label="Loading Live Classes..." />;
  }

  const isLiveMode = !customTime && date === getTodayIstYmd();
  const isWingLocked = Boolean(user.wing_restricted_campus_id);

  return (
    <AppShell
      user={user}
      title="Live Classes"
      subtitle="Active classes, batches, rooms, and teachers right now"
    >
      <div className="space-y-4">
        {/* Wing-Wise Tabs (Live Count Badge on Every Wing) */}
        <div className="card-clean rounded-xl p-3 bg-white space-y-3">
          <div className="flex flex-wrap items-center gap-1.5">
            {!isWingLocked && (data?.wings.length || 0) > 1 && (
              <button
                type="button"
                onClick={() => {
                  setCampusFilter("ALL");
                  setBuildingFilter("ALL");
                  setFloorFilter("ALL");
                  setBatchFilter("ALL");
                }}
                className={`px-3 py-1.5 rounded-md border text-xs font-semibold tabular-nums transition-colors ${
                  campusFilter === "ALL"
                    ? "bg-[#3B4FBF] border-[#3B4FBF] text-white"
                    : "bg-[#F6F8FA] border-slate-200 text-[#010440] hover:border-[#3B4FBF]/45"
                }`}
              >
                All Wings ({(data?.wings || []).reduce((a, w) => a + w.live_count, 0)} live)
              </button>
            )}
            {(data?.wings || []).map((w) => {
              const active = isWingLocked || campusFilter === String(w.campus_id);
              return (
                <button
                  key={w.campus_id}
                  type="button"
                  disabled={isWingLocked}
                  onClick={() => {
                    setCampusFilter(String(w.campus_id));
                    setBuildingFilter("ALL");
                    setFloorFilter("ALL");
                    setBatchFilter("ALL");
                  }}
                  className={`inline-flex items-center gap-1.5 px-3 py-1.5 rounded-md border text-xs font-semibold tabular-nums transition-colors ${
                    active
                      ? "bg-[#3B4FBF] border-[#3B4FBF] text-white"
                      : "bg-white border-slate-200 text-[#010440] hover:border-[#3B4FBF]/45"
                  }`}
                >
                  <span>{w.campus_code}</span>
                  <span
                    className={`px-1.5 py-0.5 rounded-md text-[10px] font-semibold ${
                      active
                        ? "bg-white/20 text-white"
                        : w.live_count > 0
                          ? "bg-[#99A637]/20 text-[#495113]"
                          : "bg-slate-100 text-slate-500"
                    }`}
                  >
                    {w.live_count} live
                  </span>
                </button>
              );
            })}
          </div>

          {/* Date, Time Check, Building, Floor & Search Strip (2x2 on mobile) */}
          <div className="grid grid-cols-2 lg:grid-cols-12 gap-2 pt-2.5 border-t border-slate-200/70 text-xs">
            <input
              type="date"
              aria-label="Schedule date"
              value={date}
              onChange={(e) => {
                setDate(e.target.value);
                setBatchFilter("ALL");
              }}
              className="lg:col-span-2 w-full min-w-0 px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white font-medium text-[#010440] tabular-nums"
            />
            <div className="lg:col-span-3 flex items-center gap-1.5 min-w-0">
              <input
                type="time"
                aria-label="Check time (IST)"
                value={customTime || data?.checked_time_ist || ""}
                onChange={(e) => setCustomTime(e.target.value)}
                className="flex-1 min-w-0 px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white font-medium text-[#010440] tabular-nums"
              />
              {!isLiveMode && (
                <button
                  type="button"
                  onClick={() => {
                    setDate(getTodayIstYmd());
                    setCustomTime("");
                  }}
                  className="px-2.5 py-1.5 rounded-lg border-0 bg-[#99A637] hover:bg-[#828e2b] text-[#010440] font-semibold whitespace-nowrap shrink-0"
                >
                  Now
                </button>
              )}
            </div>
            <select
              aria-label="Filter building"
              value={buildingFilter}
              onChange={(e) => {
                setBuildingFilter(e.target.value);
                setFloorFilter("ALL");
              }}
              className="lg:col-span-2 w-full min-w-0 px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white font-medium text-[#010440]"
            >
              <option value="ALL">All Blocks ({data?.buildings.length || 0})</option>
              {(data?.buildings || []).map((b) => (
                <option key={b.id} value={String(b.id)}>
                  {b.code} — {b.name}
                </option>
              ))}
            </select>
            <select
              aria-label="Filter floor"
              value={floorFilter}
              onChange={(e) => setFloorFilter(e.target.value)}
              className="lg:col-span-2 w-full min-w-0 px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white font-medium text-[#010440]"
            >
              <option value="ALL">All Floors ({floorOptions.length})</option>
              {floorOptions.map((fl) => (
                <option key={fl} value={fl}>
                  {fl}
                </option>
              ))}
            </select>
            <div className="col-span-2 lg:col-span-3 relative">
              <Search className="w-3.5 h-3.5 text-slate-400 absolute left-2.5 top-2" />
              <input
                type="text"
                value={search}
                onChange={(e) => setSearch(e.target.value)}
                placeholder="Room, batch, lecture, teacher..."
                className="w-full pl-8 pr-2.5 py-1.5 border border-slate-200 rounded-lg bg-[#F6F8FA] focus:bg-white focus:border-[#3B4FBF] outline-none text-[#010440]"
              />
            </div>
          </div>

          {(data?.batches_summary?.length || 0) > 0 && (
            <div className="flex flex-wrap items-center gap-2 pt-2 border-t border-slate-100 text-xs">
              <label
                htmlFor="live-batch-filter"
                className="text-[11px] font-bold uppercase text-[#4B71BF] shrink-0"
              >
                Batch Filter:
              </label>
              <select
                id="live-batch-filter"
                aria-label="Filter batch"
                value={batchFilter}
                onChange={(e) => setBatchFilter(e.target.value)}
                className="w-full sm:w-auto sm:min-w-[260px] sm:max-w-[380px] px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white font-medium text-[#010440] tabular-nums focus:border-[#3B4FBF] outline-none"
              >
                <option value="ALL">
                  All Batches ({data?.batches_summary?.length || 0})
                </option>
                {(data?.batches_summary || []).map((b) => {
                  const key = `${b.campus_id}|${b.batch_display}`;
                  const wingPrefix =
                    !isWingLocked && campusFilter === "ALL" && b.campus_code
                      ? `${b.campus_code} · `
                      : "";
                  const countText =
                    b.live_count > 0
                      ? `${b.live_count} live / ${b.total_day_slots}`
                      : `${b.total_day_slots}`;
                  return (
                    <option key={key} value={key}>
                      {wingPrefix}
                      {b.batch_display} ({countText})
                    </option>
                  );
                })}
              </select>
              {batchFilter !== "ALL" && (
                <button
                  type="button"
                  onClick={() => setBatchFilter("ALL")}
                  className="text-xs font-semibold text-rose-700 hover:underline whitespace-nowrap"
                >
                  Clear Batch
                </button>
              )}
            </div>
          )}
        </div>

        {/* Summary KPI Strip & View Tabs (unified flat app theme) */}
        <div className="grid grid-cols-2 lg:grid-cols-5 gap-2">
          {[
            {
              id: "live" as const,
              dot: "bg-[#99A637]",
              label: "Running Now",
              value: data?.summary.live_classes_count ?? 0,
              sub: `${data?.summary.occupied_rooms_count ?? 0} room(s) occupied`,
            },
            {
              id: "batches" as const,
              dot: "bg-[#3B4FBF]",
              label: "Batches & Lectures",
              value: data?.batches_summary?.length ?? 0,
              sub: "Classes & plan per batch",
            },
            {
              id: "upcoming" as const,
              dot: "bg-[#4B71BF]",
              label: "Starting ≤ 30 min",
              value: data?.summary.upcoming_classes_count ?? 0,
              sub: "Next batch entering soon",
            },
            {
              id: "free" as const,
              dot: "bg-[#99A637]",
              label: "Free Rooms Now",
              value: data?.summary.free_rooms_count ?? 0,
              sub: `Out of ${data?.summary.total_rooms_count ?? 0} active rooms`,
            },
            {
              id: "all" as const,
              dot: "bg-slate-400",
              label: "All Day Slots",
              value: data?.summary.total_day_slots ?? 0,
              sub: `${date} full schedule`,
            },
          ].map((kpi) => {
            const active = viewTab === kpi.id;
            return (
              <button
                key={kpi.id}
                type="button"
                onClick={() => setViewTab(kpi.id)}
                className={`text-left px-3 py-2.5 rounded-md border transition-colors min-w-0 ${
                  active
                    ? "bg-[#EEF2FF] border-[#3B4FBF] text-[#010440]"
                    : "bg-white border-slate-200 text-[#010440] hover:border-[#3B4FBF]/45"
                }`}
              >
                <div className="flex items-center gap-1.5 min-w-0">
                  <span className={`w-1.5 h-1.5 rounded-full shrink-0 ${active ? "bg-[#3B4FBF]" : kpi.dot}`} />
                  <span className={`text-xs font-medium truncate ${active ? "text-[#3B4FBF]" : "text-slate-500"}`}>
                    {kpi.label}
                  </span>
                </div>
                <div className="text-lg font-semibold text-[#010440] tabular-nums mt-0.5">
                  {kpi.value}
                </div>
                <div className="text-[11px] text-slate-500 truncate tabular-nums">
                  {kpi.sub}
                </div>
              </button>
            );
          })}
        </div>

        {errMsg && (
          <div role="alert" className="px-3.5 py-2.5 rounded-lg border border-rose-200 bg-rose-50 text-xs font-semibold text-rose-800">
            {errMsg}
          </div>
        )}

        {busy && !data ? (
          <LoadingState label="Checking live rooms & running batches..." />
        ) : viewTab === "batches" ? (
          <div className="space-y-3">
            {visibleBatches.length === 0 ? (
              <div className="card-clean rounded-xl p-10 bg-white text-center text-xs text-slate-500">
                No batch classes found for this date.
              </div>
            ) : (
              visibleBatches.map((b) => {
                const batchSlots = filterSlotList(
                  (data?.all_day_slots || []).filter(
                    (s) => s.campus_id === b.campus_id && s.batch_display === b.batch_display
                  )
                );
                return (
                  <div
                    key={`${b.campus_id}-${b.batch_display}`}
                    className="card-clean rounded-xl bg-white overflow-hidden"
                  >
                    <div className="px-4 py-3 bg-[#F6F8FA]/70 border-b border-[#CCD3D9]/50 text-[#010440] flex flex-wrap items-center justify-between gap-2 text-xs">
                      <div className="flex flex-wrap items-center gap-2 min-w-0">
                        <span className="px-1.5 py-0.5 rounded-md bg-[#EEF2FF] text-[#3B4FBF] border border-[#3B4FBF]/20 text-[10px] font-semibold">
                          {b.campus_code}
                        </span>
                        <strong className="text-sm truncate text-[#010440]">{b.batch_display}</strong>
                        <span className="text-[11px] text-slate-500 tabular-nums">
                          {b.subjects.join(" · ") || "General"}
                        </span>
                      </div>
                      <div className="flex flex-wrap items-center gap-1.5 text-[10px] font-semibold tabular-nums">
                        {b.live_count > 0 && (
                          <span className="px-2 py-0.5 rounded-md bg-[#99A637]/20 text-[#495113] border border-[#99A637]/35">
                            {b.live_count} live
                          </span>
                        )}
                        <span className="px-2 py-0.5 rounded-md bg-white border border-slate-200 text-slate-600">
                          {b.total_day_slots} class{b.total_day_slots === 1 ? "" : "es"} · {b.total_minutes}m
                        </span>
                        <span className="px-2 py-0.5 rounded-md bg-[#EEF2FF] text-[#3B4FBF] border border-[#3B4FBF]/20">
                          {b.planned_slots_count}/{b.total_day_slots} planned
                        </span>
                      </div>
                    </div>
                    <div className="divide-y divide-slate-100">
                      {batchSlots.map((s) => (
                        <div
                          key={s.id}
                          className="px-3.5 py-2.5 flex flex-wrap items-center justify-between gap-2 text-xs"
                        >
                          <div className="min-w-0 space-y-0.5">
                            <div className="flex flex-wrap items-center gap-2">
                              <span className="font-bold text-[#010440] tabular-nums">
                                {s.start_time}–{s.end_time}
                              </span>
                              <span className="px-1.5 py-0.5 rounded-md bg-[#F6F8FA] border border-slate-200 text-[10px] font-bold text-[#010440]">
                                {s.room_no}
                              </span>
                              <strong className="text-[#3B4FBF]">{s.subject || s.task_label}</strong>
                              <span className="text-slate-600">
                                {s.faculty_code || "TBA"} ({s.faculty_name || "Unassigned"})
                              </span>
                            </div>
                            {s.dsp_lecture ? (
                              <div className="text-[11px] font-semibold text-[#495113] tabular-nums">
                                Lecture: W{s.dsp_lecture.week_no}·L{s.dsp_lecture.lecture_no}{" "}
                                {s.dsp_lecture.lecture_name || ""} · {s.dsp_lecture.completion_pct}%{" "}
                                ({s.dsp_lecture.actual_minutes_spent}/{s.dsp_lecture.planned_minutes}m · Plan: {s.dsp_lecture.plan_title})
                              </div>
                            ) : (
                              <div className="text-[10px] font-semibold text-amber-800">
                                No Lecture Plan assigned for this subject/teacher yet
                              </div>
                            )}
                          </div>
                          <span
                            className={`px-2 py-0.5 rounded-md text-[10px] font-bold tabular-nums shrink-0 ${
                              s.is_live_now
                                ? "bg-[#99A637]/25 text-[#495113]"
                                : s.is_upcoming
                                  ? "bg-[#EEF2FF] text-[#3B4FBF]"
                                  : "bg-slate-100 text-slate-500"
                            }`}
                          >
                            {s.is_live_now
                              ? `LIVE · ${s.remaining_minutes ?? 0}m left`
                              : s.is_upcoming
                                ? `In ${s.starts_in_minutes ?? 0}m`
                                : "Done"}
                          </span>
                        </div>
                      ))}
                    </div>
                  </div>
                );
              })
            )}
          </div>
        ) : viewTab === "free" ? (
          <div className="card-clean rounded-xl p-4 bg-white space-y-3">
            <div className="flex items-center justify-between gap-2 text-xs">
              <span className="font-bold text-[#010440] flex items-center gap-1.5">
                <DoorOpen className="w-4 h-4 text-[#495113]" />
                Free Rooms at {data?.checked_time_ist} IST ({visibleFreeRooms.length})
              </span>
            </div>
            {visibleFreeRooms.length === 0 ? (
              <div className="py-8 text-center text-xs text-slate-500">
                No free rooms match the current filters.
              </div>
            ) : (
              <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 xl:grid-cols-6 gap-2.5">
                {visibleFreeRooms.map((r) => (
                  <div
                    key={r.room_id}
                    className="p-2.5 rounded-lg border border-slate-200 bg-[#F6F8FA] text-xs"
                  >
                    <div className="text-[10px] font-bold text-[#4B71BF] truncate">
                      {r.campus_code} · {r.building_code || "Block"}
                    </div>
                    <div className="font-bold text-[#010440] text-sm tabular-nums mt-0.5">
                      {r.room_no}
                    </div>
                    <div className="text-[10px] text-slate-500 truncate">{r.floor_label}</div>
                  </div>
                ))}
              </div>
            )}
          </div>
        ) : groupedSlots.length === 0 ? (
          <div className="card-clean rounded-xl p-10 bg-white text-center space-y-3 text-xs">
            <Clock className="w-7 h-7 text-slate-400 mx-auto" />
            <div className="text-sm font-semibold text-[#010440]">
              {viewTab === "live"
                ? `No classes running right now (${data?.checked_time_ist || "--:--"} IST)`
                : viewTab === "upcoming"
                  ? "No classes starting in the next 30 minutes"
                  : "No scheduled classes found for this date"}
            </div>
            <div className="flex flex-wrap items-center justify-center gap-2">
              {(data?.summary.total_day_slots || 0) > 0 && viewTab !== "all" && (
                <button
                  type="button"
                  onClick={() => setViewTab("all")}
                  className="px-3 py-1.5 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white font-bold"
                >
                  Show All {data?.summary.total_day_slots} Slots of {date}
                </button>
              )}
              {data?.latest_scheduled_date && data.latest_scheduled_date !== date && (
                <button
                  type="button"
                  onClick={() => {
                    setDate(data.latest_scheduled_date!);
                    setCustomTime("10:00");
                    setViewTab("live");
                  }}
                  className="px-3 py-1.5 rounded-lg border border-slate-300 bg-white hover:border-[#3B4FBF] text-[#010440] font-bold tabular-nums"
                >
                  Check Latest Scheduled Date ({data.latest_scheduled_date})
                </button>
              )}
            </div>
          </div>
        ) : (
          <div className="space-y-4">
            {groupedSlots.map((grp) => (
              <div key={grp.key} className="space-y-2">
                <div className="px-3.5 py-2 rounded-md bg-[#F6F8FA] border border-slate-200 text-[#010440] flex flex-wrap items-center justify-between gap-2 text-xs">
                  <div className="flex items-center gap-2 font-semibold">
                    <Building2 className="w-3.5 h-3.5 text-[#3B4FBF]" />
                    <span>{grp.campusCode}</span>
                    <span className="text-slate-300">·</span>
                    <span>{grp.buildingLabel}</span>
                    <span className="text-slate-300">·</span>
                    <span className="text-slate-500">{grp.floorLabel}</span>
                  </div>
                  <span className="tabular-nums text-[11px] font-medium text-slate-500">
                    {grp.items.length} class{grp.items.length === 1 ? "" : "es"}
                  </span>
                </div>

                <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-3">
                  {grp.items.map((s) => (
                    <div
                      key={s.id}
                      className={`card-clean rounded-xl p-4 bg-white border-l-[3px] space-y-2 ${
                        s.is_live_now
                          ? "border-l-[#99A637]"
                          : s.is_upcoming
                            ? "border-l-[#3B4FBF]"
                            : "border-l-slate-300"
                      }`}
                    >
                      <div className="flex items-center justify-between gap-2">
                        <div className="flex items-center gap-2 min-w-0">
                          <span className="px-2 py-0.5 rounded-lg bg-[#EEF2FF] text-[#3B4FBF] border border-[#3B4FBF]/20 text-xs font-semibold tabular-nums shrink-0">
                            {s.room_no}
                          </span>
                          {s.division_name && (
                            <span className="text-[10px] font-bold text-[#4B71BF] truncate">
                              {s.division_name}
                            </span>
                          )}
                        </div>
                        <span
                          className={`px-2 py-0.5 rounded-lg text-[10px] font-bold tabular-nums shrink-0 ${
                            s.is_live_now
                              ? "bg-[#99A637]/25 text-[#495113]"
                              : s.is_upcoming
                                ? "bg-[#EEF2FF] text-[#3B4FBF]"
                                : "bg-slate-100 text-slate-500"
                          }`}
                        >
                          {s.is_live_now
                            ? `LIVE · ${s.remaining_minutes ?? 0}m left`
                            : s.is_upcoming
                              ? `In ${s.starts_in_minutes ?? 0}m`
                              : "Completed"}
                        </span>
                      </div>

                      <div>
                        <div className="text-sm font-bold text-[#010440] leading-snug">
                          {s.batch_display}
                        </div>
                        <div className="text-[11px] text-slate-600 tabular-nums mt-0.5">
                          {s.start_time}–{s.end_time}
                          {s.subject ? ` · ${s.subject}` : ""}
                          {s.task_label ? ` · ${s.task_label}` : ""}
                        </div>
                        {s.dsp_lecture ? (
                          <div
                            className={`mt-1.5 px-2 py-1 rounded-lg border text-[10px] font-bold tabular-nums ${
                              s.dsp_lecture.completion_pct >= 100
                                ? "bg-[#99A637]/15 border-[#99A637]/50 text-[#495113]"
                                : s.dsp_lecture.completion_pct > 0
                                  ? "bg-[#EEF2FF] border-[#3B4FBF]/30 text-[#3B4FBF]"
                                  : "bg-[#F6F8FA] border-slate-200 text-[#010440]"
                            }`}
                            title={`Plan: ${s.dsp_lecture.plan_title}`}
                          >
                            W{s.dsp_lecture.week_no}·L{s.dsp_lecture.lecture_no}{" "}
                            {s.dsp_lecture.lecture_name || ""} · {s.dsp_lecture.completion_pct}% (
                            {s.dsp_lecture.actual_minutes_spent}/{s.dsp_lecture.planned_minutes}m)
                          </div>
                        ) : (
                          s.task_type === "OFFLINE_CLASS" && (
                            <div className="mt-1.5 px-2 py-0.5 rounded-lg border border-amber-200 bg-amber-50/70 text-[10px] font-semibold text-amber-900 inline-block">
                              No Lecture Plan Assigned
                            </div>
                          )
                        )}
                      </div>

                      <div className="pt-2 border-t border-slate-100 flex flex-wrap items-center justify-between gap-2 text-[11px]">
                        <div className="flex items-center gap-1.5 min-w-0">
                          <span
                            className={`px-1.5 py-0.5 rounded-md border font-bold text-[10px] shrink-0 ${
                              s.teacher_on_leave
                                ? "bg-rose-50 border-rose-300 text-rose-800 line-through"
                                : "bg-[#F6F8FA] border-slate-200 text-[#010440]"
                            }`}
                          >
                            {s.faculty_code || "TBA"}
                          </span>
                          <span className="truncate text-slate-700 font-medium">
                            {s.faculty_name || "Unassigned"}
                          </span>
                        </div>

                        <div className="flex items-center gap-1 shrink-0">
                          {s.has_mid_lecture_shift && s.shift_segments && s.shift_segments.length > 0 && (
                            <span className="px-1.5 py-0.5 rounded-md bg-indigo-50 border border-[#3B4FBF]/40 text-[#3B4FBF] font-bold text-[10px]">
                              Shifted ({s.shift_segments.map((sg) => `${sg.assigned_faculty_code || "SS"} ${sg.duration_minutes}m`).join(" → ")})
                            </span>
                          )}
                          {canShiftTeacher && !s.is_completed_time && isSlotShiftWindowOpen(data?.date || date, s.end_time, s.start_time) && (
                            <button
                              type="button"
                              onClick={() =>
                                setShiftTarget({
                                  dpr_task_id: s.dpr_task_id ?? s.id,
                                  schedule_date: data?.date || date,
                                  campus_id: s.campus_id,
                                  campus_code: s.campus_code,
                                  building_code: s.building_code,
                                  room_no: s.room_no,
                                  batch_display: s.batch_display,
                                  subject: s.subject,
                                  task_type: s.task_type,
                                  start_time: s.start_time,
                                  end_time: s.end_time,
                                  faculty_id: s.faculty_id,
                                  faculty_code: s.faculty_code,
                                  faculty_name: s.faculty_name,
                                  shift_segments: s.shift_segments,
                                })
                              }
                              className="inline-flex items-center gap-1 px-2 py-0.5 rounded-md bg-[#3B4FBF] hover:bg-[#010440] text-white text-[10px] font-semibold btn-tactile"
                            >
                              <ArrowLeftRight className="w-3 h-3" />
                              Shift
                            </button>
                          )}
                          {s.substitute_faculty_code && (
                            <span className="px-1.5 py-0.5 rounded-md bg-amber-50 border border-amber-300 text-amber-900 font-bold text-[10px]">
                              Sub: {s.substitute_faculty_code}
                            </span>
                          )}
                          {s.teacher_on_leave && !s.substitute_faculty_code && (
                            <span className="px-1.5 py-0.5 rounded-md bg-rose-50 border border-rose-300 text-rose-800 font-bold text-[10px]">
                              {s.leave_type || "Leave"}
                            </span>
                          )}
                          {s.floor_status && (
                            <span
                              className={`px-1.5 py-0.5 rounded-md font-bold text-[10px] ${
                                s.floor_status === "HELD"
                                  ? "bg-[#99A637]/20 text-[#495113]"
                                  : "bg-slate-100 text-slate-700"
                              }`}
                            >
                              {s.floor_status}
                            </span>
                          )}
                        </div>
                      </div>
                    </div>
                  ))}
                </div>
              </div>
            ))}
          </div>
        )}
        {canShiftTeacher && shiftEvents.length > 0 && (
          <div className="mt-4 rounded-xl border border-slate-200 bg-white p-3.5 space-y-2.5 text-xs">
            <div className="flex items-center justify-between gap-2">
              <div className="font-bold text-[#010440] flex items-center gap-1.5">
                <ArrowLeftRight className="w-3.5 h-3.5 text-[#3B4FBF]" />
                <span>Shift History ({date})</span>
              </div>
              <span className="text-[11px] text-slate-500 tabular-nums">{shiftEvents.length} event(s)</span>
            </div>
            <div className="divide-y divide-slate-100">
              {shiftEvents.map((ev) => (
                <div key={ev.id} className="py-2 flex flex-wrap items-center justify-between gap-2">
                  <div className="min-w-0 space-y-0.5">
                    <div className="flex flex-wrap items-center gap-1.5">
                      <span className="font-mono font-bold text-[#010440] tabular-nums">
                        {ev.effective_time}
                      </span>
                      <span className="px-1.5 py-0.5 rounded bg-slate-100 text-slate-700 font-semibold text-[10px]">
                        {ev.campus_code || "WING"}
                      </span>
                      <span className="font-semibold text-slate-700">{ev.reason_code.replace(/_/g, " ")}</span>
                      <span
                        className={`px-1.5 py-0.5 rounded text-[10px] font-bold ${
                          ev.status === "APPLIED"
                            ? "bg-emerald-50 text-emerald-800 border border-emerald-200"
                            : "bg-slate-100 text-slate-500 border border-slate-200"
                        }`}
                      >
                        {ev.status}
                      </span>
                    </div>
                    <div className="text-[11px] text-slate-500">
                      Task #{ev.primary_dpr_task_id}
                      {ev.initiated_by_name ? ` · by ${ev.initiated_by_name}` : ""}
                      {ev.created_at ? ` · ${ev.created_at}` : ""}
                      {ev.reason_note ? ` · ${ev.reason_note}` : ""}
                    </div>
                  </div>
                  {ev.status === "APPLIED" && (
                    <div className="flex items-center gap-1.5 shrink-0">
                      <input
                        type="text"
                        value={reverseReasonMap[ev.id] || ""}
                        onChange={(e) =>
                          setReverseReasonMap((prev) => ({ ...prev, [ev.id]: e.target.value }))
                        }
                        placeholder="Reversal reason..."
                        aria-label={`Reversal reason for shift ${ev.id}`}
                        className="w-40 px-2 py-1 border border-slate-200 rounded-md bg-[#F6F8FA] text-[11px]"
                      />
                      <button
                        type="button"
                        disabled={reversingEventId === ev.id}
                        onClick={() => void handleReverseShift(ev.id)}
                        className="px-2.5 py-1 rounded-md border border-rose-300 bg-rose-50 hover:bg-rose-100 text-rose-800 font-semibold text-[11px] disabled:opacity-50"
                      >
                        {reversingEventId === ev.id ? "Reversing..." : "Reverse"}
                      </button>
                    </div>
                  )}
                </div>
              ))}
            </div>
          </div>
        )}
        {shiftNotice && (
          <div className="fixed bottom-4 right-4 z-50 px-4 py-2.5 rounded-xl bg-[#010440] text-white text-xs font-semibold shadow-lg">
            {shiftNotice}
          </div>
        )}
      </div>
      <MidLectureShiftDrawer
        open={Boolean(shiftTarget)}
        target={shiftTarget}
        onClose={() => setShiftTarget(null)}
        onShifted={async (msg) => {
          setShiftNotice(msg);
          setTimeout(() => setShiftNotice(null), 5000);
          await Promise.all([loadLive(), loadShiftHistory()]);
        }}
      />
    </AppShell>
  );
}
