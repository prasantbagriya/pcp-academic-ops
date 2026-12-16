"use client";

import { useCallback, useEffect, useState } from "react";
import { Download, FileText, Plus, Send } from "lucide-react";
import { AppShell } from "@/components/AppShell";
import { LoadingState } from "@/components/LoadingState";
import { SideDrawer } from "@/components/SideDrawer";
import { apiRequest, downloadTeacherReportPdf } from "@/lib/api";
import { clampMaxDateYmd, getTodayIstYmd } from "@/lib/dateIst";
import { userHasPermission, useAuthGuard } from "@/lib/useAuthGuard";
import type { BootstrapData, TeacherNoticeItem } from "@/lib/types";

export default function NoticesPage() {
  const { user, loading } = useAuthGuard({
    permissions: ["notices_self", "notices_dispatch"],
  });

  const canDispatch = userHasPermission(user, "notices_dispatch");
  const isTeacher = user?.role === "TEACHER";
  const todayIst = getTodayIstYmd();

  const [date, setDate] = useState(() => getTodayIstYmd());
  const [notices, setNotices] = useState<TeacherNoticeItem[]>([]);
  const [meta, setMeta] = useState<BootstrapData | null>(null);
  const [busy, setBusy] = useState(true);
  const [banner, setBanner] = useState<{ type: "ok" | "err"; text: string } | null>(null);

  // Side Drawer for Admin Notice Dispatch
  const [drawerOpen, setDrawerOpen] = useState(false);
  const [facultyId, setFacultyId] = useState("");
  const [category, setCategory] = useState<"NOTICE" | "COMPLAINT" | "COMPLIANCE_WARNING">("NOTICE");
  const [severity, setSeverity] = useState<"INFO" | "WARNING" | "URGENT">("WARNING");
  const [title, setTitle] = useState("");
  const [message, setMessage] = useState("");
  const [sending, setSending] = useState(false);
  const [ackBusyId, setAckBusyId] = useState<number | null>(null);

  const loadAll = useCallback(async () => {
    if (!user) return;
    setBusy(true);
    try {
      if (canDispatch) {
        const [nRes, mRes] = await Promise.all([
          apiRequest<{ success: boolean; data: TeacherNoticeItem[] }>("/admin/notices"),
          apiRequest<{ success: boolean; data: BootstrapData }>("/meta/bootstrap"),
        ]);
        setNotices(nRes.data || []);
        setMeta(mRes.data);
        if (mRes.data.faculty?.[0]) {
          setFacultyId((prev) => prev || String(mRes.data.faculty[0].id));
        }
      } else {
        const nRes = await apiRequest<{ success: boolean; data: TeacherNoticeItem[] }>(
          "/teacher/notices"
        );
        setNotices(nRes.data || []);
      }
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to load notices.",
      });
    } finally {
      setBusy(false);
    }
  }, [user, canDispatch]);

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

  async function handleIssueNotice(e: React.FormEvent) {
    e.preventDefault();
    if (!facultyId) return;
    setSending(true);
    setBanner(null);
    try {
      const res = await apiRequest<{ success: boolean; message: string }>("/admin/notices", {
        method: "POST",
        body: JSON.stringify({
          faculty_id: Number(facultyId),
          notice_date: date,
          category,
          severity,
          title,
          message,
        }),
      });
      setDrawerOpen(false);
      setTitle("");
      setMessage("");
      setBanner({ type: "ok", text: res.message });
      await loadAll();
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to dispatch notice.",
      });
    } finally {
      setSending(false);
    }
  }

  async function handlePdfDownload(
    targetDate: string,
    code: string,
    targetFacultyId?: number,
    layout?: "full" | "timetable_daily" | "timetable_weekly"
  ) {
    try {
      await downloadTeacherReportPdf(targetDate, code, targetFacultyId, undefined, undefined, layout);
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to download PDF report.",
      });
    }
  }

  async function acknowledgeNotice(id: number) {
    if (ackBusyId !== null) return;
    setAckBusyId(id);
    try {
      await apiRequest(`/teacher/notices/${id}/acknowledge`, { method: "POST" });
      setBanner({ type: "ok", text: "Notice acknowledged cleanly." });
      await loadAll();
    } catch {
      setBanner({ type: "err", text: "Unable to acknowledge notice." });
    } finally {
      setAckBusyId(null);
    }
  }

  if (loading || !user) {
    return <LoadingState label="Loading Notices & PDFs..." />;
  }

  return (
    <AppShell
      user={user}
      title={canDispatch ? "Formal Notices, Complaints & PDF Center" : "My Notices & PDF Reports"}
      subtitle={
        canDispatch
          ? "Issue formal notices & complaints with automatic Push Diff, Brevo Email, and A4 PDF report"
          : "View official notices, acknowledge complaints, and download your complete PDF report"
      }
      headerActions={
        <div className="flex items-center gap-1.5 w-full sm:w-auto">
          <input
            type="date"
            max={!canDispatch ? todayIst : undefined}
            value={date}
            onChange={(e) => setDate(canDispatch ? e.target.value : clampMaxDateYmd(e.target.value, todayIst))}
            className="flex-1 sm:flex-none sm:w-auto px-2.5 py-1.5 text-xs border border-slate-200 rounded-[4px] bg-white tabular-nums"
          />
          {canDispatch ? (
            <button
              type="button"
              onClick={() => setDrawerOpen(true)}
              className="inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold whitespace-nowrap btn-tactile"
            >
              <Plus className="w-3.5 h-3.5" />
              Issue Notice / Complaint
            </button>
          ) : (
            user.faculty && (
              <button
                type="button"
                onClick={() => void handlePdfDownload(date, user.faculty?.faculty_code || "REPORT")}
                className="inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-[4px] border-0 bg-[#99A637] hover:bg-[#88942e] text-[#010440] text-xs font-bold whitespace-nowrap btn-tactile"
              >
                <Download className="w-3.5 h-3.5" />
                Download PDF
              </button>
            )
          )}
        </div>
      }
    >
      <div className="w-full space-y-4">
        {banner && (
          <div
            className={`px-3.5 py-2.5 rounded-[4px] border text-xs font-semibold ${
              banner.type === "ok"
                ? "bg-[#99A637]/15 border-[#99A637]/50 text-[#010440]"
                : "bg-rose-50 border-rose-200 text-rose-800"
            }`}
          >
            {banner.text}
          </div>
        )}

        {isTeacher && user.faculty && (
          <div className="card-clean rounded-md p-4 bg-white flex flex-wrap items-center justify-between gap-3">
            <div>
              <h2 className="text-sm font-bold text-[#010440]">
                Download Printable Rectangular Timetable &amp; Complete Notices PDF
              </h2>
              <p className="text-xs text-slate-500 mt-0.5">
                Choose a 1-page rectangular daily timetable, Mon–Sat weekly grid with lunch windows, or full DPR &amp; notices audit PDF.
              </p>
            </div>
            <div className="flex flex-wrap items-center gap-1.5 shrink-0">
              <button
                type="button"
                onClick={() =>
                  void handlePdfDownload(
                    date,
                    user.faculty?.faculty_code || "TIMETABLE",
                    undefined,
                    "timetable_daily"
                  )
                }
                className="inline-flex items-center gap-1.5 px-3 py-2 rounded-[4px] border-0 bg-[#99A637] hover:bg-[#88942e] text-[#010440] text-xs font-bold whitespace-nowrap btn-tactile"
              >
                <Download className="w-3.5 h-3.5 shrink-0" />
                Day Timetable PDF
              </button>
              <button
                type="button"
                onClick={() =>
                  void handlePdfDownload(
                    date,
                    user.faculty?.faculty_code || "TIMETABLE",
                    undefined,
                    "timetable_weekly"
                  )
                }
                className="inline-flex items-center gap-1.5 px-3 py-2 rounded-[4px] border border-[#3B4FBF]/35 bg-[#EEF2FF] hover:bg-[#3B4FBF] hover:text-white text-[#010440] text-xs font-bold whitespace-nowrap btn-tactile"
              >
                <Download className="w-3.5 h-3.5 shrink-0" />
                Week Grid PDF
              </button>
              <button
                type="button"
                onClick={() =>
                  void handlePdfDownload(
                    date,
                    user.faculty?.faculty_code || "REPORT",
                    undefined,
                    "full"
                  )
                }
                className="inline-flex items-center gap-1.5 px-3 py-2 rounded-[4px] border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-[#010440] text-xs font-semibold whitespace-nowrap btn-tactile"
              >
                <Download className="w-3.5 h-3.5 shrink-0" />
                Full Audit PDF
              </button>
            </div>
          </div>
        )}

        {busy && notices.length === 0 ? (
          <LoadingState label="Loading notices..." compact />
        ) : notices.length === 0 ? (
          <div className="card-clean rounded-md p-8 text-center text-xs text-slate-500">
            No official notices or complaints recorded yet.
          </div>
        ) : (
          <div className="space-y-3">
            {notices.map((n) => (
              <div key={n.id} className="card-clean rounded-md p-4 bg-white space-y-2">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <div className="flex flex-wrap items-center gap-1.5">
                    {n.faculty?.faculty_code && (
                      <span className="font-mono text-xs font-bold px-2 py-0.5 rounded-[4px] bg-[#010440] text-white">
                        {n.faculty.faculty_code}
                      </span>
                    )}
                    <span
                      className={`px-2 py-0.5 rounded-[4px] border text-[10px] font-bold ${
                        n.severity === "URGENT" || n.category === "COMPLAINT"
                          ? "bg-rose-50 border-rose-200 text-rose-800"
                          : n.severity === "WARNING"
                          ? "bg-amber-50 border-amber-200 text-amber-900"
                          : "bg-[#99A637]/15 border-[#99A637]/50 text-[#010440]"
                      }`}
                    >
                      {n.category} · {n.severity}
                    </span>
                    <span className="font-mono text-xs text-slate-500">{n.notice_date}</span>
                  </div>

                  <div className="flex items-center gap-1.5 text-[10px] font-mono">
                    <span className="px-2 py-0.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200 text-slate-600">
                      Email: {n.email_status}
                    </span>
                    <span className="px-2 py-0.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200 text-slate-600">
                      Push: {n.push_status}
                    </span>
                  </div>
                </div>

                <div className="text-sm font-bold text-[#010440]">{n.title}</div>
                <p className="text-xs text-slate-700 leading-relaxed">{n.message}</p>

                <div className="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-slate-200/50 text-[11px] text-slate-500">
                  <span>
                    Issued by: {n.issuer?.name || n.issuer_name || "Admin Head"}
                    {n.faculty?.name ? ` · Recipient: ${n.faculty.name}` : ""}
                  </span>

                  <div className="flex items-center gap-2">
                    <button
                      type="button"
                      onClick={() =>
                        void handlePdfDownload(
                          n.notice_date,
                          n.faculty?.faculty_code || user.faculty?.faculty_code || "REPORT",
                          canDispatch ? n.faculty_id : undefined
                        )
                      }
                      className="inline-flex items-center gap-1 px-2.5 py-1 rounded-[4px] border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-[#010440] font-semibold btn-tactile"
                    >
                      <FileText className="w-3 h-3" />
                      Download PDF
                    </button>

                    {isTeacher &&
                      user.faculty?.id === n.faculty_id &&
                      (!n.acknowledged_at ? (
                        <button
                          type="button"
                          disabled={ackBusyId === n.id}
                          onClick={() => void acknowledgeNotice(n.id)}
                          className="px-2.5 py-1 rounded-[4px] bg-[#3B4FBF] hover:bg-[#010440] text-white border-0 font-semibold btn-tactile disabled:opacity-60"
                        >
                          {ackBusyId === n.id ? "Saving..." : "Acknowledge"}
                        </button>
                      ) : (
                        <span className="px-2 py-0.5 rounded-[4px] bg-[#99A637]/20 border border-[#99A637] text-[#010440] font-semibold">
                          Acknowledged
                        </span>
                      ))}
                  </div>
                </div>
              </div>
            ))}
          </div>
        )}
      </div>

      {/* Admin Right-Side Slide-Over Drawer for Issuing Notice / Complaint */}
      <SideDrawer
        open={drawerOpen}
        onClose={() => setDrawerOpen(false)}
        title="Issue Formal Notice / Complaint"
        subtitle="Automatically dispatches Push Diff Notification, Brevo Email & A4 PDF Report"
      >
        <form onSubmit={handleIssueNotice} className="card-clean rounded-md p-4 bg-white space-y-3.5 text-xs">
          <label className="block space-y-1">
            <span className="font-semibold text-[#010440] block">Recipient Faculty *</span>
            <select
              required
              value={facultyId}
              onChange={(e) => setFacultyId(e.target.value)}
              className="w-full px-3 py-2 border border-slate-200 rounded-[4px] bg-white"
            >
              {(meta?.faculty || []).map((f) => (
                <option key={f.id} value={f.id}>
                  {f.faculty_code} — {f.name} ({f.home_campus_code || "NA"})
                </option>
              ))}
            </select>
          </label>

          <div className="grid grid-cols-2 gap-2.5">
            <label className="block space-y-1">
              <span className="font-semibold text-[#010440] block">Category</span>
              <select
                value={category}
                onChange={(e) => setCategory(e.target.value as typeof category)}
                className="w-full px-3 py-2 border border-slate-200 rounded-[4px] bg-white"
              >
                <option value="NOTICE">Official Notice</option>
                <option value="COMPLAINT">Complaint</option>
                <option value="COMPLIANCE_WARNING">Compliance Warning</option>
              </select>
            </label>

            <label className="block space-y-1">
              <span className="font-semibold text-[#010440] block">Severity</span>
              <select
                value={severity}
                onChange={(e) => setSeverity(e.target.value as typeof severity)}
                className="w-full px-3 py-2 border border-slate-200 rounded-[4px] bg-white"
              >
                <option value="INFO">INFO</option>
                <option value="WARNING">WARNING</option>
                <option value="URGENT">URGENT</option>
              </select>
            </label>
          </div>

          <label className="block space-y-1">
            <span className="font-semibold text-[#010440] block">Notice Title *</span>
            <input
              type="text"
              required
              value={title}
              onChange={(e) => setTitle(e.target.value)}
              placeholder="e.g. Class Reporting & Biometric Punctuality Notice"
              className="w-full px-3 py-2 border border-slate-200 rounded-[4px]"
            />
          </label>

          <label className="block space-y-1">
            <span className="font-semibold text-[#010440] block">Message Body *</span>
            <textarea
              required
              rows={4}
              value={message}
              onChange={(e) => setMessage(e.target.value)}
              placeholder="Write official notice details. Teacher PDF report is attached automatically."
              className="w-full px-3 py-2 border border-slate-200 rounded-[4px]"
            />
          </label>

          <div className="flex flex-wrap justify-between items-center gap-2 pt-2">
            {facultyId && (
              <div className="space-y-1">
                <button
                  type="button"
                  onClick={() => {
                    const fac = meta?.faculty.find((f) => String(f.id) === facultyId);
                    void downloadTeacherReportPdf(
                      date,
                      fac?.faculty_code || "FACULTY",
                      Number(facultyId)
                    );
                  }}
                  className="inline-flex items-center gap-1.5 px-3 py-2 rounded-[4px] border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-[#010440] font-semibold"
                >
                  <Download className="w-3.5 h-3.5" />
                  Preview PDF ({date})
                </button>
                <div className="text-[11px] text-slate-500">
                  Shows the teacher&apos;s report for {date}; if no slots exist on this date, pick an active class date above.
                </div>
              </div>
            )}

            <div className="flex gap-2 ml-auto">
              <button
                type="button"
                onClick={() => setDrawerOpen(false)}
                className="px-4 py-2 rounded-[4px] border border-slate-200 bg-white font-semibold"
              >
                Cancel
              </button>
              <button
                type="submit"
                disabled={sending}
                className="inline-flex items-center gap-1.5 px-4 py-2 rounded-[4px] bg-[#3B4FBF] hover:bg-[#010440] text-white border-0 font-semibold disabled:opacity-60"
              >
                <Send className="w-3.5 h-3.5" />
                {sending ? "Sending..." : "Send Email + PDF + Push"}
              </button>
            </div>
          </div>
        </form>
      </SideDrawer>
    </AppShell>
  );
}
