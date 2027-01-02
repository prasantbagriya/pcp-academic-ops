"use client";

import dynamic from "next/dynamic";
import Link from "next/link";
import { useCallback, useEffect, useMemo, useState } from "react";
import {
  AlertTriangle,
  Archive,
  CheckCircle2,
  ClipboardCheck,
  Clock,
  Download,
  ExternalLink,
  FilePlus2,
  FileText,
  History,
  Lock,
  Pencil,
  RotateCcw,
  Search,
  Send,
  ShieldCheck,
  X,
} from "lucide-react";
import { AppShell } from "@/components/AppShell";
import { FlatSelect, type FlatSelectOption } from "@/components/FlatSelect";
import { LoadingState } from "@/components/LoadingState";
import type { QuestionPaperNoticePrefill } from "@/components/NoticeStudioDrawer";
import { ResponsiveTabs } from "@/components/ResponsiveTabs";
import { getInitialsMonogram, RoleAppHomeHero } from "@/components/RoleAppHomeHero";
import { SideDrawer } from "@/components/SideDrawer";
import {
  ApiError,
  apiRequest,
  downloadQuestionPaperCsv,
  getSafeHttpUrl,
} from "@/lib/api";
import { getTodayIstYmd, shiftDateYmd } from "@/lib/dateIst";
import { userHasPermission, useAuthGuard } from "@/lib/useAuthGuard";
import type {
  BootstrapData,
  QuestionPaperReportData,
  QuestionPaperSummary,
  QuestionPaperTaskItem,
} from "@/lib/types";

const NoticeStudioDrawer = dynamic(
  () => import("@/components/NoticeStudioDrawer").then((m) => m.NoticeStudioDrawer),
  { ssr: false }
);

type QaTabId =
  | "approval_queue"
  | "not_submitted"
  | "changes_requested"
  | "approved_final"
  | "all"
  | "faculty_summary"
  | "notice_origin";

