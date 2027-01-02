"use client";

import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import {
  BellRing,
  Briefcase,
  Building2,
  Calendar,
  CalendarOff,
  Camera,
  Check,
  CheckCircle2,
  Clock,
  Copy,
  Edit3,
  GraduationCap,
  HeartPulse,
  Lock,
  Mail,
  MapPin,
  Phone,
  Save,
  Shield,
  Trash2,
  UserCheck,
  X,
} from "lucide-react";
import { InfoHint } from "@/components/InfoHint";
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
  default_shift_start?: string | null;
  default_shift_end?: string | null;
  min_daily_duty_minutes?: number | null;
}

interface CompletenessItem {
  label: string;
  filled: boolean;
}

function computeCompleteness(profile: FullProfile): {
  pct: number;
  filledCount: number;
  totalCount: number;
  missing: string[];
} {
  const checks: CompletenessItem[] = [
    { label: "Photo", filled: Boolean(profile.avatar_url) },
    { label: "Phone", filled: Boolean(profile.phone?.trim()) },
    { label: "Qualification", filled: Boolean(profile.qualification?.trim()) },
    { label: "Experience", filled: profile.experience_years !== null && profile.experience_years !== undefined },
    { label: "City", filled: Boolean(profile.city?.trim()) },
    { label: "Bio Notes", filled: Boolean(profile.bio_notes?.trim()) },
  ];
  if (profile.can_view_private) {
    checks.push(
      { label: "DOB", filled: Boolean(profile.date_of_birth) },
      { label: "Blood Group", filled: Boolean(profile.blood_group?.trim()) },
      {
        label: "Emergency Contact",
        filled: Boolean(
          profile.emergency_contact_name?.trim() && profile.emergency_contact_phone?.trim()
        ),
      },
      { label: "Address", filled: Boolean(profile.address?.trim()) }
    );
  }
  const filledCount = checks.filter((c) => c.filled).length;
  const totalCount = checks.length;
  return {
    pct: totalCount > 0 ? Math.round((filledCount / totalCount) * 100) : 0,
    filledCount,
    totalCount,
    missing: checks.filter((c) => !c.filled).map((c) => c.label),
  };
}

function BioItem({
  label,
  value,
  icon,
  mono = false,
  isPrivate = false,
  copyValue,
  href,
}: {
  label: string;
  value: string | null | undefined;
  icon?: React.ReactNode;
  mono?: boolean;
  isPrivate?: boolean;
  copyValue?: string | null;
  href?: string | null;
}) {
  const [copied, setCopied] = useState(false);
  const timerRef = useRef<ReturnType<typeof setTimeout> | null>(null);
  const hasVal = Boolean(value && value.trim() !== "");

  useEffect(() => {
    return () => {
      if (timerRef.current) clearTimeout(timerRef.current);
    };
  }, []);

  const handleCopy = useCallback(() => {
    if (!copyValue || typeof navigator === "undefined" || !navigator.clipboard) return;
    void navigator.clipboard
      .writeText(copyValue)
      .then(() => {
        setCopied(true);
        if (timerRef.current) clearTimeout(timerRef.current);
        timerRef.current = setTimeout(() => setCopied(false), 1600);
      })
      .catch(() => {
        // ignore clipboard permission errors
      });
  }, [copyValue]);

  return (
    <div className="p-3 rounded-md bg-[#F6F8FA] border border-slate-200/80 min-w-0 flex items-start justify-between gap-2">
      <div className="min-w-0 flex-1">
        <div className="text-[11px] font-medium text-slate-600 flex flex-wrap items-center gap-1">
          {icon}
          <span>{label}</span>
          {isPrivate && (
            <span className="inline-flex items-center gap-0.5 px-1.5 py-0.5 rounded bg-slate-200/70 text-[10px] font-semibold uppercase text-slate-700 leading-none">
              <Lock className="w-2.5 h-2.5" />
              Private
            </span>
          )}
        </div>
        <div
          className={`text-xs font-semibold text-[#010440] mt-1 break-words ${
            mono ? "font-mono tabular-nums" : ""
          }`}
        >
          {hasVal ? (
            href ? (
              <a
                href={href}
                className="hover:text-[#3B4FBF] hover:underline transition-colors"
              >
                {value}
              </a>
            ) : (
              value
            )
          ) : (
            <span className="text-slate-500 font-normal">Not set</span>
          )}
        </div>
      </div>

      {hasVal && copyValue && (
        <button
          type="button"
          onClick={handleCopy}
          title={`Copy ${label}`}
          aria-label={`Copy ${label}`}
          className="p-1.5 rounded-lg border border-slate-200 bg-white hover:border-[#3B4FBF]/45 text-slate-600 hover:text-[#3B4FBF] shrink-0 transition-colors"
        >
          {copied ? (
            <Check className="w-3.5 h-3.5 text-[#5c6619]" />
          ) : (
            <Copy className="w-3.5 h-3.5" />
          )}
        </button>
      )}
    </div>
  );
}

