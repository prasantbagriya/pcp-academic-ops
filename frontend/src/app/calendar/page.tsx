"use client";

import React, { useCallback, useEffect, useMemo, useState } from "react";
import {
  Archive,
  CalendarDays,
  ChevronLeft,
  ChevronRight,
  Download,
  Lock,
  Pencil,
  Plus,
  RotateCcw,
  ShieldCheck,
  Unlock,
} from "lucide-react";
import { AppShell } from "@/components/AppShell";
import { InfoHint } from "@/components/InfoHint";
import { LoadingState } from "@/components/LoadingState";
import { SideDrawer } from "@/components/SideDrawer";
import { ApiError, apiRequest, downloadReportCsv } from "@/lib/api";
import { getTodayIstYmd } from "@/lib/dateIst";
import { useAuthGuard, userHasPermission } from "@/lib/useAuthGuard";
import type {
  AcademicCalendarDayItem,
  CalendarAppliesTo,
  CalendarDayType,
  Campus,
  HolidayLeaveReport,
} from "@/lib/types";

const DAY_TYPE_OPTIONS: Array<{
  value: CalendarDayType;
  label: string;
  badgeClass: string;
  cellClass: string;
}> = [
  {
    value: "HOLIDAY",
    label: "Holiday",
    badgeClass: "bg-amber-100 text-amber-950 border-amber-300",
    cellClass: "bg-amber-50/90 border-amber-300 text-amber-950",
  },
  {
    value: "VACATION",
    label: "Vacation",
    badgeClass: "bg-orange-100 text-orange-950 border-orange-300",
    cellClass: "bg-orange-50/90 border-orange-300 text-orange-950",
  },
  {
    value: "EXAM_DAY",
    label: "Exam Day",
    badgeClass: "bg-[#EEF1FA] text-[#010440] border-[#3B4FBF]/40",
    cellClass: "bg-[#EEF1FA] border-[#3B4FBF]/40 text-[#010440]",
  },
  {
    value: "EVENT",
    label: "Event / Function",
    badgeClass: "bg-purple-100 text-purple-900 border-purple-300",
    cellClass: "bg-purple-50 border-purple-300 text-purple-900",
  },
  {
    value: "WORKING_OVERRIDE",
    label: "Working Day Override",
    badgeClass: "bg-[#F3F5E4] text-[#4E5A14] border-[#99A637]/50",
    cellClass: "bg-[#F3F5E4] border-[#99A637]/50 text-[#4E5A14]",
  },
];

const APPLIES_TO_OPTIONS: Array<{ value: CalendarAppliesTo; label: string }> = [
  { value: "ALL", label: "All (Students & Staff)" },
  { value: "STUDENTS_ONLY", label: "Students Only (Staff Duty)" },
  { value: "TEACHERS", label: "Teachers / Faculty" },
  { value: "ALL_STAFF", label: "All Staff & Faculty" },
];

function getTypeStyle(type: string) {
  return DAY_TYPE_OPTIONS.find((t) => t.value === type) || DAY_TYPE_OPTIONS[0];
}

function monthBounds(ym: string): { from: string; to: string; label: string } {
  const [yStr, mStr] = ym.split("-");
  const y = Number(yStr);
  const m = Number(mStr);
  const first = new Date(Date.UTC(y, m - 1, 1));
  const last = new Date(Date.UTC(y, m, 0));
  const pad = (n: number) => String(n).padStart(2, "0");
  return {
    from: `${y}-${pad(m)}-01`,
    to: `${y}-${pad(m)}-${pad(last.getUTCDate())}`,
    label: first.toLocaleDateString("en-IN", { month: "long", year: "numeric", timeZone: "UTC" }),
  };
}

function shiftMonth(ym: string, delta: number): string {
  const [yStr, mStr] = ym.split("-");
  const d = new Date(Date.UTC(Number(yStr), Number(mStr) - 1 + delta, 1));
  return `${d.getUTCFullYear()}-${String(d.getUTCMonth() + 1).padStart(2, "0")}`;
}

function inclusiveDayCount(start: string, end: string): number {
  if (!start || !end) return 1;
  const s = new Date(`${start}T00:00:00Z`).getTime();
  const e = new Date(`${end}T00:00:00Z`).getTime();
  if (Number.isNaN(s) || Number.isNaN(e) || e < s) return 1;
  return Math.floor((e - s) / 86400000) + 1;
}

