"use client";

import React, { useCallback, useEffect, useMemo, useState } from "react";
import Link from "next/link";
import { AppShell } from "@/components/AppShell";
import { LoadingState } from "@/components/LoadingState";
import { apiRequest } from "@/lib/api";
import { useAuthGuard } from "@/lib/useAuthGuard";
import type {
  Batch,
  BootstrapData,
  BuildingManagedItem,
  RoomManagedItem,
} from "@/lib/types";
import {
  Building2,
  CalendarDays,
  CheckCircle2,
  DoorOpen,
  Layers,
  Pencil,
  Plus,
  RefreshCw,
  Search,
  Trash2,
  Users,
} from "lucide-react";

type SetupTab = "batches" | "buildings" | "rooms";

const STREAM_OPTIONS = ["NEET", "JEE", "MIXED", "ALL"] as const;
const ROOM_TYPE_OPTIONS = [
  "CLASSROOM",
  "STUDIO",
  "DOUBT_HALL",
  "SMDP",
  "COMMON",
] as const;

const DEFAULT_FLOOR_OPTIONS = [
  "Basement",
  "Ground Floor",
  "1st Floor",
  "2nd Floor",
  "3rd Floor",
  "4th Floor",
  "5th Floor",
  "Studio Wing",
  "Common Area",
];

const SHORT_CLASS_SUGGESTIONS = [
  "11th NEET",
  "12th NEET",
  "Target NEET",
  "11th JEE",
  "12th JEE",
  "Target JEE",
  "Pre-Fdn",
  "Common",
];

