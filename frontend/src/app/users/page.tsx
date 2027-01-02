"use client";

import { useCallback, useEffect, useState } from "react";
import {
  Edit3,
  Plus,
  Search,
  Shield,
  ShieldCheck,
  Trash2,
  UserCheck,
  UserPlus,
  Users,
  UserX,
} from "lucide-react";
import { AppShell } from "@/components/AppShell";
import { InfoHint } from "@/components/InfoHint";
import {
  type ActionOtpProof,
  type ActionOtpSpec,
  ConfirmActionModal,
} from "@/components/ConfirmActionModal";
import { LoadingState } from "@/components/LoadingState";
import { PaginationFooter } from "@/components/PaginationFooter";
import { SideDrawer } from "@/components/SideDrawer";
import { buildOtpHeaders, withOtpBody } from "@/lib/actionOtp";
import { ApiError, apiRequest } from "@/lib/api";
import { useAuthGuard } from "@/lib/useAuthGuard";
import type {
  AssignedRoomSummary,
  Campus,
  ManagedUserItem,
  PermissionMeta,
  UserRole,
} from "@/lib/types";

interface AdminUsersResponse {
  users: ManagedUserItem[];
  meta?: {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    paginated?: boolean;
  };
  permission_catalog: PermissionMeta[];
  role_defaults: Record<string, string[]>;
  roles: Array<{ value: UserRole; label: string }>;
  campuses: Campus[];
  buildings?: Array<{
    id: number;
    campus_id: number;
    campus_code?: string | null;
    code: string;
    name: string;
  }>;
  floor_options?: string[];
  rooms?: AssignedRoomSummary[];
  unlinked_faculty: Array<{
    id: number;
    faculty_code: string;
    emp_code: string | null;
    name: string;
    subject: string | null;
    home_campus_id: number | null;
  }>;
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

export default function UsersAccessControlPage() {
  const { user, loading } = useAuthGuard({ permissions: ["user_access_management"] });
  const [payload, setPayload] = useState<AdminUsersResponse | null>(null);
  const [busy, setBusy] = useState(true);
  const [search, setSearch] = useState("");
  const [roleFilter, setRoleFilter] = useState<string>("ALL");
  const [campusFilter, setCampusFilter] = useState<string>("");
  const [statusFilter, setStatusFilter] = useState<"ALL" | "ACTIVE" | "INACTIVE">("ALL");
  const [page, setPage] = useState(1);
  const [banner, setBanner] = useState<{ type: "ok" | "err"; text: string } | null>(null);
  const [confirmState, setConfirmState] = useState<PendingConfirmState>(EMPTY_CONFIRM);

  // Side Drawer for Create / Edit User & Permissions
  const [drawerOpen, setDrawerOpen] = useState(false);
  const [editingUser, setEditingUser] = useState<ManagedUserItem | null>(null);
  const [formName, setFormName] = useState("");
  const [formEmail, setFormEmail] = useState("");
  const [formPhone, setFormPhone] = useState("");
  const [formPassword, setFormPassword] = useState("");
  const [formRole, setFormRole] = useState<UserRole>("TEACHER");
  const [formCampusId, setFormCampusId] = useState<string>("");
  const [formBuildingIds, setFormBuildingIds] = useState<number[]>([]);
  const [formAssignedFloors, setFormAssignedFloors] = useState<string[]>([]);
  const [formRoomIds, setFormRoomIds] = useState<number[]>([]);
  const [roomSearch, setRoomSearch] = useState("");
  const [roomTypeFilter, setRoomTypeFilter] = useState<string>("ALL");
  const [formEmpCode, setFormEmpCode] = useState("");
  const [formDept, setFormDept] = useState("");
  const [formDesig, setFormDesig] = useState("");
  const [formIsActive, setFormIsActive] = useState(true);
  const [formIsSuperAdmin, setFormIsSuperAdmin] = useState(false);
  const [useRoleDefaults, setUseRoleDefaults] = useState(true);
  const [selectedPerms, setSelectedPerms] = useState<string[]>([]);
  const [linkFacultyId, setLinkFacultyId] = useState<string>("");
  const [createFacultyCode, setCreateFacultyCode] = useState("");
  const [facultySubject, setFacultySubject] = useState("");
  const [formFacVisibilityMode, setFormFacVisibilityMode] = useState<"GLOBAL" | "WING_SCOPED">("WING_SCOPED");
  const [formFacVisibleCampusIds, setFormFacVisibleCampusIds] = useState<number[]>([]);
  const [saving, setSaving] = useState(false);
  const [formErr, setFormErr] = useState<string | null>(null);

  const loadUsers = useCallback(async () => {
    setBusy(true);
    try {
      const qs = new URLSearchParams();
      qs.set("page", String(page));
      qs.set("per_page", "20");
      if (roleFilter !== "ALL") qs.set("role", roleFilter);
      if (campusFilter) qs.set("campus_id", campusFilter);
      if (statusFilter !== "ALL") qs.set("status", statusFilter);
      if (search.trim()) qs.set("search", search.trim());
      const res = await apiRequest<{ success: boolean; data: AdminUsersResponse }>(
        `/admin/users?${qs.toString()}`
      );
      setPayload(res.data);
      const resPage = res.data?.meta?.current_page;
      if (resPage && resPage !== page) {
        setPage(resPage);
      }
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to load users list.",
      });
    } finally {
      setBusy(false);
    }
  }, [page, roleFilter, campusFilter, statusFilter, search]);

  useEffect(() => {
    if (!user) return;
    const t = setTimeout(() => {
      void loadUsers();
    }, 150);
    return () => clearTimeout(t);
  }, [user, loadUsers]);

  function openCreateDrawer() {
    setEditingUser(null);
    setFormName("");
    setFormEmail("");
    setFormPhone("");
    setFormPassword("");
    setFormRole("TEACHER");
    setFormCampusId(payload?.campuses[0] ? String(payload.campuses[0].id) : "");
    setFormBuildingIds([]);
    setFormAssignedFloors([]);
    setFormRoomIds([]);
    setRoomSearch("");
    setRoomTypeFilter("ALL");
    setFormEmpCode("");
    setFormDept("");
    setFormDesig("");
    setFormIsActive(true);
    setFormIsSuperAdmin(false);
    setUseRoleDefaults(true);
    setSelectedPerms(payload?.role_defaults?.TEACHER || []);
    setLinkFacultyId("");
    setCreateFacultyCode("");
    setFacultySubject("");
    setFormFacVisibilityMode(payload?.campuses[0] ? "WING_SCOPED" : "GLOBAL");
    setFormFacVisibleCampusIds(payload?.campuses[0] ? [payload.campuses[0].id] : []);
    setFormErr(null);
    setDrawerOpen(true);
  }

  function openEditDrawer(u: ManagedUserItem) {
    setEditingUser(u);
    setFormName(u.name);
    setFormEmail(u.email);
    setFormPhone(u.phone || "");
    setFormPassword("");
    setFormRole(u.role);
    setFormCampusId(u.campus ? String(u.campus.id) : "");
    setFormBuildingIds(
      u.assigned_building_ids ||
        (u.assigned_buildings ? u.assigned_buildings.map((b) => b.id) : []) ||
        (u.assigned_building ? [u.assigned_building.id] : [])
    );
    setFormAssignedFloors(
      u.assigned_floors && u.assigned_floors.length > 0
        ? u.assigned_floors
        : u.assigned_floor
          ? [u.assigned_floor]
          : []
    );
    setFormRoomIds(
      u.assigned_room_ids || (u.assigned_rooms ? u.assigned_rooms.map((r) => r.id) : [])
    );
    setRoomSearch("");
    setRoomTypeFilter("ALL");
    setFormEmpCode(u.employee_code || "");
    setFormDept(u.department || "");
    setFormDesig(u.designation || "");
    setFormIsActive(u.is_active);
    setFormIsSuperAdmin(u.is_super_admin);
    setUseRoleDefaults(!u.custom_permissions_active);
    setSelectedPerms(u.resolved_permissions || []);
    const isTeacherRole = u.role === "TEACHER";
    const effMode = isTeacherRole
      ? u.faculty?.visibility_mode || u.visibility_mode
      : u.visibility_mode || u.faculty?.visibility_mode;
    const effIds = isTeacherRole
      ? u.faculty?.visible_campus_ids && u.faculty.visible_campus_ids.length > 0
        ? u.faculty.visible_campus_ids
        : u.visible_campus_ids && u.visible_campus_ids.length > 0
          ? u.visible_campus_ids
          : u.campus
            ? [u.campus.id]
            : []
      : u.visible_campus_ids && u.visible_campus_ids.length > 0
        ? u.visible_campus_ids
        : u.faculty?.visible_campus_ids && u.faculty.visible_campus_ids.length > 0
          ? u.faculty.visible_campus_ids
          : u.campus
            ? [u.campus.id]
            : [];
    setFormFacVisibilityMode(effMode === "GLOBAL" ? "GLOBAL" : "WING_SCOPED");
    setFormFacVisibleCampusIds(effIds);
    setFormErr(null);
    setDrawerOpen(true);
  }

  function handleRoleChange(nextRole: UserRole) {
    setFormRole(nextRole);
    const nextSuper = nextRole === "ADMIN_HEAD";
    setFormIsSuperAdmin(nextSuper);
    // Reset to the target role's defaults when switching Primary Role so stale Super Admin permissions never leak onto a downgraded role.
    setUseRoleDefaults(true);
    setSelectedPerms(payload?.role_defaults?.[nextRole] || []);
    if (nextRole === "ADMIN_HEAD") {
      setFormFacVisibilityMode("GLOBAL");
      setFormFacVisibleCampusIds([]);
    } else if (
      nextRole === "ACADEMIC_HEAD" ||
      nextRole === "TEACHER" ||
      nextRole === "FLOOR_INCHARGE" ||
      nextRole === "BUILDING_INCHARGE" ||
      nextRole === "SCHEDULER" ||
      nextRole === "QA_MANAGER"
    ) {
      setFormFacVisibilityMode("WING_SCOPED");
      if (formCampusId) {
        setFormFacVisibleCampusIds((prev) => (prev.length > 0 ? prev : [Number(formCampusId)]));
      }
    }
  }

  function togglePerm(key: string) {
    setUseRoleDefaults(false);
    setSelectedPerms((prev) =>
      prev.includes(key) ? prev.filter((k) => k !== key) : [...prev, key]
    );
  }

  async function handleSaveUser(e: React.FormEvent) {
    e.preventDefault();
    setSaving(true);
    setFormErr(null);
    try {
      const body: Record<string, unknown> = {
        name: formName.trim(),
        email: formEmail.trim(),
        phone: formPhone.trim() || null,
        role: formRole,
        campus_id: formCampusId ? Number(formCampusId) : null,
        assigned_building_id:
          (formRole === "BUILDING_INCHARGE" || formRole === "FLOOR_INCHARGE") &&
          formBuildingIds.length > 0
            ? formBuildingIds[0]
            : null,
        assigned_building_ids:
          formRole === "BUILDING_INCHARGE" || formRole === "FLOOR_INCHARGE"
            ? formBuildingIds
            : [],
        assigned_floor:
          (formRole === "FLOOR_INCHARGE" || formRole === "BUILDING_INCHARGE") &&
          formAssignedFloors.length === 1
            ? formAssignedFloors[0]
            : null,
        assigned_floors:
          formRole === "FLOOR_INCHARGE" || formRole === "BUILDING_INCHARGE"
            ? formAssignedFloors
            : [],
        assigned_room_ids:
          formRole === "FLOOR_INCHARGE" || formRole === "BUILDING_INCHARGE"
            ? formRoomIds
            : [],
        employee_code: formEmpCode.trim() || null,
        department: formDept.trim() || null,
        designation: formDesig.trim() || null,
        is_active: formIsActive,
        is_super_admin: formIsSuperAdmin,
        use_role_defaults: formIsSuperAdmin ? true : useRoleDefaults,
        permissions: selectedPerms,
      };
      if (formPassword.trim()) {
        body.password = formPassword.trim();
      }
      if (!editingUser) {
        if (linkFacultyId) body.faculty_id = Number(linkFacultyId);
        else if (createFacultyCode.trim()) {
          body.create_faculty_code = createFacultyCode.trim().toUpperCase();
          body.faculty_subject = facultySubject.trim() || null;
        }
      }
      if (
        formRole === "ACADEMIC_HEAD" ||
        formRole === "TEACHER" ||
        formRole === "FLOOR_INCHARGE" ||
        formRole === "BUILDING_INCHARGE" ||
        formRole === "SCHEDULER" ||
        formRole === "QA_MANAGER" ||
        editingUser?.faculty
      ) {
        if (formFacVisibilityMode === "WING_SCOPED" && formFacVisibleCampusIds.length === 0) {
          setFormErr("Select at least one wing/campus when user visibility is scoped to particular wings.");
          setSaving(false);
          return;
        }
        body.visibility_mode = formFacVisibilityMode;
        body.visible_campus_ids =
          formFacVisibilityMode === "WING_SCOPED" ? formFacVisibleCampusIds : [];
        if (formRole === "TEACHER" || editingUser?.faculty) {
          body.faculty_visibility_mode = formFacVisibilityMode;
          body.faculty_visible_campus_ids =
            formFacVisibilityMode === "WING_SCOPED" ? formFacVisibleCampusIds : [];
        }
      }

      const submitSave = async (otpProof?: ActionOtpProof) => {
        const res = editingUser
          ? await apiRequest<{ success: boolean; message: string }>(
              `/admin/users/${editingUser.id}`,
              {
                method: "PUT",
                headers: buildOtpHeaders(otpProof),
                body: JSON.stringify(withOtpBody(body, otpProof)),
              }
            )
          : await apiRequest<{ success: boolean; message: string }>("/admin/users", {
              method: "POST",
              body: JSON.stringify(body),
            });

        setDrawerOpen(false);
        setBanner({ type: "ok", text: res.message });
        await loadUsers();
      };

      if (editingUser && editingUser.is_active && !formIsActive) {
        setSaving(false);
        setConfirmState({
          open: true,
          title: `Deactivate ${editingUser.name}?`,
          description: `Deactivating "${editingUser.name}" blocks login & active sessions while preserving all past schedules and DPR records.`,
          details: `${editingUser.email}${editingUser.faculty?.faculty_code ? ` · Code ${editingUser.faculty.faculty_code}` : ""}`,
          safetyNote: "Mobile SMS OTP verification on your registered number is required before saving this deactivation.",
          confirmLabel: "Deactivate & Save",
          tone: "warning",
          busy: false,
          otpVerification: {
            actionType: "DEACTIVATE",
            entityType: "USER",
            entityId: editingUser.id,
          },
          action: async (otpProof) => {
            try {
              await submitSave(otpProof);
            } catch (err) {
              if (err instanceof ApiError && (err.data as { requires_otp?: boolean })?.requires_otp) {
                throw err;
              }
              setFormErr(err instanceof ApiError ? err.message : "Failed to save account.");
            }
          },
        });
        return;
      }

      await submitSave();
    } catch (err) {
      setFormErr(err instanceof ApiError ? err.message : "Failed to save account.");
    } finally {
      setSaving(false);
    }
  }

  function handleToggleActive(u: ManagedUserItem) {
    const deactivating = u.is_active;
    setConfirmState({
      open: true,
      title: deactivating ? `Deactivate ${u.name}?` : `Reactivate ${u.name}?`,
      description: deactivating
        ? `Are you sure you want to deactivate "${u.name}" (${u.role_label})? Their login and active sessions will be blocked immediately.`
        : `Reactivate "${u.name}" (${u.role_label}) so they can sign in and receive new assignments again?`,
      details: `${u.email}${u.faculty?.faculty_code ? ` · Code ${u.faculty.faculty_code}` : ""}`,
      safetyNote: deactivating
        ? "All historical OCS schedules, DPR submissions, EOD logs, objections, and reports remain 100% preserved."
        : "Previously retained schedules, EOD logs, and historical reports remain intact.",
      confirmLabel: deactivating ? "Deactivate User" : "Reactivate User",
      tone: deactivating ? "warning" : "primary",
      busy: false,
      otpVerification: deactivating
        ? { actionType: "DEACTIVATE", entityType: "USER", entityId: u.id }
        : null,
      action: async (otpProof) => {
        try {
          const res = await apiRequest<{ success: boolean; message: string }>(
            `/admin/users/${u.id}/toggle-active`,
            {
              method: "POST",
              headers: buildOtpHeaders(otpProof),
              body: JSON.stringify(withOtpBody({ is_active: !u.is_active }, otpProof)),
            }
          );
          setBanner({ type: "ok", text: res.message });
          await loadUsers();
        } catch (err) {
          if (err instanceof ApiError && (err.data as { requires_otp?: boolean })?.requires_otp) {
            throw err;
          }
          setBanner({
            type: "err",
            text: err instanceof ApiError ? err.message : "Failed to update account status.",
          });
        }
      },
    });
  }

  function handleDeleteUser(u: ManagedUserItem) {
    setConfirmState({
      open: true,
      title: `Remove ${u.name}?`,
      description: `Confirm action for "${u.name}" (${u.email}). If historical records exist, the account will be deactivated safely instead of deleting old logs.`,
      details: `Role: ${u.role_label}${u.faculty?.faculty_code ? ` · Faculty ${u.faculty.faculty_code}` : ""}`,
      safetyNote:
        "Historical schedules, DPR records, and audit reports are never erased; accounts with history are deactivated automatically.",
      confirmLabel: "Confirm Remove / Archive",
      tone: "danger",
      busy: false,
      otpVerification: { actionType: "DELETE", entityType: "USER", entityId: u.id },
      action: async (otpProof) => {
        try {
          const res = await apiRequest<{ success: boolean; message: string }>(
            `/admin/users/${u.id}`,
            {
              method: "DELETE",
              headers: buildOtpHeaders(otpProof),
              body: JSON.stringify(withOtpBody({}, otpProof)),
            }
          );
          setBanner({ type: "ok", text: res.message });
          await loadUsers();
        } catch (err) {
          if (err instanceof ApiError && (err.data as { requires_otp?: boolean })?.requires_otp) {
            throw err;
          }
          setBanner({
            type: "err",
            text: err instanceof ApiError ? err.message : "Failed to remove user.",
          });
        }
      },
    });
  }

  if (loading || !user) {
    return <LoadingState label="Loading Super Admin Access Manager..." />;
  }

  const usersList = payload?.users || [];
  const categories = Array.from(
    new Set((payload?.permission_catalog || []).map((p) => p.category))
  );

  return (
    <AppShell
      user={user}
      title="Users & Access Control"
      subtitle="Super Admin portal to add or remove users, assign roles, and control module permissions"
      headerActions={
        <button
          type="button"
          onClick={openCreateDrawer}
          className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile"
        >
          <UserPlus className="w-3.5 h-3.5" />
          Add User / Staff
        </button>
      }
    >
      <div className="w-full space-y-4">
        {banner && (
          <div
            role={banner.type === "err" ? "alert" : "status"}
            className={`px-3.5 py-2.5 rounded-lg border text-xs font-semibold flex items-center justify-between gap-2 ${
              banner.type === "ok"
                ? "bg-[#99A637]/15 border-[#99A637] text-[#010440]"
                : "bg-rose-50 border-rose-300 text-rose-800"
            }`}
          >
            <span>{banner.text}</span>
            <button type="button" onClick={() => setBanner(null)} className="text-xs underline">
              Dismiss
            </button>
          </div>
        )}

        {/* Filter & Search Toolbar */}
        <div className="card-clean rounded-xl p-3.5 bg-white space-y-3">
          <div className="flex flex-col md:flex-row md:items-center justify-between gap-2">
            <div className="flex flex-wrap gap-1.5">
              {[
                { id: "ALL", label: `All (${payload?.meta?.total ?? usersList.length})` },
                { id: "ADMIN_HEAD", label: "Super Admins" },
                { id: "ACADEMIC_HEAD", label: "Academic Heads" },
                { id: "SCHEDULER", label: "Schedulers" },
                { id: "QA_MANAGER", label: "Q & A Managers" },
                { id: "BUILDING_INCHARGE", label: "Building Incharges" },
                { id: "FLOOR_INCHARGE", label: "Floor Managers" },
                { id: "TEACHER", label: "Teachers" },
                { id: "CA_ACCOUNTS", label: "CA / Accounts" },
              ].map((chip) => (
                <button
                  key={chip.id}
                  type="button"
                  onClick={() => {
                    setRoleFilter(chip.id);
                    setPage(1);
                  }}
                  className={`px-3 min-h-[36px] py-1.5 rounded-lg text-xs font-semibold border whitespace-nowrap shrink-0 btn-tactile ${
                    roleFilter === chip.id
                      ? "bg-[#3B4FBF] !text-white border-[#3B4FBF] hover:border-[#3B4FBF]/45"
                      : "bg-[#F6F8FA] text-[#010440] border-slate-200 hover:border-[#3B4FBF]/45"
                  }`}
                >
                  {chip.label}
                </button>
              ))}
            </div>

            <div className="flex flex-wrap items-center gap-1.5">
              {[
                { id: "ALL", label: "All Status" },
                { id: "ACTIVE", label: "Active" },
                { id: "INACTIVE", label: "Deactivated" },
              ].map((st) => (
                <button
                  key={st.id}
                  type="button"
                  onClick={() => {
                    setStatusFilter(st.id as "ALL" | "ACTIVE" | "INACTIVE");
                    setPage(1);
                  }}
                  className={`px-2.5 min-h-[34px] py-1 rounded-lg text-[11px] font-semibold border whitespace-nowrap shrink-0 btn-tactile ${
                    statusFilter === st.id
                      ? st.id === "INACTIVE"
                        ? "bg-rose-700 !text-white border-rose-700"
                        : "bg-[#010440] !text-white border-[#010440]"
                      : "bg-[#F6F8FA] text-[#010440] border-slate-200 hover:border-[#3B4FBF]/45"
                  }`}
                >
                  {st.label}
                </button>
              ))}
            </div>
          </div>

          <div className="flex flex-col sm:flex-row gap-2">
            <select
              value={campusFilter}
              onChange={(e) => {
                setCampusFilter(e.target.value);
                setPage(1);
              }}
              aria-label="Filter by Wing"
              className="px-2.5 py-2 text-xs font-semibold border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-[#F6F8FA] text-[#010440] sm:w-52 shrink-0"
            >
              <option value="">All Wings / Campuses</option>
              {(payload?.campuses || []).map((c) => (
                <option key={c.id} value={String(c.id)}>
                  {c.code} — {c.short_name || c.name}
                </option>
              ))}
            </select>

            <div className="relative flex-1">
              <Search className="w-3.5 h-3.5 text-[#4B71BF] absolute left-3 top-2.5" />
              <input
                type="text"
                value={search}
                onChange={(e) => {
                  setSearch(e.target.value);
                  setPage(1);
                }}
                placeholder="Search by user name, email, phone, employee code, or faculty code..."
                className="w-full pl-8 pr-3 py-2 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-[#F6F8FA] focus:bg-white focus:outline-none"
              />
            </div>

            <button
              type="button"
              onClick={openCreateDrawer}
              className="sm:hidden inline-flex items-center justify-center gap-1.5 px-3 py-2 rounded-lg border-0 bg-[#3B4FBF] text-white text-xs font-semibold btn-tactile"
            >
              <Plus className="w-3.5 h-3.5" />
              Add New User
            </button>
          </div>
        </div>

        {/* Users Table */}
        <div className="card-clean rounded-xl overflow-hidden bg-white">
          <div className="px-4 py-2.5 border-b border-slate-200 bg-[#F6F8FA] flex items-center justify-between text-xs font-bold text-[#010440]">
            <span className="inline-flex items-center gap-1.5">
              <Users className="w-3.5 h-3.5 text-[#3B4FBF]" />
              Managed User Accounts ({payload?.meta?.total ?? usersList.length})
            </span>
            <span className="text-[11px] text-slate-600 font-normal">
              Granular permissions control sidebar routes &amp; API endpoints live
            </span>
          </div>

          {busy && usersList.length === 0 ? (
            <LoadingState label="Loading user accounts..." compact />
          ) : (
            <div className="overflow-x-auto ocs-scroll">
              <table className="w-full min-w-[600px] lg:min-w-0 text-xs text-left tabular-nums">
                <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                  <tr>
                    <th scope="col" className="px-2.5 py-2 whitespace-nowrap">Name &amp; Code</th>
                    <th scope="col" className="px-2.5 py-2 whitespace-nowrap">Email / Mobile</th>
                    <th scope="col" className="px-2.5 py-2 whitespace-nowrap">Role</th>
                    <th scope="col" className="px-2.5 py-2 whitespace-nowrap">Campus</th>
                    <th scope="col" className="px-2.5 py-2 whitespace-nowrap">Access Scope</th>
                    <th scope="col" className="px-2.5 py-2 whitespace-nowrap">Status</th>
                    <th scope="col" className="px-2.5 py-2 whitespace-nowrap">Actions</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[#CCD3D9]/60">
                  {usersList.map((u) => (
                    <tr key={u.id} className="hover:bg-[#F6F8FA]">
                      <td className="px-2.5 py-2">
                        <div className="max-w-[205px]">
                          <div className="font-bold text-[#010440] flex items-center gap-1.5 truncate">
                            {u.faculty?.faculty_code && (
                              <span className="font-mono px-1.5 py-0.5 rounded bg-[#3B4FBF] text-white text-[10px] shrink-0">
                                {u.faculty.faculty_code}
                              </span>
                            )}
                            <span className="truncate">{u.name}</span>
                          </div>
                          <div className="text-[11px] text-slate-600 truncate">
                            {u.department || "General"}
                            {u.employee_code ? ` · ID ${u.employee_code}` : ""}
                          </div>
                        </div>
                      </td>
                      <td className="px-2.5 py-2">
                        <div className="max-w-[180px]">
                          <div className="font-medium text-[#010440] truncate">{u.email}</div>
                          <div className="text-[11px] text-slate-600 font-mono truncate">
                            {u.phone || "—"}
                          </div>
                        </div>
                      </td>
                      <td className="px-2.5 py-2 whitespace-nowrap">
                        <span
                          className={`inline-flex items-center gap-1 px-2 py-0.5 rounded-lg border text-[10px] font-bold whitespace-nowrap ${
                            u.is_super_admin
                              ? "bg-[#3B4FBF]/[0.10] text-[#010440] border-[#3B4FBF]/35"
                              : u.role === "ACADEMIC_HEAD"
                              ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                              : u.role === "SCHEDULER"
                              ? "bg-[#3B4FBF]/15 text-[#010440] border-[#3B4FBF]"
                              : u.role === "QA_MANAGER"
                              ? "bg-indigo-50 text-[#010440] border-indigo-400"
                              : u.role === "BUILDING_INCHARGE"
                              ? "bg-[#4B71BF]/15 text-[#010440] border-[#4B71BF]"
                              : u.role === "FLOOR_INCHARGE"
                              ? "bg-[#99A637]/20 text-[#010440] border-[#99A637]"
                              : "bg-[#F6F8FA] text-[#010440] border-slate-200"
                          }`}
                        >
                          {u.is_super_admin && <ShieldCheck className="w-3 h-3 text-[#99A637]" />}
                          {u.role_label}
                        </span>
                      </td>
                      <td className="px-2.5 py-2 font-mono whitespace-nowrap">
                        <div>{u.campus?.code || "ALL"}</div>
                        {(u.faculty ||
                          u.role === "ACADEMIC_HEAD" ||
                          u.role === "FLOOR_INCHARGE" ||
                          u.role === "BUILDING_INCHARGE" ||
                          u.role === "SCHEDULER" ||
                          u.role === "QA_MANAGER") && (
                          <div className="text-[10px] font-sans font-semibold mt-0.5">
                            {(u.role === "TEACHER"
                              ? u.faculty?.visibility_mode || u.visibility_mode
                              : u.visibility_mode || u.faculty?.visibility_mode) === "WING_SCOPED" ? (
                              <span className="px-1.5 py-0.5 rounded-lg bg-amber-50 border border-amber-200 text-amber-800">
                                Wing:{" "}
                                {(u.role === "TEACHER"
                                  ? u.faculty?.visible_campus_ids?.length
                                    ? u.faculty.visible_campus_ids
                                    : u.visible_campus_ids
                                  : u.visible_campus_ids?.length
                                    ? u.visible_campus_ids
                                    : u.faculty?.visible_campus_ids || []
                                )
                                  ?.map((cid) => payload?.campuses.find((c) => c.id === cid)?.code || `#${cid}`)
                                  .join(", ") || u.campus?.code || "Scoped"}
                              </span>
                            ) : (
                              <span className="px-1.5 py-0.5 rounded-lg bg-[#99A637]/20 border border-[#99A637] text-[#010440]">
                                Global (All Wings)
                              </span>
                            )}
                          </div>
                        )}
                        {(u.role === "BUILDING_INCHARGE" || u.role === "FLOOR_INCHARGE") &&
                        ((u.assigned_buildings?.length || 0) > 0 ||
                          (u.assigned_floors?.length || 0) > 0 ||
                          u.assigned_floor ||
                          (u.assigned_room_ids?.length || 0) > 0) ? (
                          <div className="text-[10px] font-sans text-[#3B4FBF] font-semibold max-w-[190px] truncate">
                            {[
                              (u.assigned_buildings?.length || 0) > 0
                                ? u.assigned_buildings?.map((b) => b.code).join(", ")
                                : u.assigned_building?.code,
                              (u.assigned_floors?.length || 0) > 0
                                ? u.assigned_floors?.join(", ")
                                : u.assigned_floor,
                              (u.assigned_room_ids?.length || 0) > 0
                                ? `+${u.assigned_room_ids?.length} room${(u.assigned_room_ids?.length || 0) === 1 ? "" : "s"}`
                                : null,
                            ]
                              .filter(Boolean)
                              .join(" · ")}
                          </div>
                        ) : (
                          (u.assigned_building || u.assigned_floor) && (
                            <div className="text-[10px] font-sans text-[#4B71BF] font-semibold max-w-[190px] truncate">
                              {[u.assigned_building?.code, u.assigned_floor].filter(Boolean).join(" · ")}
                            </div>
                          )
                        )}
                      </td>
                      <td className="px-2.5 py-2 whitespace-nowrap">
                        <span className="px-2 py-0.5 rounded-lg bg-[#F6F8FA] border border-slate-200 text-[10px] font-semibold text-[#010440] whitespace-nowrap">
                          {u.is_super_admin
                            ? "All Modules (Super Admin)"
                            : `${u.resolved_permissions.length} modules (${
                                u.custom_permissions_active ? "Custom" : "Default"
                              })`}
                        </span>
                      </td>
                      <td className="px-2.5 py-2 whitespace-nowrap">
                        <span
                          className={`px-2 py-0.5 rounded-lg border text-[10px] font-bold whitespace-nowrap ${
                            u.is_active
                              ? "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                              : "bg-rose-50 border-rose-300 text-rose-800"
                          }`}
                        >
                          {u.is_active ? "ACTIVE" : "DEACTIVATED"}
                        </span>
                      </td>
                      <td className="px-2.5 py-2 whitespace-nowrap">
                        <div className="flex items-center gap-1.5">
                          <button
                            type="button"
                            onClick={() => openEditDrawer(u)}
                            className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-[#3B4FBF] hover:bg-[#010440] !text-white border-0 text-[11px] font-semibold btn-tactile"
                          >
                            <Edit3 className="w-3 h-3" />
                            Access
                          </button>
                          {u.id !== user.id && (
                            <>
                              <button
                                type="button"
                                onClick={() => void handleToggleActive(u)}
                                className={`inline-flex items-center gap-1 px-2 py-1 rounded-lg border text-[11px] font-semibold btn-tactile ${
                                  u.is_active
                                    ? "bg-rose-50 hover:bg-rose-100 border-rose-200 text-rose-800"
                                    : "bg-[#99A637]/20 hover:bg-[#99A637]/35 border-[#99A637] text-[#010440]"
                                }`}
                                title={
                                  u.is_active
                                    ? "Deactivate login while keeping past data saved"
                                    : "Reactivate member login"
                                }
                              >
                                {u.is_active ? (
                                  <>
                                    <UserX className="w-3 h-3" />
                                    Deactivate
                                  </>
                                ) : (
                                  <>
                                    <UserCheck className="w-3 h-3" />
                                    Activate
                                  </>
                                )}
                              </button>
                              <button
                                type="button"
                                onClick={() => void handleDeleteUser(u)}
                                aria-label={`Remove ${u.name}`}
                                title="Remove unused member (blocked if history exists)"
                                className="p-1.5 rounded-lg border border-slate-200 hover:border-rose-600 text-rose-700 bg-white btn-tactile"
                              >
                                <Trash2 className="w-3.5 h-3.5" />
                              </button>
                            </>
                          )}
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}

          {payload?.meta && (
            <PaginationFooter
              page={payload.meta.current_page}
              lastPage={payload.meta.last_page}
              total={payload.meta.total}
              perPage={payload.meta.per_page}
              itemLabel="users"
              busy={busy}
              onPageChange={(nextPage) => setPage(nextPage)}
            />
          )}
        </div>
      </div>

      {/* Right-Side Slide-Over Drawer for Add / Edit User & Permissions */}
      <SideDrawer
        open={drawerOpen}
        onClose={() => setDrawerOpen(false)}
        title={editingUser ? `Manage Access — ${editingUser.name}` : "Create New User & Access Role"}
        subtitle={
          editingUser
            ? `${editingUser.email} · Customize role, active status, and exact view permissions`
            : "Add Teacher, Floor Manager, Scheduler, or Super Admin with exact permissions"
        }
        widthClass="max-w-2xl"
      >
        <form onSubmit={handleSaveUser} className="space-y-4">
          {formErr && (
            <div role="alert" className="p-3 rounded-lg bg-rose-50 border border-rose-200 text-xs font-semibold text-rose-800">
              {formErr}
            </div>
          )}

          <div className="card-clean rounded-xl p-4 bg-white space-y-3 text-xs">
            <h3 className="font-semibold text-[#010440] text-[13px]">
              Account &amp; Role Assignment
            </h3>

            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <label className="space-y-1">
                <span className="font-semibold text-[#010440] block">Full Name *</span>
                <input
                  type="text"
                  required
                  value={formName}
                  onChange={(e) => setFormName(e.target.value)}
                  className="w-full px-3 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white"
                />
              </label>

              <label className="space-y-1">
                <span className="font-semibold text-[#010440] block">Login Email *</span>
                <input
                  type="email"
                  required
                  value={formEmail}
                  onChange={(e) => setFormEmail(e.target.value)}
                  className="w-full px-3 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white"
                />
              </label>

              <label className="space-y-1">
                <span className="font-semibold text-[#010440] block">Mobile Phone</span>
                <input
                  type="text"
                  value={formPhone}
                  onChange={(e) => setFormPhone(e.target.value)}
                  placeholder="98XXXXXXXX"
                  className="w-full px-3 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white"
                />
              </label>

              <label className="space-y-1">
                <span className="font-semibold text-[#010440] block">
                  {editingUser ? "New Password (optional)" : "Password *"}
                </span>
                <input
                  type="password"
                  required={!editingUser}
                  minLength={6}
                  value={formPassword}
                  onChange={(e) => setFormPassword(e.target.value)}
                  placeholder={editingUser ? "Leave blank to keep unchanged" : "Min 6 characters"}
                  className="w-full px-3 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white"
                />
              </label>

              <label className="space-y-1">
                <span className="font-semibold text-[#010440] block">Primary Role</span>
                <select
                  value={formRole}
                  onChange={(e) => handleRoleChange(e.target.value as UserRole)}
                  className="w-full px-3 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white font-semibold"
                >
                  {(payload?.roles || []).map((r) => (
                    <option key={r.value} value={r.value}>
                      {r.label}
                    </option>
                  ))}
                </select>
                {editingUser?.is_super_admin && formRole === "ADMIN_HEAD" && (
                  <span className="text-[11px] text-slate-600 block">
                    To remove Super Admin access or customize modules, change Primary Role first.
                  </span>
                )}
              </label>

              <label className="space-y-1">
                <span className="font-semibold text-[#010440] block">Home Campus</span>
                <select
                  value={formCampusId}
                  onChange={(e) => {
                    const nextVal = e.target.value;
                    setFormCampusId(nextVal);
                    if (!editingUser) {
                      const nextCid = nextVal ? Number(nextVal) : 0;
                      setFormFacVisibleCampusIds(nextCid > 0 ? [nextCid] : []);
                      if (nextCid > 0 && formRole !== "ADMIN_HEAD") {
                        setFormFacVisibilityMode("WING_SCOPED");
                      }
                    }
                  }}
                  className="w-full px-3 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white"
                >
                  {!user?.wing_restricted_campus_id &&
                    !(user?.wing_restricted_campus_ids && user.wing_restricted_campus_ids.length > 0) && (
                      <option value="">All / Global</option>
                    )}
                  {(payload?.campuses || []).map((c) => (
                    <option key={c.id} value={c.id}>
                      {c.code} — {c.name}
                    </option>
                  ))}
                </select>
              </label>

              {formRole === "BUILDING_INCHARGE" || formRole === "FLOOR_INCHARGE" ? (
                <div className="sm:col-span-2 space-y-3 pt-1">
                  <div className="space-y-1.5">
                    <div className="flex items-center justify-between gap-2">
                      <span className="font-semibold text-[#010440] block">
                        Assigned Buildings (Multi-Building · All Rooms on Selected Floor(s))
                      </span>
                      <div className="flex items-center gap-1.5">
                        {formBuildingIds.length > 0 && (
                          <button
                            type="button"
                            onClick={() => setFormBuildingIds([])}
                            className="text-[10px] font-semibold text-slate-600 underline"
                          >
                            Clear
                          </button>
                        )}
                        <span className="text-[10px] font-bold px-2 py-0.5 rounded-lg bg-[#3B4FBF]/10 text-[#3B4FBF] border border-[#3B4FBF]/30">
                          {formBuildingIds.length} selected
                        </span>
                      </div>
                    </div>
                    <div className="max-h-40 overflow-y-auto ocs-scroll grid grid-cols-1 sm:grid-cols-2 gap-1.5 p-2 border border-slate-200 rounded-lg bg-[#F6F8FA]">
                      {(payload?.buildings || []).map((b) => {
                        const checked = formBuildingIds.includes(b.id);
                        return (
                          <label
                            key={b.id}
                            className={`flex items-center gap-2 px-2.5 py-1.5 rounded-lg border text-[11px] cursor-pointer ${
                              checked
                                ? "bg-white border-[#3B4FBF] text-[#010440] font-semibold"
                                : "bg-white/70 border-slate-200 text-slate-700"
                            }`}
                          >
                            <input
                              type="checkbox"
                              checked={checked}
                              onChange={() =>
                                setFormBuildingIds((prev) =>
                                  prev.includes(b.id)
                                    ? prev.filter((id) => id !== b.id)
                                    : [...prev, b.id]
                                )
                              }
                              className="accent-[#3B4FBF]"
                            />
                            <span className="truncate">
                              {b.campus_code ? `${b.campus_code} · ` : ""}
                              <strong>{b.code}</strong> — {b.name}
                            </span>
                          </label>
                        );
                      })}
                    </div>
                  </div>

                  {/* Multi-Floor Selection */}
                  <div className="space-y-1.5">
                    <div className="flex items-center justify-between gap-2">
                      <span className="font-semibold text-[#010440] block">
                        Assigned Floors (Empty = All Floors)
                      </span>
                      <div className="flex items-center gap-1.5">
                        {formAssignedFloors.length > 0 && (
                          <button
                            type="button"
                            onClick={() => {
                              setFormAssignedFloors([]);
                            }}
                            className="text-[10px] font-semibold text-slate-600 underline"
                          >
                            All Floors
                          </button>
                        )}
                        <span className="text-[10px] font-bold px-2 py-0.5 rounded-lg bg-[#99A637]/15 text-[#010440] border border-[#99A637]/50">
                          {formAssignedFloors.length === 0
                            ? "All Floors"
                            : `${formAssignedFloors.length} selected`}
                        </span>
                      </div>
                    </div>
                    <div className="flex flex-wrap gap-1.5 p-2 border border-slate-200 rounded-lg bg-[#F6F8FA]">
                      {(payload?.floor_options || []).map((fl) => {
                        const checked = formAssignedFloors.includes(fl);
                        return (
                          <label
                            key={fl}
                            className={`inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg border text-[11px] cursor-pointer ${
                              checked
                                ? "bg-white border-[#3B4FBF] text-[#010440] font-semibold"
                                : "bg-white/70 border-slate-200 text-slate-700"
                            }`}
                          >
                            <input
                              type="checkbox"
                              checked={checked}
                              onChange={() => {
                                setFormAssignedFloors((prev) =>
                                  prev.includes(fl)
                                    ? prev.filter((x) => x !== fl)
                                    : [...prev, fl]
                                );
                              }}
                              className="accent-[#3B4FBF]"
                            />
                            <span>{fl}</span>
                          </label>
                        );
                      })}
                    </div>
                  </div>

                  {/* Specific Rooms & Doubt Counters Selection */}
                  <div className="space-y-1.5">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                      <span className="font-semibold text-[#010440] block">
                        Specific Rooms &amp; Doubt Counters (e.g. DOUBT_HALL)
                      </span>
                      <div className="flex items-center gap-1.5">
                        {formRoomIds.length > 0 && (
                          <button
                            type="button"
                            onClick={() => setFormRoomIds([])}
                            className="text-[10px] font-semibold text-rose-700 underline"
                          >
                            Clear ({formRoomIds.length})
                          </button>
                        )}
                        <span className="text-[10px] font-bold px-2 py-0.5 rounded-lg bg-[#4B71BF]/10 text-[#010440] border border-[#4B71BF]/30">
                          {formRoomIds.length} room{formRoomIds.length === 1 ? "" : "s"}
                        </span>
                      </div>
                    </div>
                    <p className="text-[10px] text-slate-600">
                      Buildings cover all rooms on selected floor(s). Pick specific rooms below to add extra rooms/doubt counters (or leave Buildings unchecked for room-only access).
                    </p>
                    <div className="flex flex-wrap items-center gap-1.5">
                      <input
                        type="text"
                        value={roomSearch}
                        onChange={(e) => setRoomSearch(e.target.value)}
                        placeholder="Search room no., building, floor..."
                        className="flex-1 min-w-[160px] px-2.5 py-1.5 text-[11px] border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white"
                      />
                      {["ALL", "DOUBT_HALL", "CLASSROOM", "SMTP", "COMMON"].map((rt) => (
                        <button
                          key={rt}
                          type="button"
                          onClick={() => setRoomTypeFilter(rt)}
                          className={`px-2 py-1 rounded-lg border text-[10px] font-semibold ${
                            roomTypeFilter === rt
                              ? "bg-[#3B4FBF] !text-white border-[#3B4FBF]"
                              : "bg-[#F6F8FA] text-[#010440] border-slate-200"
                          }`}
                        >
                          {rt === "ALL" ? "All Types" : rt}
                        </button>
                      ))}
                    </div>
                    <div className="max-h-52 overflow-y-auto ocs-scroll grid grid-cols-1 sm:grid-cols-2 gap-1.5 p-2 border border-slate-200 rounded-lg bg-[#F6F8FA]">
                      {(payload?.rooms || [])
                        .filter((r) => {
                          if (
                            formCampusId &&
                            r.campus_id !== undefined &&
                            String(r.campus_id) !== formCampusId &&
                            !formRoomIds.includes(r.id)
                          ) {
                            return false;
                          }
                          if (roomTypeFilter !== "ALL" && r.room_type !== roomTypeFilter) {
                            return false;
                          }
                          const q = roomSearch.trim().toLowerCase();
                          if (!q) return true;
                          return `${r.campus_code || ""} ${r.building_code || ""} ${r.room_no} ${r.room_type} ${r.floor_label || ""}`
                            .toLowerCase()
                            .includes(q);
                        })
                        .map((r) => {
                          const checked = formRoomIds.includes(r.id);
                          return (
                            <label
                              key={r.id}
                              className={`flex items-center gap-2 px-2 py-1.5 rounded-lg border text-[11px] cursor-pointer ${
                                checked
                                  ? "bg-white border-[#3B4FBF] text-[#010440] font-semibold"
                                  : "bg-white/70 border-slate-200 text-slate-700"
                              }`}
                            >
                              <input
                                type="checkbox"
                                checked={checked}
                                onChange={() =>
                                  setFormRoomIds((prev) =>
                                    prev.includes(r.id)
                                      ? prev.filter((id) => id !== r.id)
                                      : [...prev, r.id]
                                  )
                                }
                                className="accent-[#3B4FBF]"
                              />
                              <span className="truncate flex-1">
                                <strong>{r.room_no}</strong>{" "}
                                <span className="text-[10px] text-slate-600">
                                  ({r.building_code || "—"}
                                  {r.floor_label ? ` · ${r.floor_label}` : ""})
                                </span>
                              </span>
                              <span
                                className={`text-[10px] font-bold px-1.5 py-0.5 rounded shrink-0 ${
                                  r.room_type === "DOUBT_HALL"
                                    ? "bg-amber-100 text-amber-900 border border-amber-300"
                                    : "bg-slate-100 text-slate-700"
                                }`}
                              >
                                {r.room_type}
                              </span>
                            </label>
                          );
                        })}
                    </div>
                  </div>
                </div>
              ) : null}

              <label className="space-y-1">
                <span className="font-semibold text-[#010440] block">Employee / Staff ID</span>
                <input
                  type="text"
                  value={formEmpCode}
                  onChange={(e) => setFormEmpCode(e.target.value)}
                  className="w-full px-3 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white"
                />
              </label>

              <label className="space-y-1">
                <span className="font-semibold text-[#010440] block">Department</span>
                <input
                  type="text"
                  value={formDept}
                  onChange={(e) => setFormDept(e.target.value)}
                  className="w-full px-3 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white"
                />
              </label>
            </div>

            {(formRole === "ACADEMIC_HEAD" ||
              formRole === "TEACHER" ||
              formRole === "FLOOR_INCHARGE" ||
              formRole === "BUILDING_INCHARGE" ||
              formRole === "SCHEDULER" ||
              formRole === "QA_MANAGER" ||
              Boolean(editingUser?.faculty)) && (
              <div className="pt-2 border-t border-slate-200/60 space-y-2.5">
                {!editingUser && formRole === "TEACHER" && (
                  <div className="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
                    <label className="space-y-1">
                      <span className="font-semibold text-[#4B71BF] block">Link Existing Faculty</span>
                      <select
                        value={linkFacultyId}
                        onChange={(e) => setLinkFacultyId(e.target.value)}
                        className="w-full px-2.5 py-2 border border-slate-200 rounded-lg bg-white"
                      >
                        <option value="">Create new below (or none)</option>
                        {(payload?.unlinked_faculty || []).map((f) => (
                          <option key={f.id} value={f.id}>
                            {f.faculty_code} — {f.name}
                          </option>
                        ))}
                      </select>
                    </label>

                    <label className="space-y-1">
                      <span className="font-semibold text-[#4B71BF] block">Or New Faculty Code</span>
                      <input
                        type="text"
                        disabled={Boolean(linkFacultyId)}
                        value={createFacultyCode}
                        onChange={(e) => setCreateFacultyCode(e.target.value)}
                        placeholder="e.g. RKT"
                        className="w-full px-2.5 py-2 border border-slate-200 rounded-lg bg-white uppercase disabled:opacity-50"
                      />
                    </label>

                    <label className="space-y-1">
                      <span className="font-semibold text-[#4B71BF] block">Subject</span>
                      <input
                        type="text"
                        disabled={Boolean(linkFacultyId)}
                        value={facultySubject}
                        onChange={(e) => setFacultySubject(e.target.value)}
                        placeholder="Physics / Biology"
                        className="w-full px-2.5 py-2 border border-slate-200 rounded-lg bg-white disabled:opacity-50"
                      />
                    </label>
                  </div>
                )}

                <div className="p-3 rounded-lg bg-[#F6F8FA] border border-slate-200 space-y-2">
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <span className="font-semibold text-[#010440]">
                      Wing Visibility (Selected Wings Only vs Global All Wings)
                    </span>
                    <div className="flex items-center gap-1.5">
                      {(["GLOBAL", "WING_SCOPED"] as const)
                        .filter(
                          (mode) =>
                            mode === "WING_SCOPED" ||
                            (formRole !== "ACADEMIC_HEAD" &&
                              Boolean(user?.is_super_admin || user?.role === "ADMIN_HEAD"))
                        )
                        .map((mode) => (
                        <button
                          key={mode}
                          type="button"
                          onClick={() => {
                            setFormFacVisibilityMode(mode);
                            if (mode === "GLOBAL" && formRole !== "TEACHER") {
                              setFormCampusId("");
                              setFormBuildingIds([]);
                              setFormAssignedFloors([]);
                              setFormRoomIds([]);
                            } else if (mode === "WING_SCOPED" && formFacVisibleCampusIds.length === 0 && formCampusId) {
                              setFormFacVisibleCampusIds([Number(formCampusId)]);
                            }
                          }}
                          className={`px-2.5 py-1 rounded-lg border text-[11px] font-semibold btn-tactile ${
                            formFacVisibilityMode === mode
                              ? "bg-[#3B4FBF] !text-white border-[#3B4FBF]"
                              : "bg-white text-[#010440] border-slate-200"
                          }`}
                        >
                          {mode === "GLOBAL" ? "All Wings (Global)" : "Particular Wing(s)"}
                        </button>
                      ))}
                    </div>
                  </div>

                  {formFacVisibilityMode === "WING_SCOPED" && (
                    <div className="space-y-1.5 pt-1">
                      <p className="text-[10px] text-slate-600">
                        {formRole !== "TEACHER" && !formCampusId
                          ? "Home Campus 'All / Global' with Particular Wing(s) checked grants access to ALL checked wings below (the first checked wing is saved as primary)."
                          : "User will see and manage data for ALL checked wings below."}
                      </p>
                      <div className="grid grid-cols-2 sm:grid-cols-3 gap-1.5">
                      {(payload?.campuses || []).map((c) => {
                        const checked = formFacVisibleCampusIds.includes(c.id);
                        return (
                          <label
                            key={c.id}
                            className={`flex items-center gap-2 px-2 py-1.5 rounded-lg border text-[11px] cursor-pointer ${
                              checked
                                ? "bg-white border-[#3B4FBF] text-[#010440] font-semibold"
                                : "bg-white/70 border-slate-200 text-slate-700"
                            }`}
                          >
                            <input
                              type="checkbox"
                              checked={checked}
                              onChange={() =>
                                setFormFacVisibleCampusIds((prev) =>
                                  prev.includes(c.id)
                                    ? prev.filter((id) => id !== c.id)
                                    : [...prev, c.id]
                                )
                              }
                            />
                            <span className="truncate">{c.code} — {c.short_name || c.name}</span>
                          </label>
                        );
                      })}
                      </div>
                    </div>
                  )}
                </div>
              </div>
            )}

            <div className="pt-2 border-t border-slate-200/60 space-y-1.5">
              <div className="flex flex-wrap gap-4">
                <label className="inline-flex items-center gap-2 font-semibold text-[#010440] cursor-pointer">
                  <input
                    type="checkbox"
                    checked={formIsActive}
                    onChange={(e) => setFormIsActive(e.target.checked)}
                  />
                  Account Active (Member Added &amp; Permitted to Sign In)
                </label>

                {Boolean(user?.is_super_admin || user?.role === "ADMIN_HEAD") && (
                  <label
                    className={`inline-flex items-center gap-2 font-semibold text-[#3B4FBF] ${
                      formRole === "ADMIN_HEAD" || formRole === "ACADEMIC_HEAD"
                        ? "cursor-not-allowed opacity-75"
                        : "cursor-pointer"
                    }`}
                  >
                    <input
                      type="checkbox"
                      checked={
                        formRole === "ADMIN_HEAD"
                          ? true
                          : formRole === "ACADEMIC_HEAD"
                          ? false
                          : formIsSuperAdmin
                      }
                      disabled={formRole === "ADMIN_HEAD" || formRole === "ACADEMIC_HEAD"}
                      onChange={(e) => {
                        const checked = e.target.checked;
                        setFormIsSuperAdmin(checked);
                        if (checked) {
                          setSelectedPerms(payload?.role_defaults?.ADMIN_HEAD || []);
                        }
                      }}
                    />
                    Elevate to Global Super Admin (All Wings)
                  </label>
                )}
                <InfoHint
                  title="Account Access"
                  text="Only active members added here can sign in. Deactivating a user blocks login immediately while keeping past schedules and records saved."
                />
              </div>
              {formRole === "ADMIN_HEAD" && (
                <p className="text-[11px] text-slate-600">
                  <strong>Super Admin (All Wings)</strong> manages all branches with full access. For a single-branch head, select <strong>Academic Head (Wing Head)</strong> above.
                </p>
              )}
              {formRole === "ACADEMIC_HEAD" && (
                <p className="text-[11px] text-slate-600">
                  <strong>Academic Head (Wing Head)</strong> manages only their assigned wing(s) and the roles under them (Scheduler, Building Incharge, Floor Manager, Teacher). Pick <strong>Super Admin (All Wings)</strong> for all branches.
                </p>
              )}
            </div>
          </div>

          {/* Granular Permission Checkboxes */}
          <div className="card-clean rounded-xl p-4 bg-white space-y-3 text-xs">
            <div className="flex flex-wrap items-center justify-between gap-2 pb-2 border-b border-slate-200/60">
              <div>
                <h3 className="font-semibold text-[#010440] text-[13px] flex items-center gap-1.5">
                  <Shield className="w-3.5 h-3.5 text-slate-600" strokeWidth={1.6} />
                  Page &amp; Feature Permissions
                  <InfoHint
                    title="Permissions"
                    text="Choose which pages this user can open. Teachers only see their own data unless directory or report permissions are enabled."
                  />
                </h3>
              </div>
              {!formIsSuperAdmin && (
                <button
                  type="button"
                  onClick={() => {
                    setUseRoleDefaults(true);
                    setSelectedPerms(payload?.role_defaults?.[formRole] || []);
                  }}
                  className="px-2.5 py-1 rounded-lg border border-slate-200 hover:border-[#3B4FBF]/45 bg-[#F6F8FA] text-[11px] font-semibold text-[#010440]"
                >
                  Reset to Role Default
                </button>
              )}
            </div>

            {formIsSuperAdmin ? (
              <div className="p-3 rounded-lg bg-[#99A637]/15 border border-[#99A637] text-xs font-semibold text-[#010440]">
                Super Admin accounts automatically hold access to every module, report, directory, and user management action.
              </div>
            ) : (
              <div className="space-y-3">
                {categories.map((cat) => {
                  const isViewerSuper = Boolean(user?.is_super_admin || user?.role === "ADMIN_HEAD");
                  const catPerms = (payload?.permission_catalog || []).filter(
                    (p) =>
                      p.category === cat &&
                      (isViewerSuper ||
                        !["user_access_management", "mailbox_management", "ca_payroll_approval"].includes(
                          p.key
                        ))
                  );
                  if (catPerms.length === 0) return null;
                  return (
                    <div key={cat} className="space-y-1.5">
                      <div className="text-xs font-medium text-slate-600">
                        {cat}
                      </div>
                      <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
                        {catPerms.map((perm) => {
                          const qaBlocked =
                            formRole === "QA_MANAGER" &&
                            (perm.key === "notices_dispatch" || perm.key === "notices_self");
                          const checked = !qaBlocked && selectedPerms.includes(perm.key);
                          return (
                            <label
                              key={perm.key}
                              title={
                                qaBlocked
                                  ? "Blocked for Q & A Manager — formal notices always go through Academic Head."
                                  : undefined
                              }
                              className={`p-2.5 rounded-lg border flex items-start gap-2 btn-tactile ${
                                qaBlocked
                                  ? "border-slate-200 bg-slate-100/80 opacity-60 cursor-not-allowed"
                                  : checked
                                    ? "cursor-pointer border-[#3B4FBF] bg-[#3B4FBF]/5"
                                    : "cursor-pointer border-slate-200 bg-[#F6F8FA] hover:border-[#3B4FBF]/45"
                              }`}
                            >
                              <input
                                type="checkbox"
                                checked={checked}
                                disabled={qaBlocked}
                                onChange={() => {
                                  if (!qaBlocked) togglePerm(perm.key);
                                }}
                                className="mt-0.5"
                              />
                              <div className="min-w-0">
                                <div className="font-bold text-[#010440] text-[11px]">
                                  {perm.label}
                                </div>
                                <div className="text-[10px] text-slate-600 mt-0.5">
                                  {perm.description}
                                </div>
                              </div>
                            </label>
                          );
                        })}
                      </div>
                    </div>
                  );
                })}
              </div>
            )}
          </div>

          <div className="flex justify-end gap-2 pt-1">
            <button
              type="button"
              onClick={() => setDrawerOpen(false)}
              className="px-4 py-2 rounded-lg border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-xs font-semibold text-[#010440] btn-tactile"
            >
              Cancel
            </button>
            <button
              type="submit"
              disabled={saving}
              className="px-4 py-2 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile disabled:opacity-60"
            >
              {saving ? "Saving..." : editingUser ? "Save Access Changes" : "Create Account"}
            </button>
          </div>
        </form>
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
