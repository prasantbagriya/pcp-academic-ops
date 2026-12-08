"use client";

import { useCallback, useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import {
  AlertTriangle,
  Bell,
  Download,
  ExternalLink,
  FileSpreadsheet,
  Flag,
  Send,
  Upload,
  X,
} from "lucide-react";
import { AppShell } from "@/components/AppShell";
import { NotificationFeedList } from "@/components/NotificationFeedList";
import {
  apiRequest,
  downloadExcelExport,
  downloadTeacherReportPdf,
  IS_STATIC_EXPORT,
  navigateClientHref,
} from "@/lib/api";
import { useAuthGuard } from "@/lib/useAuthGuard";
import type {
  BootstrapData,
  NotificationLogItem,
  TeacherNoticeItem,
  TeacherResolutionItem,
} from "@/lib/types";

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
    effective_duty_hours: number;
    norm_minutes: number;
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
  const { user, loading } = useAuthGuard(["ADMIN_HEAD"]);
  const [date, setDate] = useState("2026-12-08");
  const [tab, setTab] = useState<
    "clashes" | "lowduty" | "resolutions" | "alerts" | "imports"
  >("clashes");
  const [meta, setMeta] = useState<BootstrapData | null>(null);
  const [analytics, setAnalytics] = useState<DailyAnalytics | null>(null);
  const [notifications, setNotifications] = useState<NotificationsPayload | null>(null);
  const [imports, setImports] = useState<ImportRunItem[]>([]);
  const [resolutions, setResolutions] = useState<TeacherResolutionItem[]>([]);
  const [notices, setNotices] = useState<TeacherNoticeItem[]>([]);
  const [busy, setBusy] = useState(false);

  // Admin Resolve Modal state
  const [reviewObj, setReviewObj] = useState<TeacherResolutionItem | null>(null);
  const [decision, setDecision] = useState<"APPROVE" | "REJECT">("APPROVE");
  const [adjStatus, setAdjStatus] = useState("HELD");
  const [adjIn, setAdjIn] = useState("");
  const [adjOut, setAdjOut] = useState("");
  const [adjNote, setAdjNote] = useState("");
  const [resolveMsg, setResolveMsg] = useState<string | null>(null);

  // Admin Issue Notice Form state
  const [noticeFacultyId, setNoticeFacultyId] = useState<string>("");
  const [noticeCategory, setNoticeCategory] = useState<"NOTICE" | "COMPLAINT" | "COMPLIANCE_WARNING">("NOTICE");
  const [noticeSeverity, setNoticeSeverity] = useState<"INFO" | "WARNING" | "URGENT">("WARNING");
  const [noticeTitle, setNoticeTitle] = useState("");
  const [noticeBody, setNoticeBody] = useState("");
  const [noticeStatusMsg, setNoticeStatusMsg] = useState<string | null>(null);

  // Import form
  const [uploadFile, setUploadFile] = useState<File | null>(null);
  const [uploadCampus, setUploadCampus] = useState("PARC");
  const [uploadDiv, setUploadDiv] = useState("NEET");
  const [uploadMsg, setUploadMsg] = useState<string | null>(null);

  useEffect(() => {
    if (typeof window === "undefined") return;
    const t = new URLSearchParams(window.location.search).get("tab");
    if (
      t === "clashes" ||
      t === "lowduty" ||
      t === "resolutions" ||
      t === "alerts" ||
      t === "imports"
    ) {
      Promise.resolve().then(() => setTab(t));
    }
  }, []);

  const loadAll = useCallback(async () => {
    setBusy(true);
    try {
      const [aRes, nRes, iRes, rRes, tnRes, mRes] = await Promise.all([
        apiRequest<{ success: boolean; data: DailyAnalytics }>(
          `/analytics/daily?date=${encodeURIComponent(date)}`
        ),
        apiRequest<{ success: boolean; data: NotificationsPayload }>(
          `/notifications?date=${encodeURIComponent(date)}`
        ),
        apiRequest<{ success: boolean; data: ImportRunItem[] }>("/imports"),
        apiRequest<{ success: boolean; data: TeacherResolutionItem[] }>("/admin/resolutions"),
        apiRequest<{ success: boolean; data: TeacherNoticeItem[] }>("/admin/notices"),
        apiRequest<{ success: boolean; data: BootstrapData }>("/meta/bootstrap"),
      ]);
      setAnalytics(aRes.data);
      setNotifications(nRes.data);
      setImports(iRes.data);
      setResolutions(rRes.data || []);
      setNotices(tnRes.data || []);
      setMeta(mRes.data);
      if (mRes.data.faculty[0]) {
        setNoticeFacultyId((prev) => prev || String(mRes.data.faculty[0].id));
      }
    } finally {
      setBusy(false);
    }
  }, [date]);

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

  function openReviewModal(o: TeacherResolutionItem) {
    setReviewObj(o);
    setDecision("APPROVE");
    setAdjStatus(o.requested_status || o.current_log?.status || "HELD");
    setAdjIn(o.requested_in_time || o.current_log?.actual_in_time || "");
    setAdjOut(o.requested_out_time || o.current_log?.actual_out_time || "");
    setAdjNote("");
    setResolveMsg(null);
  }

  async function submitResolutionDecision(e: React.FormEvent) {
    e.preventDefault();
    if (!reviewObj) return;
    setResolveMsg(null);
    try {
      const res = await apiRequest<{ success: boolean; message: string }>(
        `/admin/resolutions/${reviewObj.id}/resolve`,
        {
          method: "POST",
          body: JSON.stringify({
            decision,
            adjusted_status: adjStatus || null,
            adjusted_in_time: adjIn || null,
            adjusted_out_time: adjOut || null,
            ah_resolution_note: adjNote,
          }),
        }
      );
      setReviewObj(null);
      setNoticeStatusMsg(res.message);
      await loadAll();
    } catch (err) {
      setResolveMsg(err instanceof Error ? err.message : "Resolution save failed.");
    }
  }

  async function submitNotice(e: React.FormEvent) {
    e.preventDefault();
    if (!noticeFacultyId) return;
    setNoticeStatusMsg("Issuing notice, generating PDF report & sending email...");
    try {
      const res = await apiRequest<{ success: boolean; message: string }>("/admin/notices", {
        method: "POST",
        body: JSON.stringify({
          faculty_id: Number(noticeFacultyId),
          notice_date: date,
          category: noticeCategory,
          severity: noticeSeverity,
          title: noticeTitle,
          message: noticeBody,
        }),
      });
      setNoticeTitle("");
      setNoticeBody("");
      setNoticeStatusMsg(res.message);
      await loadAll();
    } catch (err) {
      setNoticeStatusMsg(err instanceof Error ? err.message : "Failed to issue notice.");
    }
  }

  async function handleUpload(e: React.FormEvent) {
    e.preventDefault();
    if (!uploadFile) return;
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
    }
  }

  if (loading || !user) {
    return <div className="p-8 text-sm text-slate-500">Loading analytics...</div>;
  }

  const h = analytics?.headline;
  const maxCampusHours = Math.max(
    1,
    ...(analytics?.campus_summary.map((c) => c.credit_hours) || [1])
  );
  const pendingResCount = resolutions.filter((r) => r.status === "PENDING_AH").length;

  return (
    <AppShell
      user={user}
      title="Executive Daily Audit, Resolutions & Notices"
      subtitle="Human-deduplicated duty audit, Teacher resolution approvals, formal PDF notices & change logs"
      headerActions={
        <div className="flex items-center gap-2">
          <input
            type="date"
            value={date}
            onChange={(e) => setDate(e.target.value)}
            className="px-2.5 py-1.5 text-xs font-medium border border-[#CCD3D9] rounded-lg bg-white text-[#010440] tabular-nums"
          />
          <button
            type="button"
            onClick={() => void downloadExcelExport(date)}
            className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-[#99A637] hover:bg-[#88942e] text-[#010440] text-xs font-bold btn-tactile"
          >
            <Download className="w-3.5 h-3.5" />
            Export .xlsx
          </button>
        </div>
      }
    >
      {h && (
        <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3 mb-5">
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
            label="Pending Resolutions"
            value={String(pendingResCount)}
            sub={`${notices.length} notices issued`}
            tone={pendingResCount > 0 ? "danger" : "neutral"}
          />
        </div>
      )}

      {analytics && (
        <div className="card-clean rounded-xl p-4 mb-5">
          <div className="flex items-center justify-between mb-3">
            <h2 className="text-sm font-bold text-[#010440]">
              Campus Execution Attribution Breakdown ({date})
            </h2>
            <span className="text-[11px] text-slate-500">
              Cross-campus recordings attributed to execution campus
            </span>
          </div>
          <div className="overflow-x-auto">
            <table className="w-full text-xs text-left tabular-nums">
              <thead className="bg-[#F6F8FA] text-slate-500 uppercase tracking-wider text-[10px]">
                <tr>
                  <th className="px-3 py-2">Campus</th>
                  <th className="px-3 py-2">Faculty</th>
                  <th className="px-3 py-2">Tasks</th>
                  <th className="px-3 py-2">Offline</th>
                  <th className="px-3 py-2">Video Rec</th>
                  <th className="px-3 py-2 w-48">Credit Hours</th>
                  <th className="px-3 py-2">Clashes</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-[#CCD3D9]/50">
                {analytics.campus_summary.map((c) => {
                  const pct = Math.round((c.credit_hours / maxCampusHours) * 100);
                  return (
                    <tr key={c.campus_id} className="hover:bg-[#F6F8FA]">
                      <td className="px-3 py-2.5 font-bold text-[#010440]">
                        {c.campus_code} — {c.campus_name}
                      </td>
                      <td className="px-3 py-2.5">{c.unique_faculty_count}</td>
                      <td className="px-3 py-2.5">{c.scheduled_tasks}</td>
                      <td className="px-3 py-2.5">{c.offline_classes}</td>
                      <td className="px-3 py-2.5 font-semibold text-[#495113]">
                        {c.video_recordings}
                      </td>
                      <td className="px-3 py-2.5">
                        <div className="flex items-center gap-2">
                          <div className="flex-1 h-2 bg-[#F6F8FA] border border-[#CCD3D9] rounded-full overflow-hidden">
                            <div
                              className="h-full bg-[#3B4FBF] rounded-full"
                              style={{ width: `${pct}%` }}
                            />
                          </div>
                          <span className="font-mono font-bold text-[#3B4FBF] w-14 text-right">
                            {c.credit_hours} h
                          </span>
                        </div>
                      </td>
                      <td className="px-3 py-2.5">
                        {c.faculty_clash_count + c.room_clash_count > 0 ? (
                          <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-rose-100 text-rose-800 font-bold">
                            <AlertTriangle className="w-3 h-3" />
                            {c.faculty_clash_count}F / {c.room_clash_count}R
                          </span>
                        ) : (
                          <span className="text-[#495113] font-semibold">Clean</span>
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

      <div className="card-clean rounded-xl overflow-hidden">
        <div className="flex flex-wrap border-b border-[#CCD3D9]/60 bg-[#F6F8FA] px-3 pt-2 gap-1">
          {[
            { id: "clashes", label: `Clashes (${analytics?.clashes.length || 0})` },
            {
              id: "lowduty",
              label: `Low Duty Defaulters (${analytics?.low_duty_defaulters.length || 0})`,
            },
            {
              id: "resolutions",
              label: `Resolutions (${pendingResCount} pending) & Notices`,
            },
            {
              id: "alerts",
              label: `Push & WhatsApp Alerts (${notifications?.notification_logs.length || 0})`,
            },
            { id: "imports", label: `Excel Imports (${imports.length})` },
          ].map((t) => (
            <button
              key={t.id}
              type="button"
              onClick={() => setTab(t.id as typeof tab)}
              className={`px-3.5 py-2 text-xs font-semibold rounded-t-lg border-b-2 btn-tactile ${
                tab === t.id
                  ? "bg-white text-[#3B4FBF] border-[#3B4FBF]"
                  : "text-slate-600 border-transparent hover:text-[#010440]"
              }`}
            >
              {t.label}
            </button>
          ))}
        </div>

        <div className="p-4">
          {busy && !analytics && <div className="text-sm text-slate-500">Loading data...</div>}

          {tab === "clashes" && analytics && (
            <div className="overflow-x-auto">
              <table className="w-full text-xs text-left tabular-nums">
                <thead className="bg-[#F6F8FA] text-slate-500 text-[10px] uppercase tracking-wider">
                  <tr>
                    <th className="px-3 py-2">Faculty</th>
                    <th className="px-3 py-2">EMP</th>
                    <th className="px-3 py-2">Location</th>
                    <th className="px-3 py-2">Task Type</th>
                    <th className="px-3 py-2">Time</th>
                    <th className="px-3 py-2">Clash</th>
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
                        <span className="inline-flex items-center gap-1">
                          {c.faculty_code} <ExternalLink className="w-3 h-3" />
                        </span>{" "}
                        <span className="font-sans font-semibold text-[#010440]">
                          {c.faculty_name}
                        </span>
                      </td>
                      <td className="px-3 py-2.5 font-mono">{c.emp_code || "—"}</td>
                      <td className="px-3 py-2.5">
                        {c.campus_code} {c.building_code || ""} {c.room_no || ""}
                      </td>
                      <td className="px-3 py-2.5">{c.task_type}</td>
                      <td className="px-3 py-2.5 font-mono font-semibold">{c.time}</td>
                      <td className="px-3 py-2.5">
                        <span className="px-2 py-0.5 rounded bg-rose-100 text-rose-800 font-bold text-[11px]">
                          {c.has_fac_clash && c.has_room_clash
                            ? "FAC + ROOM"
                            : c.has_fac_clash
                            ? "FAC CLASH"
                            : "ROOM CLASH"}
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
            <div className="overflow-x-auto">
              <table className="w-full text-xs text-left tabular-nums">
                <thead className="bg-[#F6F8FA] text-slate-500 text-[10px] uppercase tracking-wider">
                  <tr>
                    <th className="px-3 py-2">Category</th>
                    <th className="px-3 py-2">Code / EMP</th>
                    <th className="px-3 py-2">Faculty Name</th>
                    <th className="px-3 py-2">Campuses</th>
                    <th className="px-3 py-2">Effective Hrs</th>
                    <th className="px-3 py-2">Norm</th>
                    <th className="px-3 py-2">Deficit</th>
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
                      <td className="px-3 py-2.5">
                        <span
                          className={`px-2 py-0.5 rounded font-bold ${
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
                      <td className="px-3 py-2.5 font-mono text-[#3B4FBF] font-semibold">
                        {d.faculty_code} {d.emp_code ? `(${d.emp_code})` : ""}
                      </td>
                      <td className="px-3 py-2.5 font-medium">{d.name}</td>
                      <td className="px-3 py-2.5">{d.scheduled_campuses.join(", ")}</td>
                      <td className="px-3 py-2.5 font-semibold">{d.effective_duty_hours} h</td>
                      <td className="px-3 py-2.5">{(d.norm_minutes / 60).toFixed(1)} h</td>
                      <td className="px-3 py-2.5 font-bold text-rose-700">-{d.deficit_hours} h</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}

          {tab === "resolutions" && (
            <div className="space-y-6">
              {/* Teacher Resolution Queue */}
              <div className="space-y-2.5">
                <div className="text-xs font-bold text-[#010440] flex items-center gap-1.5">
                  <Flag className="w-4 h-4 text-[#3B4FBF]" />
                  Teacher Resolution Requests ({resolutions.length})
                </div>
                {resolutions.length === 0 ? (
                  <div className="p-6 rounded-xl border border-[#CCD3D9] bg-[#F6F8FA] text-center text-xs text-slate-500">
                    No teacher resolution requests submitted yet.
                  </div>
                ) : (
                  <div className="space-y-2.5">
                    {resolutions.map((o) => (
                      <div key={o.id} className="rounded-xl border border-[#CCD3D9] bg-white p-3.5 space-y-2">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                          <div className="flex flex-wrap items-center gap-2">
                            <span className="font-mono text-xs font-bold px-2 py-0.5 rounded bg-[#010440] text-white">
                              {o.faculty_code}
                            </span>
                            <span className="text-xs font-bold text-[#010440]">
                              {o.faculty_name}
                            </span>
                            <span className="font-mono text-xs text-[#3B4FBF]">{o.task_date}</span>
                            <span className="px-2 py-0.5 rounded text-[10px] font-semibold bg-[#F6F8FA] border border-[#CCD3D9]">
                              {o.resolution_type}
                            </span>
                          </div>
                          <div className="flex items-center gap-2">
                            <span
                              className={`px-2 py-0.5 rounded text-[10px] font-bold border ${
                                o.status === "PENDING_AH"
                                  ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                                  : o.status === "CCTV_VERIFIED_APPROVED"
                                  ? "bg-[#99A637]/25 text-[#010440] border-[#99A637]"
                                  : "bg-rose-50 text-rose-700 border-rose-300"
                              }`}
                            >
                              {o.status}
                            </span>
                            {o.status === "PENDING_AH" && (
                              <button
                                type="button"
                                onClick={() => openReviewModal(o)}
                                className="px-3 py-1 rounded-lg bg-[#3B4FBF] hover:bg-[#2d3fa6] text-white text-xs font-semibold btn-tactile"
                              >
                                Review &amp; Approve
                              </button>
                            )}
                          </div>
                        </div>

                        <div className="text-xs text-[#010440]">{o.reason_text}</div>
                        <div className="flex flex-wrap gap-3 text-[11px] text-slate-600 tabular-nums">
                          {o.task_summary && (
                            <span>
                              Slot: {o.task_summary.time} ({o.task_summary.campus_code}{" "}
                              {o.task_summary.room_no || ""})
                            </span>
                          )}
                          {(o.requested_status || o.requested_in_time) && (
                            <span>
                              Requested: {o.requested_status || "—"} ({o.requested_in_time || "—"}–
                              {o.requested_out_time || "—"})
                            </span>
                          )}
                        </div>
                        {o.ah_resolution_note && (
                          <div className="p-2 rounded bg-[#F6F8FA] border border-[#CCD3D9] text-xs text-[#010440]">
                            Admin Note ({o.reviewer_name || "Admin"}): {o.ah_resolution_note}
                          </div>
                        )}
                      </div>
                    ))}
                  </div>
                )}
              </div>

              {/* Issue Teacher Notice / Complaint + Email + PDF */}
              <form
                onSubmit={submitNotice}
                className="p-4 rounded-xl bg-[#F6F8FA] border border-[#CCD3D9] space-y-3"
              >
                <div className="text-xs font-bold text-[#010440]">
                  Issue Teacher Notice / Complaint (Sends Push + Brevo Email + PDF Report)
                </div>

                {noticeStatusMsg && (
                  <div className="p-2.5 rounded-lg bg-[#99A637]/20 border border-[#99A637] text-xs font-semibold text-[#010440]">
                    {noticeStatusMsg}
                  </div>
                )}

                <div className="grid sm:grid-cols-4 gap-2.5">
                  <div className="sm:col-span-2">
                    <label className="block text-[11px] font-semibold text-[#010440] mb-1">
                      Teacher
                    </label>
                    <select
                      value={noticeFacultyId}
                      onChange={(e) => setNoticeFacultyId(e.target.value)}
                      className="w-full px-2.5 py-2 text-xs border border-[#CCD3D9] rounded-lg bg-white"
                    >
                      {(meta?.faculty || []).map((f) => (
                        <option key={f.id} value={f.id}>
                          {f.faculty_code} — {f.name} ({f.home_campus_code || "NA"})
                        </option>
                      ))}
                    </select>
                  </div>
                  <div>
                    <label className="block text-[11px] font-semibold text-[#010440] mb-1">
                      Category
                    </label>
                    <select
                      value={noticeCategory}
                      onChange={(e) => setNoticeCategory(e.target.value as typeof noticeCategory)}
                      className="w-full px-2.5 py-2 text-xs border border-[#CCD3D9] rounded-lg bg-white"
                    >
                      <option value="NOTICE">Official Notice</option>
                      <option value="COMPLAINT">Complaint</option>
                      <option value="COMPLIANCE_WARNING">Compliance Warning</option>
                    </select>
                  </div>
                  <div>
                    <label className="block text-[11px] font-semibold text-[#010440] mb-1">
                      Severity
                    </label>
                    <select
                      value={noticeSeverity}
                      onChange={(e) => setNoticeSeverity(e.target.value as typeof noticeSeverity)}
                      className="w-full px-2.5 py-2 text-xs border border-[#CCD3D9] rounded-lg bg-white"
                    >
                      <option value="INFO">INFO</option>
                      <option value="WARNING">WARNING</option>
                      <option value="URGENT">URGENT</option>
                    </select>
                  </div>
                </div>

                <div>
                  <label className="block text-[11px] font-semibold text-[#010440] mb-1">
                    Notice Title
                  </label>
                  <input
                    type="text"
                    required
                    value={noticeTitle}
                    onChange={(e) => setNoticeTitle(e.target.value)}
                    placeholder="e.g. Punctuality / Class Reporting Compliance Notice"
                    className="w-full px-3 py-2 text-xs border border-[#CCD3D9] rounded-lg bg-white"
                  />
                </div>
                <div>
                  <label className="block text-[11px] font-semibold text-[#010440] mb-1">
                    Message Details
                  </label>
                  <textarea
                    required
                    rows={2}
                    value={noticeBody}
                    onChange={(e) => setNoticeBody(e.target.value)}
                    placeholder="Write notice/complaint message. Daily + Weekly + Complaints PDF is attached automatically."
                    className="w-full px-3 py-2 text-xs border border-[#CCD3D9] rounded-lg bg-white"
                  />
                </div>

                <div className="flex flex-wrap items-center justify-between gap-2">
                  {noticeFacultyId && (
                    <button
                      type="button"
                      onClick={() => {
                        const fac = meta?.faculty.find((f) => String(f.id) === noticeFacultyId);
                        void downloadTeacherReportPdf(
                          date,
                          fac?.faculty_code || "FAC",
                          Number(noticeFacultyId)
                        );
                      }}
                      className="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg border border-[#CCD3D9] bg-white hover:bg-[#F1F4F7] text-xs font-semibold text-[#010440] btn-tactile"
                    >
                      <Download className="w-3.5 h-3.5" />
                      Download Faculty PDF ({date})
                    </button>
                  )}

                  <button
                    type="submit"
                    className="inline-flex items-center gap-1.5 px-4 py-2 rounded-lg bg-[#3B4FBF] hover:bg-[#2d3fa6] text-white text-xs font-semibold btn-tactile"
                  >
                    <Send className="w-3.5 h-3.5" />
                    Issue Notice (Email + PDF + Push)
                  </button>
                </div>
              </form>

              {notices.length > 0 && (
                <div className="space-y-2">
                  <div className="text-xs font-bold text-[#010440]">
                    Recent Issued Notices ({notices.length})
                  </div>
                  {notices.slice(0, 15).map((n) => (
                    <div key={n.id} className="rounded-xl border border-[#CCD3D9] bg-white p-3 text-xs space-y-1">
                      <div className="flex flex-wrap items-center justify-between gap-2">
                        <span className="font-bold text-[#010440]">
                          {n.faculty?.faculty_code || "FAC"} · {n.title}
                        </span>
                        <span className="font-mono text-[10px] text-slate-500">
                          {n.category} · Email: {n.email_status} · Push: {n.push_status}
                        </span>
                      </div>
                      <div className="text-slate-600">{n.message}</div>
                    </div>
                  ))}
                </div>
              )}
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
                  onClick={async () => {
                    await apiRequest("/push-subscriptions/test", { method: "POST" });
                    await loadAll();
                  }}
                  className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-[#3B4FBF] hover:bg-[#2e40a6] text-white text-xs font-semibold btn-tactile"
                >
                  <Send className="w-3.5 h-3.5" />
                  Send Test Push Alert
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
                className="p-4 rounded-xl bg-[#F6F8FA] border border-[#CCD3D9] flex flex-wrap items-end gap-3"
              >
                <div>
                  <label className="block text-[11px] font-semibold text-[#010440] mb-1">
                    Upload Legacy DPR Workbook (.xlsx / .xlsm)
                  </label>
                  <input
                    type="file"
                    accept=".xlsx,.xlsm"
                    onChange={(e) => setUploadFile(e.target.files?.[0] || null)}
                    className="text-xs"
                  />
                </div>
                <div>
                  <label className="block text-[11px] font-semibold text-[#010440] mb-1">
                    Campus
                  </label>
                  <select
                    value={uploadCampus}
                    onChange={(e) => setUploadCampus(e.target.value)}
                    className="px-2.5 py-1.5 text-xs border border-[#CCD3D9] rounded-lg bg-white"
                  >
                    <option value="PARC">PaRC</option>
                    <option value="PIRC">PiRC</option>
                    <option value="PB">PB</option>
                    <option value="JPR">JPR</option>
                  </select>
                </div>
                <div>
                  <label className="block text-[11px] font-semibold text-[#010440] mb-1">
                    Division
                  </label>
                  <select
                    value={uploadDiv}
                    onChange={(e) => setUploadDiv(e.target.value)}
                    className="px-2.5 py-1.5 text-xs border border-[#CCD3D9] rounded-lg bg-white"
                  >
                    <option value="NEET">NEET</option>
                    <option value="JEE">JEE</option>
                    <option value="MIXED">MIXED</option>
                  </select>
                </div>
                <button
                  type="submit"
                  disabled={!uploadFile}
                  className="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-lg bg-[#3B4FBF] text-white text-xs font-semibold btn-tactile disabled:opacity-50"
                >
                  <Upload className="w-3.5 h-3.5" />
                  Import Sheet Set
                </button>
                {uploadMsg && <span className="text-xs font-medium text-[#3B4FBF]">{uploadMsg}</span>}
              </form>

              {imports.map((run) => (
                <div key={run.id} className="border border-[#CCD3D9] rounded-xl p-3.5 space-y-2">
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

      {/* Admin Approve / Reject Resolution Modal */}
      {reviewObj && (
        <div
          className="fixed inset-0 z-50 bg-[#010440]/40 flex items-end sm:items-center justify-center p-0 sm:p-4"
          onClick={() => setReviewObj(null)}
        >
          <form
            onSubmit={submitResolutionDecision}
            onClick={(e) => e.stopPropagation()}
            className="bg-white rounded-t-2xl sm:rounded-2xl border border-[#CCD3D9] max-w-md w-full p-5 space-y-3.5"
          >
            <div className="flex items-start justify-between">
              <div>
                <h3 className="text-sm font-bold text-[#010440]">
                  Resolve {reviewObj.faculty_code} Request ({reviewObj.task_date})
                </h3>
                <p className="text-xs text-slate-500 mt-0.5">{reviewObj.reason_text}</p>
              </div>
              <button
                type="button"
                onClick={() => setReviewObj(null)}
                className="p-1.5 rounded-lg border border-[#CCD3D9] text-[#010440]"
              >
                <X className="w-4 h-4" />
              </button>
            </div>

            <div className="grid grid-cols-2 gap-2">
              <button
                type="button"
                onClick={() => setDecision("APPROVE")}
                className={`py-2 px-3 rounded-lg text-xs font-semibold border ${
                  decision === "APPROVE"
                    ? "bg-[#99A637] text-[#010440] border-[#99A637]"
                    : "bg-white text-[#010440] border-[#CCD3D9]"
                }`}
              >
                Approve &amp; Update Record
              </button>
              <button
                type="button"
                onClick={() => setDecision("REJECT")}
                className={`py-2 px-3 rounded-lg text-xs font-semibold border ${
                  decision === "REJECT"
                    ? "bg-rose-600 text-white border-rose-600"
                    : "bg-white text-[#010440] border-[#CCD3D9]"
                }`}
              >
                Reject Request
              </button>
            </div>

            {decision === "APPROVE" && (
              <div className="grid grid-cols-3 gap-2">
                <div>
                  <label className="block text-[11px] font-semibold text-[#010440] mb-1">
                    Final Status
                  </label>
                  <select
                    value={adjStatus}
                    onChange={(e) => setAdjStatus(e.target.value)}
                    className="w-full px-2 py-2 text-xs border border-[#CCD3D9] rounded-lg bg-white"
                  >
                    <option value="HELD">HELD</option>
                    <option value="NAHI_HUA">NAHI_HUA</option>
                    <option value="CHHUTTI">CHHUTTI</option>
                    <option value="CANCELLED">CANCELLED</option>
                  </select>
                </div>
                <div>
                  <label className="block text-[11px] font-semibold text-[#010440] mb-1">
                    Verified In
                  </label>
                  <input
                    type="time"
                    value={adjIn}
                    onChange={(e) => setAdjIn(e.target.value)}
                    className="w-full px-2 py-2 text-xs border border-[#CCD3D9] rounded-lg tabular-nums"
                  />
                </div>
                <div>
                  <label className="block text-[11px] font-semibold text-[#010440] mb-1">
                    Verified Out
                  </label>
                  <input
                    type="time"
                    value={adjOut}
                    onChange={(e) => setAdjOut(e.target.value)}
                    className="w-full px-2 py-2 text-xs border border-[#CCD3D9] rounded-lg tabular-nums"
                  />
                </div>
              </div>
            )}

            <div>
              <label className="block text-xs font-semibold text-[#010440] mb-1">
                Admin Resolution Note (Required)
              </label>
              <textarea
                required
                minLength={3}
                rows={3}
                value={adjNote}
                onChange={(e) => setAdjNote(e.target.value)}
                placeholder="e.g. CCTV verified — timing adjusted cleanly and PDF notice emailed."
                className="w-full px-3 py-2 text-xs border border-[#CCD3D9] rounded-lg"
              />
            </div>

            {resolveMsg && (
              <div className="p-2.5 rounded-lg bg-rose-50 border border-rose-200 text-xs text-rose-700">
                {resolveMsg}
              </div>
            )}

            <div className="flex justify-end gap-2 pt-1">
              <button
                type="button"
                onClick={() => setReviewObj(null)}
                className="px-4 py-2 text-xs font-semibold border border-[#CCD3D9] bg-white rounded-lg"
              >
                Cancel
              </button>
              <button
                type="submit"
                className="px-4 py-2 text-xs font-semibold bg-[#3B4FBF] hover:bg-[#2d3fa6] text-white rounded-lg"
              >
                Save &amp; Notify Teacher
              </button>
            </div>
          </form>
        </div>
      )}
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
