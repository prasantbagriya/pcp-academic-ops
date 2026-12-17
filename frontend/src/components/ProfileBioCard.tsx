"use client";

import { useRef, useState } from "react";
import {
  Briefcase,
  Building2,
  Calendar,
  Camera,
  Edit3,
  GraduationCap,
  HeartPulse,
  Mail,
  MapPin,
  Phone,
  Save,
  Shield,
  Trash2,
  UserCheck,
  X,
} from "lucide-react";
import {
  getInitialsMonogram,
  RoleAppHomeHero,
  type HeroActionItem,
} from "@/components/RoleAppHomeHero";
import { apiRequest, updateStoredUser } from "@/lib/api";
import { formatDurationMinutes } from "@/lib/formatDuration";
import { compressAvatarUnder20Kb } from "@/lib/imageCompress";
import type { FullProfile } from "@/lib/types";

export interface ProfileUpdatePayload {
  name: string;
  phone: string | null;
  department: string | null;
  qualification: string | null;
  experience_years: number | null;
  date_of_birth: string | null;
  gender: string | null;
  blood_group: string | null;
  emergency_contact_name: string | null;
  emergency_contact_phone: string | null;
  address: string | null;
  city: string | null;
  bio_notes: string | null;
  designation?: string | null;
  subject?: string | null;
  employee_code?: string | null;
  joining_date?: string | null;
  min_daily_duty_minutes?: number | null;
}

function BioItem({
  label,
  value,
  icon,
}: {
  label: string;
  value: string | null | undefined;
  icon?: React.ReactNode;
}) {
  return (
    <div className="p-3 rounded-md bg-[#F6F8FA] border border-slate-200/75 min-w-0">
      <div className="text-xs font-medium text-slate-500 flex items-center gap-1">
        {icon}
        <span>{label}</span>
      </div>
      <div className="text-xs font-semibold text-[#010440] mt-1 break-words">
        {value && value.trim() !== "" ? value : "—"}
      </div>
    </div>
  );
}

