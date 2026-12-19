"use client";

import { useCallback, useEffect, useState } from "react";
import { BarChart3, BookOpenCheck, Building2, CalendarDays, Headset, IdCard, Search, Shield, Users } from "lucide-react";
import { AppShell } from "@/components/AppShell";
import { LoadingState } from "@/components/LoadingState";
import { ProfileBioCard, type ProfileUpdatePayload } from "@/components/ProfileBioCard";
import { ResponsiveTabs } from "@/components/ResponsiveTabs";
import { SideDrawer } from "@/components/SideDrawer";
import { TeacherNoticeInbox } from "@/components/TeacherNoticeInbox";
import { apiRequest, updateStoredUser } from "@/lib/api";
import { openProfileSupportEnquiry } from "@/support-desk/bugBus";
import { defaultRouteForUser, userHasPermission, useAuthGuard } from "@/lib/useAuthGuard";
import type { Campus, FullProfile } from "@/lib/types";

export default function ProfileAndDirectoryPage() {
  const { user, loading } = useAuthGuard();
  const canFullDirectory = userHasPermission(user, "profile_directory");
  const isBuildingInchargeTeamViewer =
    !canFullDirectory && Boolean(user && (user.role === "BUILDING_INCHARGE" || userHasPermission(user, "building_incharge")));
  const canViewDirectory = canFullDirectory || isBuildingInchargeTeamViewer;
  const [tab, setTab] = useState<"mine" | "directory">("mine");
  const [myProfile, setMyProfile] = useState<FullProfile | null>(null);
  const [campuses, setCampuses] = useState<Campus[]>([]);

  const [profiles, setProfiles] = useState<FullProfile[]>([]);
  const [counts, setCounts] = useState({
    ALL: 0,
    ADMIN_HEAD: 0,
    SCHEDULER: 0,
    BUILDING_INCHARGE: 0,
    FLOOR_INCHARGE: 0,
    TEACHER: 0,
  });
  const [roleGroup, setRoleGroup] = useState<
    "ALL" | "TEACHER" | "FLOOR_INCHARGE" | "BUILDING_INCHARGE" | "SCHEDULER" | "ADMIN_HEAD"
  >("ALL");
  const [campusId, setCampusId] = useState<string>("");
  const [search, setSearch] = useState("");
  const [busyDir, setBusyDir] = useState(false);

  const [selectedProfile, setSelectedProfile] = useState<FullProfile | null>(null);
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
      if (canViewDirectory && typeof window !== "undefined") {
        const t = new URLSearchParams(window.location.search).get("tab");
        if (t === "directory") setTab("directory");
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

  async function openDetail(item: FullProfile) {
    setSelectedProfile(item);
    try {
      const res = await apiRequest<{ success: boolean; data: { profile: FullProfile } }>(
        `/profiles/${item.kind}/${item.target_id}`
      );
      setSelectedProfile(res.data.profile);
    } catch {
      // keep preview item if refresh fails
    }
  }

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
          : "My Profile & Bio-Data"
      }
      subtitle={
        canFullDirectory
          ? "Manage your own bio-data and inspect permitted staff & faculty directory profiles"
          : isBuildingInchargeTeamViewer
          ? "Manage your own bio-data and inspect Floor Incharge profiles in your assigned buildings"
          : "Your complete personal and institutional bio-data record"
      }
    >
      <div className="w-full space-y-4">
        {canViewDirectory && (
          <ResponsiveTabs
            activeId={tab}
            onChange={setTab}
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
            {profileErr && (
              <div className="p-3 rounded-[4px] bg-rose-50 border border-rose-200 text-xs font-medium text-rose-800 flex items-center justify-between gap-2">
                <span>{profileErr}</span>
                <button
                  type="button"
                  onClick={() => void loadMine()}
                  className="px-2.5 py-1 rounded-[4px] bg-white border border-rose-300 text-rose-800 font-semibold"
                >
                  Retry
                </button>
              </div>
            )}

            {myProfile ? (
              <ProfileBioCard
                profile={myProfile}
                isAdminViewer={Boolean(user.is_super_admin || user.role === "ADMIN_HEAD")}
                quickActions={[
                  {
                    label: "Role Home",
                    icon: <CalendarDays className="w-3.5 h-3.5 text-[#3B4FBF]" />,
                    href: defaultRouteForUser(user),
                  },
                  ...(userHasPermission(user, "teacher_portal")
                    ? [
                        {
                          label: "My Lecture Plan",
                          icon: <BookOpenCheck className="w-3.5 h-3.5 text-[#3B4FBF]" />,
                          href: "/my-plan",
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
                  ...(userHasPermission(user, "reports_self", "reports_all_faculty", "building_incharge", "floor_manager")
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
                          onClick: () => setTab("directory"),
                        },
                      ]
                    : []),
                ]}
                onSave={saveMyBio}
                onAvatarUpdated={(updated) => setMyProfile(updated)}
              />
            ) : (
              <div className="card-clean rounded-md p-8 text-center text-xs text-slate-500">
                {profileErr ? "Could not load profile bio-data." : "Loading your profile bio-data..."}
              </div>
            )}

            {user.role === "TEACHER" && (
              <TeacherNoticeInbox
                heading="My Official Notices & Reply / Objection History"
                subtitle="View formal notices sent by Academic Head, download PDF letters, acknowledge, or file an objection within the reply timeline."
                facultyCodeFallback={user.faculty?.faculty_code || "FACULTY"}
              />
            )}

            <div className="card-clean rounded-md p-3.5 bg-white flex flex-wrap items-center justify-between gap-2 text-xs">
              <div className="flex items-center gap-2 text-[#010440]">
                <Headset className="w-4 h-4 text-[#3B4FBF] shrink-0" />
                <span>
                  Need technical help or want to send an enquiry / screenshot to Support?
                </span>
              </div>
              <button
                type="button"
                onClick={openProfileSupportEnquiry}
                className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] bg-[#010440] hover:bg-[#3B4FBF] !text-white border-0 text-xs font-semibold whitespace-nowrap shrink-0 btn-tactile"
              >
                <Headset className="w-3.5 h-3.5 text-[#99A637]" />
                Technical Support / Enquiry
              </button>
            </div>
          </div>
        )}

        {canViewDirectory && tab === "directory" && (
          <div className="space-y-4">
            <div className="card-clean rounded-xl p-3.5 bg-white space-y-3">
              {/* Mobile-Responsive Role Filter Strip (hidden when Building Incharge views only assigned Floor Incharges) */}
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
                    { id: "ADMIN_HEAD", label: `Admin Heads (${counts.ADMIN_HEAD})` },
                  ].map((r) => (
                    <button
                      key={r.id}
                      type="button"
                      onClick={() => setRoleGroup(r.id as typeof roleGroup)}
                      className={`px-3 min-h-[36px] py-1.5 rounded-[4px] text-xs font-semibold border whitespace-nowrap shrink-0 btn-tactile ${
                        roleGroup === r.id
                          ? "bg-[#3B4FBF] text-white border-[#3B4FBF] hover:border-[#3B4FBF]/45"
                          : "bg-[#F6F8FA] text-[#010440] border-slate-200 hover:border-[#3B4FBF]/45"
                      }`}
                    >
                      {r.label}
                    </button>
                  ))}
                </div>
              ) : (
                <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-[#010440] bg-[#F6F8FA] border border-slate-200 rounded-[4px] px-3 py-2">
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
                  <Search className="w-3.5 h-3.5 text-[#4B71BF] absolute left-3 top-2.5" />
                  <input
                    type="text"
                    value={search}
                    onChange={(e) => setSearch(e.target.value)}
                    placeholder={
                      isBuildingInchargeTeamViewer
                        ? "Search Floor Incharge name, EMP ID, city..."
                        : "Search name, code (RSZ, MKPC), EMP ID, qualification, subject, city..."
                    }
                    className="w-full pl-8 pr-3 py-2 text-xs border border-slate-200 rounded-lg bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
                  />
                </div>

                {canFullDirectory && !user?.wing_restricted_campus_id && campuses.length > 1 && (
                  <select
                    value={campusId}
                    onChange={(e) => setCampusId(e.target.value)}
                    className="px-3 py-2 text-xs border border-slate-200 rounded-lg bg-white font-medium text-[#010440] sm:w-56"
                  >
                    <option value="">All Campuses</option>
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
              <div className="card-clean rounded-xl p-10 text-center text-xs text-slate-500">
                Loading directory profiles...
              </div>
            ) : profiles.length === 0 ? (
              <div className="card-clean rounded-xl p-10 text-center text-xs text-slate-500">
                No matching profiles found.
              </div>
            ) : (
              <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3.5">
                {profiles.slice(0, 90).map((p) => (
                  <button
                    key={p.profile_key}
                    type="button"
                    onClick={() => void openDetail(p)}
                    className="card-interactive rounded-md p-4 text-left flex flex-col justify-between gap-3"
                  >
                    <div className="space-y-1.5 min-w-0">
                      <div className="flex flex-wrap items-center justify-between gap-1.5">
                        <div className="flex items-center gap-2 min-w-0">
                          {p.avatar_url && (
                            // eslint-disable-next-line @next/next/no-img-element
                            <img
                              src={p.avatar_url}
                              alt={p.name}
                              className="w-7 h-7 rounded-full object-cover border border-slate-200 shrink-0"
                            />
                          )}
                          {p.faculty_code ? (
                            <span className="font-mono text-xs font-bold px-2 py-0.5 rounded bg-[#3B4FBF] text-white">
                              {p.faculty_code}
                            </span>
                          ) : (
                            <span className="font-mono text-[11px] font-bold px-2 py-0.5 rounded bg-[#010440] text-white">
                              {p.role === "ADMIN_HEAD"
                                ? "ADMIN"
                                : p.role === "BUILDING_INCHARGE"
                                ? "BLDG"
                                : p.role === "SCHEDULER"
                                ? "WING"
                                : "FLOOR"}
                            </span>
                          )}
                          {(p.emp_code || p.employee_code) && (
                            <span className="font-mono text-[11px] text-slate-600 tabular-nums">
                              ID {p.emp_code || p.employee_code}
                            </span>
                          )}
                        </div>
                        <span className="text-[10px] font-bold px-2 py-0.5 rounded bg-[#99A637]/20 text-[#010440]">
                          {p.visibility_mode === "WING_SCOPED" && (p.assigned_campuses?.length || 0) > 0
                            ? p.assigned_campuses.map((c) => c.campus_code).filter(Boolean).join(", ")
                            : p.visibility_mode === "GLOBAL" &&
                                (p.role === "TEACHER" ||
                                  p.role === "FLOOR_INCHARGE" ||
                                  p.role === "BUILDING_INCHARGE")
                              ? "Global"
                              : p.home_campus?.code || "PCP"}
                          {p.assigned_building?.code ? ` · ${p.assigned_building.code}` : ""}
                        </span>
                      </div>

                      <div className="text-sm font-bold text-[#010440] truncate">{p.name}</div>
                      <div className="text-xs text-slate-600 truncate">
                        {p.designation || p.role_label} · {p.department || p.subject || "PCP"}
                        {p.assigned_floor ? ` · ${p.assigned_floor}` : ""}
                      </div>
                      <div className="text-[11px] text-[#4B71BF] truncate">
                        {p.qualification || "View full bio-data"}
                        {p.experience_years !== null ? ` · ${p.experience_years} yrs exp` : ""}
                      </div>
                    </div>

                    <div className="pt-2 border-t border-slate-200/50 flex items-center justify-between text-[11px] text-slate-500">
                      <span className="inline-flex items-center gap-1 truncate">
                        <Building2 className="w-3 h-3 shrink-0 text-[#4B71BF]" />
                        {p.city || "Sikar"}
                      </span>
                      <span className="inline-flex items-center gap-1 font-semibold text-[#3B4FBF]">
                        <Shield className="w-3 h-3" />
                        Full Bio-Data
                      </span>
                    </div>
                  </button>
                ))}
              </div>
            )}

            {profiles.length > 90 && (
              <div className="text-center text-xs text-slate-500">
                Showing first 90 of {profiles.length} matching profiles — narrow using search or filters.
              </div>
            )}
          </div>
        )}
      </div>

      {/* Right-Side Slide-Over Drawer for Selected Staff Bio-Data */}
      <SideDrawer
        open={Boolean(selectedProfile)}
        onClose={() => setSelectedProfile(null)}
        title={selectedProfile ? `${selectedProfile.name} — Full Bio-Data` : "Member Bio-Data"}
        subtitle={selectedProfile?.role_label}
        widthClass="max-w-3xl"
      >
        {selectedProfile && (
          <ProfileBioCard
            key={selectedProfile.profile_key}
            profile={selectedProfile}
            isAdminViewer={Boolean(user.is_super_admin || user.role === "ADMIN_HEAD")}
            quickActions={(() => {
              const targetFacId =
                selectedProfile.faculty_id ||
                (selectedProfile.kind === "faculty" ? selectedProfile.target_id : null);
              const canViewTeacherPlan =
                Boolean(targetFacId) &&
                (userHasPermission(user, "faculty_dpr") ||
                  userHasPermission(user, "ocs_scheduler") ||
                  userHasPermission(user, "reports_all_faculty"));
              if (!canViewTeacherPlan || !targetFacId) return [];
              return [
                {
                  label: "Lecture Plan",
                  icon: <BookOpenCheck className="w-3.5 h-3.5 text-[#3B4FBF]" />,
                  href: `/my-plan?faculty_id=${targetFacId}`,
                },
                ...(selectedProfile.faculty_code &&
                (userHasPermission(user, "faculty_dpr") ||
                  userHasPermission(user, "ocs_scheduler") ||
                  userHasPermission(user, "user_access_management"))
                  ? [
                      {
                        label: "Add / Manage Plan in DPR",
                        icon: <CalendarDays className="w-3.5 h-3.5 text-[#3B4FBF]" />,
                        href: `/faculty?code=${encodeURIComponent(selectedProfile.faculty_code)}&open=plan`,
                      },
                    ]
                  : []),
              ];
            })()}
          />
        )}
      </SideDrawer>
    </AppShell>
  );
}
