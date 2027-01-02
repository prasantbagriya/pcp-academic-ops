"use client";

import { useCallback, useEffect, useMemo, useState } from "react";
import {
  BarChart3,
  BookOpenCheck,
  Building2,
  CalendarDays,
  CalendarOff,
  ChevronRight,
  FileText,
  IdCard,
  KeyRound,
  Search,
  Shield,
  Users,
  X,
} from "lucide-react";
import { AppShell } from "@/components/AppShell";
import { LoadingState } from "@/components/LoadingState";
import { ProfileBioCard, type ProfileUpdatePayload } from "@/components/ProfileBioCard";
import { ResponsiveTabs } from "@/components/ResponsiveTabs";
import { getInitialsMonogram } from "@/components/RoleAppHomeHero";
import { SideDrawer } from "@/components/SideDrawer";
import { StaffNoticeInbox } from "@/components/StaffNoticeInbox";
import { TeacherNoticeInbox } from "@/components/TeacherNoticeInbox";
import {
  AdminDirectoryNoticesPanel,
  ProfileLeavesAndFaultsPanel,
  ProfilePlansPanel,
  ProfileSecurityAndSupportPanel,
} from "@/components/TeacherProfilePanels";
import { apiRequest, updateStoredUser } from "@/lib/api";
import { defaultRouteForUser, userHasPermission, useAuthGuard } from "@/lib/useAuthGuard";
import type { Campus, FullProfile } from "@/lib/types";

type MainTab = "mine" | "directory";
type ProfileSection = "overview" | "plans" | "notices" | "records" | "security";
type DrawerSection = "bio" | "plans" | "notices";

const VALID_SECTIONS: ProfileSection[] = ["overview", "plans", "notices", "records", "security"];

function syncProfileUrl(tab: MainTab, section: ProfileSection) {
  if (typeof window === "undefined") return;
  const params = new URLSearchParams(window.location.search);
  params.set("tab", tab);
  if (tab === "mine" && section !== "overview") {
    params.set("section", section);
  } else {
    params.delete("section");
  }
  const next = `${window.location.pathname}?${params.toString()}`;
  window.history.replaceState(null, "", next);
}

