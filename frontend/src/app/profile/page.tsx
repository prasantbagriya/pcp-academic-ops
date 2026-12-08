"use client";

import { useCallback, useEffect, useState } from "react";
import { Building2, IdCard, Search, Shield, Users, X } from "lucide-react";
import { AppShell } from "@/components/AppShell";
import { ProfileBioCard, type ProfileUpdatePayload } from "@/components/ProfileBioCard";
import { ResponsiveTabs } from "@/components/ResponsiveTabs";
import { apiRequest } from "@/lib/api";
import { useAuthGuard } from "@/lib/useAuthGuard";
import type { Campus, FullProfile } from "@/lib/types";

export default function ProfileAndDirectoryPage() {
  const { user, loading } = useAuthGuard();
  const [tab, setTab] = useState<"mine" | "directory">("mine");
  const [myProfile, setMyProfile] = useState<FullProfile | null>(null);
  const [campuses, setCampuses] = useState<Campus[]>([]);

  const [profiles, setProfiles] = useState<FullProfile[]>([]);
  const [counts, setCounts] = useState({
    ALL: 0,
    ADMIN_HEAD: 0,
    FLOOR_INCHARGE: 0,
    TEACHER: 0,
  });
  const [roleGroup, setRoleGroup] = useState<"ALL" | "TEACHER" | "FLOOR_INCHARGE" | "ADMIN_HEAD">(
    "ALL"
  );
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
  }, [roleGroup, campusId, search]);

  useEffect(() => {
    if (!user) return;
    let cancelled = false;
    Promise.resolve().then(() => {
      if (cancelled) return;
      if (typeof window !== "undefined") {
        const t = new URLSearchParams(window.location.search).get("tab");
        if (t === "directory") setTab("directory");
      }
      void loadMine();
    });
    return () => {
      cancelled = true;
    };
  }, [user, loadMine]);

  useEffect(() => {
    if (!user) return;
    const timer = setTimeout(() => {
      void loadDirectory();
    }, 150);
    return () => clearTimeout(timer);
  }, [user, loadDirectory]);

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

  async function saveTargetBio(item: FullProfile, payload: ProfileUpdatePayload) {
    const res = await apiRequest<{ success: boolean; data: { profile: FullProfile } }>(
      `/profiles/${item.kind}/${item.target_id}`,
      {
        method: "PUT",
        body: JSON.stringify(payload),
      }
    );
    setSelectedProfile(res.data.profile);
    if (myProfile && item.profile_key === myProfile.profile_key) {
      setMyProfile(res.data.profile);
    }
    await loadDirectory();
  }

  if (loading || !user) {
    return <div className="p-8 text-sm text-slate-500">Loading Profile & Bio-Data...</div>;
  }

  return (
    <AppShell
      user={user}
      title="Profiles & Complete Bio-Data"
      subtitle="Full personal & institutional bio-data for Teachers, Floor Incharges, and Academic Heads"
    >
      <div className="max-w-6xl mx-auto space-y-4">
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
              label: `All Profiles Directory (${counts.ALL})`,
              icon: <Users className="w-3.5 h-3.5" />,
            },
          ]}
        />

        {tab === "mine" &&
          (myProfile ? (
            <ProfileBioCard
              profile={myProfile}
              isAdminViewer={user.role === "ADMIN_HEAD"}
              onSave={saveMyBio}
            />
          ) : (
            <div className="card-clean rounded-xl p-8 text-center text-xs text-slate-500">
              Loading your profile bio-data...
            </div>
          ))}

        {tab === "directory" && (
          <div className="space-y-4">
            <div className="card-clean rounded-xl p-3.5 bg-white space-y-3">
              {/* Mobile-scrollable Role Filter Pills */}
              <div className="flex flex-nowrap sm:flex-wrap overflow-x-auto ocs-scroll gap-1.5">
                {[
                  { id: "ALL", label: `All (${counts.ALL})` },
                  { id: "TEACHER", label: `Teachers / Faculty (${counts.TEACHER})` },
                  { id: "FLOOR_INCHARGE", label: `Floor / House Incharges (${counts.FLOOR_INCHARGE})` },
                  { id: "ADMIN_HEAD", label: `Admin / OCS Heads (${counts.ADMIN_HEAD})` },
                ].map((r) => (
                  <button
                    key={r.id}
                    type="button"
                    onClick={() => setRoleGroup(r.id as typeof roleGroup)}
                    className={`shrink-0 whitespace-nowrap px-3 min-h-[38px] py-1.5 rounded-lg text-xs font-semibold border btn-tactile ${
                      roleGroup === r.id
                        ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                        : "bg-[#F6F8FA] text-[#010440] border-[#CCD3D9] hover:border-[#3B4FBF]"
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
                    className="w-full pl-8 pr-3 py-2 text-xs border border-[#CCD3D9] rounded-lg bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
                  />
                </div>

                <select
                  value={campusId}
                  onChange={(e) => setCampusId(e.target.value)}
                  className="px-3 py-2 text-xs border border-[#CCD3D9] rounded-lg bg-white font-medium text-[#010440] sm:w-56"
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
                    className="card-clean rounded-xl p-4 bg-white hover:border-[#3B4FBF] text-left flex flex-col justify-between gap-3 btn-tactile"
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

                    <div className="pt-2 border-t border-[#CCD3D9]/50 flex items-center justify-between text-[11px] text-slate-500">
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

      {/* Selected Profile Bio-Data Modal */}
      {selectedProfile && (
        <div
          className="fixed inset-0 z-50 bg-[#010440]/45 flex items-center justify-center p-3 sm:p-4"
          onClick={() => setSelectedProfile(null)}
        >
          <div
            className="bg-[#F6F8FA] rounded-2xl border border-[#CCD3D9] max-w-4xl w-full max-h-[90vh] overflow-y-auto ocs-scroll p-4 sm:p-5 space-y-4"
            onClick={(e) => e.stopPropagation()}
          >
            <div className="flex items-center justify-between gap-2 pb-2 border-b border-[#CCD3D9] bg-white -mx-4 -mt-4 sm:-mx-5 sm:-mt-5 px-4 sm:px-5 py-3 sticky top-0 z-10">
              <div className="min-w-0">
                <h3 className="text-sm font-bold text-[#010440] truncate">
                  {selectedProfile.name} — Full Profile & Bio-Data
                </h3>
                <p className="text-[11px] text-[#4B71BF]">{selectedProfile.role_label}</p>
              </div>
              <button
                type="button"
                onClick={() => setSelectedProfile(null)}
                aria-label="Close profile dialog"
                className="p-2 rounded-lg border border-[#CCD3D9] bg-white text-[#010440] hover:bg-[#F6F8FA] shrink-0"
              >
                <X className="w-4 h-4" />
              </button>
            </div>

            <ProfileBioCard
              key={selectedProfile.profile_key}
              profile={selectedProfile}
              isAdminViewer={user.role === "ADMIN_HEAD"}
              onSave={
                user.role === "ADMIN_HEAD" || selectedProfile.is_own_profile
                  ? (payload) => saveTargetBio(selectedProfile, payload)
                  : undefined
              }
            />
          </div>
        </div>
      )}
    </AppShell>
  );
}
