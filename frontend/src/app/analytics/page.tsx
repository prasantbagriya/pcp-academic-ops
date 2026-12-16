"use client";

import { useCallback, useEffect, useState } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import {
  AlertTriangle,
  Bell,
  Download,
  ExternalLink,
  FileSpreadsheet,
  FileText,
  Flag,
  Send,
  Upload,
} from "lucide-react";
import { AppShell } from "@/components/AppShell";
import { LoadingState } from "@/components/LoadingState";
import { NotificationFeedList } from "@/components/NotificationFeedList";
import { ResponsiveTabs } from "@/components/ResponsiveTabs";
import {
  apiRequest,
  downloadExcelExport,
  IS_STATIC_EXPORT,
  navigateClientHref,
} from "@/lib/api";
import { useAuthGuard } from "@/lib/useAuthGuard";
import { getTodayIstYmd } from "@/lib/dateIst";
import type { NotificationLogItem, WingBreakAnalysisPayload } from "@/lib/types";
import { formatDurationMinutes } from "@/lib/formatDuration";

interface DailyAnalytics {
  schedule_date: string;
  headline: {
    unique_human_faculty_scheduled: number;
    audited_faculty_count: number;
    total_tasks: number;
    total_offline_classes: number;
    total_video_recordings: number;
    average_duty_hours: number;
    total_audited_duty_hours: number;
    low_duty_faculty_count: number;
    faculty_clash_tasks: number;
    room_clash_tasks: number;
  };
  wing_break_analysis?: WingBreakAnalysisPayload;
  task_breakdown_hours: Record<string, number>;
  campus_summary: Array<{
    campus_id: number;
    campus_code: string;
    campus_name: string;
    scheduled_tasks: number;
    offline_classes: number;
    video_recordings: number;
    credit_hours: number;
    unique_faculty_count: number;
    faculty_clash_count: number;
    room_clash_count: number;
  }>;
  low_duty_defaulters: Array<{
    faculty_id: number;
    emp_code: string | null;
    faculty_code: string;
    name: string;
    home_campus: string | null;
    scheduled_campuses: string[];
    effective_duty_minutes?: number;
    effective_duty_hours: number;
    pure_class_minutes?: number;
    gap_credit_minutes?: number;
    norm_minutes: number;
    deficit_minutes?: number;
    deficit_hours: number;
    low_duty_category: string;
  }>;
  clashes: Array<{
    task_id: number;
    faculty_code: string;
    faculty_name: string;
    emp_code: string | null;
    campus_code: string;
    building_code: string | null;
    room_no: string | null;
    task_type: string;
    time: string;
    has_fac_clash: boolean;
    has_room_clash: boolean;
  }>;
}

interface NotificationsPayload {
  publications: Array<{
    id: number;
    schedule_date: string;
    stage: string;
    slots_count: number;
    tasks_count: number;
    notified_teachers_count: number;
    published_at: string;
    campus?: { code: string } | null;
  }>;
  notification_logs: NotificationLogItem[];
}

interface ImportRunItem {
  id: number;
  source_filename: string;
  target_date: string;
  campus_code: string;
  faculty_sheets_count: number;
  tasks_imported_count: number;
  clashes_detected_count: number;
  anomalies: Array<Record<string, unknown>>;
  created_at: string;
}