export default function ProfileAndDirectoryPage() {
  const { user, loading } = useAuthGuard();
  const canFullDirectory = userHasPermission(user, "profile_directory");
  const isBuildingInchargeTeamViewer =
    !canFullDirectory &&
    Boolean(
      user && (user.role === "BUILDING_INCHARGE" || userHasPermission(user, "building_incharge"))
    );
  const canViewDirectory = canFullDirectory || isBuildingInchargeTeamViewer;
  const canEditDirectoryProfiles = Boolean(
    user &&
      (userHasPermission(user, "profile_directory") ||
        userHasPermission(user, "user_access_management"))
  );
  const canInspectPlans = Boolean(
    user &&
      (userHasPermission(user, "faculty_dpr") ||
        userHasPermission(user, "ocs_scheduler") ||
        userHasPermission(user, "reports_all_faculty"))
  );
  const canInspectNotices = Boolean(
    user &&
      (userHasPermission(user, "notices_dispatch") ||
        userHasPermission(user, "resolutions_approval"))
  );
  const canReviewObjections = Boolean(
    user &&
      (user.is_super_admin ||
        user.role === "ADMIN_HEAD" ||
        userHasPermission(user, "resolutions_approval"))
  );
  const isAdminHeadViewer = Boolean(user && (user.is_super_admin || user.role === "ADMIN_HEAD"));

  const [tab, setTab] = useState<MainTab>("mine");
  const [section, setSection] = useState<ProfileSection>("overview");
  const [myProfile, setMyProfile] = useState<FullProfile | null>(null);
  const [campuses, setCampuses] = useState<Campus[]>([]);

  const [profiles, setProfiles] = useState<FullProfile[]>([]);
  const [visibleCount, setVisibleCount] = useState(60);
  const [counts, setCounts] = useState({
    ALL: 0,
    ADMIN_HEAD: 0,
    ACADEMIC_HEAD: 0,
    SCHEDULER: 0,
    QA_MANAGER: 0,
    BUILDING_INCHARGE: 0,
    FLOOR_INCHARGE: 0,
    TEACHER: 0,
  });
  const [roleGroup, setRoleGroup] = useState<
    | "ALL"
    | "TEACHER"
    | "FLOOR_INCHARGE"
    | "BUILDING_INCHARGE"
    | "SCHEDULER"
    | "QA_MANAGER"
    | "ACADEMIC_HEAD"
    | "ADMIN_HEAD"
  >("ALL");
  const [campusId, setCampusId] = useState<string>("");
  const [search, setSearch] = useState("");
  const [busyDir, setBusyDir] = useState(false);

  const [selectedProfile, setSelectedProfile] = useState<FullProfile | null>(null);
  const [drawerSection, setDrawerSection] = useState<DrawerSection>("bio");
  const [profileErr, setProfileErr] = useState<string | null>(null);

  const loadMine = useCallback(async () => {
    setProfileErr(null);
    try {
      const res = await apiRequest<{
        success: boolean;
        data: { profile: FullProfile; campuses: Campus[] };
      }>("/profile");
      setMyProfile(res.data.profile);
      setCampuses(res.data.campuses || []);
    } catch (err) {
      setProfileErr(err instanceof Error ? err.message : "Failed to load your profile bio-data.");
    }
  }, []);

  const loadDirectory = useCallback(async () => {
    if (!canViewDirectory) return;
    setBusyDir(true);
    try {
      const qs = new URLSearchParams();
      if (roleGroup !== "ALL") qs.set("role_group", roleGroup);
      if (campusId) qs.set("campus_id", campusId);
      if (search.trim()) qs.set("search", search.trim());
      const res = await apiRequest<{
        success: boolean;
        data: {
          profiles: FullProfile[];
          counts: typeof counts;
          campuses: Campus[];
        };
      }>(`/profiles?${qs.toString()}`);
      setProfiles(res.data.profiles || []);
      setVisibleCount(60);
      setCounts(res.data.counts);
      if (res.data.campuses?.length) {
        setCampuses(res.data.campuses);
      }
    } catch (err) {
      setProfileErr(err instanceof Error ? err.message : "Failed to load profile directory.");
    } finally {
      setBusyDir(false);
    }
  }, [canViewDirectory, roleGroup, campusId, search]);

  useEffect(() => {
    if (!user) return;
    let cancelled = false;
    Promise.resolve().then(() => {
      if (cancelled) return;
      if (typeof window !== "undefined") {
        const sp = new URLSearchParams(window.location.search);
        const t = sp.get("tab");
        const s = sp.get("section") as ProfileSection | null;
        if (canViewDirectory && t === "directory") {
          setTab("directory");
        }
        if (s && VALID_SECTIONS.includes(s)) {
          setSection(s);
        }
      }
      void loadMine();
    });
    return () => {
      cancelled = true;
    };
  }, [user, canViewDirectory, loadMine]);

  useEffect(() => {
    if (!user || !canViewDirectory) return;
    const timer = setTimeout(() => {
      void loadDirectory();
    }, 150);
    return () => clearTimeout(timer);
  }, [user, canViewDirectory, loadDirectory]);

  function handleMainTabChange(nextTab: MainTab) {
    setTab(nextTab);
    syncProfileUrl(nextTab, section);
  }

  function handleSectionChange(nextSection: ProfileSection) {
    setSection(nextSection);
    syncProfileUrl("mine", nextSection);
  }

  async function saveMyBio(payload: ProfileUpdatePayload) {
    const res = await apiRequest<{ success: boolean; data: { profile: FullProfile } }>("/profile", {
      method: "PUT",
      body: JSON.stringify(payload),
    });
    setMyProfile(res.data.profile);
    if (user) {
      updateStoredUser({
        ...user,
        name: res.data.profile.name,
      });
      if (typeof window !== "undefined") {
        window.dispatchEvent(new Event("pcp:user-updated"));
      }
    }
    void loadDirectory();
  }

  async function saveTargetBio(payload: ProfileUpdatePayload) {
    if (!selectedProfile) return;
    const res = await apiRequest<{ success: boolean; data: { profile: FullProfile } }>(
      `/profiles/${selectedProfile.kind}/${selectedProfile.target_id}`,
      {
        method: "PUT",
        body: JSON.stringify(payload),
      }
    );
    const updated = res.data.profile;
    setSelectedProfile(updated);
    setProfiles((prev) =>
      prev.map((p) => (p.profile_key === updated.profile_key ? updated : p))
    );
    if (updated.is_own_profile) {
      setMyProfile(updated);
    }
  }

  async function openDetail(item: FullProfile) {
    setSelectedProfile(item);
    setDrawerSection("bio");
    try {
      const res = await apiRequest<{ success: boolean; data: { profile: FullProfile } }>(
        `/profiles/${item.kind}/${item.target_id}`
      );
      setSelectedProfile(res.data.profile);
    } catch {
      // keep preview item if refresh fails
    }
  }

  const hasOwnFaculty = Boolean(myProfile?.faculty_id || user?.faculty?.id);
  const isTeacherUser = user?.role === "TEACHER";
  const isStaffNoticeRecipient =
    user?.role === "FLOOR_INCHARGE" ||
    user?.role === "BUILDING_INCHARGE" ||
    user?.role === "SCHEDULER" ||
    user?.role === "QA_MANAGER";
  const isSupportOwner = user?.role === "PLATFORM_OWNER";

  const profileSectionItems = useMemo(() => {
    const items: Array<{ id: ProfileSection; label: string; icon: React.ReactNode }> = [
      {
        id: "overview",
        label: "Bio-Data",
        icon: <IdCard className="w-3.5 h-3.5" />,
      },
    ];
    if (hasOwnFaculty) {
      items.push({
        id: "plans",
        label: "Lecture Plans",
        icon: <BookOpenCheck className="w-3.5 h-3.5" />,
      });
    }
    if (isTeacherUser || isStaffNoticeRecipient) {
      const noticeCount = myProfile?.stats?.notices_count ?? 0;
      items.push({
        id: "notices",
        label: noticeCount > 0 ? `Notices (${noticeCount})` : "Notices",
        icon: <FileText className="w-3.5 h-3.5" />,
      });
    }
    if (!isSupportOwner) {
      items.push({
        id: "records",
        label: hasOwnFaculty ? "Leaves & CL" : "Leaves",
        icon: <CalendarOff className="w-3.5 h-3.5" />,
      });
    }
    items.push({
      id: "security",
      label: "Account & Security",
      icon: <KeyRound className="w-3.5 h-3.5" />,
    });
    return items;
  }, [hasOwnFaculty, isTeacherUser, isStaffNoticeRecipient, isSupportOwner, myProfile?.stats?.notices_count]);

  const effectiveSection: ProfileSection = profileSectionItems.some((i) => i.id === section)
    ? section
    : "overview";

  const selectedFacId =
    selectedProfile?.faculty_id ||
    (selectedProfile?.kind === "faculty" ? selectedProfile.target_id : null);

  if (loading || !user) {
    return <LoadingState label="Loading Profile & Bio-Data..." />;
  }

  return (
    <AppShell
      user={user}
      title={
        canFullDirectory
          ? "Profiles & Complete Bio-Data"
          : isBuildingInchargeTeamViewer
          ? "My Profile & Floor Incharge Team"
          : "My Profile & Workspace"
      }
      subtitle={
        canFullDirectory
          ? "Manage your own bio-data, inspect & update permitted staff profiles, lecture plans and notices"
          : isBuildingInchargeTeamViewer
          ? "Manage your own bio-data and inspect Floor Incharge profiles in your assigned buildings"
          : "Organized bio-data, lecture plans, official notices, leaves, CL ledger & account security"
      }
    >
      <div className="w-full space-y-4">
        {canViewDirectory && (
          <ResponsiveTabs
            activeId={tab}
            onChange={handleMainTabChange}
            items={[
              {
                id: "mine",
                label: "My Profile & Bio-Data",
                icon: <IdCard className="w-3.5 h-3.5" />,
              },
              {
                id: "directory",
                label: isBuildingInchargeTeamViewer
                  ? `Floor Incharge Team (${counts.ALL})`
                  : `All Profiles (${counts.ALL})`,
                icon: <Users className="w-3.5 h-3.5" />,
              },
            ]}
          />
        )}

        {(tab === "mine" || !canViewDirectory) && (
          <div className="space-y-4">
            {/* Organized Sub-Navigation for My Profile */}
            <div className="card-clean rounded-xl overflow-hidden bg-white">
              <ResponsiveTabs
                variant="underline"
                activeId={effectiveSection}
                onChange={handleSectionChange}
                items={profileSectionItems}
                className="border-b-0 bg-white"
              />
            </div>

            {profileErr && (
              <div role="alert" className="p-3 rounded-lg bg-rose-50 border border-rose-200 text-xs font-medium text-rose-800 flex items-center justify-between gap-2">
                <span>{profileErr}</span>
                <button
                  type="button"
                  onClick={() => void loadMine()}
                  className="px-2.5 py-1 rounded-lg bg-white border border-rose-300 text-rose-800 font-semibold"
                >
                  Retry
                </button>
              </div>
            )}

            {effectiveSection === "overview" && (
              <div className="space-y-4">
                {myProfile ? (
                  <ProfileBioCard
                    profile={myProfile}
                    isAdminViewer={isAdminHeadViewer}
                    allowInstitutionalEdit={isAdminHeadViewer}
                    quickActions={[
                      {
                        label: "Role Home",
                        icon: <CalendarDays className="w-3.5 h-3.5 text-[#3B4FBF]" />,
                        href: defaultRouteForUser(user),
                      },
                      ...(hasOwnFaculty
                        ? [
                            {
                              label: "My Lecture Plan",
                              icon: <BookOpenCheck className="w-3.5 h-3.5 text-[#3B4FBF]" />,
                              onClick: () => handleSectionChange("plans"),
                            },
                          ]
                        : []),
                      ...(isTeacherUser || isStaffNoticeRecipient
                        ? [
                            {
                              label: `Notices (${myProfile.stats?.notices_count ?? 0})`,
                              icon: <FileText className="w-3.5 h-3.5 text-[#3B4FBF]" />,
                              onClick: () => handleSectionChange("notices"),
                            },
                          ]
                        : []),
                      ...(!isSupportOwner
                        ? [
                            {
                              label: hasOwnFaculty ? "Leaves & CL" : "My Leaves",
                              icon: <CalendarOff className="w-3.5 h-3.5 text-[#3B4FBF]" />,
                              onClick: () => handleSectionChange("records"),
                            },
                          ]
                        : []),
                      ...(userHasPermission(user, "qa_paper_manager")
                        ? [
                            {
                              label: "Q & A Paper Desk",
                              icon: <FileText className="w-3.5 h-3.5 text-[#3B4FBF]" />,
                              href: "/qa",
                            },
                          ]
                        : []),
                      ...(userHasPermission(user, "floor_manager", "building_incharge")
                        ? [
                            {
                              label: "Floor Queue",
                              icon: <Building2 className="w-3.5 h-3.5 text-[#3B4FBF]" />,
                              href: "/floor",
                            },
                          ]
                        : []),
                      ...(userHasPermission(
                        user,
                        "reports_self",
                        "reports_all_faculty",
                        "building_incharge",
                        "floor_manager"
                      )
                        ? [
                            {
                              label: "Visual Reports",
                              icon: <BarChart3 className="w-3.5 h-3.5 text-[#3B4FBF]" />,
                              href: "/reports",
                            },
                          ]
                        : []),
                      ...(canViewDirectory
                        ? [
                            {
                              label: isBuildingInchargeTeamViewer
                                ? `Floor Team (${counts.ALL})`
                                : `Directory (${counts.ALL})`,
                              icon: <Users className="w-3.5 h-3.5 text-[#3B4FBF]" />,
                              onClick: () => handleMainTabChange("directory"),
                            },
                          ]
                        : []),
                    ]}
                    onSave={saveMyBio}
                    onAvatarUpdated={(updated) => setMyProfile(updated)}
                  />
                ) : (
                  <div className="card-clean rounded-xl p-8 bg-white text-center text-xs text-slate-600">
                    {profileErr
                      ? "Could not load profile bio-data."
                      : "Loading your profile bio-data..."}
                  </div>
                )}

                {/* Organized Quick Workspace Jump Cards */}
                {myProfile && (
                  <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                    {hasOwnFaculty && (
                      <button
                        type="button"
                        onClick={() => handleSectionChange("plans")}
                        className="card-interactive rounded-lg p-4 text-left flex items-center justify-between gap-3"
                      >
                        <div className="min-w-0">
                          <div className="text-[11px] font-medium text-slate-600 flex items-center gap-1.5">
                            <BookOpenCheck className="w-3.5 h-3.5 text-[#3B4FBF]" />
                            Lecture Plans
                          </div>
                          <div className="text-xs font-bold text-[#010440] mt-1">
                            View DSP Progress
                          </div>
                        </div>
                        <ChevronRight className="w-4 h-4 text-slate-500 shrink-0" />
                      </button>
                    )}

                    {(isTeacherUser || isStaffNoticeRecipient) && (
                      <button
                        type="button"
                        onClick={() => handleSectionChange("notices")}
                        className="card-interactive rounded-lg p-4 text-left flex items-center justify-between gap-3"
                      >
                        <div className="min-w-0">
                          <div className="text-[11px] font-medium text-slate-600 flex items-center gap-1.5">
                            <FileText className="w-3.5 h-3.5 text-[#3B4FBF]" />
                            Official Notices
                          </div>
                          <div className="text-xs font-bold text-[#010440] mt-1 tabular-nums">
                            {(myProfile.stats?.notices_count ?? 0) > 0 || isTeacherUser
                              ? `${myProfile.stats?.notices_count ?? 0} Active Notices`
                              : "View Notices & PDFs"}
                          </div>
                        </div>
                        <ChevronRight className="w-4 h-4 text-slate-500 shrink-0" />
                      </button>
                    )}

                    {!isSupportOwner && (
                      <button
                        type="button"
                        onClick={() => handleSectionChange("records")}
                        className="card-interactive rounded-lg p-4 text-left flex items-center justify-between gap-3"
                      >
                        <div className="min-w-0">
                          <div className="text-[11px] font-medium text-slate-600 flex items-center gap-1.5">
                            <CalendarOff className="w-3.5 h-3.5 text-[#3B4FBF]" />
                            {hasOwnFaculty ? "Leaves & CL Ledger" : "Leave Requests"}
                          </div>
                          <div className="text-xs font-bold text-[#010440] mt-1">
                            Apply or Check Status
                          </div>
                        </div>
                        <ChevronRight className="w-4 h-4 text-slate-500 shrink-0" />
                      </button>
                    )}

                    <button
                      type="button"
                      onClick={() => handleSectionChange("security")}
                      className="card-interactive rounded-lg p-4 text-left flex items-center justify-between gap-3"
                    >
                      <div className="min-w-0">
                        <div className="text-[11px] font-medium text-slate-600 flex items-center gap-1.5">
                          <KeyRound className="w-3.5 h-3.5 text-[#3B4FBF]" />
                          Account &amp; Security
                        </div>
                        <div className="text-xs font-bold text-[#010440] mt-1">
                          Password, Push &amp; Support
                        </div>
                      </div>
                      <ChevronRight className="w-4 h-4 text-slate-500 shrink-0" />
                    </button>
                  </div>
                )}
              </div>
            )}

            {effectiveSection === "plans" && hasOwnFaculty && (
              <ProfilePlansPanel
                mode="self"
                facultyId={myProfile?.faculty_id ?? user.faculty?.id ?? null}
                facultyCode={myProfile?.faculty_code ?? user.faculty?.faculty_code ?? null}
              />
            )}

            {effectiveSection === "notices" && isTeacherUser && (
              <TeacherNoticeInbox
                heading="My Official Notices & Reply / Objection History"
                subtitle="View formal notices sent by Academic Head, download PDF letters, acknowledge, or file an objection within the reply timeline."
                facultyCodeFallback={user.faculty?.faculty_code || "FACULTY"}
                onChanged={loadMine}
              />
            )}

            {effectiveSection === "notices" && isStaffNoticeRecipient && (
              <StaffNoticeInbox
                currentUserId={user.id}
                heading="My Official Notices & Memorandums"
                subtitle="View formal notices issued for your role, download A4 PDFs, acknowledge, or raise an objection within the reply timeline."
              />
            )}

            {effectiveSection === "records" && !isSupportOwner && (
              <ProfileLeavesAndFaultsPanel hasFacultyProfile={hasOwnFaculty} />
            )}

            {effectiveSection === "security" && <ProfileSecurityAndSupportPanel user={user} />}
          </div>
        )}

        {canViewDirectory && tab === "directory" && (
          <div className="space-y-4">
            <div className="card-clean rounded-xl p-3.5 bg-white space-y-3">
              {canFullDirectory ? (
                <div className="flex items-center gap-1.5 overflow-x-auto ocs-scroll pb-0.5 sm:flex-wrap">
                  {[
                    { id: "ALL", label: `All (${counts.ALL})` },
                    { id: "TEACHER", label: `Teachers (${counts.TEACHER})` },
                    { id: "FLOOR_INCHARGE", label: `Floor Incharges (${counts.FLOOR_INCHARGE})` },
                    {
                      id: "BUILDING_INCHARGE",
                      label: `Building Incharges (${counts.BUILDING_INCHARGE || 0})`,
                    },
                    { id: "SCHEDULER", label: `Schedulers (${counts.SCHEDULER})` },
                    { id: "QA_MANAGER", label: `Q & A Managers (${counts.QA_MANAGER || 0})` },
                    { id: "ACADEMIC_HEAD", label: `Academic Heads (${counts.ACADEMIC_HEAD || 0})` },
                    { id: "ADMIN_HEAD", label: `Super Admins (${counts.ADMIN_HEAD})` },
                  ].map((r) => (
                    <button
                      key={r.id}
                      type="button"
                      onClick={() => setRoleGroup(r.id as typeof roleGroup)}
                      className={`px-3 min-h-[36px] py-1.5 rounded-lg text-xs font-semibold border whitespace-nowrap shrink-0 btn-tactile ${
                        roleGroup === r.id
                          ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                          : "bg-[#F6F8FA] text-[#010440] border-slate-200 hover:border-[#3B4FBF]/45"
                      }`}
                    >
                      {r.label}
                    </button>
                  ))}
                </div>
              ) : (
                <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-[#010440] bg-[#F6F8FA] border border-slate-200 rounded-lg px-3 py-2">
                  <span className="font-semibold">
                    Assigned Building Floor Incharges ({counts.ALL})
                  </span>
                  {user.assigned_buildings && user.assigned_buildings.length > 0 && (
                    <span className="text-[11px] font-mono text-[#3B4FBF]">
                      {user.assigned_buildings.map((b) => b.code).join(", ")}
                    </span>
                  )}
                </div>
              )}

              <div className="flex flex-col sm:flex-row gap-2.5">
                <div className="relative flex-1">
                  <Search className="w-3.5 h-3.5 text-[#4B71BF] absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
                  <input
                    type="text"
                    value={search}
                    onChange={(e) => setSearch(e.target.value)}
                    placeholder={
                      isBuildingInchargeTeamViewer
                        ? "Search Floor Incharge name, EMP ID, city..."
                        : "Search name, code (RSZ, MKPC), EMP ID, qualification, subject, city..."
                    }
                    className="w-full pl-8 pr-8 py-2 text-xs border border-slate-200 rounded-lg bg-[#F6F8FA] focus:bg-white focus:border-[#3B4FBF]"
                  />
                  {search && (
                    <button
                      type="button"
                      aria-label="Clear search"
                      onClick={() => setSearch("")}
                      className="p-1 text-slate-500 hover:text-[#010440] absolute right-2 top-1/2 -translate-y-1/2"
                    >
                      <X className="w-3.5 h-3.5" />
                    </button>
                  )}
                </div>

                {canFullDirectory && !user?.wing_restricted_campus_id && campuses.length > 1 && (
                  <select
                    value={campusId}
                    onChange={(e) => setCampusId(e.target.value)}
                    className="px-3 py-2 text-xs border border-slate-200 rounded-lg bg-white font-medium text-[#010440] sm:w-56"
                  >
                    <option value="">
                      {user?.wing_restricted_campus_ids && user.wing_restricted_campus_ids.length > 1
                        ? "All Assigned Wings"
                        : "All Campuses"}
                    </option>
                    {campuses.map((c) => (
                      <option key={c.id} value={c.id}>
                        {c.code} — {c.name}
                      </option>
                    ))}
                  </select>
                )}
              </div>
            </div>

            {busyDir && profiles.length === 0 ? (
              <LoadingState label="Loading directory profiles..." compact />
            ) : profiles.length === 0 ? (
              <div className="card-clean rounded-xl p-10 bg-white text-center text-xs text-slate-600">
                No matching profiles found.
              </div>
            ) : (
              <>
                <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3.5">
                  {profiles.slice(0, visibleCount).map((p) => {
                    const roleMonogram =
                      p.faculty_code ||
                      (p.role === "ADMIN_HEAD"
                        ? "SA"
                        : p.role === "ACADEMIC_HEAD"
                        ? "AH"
                        : p.role === "BUILDING_INCHARGE"
                        ? "BI"
                        : p.role === "SCHEDULER"
                        ? "SCH"
                        : p.role === "QA_MANAGER"
                        ? "QA"
                        : "FLR");
                    return (
                      <button
                        key={p.profile_key}
                        type="button"
                        onClick={() => void openDetail(p)}
                        className="card-interactive rounded-lg p-4 text-left flex flex-col justify-between gap-3"
                      >
                        <div className="space-y-2.5 min-w-0">
                          <div className="flex items-start justify-between gap-2">
                            <div className="flex items-center gap-2.5 min-w-0">
                              <div className="w-10 h-10 rounded-lg bg-[#EEF2FF] ring-1 ring-black/10 ring-inset flex items-center justify-center font-mono text-xs font-bold text-[#3B4FBF] shrink-0 overflow-hidden">
                                {p.avatar_url ? (
                                  // eslint-disable-next-line @next/next/no-img-element
                                  <img
                                    src={p.avatar_url}
                                    alt={p.name}
                                    className="w-full h-full object-cover"
                                  />
                                ) : (
                                  getInitialsMonogram(p.name, roleMonogram)
                                )}
                              </div>
                              <div className="min-w-0">
                                <div className="text-sm font-bold text-[#010440] truncate">
                                  {p.name}
                                </div>
                                <div className="flex flex-wrap items-center gap-1.5 mt-0.5">
                                  {p.faculty_code ? (
                                    <span className="font-mono text-[10px] font-bold px-1.5 py-0.5 rounded-md bg-[#3B4FBF] text-white">
                                      {p.faculty_code}
                                    </span>
                                  ) : (
                                    <span className="font-mono text-[10px] font-bold px-1.5 py-0.5 rounded-md bg-[#010440] text-white">
                                      {p.role === "ADMIN_HEAD"
                                        ? "SUPER"
                                        : p.role === "ACADEMIC_HEAD"
                                        ? "HEAD"
                                        : p.role === "BUILDING_INCHARGE"
                                        ? "BLDG"
                                        : p.role === "SCHEDULER"
                                        ? "WING"
                                        : p.role === "QA_MANAGER"
                                        ? "Q&A"
                                        : "FLOOR"}
                                    </span>
                                  )}
                                  {(p.emp_code || p.employee_code) && (
                                    <span className="font-mono text-[10px] text-slate-700 tabular-nums">
                                      ID {p.emp_code || p.employee_code}
                                    </span>
                                  )}
                                </div>
                              </div>
                            </div>

                            <span className="text-[10px] font-bold px-2 py-0.5 rounded-md bg-[#99A637]/20 text-[#010440] shrink-0">
                              {p.visibility_mode === "WING_SCOPED" &&
                              (p.assigned_campuses?.length || 0) > 0
                                ? p.assigned_campuses
                                    .map((c) => c.campus_code)
                                    .filter(Boolean)
                                    .join(", ")
                                : p.visibility_mode === "GLOBAL" &&
                                  (p.role === "TEACHER" ||
                                    p.role === "FLOOR_INCHARGE" ||
                                    p.role === "BUILDING_INCHARGE")
                                ? "Global"
                                : p.home_campus?.code || "PCP"}
                              {p.assigned_building?.code ? ` · ${p.assigned_building.code}` : ""}
                            </span>
                          </div>

                          <div className="space-y-0.5 min-w-0">
                            <div className="text-xs text-slate-700 truncate">
                              {p.designation || p.role_label} · {p.department || p.subject || "PCP"}
                              {p.assigned_floor ? ` · ${p.assigned_floor}` : ""}
                            </div>
                            <div className="text-[11px] text-[#4B71BF] truncate">
                              {p.qualification || "View full bio-data"}
                              {p.experience_years !== null ? ` · ${p.experience_years} yrs exp` : ""}
                            </div>
                          </div>
                        </div>

                        <div className="pt-2 border-t border-slate-100 flex items-center justify-between text-[11px] text-slate-600">
                          <span className="inline-flex items-center gap-1 truncate">
                            <Building2 className="w-3 h-3 shrink-0 text-[#4B71BF]" />
                            {p.city || "Sikar"}
                          </span>
                          <span className="inline-flex items-center gap-1 font-semibold text-[#3B4FBF]">
                            <Shield className="w-3 h-3" />
                            Full Profile
                          </span>
                        </div>
                      </button>
                    );
                  })}
                </div>

                {profiles.length > visibleCount && (
                  <div className="flex flex-col items-center gap-2 pt-2">
                    <span className="text-xs text-slate-600 tabular-nums">
                      Showing {visibleCount} of {profiles.length} matching profiles
                    </span>
                    <button
                      type="button"
                      onClick={() => setVisibleCount((c) => c + 60)}
                      className="min-h-[38px] px-4 py-1.5 rounded-lg border border-slate-200 bg-white hover:border-[#3B4FBF]/45 text-xs font-semibold text-[#010440] btn-tactile"
                    >
                      Show More Profiles (+{Math.min(60, profiles.length - visibleCount)})
                    </button>
                  </div>
                )}
              </>
            )}
          </div>
        )}
      </div>

      {/* Right-Side Slide-Over Drawer for Selected Staff Profile & Bio-Data */}
      <SideDrawer
        open={Boolean(selectedProfile)}
        onClose={() => setSelectedProfile(null)}
        title={selectedProfile ? `${selectedProfile.name} — Profile` : "Member Profile"}
        subtitle={
          selectedProfile
            ? [
                selectedProfile.role_label,
                selectedProfile.faculty_code,
                selectedProfile.home_campus?.code,
              ]
                .filter(Boolean)
                .join(" · ")
            : undefined
        }
        widthClass="max-w-4xl"
      >
        {selectedProfile && (
          <div className="space-y-4">
            {(Boolean(selectedFacId) && (canInspectPlans || canInspectNotices)) && (
              <div className="card-clean rounded-xl overflow-hidden bg-white">
                <ResponsiveTabs
                  variant="underline"
                  activeId={drawerSection}
                  onChange={setDrawerSection}
                  className="border-b-0 bg-white"
                  items={[
                    {
                      id: "bio",
                      label: "Bio-Data",
                      icon: <IdCard className="w-3.5 h-3.5" />,
                    },
                    ...(canInspectPlans && selectedFacId
                      ? [
                          {
                            id: "plans" as const,
                            label: "Lecture Plans",
                            icon: <BookOpenCheck className="w-3.5 h-3.5" />,
                          },
                        ]
                      : []),
                    ...(canInspectNotices && selectedFacId
                      ? [
                          {
                            id: "notices" as const,
                            label: `Notices (${selectedProfile.stats?.notices_count ?? 0})`,
                            icon: <FileText className="w-3.5 h-3.5" />,
                          },
                        ]
                      : []),
                  ]}
                />
              </div>
            )}

            {drawerSection === "bio" && (
              <ProfileBioCard
                key={selectedProfile.profile_key}
                profile={selectedProfile}
                isAdminViewer={isAdminHeadViewer}
                allowInstitutionalEdit={Boolean(user.is_super_admin || user.role === "ADMIN_HEAD")}
                onSave={
                  selectedProfile.can_edit && canEditDirectoryProfiles
                    ? saveTargetBio
                    : undefined
                }
                quickActions={(() => {
                  if (!canInspectPlans || !selectedFacId) return [];
                  return [
                    {
                      label: "Full Lecture Plan",
                      icon: <BookOpenCheck className="w-3.5 h-3.5 text-[#3B4FBF]" />,
                      href: `/my-plan?faculty_id=${selectedFacId}`,
                    },
                    ...(selectedProfile.faculty_code &&
                    (userHasPermission(user, "faculty_dpr") ||
                      userHasPermission(user, "ocs_scheduler") ||
                      userHasPermission(user, "user_access_management"))
                      ? [
                          {
                            label: "Manage in DPR",
                            icon: <CalendarDays className="w-3.5 h-3.5 text-[#3B4FBF]" />,
                            href: `/faculty?code=${encodeURIComponent(selectedProfile.faculty_code)}&open=plan`,
                          },
                        ]
                      : []),
                  ];
                })()}
              />
            )}

            {drawerSection === "plans" && selectedFacId && canInspectPlans && (
              <ProfilePlansPanel
                mode="admin"
                facultyId={selectedFacId}
                facultyCode={selectedProfile.faculty_code}
                canManageInDpr={Boolean(
                  userHasPermission(user, "faculty_dpr") ||
                    userHasPermission(user, "ocs_scheduler") ||
                    userHasPermission(user, "user_access_management")
                )}
              />
            )}

            {drawerSection === "notices" && selectedFacId && canInspectNotices && (
              <AdminDirectoryNoticesPanel
                facultyId={selectedFacId}
                canReviewObjections={canReviewObjections}
              />
            )}
          </div>
        )}
      </SideDrawer>
    </AppShell>
  );
}
