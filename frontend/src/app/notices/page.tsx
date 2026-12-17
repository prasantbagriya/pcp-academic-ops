"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import {
  Archive,
  BookmarkCheck,
  CheckCircle2,
  Clock,
  Download,
  FilePenLine,
  FileText,
  MessageSquareWarning,
  Phone,
  Plus,
  ShieldAlert,
  Upload,
} from "lucide-react";
import { AppShell } from "@/components/AppShell";
import { LoadingState } from "@/components/LoadingState";
import { stripHtmlToText } from "@/components/NoticeRichEditor";
import { NoticeStudioDrawer } from "@/components/NoticeStudioDrawer";
import { TeacherNoticeInbox } from "@/components/TeacherNoticeInbox";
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
    permissions: ["notices_self", "notices_dispatch", "resolutions_approval"],
  });

  const canDispatch = userHasPermission(user, "notices_dispatch");
  const canReviewObjections = Boolean(
    user?.is_super_admin || user?.role === "ADMIN_HEAD" || userHasPermission(user, "resolutions_approval")
  );
  const canAdminView = canDispatch || canReviewObjections;
  const isTeacher = user?.role === "TEACHER";
  const todayIst = getTodayIstYmd();

  const [date, setDate] = useState(() => getTodayIstYmd());
  const [activeTab, setActiveTab] = useState<"notices" | "objections" | "rejected" | "templates">("notices");
  const [notices, setNotices] = useState<TeacherNoticeItem[]>([]);
  const [rejectedNotices, setRejectedNotices] = useState<TeacherNoticeItem[]>([]);
  const [pendingObjectionsCount, setPendingObjectionsCount] = useState(0);
  const [rejectedCount, setRejectedCount] = useState(0);
  const [templates, setTemplates] = useState<NoticeTemplateItem[]>([]);
  const [meta, setMeta] = useState<BootstrapData | null>(null);
  const [busy, setBusy] = useState(true);
  const [banner, setBanner] = useState<{ type: "ok" | "err"; text: string } | null>(null);

  // Notice Studio Drawer state
  const docxInputRef = useRef<HTMLInputElement | null>(null);
  const [importingDocx, setImportingDocx] = useState(false);
  const [studioOpen, setStudioOpen] = useState(false);
  const [studioTemplateId, setStudioTemplateId] = useState<number | null>(null);
  const [archiveBusyId, setArchiveBusyId] = useState<number | null>(null);

  // AH Objection Review inline state
  const [reviewingId, setReviewingId] = useState<number | null>(null);
  const [reviewNote, setReviewNote] = useState("");
  const [reviewBusyId, setReviewBusyId] = useState<number | null>(null);

  const loadAll = useCallback(async () => {
    if (!user) return;
    setBusy(true);
    try {
      if (canAdminView) {
        const requests: [
          Promise<{
            success: boolean;
            pending_objections_count?: number;
            rejected_count?: number;
            data: TeacherNoticeItem[];
          }>,
          Promise<{ success: boolean; data: TeacherNoticeItem[] }>,
          Promise<{ success: boolean; data: BootstrapData }> | null,
          Promise<{ success: boolean; data: NoticeTemplateItem[] }> | null,
        ] = [
          apiRequest<{
            success: boolean;
            pending_objections_count?: number;
            rejected_count?: number;
            data: TeacherNoticeItem[];
          }>("/admin/notices"),
          apiRequest<{ success: boolean; data: TeacherNoticeItem[] }>(
            "/admin/notices?reply_status=NOTICE_REJECTED"
          ),
          canDispatch ? apiRequest<{ success: boolean; data: BootstrapData }>("/meta/bootstrap") : null,
          canDispatch
            ? apiRequest<{ success: boolean; data: NoticeTemplateItem[] }>("/admin/notice-templates")
            : null,
        ];
        const [nRes, rejRes, mRes, tRes] = await Promise.all([
          requests[0],
          requests[1],
          requests[2] || Promise.resolve(null),
          requests[3] || Promise.resolve(null),
        ]);
        const loaded = nRes.data || [];
        setNotices(loaded);
        setRejectedNotices(rejRes.data || []);
        setPendingObjectionsCount(
          typeof nRes.pending_objections_count === "number"
            ? nRes.pending_objections_count
            : loaded.filter((x) => x.reply_status === "OBJECTION_PENDING").length
        );
        setRejectedCount(
          typeof nRes.rejected_count === "number"
            ? nRes.rejected_count
            : (rejRes.data || []).length
        );
        if (mRes) setMeta(mRes.data);
        if (tRes) setTemplates(tRes.data || []);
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
  }, [user, canAdminView, canDispatch]);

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

  async function handleReviewNoticeReply(
    noticeId: number,
    decision: "APPROVE_NOTICE" | "REJECT_NOTICE"
  ) {
    if (reviewBusyId !== null) return;
    if (reviewNote.trim().length < 3) {
      setBanner({
        type: "err",
        text: "Enter at least 3 characters of Academic Head review remarks.",
      });
      return;
    }
    setReviewBusyId(noticeId);
    setBanner(null);
    try {
      const res = await apiRequest<{ success: boolean; message?: string }>(
        `/admin/notices/${noticeId}/review-reply`,
        {
          method: "POST",
          body: JSON.stringify({
            decision,
            ah_review_note: reviewNote.trim(),
          }),
        }
      );
      setReviewingId(null);
      setReviewNote("");
      setBanner({
        type: "ok",
        text: res.message || "Notice decision saved cleanly.",
      });
      await loadAll();
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof Error ? err.message : "Unable to submit notice decision.",
      });
    } finally {
      setReviewBusyId(null);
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

  const displayedNotices =
    activeTab === "objections"
      ? notices.filter((n) => n.reply_status === "OBJECTION_PENDING")
      : activeTab === "rejected"
        ? rejectedNotices
        : notices;

  return (
    <AppShell
      user={user}
      title={canAdminView ? "Formal Notices, Templates & Objection Review" : "My Notices & PDF Reports"}
      subtitle={
        canAdminView
          ? "Wing-scoped official notices, Academic Head Approve/Reject decisions, templates & A4 PDFs"
          : "View official notices, download letterhead PDFs, acknowledge, or submit an objection within the reply timeline"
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

        {canAdminView && (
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
                Active &amp; Approved Notices ({notices.length})
              </button>
              <button
                type="button"
                onClick={() => setActiveTab("objections")}
                className={`inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] text-xs font-semibold border btn-tactile ${
                  activeTab === "objections"
                    ? "bg-[#010440] text-white border-[#010440]"
                    : pendingObjectionsCount > 0
                      ? "bg-amber-50 text-amber-950 border-amber-300"
                      : "bg-white text-[#010440] border-slate-200"
                }`}
              >
                <MessageSquareWarning className="w-3.5 h-3.5" />
                Pending Objections ({pendingObjectionsCount})
              </button>
              <button
                type="button"
                onClick={() => setActiveTab("rejected")}
                className={`inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] text-xs font-semibold border btn-tactile ${
                  activeTab === "rejected"
                    ? "bg-[#010440] text-white border-[#010440]"
                    : "bg-white text-slate-600 border-slate-200"
                }`}
              >
                <ShieldAlert className="w-3.5 h-3.5" />
                Rejected / Removed ({rejectedCount})
              </button>
              {canDispatch && (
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
              )}
            </div>
            {canDispatch && (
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
            )}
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
                      {tpl.penalty_rule && tpl.apply_fault_points !== false && (
                        <span className="px-2 py-0.5 rounded-[4px] bg-rose-50 border border-rose-200 text-[10px] font-mono font-bold text-rose-800">
                          +{tpl.penalty_rule.default_points}pt · {tpl.penalty_rule.code}
                        </span>
                      )}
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
        ) : !canAdminView ? (
          <TeacherNoticeInbox
            externalNotices={notices}
            loading={busy}
            facultyCodeFallback={user.faculty?.faculty_code || "FACULTY"}
            onChanged={loadAll}
          />
        ) : busy && notices.length === 0 ? (
          <LoadingState label="Loading notices..." compact />
        ) : displayedNotices.length === 0 ? (
          <div className="card-clean rounded-md p-8 text-center text-xs text-slate-500">
            {activeTab === "objections"
              ? "No teacher notice objections are currently pending Academic Head review."
              : activeTab === "rejected"
                ? "No notices have been rejected or removed from teacher profiles."
                : "No active official notices or complaints recorded yet."}
          </div>
        ) : (
          <div className="space-y-3">
            {displayedNotices.map((n) => {
              const wingCode = n.campus?.code || n.faculty?.home_campus?.code || "PCP";
              const isReviewOpen = reviewingId === n.id;

              return (
                <div key={n.id} className="card-clean rounded-md p-4 bg-white space-y-2.5">
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="flex flex-wrap items-center gap-1.5">
                      <span className="font-mono text-[10px] font-bold px-2 py-0.5 rounded-[4px] bg-[#EEF2FF] border border-[#3B4FBF]/30 text-[#3B4FBF]">
                        {wingCode}
                      </span>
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

                    <div className="flex flex-wrap items-center gap-1.5 text-[10px] font-mono">
                      <span
                        className={`px-2 py-0.5 rounded-[4px] border font-sans font-bold ${
                          n.reply_status === "OBJECTION_PENDING"
                            ? "bg-amber-50 border-amber-300 text-amber-950"
                            : n.reply_status === "NOTICE_REJECTED" || n.reply_status === "OBJECTION_APPROVED"
                              ? "bg-rose-50 border-rose-300 text-rose-900"
                              : n.reply_status === "NOTICE_APPROVED" || n.reply_status === "OBJECTION_REJECTED"
                                ? "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                                : "bg-[#EEF2FF] border-[#3B4FBF]/30 text-[#010440]"
                        }`}
                      >
                        {n.final_validity_label || "Issued"}
                      </span>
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
                                  <td
                                    key={ci}
                                    className="px-2.5 py-1.5 border-r border-slate-200 last:border-r-0"
                                  >
                                    {cell}
                                  </td>
                                ))}
                              </tr>
                            ))}
                          </tbody>
                        </table>
                      </div>
                    )}

                  {(n.fault_total_points ?? 0) > 0 && (
                    <div className="px-3 py-2 rounded-[4px] bg-rose-50 border border-rose-200 text-[11px] text-rose-900 flex flex-wrap items-center justify-between gap-2">
                      <div>
                        <strong>Linked Fault Point:</strong>{" "}
                        {n.fault_rule_name || n.fault_rule_code || "Discipline Fault"} —{" "}
                        <span className="font-mono font-bold">+{n.fault_total_points} pt</span>{" "}
                        <span className="text-rose-700">
                          {n.fault_rule_code?.startsWith("PAPER_CORRECTION")
                            ? `(${n.fault_quantity || 1} correction${(n.fault_quantity || 1) === 1 ? "" : "s"} · PDF Tier)`
                            : `(${n.fault_quantity || 1} × ${n.fault_points_per_unit || n.fault_total_points} pt)`}
                        </span>
                      </div>
                      <span className="px-2 py-0.5 rounded-[4px] bg-white border border-rose-300 font-mono text-[10px] font-bold">
                        {n.linked_fault_status === "ACTIVE"
                          ? "ACTIVE IN LEDGER"
                          : n.linked_fault_status === "REJECTED"
                            ? "REMOVED"
                            : "PENDING APPROVAL / TIMELINE"}
                      </span>
                    </div>
                  )}

                  {(n.action_required || n.effective_reply_deadline_slash) && (
                    <div className="px-3 py-2 rounded-[4px] bg-amber-50 border border-amber-200 text-[11px] text-amber-950 space-y-0.5">
                      {n.action_required && (
                        <div>
                          <strong>Action Required:</strong> {n.action_required}
                        </div>
                      )}
                      {n.effective_reply_deadline_slash && (
                        <div className="flex items-center gap-1.5">
                          <Clock className="w-3 h-3 shrink-0" />
                          <span>
                            <strong>Reply Timeline:</strong> Due {n.effective_reply_deadline_slash} (stays Approved in profile &amp; reports if no objection arrives).
                          </span>
                        </div>
                      )}
                    </div>
                  )}

                  {n.teacher_reply_text && (
                    <div className="px-3 py-2 rounded-[4px] bg-[#EEF2FF] border border-[#3B4FBF]/30 text-[11px] text-[#010440]">
                      <div className="font-bold flex items-center gap-1.5">
                        <MessageSquareWarning className="w-3.5 h-3.5 text-[#3B4FBF]" />
                        <span>
                          Teacher Objection / Reply ({n.faculty?.faculty_code || "TEACHER"} ·{" "}
                          {n.faculty?.name || "Faculty"})
                        </span>
                      </div>
                      <p className="mt-1 whitespace-pre-wrap">{n.teacher_reply_text}</p>
                    </div>
                  )}

                  {n.ah_review_note && (
                    <div
                      className={`px-3 py-2 rounded-[4px] border text-[11px] ${
                        n.reply_status === "NOTICE_APPROVED" || n.reply_status === "OBJECTION_REJECTED"
                          ? "bg-[#99A637]/15 border-[#99A637] text-[#010440]"
                          : "bg-rose-50 border-rose-200 text-rose-900"
                      }`}
                    >
                      <div className="font-bold flex items-center gap-1.5">
                        {n.reply_status === "NOTICE_APPROVED" || n.reply_status === "OBJECTION_REJECTED" ? (
                          <CheckCircle2 className="w-3.5 h-3.5 text-[#5D6B12]" />
                        ) : (
                          <ShieldAlert className="w-3.5 h-3.5 text-rose-700" />
                        )}
                        <span>
                          Academic Head Decision ({n.ah_reviewer_name || "Academic Head"}):{" "}
                          {n.reply_status === "NOTICE_APPROVED" || n.reply_status === "OBJECTION_REJECTED"
                            ? "NOTICE APPROVED — STAYS ACTIVE IN PROFILE & REPORTS"
                            : "NOTICE REJECTED & REMOVED FROM PROFILE & REPORTS"}
                        </span>
                      </div>
                      <p className="mt-1 whitespace-pre-wrap">{n.ah_review_note}</p>
                    </div>
                  )}

                  {canReviewObjections && n.reply_status === "OBJECTION_PENDING" && isReviewOpen && (
                    <div className="p-3 rounded-[4px] bg-[#F6F8FA] border border-[#3B4FBF]/40 space-y-2">
                      <label className="block space-y-1">
                        <span className="text-[11px] font-bold text-[#010440]">
                          Academic Head Review Remarks ({wingCode} Wing) *
                        </span>
                        <textarea
                          rows={2}
                          value={reviewNote}
                          onChange={(e) => setReviewNote(e.target.value)}
                          placeholder="Explain why this notice stands approved or is rejected & removed from the teacher's profile & reports..."
                          className="w-full px-2.5 py-1.5 rounded-[4px] border border-slate-200 bg-white text-xs text-[#010440]"
                        />
                      </label>
                      <div className="flex flex-wrap items-center justify-end gap-2">
                        <button
                          type="button"
                          onClick={() => {
                            setReviewingId(null);
                            setReviewNote("");
                          }}
                          className="px-3 py-1.5 rounded-[4px] border border-slate-200 bg-white text-[#010440] text-xs font-semibold"
                        >
                          Cancel
                        </button>
                        <button
                          type="button"
                          disabled={reviewBusyId === n.id}
                          onClick={() => void handleReviewNoticeReply(n.id, "REJECT_NOTICE")}
                          className="px-3 py-1.5 rounded-[4px] bg-rose-600 hover:bg-rose-700 text-white text-xs font-semibold btn-tactile disabled:opacity-60"
                        >
                          Reject Notice (Remove from Profile &amp; Report)
                        </button>
                        <button
                          type="button"
                          disabled={reviewBusyId === n.id}
                          onClick={() => void handleReviewNoticeReply(n.id, "APPROVE_NOTICE")}
                          className="px-3 py-1.5 rounded-[4px] bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile disabled:opacity-60"
                        >
                          Approve Notice (Keep in Profile &amp; Report)
                        </button>
                      </div>
                    </div>
                  )}

                  <div className="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-slate-200/50 text-[11px] text-slate-500">
                    <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                      <span>
                        Signatory: {n.signatory_line || n.issuer?.name || n.issuer_name || "Academic Head"}
                        {n.faculty?.name ? ` · Recipient: ${n.faculty.name}` : ""}
                        {n.cc_line ? ` · CC: ${n.cc_line}` : ""}
                      </span>
                      {(n.ah_contact_name || n.ah_contact_phone) && (
                        <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200 text-[#010440] font-semibold">
                          <Phone className="w-3 h-3 text-[#3B4FBF]" />
                          AH ({wingCode}): {n.ah_contact_name || "Academic Head"}
                          {n.ah_contact_phone ? ` · ${n.ah_contact_phone}` : ""}
                        </span>
                      )}
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                      {canReviewObjections && n.reply_status === "OBJECTION_PENDING" && (
                        <button
                          type="button"
                          onClick={() => {
                            setReviewingId(isReviewOpen ? null : n.id);
                            setReviewNote("");
                          }}
                          className="inline-flex items-center gap-1 px-2.5 py-1 rounded-[4px] bg-amber-100 hover:bg-amber-200 border border-amber-300 text-amber-950 font-bold btn-tactile"
                        >
                          <MessageSquareWarning className="w-3 h-3" />
                          {isReviewOpen ? "Close Review" : "Review Objection"}
                        </button>
                      )}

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
                            canAdminView ? n.faculty_id : undefined
                          )
                        }
                        className="inline-flex items-center gap-1 px-2.5 py-1 rounded-[4px] border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-[#010440] font-semibold btn-tactile"
                      >
                        <Download className="w-3 h-3" />
                        DPR Report PDF
                      </button>
                    </div>
                  </div>
                </div>
              );
            })}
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
