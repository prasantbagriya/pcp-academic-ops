"use client";

import dynamic from "next/dynamic";
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import {
  Archive,
  BookmarkCheck,
  Download,
  FilePenLine,
  MessageSquareWarning,
  Plus,
  Search,
  ShieldAlert,
  Upload,
  X,
} from "lucide-react";
import { AppShell } from "@/components/AppShell";
import { InfoHint } from "@/components/InfoHint";
import { LoadingState } from "@/components/LoadingState";
import { NoticeCompactCard, NoticeDetailDrawer } from "@/components/NoticeDetailDrawer";
import { stripHtmlToText } from "@/components/NoticeRichEditor";
import { StaffNoticeInbox, staffNoticeToDisplayItem } from "@/components/StaffNoticeInbox";
const NoticeStudioDrawer = dynamic(
  () => import("@/components/NoticeStudioDrawer").then((m) => m.NoticeStudioDrawer),
  { ssr: false }
);
import type { QuestionPaperNoticePrefill } from "@/components/NoticeStudioDrawer";
import { TeacherNoticeInbox } from "@/components/TeacherNoticeInbox";
import {
  apiRequest,
  downloadFormalNoticePdf,
  downloadStaffNoticePdf,
  downloadTeacherReportPdf,
  importDocxNoticeTemplate,
} from "@/lib/api";
import { clampMaxDateYmd, getTodayIstYmd } from "@/lib/dateIst";
import { userHasPermission, useAuthGuard } from "@/lib/useAuthGuard";
import type {
  BootstrapData,
  NoticeTargetRole,
  NoticeTemplateItem,
  StaffNoticeItem,
  TeacherNoticeItem,
} from "@/lib/types";

const TEMPLATE_ROLE_FILTERS: Array<{ id: "ALL" | NoticeTargetRole; label: string }> = [
  { id: "ALL", label: "All Roles" },
  { id: "TEACHER", label: "Teachers" },
  { id: "FLOOR_INCHARGE", label: "Floor Incharge" },
  { id: "BUILDING_INCHARGE", label: "Building Incharge" },
  { id: "SCHEDULER", label: "OCS Scheduler" },
  { id: "QA_MANAGER", label: "Q & A Manager" },
];