function SectionCard({
  title,
  icon,
  badge,
  children,
}: {
  title: string;
  icon: React.ReactNode;
  badge?: React.ReactNode;
  children: React.ReactNode;
}) {
  return (
    <section className="card-clean rounded-xl p-4 sm:p-5 bg-white space-y-3">
      <div className="flex flex-wrap items-center justify-between gap-2 pb-2 border-b border-slate-200/70">
        <h3 className="text-[13px] font-semibold text-[#010440] flex items-center gap-1.5 heading-balance">
          {icon}
          <span>{title}</span>
        </h3>
        {badge}
      </div>
      {children}
    </section>
  );
}

export function ProfileBioCard({
  profile,
  isAdminViewer = false,
  allowInstitutionalEdit,
  quickActions = [],
  onSave,
  onAvatarUpdated,
}: {
  profile: FullProfile;
  isAdminViewer?: boolean;
  allowInstitutionalEdit?: boolean;
  reportDate?: string;
  quickActions?: HeroActionItem[];
  onSave?: (payload: ProfileUpdatePayload) => Promise<void>;
  onAvatarUpdated?: (updatedProfile: FullProfile) => void;
}) {
  const canEditInstitutional = allowInstitutionalEdit ?? isAdminViewer;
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
  const [shiftStart, setShiftStart] = useState(profile.default_shift_start || "");
  const [shiftEnd, setShiftEnd] = useState(profile.default_shift_end || "");
  const [minDutyMinutes, setMinDutyMinutes] = useState(
    profile.min_daily_duty_minutes ? String(profile.min_daily_duty_minutes) : ""
  );

  const completeness = useMemo(() => computeCompleteness(profile), [profile]);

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
    setShiftStart(profile.default_shift_start || "");
    setShiftEnd(profile.default_shift_end || "");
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
      if (canEditInstitutional) {
        payload.designation = designation.trim() || null;
        payload.subject = subject.trim() || null;
        payload.employee_code = empCode.trim() || null;
        payload.joining_date = joiningDate || null;
        payload.default_shift_start = shiftStart || null;
        payload.default_shift_end = shiftEnd || null;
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
  const canDirectDial = Boolean(profile.phone && !profile.phone.includes("*"));
  const canDirectEmergDial = Boolean(
    profile.emergency_contact_phone && !profile.emergency_contact_phone.includes("*")
  );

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
  const floorScopeSummary =
    profile.assigned_floors && profile.assigned_floors.length > 0
      ? profile.assigned_floors.join(", ")
      : profile.assigned_floor || null;
  const roomCountSummary =
    profile.assigned_room_ids && profile.assigned_room_ids.length > 0
      ? `+${profile.assigned_room_ids.length} Room${profile.assigned_room_ids.length === 1 ? "" : "s"}`
      : null;
  const heroRoleCode =
    profile.faculty_code ||
    (profile.role === "BUILDING_INCHARGE"
      ? "BI"
      : profile.role === "FLOOR_INCHARGE"
      ? "FLR"
      : profile.role === "SCHEDULER"
      ? "SCH"
      : profile.role === "ACADEMIC_HEAD"
      ? "AH"
      : profile.role === "ADMIN_HEAD"
      ? "SA"
      : undefined);

  const scopeBadgeLabel =
    profile.visibility_mode === "GLOBAL"
      ? "Global (All Wings)"
      : `Wing-Scoped (${profile.assigned_campuses.map((c) => c.campus_code).filter(Boolean).join(", ") || profile.home_campus?.code || "Home"})`;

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
        }${floorScopeSummary ? ` · ${floorScopeSummary}` : ""}${
          roomCountSummary ? ` · ${roomCountSummary}` : ""
        }`}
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
                  className="inline-flex items-center justify-center gap-1.5 min-h-[36px] px-3 py-1.5 rounded-lg border border-slate-200 bg-[#F6F8FA] hover:bg-white hover:border-[#3B4FBF]/45 text-[#010440] text-xs font-semibold whitespace-nowrap btn-tactile disabled:opacity-60"
                >
                  <Camera className="w-3.5 h-3.5 text-[#3B4FBF]" />
                  {photoBusy ? "Compressing..." : profile.avatar_url ? "Change Photo" : "Upload Photo"}
                </button>
                {profile.avatar_url && (
                  <button
                    type="button"
                    disabled={photoBusy}
                    onClick={() => void handlePhotoRemove()}
                    title="Remove Profile Photo"
                    aria-label="Remove Profile Photo"
                    className="inline-flex items-center justify-center min-h-[36px] min-w-[36px] p-1.5 rounded-lg border border-slate-200 bg-white hover:bg-rose-50 hover:border-rose-300 text-slate-700 hover:text-rose-700 text-xs btn-tactile disabled:opacity-60"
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
                className="inline-flex items-center justify-center gap-1.5 min-h-[36px] px-3.5 py-1.5 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold whitespace-nowrap btn-tactile"
              >
                <Edit3 className="w-3.5 h-3.5" />
                Edit Bio-Data
              </button>
            )}
          </div>
        }
        stats={
          profile.stats && profile.stats.qa_total_managed !== undefined && !profile.faculty_id
            ? [
                {
                  label: "Awaiting Q & A",
                  value: String(profile.stats.qa_pending_review_count ?? 0),
                  sub: "Submitted · Not Final",
                  tone: (profile.stats.qa_pending_review_count ?? 0) > 0 ? "cobalt" : "default",
                },
                {
                  label: "Approved & Final",
                  value: String(profile.stats.qa_approved_final_count ?? 0),
                  sub: `${profile.stats.qa_total_managed} total papers`,
                  tone: "olive",
                },
                {
                  label: "Changes Req.",
                  value: String(profile.stats.qa_changes_requested_count ?? 0),
                  sub: "Returned for revision",
                  tone: (profile.stats.qa_changes_requested_count ?? 0) > 0 ? "amber" : "default",
                },
                {
                  label: "Overdue / Notices",
                  value: String(profile.stats.qa_overdue_count ?? 0),
                  sub: `${profile.stats.notices_count} staff notice(s)`,
                  tone: (profile.stats.qa_overdue_count ?? 0) > 0 ? "rose" : "default",
                },
              ]
            : profile.stats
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
                      ? `${profile.stats.question_papers_finalized ?? 0}/${profile.stats.question_papers_total} final · ${profile.stats.question_papers_awaiting_qa ?? 0} in Q&A`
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
              className={`px-3 py-2 rounded-lg border text-xs font-semibold flex items-center justify-between gap-2 ${
                saveFeedback.type === "ok"
                  ? "bg-[#99A637]/15 border-[#99A637] text-[#010440]"
                  : "bg-rose-50 border-rose-300 text-rose-800"
              }`}
            >
              <span>{saveFeedback.text}</span>
              <button
                type="button"
                aria-label="Dismiss message"
                onClick={() => setSaveFeedback(null)}
                className="p-0.5 rounded hover:bg-black/5"
              >
                <X className="w-3.5 h-3.5" />
              </button>
            </div>
          ) : undefined
        }
      />

      {/* Profile Completeness Meter (visible in view mode when incomplete, or compact badge when 100%) */}
      {!editing && (profile.is_own_profile || (profile.can_edit && onSave)) && (
        <div className="card-clean rounded-xl px-4 py-3 bg-white flex flex-col sm:flex-row sm:items-center justify-between gap-3">
          <div className="flex-1 min-w-0 space-y-1.5">
            <div className="flex flex-wrap items-center justify-between gap-2 text-xs">
              <span className="font-semibold text-[#010440] flex items-center gap-1.5">
                <CheckCircle2
                  className={`w-3.5 h-3.5 ${
                    completeness.pct >= 100 ? "text-[#5c6619]" : "text-[#3B4FBF]"
                  }`}
                />
                Profile Completeness
              </span>
              <span className="font-mono tabular-nums text-[11px] font-bold text-[#010440]">
                {completeness.filledCount}/{completeness.totalCount} ({completeness.pct}%)
              </span>
            </div>
            <div className="h-1.5 w-full rounded-full bg-slate-100 overflow-hidden">
              <div
                className={`h-full transition-[width] duration-200 ${
                  completeness.pct >= 100
                    ? "bg-[#99A637]"
                    : completeness.pct >= 65
                    ? "bg-[#3B4FBF]"
                    : "bg-amber-500"
                }`}
                style={{ width: `${Math.max(4, completeness.pct)}%` }}
              />
            </div>
            {completeness.missing.length > 0 && (
              <div className="flex flex-wrap items-center gap-1 pt-0.5 text-[10px]">
                <span className="text-slate-600 mr-0.5">Missing:</span>
                {completeness.missing.slice(0, 6).map((label) => (
                  <span
                    key={label}
                    className="px-1.5 py-0.5 rounded bg-amber-50 border border-amber-200 text-amber-900 font-semibold"
                  >
                    {label}
                  </span>
                ))}
                {completeness.missing.length > 6 && (
                  <span className="text-slate-600">+{completeness.missing.length - 6} more</span>
                )}
              </div>
            )}
          </div>
          {completeness.missing.length > 0 && profile.can_edit && onSave && (
            <button
              type="button"
              onClick={startEdit}
              className="inline-flex items-center justify-center gap-1 min-h-[36px] px-3 py-1.5 rounded-lg border border-[#3B4FBF]/35 bg-[#EEF2FF] hover:bg-[#3B4FBF] hover:text-white text-[#010440] text-xs font-semibold whitespace-nowrap shrink-0 btn-tactile"
            >
              Complete Profile
            </button>
          )}
        </div>
      )}

      {editing ? (
        <form onSubmit={handleSave} className="card-clean rounded-xl p-4 sm:p-5 bg-white space-y-5">
          <div className="flex items-center justify-between gap-2 pb-2.5 border-b border-slate-200/70">
            <h3 className="text-sm font-bold text-[#010440] inline-flex items-center gap-1.5">
              Edit Bio-Data
              <InfoHint
                title="Bio-Data Sync"
                text="Changes update your user account and faculty record together."
              />
            </h3>
            <button
              type="button"
              onClick={() => setEditing(false)}
              className="inline-flex items-center gap-1 min-h-[36px] px-3 py-1.5 rounded-lg border border-slate-200 hover:border-[#3B4FBF]/45 text-xs font-semibold text-[#010440] hover:bg-[#F6F8FA] btn-tactile"
            >
              <X className="w-3.5 h-3.5" />
              Cancel
            </button>
          </div>

          {saveFeedback && saveFeedback.type === "err" && (
            <div className="px-3 py-2 rounded-lg bg-rose-50 border border-rose-200 text-xs font-semibold text-rose-800">
              {saveFeedback.text}
            </div>
          )}

          {/* Section 1: Basic & Contact */}
          <fieldset className="space-y-2.5">
            <legend className="text-[11px] font-bold uppercase tracking-wide text-[#4B71BF] flex items-center gap-1.5 pb-1">
              <UserCheck className="w-3.5 h-3.5" />
              1. Basic Identity &amp; Contact
            </legend>
            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 text-xs">
              <label className="space-y-1 sm:col-span-2 lg:col-span-1">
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
                <span className="font-semibold text-[#010440] block">Department</span>
                <input
                  type="text"
                  value={department}
                  onChange={(e) => setDepartment(e.target.value)}
                  placeholder="e.g. NEET Biology"
                  className="w-full px-3 py-2 border border-slate-200 rounded-lg bg-white text-[#010440]"
                />
              </label>
            </div>
          </fieldset>

          {/* Section 2: Academic & Career */}
          <fieldset className="space-y-2.5 pt-3 border-t border-slate-100">
            <legend className="text-[11px] font-bold uppercase tracking-wide text-[#4B71BF] flex items-center gap-1.5 pb-1">
              <GraduationCap className="w-3.5 h-3.5" />
              2. Academic Profile &amp; Bio Summary
            </legend>
            <div className="grid grid-cols-1 sm:grid-cols-3 gap-3 text-xs">
              <label className="space-y-1 sm:col-span-2">
                <span className="font-semibold text-[#010440] block">Academic Qualification</span>
                <input
                  type="text"
                  value={qualification}
                  onChange={(e) => setQualification(e.target.value)}
                  placeholder="e.g. M.Sc., B.Tech IIT, Ph.D., NET-JRF"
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

              <label className="space-y-1 sm:col-span-3">
                <span className="font-semibold text-[#010440] block">
                  Academic / Professional Bio Notes
                </span>
                <textarea
                  rows={2}
                  value={bioNotes}
                  onChange={(e) => setBioNotes(e.target.value)}
                  placeholder="Achievements, specialized batches, Olympiad mentorship..."
                  className="w-full px-3 py-2 border border-slate-200 rounded-lg bg-white text-[#010440]"
                />
              </label>
            </div>
          </fieldset>

          {/* Section 3: Personal & Emergency Safety */}
          <fieldset className="space-y-2.5 pt-3 border-t border-slate-100">
            <legend className="text-[11px] font-bold uppercase tracking-wide text-[#4B71BF] flex items-center gap-1.5 pb-1">
              <HeartPulse className="w-3.5 h-3.5" />
              3. Personal &amp; Emergency Safety (Private)
            </legend>
            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 text-xs">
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
                  className="w-full px-3 py-2 border border-slate-200 rounded-lg bg-white text-[#010440] tabular-nums"
                />
              </label>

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
            </div>
          </fieldset>

          {/* Section 4: Institutional Controls (Admin Head / Super Admin only) */}
          {canEditInstitutional && (
            <fieldset className="space-y-2.5 p-3.5 rounded-md bg-[#EEF2FF]/45 border border-[#3B4FBF]/20">
              <legend className="text-[11px] font-bold uppercase tracking-wide text-[#3B4FBF] flex items-center gap-1.5 px-1">
                <Shield className="w-3.5 h-3.5" />
                4. Institutional Controls (Admin Only)
              </legend>
              <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 text-xs">
                <label className="space-y-1">
                  <span className="font-semibold text-[#010440] block">Designation</span>
                  <input
                    type="text"
                    value={designation}
                    onChange={(e) => setDesignation(e.target.value)}
                    className="w-full px-3 py-2 border border-slate-200 rounded-lg bg-white text-[#010440]"
                  />
                </label>

                <label className="space-y-1">
                  <span className="font-semibold text-[#010440] block">Subject</span>
                  <input
                    type="text"
                    value={subject}
                    onChange={(e) => setSubject(e.target.value)}
                    className="w-full px-3 py-2 border border-slate-200 rounded-lg bg-white text-[#010440]"
                  />
                </label>

                <label className="space-y-1">
                  <span className="font-semibold text-[#010440] block">EMP / Staff ID</span>
                  <input
                    type="text"
                    value={empCode}
                    onChange={(e) => setEmpCode(e.target.value)}
                    className="w-full px-3 py-2 border border-slate-200 rounded-lg bg-white text-[#010440] font-mono"
                  />
                </label>

                <label className="space-y-1">
                  <span className="font-semibold text-[#010440] block">Joining Date</span>
                  <input
                    type="date"
                    value={joiningDate}
                    onChange={(e) => setJoiningDate(e.target.value)}
                    className="w-full px-3 py-2 border border-slate-200 rounded-lg bg-white text-[#010440] tabular-nums"
                  />
                </label>

                {profile.faculty_id && (
                  <>
                    <label className="space-y-1">
                      <span className="font-semibold text-[#010440] block">Default Shift Start</span>
                      <input
                        type="time"
                        value={shiftStart}
                        onChange={(e) => setShiftStart(e.target.value)}
                        className="w-full px-3 py-2 border border-slate-200 rounded-lg bg-white text-[#010440] tabular-nums"
                      />
                    </label>

                    <label className="space-y-1">
                      <span className="font-semibold text-[#010440] block">Default Shift End</span>
                      <input
                        type="time"
                        value={shiftEnd}
                        onChange={(e) => setShiftEnd(e.target.value)}
                        className="w-full px-3 py-2 border border-slate-200 rounded-lg bg-white text-[#010440] tabular-nums"
                      />
                    </label>

                    <label className="space-y-1 sm:col-span-2 lg:col-span-2">
                      <span className="font-semibold text-[#010440] block">
                        Min Duty Minutes / Day (60–960)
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
            </fieldset>
          )}

          <div className="flex flex-wrap justify-end gap-2 pt-2 border-t border-slate-100">
            <button
              type="button"
              onClick={() => setEditing(false)}
              className="min-h-[38px] px-3.5 py-1.5 rounded-lg border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-xs font-semibold text-[#010440] btn-tactile"
            >
              Cancel
            </button>
            <button
              type="submit"
              disabled={saving}
              className="inline-flex items-center gap-1.5 min-h-[38px] px-4 py-1.5 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile disabled:opacity-60"
            >
              <Save className="w-3.5 h-3.5" />
              {saving ? "Saving..." : "Save Bio-Data"}
            </button>
          </div>
        </form>
      ) : (
        <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
          {/* Card 1: Institutional & Role Assignment */}
          <SectionCard
            title="Institutional & Role Assignment"
            icon={<Briefcase className="w-3.5 h-3.5 text-[#3B4FBF]" strokeWidth={1.75} />}
            badge={
              <span
                className={`px-2 py-0.5 rounded-lg border text-[10px] font-bold ${
                  profile.visibility_mode === "GLOBAL"
                    ? "bg-[#99A637]/15 border-[#99A637]/50 text-[#495113]"
                    : "bg-amber-50 border-amber-200 text-amber-900"
                }`}
              >
                {scopeBadgeLabel}
              </span>
            }
          >
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
              <BioItem label="Full Name" value={profile.name} icon={<UserCheck className="w-3 h-3" />} />
              <BioItem
                label="Faculty / Staff Code"
                value={[profile.faculty_code, profile.emp_code || profile.employee_code]
                  .filter(Boolean)
                  .join(" · ")}
                mono
                copyValue={profile.emp_code || profile.employee_code || profile.faculty_code}
                icon={<Shield className="w-3 h-3" />}
              />
              <BioItem label="Designation" value={profile.designation} />
              <BioItem label="Subject / Specialization" value={profile.subject || "Operations"} />
              <BioItem label="Department" value={profile.department} />
              <BioItem
                label="Home Campus"
                value={
                  profile.home_campus
                    ? `${profile.home_campus.code} — ${profile.home_campus.name}`
                    : null
                }
                icon={<Building2 className="w-3 h-3" />}
              />
              {(profile.assigned_building ||
                floorScopeSummary ||
                roomCountSummary ||
                (profile.assigned_buildings && profile.assigned_buildings.length > 0)) && (
                <BioItem
                  label="Assigned Building / Floor / Rooms"
                  value={[
                    buildingSummary,
                    floorScopeSummary,
                    roomCountSummary,
                  ]
                    .filter(Boolean)
                    .join(" · ")}
                  icon={<Building2 className="w-3 h-3" />}
                />
              )}
              {profile.faculty_id && (
                <BioItem
                  label="Audit Status"
                  value={
                    profile.is_hod_excluded
                      ? "HOD / Leadership (Excluded from Norm Audit)"
                      : profile.monitoring_enabled === false
                      ? "Board-Batch / Part-Time"
                      : "Standard Floor Monitored"
                  }
                  icon={<BellRing className="w-3 h-3" />}
                />
              )}
            </div>

            {profile.assigned_campuses.length > 0 && (
              <div className="pt-2 border-t border-slate-100">
                <div className="text-[11px] font-medium text-slate-600 mb-2 flex items-center gap-1">
                  <Building2 className="w-3 h-3" strokeWidth={1.6} />
                  Assigned Campuses &amp; Divisions
                </div>
                <div className="flex flex-wrap gap-1.5">
                  {profile.assigned_campuses.map((c, idx) => (
                    <span
                      key={`${c.campus_id}-${c.division}-${idx}`}
                      className={`px-2.5 py-1 rounded-lg border text-[11px] font-semibold ${
                        c.is_primary
                          ? "bg-[#3B4FBF]/[0.10] text-[#010440] border-[#3B4FBF]/35"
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
              <div className="text-[11px] text-slate-700 pt-1">
                Sheet Variants:{" "}
                <span className="font-mono text-[#010440]">
                  {profile.legacy_name_variants.join(" / ")}
                </span>
              </div>
            )}
          </SectionCard>

          {/* Card 2: Academic & Work Shift Profile */}
          <SectionCard
            title="Academic & Work Shift Profile"
            icon={<GraduationCap className="w-3.5 h-3.5 text-[#3B4FBF]" strokeWidth={1.75} />}
          >
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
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
                mono
              />
              <BioItem
                label="Joining Date"
                value={profile.joining_date}
                mono
                icon={<Calendar className="w-3 h-3" />}
              />
              <BioItem
                label="Daily Duty Norm"
                value={dutyHours}
                mono
                icon={<Clock className="w-3 h-3" />}
              />
              <BioItem
                label="Default Shift Window"
                value={
                  profile.default_shift_start && profile.default_shift_end
                    ? `${profile.default_shift_start} – ${profile.default_shift_end}`
                    : null
                }
                mono
                icon={<Clock className="w-3 h-3" />}
              />
            </div>

            <div className="p-3 rounded-md bg-[#F6F8FA] border border-slate-200/80">
              <div className="text-[11px] font-medium text-slate-600">Bio / Summary Notes</div>
              <p className="text-xs text-[#010440] mt-1 whitespace-pre-line leading-relaxed">
                {profile.bio_notes ||
                  `${profile.name} (${profile.role_label}) — active at ${
                    profile.home_campus?.name || "PCP Academic Operations"
                  }.`}
              </p>
            </div>
          </SectionCard>

          {/* Card 3: Contact & Personal Details */}
          <SectionCard
            title="Contact & Personal Details"
            icon={<Mail className="w-3.5 h-3.5 text-[#3B4FBF]" strokeWidth={1.75} />}
          >
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
              <BioItem
                label="Work Email"
                value={profile.email}
                copyValue={profile.email}
                href={profile.email ? `mailto:${profile.email}` : null}
                icon={<Mail className="w-3 h-3" />}
              />
              <BioItem
                label="Mobile Number"
                value={profile.phone}
                mono
                copyValue={canDirectDial ? profile.phone : null}
                href={canDirectDial ? `tel:${profile.phone}` : null}
                icon={<Phone className="w-3 h-3" />}
              />
              <BioItem label="City" value={profile.city} icon={<MapPin className="w-3 h-3" />} />
              <BioItem label="Gender" value={profile.gender} />
              {profile.can_view_private && (
                <>
                  <BioItem
                    label="Date of Birth"
                    value={profile.date_of_birth}
                    mono
                    isPrivate
                    icon={<Calendar className="w-3 h-3" />}
                  />
                  <BioItem
                    label="Blood Group"
                    value={profile.blood_group}
                    isPrivate
                    icon={<HeartPulse className="w-3 h-3" />}
                  />
                </>
              )}
            </div>
          </SectionCard>

          {/* Card 4: Emergency & Residential Safety */}
          <SectionCard
            title="Emergency & Residential Safety"
            icon={<HeartPulse className="w-3.5 h-3.5 text-[#3B4FBF]" strokeWidth={1.75} />}
            badge={
              <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-lg bg-slate-100 border border-slate-200 text-[10px] font-semibold text-slate-700">
                <Lock className="w-2.5 h-2.5" />
                Owner &amp; AH Only
              </span>
            }
          >
            {profile.can_view_private ? (
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                <BioItem
                  label="Emergency Contact Name"
                  value={profile.emergency_contact_name}
                  isPrivate
                />
                <BioItem
                  label="Emergency Phone"
                  value={profile.emergency_contact_phone}
                  mono
                  isPrivate
                  copyValue={canDirectEmergDial ? profile.emergency_contact_phone : null}
                  href={canDirectEmergDial ? `tel:${profile.emergency_contact_phone}` : null}
                  icon={<Phone className="w-3 h-3" />}
                />
                <div className="sm:col-span-2">
                  <BioItem
                    label="Residential Address"
                    value={profile.address}
                    isPrivate
                    icon={<MapPin className="w-3 h-3" />}
                  />
                </div>
              </div>
            ) : (
              <div className="px-3.5 py-4 rounded-md bg-[#F6F8FA] border border-slate-200/80 text-xs text-slate-600 flex items-start gap-2.5">
                <CalendarOff className="w-4 h-4 text-slate-500 shrink-0 mt-0.5" />
                <span>
                  Personal Date of Birth, blood group, emergency contacts, and home address are restricted to the profile owner and Academic Head.
                </span>
              </div>
            )}
          </SectionCard>
        </div>
      )}
    </div>
  );
}
