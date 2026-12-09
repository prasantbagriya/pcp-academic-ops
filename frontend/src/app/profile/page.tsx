"use client";

import { useCallback, useEffect, useState } from "react";
import { Building2, Headset, IdCard, Search, Shield, Users } from "lucide-react";
import { AppShell } from "@/components/AppShell";
import { LoadingState } from "@/components/LoadingState";
import { ProfileBioCard, type ProfileUpdatePayload } from "@/components/ProfileBioCard";
import { ResponsiveTabs } from "@/components/ResponsiveTabs";
import { SideDrawer } from "@/components/SideDrawer";
import { apiRequest } from "@/lib/api";
import { openProfileSupportEnquiry } from "@/support-desk/bugBus";
import { userHasPermission, useAuthGuard } from "@/lib/useAuthGuard";
import type { Campus, FullProfile } from "@/lib/types";

export default function ProfileAndDirectoryPage() {
  const { user, loading } = useAuthGuard();
  const canViewDirectory = userHasPermission(user, "profile_directory");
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

  const loadMine = useCallback(async () => {
    const res = await apiRequest<{
      success: boolean;
      data: { profile: FullProfile; campuses: Campus[] };
    }>("/profile");
    setMyProfile(res.data.profile);
    setCampuses(res.data.campuses || []);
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
    await loadDirectory();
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
      title={canViewDirectory ? "Profiles & Complete Bio-Data" : "My Profile & Bio-Data"}
      subtitle={
        canViewDirectory
          ? "Manage your own bio-data and inspect permitted staff & faculty directory profiles"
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
                label: `All Profiles (${counts.ALL})`,
                icon: <Users className="w-3.5 h-3.5" />,
              },
            ]}
          />
        )}

        {(tab === "mine" || !canViewDirectory) && (
          <div className="space-y-3">
            <div className="card-clean rounded-[4px] p-3 bg-white flex flex-wrap items-center justify-between gap-2 text-xs">
              <div className="flex items-center gap-2 text-[#010440]">
                <Headset className="w-4 h-4 text-[#3B4FBF] shrink-0" />
                <span>
                  Need technical help or want to send an enquiry / screenshot to Support?
                </span>
              </div>
              <button
                type="button"
                onClick={openProfileSupportEnquiry}
                className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] bg-[#010440] hover:bg-[#3B4FBF] !text-white border-0 text-xs font-semibold btn-tactile"
              >
                <Headset className="w-3.5 h-3.5 text-[#99A637]" />
                Technical Support / Enquiry
              </button>
            </div>

            {myProfile ? (
              <ProfileBioCard
                profile={myProfile}
                isAdminViewer={Boolean(user.is_super_admin || user.role === "ADMIN_HEAD")}
                onSave={saveMyBio}
              />
            ) : (
              <div className="card-clean rounded-md p-8 text-center text-xs text-slate-500">
                Loading your profile bio-data...
              </div>
            )}
          </div>
        )}

        {canViewDirectory && tab === "directory" && (
          <div className="space-y-4">
            <div className="card-clean rounded-xl p-3.5 bg-white space-y-3">
              {/* Mobile-Responsive Role Filter Grid (All buttons fit neatly on screen) */}
              <div className="grid grid-cols-2 sm:flex sm:flex-wrap gap-1.5">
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
                    className={`px-3 min-h-[38px] py-1.5 rounded-[4px] text-xs font-semibold border btn-tactile ${
                      roleGroup === r.id
                        ? "bg-[#3B4FBF] text-white border-[#3B4FBF] hover:border-[#3B4FBF]/45"
                        : "bg-[#F6F8FA] text-[#010440] border-slate-200 hover:border-[#3B4FBF]/45"
                    }`}
                  >
                    {r.label}
                  </button>
                ))}
              </div>

              <div className="flex flex-col sm:flex-row gap-2.5">
                <div className="relative flex-1">
                  <Search className="w-3.5 h-3.5 text-[#4B71BF] absolute left-3 top-2.5" />
                  <input
                    type="text"
                    value={search}
                    onChange={(e) => setSearch(e.target.value)}
                    placeholder="Search name, code (RSZ, MKPC), EMP ID, qualification, subject, city..."
                    className="w-full pl-8 pr-3 py-2 text-xs border border-slate-200 rounded-lg bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
                  />
                </div>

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
                        <div className="flex flex-wrap items-center gap-1.5">
                          {p.faculty_code ? (
                            <span className="font-mono text-xs font-bold px-2 py-0.5 rounded bg-[#3B4FBF] text-white">
                              {p.faculty_code}
                            </span>
                          ) : (
                            <span className="font-mono text-[11px] font-bold px-2 py-0.5 rounded bg-[#010440] text-white">
                              {p.role === "ADMIN_HEAD" ? "ADMIN" : "FLOOR"}
                            </span>
                          )}
                          {(p.emp_code || p.employee_code) && (
                            <span className="font-mono text-[11px] text-slate-600 tabular-nums">
                              ID {p.emp_code || p.employee_code}
                            </span>
                          )}
                        </div>
                        <span className="text-[10px] font-bold px-2 py-0.5 rounded bg-[#99A637]/20 text-[#010440]">
                          {p.home_campus?.code || "PCP"}
                        </span>
                      </div>

                      <div className="text-sm font-bold text-[#010440] truncate">{p.name}</div>
                      <div className="text-xs text-slate-600 truncate">
                        {p.designation || p.role_label} · {p.department || p.subject || "PCP"}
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
          />
        )}
      </SideDrawer>
    </AppShell>
  );
}
