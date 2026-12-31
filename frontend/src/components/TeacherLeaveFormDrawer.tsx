"use client";

import { useMemo, useState } from "react";
import { SideDrawer } from "@/components/SideDrawer";
import { ApiError, apiRequest } from "@/lib/api";
import type { LeaveScopeType } from "@/lib/types";

export interface LeaveDrawerFacultyOption {
  id: number;
  faculty_code: string;
  name: string;
  home_campus_code?: string | null;
}

export interface TeacherLeaveFormDrawerProps {
  open: boolean;
  onClose: () => void;
  initialDate: string;
  fixedFaculty?: LeaveDrawerFacultyOption | null;
  facultyOptions?: LeaveDrawerFacultyOption[];
  allowStatusChoice?: boolean;
  onSuccess: (message: string, primaryDate: string) => void | Promise<void>;
}

function TeacherLeaveFormInner({
  onClose,
  initialDate,
  fixedFaculty,
  facultyOptions = [],
  allowStatusChoice = false,
  onSuccess,
}: Omit<TeacherLeaveFormDrawerProps, "open">) {
  const [selectedFacultyId, setSelectedFacultyId] = useState<number>(
    fixedFaculty?.id || facultyOptions[0]?.id || 0
  );
  const [facultyQuery, setFacultyQuery] = useState("");
  const [fromDate, setFromDate] = useState(initialDate);
  const [toDate, setToDate] = useState(initialDate);
  const [leaveType, setLeaveType] = useState("CL");
  const [leaveScope, setLeaveScope] = useState<LeaveScopeType>("FULL_DAY");
  const [startTime, setStartTime] = useState("08:00");
  const [endTime, setEndTime] = useState("13:00");
  const [status, setStatus] = useState<"APPROVED" | "PENDING">("APPROVED");
  const [reason, setReason] = useState("");
  const [saving, setSaving] = useState(false);
  const [errorMsg, setErrorMsg] = useState<string | null>(null);

  const filteredFaculty = useMemo(() => {
    const q = facultyQuery.trim().toLowerCase();
    if (!q) return facultyOptions;
    return facultyOptions.filter((f) =>
      `${f.faculty_code} ${f.name} ${f.home_campus_code || ""}`.toLowerCase().includes(q)
    );
  }, [facultyOptions, facultyQuery]);

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault();
    const targetFacultyId = fixedFaculty?.id || selectedFacultyId;
    if (!targetFacultyId) {
      setErrorMsg("Please select a teacher.");
      return;
    }
    if (reason.trim().length < 3) {
      setErrorMsg("Please enter a leave reason (minimum 3 characters).");
      return;
    }
    if (leaveScope === "CUSTOM_WINDOW" && endTime <= startTime) {
      setErrorMsg("End time must be after start time.");
      return;
    }

    setSaving(true);
    setErrorMsg(null);
    try {
      const safeTo = toDate && toDate >= fromDate ? toDate : fromDate;
      const payload: Record<string, unknown> = {
        faculty_id: targetFacultyId,
        from_date: fromDate,
        to_date: safeTo,
        leave_type: leaveType,
        leave_scope: leaveScope,
        reason: reason.trim(),
        source: "MANUAL",
      };
      if (leaveScope === "CUSTOM_WINDOW") {
        payload.start_time = startTime;
        payload.end_time = endTime;
      }
      if (allowStatusChoice) {
        payload.status = status;
      }

      const res = await apiRequest<{ message?: string }>("/governance/leaves", {
        method: "POST",
        body: JSON.stringify(payload),
      });

      await onSuccess(res.message || "Teacher leave recorded.", fromDate);
      onClose();
    } catch (err) {
      setErrorMsg(err instanceof ApiError ? err.message : "Failed to submit teacher leave.");
    } finally {
      setSaving(false);
    }
  }

  return (
    <form onSubmit={handleSubmit} className="space-y-3 text-xs">
      {fixedFaculty ? (
        <div className="p-2.5 rounded-lg bg-[#F6F8FA] border border-slate-200 text-[#010440]">
          <div className="text-[10px] font-semibold uppercase tracking-wide text-slate-500">
            Applying on Behalf of Teacher
          </div>
          <div className="mt-0.5 font-semibold">
            {fixedFaculty.faculty_code} — {fixedFaculty.name}
            {fixedFaculty.home_campus_code ? (
              <span className="ml-1.5 text-[11px] font-normal text-slate-500">
                ({fixedFaculty.home_campus_code})
              </span>
            ) : null}
          </div>
        </div>
      ) : (
        <div className="space-y-2">
          <div>
            <label className="block font-semibold text-[#010440] mb-1">Search Teacher</label>
            <input
              type="text"
              value={facultyQuery}
              onChange={(e) => setFacultyQuery(e.target.value)}
              placeholder="Filter by code, name, or wing..."
              className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white"
            />
          </div>
          <div>
            <label className="block font-semibold text-[#010440] mb-1">Teacher</label>
            <select
              required
              value={selectedFacultyId || ""}
              onChange={(e) => setSelectedFacultyId(Number(e.target.value))}
              className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white"
            >
              <option value="">Select teacher...</option>
              {filteredFaculty.map((f) => (
                <option key={f.id} value={f.id}>
                  {f.faculty_code} — {f.name}
                  {f.home_campus_code ? ` (${f.home_campus_code})` : ""}
                </option>
              ))}
            </select>
          </div>
        </div>
      )}

      <div className="grid grid-cols-2 gap-2">
        <div>
          <label className="block font-semibold text-[#010440] mb-1">From Date</label>
          <input
            type="date"
            required
            value={fromDate}
            onChange={(e) => {
              const next = e.target.value;
              setFromDate(next);
              setToDate((prev) => (prev < next ? next : prev));
            }}
            className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white tabular-nums"
          />
        </div>
        <div>
          <label className="block font-semibold text-[#010440] mb-1">To Date</label>
          <input
            type="date"
            required
            min={fromDate}
            value={toDate}
            onChange={(e) => setToDate(e.target.value)}
            className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white tabular-nums"
          />
        </div>
      </div>

      <div className="grid grid-cols-2 gap-2">
        <div>
          <label className="block font-semibold text-[#010440] mb-1">Leave Type</label>
          <select
            value={leaveType}
            onChange={(e) => setLeaveType(e.target.value)}
            className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white"
          >
            <option value="CL">Casual Leave (CL)</option>
            <option value="HALF_CL">Half CL</option>
            <option value="SL">Sick Leave (SL)</option>
            <option value="EL">Earned Leave (EL)</option>
            <option value="LWP">Leave Without Pay (LWP)</option>
            <option value="OTHER">Other</option>
          </select>
        </div>
        <div>
          <label className="block font-semibold text-[#010440] mb-1">Day Scope</label>
          <select
            value={leaveScope}
            onChange={(e) => setLeaveScope(e.target.value as LeaveScopeType)}
            className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white"
          >
            <option value="FULL_DAY">Full Day</option>
            <option value="HALF_FIRST">1st Half (till 13:30)</option>
            <option value="HALF_SECOND">2nd Half (from 13:30)</option>
            <option value="CUSTOM_WINDOW">Custom Time Window</option>
          </select>
        </div>
      </div>

      {leaveScope === "CUSTOM_WINDOW" && (
        <div className="grid grid-cols-2 gap-2">
          <div>
            <label className="block font-semibold text-[#010440] mb-1">Start Time</label>
            <input
              type="time"
              required
              value={startTime}
              onChange={(e) => setStartTime(e.target.value)}
              className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white tabular-nums"
            />
          </div>
          <div>
            <label className="block font-semibold text-[#010440] mb-1">End Time</label>
            <input
              type="time"
              required
              value={endTime}
              onChange={(e) => setEndTime(e.target.value)}
              className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white tabular-nums"
            />
          </div>
        </div>
      )}

      {allowStatusChoice && (
        <div>
          <label className="block font-semibold text-[#010440] mb-1">Approval Status</label>
          <select
            value={status}
            onChange={(e) => setStatus(e.target.value as "APPROVED" | "PENDING")}
            className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white"
          >
            <option value="APPROVED">Approved Immediately</option>
            <option value="PENDING">Pending Review</option>
          </select>
        </div>
      )}

      <div>
        <label className="block font-semibold text-[#010440] mb-1">Reason</label>
        <textarea
          required
          minLength={3}
          maxLength={500}
          rows={3}
          value={reason}
          onChange={(e) => setReason(e.target.value)}
          placeholder="Reason for leave request..."
          className="w-full px-2.5 py-2 border border-slate-200 rounded-lg bg-white"
        />
      </div>

      {errorMsg && (
        <div className="p-2.5 rounded-lg bg-rose-50 border border-rose-200 text-rose-800 text-[11px] font-medium">
          {errorMsg}
        </div>
      )}

      <div className="flex justify-end gap-2 pt-1">
        <button
          type="button"
          onClick={onClose}
          disabled={saving}
          className="px-3.5 py-1.5 border border-slate-200 rounded-lg bg-white font-semibold disabled:opacity-60"
        >
          Cancel
        </button>
        <button
          type="submit"
          disabled={saving}
          className="px-4 py-1.5 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white font-semibold disabled:opacity-60"
        >
          {saving ? "Submitting..." : "Submit Leave Request"}
        </button>
      </div>
    </form>
  );
}

export function TeacherLeaveFormDrawer({
  open,
  onClose,
  initialDate,
  fixedFaculty,
  facultyOptions = [],
  allowStatusChoice = false,
  onSuccess,
}: TeacherLeaveFormDrawerProps) {
  const innerKey = `${open ? "1" : "0"}:${initialDate}:${fixedFaculty?.id || 0}`;

  return (
    <SideDrawer
      open={open}
      onClose={onClose}
      title="Apply Teacher Leave"
      subtitle="Submit full-day, half-day, or partial-window leave on behalf of a teacher"
      widthClass="max-w-md"
    >
      {open ? (
        <TeacherLeaveFormInner
          key={innerKey}
          onClose={onClose}
          initialDate={initialDate}
          fixedFaculty={fixedFaculty}
          facultyOptions={facultyOptions}
          allowStatusChoice={allowStatusChoice}
          onSuccess={onSuccess}
        />
      ) : null}
    </SideDrawer>
  );
}
