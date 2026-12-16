"use client";

import { useMemo, useState } from "react";
import { Clock, Plus, Trash2, X } from "lucide-react";
import { apiRequest } from "@/lib/api";
import type { Building, Room, RoomBreakSlotItem } from "@/lib/types";

interface RoomBreaksModalProps {
  open: boolean;
  onClose: () => void;
  scheduleDate: string;
  buildings: Building[];
  rooms: Room[];
  roomBreaks: RoomBreakSlotItem[];
  preselectedRoomId?: number | null;
  onChanged: () => Promise<void> | void;
}

export function RoomBreaksModal({
  open,
  onClose,
  scheduleDate,
  buildings,
  rooms,
  roomBreaks,
  preselectedRoomId,
  onChanged,
}: RoomBreaksModalProps) {
  const [selectedBuildingId, setSelectedBuildingId] = useState<number>(0);
  const [selectedRoomIds, setSelectedRoomIds] = useState<number[]>(
    preselectedRoomId && preselectedRoomId > 0 ? [preselectedRoomId] : []
  );
  const [breakKind, setBreakKind] = useState<"LUNCH_BREAK" | "CLASS_BREAK" | "SHORT_BREAK">(
    "LUNCH_BREAK"
  );
  const [label, setLabel] = useState("");
  const [startTime, setStartTime] = useState("13:00");
  const [endTime, setEndTime] = useState("13:40");
  const [scope, setScope] = useState<"RECURRING" | "DATE">("RECURRING");
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState<{ type: "ok" | "err"; text: string } | null>(null);

  const visibleRooms = useMemo(() => {
    return rooms
      .filter((r) => selectedBuildingId === 0 || r.building_id === selectedBuildingId)
      .sort((a, b) => a.room_no.localeCompare(b.room_no, undefined, { numeric: true }));
  }, [rooms, selectedBuildingId]);

  const effectiveSelectedIds = useMemo(() => {
    if (selectedRoomIds.length > 0) return selectedRoomIds;
    if (preselectedRoomId && preselectedRoomId > 0) return [preselectedRoomId];
    return [];
  }, [selectedRoomIds, preselectedRoomId]);

  if (!open) return null;

  const filteredBreaks = roomBreaks.filter((b) => {
    if (selectedBuildingId > 0 && b.building_id !== selectedBuildingId) return false;
    if (preselectedRoomId && preselectedRoomId > 0 && selectedRoomIds.length === 0) {
      return b.room_id === preselectedRoomId;
    }
    return true;
  });

  function toggleRoom(roomId: number) {
    setSelectedRoomIds((prev) => {
      const base = prev.length > 0 ? prev : preselectedRoomId ? [preselectedRoomId] : [];
      return base.includes(roomId) ? base.filter((id) => id !== roomId) : [...base, roomId];
    });
  }

  function selectAllVisibleRooms() {
    setSelectedRoomIds(visibleRooms.map((r) => r.id));
  }

  async function handleSave(e: React.FormEvent) {
    e.preventDefault();
    if (effectiveSelectedIds.length === 0) {
      setMsg({ type: "err", text: "Select at least one classroom/room." });
      return;
    }
    if (endTime <= startTime) {
      setMsg({ type: "err", text: "End time must be strictly after Start time." });
      return;
    }
    setBusy(true);
    setMsg(null);
    try {
      const res = await apiRequest<{ success: boolean; message: string }>("/ocs/room-breaks", {
        method: "POST",
        body: JSON.stringify({
          room_ids: effectiveSelectedIds,
          break_kind: breakKind,
          label: label.trim() || null,
          start_time: startTime,
          end_time: endTime,
          schedule_date: scope === "DATE" ? scheduleDate : null,
        }),
      });
      setMsg({ type: "ok", text: res.message || "Room break slot saved." });
      setLabel("");
      await onChanged();
    } catch (err) {
      setMsg({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to save room break slot.",
      });
    } finally {
      setBusy(false);
    }
  }

  async function handleDelete(id: number) {
    setBusy(true);
    setMsg(null);
    try {
      const res = await apiRequest<{ success: boolean; message: string }>(`/ocs/room-breaks/${id}`, {
        method: "DELETE",
      });
      setMsg({ type: "ok", text: res.message || "Room break removed." });
      await onChanged();
    } catch (err) {
      setMsg({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to delete room break.",
      });
    } finally {
      setBusy(false);
    }
  }

  return (
    <div
      className="fixed inset-0 z-50 bg-[#010440]/50 flex items-center justify-center p-3 sm:p-4"
      onClick={onClose}
    >
      <div
        className="card-clean rounded-md bg-white max-w-2xl w-full max-h-[90vh] flex flex-col overflow-hidden text-xs"
        onClick={(e) => e.stopPropagation()}
      >
        <div className="px-4 py-3 bg-[#010440] text-white flex items-center justify-between gap-2 shrink-0">
          <div className="flex items-center gap-2">
            <Clock className="w-4 h-4 text-[#99A637]" />
            <div>
              <h3 className="text-sm font-bold">Room-Wise Break Slots</h3>
              <p className="text-[11px] text-[#CCD3D9]/85">
                Assign Lunch or Class/Short Breaks per classroom (used in OCS &amp; deep-down room reports).
              </p>
            </div>
          </div>
          <button
            type="button"
            onClick={onClose}
            className="p-1 rounded-[4px] border border-white/25 hover:border-white !text-white"
            aria-label="Close Room Breaks"
          >
            <X className="w-4 h-4" />
          </button>
        </div>

        <div className="p-4 overflow-y-auto space-y-4">
          {msg && (
            <div
              className={`px-3 py-2 rounded-[4px] border font-medium ${
                msg.type === "ok"
                  ? "bg-[#99A637]/15 border-[#99A637]/60 text-[#010440]"
                  : "bg-rose-50 border-rose-200 text-rose-700"
              }`}
            >
              {msg.text}
            </div>
          )}

          <form
            onSubmit={handleSave}
            className="p-3 rounded-[4px] border border-slate-200 bg-[#F6F8FA] space-y-3"
          >
            <div className="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
              <label className="space-y-1">
                <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                  Break Type
                </span>
                <select
                  value={breakKind}
                  onChange={(e) => {
                    const next = e.target.value as "LUNCH_BREAK" | "CLASS_BREAK" | "SHORT_BREAK";
                    setBreakKind(next);
                    if (next === "LUNCH_BREAK") {
                      setStartTime("13:00");
                      setEndTime("13:40");
                    } else if (next === "SHORT_BREAK") {
                      setStartTime("10:20");
                      setEndTime("10:35");
                    }
                  }}
                  className="w-full px-2 py-1.5 rounded-[4px] border border-slate-200 bg-white text-[#010440]"
                >
                  <option value="LUNCH_BREAK">Lunch Break</option>
                  <option value="CLASS_BREAK">Class Break</option>
                  <option value="SHORT_BREAK">Short / Tea Break</option>
                </select>
              </label>

              <label className="space-y-1">
                <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                  Applies To
                </span>
                <select
                  value={scope}
                  onChange={(e) => setScope(e.target.value as "RECURRING" | "DATE")}
                  className="w-full px-2 py-1.5 rounded-[4px] border border-slate-200 bg-white text-[#010440]"
                >
                  <option value="RECURRING">Every Day (Room Default)</option>
                  <option value="DATE">Only {scheduleDate}</option>
                </select>
              </label>

              <label className="space-y-1">
                <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                  Label (optional)
                </span>
                <input
                  type="text"
                  value={label}
                  onChange={(e) => setLabel(e.target.value)}
                  placeholder="e.g. NEET Lunch"
                  className="w-full px-2 py-1.5 rounded-[4px] border border-slate-200 bg-white"
                />
              </label>
            </div>

            <div className="grid grid-cols-2 sm:grid-cols-3 gap-2.5 items-end">
              <label className="space-y-1">
                <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Start</span>
                <input
                  type="time"
                  required
                  value={startTime}
                  onChange={(e) => setStartTime(e.target.value)}
                  className="w-full px-2 py-1.5 rounded-[4px] border border-slate-200 bg-white tabular-nums"
                />
              </label>
              <label className="space-y-1">
                <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">End</span>
                <input
                  type="time"
                  required
                  value={endTime}
                  onChange={(e) => setEndTime(e.target.value)}
                  className="w-full px-2 py-1.5 rounded-[4px] border border-slate-200 bg-white tabular-nums"
                />
              </label>
              <label className="col-span-2 sm:col-span-1 space-y-1">
                <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                  Filter Building
                </span>
                <select
                  value={selectedBuildingId}
                  onChange={(e) => setSelectedBuildingId(Number(e.target.value))}
                  className="w-full px-2 py-1.5 rounded-[4px] border border-slate-200 bg-white text-[#010440]"
                >
                  <option value={0}>All Buildings ({buildings.length})</option>
                  {buildings.map((b) => (
                    <option key={b.id} value={b.id}>
                      {b.code} — {b.name}
                    </option>
                  ))}
                </select>
              </label>
            </div>

            <div className="space-y-1.5">
              <div className="flex items-center justify-between gap-2">
                <span className="text-[10px] font-bold uppercase text-[#4B71BF]">
                  Select Room(s) ({effectiveSelectedIds.length} selected)
                </span>
                <div className="flex items-center gap-2">
                  <button
                    type="button"
                    onClick={selectAllVisibleRooms}
                    className="text-[11px] font-semibold text-[#3B4FBF] hover:underline"
                  >
                    Select Visible ({visibleRooms.length})
                  </button>
                  <button
                    type="button"
                    onClick={() => setSelectedRoomIds([])}
                    className="text-[11px] font-semibold text-slate-500 hover:underline"
                  >
                    Clear
                  </button>
                </div>
              </div>
              <div className="max-h-32 overflow-y-auto flex flex-wrap gap-1.5 p-2 rounded-[4px] border border-slate-200 bg-white">
                {visibleRooms.map((r) => {
                  const checked = effectiveSelectedIds.includes(r.id);
                  const bCode = buildings.find((b) => b.id === r.building_id)?.code || "";
                  return (
                    <button
                      key={r.id}
                      type="button"
                      onClick={() => toggleRoom(r.id)}
                      className={`px-2 py-1 rounded-[4px] border text-[11px] font-mono btn-tactile ${
                        checked
                          ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                          : "bg-[#F6F8FA] text-[#010440] border-slate-200 hover:border-[#3B4FBF]/45"
                      }`}
                    >
                      {bCode ? `${bCode} ` : ""}
                      {r.room_no}
                    </button>
                  );
                })}
                {visibleRooms.length === 0 && (
                  <span className="text-slate-500">No rooms found in selected scope.</span>
                )}
              </div>
            </div>

            <div className="flex justify-end">
              <button
                type="submit"
                disabled={busy}
                className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] bg-[#3B4FBF] hover:bg-[#010440] text-white font-semibold border-0 disabled:opacity-50 btn-tactile"
              >
                <Plus className="w-3.5 h-3.5" />
                {busy ? "Saving..." : "Save Room Break Slot"}
              </button>
            </div>
          </form>

          <div className="space-y-2">
            <div className="text-[11px] font-bold uppercase text-[#4B71BF]">
              Active Room Break Slots ({filteredBreaks.length})
            </div>
            {filteredBreaks.length === 0 ? (
              <div className="p-3 rounded-[4px] border border-dashed border-slate-200 text-slate-500 text-center">
                No room-specific break slots configured yet for this view.
              </div>
            ) : (
              <div className="divide-y divide-slate-200 border border-slate-200 rounded-[4px] overflow-hidden">
                {filteredBreaks.map((brk) => (
                  <div
                    key={brk.id}
                    className="px-3 py-2 bg-white flex items-center justify-between gap-2"
                  >
                    <div className="min-w-0">
                      <div className="font-bold text-[#010440]">
                        {brk.campus_code ? `${brk.campus_code} · ` : ""}
                        {brk.building_code ? `${brk.building_code} ` : ""}
                        {brk.room_no}{" "}
                        <span className="ml-1 px-1.5 py-0.5 rounded bg-amber-100 border border-amber-300 text-amber-950 font-mono text-[10px]">
                          {brk.window} ({brk.duration_minutes}m)
                        </span>
                      </div>
                      <div className="text-[11px] text-slate-500">
                        {brk.label} ·{" "}
                        {brk.scope === "DATE"
                          ? `Override for ${brk.schedule_date}`
                          : "Recurring Daily Default"}
                      </div>
                    </div>
                    <button
                      type="button"
                      disabled={busy}
                      onClick={() => void handleDelete(brk.id)}
                      className="p-1.5 rounded-[4px] border border-slate-200 bg-[#F6F8FA] text-slate-500 hover:text-rose-700 hover:border-rose-300 disabled:opacity-50"
                      title="Remove break slot"
                    >
                      <Trash2 className="w-3.5 h-3.5" />
                    </button>
                  </div>
                ))}
              </div>
            )}
          </div>
        </div>
      </div>
    </div>
  );
}