export default function NoticesPage() {
  const { user, loading } = useAuthGuard({
    permissions: [
      "notices_self",
      "notices_dispatch",
      "resolutions_approval",
      "floor_manager",
      "building_incharge",
      "ocs_scheduler",
    ],
  });

  const canDispatch = userHasPermission(user, "notices_dispatch");
  const canReviewObjections = Boolean(
    user?.is_super_admin || user?.role === "ADMIN_HEAD" || userHasPermission(user, "resolutions_approval")
  );
  const canAdminView = canDispatch || canReviewObjections;
  const isTeacher = user?.role === "TEACHER";
  const isStaffOnlyRecipient =
    !canAdminView &&
    (user?.role === "FLOOR_INCHARGE" ||
      user?.role === "BUILDING_INCHARGE" ||
      user?.role === "SCHEDULER");
  const todayIst = getTodayIstYmd();

  const [date, setDate] = useState(() => getTodayIstYmd());
  const [adminScope, setAdminScope] = useState<"TEACHER" | "STAFF">("TEACHER");
  const [activeTab, setActiveTab] = useState<"notices" | "objections" | "rejected" | "templates">("notices");
  const [templateRoleFilter, setTemplateRoleFilter] = useState<"ALL" | NoticeTargetRole>("ALL");
  const [searchQuery, setSearchQuery] = useState("");
  const [notices, setNotices] = useState<TeacherNoticeItem[]>([]);
  const [rejectedNotices, setRejectedNotices] = useState<TeacherNoticeItem[]>([]);
  const [staffNotices, setStaffNotices] = useState<StaffNoticeItem[]>([]);
  const [rejectedStaffNotices, setRejectedStaffNotices] = useState<StaffNoticeItem[]>([]);
  const [pendingObjectionsCount, setPendingObjectionsCount] = useState(0);
  const [rejectedCount, setRejectedCount] = useState(0);
  const [pendingStaffObjectionsCount, setPendingStaffObjectionsCount] = useState(0);
  const [rejectedStaffCount, setRejectedStaffCount] = useState(0);
  const [templates, setTemplates] = useState<NoticeTemplateItem[]>([]);
  const [meta, setMeta] = useState<BootstrapData | null>(null);
  const [busy, setBusy] = useState(true);
  const [banner, setBanner] = useState<{ type: "ok" | "err"; text: string } | null>(null);

  // Notice Studio Drawer state
  const docxInputRef = useRef<HTMLInputElement | null>(null);
  const [importingDocx, setImportingDocx] = useState(false);
  const [studioOpen, setStudioOpen] = useState(false);
  const [studioTemplateId, setStudioTemplateId] = useState<number | null>(null);
  const [studioTargetRole, setStudioTargetRole] = useState<NoticeTargetRole>("TEACHER");
  const [studioFacultyId, setStudioFacultyId] = useState<number | null>(null);
  const [studioStaffUserId, setStudioStaffUserId] = useState<number | null>(null);
  const [studioPaperPrefill, setStudioPaperPrefill] = useState<QuestionPaperNoticePrefill | null>(null);
  const [archiveBusyId, setArchiveBusyId] = useState<number | null>(null);

  useEffect(() => {
    if (typeof window === "undefined" || !canDispatch) return;
    const sp = new URLSearchParams(window.location.search);
    if (sp.get("compose") === "1") {
      const fid = Number(sp.get("faculty_id") || 0);
      const suid = Number(sp.get("recipient_user_id") || 0);
      const rParam = (sp.get("role") || "").toUpperCase();
      const taskId = Number(sp.get("task_id") || 0);
      const templateSlug = sp.get("template_slug") || undefined;
      const penaltyRuleCode = sp.get("penalty_rule_code") || undefined;
      const rawNoticeScope = (sp.get("paper_notice_scope") || "").toUpperCase();
      const paperNoticeScope: QuestionPaperNoticePrefill["paperNoticeScope"] =
        rawNoticeScope === "CORRECTION" || rawNoticeScope === "DELAY"
          ? rawNoticeScope
          : undefined;
      const noticeTitle = sp.get("notice_title") || undefined;
      const paperTitle = sp.get("paper_title") || undefined;
      const paperBatch = sp.get("batch_label") || undefined;
      const rawCorrCount = Number(sp.get("correction_count") || 0);
      const correctionCount = Number.isFinite(rawCorrCount) && rawCorrCount > 0 ? Math.min(100, Math.round(rawCorrCount)) : undefined;
      const correctionNote = sp.get("correction_note") || undefined;
      const rawLoggedPts = sp.get("already_logged_penalty_points");
      const alreadyLoggedPenaltyPoints =
        rawLoggedPts !== null && rawLoggedPts !== "" && Number.isFinite(Number(rawLoggedPts))
          ? Number(rawLoggedPts)
          : null;
      const rawCat = (sp.get("paper_category") || "").toUpperCase();
      const paperCategory: QuestionPaperNoticePrefill["category"] | undefined =
        rawCat === "NOTICE" || rawCat === "COMPLAINT" || rawCat === "COMPLIANCE_WARNING" || rawCat === "CUSTOM"
          ? rawCat
          : undefined;
      const rawSev = (sp.get("paper_severity") || "").toUpperCase();
      const paperSeverity: QuestionPaperNoticePrefill["severity"] | undefined =
        rawSev === "INFO" || rawSev === "WARNING" || rawSev === "URGENT"
          ? rawSev
          : undefined;
      Promise.resolve().then(() => {
        if (
          rParam === "FLOOR_INCHARGE" ||
          rParam === "BUILDING_INCHARGE" ||
          rParam === "SCHEDULER" ||
          rParam === "QA_MANAGER"
        ) {
          setAdminScope("STAFF");
          setStudioTargetRole(rParam);
          if (suid > 0) setStudioStaffUserId(suid);
        } else if (fid > 0) {
          setStudioFacultyId(fid);
        }
        if (taskId > 0) {
          setStudioPaperPrefill({
            taskId,
            templateSlug,
            penaltyRuleCode,
            paperNoticeScope,
            batchLabel: paperBatch,
            title: noticeTitle,
            paperTitle: paperTitle || undefined,
            correctionCount,
            correctionNote,
            alreadyLoggedPenaltyPoints,
            category: paperCategory,
            severity: paperSeverity,
          });
        }
        setStudioOpen(true);
      });
    }
  }, [canDispatch]);

  // Admin Notice Detail Drawer & Objection Review state
  const [selectedNoticeId, setSelectedNoticeId] = useState<number | null>(null);
  const [reviewBusyId, setReviewBusyId] = useState<number | null>(null);

  const loadAll = useCallback(async () => {
    if (!user) return;
    setBusy(true);
    try {
      if (canAdminView) {
        const [nRes, rejRes, snRes, sRejRes, mRes, tRes] = await Promise.all([
          apiRequest<{
            success: boolean;
            pending_objections_count?: number;
            rejected_count?: number;
            data: TeacherNoticeItem[];
          }>("/admin/notices"),
          apiRequest<{ success: boolean; data: TeacherNoticeItem[] }>(
            "/admin/notices?reply_status=NOTICE_REJECTED"
          ),
          apiRequest<{
            success: boolean;
            pending_objections_count?: number;
            rejected_count?: number;
            data: StaffNoticeItem[];
          }>("/admin/staff-notices").catch(() => ({
            success: true,
            pending_objections_count: 0,
            rejected_count: 0,
            data: [] as StaffNoticeItem[],
          })),
          apiRequest<{ success: boolean; data: StaffNoticeItem[] }>(
            "/admin/staff-notices?reply_status=NOTICE_REJECTED"
          ).catch(() => ({ success: true, data: [] as StaffNoticeItem[] })),
          canDispatch ? apiRequest<{ success: boolean; data: BootstrapData }>("/meta/bootstrap") : Promise.resolve(null),
          canDispatch
            ? apiRequest<{ success: boolean; data: NoticeTemplateItem[] }>(
                "/admin/notice-templates?target_role=ALL"
              )
            : Promise.resolve(null),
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
        const loadedStaff = snRes.data || [];
        setStaffNotices(loadedStaff);
        setRejectedStaffNotices(sRejRes.data || []);
        setPendingStaffObjectionsCount(
          typeof snRes.pending_objections_count === "number"
            ? snRes.pending_objections_count
            : loadedStaff.filter((x) => x.reply_status === "OBJECTION_PENDING").length
        );
        setRejectedStaffCount(
          typeof snRes.rejected_count === "number"
            ? snRes.rejected_count
            : (sRejRes.data || []).length
        );
        if (mRes) setMeta(mRes.data);
        if (tRes) setTemplates(tRes.data || []);
      } else if (isTeacher) {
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
  }, [user, canAdminView, canDispatch, isTeacher]);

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

  const staffDisplayNotices = useMemo(
    () => staffNotices.map(staffNoticeToDisplayItem),
    [staffNotices]
  );
  const rejectedStaffDisplayNotices = useMemo(
    () => rejectedStaffNotices.map(staffNoticeToDisplayItem),
    [rejectedStaffNotices]
  );

  const selectedNotice = useMemo(() => {
    if (selectedNoticeId === null) return null;
    if (adminScope === "STAFF") {
      return (
        staffDisplayNotices.find((x) => x.id === selectedNoticeId) ||
        rejectedStaffDisplayNotices.find((x) => x.id === selectedNoticeId) ||
        null
      );
    }
    return (
      notices.find((x) => x.id === selectedNoticeId) ||
      rejectedNotices.find((x) => x.id === selectedNoticeId) ||
      null
    );
  }, [adminScope, notices, rejectedNotices, staffDisplayNotices, rejectedStaffDisplayNotices, selectedNoticeId]);

  const displayedNotices = useMemo(() => {
    const activeList = adminScope === "STAFF" ? staffDisplayNotices : notices;
    const rejList = adminScope === "STAFF" ? rejectedStaffDisplayNotices : rejectedNotices;
    const base =
      activeTab === "objections"
        ? activeList.filter((n) => n.reply_status === "OBJECTION_PENDING")
        : activeTab === "rejected"
          ? rejList
          : activeList;
    const q = searchQuery.trim().toLowerCase();
    if (!q) return base;
    return base.filter(
      (n) =>
        n.title.toLowerCase().includes(q) ||
        (n.reference_no || "").toLowerCase().includes(q) ||
        (n.faculty?.faculty_code || "").toLowerCase().includes(q) ||
        (n.faculty?.name || "").toLowerCase().includes(q) ||
        (n.custom_type_label || n.category || "").toLowerCase().includes(q) ||
        (n.campus?.code || "").toLowerCase().includes(q) ||
        (n.notice_date || "").toLowerCase().includes(q)
    );
  }, [adminScope, activeTab, notices, rejectedNotices, staffDisplayNotices, rejectedStaffDisplayNotices, searchQuery]);

  const filteredTemplates = useMemo(() => {
    if (templateRoleFilter === "ALL") return templates;
    return templates.filter((t) => (t.target_role || "TEACHER") === templateRoleFilter);
  }, [templates, templateRoleFilter]);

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
      if (adminScope === "STAFF") {
        await downloadStaffNoticePdf(notice.id, notice.reference_no || String(notice.id));
      } else {
        await downloadFormalNoticePdf(
          notice.id,
          notice.reference_no || notice.faculty?.faculty_code || String(notice.id)
        );
      }
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to download Official Notice PDF.",
      });
    }
  }

  async function handleReviewNoticeReply(
    noticeId: number,
    decision: "APPROVE_NOTICE" | "REJECT_NOTICE",
    reviewNote: string
  ): Promise<boolean> {
    if (reviewBusyId !== null) return false;
    if (reviewNote.trim().length < 3) {
      setBanner({
        type: "err",
        text: "Enter at least 3 characters of Academic Head review remarks.",
      });
      return false;
    }
    setReviewBusyId(noticeId);
    setBanner(null);
    try {
      const endpoint =
        adminScope === "STAFF"
          ? `/admin/staff-notices/${noticeId}/review-reply`
          : `/admin/notices/${noticeId}/review-reply`;
      const res = await apiRequest<{ success: boolean; message?: string }>(endpoint, {
        method: "POST",
        body: JSON.stringify(
          adminScope === "STAFF"
            ? { decision, review_note: reviewNote.trim() }
            : { decision, ah_review_note: reviewNote.trim() }
        ),
      });
      setBanner({
        type: "ok",
        text: res.message || "Notice decision saved.",
      });
      await loadAll();
      return true;
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof Error ? err.message : "Unable to submit notice decision.",
      });
      return false;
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
      const importRole =
        templateRoleFilter !== "ALL"
          ? templateRoleFilter
          : adminScope === "STAFF"
            ? "FLOOR_INCHARGE"
            : "TEACHER";
      const res = await importDocxNoticeTemplate(file, true, importRole);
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
      title={canAdminView ? "Formal Notices, Templates & Objection Review" : "My Notices & PDF Reports"}
      subtitle={
        canAdminView
          ? "Compact wing-scoped notice log — click any row to inspect the full letter, objection thread, and AH controls"
          : "View official notices, download letterhead PDFs, acknowledge via confirmation popup, or submit an objection within the reply timeline"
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
            className="flex-1 sm:flex-none sm:w-auto px-2.5 py-1.5 text-xs border border-slate-200 rounded-lg bg-white tabular-nums"
          />
          {canDispatch ? (
            <button
              type="button"
              onClick={() => {
                setStudioTemplateId(null);
                setStudioTargetRole(adminScope === "STAFF" ? "FLOOR_INCHARGE" : "TEACHER");
                setStudioOpen(true);
              }}
              className="inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold whitespace-nowrap btn-tactile"
            >
              <Plus className="w-3.5 h-3.5" />
              Compose Custom Notice
            </button>
          ) : (
            user.faculty && (
              <button
                type="button"
                onClick={() => void handlePdfDownload(date, user.faculty?.faculty_code || "REPORT")}
                className="inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-lg border-0 bg-[#99A637] hover:bg-[#88942e] text-[#010440] text-xs font-bold whitespace-nowrap btn-tactile"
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
            role={banner.type === "err" ? "alert" : "status"}
            className={`px-3.5 py-2.5 rounded-lg border text-xs font-semibold flex items-center justify-between gap-2 ${
              banner.type === "ok"
                ? "bg-[#99A637]/15 border-[#99A637]/50 text-[#010440]"
                : "bg-rose-50 border-rose-200 text-rose-800"
            }`}
          >
            <span>{banner.text}</span>
            <button type="button" aria-label="Dismiss banner" onClick={() => setBanner(null)}>
              <X className="w-3.5 h-3.5" />
            </button>
          </div>
        )}

        {canAdminView && (
          <div className="space-y-2.5 border-b border-slate-200 pb-2.5">
            {activeTab !== "templates" && (
              <div className="flex flex-wrap items-center gap-1.5">
                <button
                  type="button"
                  onClick={() => {
                    setAdminScope("TEACHER");
                    setSelectedNoticeId(null);
                  }}
                  className={`px-3 py-1.5 rounded-lg text-xs font-bold border btn-tactile ${
                    adminScope === "TEACHER"
                      ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                      : "bg-white text-[#010440] border-slate-200"
                  }`}
                >
                  Teachers ({notices.length})
                </button>
                <button
                  type="button"
                  onClick={() => {
                    setAdminScope("STAFF");
                    setSelectedNoticeId(null);
                  }}
                  className={`px-3 py-1.5 rounded-lg text-xs font-bold border btn-tactile ${
                    adminScope === "STAFF"
                      ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                      : "bg-white text-[#010440] border-slate-200"
                  }`}
                >
                  Staff: Floor / Building / OCS / Q&amp;A ({staffNotices.length})
                </button>
              </div>
            )}
            <div className="flex flex-wrap items-center justify-between gap-2">
            <div className="flex flex-wrap items-center gap-1.5">
              <button
                type="button"
                onClick={() => setActiveTab("notices")}
                className={`px-3 py-1.5 rounded-lg text-xs font-semibold border btn-tactile ${
                  activeTab === "notices"
                    ? "bg-[#3B4FBF]/[0.10] text-[#010440] border-[#3B4FBF]/35"
                    : "bg-white text-[#010440] border-slate-200"
                }`}
              >
                Active &amp; Approved ({adminScope === "STAFF" ? staffNotices.length : notices.length})
              </button>
              <button
                type="button"
                onClick={() => setActiveTab("objections")}
                className={`inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold border btn-tactile ${
                  activeTab === "objections"
                    ? "bg-[#3B4FBF]/[0.10] text-[#010440] border-[#3B4FBF]/35"
                    : (adminScope === "STAFF" ? pendingStaffObjectionsCount : pendingObjectionsCount) > 0
                      ? "bg-amber-50 text-amber-950 border-amber-300"
                      : "bg-white text-[#010440] border-slate-200"
                }`}
              >
                <MessageSquareWarning className="w-3.5 h-3.5" />
                Pending Objections ({adminScope === "STAFF" ? pendingStaffObjectionsCount : pendingObjectionsCount})
              </button>
              <button
                type="button"
                onClick={() => setActiveTab("rejected")}
                className={`inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold border btn-tactile ${
                  activeTab === "rejected"
                    ? "bg-[#3B4FBF]/[0.10] text-[#010440] border-[#3B4FBF]/35"
                    : "bg-white text-slate-700 border-slate-200"
                }`}
              >
                <ShieldAlert className="w-3.5 h-3.5" />
                Rejected / Removed ({adminScope === "STAFF" ? rejectedStaffCount : rejectedCount})
              </button>
              {canDispatch && (
                <button
                  type="button"
                  onClick={() => setActiveTab("templates")}
                  className={`inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold border btn-tactile ${
                    activeTab === "templates"
                      ? "bg-[#3B4FBF]/[0.10] text-[#010440] border-[#3B4FBF]/35"
                      : "bg-white text-[#010440] border-slate-200"
                  }`}
                >
                  <BookmarkCheck className="w-3.5 h-3.5" />
                  Saved Templates ({templates.length})
                </button>
              )}
            </div>

            <div className="flex flex-wrap items-center gap-1.5 w-full sm:w-auto">
              {activeTab !== "templates" && (
                <div className="relative flex-1 sm:flex-none sm:w-60">
                  <Search className="w-3.5 h-3.5 text-slate-500 absolute left-2.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                  <input
                    type="search"
                    value={searchQuery}
                    onChange={(e) => setSearchQuery(e.target.value)}
                    placeholder="Search faculty, Ref No, title..."
                    className="w-full pl-8 pr-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white text-[#010440] focus:outline-none"
                  />
                </div>
              )}
              {canDispatch && (
                <>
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
                    className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-[#3B4FBF]/40 bg-[#EEF2FF] hover:bg-[#3B4FBF] hover:text-white text-[#010440] text-xs font-semibold btn-tactile disabled:opacity-60 whitespace-nowrap"
                  >
                    <Upload className="w-3.5 h-3.5" />
                    {importingDocx ? "Importing..." : "Import .docx"}
                  </button>
                </>
              )}
            </div>
            </div>
          </div>
        )}

        {isTeacher && user.faculty && (
          <div className="card-clean rounded-xl p-3.5 sm:p-4 bg-white flex flex-col lg:flex-row lg:items-center lg:justify-between gap-3 overflow-hidden min-w-0">
            <div className="min-w-0 flex-1">
              <h2 className="text-sm font-bold text-[#010440] inline-flex items-center gap-1.5">
                Timetable &amp; Notices PDF
                <InfoHint
                  title="PDF Downloads"
                  text="Download a 1-page daily timetable, weekly grid with lunch windows, or full daily record & notices PDF (all A4 Portrait)."
                />
              </h2>
            </div>
            <div className="grid grid-cols-1 sm:grid-cols-3 lg:flex lg:flex-nowrap items-stretch lg:items-center gap-1.5 w-full lg:w-auto min-w-0">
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
                className="inline-flex items-center justify-center gap-1.5 px-3 py-2 rounded-lg border-0 bg-[#99A637] hover:bg-[#88942e] text-[#010440] text-xs font-bold whitespace-nowrap min-w-0 btn-tactile"
              >
                <Download className="w-3.5 h-3.5 shrink-0" />
                <span className="truncate">Day Timetable PDF</span>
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
                className="inline-flex items-center justify-center gap-1.5 px-3 py-2 rounded-lg border border-[#3B4FBF]/35 bg-[#EEF2FF] hover:bg-[#3B4FBF] hover:text-white text-[#010440] text-xs font-bold whitespace-nowrap min-w-0 btn-tactile"
              >
                <Download className="w-3.5 h-3.5 shrink-0" />
                <span className="truncate">Week Grid PDF</span>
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
                className="inline-flex items-center justify-center gap-1.5 px-3 py-2 rounded-lg border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-[#010440] text-xs font-semibold whitespace-nowrap min-w-0 btn-tactile"
              >
                <Download className="w-3.5 h-3.5 shrink-0" />
                <span className="truncate">Full Audit PDF</span>
              </button>
            </div>
          </div>
        )}

        {canDispatch && activeTab === "templates" ? (
          <div className="space-y-3">
            <div className="flex flex-wrap items-center gap-1.5">
              {TEMPLATE_ROLE_FILTERS.map((rf) => {
                const count =
                  rf.id === "ALL"
                    ? templates.length
                    : templates.filter((t) => (t.target_role || "TEACHER") === rf.id).length;
                return (
                  <button
                    key={rf.id}
                    type="button"
                    onClick={() => setTemplateRoleFilter(rf.id)}
                    className={`px-2.5 py-1 rounded-lg text-[11px] font-semibold border btn-tactile ${
                      templateRoleFilter === rf.id
                        ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                        : "bg-white text-[#010440] border-slate-200"
                    }`}
                  >
                    {rf.label} ({count})
                  </button>
                );
              })}
            </div>
            <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-3">
              {filteredTemplates.map((tpl) => (
                <div key={tpl.id} className="card-clean rounded-xl p-3.5 bg-white flex flex-col justify-between gap-2.5">
                  <div className="space-y-1.5 min-w-0">
                    <div className="flex flex-wrap items-center gap-1.5">
                      <span
                        className={`px-2 py-0.5 rounded-lg text-[10px] font-bold border ${
                          tpl.is_system
                            ? "bg-[#EEF2FF] border-[#3B4FBF]/30 text-[#3B4FBF]"
                            : "bg-[#F3F5E4] border-[#99A637]/60 text-[#010440]"
                        }`}
                      >
                        {tpl.is_system ? "PCP Standard" : "Saved Custom"}
                      </span>
                      <span className="px-2 py-0.5 rounded-lg bg-[#010440] text-white text-[10px] font-semibold">
                        {(tpl.target_role || "TEACHER").replace(/_/g, " ")}
                      </span>
                      <span className="px-2 py-0.5 rounded-lg bg-[#F6F8FA] border border-slate-200 text-[10px] font-semibold text-[#010440]">
                        {tpl.custom_type_label || tpl.category}
                      </span>
                      {tpl.penalty_rule && tpl.apply_fault_points !== false && (
                        <span className="px-2 py-0.5 rounded-lg bg-rose-50 border border-rose-200 text-[10px] font-mono font-bold text-rose-800">
                          +{tpl.penalty_rule.default_points}pt
                        </span>
                      )}
                      {tpl.campus?.code && (
                        <span className="px-2 py-0.5 rounded-lg bg-slate-100 text-[10px] font-mono text-slate-700">
                          {tpl.campus.code}
                        </span>
                      )}
                    </div>
                    <h3 className="text-xs font-bold text-[#010440] truncate">{tpl.name}</h3>
                    <div className="text-[11px] text-slate-600 truncate">
                      Subject: {tpl.default_subject}
                    </div>
                    <p className="text-[11px] text-slate-700 line-clamp-2 leading-relaxed">
                      {stripHtmlToText(tpl.body_html)}
                    </p>
                  </div>

                  <div className="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-slate-100">
                    <button
                      type="button"
                      onClick={() => {
                        setStudioTargetRole(tpl.target_role || "TEACHER");
                        setStudioTemplateId(tpl.id);
                        setStudioOpen(true);
                      }}
                      className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile"
                    >
                      <FilePenLine className="w-3.5 h-3.5" />
                      Use / Edit Format
                    </button>
                    {!tpl.is_system && (
                      <button
                        type="button"
                        disabled={archiveBusyId === tpl.id}
                        onClick={() => void handleArchiveTemplate(tpl)}
                        className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-slate-200 hover:border-rose-300 text-rose-700 bg-white text-[11px] font-semibold"
                      >
                        <Archive className="w-3 h-3" />
                        {archiveBusyId === tpl.id ? "Archiving..." : "Archive"}
                      </button>
                    )}
                  </div>
                </div>
              ))}
            </div>
          </div>
        ) : !canAdminView && isStaffOnlyRecipient ? (
          <StaffNoticeInbox currentUserId={user.id} />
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
          <div className="card-clean rounded-xl p-8 text-center text-xs text-slate-600">
            {searchQuery.trim()
              ? "No notices match your search query."
              : activeTab === "objections"
                ? "No teacher notice objections are currently pending Academic Head review."
                : activeTab === "rejected"
                  ? "No notices have been rejected or removed from teacher profiles."
                  : "No active official notices or complaints recorded yet."}
          </div>
        ) : (
          <div className="space-y-2">
            {displayedNotices.map((n) => (
              <NoticeCompactCard
                key={n.id}
                notice={n}
                mode="admin"
                canReviewObjections={canReviewObjections}
                busy={reviewBusyId === n.id}
                onView={(item) => setSelectedNoticeId(item.id)}
                onDownloadPdf={(item) => void handleNoticeLetterPdf(item)}
                onReviewClick={(item) => setSelectedNoticeId(item.id)}
              />
            ))}
          </div>
        )}
      </div>

      {canAdminView && (
        <NoticeDetailDrawer
          notice={selectedNotice}
          mode="admin"
          canReviewObjections={canReviewObjections}
          busy={selectedNotice ? reviewBusyId === selectedNotice.id : false}
          onClose={() => setSelectedNoticeId(null)}
          onDownloadPdf={(item) => void handleNoticeLetterPdf(item)}
          onDownloadDprPdf={
            adminScope === "TEACHER"
              ? (item) =>
                  void handlePdfDownload(
                    item.notice_date,
                    item.faculty?.faculty_code || user.faculty?.faculty_code || "REPORT",
                    item.faculty_id
                  )
              : undefined
          }
          onSubmitAhReview={(noticeId, decision, note) =>
            handleReviewNoticeReply(noticeId, decision, note)
          }
        />
      )}

      {canDispatch && studioOpen && (
        <NoticeStudioDrawer
          open={studioOpen}
          onClose={() => {
            setStudioOpen(false);
            setStudioFacultyId(null);
            setStudioStaffUserId(null);
            setStudioPaperPrefill(null);
          }}
          meta={meta}
          user={user}
          defaultDate={date}
          presetFacultyId={studioFacultyId ?? undefined}
          presetStaffUserId={studioStaffUserId ?? undefined}
          initialTemplateId={studioTemplateId}
          initialTargetRole={studioTargetRole}
          paperPrefill={studioPaperPrefill}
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