export default function AcademicCalendarPage() {
  const { user, loading } = useAuthGuard({
    permissions: [
      "ocs_scheduler",
      "faculty_dpr",
      "reports_all_faculty",
      "user_access_management",
      "teacher_portal",
      "floor_manager",
      "building_incharge",
      "ca_payroll_approval",
    ],
  });

  const canManage = userHasPermission(user, "ocs_scheduler", "user_access_management");
  const wingRestrictedCampusId = user?.wing_restricted_campus_id ?? null;
  const todayIst = getTodayIstYmd();

  const [tab, setTab] = useState<"calendar" | "summary">("calendar");
  const [activeMonth, setActiveMonth] = useState<string>(todayIst.slice(0, 7));
  const [dateFrom, setDateFrom] = useState<string>(() => monthBounds(todayIst.slice(0, 7)).from);
  const [dateTo, setDateTo] = useState<string>(() => monthBounds(todayIst.slice(0, 7)).to);
  const [campusFilter, setCampusFilter] = useState<string>("");
  const [typeFilter, setTypeFilter] = useState<string>("ALL");
  const [includeArchived, setIncludeArchived] = useState<boolean>(false);

  const [campuses, setCampuses] = useState<Campus[]>([]);
  const [days, setDays] = useState<AcademicCalendarDayItem[]>([]);
  const [report, setReport] = useState<HolidayLeaveReport | null>(null);
  const [busy, setBusy] = useState<boolean>(true);
  const [banner, setBanner] = useState<{ type: "ok" | "err"; text: string } | null>(null);
  const [personSearch, setPersonSearch] = useState<string>("");

  // Drawer state (Add / Edit)
  const [drawerOpen, setDrawerOpen] = useState<boolean>(false);
  const [editingDay, setEditingDay] = useState<AcademicCalendarDayItem | null>(null);
  const [formStartDate, setFormStartDate] = useState<string>(todayIst);
  const [formEndDate, setFormEndDate] = useState<string>(todayIst);
  const [formCampusId, setFormCampusId] = useState<string>("");
  const [formType, setFormType] = useState<CalendarDayType>("HOLIDAY");
  const [formTitle, setFormTitle] = useState<string>("");
  const [formDescription, setFormDescription] = useState<string>("");
  const [formAppliesTo, setFormAppliesTo] = useState<CalendarAppliesTo>("ALL");
  const [formHalfDay, setFormHalfDay] = useState<boolean>(false);
  const [formLockSchedule, setFormLockSchedule] = useState<boolean>(true);
  const [saving, setSaving] = useState<boolean>(false);

  const effectiveCampusFilter = wingRestrictedCampusId ? String(wingRestrictedCampusId) : campusFilter;

  const loadData = useCallback(async (showSpinner = true) => {
    if (!user) return;
    if (showSpinner) setBusy(true);
    try {
      const bounds = monthBounds(activeMonth);
      const effFrom = tab === "calendar" ? bounds.from : dateFrom;
      const effTo = tab === "calendar" ? bounds.to : dateTo;

      const listQs = new URLSearchParams({
        date_from: effFrom,
        date_to: effTo,
      });
      if (effectiveCampusFilter) listQs.set("campus_id", effectiveCampusFilter);
      if (typeFilter !== "ALL") listQs.set("day_type", typeFilter);
      if (includeArchived) listQs.set("include_archived", "1");

      const sumQs = new URLSearchParams({
        date_from: effFrom,
        date_to: effTo,
      });
      if (effectiveCampusFilter) sumQs.set("campus_id", effectiveCampusFilter);

      const [daysRes, sumRes] = await Promise.all([
        apiRequest<{ success: boolean; data: AcademicCalendarDayItem[] }>(
          `/governance/calendar-days?${listQs.toString()}`
        ),
        apiRequest<{ success: boolean; data: HolidayLeaveReport }>(
          `/governance/calendar-days/summary?${sumQs.toString()}`
        ),
      ]);
      setDays(daysRes.data || []);
      setReport(sumRes.data || null);
    } catch (e) {
      if (showSpinner) {
        setBanner({ type: "err", text: e instanceof ApiError ? e.message : "Failed to load academic calendar." });
      }
    } finally {
      if (showSpinner) setBusy(false);
    }
  }, [user, activeMonth, tab, dateFrom, dateTo, effectiveCampusFilter, typeFilter, includeArchived]);

  useEffect(() => {
    if (!user) return;
    let active = true;
    void apiRequest<{ success: boolean; data: { campuses: Campus[] } }>("/meta/bootstrap")
      .then((res) => {
        if (!active) return;
        const list = res.data?.campuses || [];
        setCampuses(wingRestrictedCampusId ? list.filter((c) => c.id === wingRestrictedCampusId) : list);
      })
      .catch(() => {
        // Optional metadata fallback
      });
    return () => {
      active = false;
    };
  }, [user, wingRestrictedCampusId]);

  useEffect(() => {
    if (!user) return;
    let active = true;
    const bounds = monthBounds(activeMonth);
    const effFrom = tab === "calendar" ? bounds.from : dateFrom;
    const effTo = tab === "calendar" ? bounds.to : dateTo;

    const listQs = new URLSearchParams({ date_from: effFrom, date_to: effTo });
    if (effectiveCampusFilter) listQs.set("campus_id", effectiveCampusFilter);
    if (typeFilter !== "ALL") listQs.set("day_type", typeFilter);
    if (includeArchived) listQs.set("include_archived", "1");

    const sumQs = new URLSearchParams({ date_from: effFrom, date_to: effTo });
    if (effectiveCampusFilter) sumQs.set("campus_id", effectiveCampusFilter);

    void Promise.all([
      apiRequest<{ success: boolean; data: AcademicCalendarDayItem[] }>(
        `/governance/calendar-days?${listQs.toString()}`
      ),
      apiRequest<{ success: boolean; data: HolidayLeaveReport }>(
        `/governance/calendar-days/summary?${sumQs.toString()}`
      ),
    ])
      .then(([daysRes, sumRes]) => {
        if (!active) return;
        setDays(daysRes.data || []);
        setReport(sumRes.data || null);
      })
      .catch((e: unknown) => {
        if (!active) return;
        setBanner({ type: "err", text: e instanceof ApiError ? e.message : "Failed to load academic calendar." });
      })
      .finally(() => {
        if (active) setBusy(false);
      });
    return () => {
      active = false;
    };
  }, [user, activeMonth, tab, dateFrom, dateTo, effectiveCampusFilter, typeFilter, includeArchived]);

  // Automatic silent background refresh (replaces manual Refresh button)
  useEffect(() => {
    if (!user) return;
    const refreshIfVisible = () => {
      if (typeof document !== "undefined" && document.visibilityState !== "visible") return;
      if (drawerOpen) return;
      void loadData(false);
    };
    const timer = window.setInterval(refreshIfVisible, 60_000);
    window.addEventListener("focus", refreshIfVisible);
    document.addEventListener("visibilitychange", refreshIfVisible);
    return () => {
      window.clearInterval(timer);
      window.removeEventListener("focus", refreshIfVisible);
      document.removeEventListener("visibilitychange", refreshIfVisible);
    };
  }, [user, drawerOpen, loadData]);

  const monthInfo = useMemo(() => monthBounds(activeMonth), [activeMonth]);

  const monthGridCells = useMemo(() => {
    const [yStr, mStr] = activeMonth.split("-");
    const y = Number(yStr);
    const m = Number(mStr);
    const first = new Date(Date.UTC(y, m - 1, 1));
    const daysInMonth = new Date(Date.UTC(y, m, 0)).getUTCDate();
    // Monday-first offset (0=Mon .. 6=Sun)
    const offset = (first.getUTCDay() + 6) % 7;
    const byDate = new Map<string, AcademicCalendarDayItem[]>();
    for (const d of days) {
      if (!d.is_active && !includeArchived) continue;
      const arr = byDate.get(d.calendar_date) || [];
      arr.push(d);
      byDate.set(d.calendar_date, arr);
    }
    const cells: Array<{ date: string | null; dayNum: number; isSunday: boolean; items: AcademicCalendarDayItem[] }> = [];
    for (let i = 0; i < offset; i++) {
      cells.push({ date: null, dayNum: 0, isSunday: false, items: [] });
    }
    for (let d = 1; d <= daysInMonth; d++) {
      const ds = `${y}-${String(m).padStart(2, "0")}-${String(d).padStart(2, "0")}`;
      const dow = new Date(Date.UTC(y, m - 1, d)).getUTCDay();
      cells.push({
        date: ds,
        dayNum: d,
        isSunday: dow === 0,
        items: byDate.get(ds) || [],
      });
    }
    return cells;
  }, [activeMonth, days, includeArchived]);

  const filteredPeople = useMemo(() => {
    const rows = report?.staff_summary || [];
    const q = personSearch.trim().toLowerCase();
    if (!q) return rows;
    return rows.filter(
      (r) =>
        r.name.toLowerCase().includes(q) ||
        r.code.toLowerCase().includes(q) ||
        r.role_label.toLowerCase().includes(q) ||
        r.campus_code.toLowerCase().includes(q)
    );
  }, [report, personSearch]);

  const openAddDrawer = (prefillDate?: string) => {
    const d = prefillDate || todayIst;
    setEditingDay(null);
    setFormStartDate(d);
    setFormEndDate(d);
    setFormCampusId(wingRestrictedCampusId ? String(wingRestrictedCampusId) : campusFilter);
    setFormType("HOLIDAY");
    setFormTitle("");
    setFormDescription("");
    setFormAppliesTo("ALL");
    setFormHalfDay(false);
    setFormLockSchedule(true);
    setDrawerOpen(true);
  };

  const openEditDrawer = (item: AcademicCalendarDayItem) => {
    setEditingDay(item);
    setFormStartDate(item.calendar_date);
    setFormEndDate(item.end_date || item.calendar_date);
    setFormCampusId(item.campus_id ? String(item.campus_id) : "");
    setFormType(item.day_type);
    setFormTitle(item.title);
    setFormDescription(item.description || "");
    setFormAppliesTo(item.applies_to || "ALL");
    setFormHalfDay(Boolean(item.is_half_day));
    setFormLockSchedule(Boolean(item.lock_schedule));
    setDrawerOpen(true);
  };

  const handleSave = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!formTitle.trim()) return;
    setSaving(true);
    setBanner(null);
    try {
      const campusVal = wingRestrictedCampusId
        ? wingRestrictedCampusId
        : formCampusId
        ? Number(formCampusId)
        : null;

      if (editingDay) {
        await apiRequest<AcademicCalendarDayItem>(`/governance/calendar-days/${editingDay.id}`, {
          method: "PUT",
          body: JSON.stringify({
            calendar_date: formStartDate,
            campus_id: campusVal,
            day_type: formType,
            title: formTitle.trim(),
            description: formDescription.trim() || null,
            applies_to: formAppliesTo,
            is_half_day: formHalfDay,
            lock_schedule: formLockSchedule,
          }),
        });
        setBanner({ type: "ok", text: "Calendar day updated (existing schedules preserved untouched)." });
      } else {
        await apiRequest<AcademicCalendarDayItem>("/governance/calendar-days", {
          method: "POST",
          body: JSON.stringify({
            calendar_date: formStartDate,
            end_date: formEndDate || formStartDate,
            campus_id: campusVal,
            day_type: formType,
            title: formTitle.trim(),
            description: formDescription.trim() || null,
            applies_to: formAppliesTo,
            is_half_day: formHalfDay,
            lock_schedule: formLockSchedule,
          }),
        });
        const span = inclusiveDayCount(formStartDate, formEndDate || formStartDate);
        setBanner({
          type: "ok",
          text:
            span > 1
              ? `Added ${span} calendar day(s) for '${formTitle.trim()}' — existing schedules preserved untouched.`
              : `Calendar day '${formTitle.trim()}' saved — existing schedules preserved untouched.`,
        });
      }
      setDrawerOpen(false);
      await loadData();
    } catch (err) {
      setBanner({ type: "err", text: err instanceof ApiError ? err.message : "Failed to save calendar entry." });
    } finally {
      setSaving(false);
    }
  };

  const handleArchiveToggle = async (item: AcademicCalendarDayItem, restore: boolean) => {
    setBanner(null);
    try {
      await apiRequest(`/governance/calendar-days/${item.id}/${restore ? "restore" : "archive"}`, {
        method: "POST",
      });
      setBanner({
        type: "ok",
        text: restore
          ? "Calendar day restored & active DSP timelines updated."
          : "Calendar day archived safely (history & schedules preserved).",
      });
      await loadData();
    } catch (err) {
      setBanner({ type: "err", text: err instanceof ApiError ? err.message : "Action failed." });
    }
  };

  const canEditItem = (item: AcademicCalendarDayItem): boolean => {
    if (!canManage) return false;
    if (wingRestrictedCampusId !== null) {
      return Number(item.campus_id) === wingRestrictedCampusId;
    }
    return true;
  };

  const handleExportCsv = async (reportType: "holiday_register" | "holiday_leave_summary" | "sunday_duty_log") => {
    const bounds = monthBounds(activeMonth);
    try {
      await downloadReportCsv(reportType, {
        campusId: effectiveCampusFilter ? Number(effectiveCampusFilter) : undefined,
        dateFrom: tab === "calendar" ? bounds.from : dateFrom,
        dateTo: tab === "calendar" ? bounds.to : dateTo,
      });
    } catch (err) {
      setBanner({ type: "err", text: err instanceof ApiError ? err.message : "CSV export failed." });
    }
  };

  if (loading || !user) {
    return (
      <div className="min-h-screen flex items-center justify-center bg-[#F6F8FA]">
        <LoadingState label="Loading Academic Calendar..." />
      </div>
    );
  }

  const sum = report?.summary;
  const spanPreview = inclusiveDayCount(formStartDate, formEndDate || formStartDate);

  return (
    <AppShell
      user={user}
      title="Academic Calendar — Holidays & Exam Days"
      subtitle="Manage holidays, vacations, exam days, and working overrides without deleting existing schedules — plus full leave counts report"
      headerActions={
        <div className="flex items-center gap-1.5 flex-nowrap overflow-x-auto no-scrollbar max-w-full">
          {canManage && (
            <button
              type="button"
              disabled={busy}
              onClick={async () => {
                const yr = Number(activeMonth.slice(0, 4)) || new Date().getFullYear();
                const targetCampus = wingRestrictedCampusId
                  ? wingRestrictedCampusId
                  : effectiveCampusFilter
                  ? Number(effectiveCampusFilter)
                  : null;
                setBanner(null);
                try {
                  const res = await apiRequest<{ success: boolean; message?: string }>(
                    "/governance/calendar-days/load-fixed-holidays",
                    {
                      method: "POST",
                      body: JSON.stringify({ year: yr, campus_id: targetCampus }),
                    }
                  );
                  setBanner({
                    type: "ok",
                    text: res.message || `Fixed annual holidays loaded for ${yr}.`,
                  });
                  await loadData(true);
                } catch (err) {
                  setBanner({
                    type: "err",
                    text: err instanceof ApiError ? err.message : "Failed to load fixed holidays.",
                  });
                }
              }}
              className="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg border border-[#3B4FBF]/40 bg-[#EEF1FA] text-[#010440] text-xs font-semibold hover:bg-[#E1E7F7] disabled:opacity-60 whitespace-nowrap shrink-0"
            >
              <CalendarDays className="w-3.5 h-3.5 text-[#3B4FBF] shrink-0" />
              Load Fixed Holidays ({activeMonth.slice(0, 4)})
            </button>
          )}
          {canManage && (
            <button
              type="button"
              onClick={() => openAddDrawer(todayIst)}
              className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-[#3B4FBF] text-white text-xs font-semibold hover:bg-[#2E3FA0] whitespace-nowrap shrink-0"
            >
              <Plus className="w-3.5 h-3.5 shrink-0" />
              Add Holiday / Exam Day
            </button>
          )}
        </div>
      }
    >
      <div className="space-y-4">
        {banner && (
          <div
            role={banner.type === "err" ? "alert" : "status"}
            className={`px-3.5 py-2.5 rounded-lg border text-xs flex items-center justify-between gap-2 ${
              banner.type === "ok"
                ? "bg-[#F3F5E4] border-[#99A637]/60 text-[#3F4A0E]"
                : "bg-rose-50 border-rose-300 text-rose-800"
            }`}
          >
            <span>{banner.text}</span>
            <button
              type="button"
              onClick={() => setBanner(null)}
              className="text-[11px] font-bold underline shrink-0"
            >
              Close
            </button>
          </div>
        )}

        {/* Compact Holiday Protection Badge + Info Box */}
        <div className="flex items-center gap-1.5 text-xs font-semibold text-[#010440]">
          <ShieldCheck className="w-4 h-4 text-[#3B4FBF] shrink-0" />
          <span>Holiday Protection Enabled</span>
          <InfoHint
            title="Holiday Protection"
            text="Declaring a holiday never deletes existing timetable slots or daily records. Locked holidays pause missing-entry flags and track Sunday duty separately."
          />
        </div>

        {/* 4 Flat KPI Cards */}
        <div className="grid grid-cols-2 lg:grid-cols-4 gap-3">
          <div className="card-clean rounded-xl bg-white p-3.5">
            <p className="text-[10px] font-bold uppercase tracking-wider text-[#4B71BF]">
              Calendar Days / Working
            </p>
            <p className="text-xl font-bold text-[#010440] tabular-nums mt-1">
              {sum?.net_working_days ?? 0}d
              <span className="text-xs font-medium text-slate-600 ml-1">
                / {sum?.total_calendar_days ?? 0}d
              </span>
            </p>
          </div>
          <div className="card-clean rounded-xl bg-white p-3.5">
            <p className="text-[10px] font-bold uppercase tracking-wider text-[#4B71BF]">
              Declared Holidays &amp; Sundays
            </p>
            <p className="text-xl font-bold text-amber-800 tabular-nums mt-1">
              {sum?.total_holiday_days ?? 0}d
              <span className="text-[11px] font-normal text-slate-600 ml-1.5">
                + {sum?.sunday_off_days ?? 0} Sun off ({sum?.sunday_duty_count ?? 0} duty)
              </span>
            </p>
          </div>
          <div className="card-clean rounded-xl bg-white p-3.5">
            <p className="text-[10px] font-bold uppercase tracking-wider text-[#4B71BF]">
              Exam Days &amp; Events
            </p>
            <p className="text-xl font-bold text-[#3B4FBF] tabular-nums mt-1">
              {sum?.exam_days_count ?? 0}
              <span className="text-xs font-medium text-slate-600 ml-1">
                exam · {sum?.event_days_count ?? 0} event
              </span>
            </p>
          </div>
          <div className="card-clean rounded-xl bg-white p-3.5">
            <p className="text-[10px] font-bold uppercase tracking-wider text-[#4B71BF]">
              Staff Approved Leave Days
            </p>
            <p className="text-xl font-bold text-[#010440] tabular-nums mt-1">
              {sum?.total_personal_leave_days ?? 0}d
              <span className="text-[11px] font-normal text-slate-600 ml-1.5">
                ({sum?.people_with_leaves_count ?? 0} staff · {sum?.pending_leave_requests ?? 0} pend)
              </span>
            </p>
          </div>
        </div>

        {/* Controls & Tabs */}
        <div className="card-clean rounded-xl bg-white p-3 flex flex-col lg:flex-row lg:items-center justify-between gap-2.5">
          <div className="flex items-center gap-1.5 flex-nowrap overflow-x-auto no-scrollbar max-w-full">
            <button
              type="button"
              onClick={() => setTab("calendar")}
              className={`px-3 py-1.5 rounded-lg text-xs font-semibold whitespace-nowrap shrink-0 ${
                tab === "calendar"
                  ? "bg-[#3B4FBF]/[0.10] text-[#010440]"
                  : "bg-[#F6F8FA] text-[#010440] border border-slate-200 hover:bg-slate-100"
              }`}
            >
              Calendar Grid &amp; Register ({days.length})
            </button>
            <button
              type="button"
              onClick={() => setTab("summary")}
              className={`px-3 py-1.5 rounded-lg text-xs font-semibold whitespace-nowrap shrink-0 ${
                tab === "summary"
                  ? "bg-[#3B4FBF]/[0.10] text-[#010440]"
                  : "bg-[#F6F8FA] text-[#010440] border border-slate-200 hover:bg-slate-100"
              }`}
            >
              Holiday, Sunday Off &amp; Leave Summary
            </button>
          </div>

          <div className="flex flex-wrap items-center gap-2 text-xs">
            {tab === "calendar" ? (
              <div className="inline-flex items-center border border-slate-200 rounded-lg bg-[#F6F8FA]">
                <button
                  type="button"
                  onClick={() => setActiveMonth((m) => shiftMonth(m, -1))}
                  className="p-1.5 hover:bg-slate-200/70"
                  title="Previous Month"
                >
                  <ChevronLeft className="w-3.5 h-3.5" />
                </button>
                <span className="px-2.5 font-semibold text-[#010440] min-w-[125px] text-center">
                  {monthInfo.label}
                </span>
                <button
                  type="button"
                  onClick={() => setActiveMonth((m) => shiftMonth(m, 1))}
                  className="p-1.5 hover:bg-slate-200/70"
                  title="Next Month"
                >
                  <ChevronRight className="w-3.5 h-3.5" />
                </button>
              </div>
            ) : (
              <div className="flex flex-wrap items-center gap-1.5">
                <input
                  type="date"
                  value={dateFrom}
                  onChange={(e) => setDateFrom(e.target.value)}
                  className="px-2 py-1.5 border border-slate-200 rounded-lg font-mono text-[11px] bg-white"
                />
                <span className="text-slate-500">to</span>
                <input
                  type="date"
                  value={dateTo}
                  onChange={(e) => setDateTo(e.target.value)}
                  className="px-2 py-1.5 border border-slate-200 rounded-lg font-mono text-[11px] bg-white"
                />
              </div>
            )}

            <select
              value={effectiveCampusFilter}
              disabled={wingRestrictedCampusId !== null}
              onChange={(e) => setCampusFilter(e.target.value)}
              className="px-2 py-1.5 border border-slate-200 rounded-lg bg-white text-[11px]"
            >
              {wingRestrictedCampusId === null && <option value="">All Wings</option>}
              {campuses.map((c) => (
                <option key={c.id} value={String(c.id)}>
                  {c.code} — {c.name}
                </option>
              ))}
            </select>

            {tab === "calendar" && (
              <>
                <select
                  value={typeFilter}
                  onChange={(e) => setTypeFilter(e.target.value)}
                  className="px-2 py-1.5 border border-slate-200 rounded-lg bg-white text-[11px]"
                >
                  <option value="ALL">All Types</option>
                  {DAY_TYPE_OPTIONS.map((t) => (
                    <option key={t.value} value={t.value}>
                      {t.label}
                    </option>
                  ))}
                </select>
                <label className="inline-flex items-center gap-1.5 text-[11px] text-slate-700 cursor-pointer">
                  <input
                    type="checkbox"
                    checked={includeArchived}
                    onChange={(e) => setIncludeArchived(e.target.checked)}
                    className="rounded border-slate-300"
                  />
                  Show Archived
                </label>
              </>
            )}
          </div>
        </div>

        {busy ? (
          <div className="card-clean rounded-xl bg-white py-10">
            <LoadingState label="Loading calendar & leave report..." compact />
          </div>
        ) : tab === "calendar" ? (
          <div className="space-y-4">
            {/* Monthly Calendar Grid */}
            <div className="card-clean rounded-xl bg-white overflow-hidden">
              <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-xs font-semibold flex flex-wrap items-center justify-between gap-2">
                <span className="inline-flex items-center gap-1.5">
                  <CalendarDays className="w-3.5 h-3.5" />
                  {monthInfo.label} — Visual Schedule Calendar
                </span>
                <span className="text-[11px] font-normal text-slate-600">
                  {canManage ? "Click any date cell to add a holiday / exam day" : "Read-only calendar view"}
                </span>
              </div>
              <div className="overflow-x-auto ocs-scroll">
                <div className="min-w-[680px]">
                  <div className="grid grid-cols-7 bg-[#F6F8FA] border-b border-slate-200 text-[10px] font-bold uppercase tracking-wider text-[#4B71BF]">
                    {["Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun"].map((wd) => (
                      <div key={wd} className="px-2 py-1.5 border-r last:border-r-0 border-slate-200/70">
                        {wd}
                      </div>
                    ))}
                  </div>
                  <div className="grid grid-cols-7">
                    {monthGridCells.map((cell, idx) => {
                      const isToday = cell.date === todayIst;
                      return (
                        <div
                          key={cell.date || `blank-${idx}`}
                          onClick={() => {
                            if (cell.date && canManage) openAddDrawer(cell.date);
                          }}
                          className={`min-h-[82px] p-1.5 border-r border-b border-slate-200/70 text-[11px] ${
                            !cell.date
                              ? "bg-slate-50/60"
                              : cell.isSunday
                              ? "bg-slate-50/80"
                              : "bg-white hover:bg-[#F6F8FA]/80"
                          } ${cell.date && canManage ? "cursor-pointer" : ""}`}
                        >
                          {cell.date && (
                            <>
                              <div className="flex items-center justify-between mb-1">
                                <span
                                  className={`inline-flex items-center justify-center w-5 h-5 rounded-md text-[10px] font-bold tabular-nums ${
                                    isToday
                                      ? "bg-[#3B4FBF] text-white"
                                      : cell.isSunday
                                      ? "text-rose-600"
                                      : "text-[#010440]"
                                  }`}
                                >
                                  {cell.dayNum}
                                </span>
                                {cell.isSunday && cell.items.length === 0 && (
                                  <span className="text-[10px] font-semibold text-rose-600">Sun Off</span>
                                )}
                              </div>
                              <div className="space-y-1">
                                {cell.isSunday &&
                                  (report?.sunday_duty_records || []).some(
                                    (sd) => sd.schedule_date === cell.date
                                  ) && (
                                    <div className="px-1.5 py-0.5 rounded-md border border-[#3B4FBF]/40 bg-[#EEF1FA] text-[#010440] text-[10px] font-bold truncate">
                                      Sunday Duty (
                                      {
                                        (report?.sunday_duty_records || []).filter(
                                          (sd) => sd.schedule_date === cell.date
                                        ).length
                                      }{" "}
                                      staff)
                                    </div>
                                  )}
                                {cell.items.slice(0, 3).map((it) => {
                                  const st = getTypeStyle(it.day_type);
                                  return (
                                    <button
                                      key={it.id}
                                      type="button"
                                      onClick={(e) => {
                                        e.stopPropagation();
                                        if (canEditItem(it)) openEditDrawer(it);
                                      }}
                                      className={`w-full text-left px-1.5 py-0.5 rounded-md border text-[10px] leading-tight truncate ${st.cellClass} ${
                                        !it.is_active ? "opacity-50 line-through" : ""
                                      }`}
                                      title={`${it.title} (${it.day_type} · ${it.campus_code})`}
                                    >
                                      <span className="font-semibold">{it.title}</span>
                                      <span className="ml-1 opacity-75">{it.campus_code}</span>
                                    </button>
                                  );
                                })}
                                {cell.items.length > 3 && (
                                  <span className="text-[10px] text-slate-600 font-semibold">
                                    +{cell.items.length - 3} more
                                  </span>
                                )}
                              </div>
                            </>
                          )}
                        </div>
                      );
                    })}
                  </div>
                </div>
              </div>
            </div>

            {/* Register Table */}
            <div className="card-clean rounded-xl bg-white overflow-hidden">
              <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-xs font-semibold flex flex-wrap items-center justify-between gap-2">
                <span>Calendar Entries Register ({days.length})</span>
                <button
                  type="button"
                  onClick={() => void handleExportCsv("holiday_register")}
                  className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-white hover:border-[#3B4FBF]/45 border border-slate-200 text-[#010440] text-[11px] font-semibold"
                >
                  <Download className="w-3 h-3" />
                  Export Register CSV
                </button>
              </div>
              {days.length === 0 ? (
                <div className="p-6 text-center text-xs text-slate-600">
                  No holidays or exam days declared for this month. Use &ldquo;Load Fixed Holidays&rdquo; or &ldquo;Add Holiday / Exam Day&rdquo;.
                </div>
              ) : (
                <>
                  {/* Mobile stacked cards */}
                  <div className="divide-y divide-slate-100 sm:hidden">
                    {days.map((d) => {
                      const st = getTypeStyle(d.day_type);
                      return (
                        <div key={`m-${d.id}`} className={`p-3 space-y-1.5 text-xs ${!d.is_active ? "opacity-60 bg-slate-50" : ""}`}>
                          <div className="flex items-start justify-between gap-2">
                            <div>
                              <span className="font-mono font-bold text-[#3B4FBF]">{d.calendar_date}</span>
                              <p className="font-semibold text-[#010440] mt-0.5">{d.title}</p>
                            </div>
                            <span className={`px-1.5 py-0.5 rounded-md border text-[10px] font-bold shrink-0 ${st.badgeClass}`}>
                              {d.day_type}
                            </span>
                          </div>
                          <div className="flex flex-wrap items-center gap-2 text-[11px] text-slate-700">
                            <span>{d.campus_code}</span>
                            <span>· {d.applies_to}</span>
                            <span>· {d.is_half_day ? "Half Day (0.5d)" : `${d.day_weight}d`}</span>
                            <span>· Preserved: {d.preserved_ocs_slots} OCS / {d.preserved_dpr_tasks} DPR</span>
                          </div>
                          {canEditItem(d) && (
                            <div className="flex items-center gap-2 pt-1">
                              <button
                                type="button"
                                onClick={() => openEditDrawer(d)}
                                className="text-[11px] font-semibold text-[#3B4FBF] hover:underline"
                              >
                                Edit
                              </button>
                              <button
                                type="button"
                                onClick={() => void handleArchiveToggle(d, !d.is_active)}
                                className={`text-[11px] font-semibold hover:underline ${
                                  d.is_active ? "text-amber-700" : "text-emerald-700"
                                }`}
                              >
                                {d.is_active ? "Archive" : "Restore"}
                              </button>
                            </div>
                          )}
                        </div>
                      );
                    })}
                  </div>

                  {/* Desktop table */}
                  <div className="hidden sm:block overflow-x-auto ocs-scroll">
                    <table className="w-full text-xs">
                      <thead className="bg-[#F6F8FA] text-[#4B71BF] border-b border-slate-200">
                        <tr className="text-left text-[10px] uppercase tracking-wider">
                          <th scope="col" className="px-3 py-2">Date</th>
                          <th scope="col" className="px-3 py-2">Wing</th>
                          <th scope="col" className="px-3 py-2">Type</th>
                          <th scope="col" className="px-3 py-2">Title &amp; Note</th>
                          <th scope="col" className="px-3 py-2">Applies To</th>
                          <th scope="col" className="px-3 py-2">Weight</th>
                          <th scope="col" className="px-3 py-2">Schedule Lock</th>
                          <th scope="col" className="px-3 py-2">Preserved Schedules</th>
                          <th scope="col" className="px-3 py-2">Status</th>
                          {canManage && <th scope="col" className="px-3 py-2 text-right">Actions</th>}
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-slate-100">
                        {days.map((d) => {
                          const st = getTypeStyle(d.day_type);
                          return (
                            <tr key={d.id} className={!d.is_active ? "bg-slate-50/80 opacity-65" : "hover:bg-[#F6F8FA]/60"}>
                              <td className="px-3 py-2 font-mono font-semibold text-[#010440] whitespace-nowrap tabular-nums">
                                {d.calendar_date}
                              </td>
                              <td className="px-3 py-2 whitespace-nowrap font-semibold text-[#4B71BF]">
                                {d.campus_code}
                              </td>
                              <td className="px-3 py-2 whitespace-nowrap">
                                <span className={`px-1.5 py-0.5 rounded-md border text-[10px] font-bold ${st.badgeClass}`}>
                                  {d.day_type}
                                </span>
                              </td>
                              <td className="px-3 py-2 min-w-[200px]">
                                <div className="font-semibold text-[#010440]">{d.title}</div>
                                {d.description && (
                                  <div className="text-[10px] text-slate-600 mt-0.5">{d.description}</div>
                                )}
                              </td>
                              <td className="px-3 py-2 whitespace-nowrap text-[11px] text-slate-700">{d.applies_to}</td>
                              <td className="px-3 py-2 whitespace-nowrap tabular-nums font-semibold">
                                {d.is_half_day ? "0.5d (Half)" : `${d.day_weight}d`}
                              </td>
                              <td className="px-3 py-2 whitespace-nowrap">
                                {d.blocks_schedule ? (
                                  <span className="inline-flex items-center gap-1 text-[10px] font-bold text-amber-800">
                                    <Lock className="w-3 h-3" /> Locked
                                  </span>
                                ) : (
                                  <span className="inline-flex items-center gap-1 text-[10px] font-semibold text-slate-600">
                                    <Unlock className="w-3 h-3" /> Open
                                  </span>
                                )}
                              </td>
                              <td className="px-3 py-2 whitespace-nowrap tabular-nums text-[11px] text-slate-700">
                                {d.preserved_ocs_slots} OCS / {d.preserved_dpr_tasks} DPR
                              </td>
                              <td className="px-3 py-2 whitespace-nowrap">
                                <span
                                  className={`px-1.5 py-0.5 rounded-md text-[10px] font-bold ${
                                    d.is_active ? "bg-[#F3F5E4] text-[#4E5A14]" : "bg-slate-200 text-slate-700"
                                  }`}
                                >
                                  {d.is_active ? "ACTIVE" : "ARCHIVED"}
                                </span>
                              </td>
                              {canManage && (
                                <td className="px-3 py-2 text-right whitespace-nowrap">
                                  {canEditItem(d) ? (
                                    <div className="inline-flex items-center gap-2">
                                      <button
                                        type="button"
                                        onClick={() => openEditDrawer(d)}
                                        className="inline-flex items-center gap-1 text-[11px] font-semibold text-[#3B4FBF] hover:underline"
                                      >
                                        <Pencil className="w-3 h-3" /> Edit
                                      </button>
                                      <button
                                        type="button"
                                        onClick={() => void handleArchiveToggle(d, !d.is_active)}
                                        className={`inline-flex items-center gap-1 text-[11px] font-semibold hover:underline ${
                                          d.is_active ? "text-amber-700" : "text-emerald-700"
                                        }`}
                                      >
                                        {d.is_active ? (
                                          <>
                                            <Archive className="w-3 h-3" /> Archive
                                          </>
                                        ) : (
                                          <>
                                            <RotateCcw className="w-3 h-3" /> Restore
                                          </>
                                        )}
                                      </button>
                                    </div>
                                  ) : (
                                    <span className="text-[10px] text-slate-500">Global / Read-only</span>
                                  )}
                                </td>
                              )}
                            </tr>
                          );
                        })}
                      </tbody>
                    </table>
                  </div>
                </>
              )}
            </div>
          </div>
        ) : (
          <div className="space-y-4">
            {/* Wing Breakdown Cards */}
            {report?.wing_breakdown && report.wing_breakdown.length > 0 && (
              <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                {report.wing_breakdown.map((w) => (
                  <div key={w.campus_id} className="card-clean rounded-xl bg-white p-3.5 text-xs space-y-1.5">
                    <div className="flex items-center justify-between">
                      <span className="font-bold text-[#010440]">{w.campus_code}</span>
                      <span className="text-[10px] text-slate-600 truncate ml-2">{w.campus_name}</span>
                    </div>
                    <div className="grid grid-cols-3 gap-2 pt-1 tabular-nums text-[11px]">
                      <div>
                        <p className="text-[10px] uppercase text-[#4B71BF] font-bold">Holidays</p>
                        <p className="font-bold text-amber-800">{w.holiday_days}d</p>
                      </div>
                      <div>
                        <p className="text-[10px] uppercase text-[#4B71BF] font-bold">Exams</p>
                        <p className="font-bold text-[#3B4FBF]">{w.exam_days}</p>
                      </div>
                      <div>
                        <p className="text-[10px] uppercase text-[#4B71BF] font-bold">Working</p>
                        <p className="font-bold text-[#4E5A14]">{w.net_working_days}d</p>
                      </div>
                    </div>
                  </div>
                ))}
              </div>
            )}

            {/* Per-Person Holiday & Leave Summary */}
            <div className="card-clean rounded-xl bg-white overflow-hidden">
              <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-xs font-semibold flex flex-wrap items-center justify-between gap-2">
                <span>
                  Staff &amp; Teacher Holiday, Sunday Off &amp; Leave Summary ({filteredPeople.length})
                </span>
                <div className="flex flex-wrap items-center gap-2">
                  <input
                    type="text"
                    value={personSearch}
                    onChange={(e) => setPersonSearch(e.target.value)}
                    placeholder="Search teacher / staff..."
                    className="px-2 py-1 rounded-lg border border-slate-200 bg-white text-[#010440] text-[11px] w-44"
                  />
                  <button
                    type="button"
                    onClick={() => void handleExportCsv("sunday_duty_log")}
                    className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-white hover:border-[#3B4FBF]/45 border border-slate-200 text-[#010440] text-[11px] font-semibold whitespace-nowrap shrink-0"
                  >
                    <Download className="w-3 h-3 shrink-0" />
                    Sunday Duty CSV
                  </button>
                  <button
                    type="button"
                    onClick={() => void handleExportCsv("holiday_leave_summary")}
                    className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-white hover:border-[#3B4FBF]/45 border border-slate-200 text-[#010440] text-[11px] font-semibold whitespace-nowrap shrink-0"
                  >
                    <Download className="w-3 h-3 shrink-0" />
                    Leave Summary CSV
                  </button>
                </div>
              </div>
              {filteredPeople.length === 0 ? (
                <div className="p-6 text-center text-xs text-slate-600">
                  No staff or leave records found for the selected period.
                </div>
              ) : (
                <div className="overflow-x-auto ocs-scroll">
                  <table className="w-full text-xs">
                    <thead className="bg-[#F6F8FA] text-[#4B71BF] border-b border-slate-200">
                      <tr className="text-left text-[10px] uppercase tracking-wider">
                        <th scope="col" className="px-3 py-2">Staff / Teacher</th>
                        <th scope="col" className="px-3 py-2">Role · Wing</th>
                        <th scope="col" className="px-3 py-2 text-right">Wing Holidays</th>
                        <th scope="col" className="px-3 py-2 text-right">Approved Leaves</th>
                        <th scope="col" className="px-3 py-2 text-right">CL / SL / EL / OD</th>
                        <th scope="col" className="px-3 py-2 text-right">Half Days</th>
                        <th scope="col" className="px-3 py-2 text-right">Pending</th>
                        <th scope="col" className="px-3 py-2 text-right">Total Off</th>
                        <th scope="col" className="px-3 py-2 text-right">Sun Off</th>
                        <th scope="col" className="px-3 py-2 text-right">Sun Duty</th>
                        <th scope="col" className="px-3 py-2 text-right">Net Working</th>
                        <th scope="col" className="px-3 py-2">Leave Dates</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100 tabular-nums">
                      {filteredPeople.map((p) => (
                        <tr key={p.person_key} className="hover:bg-[#F6F8FA]/60">
                          <td className="px-3 py-2 whitespace-nowrap">
                            <div className="font-semibold text-[#010440]">{p.name}</div>
                            <div className="text-[10px] font-mono text-slate-600">{p.code}</div>
                          </td>
                          <td className="px-3 py-2 whitespace-nowrap text-[11px] text-slate-700">
                            {p.role_label} · <span className="font-semibold text-[#4B71BF]">{p.campus_code}</span>
                          </td>
                          <td className="px-3 py-2 text-right font-semibold text-amber-800">{p.wing_holiday_days}d</td>
                          <td className="px-3 py-2 text-right font-bold text-[#010440]">{p.approved_leave_days}d</td>
                          <td className="px-3 py-2 text-right text-[11px] text-slate-700">
                            {p.cl_days} / {p.sl_days} / {p.el_days} / {p.od_days}
                          </td>
                          <td className="px-3 py-2 text-right text-slate-700">{p.half_days_count}</td>
                          <td className="px-3 py-2 text-right text-amber-700">{p.pending_leave_days}d</td>
                          <td className="px-3 py-2 text-right font-bold text-rose-700">{p.total_days_off}d</td>
                          <td className="px-3 py-2 text-right text-slate-700">{p.sunday_off_days ?? 0}</td>
                          <td className="px-3 py-2 text-right font-bold text-[#3B4FBF]">
                            {(p.sunday_duty_days ?? 0) > 0
                              ? `${p.sunday_duty_days}d (${Math.round(((p.sunday_duty_minutes ?? 0) / 60) * 10) / 10}h)`
                              : "—"}
                          </td>
                          <td className="px-3 py-2 text-right font-bold text-[#4E5A14]">{p.net_working_days}d</td>
                          <td className="px-3 py-2 text-[10px] text-slate-700 max-w-[240px]">
                            {p.leave_dates.length > 0 ? p.leave_dates.join(", ") : "—"}
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </div>

            {/* Sunday Duty Log (Faculty Called on Weekly Off) */}
            <div className="card-clean rounded-xl bg-white overflow-hidden">
              <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-xs font-semibold flex flex-wrap items-center justify-between gap-2">
                <span>
                  Sunday Duty Log — Faculty Called on Weekly Off ({report?.sunday_duty_records?.length ?? 0})
                </span>
                <span className="text-[11px] font-normal text-slate-600 tabular-nums">
                  {sum?.sunday_off_days ?? 0} Sunday off(s) · {sum?.sunday_duty_hours ?? 0}h duty logged
                </span>
              </div>
              {(report?.sunday_duty_records?.length ?? 0) === 0 ? (
                <div className="p-5 text-center text-xs text-slate-600">
                  No faculty were called for Sunday duty in this date range.
                </div>
              ) : (
                <div className="overflow-x-auto ocs-scroll">
                  <table className="w-full text-xs">
                    <thead className="bg-[#F6F8FA] text-[#4B71BF] border-b border-slate-200">
                      <tr className="text-left text-[10px] uppercase tracking-wider">
                        <th scope="col" className="px-3 py-2">Sunday Date</th>
                        <th scope="col" className="px-3 py-2">Faculty</th>
                        <th scope="col" className="px-3 py-2">Wing</th>
                        <th scope="col" className="px-3 py-2 text-right">Slots</th>
                        <th scope="col" className="px-3 py-2 text-right">Duty Hours</th>
                        <th scope="col" className="px-3 py-2">Task Types</th>
                        <th scope="col" className="px-3 py-2">Override / Note</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100 tabular-nums">
                      {(report?.sunday_duty_records || []).map((sd, idx) => (
                        <tr key={`${sd.schedule_date}-${sd.faculty_id}-${idx}`} className="hover:bg-[#F6F8FA]/60">
                          <td className="px-3 py-2 font-mono font-semibold text-[#010440] whitespace-nowrap">
                            {sd.schedule_date}
                          </td>
                          <td className="px-3 py-2 whitespace-nowrap font-semibold text-[#010440]">
                            {sd.faculty_code} · {sd.faculty_name}
                          </td>
                          <td className="px-3 py-2 whitespace-nowrap font-semibold text-[#4B71BF]">
                            {sd.campus_code}
                          </td>
                          <td className="px-3 py-2 text-right">{sd.slots_count}</td>
                          <td className="px-3 py-2 text-right font-bold text-[#3B4FBF]">
                            {sd.duty_hours}h ({sd.duty_minutes}m)
                          </td>
                          <td className="px-3 py-2 whitespace-nowrap text-[11px]">{sd.task_types}</td>
                          <td className="px-3 py-2 text-[11px] text-slate-700">{sd.override_note}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </div>

            {/* Individual Leave History Entries */}
            {report?.leave_entries && report.leave_entries.length > 0 && (
              <div className="card-clean rounded-xl bg-white overflow-hidden">
                <div className="px-4 py-2.5 bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-xs font-semibold">
                  Detailed Leave Entries ({report.leave_entries.length})
                </div>
                <div className="overflow-x-auto ocs-scroll">
                  <table className="w-full text-xs">
                    <thead className="bg-[#F6F8FA] text-[#4B71BF] border-b border-slate-200">
                      <tr className="text-left text-[10px] uppercase tracking-wider">
                        <th scope="col" className="px-3 py-2">Date</th>
                        <th scope="col" className="px-3 py-2">Staff</th>
                        <th scope="col" className="px-3 py-2">Wing</th>
                        <th scope="col" className="px-3 py-2">Type / Scope</th>
                        <th scope="col" className="px-3 py-2 text-right">Days</th>
                        <th scope="col" className="px-3 py-2">Status</th>
                        <th scope="col" className="px-3 py-2">Replacement</th>
                        <th scope="col" className="px-3 py-2">Reason</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                      {report.leave_entries.map((lv) => (
                        <tr key={lv.id} className="hover:bg-[#F6F8FA]/60">
                          <td className="px-3 py-2 font-mono font-semibold text-[#010440] whitespace-nowrap">
                            {lv.leave_date}
                            {lv.on_holiday && (
                              <span className="ml-1 px-1 py-0.5 rounded-sm bg-amber-100 text-amber-900 text-[10px] font-bold">
                                HOLIDAY
                              </span>
                            )}
                          </td>
                          <td className="px-3 py-2 whitespace-nowrap font-semibold text-[#010440]">
                            {lv.name} <span className="text-[10px] font-mono text-slate-600">({lv.code})</span>
                          </td>
                          <td className="px-3 py-2 whitespace-nowrap text-[#4B71BF] font-semibold">{lv.campus_code}</td>
                          <td className="px-3 py-2 whitespace-nowrap text-[11px]">
                            {lv.leave_type} · {lv.leave_scope}
                          </td>
                          <td className="px-3 py-2 text-right font-bold tabular-nums">{lv.days_count}d</td>
                          <td className="px-3 py-2 whitespace-nowrap">
                            <span
                              className={`px-1.5 py-0.5 rounded-md text-[10px] font-bold ${
                                lv.status === "APPROVED"
                                  ? "bg-[#F3F5E4] text-[#4E5A14]"
                                  : lv.status === "PENDING"
                                  ? "bg-amber-100 text-amber-900"
                                  : "bg-rose-100 text-rose-800"
                              }`}
                            >
                              {lv.status}
                            </span>
                          </td>
                          <td className="px-3 py-2 whitespace-nowrap text-[11px] text-slate-700">
                            {lv.replacement_name || "—"}
                          </td>
                          <td className="px-3 py-2 text-[11px] text-slate-700 max-w-[260px]">{lv.reason || "—"}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              </div>
            )}
          </div>
        )}
      </div>

      {/* Add / Edit Drawer */}
      <SideDrawer
        open={drawerOpen}
        onClose={() => setDrawerOpen(false)}
        title={editingDay ? "Edit Calendar Day" : "Add Holiday / Exam Day"}
        subtitle="Existing schedules stay preserved untouched — only locks future edits when enabled."
      >
        <form onSubmit={handleSave} className="p-4 space-y-3.5 text-xs">
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <label className="space-y-1">
              <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                {editingDay ? "Date" : "Start Date"}
              </span>
              <input
                type="date"
                required
                value={formStartDate}
                onChange={(e) => {
                  const val = e.target.value;
                  setFormStartDate(val);
                  if (!editingDay && (!formEndDate || formEndDate < val)) setFormEndDate(val);
                }}
                className="w-full px-2.5 py-2 border border-slate-200 rounded-lg font-mono bg-white"
              />
            </label>
            {!editingDay && (
              <label className="space-y-1">
                <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                  End Date (Range = {spanPreview}d)
                </span>
                <input
                  type="date"
                  min={formStartDate}
                  value={formEndDate}
                  onChange={(e) => setFormEndDate(e.target.value)}
                  className="w-full px-2.5 py-2 border border-slate-200 rounded-lg font-mono bg-white"
                />
              </label>
            )}
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <label className="space-y-1">
              <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Day Type</span>
              <select
                value={formType}
                onChange={(e) => {
                  const next = e.target.value as CalendarDayType;
                  setFormType(next);
                  setFormLockSchedule(next === "HOLIDAY" || next === "VACATION");
                }}
                className="w-full px-2.5 py-2 border border-slate-200 rounded-lg bg-white"
              >
                {DAY_TYPE_OPTIONS.map((t) => (
                  <option key={t.value} value={t.value}>
                    {t.label}
                  </option>
                ))}
              </select>
            </label>
            <label className="space-y-1">
              <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Wing / Campus Scope</span>
              <select
                value={formCampusId}
                disabled={wingRestrictedCampusId !== null}
                onChange={(e) => setFormCampusId(e.target.value)}
                className="w-full px-2.5 py-2 border border-slate-200 rounded-lg bg-white"
              >
                {wingRestrictedCampusId === null && <option value="">All Wings (Institute-Wide)</option>}
                {campuses.map((c) => (
                  <option key={c.id} value={String(c.id)}>
                    {c.code} — {c.name}
                  </option>
                ))}
              </select>
            </label>
          </div>

          <label className="space-y-1 block">
            <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Title / Reason</span>
            <input
              type="text"
              required
              maxLength={160}
              value={formTitle}
              onChange={(e) => setFormTitle(e.target.value)}
              placeholder="e.g. Diwali Vacation / NEET Minor Test / Republic Day"
              className="w-full px-2.5 py-2 border border-slate-200 rounded-lg bg-white"
            />
          </label>

          <label className="space-y-1 block">
            <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Description / Circular Note</span>
            <textarea
              rows={2}
              maxLength={1000}
              value={formDescription}
              onChange={(e) => setFormDescription(e.target.value)}
              placeholder="Optional instructions for teachers/students..."
              className="w-full px-2.5 py-2 border border-slate-200 rounded-lg bg-white"
            />
          </label>

          <label className="space-y-1 block">
            <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Applies To</span>
            <select
              value={formAppliesTo}
              onChange={(e) => setFormAppliesTo(e.target.value as CalendarAppliesTo)}
              className="w-full px-2.5 py-2 border border-slate-200 rounded-lg bg-white"
            >
              {APPLIES_TO_OPTIONS.map((a) => (
                <option key={a.value} value={a.value}>
                  {a.label}
                </option>
              ))}
            </select>
          </label>

          <div className="p-3 rounded-lg bg-[#F6F8FA] border border-slate-200 space-y-2.5">
            <label className="flex items-start gap-2 cursor-pointer">
              <input
                type="checkbox"
                checked={formHalfDay}
                onChange={(e) => setFormHalfDay(e.target.checked)}
                className="mt-0.5 rounded border-slate-300"
              />
              <span>
                <strong className="text-[#010440]">Half Day (0.5 day weight)</strong>
                <span className="block text-[10px] text-slate-600">
                  Counts as 0.5 day in holiday/leave totals and allows partial scheduling.
                </span>
              </span>
            </label>
            <label className="flex items-start gap-2 cursor-pointer">
              <input
                type="checkbox"
                checked={formLockSchedule}
                onChange={(e) => setFormLockSchedule(e.target.checked)}
                className="mt-0.5 rounded border-slate-300"
              />
              <span>
                <strong className="text-[#010440]">Lock Schedule on this Holiday</strong>
                <span className="block text-[10px] text-slate-600">
                  Existing OCS slots are never deleted — only new adds, edits, and removals are blocked until unlocked or overridden.
                </span>
              </span>
            </label>
          </div>

          <div className="flex items-center justify-end gap-2 pt-2 border-t border-slate-200">
            <button
              type="button"
              onClick={() => setDrawerOpen(false)}
              className="px-3 py-1.5 rounded-lg border border-slate-200 bg-white text-[#010440] font-semibold"
            >
              Cancel
            </button>
            <button
              type="submit"
              disabled={saving}
              className="px-4 py-1.5 rounded-lg bg-[#3B4FBF] text-white font-semibold hover:bg-[#2E3FA0] disabled:opacity-60"
            >
              {saving ? "Saving..." : editingDay ? "Save Changes" : `Add ${spanPreview > 1 ? `${spanPreview} Days` : "Day"}`}
            </button>
          </div>
        </form>
      </SideDrawer>
    </AppShell>
  );
}