export default function AnalyticsPage() {
  const router = useRouter();
  const { user, loading } = useAuthGuard({ permissions: ["audit_alerts"] });
  const [date, setDate] = useState(() => getTodayIstYmd());
  const [tab, setTab] = useState<"clashes" | "lowduty" | "alerts" | "imports">("clashes");
  const [analytics, setAnalytics] = useState<DailyAnalytics | null>(null);
  const [notifications, setNotifications] = useState<NotificationsPayload | null>(null);
  const [imports, setImports] = useState<ImportRunItem[]>([]);
  const [busy, setBusy] = useState(false);
  const [uploading, setUploading] = useState(false);
  const [testPushBusy, setTestPushBusy] = useState(false);
  const [loadErr, setLoadErr] = useState<string | null>(null);

  // Import form
  const [uploadFile, setUploadFile] = useState<File | null>(null);
  const [allowedCampuses, setAllowedCampuses] = useState<Array<{ id: number; code: string; name: string }>>([]);
  const [uploadCampus, setUploadCampus] = useState("");
  const [uploadDiv, setUploadDiv] = useState("NEET");
  const [uploadMsg, setUploadMsg] = useState<string | null>(null);

  useEffect(() => {
    if (typeof window === "undefined") return;
    const t = new URLSearchParams(window.location.search).get("tab");
    if (t === "resolutions") {
      navigateClientHref("/resolutions", router);
      return;
    }
    if (t === "notices") {
      navigateClientHref("/notices", router);
      return;
    }
    if (t === "clashes" || t === "lowduty" || t === "alerts" || t === "imports") {
      Promise.resolve().then(() => setTab(t));
    }
  }, [router]);

  const loadAll = useCallback(async () => {
    setBusy(true);
    setLoadErr(null);
    try {
      const [aRes, nRes, iRes, mRes] = await Promise.all([
        apiRequest<{ success: boolean; data: DailyAnalytics }>(
          `/analytics/daily?date=${encodeURIComponent(date)}`
        ),
        apiRequest<{ success: boolean; data: NotificationsPayload }>(
          `/notifications?date=${encodeURIComponent(date)}`
        ),
        apiRequest<{ success: boolean; data: ImportRunItem[] }>("/imports"),
        apiRequest<{
          success: boolean;
          data: { campuses: Array<{ id: number; code: string; name: string }> };
        }>("/meta/bootstrap"),
      ]);
      setAnalytics(aRes.data);
      setNotifications(nRes.data);
      setImports(iRes.data);
      const wingCampuses = mRes.data?.campuses || [];
      setAllowedCampuses(wingCampuses);
      setUploadCampus((prev) =>
        prev && wingCampuses.some((c) => c.code === prev) ? prev : wingCampuses[0]?.code || user?.campus?.code || ""
      );
    } catch (err) {
      setLoadErr(err instanceof Error ? err.message : "Failed to load analytics.");
    } finally {
      setBusy(false);
    }
  }, [date, user?.campus?.code]);

  useEffect(() => {
    if (!user) return;
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) void loadAll();
    });
    return () => {
      cancelled = true;
    };
  }, [user, loadAll]);

  async function handleUpload(e: React.FormEvent) {
    e.preventDefault();
    if (!uploadFile || uploading || !uploadCampus) return;
    setUploading(true);
    setUploadMsg("Importing workbook...");
    const formData = new FormData();
    formData.append("file", uploadFile);
    formData.append("home_campus", uploadCampus);
    formData.append("division", uploadDiv);
    formData.append("schedule_date", date);

    try {
      const res = await apiRequest<{
        success: boolean;
        data: { sheets_processed: number; dpr_tasks_created: number; anomalies_count: number };
      }>("/imports/legacy-excel", {
        method: "POST",
        body: formData,
        isFormData: true,
      });
      setUploadMsg(
        `Imported ${res.data.sheets_processed} sheets (${res.data.dpr_tasks_created} tasks, ${res.data.anomalies_count} audited anomalies).`
      );
      setUploadFile(null);
      await loadAll();
    } catch (err) {
      setUploadMsg(err instanceof Error ? err.message : "Upload failed.");
    } finally {
      setUploading(false);
    }
  }

  if (loading || !user) {
    return <LoadingState label="Loading analytics..." />;
  }

  const h = analytics?.headline;
  const maxCampusHours = Math.max(
    1,
    ...(analytics?.campus_summary.map((c) => c.credit_hours) || [1])
  );

  return (
    <AppShell
      user={user}
      title={
        user.wing_restricted_campus_id && user.campus
          ? `${user.campus.code} Wing Audit & Imports`
          : "Executive Daily Audit & Imports"
      }
      subtitle={
        user.wing_restricted_campus_id && user.campus
          ? `Wing-scoped duty audit, clashes & alerts strictly for ${user.campus.code} (${user.campus.name})`
          : "Human-deduplicated duty audit, clash detection, push alerts & workbook import logs"
      }
      headerActions={
        <div className="flex items-center gap-1.5 w-full xl:w-auto">
          <input
            type="date"
            value={date}
            onChange={(e) => setDate(e.target.value)}
            className="flex-1 xl:flex-none px-2.5 py-1.5 text-xs font-medium border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white text-[#010440] tabular-nums"
          />
          <button
            type="button"
            onClick={() => void downloadExcelExport(date)}
            className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] border-0 bg-[#99A637] hover:bg-[#88942e] text-[#010440] text-xs font-bold whitespace-nowrap btn-tactile"
          >
            <Download className="w-3.5 h-3.5" />
            Export .xlsx
          </button>
        </div>
      }
    >
      {loadErr && (
        <div className="mb-4 p-3 rounded-[4px] bg-rose-50 border border-rose-200 text-rose-800 text-xs font-medium">
          {loadErr}
        </div>
      )}
      {h && (
        <div className="grid grid-cols-2 sm:grid-cols-3 xl:grid-cols-6 gap-3 mb-5">
          <KpiCard
            label="Unique Humans"
            value={String(h.unique_human_faculty_scheduled)}
            sub={`${h.audited_faculty_count} norm-audited`}
          />
          <KpiCard
            label="Total Tasks"
            value={String(h.total_tasks)}
            sub={`${h.total_offline_classes} classes · ${h.total_video_recordings} rec`}
          />
          <KpiCard
            label="Avg Duty Hours"
            value={`${h.average_duty_hours} h`}
            sub={`${h.total_audited_duty_hours} audited hrs`}
            tone="cobalt"
          />
          <KpiCard
            label="Low Duty (< Norm)"
            value={String(h.low_duty_faculty_count)}
            sub="Excl. HOD & Board"
            tone="olive"
          />
          <KpiCard
            label="Faculty Clashes"
            value={String(h.faculty_clash_tasks)}
            sub="EMP double-bookings"
            tone={h.faculty_clash_tasks > 0 ? "danger" : "neutral"}
          />
          <KpiCard
            label="Room Clashes"
            value={String(h.room_clash_tasks)}
            sub={`${h.total_video_recordings} video rec`}
            tone={h.room_clash_tasks > 0 ? "danger" : "neutral"}
          />
        </div>
      )}

      <div className="mb-4 flex flex-wrap items-center justify-between gap-2 card-clean rounded-md px-4 py-2.5 bg-[#F6F8FA]">
        <div className="text-xs font-semibold text-[#010440]">
          Teacher correction approvals and formal email/PDF notices have dedicated workspaces:
        </div>
        <div className="flex flex-wrap items-center gap-2 w-full sm:w-auto">
          <Link
            href="/resolutions"
            prefetch={!IS_STATIC_EXPORT}
            onClick={(e) => navigateClientHref("/resolutions", router, e)}
            className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] border border-[#3B4FBF] bg-white hover:bg-[#3B4FBF] hover:text-white text-xs font-bold text-[#3B4FBF] whitespace-nowrap shrink-0 btn-tactile"
          >
            <Flag className="w-3.5 h-3.5" />
            Resolution Queue
          </Link>
          <Link
            href="/notices"
            prefetch={!IS_STATIC_EXPORT}
            onClick={(e) => navigateClientHref("/notices", router, e)}
            className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-xs font-bold text-[#010440] whitespace-nowrap shrink-0 btn-tactile"
          >
            <FileText className="w-3.5 h-3.5 text-[#3B4FBF]" />
            Notices &amp; PDF Dispatch
          </Link>
          <Link
            href="/reports"
            prefetch={!IS_STATIC_EXPORT}
            onClick={(e) => navigateClientHref("/reports", router, e)}
            className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-xs font-bold text-[#010440] whitespace-nowrap shrink-0 btn-tactile"
          >
            <FileSpreadsheet className="w-3.5 h-3.5 text-[#495113]" />
            Wing &amp; Break Report
          </Link>
        </div>
      </div>

      {analytics?.wing_break_analysis?.summary && (
        <div className="mb-4 card-clean rounded-lg p-3.5 bg-white grid grid-cols-2 sm:grid-cols-4 gap-2.5 text-xs tabular-nums">
          <div className="p-2.5 rounded-md bg-[#F6F8FA] border border-slate-200">
            <div className="text-xs font-medium text-slate-600 flex items-center gap-1.5">
              <span className="w-1.5 h-1.5 rounded-full bg-[#4B71BF]" /> Live Class Time
            </div>
            <div className="text-base font-semibold text-[#010440] mt-0.5">
              {formatDurationMinutes(analytics.wing_break_analysis.summary.total_class_minutes)}
            </div>
            <div className="text-[11px] text-slate-500">Shown on Teacher Portal</div>
          </div>
          <div className="p-2.5 rounded-md bg-[#F6F8FA] border border-slate-200">
            <div className="text-xs font-medium text-slate-600 flex items-center gap-1.5">
              <span className="w-1.5 h-1.5 rounded-full bg-[#99A637]" /> Mid-Break Working (≤{analytics.wing_break_analysis.policy?.mid_break_max_minutes ?? 40}m)
            </div>
            <div className="text-base font-semibold text-[#010440] mt-0.5">
              +{formatDurationMinutes(analytics.wing_break_analysis.summary.total_mid_break_working_minutes)}
            </div>
            <div className="text-[11px] text-slate-500">Admin between-lecture credit</div>
          </div>
          <div className="p-2.5 rounded-md bg-[#F6F8FA] border border-slate-200">
            <div className="text-xs font-medium text-slate-600 flex items-center gap-1.5">
              <span className="w-1.5 h-1.5 rounded-full bg-amber-500" /> Pre-Lunch Free (0m)
            </div>
            <div className="text-base font-semibold text-[#010440] mt-0.5">
              {formatDurationMinutes(analytics.wing_break_analysis.summary.total_pre_lunch_excluded_minutes)}
            </div>
            <div className="text-[11px] text-slate-500">Excluded before lunch</div>
          </div>
          <div className="p-2.5 rounded-md bg-[#F6F8FA] border border-slate-200">
            <div className="text-xs font-medium text-slate-600 flex items-center gap-1.5">
              <span className="w-1.5 h-1.5 rounded-full bg-[#3B4FBF]" /> Admin Working Total
            </div>
            <div className="text-base font-semibold text-[#3B4FBF] mt-0.5">
              {formatDurationMinutes(analytics.wing_break_analysis.summary.total_admin_working_minutes)}
            </div>
            <div className="text-[11px] text-slate-500">
              {analytics.wing_break_analysis.summary.multi_wing_faculty_count} multi-wing staff
            </div>
          </div>
        </div>
      )}

      {analytics && (
        <div className="card-clean rounded-lg p-4 mb-5">
          <div className="flex items-center justify-between mb-3">
            <h2 className="text-sm font-semibold text-[#010440]">
              Campus Execution Attribution Breakdown ({date})
            </h2>
            <span className="text-[11px] text-slate-500">
              Cross-campus recordings attributed to execution campus
            </span>
          </div>
          <div className="overflow-x-auto ocs-scroll">
            <table className="w-full min-w-[600px] lg:min-w-0 text-xs text-left tabular-nums">
              <thead className="bg-[#F6F8FA] text-slate-600 font-medium text-[11px]">
                <tr>
                  <th className="px-3 py-2 whitespace-nowrap">Campus</th>
                  <th className="px-3 py-2 whitespace-nowrap">Faculty</th>
                  <th className="px-3 py-2 whitespace-nowrap">Tasks</th>
                  <th className="px-3 py-2 whitespace-nowrap">Offline</th>
                  <th className="px-3 py-2 whitespace-nowrap">Video Rec</th>
                  <th className="px-3 py-2 w-48 whitespace-nowrap">Credit Hours</th>
                  <th className="px-3 py-2 whitespace-nowrap">Clashes</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-[#CCD3D9]/50">
                {analytics.campus_summary.map((c) => {
                  const pct = Math.round((c.credit_hours / maxCampusHours) * 100);
                  return (
                    <tr key={c.campus_id} className="hover:bg-[#F6F8FA]">
                      <td className="px-3 py-2.5 font-bold text-[#010440]">
                        <div className="cell-2line max-w-[220px]">
                          {c.campus_code} — {c.campus_name}
                        </div>
                      </td>
                      <td className="px-3 py-2.5 whitespace-nowrap">{c.unique_faculty_count}</td>
                      <td className="px-3 py-2.5 whitespace-nowrap">{c.scheduled_tasks}</td>
                      <td className="px-3 py-2.5 whitespace-nowrap">{c.offline_classes}</td>
                      <td className="px-3 py-2.5 font-semibold text-[#495113] whitespace-nowrap">
                        {c.video_recordings}
                      </td>
                      <td className="px-3 py-2.5">
                        <div className="flex items-center gap-2">
                          <div className="flex-1 h-2 bg-[#F6F8FA] border border-slate-200 rounded-full overflow-hidden">
                            <div
                              className="h-full bg-[#3B4FBF] rounded-full"
                              style={{ width: `${pct}%` }}
                            />
                          </div>
                          <span className="font-mono font-bold text-[#3B4FBF] w-16 text-right whitespace-nowrap">
                            {formatDurationMinutes(Math.round(c.credit_hours * 60))}
                          </span>
                        </div>
                      </td>
                      <td className="px-3 py-2.5 whitespace-nowrap">
                        {c.faculty_clash_count + c.room_clash_count > 0 ? (
                          <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-rose-100 text-rose-800 font-bold whitespace-nowrap">
                            <AlertTriangle className="w-3 h-3" />
                            {c.faculty_clash_count}F / {c.room_clash_count}R
                          </span>
                        ) : (
                          <span className="text-[#495113] font-semibold whitespace-nowrap">Clean</span>
                        )}
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        </div>
      )}

      <div className="card-clean rounded-lg overflow-hidden">
        <ResponsiveTabs
          variant="underline"
          activeId={tab}
          onChange={setTab}
          items={[
            { id: "clashes", label: `Clashes (${analytics?.clashes.length || 0})` },
            {
              id: "lowduty",
              label: `Low Duty (${analytics?.low_duty_defaulters.length || 0})`,
            },
            {
              id: "alerts",
              label: `Alerts (${notifications?.notification_logs.length || 0})`,
            },
            { id: "imports", label: `Excel Imports (${imports.length})` },
          ]}
        />

        <div className="p-4">
          {busy && !analytics && <LoadingState label="Loading analytics data" compact />}

          {tab === "clashes" && analytics && (
            <div className="overflow-x-auto ocs-scroll">
              <table className="w-full min-w-[600px] lg:min-w-0 text-xs text-left tabular-nums">
                <thead className="bg-[#F6F8FA] text-slate-600 text-[11px] font-medium">
                  <tr>
                    <th className="px-3 py-2 whitespace-nowrap">Faculty</th>
                    <th className="px-3 py-2 whitespace-nowrap">EMP</th>
                    <th className="px-3 py-2 whitespace-nowrap">Location</th>
                    <th className="px-3 py-2 whitespace-nowrap">Task Type</th>
                    <th className="px-3 py-2 whitespace-nowrap">Time</th>
                    <th className="px-3 py-2 whitespace-nowrap">Clash</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[#CCD3D9]/45">
                  {analytics.clashes.map((c) => (
                    <tr
                      key={c.task_id}
                      onClick={() => {
                        const target = `/faculty?code=${encodeURIComponent(c.faculty_code)}`;
                        if (IS_STATIC_EXPORT) navigateClientHref(target, router);
                        else router.push(target);
                      }}
                      className="bg-rose-50/35 hover:bg-rose-50 cursor-pointer"
                    >
                      <td className="px-3 py-2.5 font-mono font-bold text-[#3B4FBF]">
                        <div className="cell-2line max-w-[230px]">
                          <span className="inline-flex items-center gap-1">
                            {c.faculty_code} <ExternalLink className="w-3 h-3" />
                          </span>{" "}
                          <span className="font-sans font-semibold text-[#010440]">
                            {c.faculty_name}
                          </span>
                        </div>
                      </td>
                      <td className="px-3 py-2.5 font-mono whitespace-nowrap">{c.emp_code || "—"}</td>
                      <td className="px-3 py-2.5">
                        <div className="cell-2line max-w-[220px]">
                          {[c.campus_code, c.building_code, c.room_no].filter(Boolean).join(" ")}
                        </div>
                      </td>
                      <td className="px-3 py-2.5 whitespace-nowrap">{c.task_type}</td>
                      <td className="px-3 py-2.5 font-mono font-semibold whitespace-nowrap">{c.time}</td>
                      <td className="px-3 py-2.5 whitespace-nowrap">
                        <span className="px-2 py-0.5 rounded bg-rose-100 text-rose-800 font-bold text-[11px] whitespace-nowrap">
                          {c.has_fac_clash && c.has_room_clash
                            ? "FAC + ROOM"
                            : c.has_fac_clash
                            ? "FAC CLASH"
                            : c.has_room_clash
                            ? "ROOM CLASH"
                            : "BATCH CLASH"}
                        </span>
                      </td>
                    </tr>
                  ))}
                  {analytics.clashes.length === 0 && (
                    <tr>
                      <td colSpan={6} className="py-8 text-center text-slate-500">
                        Zero clashes detected on {date}.
                      </td>
                    </tr>
                  )}
                </tbody>
              </table>
            </div>
          )}

          {tab === "lowduty" && analytics && (
            <div className="overflow-x-auto ocs-scroll">
              <table className="w-full min-w-[600px] lg:min-w-0 text-xs text-left tabular-nums">
                <thead className="bg-[#F6F8FA] text-slate-600 text-[11px] font-medium">
                  <tr>
                    <th className="px-3 py-2 whitespace-nowrap">Category</th>
                    <th className="px-3 py-2 whitespace-nowrap">Code / EMP</th>
                    <th className="px-3 py-2 whitespace-nowrap">Faculty Name</th>
                    <th className="px-3 py-2 whitespace-nowrap">Campuses</th>
                    <th className="px-3 py-2 whitespace-nowrap">Effective Hrs</th>
                    <th className="px-3 py-2 whitespace-nowrap">Norm</th>
                    <th className="px-3 py-2 whitespace-nowrap">Deficit</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[#CCD3D9]/45">
                  {analytics.low_duty_defaulters.map((d) => (
                    <tr
                      key={d.faculty_id}
                      onClick={() => {
                        const target = `/faculty?code=${encodeURIComponent(d.faculty_code)}`;
                        if (IS_STATIC_EXPORT) navigateClientHref(target, router);
                        else router.push(target);
                      }}
                      className="hover:bg-[#F6F8FA] cursor-pointer"
                    >
                      <td className="px-3 py-2.5 whitespace-nowrap">
                        <span
                          className={`px-2 py-0.5 rounded font-bold whitespace-nowrap ${
                            d.low_duty_category === "A"
                              ? "bg-rose-100 text-rose-800"
                              : d.low_duty_category === "B"
                              ? "bg-[#99A637]/25 text-[#495113]"
                              : "bg-[#CCD3D9]/40 text-[#010440]"
                          }`}
                        >
                          Cat {d.low_duty_category}
                        </span>
                      </td>
                      <td className="px-3 py-2.5 font-mono text-[#3B4FBF] font-semibold whitespace-nowrap">
                        {d.faculty_code} {d.emp_code ? `(${d.emp_code})` : ""}
                      </td>
                      <td className="px-3 py-2.5 font-medium">
                        <div className="cell-2line max-w-[200px]">{d.name}</div>
                      </td>
                      <td className="px-3 py-2.5">
                        <div className="cell-2line max-w-[180px]">{d.scheduled_campuses.join(", ")}</div>
                      </td>
                      <td className="px-3 py-2.5 font-semibold whitespace-nowrap">
                        {formatDurationMinutes(
                          d.pure_class_minutes ?? d.effective_duty_minutes ?? Math.round(d.effective_duty_hours * 60)
                        )}
                        {(d.gap_credit_minutes || 0) > 0 && (
                          <span className="ml-1 text-[10px] font-medium text-[#495113]">
                            (+{formatDurationMinutes(d.gap_credit_minutes)})
                          </span>
                        )}
                      </td>
                      <td className="px-3 py-2.5 whitespace-nowrap">{formatDurationMinutes(d.norm_minutes)}</td>
                      <td className="px-3 py-2.5 font-bold text-rose-700 whitespace-nowrap">
                        -{formatDurationMinutes(d.deficit_minutes ?? Math.round(d.deficit_hours * 60))}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}

          {tab === "alerts" && notifications && (
            <div className="space-y-4">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <div className="text-xs font-semibold text-[#010440] flex items-center gap-1.5">
                  <Bell className="w-4 h-4 text-[#3B4FBF]" />
                  Publication History ({notifications.publications.length}) & Change-Audit Push Logs (
                  {notifications.notification_logs.length})
                </div>
                <button
                  type="button"
                  disabled={testPushBusy}
                  onClick={async () => {
                    if (testPushBusy) return;
                    setTestPushBusy(true);
                    setLoadErr(null);
                    try {
                      await apiRequest("/push-subscriptions/test", { method: "POST" });
                      await loadAll();
                    } catch (err) {
                      setLoadErr(err instanceof Error ? err.message : "Test push failed.");
                    } finally {
                      setTestPushBusy(false);
                    }
                  }}
                  className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-[#3B4FBF] hover:bg-[#2e40a6] text-white text-xs font-semibold btn-tactile disabled:opacity-50"
                >
                  <Send className="w-3.5 h-3.5" />
                  {testPushBusy ? "Sending..." : "Send Test Push Alert"}
                </button>
              </div>
              <NotificationFeedList
                items={notifications.notification_logs}
                emptyText={`No push/WhatsApp alerts dispatched yet for ${date}.`}
              />
            </div>
          )}

          {tab === "imports" && (
            <div className="space-y-5">
              <form
                onSubmit={handleUpload}
                className="p-4 rounded-xl bg-[#F6F8FA] border border-slate-200 flex flex-wrap items-end gap-3"
              >
                <div className="min-w-0 max-w-full">
                  <label className="block text-[11px] font-semibold text-[#010440] mb-1">
                    Upload Legacy DPR Workbook (.xlsx / .xlsm)
                  </label>
                  <input
                    type="file"
                    accept=".xlsx,.xlsm"
                    onChange={(e) => setUploadFile(e.target.files?.[0] || null)}
                    className="w-full max-w-full text-xs"
                  />
                </div>
                <div>
                  <label className="block text-[11px] font-semibold text-[#010440] mb-1">
                    Campus
                  </label>
                  <select
                    value={uploadCampus}
                    onChange={(e) => setUploadCampus(e.target.value)}
                    disabled={Boolean(user.wing_restricted_campus_id) && allowedCampuses.length <= 1}
                    className="px-2.5 py-1.5 text-xs border border-slate-200 rounded-lg bg-white disabled:bg-slate-50"
                  >
                    {allowedCampuses.length > 0 ? (
                      allowedCampuses.map((c) => (
                        <option key={c.code} value={c.code}>
                          {c.name ? `${c.code} — ${c.name}` : c.code}
                        </option>
                      ))
                    ) : user.campus?.code ? (
                      <option value={user.campus.code}>{user.campus.code}</option>
                    ) : null}
                  </select>
                </div>
                <div>
                  <label className="block text-[11px] font-semibold text-[#010440] mb-1">
                    Division
                  </label>
                  <select
                    value={uploadDiv}
                    onChange={(e) => setUploadDiv(e.target.value)}
                    className="px-2.5 py-1.5 text-xs border border-slate-200 rounded-lg bg-white"
                  >
                    <option value="NEET">NEET</option>
                    <option value="JEE">JEE</option>
                    <option value="MIXED">MIXED</option>
                  </select>
                </div>
                <button
                  type="submit"
                  disabled={!uploadFile || uploading}
                  className="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-lg bg-[#3B4FBF] text-white text-xs font-semibold btn-tactile disabled:opacity-50"
                >
                  <Upload className="w-3.5 h-3.5" />
                  {uploading ? "Importing..." : "Import Sheet Set"}
                </button>
                {uploadMsg && <span className="text-xs font-medium text-[#3B4FBF]">{uploadMsg}</span>}
              </form>

              {imports.map((run) => (
                <div key={run.id} className="border border-slate-200 rounded-xl p-3.5 space-y-2">
                  <div className="flex flex-wrap items-center justify-between gap-2 text-xs">
                    <span className="font-bold text-[#010440] flex items-center gap-1.5">
                      <FileSpreadsheet className="w-4 h-4 text-[#3B4FBF]" />
                      {run.source_filename} ({run.target_date})
                    </span>
                    <span className="font-mono text-slate-600 tabular-nums">
                      {run.faculty_sheets_count} sheets · {run.tasks_imported_count} tasks ·{" "}
                      {(run.anomalies || []).length} anomalies
                    </span>
                  </div>
                  <div className="max-h-56 overflow-y-auto ocs-scroll bg-[#F6F8FA] rounded-lg p-2.5 text-[11px] font-mono space-y-1">
                    {(run.anomalies || []).map((a, idx) => (
                      <div key={idx} className="text-slate-700">
                        [{String(a.type)}] {String(a.workbook || "")}{" "}
                        {String(a.sheet || a.name || a.faculty_code || "")}:{" "}
                        {String(a.detail || a.raw_time || "")}
                      </div>
                    ))}
                  </div>
                </div>
              ))}
            </div>
          )}
        </div>
      </div>

    </AppShell>
  );
}

function KpiCard({
  label,
  value,
  sub,
  tone = "neutral",
}: {
  label: string;
  value: string;
  sub: string;
  tone?: "neutral" | "cobalt" | "olive" | "danger";
}) {
  const borderClass =
    tone === "danger"
      ? "border-rose-300 bg-rose-50/40"
      : tone === "cobalt"
      ? "border-[#4B71BF]/40"
      : tone === "olive"
      ? "border-[#99A637]/60"
      : "";
  const valClass = tone === "danger" ? "text-rose-700" : "text-[#010440]";

  return (
    <div className={`card-clean rounded-xl p-3.5 ${borderClass}`}>
      <div className="text-[11px] font-medium text-slate-500">{label}</div>
      <div className={`text-xl font-bold mt-1 tabular-nums ${valClass}`}>{value}</div>
      <div className="text-[11px] text-slate-400 mt-0.5 truncate">{sub}</div>
    </div>
  );
}
