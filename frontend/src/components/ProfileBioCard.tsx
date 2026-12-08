"use client";

import { useState } from "react";
import {
  Briefcase,
  Building2,
  Calendar,
  Download,
  Edit3,
  GraduationCap,
  HeartPulse,
  Mail,
  MapPin,
  Phone,
  Save,
  Shield,
  UserCheck,
  X,
} from "lucide-react";
import { downloadTeacherReportPdf } from "@/lib/api";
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
    <div className="p-3 rounded-lg bg-[#F6F8FA] border border-[#CCD3D9]/75 min-w-0">
      <div className="text-[10px] uppercase tracking-wider font-bold text-[#4B71BF] flex items-center gap-1">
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
  reportDate = "2026-12-08",
  onSave,
}: {
  profile: FullProfile;
  isAdminViewer?: boolean;
  reportDate?: string;
  onSave?: (payload: ProfileUpdatePayload) => Promise<void>;
}) {
  const [editing, setEditing] = useState(false);
  const [saving, setSaving] = useState(false);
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
    ? `${(profile.min_daily_duty_minutes / 60).toFixed(1)} hrs/day`
    : "Role Standard";

  return (
    <div className="space-y-4">
      {/* Header Identity Banner */}
      <div className="card-clean rounded-xl p-4 sm:p-5 bg-white space-y-4">
        <div className="flex flex-col sm:flex-row sm:items-start justify-between gap-4">
          <div className="space-y-2 min-w-0">
            <div className="flex flex-wrap items-center gap-1.5">
              {profile.faculty_code && (
                <span className="font-mono text-xs font-bold px-2.5 py-0.5 rounded bg-[#3B4FBF] text-white">
                  {profile.faculty_code}
                </span>
              )}
              {(profile.emp_code || profile.employee_code) && (
                <span className="font-mono text-xs font-semibold px-2.5 py-0.5 rounded bg-[#F6F8FA] border border-[#CCD3D9] text-[#010440] tabular-nums">
                  ID {profile.emp_code || profile.employee_code}
                </span>
              )}
              <span className="text-[11px] font-bold px-2.5 py-0.5 rounded bg-[#99A637]/20 border border-[#99A637] text-[#010440]">
                {profile.role_label}
              </span>
              {profile.is_hod_excluded && (
                <span className="text-[11px] font-semibold px-2 py-0.5 rounded bg-[#010440] text-white">
                  HOD / Leadership
                </span>
              )}
            </div>

            <h2 className="text-lg sm:text-xl font-bold text-[#010440] break-words">
              {profile.name}
            </h2>

            <p className="text-xs text-slate-600 flex flex-wrap items-center gap-x-2 gap-y-1">
              <span>{profile.designation || profile.role_label}</span>
              <span>·</span>
              <span>{profile.department || profile.subject || "PCP Institute"}</span>
              {profile.home_campus && (
                <>
                  <span>·</span>
                  <span className="font-semibold text-[#3B4FBF]">
                    {profile.home_campus.code} — {profile.home_campus.name}
                  </span>
                </>
              )}
            </p>
          </div>

          <div className="flex flex-wrap items-center gap-2 shrink-0">
            {profile.faculty_id && profile.faculty_code && (
              <button
                type="button"
                onClick={() =>
                  void downloadTeacherReportPdf(
                    reportDate,
                    profile.faculty_code || "REPORT",
                    isAdminViewer ? profile.faculty_id || undefined : undefined
                  )
                }
                className="inline-flex items-center gap-1.5 px-3 py-2 rounded-[4px] border-2 border-[#99A637] hover:border-[#010440] bg-[#99A637] hover:bg-[#88942e] text-[#010440] text-xs font-semibold btn-tactile"
              >
                <Download className="w-3.5 h-3.5" />
                PDF Bio & Report
              </button>
            )}

            {profile.can_edit && onSave && !editing && (
              <button
                type="button"
                onClick={startEdit}
                className="inline-flex items-center gap-1.5 px-3 py-2 rounded-[4px] border-2 border-[#3B4FBF] hover:border-[#010440] bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile"
              >
                <Edit3 className="w-3.5 h-3.5" />
                Edit Bio-Data
              </button>
            )}
          </div>
        </div>

        {saveFeedback && (
          <div
            className={`px-3.5 py-2.5 rounded-lg border text-xs font-semibold ${
              saveFeedback.type === "ok"
                ? "bg-[#99A637]/15 border-[#99A637] text-[#010440]"
                : "bg-rose-50 border-rose-300 text-rose-800"
            }`}
          >
            {saveFeedback.text}
          </div>
        )}

        {profile.stats && (
          <div className="grid grid-cols-2 sm:grid-cols-4 gap-2.5 pt-2 border-t border-[#CCD3D9]/60 tabular-nums">
            <div className="p-2.5 rounded-lg bg-[#F6F8FA] border border-[#CCD3D9]">
              <div className="text-[10px] font-bold uppercase text-[#4B71BF]">Total Duties</div>
              <div className="text-base font-bold text-[#010440]">
                {profile.stats.total_scheduled_tasks}
              </div>
            </div>
            <div className="p-2.5 rounded-lg bg-[#99A637]/15 border border-[#99A637]">
              <div className="text-[10px] font-bold uppercase text-[#010440]">EOD Logs</div>
              <div className="text-base font-bold text-[#010440]">
                {profile.stats.eod_submitted_count}
              </div>
            </div>
            <div className="p-2.5 rounded-lg bg-[#F6F8FA] border border-[#CCD3D9]">
              <div className="text-[10px] font-bold uppercase text-[#4B71BF]">
                Open Resolutions
              </div>
              <div className="text-base font-bold text-[#010440]">
                {profile.stats.open_resolutions_count}
              </div>
            </div>
            <div className="p-2.5 rounded-lg bg-[#F6F8FA] border border-[#CCD3D9]">
              <div className="text-[10px] font-bold uppercase text-[#4B71BF]">Notices</div>
              <div className="text-base font-bold text-[#010440]">
                {profile.stats.notices_count}
              </div>
            </div>
          </div>
        )}
      </div>

      {editing ? (
        <form onSubmit={handleSave} className="card-clean rounded-xl p-4 sm:p-5 bg-white space-y-4">
          <div className="flex items-center justify-between gap-2 pb-2 border-b border-[#CCD3D9]/60">
            <h3 className="text-sm font-bold text-[#010440]">Edit Complete Bio-Data</h3>
            <button
              type="button"
              onClick={() => setEditing(false)}
              className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border border-[#CCD3D9] text-xs font-semibold text-[#010440] hover:bg-[#F6F8FA]"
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
                className="w-full px-3 py-2 border border-[#CCD3D9] rounded-lg bg-white text-[#010440]"
              />
            </label>

            <label className="space-y-1">
              <span className="font-semibold text-[#010440] block">Mobile Phone</span>
              <input
                type="text"
                value={phone}
                onChange={(e) => setPhone(e.target.value)}
                placeholder="+91 98XXXXXXXX"
                className="w-full px-3 py-2 border border-[#CCD3D9] rounded-lg bg-white text-[#010440]"
              />
            </label>

            <label className="space-y-1">
              <span className="font-semibold text-[#010440] block">Department</span>
              <input
                type="text"
                value={department}
                onChange={(e) => setDepartment(e.target.value)}
                placeholder="e.g. NEET Biology / Floor Operations"
                className="w-full px-3 py-2 border border-[#CCD3D9] rounded-lg bg-white text-[#010440]"
              />
            </label>

            <label className="space-y-1">
              <span className="font-semibold text-[#010440] block">Academic Qualification</span>
              <input
                type="text"
                value={qualification}
                onChange={(e) => setQualification(e.target.value)}
                placeholder="e.g. M.Sc., B.Tech IIT, Ph.D."
                className="w-full px-3 py-2 border border-[#CCD3D9] rounded-lg bg-white text-[#010440]"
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
                className="w-full px-3 py-2 border border-[#CCD3D9] rounded-lg bg-white text-[#010440] tabular-nums"
              />
            </label>

            <label className="space-y-1">
              <span className="font-semibold text-[#010440] block">City</span>
              <input
                type="text"
                value={city}
                onChange={(e) => setCity(e.target.value)}
                placeholder="Sikar / Jaipur"
                className="w-full px-3 py-2 border border-[#CCD3D9] rounded-lg bg-white text-[#010440]"
              />
            </label>

            <label className="space-y-1">
              <span className="font-semibold text-[#010440] block">Date of Birth</span>
              <input
                type="date"
                value={dob}
                onChange={(e) => setDob(e.target.value)}
                className="w-full px-3 py-2 border border-[#CCD3D9] rounded-lg bg-white text-[#010440] tabular-nums"
              />
            </label>

            <label className="space-y-1">
              <span className="font-semibold text-[#010440] block">Gender</span>
              <select
                value={gender}
                onChange={(e) => setGender(e.target.value)}
                className="w-full px-3 py-2 border border-[#CCD3D9] rounded-lg bg-white text-[#010440]"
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
                className="w-full px-3 py-2 border border-[#CCD3D9] rounded-lg bg-white text-[#010440]"
              />
            </label>

            <label className="space-y-1">
              <span className="font-semibold text-[#010440] block">Emergency Contact Name</span>
              <input
                type="text"
                value={emergName}
                onChange={(e) => setEmergName(e.target.value)}
                className="w-full px-3 py-2 border border-[#CCD3D9] rounded-lg bg-white text-[#010440]"
              />
            </label>

            <label className="space-y-1">
              <span className="font-semibold text-[#010440] block">Emergency Contact Phone</span>
              <input
                type="text"
                value={emergPhone}
                onChange={(e) => setEmergPhone(e.target.value)}
                className="w-full px-3 py-2 border border-[#CCD3D9] rounded-lg bg-white text-[#010440]"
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
                    className="w-full px-3 py-2 border border-[#CCD3D9] rounded-lg bg-white text-[#010440]"
                  />
                </label>

                <label className="space-y-1">
                  <span className="font-semibold text-[#3B4FBF] block">Subject (Admin)</span>
                  <input
                    type="text"
                    value={subject}
                    onChange={(e) => setSubject(e.target.value)}
                    className="w-full px-3 py-2 border border-[#CCD3D9] rounded-lg bg-white text-[#010440]"
                  />
                </label>

                <label className="space-y-1">
                  <span className="font-semibold text-[#3B4FBF] block">EMP / Staff ID (Admin)</span>
                  <input
                    type="text"
                    value={empCode}
                    onChange={(e) => setEmpCode(e.target.value)}
                    className="w-full px-3 py-2 border border-[#CCD3D9] rounded-lg bg-white text-[#010440]"
                  />
                </label>

                <label className="space-y-1">
                  <span className="font-semibold text-[#3B4FBF] block">Joining Date (Admin)</span>
                  <input
                    type="date"
                    value={joiningDate}
                    onChange={(e) => setJoiningDate(e.target.value)}
                    className="w-full px-3 py-2 border border-[#CCD3D9] rounded-lg bg-white text-[#010440] tabular-nums"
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
                    className="w-full px-3 py-2 border border-[#CCD3D9] rounded-lg bg-white text-[#010440] tabular-nums"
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
                className="w-full px-3 py-2 border border-[#CCD3D9] rounded-lg bg-white text-[#010440]"
              />
            </label>

            <label className="space-y-1">
              <span className="font-semibold text-[#010440] block">Academic / Professional Bio</span>
              <textarea
                rows={2}
                value={bioNotes}
                onChange={(e) => setBioNotes(e.target.value)}
                placeholder="Achievements, specialized batches, Olympiad mentorship..."
                className="w-full px-3 py-2 border border-[#CCD3D9] rounded-lg bg-white text-[#010440]"
              />
            </label>
          </div>

          <div className="flex justify-end gap-2">
            <button
              type="button"
              onClick={() => setEditing(false)}
              className="px-4 py-2 rounded-lg border border-[#CCD3D9] bg-white text-xs font-semibold text-[#010440]"
            >
              Cancel
            </button>
            <button
              type="submit"
              disabled={saving}
              className="inline-flex items-center gap-1.5 px-4 py-2 rounded-lg bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile disabled:opacity-60"
            >
              <Save className="w-3.5 h-3.5" />
              {saving ? "Saving..." : "Save Bio-Data"}
            </button>
          </div>
        </form>
      ) : (
        <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
          {/* Academic & Institutional Bio */}
          <div className="card-clean rounded-xl p-4 sm:p-5 bg-white space-y-3">
            <h3 className="text-xs font-bold uppercase tracking-wider text-[#010440] flex items-center gap-1.5">
              <Briefcase className="w-3.5 h-3.5 text-[#3B4FBF]" />
              Institutional & Academic Bio-Data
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
            </div>

            {profile.assigned_campuses.length > 0 && (
              <div className="pt-2 border-t border-[#CCD3D9]/60">
                <div className="text-[10px] font-bold uppercase tracking-wider text-[#4B71BF] mb-2 flex items-center gap-1">
                  <Building2 className="w-3 h-3" />
                  Assigned Campuses & Divisions
                </div>
                <div className="flex flex-wrap gap-1.5">
                  {profile.assigned_campuses.map((c, idx) => (
                    <span
                      key={`${c.campus_id}-${c.division}-${idx}`}
                      className={`px-2.5 py-1 rounded-lg border text-[11px] font-semibold ${
                        c.is_primary
                          ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                          : "bg-[#F6F8FA] text-[#010440] border-[#CCD3D9]"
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
          <div className="card-clean rounded-xl p-4 sm:p-5 bg-white space-y-3">
            <h3 className="text-xs font-bold uppercase tracking-wider text-[#010440] flex items-center gap-1.5">
              <Mail className="w-3.5 h-3.5 text-[#3B4FBF]" />
              Contact & Personal Bio-Data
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
              <div className="px-3 py-2 rounded-lg bg-[#F6F8FA] border border-[#CCD3D9] text-[11px] text-slate-500">
                Personal DOB, blood group, and home address are private to the profile owner & Academic Head.
              </div>
            )}

            <div className="p-3 rounded-lg bg-[#F6F8FA] border border-[#CCD3D9]/75">
              <div className="text-[10px] uppercase tracking-wider font-bold text-[#4B71BF]">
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