export function ProfileBioCard({
  profile,
  isAdminViewer = false,
  quickActions = [],
  onSave,
  onAvatarUpdated,
}: {
  profile: FullProfile;
  isAdminViewer?: boolean;
  reportDate?: string;
  quickActions?: HeroActionItem[];
  onSave?: (payload: ProfileUpdatePayload) => Promise<void>;
  onAvatarUpdated?: (updatedProfile: FullProfile) => void;
}) {
  const [editing, setEditing] = useState(false);
  const [saving, setSaving] = useState(false);
  const [photoBusy, setPhotoBusy] = useState(false);
  const fileInputRef = useRef<HTMLInputElement | null>(null);
  const [saveFeedback, setSaveFeedback] = useState<{ type: "ok" | "err"; text: string } | null>(null);

  const [name, setName] = useState(profile.name);
  const [phone, setPhone] = useState(profile.phone || "");
  const [department, setDepartment] = useState(profile.department || "");
  const [qualification, setQualification] = useState(profile.qualification || "");
  const [experienceYears, setExperienceYears] = useState(
    profile.experience_years !== null ? String(profile.experience_years) : ""
  );
  const [dob, setDob] = useState(profile.date_of_birth || "");
  const [gender, setGender] = useState(profile.gender || "");
  const [bloodGroup, setBloodGroup] = useState(profile.blood_group || "");
  const [emergName, setEmergName] = useState(profile.emergency_contact_name || "");
  const [emergPhone, setEmergPhone] = useState(profile.emergency_contact_phone || "");
  const [city, setCity] = useState(profile.city || "");
  const [address, setAddress] = useState(profile.address || "");
  const [bioNotes, setBioNotes] = useState(profile.bio_notes || "");

  // Admin-editable institutional fields
  const [designation, setDesignation] = useState(profile.designation || "");
  const [subject, setSubject] = useState(profile.subject || "");
  const [empCode, setEmpCode] = useState(profile.employee_code || profile.emp_code || "");
  const [joiningDate, setJoiningDate] = useState(profile.joining_date || "");
  const [minDutyMinutes, setMinDutyMinutes] = useState(
    profile.min_daily_duty_minutes ? String(profile.min_daily_duty_minutes) : ""
  );

  function startEdit() {
    setName(profile.name);
    setPhone(profile.phone || "");
    setDepartment(profile.department || "");
    setQualification(profile.qualification || "");
    setExperienceYears(
      profile.experience_years !== null ? String(profile.experience_years) : ""
    );
    setDob(profile.date_of_birth || "");
    setGender(profile.gender || "");
    setBloodGroup(profile.blood_group || "");
    setEmergName(profile.emergency_contact_name || "");
    setEmergPhone(profile.emergency_contact_phone || "");
    setCity(profile.city || "");
    setAddress(profile.address || "");
    setBioNotes(profile.bio_notes || "");
    setDesignation(profile.designation || "");
    setSubject(profile.subject || "");
    setEmpCode(profile.employee_code || profile.emp_code || "");
    setJoiningDate(profile.joining_date || "");
    setMinDutyMinutes(
      profile.min_daily_duty_minutes ? String(profile.min_daily_duty_minutes) : ""
    );
    setSaveFeedback(null);
    setEditing(true);
  }

  async function handleSave(e: React.FormEvent) {
    e.preventDefault();
    if (!onSave) return;
    setSaving(true);
    setSaveFeedback(null);
    try {
      const payload: ProfileUpdatePayload = {
        name: name.trim(),
        phone: phone.trim() || null,
        department: department.trim() || null,
        qualification: qualification.trim() || null,
        experience_years: experienceYears !== "" ? Number(experienceYears) : null,
        date_of_birth: dob || null,
        gender: gender || null,
        blood_group: bloodGroup.trim() || null,
        emergency_contact_name: emergName.trim() || null,
        emergency_contact_phone: emergPhone.trim() || null,
        address: address.trim() || null,
        city: city.trim() || null,
        bio_notes: bioNotes.trim() || null,
      };
      if (isAdminViewer) {
        payload.designation = designation.trim() || null;
        payload.subject = subject.trim() || null;
        payload.employee_code = empCode.trim() || null;
        payload.joining_date = joiningDate || null;
        payload.min_daily_duty_minutes = minDutyMinutes ? Number(minDutyMinutes) : null;
      }
      await onSave(payload);
      setEditing(false);
      setSaveFeedback({ type: "ok", text: "Bio-Data profile updated successfully." });
    } catch (err) {
      setSaveFeedback({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to save bio-data.",
      });
    } finally {
      setSaving(false);
    }
  }

  const dutyHours = profile.min_daily_duty_minutes
    ? `${formatDurationMinutes(profile.min_daily_duty_minutes)}/day`
    : "Role Standard";

  async function handlePhotoSelected(e: React.ChangeEvent<HTMLInputElement>) {
    const file = e.target.files?.[0];
    e.target.value = "";
    if (!file) return;
    setPhotoBusy(true);
    setSaveFeedback(null);
    try {
      const compressed = await compressAvatarUnder20Kb(file);
      const res = await apiRequest<{
        success: boolean;
        message?: string;
        data: { avatar_url: string | null; profile: FullProfile };
      }>("/profile/avatar", {
        method: "POST",
        body: JSON.stringify({ avatar_data: compressed.dataUrl }),
      });
      updateStoredUser({ avatar_url: res.data.avatar_url });
      onAvatarUpdated?.(res.data.profile);
      setSaveFeedback({
        type: "ok",
        text: `Profile photo saved (${compressed.kb} KB <= 20 KB, ${compressed.width}×${compressed.height}px).`,
      });
    } catch (err) {
      setSaveFeedback({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to compress and upload profile photo.",
      });
    } finally {
      setPhotoBusy(false);
    }
  }

  async function handlePhotoRemove() {
    setPhotoBusy(true);
    setSaveFeedback(null);
    try {
      const res = await apiRequest<{
        success: boolean;
        data: { avatar_url: string | null; profile: FullProfile };
      }>("/profile/avatar", {
        method: "DELETE",
      });
      updateStoredUser({ avatar_url: null });
      onAvatarUpdated?.(res.data.profile);
      setSaveFeedback({ type: "ok", text: "Profile photo removed." });
    } catch (err) {
      setSaveFeedback({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to remove profile photo.",
      });
    } finally {
      setPhotoBusy(false);
    }
  }

  const buildingSummary =
    profile.assigned_buildings && profile.assigned_buildings.length > 0
      ? profile.assigned_buildings.map((b) => b.code).join(", ")
      : profile.assigned_building?.code;
  const heroRoleCode =
    profile.faculty_code ||
    (profile.role === "BUILDING_INCHARGE"
      ? "BI"
      : profile.role === "FLOOR_INCHARGE"
      ? "FLR"
      : profile.role === "SCHEDULER"
      ? "SCH"
      : profile.role === "ADMIN_HEAD"
      ? "AH"
      : undefined);

  return (
    <div className="space-y-4">
      {/* App-Style Profile Home Identity Hero */}
      <RoleAppHomeHero
        monogram={getInitialsMonogram(profile.name, heroRoleCode)}
        avatarUrl={profile.avatar_url}
        eyebrow={`${profile.role_label} · Bio-Data & Assignments`}
        title={profile.name}
        subtitle={`${profile.designation || profile.role_label} · ${
          profile.department || profile.subject || "PCP Institute"
        }${profile.home_campus ? ` · ${profile.home_campus.code}` : ""}${
          buildingSummary ? ` · ${buildingSummary}` : ""
        }${profile.assigned_floor ? ` · ${profile.assigned_floor}` : ""}`}
        badges={[
          ...(profile.faculty_code ? [{ label: profile.faculty_code, accent: "cobalt" as const }] : []),
          ...(profile.emp_code || profile.employee_code
            ? [{ label: `ID ${profile.emp_code || profile.employee_code}`, accent: "dark" as const }]
            : []),
          ...(profile.home_campus ? [{ label: profile.home_campus.code, accent: "olive" as const }] : []),
          ...(profile.is_hod_excluded ? [{ label: "HOD / Leadership", accent: "dark" as const }] : []),
          ...(profile.stats && (profile.stats.question_papers_pending || 0) > 0
            ? [
                {
                  label: `Q. Papers Pending: ${profile.stats.question_papers_pending}${
                    (profile.stats.question_papers_overdue || 0) > 0
                      ? ` (${profile.stats.question_papers_overdue} Overdue)`
                      : ""
                  }`,
                  accent:
                    (profile.stats.question_papers_overdue || 0) > 0
                      ? ("dark" as const)
                      : ("cobalt" as const),
                },
              ]
            : []),
        ]}
        rightSlot={
          <div className="flex flex-wrap items-center gap-1.5">
            {profile.is_own_profile && (
              <>
                <input
                  ref={fileInputRef}
                  type="file"
                  accept="image/jpeg,image/png,image/webp"
                  className="hidden"
                  onChange={handlePhotoSelected}
                />
                <button
                  type="button"
                  disabled={photoBusy}
                  onClick={() => fileInputRef.current?.click()}
                  title="Auto-compresses photo under 20 KB"
                  className="inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-[4px] border border-slate-200 bg-[#F6F8FA] hover:bg-white hover:border-[#3B4FBF]/45 text-[#010440] text-xs font-semibold whitespace-nowrap btn-tactile disabled:opacity-60"
                >
                  <Camera className="w-3.5 h-3.5 text-[#3B4FBF]" />
                  {photoBusy ? "Compressing..." : profile.avatar_url ? "Change Photo (<20 KB)" : "Upload Photo (<20 KB)"}
                </button>
                {profile.avatar_url && (
                  <button
                    type="button"
                    disabled={photoBusy}
                    onClick={() => void handlePhotoRemove()}
                    title="Remove Profile Photo"
                    aria-label="Remove Profile Photo"
                    className="inline-flex items-center justify-center p-1.5 rounded-[4px] border border-slate-200 bg-white hover:bg-rose-50 hover:border-rose-300 text-slate-600 hover:text-rose-700 text-xs btn-tactile disabled:opacity-60"
                  >
                    <Trash2 className="w-3.5 h-3.5" />
                  </button>
                )}
              </>
            )}
            {profile.can_edit && onSave && !editing && (
              <button
                type="button"
                onClick={startEdit}
                className="inline-flex items-center justify-center gap-1.5 px-3.5 py-1.5 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold whitespace-nowrap btn-tactile"
              >
                <Edit3 className="w-3.5 h-3.5" />
                Edit Bio-Data
              </button>
            )}
          </div>
        }
        stats={
          profile.stats
            ? [
                {
                  label: "Total Duties",
                  value: String(profile.stats.total_scheduled_tasks),
                  sub: dutyHours,
                },
                {
                  label: "EOD Logs",
                  value: String(profile.stats.eod_submitted_count),
                  sub: profile.role === "TEACHER" ? "Daily DPR" : "Logged entries",
                  tone: "olive",
                },
                {
                  label: "Open Resolutions",
                  value: String(profile.stats.open_resolutions_count),
                  sub: "Pending review",
                  tone: profile.stats.open_resolutions_count > 0 ? "amber" : "default",
                },
                {
                  label: "Notices & Papers",
                  value: String(profile.stats.notices_count),
                  sub:
                    (profile.stats.question_papers_total ?? 0) > 0
                      ? `${profile.stats.question_papers_total} Q. Papers (${profile.stats.question_papers_pending ?? 0} pend)`
                      : profile.city || "Sikar",
                },
              ]
            : [
                {
                  label: "Role",
                  value: profile.role_label,
                  sub: profile.department || profile.subject || "PCP Operations",
                  tone: "cobalt",
                },
                {
                  label: "Campus / Scope",
                  value: profile.home_campus?.code || "PCP",
                  sub: buildingSummary || profile.assigned_floor || "Assigned",
                  tone: "olive",
                },
                {
                  label: "Contact",
                  value: profile.phone || "Not set",
                  sub: profile.email || undefined,
                },
                {
                  label: "City / Shift",
                  value: profile.city || "Sikar",
                  sub:
                    profile.default_shift_start && profile.default_shift_end
                      ? `${profile.default_shift_start}–${profile.default_shift_end}`
                      : dutyHours,
                },
              ]
        }
        actions={quickActions}
        footerNote={
          saveFeedback ? (
            <div
              className={`px-3 py-2 rounded-[4px] border text-xs font-semibold ${
                saveFeedback.type === "ok"
                  ? "bg-[#99A637]/15 border-[#99A637] text-[#010440]"
                  : "bg-rose-50 border-rose-300 text-rose-800"
              }`}
            >
              {saveFeedback.text}
            </div>
          ) : undefined
        }
      />

      {editing ? (
        <form onSubmit={handleSave} className="card-clean rounded-xl p-4 sm:p-5 bg-white space-y-4">
          <div className="flex items-center justify-between gap-2 pb-2 border-b border-slate-200/60">
            <h3 className="text-sm font-bold text-[#010440]">Edit Complete Bio-Data</h3>
            <button
              type="button"
              onClick={() => setEditing(false)}
              className="inline-flex items-center gap-1 px-3 py-1.5 rounded-[4px] border border-slate-200 hover:border-[#3B4FBF]/45 text-xs font-semibold text-[#010440] hover:bg-[#F6F8FA] btn-tactile"
            >
              <X className="w-3.5 h-3.5" />
              Cancel
            </button>
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 text-xs">
            <label className="space-y-1">
              <span className="font-semibold text-[#010440] block">Full Name *</span>
              <input
                type="text"
                required
                value={name}
                onChange={(e) => setName(e.target.value)}
                className="w-full px-3 py-2 border border-slate-200 rounded-lg bg-white text-[#010440]"
              />
            </label>

            <label className="space-y-1">
              <span className="font-semibold text-[#010440] block">Mobile Phone</span>
              <input
                type="text"
                value={phone}
                onChange={(e) => setPhone(e.target.value)}
                placeholder="+91 98XXXXXXXX"
                className="w-full px-3 py-2 border border-slate-200 rounded-lg bg-white text-[#010440]"
              />
            </label>

            <label className="space-y-1">
              <span className="font-semibold text-[#010440] block">Department</span>
              <input
                type="text"
                value={department}
                onChange={(e) => setDepartment(e.target.value)}
                placeholder="e.g. NEET Biology / Floor Operations"
                className="w-full px-3 py-2 border border-slate-200 rounded-lg bg-white text-[#010440]"
              />
            </label>

            <label className="space-y-1">
              <span className="font-semibold text-[#010440] block">Academic Qualification</span>
              <input
                type="text"
                value={qualification}
                onChange={(e) => setQualification(e.target.value)}
                placeholder="e.g. M.Sc., B.Tech IIT, Ph.D."
                className="w-full px-3 py-2 border border-slate-200 rounded-lg bg-white text-[#010440]"
              />
            </label>

            <label className="space-y-1">
              <span className="font-semibold text-[#010440] block">Experience (Years)</span>
              <input
                type="number"
                min={0}
                max={65}
                value={experienceYears}
                onChange={(e) => setExperienceYears(e.target.value)}
                className="w-full px-3 py-2 border border-slate-200 rounded-lg bg-white text-[#010440] tabular-nums"
              />
            </label>

            <label className="space-y-1">
              <span className="font-semibold text-[#010440] block">City</span>
              <input
                type="text"
                value={city}
                onChange={(e) => setCity(e.target.value)}
                placeholder="Sikar / Jaipur"
                className="w-full px-3 py-2 border border-slate-200 rounded-lg bg-white text-[#010440]"
              />
            </label>

            <label className="space-y-1">
              <span className="font-semibold text-[#010440] block">Date of Birth</span>
              <input
                type="date"
                value={dob}
                onChange={(e) => setDob(e.target.value)}
                className="w-full px-3 py-2 border border-slate-200 rounded-lg bg-white text-[#010440] tabular-nums"
              />
            </label>

            <label className="space-y-1">
              <span className="font-semibold text-[#010440] block">Gender</span>
              <select
                value={gender}
                onChange={(e) => setGender(e.target.value)}
                className="w-full px-3 py-2 border border-slate-200 rounded-lg bg-white text-[#010440]"
              >
                <option value="">Select</option>
                <option value="Male">Male</option>
                <option value="Female">Female</option>
                <option value="Other">Other</option>
                <option value="Prefer not to say">Prefer not to say</option>
              </select>
            </label>

            <label className="space-y-1">
              <span className="font-semibold text-[#010440] block">Blood Group</span>
              <input
                type="text"
                value={bloodGroup}
                onChange={(e) => setBloodGroup(e.target.value)}
                placeholder="e.g. B+, O+"
                className="w-full px-3 py-2 border border-slate-200 rounded-lg bg-white text-[#010440]"
              />
            </label>

            <label className="space-y-1">
              <span className="font-semibold text-[#010440] block">Emergency Contact Name</span>
              <input
                type="text"
                value={emergName}
                onChange={(e) => setEmergName(e.target.value)}
                className="w-full px-3 py-2 border border-slate-200 rounded-lg bg-white text-[#010440]"
              />
            </label>

            <label className="space-y-1">
              <span className="font-semibold text-[#010440] block">Emergency Contact Phone</span>
              <input
                type="text"
                value={emergPhone}
                onChange={(e) => setEmergPhone(e.target.value)}
                className="w-full px-3 py-2 border border-slate-200 rounded-lg bg-white text-[#010440]"
              />
            </label>

            {isAdminViewer && (
              <>
                <label className="space-y-1">
                  <span className="font-semibold text-[#3B4FBF] block">Designation (Admin)</span>
                  <input
                    type="text"
                    value={designation}
                    onChange={(e) => setDesignation(e.target.value)}
                    className="w-full px-3 py-2 border border-slate-200 rounded-lg bg-white text-[#010440]"
                  />
                </label>

                <label className="space-y-1">
                  <span className="font-semibold text-[#3B4FBF] block">Subject (Admin)</span>
                  <input
                    type="text"
                    value={subject}
                    onChange={(e) => setSubject(e.target.value)}
                    className="w-full px-3 py-2 border border-slate-200 rounded-lg bg-white text-[#010440]"
                  />
                </label>

                <label className="space-y-1">
                  <span className="font-semibold text-[#3B4FBF] block">EMP / Staff ID (Admin)</span>
                  <input
                    type="text"
                    value={empCode}
                    onChange={(e) => setEmpCode(e.target.value)}
                    className="w-full px-3 py-2 border border-slate-200 rounded-lg bg-white text-[#010440]"
                  />
                </label>

                <label className="space-y-1">
                  <span className="font-semibold text-[#3B4FBF] block">Joining Date (Admin)</span>
                  <input
                    type="date"
                    value={joiningDate}
                    onChange={(e) => setJoiningDate(e.target.value)}
                    className="w-full px-3 py-2 border border-slate-200 rounded-lg bg-white text-[#010440] tabular-nums"
                  />
                </label>

                <label className="space-y-1">
                  <span className="font-semibold text-[#3B4FBF] block">
                    Min Duty Minutes/Day (Admin)
                  </span>
                  <input
                    type="number"
                    min={60}
                    max={960}
                    value={minDutyMinutes}
                    onChange={(e) => setMinDutyMinutes(e.target.value)}
                    className="w-full px-3 py-2 border border-slate-200 rounded-lg bg-white text-[#010440] tabular-nums"
                  />
                </label>
              </>
            )}
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 text-xs">
            <label className="space-y-1">
              <span className="font-semibold text-[#010440] block">Residential Address</span>
              <input
                type="text"
                value={address}
                onChange={(e) => setAddress(e.target.value)}
                placeholder="Street / Sector / Quarters"
                className="w-full px-3 py-2 border border-slate-200 rounded-lg bg-white text-[#010440]"
              />
            </label>

            <label className="space-y-1">
              <span className="font-semibold text-[#010440] block">Academic / Professional Bio</span>
              <textarea
                rows={2}
                value={bioNotes}
                onChange={(e) => setBioNotes(e.target.value)}
                placeholder="Achievements, specialized batches, Olympiad mentorship..."
                className="w-full px-3 py-2 border border-slate-200 rounded-lg bg-white text-[#010440]"
              />
            </label>
          </div>

          <div className="flex justify-end gap-2">
            <button
              type="button"
              onClick={() => setEditing(false)}
              className="px-3.5 py-1.5 rounded-[4px] border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-xs font-semibold text-[#010440] btn-tactile"
            >
              Cancel
            </button>
            <button
              type="submit"
              disabled={saving}
              className="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile disabled:opacity-60"
            >
              <Save className="w-3.5 h-3.5" />
              {saving ? "Saving..." : "Save Bio-Data"}
            </button>
          </div>
        </form>
      ) : (
        <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
          {/* Academic & Institutional Bio */}
          <div className="card-clean rounded-lg p-4 sm:p-5 bg-white space-y-3">
            <h3 className="text-[13px] font-semibold text-[#010440] flex items-center gap-1.5">
              <Briefcase className="w-3.5 h-3.5 text-slate-500" strokeWidth={1.6} />
              Institutional &amp; Academic Bio-Data
            </h3>

            <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
              <BioItem label="Full Name" value={profile.name} icon={<UserCheck className="w-3 h-3" />} />
              <BioItem
                label="Faculty / Staff Code"
                value={[profile.faculty_code, profile.emp_code || profile.employee_code]
                  .filter(Boolean)
                  .join(" · ")}
                icon={<Shield className="w-3 h-3" />}
              />
              <BioItem label="Designation" value={profile.designation} />
              <BioItem label="Subject / Specialization" value={profile.subject || "Operations"} />
              <BioItem label="Department" value={profile.department} />
              <BioItem
                label="Qualification"
                value={profile.qualification}
                icon={<GraduationCap className="w-3 h-3" />}
              />
              <BioItem
                label="Experience"
                value={
                  profile.experience_years !== null ? `${profile.experience_years} Years` : null
                }
              />
              <BioItem label="Daily Duty Norm" value={dutyHours} />
              <BioItem
                label="Default Shift"
                value={
                  profile.default_shift_start && profile.default_shift_end
                    ? `${profile.default_shift_start} – ${profile.default_shift_end}`
                    : null
                }
              />
              <BioItem
                label="Joining Date"
                value={profile.joining_date}
                icon={<Calendar className="w-3 h-3" />}
              />
              {(profile.assigned_building || profile.assigned_floor || (profile.assigned_buildings && profile.assigned_buildings.length > 0)) && (
                <BioItem
                  label="Assigned Building / Floor"
                  value={[
                    profile.assigned_buildings && profile.assigned_buildings.length > 0
                      ? profile.assigned_buildings.map((b) => b.code).join(", ")
                      : profile.assigned_building?.code,
                    profile.assigned_floor,
                  ]
                    .filter(Boolean)
                    .join(" · ")}
                  icon={<Building2 className="w-3 h-3" />}
                />
              )}
            </div>

            {profile.assigned_campuses.length > 0 && (
              <div className="pt-2 border-t border-slate-200/60">
                <div className="text-xs font-medium text-slate-500 mb-2 flex items-center gap-1">
                  <Building2 className="w-3 h-3" strokeWidth={1.6} />
                  Assigned Campuses &amp; Divisions
                </div>
                <div className="flex flex-wrap gap-1.5">
                  {profile.assigned_campuses.map((c, idx) => (
                    <span
                      key={`${c.campus_id}-${c.division}-${idx}`}
                      className={`px-2.5 py-1 rounded-md border text-[11px] font-semibold ${
                        c.is_primary
                          ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                          : "bg-[#F6F8FA] text-[#010440] border-slate-200"
                      }`}
                    >
                      {c.campus_code || c.campus_name}
                      {c.division && c.division !== "ALL" ? ` (${c.division})` : ""}
                      {c.is_primary ? " · Primary" : ""}
                    </span>
                  ))}
                </div>
              </div>
            )}

            {profile.legacy_name_variants.length > 1 && (
              <div className="text-[11px] text-slate-600 pt-1">
                Sheet Variants:{" "}
                <span className="font-mono text-[#010440]">
                  {profile.legacy_name_variants.join(" / ")}
                </span>
              </div>
            )}
          </div>

          {/* Personal & Contact Bio-Data */}
          <div className="card-clean rounded-lg p-4 sm:p-5 bg-white space-y-3">
            <h3 className="text-[13px] font-semibold text-[#010440] flex items-center gap-1.5">
              <Mail className="w-3.5 h-3.5 text-slate-500" strokeWidth={1.6} />
              Contact &amp; Personal Bio-Data
            </h3>

            <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
              <BioItem label="Work Email" value={profile.email} icon={<Mail className="w-3 h-3" />} />
              <BioItem label="Mobile Number" value={profile.phone} icon={<Phone className="w-3 h-3" />} />
              <BioItem label="City" value={profile.city} icon={<MapPin className="w-3 h-3" />} />
              <BioItem label="Gender" value={profile.gender} />
              {profile.can_view_private && (
                <>
                  <BioItem label="Date of Birth" value={profile.date_of_birth} />
                  <BioItem
                    label="Blood Group"
                    value={profile.blood_group}
                    icon={<HeartPulse className="w-3 h-3" />}
                  />
                  <BioItem
                    label="Emergency Contact"
                    value={
                      profile.emergency_contact_name
                        ? `${profile.emergency_contact_name}${
                            profile.emergency_contact_phone
                              ? ` (${profile.emergency_contact_phone})`
                              : ""
                          }`
                        : null
                    }
                  />
                  <BioItem label="Residential Address" value={profile.address} />
                </>
              )}
            </div>

            {!profile.can_view_private && (
              <div className="px-3 py-2 rounded-lg bg-[#F6F8FA] border border-slate-200 text-[11px] text-slate-500">
                Personal DOB, blood group, and home address are private to the profile owner & Academic Head.
              </div>
            )}

            <div className="p-3 rounded-md bg-[#F6F8FA] border border-slate-200/75">
              <div className="text-xs font-medium text-slate-500">
                Bio / Summary Notes
              </div>
              <p className="text-xs text-[#010440] mt-1 whitespace-pre-line">
                {profile.bio_notes ||
                  `${profile.name} (${profile.role_label}) — active at ${
                    profile.home_campus?.name || "PCP Academic Operations"
                  }.`}
              </p>
            </div>
          </div>
        </div>
      )}
    </div>
  );
}
