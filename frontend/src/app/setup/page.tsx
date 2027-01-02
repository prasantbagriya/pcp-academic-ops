"use client";

import React, { useCallback, useEffect, useMemo, useState } from "react";
import { AppShell } from "@/components/AppShell";
import {
  type ActionOtpProof,
  type ActionOtpSpec,
  ConfirmActionModal,
} from "@/components/ConfirmActionModal";
import { buildOtpHeaders, withOtpBody } from "@/lib/actionOtp";
import { LoadingState } from "@/components/LoadingState";
import { PaginationFooter } from "@/components/PaginationFooter";
import { SideDrawer } from "@/components/SideDrawer";
import { ApiError, apiRequest } from "@/lib/api";
import { TASK_COLOR_PRESETS, resolveTaskColorTokens } from "@/lib/taskColors";
import { useAuthGuard } from "@/lib/useAuthGuard";
import type {
  Batch,
  BuildingManagedItem,
  CampusManagedItem,
  OcsDivisionManagedItem,
  RoomManagedItem,
  RoomTypeItem,
  TaskTypeItem,
} from "@/lib/types";
import {
  Ban,
  Building2,
  Check,
  CheckCircle2,
  ClipboardList,
  DoorOpen,
  Grid3X3,
  MapPin,
  Pencil,
  Plus,
  Search,
  Tags,
  Trash2,
  Users,
} from "lucide-react";

type SetupTab =
  | "campuses"
  | "divisions"
  | "buildings"
  | "rooms"
  | "room_types"
  | "task_types"
  | "batches";

