"use client";

import { useCallback, useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { AlertTriangle, Bell, Download, ExternalLink, FileSpreadsheet, Upload } from "lucide-react";
import { AppShell } from "@/components/AppShell";
import { apiRequest, downloadExcelExport } from "@/lib/api";
import { useAuthGuard } from "@/lib/useAuthGuard";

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
  notification_logs: Array<{
    id: number;
    channel: "WEB_PUSH" | "WHATSAPP";
    event_type: string;
    recipient: string;
    title: string;
    body: string;
    status: string;
    sent_at: string;
    faculty?: { faculty_code: string } | null;
  }>;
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
  const [tab, setTab] = useState<"clashes" | "lowduty" | "alerts" | "imports">("clashes");
  const [analytics, setAnalytics] = useState<DailyAnalytics | null>(null);
  const [notifications, setNotifications] = useState<NotificationsPayload | null>(null);
  const [imports, setImports] = useState<ImportRunItem[]>([]);
  const [busy, setBusy] = useState(false);

  const [uploadFile, setUploadFile] = useState<File | null>(null);
  const [uploadCampus, setUploadCampus] = useState("PARC");
  const [uploadDiv, setUploadDiv] = useState("NEET");
  const [uploadMsg, setUploadMsg] = useState<string | null>(null);

  const loadAll = useCallback(async () => {
    setBusy(true);
    try {
      const [aRes, nRes, iRes] = await Promise.all([
        apiRequest<{ success: boolean; data: DailyAnalytics }>(
          `/analytics/daily?date=${encodeURIComponent(date)}`
        ),
        apiRequest<{ success: boolean; data: NotificationsPayload }>(
          `/notifications?date=${encodeURIComponent(date)}`
        ),
        apiRequest<{ success: boolean; data: ImportRunItem[] }>("/imports"),
      ]);
      setAnalytics(aRes.data);
      setNotifications(nRes.data);
      setImports(iRes.data);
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

  return (
    <AppShell
      user={user}
      title="Executive Daily Audit & Alerts"
      subtitle="Human-deduplicated duty audit, execution-campus credit bars, and dual alert logs"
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
            sub="Cross-campus emp_code"
            tone={h.faculty_clash_tasks > 0 ? "rose" : "olive"}
          />
          <KpiCard
            label="Room Clashes"
            value={String(h.room_clash_tasks)}
            sub="(Campus, Building, Room)"
            tone={h.room_clash_tasks > 0 ? "rose" : "olive"}
          />
        </div>
      )}

      {analytics && (
        <div className="card-clean rounded-xl overflow-hidden mb-5">
          <div className="px-4 py-3 bg-[#F6F8FA] border-b border-[#CCD3D9]/60 flex flex-wrap items-center justify-between gap-2">
            <span className="text-xs font-bold text-[#010440]">
              Campus Attribution Summary (Execution Campus Recording Credit)
            </span>
            <span className="text-[11px] text-slate-500">
              Click any faculty below to inspect merged DPR timeline
            </span>
          </div>
          <div className="overflow-x-auto">
            <table className="w-full text-xs text-left tabular-nums">
              <thead className="bg-[#F6F8FA]/80 text-slate-500 uppercase text-[10px] tracking-wider border-b border-[#CCD3D9]/50">
                <tr>
                  <th className="px-4 py-2.5">Campus</th>
                  <th className="px-4 py-2.5">Tasks</th>
                  <th className="px-4 py-2.5">Classes / Rec</th>
                  <th className="px-4 py-2.5 w-60">Credit Hours Share</th>
                  <th className="px-4 py-2.5">Faculty</th>
                  <th className="px-4 py-2.5">Clashes</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-[#CCD3D9]/45">
                {analytics.campus_summary.map((c) => {
                  const pct = Math.round((c.credit_hours / maxCampusHours) * 100);
                  return (
                    <tr key={c.campus_id} className="hover:bg-[#F6F8FA]">
                      <td className="px-4 py-2.5 font-semibold text-[#010440]">
                        <span className="font-mono text-[#3B4FBF] mr-1.5">{c.campus_code}</span>
                        {c.campus_name}
                      </td>
                      <td className="px-4 py-2.5 font-medium">{c.scheduled_tasks}</td>
                      <td className="px-4 py-2.5">
                        {c.offline_classes} classes{" "}
                        {c.video_recordings > 0 && (
                          <span className="ml-1 px-1.5 py-0.5 rounded bg-[#99A637]/15 text-[#495113] font-semibold text-[10px]">
                            +{c.video_recordings} rec
                          </span>
                        )}
                      </td>
                      <td className="px-4 py-2.5">
                        <div className="flex items-center gap-2.5">
                          <div className="flex-1 h-2 bg-[#CCD3D9]/45 rounded-full overflow-hidden">
                            <div
                              style={{ width: `${pct}%` }}
                              className="h-full rounded-full bg-gradient-to-r from-[#3B4FBF] to-[#4B71BF]"
                            />
                          </div>
                          <span className="font-bold text-[#010440] w-16 text-right">
                            {c.credit_hours} h
                          </span>
                        </div>
                      </td>
                      <td className="px-4 py-2.5">{c.unique_faculty_count}</td>
                      <td className="px-4 py-2.5">
                        {c.faculty_clash_count + c.room_clash_count > 0 ? (
                          <span className="text-rose-700 font-bold">
                            {c.faculty_clash_count} FAC / {c.room_clash_count} Room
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
                      onClick={() =>
                        router.push(`/faculty?code=${encodeURIComponent(c.faculty_code)}`)
                      }
                      className="bg-rose-50/35 hover:bg-rose-50 cursor-pointer"
                    >
                      <td className="px-3 py-2.5 font-semibold text-[#010440]">
                        <span className="inline-flex items-center gap-1 font-mono text-rose-800 mr-1.5">
                          {c.faculty_code}
                          <ExternalLink className="w-3 h-3" />
                        </span>
                        {c.faculty_name}
                      </td>
                      <td className="px-3 py-2.5 font-mono">{c.emp_code || "—"}</td>
                      <td className="px-3 py-2.5">
                        {c.campus_code} / {c.building_code || "—"} / {c.room_no || "—"}
                      </td>
                      <td className="px-3 py-2.5">{c.task_type}</td>
                      <td className="px-3 py-2.5 font-mono">{c.time}</td>
                      <td className="px-3 py-2.5">
                        {c.has_fac_clash && (
                          <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-rose-100 text-rose-800 font-bold mr-1">
                            <AlertTriangle className="w-3 h-3" /> FAC
                          </span>
                        )}
                        {c.has_room_clash && (
                          <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-[#99A637]/20 text-[#495113] font-bold">
                            ROOM
                          </span>
                        )}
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
                      onClick={() =>
                        router.push(`/faculty?code=${encodeURIComponent(d.faculty_code)}`)
                      }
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

          {tab === "alerts" && notifications && (
            <div className="space-y-4">
              <div className="text-xs font-semibold text-[#010440] flex items-center gap-1.5">
                <Bell className="w-4 h-4 text-[#3B4FBF]" />
                Publication History ({notifications.publications.length}) & Dual Delivery Logs
              </div>
              <div className="overflow-x-auto">
                <table className="w-full text-xs text-left">
                  <thead className="bg-[#F6F8FA] text-slate-500 text-[10px] uppercase tracking-wider">
                    <tr>
                      <th className="px-3 py-2">Channel</th>
                      <th className="px-3 py-2">Faculty</th>
                      <th className="px-3 py-2">Recipient</th>
                      <th className="px-3 py-2">Message</th>
                      <th className="px-3 py-2">Status</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-[#CCD3D9]/45">
                    {notifications.notification_logs.map((n) => (
                      <tr key={n.id}>
                        <td className="px-3 py-2.5">
                          <span
                            className={`px-2 py-0.5 rounded font-bold text-[11px] ${
                              n.channel === "WHATSAPP"
                                ? "bg-[#99A637]/20 text-[#495113]"
                                : "bg-[#4B71BF]/15 text-[#010440]"
                            }`}
                          >
                            {n.channel}
                          </span>
                        </td>
                        <td className="px-3 py-2.5 font-mono">{n.faculty?.faculty_code || "—"}</td>
                        <td className="px-3 py-2.5 font-mono text-[11px]">{n.recipient}</td>
                        <td className="px-3 py-2.5 text-slate-700">{n.body}</td>
                        <td className="px-3 py-2.5 font-mono text-[11px]">{n.status}</td>
                      </tr>
                    ))}
                    {notifications.notification_logs.length === 0 && (
                      <tr>
                        <td colSpan={5} className="py-8 text-center text-slate-500">
                          No push/WhatsApp alerts dispatched yet for {date}. Use &quot;Publish &
                          Alert&quot; on 7 OCS Grids.
                        </td>
                      </tr>
                    )}
                  </tbody>
                </table>
              </div>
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
  tone?: "neutral" | "cobalt" | "olive" | "rose";
}) {
  const styles =
    tone === "rose"
      ? "border-rose-300 bg-rose-50/70 text-rose-950"
      : tone === "olive"
      ? "border-[#99A637]/45 bg-[#99A637]/10 text-[#010440]"
      : tone === "cobalt"
      ? "border-[#3B4FBF]/35 bg-[#3B4FBF]/5 text-[#010440]"
      : "border-[#CCD3D9] bg-white text-[#010440]";

  return (
    <div className={`rounded-xl border p-3.5 ${styles}`}>
      <div className="text-[10px] font-bold uppercase tracking-wider text-slate-500">
        {label}
      </div>
      <div className="text-2xl font-bold mt-1 tabular-nums">{value}</div>
      <div className="text-[11px] text-slate-600 mt-0.5 truncate">{sub}</div>
    </div>
  );
}