function escapeHtmlBasic(str: string): string {
  return str
    .replace(/&/g, "&amp;")
    .replace(/</g, "&lt;")
    .replace(/>/g, "&gt;")
    .replace(/"/g, "&quot;");
}

function statusChipClasses(eff: string): string {
  switch (eff) {
    case "OVERDUE":
      return "bg-rose-50 border-rose-300 text-rose-800";
    case "CHANGES_REQUESTED":
      return "bg-orange-50 border-orange-300 text-orange-900";
    case "SUBMITTED_LATE":
      return "bg-amber-50 border-amber-300 text-amber-900";
    case "SUBMITTED_ON_TIME":
      return "bg-indigo-50 border-indigo-300 text-indigo-900";
    case "VERIFIED":
      return "bg-[#99A637]/20 border-[#99A637] text-[#010440]";
    case "CANCELLED":
      return "bg-slate-100 border-slate-200 text-slate-600";
    default:
      return "bg-[#3B4FBF]/10 border-[#3B4FBF]/35 text-[#3B4FBF]";
  }
}

export default function QaManagerPage() {
  const { user, loading } = useAuthGuard({ permissions: ["qa_paper_manager"] });
  const restrictedCampusId = user?.wing_restricted_campus_id ?? null;
  const isQaRoleOnly = Boolean(
    user && user.role === "QA_MANAGER" && !user.is_super_admin
  );
  const canDispatchNotices =
    !isQaRoleOnly && userHasPermission(user, "notices_dispatch");

  const [activeTab, setActiveTab] = useState<QaTabId>("approval_queue");
  const [meta, setMeta] = useState<BootstrapData | null>(null);
  const [tasks, setTasks] = useState<QuestionPaperTaskItem[]>([]);
  const [summary, setSummary] = useState<QuestionPaperSummary>({
    total: 0,
    pending: 0,
    overdue: 0,
    not_submitted_total: 0,
    awaiting_qa_approval: 0,
    changes_requested: 0,
    approved_final: 0,
    on_time: 0,
    late: 0,
    corrections: 0,
    notices_linked: 0,
  });
  const [reportData, setReportData] = useState<QuestionPaperReportData | null>(null);
  const [canApproveQa, setCanApproveQa] = useState(false);
  const [canManagePapers, setCanManagePapers] = useState(false);
  const [canLogCorrections, setCanLogCorrections] = useState(false);

  const [campusFilter, setCampusFilter] = useState<string>("");
  const [examTypeFilter, setExamTypeFilter] = useState<string>("ALL");
  const [searchQuery, setSearchQuery] = useState<string>("");
  const [reportFrom, setReportFrom] = useState(() => shiftDateYmd(getTodayIstYmd(), -30));
  const [reportTo, setReportTo] = useState(() => shiftDateYmd(getTodayIstYmd(), 14));

  const [busy, setBusy] = useState(true);
  const [banner, setBanner] = useState<{ type: "ok" | "err"; text: string } | null>(null);

  // Assign / Edit Paper Drawer
  const [formDrawerOpen, setFormDrawerOpen] = useState(false);
  const [editingTaskId, setEditingTaskId] = useState<number | null>(null);
  const [formFacultyId, setFormFacultyId] = useState<string>("");
  const [formCampusId, setFormCampusId] = useState<string>("");
  const [formTitle, setFormTitle] = useState("");
  const [formExamType, setFormExamType] = useState("Minor Test");
  const [formBatchLabel, setFormBatchLabel] = useState("");
  const [formSubject, setFormSubject] = useState("");
  const [formQuestionCount, setFormQuestionCount] = useState("45");
  const [formDueAt, setFormDueAt] = useState(() => `${getTodayIstYmd()}T18:00`);
  const [formInstructions, setFormInstructions] = useState("");
  const [savingForm, setSavingForm] = useState(false);

  // Review / Final Approval Side Drawer
  const [selectedTaskId, setSelectedTaskId] = useState<number | null>(null);
  const [reviewNote, setReviewNote] = useState("");
  const [returnMode, setReturnMode] = useState(false);
  const [returnCorrectionCount, setReturnCorrectionCount] = useState("");
  const [actionBusy, setActionBusy] = useState(false);

  // Standalone correction form inside review drawer
  const [corrOpen, setCorrOpen] = useState(false);
  const [corrCount, setCorrCount] = useState("1");
  const [corrNote, setCorrNote] = useState("");

  // Notice Studio Drawer integration
  const [studioOpen, setStudioOpen] = useState(false);
  const [studioFacultyId, setStudioFacultyId] = useState<number | undefined>(undefined);
  const [studioPrefill, setStudioPrefill] = useState<QuestionPaperNoticePrefill | null>(null);

  const loadMeta = useCallback(async () => {
    if (!user) return;
    try {
      const res = await apiRequest<{ success: boolean; data: BootstrapData }>("/meta/bootstrap");
      setMeta(res.data);
    } catch {
      // non-fatal; user still sees task rows
    }
  }, [user]);

  const loadTasks = useCallback(async () => {
    if (!user) return;
    setBusy(true);
    try {
      const qs = new URLSearchParams();
      if (campusFilter) qs.set("campus_id", campusFilter);
      if (examTypeFilter !== "ALL") qs.set("exam_type", examTypeFilter);
      if (searchQuery.trim()) qs.set("search", searchQuery.trim());
      const res = await apiRequest<{
        success: boolean;
        data: {
          tasks: QuestionPaperTaskItem[];
          summary: QuestionPaperSummary;
          can_approve_qa?: boolean;
          can_manage?: boolean;
          can_log_corrections?: boolean;
        };
      }>(`/question-papers${qs.toString() ? `?${qs.toString()}` : ""}`);
      setTasks(res.data?.tasks || []);
      if (res.data?.summary) setSummary(res.data.summary);
      if (typeof res.data?.can_approve_qa === "boolean") {
        setCanApproveQa(res.data.can_approve_qa);
      }
      if (typeof res.data?.can_manage === "boolean") {
        setCanManagePapers(res.data.can_manage);
      }
      if (typeof res.data?.can_log_corrections === "boolean") {
        setCanLogCorrections(res.data.can_log_corrections);
      }
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to load question paper desk.",
      });
    } finally {
      setBusy(false);
    }
  }, [user, campusFilter, examTypeFilter, searchQuery]);

  const loadReport = useCallback(async () => {
    if (!user) return;
    try {
      const qs = new URLSearchParams({
        date_from: reportFrom,
        date_to: reportTo,
      });
      if (campusFilter) qs.set("campus_id", campusFilter);
      const res = await apiRequest<{ success: boolean; data: QuestionPaperReportData }>(
        `/question-papers/report?${qs.toString()}`
      );
      setReportData(res.data);
    } catch {
      // keep previous report view
    }
  }, [user, reportFrom, reportTo, campusFilter]);

  useEffect(() => {
    if (!user) return;
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) void loadMeta();
    });
    return () => {
      cancelled = true;
    };
  }, [user, loadMeta]);

  useEffect(() => {
    if (!user) return;
    const timer = window.setTimeout(() => {
      void loadTasks();
    }, 150);
    return () => window.clearTimeout(timer);
  }, [user, loadTasks]);

  useEffect(() => {
    if (!user || activeTab !== "faculty_summary") return;
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) void loadReport();
    });
    return () => {
      cancelled = true;
    };
  }, [user, activeTab, loadReport]);

  const selectedTask = useMemo(
    () => (selectedTaskId ? tasks.find((t) => t.id === selectedTaskId) || null : null),
    [tasks, selectedTaskId]
  );

  const displayedTasks = useMemo(() => {
    return tasks.filter((t) => {
      if (activeTab === "approval_queue") {
        return t.qa_review_status === "PENDING_QA_REVIEW";
      }
      if (activeTab === "not_submitted") {
        return t.effective_status === "ASSIGNED" || t.effective_status === "OVERDUE";
      }
      if (activeTab === "changes_requested") {
        return t.qa_review_status === "CHANGES_REQUESTED";
      }
      if (activeTab === "approved_final") {
        return t.qa_review_status === "APPROVED_FINAL";
      }
      return true;
    });
  }, [tasks, activeTab]);

  const { facultyOptions, campusOptions, batchOptions, subjectOptions } = useMemo(() => {
    const campuses = (meta?.campuses || []).filter(
      (c) => !restrictedCampusId || c.id === restrictedCampusId
    );
    const campusById = new Map((meta?.campuses || []).map((c) => [c.id, c]));
    const fOpts: FlatSelectOption[] = (meta?.faculty || [])
      .filter((f) => f.is_active !== false)
      .map((f) => ({
        value: String(f.id),
        code: f.faculty_code,
        label: f.name,
        sublabel: [f.subject, f.home_campus_code].filter(Boolean).join(" · ") || undefined,
      }));
    const cOpts: FlatSelectOption[] = campuses.map((c) => ({
      value: String(c.id),
      code: c.code,
      label: c.name,
      sublabel: c.academic_head_name ? `AH: ${c.academic_head_name}` : undefined,
    }));
    const bOpts: FlatSelectOption[] = (meta?.batches || []).map((b) => ({
      value: b.name,
      code: campusById.get(b.campus_id)?.code,
      label: b.name,
      sublabel: b.short_class_label || undefined,
    }));
    const subSet = new Set(["Physics", "Chemistry", "Botany", "Zoology", "Mathematics"]);
    for (const f of meta?.faculty || []) {
      if (f.subject?.trim()) subSet.add(f.subject.trim());
    }
    const sOpts: FlatSelectOption[] = Array.from(subSet)
      .sort((a, b) => a.localeCompare(b))
      .map((s) => ({ value: s, label: s }));
    return {
      facultyOptions: fOpts,
      campusOptions: cOpts,
      batchOptions: bOpts,
      subjectOptions: sOpts,
    };
  }, [meta, restrictedCampusId]);

  function openAssignDrawer() {
    setEditingTaskId(null);
    const defaultFac = meta?.faculty?.find((f) => f.is_active !== false);
    setFormFacultyId(defaultFac ? String(defaultFac.id) : "");
    setFormCampusId(
      restrictedCampusId
        ? String(restrictedCampusId)
        : defaultFac?.home_campus_id
          ? String(defaultFac.home_campus_id)
          : meta?.campuses?.[0]
            ? String(meta.campuses[0].id)
            : ""
    );
    setFormTitle("");
    setFormExamType("Minor Test");
    setFormBatchLabel("");
    setFormSubject(defaultFac?.subject || "");
    setFormQuestionCount("45");
    setFormDueAt(`${getTodayIstYmd()}T18:00`);
    setFormInstructions("");
    setFormDrawerOpen(true);
  }

  function openEditDrawer(t: QuestionPaperTaskItem) {
    setEditingTaskId(t.id);
    setFormFacultyId(String(t.faculty_id));
    setFormCampusId(
      restrictedCampusId ? String(restrictedCampusId) : t.campus_id ? String(t.campus_id) : ""
    );
    setFormTitle(t.title);
    setFormExamType(t.exam_type || "Minor Test");
    setFormBatchLabel(t.batch_label || "");
    setFormSubject(t.subject || "");
    setFormQuestionCount(t.question_count ? String(t.question_count) : "");
    setFormDueAt(t.due_at_input || `${getTodayIstYmd()}T18:00`);
    setFormInstructions(t.instructions || "");
    setFormDrawerOpen(true);
  }

  function openReviewDrawer(t: QuestionPaperTaskItem) {
    setSelectedTaskId(t.id);
    setReviewNote("");
    setReturnMode(false);
    setReturnCorrectionCount("");
    setCorrOpen(false);
    setCorrCount(String(Math.max(1, t.correction_count || 1)));
    setCorrNote(t.correction_note || "");
  }

  async function handleSavePaper(e: React.FormEvent) {
    e.preventDefault();
    if (!formFacultyId || !formTitle.trim() || !formDueAt) {
      setBanner({ type: "err", text: "Teacher, paper title, and deadline are required." });
      return;
    }
    setSavingForm(true);
    setBanner(null);
    try {
      const payload = {
        faculty_id: Number(formFacultyId),
        campus_id: formCampusId ? Number(formCampusId) : undefined,
        title: formTitle.trim(),
        exam_type: formExamType,
        batch_label: formBatchLabel.trim() || null,
        subject: formSubject.trim() || null,
        question_count: formQuestionCount.trim() ? Number(formQuestionCount) : null,
        due_at: formDueAt,
        instructions: formInstructions.trim() || null,
      };
      const res = editingTaskId
        ? await apiRequest<{ message?: string }>(`/question-papers/${editingTaskId}`, {
            method: "PUT",
            body: JSON.stringify(payload),
          })
        : await apiRequest<{ message?: string }>("/question-papers", {
            method: "POST",
            body: JSON.stringify(payload),
          });
      setFormDrawerOpen(false);
      setBanner({ type: "ok", text: res.message || "Question paper task saved." });
      await loadTasks();
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to save question paper task.",
      });
    } finally {
      setSavingForm(false);
    }
  }

  async function handleApproveFinal(t: QuestionPaperTaskItem) {
    setActionBusy(true);
    setBanner(null);
    try {
      const res = await apiRequest<{ message?: string }>(`/question-papers/${t.id}/approve`, {
        method: "POST",
        body: JSON.stringify({
          qa_review_note: reviewNote.trim() || null,
        }),
      });
      setBanner({ type: "ok", text: res.message || "Approved & finalized by Q & A Manager." });
      setReviewNote("");
      setReturnMode(false);
      await loadTasks();
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to approve question paper.",
      });
    } finally {
      setActionBusy(false);
    }
  }

  async function handleRequestChanges(e: React.FormEvent, t: QuestionPaperTaskItem) {
    e.preventDefault();
    if (reviewNote.trim().length < 3) {
      setBanner({
        type: "err",
        text: "Enter clear revision feedback (at least 3 characters) before returning the paper.",
      });
      return;
    }
    setActionBusy(true);
    setBanner(null);
    try {
      const body: Record<string, unknown> = {
        qa_review_note: reviewNote.trim(),
      };
      if (returnCorrectionCount.trim() && Number(returnCorrectionCount) > 0) {
        body.correction_count = Math.max(1, Math.min(100, Number(returnCorrectionCount)));
      }
      const res = await apiRequest<{ message?: string }>(
        `/question-papers/${t.id}/request-changes`,
        {
          method: "POST",
          body: JSON.stringify(body),
        }
      );
      setBanner({
        type: "ok",
        text: res.message || "Returned to teacher for revision (not final).",
      });
      setReviewNote("");
      setReturnCorrectionCount("");
      setReturnMode(false);
      await loadTasks();
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to return paper for revision.",
      });
    } finally {
      setActionBusy(false);
    }
  }

  async function handleSaveCorrection(e: React.FormEvent, t: QuestionPaperTaskItem) {
    e.preventDefault();
    if (!corrNote.trim()) {
      setBanner({ type: "err", text: "Enter correction details." });
      return;
    }
    setActionBusy(true);
    setBanner(null);
    try {
      const res = await apiRequest<{ message?: string; data?: QuestionPaperTaskItem }>(
        `/question-papers/${t.id}/corrections`,
        {
          method: "POST",
          body: JSON.stringify({
            correction_count: Math.max(1, Number(corrCount) || 1),
            correction_note: corrNote.trim(),
          }),
        }
      );
      setCorrOpen(false);
      setBanner({
        type: "ok",
        text: canDispatchNotices
          ? "Corrections saved — Notice Studio opened prefilled. Review and click Send."
          : res.message || "Corrections logged — Academic Head alerted to issue the notice.",
      });
      await loadTasks();
      if (canDispatchNotices && res.data) {
        openCorrectionNoticeStudio(res.data);
      }
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to log corrections.",
      });
    } finally {
      setActionBusy(false);
    }
  }

  async function handleArchiveTask(t: QuestionPaperTaskItem) {
    setActionBusy(true);
    setBanner(null);
    try {
      const res = await apiRequest<{ message?: string }>(`/question-papers/${t.id}/cancel`, {
        method: "POST",
      });
      setSelectedTaskId(null);
      setBanner({ type: "ok", text: res.message || "Task archived." });
      await loadTasks();
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to archive task.",
      });
    } finally {
      setActionBusy(false);
    }
  }

  function openDelayNoticeStudio(t: QuestionPaperTaskItem) {
    const ruleCode = t.late_by_minutes > 1440 ? "PAPER_DELAY_OVER_1D" : "PAPER_DELAY";
    const delayLabel = t.late_by_label || "past deadline";
    setStudioFacultyId(t.faculty_id);
    setStudioPrefill({
      taskId: t.id,
      paperNoticeScope: "DELAY",
      category: "COMPLIANCE_WARNING",
      severity: "WARNING",
      title: `Question Paper Submission Delay — ${t.title}`,
      batchLabel: t.batch_label || undefined,
      penaltyRuleCode: ruleCode,
      alreadyLoggedPenaltyPoints: t.delay_penalty?.total_points ?? null,
      bodyHtml: [
        `<p>I am writing to bring to your attention that the assigned question paper task <strong>&ldquo;${escapeHtmlBasic(t.title)}&rdquo;</strong> (${escapeHtmlBasic(t.exam_type)}${t.batch_label ? ` · ${escapeHtmlBasic(t.batch_label)}` : ""}) with deadline <strong>${escapeHtmlBasic(t.due_at_label)}</strong> was delayed by <strong>${escapeHtmlBasic(delayLabel)}</strong>.</p>`,
        `<p>Timely paper preparation and Q &amp; A Manager approval are essential before exam printing. Please adhere strictly to allotted deadlines.</p>`,
        `<p>Please acknowledge this notice or submit your clarification within the reply window.</p>`,
      ].join("\n"),
      actionRequired: "Submit pending paper immediately for Q & A Manager approval.",
    });
    setStudioOpen(true);
  }

  function openCorrectionNoticeStudio(t: QuestionPaperTaskItem) {
    const c = Math.max(1, t.correction_count || 1);
    const ruleCode =
      c >= 5
        ? "PAPER_CORRECTION_5_PLUS"
        : c === 4
          ? "PAPER_CORRECTION_4"
          : c === 3
            ? "PAPER_CORRECTION_3"
            : c === 2
              ? "PAPER_CORRECTION_2"
              : "PAPER_CORRECTION";
    setStudioFacultyId(t.faculty_id);
    setStudioPrefill({
      taskId: t.id,
      paperNoticeScope: "CORRECTION",
      templateSlug: "pcp-question-paper-correction",
      batchLabel: t.batch_label || undefined,
      penaltyRuleCode: ruleCode,
      paperTitle: t.title,
      correctionCount: c,
      correctionNote: t.correction_note || undefined,
      alreadyLoggedPenaltyPoints: t.correction_penalty?.total_points ?? null,
    });
    setStudioOpen(true);
  }

  async function handleExportCsv() {
    try {
      await downloadQuestionPaperCsv({
        dateFrom: reportFrom,
        dateTo: reportTo,
        campusId: campusFilter ? Number(campusFilter) : undefined,
      });
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof Error ? err.message : "CSV export failed.",
      });
    }
  }

  if (loading || !user) {
    return <LoadingState label="Loading Q & A Paper Desk..." />;
  }

  const scopeBadge = user.campus?.code
    ? `${user.campus.code} Wing`
    : user.is_super_admin
      ? "All Wings (Super Admin)"
      : "Global Q & A";

  return (
    <AppShell
      user={user}
      title="Q & A Manager"
      subtitle={
        canManagePapers || canDispatchNotices
          ? "Review teacher submissions, approve & finalize papers, return revisions, and manage linked Academic Head notices"
          : "Review teacher-submitted papers, approve & finalize, return revisions, and flag errors for Academic Head"
      }
      headerActions={
        <div className="flex items-center gap-1.5">
          <button
            type="button"
            onClick={() => void handleExportCsv()}
            className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-slate-200 bg-white hover:border-[#3B4FBF]/45 text-[#010440] text-xs font-semibold whitespace-nowrap btn-tactile"
          >
            <Download className="w-3.5 h-3.5" />
            Export CSV
          </button>
          {canManagePapers && (
            <button
              type="button"
              onClick={openAssignDrawer}
              className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border-0 bg-[#010440] hover:bg-[#3B4FBF] text-white text-xs font-bold whitespace-nowrap btn-tactile"
            >
              <FilePlus2 className="w-3.5 h-3.5" />
              Assign Paper
            </button>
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
                ? "bg-[#99A637]/15 border-[#99A637] text-[#010440]"
                : "bg-rose-50 border-rose-300 text-rose-800"
            }`}
          >
            <span>{banner.text}</span>
            <button type="button" onClick={() => setBanner(null)} aria-label="Dismiss message">
              <X className="w-3.5 h-3.5" />
            </button>
          </div>
        )}

        <RoleAppHomeHero
          monogram={getInitialsMonogram(user.name, "QA")}
          eyebrow="Q & A Manager Control Desk"
          title={user.name}
          subtitle="A teacher's submission is NOT counted as final until Q & A Manager reviews and clicks Approve & Finalize."
          badges={[
            { label: user.role_label || "Q & A Manager", accent: "cobalt" },
            { label: scopeBadge, accent: "olive" },
          ]}
          stats={[
            {
              label: "Awaiting Approval",
              value: String(summary.awaiting_qa_approval ?? 0),
              sub: "Submitted · Not Final Yet",
              tone: (summary.awaiting_qa_approval ?? 0) > 0 ? "cobalt" : "default",
            },
            {
              label: "Approved & Final",
              value: String(summary.approved_final ?? 0),
              sub: "Locked by Q & A Manager",
              tone: "olive",
            },
            {
              label: "Changes Requested",
              value: String(summary.changes_requested ?? 0),
              sub: "Sent back for revision",
              tone: (summary.changes_requested ?? 0) > 0 ? "amber" : "default",
            },
            {
              label: "Not Submitted",
              value: String(summary.not_submitted_total ?? summary.pending + summary.overdue),
              sub: `${summary.overdue} overdue · ${summary.pending} upcoming`,
              tone: summary.overdue > 0 ? "rose" : "default",
            },
          ]}
          actions={[
            ...(canManagePapers
              ? [
                  {
                    label: "Assign Question Paper",
                    icon: <FilePlus2 className="w-3.5 h-3.5" />,
                    onClick: openAssignDrawer,
                    tone: "navy" as const,
                  },
                ]
              : []),
            ...(canDispatchNotices
              ? [
                  {
                    label: "Compose Notice",
                    icon: <FileText className="w-3.5 h-3.5" />,
                    onClick: () => {
                      setStudioFacultyId(undefined);
                      setStudioPrefill(null);
                      setStudioOpen(true);
                    },
                    tone: "cobalt" as const,
                  },
                  {
                    label: "Notices Console",
                    icon: <Send className="w-3.5 h-3.5" />,
                    href: "/notices",
                  },
                ]
              : []),
          ]}
        />

        {/* Tabs */}
        <div className="card-clean rounded-xl overflow-hidden bg-white">
          <ResponsiveTabs
            variant="underline"
            activeId={activeTab}
            onChange={(id) => setActiveTab(id as QaTabId)}
            className="border-b-0"
            items={[
              {
                id: "approval_queue",
                label: `Approval Queue (${summary.awaiting_qa_approval ?? 0})`,
                icon: <ClipboardCheck className="w-3.5 h-3.5" />,
              },
              {
                id: "not_submitted",
                label: `Not Submitted (${summary.not_submitted_total ?? summary.pending + summary.overdue})`,
                icon: <Clock className="w-3.5 h-3.5" />,
              },
              {
                id: "changes_requested",
                label: `Changes Req. (${summary.changes_requested ?? 0})`,
                icon: <RotateCcw className="w-3.5 h-3.5" />,
              },
              {
                id: "approved_final",
                label: `Approved & Final (${summary.approved_final ?? 0})`,
                icon: <ShieldCheck className="w-3.5 h-3.5" />,
              },
              {
                id: "all",
                label: `All Papers (${summary.total})`,
              },
              {
                id: "faculty_summary",
                label: "Faculty Summary",
              },
              {
                id: "notice_origin",
                label: "Notice Flow Map",
                icon: <FileText className="w-3.5 h-3.5" />,
              },
            ]}
          />
        </div>

        {/* Filters */}
        {activeTab !== "notice_origin" && (
          <div className="card-clean rounded-xl p-3 bg-white flex flex-col sm:flex-row flex-wrap items-stretch sm:items-center gap-2">
            <div className="relative flex-1 min-w-[200px]">
              <Search className="w-3.5 h-3.5 text-slate-500 absolute left-2.5 top-1/2 -translate-y-1/2 pointer-events-none" />
              <input
                type="search"
                value={searchQuery}
                onChange={(e) => setSearchQuery(e.target.value)}
                placeholder="Search paper title, teacher code/name, batch, subject, notice ref..."
                className="w-full pl-8 pr-3 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-[#F6F8FA] focus:bg-white focus:outline-none"
              />
            </div>

            {!restrictedCampusId && (meta?.campuses?.length || 0) > 1 && (
              <select
                value={campusFilter}
                onChange={(e) => setCampusFilter(e.target.value)}
                aria-label="Filter by Wing"
                className="px-2.5 py-1.5 text-xs font-semibold border border-slate-200 rounded-lg bg-white text-[#010440]"
              >
                <option value="">All Wings</option>
                {(meta?.campuses || []).map((c) => (
                  <option key={c.id} value={String(c.id)}>
                    {c.code} — {c.short_name || c.name}
                  </option>
                ))}
              </select>
            )}

            <select
              value={examTypeFilter}
              onChange={(e) => setExamTypeFilter(e.target.value)}
              aria-label="Filter by Exam Type"
              className="px-2.5 py-1.5 text-xs font-semibold border border-slate-200 rounded-lg bg-white text-[#010440]"
            >
              <option value="ALL">All Exam Types</option>
              <option value="Minor Test">Minor Test</option>
              <option value="Major Test">Major Test</option>
              <option value="Practice Sheet / DPP">Practice Sheet / DPP</option>
              <option value="Revision / Part Test">Revision / Part Test</option>
              <option value="Board Pattern Paper">Board Pattern Paper</option>
              <option value="Other">Other</option>
            </select>

            {activeTab === "faculty_summary" && (
              <div className="flex items-center gap-1.5 text-xs">
                <input
                  type="date"
                  value={reportFrom}
                  onChange={(e) => setReportFrom(e.target.value)}
                  className="px-2 py-1.5 border border-slate-200 rounded-lg bg-white tabular-nums"
                />
                <span className="text-slate-500">to</span>
                <input
                  type="date"
                  value={reportTo}
                  onChange={(e) => setReportTo(e.target.value)}
                  className="px-2 py-1.5 border border-slate-200 rounded-lg bg-white tabular-nums"
                />
              </div>
            )}
          </div>
        )}

        {/* Tab Body */}
        {activeTab === "notice_origin" ? (
          <div className="grid grid-cols-1 md:grid-cols-2 gap-3.5 text-xs">
            <div className="card-clean rounded-xl p-4 bg-white space-y-2">
              <div className="font-bold text-[#010440] text-sm">
                1. Question Paper Delay / Overdue Notice
              </div>
              <p className="text-slate-700 leading-relaxed">
                Auto-cron <code className="font-mono text-[#3B4FBF]">papers:flag-overdue</code>{" "}
                runs every 15 minutes and flags unsubmitted tasks past deadline, queues a{" "}
                <code className="font-mono">PENDING_APPROVAL</code> fault entry (
                <code className="font-mono">PAPER_DELAY</code> ≤24h /{" "}
                <code className="font-mono">PAPER_DELAY_OVER_1D</code> &gt;24h), and alerts the
                Academic Head. Formal Delay Notices are issued exclusively by Academic Head
                {canDispatchNotices ? (
                  <>
                    {" "}via <strong>Send Delay Notice</strong> or{" "}
                    <Link href="/notices" className="text-[#3B4FBF] font-semibold underline">
                      Notices &amp; PDF
                    </Link>
                  </>
                ) : null}
                .
              </p>
            </div>
            <div className="card-clean rounded-xl p-4 bg-white space-y-2">
              <div className="font-bold text-[#010440] text-sm">
                2. Question Paper Correction Notice (Tiered)
              </div>
              <p className="text-slate-700 leading-relaxed">
                When Q &amp; A Manager flags errors via <strong>Return for Revision</strong> or{" "}
                <strong>Log Corrections</strong>, the system auto-links the tiered rule (1→2, 2→3,
                3→4, 4→5, 5+→10 pts) and alerts Academic Head. Academic Head issues the formal
                notice using template{" "}
                <code className="font-mono text-[#3B4FBF]">pcp-question-paper-correction</code> (
                <code className="font-mono">No./CORR./-WING/SEQ/</code>).
              </p>
            </div>
            <div className="card-clean rounded-xl p-4 bg-white space-y-2">
              <div className="font-bold text-[#010440] text-sm">
                3. Approval &amp; Responsibility Split
              </div>
              <p className="text-slate-700 leading-relaxed">
                Academic Head / Scheduler assigns question papers and deadlines. Teacher submits
                the paper to Q &amp; A Manager. Q &amp; A Manager reviews, approves &amp; finalizes
                (or returns for revision) and logs any error found — even after approval.
              </p>
            </div>
            <div className="card-clean rounded-xl p-4 bg-white space-y-2">
              <div className="font-bold text-[#010440] text-sm">
                4. All Notices Issued via Academic Head
              </div>
              <p className="text-slate-700 leading-relaxed">
                Formal notices, penalties, and acknowledgements are controlled strictly by Academic
                Head / Super Admin
                {canDispatchNotices ? (
                  <>
                    {" "}in{" "}
                    <Link href="/notices" className="text-[#3B4FBF] font-semibold underline">
                      /notices
                    </Link>{" "}
                    and{" "}
                    <Link href="/governance" className="text-[#3B4FBF] font-semibold underline">
                      /governance
                    </Link>
                  </>
                ) : null}
                . Q &amp; A Manager does not issue or manage notices directly.
              </p>
            </div>
          </div>
        ) : activeTab === "faculty_summary" ? (
          <div className="card-clean rounded-xl overflow-hidden bg-white">
            <div className="overflow-x-auto ocs-scroll">
              <table className="w-full min-w-[780px] text-xs text-left tabular-nums">
                <thead className="bg-[#F6F8FA] border-b border-slate-200 text-[#010440] text-[11px] font-semibold">
                  <tr>
                    <th scope="col" className="px-3 py-2.5">Faculty</th>
                    <th scope="col" className="px-3 py-2.5">Wing</th>
                    <th scope="col" className="px-3 py-2.5 text-right">Assigned</th>
                    <th scope="col" className="px-3 py-2.5 text-right">Pending Q&amp;A</th>
                    <th scope="col" className="px-3 py-2.5 text-right">Changes Req.</th>
                    <th scope="col" className="px-3 py-2.5 text-right">Final Approved</th>
                    <th scope="col" className="px-3 py-2.5 text-right">Overdue</th>
                    <th scope="col" className="px-3 py-2.5 text-right">Late</th>
                    <th scope="col" className="px-3 py-2.5 text-right">Corrections</th>
                    <th scope="col" className="px-3 py-2.5 text-right">Notices</th>
                    <th scope="col" className="px-3 py-2.5 text-right">On-Time %</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[#CCD3D9]/60">
                  {(reportData?.faculty_summary || []).length === 0 ? (
                    <tr>
                      <td colSpan={11} className="px-4 py-8 text-center text-slate-600">
                        No question paper records in this date range.
                      </td>
                    </tr>
                  ) : (
                    (reportData?.faculty_summary || []).map((f) => (
                      <tr key={f.faculty_id} className="hover:bg-[#F6F8FA]">
                        <td className="px-3 py-2 font-semibold text-[#010440]">
                          <span className="font-mono text-[#3B4FBF] font-bold">{f.faculty_code}</span>{" "}
                          {f.faculty_name}
                        </td>
                        <td className="px-3 py-2 font-mono">{f.campus_code}</td>
                        <td className="px-3 py-2 text-right font-bold">{f.assigned}</td>
                        <td className="px-3 py-2 text-right text-indigo-800 font-bold">
                          {f.awaiting_qa_approval ?? 0}
                        </td>
                        <td className="px-3 py-2 text-right text-orange-800 font-bold">
                          {f.changes_requested ?? 0}
                        </td>
                        <td className="px-3 py-2 text-right text-[#495113] font-bold">
                          {f.approved_final ?? f.verified}
                        </td>
                        <td className="px-3 py-2 text-right text-rose-700 font-bold">
                          {f.overdue_not_submitted}
                        </td>
                        <td className="px-3 py-2 text-right text-amber-800 font-bold">{f.late}</td>
                        <td className="px-3 py-2 text-right">{f.corrections}</td>
                        <td className="px-3 py-2 text-right">{f.notices_linked}</td>
                        <td className="px-3 py-2 text-right font-mono font-bold">
                          {f.on_time_rate_pct}%
                        </td>
                      </tr>
                    ))
                  )}
                </tbody>
              </table>
            </div>
          </div>
        ) : busy && tasks.length === 0 ? (
          <LoadingState label="Loading question papers..." compact />
        ) : displayedTasks.length === 0 ? (
          <div className="card-clean rounded-xl p-10 bg-white text-center text-xs text-slate-600">
            {activeTab === "approval_queue"
              ? "All caught up — no teacher-submitted papers are waiting for Q & A Manager approval."
              : activeTab === "not_submitted"
                ? "No pending or overdue unsubmitted question papers."
                : activeTab === "changes_requested"
                  ? "No papers are currently waiting for teacher revision."
                  : activeTab === "approved_final"
                    ? "No question papers have been finalized by Q & A Manager yet."
                    : "No question paper tasks match your filter."}
          </div>
        ) : (
          <div className="space-y-2.5">
            {displayedTasks.map((t) => {
              const isAwaitingQa = t.qa_review_status === "PENDING_QA_REVIEW";
              const isFinal = Boolean(t.is_final || t.qa_review_status === "APPROVED_FINAL");
              const isChangesReq = t.qa_review_status === "CHANGES_REQUESTED";
              return (
                <div
                  key={t.id}
                  onClick={() => openReviewDrawer(t)}
                  role="button"
                  tabIndex={0}
                  onKeyDown={(e) => {
                    if (e.key === "Enter" || e.key === " ") {
                      e.preventDefault();
                      openReviewDrawer(t);
                    }
                  }}
                  className={`card-interactive rounded-xl p-3.5 text-xs space-y-2 cursor-pointer ${
                    t.effective_status === "OVERDUE"
                      ? "bg-rose-50/40 border-rose-300"
                      : isAwaitingQa
                        ? "bg-indigo-50/25 border-indigo-200"
                        : isChangesReq
                          ? "bg-orange-50/30 border-orange-200"
                          : "bg-white"
                  }`}
                >
                  <div className="flex flex-wrap items-start justify-between gap-2">
                    <div className="space-y-1 min-w-0 flex-1">
                      <div className="flex flex-wrap items-center gap-1.5">
                        <span
                          className={`px-2 py-0.5 rounded-lg border text-[10px] font-bold ${statusChipClasses(t.effective_status)}`}
                        >
                          {t.effective_status_label}
                        </span>
                        {isFinal && (
                          <span className="inline-flex items-center gap-1 px-1.5 py-0.5 rounded-lg bg-[#010440] text-white text-[10px] font-bold">
                            <Lock className="w-2.5 h-2.5" />
                            FINAL
                          </span>
                        )}
                        {isAwaitingQa && (
                          <span className="px-1.5 py-0.5 rounded-lg bg-amber-100 border border-amber-300 text-amber-950 text-[10px] font-bold">
                            NOT FINAL YET
                          </span>
                        )}
                        {(t.revision_count ?? 0) > 0 && (
                          <span className="px-1.5 py-0.5 rounded-lg bg-orange-100 border border-orange-300 text-orange-900 text-[10px] font-bold">
                            Rev #{t.revision_count}
                          </span>
                        )}
                        <span className="px-1.5 py-0.5 rounded-lg bg-[#F6F8FA] border border-slate-200 text-[10px] font-semibold">
                          {t.exam_type}
                        </span>
                        {t.campus_code && (
                          <span className="font-mono text-[10px] px-1.5 py-0.5 rounded bg-slate-100 text-slate-700">
                            {t.campus_code}
                          </span>
                        )}
                      </div>
                      <div className="text-sm font-bold text-[#010440] truncate">{t.title}</div>
                      <div className="text-[11px] text-slate-700 flex flex-wrap items-center gap-x-2 gap-y-0.5">
                        <span>
                          <strong className="font-mono text-[#3B4FBF]">{t.faculty_code}</strong>{" "}
                          {t.faculty_name}
                        </span>
                        {t.batch_label && <span>· {t.batch_label}</span>}
                        {t.subject && <span>· {t.subject}</span>}
                        {t.question_count && <span>· {t.question_count} Qs</span>}
                      </div>
                    </div>

                    <div className="text-right font-mono text-[10px] shrink-0 space-y-0.5">
                      <div className="font-bold text-[#010440]">Due: {t.due_at_label}</div>
                      {t.submitted_at_label ? (
                        <div className={t.is_late ? "text-amber-800 font-bold" : "text-[#495113] font-bold"}>
                          Submitted: {t.submitted_at_label}
                        </div>
                      ) : (
                        <div className="text-slate-600">Not submitted yet</div>
                      )}
                      {t.late_by_label && (
                        <div className="text-rose-700 font-bold">Delay: +{t.late_by_label}</div>
                      )}
                      {isFinal && t.finalized_at_label && (
                        <div className="text-[#495113] font-bold">
                          Finalized: {t.finalized_at_label}
                        </div>
                      )}
                    </div>
                  </div>

                  {(t.submission_note || t.qa_review_note || t.linked_notice || t.correction_count > 0 || t.delay_penalty) && (
                    <div className="flex flex-wrap items-center gap-1.5 text-[10px] pt-1 border-t border-slate-100">
                      {t.submission_note && (
                        <span className="text-slate-700 truncate max-w-md">
                          <strong>Teacher Note:</strong> {t.submission_note}
                        </span>
                      )}
                      {t.delay_penalty && (
                        <span className="px-2 py-0.5 rounded-lg bg-amber-50 border border-amber-300 text-amber-900 font-bold font-mono">
                          {t.delay_penalty.rule_code} (+{t.delay_penalty.total_points}pt)
                        </span>
                      )}
                      {t.correction_count > 0 && (
                        <span className="px-2 py-0.5 rounded-lg bg-rose-50 border border-rose-300 text-rose-800 font-bold">
                          {t.correction_count} Correction(s)
                        </span>
                      )}
                      {t.linked_notice && (
                        <span className="px-2 py-0.5 rounded-lg bg-[#EEF2FF] border border-[#3B4FBF]/30 text-[#010440] font-semibold">
                          Notice {t.linked_notice.reference_no || `#${t.linked_notice.id}`}
                        </span>
                      )}
                      <span className="ml-auto text-[#3B4FBF] font-bold">
                        {isAwaitingQa && canApproveQa ? "Review & Approve →" : "Open Details →"}
                      </span>
                    </div>
                  )}
                </div>
              );
            })}
          </div>
        )}
      </div>

      {/* Review & Final Approval Drawer */}
      <SideDrawer
        open={Boolean(selectedTask)}
        onClose={() => setSelectedTaskId(null)}
        disableEscape={studioOpen}
        title={selectedTask ? selectedTask.title : "Question Paper Review"}
        subtitle={
          selectedTask
            ? `${selectedTask.faculty_code} (${selectedTask.faculty_name}) · ${selectedTask.exam_type}${selectedTask.batch_label ? ` · ${selectedTask.batch_label}` : ""}`
            : undefined
        }
        widthClass="max-w-2xl"
      >
        {selectedTask && (
          <div className="space-y-4 text-xs">
            {/* Explicit Finalization Gate Banner */}
            <div
              className={`p-3.5 rounded-xl border space-y-1 ${
                selectedTask.is_final
                  ? "bg-[#99A637]/15 border-[#99A637] text-[#010440]"
                  : selectedTask.qa_review_status === "PENDING_QA_REVIEW"
                    ? "bg-indigo-50 border-indigo-300 text-[#010440]"
                    : selectedTask.qa_review_status === "CHANGES_REQUESTED"
                      ? "bg-orange-50 border-orange-300 text-orange-950"
                      : selectedTask.effective_status === "OVERDUE"
                        ? "bg-rose-50 border-rose-300 text-rose-900"
                        : "bg-[#F6F8FA] border-slate-200 text-[#010440]"
              }`}
            >
              <div className="flex flex-wrap items-center justify-between gap-2 font-bold text-sm">
                <span className="inline-flex items-center gap-1.5">
                  {selectedTask.is_final ? (
                    <Lock className="w-4 h-4 text-[#495113]" />
                  ) : selectedTask.qa_review_status === "PENDING_QA_REVIEW" ? (
                    <ClipboardCheck className="w-4 h-4 text-[#3B4FBF]" />
                  ) : (
                    <AlertTriangle className="w-4 h-4" />
                  )}
                  {selectedTask.qa_review_status_label || selectedTask.effective_status_label}
                </span>
                {(selectedTask.revision_count ?? 0) > 0 && (
                  <span className="px-2 py-0.5 rounded-lg bg-white border text-[10px]">
                    Revisions: {selectedTask.revision_count}
                  </span>
                )}
              </div>
              <p className="text-[11px] opacity-90">
                {selectedTask.is_final
                  ? `Finalized & locked by ${selectedTask.qa_reviewed_by_name || selectedTask.verified_by_name || "Q & A Manager"}${selectedTask.finalized_at_label ? ` on ${selectedTask.finalized_at_label}` : ""}. Teacher cannot resubmit.`
                  : selectedTask.qa_review_status === "PENDING_QA_REVIEW"
                    ? "Teacher has submitted this paper, but it is NOT considered final until you approve & finalize it below."
                    : selectedTask.qa_review_status === "CHANGES_REQUESTED"
                      ? "Returned to teacher for revision. Wait for the teacher to resubmit before approving."
                      : "Teacher has not submitted this question paper yet."}
              </p>
              {selectedTask.qa_review_note && (
                <div className="pt-1.5 mt-1 border-t border-black/10 text-[11px]">
                  <strong>Last Q &amp; A Feedback:</strong> {selectedTask.qa_review_note}
                </div>
              )}
            </div>

            {/* Metadata Grid */}
            <div className="grid grid-cols-2 sm:grid-cols-3 gap-2.5 p-3 rounded-xl bg-[#F6F8FA] border border-slate-200 tabular-nums">
              <div>
                <div className="text-[10px] font-bold uppercase text-[#4B71BF]">Wing</div>
                <div className="font-semibold text-[#010440]">{selectedTask.campus_code || "—"}</div>
              </div>
              <div>
                <div className="text-[10px] font-bold uppercase text-[#4B71BF]">Subject / Qs</div>
                <div className="font-semibold text-[#010440]">
                  {selectedTask.subject || "—"}
                  {selectedTask.question_count ? ` · ${selectedTask.question_count} Qs` : ""}
                </div>
              </div>
              <div>
                <div className="text-[10px] font-bold uppercase text-[#4B71BF]">Deadline</div>
                <div className="font-mono text-[11px] font-semibold text-[#010440]">
                  {selectedTask.due_at_label}
                </div>
              </div>
              <div>
                <div className="text-[10px] font-bold uppercase text-[#4B71BF]">First Submitted</div>
                <div className="font-mono text-[11px] font-semibold text-[#010440]">
                  {selectedTask.submitted_at_label || "Not submitted"}
                </div>
              </div>
              <div>
                <div className="text-[10px] font-bold uppercase text-[#4B71BF]">Latest Update</div>
                <div className="font-mono text-[11px] font-semibold text-[#010440]">
                  {selectedTask.last_submitted_at_label || selectedTask.submitted_at_label || "—"}
                </div>
              </div>
              <div>
                <div className="text-[10px] font-bold uppercase text-[#4B71BF]">Delay</div>
                <div
                  className={`font-mono text-[11px] font-bold ${
                    selectedTask.late_by_label ? "text-rose-700" : "text-[#495113]"
                  }`}
                >
                  {selectedTask.late_by_label ? `+${selectedTask.late_by_label}` : "On Time"}
                </div>
              </div>
            </div>

            {selectedTask.instructions && (
              <div className="p-3 rounded-xl border border-slate-200 bg-white space-y-1">
                <div className="text-[10px] font-bold uppercase text-[#4B71BF]">
                  Instructions Given to Teacher
                </div>
                <p className="text-slate-700 leading-relaxed">{selectedTask.instructions}</p>
              </div>
            )}

            {(selectedTask.submission_note || selectedTask.submission_link) && (
              <div className="p-3 rounded-xl border border-[#99A637]/50 bg-[#99A637]/10 space-y-1.5">
                <div className="text-[10px] font-bold uppercase text-[#495113]">
                  Teacher Submission
                </div>
                <p className="text-[#010440] font-medium">
                  {selectedTask.submission_note || "Submitted without remark."}
                </p>
                {(() => {
                  const safeUrl = getSafeHttpUrl(selectedTask.submission_link);
                  return safeUrl ? (
                    <a
                      href={safeUrl}
                      target="_blank"
                      rel="noopener noreferrer"
                      className="inline-flex items-center gap-1 text-[#3B4FBF] font-bold hover:underline"
                    >
                      Open Submitted Paper Link <ExternalLink className="w-3.5 h-3.5" />
                    </a>
                  ) : null;
                })()}
              </div>
            )}

            {/* Q & A Manager Final Approval / Return Actions */}
            {canApproveQa && selectedTask.qa_review_status === "PENDING_QA_REVIEW" && (
              <div className="p-3.5 rounded-xl border border-[#3B4FBF]/30 bg-[#EEF2FF]/60 space-y-3">
                <div className="font-bold text-[#010440]">Q &amp; A Manager Decision</div>
                <label className="block space-y-1">
                  <span className="text-[10px] font-bold uppercase text-[#4B71BF]">
                    {returnMode
                      ? "Revision Feedback for Teacher *"
                      : "Approval Remark (optional) / Return Reason (if returning)"}
                  </span>
                  <textarea
                    rows={2}
                    value={reviewNote}
                    onChange={(e) => setReviewNote(e.target.value)}
                    placeholder={
                      returnMode
                        ? "Explain exact questions, typos, formatting, or answer-key issues teacher must fix..."
                        : "e.g. Checked all 45 questions & answer key. Approved for printing."
                    }
                    className="w-full px-3 py-2 rounded-lg border border-slate-200 bg-white"
                  />
                </label>

                {returnMode ? (
                  <form
                    onSubmit={(e) => void handleRequestChanges(e, selectedTask)}
                    className="space-y-2.5"
                  >
                    <label className="block space-y-0.5 max-w-xs">
                      <span className="text-[10px] font-bold text-orange-900">
                        Optional Error Count (auto-links PAPER_CORRECTION tier)
                      </span>
                      <input
                        type="number"
                        min={1}
                        max={100}
                        value={returnCorrectionCount}
                        onChange={(e) => setReturnCorrectionCount(e.target.value)}
                        placeholder="Leave blank if minor revision"
                        className="w-full px-2.5 py-1.5 rounded-lg border border-orange-300 bg-white font-mono"
                      />
                    </label>
                    <div className="flex flex-wrap items-center gap-2">
                      <button
                        type="submit"
                        disabled={actionBusy}
                        className="inline-flex items-center gap-1.5 px-4 py-2 rounded-lg border-0 bg-orange-600 hover:bg-orange-700 text-white font-bold disabled:opacity-60"
                      >
                        <RotateCcw className="w-3.5 h-3.5" />
                        {actionBusy ? "Returning..." : "Send Back for Revision"}
                      </button>
                      <button
                        type="button"
                        onClick={() => setReturnMode(false)}
                        className="px-3 py-2 rounded-lg border border-slate-200 bg-white font-semibold text-slate-700"
                      >
                        Cancel
                      </button>
                    </div>
                  </form>
                ) : (
                  <div className="flex flex-wrap items-center gap-2">
                    <button
                      type="button"
                      disabled={actionBusy}
                      onClick={() => void handleApproveFinal(selectedTask)}
                      className="inline-flex items-center gap-1.5 px-4 py-2 rounded-lg border-0 bg-[#99A637] hover:bg-[#88942e] text-[#010440] font-bold disabled:opacity-60"
                    >
                      <CheckCircle2 className="w-4 h-4" />
                      {actionBusy ? "Finalizing..." : "Approve & Finalize Paper"}
                    </button>
                    <button
                      type="button"
                      disabled={actionBusy}
                      onClick={() => setReturnMode(true)}
                      className="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-lg border border-orange-300 bg-orange-50 hover:bg-orange-100 text-orange-950 font-bold"
                    >
                      <RotateCcw className="w-3.5 h-3.5" />
                      Return for Revision
                    </button>
                  </div>
                )}
              </div>
            )}

            {/* Utility Actions: Edit / Log Corrections / Notices / Archive */}
            {selectedTask.status !== "CANCELLED" &&
              (canManagePapers || canLogCorrections || canDispatchNotices) && (
                <div className="flex flex-wrap items-center gap-1.5 pt-2 border-t border-slate-200">
                  {canManagePapers && selectedTask.status === "ASSIGNED" && (
                    <button
                      type="button"
                      onClick={() => {
                        const t = selectedTask;
                        setSelectedTaskId(null);
                        openEditDrawer(t);
                      }}
                      className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white hover:border-[#3B4FBF]/45 font-semibold text-[#010440]"
                    >
                      <Pencil className="w-3 h-3" /> Edit Deadline
                    </button>
                  )}
                  {canLogCorrections && (
                    <button
                      type="button"
                      onClick={() => setCorrOpen((v) => !v)}
                      className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-rose-200 bg-rose-50 hover:bg-rose-100 text-rose-800 font-semibold"
                    >
                      <AlertTriangle className="w-3 h-3" /> Log Corrections
                    </button>
                  )}
                  {canDispatchNotices &&
                    (selectedTask.effective_status === "OVERDUE" ||
                      selectedTask.effective_status === "SUBMITTED_LATE" ||
                      selectedTask.late_by_minutes > 0) && (
                      <button
                        type="button"
                        onClick={() => openDelayNoticeStudio(selectedTask)}
                        className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-amber-300 bg-amber-50 hover:bg-amber-100 text-amber-950 font-bold"
                      >
                        <FileText className="w-3 h-3" /> Send Delay Notice
                      </button>
                    )}
                  {canDispatchNotices && selectedTask.correction_count > 0 && (
                    <button
                      type="button"
                      onClick={() => openCorrectionNoticeStudio(selectedTask)}
                      className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-[#3B4FBF]/40 bg-[#EEF2FF] hover:bg-[#3B4FBF] hover:text-white text-[#010440] font-bold"
                    >
                      <FileText className="w-3 h-3" /> Send Correction Notice
                    </button>
                  )}
                  {canManagePapers && selectedTask.status === "ASSIGNED" && (
                    <button
                      type="button"
                      disabled={actionBusy}
                      onClick={() => void handleArchiveTask(selectedTask)}
                      className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white hover:border-rose-300 text-slate-600 font-semibold ml-auto"
                    >
                      <Archive className="w-3 h-3" /> Archive
                    </button>
                  )}
                </div>
              )}

            {canLogCorrections && corrOpen && (
              <form
                onSubmit={(e) => void handleSaveCorrection(e, selectedTask)}
                className="p-3 rounded-xl bg-rose-50/70 border border-rose-200 space-y-2"
              >
                {!canDispatchNotices && (
                  <div className="text-[11px] font-medium text-rose-900 bg-white/80 border border-rose-200 rounded-lg px-2.5 py-1.5">
                    Saving notifies Academic Head to review and issue the formal Correction Notice.
                  </div>
                )}
                <div className="grid grid-cols-1 sm:grid-cols-4 gap-2">
                  <label className="block space-y-0.5">
                    <span className="text-[10px] font-bold text-rose-900">
                      Errors (1→2, 2→3, 3→4, 4→5, 5+→10)
                    </span>
                    <input
                      type="number"
                      min={1}
                      max={100}
                      required
                      value={corrCount}
                      onChange={(e) => setCorrCount(e.target.value)}
                      className="w-full px-2 py-1.5 rounded-lg border border-rose-200 bg-white font-mono"
                    />
                  </label>
                  <label className="sm:col-span-3 block space-y-0.5">
                    <span className="text-[10px] font-bold text-rose-900">
                      Correction Note *
                    </span>
                    <input
                      type="text"
                      required
                      value={corrNote}
                      onChange={(e) => setCorrNote(e.target.value)}
                      placeholder="e.g. Q.18 key mismatch, Q.32 missing option"
                      className="w-full px-2 py-1.5 rounded-lg border border-rose-200 bg-white"
                    />
                  </label>
                </div>
                <div className="flex justify-end gap-2">
                  <button
                    type="button"
                    onClick={() => setCorrOpen(false)}
                    className="px-3 py-1 rounded-lg border border-slate-200 bg-white font-semibold"
                  >
                    Cancel
                  </button>
                  <button
                    type="submit"
                    disabled={actionBusy}
                    className="px-3 py-1 rounded-lg bg-rose-700 hover:bg-rose-800 text-white font-bold disabled:opacity-60"
                  >
                    Save Correction Rule
                  </button>
                </div>
              </form>
            )}

            {/* Penalties & Linked Notice */}
            {(selectedTask.delay_penalty ||
              selectedTask.correction_penalty ||
              selectedTask.linked_notice ||
              selectedTask.correction_note) && (
              <div className="p-3 rounded-xl border border-slate-200 bg-white space-y-2">
                <div className="text-[10px] font-bold uppercase text-[#4B71BF]">
                  Linked Fault Rules &amp; Notices
                </div>
                <div className="flex flex-wrap gap-1.5 text-[11px]">
                  {selectedTask.delay_penalty && (
                    <span className="px-2 py-0.5 rounded-lg bg-amber-50 border border-amber-300 text-amber-900 font-mono font-bold">
                      {selectedTask.delay_penalty.rule_code}: +{selectedTask.delay_penalty.total_points} pt (
                      {selectedTask.delay_penalty.status})
                    </span>
                  )}
                  {selectedTask.correction_penalty && (
                    <span className="px-2 py-0.5 rounded-lg bg-rose-50 border border-rose-300 text-rose-800 font-mono font-bold">
                      {selectedTask.correction_penalty.rule_code}: +{selectedTask.correction_penalty.total_points} pt (
                      {selectedTask.correction_penalty.status})
                    </span>
                  )}
                  {selectedTask.linked_notice &&
                    (canDispatchNotices ? (
                      <Link
                        href="/notices"
                        className="px-2 py-0.5 rounded-lg bg-[#EEF2FF] border border-[#3B4FBF]/30 text-[#010440] font-semibold hover:underline"
                      >
                        Notice {selectedTask.linked_notice.reference_no || `#${selectedTask.linked_notice.id}`} ·{" "}
                        {selectedTask.linked_notice.reply_status || "SENT"}
                      </Link>
                    ) : (
                      <span className="px-2 py-0.5 rounded-lg bg-[#EEF2FF] border border-[#3B4FBF]/30 text-[#010440] font-semibold">
                        Notice {selectedTask.linked_notice.reference_no || `#${selectedTask.linked_notice.id}`} ·{" "}
                        {selectedTask.linked_notice.reply_status || "SENT"}
                      </span>
                    ))}
                </div>
                {selectedTask.correction_note && (
                  <p className="text-[11px] text-rose-900">{selectedTask.correction_note}</p>
                )}
              </div>
            )}

            {/* Complete Review Audit History */}
            {(selectedTask.qa_review_history?.length || 0) > 0 && (
              <div className="p-3 rounded-xl border border-slate-200 bg-white space-y-2">
                <div className="text-[10px] font-bold uppercase text-[#4B71BF] inline-flex items-center gap-1">
                  <History className="w-3.5 h-3.5" />
                  Audit Timeline ({selectedTask.qa_review_history?.length})
                </div>
                <div className="space-y-2">
                  {[...(selectedTask.qa_review_history || [])].reverse().map((ev, idx) => (
                    <div
                      key={`${ev.action}-${ev.at_iso}-${idx}`}
                      className="pl-3 border-l-2 border-[#3B4FBF]/40 space-y-0.5"
                    >
                      <div className="flex flex-wrap items-center justify-between gap-1 font-semibold text-[#010440]">
                        <span>{ev.action.replace(/_/g, " ")}</span>
                        <span className="font-mono text-[10px] text-slate-600">{ev.at_ist}</span>
                      </div>
                      <div className="text-[11px] text-slate-700">
                        {ev.actor_name}
                        {ev.actor_role ? ` (${ev.actor_role})` : ""}
                      </div>
                      {ev.note && <div className="text-[11px] text-slate-700">{ev.note}</div>}
                    </div>
                  ))}
                </div>
              </div>
            )}
          </div>
        )}
      </SideDrawer>

      {/* Assign / Edit Question Paper Drawer */}
      {canManagePapers && (
      <SideDrawer
        open={formDrawerOpen}
        onClose={() => setFormDrawerOpen(false)}
        title={editingTaskId ? "Edit Question Paper Task" : "Assign Question Paper Task"}
        subtitle="Teachers will submit first; submission becomes final only after Q & A Manager approval."
        widthClass="max-w-xl"
      >
        <form onSubmit={(e) => void handleSavePaper(e)} className="space-y-3 text-xs">
          {!editingTaskId && (
            <div className="space-y-1">
              <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                Teacher (Faculty) *
              </span>
              <FlatSelect
                value={formFacultyId}
                options={facultyOptions}
                placeholder="Select teacher..."
                searchPlaceholder="Search teacher code or name..."
                searchable
                onChange={(val) => {
                  setFormFacultyId(val);
                  const chosen = meta?.faculty?.find((f) => String(f.id) === val);
                  if (chosen) {
                    if (!restrictedCampusId && chosen.home_campus_id) {
                      setFormCampusId(String(chosen.home_campus_id));
                    }
                    if (!formSubject && chosen.subject) setFormSubject(chosen.subject);
                  }
                }}
              />
            </div>
          )}

          <label className="block space-y-0.5">
            <span className="text-[10px] font-bold uppercase text-[#4B71BF]">Paper Title *</span>
            <input
              type="text"
              required
              value={formTitle}
              onChange={(e) => setFormTitle(e.target.value)}
              placeholder="e.g. NEET Minor Test-10 Physics Question Paper"
              className="w-full px-3 py-2 rounded-lg border border-slate-200 bg-white"
            />
          </label>

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
            <label className="block space-y-0.5">
              <span className="text-[10px] font-bold uppercase text-[#4B71BF]">Exam Type</span>
              <select
                value={formExamType}
                onChange={(e) => setFormExamType(e.target.value)}
                className="w-full px-2.5 py-2 rounded-lg border border-slate-200 bg-white"
              >
                <option value="Minor Test">Minor Test</option>
                <option value="Major Test">Major Test</option>
                <option value="Practice Sheet / DPP">Practice Sheet / DPP</option>
                <option value="Revision / Part Test">Revision / Part Test</option>
                <option value="Board Pattern Paper">Board Pattern Paper</option>
                <option value="Other">Other</option>
              </select>
            </label>
            <label className="block space-y-0.5">
              <span className="text-[10px] font-bold uppercase text-[#4B71BF]">
                Deadline (IST) *
              </span>
              <input
                type="datetime-local"
                required
                value={formDueAt}
                onChange={(e) => setFormDueAt(e.target.value)}
                className="w-full px-2.5 py-2 rounded-lg border border-slate-200 bg-white font-mono"
              />
            </label>
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
            <div className="space-y-0.5">
              <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Wing</span>
              <FlatSelect
                value={formCampusId}
                disabled={Boolean(restrictedCampusId) || campusOptions.length <= 1}
                options={campusOptions}
                placeholder="Select wing..."
                onChange={(val) => setFormCampusId(val)}
              />
            </div>
            <div className="space-y-0.5">
              <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                Batch / Group
              </span>
              <FlatSelect
                value={formBatchLabel}
                options={batchOptions}
                placeholder="Select or type batch..."
                allowCustom
                searchable
                clearable
                onChange={(val) => setFormBatchLabel(val)}
              />
            </div>
          </div>

          <div className="grid grid-cols-2 gap-2.5">
            <div className="space-y-0.5">
              <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Subject</span>
              <FlatSelect
                value={formSubject}
                options={subjectOptions}
                placeholder="Subject..."
                allowCustom
                searchable
                clearable
                onChange={(val) => setFormSubject(val)}
              />
            </div>
            <label className="block space-y-0.5">
              <span className="text-[10px] font-bold uppercase text-[#4B71BF]">Questions</span>
              <input
                type="number"
                min={1}
                max={1000}
                value={formQuestionCount}
                onChange={(e) => setFormQuestionCount(e.target.value)}
                className="w-full px-2.5 py-2 rounded-lg border border-slate-200 bg-white font-mono"
              />
            </label>
          </div>

          <label className="block space-y-0.5">
            <span className="text-[10px] font-bold uppercase text-[#4B71BF]">Instructions</span>
            <textarea
              rows={3}
              value={formInstructions}
              onChange={(e) => setFormInstructions(e.target.value)}
              placeholder="Syllabus scope, difficulty ratio, bilingual/answer-key checklist..."
              className="w-full px-3 py-2 rounded-lg border border-slate-200 bg-white"
            />
          </label>

          <div className="flex justify-end gap-2 pt-2">
            <button
              type="button"
              onClick={() => setFormDrawerOpen(false)}
              className="px-3.5 py-2 rounded-lg border border-slate-200 bg-white font-semibold text-slate-700"
            >
              Cancel
            </button>
            <button
              type="submit"
              disabled={savingForm}
              className="inline-flex items-center gap-1.5 px-4 py-2 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white font-bold disabled:opacity-60"
            >
              <Send className="w-3.5 h-3.5" />
              {savingForm ? "Saving..." : editingTaskId ? "Update Task" : "Assign & Notify Teacher"}
            </button>
          </div>
        </form>
      </SideDrawer>
      )}

      {/* Inline Notice Studio Drawer for Question Paper Delay / Correction Notices */}
      {canDispatchNotices && studioOpen && (
        <NoticeStudioDrawer
          open={studioOpen}
          onClose={() => {
            setStudioOpen(false);
            setStudioFacultyId(undefined);
            setStudioPrefill(null);
          }}
          meta={meta}
          user={user}
          defaultDate={getTodayIstYmd()}
          presetFacultyId={studioFacultyId}
          paperPrefill={studioPrefill}
          zIndexClass="z-[60]"
          onIssued={async (msg) => {
            setBanner({ type: "ok", text: msg });
            await loadTasks();
          }}
        />
      )}
    </AppShell>
  );
}
