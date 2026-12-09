"use client";

import React, { useCallback, useEffect, useMemo, useState } from "react";
import { AppShell } from "@/components/AppShell";
import { LoadingState } from "@/components/LoadingState";
import { SideDrawer } from "@/components/SideDrawer";
import { ApiError, apiRequest } from "@/lib/api";
import { useAuthGuard } from "@/lib/useAuthGuard";
import type {
  Batch,
  BuildingManagedItem,
  CampusManagedItem,
  OcsDivisionManagedItem,
  RoomManagedItem,
} from "@/lib/types";
import {
  Ban,
  Building2,
  Check,
  CheckCircle2,
  DoorOpen,
  Grid3X3,
  MapPin,
  Pencil,
  Plus,
  Search,
  Trash2,
  Users,
} from "lucide-react";

type SetupTab = "campuses" | "divisions" | "buildings" | "rooms" | "batches";

const BUILDING_STREAMS = ["NEET", "JEE", "MIXED", "ALL"] as const;
const DIVISION_STREAMS = ["NEET", "JEE", "PRE_FDN", "MIXED", "ALL"] as const;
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

  const [activeTab, setActiveTab] = useState<SetupTab>("campuses");
  const [loading, setLoading] = useState(true);
  const [drawerOpen, setDrawerOpen] = useState(false);
  const [drawerErr, setDrawerErr] = useState<string | null>(null);
  const [feedback, setFeedback] = useState<{
    type: "ok" | "err";
    text: string;
  } | null>(null);

  // Campuses / Wings state
  const [campuses, setCampuses] = useState<CampusManagedItem[]>([]);
  const [campusSearch, setCampusSearch] = useState("");
  const [campusEditingId, setCampusEditingId] = useState<number | null>(null);
  const [campusCode, setCampusCode] = useState("");
  const [campusName, setCampusName] = useState("");
  const [campusShortName, setCampusShortName] = useState("");
  const [campusSortOrder, setCampusSortOrder] = useState("10");
  const [campusActive, setCampusActive] = useState(true);
  const [campusSaving, setCampusSaving] = useState(false);

  // OCS Divisions state
  const [divisions, setDivisions] = useState<OcsDivisionManagedItem[]>([]);
  const [divCampusFilter, setDivCampusFilter] = useState<string>("ALL");
  const [divSearch, setDivSearch] = useState("");
  const [divEditingId, setDivEditingId] = useState<number | null>(null);
  const [divCampusId, setDivCampusId] = useState<string>("");
  const [divCode, setDivCode] = useState("");
  const [divName, setDivName] = useState("");
  const [divStream, setDivStream] = useState<string>("NEET");
  const [divSortOrder, setDivSortOrder] = useState("10");
  const [divActive, setDivActive] = useState(true);
  const [divSaving, setDivSaving] = useState(false);

  // Buildings state
  const [buildings, setBuildings] = useState<BuildingManagedItem[]>([]);
  const [bldCampusFilter, setBldCampusFilter] = useState<string>("ALL");
  const [bldSearch, setBldSearch] = useState("");
  const [bldEditingId, setBldEditingId] = useState<number | null>(null);
  const [bldCampusId, setBldCampusId] = useState<string>("");
  const [bldCode, setBldCode] = useState("");
  const [bldName, setBldName] = useState("");
  const [bldStream, setBldStream] = useState<string>("NEET");
  const [bldSortOrder, setBldSortOrder] = useState<string>("10");
  const [bldActive, setBldActive] = useState(true);
  const [bldSaving, setBldSaving] = useState(false);

  // Rooms & Floors state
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

  // Batches state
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

  const loadAll = useCallback(async () => {
    setLoading(true);
    try {
      const [campusRes, divRes, bldRes, roomRes, batchRes] = await Promise.all([
        apiRequest<{ success: boolean; data: { campuses: CampusManagedItem[] } }>(
          "/ocs/campuses"
        ),
        apiRequest<{ success: boolean; data: { divisions: OcsDivisionManagedItem[] } }>(
          "/ocs/divisions"
        ),
        apiRequest<{ success: boolean; data: { buildings: BuildingManagedItem[] } }>(
          "/ocs/buildings"
        ),
        apiRequest<{
          success: boolean;
          data: { rooms: RoomManagedItem[]; floor_options?: string[] };
        }>("/ocs/rooms"),
        apiRequest<{ success: boolean; data: { batches: Batch[] } }>("/ocs/batches"),
      ]);

      const loadedCampuses = campusRes.data?.campuses || [];
      const loadedDivisions = divRes.data?.divisions || [];
      const loadedBuildings = bldRes.data?.buildings || [];
      const loadedRooms = roomRes.data?.rooms || [];
      const loadedFloors = roomRes.data?.floor_options || [];
      const loadedBatches = batchRes.data?.batches || [];

      setCampuses(loadedCampuses);
      setDivisions(loadedDivisions);
      setBuildings(loadedBuildings);
      setRooms(loadedRooms);
      setBatches(loadedBatches);
      if (loadedFloors.length > 0) {
        setFloorOptions(loadedFloors);
      }

      if (loadedCampuses.length > 0) {
        const defaultCampusId = String(loadedCampuses[0].id);
        setDivCampusId((prev) => prev || defaultCampusId);
        setBldCampusId((prev) => prev || defaultCampusId);
        setRoomCampusId((prev) => prev || defaultCampusId);
        setBatchCampusId((prev) => prev || defaultCampusId);

        const firstDiv = loadedDivisions.find(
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
        text: err instanceof Error ? err.message : "Failed to load setup records.",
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

  const activeCampuses = useMemo(
    () => campuses.filter((c) => c.is_active),
    [campuses]
  );

  // Derived table filters
  const filteredCampuses = useMemo(() => {
    const q = campusSearch.trim().toLowerCase();
    if (!q) return campuses;
    return campuses.filter((c) =>
      `${c.code} ${c.name} ${c.short_name}`.toLowerCase().includes(q)
    );
  }, [campuses, campusSearch]);

  const filteredDivisions = useMemo(() => {
    const q = divSearch.trim().toLowerCase();
    return divisions.filter((d) => {
      if (divCampusFilter !== "ALL" && String(d.campus_id) !== divCampusFilter) {
        return false;
      }
      if (!q) return true;
      return `${d.code} ${d.name} ${d.stream} ${d.campus_code || ""} ${d.campus_name || ""}`
        .toLowerCase()
        .includes(q);
    });
  }, [divisions, divCampusFilter, divSearch]);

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

  const filteredDivisionsForBatchForm = useMemo(() => {
    if (!batchCampusId) return divisions;
    return divisions.filter((d) => String(d.campus_id) === batchCampusId);
  }, [divisions, batchCampusId]);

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

  function openCreateDrawer() {
    setDrawerErr(null);
    setFeedback(null);
    const defaultCampus = activeCampuses[0] || campuses[0];
    const defaultCampusStr = defaultCampus ? String(defaultCampus.id) : "";

    if (activeTab === "campuses") {
      setCampusEditingId(null);
      setCampusCode("");
      setCampusName("");
      setCampusShortName("");
      setCampusSortOrder("10");
      setCampusActive(true);
    } else if (activeTab === "divisions") {
      setDivEditingId(null);
      setDivCampusId(defaultCampusStr);
      setDivCode("");
      setDivName("");
      setDivStream("NEET");
      setDivSortOrder("10");
      setDivActive(true);
    } else if (activeTab === "buildings") {
      setBldEditingId(null);
      setBldCampusId(defaultCampusStr);
      setBldCode("");
      setBldName("");
      setBldStream("NEET");
      setBldSortOrder("10");
      setBldActive(true);
    } else if (activeTab === "rooms") {
      setRoomEditingId(null);
      setRoomCampusId(defaultCampusStr);
      const firstBld = buildings.find((b) => String(b.campus_id) === defaultCampusStr);
      setRoomBuildingId(firstBld ? String(firstBld.id) : "");
      setRoomNo("");
      setRoomType("CLASSROOM");
      setRoomFloorLabel("Ground Floor");
      setRoomCapacity("");
      setRoomActive(true);
    } else if (activeTab === "batches") {
      setBatchEditingId(null);
      setBatchCampusId(defaultCampusStr);
      const firstDiv = divisions.find((d) => String(d.campus_id) === defaultCampusStr);
      setBatchDivisionId(firstDiv ? String(firstDiv.id) : "");
      setBatchName("");
      setBatchCode("");
      setBatchShortLabel("11th NEET");
      setBatchActive(true);
    }
    setDrawerOpen(true);
  }

  // Campus handlers
  function startEditCampus(c: CampusManagedItem) {
    setDrawerErr(null);
    setCampusEditingId(c.id);
    setCampusCode(c.code);
    setCampusName(c.name);
    setCampusShortName(c.short_name);
    setCampusSortOrder(String(c.sort_order ?? 10));
    setCampusActive(c.is_active !== false);
    setDrawerOpen(true);
  }

  async function handleSaveCampus(e: React.FormEvent) {
    e.preventDefault();
    if (!campusCode.trim() || !campusName.trim()) {
      setDrawerErr("Provide Campus Code and Campus Full Name.");
      return;
    }
    setCampusSaving(true);
    setDrawerErr(null);
    try {
      const payload = {
        code: campusCode.trim().toUpperCase(),
        name: campusName.trim(),
        short_name: campusShortName.trim() || campusCode.trim().toUpperCase(),
        sort_order: Number(campusSortOrder || "10"),
        is_active: campusActive,
      };
      if (campusEditingId) {
        await apiRequest(`/ocs/campuses/${campusEditingId}`, {
          method: "PUT",
          body: JSON.stringify(payload),
        });
        setFeedback({ type: "ok", text: "Campus / Wing updated cleanly." });
      } else {
        await apiRequest("/ocs/campuses", {
          method: "POST",
          body: JSON.stringify(payload),
        });
        setFeedback({ type: "ok", text: "New Campus / Wing created." });
      }
      setDrawerOpen(false);
      await loadAll();
    } catch (err) {
      setDrawerErr(err instanceof ApiError ? err.message : "Failed to save campus.");
    } finally {
      setCampusSaving(false);
    }
  }

  async function handleToggleCampus(c: CampusManagedItem) {
    setFeedback(null);
    try {
      const nextActive = !c.is_active;
      await apiRequest(`/ocs/campuses/${c.id}`, {
        method: "PUT",
        body: JSON.stringify({ is_active: nextActive }),
      });
      setFeedback({
        type: "ok",
        text: nextActive
          ? `Campus '${c.code}' activated cleanly.`
          : `Campus '${c.code}' deactivated — all past schedules, DPRs, and reports remain saved.`,
      });
      await loadAll();
    } catch (err) {
      setFeedback({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to update campus status.",
      });
    }
  }

  async function handleDeleteCampus(c: CampusManagedItem) {
    setFeedback(null);
    try {
      const res = await apiRequest<{ message: string }>(`/ocs/campuses/${c.id}`, {
        method: "DELETE",
      });
      setFeedback({ type: "ok", text: res.message || "Campus archived/removed cleanly." });
      await loadAll();
    } catch (err) {
      setFeedback({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to remove campus.",
      });
    }
  }

  // OCS Division handlers
  function startEditDivision(d: OcsDivisionManagedItem) {
    setDrawerErr(null);
    setDivEditingId(d.id);
    setDivCampusId(String(d.campus_id));
    setDivCode(d.code);
    setDivName(d.name);
    setDivStream(d.stream || "NEET");
    setDivSortOrder(String(d.sort_order ?? 10));
    setDivActive(d.is_active !== false);
    setDrawerOpen(true);
  }

  async function handleSaveDivision(e: React.FormEvent) {
    e.preventDefault();
    if (!divCampusId || !divCode.trim() || !divName.trim()) {
      setDrawerErr("Select Campus / Wing and provide Division Code & Name.");
      return;
    }
    setDivSaving(true);
    setDrawerErr(null);
    try {
      const payload = {
        campus_id: Number(divCampusId),
        code: divCode.trim().toUpperCase(),
        name: divName.trim(),
        stream: divStream,
        sort_order: Number(divSortOrder || "10"),
        is_active: divActive,
      };
      if (divEditingId) {
        await apiRequest(`/ocs/divisions/${divEditingId}`, {
          method: "PUT",
          body: JSON.stringify(payload),
        });
        setFeedback({ type: "ok", text: "OCS Division Sheet updated cleanly." });
      } else {
        await apiRequest("/ocs/divisions", {
          method: "POST",
          body: JSON.stringify(payload),
        });
        setFeedback({ type: "ok", text: "New OCS Division Sheet created." });
      }
      setDrawerOpen(false);
      await loadAll();
    } catch (err) {
      setDrawerErr(err instanceof ApiError ? err.message : "Failed to save OCS division.");
    } finally {
      setDivSaving(false);
    }
  }

  async function handleToggleDivision(d: OcsDivisionManagedItem) {
    setFeedback(null);
    try {
      const nextActive = !(d.is_active !== false);
      await apiRequest(`/ocs/divisions/${d.id}`, {
        method: "PUT",
        body: JSON.stringify({ is_active: nextActive }),
      });
      setFeedback({
        type: "ok",
        text: nextActive
          ? `OCS Division '${d.code}' activated.`
          : `OCS Division '${d.code}' deactivated — all past slots & batches stay saved.`,
      });
      await loadAll();
    } catch (err) {
      setFeedback({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to update division status.",
      });
    }
  }

  async function handleDeleteDivision(d: OcsDivisionManagedItem) {
    setFeedback(null);
    try {
      const res = await apiRequest<{ message: string }>(`/ocs/divisions/${d.id}`, {
        method: "DELETE",
      });
      setFeedback({ type: "ok", text: res.message || "OCS Division updated." });
      await loadAll();
    } catch (err) {
      setFeedback({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to remove OCS division.",
      });
    }
  }

  // Building handlers
  function startEditBuilding(b: BuildingManagedItem) {
    setDrawerErr(null);
    setBldEditingId(b.id);
    setBldCampusId(String(b.campus_id));
    setBldCode(b.code);
    setBldName(b.name);
    setBldStream(b.stream || "NEET");
    setBldSortOrder(String(b.sort_order ?? 10));
    setBldActive(b.is_active !== false);
    setDrawerOpen(true);
  }

  async function handleSaveBuilding(e: React.FormEvent) {
    e.preventDefault();
    if (!bldCampusId || !bldCode.trim() || !bldName.trim()) {
      setDrawerErr("Select Campus and provide Building Code & Name.");
      return;
    }
    setBldSaving(true);
    setDrawerErr(null);
    try {
      const payload = {
        campus_id: Number(bldCampusId),
        code: bldCode.trim().toUpperCase(),
        name: bldName.trim(),
        stream: bldStream,
        sort_order: Number(bldSortOrder || "10"),
        is_active: bldActive,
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
      setDrawerOpen(false);
      await loadAll();
    } catch (err) {
      setDrawerErr(err instanceof ApiError ? err.message : "Failed to save building.");
    } finally {
      setBldSaving(false);
    }
  }

  async function handleToggleBuilding(b: BuildingManagedItem) {
    setFeedback(null);
    try {
      const nextActive = !(b.is_active !== false);
      await apiRequest(`/ocs/buildings/${b.id}`, {
        method: "PUT",
        body: JSON.stringify({ is_active: nextActive }),
      });
      setFeedback({
        type: "ok",
        text: nextActive
          ? `Building '${b.code}' activated.`
          : `Building '${b.code}' deactivated — past rooms & slots remain saved.`,
      });
      await loadAll();
    } catch (err) {
      setFeedback({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to update building status.",
      });
    }
  }

  async function handleDeleteBuilding(b: BuildingManagedItem) {
    setFeedback(null);
    try {
      const res = await apiRequest<{ message: string }>(`/ocs/buildings/${b.id}`, {
        method: "DELETE",
      });
      setFeedback({ type: "ok", text: res.message || "Building updated." });
      await loadAll();
    } catch (err) {
      setFeedback({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to remove building.",
      });
    }
  }

  // Room & Floor handlers
  function startEditRoom(r: RoomManagedItem) {
    setDrawerErr(null);
    setRoomEditingId(r.id);
    setRoomCampusId(String(r.campus_id));
    setRoomBuildingId(String(r.building_id));
    setRoomNo(r.room_no);
    setRoomType(r.room_type || "CLASSROOM");
    setRoomFloorLabel(r.floor_label || "Ground Floor");
    setRoomCapacity(r.capacity ? String(r.capacity) : "");
    setRoomActive(r.is_active !== false);
    setDrawerOpen(true);
  }

  async function handleSaveRoom(e: React.FormEvent) {
    e.preventDefault();
    if (!roomBuildingId || !roomNo.trim()) {
      setDrawerErr("Select Building and enter Room Number / Name.");
      return;
    }
    setRoomSaving(true);
    setDrawerErr(null);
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
      setDrawerOpen(false);
      await loadAll();
    } catch (err) {
      setDrawerErr(err instanceof ApiError ? err.message : "Failed to save room.");
    } finally {
      setRoomSaving(false);
    }
  }

  async function handleToggleRoom(r: RoomManagedItem) {
    setFeedback(null);
    try {
      const nextActive = r.is_active === false;
      await apiRequest(`/ocs/rooms/${r.id}`, {
        method: "PUT",
        body: JSON.stringify({ is_active: nextActive }),
      });
      setFeedback({
        type: "ok",
        text: nextActive
          ? `Room '${r.room_no}' activated.`
          : `Room '${r.room_no}' deactivated — past schedules stay saved.`,
      });
      await loadAll();
    } catch (err) {
      setFeedback({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to update room status.",
      });
    }
  }

  async function handleDeleteRoom(r: RoomManagedItem) {
    setFeedback(null);
    try {
      const res = await apiRequest<{ message: string }>(`/ocs/rooms/${r.id}`, {
        method: "DELETE",
      });
      setFeedback({ type: "ok", text: res.message || "Room updated." });
      await loadAll();
    } catch (err) {
      setFeedback({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to remove room.",
      });
    }
  }

  // Batch handlers
  function startEditBatch(b: Batch) {
    setDrawerErr(null);
    setBatchEditingId(b.id);
    setBatchCampusId(String(b.campus_id));
    setBatchDivisionId(b.ocs_division_id ? String(b.ocs_division_id) : "");
    setBatchName(b.name);
    setBatchShortLabel(b.short_class_label);
    setBatchCode(b.code || "");
    setBatchActive(b.is_active !== false);
    setDrawerOpen(true);
  }

  async function handleSaveBatch(e: React.FormEvent) {
    e.preventDefault();
    if (!batchName.trim() || !batchShortLabel.trim() || !batchDivisionId) {
      setDrawerErr("Select Campus & OCS Division, and enter Batch Name + Class Label.");
      return;
    }
    setBatchSaving(true);
    setDrawerErr(null);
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
      setDrawerOpen(false);
      await loadAll();
    } catch (err) {
      setDrawerErr(err instanceof ApiError ? err.message : "Failed to save batch.");
    } finally {
      setBatchSaving(false);
    }
  }

  async function handleToggleBatch(b: Batch) {
    setFeedback(null);
    try {
      const nextActive = b.is_active === false;
      await apiRequest(`/ocs/batches/${b.id}`, {
        method: "PUT",
        body: JSON.stringify({ is_active: nextActive }),
      });
      setFeedback({
        type: "ok",
        text: nextActive
          ? `Batch '${b.name}' activated.`
          : `Batch '${b.name}' deactivated — all historical slots stay saved.`,
      });
      await loadAll();
    } catch (err) {
      setFeedback({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to update batch status.",
      });
    }
  }

  async function handleDeleteBatch(b: Batch) {
    setFeedback(null);
    try {
      const res = await apiRequest<{ message: string }>(`/ocs/batches/${b.id}`, {
        method: "DELETE",
      });
      setFeedback({ type: "ok", text: res.message || "Batch updated." });
      await loadAll();
    } catch (err) {
      setFeedback({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to remove batch.",
      });
    }
  }

  if (authLoading || !user) {
    return <LoadingState label="Loading Master Topology Setup..." />;
  }

  const tabs: Array<{
    id: SetupTab;
    label: string;
    addLabel: string;
    count: number;
    icon: React.ReactNode;
  }> = [
    {
      id: "campuses",
      label: "Campuses / Wings",
      addLabel: "Add Campus",
      count: campuses.length,
      icon: <MapPin className="w-3.5 h-3.5" />,
    },
    {
      id: "divisions",
      label: "OCS Divisions",
      addLabel: "Add Division",
      count: divisions.length,
      icon: <Grid3X3 className="w-3.5 h-3.5" />,
    },
    {
      id: "buildings",
      label: "Buildings & Blocks",
      addLabel: "Add Building",
      count: buildings.length,
      icon: <Building2 className="w-3.5 h-3.5" />,
    },
    {
      id: "rooms",
      label: "Rooms & Floors",
      addLabel: "Add Room",
      count: rooms.length,
      icon: <DoorOpen className="w-3.5 h-3.5" />,
    },
    {
      id: "batches",
      label: "Batches",
      addLabel: "Add Batch",
      count: batches.length,
      icon: <Users className="w-3.5 h-3.5" />,
    },
  ];

  const activeTabMeta = tabs.find((t) => t.id === activeTab) || tabs[0];

  const drawerMeta = (() => {
    if (activeTab === "campuses") {
      return {
        title: campusEditingId ? "Edit Campus / Wing" : "Create Campus / Wing",
        subtitle: "Add campus code, short name, and status",
      };
    }
    if (activeTab === "divisions") {
      return {
        title: divEditingId ? "Edit OCS Division Sheet" : "Create OCS Division Sheet",
        subtitle: "Assign OCS division under its parent Campus / Wing",
      };
    }
    if (activeTab === "buildings") {
      return {
        title: bldEditingId ? "Edit Building / Block" : "Create Building / Block",
        subtitle: "Configure campus building code, name, and stream",
      };
    }
    if (activeTab === "rooms") {
      return {
        title: roomEditingId ? "Edit Room & Floor" : "Create Room & Assign Floor",
        subtitle: "Assign room to building and exact physical floor",
      };
    }
    return {
      title: batchEditingId ? "Edit Batch Placement" : "Create Batch & Placement",
      subtitle: "Assign batch under Campus & OCS Division with class label",
    };
  })();

  const inputCls =
    "w-full px-3 py-2 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white focus:outline-none font-medium text-[#010440]";
  const selectCls =
    "w-full px-3 py-2 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white focus:outline-none font-semibold text-[#010440]";
  const labelCls = "block text-[10px] font-bold uppercase text-[#4B71BF] mb-1";

  return (
    <AppShell
      user={user}
      title="Campus, Divisions & Setup"
      subtitle="Master directory for Campuses / Wings, OCS Division Sheets, Buildings, Rooms / Floors, and Batches"
    >
      <div className="w-full space-y-4">
        {/* Category Tabs + Single Create Drawer Trigger */}
        <div className="card-clean rounded-md p-3 bg-white flex flex-col lg:flex-row lg:items-center justify-between gap-2.5">
          <div className="grid grid-cols-2 sm:flex sm:flex-wrap gap-1.5">
            {tabs.map((t) => (
              <button
                key={t.id}
                type="button"
                onClick={() => {
                  setActiveTab(t.id);
                  setDrawerOpen(false);
                  setFeedback(null);
                }}
                className={`inline-flex items-center justify-center sm:justify-start gap-1.5 px-3 min-h-[36px] py-1.5 rounded-[4px] text-xs font-semibold border btn-tactile ${
                  activeTab === t.id
                    ? "bg-[#3B4FBF] !text-white border-[#3B4FBF]"
                    : "bg-[#F6F8FA] text-[#010440] border-slate-200 hover:border-[#3B4FBF]/45"
                }`}
              >
                {t.icon}
                <span>{t.label}</span>
                <span
                  className={`font-mono text-[10px] px-1.5 py-0.5 rounded-[3px] tabular-nums ${
                    activeTab === t.id
                      ? "bg-white/20 !text-white"
                      : "bg-white border border-slate-200 text-[#4B71BF]"
                  }`}
                >
                  {t.count}
                </span>
              </button>
            ))}
          </div>

          <button
            type="button"
            onClick={openCreateDrawer}
            className="inline-flex items-center justify-center gap-1.5 px-3.5 min-h-[36px] py-1.5 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] !text-white text-xs font-semibold whitespace-nowrap btn-tactile shrink-0"
          >
            <Plus className="w-3.5 h-3.5" />
            {activeTabMeta.addLabel}
          </button>
        </div>

        {feedback && (
          <div
            className={`px-3.5 py-2.5 rounded-[4px] border text-xs font-semibold flex items-center justify-between gap-2 ${
              feedback.type === "ok"
                ? "bg-[#99A637]/15 border-[#99A637] text-[#010440]"
                : "bg-rose-50 border-rose-300 text-rose-800"
            }`}
          >
            <div className="flex items-center gap-2">
              <CheckCircle2 className="w-4 h-4 shrink-0" />
              <span>{feedback.text}</span>
            </div>
            <button
              type="button"
              onClick={() => setFeedback(null)}
              className="text-xs underline border-0 bg-transparent"
            >
              Dismiss
            </button>
          </div>
        )}

        {loading && campuses.length === 0 ? (
          <LoadingState
            label="Loading Campuses, OCS Divisions, Buildings, Rooms & Batches..."
            compact
          />
        ) : (
          <>
            {/* TAB 1: CAMPUSES / WINGS */}
            {activeTab === "campuses" && (
              <div className="card-clean rounded-md overflow-hidden bg-white">
                <div className="px-4 py-3 border-b border-slate-200 bg-[#F6F8FA] flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                  <span className="text-xs font-bold text-[#010440] inline-flex items-center gap-1.5">
                    <MapPin className="w-3.5 h-3.5 text-[#3B4FBF]" />
                    Campuses &amp; Wings Directory ({filteredCampuses.length})
                  </span>
                  <div className="relative sm:w-72">
                    <Search className="w-3.5 h-3.5 text-[#4B71BF] absolute left-2.5 top-2.5" />
                    <input
                      type="text"
                      value={campusSearch}
                      onChange={(e) => setCampusSearch(e.target.value)}
                      placeholder="Search campus code or name..."
                      className="w-full pl-8 pr-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white focus:outline-none"
                    />
                  </div>
                </div>

                {filteredCampuses.length === 0 ? (
                  <div className="p-8 text-center text-xs text-slate-500">
                    No campuses match your search. Click &ldquo;Add Campus&rdquo; to create one.
                  </div>
                ) : (
                  <div className="overflow-x-auto ocs-scroll">
                    <table className="w-full text-left text-xs tabular-nums">
                      <thead className="bg-[#010440] text-white text-[10px] uppercase tracking-wider">
                        <tr>
                          <th className="px-3 py-2.5">Code &amp; Name</th>
                          <th className="px-3 py-2.5 text-center">Divisions</th>
                          <th className="px-3 py-2.5 text-center">Buildings</th>
                          <th className="px-3 py-2.5 text-center">Rooms</th>
                          <th className="px-3 py-2.5 text-center">Batches</th>
                          <th className="px-3 py-2.5 text-center">Status</th>
                          <th className="px-3 py-2.5 text-right">Actions</th>
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-[#CCD3D9]/60">
                        {filteredCampuses.map((c) => (
                          <tr key={c.id} className={c.is_active ? "hover:bg-[#F6F8FA]" : "bg-[#F6F8FA] opacity-75"}>
                            <td className="px-3 py-2.5">
                              <div className="font-bold text-[#010440]">
                                {c.code}{" "}
                                <span className="font-normal text-slate-500">({c.short_name})</span>
                              </div>
                              <div className="text-[11px] text-slate-600">{c.name}</div>
                            </td>
                            <td className="px-3 py-2.5 text-center font-semibold text-[#010440]">
                              {c.divisions_count ?? 0}
                            </td>
                            <td className="px-3 py-2.5 text-center font-semibold text-[#010440]">
                              {c.buildings_count ?? 0}
                            </td>
                            <td className="px-3 py-2.5 text-center font-semibold text-[#010440]">
                              {c.rooms_count ?? 0}
                            </td>
                            <td className="px-3 py-2.5 text-center font-semibold text-[#010440]">
                              {c.batches_count ?? 0}
                            </td>
                            <td className="px-3 py-2.5 text-center">
                              <span
                                className={`inline-flex px-2 py-0.5 rounded-[4px] border text-[10px] font-bold ${
                                  c.is_active
                                    ? "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                                    : "bg-rose-50 border-rose-300 text-rose-800"
                                }`}
                              >
                                {c.is_active ? "ACTIVE" : "DEACTIVATED"}
                              </span>
                            </td>
                            <td className="px-3 py-2.5 text-right whitespace-nowrap">
                              <div className="inline-flex items-center gap-1.5">
                                <button
                                  type="button"
                                  onClick={() => startEditCampus(c)}
                                  className="inline-flex items-center gap-1 px-2.5 py-1 rounded-[4px] border border-slate-200 hover:border-[#3B4FBF] bg-white text-[#010440] text-[11px] font-semibold btn-tactile"
                                >
                                  <Pencil className="w-3 h-3" />
                                  Edit
                                </button>
                                <button
                                  type="button"
                                  onClick={() => void handleToggleCampus(c)}
                                  className={`inline-flex items-center gap-1 px-2 py-1 rounded-[4px] border text-[11px] font-semibold btn-tactile ${
                                    c.is_active
                                      ? "bg-rose-50 hover:bg-rose-100 border-rose-200 text-rose-800"
                                      : "bg-[#99A637]/20 hover:bg-[#99A637]/35 border-[#99A637] text-[#010440]"
                                  }`}
                                >
                                  {c.is_active ? <Ban className="w-3 h-3" /> : <Check className="w-3 h-3" />}
                                  {c.is_active ? "Deactivate" : "Activate"}
                                </button>
                                <button
                                  type="button"
                                  onClick={() => void handleDeleteCampus(c)}
                                  className="p-1.5 rounded-[4px] border border-rose-200 hover:border-rose-400 bg-white text-rose-700 btn-tactile"
                                  title="Archive (if linked) or remove empty campus"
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
            )}

            {/* TAB 2: OCS DIVISIONS / SHEETS */}
            {activeTab === "divisions" && (
              <div className="card-clean rounded-md overflow-hidden bg-white">
                <div className="px-4 py-3 border-b border-slate-200 bg-[#F6F8FA] grid grid-cols-1 sm:grid-cols-2 gap-2">
                  <div className="relative">
                    <Search className="w-3.5 h-3.5 text-[#4B71BF] absolute left-2.5 top-2.5" />
                    <input
                      type="text"
                      value={divSearch}
                      onChange={(e) => setDivSearch(e.target.value)}
                      placeholder="Search OCS division code, name or stream..."
                      className="w-full pl-8 pr-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white focus:outline-none"
                    />
                  </div>
                  <select
                    value={divCampusFilter}
                    onChange={(e) => setDivCampusFilter(e.target.value)}
                    className="px-2.5 py-1.5 rounded-[4px] border border-slate-200 text-xs font-semibold bg-white text-[#010440]"
                  >
                    <option value="ALL">All Campuses / Wings</option>
                    {campuses.map((c) => (
                      <option key={c.id} value={c.id}>
                        {c.code} — {c.name}
                      </option>
                    ))}
                  </select>
                </div>

                {filteredDivisions.length === 0 ? (
                  <div className="p-8 text-center text-xs text-slate-500">
                    No OCS divisions match your filter. Click &ldquo;Add Division&rdquo; to create one.
                  </div>
                ) : (
                  <div className="overflow-x-auto ocs-scroll">
                    <table className="w-full text-left text-xs tabular-nums">
                      <thead className="bg-[#010440] text-white text-[10px] uppercase tracking-wider">
                        <tr>
                          <th className="px-3 py-2.5">Division Name &amp; Code</th>
                          <th className="px-3 py-2.5">Campus / Wing</th>
                          <th className="px-3 py-2.5">Stream</th>
                          <th className="px-3 py-2.5 text-center">Batches</th>
                          <th className="px-3 py-2.5 text-center">Slots</th>
                          <th className="px-3 py-2.5 text-center">Status</th>
                          <th className="px-3 py-2.5 text-right">Actions</th>
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-[#CCD3D9]/60">
                        {filteredDivisions.map((d) => {
                          const isActive = d.is_active !== false;
                          return (
                            <tr key={d.id} className={isActive ? "hover:bg-[#F6F8FA]" : "bg-[#F6F8FA] opacity-75"}>
                              <td className="px-3 py-2.5">
                                <div className="font-bold text-[#010440]">{d.name}</div>
                                <div className="text-[11px] font-mono text-slate-500">
                                  {d.code} · order {d.sort_order}
                                </div>
                              </td>
                              <td className="px-3 py-2.5 font-semibold text-[#010440]">
                                {d.campus_code || d.campus_name || d.campus_id}
                              </td>
                              <td className="px-3 py-2.5">
                                <span className="inline-flex px-2 py-0.5 rounded-[4px] bg-[#3B4FBF]/10 text-[#3B4FBF] text-[10px] font-bold">
                                  {d.stream}
                                </span>
                              </td>
                              <td className="px-3 py-2.5 text-center font-semibold text-[#010440]">
                                {d.batches_count ?? 0}
                              </td>
                              <td className="px-3 py-2.5 text-center font-semibold text-[#010440]">
                                {d.slots_count ?? 0}
                              </td>
                              <td className="px-3 py-2.5 text-center">
                                <span
                                  className={`inline-flex px-2 py-0.5 rounded-[4px] border text-[10px] font-bold ${
                                    isActive
                                      ? "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                                      : "bg-rose-50 border-rose-300 text-rose-800"
                                  }`}
                                >
                                  {isActive ? "ACTIVE" : "DEACTIVATED"}
                                </span>
                              </td>
                              <td className="px-3 py-2.5 text-right whitespace-nowrap">
                                <div className="inline-flex items-center gap-1.5">
                                  <button
                                    type="button"
                                    onClick={() => startEditDivision(d)}
                                    className="inline-flex items-center gap-1 px-2.5 py-1 rounded-[4px] border border-slate-200 hover:border-[#3B4FBF] bg-white text-[#010440] text-[11px] font-semibold btn-tactile"
                                  >
                                    <Pencil className="w-3 h-3" />
                                    Edit
                                  </button>
                                  <button
                                    type="button"
                                    onClick={() => void handleToggleDivision(d)}
                                    className={`inline-flex items-center gap-1 px-2 py-1 rounded-[4px] border text-[11px] font-semibold btn-tactile ${
                                      isActive
                                        ? "bg-rose-50 hover:bg-rose-100 border-rose-200 text-rose-800"
                                        : "bg-[#99A637]/20 hover:bg-[#99A637]/35 border-[#99A637] text-[#010440]"
                                    }`}
                                  >
                                    {isActive ? <Ban className="w-3 h-3" /> : <Check className="w-3 h-3" />}
                                    {isActive ? "Deactivate" : "Activate"}
                                  </button>
                                  <button
                                    type="button"
                                    onClick={() => void handleDeleteDivision(d)}
                                    className="p-1.5 rounded-[4px] border border-rose-200 hover:border-rose-400 bg-white text-rose-700 btn-tactile"
                                    title="Archive (if linked) or remove empty division"
                                  >
                                    <Trash2 className="w-3.5 h-3.5" />
                                  </button>
                                </div>
                              </td>
                            </tr>
                          );
                        })}
                      </tbody>
                    </table>
                  </div>
                )}
              </div>
            )}

            {/* TAB 3: BUILDINGS & BLOCKS */}
            {activeTab === "buildings" && (
              <div className="card-clean rounded-md overflow-hidden bg-white">
                <div className="px-4 py-3 border-b border-slate-200 bg-[#F6F8FA] grid grid-cols-1 sm:grid-cols-2 gap-2">
                  <div className="relative">
                    <Search className="w-3.5 h-3.5 text-[#4B71BF] absolute left-2.5 top-2.5" />
                    <input
                      type="text"
                      value={bldSearch}
                      onChange={(e) => setBldSearch(e.target.value)}
                      placeholder="Search building code, name or stream..."
                      className="w-full pl-8 pr-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white focus:outline-none"
                    />
                  </div>
                  <select
                    value={bldCampusFilter}
                    onChange={(e) => setBldCampusFilter(e.target.value)}
                    className="px-2.5 py-1.5 rounded-[4px] border border-slate-200 text-xs font-semibold bg-white text-[#010440]"
                  >
                    <option value="ALL">All Campuses / Wings</option>
                    {campuses.map((c) => (
                      <option key={c.id} value={c.id}>
                        {c.code} — {c.name}
                      </option>
                    ))}
                  </select>
                </div>

                {filteredBuildings.length === 0 ? (
                  <div className="p-8 text-center text-xs text-slate-500">
                    No buildings found. Click &ldquo;Add Building&rdquo; to create one.
                  </div>
                ) : (
                  <div className="overflow-x-auto ocs-scroll">
                    <table className="w-full text-left text-xs tabular-nums">
                      <thead className="bg-[#010440] text-white text-[10px] uppercase tracking-wider">
                        <tr>
                          <th className="px-3 py-2.5">Code &amp; Name</th>
                          <th className="px-3 py-2.5">Campus</th>
                          <th className="px-3 py-2.5">Stream</th>
                          <th className="px-3 py-2.5 text-center">Rooms</th>
                          <th className="px-3 py-2.5 text-center">Status</th>
                          <th className="px-3 py-2.5 text-right">Actions</th>
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-[#CCD3D9]/60">
                        {filteredBuildings.map((b) => {
                          const isActive = b.is_active !== false;
                          return (
                            <tr key={b.id} className={isActive ? "hover:bg-[#F6F8FA]" : "bg-[#F6F8FA] opacity-75"}>
                              <td className="px-3 py-2.5">
                                <div className="font-bold text-[#010440]">{b.code}</div>
                                <div className="text-[11px] text-slate-600">{b.name}</div>
                              </td>
                              <td className="px-3 py-2.5 font-semibold text-[#010440]">
                                {b.campus_code || b.campus_name || b.campus_id}
                              </td>
                              <td className="px-3 py-2.5">
                                <span className="inline-flex px-2 py-0.5 rounded-[4px] bg-[#3B4FBF]/10 text-[#3B4FBF] text-[10px] font-bold">
                                  {b.stream}
                                </span>
                              </td>
                              <td className="px-3 py-2.5 text-center font-semibold text-[#010440]">
                                {b.rooms_count ?? 0}
                              </td>
                              <td className="px-3 py-2.5 text-center">
                                <span
                                  className={`inline-flex px-2 py-0.5 rounded-[4px] border text-[10px] font-bold ${
                                    isActive
                                      ? "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                                      : "bg-rose-50 border-rose-300 text-rose-800"
                                  }`}
                                >
                                  {isActive ? "ACTIVE" : "DEACTIVATED"}
                                </span>
                              </td>
                              <td className="px-3 py-2.5 text-right whitespace-nowrap">
                                <div className="inline-flex items-center gap-1.5">
                                  <button
                                    type="button"
                                    onClick={() => startEditBuilding(b)}
                                    className="inline-flex items-center gap-1 px-2.5 py-1 rounded-[4px] border border-slate-200 hover:border-[#3B4FBF] bg-white text-[#010440] text-[11px] font-semibold btn-tactile"
                                  >
                                    <Pencil className="w-3 h-3" />
                                    Edit
                                  </button>
                                  <button
                                    type="button"
                                    onClick={() => void handleToggleBuilding(b)}
                                    className={`inline-flex items-center gap-1 px-2 py-1 rounded-[4px] border text-[11px] font-semibold btn-tactile ${
                                      isActive
                                        ? "bg-rose-50 hover:bg-rose-100 border-rose-200 text-rose-800"
                                        : "bg-[#99A637]/20 hover:bg-[#99A637]/35 border-[#99A637] text-[#010440]"
                                    }`}
                                  >
                                    {isActive ? <Ban className="w-3 h-3" /> : <Check className="w-3 h-3" />}
                                    {isActive ? "Deactivate" : "Activate"}
                                  </button>
                                  <button
                                    type="button"
                                    onClick={() => void handleDeleteBuilding(b)}
                                    className="p-1.5 rounded-[4px] border border-rose-200 hover:border-rose-400 bg-white text-rose-700 btn-tactile"
                                    title="Archive (if linked) or remove empty building"
                                  >
                                    <Trash2 className="w-3.5 h-3.5" />
                                  </button>
                                </div>
                              </td>
                            </tr>
                          );
                        })}
                      </tbody>
                    </table>
                  </div>
                )}
              </div>
            )}

            {/* TAB 4: ROOMS & FLOORS */}
            {activeTab === "rooms" && (
              <div className="card-clean rounded-md overflow-hidden bg-white">
                <div className="px-4 py-3 border-b border-slate-200 bg-[#F6F8FA] grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2">
                  <div className="relative">
                    <Search className="w-3.5 h-3.5 text-[#4B71BF] absolute left-2.5 top-2.5" />
                    <input
                      type="text"
                      value={roomSearch}
                      onChange={(e) => setRoomSearch(e.target.value)}
                      placeholder="Search room or floor..."
                      className="w-full pl-8 pr-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white focus:outline-none"
                    />
                  </div>
                  <select
                    value={roomCampusFilter}
                    onChange={(e) => {
                      setRoomCampusFilter(e.target.value);
                      setRoomBuildingFilter("ALL");
                    }}
                    className="px-2.5 py-1.5 rounded-[4px] border border-slate-200 text-xs font-semibold bg-white text-[#010440]"
                  >
                    <option value="ALL">All Campuses</option>
                    {campuses.map((c) => (
                      <option key={c.id} value={c.id}>
                        {c.code} — {c.name}
                      </option>
                    ))}
                  </select>
                  <select
                    value={roomBuildingFilter}
                    onChange={(e) => setRoomBuildingFilter(e.target.value)}
                    className="px-2.5 py-1.5 rounded-[4px] border border-slate-200 text-xs font-semibold bg-white text-[#010440]"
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
                    className="px-2.5 py-1.5 rounded-[4px] border border-slate-200 text-xs font-semibold bg-white text-[#010440]"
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
                  <div className="p-8 text-center text-xs text-slate-500">
                    No rooms match filter. Click &ldquo;Add Room&rdquo; to create one.
                  </div>
                ) : (
                  <div className="overflow-x-auto ocs-scroll">
                    <table className="w-full text-left text-xs tabular-nums">
                      <thead className="bg-[#010440] text-white text-[10px] uppercase tracking-wider">
                        <tr>
                          <th className="px-3 py-2.5">Room No.</th>
                          <th className="px-3 py-2.5">Building &amp; Campus</th>
                          <th className="px-3 py-2.5">Floor</th>
                          <th className="px-3 py-2.5">Type</th>
                          <th className="px-3 py-2.5 text-center">Slots</th>
                          <th className="px-3 py-2.5 text-center">Status</th>
                          <th className="px-3 py-2.5 text-right">Actions</th>
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-[#CCD3D9]/60">
                        {filteredRooms.map((r) => {
                          const isActive = r.is_active !== false;
                          return (
                            <tr
                              key={r.id}
                              className={isActive ? "hover:bg-[#F6F8FA]" : "bg-[#F6F8FA] opacity-75"}
                            >
                              <td className="px-3 py-2.5">
                                <div className="font-bold text-[#010440]">{r.room_no}</div>
                                <div className="text-[11px] text-slate-500">
                                  {r.capacity ? `Cap ${r.capacity}` : "Cap N/A"}
                                </div>
                              </td>
                              <td className="px-3 py-2.5">
                                <div className="font-semibold text-[#010440]">
                                  {r.building_code || r.building_id}
                                </div>
                                <div className="text-[11px] text-slate-500">
                                  {r.campus_code || r.campus_id}
                                </div>
                              </td>
                              <td className="px-3 py-2.5">
                                <span className="inline-flex px-2 py-0.5 rounded-[4px] bg-[#99A637]/20 text-[#495113] text-[10px] font-bold">
                                  {r.floor_label}
                                </span>
                              </td>
                              <td className="px-3 py-2.5 font-semibold text-slate-700">
                                {r.room_type}
                              </td>
                              <td className="px-3 py-2.5 text-center font-semibold text-[#010440]">
                                {r.slots_count ?? 0}
                              </td>
                              <td className="px-3 py-2.5 text-center">
                                <span
                                  className={`inline-flex px-2 py-0.5 rounded-[4px] border text-[10px] font-bold ${
                                    isActive
                                      ? "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                                      : "bg-rose-50 border-rose-300 text-rose-800"
                                  }`}
                                >
                                  {isActive ? "ACTIVE" : "ARCHIVED"}
                                </span>
                              </td>
                              <td className="px-3 py-2.5 text-right whitespace-nowrap">
                                <div className="inline-flex items-center gap-1.5">
                                  <button
                                    type="button"
                                    onClick={() => startEditRoom(r)}
                                    className="inline-flex items-center gap-1 px-2.5 py-1 rounded-[4px] border border-slate-200 hover:border-[#3B4FBF] bg-white text-[#010440] text-[11px] font-semibold btn-tactile"
                                  >
                                    <Pencil className="w-3 h-3" />
                                    Edit
                                  </button>
                                  <button
                                    type="button"
                                    onClick={() => void handleToggleRoom(r)}
                                    className={`inline-flex items-center gap-1 px-2 py-1 rounded-[4px] border text-[11px] font-semibold btn-tactile ${
                                      isActive
                                        ? "bg-rose-50 hover:bg-rose-100 border-rose-200 text-rose-800"
                                        : "bg-[#99A637]/20 hover:bg-[#99A637]/35 border-[#99A637] text-[#010440]"
                                    }`}
                                  >
                                    {isActive ? <Ban className="w-3 h-3" /> : <Check className="w-3 h-3" />}
                                    {isActive ? "Deactivate" : "Activate"}
                                  </button>
                                  <button
                                    type="button"
                                    onClick={() => void handleDeleteRoom(r)}
                                    className="p-1.5 rounded-[4px] border border-rose-200 hover:border-rose-400 bg-white text-rose-700 btn-tactile"
                                    title="Archive (if linked) or remove empty room"
                                  >
                                    <Trash2 className="w-3.5 h-3.5" />
                                  </button>
                                </div>
                              </td>
                            </tr>
                          );
                        })}
                      </tbody>
                    </table>
                  </div>
                )}
              </div>
            )}

            {/* TAB 5: BATCHES */}
            {activeTab === "batches" && (
              <div className="card-clean rounded-md overflow-hidden bg-white">
                <div className="px-4 py-3 border-b border-slate-200 bg-[#F6F8FA] grid grid-cols-1 sm:grid-cols-3 gap-2">
                  <div className="relative">
                    <Search className="w-3.5 h-3.5 text-[#4B71BF] absolute left-2.5 top-2.5" />
                    <input
                      type="text"
                      value={batchSearch}
                      onChange={(e) => setBatchSearch(e.target.value)}
                      placeholder="Search batch, code or label..."
                      className="w-full pl-8 pr-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white focus:outline-none"
                    />
                  </div>
                  <select
                    value={batchCampusFilter}
                    onChange={(e) => {
                      setBatchCampusFilter(e.target.value);
                      setBatchDivisionFilter("ALL");
                    }}
                    className="px-2.5 py-1.5 rounded-[4px] border border-slate-200 text-xs font-semibold bg-white text-[#010440]"
                  >
                    <option value="ALL">All Campuses</option>
                    {campuses.map((c) => (
                      <option key={c.id} value={c.id}>
                        {c.code} — {c.name}
                      </option>
                    ))}
                  </select>
                  <select
                    value={batchDivisionFilter}
                    onChange={(e) => setBatchDivisionFilter(e.target.value)}
                    className="px-2.5 py-1.5 rounded-[4px] border border-slate-200 text-xs font-semibold bg-white text-[#010440]"
                  >
                    <option value="ALL">All OCS Divisions</option>
                    {(batchCampusFilter === "ALL"
                      ? divisions
                      : divisions.filter(
                          (d) => String(d.campus_id) === batchCampusFilter
                        )
                    ).map((d) => (
                      <option key={d.id} value={d.id}>
                        {d.name}
                      </option>
                    ))}
                  </select>
                </div>

                {filteredBatches.length === 0 ? (
                  <div className="p-8 text-center text-xs text-slate-500">
                    No batches match filter. Click &ldquo;Add Batch&rdquo; to create one.
                  </div>
                ) : (
                  <div className="overflow-x-auto ocs-scroll">
                    <table className="w-full text-left text-xs tabular-nums">
                      <thead className="bg-[#010440] text-white text-[10px] uppercase tracking-wider">
                        <tr>
                          <th className="px-3 py-2.5">Batch &amp; Code</th>
                          <th className="px-3 py-2.5">Campus / OCS Division</th>
                          <th className="px-3 py-2.5">Class Label</th>
                          <th className="px-3 py-2.5 text-center">Slots</th>
                          <th className="px-3 py-2.5 text-center">Status</th>
                          <th className="px-3 py-2.5 text-right">Actions</th>
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-[#CCD3D9]/60">
                        {filteredBatches.map((b) => {
                          const isActive = b.is_active !== false;
                          return (
                            <tr
                              key={b.id}
                              className={isActive ? "hover:bg-[#F6F8FA]" : "bg-[#F6F8FA] opacity-75"}
                            >
                              <td className="px-3 py-2.5">
                                <div className="font-bold text-[#010440]">{b.name}</div>
                                <div className="text-[11px] font-mono text-slate-500">{b.code}</div>
                              </td>
                              <td className="px-3 py-2.5">
                                <div className="font-semibold text-[#010440]">
                                  {b.ocs_division_name || "Unassigned Division"}
                                </div>
                                <div className="text-[11px] text-slate-500">
                                  Campus: {b.campus_code || b.campus_id}
                                </div>
                              </td>
                              <td className="px-3 py-2.5">
                                <span className="inline-flex px-2 py-0.5 rounded-[4px] bg-[#99A637]/20 text-[#495113] text-[10px] font-bold">
                                  {b.short_class_label}
                                </span>
                              </td>
                              <td className="px-3 py-2.5 text-center font-semibold text-[#010440]">
                                {b.slots_count ?? 0}
                              </td>
                              <td className="px-3 py-2.5 text-center">
                                <span
                                  className={`inline-flex px-2 py-0.5 rounded-[4px] border text-[10px] font-bold ${
                                    isActive
                                      ? "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                                      : "bg-rose-50 border-rose-300 text-rose-800"
                                  }`}
                                >
                                  {isActive ? "ACTIVE" : "ARCHIVED"}
                                </span>
                              </td>
                              <td className="px-3 py-2.5 text-right whitespace-nowrap">
                                <div className="inline-flex items-center gap-1.5">
                                  <button
                                    type="button"
                                    onClick={() => startEditBatch(b)}
                                    className="inline-flex items-center gap-1 px-2.5 py-1 rounded-[4px] border border-slate-200 hover:border-[#3B4FBF] bg-white text-[#010440] text-[11px] font-semibold btn-tactile"
                                  >
                                    <Pencil className="w-3 h-3" />
                                    Edit
                                  </button>
                                  <button
                                    type="button"
                                    onClick={() => void handleToggleBatch(b)}
                                    className={`inline-flex items-center gap-1 px-2 py-1 rounded-[4px] border text-[11px] font-semibold btn-tactile ${
                                      isActive
                                        ? "bg-rose-50 hover:bg-rose-100 border-rose-200 text-rose-800"
                                        : "bg-[#99A637]/20 hover:bg-[#99A637]/35 border-[#99A637] text-[#010440]"
                                    }`}
                                  >
                                    {isActive ? <Ban className="w-3 h-3" /> : <Check className="w-3 h-3" />}
                                    {isActive ? "Deactivate" : "Activate"}
                                  </button>
                                  <button
                                    type="button"
                                    onClick={() => void handleDeleteBatch(b)}
                                    className="p-1.5 rounded-[4px] border border-rose-200 hover:border-rose-400 bg-white text-rose-700 btn-tactile"
                                    title="Archive (if linked) or remove empty batch"
                                  >
                                    <Trash2 className="w-3.5 h-3.5" />
                                  </button>
                                </div>
                              </td>
                            </tr>
                          );
                        })}
                      </tbody>
                    </table>
                  </div>
                )}
              </div>
            )}
          </>
        )}
      </div>

      {/* Right Slide-Over Drawer for Creating / Editing Master Setup Entities */}
      <SideDrawer
        open={drawerOpen}
        onClose={() => setDrawerOpen(false)}
        title={drawerMeta.title}
        subtitle={drawerMeta.subtitle}
        widthClass="max-w-lg"
      >
        <div className="space-y-4">
          {drawerErr && (
            <div className="p-3 rounded-[4px] bg-rose-50 border border-rose-200 text-xs font-semibold text-rose-800">
              {drawerErr}
            </div>
          )}

          {activeTab === "campuses" && (
            <form onSubmit={handleSaveCampus} className="card-clean rounded-md p-4 bg-white space-y-3">
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>Campus Code *</label>
                  <input
                    type="text"
                    value={campusCode}
                    onChange={(e) => setCampusCode(e.target.value.toUpperCase())}
                    placeholder="e.g. PARC or KOTA"
                    className={`${inputCls} font-mono uppercase`}
                    required
                  />
                </div>
                <div>
                  <label className={labelCls}>Short Label</label>
                  <input
                    type="text"
                    value={campusShortName}
                    onChange={(e) => setCampusShortName(e.target.value)}
                    placeholder="e.g. PaRC"
                    className={inputCls}
                  />
                </div>
              </div>

              <div>
                <label className={labelCls}>Campus / Wing Full Name *</label>
                <input
                  type="text"
                  value={campusName}
                  onChange={(e) => setCampusName(e.target.value)}
                  placeholder="e.g. Palwas Road Campus"
                  className={inputCls}
                  required
                />
              </div>

              <div className="grid grid-cols-2 gap-3 items-end">
                <div>
                  <label className={labelCls}>Sort Order</label>
                  <input
                    type="number"
                    min={0}
                    max={999}
                    value={campusSortOrder}
                    onChange={(e) => setCampusSortOrder(e.target.value)}
                    className={inputCls}
                  />
                </div>
                <label className="flex items-center gap-2 text-xs font-semibold text-[#010440] pb-2">
                  <input
                    type="checkbox"
                    checked={campusActive}
                    onChange={(e) => setCampusActive(e.target.checked)}
                    className="rounded border-slate-300 text-[#3B4FBF]"
                  />
                  Active Wing
                </label>
              </div>

              <button
                type="submit"
                disabled={campusSaving}
                className="w-full py-2.5 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] !text-white text-xs font-semibold inline-flex items-center justify-center gap-1.5 btn-tactile disabled:opacity-60"
              >
                <Plus className="w-3.5 h-3.5" />
                {campusSaving
                  ? "Saving..."
                  : campusEditingId
                    ? "Save Campus Changes"
                    : "Create Campus / Wing"}
              </button>
            </form>
          )}

          {activeTab === "divisions" && (
            <form onSubmit={handleSaveDivision} className="card-clean rounded-md p-4 bg-white space-y-3">
              <div>
                <label className={labelCls}>Campus / Wing *</label>
                <select
                  value={divCampusId}
                  onChange={(e) => setDivCampusId(e.target.value)}
                  className={selectCls}
                  required
                >
                  {activeCampuses.map((c) => (
                    <option key={c.id} value={c.id}>
                      {c.code} — {c.name}
                    </option>
                  ))}
                </select>
              </div>

              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>Division Code *</label>
                  <input
                    type="text"
                    value={divCode}
                    onChange={(e) => setDivCode(e.target.value.toUpperCase())}
                    placeholder="e.g. PARC_FOUNDATION"
                    className={`${inputCls} font-mono uppercase`}
                    required
                  />
                </div>
                <div>
                  <label className={labelCls}>Stream *</label>
                  <select
                    value={divStream}
                    onChange={(e) => setDivStream(e.target.value)}
                    className={selectCls}
                  >
                    {DIVISION_STREAMS.map((s) => (
                      <option key={s} value={s}>
                        {s}
                      </option>
                    ))}
                  </select>
                </div>
              </div>

              <div className="grid grid-cols-3 gap-3">
                <div className="col-span-2">
                  <label className={labelCls}>OCS Division Name *</label>
                  <input
                    type="text"
                    value={divName}
                    onChange={(e) => setDivName(e.target.value)}
                    placeholder="e.g. PaRC — Foundation Division"
                    className={inputCls}
                    required
                  />
                </div>
                <div>
                  <label className={labelCls}>Sort Order</label>
                  <input
                    type="number"
                    min={0}
                    max={999}
                    value={divSortOrder}
                    onChange={(e) => setDivSortOrder(e.target.value)}
                    className={inputCls}
                  />
                </div>
              </div>

              <label className="flex items-center gap-2 text-xs font-semibold text-[#010440]">
                <input
                  type="checkbox"
                  checked={divActive}
                  onChange={(e) => setDivActive(e.target.checked)}
                  className="rounded border-slate-300 text-[#3B4FBF]"
                />
                Division active in OCS scheduler
              </label>

              <button
                type="submit"
                disabled={divSaving}
                className="w-full py-2.5 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] !text-white text-xs font-semibold inline-flex items-center justify-center gap-1.5 btn-tactile disabled:opacity-60"
              >
                <Plus className="w-3.5 h-3.5" />
                {divSaving
                  ? "Saving..."
                  : divEditingId
                    ? "Save OCS Division"
                    : "Create OCS Division Sheet"}
              </button>
            </form>
          )}

          {activeTab === "buildings" && (
            <form onSubmit={handleSaveBuilding} className="card-clean rounded-md p-4 bg-white space-y-3">
              <div>
                <label className={labelCls}>Campus / Wing *</label>
                <select
                  value={bldCampusId}
                  onChange={(e) => setBldCampusId(e.target.value)}
                  className={selectCls}
                  required
                >
                  {activeCampuses.map((c) => (
                    <option key={c.id} value={c.id}>
                      {c.code} — {c.name}
                    </option>
                  ))}
                </select>
              </div>

              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>Building Code *</label>
                  <input
                    type="text"
                    value={bldCode}
                    onChange={(e) => setBldCode(e.target.value.toUpperCase())}
                    placeholder="e.g. B5 or BLOCK-A"
                    className={`${inputCls} font-mono uppercase`}
                    required
                  />
                </div>
                <div>
                  <label className={labelCls}>Primary Stream *</label>
                  <select
                    value={bldStream}
                    onChange={(e) => setBldStream(e.target.value)}
                    className={selectCls}
                  >
                    {BUILDING_STREAMS.map((s) => (
                      <option key={s} value={s}>
                        {s}
                      </option>
                    ))}
                  </select>
                </div>
              </div>

              <div className="grid grid-cols-3 gap-3">
                <div className="col-span-2">
                  <label className={labelCls}>Building Name *</label>
                  <input
                    type="text"
                    value={bldName}
                    onChange={(e) => setBldName(e.target.value)}
                    placeholder="e.g. Academic Block B5"
                    className={inputCls}
                    required
                  />
                </div>
                <div>
                  <label className={labelCls}>Sort Order</label>
                  <input
                    type="number"
                    min={0}
                    max={999}
                    value={bldSortOrder}
                    onChange={(e) => setBldSortOrder(e.target.value)}
                    className={inputCls}
                  />
                </div>
              </div>

              <label className="flex items-center gap-2 text-xs font-semibold text-[#010440]">
                <input
                  type="checkbox"
                  checked={bldActive}
                  onChange={(e) => setBldActive(e.target.checked)}
                  className="rounded border-slate-300 text-[#3B4FBF]"
                />
                Building active for scheduling
              </label>

              <button
                type="submit"
                disabled={bldSaving}
                className="w-full py-2.5 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] !text-white text-xs font-semibold inline-flex items-center justify-center gap-1.5 btn-tactile disabled:opacity-60"
              >
                <Plus className="w-3.5 h-3.5" />
                {bldSaving
                  ? "Saving..."
                  : bldEditingId
                    ? "Save Building"
                    : "Create Building / Block"}
              </button>
            </form>
          )}

          {activeTab === "rooms" && (
            <form onSubmit={handleSaveRoom} className="card-clean rounded-md p-4 bg-white space-y-3">
              <div>
                <label className={labelCls}>Campus / Wing *</label>
                <select
                  value={roomCampusId}
                  onChange={(e) => {
                    const cId = e.target.value;
                    setRoomCampusId(cId);
                    const firstBld = buildings.find((b) => String(b.campus_id) === cId);
                    setRoomBuildingId(firstBld ? String(firstBld.id) : "");
                  }}
                  className={selectCls}
                  required
                >
                  {activeCampuses.map((c) => (
                    <option key={c.id} value={c.id}>
                      {c.code} — {c.name}
                    </option>
                  ))}
                </select>
              </div>

              <div>
                <label className={labelCls}>Building / Block *</label>
                <select
                  value={roomBuildingId}
                  onChange={(e) => setRoomBuildingId(e.target.value)}
                  className={selectCls}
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

              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>Room No. *</label>
                  <input
                    type="text"
                    value={roomNo}
                    onChange={(e) => setRoomNo(e.target.value)}
                    placeholder="e.g. B5-305"
                    className={`${inputCls} font-mono`}
                    required
                  />
                </div>
                <div>
                  <label className={labelCls}>Floor Assignment *</label>
                  <select
                    value={roomFloorLabel}
                    onChange={(e) => setRoomFloorLabel(e.target.value)}
                    className={selectCls}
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

              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>Room Type *</label>
                  <select
                    value={roomType}
                    onChange={(e) => setRoomType(e.target.value)}
                    className={selectCls}
                  >
                    {ROOM_TYPE_OPTIONS.map((rt) => (
                      <option key={rt} value={rt}>
                        {rt}
                      </option>
                    ))}
                  </select>
                </div>
                <div>
                  <label className={labelCls}>Capacity (Optional)</label>
                  <input
                    type="number"
                    min={1}
                    max={2000}
                    value={roomCapacity}
                    onChange={(e) => setRoomCapacity(e.target.value)}
                    placeholder="e.g. 120"
                    className={inputCls}
                  />
                </div>
              </div>

              <label className="flex items-center gap-2 text-xs font-semibold text-[#010440]">
                <input
                  type="checkbox"
                  checked={roomActive}
                  onChange={(e) => setRoomActive(e.target.checked)}
                  className="rounded border-slate-300 text-[#3B4FBF]"
                />
                Room active in schedule matrix
              </label>

              <button
                type="submit"
                disabled={roomSaving}
                className="w-full py-2.5 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] !text-white text-xs font-semibold inline-flex items-center justify-center gap-1.5 btn-tactile disabled:opacity-60"
              >
                <Plus className="w-3.5 h-3.5" />
                {roomSaving
                  ? "Saving..."
                  : roomEditingId
                    ? "Save Room & Floor"
                    : "Create Room & Assign Floor"}
              </button>
            </form>
          )}

          {activeTab === "batches" && (
            <form onSubmit={handleSaveBatch} className="card-clean rounded-md p-4 bg-white space-y-3">
              <div>
                <label className={labelCls}>Campus / Wing *</label>
                <select
                  value={batchCampusId}
                  onChange={(e) => {
                    const cId = e.target.value;
                    setBatchCampusId(cId);
                    const firstDiv = divisions.find((d) => String(d.campus_id) === cId);
                    setBatchDivisionId(firstDiv ? String(firstDiv.id) : "");
                  }}
                  className={selectCls}
                  required
                >
                  {activeCampuses.map((c) => (
                    <option key={c.id} value={c.id}>
                      {c.code} — {c.name}
                    </option>
                  ))}
                </select>
              </div>

              <div>
                <label className={labelCls}>OCS Division Sheet *</label>
                <select
                  value={batchDivisionId}
                  onChange={(e) => setBatchDivisionId(e.target.value)}
                  className={selectCls}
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

              <div>
                <label className={labelCls}>Batch Display Name *</label>
                <input
                  type="text"
                  value={batchName}
                  onChange={(e) => setBatchName(e.target.value)}
                  placeholder="e.g. J-Igniters Phase-Beta (EM)"
                  className={inputCls}
                  required
                />
              </div>

              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>Class Label *</label>
                  <input
                    type="text"
                    list="setup-short-class-list"
                    value={batchShortLabel}
                    onChange={(e) => setBatchShortLabel(e.target.value)}
                    placeholder="e.g. 11th JEE"
                    className={inputCls}
                    required
                  />
                  <datalist id="setup-short-class-list">
                    {SHORT_CLASS_SUGGESTIONS.map((s) => (
                      <option key={s} value={s} />
                    ))}
                  </datalist>
                </div>

                <div>
                  <label className={labelCls}>Batch Code (Optional)</label>
                  <input
                    type="text"
                    value={batchCode}
                    onChange={(e) => setBatchCode(e.target.value)}
                    placeholder="Auto if blank"
                    className={`${inputCls} font-mono`}
                  />
                </div>
              </div>

              <label className="flex items-center gap-2 text-xs font-semibold text-[#010440]">
                <input
                  type="checkbox"
                  checked={batchActive}
                  onChange={(e) => setBatchActive(e.target.checked)}
                  className="rounded border-slate-300 text-[#3B4FBF]"
                />
                Batch active for scheduling
              </label>

              <button
                type="submit"
                disabled={batchSaving}
                className="w-full py-2.5 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] !text-white text-xs font-semibold inline-flex items-center justify-center gap-1.5 btn-tactile disabled:opacity-60"
              >
                <Plus className="w-3.5 h-3.5" />
                {batchSaving
                  ? "Saving..."
                  : batchEditingId
                    ? "Save Batch Placement"
                    : "Create Batch"}
              </button>
            </form>
          )}

          <div className="p-3 rounded-[4px] bg-white border border-slate-200 text-[11px] text-slate-600">
            <strong className="text-[#010440]">Historical Data Protection:</strong>{" "}
            Deactivating or archiving any Campus, Division, Building, Room, or Batch stops new assignments while preserving 100% of past timetables, DPRs, floor logs, and reports.
          </div>
        </div>
      </SideDrawer>
    </AppShell>
  );
}
