"use client";

import Link from "next/link";
import { useCallback, useEffect, useMemo, useState } from "react";
import {
  AlertTriangle,
  BellRing,
  Building2,
  ExternalLink,
  Plus,
  Search,
  Send,
  Trash2,
  Video,
  X,
} from "lucide-react";
import { useRouter } from "next/navigation";
import { AppShell } from "@/components/AppShell";
import { ApiError, apiRequest, IS_STATIC_EXPORT, navigateClientHref } from "@/lib/api";
import { useAuthGuard } from "@/lib/useAuthGuard";
import type {
  BootstrapData,
  ClashDetails,
  OcsDivision,
  OcsSlotItem,
  TaskType,
} from "@/lib/types";

interface MatrixColumn {
  room_id: number;
  building_id: number;
  building_code: string;
  building_name: string;
  room_no: string;
  room_type: string;
  label: string;
}

interface MatrixResponse {
  division: OcsDivision | null;
  schedule_date: string;
  columns: MatrixColumn[];
  time_rows: string[];
  slots: OcsSlotItem[];
}

export default function OcsMatrixPage() {
  const router = useRouter();
  const { user, loading } = useAuthGuard(["ADMIN_HEAD"]);
  const [meta, setMeta] = useState<BootstrapData | null>(null);
  const [selectedDivId, setSelectedDivId] = useState<number>(0);
  const [scheduleDate, setScheduleDate] = useState("2026-12-08");
  const [matrix, setMatrix] = useState<MatrixResponse | null>(null);
  const [busy, setBusy] = useState(false);

  const [selectedBuildingCode, setSelectedBuildingCode] = useState<string>("ALL");
  const [gridSearch, setGridSearch] = useState("");
  const [showEmptyRooms, setShowEmptyRooms] = useState(false);

  const [statusBanner, setStatusBanner] = useState<{
    type: "ok" | "err";
    text: string;
  } | null>(null);

  const [drawerOpen, setDrawerOpen] = useState(false);
  const [editingSlot, setEditingSlot] = useState<OcsSlotItem | null>(null);
  const [formBuildingId, setFormBuildingId] = useState<number>(0);
  const [formRoomId, setFormRoomId] = useState<number>(0);
  const [formFacultyId, setFormFacultyId] = useState<string>("");
  const [formBatch, setFormBatch] = useState("");
  const [formShortLabel, setFormShortLabel] = useState("");
  const [formSubject, setFormSubject] = useState("");
  const [formTaskType, setFormTaskType] = useState<TaskType>("OFFLINE_CLASS");
  const [formExecCampusId, setFormExecCampusId] = useState<string>("");
  const [formStartTime, setFormStartTime] = useState("08:00");
  const [formEndTime, setFormEndTime] = useState("09:20");
  const [allowClash, setAllowClash] = useState(false);
  const [clashPreview, setClashPreview] = useState<ClashDetails | null>(null);
  const [saving, setSaving] = useState(false);

  const [publishStage, setPublishStage] = useState("TARGET_5PM");
  const [publishing, setPublishing] = useState(false);

  useEffect(() => {
    if (!user) return;
    apiRequest<{ success: boolean; data: BootstrapData }>("/meta/bootstrap")
      .then((res) => {
        setMeta(res.data);
        if (res.data.ocs_divisions.length > 0) {
          setSelectedDivId((prev) => prev || res.data.ocs_divisions[0].id);
        }
        if (
          res.data.available_dates.length > 0 &&
          !res.data.available_dates.includes("2026-12-08")
        ) {
          setScheduleDate(res.data.available_dates[0]);
        }
      })
      .catch(() => {});
  }, [user]);

  const loadMatrix = useCallback(async () => {
    if (!selectedDivId || !scheduleDate) return;
    setBusy(true);
    try {
      const res = await apiRequest<{ success: boolean; data: MatrixResponse }>(
        `/ocs/matrix?division_id=${selectedDivId}&date=${encodeURIComponent(scheduleDate)}`
      );
      setMatrix(res.data);
    } catch (err) {
      setStatusBanner({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to load OCS matrix.",
      });
    } finally {
      setBusy(false);
    }
  }, [selectedDivId, scheduleDate]);

  useEffect(() => {
    if (!user || selectedDivId <= 0) return;
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) void loadMatrix();
    });
    return () => {
      cancelled = true;
    };
  }, [user, selectedDivId, scheduleDate, loadMatrix]);

  const division = matrix?.division;

  const divisionCampusRooms = useMemo(() => {
    if (!meta || !division) return [];
    return meta.rooms.filter((r) => r.campus_id === division.campus_id);
  }, [meta, division]);

  const divisionBuildings = useMemo(() => {
    if (!meta || !division) return [];
    return meta.buildings.filter((b) => b.campus_id === division.campus_id);
  }, [meta, division]);

  const { slotLookup, roomSlotCounts, clashCount } = useMemo(() => {
    const map = new Map<string, OcsSlotItem[]>();
    const counts = new Map<number, number>();
    let clashes = 0;

    if (matrix) {
      for (const slot of matrix.slots) {
        const key = `${slot.time_key}::${slot.room_id ?? "none"}`;
        const arr = map.get(key) || [];
        arr.push(slot);
        map.set(key, arr);

        if (slot.room_id) {
          counts.set(slot.room_id, (counts.get(slot.room_id) || 0) + 1);
        }
        if (slot.has_fac_clash || slot.has_room_clash) {
          clashes++;
        }
      }
    }

    return { slotLookup: map, roomSlotCounts: counts, clashCount: clashes };
  }, [matrix]);

  const matrixBuildings = useMemo(() => {
    if (!matrix) return [];
    const seen = new Map<string, string>();
    for (const c of matrix.columns) {
      if (!seen.has(c.building_code)) {
        seen.set(c.building_code, c.building_name || c.building_code);
      }
    }
    return Array.from(seen.entries()).map(([code, name]) => ({ code, name }));
  }, [matrix]);

  const visibleColumns = useMemo(() => {
    if (!matrix) return [];
    const base = matrix.columns.filter((col) => {
      if (selectedBuildingCode !== "ALL" && col.building_code !== selectedBuildingCode) {
        return false;
      }
      if (!showEmptyRooms && (roomSlotCounts.get(col.room_id) || 0) === 0) {
        return false;
      }
      return true;
    });

    return [...base].sort((a, b) => {
      const ca = roomSlotCounts.get(a.room_id) || 0;
      const cb = roomSlotCounts.get(b.room_id) || 0;
      if (cb !== ca) return cb - ca;
      return a.label.localeCompare(b.label);
    });
  }, [matrix, selectedBuildingCode, showEmptyRooms, roomSlotCounts]);

  useEffect(() => {
    if (!drawerOpen || !division || !formStartTime || !formEndTime || formStartTime >= formEndTime) {
      return;
    }

    const timer = setTimeout(() => {
      apiRequest<{ success: boolean; data: ClashDetails }>("/ocs/slots/check-clash", {
        method: "POST",
        body: JSON.stringify({
          schedule_date: scheduleDate,
          faculty_id: formFacultyId ? Number(formFacultyId) : null,
          campus_id: division.campus_id,
          building_id: formBuildingId || null,
          room_id: formRoomId || null,
          start_time: formStartTime,
          end_time: formEndTime,
          task_type: formTaskType,
          ignore_ocs_slot_id: editingSlot?.id ?? null,
        }),
      })
        .then((res) => setClashPreview(res.data))
        .catch(() => {});
    }, 200);

    return () => clearTimeout(timer);
  }, [
    drawerOpen,
    division,
    scheduleDate,
    formFacultyId,
    formBuildingId,
    formRoomId,
    formStartTime,
    formEndTime,
    formTaskType,
    editingSlot,
  ]);

  function openCreateDrawer(
    presetTimeKey?: string,
    presetRoomId?: number,
    presetBuildingId?: number
  ) {
    if (!division) return;
    setEditingSlot(null);
    const defaultRoom =
      divisionCampusRooms.find((r) => r.id === presetRoomId) || divisionCampusRooms[0];
    setFormBuildingId(
      presetBuildingId || defaultRoom?.building_id || divisionBuildings[0]?.id || 0
    );
    setFormRoomId(presetRoomId || defaultRoom?.id || 0);
    setFormFacultyId("");
    setFormBatch("");
    setFormShortLabel(division.stream === "JEE" ? "11th JEE" : "11th NEET");
    setFormSubject("");
    setFormTaskType("OFFLINE_CLASS");
    setFormExecCampusId(String(division.campus_id));
    if (presetTimeKey && presetTimeKey.includes("-")) {
      const [s, e] = presetTimeKey.split("-");
      setFormStartTime(s);
      setFormEndTime(e);
    } else {
      setFormStartTime("08:00");
      setFormEndTime("09:20");
    }
    setAllowClash(false);
    setClashPreview(null);
    setDrawerOpen(true);
  }

  function openEditDrawer(slot: OcsSlotItem) {
    setEditingSlot(slot);
    setFormBuildingId(slot.building_id);
    setFormRoomId(slot.room_id || 0);
    setFormFacultyId(slot.faculty_id ? String(slot.faculty_id) : "");
    setFormBatch(slot.batch_display || "");
    setFormShortLabel(slot.short_class_label || "");
    setFormSubject(slot.subject || "");
    setFormTaskType(slot.task_type);
    setFormExecCampusId(String(slot.execution_campus_id || slot.campus_id));
    setFormStartTime(slot.start_time);
    setFormEndTime(slot.end_time);
    setAllowClash(false);
    setClashPreview(null);
    setDrawerOpen(true);
  }

  async function saveSlot(e: React.FormEvent) {
    e.preventDefault();
    if (!division) return;
    setSaving(true);
    setStatusBanner(null);

    const payload = {
      ocs_division_id: division.id,
      schedule_date: scheduleDate,
      campus_id: division.campus_id,
      building_id: formBuildingId,
      room_id: formRoomId || null,
      batch_display: formBatch || null,
      short_class_label: formShortLabel || null,
      faculty_id: formFacultyId ? Number(formFacultyId) : null,
      subject: formSubject || null,
      task_type: formTaskType,
      execution_campus_id: formExecCampusId ? Number(formExecCampusId) : division.campus_id,
      start_time: formStartTime,
      end_time: formEndTime,
      allow_clash: allowClash,
    };

    try {
      if (editingSlot) {
        await apiRequest(`/ocs/slots/${editingSlot.id}`, {
          method: "PUT",
          body: JSON.stringify(payload),
        });
      } else {
        await apiRequest("/ocs/slots", {
          method: "POST",
          body: JSON.stringify(payload),
        });
      }
      setDrawerOpen(false);
      setStatusBanner({
        type: "ok",
        text: "OCS slot saved and synced to Faculty DPR.",
      });
      await loadMatrix();
    } catch (err) {
      if (err instanceof ApiError && err.status === 409) {
        const clashData = (err.data as { data?: ClashDetails })?.data;
        if (clashData) setClashPreview(clashData);
        setStatusBanner({
          type: "err",
          text: "Clash detected! Inspect details in drawer or confirm Override.",
        });
      } else {
        setStatusBanner({
          type: "err",
          text: err instanceof Error ? err.message : "Failed to save OCS slot.",
        });
      }
    } finally {
      setSaving(false);
    }
  }

  async function deleteSlot() {
    if (!editingSlot) return;
    setSaving(true);
    try {
      await apiRequest(`/ocs/slots/${editingSlot.id}`, { method: "DELETE" });
      setDrawerOpen(false);
      setStatusBanner({ type: "ok", text: "Slot removed & Faculty DPR updated." });
      await loadMatrix();
    } catch (err) {
      setStatusBanner({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to delete slot.",
      });
    } finally {
      setSaving(false);
    }
  }

  async function handlePublish() {
    setPublishing(true);
    setStatusBanner(null);
    try {
      const res = await apiRequest<{
        success: boolean;
        data: { slots_count: number; tasks_count: number; notified_teachers_count: number };
      }>("/ocs/publish", {
        method: "POST",
        body: JSON.stringify({
          schedule_date: scheduleDate,
          stage: publishStage,
          campus_id: division?.campus_id ?? null,
        }),
      });
      setStatusBanner({
        type: "ok",
        text: `Published (${publishStage}): ${res.data.slots_count} OCS slots / ${res.data.tasks_count} DPR tasks. Web Push + WhatsApp queued for ${res.data.notified_teachers_count} teachers.`,
      });
      await loadMatrix();
    } catch (err) {
      setStatusBanner({
        type: "err",
        text: err instanceof Error ? err.message : "Publish failed.",
      });
    } finally {
      setPublishing(false);
    }
  }

  if (loading || !user) {
    return <div className="p-8 text-sm text-slate-500">Loading OCS workspace...</div>;
  }

  const normalizedSearch = gridSearch.trim().toLowerCase();

  return (
    <AppShell
      user={user}
      title="7 OCS Excel-Matrix Grids"
      subtitle="Room-time timetable canvas synced live with Faculty DPR timelines"
      headerActions={
        <div className="flex items-center gap-2">
          <input
            type="date"
            value={scheduleDate}
            onChange={(e) => setScheduleDate(e.target.value)}
            className="px-2.5 py-1.5 text-xs font-medium border border-[#CCD3D9] rounded-lg bg-white text-[#010440] tabular-nums"
          />
          <button
            type="button"
            onClick={() => openCreateDrawer()}
            className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile"
          >
            <Plus className="w-3.5 h-3.5" />
            Add Slot
          </button>
        </div>
      }
    >
      {/* Clean Division Switcher & Toolbar */}
      <div className="card-clean rounded-xl p-3.5 mb-4 space-y-3">
        <div className="flex flex-col lg:flex-row lg:items-center justify-between gap-2.5">
          <div className="flex flex-nowrap sm:flex-wrap overflow-x-auto ocs-scroll items-center gap-1.5 pb-1 sm:pb-0">
            {(meta?.ocs_divisions || []).map((div) => {
              const active = div.id === selectedDivId;
              return (
                <button
                  key={div.id}
                  type="button"
                  onClick={() => {
                    setSelectedDivId(div.id);
                    setSelectedBuildingCode("ALL");
                  }}
                  className={`shrink-0 whitespace-nowrap px-3 min-h-[36px] py-1.5 rounded-lg text-xs font-semibold border btn-tactile ${
                    active
                      ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                      : "bg-[#F6F8FA] text-[#010440] border-[#CCD3D9]/80 hover:border-[#4B71BF]"
                  }`}
                >
                  {div.name}
                </button>
              );
            })}
          </div>

          <div className="flex flex-wrap items-center gap-2">
            <select
              value={publishStage}
              onChange={(e) => setPublishStage(e.target.value)}
              className="px-2.5 py-1.5 text-xs border border-[#CCD3D9] rounded-lg bg-white text-[#010440] font-medium"
            >
              <option value="TARGET_5PM">5:00 PM Target Publish</option>
              <option value="FINAL_10PM">10:00 PM Final Cutoff</option>
              <option value="MORNING_EMERGENCY">Morning Emergency Update</option>
            </select>
            <button
              type="button"
              onClick={handlePublish}
              disabled={publishing}
              className="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-lg bg-[#99A637] hover:bg-[#88942e] text-[#010440] text-xs font-bold btn-tactile disabled:opacity-60"
            >
              <Send className="w-3.5 h-3.5" />
              {publishing ? "Publishing..." : "Publish & Alert"}
            </button>
          </div>
        </div>

        <div className="flex flex-col lg:flex-row lg:items-center justify-between gap-2.5 pt-2.5 border-t border-[#CCD3D9]/50">
          <div className="flex flex-nowrap sm:flex-wrap overflow-x-auto ocs-scroll items-center gap-1.5 pb-1 sm:pb-0">
            <span className="shrink-0 whitespace-nowrap inline-flex items-center gap-1 text-[11px] font-semibold text-slate-500 mr-1">
              <Building2 className="w-3.5 h-3.5 text-[#4B71BF]" />
              Block:
            </span>
            <button
              type="button"
              onClick={() => setSelectedBuildingCode("ALL")}
              className={`shrink-0 whitespace-nowrap px-2.5 min-h-[34px] py-1 rounded-md text-[11px] font-semibold border btn-tactile ${
                selectedBuildingCode === "ALL"
                  ? "bg-[#010440] text-white border-[#010440]"
                  : "bg-white text-slate-600 border-[#CCD3D9] hover:border-[#4B71BF]"
              }`}
            >
              All ({matrix?.columns.length || 0})
            </button>
            {matrixBuildings.map((b) => (
              <button
                key={b.code}
                type="button"
                onClick={() => setSelectedBuildingCode(b.code)}
                className={`shrink-0 whitespace-nowrap px-2.5 min-h-[34px] py-1 rounded-md text-[11px] font-semibold border btn-tactile ${
                  selectedBuildingCode === b.code
                    ? "bg-[#010440] text-white border-[#010440]"
                    : "bg-white text-slate-600 border-[#CCD3D9] hover:border-[#4B71BF]"
                }`}
              >
                {b.code}
              </button>
            ))}
          </div>

          <div className="flex flex-wrap items-center gap-3">
            <div className="relative">
              <Search className="w-3.5 h-3.5 text-[#4B71BF] absolute left-2.5 top-2" />
              <input
                type="text"
                value={gridSearch}
                onChange={(e) => setGridSearch(e.target.value)}
                placeholder="Highlight faculty, batch..."
                className="pl-8 pr-3 py-1 text-xs border border-[#CCD3D9] rounded-lg bg-[#F6F8FA] focus:bg-white w-48 sm:w-56 focus:outline-none focus:border-[#3B4FBF]"
              />
            </div>

            <label className="inline-flex items-center gap-1.5 text-xs font-medium text-slate-600 cursor-pointer select-none">
              <input
                type="checkbox"
                checked={showEmptyRooms}
                onChange={(e) => setShowEmptyRooms(e.target.checked)}
                className="rounded border-[#CCD3D9] text-[#3B4FBF]"
              />
              Show Empty Rooms
            </label>
          </div>
        </div>
      </div>

      {statusBanner && (
        <div
          className={`mb-4 px-4 py-2.5 rounded-xl border text-xs font-medium flex items-center justify-between gap-2 ${
            statusBanner.type === "ok"
              ? "bg-[#99A637]/15 border-[#99A637]/40 text-[#010440]"
              : "bg-rose-50 border-rose-200 text-rose-900"
          }`}
        >
          <div className="flex items-center gap-2">
            <BellRing className="w-4 h-4 shrink-0" />
            <span>{statusBanner.text}</span>
          </div>
          <button
            type="button"
            onClick={() => setStatusBanner(null)}
            className="text-slate-500 hover:text-slate-800"
          >
            <X className="w-3.5 h-3.5" />
          </button>
        </div>
      )}

      {/* Ultra-Clean Excel Matrix Grid */}
      <div className="card-clean rounded-xl overflow-hidden">
        <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-[#CCD3D9]/60 flex flex-wrap items-center justify-between gap-2 text-xs">
          <div className="flex flex-wrap items-center gap-3 text-slate-600 tabular-nums">
            <span>
              <strong className="text-[#010440]">{matrix?.slots.length || 0}</strong> slots
            </span>
            <span className="text-[#CCD3D9]">/</span>
            <span>
              <strong className="text-[#010440]">{visibleColumns.length}</strong> of{" "}
              {matrix?.columns.length || 0} rooms
            </span>
            <span className="text-[#CCD3D9]">/</span>
            <span>
              <strong className="text-[#010440]">{matrix?.time_rows.length || 0}</strong> windows
            </span>
            {clashCount > 0 && (
              <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-md bg-rose-100 text-rose-800 font-bold text-[11px]">
                <AlertTriangle className="w-3 h-3" />
                {clashCount} Clash
              </span>
            )}
          </div>

          <div className="flex items-center gap-4 text-[11px] text-slate-500">
            <span className="inline-flex items-center gap-1.5">
              <span className="w-2.5 h-2.5 rounded-xs bg-[#4B71BF]" /> Class
            </span>
            <span className="inline-flex items-center gap-1.5">
              <span className="w-2.5 h-2.5 rounded-xs bg-[#99A637]" /> Recording
            </span>
            <span className="inline-flex items-center gap-1.5">
              <span className="w-2.5 h-2.5 rounded-xs bg-rose-500" /> Clash
            </span>
          </div>
        </div>

        <div className="overflow-x-auto ocs-scroll max-h-[68vh]">
          {busy ? (
            <div className="p-12 text-center text-sm text-slate-500">Loading matrix...</div>
          ) : !matrix || visibleColumns.length === 0 ? (
            <div className="p-12 text-center space-y-2">
              <p className="text-sm font-medium text-slate-600">
                No populated rooms match the current filter on {scheduleDate}.
              </p>
              <button
                type="button"
                onClick={() => setShowEmptyRooms(true)}
                className="text-xs font-semibold text-[#3B4FBF] hover:underline"
              >
                Show empty rooms to assign new slots
              </button>
            </div>
          ) : (
            <table className="w-full border-collapse text-xs">
              <thead className="sticky top-0 z-20 bg-[#010440] text-white">
                <tr>
                  <th className="sticky left-0 z-30 bg-[#010440] border-b border-r border-white/15 px-3 py-2.5 text-left font-mono text-[11px] w-[120px] min-w-[120px]">
                    TIME
                  </th>
                  {visibleColumns.map((col) => {
                    const count = roomSlotCounts.get(col.room_id) || 0;
                    return (
                      <th
                        key={`${col.building_id}-${col.room_id}`}
                        className="border-b border-r border-white/10 px-3 py-2 text-left min-w-[180px]"
                      >
                        <div className="flex items-center justify-between gap-2">
                          <span className="text-[10px] uppercase tracking-wider text-[#CCD3D9]/80 font-semibold">
                            {col.building_code}
                          </span>
                          <span className="text-[10px] font-mono px-1.5 py-0.5 rounded bg-[#3B4FBF]/40 text-white tabular-nums">
                            {count}
                          </span>
                        </div>
                        <div className="font-bold text-white truncate mt-0.5">{col.room_no}</div>
                      </th>
                    );
                  })}
                </tr>
              </thead>
              <tbody>
                {matrix.time_rows.map((timeKey) => (
                  <tr key={timeKey}>
                    <td className="sticky left-0 z-10 bg-[#F6F8FA] border-b border-r border-[#CCD3D9]/70 px-3 py-2.5 font-mono font-bold text-[#010440] align-top tabular-nums">
                      {timeKey}
                    </td>
                    {visibleColumns.map((col) => {
                      const cellSlots = slotLookup.get(`${timeKey}::${col.room_id}`) || [];
                      return (
                        <td
                          key={`${timeKey}-${col.room_id}`}
                          className="border-b border-r border-[#CCD3D9]/50 p-2 align-top bg-[#F6F8FA]/40"
                        >
                          <div className="space-y-1.5">
                            {cellSlots.map((slot) => {
                              const clash = slot.has_fac_clash || slot.has_room_clash;
                              const isRec = slot.task_type === "VIDEO_RECORDING";

                              const haystack = [
                                slot.faculty_code,
                                slot.faculty_name,
                                slot.batch_display,
                                slot.short_class_label,
                                slot.subject,
                              ]
                                .filter(Boolean)
                                .join(" ")
                                .toLowerCase();

                              const isMatch =
                                !normalizedSearch || haystack.includes(normalizedSearch);

                              return (
                                <button
                                  key={slot.id}
                                  type="button"
                                  onClick={() => openEditDrawer(slot)}
                                  className={`w-full text-left p-2.5 rounded-lg border btn-tactile transition-opacity ${
                                    isMatch ? "opacity-100" : "opacity-25"
                                  } ${
                                    normalizedSearch && isMatch
                                      ? "ring-2 ring-[#3B4FBF] ring-offset-1"
                                      : ""
                                  } ${
                                    clash
                                      ? "bg-rose-50/85 border-rose-300 hover:border-rose-400 text-rose-950"
                                      : isRec
                                      ? "bg-white border-[#99A637]/60 hover:border-[#99A637] text-[#010440]"
                                      : "bg-white border-[#CCD3D9] hover:border-[#3B4FBF] text-[#010440]"
                                  }`}
                                >
                                  <div className="flex items-center justify-between gap-1.5">
                                    <span className="font-mono font-bold text-xs text-[#010440]">
                                      {slot.faculty_code || "UNASSIGNED"}
                                    </span>
                                    <span
                                      className={`text-[10px] px-1.5 py-0.5 rounded font-semibold truncate max-w-[96px] ${
                                        isRec
                                          ? "bg-[#99A637]/15 text-[#495113]"
                                          : "bg-[#99A637]/15 text-[#495113]"
                                      }`}
                                    >
                                      {slot.short_class_label || (isRec ? "Recording" : "Class")}
                                    </span>
                                  </div>

                                  <div className="text-[11px] font-medium text-slate-700 truncate mt-1">
                                    {slot.batch_display || slot.subject || slot.task_type}
                                  </div>

                                  <div className="flex items-center justify-between mt-1 text-[10px] text-slate-400">
                                    <span className="inline-flex items-center gap-1 truncate">
                                      {isRec && <Video className="w-3 h-3 text-[#99A637]" />}
                                      {slot.subject || "—"}
                                    </span>
                                    {slot.status === "DRAFT" && (
                                      <span className="font-mono text-[#3B4FBF]">DRAFT</span>
                                    )}
                                  </div>

                                  {clash && (
                                    <div className="mt-1.5 inline-flex items-center gap-1 text-[10px] font-bold text-rose-700">
                                      <AlertTriangle className="w-3 h-3" />
                                      {slot.has_fac_clash ? "FAC CLASH" : "ROOM CLASH"}
                                    </div>
                                  )}
                                </button>
                              );
                            })}

                            {cellSlots.length === 0 && (
                              <button
                                type="button"
                                onClick={() =>
                                  openCreateDrawer(timeKey, col.room_id, col.building_id)
                                }
                                className="w-full h-11 rounded-lg border border-dashed border-[#CCD3D9] hover:border-[#3B4FBF] hover:bg-white text-[#CCD3D9] hover:text-[#3B4FBF] flex items-center justify-center btn-tactile"
                                title="Assign class in this cell"
                              >
                                <Plus className="w-3.5 h-3.5" />
                              </button>
                            )}
                          </div>
                        </td>
                      );
                    })}
                  </tr>
                ))}
              </tbody>
            </table>
          )}
        </div>
      </div>

      {/* Right Slide-Over Slot Inspector Drawer */}
      {drawerOpen && division && (
        <div
          className="fixed inset-0 z-50 bg-[#010440]/40 flex justify-end"
          onClick={() => setDrawerOpen(false)}
        >
          <div
            className="bg-white h-full max-w-md w-full border-l border-[#CCD3D9] flex flex-col"
            onClick={(e) => e.stopPropagation()}
          >
            <div className="px-5 py-4 bg-[#010440] text-white flex items-center justify-between">
              <div>
                <h3 className="text-sm font-bold">
                  {editingSlot ? `Edit Slot #${editingSlot.id}` : "Create OCS Slot"}
                </h3>
                <p className="text-[11px] text-[#CCD3D9]/80 mt-0.5">
                  {division.name} · <span className="tabular-nums">{scheduleDate}</span>
                </p>
              </div>
              <button
                type="button"
                onClick={() => setDrawerOpen(false)}
                className="p-1.5 rounded-lg hover:bg-white/10"
              >
                <X className="w-4 h-4" />
              </button>
            </div>

            <form
              onSubmit={saveSlot}
              className="flex-1 overflow-y-auto ocs-scroll p-5 space-y-4"
            >
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className="block text-xs font-semibold text-[#010440] mb-1">
                    Task Type
                  </label>
                  <select
                    value={formTaskType}
                    onChange={(e) => setFormTaskType(e.target.value as TaskType)}
                    className="w-full px-2.5 py-2 text-xs border border-[#CCD3D9] rounded-lg bg-white"
                  >
                    <option value="OFFLINE_CLASS">Offline Class</option>
                    <option value="VIDEO_RECORDING">Video Recording (Studio)</option>
                  </select>
                </div>

                <div>
                  <label className="block text-xs font-semibold text-[#010440] mb-1">
                    Execution Campus
                  </label>
                  <select
                    value={formExecCampusId}
                    onChange={(e) => setFormExecCampusId(e.target.value)}
                    className="w-full px-2.5 py-2 text-xs border border-[#CCD3D9] rounded-lg bg-white"
                  >
                    {(meta?.campuses || []).map((c) => (
                      <option key={c.id} value={c.id}>
                        {c.code} — {c.name}
                      </option>
                    ))}
                  </select>
                </div>
              </div>

              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className="block text-xs font-semibold text-[#010440] mb-1">
                    Building
                  </label>
                  <select
                    value={formBuildingId}
                    onChange={(e) => {
                      const bId = Number(e.target.value);
                      setFormBuildingId(bId);
                      const firstRoom = divisionCampusRooms.find((r) => r.building_id === bId);
                      setFormRoomId(firstRoom?.id || 0);
                    }}
                    className="w-full px-2.5 py-2 text-xs border border-[#CCD3D9] rounded-lg bg-white"
                  >
                    {divisionBuildings.map((b) => (
                      <option key={b.id} value={b.id}>
                        {b.code} — {b.name}
                      </option>
                    ))}
                  </select>
                </div>

                <div>
                  <label className="block text-xs font-semibold text-[#010440] mb-1">Room</label>
                  <select
                    value={formRoomId}
                    onChange={(e) => setFormRoomId(Number(e.target.value))}
                    className="w-full px-2.5 py-2 text-xs border border-[#CCD3D9] rounded-lg bg-white"
                  >
                    {divisionCampusRooms
                      .filter((r) => r.building_id === formBuildingId)
                      .map((r) => (
                        <option key={r.id} value={r.id}>
                          {r.room_no} ({r.room_type})
                        </option>
                      ))}
                  </select>
                </div>
              </div>

              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className="block text-xs font-semibold text-[#010440] mb-1">
                    Start Time
                  </label>
                  <input
                    type="time"
                    value={formStartTime}
                    onChange={(e) => setFormStartTime(e.target.value)}
                    required
                    className="w-full px-2.5 py-2 text-xs border border-[#CCD3D9] rounded-lg tabular-nums"
                  />
                </div>
                <div>
                  <label className="block text-xs font-semibold text-[#010440] mb-1">
                    End Time
                  </label>
                  <input
                    type="time"
                    value={formEndTime}
                    onChange={(e) => setFormEndTime(e.target.value)}
                    required
                    className="w-full px-2.5 py-2 text-xs border border-[#CCD3D9] rounded-lg tabular-nums"
                  />
                </div>
              </div>

              <div>
                <div className="flex items-center justify-between mb-1">
                  <label className="text-xs font-semibold text-[#010440]">Faculty</label>
                  {editingSlot?.faculty_code && (
                    <Link
                      href={`/faculty?code=${encodeURIComponent(editingSlot.faculty_code)}`}
                      prefetch={!IS_STATIC_EXPORT}
                      onClick={(e) =>
                        navigateClientHref(
                          `/faculty?code=${encodeURIComponent(editingSlot.faculty_code || "")}`,
                          router,
                          e
                        )
                      }
                      className="inline-flex items-center gap-1 text-[11px] font-semibold text-[#3B4FBF] hover:underline"
                    >
                      Open {editingSlot.faculty_code} DPR
                      <ExternalLink className="w-3 h-3" />
                    </Link>
                  )}
                </div>
                <select
                  value={formFacultyId}
                  onChange={(e) => {
                    setFormFacultyId(e.target.value);
                    const f = meta?.faculty.find((item) => String(item.id) === e.target.value);
                    if (f?.subject && !formSubject) setFormSubject(f.subject);
                  }}
                  className="w-full px-2.5 py-2 text-xs border border-[#CCD3D9] rounded-lg bg-white"
                >
                  <option value="">-- Select Faculty --</option>
                  {(meta?.faculty || []).map((f) => (
                    <option key={f.id} value={f.id}>
                      {f.faculty_code} — {f.name} ({f.subject || "General"}) [
                      {f.home_campus_code || "NA"}]
                    </option>
                  ))}
                </select>
              </div>

              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className="block text-xs font-semibold text-[#010440] mb-1">
                    Short Label
                  </label>
                  <input
                    type="text"
                    value={formShortLabel}
                    onChange={(e) => setFormShortLabel(e.target.value)}
                    placeholder="11th NEET"
                    className="w-full px-2.5 py-2 text-xs border border-[#CCD3D9] rounded-lg"
                  />
                </div>
                <div>
                  <label className="block text-xs font-semibold text-[#010440] mb-1">
                    Subject
                  </label>
                  <input
                    type="text"
                    value={formSubject}
                    onChange={(e) => setFormSubject(e.target.value)}
                    placeholder="Physics"
                    className="w-full px-2.5 py-2 text-xs border border-[#CCD3D9] rounded-lg"
                  />
                </div>
              </div>

              <div>
                <label className="block text-xs font-semibold text-[#010440] mb-1">
                  Batch Display
                </label>
                <input
                  type="text"
                  value={formBatch}
                  onChange={(e) => setFormBatch(e.target.value)}
                  placeholder="N-Igniters Phase-I Alpha"
                  className="w-full px-2.5 py-2 text-xs border border-[#CCD3D9] rounded-lg"
                />
              </div>

              {clashPreview?.has_clash && (
                <div className="p-3.5 rounded-xl bg-rose-50 border border-rose-300 text-xs text-rose-900 space-y-1.5">
                  <div className="font-bold flex items-center gap-1.5">
                    <AlertTriangle className="w-4 h-4 text-rose-700" />
                    Real-Time Clash Shield
                  </div>
                  {(clashPreview.faculty_clashes || []).map((c, idx) => (
                    <div key={`fc-${idx}`}>
                      • Faculty overlap ({c.overlap_minutes}m) at{" "}
                      <strong>{c.campus_code}</strong> ({c.task_type}, {c.start_time}-{c.end_time}
                      ){c.cross_campus ? " [CROSS-CAMPUS!]" : ""}
                    </div>
                  ))}
                  {(clashPreview.room_clashes || []).map((c, idx) => (
                    <div key={`rc-${idx}`}>
                      • Room overlap ({c.overlap_minutes}m) with{" "}
                      <strong>{c.faculty_code}</strong> ({c.start_time}-{c.end_time})
                    </div>
                  ))}
                  <label className="flex items-center gap-2 pt-1 font-semibold">
                    <input
                      type="checkbox"
                      checked={allowClash}
                      onChange={(e) => setAllowClash(e.target.checked)}
                    />
                    Admin Override (Save & log audit trail)
                  </label>
                </div>
              )}

              <div className="flex items-center justify-between gap-3 pt-4 border-t border-[#CCD3D9]/60">
                {editingSlot ? (
                  <button
                    type="button"
                    onClick={deleteSlot}
                    disabled={saving}
                    className="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg border border-rose-300 text-rose-700 hover:bg-rose-50 text-xs font-semibold btn-tactile"
                  >
                    <Trash2 className="w-3.5 h-3.5" />
                    Delete
                  </button>
                ) : (
                  <div />
                )}

                <div className="flex items-center gap-2">
                  <button
                    type="button"
                    onClick={() => setDrawerOpen(false)}
                    className="px-3.5 py-2 rounded-lg border border-[#CCD3D9] text-xs font-semibold text-slate-700 hover:bg-[#F6F8FA] btn-tactile"
                  >
                    Cancel
                  </button>
                  <button
                    type="submit"
                    disabled={saving}
                    className="px-4 py-2 rounded-lg bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile disabled:opacity-60"
                  >
                    {saving ? "Saving..." : "Save & Sync DPR"}
                  </button>
                </div>
              </div>
            </form>
          </div>
        </div>
      )}
    </AppShell>
  );
}
