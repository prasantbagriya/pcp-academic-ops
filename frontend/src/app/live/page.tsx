"use client";

import { useCallback, useEffect, useMemo, useState } from "react";
import {
  Building2,
  Clock,
  DoorOpen,
  Radio,
  RefreshCw,
  Search,
  Users,
} from "lucide-react";
import { AppShell } from "@/components/AppShell";
import { LoadingState } from "@/components/LoadingState";
import { ApiError, apiRequest } from "@/lib/api";
import { getTodayIstYmd } from "@/lib/dateIst";
import { useAuthGuard } from "@/lib/useAuthGuard";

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
  student_count: number | null;
  actual_in_time: string | null;
  actual_out_time: string | null;
  dsp_lecture?: LiveDspLectureSummary | null;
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

  useEffect(() => {
    if (!user) return;
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) void loadLive();
    });
    return () => {
      cancelled = true;
    };
  }, [user, loadLive]);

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
        if (batchFilter !== "ALL" && s.batch_display !== batchFilter) return false;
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
      if (batchFilter !== "ALL" && b.batch_display !== batchFilter) return false;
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
      title="Live Classes Now (Wing-Wise)"
      subtitle="Dekhein is samay kis wing, block, floor aur room me kaun sa batch & teacher chal raha hai"
      headerActions={
        <div className="flex items-center gap-1.5 flex-wrap">
          <span
            className={`inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-[4px] border text-[11px] font-bold tabular-nums ${
              isLiveMode
                ? "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                : "bg-[#EEF2FF] border-[#3B4FBF]/40 text-[#3B4FBF]"
            }`}
          >
            <Radio className={`w-3.5 h-3.5 ${isLiveMode ? "text-[#495113]" : "text-[#3B4FBF]"}`} />
            {isLiveMode
              ? `LIVE ${data?.checked_time_ist || "--:--"} IST`
              : `Viewing ${data?.checked_time_ist || customTime || "--:--"} IST`}
          </span>
          <button
            type="button"
            onClick={() => void loadLive()}
            disabled={busy}
            className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-[4px] border border-slate-200 bg-white hover:border-[#3B4FBF] text-xs font-semibold text-[#010440] disabled:opacity-60"
          >
            <RefreshCw className={`w-3.5 h-3.5 text-[#3B4FBF] ${busy ? "animate-spin" : ""}`} />
            Refresh
          </button>
        </div>
      }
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
                }}
                className={`px-3 py-1.5 rounded-[5px] border text-xs font-bold tabular-nums transition-colors ${
                  campusFilter === "ALL"
                    ? "bg-[#010440] border-[#010440] text-white"
                    : "bg-[#F6F8FA] border-slate-200 text-[#010440] hover:border-[#3B4FBF]"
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
                  }}
                  className={`inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[5px] border text-xs font-bold tabular-nums transition-colors ${
                    active
                      ? "bg-[#3B4FBF] border-[#3B4FBF] text-white"
                      : "bg-white border-slate-200 text-[#010440] hover:border-[#3B4FBF]"
                  }`}
                >
                  <span>{w.campus_code}</span>
                  <span
                    className={`px-1.5 py-0.5 rounded-[3px] text-[10px] font-bold ${
                      active
                        ? "bg-white/20 text-white"
                        : w.live_count > 0
                          ? "bg-[#99A637]/25 text-[#495113]"
                          : "bg-slate-100 text-slate-500"
                    }`}
                  >
                    {w.live_count} live
                  </span>
                </button>
              );
            })}
          </div>

          {/* Date, Time Check, Building, Floor & Search Strip */}
          <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-12 gap-2 pt-2.5 border-t border-slate-200/70 text-xs">
            <input
              type="date"
              aria-label="Schedule date"
              value={date}
              onChange={(e) => setDate(e.target.value)}
              className="lg:col-span-2 px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white font-semibold text-[#010440] tabular-nums"
            />
            <div className="lg:col-span-3 flex items-center gap-1.5">
              <input
                type="time"
                aria-label="Check time (IST)"
                value={customTime || data?.checked_time_ist || ""}
                onChange={(e) => setCustomTime(e.target.value)}
                className="flex-1 min-w-0 px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white font-semibold text-[#010440] tabular-nums"
              />
              {!isLiveMode && (
                <button
                  type="button"
                  onClick={() => {
                    setDate(getTodayIstYmd());
                    setCustomTime("");
                  }}
                  className="px-2.5 py-1.5 rounded-[4px] border-0 bg-[#99A637] hover:bg-[#828e2b] text-[#010440] font-bold whitespace-nowrap"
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
              className="lg:col-span-2 px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white font-semibold text-[#010440]"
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
              className="lg:col-span-2 px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white font-semibold text-[#010440]"
            >
              <option value="ALL">All Floors ({floorOptions.length})</option>
              {floorOptions.map((fl) => (
                <option key={fl} value={fl}>
                  {fl}
                </option>
              ))}
            </select>
            <div className="lg:col-span-3 relative">
              <Search className="w-3.5 h-3.5 text-[#4B71BF] absolute left-2.5 top-2" />
              <input
                type="text"
                value={search}
                onChange={(e) => setSearch(e.target.value)}
                placeholder="Room, batch, lecture, teacher..."
                className="w-full pl-8 pr-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-[#F6F8FA] focus:bg-white focus:border-[#3B4FBF] outline-none"
              />
            </div>
          </div>

          {(data?.batches_summary?.length || 0) > 0 && (
            <div className="flex flex-wrap items-center gap-1.5 pt-2 border-t border-slate-100 text-[11px]">
              <span className="text-[10px] font-bold uppercase text-[#4B71BF] mr-1">
                Batch Filter:
              </span>
              <button
                type="button"
                onClick={() => setBatchFilter("ALL")}
                className={`px-2 py-0.5 rounded-[4px] border font-bold ${
                  batchFilter === "ALL"
                    ? "bg-[#010440] border-[#010440] text-white"
                    : "bg-white border-slate-200 text-slate-600 hover:border-[#3B4FBF]"
                }`}
              >
                All ({data?.batches_summary?.length || 0})
              </button>
              {(data?.batches_summary || []).slice(0, 12).map((b) => {
                const isSel = batchFilter === b.batch_display;
                return (
                  <button
                    key={`${b.campus_id}-${b.batch_display}`}
                    type="button"
                    onClick={() => setBatchFilter(isSel ? "ALL" : b.batch_display)}
                    className={`px-2 py-0.5 rounded-[4px] border font-semibold tabular-nums ${
                      isSel
                        ? "bg-[#3B4FBF] border-[#3B4FBF] text-white"
                        : "bg-[#F6F8FA] border-slate-200 text-[#010440] hover:border-[#3B4FBF]"
                    }`}
                  >
                    {b.batch_display} ({b.live_count > 0 ? `${b.live_count} live / ` : ""}{b.total_day_slots})
                  </button>
                );
              })}
              {batchFilter !== "ALL" && (
                <button
                  type="button"
                  onClick={() => setBatchFilter("ALL")}
                  className="text-[10px] font-bold text-rose-700 hover:underline ml-1"
                >
                  Clear Batch
                </button>
              )}
            </div>
          )}
        </div>

        {/* Summary KPI Strip & View Tabs */}
        <div className="grid grid-cols-2 lg:grid-cols-5 gap-2.5">
          <button
            type="button"
            onClick={() => setViewTab("live")}
            className={`text-left p-3 rounded-[8px] border transition-all ${
              viewTab === "live"
                ? "bg-[#010440] border-[#010440] text-white shadow-sm"
                : "bg-white border-slate-200 text-[#010440] hover:border-[#3B4FBF]"
            }`}
          >
            <div className={`text-[10px] font-bold uppercase ${viewTab === "live" ? "text-[#99A637]" : "text-slate-500"}`}>
              Running Now
            </div>
            <div className="text-xl font-bold tabular-nums mt-0.5">
              {data?.summary.live_classes_count ?? 0}
            </div>
            <div className={`text-[11px] tabular-nums ${viewTab === "live" ? "text-[#CCD3D9]" : "text-slate-500"}`}>
              {data?.summary.occupied_rooms_count ?? 0} room(s) occupied
            </div>
          </button>

          <button
            type="button"
            onClick={() => setViewTab("batches")}
            className={`text-left p-3 rounded-[8px] border transition-all ${
              viewTab === "batches"
                ? "bg-[#010440] border-[#010440] text-white shadow-sm"
                : "bg-white border-slate-200 text-[#010440] hover:border-[#3B4FBF]"
            }`}
          >
            <div className={`text-[10px] font-bold uppercase ${viewTab === "batches" ? "text-[#99A637]" : "text-slate-500"}`}>
              Batches &amp; Lectures
            </div>
            <div className="text-xl font-bold tabular-nums mt-0.5">
              {data?.batches_summary?.length ?? 0}
            </div>
            <div className={`text-[11px] tabular-nums ${viewTab === "batches" ? "text-[#CCD3D9]" : "text-slate-500"}`}>
              Classes &amp; plan per batch
            </div>
          </button>

          <button
            type="button"
            onClick={() => setViewTab("upcoming")}
            className={`text-left p-3 rounded-[8px] border transition-all ${
              viewTab === "upcoming"
                ? "bg-[#3B4FBF] border-[#3B4FBF] text-white shadow-sm"
                : "bg-white border-slate-200 text-[#010440] hover:border-[#3B4FBF]"
            }`}
          >
            <div className={`text-[10px] font-bold uppercase ${viewTab === "upcoming" ? "text-white/80" : "text-slate-500"}`}>
              Starting ≤ 30 min
            </div>
            <div className="text-xl font-bold tabular-nums mt-0.5">
              {data?.summary.upcoming_classes_count ?? 0}
            </div>
            <div className={`text-[11px] ${viewTab === "upcoming" ? "text-white/80" : "text-slate-500"}`}>
              Next batch entering soon
            </div>
          </button>

          <button
            type="button"
            onClick={() => setViewTab("free")}
            className={`text-left p-3 rounded-[8px] border transition-all ${
              viewTab === "free"
                ? "bg-[#99A637] border-[#99A637] text-[#010440] shadow-sm"
                : "bg-white border-slate-200 text-[#010440] hover:border-[#99A637]"
            }`}
          >
            <div className={`text-[10px] font-bold uppercase ${viewTab === "free" ? "text-[#010440]" : "text-slate-500"}`}>
              Free Rooms Now
            </div>
            <div className="text-xl font-bold tabular-nums mt-0.5">
              {data?.summary.free_rooms_count ?? 0}
            </div>
            <div className={`text-[11px] tabular-nums ${viewTab === "free" ? "text-[#010440]/80" : "text-slate-500"}`}>
              Out of {data?.summary.total_rooms_count ?? 0} active rooms
            </div>
          </button>

          <button
            type="button"
            onClick={() => setViewTab("all")}
            className={`text-left p-3 rounded-[8px] border transition-all ${
              viewTab === "all"
                ? "bg-[#010440] border-[#010440] text-white shadow-sm"
                : "bg-white border-slate-200 text-[#010440] hover:border-[#3B4FBF]"
            }`}
          >
            <div className={`text-[10px] font-bold uppercase ${viewTab === "all" ? "text-[#CCD3D9]" : "text-slate-500"}`}>
              All Day Slots
            </div>
            <div className="text-xl font-bold tabular-nums mt-0.5">
              {data?.summary.total_day_slots ?? 0}
            </div>
            <div className={`text-[11px] tabular-nums ${viewTab === "all" ? "text-[#CCD3D9]" : "text-slate-500"}`}>
              {date} full schedule
            </div>
          </button>
        </div>

        {errMsg && (
          <div role="alert" className="px-3.5 py-2.5 rounded-[5px] border border-rose-200 bg-rose-50 text-xs font-semibold text-rose-800">
            {errMsg}
          </div>
        )}

        {busy && !data ? (
          <LoadingState label="Checking live rooms & running batches..." />
        ) : viewTab === "batches" ? (
          <div className="space-y-3">
            {visibleBatches.length === 0 ? (
              <div className="card-clean rounded-xl p-10 bg-white text-center text-xs text-slate-500">
                Is date par koi batch classes nahi mili.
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
                    className="card-clean rounded-[8px] bg-white overflow-hidden"
                  >
                    <div className="px-3.5 py-2.5 bg-[#010440] text-white flex flex-wrap items-center justify-between gap-2 text-xs">
                      <div className="flex flex-wrap items-center gap-2 min-w-0">
                        <span className="px-1.5 py-0.5 rounded-[3px] bg-white/15 text-[10px] font-bold">
                          {b.campus_code}
                        </span>
                        <strong className="text-sm truncate">{b.batch_display}</strong>
                        <span className="text-[11px] text-[#CCD3D9] tabular-nums">
                          {b.subjects.join(" · ") || "General"}
                        </span>
                      </div>
                      <div className="flex flex-wrap items-center gap-1.5 text-[10px] font-bold tabular-nums">
                        {b.live_count > 0 && (
                          <span className="px-2 py-0.5 rounded-[3px] bg-[#99A637] text-[#010440]">
                            {b.live_count} live
                          </span>
                        )}
                        <span className="px-2 py-0.5 rounded-[3px] bg-white/15 text-white">
                          {b.total_day_slots} class{b.total_day_slots === 1 ? "" : "es"} · {b.total_minutes}m
                        </span>
                        <span className="px-2 py-0.5 rounded-[3px] bg-[#3B4FBF] text-white">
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
                              <span className="px-1.5 py-0.5 rounded-[3px] bg-[#F6F8FA] border border-slate-200 text-[10px] font-bold text-[#010440]">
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
                            className={`px-2 py-0.5 rounded-[3px] text-[10px] font-bold tabular-nums shrink-0 ${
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
                    className="p-2.5 rounded-[6px] border border-slate-200 bg-[#F6F8FA] text-xs"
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
            <Clock className="w-7 h-7 text-[#4B71BF] mx-auto" />
            <div className="text-sm font-bold text-[#010440]">
              {viewTab === "live"
                ? `Is samay (${data?.checked_time_ist || "--:--"} IST) koi class running nahi hai`
                : viewTab === "upcoming"
                  ? "Agle 30 minute me koi class start nahi ho rahi"
                  : "Is date par koi scheduled class nahi mili"}
            </div>
            <div className="flex flex-wrap items-center justify-center gap-2">
              {(data?.summary.total_day_slots || 0) > 0 && viewTab !== "all" && (
                <button
                  type="button"
                  onClick={() => setViewTab("all")}
                  className="px-3 py-1.5 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white font-bold"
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
                  className="px-3 py-1.5 rounded-[4px] border border-slate-300 bg-white hover:border-[#3B4FBF] text-[#010440] font-bold tabular-nums"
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
                <div className="px-3.5 py-2 rounded-[6px] bg-[#010440] text-white flex flex-wrap items-center justify-between gap-2 text-xs">
                  <div className="flex items-center gap-2 font-bold">
                    <Building2 className="w-3.5 h-3.5 text-[#99A637]" />
                    <span>{grp.campusCode}</span>
                    <span className="text-white/40">·</span>
                    <span>{grp.buildingLabel}</span>
                    <span className="text-white/40">·</span>
                    <span className="text-[#CCD3D9]">{grp.floorLabel}</span>
                  </div>
                  <span className="tabular-nums text-[11px] font-semibold text-[#CCD3D9]">
                    {grp.items.length} class{grp.items.length === 1 ? "" : "es"}
                  </span>
                </div>

                <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-3">
                  {grp.items.map((s) => (
                    <div
                      key={s.id}
                      className={`card-clean rounded-[8px] p-3.5 bg-white border-l-4 space-y-2 ${
                        s.is_live_now
                          ? "border-l-[#99A637]"
                          : s.is_upcoming
                            ? "border-l-[#3B4FBF]"
                            : "border-l-slate-300"
                      }`}
                    >
                      <div className="flex items-center justify-between gap-2">
                        <div className="flex items-center gap-2 min-w-0">
                          <span className="px-2 py-0.5 rounded-[4px] bg-[#010440] text-white text-xs font-bold tabular-nums shrink-0">
                            {s.room_no}
                          </span>
                          {s.division_name && (
                            <span className="text-[10px] font-bold text-[#4B71BF] truncate">
                              {s.division_name}
                            </span>
                          )}
                        </div>
                        <span
                          className={`px-2 py-0.5 rounded-[4px] text-[10px] font-bold tabular-nums shrink-0 ${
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
                            className={`mt-1.5 px-2 py-1 rounded-[4px] border text-[10px] font-bold tabular-nums ${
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
                            <div className="mt-1.5 px-2 py-0.5 rounded-[4px] border border-amber-200 bg-amber-50/70 text-[10px] font-semibold text-amber-900 inline-block">
                              No Lecture Plan Assigned
                            </div>
                          )
                        )}
                      </div>

                      <div className="pt-2 border-t border-slate-100 flex flex-wrap items-center justify-between gap-2 text-[11px]">
                        <div className="flex items-center gap-1.5 min-w-0">
                          <span
                            className={`px-1.5 py-0.5 rounded-[3px] border font-bold text-[10px] shrink-0 ${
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
                          {s.substitute_faculty_code && (
                            <span className="px-1.5 py-0.5 rounded-[3px] bg-amber-50 border border-amber-300 text-amber-900 font-bold text-[10px]">
                              Sub: {s.substitute_faculty_code}
                            </span>
                          )}
                          {s.teacher_on_leave && !s.substitute_faculty_code && (
                            <span className="px-1.5 py-0.5 rounded-[3px] bg-rose-50 border border-rose-300 text-rose-800 font-bold text-[10px]">
                              {s.leave_type || "Leave"}
                            </span>
                          )}
                          {s.floor_status && (
                            <span
                              className={`px-1.5 py-0.5 rounded-[3px] font-bold text-[10px] ${
                                s.floor_status === "HELD"
                                  ? "bg-[#99A637]/20 text-[#495113]"
                                  : "bg-slate-100 text-slate-700"
                              }`}
                            >
                              {s.floor_status}
                            </span>
                          )}
                          {typeof s.student_count === "number" && s.student_count > 0 && (
                            <span className="inline-flex items-center gap-0.5 px-1.5 py-0.5 rounded-[3px] bg-[#EEF2FF] text-[#3B4FBF] font-bold text-[10px] tabular-nums">
                              <Users className="w-2.5 h-2.5" />
                              {s.student_count}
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
      </div>
    </AppShell>
  );
}