export default function SetupMasterPage() {
  const { user, loading: authLoading } = useAuthGuard({
    permissions: ["ocs_scheduler", "user_access_management"],
  });

  const [activeTab, setActiveTab] = useState<SetupTab>("batches");
  const [meta, setMeta] = useState<BootstrapData | null>(null);
  const [loading, setLoading] = useState(true);
  const [feedback, setFeedback] = useState<{
    type: "ok" | "err";
    text: string;
  } | null>(null);

  // Batch tab state
  const [batches, setBatches] = useState<Batch[]>([]);
  const [batchCampusFilter, setBatchCampusFilter] = useState<string>("ALL");
  const [batchDivisionFilter, setBatchDivisionFilter] = useState<string>("ALL");
  const [batchSearch, setBatchSearch] = useState("");
  const [batchEditingId, setBatchEditingId] = useState<number | null>(null);
  const [batchCampusId, setBatchCampusId] = useState<string>("");
  const [batchDivisionId, setBatchDivisionId] = useState<string>("");
  const [batchName, setBatchName] = useState("");
  const [batchShortLabel, setBatchShortLabel] = useState("11th NEET");
  const [batchCode, setBatchCode] = useState("");
  const [batchActive, setBatchActive] = useState(true);
  const [batchSaving, setBatchSaving] = useState(false);

  // Buildings tab state
  const [buildings, setBuildings] = useState<BuildingManagedItem[]>([]);
  const [bldCampusFilter, setBldCampusFilter] = useState<string>("ALL");
  const [bldSearch, setBldSearch] = useState("");
  const [bldEditingId, setBldEditingId] = useState<number | null>(null);
  const [bldCampusId, setBldCampusId] = useState<string>("");
  const [bldCode, setBldCode] = useState("");
  const [bldName, setBldName] = useState("");
  const [bldStream, setBldStream] = useState<string>("NEET");
  const [bldSortOrder, setBldSortOrder] = useState<string>("10");
  const [bldSaving, setBldSaving] = useState(false);

  // Rooms & Floors tab state
  const [rooms, setRooms] = useState<RoomManagedItem[]>([]);
  const [floorOptions, setFloorOptions] = useState<string[]>(DEFAULT_FLOOR_OPTIONS);
  const [roomCampusFilter, setRoomCampusFilter] = useState<string>("ALL");
  const [roomBuildingFilter, setRoomBuildingFilter] = useState<string>("ALL");
  const [roomFloorFilter, setRoomFloorFilter] = useState<string>("ALL");
  const [roomSearch, setRoomSearch] = useState("");
  const [roomEditingId, setRoomEditingId] = useState<number | null>(null);
  const [roomCampusId, setRoomCampusId] = useState<string>("");
  const [roomBuildingId, setRoomBuildingId] = useState<string>("");
  const [roomNo, setRoomNo] = useState("");
  const [roomType, setRoomType] = useState<string>("CLASSROOM");
  const [roomFloorLabel, setRoomFloorLabel] = useState<string>("Ground Floor");
  const [roomCapacity, setRoomCapacity] = useState<string>("");
  const [roomActive, setRoomActive] = useState(true);
  const [roomSaving, setRoomSaving] = useState(false);

  const loadAll = useCallback(async () => {
    setLoading(true);
    try {
      const [bootRes, batchRes, bldRes, roomRes] = await Promise.all([
        apiRequest<{ success: boolean; data: BootstrapData }>("/meta/bootstrap"),
        apiRequest<{ success: boolean; data: { batches: Batch[] } }>("/ocs/batches"),
        apiRequest<{ success: boolean; data: { buildings: BuildingManagedItem[] } }>(
          "/ocs/buildings"
        ),
        apiRequest<{
          success: boolean;
          data: { rooms: RoomManagedItem[]; floor_options?: string[] };
        }>("/ocs/rooms"),
      ]);
      const boot = bootRes.data;
      const loadedBatches = batchRes.data?.batches || [];
      const loadedBuildings = bldRes.data?.buildings || [];
      const loadedRooms = roomRes.data?.rooms || [];
      const loadedFloors = roomRes.data?.floor_options || [];

      setMeta(boot);
      setBatches(loadedBatches);
      setBuildings(loadedBuildings);
      setRooms(loadedRooms);
      if (loadedFloors.length > 0) {
        setFloorOptions(loadedFloors);
      }

      if (boot.campuses.length > 0) {
        const defaultCampusId = String(boot.campuses[0].id);
        setBatchCampusId((prev) => prev || defaultCampusId);
        setBldCampusId((prev) => prev || defaultCampusId);
        setRoomCampusId((prev) => prev || defaultCampusId);
        const firstDiv = boot.ocs_divisions.find(
          (d) => String(d.campus_id) === defaultCampusId
        );
        if (firstDiv) {
          setBatchDivisionId((prev) => prev || String(firstDiv.id));
        }
        const firstBld = loadedBuildings.find(
          (b) => String(b.campus_id) === defaultCampusId
        );
        if (firstBld) {
          setRoomBuildingId((prev) => prev || String(firstBld.id));
        }
      }
    } catch (err) {
      setFeedback({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to load setup records",
      });
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    if (authLoading || !user) return;
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) void loadAll();
    });
    return () => {
      cancelled = true;
    };
  }, [authLoading, user, loadAll]);

  // Derived filtered slices
  const filteredDivisionsForBatchForm = useMemo(() => {
    if (!meta) return [];
    if (!batchCampusId) return meta.ocs_divisions;
    return meta.ocs_divisions.filter(
      (d) => String(d.campus_id) === batchCampusId
    );
  }, [meta, batchCampusId]);

  const filteredBatches = useMemo(() => {
    const q = batchSearch.trim().toLowerCase();
    return batches.filter((b) => {
      if (batchCampusFilter !== "ALL" && String(b.campus_id) !== batchCampusFilter) {
        return false;
      }
      if (
        batchDivisionFilter !== "ALL" &&
        String(b.ocs_division_id || "") !== batchDivisionFilter
      ) {
        return false;
      }
      if (!q) return true;
      return `${b.name} ${b.code} ${b.short_class_label} ${b.campus_code || ""} ${
        b.ocs_division_name || ""
      }`
        .toLowerCase()
        .includes(q);
    });
  }, [batches, batchCampusFilter, batchDivisionFilter, batchSearch]);

  const filteredBuildings = useMemo(() => {
    const q = bldSearch.trim().toLowerCase();
    return buildings.filter((b) => {
      if (bldCampusFilter !== "ALL" && String(b.campus_id) !== bldCampusFilter) {
        return false;
      }
      if (!q) return true;
      return `${b.code} ${b.name} ${b.stream} ${b.campus_code || ""} ${b.campus_name || ""}`
        .toLowerCase()
        .includes(q);
    });
  }, [buildings, bldCampusFilter, bldSearch]);

  const buildingsForRoomForm = useMemo(() => {
    if (!roomCampusId) return buildings;
    return buildings.filter((b) => String(b.campus_id) === roomCampusId);
  }, [buildings, roomCampusId]);

  const buildingsForRoomFilter = useMemo(() => {
    if (roomCampusFilter === "ALL") return buildings;
    return buildings.filter((b) => String(b.campus_id) === roomCampusFilter);
  }, [buildings, roomCampusFilter]);

  const filteredRooms = useMemo(() => {
    const q = roomSearch.trim().toLowerCase();
    return rooms.filter((r) => {
      if (roomCampusFilter !== "ALL" && String(r.campus_id) !== roomCampusFilter) {
        return false;
      }
      if (
        roomBuildingFilter !== "ALL" &&
        String(r.building_id) !== roomBuildingFilter
      ) {
        return false;
      }
      if (roomFloorFilter !== "ALL" && r.floor_label !== roomFloorFilter) {
        return false;
      }
      if (!q) return true;
      return `${r.room_no} ${r.room_type} ${r.floor_label} ${r.building_code || ""} ${
        r.campus_code || ""
      }`
        .toLowerCase()
        .includes(q);
    });
  }, [rooms, roomCampusFilter, roomBuildingFilter, roomFloorFilter, roomSearch]);

  // Batch CRUD handlers
  function resetBatchForm() {
    setBatchEditingId(null);
    setBatchName("");
    setBatchCode("");
    setBatchShortLabel("11th NEET");
    setBatchActive(true);
    if (meta && meta.campuses.length > 0) {
      const cId = String(meta.campuses[0].id);
      setBatchCampusId(cId);
      const firstDiv = meta.ocs_divisions.find((d) => String(d.campus_id) === cId);
      setBatchDivisionId(firstDiv ? String(firstDiv.id) : "");
    }
  }

  function startEditBatch(b: Batch) {
    setBatchEditingId(b.id);
    setBatchCampusId(String(b.campus_id));
    setBatchDivisionId(b.ocs_division_id ? String(b.ocs_division_id) : "");
    setBatchName(b.name);
    setBatchShortLabel(b.short_class_label);
    setBatchCode(b.code || "");
    setBatchActive(b.is_active !== false);
    setFeedback(null);
  }

  async function handleSaveBatch(e: React.FormEvent) {
    e.preventDefault();
    if (!batchName.trim() || !batchShortLabel.trim() || !batchDivisionId) {
      setFeedback({
        type: "err",
        text: "Select Campus & OCS Division, and enter Batch Name + Class Label.",
      });
      return;
    }
    setBatchSaving(true);
    setFeedback(null);
    try {
      const payload = {
        campus_id: Number(batchCampusId),
        ocs_division_id: Number(batchDivisionId),
        name: batchName.trim(),
        short_class_label: batchShortLabel.trim(),
        code: batchCode.trim() || undefined,
        is_active: batchActive,
      };
      if (batchEditingId) {
        await apiRequest(`/ocs/batches/${batchEditingId}`, {
          method: "PUT",
          body: JSON.stringify(payload),
        });
        setFeedback({ type: "ok", text: "Batch placement updated." });
      } else {
        await apiRequest("/ocs/batches", {
          method: "POST",
          body: JSON.stringify(payload),
        });
        setFeedback({ type: "ok", text: "Batch created under selected division." });
      }
      resetBatchForm();
      await loadAll();
    } catch (err) {
      setFeedback({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to save batch",
      });
    } finally {
      setBatchSaving(false);
    }
  }

  async function handleDeleteBatch(b: Batch) {
    setFeedback(null);
    try {
      const res = await apiRequest<{ message: string }>(`/ocs/batches/${b.id}`, {
        method: "DELETE",
      });
      if (batchEditingId === b.id) resetBatchForm();
      setFeedback({ type: "ok", text: res.message || "Batch removed." });
      await loadAll();
    } catch (err) {
      setFeedback({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to delete batch",
      });
    }
  }

  // Building CRUD handlers
  function resetBuildingForm() {
    setBldEditingId(null);
    setBldCode("");
    setBldName("");
    setBldStream("NEET");
    setBldSortOrder("10");
    if (meta && meta.campuses.length > 0) {
      setBldCampusId(String(meta.campuses[0].id));
    }
  }

  function startEditBuilding(b: BuildingManagedItem) {
    setBldEditingId(b.id);
    setBldCampusId(String(b.campus_id));
    setBldCode(b.code);
    setBldName(b.name);
    setBldStream(b.stream || "NEET");
    setBldSortOrder(String(b.sort_order ?? 10));
    setFeedback(null);
  }

  async function handleSaveBuilding(e: React.FormEvent) {
    e.preventDefault();
    if (!bldCampusId || !bldCode.trim() || !bldName.trim()) {
      setFeedback({
        type: "err",
        text: "Select Campus and provide Building Code & Name.",
      });
      return;
    }
    setBldSaving(true);
    setFeedback(null);
    try {
      const payload = {
        campus_id: Number(bldCampusId),
        code: bldCode.trim().toUpperCase(),
        name: bldName.trim(),
        stream: bldStream,
        sort_order: Number(bldSortOrder || "10"),
      };
      if (bldEditingId) {
        await apiRequest(`/ocs/buildings/${bldEditingId}`, {
          method: "PUT",
          body: JSON.stringify(payload),
        });
        setFeedback({ type: "ok", text: "Building updated." });
      } else {
        await apiRequest("/ocs/buildings", {
          method: "POST",
          body: JSON.stringify(payload),
        });
        setFeedback({ type: "ok", text: "Building created." });
      }
      resetBuildingForm();
      await loadAll();
    } catch (err) {
      setFeedback({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to save building",
      });
    } finally {
      setBldSaving(false);
    }
  }

  async function handleDeleteBuilding(b: BuildingManagedItem) {
    setFeedback(null);
    try {
      const res = await apiRequest<{ message: string }>(`/ocs/buildings/${b.id}`, {
        method: "DELETE",
      });
      if (bldEditingId === b.id) resetBuildingForm();
      setFeedback({ type: "ok", text: res.message || "Building removed." });
      await loadAll();
    } catch (err) {
      setFeedback({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to delete building",
      });
    }
  }

  // Room & Floor CRUD handlers
  function resetRoomForm() {
    setRoomEditingId(null);
    setRoomNo("");
    setRoomType("CLASSROOM");
    setRoomFloorLabel("Ground Floor");
    setRoomCapacity("");
    setRoomActive(true);
  }

  function startEditRoom(r: RoomManagedItem) {
    setRoomEditingId(r.id);
    setRoomCampusId(String(r.campus_id));
    setRoomBuildingId(String(r.building_id));
    setRoomNo(r.room_no);
    setRoomType(r.room_type || "CLASSROOM");
    setRoomFloorLabel(r.floor_label || "Ground Floor");
    setRoomCapacity(r.capacity ? String(r.capacity) : "");
    setRoomActive(r.is_active !== false);
    setFeedback(null);
  }

  async function handleSaveRoom(e: React.FormEvent) {
    e.preventDefault();
    if (!roomBuildingId || !roomNo.trim()) {
      setFeedback({
        type: "err",
        text: "Select Building and enter Room Number / Name.",
      });
      return;
    }
    setRoomSaving(true);
    setFeedback(null);
    try {
      const payload = {
        campus_id: roomCampusId ? Number(roomCampusId) : undefined,
        building_id: Number(roomBuildingId),
        room_no: roomNo.trim(),
        room_type: roomType,
        floor_label: roomFloorLabel,
        capacity: roomCapacity.trim() ? Number(roomCapacity) : null,
        is_active: roomActive,
      };
      if (roomEditingId) {
        await apiRequest(`/ocs/rooms/${roomEditingId}`, {
          method: "PUT",
          body: JSON.stringify(payload),
        });
        setFeedback({ type: "ok", text: "Room & floor assignment updated." });
      } else {
        await apiRequest("/ocs/rooms", {
          method: "POST",
          body: JSON.stringify(payload),
        });
        setFeedback({ type: "ok", text: "Room created and assigned to floor." });
      }
      resetRoomForm();
      await loadAll();
    } catch (err) {
      setFeedback({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to save room",
      });
    } finally {
      setRoomSaving(false);
    }
  }

  async function handleDeleteRoom(r: RoomManagedItem) {
    setFeedback(null);
    try {
      const res = await apiRequest<{ message: string }>(`/ocs/rooms/${r.id}`, {
        method: "DELETE",
      });
      if (roomEditingId === r.id) resetRoomForm();
      setFeedback({ type: "ok", text: res.message || "Room updated." });
      await loadAll();
    } catch (err) {
      setFeedback({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to delete room",
      });
    }
  }

  if (authLoading || !user) {
    return (
      <div className="min-h-screen flex items-center justify-center bg-[#f1f5f9]">
        <LoadingState label="Loading Setup Workspace..." />
      </div>
    );
  }

  return (
    <AppShell
      user={user}
      title="Buildings, Rooms & Batches"
      subtitle="Master campus infrastructure, floor placement, and OCS division batches"
    >
      <div className="space-y-4">
        {/* Top Tab Navigation + Quick Links */}
        <div className="bg-white border border-slate-200 rounded-xl p-3 flex flex-col lg:flex-row lg:items-center justify-between gap-3">
          <div className="flex flex-wrap items-center gap-1.5">
            <button
              type="button"
              onClick={() => {
                setActiveTab("batches");
                setFeedback(null);
              }}
              className={`inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-bold border-0 transition-colors ${
                activeTab === "batches"
                  ? "bg-[#1e3a8a] !text-white"
                  : "bg-slate-100 text-slate-700 hover:bg-slate-200"
              }`}
            >
              <Users className="w-3.5 h-3.5" />
              Batches & Divisions ({batches.length})
            </button>
            <button
              type="button"
              onClick={() => {
                setActiveTab("buildings");
                setFeedback(null);
              }}
              className={`inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-bold border-0 transition-colors ${
                activeTab === "buildings"
                  ? "bg-[#1e3a8a] !text-white"
                  : "bg-slate-100 text-slate-700 hover:bg-slate-200"
              }`}
            >
              <Building2 className="w-3.5 h-3.5" />
              Buildings & Blocks ({buildings.length})
            </button>
            <button
              type="button"
              onClick={() => {
                setActiveTab("rooms");
                setFeedback(null);
              }}
              className={`inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-bold border-0 transition-colors ${
                activeTab === "rooms"
                  ? "bg-[#1e3a8a] !text-white"
                  : "bg-slate-100 text-slate-700 hover:bg-slate-200"
              }`}
            >
              <DoorOpen className="w-3.5 h-3.5" />
              Rooms & Floors ({rooms.length})
            </button>
          </div>

          <div className="flex flex-wrap items-center gap-2">
            <Link
              href="/ocs"
              className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-800 text-xs font-bold"
            >
              <CalendarDays className="w-3.5 h-3.5 text-[#1e3a8a]" />
              OCS Scheduler
            </Link>
            <Link
              href="/floor"
              className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-800 text-xs font-bold"
            >
              <Layers className="w-3.5 h-3.5 text-[#1e3a8a]" />
              Floor Monitor
            </Link>
            <button
              type="button"
              onClick={() => void loadAll()}
              className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold border-0"
              title="Refresh data"
            >
              <RefreshCw className={`w-3.5 h-3.5 ${loading ? "animate-spin" : ""}`} />
              Refresh
            </button>
          </div>
        </div>

        {feedback && (
          <div
            className={`px-3.5 py-2.5 rounded-xl border text-xs font-semibold flex items-center justify-between gap-2 ${
              feedback.type === "ok"
                ? "bg-emerald-50 border-emerald-200 text-emerald-800"
                : "bg-rose-50 border-rose-200 text-rose-800"
            }`}
          >
            <div className="flex items-center gap-2">
              <CheckCircle2 className="w-4 h-4 shrink-0" />
              <span>{feedback.text}</span>
            </div>
            <button
              type="button"
              onClick={() => setFeedback(null)}
              className="text-[11px] font-bold opacity-70 hover:opacity-100 border-0 bg-transparent"
            >
              Dismiss
            </button>
          </div>
        )}

        {loading && !meta ? (
          <LoadingState label="Loading campuses, divisions, buildings, rooms & batches..." compact />
        ) : (
          <>
            {/* TAB 1: BATCHES & DIVISIONS */}
            {activeTab === "batches" && (
              <div className="grid grid-cols-1 xl:grid-cols-12 gap-4">
                {/* Create / Edit Batch Card */}
                <form
                  onSubmit={handleSaveBatch}
                  className="xl:col-span-4 bg-white border border-slate-200 rounded-xl p-4 space-y-3 h-fit"
                >
                  <div className="flex items-center justify-between gap-2 border-b border-slate-100 pb-2.5">
                    <h2 className="text-sm font-bold text-[#0f172a]">
                      {batchEditingId ? "Edit Batch Placement" : "Create Batch & Division"}
                    </h2>
                    {batchEditingId && (
                      <button
                        type="button"
                        onClick={resetBatchForm}
                        className="text-xs font-semibold text-slate-600 hover:text-slate-900 border-0 bg-transparent"
                      >
                        Cancel Edit
                      </button>
                    )}
                  </div>

                  <div className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-1 gap-2.5">
                    <div>
                      <label className="block text-[11px] font-bold text-slate-600 uppercase mb-1">
                        Campus / Wing
                      </label>
                      <select
                        value={batchCampusId}
                        onChange={(e) => {
                          const cId = e.target.value;
                          setBatchCampusId(cId);
                          const firstDiv = meta?.ocs_divisions.find(
                            (d) => String(d.campus_id) === cId
                          );
                          setBatchDivisionId(firstDiv ? String(firstDiv.id) : "");
                        }}
                        className="w-full h-9 px-2.5 rounded-lg border border-slate-200 bg-white text-xs font-semibold text-slate-900"
                        required
                      >
                        {meta?.campuses.map((c) => (
                          <option key={c.id} value={c.id}>
                            {c.code} — {c.name}
                          </option>
                        ))}
                      </select>
                    </div>

                    <div>
                      <label className="block text-[11px] font-bold text-slate-600 uppercase mb-1">
                        OCS Division Sheet
                      </label>
                      <select
                        value={batchDivisionId}
                        onChange={(e) => setBatchDivisionId(e.target.value)}
                        className="w-full h-9 px-2.5 rounded-lg border border-slate-200 bg-white text-xs font-semibold text-slate-900"
                        required
                      >
                        <option value="">Select OCS Division...</option>
                        {filteredDivisionsForBatchForm.map((d) => (
                          <option key={d.id} value={d.id}>
                            {d.name} ({d.stream})
                          </option>
                        ))}
                      </select>
                    </div>
                  </div>

                  <div>
                    <label className="block text-[11px] font-bold text-slate-600 uppercase mb-1">
                      Batch Display Name
                    </label>
                    <input
                      type="text"
                      value={batchName}
                      onChange={(e) => setBatchName(e.target.value)}
                      placeholder="e.g. J-Igniters Phase-Beta (EM)"
                      className="w-full h-9 px-2.5 rounded-lg border border-slate-200 bg-white text-xs font-semibold text-slate-900"
                      required
                    />
                  </div>

                  <div className="grid grid-cols-2 gap-2.5">
                    <div>
                      <label className="block text-[11px] font-bold text-slate-600 uppercase mb-1">
                        Class Label
                      </label>
                      <input
                        type="text"
                        list="setup-short-class-list"
                        value={batchShortLabel}
                        onChange={(e) => setBatchShortLabel(e.target.value)}
                        placeholder="e.g. 11th JEE"
                        className="w-full h-9 px-2.5 rounded-lg border border-slate-200 bg-white text-xs font-semibold text-slate-900"
                        required
                      />
                      <datalist id="setup-short-class-list">
                        {SHORT_CLASS_SUGGESTIONS.map((s) => (
                          <option key={s} value={s} />
                        ))}
                      </datalist>
                    </div>

                    <div>
                      <label className="block text-[11px] font-bold text-slate-600 uppercase mb-1">
                        Batch Code (Optional)
                      </label>
                      <input
                        type="text"
                        value={batchCode}
                        onChange={(e) => setBatchCode(e.target.value)}
                        placeholder="Auto if blank"
                        className="w-full h-9 px-2.5 rounded-lg border border-slate-200 bg-white text-xs font-semibold text-slate-900"
                      />
                    </div>
                  </div>

                  {batchEditingId && (
                    <label className="flex items-center gap-2 text-xs font-semibold text-slate-700 pt-1">
                      <input
                        type="checkbox"
                        checked={batchActive}
                        onChange={(e) => setBatchActive(e.target.checked)}
                        className="rounded border-slate-300"
                      />
                      Batch is active for scheduling
                    </label>
                  )}

                  <button
                    type="submit"
                    disabled={batchSaving}
                    className="w-full h-9 rounded-lg bg-[#1e3a8a] hover:bg-[#172554] !text-white text-xs font-bold border-0 inline-flex items-center justify-center gap-1.5 disabled:opacity-60"
                  >
                    <Plus className="w-3.5 h-3.5" />
                    {batchSaving
                      ? "Saving..."
                      : batchEditingId
                        ? "Update Batch Placement"
                        : "Create Batch"}
                  </button>
                </form>

                {/* Batches Table Card */}
                <div className="xl:col-span-8 bg-white border border-slate-200 rounded-xl p-4 space-y-3">
                  <div className="grid grid-cols-1 sm:grid-cols-3 gap-2">
                    <div className="relative">
                      <Search className="w-3.5 h-3.5 text-slate-400 absolute left-2.5 top-2.5" />
                      <input
                        type="text"
                        value={batchSearch}
                        onChange={(e) => setBatchSearch(e.target.value)}
                        placeholder="Search batch, code or label..."
                        className="w-full h-9 pl-8 pr-2.5 rounded-lg border border-slate-200 text-xs font-semibold"
                      />
                    </div>
                    <select
                      value={batchCampusFilter}
                      onChange={(e) => {
                        setBatchCampusFilter(e.target.value);
                        setBatchDivisionFilter("ALL");
                      }}
                      className="h-9 px-2.5 rounded-lg border border-slate-200 text-xs font-semibold bg-white"
                    >
                      <option value="ALL">All Campuses</option>
                      {meta?.campuses.map((c) => (
                        <option key={c.id} value={c.id}>
                          {c.code} — {c.name}
                        </option>
                      ))}
                    </select>
                    <select
                      value={batchDivisionFilter}
                      onChange={(e) => setBatchDivisionFilter(e.target.value)}
                      className="h-9 px-2.5 rounded-lg border border-slate-200 text-xs font-semibold bg-white"
                    >
                      <option value="ALL">All OCS Divisions</option>
                      {(batchCampusFilter === "ALL"
                        ? meta?.ocs_divisions
                        : meta?.ocs_divisions.filter(
                            (d) => String(d.campus_id) === batchCampusFilter
                          )
                      )?.map((d) => (
                        <option key={d.id} value={d.id}>
                          {d.name}
                        </option>
                      ))}
                    </select>
                  </div>

                  {filteredBatches.length === 0 ? (
                    <div className="border border-slate-200 rounded-xl p-8 text-center text-xs text-slate-500">
                      <div className="font-bold text-slate-800">No batches match current filter</div>
                      <p className="mt-1">
                        Create a new batch on the left or widen the campus/division filter.
                      </p>
                    </div>
                  ) : (
                    <div className="overflow-x-auto border border-slate-200 rounded-xl">
                      <table className="w-full text-left border-collapse text-xs">
                        <thead>
                          <tr className="bg-slate-50 text-[11px] font-bold uppercase text-slate-600 border-b border-slate-200">
                            <th className="px-3 py-2">Batch & Code</th>
                            <th className="px-3 py-2">Campus / OCS Division</th>
                            <th className="px-3 py-2">Class Label</th>
                            <th className="px-3 py-2 text-center">Slots</th>
                            <th className="px-3 py-2 text-right">Actions</th>
                          </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                          {filteredBatches.map((b) => (
                            <tr
                              key={b.id}
                              className={b.is_active === false ? "bg-slate-50/70 opacity-75" : ""}
                            >
                              <td className="px-3 py-2">
                                <div className="font-bold text-slate-900">{b.name}</div>
                                <div className="text-[11px] font-mono text-slate-500">
                                  {b.code}
                                  {b.is_active === false ? " · ARCHIVED" : ""}
                                </div>
                              </td>
                              <td className="px-3 py-2">
                                <div className="font-semibold text-slate-800">
                                  {b.ocs_division_name || "Unassigned Division"}
                                </div>
                                <div className="text-[11px] text-slate-500">
                                  Campus: {b.campus_code || b.campus_id}
                                </div>
                              </td>
                              <td className="px-3 py-2">
                                <span className="inline-flex px-2 py-0.5 rounded-full bg-indigo-50 text-indigo-800 text-[11px] font-bold">
                                  {b.short_class_label}
                                </span>
                              </td>
                              <td className="px-3 py-2 text-center font-bold text-slate-700">
                                {b.slots_count ?? 0}
                              </td>
                              <td className="px-3 py-2 text-right">
                                <div className="inline-flex items-center gap-1">
                                  <button
                                    type="button"
                                    onClick={() => startEditBatch(b)}
                                    className="p-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 border-0"
                                    title="Edit batch"
                                  >
                                    <Pencil className="w-3.5 h-3.5" />
                                  </button>
                                  <button
                                    type="button"
                                    onClick={() => void handleDeleteBatch(b)}
                                    className="p-1.5 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-700 border-0"
                                    title="Remove or archive batch"
                                  >
                                    <Trash2 className="w-3.5 h-3.5" />
                                  </button>
                                </div>
                              </td>
                            </tr>
                          ))}
                        </tbody>
                      </table>
                    </div>
                  )}
                </div>
              </div>
            )}

            {/* TAB 2: BUILDINGS & BLOCKS */}
            {activeTab === "buildings" && (
              <div className="grid grid-cols-1 xl:grid-cols-12 gap-4">
                <form
                  onSubmit={handleSaveBuilding}
                  className="xl:col-span-4 bg-white border border-slate-200 rounded-xl p-4 space-y-3 h-fit"
                >
                  <div className="flex items-center justify-between gap-2 border-b border-slate-100 pb-2.5">
                    <h2 className="text-sm font-bold text-[#0f172a]">
                      {bldEditingId ? "Edit Building / Block" : "Create Building / Block"}
                    </h2>
                    {bldEditingId && (
                      <button
                        type="button"
                        onClick={resetBuildingForm}
                        className="text-xs font-semibold text-slate-600 hover:text-slate-900 border-0 bg-transparent"
                      >
                        Cancel Edit
                      </button>
                    )}
                  </div>

                  <div>
                    <label className="block text-[11px] font-bold text-slate-600 uppercase mb-1">
                      Campus / Wing
                    </label>
                    <select
                      value={bldCampusId}
                      onChange={(e) => setBldCampusId(e.target.value)}
                      className="w-full h-9 px-2.5 rounded-lg border border-slate-200 bg-white text-xs font-semibold text-slate-900"
                      required
                    >
                      {meta?.campuses.map((c) => (
                        <option key={c.id} value={c.id}>
                          {c.code} — {c.name}
                        </option>
                      ))}
                    </select>
                  </div>

                  <div className="grid grid-cols-2 gap-2.5">
                    <div>
                      <label className="block text-[11px] font-bold text-slate-600 uppercase mb-1">
                        Building Code
                      </label>
                      <input
                        type="text"
                        value={bldCode}
                        onChange={(e) => setBldCode(e.target.value.toUpperCase())}
                        placeholder="e.g. B5 or BLOCK-A"
                        className="w-full h-9 px-2.5 rounded-lg border border-slate-200 bg-white text-xs font-bold uppercase text-slate-900"
                        required
                      />
                    </div>
                    <div>
                      <label className="block text-[11px] font-bold text-slate-600 uppercase mb-1">
                        Primary Stream
                      </label>
                      <select
                        value={bldStream}
                        onChange={(e) => setBldStream(e.target.value)}
                        className="w-full h-9 px-2.5 rounded-lg border border-slate-200 bg-white text-xs font-semibold text-slate-900"
                      >
                        {STREAM_OPTIONS.map((s) => (
                          <option key={s} value={s}>
                            {s}
                          </option>
                        ))}
                      </select>
                    </div>
                  </div>

                  <div className="grid grid-cols-3 gap-2.5">
                    <div className="col-span-2">
                      <label className="block text-[11px] font-bold text-slate-600 uppercase mb-1">
                        Building Display Name
                      </label>
                      <input
                        type="text"
                        value={bldName}
                        onChange={(e) => setBldName(e.target.value)}
                        placeholder="e.g. Academic Block B5"
                        className="w-full h-9 px-2.5 rounded-lg border border-slate-200 bg-white text-xs font-semibold text-slate-900"
                        required
                      />
                    </div>
                    <div>
                      <label className="block text-[11px] font-bold text-slate-600 uppercase mb-1">
                        Sort Order
                      </label>
                      <input
                        type="number"
                        min={0}
                        max={999}
                        value={bldSortOrder}
                        onChange={(e) => setBldSortOrder(e.target.value)}
                        className="w-full h-9 px-2.5 rounded-lg border border-slate-200 bg-white text-xs font-semibold text-slate-900"
                      />
                    </div>
                  </div>

                  <button
                    type="submit"
                    disabled={bldSaving}
                    className="w-full h-9 rounded-lg bg-[#1e3a8a] hover:bg-[#172554] !text-white text-xs font-bold border-0 inline-flex items-center justify-center gap-1.5 disabled:opacity-60"
                  >
                    <Plus className="w-3.5 h-3.5" />
                    {bldSaving
                      ? "Saving..."
                      : bldEditingId
                        ? "Update Building"
                        : "Create Building"}
                  </button>
                </form>

                <div className="xl:col-span-8 bg-white border border-slate-200 rounded-xl p-4 space-y-3">
                  <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
                    <div className="relative">
                      <Search className="w-3.5 h-3.5 text-slate-400 absolute left-2.5 top-2.5" />
                      <input
                        type="text"
                        value={bldSearch}
                        onChange={(e) => setBldSearch(e.target.value)}
                        placeholder="Search building code, name or stream..."
                        className="w-full h-9 pl-8 pr-2.5 rounded-lg border border-slate-200 text-xs font-semibold"
                      />
                    </div>
                    <select
                      value={bldCampusFilter}
                      onChange={(e) => setBldCampusFilter(e.target.value)}
                      className="h-9 px-2.5 rounded-lg border border-slate-200 text-xs font-semibold bg-white"
                    >
                      <option value="ALL">All Campuses</option>
                      {meta?.campuses.map((c) => (
                        <option key={c.id} value={c.id}>
                          {c.code} — {c.name}
                        </option>
                      ))}
                    </select>
                  </div>

                  {filteredBuildings.length === 0 ? (
                    <div className="border border-slate-200 rounded-xl p-8 text-center text-xs text-slate-500">
                      <div className="font-bold text-slate-800">No buildings found</div>
                      <p className="mt-1">
                        Create a building block on the left to start assigning rooms and floors.
                      </p>
                    </div>
                  ) : (
                    <div className="overflow-x-auto border border-slate-200 rounded-xl">
                      <table className="w-full text-left border-collapse text-xs">
                        <thead>
                          <tr className="bg-slate-50 text-[11px] font-bold uppercase text-slate-600 border-b border-slate-200">
                            <th className="px-3 py-2">Code & Name</th>
                            <th className="px-3 py-2">Campus</th>
                            <th className="px-3 py-2">Stream</th>
                            <th className="px-3 py-2 text-center">Rooms</th>
                            <th className="px-3 py-2 text-center">Order</th>
                            <th className="px-3 py-2 text-right">Actions</th>
                          </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                          {filteredBuildings.map((b) => (
                            <tr key={b.id}>
                              <td className="px-3 py-2">
                                <div className="font-bold text-slate-900">{b.code}</div>
                                <div className="text-[11px] text-slate-500">{b.name}</div>
                              </td>
                              <td className="px-3 py-2 font-semibold text-slate-700">
                                {b.campus_code || b.campus_name || b.campus_id}
                              </td>
                              <td className="px-3 py-2">
                                <span className="inline-flex px-2 py-0.5 rounded-full bg-slate-100 text-slate-700 text-[11px] font-bold">
                                  {b.stream}
                                </span>
                              </td>
                              <td className="px-3 py-2 text-center font-bold text-slate-700">
                                {b.rooms_count ?? 0}
                              </td>
                              <td className="px-3 py-2 text-center text-slate-500">
                                {b.sort_order}
                              </td>
                              <td className="px-3 py-2 text-right">
                                <div className="inline-flex items-center gap-1">
                                  <button
                                    type="button"
                                    onClick={() => startEditBuilding(b)}
                                    className="p-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 border-0"
                                    title="Edit building"
                                  >
                                    <Pencil className="w-3.5 h-3.5" />
                                  </button>
                                  <button
                                    type="button"
                                    onClick={() => void handleDeleteBuilding(b)}
                                    className="p-1.5 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-700 border-0"
                                    title="Delete building (only when empty)"
                                  >
                                    <Trash2 className="w-3.5 h-3.5" />
                                  </button>
                                </div>
                              </td>
                            </tr>
                          ))}
                        </tbody>
                      </table>
                    </div>
                  )}
                </div>
              </div>
            )}

            {/* TAB 3: ROOMS & FLOORS */}
            {activeTab === "rooms" && (
              <div className="grid grid-cols-1 xl:grid-cols-12 gap-4">
                <form
                  onSubmit={handleSaveRoom}
                  className="xl:col-span-4 bg-white border border-slate-200 rounded-xl p-4 space-y-3 h-fit"
                >
                  <div className="flex items-center justify-between gap-2 border-b border-slate-100 pb-2.5">
                    <h2 className="text-sm font-bold text-[#0f172a]">
                      {roomEditingId ? "Edit Room & Floor" : "Create Room & Assign Floor"}
                    </h2>
                    {roomEditingId && (
                      <button
                        type="button"
                        onClick={resetRoomForm}
                        className="text-xs font-semibold text-slate-600 hover:text-slate-900 border-0 bg-transparent"
                      >
                        Cancel Edit
                      </button>
                    )}
                  </div>

                  <div className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-1 gap-2.5">
                    <div>
                      <label className="block text-[11px] font-bold text-slate-600 uppercase mb-1">
                        Campus / Wing
                      </label>
                      <select
                        value={roomCampusId}
                        onChange={(e) => {
                          const cId = e.target.value;
                          setRoomCampusId(cId);
                          const firstBld = buildings.find(
                            (b) => String(b.campus_id) === cId
                          );
                          setRoomBuildingId(firstBld ? String(firstBld.id) : "");
                        }}
                        className="w-full h-9 px-2.5 rounded-lg border border-slate-200 bg-white text-xs font-semibold text-slate-900"
                        required
                      >
                        {meta?.campuses.map((c) => (
                          <option key={c.id} value={c.id}>
                            {c.code} — {c.name}
                          </option>
                        ))}
                      </select>
                    </div>

                    <div>
                      <label className="block text-[11px] font-bold text-slate-600 uppercase mb-1">
                        Building / Block
                      </label>
                      <select
                        value={roomBuildingId}
                        onChange={(e) => setRoomBuildingId(e.target.value)}
                        className="w-full h-9 px-2.5 rounded-lg border border-slate-200 bg-white text-xs font-semibold text-slate-900"
                        required
                      >
                        <option value="">Select Building...</option>
                        {buildingsForRoomForm.map((b) => (
                          <option key={b.id} value={b.id}>
                            {b.code} — {b.name}
                          </option>
                        ))}
                      </select>
                    </div>
                  </div>

                  <div className="grid grid-cols-2 gap-2.5">
                    <div>
                      <label className="block text-[11px] font-bold text-slate-600 uppercase mb-1">
                        Room No. / Label
                      </label>
                      <input
                        type="text"
                        value={roomNo}
                        onChange={(e) => setRoomNo(e.target.value)}
                        placeholder="e.g. B5-305 or Room 204"
                        className="w-full h-9 px-2.5 rounded-lg border border-slate-200 bg-white text-xs font-bold text-slate-900"
                        required
                      />
                    </div>
                    <div>
                      <label className="block text-[11px] font-bold text-slate-600 uppercase mb-1">
                        Floor Assignment
                      </label>
                      <select
                        value={roomFloorLabel}
                        onChange={(e) => setRoomFloorLabel(e.target.value)}
                        className="w-full h-9 px-2.5 rounded-lg border border-slate-200 bg-white text-xs font-semibold text-slate-900"
                        required
                      >
                        {floorOptions.map((fl) => (
                          <option key={fl} value={fl}>
                            {fl}
                          </option>
                        ))}
                      </select>
                    </div>
                  </div>

                  <div className="grid grid-cols-2 gap-2.5">
                    <div>
                      <label className="block text-[11px] font-bold text-slate-600 uppercase mb-1">
                        Room Type
                      </label>
                      <select
                        value={roomType}
                        onChange={(e) => setRoomType(e.target.value)}
                        className="w-full h-9 px-2.5 rounded-lg border border-slate-200 bg-white text-xs font-semibold text-slate-900"
                      >
                        {ROOM_TYPE_OPTIONS.map((rt) => (
                          <option key={rt} value={rt}>
                            {rt}
                          </option>
                        ))}
                      </select>
                    </div>
                    <div>
                      <label className="block text-[11px] font-bold text-slate-600 uppercase mb-1">
                        Capacity (Optional)
                      </label>
                      <input
                        type="number"
                        min={1}
                        max={2000}
                        value={roomCapacity}
                        onChange={(e) => setRoomCapacity(e.target.value)}
                        placeholder="e.g. 120"
                        className="w-full h-9 px-2.5 rounded-lg border border-slate-200 bg-white text-xs font-semibold text-slate-900"
                      />
                    </div>
                  </div>

                  {roomEditingId && (
                    <label className="flex items-center gap-2 text-xs font-semibold text-slate-700 pt-1">
                      <input
                        type="checkbox"
                        checked={roomActive}
                        onChange={(e) => setRoomActive(e.target.checked)}
                        className="rounded border-slate-300"
                      />
                      Room is active in schedule matrix
                    </label>
                  )}

                  <button
                    type="submit"
                    disabled={roomSaving}
                    className="w-full h-9 rounded-lg bg-[#1e3a8a] hover:bg-[#172554] !text-white text-xs font-bold border-0 inline-flex items-center justify-center gap-1.5 disabled:opacity-60"
                  >
                    <Plus className="w-3.5 h-3.5" />
                    {roomSaving
                      ? "Saving..."
                      : roomEditingId
                        ? "Update Room & Floor"
                        : "Create Room"}
                  </button>
                </form>

                <div className="xl:col-span-8 bg-white border border-slate-200 rounded-xl p-4 space-y-3">
                  <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2">
                    <div className="relative">
                      <Search className="w-3.5 h-3.5 text-slate-400 absolute left-2.5 top-2.5" />
                      <input
                        type="text"
                        value={roomSearch}
                        onChange={(e) => setRoomSearch(e.target.value)}
                        placeholder="Search room or floor..."
                        className="w-full h-9 pl-8 pr-2.5 rounded-lg border border-slate-200 text-xs font-semibold"
                      />
                    </div>
                    <select
                      value={roomCampusFilter}
                      onChange={(e) => {
                        setRoomCampusFilter(e.target.value);
                        setRoomBuildingFilter("ALL");
                      }}
                      className="h-9 px-2.5 rounded-lg border border-slate-200 text-xs font-semibold bg-white"
                    >
                      <option value="ALL">All Campuses</option>
                      {meta?.campuses.map((c) => (
                        <option key={c.id} value={c.id}>
                          {c.code} — {c.name}
                        </option>
                      ))}
                    </select>
                    <select
                      value={roomBuildingFilter}
                      onChange={(e) => setRoomBuildingFilter(e.target.value)}
                      className="h-9 px-2.5 rounded-lg border border-slate-200 text-xs font-semibold bg-white"
                    >
                      <option value="ALL">All Buildings</option>
                      {buildingsForRoomFilter.map((b) => (
                        <option key={b.id} value={b.id}>
                          {b.code} — {b.name}
                        </option>
                      ))}
                    </select>
                    <select
                      value={roomFloorFilter}
                      onChange={(e) => setRoomFloorFilter(e.target.value)}
                      className="h-9 px-2.5 rounded-lg border border-slate-200 text-xs font-semibold bg-white"
                    >
                      <option value="ALL">All Floors</option>
                      {floorOptions.map((fl) => (
                        <option key={fl} value={fl}>
                          {fl}
                        </option>
                      ))}
                    </select>
                  </div>

                  {filteredRooms.length === 0 ? (
                    <div className="border border-slate-200 rounded-xl p-8 text-center text-xs text-slate-500">
                      <div className="font-bold text-slate-800">No rooms match filter</div>
                      <p className="mt-1">
                        Create a new room on the left or change the Building / Floor filter.
                      </p>
                    </div>
                  ) : (
                    <div className="overflow-x-auto border border-slate-200 rounded-xl">
                      <table className="w-full text-left border-collapse text-xs">
                        <thead>
                          <tr className="bg-slate-50 text-[11px] font-bold uppercase text-slate-600 border-b border-slate-200">
                            <th className="px-3 py-2">Room No.</th>
                            <th className="px-3 py-2">Building & Campus</th>
                            <th className="px-3 py-2">Floor</th>
                            <th className="px-3 py-2">Type</th>
                            <th className="px-3 py-2 text-center">Slots</th>
                            <th className="px-3 py-2 text-right">Actions</th>
                          </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                          {filteredRooms.map((r) => (
                            <tr
                              key={r.id}
                              className={r.is_active === false ? "bg-slate-50/70 opacity-75" : ""}
                            >
                              <td className="px-3 py-2">
                                <div className="font-bold text-slate-900">{r.room_no}</div>
                                <div className="text-[11px] text-slate-500">
                                  {r.capacity ? `Cap ${r.capacity}` : "Cap N/A"}
                                  {r.is_active === false ? " · ARCHIVED" : ""}
                                </div>
                              </td>
                              <td className="px-3 py-2">
                                <div className="font-semibold text-slate-800">
                                  {r.building_code || r.building_id}
                                </div>
                                <div className="text-[11px] text-slate-500">
                                  {r.campus_code || r.campus_id}
                                </div>
                              </td>
                              <td className="px-3 py-2">
                                <span className="inline-flex px-2 py-0.5 rounded-full bg-sky-50 text-sky-800 text-[11px] font-bold">
                                  {r.floor_label}
                                </span>
                              </td>
                              <td className="px-3 py-2 font-semibold text-slate-700">
                                {r.room_type}
                              </td>
                              <td className="px-3 py-2 text-center font-bold text-slate-700">
                                {r.slots_count ?? 0}
                              </td>
                              <td className="px-3 py-2 text-right">
                                <div className="inline-flex items-center gap-1">
                                  <button
                                    type="button"
                                    onClick={() => startEditRoom(r)}
                                    className="p-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 border-0"
                                    title="Edit room & floor"
                                  >
                                    <Pencil className="w-3.5 h-3.5" />
                                  </button>
                                  <button
                                    type="button"
                                    onClick={() => void handleDeleteRoom(r)}
                                    className="p-1.5 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-700 border-0"
                                    title="Remove or archive room"
                                  >
                                    <Trash2 className="w-3.5 h-3.5" />
                                  </button>
                                </div>
                              </td>
                            </tr>
                          ))}
                        </tbody>
                      </table>
                    </div>
                  )}
                </div>
              </div>
            )}
          </>
        )}
      </div>
    </AppShell>
  );
}
