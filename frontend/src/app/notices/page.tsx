"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import {
  Archive,
  BookmarkCheck,
  Download,
  FilePenLine,
  FileText,
  Plus,
  Upload,
} from "lucide-react";
import { AppShell } from "@/components/AppShell";
import { LoadingState } from "@/components/LoadingState";
import { stripHtmlToText } from "@/components/NoticeRichEditor";
import { NoticeStudioDrawer } from "@/components/NoticeStudioDrawer";
import {
  apiRequest,
  downloadFormalNoticePdf,
  downloadTeacherReportPdf,
  importDocxNoticeTemplate,
} from "@/lib/api";
import { clampMaxDateYmd, getTodayIstYmd } from "@/lib/dateIst";
import { SafeNoticeHtml } from "@/lib/noticeRenderer";
import { userHasPermission, useAuthGuard } from "@/lib/useAuthGuard";
import type {
  BootstrapData,
  NoticeTemplateItem,
  TeacherNoticeItem,
} from "@/lib/types";

export default function NoticesPage() {
  const { user, loading } = useAuthGuard({
    permissions: ["notices_self", "notices_dispatch"],
  });

  const canDispatch = userHasPermission(user, "notices_dispatch");
  const isTeacher = user?.role === "TEACHER";
  const todayIst = getTodayIstYmd();

  const [date, setDate] = useState(() => getTodayIstYmd());
  const [activeTab, setActiveTab] = useState<"notices" | "templates">("notices");
  const [notices, setNotices] = useState<TeacherNoticeItem[]>([]);
  const [templates, setTemplates] = useState<NoticeTemplateItem[]>([]);
  const [meta, setMeta] = useState<BootstrapData | null>(null);
  const [busy, setBusy] = useState(true);
  const [banner, setBanner] = useState<{ type: "ok" | "err"; text: string } | null>(null);

  // Notice Studio Drawer state
  const docxInputRef = useRef<HTMLInputElement | null>(null);
  const [importingDocx, setImportingDocx] = useState(false);
  const [studioOpen, setStudioOpen] = useState(false);
  const [studioTemplateId, setStudioTemplateId] = useState<number | null>(null);
  const [ackBusyId, setAckBusyId] = useState<number | null>(null);
  const [archiveBusyId, setArchiveBusyId] = useState<number | null>(null);

  const loadAll = useCallback(async () => {
    if (!user) return;
    setBusy(true);
    try {
      if (canDispatch) {
        const [nRes, mRes, tRes] = await Promise.all([
          apiRequest<{ success: boolean; data: TeacherNoticeItem[] }>("/admin/notices"),
          apiRequest<{ success: boolean; data: BootstrapData }>("/meta/bootstrap"),
          apiRequest<{ success: boolean; data: NoticeTemplateItem[] }>("/admin/notice-templates"),
        ]);
        setNotices(nRes.data || []);
        setMeta(mRes.data);
        setTemplates(tRes.data || []);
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

  async function handleNoticeLetterPdf(notice: TeacherNoticeItem) {
    try {
      await downloadFormalNoticePdf(
        notice.id,
        notice.reference_no || notice.faculty?.faculty_code || String(notice.id)
      );
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to download Official Notice PDF.",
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

  async function handleArchiveTemplate(tpl: NoticeTemplateItem) {
    if (archiveBusyId !== null) return;
    setArchiveBusyId(tpl.id);
    try {
      const res = await apiRequest<{ success: boolean; message?: string }>(
        `/admin/notice-templates/${tpl.id}/archive`,
        { method: "POST" }
      );
      setBanner({ type: "ok", text: res.message || "Template archived." });
      await loadAll();
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof Error ? err.message : "Unable to archive template.",
      });
    } finally {
      setArchiveBusyId(null);
    }
  }

  async function handleImportDocxTemplate(e: React.ChangeEvent<HTMLInputElement>) {
    const file = e.target.files?.[0];
    e.target.value = "";
    if (!file || importingDocx) return;

    setImportingDocx(true);
    setBanner(null);
    try {
      const res = await importDocxNoticeTemplate(file, true);
      setBanner({
        type: "ok",
        text: res.message || "Imported .docx notice and saved to selectable templates.",
      });
      setActiveTab("templates");
      await loadAll();
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof Error ? err.message : "Unable to import .docx file.",
      });
    } finally {
      setImportingDocx(false);
    }
  }

  if (loading || !user) {
    return <LoadingState label="Loading Notices & PDFs..." />;
  }

  return (
    <AppShell
      user={user}
      title={canDispatch ? "Formal Notices, Templates & PDF Center" : "My Notices & PDF Reports"}
      subtitle={
        canDispatch
          ? "Edit official PCP formats, save custom templates, preview A4 PDF & dispatch via Email + Push"
          : "View official notices, download letterhead PDFs, and acknowledge communications"
      }
      headerActions={
        <div className="flex items-center gap-1.5 w-full sm:w-auto">
          <input
            type="date"
            max={!canDispatch ? todayIst : undefined}
            value={date}
            onChange={(e) =>
              setDate(canDispatch ? e.target.value : clampMaxDateYmd(e.target.value, todayIst))
            }
            className="flex-1 sm:flex-none sm:w-auto px-2.5 py-1.5 text-xs border border-slate-200 rounded-[4px] bg-white tabular-nums"
          />
          {canDispatch ? (
            <button
              type="button"
              onClick={() => {
                setStudioTemplateId(null);
                setStudioOpen(true);
              }}
              className="inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold whitespace-nowrap btn-tactile"
            >
              <Plus className="w-3.5 h-3.5" />
              Compose Custom Notice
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

        {canDispatch && (
          <div className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 pb-2">
            <div className="flex flex-wrap items-center gap-1.5">
              <button
                type="button"
                onClick={() => setActiveTab("notices")}
                className={`px-3 py-1.5 rounded-[4px] text-xs font-semibold border btn-tactile ${
                  activeTab === "notices"
                    ? "bg-[#010440] text-white border-[#010440]"
                    : "bg-white text-[#010440] border-slate-200"
                }`}
              >
                Issued Notices ({notices.length})
              </button>
              <button
                type="button"
                onClick={() => setActiveTab("templates")}
                className={`inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] text-xs font-semibold border btn-tactile ${
                  activeTab === "templates"
                    ? "bg-[#010440] text-white border-[#010440]"
                    : "bg-white text-[#010440] border-slate-200"
                }`}
              >
                <BookmarkCheck className="w-3.5 h-3.5" />
                Saved Formats &amp; Templates ({templates.length})
              </button>
            </div>
            <div className="flex items-center gap-1.5">
              <input
                ref={docxInputRef}
                type="file"
                accept=".docx"
                onChange={(e) => void handleImportDocxTemplate(e)}
                className="hidden"
              />
              <button
                type="button"
                disabled={importingDocx}
                onClick={() => docxInputRef.current?.click()}
                className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] border border-[#3B4FBF]/40 bg-[#EEF2FF] hover:bg-[#3B4FBF] hover:text-white text-[#010440] text-xs font-semibold btn-tactile disabled:opacity-60"
              >
                <Upload className="w-3.5 h-3.5" />
                {importingDocx ? "Importing .docx..." : "Import .docx as Saved Template"}
              </button>
            </div>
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

        {canDispatch && activeTab === "templates" ? (
          <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
            {templates.map((tpl) => (
              <div key={tpl.id} className="card-clean rounded-md p-4 bg-white space-y-2.5">
                <div className="flex flex-wrap items-start justify-between gap-2">
                  <div className="min-w-0">
                    <div className="flex flex-wrap items-center gap-1.5 mb-1">
                      <span
                        className={`px-2 py-0.5 rounded-[4px] text-[10px] font-bold border ${
                          tpl.is_system
                            ? "bg-[#EEF2FF] border-[#3B4FBF]/30 text-[#3B4FBF]"
                            : "bg-[#F3F5E4] border-[#99A637]/60 text-[#010440]"
                        }`}
                      >
                        {tpl.is_system ? "PCP Standard" : "Saved Custom"}
                      </span>
                      <span className="px-2 py-0.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200 text-[10px] font-semibold text-[#010440]">
                        {tpl.custom_type_label || tpl.category} · {tpl.severity}
                      </span>
                      {tpl.campus?.code && (
                        <span className="px-2 py-0.5 rounded-[4px] bg-slate-100 text-[10px] font-mono text-slate-600">
                          {tpl.campus.code}
                        </span>
                      )}
                    </div>
                    <h3 className="text-xs font-bold text-[#010440]">{tpl.name}</h3>
                    <div className="text-[11px] text-slate-500 truncate">
                      Subject: {tpl.default_subject}
                    </div>
                  </div>
                </div>

                <p className="text-[11px] text-slate-600 line-clamp-3 leading-relaxed">
                  {stripHtmlToText(tpl.body_html)}
                </p>

                <div className="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-slate-200/60">
                  <button
                    type="button"
                    onClick={() => {
                      setStudioTemplateId(tpl.id);
                      setStudioOpen(true);
                    }}
                    className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile"
                  >
                    <FilePenLine className="w-3.5 h-3.5" />
                    Use / Edit Format
                  </button>
                  {!tpl.is_system && (
                    <button
                      type="button"
                      disabled={archiveBusyId === tpl.id}
                      onClick={() => void handleArchiveTemplate(tpl)}
                      className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-[4px] border border-slate-200 hover:border-rose-300 text-rose-700 bg-white text-[11px] font-semibold"
                    >
                      <Archive className="w-3 h-3" />
                      {archiveBusyId === tpl.id ? "Archiving..." : "Archive"}
                    </button>
                  )}
                </div>
              </div>
            ))}
          </div>
        ) : busy && notices.length === 0 ? (
          <LoadingState label="Loading notices..." compact />
        ) : notices.length === 0 ? (
          <div className="card-clean rounded-md p-8 text-center text-xs text-slate-500">
            No official notices or complaints recorded yet.
          </div>
        ) : (
          <div className="space-y-3">
            {notices.map((n) => (
              <div key={n.id} className="card-clean rounded-md p-4 bg-white space-y-2.5">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <div className="flex flex-wrap items-center gap-1.5">
                    {n.faculty?.faculty_code && (
                      <span className="font-mono text-xs font-bold px-2 py-0.5 rounded-[4px] bg-[#010440] text-white">
                        {n.faculty.faculty_code}
                      </span>
                    )}
                    {n.reference_no && (
                      <span className="font-mono text-[10px] font-semibold px-2 py-0.5 rounded-[4px] bg-[#EEF2FF] border border-[#3B4FBF]/25 text-[#010440]">
                        {n.reference_no}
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
                      {n.custom_type_label || n.category} · {n.severity}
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
                {n.salutation && (
                  <div className="text-xs font-semibold text-[#010440]">{n.salutation}</div>
                )}

                <SafeNoticeHtml html={n.body_html} fallbackText={n.message} />

                {n.structured_table_json &&
                  n.structured_table_json.columns?.length > 0 &&
                  n.structured_table_json.rows?.length > 0 && (
                    <div className="overflow-x-auto ocs-scroll border border-slate-200 rounded-[4px]">
                      <table className="w-full text-[11px] text-left border-collapse">
                        <thead>
                          <tr className="bg-[#010440] text-white">
                            {n.structured_table_json.columns.map((col, idx) => (
                              <th key={idx} className="px-2.5 py-1.5 border border-[#010440]">
                                {col}
                              </th>
                            ))}
                          </tr>
                        </thead>
                        <tbody>
                          {n.structured_table_json.rows.map((row, ri) => (
                            <tr key={ri} className="border-t border-slate-200">
                              {row.map((cell, ci) => (
                                <td key={ci} className="px-2.5 py-1.5 border-r border-slate-200 last:border-r-0">
                                  {cell}
                                </td>
                              ))}
                            </tr>
                          ))}
                        </tbody>
                      </table>
                    </div>
                  )}

                {(n.action_required || n.reply_due_date) && (
                  <div className="px-3 py-2 rounded-[4px] bg-amber-50 border border-amber-200 text-[11px] text-amber-950">
                    <strong>Action Required:</strong> {n.action_required || "Review & acknowledge."}
                    {n.reply_due_date ? ` · Due: ${n.reply_due_date}` : ""}
                  </div>
                )}

                <div className="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-slate-200/50 text-[11px] text-slate-500">
                  <span>
                    Signatory: {n.signatory_line || n.issuer?.name || n.issuer_name || "Academic Head"}
                    {n.faculty?.name ? ` · Recipient: ${n.faculty.name}` : ""}
                    {n.cc_line ? ` · CC: ${n.cc_line}` : ""}
                  </span>

                  <div className="flex flex-wrap items-center gap-2">
                    <button
                      type="button"
                      onClick={() => void handleNoticeLetterPdf(n)}
                      className="inline-flex items-center gap-1 px-2.5 py-1 rounded-[4px] border border-[#3B4FBF]/35 bg-[#EEF2FF] hover:bg-[#3B4FBF] hover:text-white text-[#010440] font-semibold btn-tactile"
                    >
                      <FileText className="w-3 h-3" />
                      Notice PDF
                    </button>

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
                      <Download className="w-3 h-3" />
                      DPR Report PDF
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

      {canDispatch && (
        <NoticeStudioDrawer
          open={studioOpen}
          onClose={() => setStudioOpen(false)}
          meta={meta}
          user={user}
          defaultDate={date}
          initialTemplateId={studioTemplateId}
          onIssued={async (msg) => {
            setBanner({ type: "ok", text: msg });
            await loadAll();
          }}
          onTemplatesChanged={loadAll}
        />
      )}
    </AppShell>
  );
}