interface PageMeta {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

interface PendingConfirmState {
  open: boolean;
  title: string;
  description: string;
  details?: string;
  safetyNote?: string;
  confirmLabel: string;
  tone: "danger" | "warning" | "primary";
  busy: boolean;
  otpVerification?: ActionOtpSpec | null;
  action: ((otpProof?: ActionOtpProof) => Promise<void>) | null;
}

const EMPTY_CONFIRM: PendingConfirmState = {
  open: false,
  title: "",
  description: "",
  confirmLabel: "Confirm",
  tone: "danger",
  busy: false,
  otpVerification: null,
  action: null,
};

const BUILDING_STREAMS = ["NEET", "JEE", "MIXED", "ALL"] as const;
const DIVISION_STREAMS = ["NEET", "JEE", "PRE_FDN", "MIXED", "ALL"] as const;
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

function previewBuildingFloorLabels(
  totalFloorsRaw: string,
  includeGround: boolean,
  includeBasement: boolean
): string[] {
  const n = Math.max(0, Math.min(30, Number(totalFloorsRaw || "0") || 0));
  const out: string[] = [];
  if (includeBasement) out.push("Basement");
  if (includeGround) out.push("Ground Floor");
  for (let i = 1; i <= n; i += 1) {
    const mod100 = i % 100;
    const suffix =
      mod100 >= 11 && mod100 <= 13
        ? "th"
        : i % 10 === 1
          ? "st"
          : i % 10 === 2
            ? "nd"
            : i % 10 === 3
              ? "rd"
              : "th";
    out.push(`${i}${suffix} Floor`);
  }
  return out;
}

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
    permissions: ["user_access_management"],
  });

  const [activeTab, setActiveTab] = useState<SetupTab>("campuses");
  const [loading, setLoading] = useState(true);
  const [lookupsReady, setLookupsReady] = useState(false);
  const [drawerOpen, setDrawerOpen] = useState(false);
  const [drawerErr, setDrawerErr] = useState<string | null>(null);
  const [feedback, setFeedback] = useState<{
    type: "ok" | "err";
    text: string;
  } | null>(null);
  const [confirmState, setConfirmState] = useState<PendingConfirmState>(EMPTY_CONFIRM);

  const [lookupCampuses, setLookupCampuses] = useState<CampusManagedItem[]>([]);
  const [lookupDivisions, setLookupDivisions] = useState<OcsDivisionManagedItem[]>([]);
  const [lookupBuildings, setLookupBuildings] = useState<BuildingManagedItem[]>([]);
  const [lookupRoomTypes, setLookupRoomTypes] = useState<RoomTypeItem[]>([]);
  const [lookupTaskTypes, setLookupTaskTypes] = useState<TaskTypeItem[]>([]);
  const [lookupCounts, setLookupCounts] = useState<Record<SetupTab, number>>({
    campuses: 0,
    divisions: 0,
    buildings: 0,
    rooms: 0,
    room_types: 0,
    task_types: 0,
    batches: 0,
  });

  const [tabPage, setTabPage] = useState<Record<SetupTab, number>>({
    campuses: 1,
    divisions: 1,
    buildings: 1,
    rooms: 1,
    room_types: 1,
    task_types: 1,
    batches: 1,
  });
  const [tabMeta, setTabMeta] = useState<Partial<Record<SetupTab, PageMeta>>>({});

  // Campuses / Wings state
  const [campuses, setCampuses] = useState<CampusManagedItem[]>([]);
  const [campusSearch, setCampusSearch] = useState("");
  const [campusEditingId, setCampusEditingId] = useState<number | null>(null);
  const [campusCode, setCampusCode] = useState("");
  const [campusName, setCampusName] = useState("");
  const [campusShortName, setCampusShortName] = useState("");
  const [campusSortOrder, setCampusSortOrder] = useState("10");
  const [campusActive, setCampusActive] = useState(true);
  const [campusAhName, setCampusAhName] = useState("");
  const [campusAhPhone, setCampusAhPhone] = useState("");
  const [campusWingAddress, setCampusWingAddress] = useState("");
  const [campusWingEmail, setCampusWingEmail] = useState("");
  const [campusWingWebsite, setCampusWingWebsite] = useState("");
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
  const [bldTotalFloors, setBldTotalFloors] = useState<string>("4");
  const [bldIncludeGround, setBldIncludeGround] = useState(true);
  const [bldIncludeBasement, setBldIncludeBasement] = useState(false);
  const [bldSortOrder, setBldSortOrder] = useState<string>("10");
  const [bldActive, setBldActive] = useState(true);
  const [bldSaving, setBldSaving] = useState(false);

  // Room Types state
  const [roomTypesList, setRoomTypesList] = useState<RoomTypeItem[]>([]);
  const [rtSearch, setRtSearch] = useState("");
  const [rtEditingId, setRtEditingId] = useState<number | null>(null);
  const [rtCode, setRtCode] = useState("");
  const [rtName, setRtName] = useState("");
  const [rtDescription, setRtDescription] = useState("");
  const [rtIsExclusive, setRtIsExclusive] = useState(false);
  const [rtSortOrder, setRtSortOrder] = useState("50");
  const [rtActive, setRtActive] = useState(true);
  const [rtSaving, setRtSaving] = useState(false);

  // Task Types state (Super Admin controlled)
  const [taskTypesList, setTaskTypesList] = useState<TaskTypeItem[]>([]);
  const [ttSearch, setTtSearch] = useState("");
  const [ttEditingId, setTtEditingId] = useState<number | null>(null);
  const [ttCode, setTtCode] = useState("");
  const [ttName, setTtName] = useState("");
  const [ttDescription, setTtDescription] = useState("");
  const [ttScope, setTtScope] = useState<string>("ALL");
  const [ttColor, setTtColor] = useState<string>("#DDF4FF");
  const [ttCountsDuty, setTtCountsDuty] = useState(true);
  const [ttOccupiesRoom, setTtOccupiesRoom] = useState(true);
  const [ttBatchClash, setTtBatchClash] = useState(false);
  const [ttPriorityRank, setTtPriorityRank] = useState("70");
  const [ttSortOrder, setTtSortOrder] = useState("50");
  const [ttActive, setTtActive] = useState(true);
  const [ttSaving, setTtSaving] = useState(false);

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
  const [batchCoordinatorName, setBatchCoordinatorName] = useState("");
  const [batchCoordinatorPhone, setBatchCoordinatorPhone] = useState("");
  const [batchActive, setBatchActive] = useState(true);
  const [batchSaving, setBatchSaving] = useState(false);

  const loadLookups = useCallback(async () => {
    try {
      const res = await apiRequest<{
        success: boolean;
        data: {
          campuses: CampusManagedItem[];
          divisions: OcsDivisionManagedItem[];
          buildings: BuildingManagedItem[];
          room_types?: RoomTypeItem[];
          task_types?: TaskTypeItem[];
          floor_options?: string[];
          counts?: Record<SetupTab, number>;
        };
      }>("/ocs/setup-lookups");

      const loadedCampuses = res.data?.campuses || [];
      const loadedDivisions = res.data?.divisions || [];
      const loadedBuildings = res.data?.buildings || [];
      const loadedRoomTypes = res.data?.room_types || [];
      const loadedTaskTypes = res.data?.task_types || [];
      const loadedFloors = res.data?.floor_options || [];

      setLookupCampuses(loadedCampuses);
      setLookupDivisions(loadedDivisions);
      setLookupBuildings(loadedBuildings);
      setLookupRoomTypes(loadedRoomTypes);
      setLookupTaskTypes(loadedTaskTypes);
      if (loadedFloors.length > 0) {
        setFloorOptions(loadedFloors);
      }
      if (res.data?.counts) {
        setLookupCounts(res.data.counts);
      }
      setLookupsReady(true);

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
        text: err instanceof Error ? err.message : "Failed to load setup options.",
      });
    }
  }, []);

  const loadActiveTab = useCallback(async () => {
    setLoading(true);
    try {
      const pageNum = tabPage[activeTab] || 1;
      const qs = new URLSearchParams({
        page: String(pageNum),
        per_page: "20",
      });

      if (activeTab === "campuses") {
        if (campusSearch.trim()) qs.set("search", campusSearch.trim());
        const res = await apiRequest<{
          success: boolean;
          data: { campuses: CampusManagedItem[]; meta?: PageMeta };
        }>(`/ocs/campuses?${qs.toString()}`);
        setCampuses(res.data?.campuses || []);
        if (res.data?.meta) {
          setTabMeta((prev) => ({ ...prev, campuses: res.data.meta }));
        }
      } else if (activeTab === "divisions") {
        if (divSearch.trim()) qs.set("search", divSearch.trim());
        if (divCampusFilter !== "ALL") qs.set("campus_id", divCampusFilter);
        const res = await apiRequest<{
          success: boolean;
          data: { divisions: OcsDivisionManagedItem[]; meta?: PageMeta };
        }>(`/ocs/divisions?${qs.toString()}`);
        setDivisions(res.data?.divisions || []);
        if (res.data?.meta) {
          setTabMeta((prev) => ({ ...prev, divisions: res.data.meta }));
        }
      } else if (activeTab === "buildings") {
        if (bldSearch.trim()) qs.set("search", bldSearch.trim());
        if (bldCampusFilter !== "ALL") qs.set("campus_id", bldCampusFilter);
        const res = await apiRequest<{
          success: boolean;
          data: { buildings: BuildingManagedItem[]; meta?: PageMeta };
        }>(`/ocs/buildings?${qs.toString()}`);
        setBuildings(res.data?.buildings || []);
        if (res.data?.meta) {
          setTabMeta((prev) => ({ ...prev, buildings: res.data.meta }));
        }
      } else if (activeTab === "rooms") {
        if (roomSearch.trim()) qs.set("search", roomSearch.trim());
        if (roomCampusFilter !== "ALL") qs.set("campus_id", roomCampusFilter);
        if (roomBuildingFilter !== "ALL") qs.set("building_id", roomBuildingFilter);
        if (roomFloorFilter !== "ALL") qs.set("floor_label", roomFloorFilter);
        const res = await apiRequest<{
          success: boolean;
          data: { rooms: RoomManagedItem[]; floor_options?: string[]; meta?: PageMeta };
        }>(`/ocs/rooms?${qs.toString()}`);
        setRooms(res.data?.rooms || []);
        if (res.data?.floor_options?.length) {
          setFloorOptions(res.data.floor_options);
        }
        if (res.data?.meta) {
          setTabMeta((prev) => ({ ...prev, rooms: res.data.meta }));
        }
      } else if (activeTab === "room_types") {
        const rtQs = new URLSearchParams();
        if (rtSearch.trim()) rtQs.set("search", rtSearch.trim());
        const res = await apiRequest<{
          success: boolean;
          data: { room_types: RoomTypeItem[] };
        }>(`/ocs/room-types?${rtQs.toString()}`);
        setRoomTypesList(res.data?.room_types || []);
      } else if (activeTab === "task_types") {
        const ttQs = new URLSearchParams();
        if (ttSearch.trim()) ttQs.set("search", ttSearch.trim());
        const res = await apiRequest<{
          success: boolean;
          data: { task_types: TaskTypeItem[] };
        }>(`/ocs/task-types?${ttQs.toString()}`);
        setTaskTypesList(res.data?.task_types || []);
      } else if (activeTab === "batches") {
        if (batchSearch.trim()) qs.set("search", batchSearch.trim());
        if (batchCampusFilter !== "ALL") qs.set("campus_id", batchCampusFilter);
        if (batchDivisionFilter !== "ALL") qs.set("ocs_division_id", batchDivisionFilter);
        const res = await apiRequest<{
          success: boolean;
          data: { batches: Batch[]; meta?: PageMeta };
        }>(`/ocs/batches?${qs.toString()}`);
        setBatches(res.data?.batches || []);
        if (res.data?.meta) {
          setTabMeta((prev) => ({ ...prev, batches: res.data.meta }));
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
  }, [
    activeTab,
    tabPage,
    campusSearch,
    divSearch,
    divCampusFilter,
    bldSearch,
    bldCampusFilter,
    roomSearch,
    roomCampusFilter,
    roomBuildingFilter,
    roomFloorFilter,
    rtSearch,
    ttSearch,
    batchSearch,
    batchCampusFilter,
    batchDivisionFilter,
  ]);

  const loadAll = useCallback(async () => {
    await Promise.all([loadLookups(), loadActiveTab()]);
  }, [loadLookups, loadActiveTab]);

  useEffect(() => {
    if (authLoading || !user) return;
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) void loadLookups();
    });
    return () => {
      cancelled = true;
    };
  }, [authLoading, user, loadLookups]);

  useEffect(() => {
    if (authLoading || !user) return;
    const t = setTimeout(() => {
      void loadActiveTab();
    }, 150);
    return () => clearTimeout(t);
  }, [authLoading, user, loadActiveTab]);

  const resetTabPage = useCallback((tab: SetupTab) => {
    setTabPage((prev) => (prev[tab] === 1 ? prev : { ...prev, [tab]: 1 }));
  }, []);

  const activeCampuses = useMemo(
    () => lookupCampuses.filter((c) => c.is_active),
    [lookupCampuses]
  );

  // Backend handles filtering + pagination for the active tab
  const filteredCampuses = campuses;
  const filteredDivisions = divisions;
  const filteredBuildings = buildings;

  const buildingsForRoomForm = useMemo(() => {
    if (!roomCampusId) return lookupBuildings;
    return lookupBuildings.filter((b) => String(b.campus_id) === roomCampusId);
  }, [lookupBuildings, roomCampusId]);

  const buildingsForRoomFilter = useMemo(() => {
    if (roomCampusFilter === "ALL") return lookupBuildings;
    return lookupBuildings.filter((b) => String(b.campus_id) === roomCampusFilter);
  }, [lookupBuildings, roomCampusFilter]);

  const selectedRoomFilterBuilding = useMemo(
    () =>
      roomBuildingFilter === "ALL"
        ? null
        : lookupBuildings.find((b) => String(b.id) === roomBuildingFilter) || null,
    [lookupBuildings, roomBuildingFilter]
  );

  const floorOptionsForRoomFilter = useMemo(() => {
    if (selectedRoomFilterBuilding?.floor_options?.length) {
      return selectedRoomFilterBuilding.floor_options.map((label) => ({
        label,
        count: selectedRoomFilterBuilding.floor_room_counts?.[label],
      }));
    }
    const merged = new Set<string>();
    const sourceBuildings =
      roomCampusFilter === "ALL" ? lookupBuildings : buildingsForRoomFilter;
    for (const b of sourceBuildings) {
      for (const fl of b.floor_options || []) {
        merged.add(fl);
      }
    }
    const base = merged.size > 0 ? Array.from(merged) : floorOptions;
    return base.map((label) => ({ label, count: undefined as number | undefined }));
  }, [selectedRoomFilterBuilding, roomCampusFilter, lookupBuildings, buildingsForRoomFilter, floorOptions]);

  const floorOptionsForRoomForm = useMemo(() => {
    const bld = lookupBuildings.find((b) => String(b.id) === roomBuildingId);
    if (bld?.floor_options?.length) {
      return bld.floor_options;
    }
    return floorOptions;
  }, [lookupBuildings, roomBuildingId, floorOptions]);

  const roomTypeMetaByCode = useMemo(() => {
    const m = new Map<string, RoomTypeItem>();
    for (const rt of lookupRoomTypes) {
      m.set(rt.code, rt);
    }
    for (const rt of roomTypesList) {
      m.set(rt.code, rt);
    }
    return m;
  }, [lookupRoomTypes, roomTypesList]);

  const filteredRooms = rooms;

  const filteredDivisionsForBatchForm = useMemo(() => {
    if (!batchCampusId) return lookupDivisions;
    return lookupDivisions.filter((d) => String(d.campus_id) === batchCampusId);
  }, [lookupDivisions, batchCampusId]);

  const filteredBatches = batches;

  function openCreateDrawer() {
    setDrawerErr(null);
    setFeedback(null);
    const defaultCampus = activeCampuses[0] || lookupCampuses[0];
    const defaultCampusStr = defaultCampus ? String(defaultCampus.id) : "";

    if (activeTab === "campuses") {
      setCampusEditingId(null);
      setCampusCode("");
      setCampusName("");
      setCampusShortName("");
      setCampusSortOrder("10");
      setCampusActive(true);
      setCampusAhName("");
      setCampusAhPhone("");
      setCampusWingAddress("");
      setCampusWingEmail("");
      setCampusWingWebsite("");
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
      setBldTotalFloors("4");
      setBldIncludeGround(true);
      setBldIncludeBasement(false);
      setBldSortOrder("10");
      setBldActive(true);
    } else if (activeTab === "rooms") {
      setRoomEditingId(null);
      setRoomCampusId(defaultCampusStr);
      const firstBld = lookupBuildings.find((b) => String(b.campus_id) === defaultCampusStr);
      setRoomBuildingId(firstBld ? String(firstBld.id) : "");
      setRoomNo("");
      setRoomType(lookupRoomTypes[0]?.code || "CLASSROOM");
      setRoomFloorLabel(firstBld?.floor_options?.[0] || "Ground Floor");
      setRoomCapacity("");
      setRoomActive(true);
    } else if (activeTab === "room_types") {
      setRtEditingId(null);
      setRtCode("");
      setRtName("");
      setRtDescription("");
      setRtIsExclusive(false);
      setRtSortOrder("50");
      setRtActive(true);
    } else if (activeTab === "task_types") {
      setTtEditingId(null);
      setTtCode("");
      setTtName("");
      setTtDescription("");
      setTtScope("ALL");
      setTtColor("#DDF4FF");
      setTtCountsDuty(true);
      setTtOccupiesRoom(true);
      setTtBatchClash(false);
      setTtPriorityRank("75");
      setTtSortOrder("50");
      setTtActive(true);
    } else if (activeTab === "batches") {
      setBatchEditingId(null);
      setBatchCampusId(defaultCampusStr);
      const firstDiv = lookupDivisions.find((d) => String(d.campus_id) === defaultCampusStr);
      setBatchDivisionId(firstDiv ? String(firstDiv.id) : "");
      setBatchName("");
      setBatchCode("");
      setBatchShortLabel("11th NEET");
      setBatchCoordinatorName("");
      setBatchCoordinatorPhone("");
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
    setCampusAhName(c.academic_head_name || "");
    setCampusAhPhone(c.academic_head_phone || "");
    setCampusWingAddress(c.wing_address || "");
    setCampusWingEmail(c.wing_contact_email || "");
    setCampusWingWebsite(c.wing_website || "");
    setDrawerOpen(true);
  }

  function isOtpRejection(err: unknown): boolean {
    return (
      err instanceof ApiError &&
      Boolean((err.data as { requires_otp?: boolean } | undefined)?.requires_otp)
    );
  }

  async function handleSaveCampus(e: React.FormEvent) {
    e.preventDefault();
    if (!campusCode.trim() || !campusName.trim()) {
      setDrawerErr("Provide Campus Code and Campus Full Name.");
      return;
    }
    const payload = {
      code: campusCode.trim().toUpperCase(),
      name: campusName.trim(),
      short_name: campusShortName.trim() || campusCode.trim().toUpperCase(),
      sort_order: Number(campusSortOrder || "10"),
      is_active: campusActive,
      academic_head_name: campusAhName.trim() || null,
      academic_head_phone: campusAhPhone.trim() || null,
      wing_address: campusWingAddress.trim() || null,
      wing_contact_email: campusWingEmail.trim() || null,
      wing_website: campusWingWebsite.trim() || null,
    };

    const submitCampus = async (otpProof?: ActionOtpProof) => {
      if (campusEditingId) {
        await apiRequest(`/ocs/campuses/${campusEditingId}`, {
          method: "PUT",
          headers: buildOtpHeaders(otpProof),
          body: JSON.stringify(withOtpBody(payload, otpProof)),
        });
        setFeedback({ type: "ok", text: "Campus / Wing updated." });
      } else {
        await apiRequest("/ocs/campuses", {
          method: "POST",
          body: JSON.stringify(payload),
        });
        setFeedback({ type: "ok", text: "New Campus / Wing created." });
      }
      setDrawerOpen(false);
      await loadAll();
    };

    const existingCampus = campusEditingId ? campuses.find((c) => c.id === campusEditingId) : null;
    if (existingCampus && existingCampus.is_active && !campusActive) {
      openEntityConfirm({
        title: `Deactivate Campus ${existingCampus.code}?`,
        description: `Deactivate Campus "${existingCampus.name}" (${existingCampus.code})?`,
        details: `${existingCampus.code} — ${existingCampus.name}`,
        safetyNote: "Mobile SMS OTP verification is required before deactivating a campus.",
        confirmLabel: "Deactivate Campus",
        tone: "warning",
        otpVerification: { actionType: "DEACTIVATE", entityType: "CAMPUS", entityId: existingCampus.id },
        action: async (otpProof) => {
          try {
            await submitCampus(otpProof);
          } catch (err) {
            if (isOtpRejection(err)) throw err;
            setDrawerErr(err instanceof ApiError ? err.message : "Failed to save campus.");
          }
        },
      });
      return;
    }

    setCampusSaving(true);
    setDrawerErr(null);
    try {
      await submitCampus();
    } catch (err) {
      setDrawerErr(err instanceof ApiError ? err.message : "Failed to save campus.");
    } finally {
      setCampusSaving(false);
    }
  }

  function openEntityConfirm(config: Omit<PendingConfirmState, "open" | "busy">) {
    setConfirmState({
      ...config,
      open: true,
      busy: false,
    });
  }

  function handleToggleCampus(c: CampusManagedItem) {
    const nextActive = !c.is_active;
    openEntityConfirm({
      title: nextActive ? `Activate Campus ${c.code}?` : `Deactivate Campus ${c.code}?`,
      description: nextActive
        ? `Activate Campus "${c.name}" (${c.code}) for new divisions and schedules?`
        : `Are you sure you want to deactivate Campus "${c.name}" (${c.code})?`,
      details: `${c.code} — ${c.name}`,
      safetyNote:
        "All past timetables, DPR entries, rooms, and batches under this campus stay 100% preserved.",
      confirmLabel: nextActive ? "Activate Campus" : "Deactivate Campus",
      tone: nextActive ? "primary" : "warning",
      otpVerification: nextActive
        ? null
        : { actionType: "DEACTIVATE", entityType: "CAMPUS", entityId: c.id },
      action: async (otpProof) => {
        setFeedback(null);
        try {
          await apiRequest(`/ocs/campuses/${c.id}`, {
            method: "PUT",
            headers: buildOtpHeaders(otpProof),
            body: JSON.stringify(withOtpBody({ is_active: nextActive }, otpProof)),
          });
          setFeedback({
            type: "ok",
            text: nextActive
              ? `Campus '${c.code}' activated.`
              : `Campus '${c.code}' deactivated — all past schedules, DPRs, and reports remain saved.`,
          });
          await loadAll();
        } catch (err) {
          if (isOtpRejection(err)) throw err;
          setFeedback({
            type: "err",
            text: err instanceof ApiError ? err.message : "Failed to update campus status.",
          });
        }
      },
    });
  }

  function handleDeleteCampus(c: CampusManagedItem) {
    openEntityConfirm({
      title: `Remove / Archive Campus ${c.code}?`,
      description: `Confirm removal for Campus "${c.name}" (${c.code}). If linked divisions, rooms, or batches exist, it will be archived safely.`,
      details: `${c.code} — ${c.name}`,
      safetyNote:
        "Historical schedules and records are never erased when a campus is archived.",
      confirmLabel: "Confirm Remove / Archive",
      tone: "danger",
      otpVerification: { actionType: "DELETE", entityType: "CAMPUS", entityId: c.id },
      action: async (otpProof) => {
        setFeedback(null);
        try {
          const res = await apiRequest<{ message: string }>(`/ocs/campuses/${c.id}`, {
            method: "DELETE",
            headers: buildOtpHeaders(otpProof),
            body: JSON.stringify(withOtpBody({}, otpProof)),
          });
          setFeedback({ type: "ok", text: res.message || "Campus archived/removed." });
          await loadAll();
        } catch (err) {
          if (isOtpRejection(err)) throw err;
          setFeedback({
            type: "err",
            text: err instanceof ApiError ? err.message : "Failed to remove campus.",
          });
        }
      },
    });
  }

  function promptOtpToggle(opts: {
    entityType: ActionOtpSpec["entityType"];
    entityId: number;
    nextActive: boolean;
    title: string;
    description: string;
    details: string;
    safetyNote: string;
    confirmLabel: string;
    url: string;
    successMessage: string;
    fallbackError: string;
  }) {
    openEntityConfirm({
      title: opts.title,
      description: opts.description,
      details: opts.details,
      safetyNote: opts.safetyNote,
      confirmLabel: opts.confirmLabel,
      tone: opts.nextActive ? "primary" : "warning",
      otpVerification: opts.nextActive
        ? null
        : { actionType: "DEACTIVATE", entityType: opts.entityType, entityId: opts.entityId },
      action: async (otpProof) => {
        setFeedback(null);
        try {
          await apiRequest(opts.url, {
            method: "PUT",
            headers: buildOtpHeaders(otpProof),
            body: JSON.stringify(withOtpBody({ is_active: opts.nextActive }, otpProof)),
          });
          setFeedback({ type: "ok", text: opts.successMessage });
          await loadAll();
        } catch (err) {
          if (isOtpRejection(err)) throw err;
          setFeedback({
            type: "err",
            text: err instanceof ApiError ? err.message : opts.fallbackError,
          });
        }
      },
    });
  }

  function promptOtpDelete(opts: {
    entityType: ActionOtpSpec["entityType"];
    entityId: number;
    title: string;
    description: string;
    details: string;
    safetyNote: string;
    url: string;
    fallbackSuccess: string;
    fallbackError: string;
  }) {
    openEntityConfirm({
      title: opts.title,
      description: opts.description,
      details: opts.details,
      safetyNote: opts.safetyNote,
      confirmLabel: "Confirm Remove / Archive",
      tone: "danger",
      otpVerification: { actionType: "DELETE", entityType: opts.entityType, entityId: opts.entityId },
      action: async (otpProof) => {
        setFeedback(null);
        try {
          const res = await apiRequest<{ message: string }>(opts.url, {
            method: "DELETE",
            headers: buildOtpHeaders(otpProof),
            body: JSON.stringify(withOtpBody({}, otpProof)),
          });
          setFeedback({ type: "ok", text: res.message || opts.fallbackSuccess });
          await loadAll();
        } catch (err) {
          if (isOtpRejection(err)) throw err;
          setFeedback({
            type: "err",
            text: err instanceof ApiError ? err.message : opts.fallbackError,
          });
        }
      },
    });
  }

  function promptEditDeactivateIfNeeded(opts: {
    isActiveEditDeactivate: boolean;
    entityType: ActionOtpSpec["entityType"];
    entityId: number | null;
    title: string;
    description: string;
    details: string;
    confirmLabel: string;
    fallbackError: string;
    onSubmit: (otpProof?: ActionOtpProof) => Promise<void>;
  }): boolean {
    if (!opts.isActiveEditDeactivate || !opts.entityId) return false;
    openEntityConfirm({
      title: opts.title,
      description: opts.description,
      details: opts.details,
      safetyNote: "Mobile SMS OTP verification is required before saving this deactivation.",
      confirmLabel: opts.confirmLabel,
      tone: "warning",
      otpVerification: {
        actionType: "DEACTIVATE",
        entityType: opts.entityType,
        entityId: opts.entityId,
      },
      action: async (otpProof) => {
        try {
          await opts.onSubmit(otpProof);
        } catch (err) {
          if (isOtpRejection(err)) throw err;
          setDrawerErr(err instanceof ApiError ? err.message : opts.fallbackError);
        }
      },
    });
    return true;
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
    const payload = {
      campus_id: Number(divCampusId),
      code: divCode.trim().toUpperCase(),
      name: divName.trim(),
      stream: divStream,
      sort_order: Number(divSortOrder || "10"),
      is_active: divActive,
    };
    const submitDiv = async (otpProof?: ActionOtpProof) => {
      if (divEditingId) {
        await apiRequest(`/ocs/divisions/${divEditingId}`, {
          method: "PUT",
          headers: buildOtpHeaders(otpProof),
          body: JSON.stringify(withOtpBody(payload, otpProof)),
        });
        setFeedback({ type: "ok", text: "OCS Division Sheet updated." });
      } else {
        await apiRequest("/ocs/divisions", {
          method: "POST",
          body: JSON.stringify(payload),
        });
        setFeedback({ type: "ok", text: "New OCS Division Sheet created." });
      }
      setDrawerOpen(false);
      await loadAll();
    };

    const existingDiv = divEditingId ? divisions.find((d) => d.id === divEditingId) : null;
    if (
      promptEditDeactivateIfNeeded({
        isActiveEditDeactivate: Boolean(existingDiv && existingDiv.is_active !== false && !divActive),
        entityType: "DIVISION",
        entityId: existingDiv?.id || null,
        title: `Deactivate Division ${existingDiv?.code || ""}?`,
        description: `Deactivate OCS Division "${existingDiv?.name || ""}" (${existingDiv?.code || ""})?`,
        details: `${existingDiv?.code || ""} — ${existingDiv?.name || ""}`,
        confirmLabel: "Deactivate Division",
        fallbackError: "Failed to save OCS division.",
        onSubmit: submitDiv,
      })
    ) {
      return;
    }

    setDivSaving(true);
    setDrawerErr(null);
    try {
      await submitDiv();
    } catch (err) {
      setDrawerErr(err instanceof ApiError ? err.message : "Failed to save OCS division.");
    } finally {
      setDivSaving(false);
    }
  }

  function handleToggleDivision(d: OcsDivisionManagedItem) {
    const nextActive = !(d.is_active !== false);
    promptOtpToggle({
      entityType: "DIVISION",
      entityId: d.id,
      nextActive,
      title: nextActive ? `Activate Division ${d.code}?` : `Deactivate Division ${d.code}?`,
      description: nextActive
        ? `Activate OCS Division "${d.name}" (${d.code}) for active scheduling?`
        : `Are you sure you want to deactivate OCS Division "${d.name}" (${d.code})?`,
      details: `${d.code} — ${d.name} (${d.stream})`,
      safetyNote: "All existing batches and historical timetable slots remain 100% saved.",
      confirmLabel: nextActive ? "Activate Division" : "Deactivate Division",
      url: `/ocs/divisions/${d.id}`,
      successMessage: nextActive
        ? `OCS Division '${d.code}' activated.`
        : `OCS Division '${d.code}' deactivated — all past slots & batches stay saved.`,
      fallbackError: "Failed to update division status.",
    });
  }

  function handleDeleteDivision(d: OcsDivisionManagedItem) {
    promptOtpDelete({
      entityType: "DIVISION",
      entityId: d.id,
      title: `Remove / Archive Division ${d.code}?`,
      description: `Confirm action for OCS Division "${d.name}" (${d.code}). Divisions with linked batches or schedules are archived.`,
      details: `${d.code} — ${d.name}`,
      safetyNote: "Historical timetables, DPR entries, and student batch records remain intact.",
      url: `/ocs/divisions/${d.id}`,
      fallbackSuccess: "OCS Division updated.",
      fallbackError: "Failed to remove OCS division.",
    });
  }

  // Building handlers
  function startEditBuilding(b: BuildingManagedItem) {
    setDrawerErr(null);
    setBldEditingId(b.id);
    setBldCampusId(String(b.campus_id));
    setBldCode(b.code);
    setBldName(b.name);
    setBldStream(b.stream || "NEET");
    const existingLabels = b.floor_labels || b.floor_options || [];
    setBldTotalFloors(
      b.total_floors !== null && b.total_floors !== undefined ? String(b.total_floors) : "4"
    );
    setBldIncludeGround(existingLabels.length === 0 || existingLabels.includes("Ground Floor"));
    setBldIncludeBasement(existingLabels.includes("Basement"));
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
    const payload = {
      campus_id: Number(bldCampusId),
      code: bldCode.trim().toUpperCase(),
      name: bldName.trim(),
      stream: bldStream,
      total_floors: bldTotalFloors.trim() === "" ? null : Number(bldTotalFloors),
      include_ground: bldIncludeGround,
      include_basement: bldIncludeBasement,
      sort_order: Number(bldSortOrder || "10"),
      is_active: bldActive,
    };
    const submitBuilding = async (otpProof?: ActionOtpProof) => {
      if (bldEditingId) {
        await apiRequest(`/ocs/buildings/${bldEditingId}`, {
          method: "PUT",
          headers: buildOtpHeaders(otpProof),
          body: JSON.stringify(withOtpBody(payload, otpProof)),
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
    };

    const existingBld = bldEditingId ? buildings.find((b) => b.id === bldEditingId) : null;
    if (
      promptEditDeactivateIfNeeded({
        isActiveEditDeactivate: Boolean(existingBld && existingBld.is_active !== false && !bldActive),
        entityType: "BUILDING",
        entityId: existingBld?.id || null,
        title: `Deactivate Building ${existingBld?.code || ""}?`,
        description: `Deactivate Building "${existingBld?.name || ""}" (${existingBld?.code || ""})?`,
        details: `${existingBld?.code || ""} — ${existingBld?.name || ""}`,
        confirmLabel: "Deactivate Building",
        fallbackError: "Failed to save building.",
        onSubmit: submitBuilding,
      })
    ) {
      return;
    }

    setBldSaving(true);
    setDrawerErr(null);
    try {
      await submitBuilding();
    } catch (err) {
      setDrawerErr(err instanceof ApiError ? err.message : "Failed to save building.");
    } finally {
      setBldSaving(false);
    }
  }

  function handleToggleBuilding(b: BuildingManagedItem) {
    const nextActive = !(b.is_active !== false);
    promptOtpToggle({
      entityType: "BUILDING",
      entityId: b.id,
      nextActive,
      title: nextActive ? `Activate Building ${b.code}?` : `Deactivate Building ${b.code}?`,
      description: nextActive
        ? `Activate Building "${b.name}" (${b.code}) for room scheduling?`
        : `Are you sure you want to deactivate Building "${b.name}" (${b.code})?`,
      details: `${b.code} — ${b.name}`,
      safetyNote: "All past rooms, floor assignments, and schedule history remain 100% preserved.",
      confirmLabel: nextActive ? "Activate Building" : "Deactivate Building",
      url: `/ocs/buildings/${b.id}`,
      successMessage: nextActive
        ? `Building '${b.code}' activated.`
        : `Building '${b.code}' deactivated — past rooms & slots remain saved.`,
      fallbackError: "Failed to update building status.",
    });
  }

  function handleDeleteBuilding(b: BuildingManagedItem) {
    promptOtpDelete({
      entityType: "BUILDING",
      entityId: b.id,
      title: `Remove / Archive Building ${b.code}?`,
      description: `Confirm action for Building "${b.name}" (${b.code}). Linked buildings are archived rather than permanently deleted.`,
      details: `${b.code} — ${b.name}`,
      safetyNote: "Historical classes and room records are never deleted.",
      url: `/ocs/buildings/${b.id}`,
      fallbackSuccess: "Building updated.",
      fallbackError: "Failed to remove building.",
    });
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
    const payload = {
      campus_id: roomCampusId ? Number(roomCampusId) : undefined,
      building_id: Number(roomBuildingId),
      room_no: roomNo.trim(),
      room_type: roomType,
      floor_label: roomFloorLabel,
      capacity: roomCapacity.trim() ? Number(roomCapacity) : null,
      is_active: roomActive,
    };
    const submitRoom = async (otpProof?: ActionOtpProof) => {
      if (roomEditingId) {
        await apiRequest(`/ocs/rooms/${roomEditingId}`, {
          method: "PUT",
          headers: buildOtpHeaders(otpProof),
          body: JSON.stringify(withOtpBody(payload, otpProof)),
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
    };

    const existingRoom = roomEditingId ? rooms.find((r) => r.id === roomEditingId) : null;
    if (
      promptEditDeactivateIfNeeded({
        isActiveEditDeactivate: Boolean(existingRoom && existingRoom.is_active !== false && !roomActive),
        entityType: "ROOM",
        entityId: existingRoom?.id || null,
        title: `Deactivate Room ${existingRoom?.room_no || ""}?`,
        description: `Deactivate Room "${existingRoom?.room_no || ""}" (${existingRoom?.floor_label || ""})?`,
        details: `${existingRoom?.room_no || ""} · ${existingRoom?.floor_label || ""}`,
        confirmLabel: "Deactivate Room",
        fallbackError: "Failed to save room.",
        onSubmit: submitRoom,
      })
    ) {
      return;
    }

    setRoomSaving(true);
    setDrawerErr(null);
    try {
      await submitRoom();
    } catch (err) {
      setDrawerErr(err instanceof ApiError ? err.message : "Failed to save room.");
    } finally {
      setRoomSaving(false);
    }
  }

  function handleToggleRoom(r: RoomManagedItem) {
    const nextActive = r.is_active === false;
    promptOtpToggle({
      entityType: "ROOM",
      entityId: r.id,
      nextActive,
      title: nextActive ? `Activate Room ${r.room_no}?` : `Deactivate Room ${r.room_no}?`,
      description: nextActive
        ? `Activate Room "${r.room_no}" (${r.building_code || ""} · ${r.floor_label}) for scheduling?`
        : `Are you sure you want to deactivate Room "${r.room_no}" (${r.building_code || ""} · ${r.floor_label})?`,
      details: `${r.room_no} · ${r.floor_label}${r.building_code ? ` · ${r.building_code}` : ""}`,
      safetyNote: "All historical timetables and floor logs for this room stay 100% preserved.",
      confirmLabel: nextActive ? "Activate Room" : "Deactivate Room",
      url: `/ocs/rooms/${r.id}`,
      successMessage: nextActive
        ? `Room '${r.room_no}' activated.`
        : `Room '${r.room_no}' deactivated — past schedules stay saved.`,
      fallbackError: "Failed to update room status.",
    });
  }

  function handleDeleteRoom(r: RoomManagedItem) {
    promptOtpDelete({
      entityType: "ROOM",
      entityId: r.id,
      title: `Remove / Archive Room ${r.room_no}?`,
      description: `Confirm action for Room "${r.room_no}" (${r.floor_label}). Rooms with linked history are archived.`,
      details: `${r.room_no} · ${r.floor_label}${r.building_code ? ` · ${r.building_code}` : ""}`,
      safetyNote: "Past classes, DPR entries, and floor monitor reports are never erased.",
      url: `/ocs/rooms/${r.id}`,
      fallbackSuccess: "Room updated.",
      fallbackError: "Failed to remove room.",
    });
  }

  // Room Type handlers
  function startEditRoomType(rt: RoomTypeItem) {
    setDrawerErr(null);
    setRtEditingId(rt.id);
    setRtCode(rt.code);
    setRtName(rt.name);
    setRtDescription(rt.description || "");
    setRtIsExclusive(Boolean(rt.is_exclusive));
    setRtSortOrder(String(rt.sort_order ?? 50));
    setRtActive(rt.is_active !== false);
    setDrawerOpen(true);
  }

  async function handleSaveRoomType(e: React.FormEvent) {
    e.preventDefault();
    if (!rtCode.trim() || !rtName.trim()) {
      setDrawerErr("Enter Room Type Code and Display Name.");
      return;
    }
    const payload = {
      code: rtCode.trim().toUpperCase(),
      name: rtName.trim(),
      description: rtDescription.trim() || null,
      is_exclusive: rtIsExclusive,
      sort_order: Number(rtSortOrder || "50"),
      is_active: rtActive,
    };
    const submitRoomType = async (otpProof?: ActionOtpProof) => {
      if (rtEditingId) {
        await apiRequest(`/ocs/room-types/${rtEditingId}`, {
          method: "PUT",
          headers: buildOtpHeaders(otpProof),
          body: JSON.stringify(withOtpBody(payload, otpProof)),
        });
        setFeedback({ type: "ok", text: "Room Type updated." });
      } else {
        await apiRequest("/ocs/room-types", {
          method: "POST",
          body: JSON.stringify(payload),
        });
        setFeedback({ type: "ok", text: "Custom Room Type created." });
      }
      setDrawerOpen(false);
      await loadAll();
    };

    const existingRt = rtEditingId ? roomTypesList.find((rt) => rt.id === rtEditingId) : null;
    if (
      promptEditDeactivateIfNeeded({
        isActiveEditDeactivate: Boolean(existingRt && existingRt.is_active !== false && !rtActive),
        entityType: "ROOM_TYPE",
        entityId: existingRt?.id || null,
        title: `Deactivate Room Type ${existingRt?.name || ""}?`,
        description: `Deactivate "${existingRt?.name || ""}" (${existingRt?.code || ""}) for new rooms?`,
        details: `${existingRt?.name || ""} (${existingRt?.code || ""})`,
        confirmLabel: "Deactivate Type",
        fallbackError: "Failed to save room type.",
        onSubmit: submitRoomType,
      })
    ) {
      return;
    }

    setRtSaving(true);
    setDrawerErr(null);
    try {
      await submitRoomType();
    } catch (err) {
      setDrawerErr(err instanceof ApiError ? err.message : "Failed to save room type.");
    } finally {
      setRtSaving(false);
    }
  }

  function handleToggleRoomType(rt: RoomTypeItem) {
    const nextActive = !rt.is_active;
    promptOtpToggle({
      entityType: "ROOM_TYPE",
      entityId: rt.id,
      nextActive,
      title: nextActive ? `Activate Room Type ${rt.name}?` : `Deactivate Room Type ${rt.name}?`,
      description: nextActive
        ? `Re-enable "${rt.name}" (${rt.code}) in the Room Setup dropdown?`
        : `Deactivate "${rt.name}" (${rt.code}) for new rooms?`,
      details: `${rt.name} (${rt.code})`,
      safetyNote: "Existing rooms assigned this type and past timetables remain intact.",
      confirmLabel: nextActive ? "Activate Type" : "Deactivate Type",
      url: `/ocs/room-types/${rt.id}`,
      successMessage: `Room type '${rt.name}' ${nextActive ? "activated" : "deactivated"}.`,
      fallbackError: "Failed to update room type.",
    });
  }

  function handleDeleteRoomType(rt: RoomTypeItem) {
    promptOtpDelete({
      entityType: "ROOM_TYPE",
      entityId: rt.id,
      title: `Remove / Archive Room Type ${rt.name}?`,
      description: `Confirm removal for "${rt.name}" (${rt.code}). If linked to rooms, it is archived instead of erased.`,
      details: `${rt.name} (${rt.code})`,
      safetyNote: "All historical room tags and schedules stay preserved.",
      url: `/ocs/room-types/${rt.id}`,
      fallbackSuccess: "Room type updated.",
      fallbackError: "Failed to remove room type.",
    });
  }

  // Task Type handlers (Super Admin)
  function startEditTaskType(tt: TaskTypeItem) {
    setDrawerErr(null);
    setTtEditingId(tt.id);
    setTtCode(tt.code);
    setTtName(tt.name);
    setTtDescription(tt.description || "");
    setTtScope(tt.scope || "ALL");
    setTtColor(resolveTaskColorTokens(tt.code, tt.color).hex);
    setTtCountsDuty(tt.counts_toward_duty_hours !== false);
    setTtOccupiesRoom(tt.occupies_room !== false);
    setTtBatchClash(Boolean(tt.is_batch_conflict_eligible));
    setTtPriorityRank(String(tt.priority_rank ?? 70));
    setTtSortOrder(String(tt.sort_order ?? 50));
    setTtActive(tt.is_active !== false);
    setDrawerOpen(true);
  }

  async function handleSaveTaskType(e: React.FormEvent) {
    e.preventDefault();
    if (!ttCode.trim() || !ttName.trim()) {
      setDrawerErr("Enter Task Type Code and Display Name.");
      return;
    }
    const payload = {
      code: ttCode.trim().toUpperCase(),
      name: ttName.trim(),
      description: ttDescription.trim() || null,
      scope: ttScope || "ALL",
      color: ttColor || "#DDF4FF",
      counts_toward_duty_hours: ttCountsDuty,
      occupies_room: ttOccupiesRoom,
      is_batch_conflict_eligible: ttBatchClash,
      priority_rank: Math.max(0, Math.min(100, Number(ttPriorityRank || "70") || 70)),
      sort_order: Math.max(0, Math.min(999, Number(ttSortOrder || "50") || 50)),
      is_active: ttActive,
    };
    const submitTaskType = async (otpProof?: ActionOtpProof) => {
      if (ttEditingId) {
        await apiRequest(`/ocs/task-types/${ttEditingId}`, {
          method: "PUT",
          headers: buildOtpHeaders(otpProof),
          body: JSON.stringify(withOtpBody(payload, otpProof)),
        });
        setFeedback({ type: "ok", text: "Task Type updated." });
      } else {
        await apiRequest("/ocs/task-types", {
          method: "POST",
          body: JSON.stringify(payload),
        });
        setFeedback({ type: "ok", text: "Custom Task Type created." });
      }
      setDrawerOpen(false);
      await loadAll();
    };

    const existingTt = ttEditingId ? taskTypesList.find((tt) => tt.id === ttEditingId) : null;
    if (
      promptEditDeactivateIfNeeded({
        isActiveEditDeactivate: Boolean(existingTt && existingTt.is_active !== false && !ttActive),
        entityType: "TASK_TYPE",
        entityId: existingTt?.id || null,
        title: `Deactivate Task Type ${existingTt?.name || ""}?`,
        description: `Hide "${existingTt?.name || ""}" (${existingTt?.code || ""}) from new scheduling dropdowns?`,
        details: `${existingTt?.name || ""} (${existingTt?.code || ""})`,
        confirmLabel: "Deactivate Task Type",
        fallbackError: "Failed to save task type.",
        onSubmit: submitTaskType,
      })
    ) {
      return;
    }

    setTtSaving(true);
    setDrawerErr(null);
    try {
      await submitTaskType();
    } catch (err) {
      setDrawerErr(err instanceof ApiError ? err.message : "Failed to save task type.");
    } finally {
      setTtSaving(false);
    }
  }

  function handleToggleTaskType(tt: TaskTypeItem) {
    const nextActive = tt.is_active === false;
    promptOtpToggle({
      entityType: "TASK_TYPE",
      entityId: tt.id,
      nextActive,
      title: nextActive ? `Activate Task Type ${tt.name}?` : `Deactivate Task Type ${tt.name}?`,
      description: nextActive
        ? `Re-enable "${tt.name}" (${tt.code}) in OCS & Faculty DPR dropdowns?`
        : `Hide "${tt.name}" (${tt.code}) from new scheduling dropdowns?`,
      details: `${tt.name} (${tt.code})`,
      safetyNote: "Existing schedules, DPR entries, and analytics reports stay intact.",
      confirmLabel: nextActive ? "Activate Task Type" : "Deactivate Task Type",
      url: `/ocs/task-types/${tt.id}`,
      successMessage: `Task type '${tt.name}' ${nextActive ? "activated" : "deactivated"}.`,
      fallbackError: "Failed to update task type.",
    });
  }

  function handleDeleteTaskType(tt: TaskTypeItem) {
    promptOtpDelete({
      entityType: "TASK_TYPE",
      entityId: tt.id,
      title: `Remove / Archive Task Type ${tt.name}?`,
      description: `Confirm removal for "${tt.name}" (${tt.code}). If linked to any OCS or DPR records, it is safely archived instead of deleted.`,
      details: `${tt.name} (${tt.code})`,
      safetyNote: "Historical timetable slots and duty reports stay preserved.",
      url: `/ocs/task-types/${tt.id}`,
      fallbackSuccess: "Task type updated.",
      fallbackError: "Failed to remove task type.",
    });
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
    setBatchCoordinatorName(b.coordinator_name || "");
    setBatchCoordinatorPhone(b.coordinator_phone || "");
    setBatchActive(b.is_active !== false);
    setDrawerOpen(true);
  }

  async function handleSaveBatch(e: React.FormEvent) {
    e.preventDefault();
    if (!batchName.trim() || !batchShortLabel.trim() || !batchDivisionId) {
      setDrawerErr("Select Campus & OCS Division, and enter Batch Name + Class Label.");
      return;
    }
    const payload = {
      campus_id: Number(batchCampusId),
      ocs_division_id: Number(batchDivisionId),
      name: batchName.trim(),
      short_class_label: batchShortLabel.trim(),
      code: batchCode.trim() || undefined,
      coordinator_name: batchCoordinatorName.trim() || null,
      coordinator_phone: batchCoordinatorPhone.trim() || null,
      is_active: batchActive,
    };
    const submitBatch = async (otpProof?: ActionOtpProof) => {
      if (batchEditingId) {
        await apiRequest(`/ocs/batches/${batchEditingId}`, {
          method: "PUT",
          headers: buildOtpHeaders(otpProof),
          body: JSON.stringify(withOtpBody(payload, otpProof)),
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
    };

    const existingBatch = batchEditingId ? batches.find((b) => b.id === batchEditingId) : null;
    if (
      promptEditDeactivateIfNeeded({
        isActiveEditDeactivate: Boolean(existingBatch && existingBatch.is_active !== false && !batchActive),
        entityType: "BATCH",
        entityId: existingBatch?.id || null,
        title: `Deactivate Batch ${existingBatch?.name || ""}?`,
        description: `Deactivate Batch "${existingBatch?.name || ""}" (${existingBatch?.short_class_label || ""})?`,
        details: `${existingBatch?.name || ""} · ${existingBatch?.short_class_label || ""}`,
        confirmLabel: "Deactivate Batch",
        fallbackError: "Failed to save batch.",
        onSubmit: submitBatch,
      })
    ) {
      return;
    }

    setBatchSaving(true);
    setDrawerErr(null);
    try {
      await submitBatch();
    } catch (err) {
      setDrawerErr(err instanceof ApiError ? err.message : "Failed to save batch.");
    } finally {
      setBatchSaving(false);
    }
  }

  function handleToggleBatch(b: Batch) {
    const nextActive = b.is_active === false;
    promptOtpToggle({
      entityType: "BATCH",
      entityId: b.id,
      nextActive,
      title: nextActive ? `Activate Batch ${b.name}?` : `Deactivate Batch ${b.name}?`,
      description: nextActive
        ? `Activate Batch "${b.name}" (${b.short_class_label}) for scheduling?`
        : `Are you sure you want to deactivate Batch "${b.name}" (${b.short_class_label})?`,
      details: `${b.name} · ${b.short_class_label}${b.campus_code ? ` · ${b.campus_code}` : ""}`,
      safetyNote: "All past timetables, lecture counts, and DPR history remain 100% preserved.",
      confirmLabel: nextActive ? "Activate Batch" : "Deactivate Batch",
      url: `/ocs/batches/${b.id}`,
      successMessage: nextActive
        ? `Batch '${b.name}' activated.`
        : `Batch '${b.name}' deactivated — all historical slots stay saved.`,
      fallbackError: "Failed to update batch status.",
    });
  }

  function handleDeleteBatch(b: Batch) {
    promptOtpDelete({
      entityType: "BATCH",
      entityId: b.id,
      title: `Remove / Archive Batch ${b.name}?`,
      description: `Confirm action for Batch "${b.name}" (${b.short_class_label}). Batches with linked classes are archived safely.`,
      details: `${b.name} · ${b.short_class_label}`,
      safetyNote: "Historical timetables and faculty DPR records are never lost.",
      url: `/ocs/batches/${b.id}`,
      fallbackSuccess: "Batch updated.",
      fallbackError: "Failed to remove batch.",
    });
  }

  if (authLoading || !user) {
    return <LoadingState label="Loading Master Topology Setup..." />;
  }

  const isSuperAdmin = Boolean(user.is_super_admin || user.role === "ADMIN_HEAD");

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
      count: tabMeta.campuses?.total ?? lookupCounts.campuses,
      icon: <MapPin className="w-3.5 h-3.5" />,
    },
    {
      id: "divisions",
      label: "OCS Divisions",
      addLabel: "Add Division",
      count: tabMeta.divisions?.total ?? lookupCounts.divisions,
      icon: <Grid3X3 className="w-3.5 h-3.5" />,
    },
    {
      id: "buildings",
      label: "Buildings & Blocks",
      addLabel: "Add Building",
      count: tabMeta.buildings?.total ?? lookupCounts.buildings,
      icon: <Building2 className="w-3.5 h-3.5" />,
    },
    {
      id: "rooms",
      label: "Rooms & Floors",
      addLabel: "Add Room",
      count: tabMeta.rooms?.total ?? lookupCounts.rooms,
      icon: <DoorOpen className="w-3.5 h-3.5" />,
    },
    {
      id: "room_types",
      label: "Room Types",
      addLabel: "Add Room Type",
      count:
        roomTypesList.length > 0
          ? roomTypesList.length
          : lookupRoomTypes.length || lookupCounts.room_types || 0,
      icon: <Tags className="w-3.5 h-3.5" />,
    },
    {
      id: "task_types",
      label: "Task Types",
      addLabel: "Add Task Type",
      count:
        taskTypesList.length > 0
          ? taskTypesList.length
          : lookupTaskTypes.length || lookupCounts.task_types || 0,
      icon: <ClipboardList className="w-3.5 h-3.5" />,
    },
    {
      id: "batches",
      label: "Batches",
      addLabel: "Add Batch",
      count: tabMeta.batches?.total ?? lookupCounts.batches,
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
        subtitle: "Configure campus building code, floor count, and stream",
      };
    }
    if (activeTab === "rooms") {
      return {
        title: roomEditingId ? "Edit Room & Floor" : "Create Room & Assign Floor",
        subtitle: "Assign room to building, exact physical floor, and room category",
      };
    }
    if (activeTab === "room_types") {
      return {
        title: rtEditingId ? "Edit Room Type Category" : "Create Room Type Category",
        subtitle: "Configure physical room categories (Classroom, Studio, SMTP Workroom, AJC, TPF, Common)",
      };
    }
    if (activeTab === "task_types") {
      return {
        title: ttEditingId ? "Edit Task Type" : "Create Task Type",
        subtitle: "Super Admin control for Class, Recording, SMTP, AJC, TPF & custom Task Types",
      };
    }
    return {
      title: batchEditingId ? "Edit Batch Placement" : "Create Batch & Placement",
      subtitle: "Assign batch under Campus & OCS Division with class label",
    };
  })();

  const inputCls =
    "w-full px-3 py-2 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white focus:outline-none font-medium text-[#010440]";
  const selectCls =
    "w-full px-3 py-2 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white focus:outline-none font-semibold text-[#010440]";
  const labelCls = "block text-[10px] font-bold uppercase text-[#4B71BF] mb-1";

  return (
    <AppShell
      user={user}
      title="Campus, Divisions & Setup"
      subtitle="Master directory for Campuses / Wings, OCS Division Sheets, Buildings, Rooms / Floors, and Batches"
    >
      <div className="w-full space-y-4">
        {/* Category Tabs + Single Create Drawer Trigger */}
        <div className="card-clean rounded-xl p-3 bg-white flex flex-col lg:flex-row lg:items-center justify-between gap-2.5">
          <div className="flex flex-wrap gap-1.5">
            {tabs.map((t) => (
              <button
                key={t.id}
                type="button"
                onClick={() => {
                  setActiveTab(t.id);
                  setDrawerOpen(false);
                  setFeedback(null);
                }}
                className={`inline-flex items-center justify-center sm:justify-start gap-1.5 px-3 min-h-[36px] py-1.5 rounded-lg text-xs font-semibold border whitespace-nowrap shrink-0 btn-tactile ${
                  activeTab === t.id
                    ? "bg-[#3B4FBF] !text-white border-[#3B4FBF]"
                    : "bg-[#F6F8FA] text-[#010440] border-slate-200 hover:border-[#3B4FBF]/45"
                }`}
              >
                {t.icon}
                <span>{t.label}</span>
                <span
                  className={`font-mono text-[10px] px-1.5 py-0.5 rounded tabular-nums ${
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

          {!(activeTab === "task_types" && !isSuperAdmin) && (
            <button
              type="button"
              onClick={openCreateDrawer}
              className="inline-flex items-center justify-center gap-1.5 px-3.5 min-h-[36px] py-1.5 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] !text-white text-xs font-semibold whitespace-nowrap btn-tactile shrink-0"
            >
              <Plus className="w-3.5 h-3.5" />
              {activeTabMeta.addLabel}
            </button>
          )}
        </div>

        {feedback && (
          <div
            role={feedback.type === "err" ? "alert" : "status"}
            className={`px-3.5 py-2.5 rounded-lg border text-xs font-semibold flex items-center justify-between gap-2 ${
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

        {!lookupsReady && loading ? (
          <LoadingState
            label="Loading Master Topology Setup..."
            compact
          />
        ) : (
          <>
            {/* TAB 1: CAMPUSES / WINGS */}
            {activeTab === "campuses" && (
              <div className="card-clean rounded-xl overflow-hidden bg-white">
                <div className="px-4 py-3 border-b border-slate-200 bg-[#F6F8FA] flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                  <span className="text-xs font-bold text-[#010440] inline-flex items-center gap-1.5">
                    <MapPin className="w-3.5 h-3.5 text-[#3B4FBF]" />
                    Campuses &amp; Wings Directory ({tabMeta.campuses?.total ?? filteredCampuses.length})
                  </span>
                  <div className="relative sm:w-72">
                    <Search className="w-3.5 h-3.5 text-[#4B71BF] absolute left-2.5 top-2.5" />
                    <input
                      type="text"
                      value={campusSearch}
                      onChange={(e) => {
                        setCampusSearch(e.target.value);
                        resetTabPage("campuses");
                      }}
                      placeholder="Search campus code or name..."
                      className="w-full pl-8 pr-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white focus:outline-none"
                    />
                  </div>
                </div>

                {filteredCampuses.length === 0 ? (
                  <div className="p-8 text-center text-xs text-slate-600">
                    No campuses match your search. Click &ldquo;Add Campus&rdquo; to create one.
                  </div>
                ) : (
                  <div className="overflow-x-auto ocs-scroll">
                    <table className="w-full min-w-[600px] lg:min-w-0 text-left text-xs tabular-nums">
                      <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                        <tr>
                          <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Code &amp; Name</th>
                          <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Wing AH &amp; Notice Contact</th>
                          <th scope="col" className="px-3 py-2.5 text-center whitespace-nowrap">Divisions</th>
                          <th scope="col" className="px-3 py-2.5 text-center whitespace-nowrap">Buildings</th>
                          <th scope="col" className="px-3 py-2.5 text-center whitespace-nowrap">Rooms</th>
                          <th scope="col" className="px-3 py-2.5 text-center whitespace-nowrap">Batches</th>
                          <th scope="col" className="px-3 py-2.5 text-center whitespace-nowrap">Status</th>
                          <th scope="col" className="px-3 py-2.5 text-right whitespace-nowrap">Actions</th>
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-[#CCD3D9]/60">
                        {filteredCampuses.map((c) => (
                          <tr key={c.id} className={c.is_active ? "hover:bg-[#F6F8FA]" : "bg-[#F6F8FA] opacity-75"}>
                            <td className="px-3 py-2.5">
                              <div className="max-w-[240px]">
                                <div className="font-bold text-[#010440] truncate">
                                  {c.code}{" "}
                                  <span className="font-normal text-slate-600">({c.short_name})</span>
                                </div>
                                <div className="text-[11px] text-slate-700 truncate">{c.name}</div>
                              </div>
                            </td>
                            <td className="px-3 py-2.5">
                              <div className="max-w-[230px]">
                                <div className="font-semibold text-[#010440] truncate">
                                  {c.effective_academic_head_name || c.academic_head_name || "Academic Head"}
                                </div>
                                <div className="text-[11px] text-slate-700 font-mono truncate">
                                  {c.effective_academic_head_phone || c.academic_head_phone || "No phone"}
                                </div>
                                {(c.effective_wing_address || c.wing_address) && (
                                  <div className="text-[10px] text-slate-600 truncate">
                                    {c.effective_wing_address || c.wing_address}
                                  </div>
                                )}
                              </div>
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
                                className={`inline-flex px-2 py-0.5 rounded-lg border text-[10px] font-bold ${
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
                                  className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-[#010440] text-[11px] font-semibold btn-tactile"
                                >
                                  <Pencil className="w-3 h-3" />
                                  Edit
                                </button>
                                <button
                                  type="button"
                                  onClick={() => void handleToggleCampus(c)}
                                  className={`inline-flex items-center gap-1 px-2 py-1 rounded-lg border text-[11px] font-semibold btn-tactile ${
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
                                  className="p-1.5 rounded-lg border border-rose-200 hover:border-rose-400 bg-white text-rose-700 btn-tactile"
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
              <div className="card-clean rounded-xl overflow-hidden bg-white">
                <div className="px-4 py-3 border-b border-slate-200 bg-[#F6F8FA] grid grid-cols-1 sm:grid-cols-2 gap-2">
                  <div className="relative">
                    <Search className="w-3.5 h-3.5 text-[#4B71BF] absolute left-2.5 top-2.5" />
                    <input
                      type="text"
                      value={divSearch}
                      onChange={(e) => {
                        setDivSearch(e.target.value);
                        resetTabPage("divisions");
                      }}
                      placeholder="Search OCS division code, name or stream..."
                      className="w-full pl-8 pr-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white focus:outline-none"
                    />
                  </div>
                  <select
                    value={divCampusFilter}
                    onChange={(e) => {
                      setDivCampusFilter(e.target.value);
                      resetTabPage("divisions");
                    }}
                    className="px-2.5 py-1.5 rounded-lg border border-slate-200 text-xs font-semibold bg-white text-[#010440]"
                  >
                    <option value="ALL">All Campuses / Wings</option>
                    {lookupCampuses.map((c) => (
                      <option key={c.id} value={c.id}>
                        {c.code} — {c.name}
                      </option>
                    ))}
                  </select>
                </div>

                {filteredDivisions.length === 0 ? (
                  <div className="p-8 text-center text-xs text-slate-600">
                    No OCS divisions match your filter. Click &ldquo;Add Division&rdquo; to create one.
                  </div>
                ) : (
                  <div className="overflow-x-auto ocs-scroll">
                    <table className="w-full min-w-[600px] lg:min-w-0 text-left text-xs tabular-nums">
                      <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                        <tr>
                          <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Division Name &amp; Code</th>
                          <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Campus / Wing</th>
                          <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Stream</th>
                          <th scope="col" className="px-3 py-2.5 text-center whitespace-nowrap">Batches</th>
                          <th scope="col" className="px-3 py-2.5 text-center whitespace-nowrap">Slots</th>
                          <th scope="col" className="px-3 py-2.5 text-center whitespace-nowrap">Status</th>
                          <th scope="col" className="px-3 py-2.5 text-right whitespace-nowrap">Actions</th>
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-[#CCD3D9]/60">
                        {filteredDivisions.map((d) => {
                          const isActive = d.is_active !== false;
                          return (
                            <tr key={d.id} className={isActive ? "hover:bg-[#F6F8FA]" : "bg-[#F6F8FA] opacity-75"}>
                              <td className="px-3 py-2.5">
                                <div className="max-w-[240px]">
                                  <div className="font-bold text-[#010440] truncate">{d.name}</div>
                                  <div className="text-[11px] font-mono text-slate-600 truncate">
                                    {d.code} · order {d.sort_order}
                                  </div>
                                </div>
                              </td>
                              <td className="px-3 py-2.5 font-semibold text-[#010440] whitespace-nowrap">
                                {d.campus_code || d.campus_name || d.campus_id}
                              </td>
                              <td className="px-3 py-2.5">
                                <span className="inline-flex px-2 py-0.5 rounded-lg bg-[#3B4FBF]/10 text-[#3B4FBF] text-[10px] font-bold">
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
                                  className={`inline-flex px-2 py-0.5 rounded-lg border text-[10px] font-bold ${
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
                                    className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-[#010440] text-[11px] font-semibold btn-tactile"
                                  >
                                    <Pencil className="w-3 h-3" />
                                    Edit
                                  </button>
                                  <button
                                    type="button"
                                    onClick={() => void handleToggleDivision(d)}
                                    className={`inline-flex items-center gap-1 px-2 py-1 rounded-lg border text-[11px] font-semibold btn-tactile ${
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
                                    className="p-1.5 rounded-lg border border-rose-200 hover:border-rose-400 bg-white text-rose-700 btn-tactile"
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
              <div className="card-clean rounded-xl overflow-hidden bg-white">
                <div className="px-4 py-3 border-b border-slate-200 bg-[#F6F8FA] grid grid-cols-1 sm:grid-cols-2 gap-2">
                  <div className="relative">
                    <Search className="w-3.5 h-3.5 text-[#4B71BF] absolute left-2.5 top-2.5" />
                    <input
                      type="text"
                      value={bldSearch}
                      onChange={(e) => {
                        setBldSearch(e.target.value);
                        resetTabPage("buildings");
                      }}
                      placeholder="Search building code, name or stream..."
                      className="w-full pl-8 pr-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white focus:outline-none"
                    />
                  </div>
                  <select
                    value={bldCampusFilter}
                    onChange={(e) => {
                      setBldCampusFilter(e.target.value);
                      resetTabPage("buildings");
                    }}
                    className="px-2.5 py-1.5 rounded-lg border border-slate-200 text-xs font-semibold bg-white text-[#010440]"
                  >
                    <option value="ALL">All Campuses / Wings</option>
                    {lookupCampuses.map((c) => (
                      <option key={c.id} value={c.id}>
                        {c.code} — {c.name}
                      </option>
                    ))}
                  </select>
                </div>

                {filteredBuildings.length === 0 ? (
                  <div className="p-8 text-center text-xs text-slate-600">
                    No buildings found. Click &ldquo;Add Building&rdquo; to create one.
                  </div>
                ) : (
                  <div className="overflow-x-auto ocs-scroll">
                    <table className="w-full min-w-[600px] lg:min-w-0 text-left text-xs tabular-nums">
                      <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                        <tr>
                          <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Code &amp; Name</th>
                          <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Campus</th>
                          <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Stream</th>
                          <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Floors</th>
                          <th scope="col" className="px-3 py-2.5 text-center whitespace-nowrap">Rooms</th>
                          <th scope="col" className="px-3 py-2.5 text-center whitespace-nowrap">Status</th>
                          <th scope="col" className="px-3 py-2.5 text-right whitespace-nowrap">Actions</th>
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-[#CCD3D9]/60">
                        {filteredBuildings.map((b) => {
                          const isActive = b.is_active !== false;
                          const floorsList = b.floor_options || [];
                          return (
                            <tr key={b.id} className={isActive ? "hover:bg-[#F6F8FA]" : "bg-[#F6F8FA] opacity-75"}>
                              <td className="px-3 py-2.5">
                                <div className="max-w-[240px]">
                                  <div className="font-bold text-[#010440] truncate">{b.code}</div>
                                  <div className="text-[11px] text-slate-700 truncate">{b.name}</div>
                                </div>
                              </td>
                              <td className="px-3 py-2.5 font-semibold text-[#010440] whitespace-nowrap">
                                {b.campus_code || b.campus_name || b.campus_id}
                              </td>
                              <td className="px-3 py-2.5">
                                <span className="inline-flex px-2 py-0.5 rounded-lg bg-[#3B4FBF]/10 text-[#3B4FBF] text-[10px] font-bold">
                                  {b.stream}
                                </span>
                              </td>
                              <td className="px-3 py-2.5">
                                <div className="font-semibold text-[#010440] whitespace-nowrap">
                                  {b.total_floors !== null && b.total_floors !== undefined
                                    ? `${b.total_floors} Floor${b.total_floors === 1 ? "" : "s"}`
                                    : `${floorsList.length} Floor Levels`}
                                </div>
                                {floorsList.length > 0 && (
                                  <div className="text-[10px] text-slate-600 max-w-[220px] truncate">
                                    {floorsList
                                      .map((fl) =>
                                        b.floor_room_counts?.[fl]
                                          ? `${fl} (${b.floor_room_counts[fl]})`
                                          : fl
                                      )
                                      .join(" · ")}
                                  </div>
                                )}
                              </td>
                              <td className="px-3 py-2.5 text-center font-semibold text-[#010440]">
                                {b.rooms_count ?? 0}
                              </td>
                              <td className="px-3 py-2.5 text-center">
                                <span
                                  className={`inline-flex px-2 py-0.5 rounded-lg border text-[10px] font-bold ${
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
                                    className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-[#010440] text-[11px] font-semibold btn-tactile"
                                  >
                                    <Pencil className="w-3 h-3" />
                                    Edit
                                  </button>
                                  <button
                                    type="button"
                                    onClick={() => void handleToggleBuilding(b)}
                                    className={`inline-flex items-center gap-1 px-2 py-1 rounded-lg border text-[11px] font-semibold btn-tactile ${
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
                                    className="p-1.5 rounded-lg border border-rose-200 hover:border-rose-400 bg-white text-rose-700 btn-tactile"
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
              <div className="card-clean rounded-xl overflow-hidden bg-white">
                <div className="px-4 py-3 border-b border-slate-200 bg-[#F6F8FA] grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2">
                  <div className="relative">
                    <Search className="w-3.5 h-3.5 text-[#4B71BF] absolute left-2.5 top-2.5" />
                    <input
                      type="text"
                      value={roomSearch}
                      onChange={(e) => {
                        setRoomSearch(e.target.value);
                        resetTabPage("rooms");
                      }}
                      placeholder="Search room or floor..."
                      className="w-full pl-8 pr-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white focus:outline-none"
                    />
                  </div>
                  <select
                    value={roomCampusFilter}
                    onChange={(e) => {
                      setRoomCampusFilter(e.target.value);
                      setRoomBuildingFilter("ALL");
                      setRoomFloorFilter("ALL");
                      resetTabPage("rooms");
                    }}
                    className="px-2.5 py-1.5 rounded-lg border border-slate-200 text-xs font-semibold bg-white text-[#010440]"
                  >
                    <option value="ALL">All Campuses</option>
                    {lookupCampuses.map((c) => (
                      <option key={c.id} value={c.id}>
                        {c.code} — {c.name}
                      </option>
                    ))}
                  </select>
                  <select
                    value={roomBuildingFilter}
                    onChange={(e) => {
                      setRoomBuildingFilter(e.target.value);
                      setRoomFloorFilter("ALL");
                      resetTabPage("rooms");
                    }}
                    className="px-2.5 py-1.5 rounded-lg border border-slate-200 text-xs font-semibold bg-white text-[#010440]"
                  >
                    <option value="ALL">All Buildings</option>
                    {buildingsForRoomFilter.map((b) => (
                      <option key={b.id} value={b.id}>
                        {b.code} — {b.name}
                        {b.total_floors !== null && b.total_floors !== undefined
                          ? ` (${b.total_floors}F)`
                          : ""}
                      </option>
                    ))}
                  </select>
                  <select
                    value={roomFloorFilter}
                    onChange={(e) => {
                      setRoomFloorFilter(e.target.value);
                      resetTabPage("rooms");
                    }}
                    className="px-2.5 py-1.5 rounded-lg border border-slate-200 text-xs font-semibold bg-white text-[#010440]"
                  >
                    <option value="ALL">
                      All Floors ({floorOptionsForRoomFilter.length})
                    </option>
                    {floorOptionsForRoomFilter.map((opt) => (
                      <option key={opt.label} value={opt.label}>
                        {opt.label}
                        {opt.count !== undefined ? ` (${opt.count} rooms)` : ""}
                      </option>
                    ))}
                  </select>
                </div>

                {filteredRooms.length === 0 ? (
                  <div className="p-8 text-center text-xs text-slate-600">
                    No rooms match filter. Click &ldquo;Add Room&rdquo; to create one.
                  </div>
                ) : (
                  <div className="overflow-x-auto ocs-scroll">
                    <table className="w-full min-w-[600px] lg:min-w-0 text-left text-xs tabular-nums">
                      <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                        <tr>
                          <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Room No.</th>
                          <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Building &amp; Campus</th>
                          <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Floor</th>
                          <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Type</th>
                          <th scope="col" className="px-3 py-2.5 text-center whitespace-nowrap">Slots</th>
                          <th scope="col" className="px-3 py-2.5 text-center whitespace-nowrap">Status</th>
                          <th scope="col" className="px-3 py-2.5 text-right whitespace-nowrap">Actions</th>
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
                              <td className="px-3 py-2.5 whitespace-nowrap">
                                <div className="font-bold text-[#010440]">{r.room_no}</div>
                                <div className="text-[11px] text-slate-600">
                                  {r.capacity ? `Cap ${r.capacity}` : "Cap N/A"}
                                </div>
                              </td>
                              <td className="px-3 py-2.5 whitespace-nowrap">
                                <div className="font-semibold text-[#010440]">
                                  {r.building_code || r.building_id}
                                </div>
                                <div className="text-[11px] text-slate-600">
                                  {r.campus_code || r.campus_id}
                                </div>
                              </td>
                              <td className="px-3 py-2.5 whitespace-nowrap">
                                <span className="inline-flex px-2 py-0.5 rounded-lg bg-[#99A637]/20 text-[#495113] text-[10px] font-bold">
                                  {r.floor_label}
                                </span>
                              </td>
                              <td className="px-3 py-2.5 whitespace-nowrap">
                                <div className="font-semibold text-[#010440]">
                                  {roomTypeMetaByCode.get(r.room_type)?.name || r.room_type}
                                </div>
                                <div className="text-[10px] font-mono text-slate-600">
                                  {r.room_type}
                                  {roomTypeMetaByCode.get(r.room_type)
                                    ? roomTypeMetaByCode.get(r.room_type)!.is_exclusive
                                      ? " · Exclusive"
                                      : " · Shared"
                                    : ""}
                                </div>
                              </td>
                              <td className="px-3 py-2.5 text-center font-semibold text-[#010440]">
                                {r.slots_count ?? 0}
                              </td>
                              <td className="px-3 py-2.5 text-center">
                                <span
                                  className={`inline-flex px-2 py-0.5 rounded-lg border text-[10px] font-bold ${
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
                                    className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-[#010440] text-[11px] font-semibold btn-tactile"
                                  >
                                    <Pencil className="w-3 h-3" />
                                    Edit
                                  </button>
                                  <button
                                    type="button"
                                    onClick={() => void handleToggleRoom(r)}
                                    className={`inline-flex items-center gap-1 px-2 py-1 rounded-lg border text-[11px] font-semibold btn-tactile ${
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
                                    className="p-1.5 rounded-lg border border-rose-200 hover:border-rose-400 bg-white text-rose-700 btn-tactile"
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

            {/* TAB 4B: ROOM TYPES */}
            {activeTab === "room_types" && (
              <div className="card-clean rounded-xl overflow-hidden bg-white">
                <div className="px-4 py-3 border-b border-slate-200 bg-[#F6F8FA] flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                  <div className="text-xs font-semibold text-[#010440]">
                    Categories for physical rooms (Class, Recording, SMTP, AJC, TPF, Custom).{" "}
                    <span className="text-slate-600 font-normal">
                      Exclusive categories block room time-overlap clashes in OCS.
                    </span>
                  </div>
                  <div className="relative sm:w-64">
                    <Search className="w-3.5 h-3.5 text-[#4B71BF] absolute left-2.5 top-2.5" />
                    <input
                      type="text"
                      value={rtSearch}
                      onChange={(e) => setRtSearch(e.target.value)}
                      placeholder="Search room type..."
                      className="w-full pl-8 pr-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white focus:outline-none"
                    />
                  </div>
                </div>

                {roomTypesList.length === 0 ? (
                  <div className="p-8 text-center text-xs text-slate-600">
                    No room types found. Click &ldquo;Add Room Type&rdquo; to create one.
                  </div>
                ) : (
                  <div className="overflow-x-auto ocs-scroll">
                    <table className="w-full min-w-[600px] lg:min-w-0 text-left text-xs tabular-nums">
                      <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                        <tr>
                          <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Display Name &amp; Code</th>
                          <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Purpose</th>
                          <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Clash Behavior</th>
                          <th scope="col" className="px-3 py-2.5 text-center whitespace-nowrap">Rooms</th>
                          <th scope="col" className="px-3 py-2.5 text-center whitespace-nowrap">Status</th>
                          <th scope="col" className="px-3 py-2.5 text-right whitespace-nowrap">Actions</th>
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-[#CCD3D9]/60">
                        {roomTypesList.map((rt) => {
                          const isActive = rt.is_active !== false;
                          return (
                            <tr
                              key={rt.id}
                              className={isActive ? "hover:bg-[#F6F8FA]" : "bg-[#F6F8FA] opacity-75"}
                            >
                              <td className="px-3 py-2.5 whitespace-nowrap">
                                <div className="font-bold text-[#010440]">{rt.name}</div>
                                <div className="text-[10px] font-mono text-slate-600">
                                  {rt.code}
                                  {rt.is_system ? " · Core" : " · Custom"}
                                </div>
                              </td>
                              <td className="px-3 py-2.5">
                                <div className="max-w-[300px] text-[11px] text-slate-700 line-clamp-2">
                                  {rt.description || "—"}
                                </div>
                              </td>
                              <td className="px-3 py-2.5 whitespace-nowrap">
                                <span
                                  className={`inline-flex px-2 py-0.5 rounded-lg border text-[10px] font-bold ${
                                    rt.is_exclusive
                                      ? "bg-[#3B4FBF]/10 border-[#3B4FBF]/30 text-[#010440]"
                                      : "bg-[#F6F8FA] border-slate-200 text-slate-700"
                                  }`}
                                >
                                  {rt.is_exclusive
                                    ? "Exclusive (Blocks Overlaps)"
                                    : "Shared (Parallel Allowed)"}
                                </span>
                              </td>
                              <td className="px-3 py-2.5 text-center font-semibold text-[#010440]">
                                {rt.rooms_count ?? 0}
                              </td>
                              <td className="px-3 py-2.5 text-center whitespace-nowrap">
                                <span
                                  className={`inline-flex px-2 py-0.5 rounded-lg border text-[10px] font-bold ${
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
                                    onClick={() => startEditRoomType(rt)}
                                    className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-[#010440] text-[11px] font-semibold btn-tactile"
                                  >
                                    <Pencil className="w-3 h-3" />
                                    Edit
                                  </button>
                                  <button
                                    type="button"
                                    onClick={() => handleToggleRoomType(rt)}
                                    className={`inline-flex items-center gap-1 px-2 py-1 rounded-lg border text-[11px] font-semibold btn-tactile ${
                                      isActive
                                        ? "bg-rose-50 hover:bg-rose-100 border-rose-200 text-rose-800"
                                        : "bg-[#99A637]/20 hover:bg-[#99A637]/35 border-[#99A637] text-[#010440]"
                                    }`}
                                  >
                                    {isActive ? <Ban className="w-3 h-3" /> : <Check className="w-3 h-3" />}
                                    {isActive ? "Deactivate" : "Activate"}
                                  </button>
                                  {!rt.is_system && (
                                    <button
                                      type="button"
                                      onClick={() => handleDeleteRoomType(rt)}
                                      className="p-1.5 rounded-lg border border-rose-200 hover:border-rose-400 bg-white text-rose-700 btn-tactile"
                                      title="Archive (if linked) or delete room type"
                                    >
                                      <Trash2 className="w-3.5 h-3.5" />
                                    </button>
                                  )}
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

            {/* TAB 4C: TASK TYPES (Super Admin) */}
            {activeTab === "task_types" && (
              <div className="card-clean rounded-xl overflow-hidden bg-white">
                <div className="px-4 py-3 border-b border-slate-200 bg-[#F6F8FA] flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                  <div className="text-xs font-semibold text-[#010440]">
                    Scheduling activities (Class, Recording, SMTP, AJC, TPF, Doubt Clearing, Custom).{" "}
                    <span className="text-slate-600 font-normal">
                      Room Types classify physical spaces; Task Types appear in OCS Grid &amp; Faculty DPR dropdowns.
                    </span>
                  </div>
                  <div className="relative sm:w-64">
                    <Search className="w-3.5 h-3.5 text-[#4B71BF] absolute left-2.5 top-2.5" />
                    <input
                      type="text"
                      value={ttSearch}
                      onChange={(e) => setTtSearch(e.target.value)}
                      placeholder="Search task type..."
                      className="w-full pl-8 pr-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white focus:outline-none"
                    />
                  </div>
                </div>

                {taskTypesList.length === 0 ? (
                  <div className="p-8 text-center text-xs text-slate-600">
                    No task types found. Click &ldquo;Add Task Type&rdquo; to create one.
                  </div>
                ) : (
                  <div className="overflow-x-auto ocs-scroll">
                    <table className="w-full min-w-[620px] lg:min-w-0 text-left text-xs tabular-nums">
                      <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                        <tr>
                          <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Task Name &amp; Code</th>
                          <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Purpose</th>
                          <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Dropdown Scope</th>
                          <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Duty &amp; Clash Rules</th>
                          <th scope="col" className="px-3 py-2.5 text-center whitespace-nowrap">Used</th>
                          <th scope="col" className="px-3 py-2.5 text-center whitespace-nowrap">Status</th>
                          <th scope="col" className="px-3 py-2.5 text-right whitespace-nowrap">Actions</th>
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-[#CCD3D9]/60">
                        {taskTypesList.map((tt) => {
                          const isActive = tt.is_active !== false;
                          const colorTokens = resolveTaskColorTokens(tt.code, tt.color);
                          return (
                            <tr
                              key={tt.id}
                              className={isActive ? "hover:bg-[#F6F8FA]" : "bg-[#F6F8FA] opacity-75"}
                            >
                              <td className="px-3 py-2.5 whitespace-nowrap">
                                <div className="flex items-center gap-2">
                                  <span
                                    className="w-4 h-4 rounded-md border shrink-0"
                                    style={{
                                      backgroundColor: colorTokens.cardBg,
                                      borderColor: colorTokens.cardBorder,
                                    }}
                                    title={`Card Lite Color: ${colorTokens.hex}`}
                                  />
                                  <div>
                                    <div className="font-bold text-[#010440]">{tt.name}</div>
                                    <div className="text-[10px] font-mono text-slate-600">
                                      {tt.code}
                                      {tt.is_system ? " · Core" : " · Custom"}
                                    </div>
                                  </div>
                                </div>
                              </td>
                              <td className="px-3 py-2.5">
                                <div className="max-w-[260px] text-[11px] text-slate-700 line-clamp-2">
                                  {tt.description || "—"}
                                </div>
                              </td>
                              <td className="px-3 py-2.5 whitespace-nowrap">
                                <span className="inline-flex px-2 py-0.5 rounded-lg border bg-[#3B4FBF]/10 border-[#3B4FBF]/30 text-[#010440] text-[10px] font-bold">
                                  {tt.scope === "ALL"
                                    ? "OCS & DPR (All)"
                                    : tt.scope === "OCS"
                                      ? "OCS Grid Only"
                                      : "DPR Duty Only"}
                                </span>
                              </td>
                              <td className="px-3 py-2.5 whitespace-nowrap">
                                <div className="flex flex-wrap gap-1 text-[10px] font-semibold">
                                  <span
                                    className={`px-1.5 py-0.5 rounded border ${
                                      tt.counts_toward_duty_hours
                                        ? "bg-[#99A637]/15 border-[#99A637]/50 text-[#010440]"
                                        : "bg-slate-100 border-slate-200 text-slate-700"
                                    }`}
                                  >
                                    {tt.counts_toward_duty_hours ? "Duty Hours" : "Excluded"}
                                  </span>
                                  <span className="px-1.5 py-0.5 rounded border bg-[#F6F8FA] border-slate-200 text-slate-700">
                                    {tt.occupies_room ? "Room Lock" : "No Room"}
                                  </span>
                                  {tt.is_batch_conflict_eligible && (
                                    <span className="px-1.5 py-0.5 rounded border bg-amber-50 border-amber-200 text-amber-900">
                                      Batch Clash
                                    </span>
                                  )}
                                  <span className="px-1.5 py-0.5 rounded border bg-white border-slate-200 font-mono text-slate-600">
                                    P{tt.priority_rank}
                                  </span>
                                </div>
                              </td>
                              <td className="px-3 py-2.5 text-center font-semibold text-[#010440] whitespace-nowrap">
                                <div>{tt.usage_count ?? 0}</div>
                                {(tt.slots_count || tt.dpr_tasks_count) ? (
                                  <div className="text-[10px] font-normal text-slate-600">
                                    OCS {tt.slots_count ?? 0} · DPR {tt.dpr_tasks_count ?? 0}
                                  </div>
                                ) : null}
                              </td>
                              <td className="px-3 py-2.5 text-center whitespace-nowrap">
                                <span
                                  className={`inline-flex px-2 py-0.5 rounded-lg border text-[10px] font-bold ${
                                    isActive
                                      ? "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                                      : "bg-rose-50 border-rose-300 text-rose-800"
                                  }`}
                                >
                                  {isActive ? "ACTIVE" : "ARCHIVED"}
                                </span>
                              </td>
                              <td className="px-3 py-2.5 text-right whitespace-nowrap">
                                {isSuperAdmin ? (
                                  <div className="inline-flex items-center gap-1.5">
                                    <button
                                      type="button"
                                      onClick={() => startEditTaskType(tt)}
                                      className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-[#010440] text-[11px] font-semibold btn-tactile"
                                    >
                                      <Pencil className="w-3 h-3" />
                                      Edit
                                    </button>
                                    <button
                                      type="button"
                                      onClick={() => handleToggleTaskType(tt)}
                                      className={`inline-flex items-center gap-1 px-2 py-1 rounded-lg border text-[11px] font-semibold btn-tactile ${
                                        isActive
                                          ? "bg-rose-50 hover:bg-rose-100 border-rose-200 text-rose-800"
                                          : "bg-[#99A637]/20 hover:bg-[#99A637]/35 border-[#99A637] text-[#010440]"
                                      }`}
                                    >
                                      {isActive ? <Ban className="w-3 h-3" /> : <Check className="w-3 h-3" />}
                                      {isActive ? "Deactivate" : "Activate"}
                                    </button>
                                    {!tt.is_system && (
                                      <button
                                        type="button"
                                        onClick={() => handleDeleteTaskType(tt)}
                                        className="p-1.5 rounded-lg border border-rose-200 hover:border-rose-400 bg-white text-rose-700 btn-tactile"
                                        title="Archive (if used) or delete custom task type"
                                      >
                                        <Trash2 className="w-3.5 h-3.5" />
                                      </button>
                                    )}
                                  </div>
                                ) : (
                                  <span className="text-[11px] text-slate-500">Super Admin only</span>
                                )}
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
              <div className="card-clean rounded-xl overflow-hidden bg-white">
                <div className="px-4 py-3 border-b border-slate-200 bg-[#F6F8FA] grid grid-cols-1 sm:grid-cols-3 gap-2">
                  <div className="relative">
                    <Search className="w-3.5 h-3.5 text-[#4B71BF] absolute left-2.5 top-2.5" />
                    <input
                      type="text"
                      value={batchSearch}
                      onChange={(e) => {
                        setBatchSearch(e.target.value);
                        resetTabPage("batches");
                      }}
                      placeholder="Search batch, code or label..."
                      className="w-full pl-8 pr-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white focus:outline-none"
                    />
                  </div>
                  <select
                    value={batchCampusFilter}
                    onChange={(e) => {
                      setBatchCampusFilter(e.target.value);
                      setBatchDivisionFilter("ALL");
                      resetTabPage("batches");
                    }}
                    className="px-2.5 py-1.5 rounded-lg border border-slate-200 text-xs font-semibold bg-white text-[#010440]"
                  >
                    <option value="ALL">All Campuses</option>
                    {lookupCampuses.map((c) => (
                      <option key={c.id} value={c.id}>
                        {c.code} — {c.name}
                      </option>
                    ))}
                  </select>
                  <select
                    value={batchDivisionFilter}
                    onChange={(e) => {
                      setBatchDivisionFilter(e.target.value);
                      resetTabPage("batches");
                    }}
                    className="px-2.5 py-1.5 rounded-lg border border-slate-200 text-xs font-semibold bg-white text-[#010440]"
                  >
                    <option value="ALL">All OCS Divisions</option>
                    {(batchCampusFilter === "ALL"
                      ? lookupDivisions
                      : lookupDivisions.filter(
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
                  <div className="p-8 text-center text-xs text-slate-600">
                    No batches match filter. Click &ldquo;Add Batch&rdquo; to create one.
                  </div>
                ) : (
                  <div className="overflow-x-auto ocs-scroll">
                    <table className="w-full min-w-[620px] lg:min-w-0 text-left text-xs tabular-nums">
                      <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                        <tr>
                          <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Batch &amp; Code</th>
                          <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Campus / OCS Division</th>
                          <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Class Label</th>
                          <th scope="col" className="px-3 py-2.5 text-center whitespace-nowrap">Slots</th>
                          <th scope="col" className="px-3 py-2.5 text-center whitespace-nowrap">Status</th>
                          <th scope="col" className="px-3 py-2.5 text-right whitespace-nowrap">Actions</th>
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
                                <div className="max-w-[260px]">
                                  <div className="font-bold text-[#010440] truncate">{b.name}</div>
                                  <div className="text-[11px] font-mono text-slate-600 truncate">{b.code}</div>
                                </div>
                              </td>
                              <td className="px-3 py-2.5">
                                <div className="max-w-[240px]">
                                  <div className="font-semibold text-[#010440] truncate">
                                    {b.ocs_division_name || "Unassigned Division"}
                                  </div>
                                  <div className="text-[11px] text-slate-600 truncate">
                                    Campus: {b.campus_code || b.campus_id}
                                  </div>
                                </div>
                              </td>
                              <td className="px-3 py-2.5 whitespace-nowrap">
                                <span className="inline-flex px-2 py-0.5 rounded-lg bg-[#99A637]/20 text-[#495113] text-[10px] font-bold">
                                  {b.short_class_label}
                                </span>
                              </td>
                              <td className="px-3 py-2.5 text-center font-semibold text-[#010440]">
                                {b.slots_count ?? 0}
                              </td>
                              <td className="px-3 py-2.5 text-center">
                                <span
                                  className={`inline-flex px-2 py-0.5 rounded-lg border text-[10px] font-bold ${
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
                                    className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-[#010440] text-[11px] font-semibold btn-tactile"
                                  >
                                    <Pencil className="w-3 h-3" />
                                    Edit
                                  </button>
                                  <button
                                    type="button"
                                    onClick={() => void handleToggleBatch(b)}
                                    className={`inline-flex items-center gap-1 px-2 py-1 rounded-lg border text-[11px] font-semibold btn-tactile ${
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
                                    className="p-1.5 rounded-lg border border-rose-200 hover:border-rose-400 bg-white text-rose-700 btn-tactile"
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

            {tabMeta[activeTab] && tabMeta[activeTab]!.total > 0 && (
              <div className="card-clean rounded-xl overflow-hidden bg-white">
                <PaginationFooter
                  page={tabMeta[activeTab]!.current_page}
                  lastPage={tabMeta[activeTab]!.last_page}
                  total={tabMeta[activeTab]!.total}
                  perPage={tabMeta[activeTab]!.per_page}
                  itemLabel={activeTab}
                  busy={loading}
                  onPageChange={(nextPage) =>
                    setTabPage((prev) => ({ ...prev, [activeTab]: nextPage }))
                  }
                />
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
            <div role="alert" className="p-3 rounded-lg bg-rose-50 border border-rose-200 text-xs font-semibold text-rose-800">
              {drawerErr}
            </div>
          )}

          {activeTab === "campuses" && (
            <form onSubmit={handleSaveCampus} className="card-clean rounded-xl p-4 bg-white space-y-3">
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

              <div className="p-3 rounded-lg bg-[#F6F8FA] border border-slate-200 space-y-2.5">
                <div className="text-[11px] font-bold uppercase tracking-wide text-[#4B71BF]">
                  Notice Letterhead &amp; Wing Academic Head Contact (Footer / PDF)
                </div>
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                  <div>
                    <label className={labelCls}>Academic Head Name (Wing)</label>
                    <input
                      type="text"
                      value={campusAhName}
                      onChange={(e) => setCampusAhName(e.target.value)}
                      placeholder="e.g. Mr. Neeraj Agrawal"
                      className={inputCls}
                    />
                  </div>
                  <div>
                    <label className={labelCls}>Academic Head Phone (Footer Contact)</label>
                    <input
                      type="text"
                      value={campusAhPhone}
                      onChange={(e) => setCampusAhPhone(e.target.value)}
                      placeholder="e.g. 9900523367"
                      className={`${inputCls} font-mono`}
                    />
                  </div>
                </div>
                <div>
                  <label className={labelCls}>Wing Address / Location Line</label>
                  <input
                    type="text"
                    value={campusWingAddress}
                    onChange={(e) => setCampusWingAddress(e.target.value)}
                    placeholder="e.g. Palwas Road, Sikar (Rajasthan)"
                    className={inputCls}
                  />
                </div>
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                  <div>
                    <label className={labelCls}>Wing Email</label>
                    <input
                      type="text"
                      value={campusWingEmail}
                      onChange={(e) => setCampusWingEmail(e.target.value)}
                      placeholder="pcpsikar@gmail.com"
                      className={inputCls}
                    />
                  </div>
                  <div>
                    <label className={labelCls}>Wing Website</label>
                    <input
                      type="text"
                      value={campusWingWebsite}
                      onChange={(e) => setCampusWingWebsite(e.target.value)}
                      placeholder="www.pcpsikar.com"
                      className={inputCls}
                    />
                  </div>
                </div>
              </div>

              <button
                type="submit"
                disabled={campusSaving}
                className="w-full py-2.5 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] !text-white text-xs font-semibold inline-flex items-center justify-center gap-1.5 btn-tactile disabled:opacity-60"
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
            <form onSubmit={handleSaveDivision} className="card-clean rounded-xl p-4 bg-white space-y-3">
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
                className="w-full py-2.5 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] !text-white text-xs font-semibold inline-flex items-center justify-center gap-1.5 btn-tactile disabled:opacity-60"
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
            <form onSubmit={handleSaveBuilding} className="card-clean rounded-xl p-4 bg-white space-y-3">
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

              <div className="grid grid-cols-3 gap-3 items-end">
                <div>
                  <label className={labelCls}>Above-Ground Floors</label>
                  <input
                    type="number"
                    min={0}
                    max={30}
                    value={bldTotalFloors}
                    onChange={(e) => setBldTotalFloors(e.target.value)}
                    placeholder="e.g. 4"
                    className={inputCls}
                  />
                </div>
                <label className="flex items-center gap-1.5 text-xs font-semibold text-[#010440] pb-2">
                  <input
                    type="checkbox"
                    checked={bldIncludeGround}
                    onChange={(e) => setBldIncludeGround(e.target.checked)}
                    className="rounded border-slate-300 text-[#3B4FBF]"
                  />
                  Ground Floor
                </label>
                <label className="flex items-center gap-1.5 text-xs font-semibold text-[#010440] pb-2">
                  <input
                    type="checkbox"
                    checked={bldIncludeBasement}
                    onChange={(e) => setBldIncludeBasement(e.target.checked)}
                    className="rounded border-slate-300 text-[#3B4FBF]"
                  />
                  Basement
                </label>
              </div>

              <div className="p-2.5 rounded-lg bg-[#F6F8FA] border border-slate-200 space-y-1.5">
                <div className="text-[10px] font-bold uppercase text-[#4B71BF]">
                  Configured Building Floors Preview (
                  {previewBuildingFloorLabels(bldTotalFloors, bldIncludeGround, bldIncludeBasement).length}
                  )
                </div>
                <div className="flex flex-wrap gap-1">
                  {previewBuildingFloorLabels(
                    bldTotalFloors,
                    bldIncludeGround,
                    bldIncludeBasement
                  ).map((fl) => (
                    <span
                      key={fl}
                      className="px-2 py-0.5 rounded-lg bg-white border border-slate-200 text-[10px] font-semibold text-[#010440]"
                    >
                      {fl}
                    </span>
                  ))}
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
                className="w-full py-2.5 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] !text-white text-xs font-semibold inline-flex items-center justify-center gap-1.5 btn-tactile disabled:opacity-60"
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
            <form onSubmit={handleSaveRoom} className="card-clean rounded-xl p-4 bg-white space-y-3">
              <div>
                <label className={labelCls}>Campus / Wing *</label>
                <select
                  value={roomCampusId}
                  onChange={(e) => {
                    const cId = e.target.value;
                    setRoomCampusId(cId);
                    const firstBld = lookupBuildings.find((b) => String(b.campus_id) === cId);
                    setRoomBuildingId(firstBld ? String(firstBld.id) : "");
                    if (firstBld?.floor_options?.length) {
                      setRoomFloorLabel(firstBld.floor_options[0]);
                    }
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
                  onChange={(e) => {
                    const nextBldId = e.target.value;
                    setRoomBuildingId(nextBldId);
                    const bObj = lookupBuildings.find((b) => String(b.id) === nextBldId);
                    if (bObj?.floor_options?.length && !bObj.floor_options.includes(roomFloorLabel)) {
                      setRoomFloorLabel(bObj.floor_options[0]);
                    }
                  }}
                  className={selectCls}
                  required
                >
                  <option value="">Select Building...</option>
                  {buildingsForRoomForm.map((b) => (
                    <option key={b.id} value={b.id}>
                      {b.code} — {b.name}
                      {b.total_floors !== null && b.total_floors !== undefined
                        ? ` (${b.total_floors} Floors)`
                        : ""}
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
                    {Array.from(
                      new Set([
                        ...floorOptionsForRoomForm,
                        ...(roomFloorLabel ? [roomFloorLabel] : []),
                      ])
                    ).map((fl) => (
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
                    {lookupRoomTypes
                      .filter((rt) => rt.is_active || rt.code === roomType)
                      .map((rt) => (
                        <option key={rt.code} value={rt.code}>
                          {rt.name} ({rt.code}){rt.is_exclusive ? " · Exclusive" : ""}
                        </option>
                      ))}
                    {lookupRoomTypes.length === 0 && (
                      <option value={roomType}>{roomType}</option>
                    )}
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
                className="w-full py-2.5 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] !text-white text-xs font-semibold inline-flex items-center justify-center gap-1.5 btn-tactile disabled:opacity-60"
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

          {activeTab === "room_types" && (
            <form onSubmit={handleSaveRoomType} className="card-clean rounded-xl p-4 bg-white space-y-3">
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>Category Code *</label>
                  <input
                    type="text"
                    value={rtCode}
                    disabled={Boolean(
                      rtEditingId && roomTypesList.find((x) => x.id === rtEditingId)?.is_system
                    )}
                    onChange={(e) =>
                      setRtCode(e.target.value.toUpperCase().replace(/[^A-Z0-9_]+/g, "_"))
                    }
                    placeholder="e.g. LAB or TEST_HALL"
                    className={`${inputCls} font-mono uppercase disabled:bg-[#F6F8FA]`}
                    required
                  />
                </div>
                <div>
                  <label className={labelCls}>Display Name *</label>
                  <input
                    type="text"
                    value={rtName}
                    onChange={(e) => setRtName(e.target.value)}
                    placeholder="e.g. Lab Room"
                    className={inputCls}
                    required
                  />
                </div>
              </div>

              <div>
                <label className={labelCls}>Purpose / Notes</label>
                <input
                  type="text"
                  value={rtDescription}
                  onChange={(e) => setRtDescription(e.target.value)}
                  placeholder="Optional note explaining how this room category is used"
                  className={inputCls}
                />
              </div>

              <div className="grid grid-cols-2 gap-3 items-center">
                <div>
                  <label className={labelCls}>Sort Order</label>
                  <input
                    type="number"
                    min={0}
                    max={999}
                    value={rtSortOrder}
                    onChange={(e) => setRtSortOrder(e.target.value)}
                    className={inputCls}
                  />
                </div>
                <label className="flex items-center gap-2 text-xs font-semibold text-[#010440] pt-4">
                  <input
                    type="checkbox"
                    checked={rtIsExclusive}
                    onChange={(e) => setRtIsExclusive(e.target.checked)}
                    className="rounded border-slate-300 text-[#3B4FBF]"
                  />
                  Exclusive (Block Time Overlaps)
                </label>
              </div>

              <label className="flex items-center gap-2 text-xs font-semibold text-[#010440]">
                <input
                  type="checkbox"
                  checked={rtActive}
                  onChange={(e) => setRtActive(e.target.checked)}
                  className="rounded border-slate-300 text-[#3B4FBF]"
                />
                Active in Room Creation Dropdown
              </label>

              <button
                type="submit"
                disabled={rtSaving}
                className="w-full py-2.5 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] !text-white text-xs font-semibold inline-flex items-center justify-center gap-1.5 btn-tactile disabled:opacity-60"
              >
                <Plus className="w-3.5 h-3.5" />
                {rtSaving
                  ? "Saving..."
                  : rtEditingId
                    ? "Save Room Type"
                    : "Create Room Type"}
              </button>
            </form>
          )}

          {activeTab === "task_types" && (
            <form onSubmit={handleSaveTaskType} className="card-clean rounded-xl p-4 bg-white space-y-3">
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>Task Code *</label>
                  <input
                    type="text"
                    value={ttCode}
                    disabled={Boolean(
                      ttEditingId && taskTypesList.find((x) => x.id === ttEditingId)?.is_system
                    )}
                    onChange={(e) =>
                      setTtCode(e.target.value.toUpperCase().replace(/[^A-Z0-9_]+/g, "_"))
                    }
                    placeholder="e.g. MENTORSHIP"
                    className={`${inputCls} font-mono uppercase disabled:bg-[#F6F8FA]`}
                    required
                  />
                </div>
                <div>
                  <label className={labelCls}>Display Name *</label>
                  <input
                    type="text"
                    value={ttName}
                    onChange={(e) => setTtName(e.target.value)}
                    placeholder="e.g. Mentorship Session"
                    className={inputCls}
                    required
                  />
                </div>
              </div>

              <div>
                <label className={labelCls}>Purpose / Notes</label>
                <input
                  type="text"
                  value={ttDescription}
                  onChange={(e) => setTtDescription(e.target.value)}
                  placeholder="Optional description of how this activity is tracked"
                  className={inputCls}
                />
              </div>

              <div className="grid grid-cols-3 gap-3">
                <div className="col-span-3 sm:col-span-1">
                  <label className={labelCls}>Dropdown Scope</label>
                  <select
                    value={ttScope}
                    onChange={(e) => setTtScope(e.target.value)}
                    className={selectCls}
                  >
                    <option value="ALL">OCS &amp; DPR (All)</option>
                    <option value="OCS">OCS Grid Only</option>
                    <option value="DPR">DPR Duty Only</option>
                  </select>
                </div>
                <div>
                  <label className={labelCls}>Priority (0–100)</label>
                  <input
                    type="number"
                    min={0}
                    max={100}
                    value={ttPriorityRank}
                    onChange={(e) => setTtPriorityRank(e.target.value)}
                    className={inputCls}
                  />
                </div>
                <div>
                  <label className={labelCls}>Sort Order</label>
                  <input
                    type="number"
                    min={0}
                    max={999}
                    value={ttSortOrder}
                    onChange={(e) => setTtSortOrder(e.target.value)}
                    className={inputCls}
                  />
                </div>
              </div>

              <div>
                <div className="flex items-center justify-between mb-1.5">
                  <label className={labelCls + " mb-0"}>Card &amp; Legend Lite Color</label>
                  <span
                    className="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-lg border text-[11px] font-semibold text-[#010440]"
                    style={{
                      backgroundColor: resolveTaskColorTokens(ttCode || "CUSTOM", ttColor).cardBg,
                      borderColor: resolveTaskColorTokens(ttCode || "CUSTOM", ttColor).cardBorder,
                    }}
                  >
                    <span
                      className="w-2.5 h-2.5 rounded-xs border"
                      style={{
                        backgroundColor: resolveTaskColorTokens(ttCode || "CUSTOM", ttColor).swatchBg,
                        borderColor: resolveTaskColorTokens(ttCode || "CUSTOM", ttColor).swatchBorder,
                      }}
                    />
                    {ttName.trim() || "Preview Card"}
                  </span>
                </div>
                <div className="flex flex-wrap items-center gap-1.5 p-2 rounded-lg border border-slate-200 bg-[#F6F8FA]">
                  {TASK_COLOR_PRESETS.map((preset) => {
                    const selected =
                      resolveTaskColorTokens(ttCode || "CUSTOM", ttColor).hex === preset.hex;
                    return (
                      <button
                        key={preset.hex}
                        type="button"
                        onClick={() => setTtColor(preset.hex)}
                        title={preset.label}
                        className={`w-6 h-6 rounded-lg border transition-transform ${
                          selected
                            ? "ring-2 ring-[#3B4FBF] ring-offset-1 scale-105"
                            : "hover:scale-105"
                        }`}
                        style={{
                          backgroundColor: preset.hex,
                          borderColor: preset.border,
                        }}
                      />
                    );
                  })}
                  <label
                    className="ml-auto inline-flex items-center gap-1.5 text-[11px] font-semibold text-[#010440] cursor-pointer"
                    title="Pick any custom color (automatically softened into a light readable tint)"
                  >
                    <input
                      type="color"
                      value={ttColor}
                      onChange={(e) => setTtColor(e.target.value.toUpperCase())}
                      className="w-6 h-6 p-0 border border-slate-300 rounded cursor-pointer bg-white"
                    />
                    <span className="font-mono text-[10px] text-slate-700">{ttColor}</span>
                  </label>
                </div>
              </div>

              <div className="grid grid-cols-1 sm:grid-cols-2 gap-2 pt-1">
                <label className="flex items-center gap-2 text-xs font-semibold text-[#010440]">
                  <input
                    type="checkbox"
                    checked={ttCountsDuty}
                    onChange={(e) => setTtCountsDuty(e.target.checked)}
                    className="rounded border-slate-300 text-[#3B4FBF]"
                  />
                  Counts Toward Duty Hours
                </label>
                <label className="flex items-center gap-2 text-xs font-semibold text-[#010440]">
                  <input
                    type="checkbox"
                    checked={ttOccupiesRoom}
                    onChange={(e) => setTtOccupiesRoom(e.target.checked)}
                    className="rounded border-slate-300 text-[#3B4FBF]"
                  />
                  Occupies Room (Room Clash)
                </label>
                <label className="flex items-center gap-2 text-xs font-semibold text-[#010440]">
                  <input
                    type="checkbox"
                    checked={ttBatchClash}
                    onChange={(e) => setTtBatchClash(e.target.checked)}
                    className="rounded border-slate-300 text-[#3B4FBF]"
                  />
                  Check Batch Overlap Clash
                </label>
                <label className="flex items-center gap-2 text-xs font-semibold text-[#010440]">
                  <input
                    type="checkbox"
                    checked={ttActive}
                    onChange={(e) => setTtActive(e.target.checked)}
                    className="rounded border-slate-300 text-[#3B4FBF]"
                  />
                  Active in Dropdowns
                </label>
              </div>

              <button
                type="submit"
                disabled={ttSaving}
                className="w-full py-2.5 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] !text-white text-xs font-semibold inline-flex items-center justify-center gap-1.5 btn-tactile disabled:opacity-60"
              >
                <Plus className="w-3.5 h-3.5" />
                {ttSaving
                  ? "Saving..."
                  : ttEditingId
                    ? "Save Task Type"
                    : "Create Task Type"}
              </button>
            </form>
          )}

          {activeTab === "batches" && (
            <form onSubmit={handleSaveBatch} className="card-clean rounded-xl p-4 bg-white space-y-3">
              <div>
                <label className={labelCls}>Campus / Wing *</label>
                <select
                  value={batchCampusId}
                  onChange={(e) => {
                    const cId = e.target.value;
                    setBatchCampusId(cId);
                    const firstDiv = lookupDivisions.find((d) => String(d.campus_id) === cId);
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

              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>Coordinator Name (Optional)</label>
                  <input
                    type="text"
                    value={batchCoordinatorName}
                    onChange={(e) => setBatchCoordinatorName(e.target.value)}
                    placeholder="e.g. Mr. R. Sharma"
                    className={inputCls}
                  />
                </div>
                <div>
                  <label className={labelCls}>Coordinator Phone (Optional)</label>
                  <input
                    type="tel"
                    value={batchCoordinatorPhone}
                    onChange={(e) => setBatchCoordinatorPhone(e.target.value)}
                    placeholder="e.g. 98290XXXXX"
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
                className="w-full py-2.5 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] !text-white text-xs font-semibold inline-flex items-center justify-center gap-1.5 btn-tactile disabled:opacity-60"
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

          <div className="p-3 rounded-lg bg-white border border-slate-200 text-[11px] text-slate-700">
            <strong className="text-[#010440]">Historical Data Protection:</strong>{" "}
            Deactivating or archiving any Campus, Division, Building, Room, or Batch stops new assignments while preserving 100% of past timetables, DPRs, floor logs, and reports.
          </div>
        </div>
      </SideDrawer>

      <ConfirmActionModal
        open={confirmState.open}
        title={confirmState.title}
        description={confirmState.description}
        details={confirmState.details}
        safetyNote={confirmState.safetyNote}
        confirmLabel={confirmState.confirmLabel}
        tone={confirmState.tone}
        busy={confirmState.busy}
        otpVerification={confirmState.otpVerification ?? null}
        onCancel={() => setConfirmState(EMPTY_CONFIRM)}
        onConfirm={async (otpProof) => {
          if (!confirmState.action) return;
          setConfirmState((prev) => ({ ...prev, busy: true }));
          try {
            await confirmState.action(otpProof);
            setConfirmState(EMPTY_CONFIRM);
          } catch (err) {
            setConfirmState((prev) => ({ ...prev, busy: false }));
            throw err;
          }
        }}
      />
    </AppShell>
  );
}
