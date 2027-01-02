"use client";

import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import {
  AlertTriangle,
  Archive,
  CheckCircle2,
  Clock,
  ExternalLink,
  FilePlus2,
  FileText,
  Lock,
  Pencil,
  RotateCcw,
  Send,
  ShieldCheck,
} from "lucide-react";
import { FlatSelect, type FlatSelectOption } from "@/components/FlatSelect";
import type { QuestionPaperNoticePrefill } from "@/components/NoticeStudioDrawer";
import { SideDrawer } from "@/components/SideDrawer";
import { ApiError, apiRequest, getSafeHttpUrl } from "@/lib/api";
import { getTodayIstYmd } from "@/lib/dateIst";
import type { BootstrapData, QuestionPaperSummary, QuestionPaperTaskItem } from "@/lib/types";

function escapeHtmlBasic(str: string): string {
  return str
    .replace(/&/g, "&amp;")
    .replace(/</g, "&lt;")
    .replace(/>/g, "&gt;")
    .replace(/"/g, "&quot;");
}

function statusChip(eff: string): string {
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
      return "bg-[#3B4FBF]/10 border-[#3B4FBF]/40 text-[#3B4FBF]";
  }
}

export function QuestionPaperTaskDrawer({
  open,
  onClose,
  meta = null,
  restrictedCampusId = null,
  facultyId,
  facultyCode,
  facultyName,
  homeCampusId,
  defaultSubject,
  canIssueNotice,
  canApproveQa = false,
  onOpenNoticeStudio,
  onSummaryChanged,
}: {
  open: boolean;
  onClose: () => void;
  meta?: BootstrapData | null;
  restrictedCampusId?: number | null;
  facultyId: number;
  facultyCode: string;
  facultyName: string;
  homeCampusId?: number | null;
  defaultSubject?: string | null;
  canIssueNotice: boolean;
  canApproveQa?: boolean;
  onOpenNoticeStudio: (prefill: QuestionPaperNoticePrefill) => void;
  onSummaryChanged?: (summary: QuestionPaperSummary) => void;
}) {
  const [tasks, setTasks] = useState<QuestionPaperTaskItem[]>([]);
  const [summary, setSummary] = useState<QuestionPaperSummary>({
    total: 0,
    pending: 0,
    overdue: 0,
    on_time: 0,
    late: 0,
    corrections: 0,
  });
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState<{ type: "ok" | "err"; text: string } | null>(null);

  // Assign / Edit form
  const [formOpen, setFormOpen] = useState(false);
  const [editingTaskId, setEditingTaskId] = useState<number | null>(null);
  const [selectedCampusId, setSelectedCampusId] = useState<number>(
    () => restrictedCampusId || homeCampusId || meta?.campuses?.[0]?.id || 0
  );
  const [title, setTitle] = useState("");
  const [examType, setExamType] = useState("Minor Test");
  const [batchLabel, setBatchLabel] = useState("");
  const [subject, setSubject] = useState(defaultSubject || "");
  const [questionCount, setQuestionCount] = useState("45");
  const [dueAt, setDueAt] = useState(() => `${getTodayIstYmd()}T18:00`);
  const [instructions, setInstructions] = useState("");
  const [saving, setSaving] = useState(false);

  const effectiveCampusId = restrictedCampusId || selectedCampusId || homeCampusId || meta?.campuses?.[0]?.id || 0;

  const { campusOptions, selectedCampusObj, batchOptions, subjectOptions } = useMemo(() => {
    const campuses = meta?.campuses || [];
    const allowedCampuses = campuses.filter((c) => !restrictedCampusId || c.id === restrictedCampusId);
    const campusById = new Map(campuses.map((c) => [c.id, c]));

    const cOpts: FlatSelectOption[] = allowedCampuses.map((c) => ({
      value: String(c.id),
      code: c.code,
      label: c.academic_head_name ? `${c.name} — AH: ${c.academic_head_name}` : c.name,
      sublabel: c.short_name || undefined,
    }));

    const curCampus = campusById.get(effectiveCampusId) || allowedCampuses[0] || null;

    const batches = (meta?.batches || []).filter(
      (b) => !restrictedCampusId || b.campus_id === restrictedCampusId
    );
    const sortedBatches = [...batches].sort((a, b) => {
      const aPri = effectiveCampusId && a.campus_id === effectiveCampusId ? 0 : 1;
      const bPri = effectiveCampusId && b.campus_id === effectiveCampusId ? 0 : 1;
      if (aPri !== bPri) return aPri - bPri;
      return a.name.localeCompare(b.name);
    });
    const bOpts: FlatSelectOption[] = sortedBatches.map((b) => {
      const cCode = campusById.get(b.campus_id)?.code;
      return {
        value: b.name,
        code: cCode,
        label: b.name,
        sublabel: b.short_class_label || undefined,
      };
    });

    const subSet = new Set<string>(["Physics", "Chemistry", "Botany", "Zoology", "Mathematics"]);
    if (defaultSubject?.trim()) subSet.add(defaultSubject.trim());
    for (const f of meta?.faculty || []) {
      const s = f.subject?.trim();
      if (s) subSet.add(s);
    }
    const sOpts: FlatSelectOption[] = Array.from(subSet)
      .sort((a, b) => a.localeCompare(b))
      .map((s) => ({ value: s, label: s }));

    return {
      campusOptions: cOpts,
      selectedCampusObj: curCampus,
      batchOptions: bOpts,
      subjectOptions: sOpts,
    };
  }, [meta, restrictedCampusId, effectiveCampusId, defaultSubject]);

  // Correction inline panel
  const [corrTaskId, setCorrTaskId] = useState<number | null>(null);
  const [corrCount, setCorrCount] = useState("1");
  const [corrNote, setCorrNote] = useState("");
  const [corrBusy, setCorrBusy] = useState(false);

  // Q & A Manager return-for-revision inline panel
  const [returnTaskId, setReturnTaskId] = useState<number | null>(null);
  const [returnNote, setReturnNote] = useState("");
  const [returnBusy, setReturnBusy] = useState(false);

  const onSummaryChangedRef = useRef(onSummaryChanged);
  useEffect(() => {
    onSummaryChangedRef.current = onSummaryChanged;
  }, [onSummaryChanged]);

  const loadTasks = useCallback(async () => {
    if (!open || !facultyId) return;
    setBusy(true);
    try {
      const res = await apiRequest<{
        success: boolean;
        data: { tasks: QuestionPaperTaskItem[]; summary: QuestionPaperSummary };
      }>(`/question-papers?faculty_id=${facultyId}`);
      setTasks(res.data?.tasks || []);
      if (res.data?.summary) {
        setSummary(res.data.summary);
        onSummaryChangedRef.current?.(res.data.summary);
      }
    } catch (err) {
      setMsg({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to load question paper tasks.",
      });
    } finally {
      setBusy(false);
    }
  }, [open, facultyId]);

  useEffect(() => {
    if (!open) return;
    let cancelled = false;
    const timer = window.setTimeout(() => {
      if (cancelled) return;
      setMsg(null);
      setSubject(defaultSubject || "");
      void loadTasks();
    }, 0);
    return () => {
      cancelled = true;
      window.clearTimeout(timer);
    };
  }, [open, facultyId, defaultSubject, loadTasks]);

  function openNewForm() {
    setEditingTaskId(null);
    setSelectedCampusId(restrictedCampusId || homeCampusId || meta?.campuses?.[0]?.id || 0);
    setTitle("");
    setExamType("Minor Test");
    setBatchLabel("");
    setSubject(defaultSubject || "");
    setQuestionCount("45");
    setDueAt(`${getTodayIstYmd()}T18:00`);
    setInstructions("");
    setFormOpen(true);
  }

  function openEditForm(t: QuestionPaperTaskItem) {
    setEditingTaskId(t.id);
    setSelectedCampusId(restrictedCampusId || t.campus_id || homeCampusId || meta?.campuses?.[0]?.id || 0);
    setTitle(t.title);
    setExamType(t.exam_type || "Minor Test");
    setBatchLabel(t.batch_label || "");
    setSubject(t.subject || defaultSubject || "");
    setQuestionCount(t.question_count ? String(t.question_count) : "");
    setDueAt(t.due_at_input || `${getTodayIstYmd()}T18:00`);
    setInstructions(t.instructions || "");
    setFormOpen(true);
  }

  async function handleSaveTask(e: React.FormEvent) {
    e.preventDefault();
    if (!title.trim() || !dueAt) {
      setMsg({ type: "err", text: "Paper title and deadline date/time are required." });
      return;
    }
    setSaving(true);
    setMsg(null);
    try {
      const payload = {
        faculty_id: facultyId,
        campus_id: effectiveCampusId > 0 ? effectiveCampusId : undefined,
        title: title.trim(),
        exam_type: examType.trim() || "Minor Test",
        batch_label: batchLabel.trim() || null,
        subject: subject.trim() || null,
        question_count: questionCount.trim() ? Number(questionCount) : null,
        due_at: dueAt,
        instructions: instructions.trim() || null,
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
      setFormOpen(false);
      setEditingTaskId(null);
      setMsg({ type: "ok", text: res.message || "Question paper task saved & teacher notified." });
      await loadTasks();
    } catch (err) {
      setMsg({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to save question paper task.",
      });
    } finally {
      setSaving(false);
    }
  }

  async function handleVerify(t: QuestionPaperTaskItem) {
    setMsg(null);
    try {
      const res = await apiRequest<{ message?: string }>(`/question-papers/${t.id}/approve`, {
        method: "POST",
      });
      setMsg({ type: "ok", text: res.message || "Approved & finalized by Q & A Manager." });
      await loadTasks();
    } catch (err) {
      setMsg({ type: "err", text: err instanceof ApiError ? err.message : "Approval failed." });
    }
  }

  async function handleRequestChanges(e: React.FormEvent, t: QuestionPaperTaskItem) {
    e.preventDefault();
    if (returnNote.trim().length < 3) {
      setMsg({ type: "err", text: "Enter revision feedback (min 3 characters)." });
      return;
    }
    setReturnBusy(true);
    setMsg(null);
    try {
      const res = await apiRequest<{ message?: string }>(
        `/question-papers/${t.id}/request-changes`,
        {
          method: "POST",
          body: JSON.stringify({ qa_review_note: returnNote.trim() }),
        }
      );
      setReturnTaskId(null);
      setReturnNote("");
      setMsg({ type: "ok", text: res.message || "Returned to teacher for revision." });
      await loadTasks();
    } catch (err) {
      setMsg({ type: "err", text: err instanceof ApiError ? err.message : "Return failed." });
    } finally {
      setReturnBusy(false);
    }
  }

  async function handleCancel(t: QuestionPaperTaskItem) {
    setMsg(null);
    try {
      const res = await apiRequest<{ message?: string }>(`/question-papers/${t.id}/cancel`, {
        method: "POST",
      });
      setMsg({ type: "ok", text: res.message || "Task archived." });
      await loadTasks();
    } catch (err) {
      setMsg({ type: "err", text: err instanceof ApiError ? err.message : "Archive failed." });
    }
  }

  async function handleSaveCorrection(e: React.FormEvent, t: QuestionPaperTaskItem) {
    e.preventDefault();
    if (!corrNote.trim()) {
      setMsg({ type: "err", text: "Enter correction details before saving." });
      return;
    }
    setCorrBusy(true);
    setMsg(null);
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
      setCorrTaskId(null);
      setCorrNote("");
      setMsg({
        type: "ok",
        text: canIssueNotice
          ? "Corrections saved — Notice Studio opened prefilled. Review and click Send."
          : res.message || "Corrections logged.",
      });
      await loadTasks();
      if (canIssueNotice && res.data) {
        triggerCorrectionNotice(res.data);
      }
    } catch (err) {
      setMsg({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to log corrections.",
      });
    } finally {
      setCorrBusy(false);
    }
  }

  function triggerDelayNotice(t: QuestionPaperTaskItem) {
    const ruleCode = t.late_by_minutes > 1440 ? "PAPER_DELAY_OVER_1D" : "PAPER_DELAY";
    const delayLabel = t.late_by_label || "past deadline";
    onOpenNoticeStudio({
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
        `<p>Timely paper preparation is critical for test-cell review, proofreading, and printing schedules. You are advised to adhere strictly to allotted submission timelines going forward.</p>`,
        `<p>Please acknowledge this notice or submit your clarification within the reply window.</p>`,
      ].join("\n"),
      actionRequired: "Submit pending paper immediately and coordinate with Academic Head / Test Cell.",
    });
  }

  function triggerCorrectionNotice(t: QuestionPaperTaskItem) {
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
    onOpenNoticeStudio({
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
  }

  return (
    <SideDrawer
      open={open}
      onClose={onClose}
      title={`Question Paper Tasks — ${facultyCode} (${facultyName})`}
      subtitle="Standalone paper preparation deadlines (independent of classroom timetable schedule)"
      widthClass="max-w-3xl"
    >
      <div className="space-y-3 text-xs">
        {msg && (
          <div
            className={`px-3 py-2 rounded-lg border font-semibold flex items-center justify-between gap-2 ${
              msg.type === "ok"
                ? "bg-[#99A637]/15 border-[#99A637] text-[#010440]"
                : "bg-rose-50 border-rose-300 text-rose-800"
            }`}
          >
            <span>{msg.text}</span>
            <button type="button" onClick={() => setMsg(null)} className="text-[10px] underline shrink-0">
              Close
            </button>
          </div>
        )}

        {/* Summary KPI Strip & Assign Button */}
        <div className="flex flex-wrap items-center justify-between gap-2 p-3 rounded-lg bg-[#F6F8FA] border border-slate-200">
          <div className="flex flex-wrap items-center gap-1.5 tabular-nums">
            <span className="px-2 py-0.5 rounded-lg bg-white border border-slate-200 font-bold text-[#010440]">
              Total: {summary.total}
            </span>
            <span className="px-2 py-0.5 rounded-lg bg-[#3B4FBF]/10 border border-[#3B4FBF]/30 font-bold text-[#3B4FBF]">
              Pending: {summary.pending}
            </span>
            <span
              className={`px-2 py-0.5 rounded-lg border font-bold ${
                summary.overdue > 0
                  ? "bg-rose-50 border-rose-300 text-rose-800"
                  : "bg-white border-slate-200 text-slate-700"
              }`}
            >
              Overdue: {summary.overdue}
            </span>
            <span className="px-2 py-0.5 rounded-lg bg-[#99A637]/20 border border-[#99A637]/60 font-bold text-[#010440]">
              On Time: {summary.on_time}
            </span>
            <span className="px-2 py-0.5 rounded-lg bg-amber-50 border border-amber-300 font-bold text-amber-900">
              Late: {summary.late}
            </span>
            <span className="px-2 py-0.5 rounded-lg bg-white border border-slate-200 font-bold text-[#010440]">
              Corrections: {summary.corrections}
            </span>
          </div>
          <button
            type="button"
            onClick={() => (formOpen ? setFormOpen(false) : openNewForm())}
            className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border-0 bg-[#010440] hover:bg-[#3B4FBF] text-white text-xs font-bold whitespace-nowrap btn-tactile"
          >
            <FilePlus2 className="w-3.5 h-3.5" />
            {formOpen ? "Hide Assign Form" : "Assign Question Paper"}
          </button>
        </div>

        {/* Assign / Edit Question Paper Form */}
        {formOpen && (
          <form
            onSubmit={(e) => void handleSaveTask(e)}
            className="p-3.5 rounded-lg bg-[#EEF2FF]/60 border border-[#3B4FBF]/30 space-y-2.5"
          >
            <div className="font-bold text-[#010440] flex items-center justify-between gap-2">
              <span>{editingTaskId ? "Edit Question Paper Task" : "Assign New Question Paper Task"}</span>
              <span className="text-[10px] font-normal text-slate-700">
                Pushes direct task alert to teacher (independent of timetable)
              </span>
            </div>
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
              <label className="sm:col-span-2 block space-y-0.5">
                <span className="text-[10px] font-bold uppercase text-[#4B71BF]">Paper Title *</span>
                <input
                  type="text"
                  required
                  value={title}
                  onChange={(e) => setTitle(e.target.value)}
                  placeholder="e.g. NEET Minor Test-08 Chemistry Question Paper"
                  className="w-full px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white"
                />
              </label>
              <label className="block space-y-0.5">
                <span className="text-[10px] font-bold uppercase text-[#4B71BF]">Exam Type</span>
                <select
                  value={examType}
                  onChange={(e) => setExamType(e.target.value)}
                  className="w-full px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white"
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
                <span className="text-[10px] font-bold uppercase text-[#4B71BF]">Deadline (Date &amp; Time IST) *</span>
                <input
                  type="datetime-local"
                  required
                  value={dueAt}
                  onChange={(e) => setDueAt(e.target.value)}
                  className="w-full px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white font-mono"
                />
              </label>
              <div className="block space-y-0.5">
                <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                  Wing / Academic Head
                </span>
                {campusOptions.length > 0 ? (
                  <FlatSelect
                    value={String(effectiveCampusId || "")}
                    disabled={Boolean(restrictedCampusId) || campusOptions.length === 1}
                    options={campusOptions}
                    placeholder="Select Wing / Academic Head..."
                    searchPlaceholder="Search wing or AH..."
                    searchable={campusOptions.length > 5}
                    onChange={(val) => setSelectedCampusId(Number(val))}
                  />
                ) : (
                  <div className="px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white text-slate-700">
                    Home Wing
                  </div>
                )}
                {selectedCampusObj?.academic_head_name && (
                  <div className="text-[10px] text-slate-700">
                    AH: <strong className="text-[#010440]">{selectedCampusObj.academic_head_name}</strong>
                    {selectedCampusObj.academic_head_phone ? ` (${selectedCampusObj.academic_head_phone})` : ""}
                  </div>
                )}
              </div>
              <div className="block space-y-0.5">
                <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                  Batch / Target Group
                </span>
                <FlatSelect
                  value={batchLabel}
                  options={batchOptions}
                  placeholder="Select batch or type target..."
                  searchPlaceholder="Search batch or type custom..."
                  allowCustom
                  searchable
                  clearable
                  emptyText="Type custom batch / target group"
                  onChange={(val) => setBatchLabel(val)}
                />
              </div>
              <div className="grid grid-cols-2 gap-2 sm:col-span-2">
                <div className="block space-y-0.5">
                  <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">Subject</span>
                  <FlatSelect
                    value={subject}
                    options={subjectOptions}
                    placeholder="Select or type subject..."
                    searchPlaceholder="Search subject or type custom..."
                    allowCustom
                    searchable
                    clearable
                    emptyText="Type subject name above"
                    onChange={(val) => setSubject(val)}
                  />
                </div>
                <label className="block space-y-0.5">
                  <span className="text-[10px] font-bold uppercase text-[#4B71BF]">Questions</span>
                  <input
                    type="number"
                    min={1}
                    max={1000}
                    value={questionCount}
                    onChange={(e) => setQuestionCount(e.target.value)}
                    placeholder="45"
                    className="w-full px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white font-mono"
                  />
                </label>
              </div>
              <label className="sm:col-span-2 block space-y-0.5">
                <span className="text-[10px] font-bold uppercase text-[#4B71BF]">Syllabus / Formatting Instructions</span>
                <textarea
                  rows={2}
                  value={instructions}
                  onChange={(e) => setInstructions(e.target.value)}
                  placeholder="Chapters covered, difficulty split, bilingual/answer key requirement..."
                  className="w-full px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white"
                />
              </label>
            </div>
            <div className="flex justify-end gap-2">
              <button
                type="button"
                onClick={() => setFormOpen(false)}
                className="px-3 py-1.5 rounded-lg border border-slate-200 bg-white font-semibold text-slate-700"
              >
                Cancel
              </button>
              <button
                type="submit"
                disabled={saving}
                className="inline-flex items-center gap-1.5 px-4 py-1.5 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white font-bold disabled:opacity-60"
              >
                <Send className="w-3.5 h-3.5" />
                {saving ? "Saving..." : editingTaskId ? "Update Deadline" : "Assign & Notify Teacher"}
              </button>
            </div>
          </form>
        )}

        {/* Task List */}
        {busy && tasks.length === 0 ? (
          <div className="p-6 text-center text-slate-600">Loading question paper tasks...</div>
        ) : tasks.length === 0 ? (
          <div className="p-6 rounded-lg border border-dashed border-slate-300 text-center text-slate-600">
            No standalone question paper tasks assigned to {facultyCode} yet. Click{" "}
            <strong>Assign Question Paper</strong> above to assign one.
          </div>
        ) : (
          <div className="space-y-2.5">
            {tasks.map((t) => {
              const showDelayNoticeBtn =
                canIssueNotice &&
                (t.effective_status === "OVERDUE" || t.effective_status === "SUBMITTED_LATE" || t.late_by_minutes > 0);
              return (
                <div
                  key={t.id}
                  className={`p-3 rounded-lg border space-y-2 ${
                    t.effective_status === "OVERDUE"
                      ? "bg-rose-50/50 border-rose-300"
                      : "bg-white border-slate-200"
                  }`}
                >
                  <div className="flex flex-wrap items-start justify-between gap-2">
                    <div className="space-y-0.5 min-w-0 flex-1">
                      <div className="flex flex-wrap items-center gap-1.5">
                        <span className={`px-2 py-0.5 rounded-lg border text-[10px] font-bold ${statusChip(t.effective_status)}`}>
                          {t.effective_status_label}
                        </span>
                        {t.is_final && (
                          <span className="inline-flex items-center gap-0.5 px-1.5 py-0.5 rounded-lg bg-[#010440] text-white text-[10px] font-bold">
                            <Lock className="w-2.5 h-2.5" /> FINAL
                          </span>
                        )}
                        {t.qa_review_status === "PENDING_QA_REVIEW" && (
                          <span className="px-1.5 py-0.5 rounded-lg bg-amber-100 border border-amber-300 text-amber-950 text-[10px] font-bold">
                            NOT FINAL YET
                          </span>
                        )}
                        {(t.revision_count ?? 0) > 0 && (
                          <span className="px-1.5 py-0.5 rounded-lg bg-orange-100 border border-orange-300 text-orange-900 text-[10px] font-bold">
                            Rev #{t.revision_count}
                          </span>
                        )}
                        <span className="px-1.5 py-0.5 rounded-lg bg-[#F6F8FA] border border-slate-200 text-[10px] font-semibold text-[#010440]">
                          {t.exam_type}
                        </span>
                        {t.batch_label && (
                          <span className="text-[10px] font-mono text-[#3B4FBF] font-bold">
                            {t.batch_label}
                          </span>
                        )}
                        {t.subject && (
                          <span className="text-[10px] text-slate-700">· {t.subject}</span>
                        )}
                        {t.question_count && (
                          <span className="text-[10px] font-mono text-slate-600">· {t.question_count} Qs</span>
                        )}
                      </div>
                      <div className="font-bold text-[#010440] text-sm">{t.title}</div>
                    </div>
                    <div className="text-right font-mono text-[10px] shrink-0">
                      <div className="text-[#010440] font-bold flex items-center justify-end gap-1">
                        <Clock className="w-3 h-3 text-[#3B4FBF]" />
                        Due: {t.due_at_label}
                      </div>
                      {t.submitted_at_label && (
                        <div className={t.is_late ? "text-amber-800 font-bold" : "text-[#495113] font-bold"}>
                          Submitted: {t.submitted_at_label}
                        </div>
                      )}
                      {t.late_by_label && (
                        <div className="text-rose-700 font-bold">
                          Delay: +{t.late_by_label}
                        </div>
                      )}
                    </div>
                  </div>

                  {t.instructions && (
                    <div className="text-[11px] text-slate-700 bg-[#F6F8FA] px-2.5 py-1.5 rounded-lg border border-slate-200/70">
                      <strong className="text-[#010440]">Instructions:</strong> {t.instructions}
                    </div>
                  )}

                  {(t.submission_note || t.submission_link) && (
                    <div className="text-[11px] text-[#010440] bg-[#99A637]/10 px-2.5 py-1.5 rounded-lg border border-[#99A637]/30 flex flex-wrap items-center justify-between gap-2">
                      <span>
                        <strong>Teacher Submission Note:</strong> {t.submission_note || "Submitted"}
                      </span>
                      {(() => {
                        const safeLink = getSafeHttpUrl(t.submission_link);
                        return safeLink ? (
                          <a
                            href={safeLink}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="inline-flex items-center gap-1 text-[#3B4FBF] font-bold hover:underline"
                          >
                            Open Link <ExternalLink className="w-3 h-3" />
                          </a>
                        ) : null;
                      })()}
                    </div>
                  )}

                  {/* Linked Fault Points & Notice Chips */}
                  {(t.delay_penalty || t.correction_penalty || t.linked_notice || t.correction_count > 0) && (
                    <div className="flex flex-wrap items-center gap-1.5 text-[10px]">
                      {t.delay_penalty && (
                        <span className="px-2 py-0.5 rounded-lg bg-amber-50 border border-amber-300 text-amber-900 font-bold font-mono">
                          {t.delay_penalty.rule_code}: +{t.delay_penalty.total_points} pt ({t.delay_penalty.status})
                        </span>
                      )}
                      {t.correction_count > 0 && (
                        <span className="px-2 py-0.5 rounded-lg bg-rose-50 border border-rose-300 text-rose-800 font-bold">
                          Corrections: {t.correction_count}
                          {t.correction_penalty ? ` (${t.correction_penalty.rule_code}: +${t.correction_penalty.total_points} pt)` : ""}
                        </span>
                      )}
                      {t.linked_notice && (
                        <span className="px-2 py-0.5 rounded-lg bg-[#EEF2FF] border border-[#3B4FBF]/30 text-[#010440] font-semibold">
                          Notice {t.linked_notice.reference_no || `#${t.linked_notice.id}`} · {t.linked_notice.reply_status || "SENT"}
                        </span>
                      )}
                    </div>
                  )}

                  {t.qa_review_note && (
                    <div className={`text-[11px] px-2.5 py-1.5 rounded-lg border ${
                      t.qa_review_status === "CHANGES_REQUESTED"
                        ? "bg-orange-50 border-orange-300 text-orange-950"
                        : "bg-[#99A637]/10 border-[#99A637]/40 text-[#010440]"
                    }`}>
                      <strong>Q &amp; A Manager Feedback{t.qa_reviewed_by_name ? ` (${t.qa_reviewed_by_name})` : ""}:</strong>{" "}
                      {t.qa_review_note}
                    </div>
                  )}

                  {t.correction_note && (
                    <div className="text-[11px] text-rose-900 bg-rose-50/70 px-2.5 py-1.5 rounded-lg border border-rose-200">
                      <strong>Correction Note:</strong> {t.correction_note}
                    </div>
                  )}

                  {/* Actions */}
                  {t.status !== "CANCELLED" && (
                    <div className="flex flex-wrap items-center gap-1.5 pt-1 border-t border-slate-100">
                      {t.status === "ASSIGNED" && (
                        <button
                          type="button"
                          onClick={() => openEditForm(t)}
                          className="inline-flex items-center gap-1 px-2 py-1 rounded-lg border border-slate-200 bg-white hover:border-[#3B4FBF]/50 text-[#010440] text-[11px] font-semibold"
                        >
                          <Pencil className="w-3 h-3" /> Edit Deadline
                        </button>
                      )}
                      {canApproveQa && (t.status === "SUBMITTED_ON_TIME" || t.status === "SUBMITTED_LATE") && (
                        <>
                          <button
                            type="button"
                            onClick={() => void handleVerify(t)}
                            className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border-0 bg-[#99A637] hover:bg-[#88942e] text-[#010440] text-[11px] font-bold"
                          >
                            <ShieldCheck className="w-3.5 h-3.5" /> Approve &amp; Finalize
                          </button>
                          <button
                            type="button"
                            onClick={() => {
                              setReturnTaskId(returnTaskId === t.id ? null : t.id);
                              setReturnNote("");
                            }}
                            className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border border-orange-300 bg-orange-50 hover:bg-orange-100 text-orange-950 text-[11px] font-semibold"
                          >
                            <RotateCcw className="w-3 h-3" /> Return for Revision
                          </button>
                        </>
                      )}
                      <button
                        type="button"
                        onClick={() => {
                          setCorrTaskId(corrTaskId === t.id ? null : t.id);
                          setCorrCount(String(Math.max(1, t.correction_count || 1)));
                          setCorrNote(t.correction_note || "");
                        }}
                        className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border border-rose-200 bg-rose-50 hover:bg-rose-100 text-rose-800 text-[11px] font-semibold"
                      >
                        <AlertTriangle className="w-3 h-3" /> Log Corrections
                      </button>
                      {showDelayNoticeBtn && (
                        <button
                          type="button"
                          onClick={() => triggerDelayNotice(t)}
                          className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border border-amber-300 bg-amber-50 hover:bg-amber-100 text-amber-950 text-[11px] font-bold"
                        >
                          <FileText className="w-3 h-3" /> Send Delay Notice
                        </button>
                      )}
                      {canIssueNotice && t.correction_count > 0 && (
                        <button
                          type="button"
                          onClick={() => triggerCorrectionNotice(t)}
                          className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border border-[#3B4FBF]/40 bg-[#EEF2FF] hover:bg-[#3B4FBF] hover:text-white text-[#010440] text-[11px] font-bold"
                        >
                          <FileText className="w-3 h-3" /> Send Correction Notice
                        </button>
                      )}
                      {t.status === "ASSIGNED" && (
                        <button
                          type="button"
                          onClick={() => void handleCancel(t)}
                          className="inline-flex items-center gap-1 px-2 py-1 rounded-lg border border-slate-200 bg-white hover:border-rose-300 text-slate-600 text-[11px] font-semibold ml-auto"
                        >
                          <Archive className="w-3 h-3" /> Archive
                        </button>
                      )}
                    </div>
                  )}

                  {returnTaskId === t.id && (
                    <form
                      onSubmit={(e) => void handleRequestChanges(e, t)}
                      className="p-2.5 rounded-lg bg-orange-50/70 border border-orange-200 space-y-2"
                    >
                      <label className="block space-y-0.5">
                        <span className="text-[10px] font-bold text-orange-900">
                          Revision Feedback for Teacher (paper will NOT be final until resubmitted &amp; approved)
                        </span>
                        <input
                          type="text"
                          required
                          value={returnNote}
                          onChange={(e) => setReturnNote(e.target.value)}
                          placeholder="Describe errors or changes needed..."
                          className="w-full px-2 py-1 rounded-lg border border-orange-300 bg-white"
                        />
                      </label>
                      <div className="flex justify-end gap-1.5">
                        <button
                          type="button"
                          onClick={() => setReturnTaskId(null)}
                          className="px-2.5 py-1 rounded-lg border border-slate-200 bg-white text-[11px] font-semibold"
                        >
                          Cancel
                        </button>
                        <button
                          type="submit"
                          disabled={returnBusy}
                          className="inline-flex items-center gap-1 px-3 py-1 rounded-lg bg-orange-600 hover:bg-orange-700 text-white text-[11px] font-bold disabled:opacity-60"
                        >
                          <RotateCcw className="w-3 h-3" />
                          {returnBusy ? "Returning..." : "Send Back to Teacher"}
                        </button>
                      </div>
                    </form>
                  )}

                  {corrTaskId === t.id && (
                    <form
                      onSubmit={(e) => void handleSaveCorrection(e, t)}
                      className="p-2.5 rounded-lg bg-rose-50/60 border border-rose-200 space-y-2"
                    >
                      <div className="grid grid-cols-1 sm:grid-cols-4 gap-2">
                        <label className="block space-y-0.5">
                          <span className="text-[10px] font-bold text-rose-900">Errors Count (1→2, 2→3, 3→4, 4→5, 5+→10 pt)</span>
                          <input
                            type="number"
                            min={1}
                            max={100}
                            required
                            value={corrCount}
                            onChange={(e) => setCorrCount(e.target.value)}
                            className="w-full px-2 py-1 rounded-lg border border-rose-200 bg-white font-mono"
                          />
                        </label>
                        <label className="sm:col-span-3 block space-y-0.5">
                          <span className="text-[10px] font-bold text-rose-900">Correction Details (Q.No. / Answer Key Issue)</span>
                          <input
                            type="text"
                            required
                            value={corrNote}
                            onChange={(e) => setCorrNote(e.target.value)}
                            placeholder="e.g. Q.120 option key mismatch, Q.125 unit typo"
                            className="w-full px-2 py-1 rounded-lg border border-rose-200 bg-white"
                          />
                        </label>
                      </div>
                      <div className="flex justify-end gap-1.5">
                        <button
                          type="button"
                          onClick={() => setCorrTaskId(null)}
                          className="px-2.5 py-1 rounded-lg border border-slate-200 bg-white text-[11px] font-semibold"
                        >
                          Cancel
                        </button>
                        <button
                          type="submit"
                          disabled={corrBusy}
                          className="inline-flex items-center gap-1 px-3 py-1 rounded-lg bg-rose-700 hover:bg-rose-800 text-white text-[11px] font-bold disabled:opacity-60"
                        >
                          <CheckCircle2 className="w-3 h-3" />
                          {corrBusy ? "Saving..." : "Save Correction & Rule"}
                        </button>
                      </div>
                    </form>
                  )}
                </div>
              );
            })}
          </div>
        )}
      </div>
    </SideDrawer>
  );
}
