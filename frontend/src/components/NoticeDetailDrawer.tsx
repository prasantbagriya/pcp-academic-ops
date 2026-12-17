"use client";

import { useState } from "react";
import {
  CheckCircle2,
  Clock,
  Download,
  Eye,
  FileText,
  Mail,
  MessageSquareWarning,
  Phone,
  Send,
  ShieldAlert,
  Smartphone,
} from "lucide-react";
import { SideDrawer } from "@/components/SideDrawer";
import { SafeNoticeHtml } from "@/lib/noticeRenderer";
import type { TeacherNoticeItem } from "@/lib/types";

export function validityBadgeStyle(status?: string): string {
  switch (status) {
    case "REJECTED_REMOVED":
    case "OBJECTION_APPROVED":
      return "bg-rose-50 border-rose-300 text-rose-900";
    case "APPROVED_BY_AH":
    case "APPROVED_ACKNOWLEDGED":
    case "APPROVED_NO_OBJECTION":
    case "CONFIRMED_AFTER_REJECT":
    case "CONFIRMED_ACKNOWLEDGED":
    case "CONFIRMED_NO_OBJECTION":
      return "bg-[#99A637]/20 border-[#99A637] text-[#010440]";
    case "OBJECTION_PENDING":
      return "bg-amber-50 border-amber-300 text-amber-950";
    default:
      return "bg-[#EEF2FF] border-[#3B4FBF]/40 text-[#010440]";
  }
}

export function severityBadgeStyle(severity?: string, category?: string): string {
  if (severity === "URGENT" || category === "COMPLAINT") {
    return "bg-rose-50 border-rose-200 text-rose-800";
  }
  if (severity === "WARNING") {
    return "bg-amber-50 border-amber-200 text-amber-900";
  }
  return "bg-[#99A637]/15 border-[#99A637]/50 text-[#010440]";
}

export function noticeAccentBorder(n: TeacherNoticeItem): string {
  if (
    n.reply_status === "NOTICE_REJECTED" ||
    n.reply_status === "OBJECTION_APPROVED" ||
    n.final_validity_status === "REJECTED_REMOVED"
  ) {
    return "border-l-[3px] border-l-rose-500";
  }
  if (n.reply_status === "OBJECTION_PENDING" || n.final_validity_status === "OBJECTION_PENDING") {
    return "border-l-[3px] border-l-amber-500";
  }
  if (
    n.reply_status === "NOTICE_APPROVED" ||
    n.reply_status === "OBJECTION_REJECTED" ||
    n.reply_status === "ACKNOWLEDGED" ||
    Boolean(n.acknowledged_at)
  ) {
    return "border-l-[3px] border-l-[#99A637]";
  }
  return "border-l-[3px] border-l-[#3B4FBF]";
}

function faultStatusLabel(status?: string | null): string {
  if (status === "ACTIVE") return "ACTIVE IN LEDGER";
  if (status === "REJECTED") return "REMOVED";
  return "PENDING / TIMELINE";
}

function formatFaultSubtitle(n: TeacherNoticeItem): string {
  const qty = n.fault_quantity || 1;
  if (n.fault_rule_code?.startsWith("PAPER_CORRECTION")) {
    return `${qty} correction${qty === 1 ? "" : "s"} · PDF Tier`;
  }
  return `${qty} × ${n.fault_points_per_unit || n.fault_total_points} pt`;
}

export function NoticeCompactCard({
  notice: n,
  mode,
  allowTeacherActions = false,
  canReviewObjections = false,
  busy = false,
  onView,
  onDownloadPdf,
  onAcknowledgeClick,
  onObjectionClick,
  onReviewClick,
}: {
  notice: TeacherNoticeItem;
  mode: "teacher" | "admin";
  allowTeacherActions?: boolean;
  canReviewObjections?: boolean;
  busy?: boolean;
  onView: (notice: TeacherNoticeItem) => void;
  onDownloadPdf: (notice: TeacherNoticeItem) => void;
  onAcknowledgeClick?: (notice: TeacherNoticeItem) => void;
  onObjectionClick?: (notice: TeacherNoticeItem) => void;
  onReviewClick?: (notice: TeacherNoticeItem) => void;
}) {
  const wingCode = n.campus?.code || n.faculty?.home_campus?.code || "PCP";
  const hasFault = (n.fault_total_points ?? 0) > 0;
  const isRejected =
    n.reply_status === "NOTICE_REJECTED" || n.reply_status === "OBJECTION_APPROVED";
  const isObjPending = n.reply_status === "OBJECTION_PENDING";

  return (
    <article
      className={`card-clean rounded-md bg-white hover:border-[#3B4FBF]/45 transition-colors px-3.5 py-3 sm:px-4 sm:py-3.5 overflow-hidden min-w-0 ${noticeAccentBorder(
        n
      )}`}
    >
      <div className="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-2.5">
        <div
          role="button"
          tabIndex={0}
          onClick={() => onView(n)}
          onKeyDown={(e) => {
            if (e.key === "Enter" || e.key === " ") {
              e.preventDefault();
              onView(n);
            }
          }}
          className="min-w-0 flex-1 space-y-1.5 cursor-pointer focus:outline-none focus-visible:ring-2 focus-visible:ring-[#3B4FBF]/40 rounded-[3px]"
        >
          {/* Top badges row */}
          <div className="flex flex-wrap items-center gap-1.5">
            <span className="font-mono text-[10px] font-bold px-1.5 py-0.5 rounded-[3px] bg-[#010440] text-white">
              {wingCode}
            </span>
            {mode === "admin" && n.faculty?.faculty_code && (
              <span className="font-mono text-[10px] font-bold px-1.5 py-0.5 rounded-[3px] bg-[#EEF2FF] border border-[#3B4FBF]/30 text-[#3B4FBF]">
                {n.faculty.faculty_code}
              </span>
            )}
            {n.reference_no && (
              <span className="font-mono text-[10px] font-semibold px-1.5 py-0.5 rounded-[3px] bg-[#F6F8FA] border border-slate-200 text-[#010440]">
                {n.reference_no}
              </span>
            )}
            <span
              className={`px-1.5 py-0.5 rounded-[3px] border text-[10px] font-bold ${severityBadgeStyle(
                n.severity,
                n.category
              )}`}
            >
              {n.custom_type_label || n.category}
            </span>
            {hasFault && (
              <span
                className={`px-1.5 py-0.5 rounded-[3px] border font-mono text-[10px] font-bold ${
                  isRejected || n.linked_fault_status === "REJECTED"
                    ? "bg-slate-100 border-slate-200 text-slate-500 line-through"
                    : "bg-rose-50 border-rose-200 text-rose-800"
                }`}
              >
                +{n.fault_total_points} pt
              </span>
            )}
            <span
              className={`px-2 py-0.5 rounded-[3px] border text-[10px] font-bold ${validityBadgeStyle(
                n.final_validity_status
              )}`}
            >
              {n.final_validity_label ||
                (n.acknowledged_at ? "Approved (Acknowledged)" : "Issued")}
            </span>
          </div>

          {/* Title */}
          <div className="flex flex-wrap items-baseline gap-x-2 gap-y-0.5">
            <h3 className="text-sm font-bold text-[#010440] truncate max-w-full">{n.title}</h3>
            {mode === "admin" && n.faculty?.name && (
              <span className="text-xs text-slate-500 truncate">· {n.faculty.name}</span>
            )}
          </div>

          {/* Compact meta line */}
          <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px] text-slate-500">
            <span className="font-mono">{n.notice_date}</span>
            {n.effective_reply_deadline_slash && (
              <span
                className={`inline-flex items-center gap-1 ${
                  n.is_reply_window_open ? "text-amber-800 font-semibold" : "text-slate-500"
                }`}
              >
                <Clock className="w-3 h-3 shrink-0" />
                Due {n.effective_reply_deadline_slash}
              </span>
            )}
            {isObjPending && (
              <span className="inline-flex items-center gap-1 text-amber-800 font-semibold">
                <MessageSquareWarning className="w-3 h-3 shrink-0" />
                {mode === "admin" ? "Teacher objection awaiting review" : "Objection pending AH review"}
              </span>
            )}
            {!isObjPending && n.ah_review_note && (
              <span
                className={`inline-flex items-center gap-1 font-semibold ${
                  isRejected ? "text-rose-700" : "text-[#4E5A14]"
                }`}
              >
                {isRejected ? (
                  <ShieldAlert className="w-3 h-3 shrink-0" />
                ) : (
                  <CheckCircle2 className="w-3 h-3 shrink-0" />
                )}
                AH decision recorded
              </span>
            )}
            {mode === "admin" && (
              <span className="inline-flex items-center gap-2 font-mono text-[10px] text-slate-400">
                <span className="inline-flex items-center gap-0.5">
                  <Mail className="w-3 h-3" />
                  {n.email_status}
                </span>
                <span className="inline-flex items-center gap-0.5">
                  <Smartphone className="w-3 h-3" />
                  {n.push_status}
                </span>
              </span>
            )}
          </div>
        </div>

        {/* Right compact action bar */}
        <div className="flex flex-wrap items-center gap-1.5 pt-2 lg:pt-0 border-t lg:border-t-0 border-slate-100 min-w-0 lg:shrink-0">
          {mode === "admin" && canReviewObjections && isObjPending && onReviewClick && (
            <button
              type="button"
              onClick={() => onReviewClick(n)}
              className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-[4px] bg-amber-100 hover:bg-amber-200 border border-amber-300 text-amber-950 text-[11px] font-bold btn-tactile"
            >
              <MessageSquareWarning className="w-3.5 h-3.5" />
              Review Objection
            </button>
          )}

          {mode === "teacher" && allowTeacherActions && n.is_reply_window_open && (
            <>
              {onObjectionClick && (
                <button
                  type="button"
                  disabled={busy}
                  onClick={() => onObjectionClick(n)}
                  className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-[4px] border border-amber-300 bg-amber-50 hover:bg-amber-100 text-amber-950 text-[11px] font-semibold btn-tactile disabled:opacity-60"
                >
                  <MessageSquareWarning className="w-3.5 h-3.5" />
                  Objection
                </button>
              )}
              {onAcknowledgeClick && (
                <button
                  type="button"
                  disabled={busy}
                  onClick={() => onAcknowledgeClick(n)}
                  className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-[4px] bg-[#3B4FBF] hover:bg-[#010440] text-white border-0 text-[11px] font-semibold btn-tactile disabled:opacity-60"
                >
                  <CheckCircle2 className="w-3.5 h-3.5" />
                  Acknowledge
                </button>
              )}
            </>
          )}

          <button
            type="button"
            onClick={() => onView(n)}
            className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-[4px] border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-[#010440] text-[11px] font-semibold btn-tactile"
          >
            <Eye className="w-3.5 h-3.5 text-[#3B4FBF]" />
            View Details
          </button>

          <button
            type="button"
            onClick={() => onDownloadPdf(n)}
            title="Download Official Notice PDF"
            className="inline-flex items-center gap-1 px-2 py-1.5 rounded-[4px] border border-[#3B4FBF]/30 bg-[#EEF2FF] hover:bg-[#3B4FBF] hover:text-white text-[#010440] text-[11px] font-semibold btn-tactile"
          >
            <Download className="w-3.5 h-3.5" />
            <span className="hidden sm:inline">PDF</span>
          </button>
        </div>
      </div>
    </article>
  );
}

export function NoticeDetailDrawer({
  notice: n,
  mode,
  allowTeacherActions = false,
  canReviewObjections = false,
  initialShowObjectionForm = false,
  busy = false,
  disableEscape = false,
  zIndexClass = "z-50",
  onClose,
  onDownloadPdf,
  onDownloadDprPdf,
  onAcknowledgeClick,
  onSubmitObjection,
  onSubmitAhReview,
}: {
  notice: TeacherNoticeItem | null;
  mode: "teacher" | "admin";
  allowTeacherActions?: boolean;
  canReviewObjections?: boolean;
  initialShowObjectionForm?: boolean;
  busy?: boolean;
  disableEscape?: boolean;
  zIndexClass?: string;
  onClose: () => void;
  onDownloadPdf: (notice: TeacherNoticeItem) => void;
  onDownloadDprPdf?: (notice: TeacherNoticeItem) => void;
  onAcknowledgeClick?: (notice: TeacherNoticeItem) => void;
  onSubmitObjection?: (noticeId: number, replyText: string) => Promise<boolean>;
  onSubmitAhReview?: (
    noticeId: number,
    decision: "APPROVE_NOTICE" | "REJECT_NOTICE",
    reviewNote: string
  ) => Promise<boolean>;
}) {
  const openKey = n ? `${n.id}|${initialShowObjectionForm ? "OBJ" : "VIEW"}` : "CLOSED";

  return (
    <SideDrawer
      open={Boolean(n)}
      onClose={onClose}
      disableEscape={disableEscape}
      zIndexClass={zIndexClass}
      widthClass="max-w-2xl"
      title={n ? n.title : "Official Notice"}
      subtitle={
        n
          ? [
              n.reference_no || `Notice #${n.id}`,
              n.notice_date,
              n.campus?.code || n.faculty?.home_campus?.code || "PCP",
              mode === "admin" && n.faculty?.faculty_code
                ? `${n.faculty.faculty_code} · ${n.faculty.name || ""}`.trim()
                : null,
            ]
              .filter(Boolean)
              .join(" · ")
          : undefined
      }
    >
      {n && (
        <NoticeDetailDrawerBody
          key={openKey}
          notice={n}
          mode={mode}
          allowTeacherActions={allowTeacherActions}
          canReviewObjections={canReviewObjections}
          initialShowObjectionForm={initialShowObjectionForm}
          busy={busy}
          onDownloadPdf={onDownloadPdf}
          onDownloadDprPdf={onDownloadDprPdf}
          onAcknowledgeClick={onAcknowledgeClick}
          onSubmitObjection={onSubmitObjection}
          onSubmitAhReview={onSubmitAhReview}
        />
      )}
    </SideDrawer>
  );
}

function NoticeDetailDrawerBody({
  notice: n,
  mode,
  allowTeacherActions,
  canReviewObjections,
  initialShowObjectionForm,
  busy,
  onDownloadPdf,
  onDownloadDprPdf,
  onAcknowledgeClick,
  onSubmitObjection,
  onSubmitAhReview,
}: {
  notice: TeacherNoticeItem;
  mode: "teacher" | "admin";
  allowTeacherActions: boolean;
  canReviewObjections: boolean;
  initialShowObjectionForm: boolean;
  busy: boolean;
  onDownloadPdf: (notice: TeacherNoticeItem) => void;
  onDownloadDprPdf?: (notice: TeacherNoticeItem) => void;
  onAcknowledgeClick?: (notice: TeacherNoticeItem) => void;
  onSubmitObjection?: (noticeId: number, replyText: string) => Promise<boolean>;
  onSubmitAhReview?: (
    noticeId: number,
    decision: "APPROVE_NOTICE" | "REJECT_NOTICE",
    reviewNote: string
  ) => Promise<boolean>;
}) {
  const [showObjectionForm, setShowObjectionForm] = useState(initialShowObjectionForm);
  const [replyText, setReplyText] = useState("");
  const [reviewNote, setReviewNote] = useState("");
  const [localError, setLocalError] = useState<string | null>(null);

  const wingCode = n.campus?.code || n.faculty?.home_campus?.code || "PCP";
  const isRejected =
    n.reply_status === "NOTICE_REJECTED" || n.reply_status === "OBJECTION_APPROVED";

  async function handleObjectionSubmit() {
    if (!onSubmitObjection) return;
    if (replyText.trim().length < 5) {
      setLocalError("Please enter at least 5 characters explaining your objection.");
      return;
    }
    setLocalError(null);
    const ok = await onSubmitObjection(n.id, replyText.trim());
    if (ok) {
      setReplyText("");
      setShowObjectionForm(false);
    }
  }

  async function handleAhDecision(decision: "APPROVE_NOTICE" | "REJECT_NOTICE") {
    if (!onSubmitAhReview) return;
    if (reviewNote.trim().length < 3) {
      setLocalError("Enter at least 3 characters of Academic Head review remarks.");
      return;
    }
    setLocalError(null);
    const ok = await onSubmitAhReview(n.id, decision, reviewNote.trim());
    if (ok) {
      setReviewNote("");
    }
  }

  return (
    <div className="space-y-4">
      {/* Status & Metadata Bar */}
      <div className="bg-white border border-slate-200 rounded-md p-3 flex flex-wrap items-center justify-between gap-2">
        <div className="flex flex-wrap items-center gap-1.5">
          <span className="font-mono text-[10px] font-bold px-2 py-0.5 rounded-[4px] bg-[#010440] text-white">
            {wingCode} Wing
          </span>
          {n.reference_no && (
            <span className="font-mono text-[10px] font-semibold px-2 py-0.5 rounded-[4px] bg-[#EEF2FF] border border-[#3B4FBF]/25 text-[#010440]">
              {n.reference_no}
            </span>
          )}
          <span
            className={`px-2 py-0.5 rounded-[4px] border text-[10px] font-bold ${severityBadgeStyle(
              n.severity,
              n.category
            )}`}
          >
            {n.custom_type_label || n.category} · {n.severity}
          </span>
        </div>

        <span
          className={`px-2.5 py-0.5 rounded-[4px] border text-[10px] font-bold ${validityBadgeStyle(
            n.final_validity_status
          )}`}
        >
          {n.final_validity_label ||
            (n.acknowledged_at ? "Approved (Acknowledged)" : "Issued")}
        </span>

        {mode === "admin" && (
          <div className="w-full flex flex-wrap items-center gap-2 pt-2 border-t border-slate-100 text-[10px] font-mono text-slate-500">
            <span className="px-2 py-0.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200">
              Email: {n.email_status}
            </span>
            <span className="px-2 py-0.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200">
              Push: {n.push_status}
            </span>
            {n.faculty?.name && (
              <span className="font-sans text-[#010440] font-semibold">
                Recipient: {n.faculty.faculty_code ? `${n.faculty.faculty_code} — ` : ""}
                {n.faculty.name}
              </span>
            )}
          </div>
        )}
      </div>

      {/* Formal Notice Letter Paper */}
      <div className="bg-white border border-slate-200 rounded-md p-4 sm:p-5 space-y-3">
        <div className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 pb-2 text-[11px] text-slate-500">
          <span className="font-bold text-[#010440] uppercase tracking-wider inline-flex items-center gap-1.5">
            <FileText className="w-3.5 h-3.5 text-[#3B4FBF]" />
            Official Notice Content
          </span>
          <span className="font-mono">Date: {n.notice_date}</span>
        </div>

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

        {/* Signatory Footer */}
        <div className="pt-3 border-t border-slate-200/80 flex flex-wrap items-center justify-between gap-2 text-[11px] text-slate-600">
          <div>
            <div>
              Signatory:{" "}
              <strong>{n.signatory_line || n.issuer?.name || n.issuer_name || "Academic Head"}</strong>
              {n.signatory_designation ? ` (${n.signatory_designation})` : ""}
            </div>
            {mode === "admin" && n.cc_line && <div className="text-slate-500">CC: {n.cc_line}</div>}
          </div>
          {(n.ah_contact_name || n.ah_contact_phone) && (
            <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200 text-[#010440] font-semibold">
              <Phone className="w-3 h-3 text-[#3B4FBF]" />
              AH ({wingCode}): {n.ah_contact_name || "Academic Head"}
              {n.ah_contact_phone ? ` · ${n.ah_contact_phone}` : ""}
            </span>
          )}
        </div>
      </div>

      {/* Linked Fault Point Card */}
      {(n.fault_total_points ?? 0) > 0 && (
        <div className="px-3.5 py-2.5 rounded-md bg-rose-50 border border-rose-200 text-xs text-rose-900 flex flex-wrap items-center justify-between gap-2">
          <div>
            <strong>Linked Fault Point:</strong>{" "}
            {n.fault_rule_name || n.fault_rule_code || "Discipline Fault"} —{" "}
            <span className="font-mono font-bold">+{n.fault_total_points} pt</span>{" "}
            <span className="text-rose-700 text-[11px]">({formatFaultSubtitle(n)})</span>
          </div>
          <span className="px-2 py-0.5 rounded-[4px] bg-white border border-rose-300 font-mono text-[10px] font-bold">
            {faultStatusLabel(n.linked_fault_status)}
          </span>
        </div>
      )}

      {/* Action Required & Timeline */}
      {(n.action_required || n.effective_reply_deadline_slash) && (
        <div className="px-3.5 py-2.5 rounded-md bg-amber-50 border border-amber-200 text-xs text-amber-950 space-y-1">
          {n.action_required && (
            <div>
              <strong>Action Required:</strong> {n.action_required}
            </div>
          )}
          {n.effective_reply_deadline_slash && (
            <div className="flex items-start gap-1.5 text-[11px]">
              <Clock className="w-3.5 h-3.5 shrink-0 mt-0.5" />
              <span>
                <strong>Reply / Objection Timeline:</strong> Due {n.effective_reply_deadline_slash}. If
                no objection is submitted within timeline, this notice stays Approved in profile &amp;
                reports.
              </span>
            </div>
          )}
        </div>
      )}

      {/* Teacher Objection / Reply Thread */}
      {n.teacher_reply_text && (
        <div className="px-3.5 py-2.5 rounded-md bg-[#EEF2FF] border border-[#3B4FBF]/30 text-xs text-[#010440]">
          <div className="font-bold flex items-center gap-1.5">
            <MessageSquareWarning className="w-3.5 h-3.5 text-[#3B4FBF]" />
            <span>
              {mode === "admin"
                ? `Teacher Objection / Reply (${n.faculty?.faculty_code || "TEACHER"} · ${
                    n.faculty?.name || "Faculty"
                  })`
                : `Your Objection / Reply${
                    n.reply_status === "OBJECTION_PENDING"
                      ? " (Pending Academic Head Decision)"
                      : ""
                  }`}
            </span>
          </div>
          <p className="mt-1 whitespace-pre-wrap leading-relaxed">{n.teacher_reply_text}</p>
        </div>
      )}

      {/* Academic Head Decision */}
      {n.ah_review_note && (
        <div
          className={`px-3.5 py-2.5 rounded-md border text-xs ${
            isRejected
              ? "bg-rose-50 border-rose-200 text-rose-900"
              : "bg-[#99A637]/15 border-[#99A637] text-[#010440]"
          }`}
        >
          <div className="font-bold flex items-center gap-1.5">
            {isRejected ? (
              <ShieldAlert className="w-3.5 h-3.5 text-rose-700" />
            ) : (
              <CheckCircle2 className="w-3.5 h-3.5 text-[#5D6B12]" />
            )}
            <span>
              Academic Head Decision ({n.ah_reviewer_name || "Academic Head"}):{" "}
              {isRejected
                ? "NOTICE REJECTED & REMOVED"
                : "NOTICE APPROVED — REMAINS IN PROFILE & REPORTS"}
            </span>
          </div>
          <p className="mt-1 whitespace-pre-wrap leading-relaxed">{n.ah_review_note}</p>
        </div>
      )}

      {localError && (
        <div className="px-3 py-2 rounded-[4px] border border-rose-200 bg-rose-50 text-rose-800 text-xs font-semibold">
          {localError}
        </div>
      )}

      {/* Teacher Objection Form */}
      {mode === "teacher" && allowTeacherActions && n.is_reply_window_open && showObjectionForm && (
        <div className="p-3.5 rounded-md bg-white border border-[#3B4FBF]/40 space-y-2.5">
          <label className="block space-y-1">
            <span className="text-xs font-bold text-[#010440]">
              Explain Your Objection / Reply to Academic Head ({wingCode} Wing) *
            </span>
            <textarea
              rows={3}
              autoFocus
              value={replyText}
              onChange={(e) => setReplyText(e.target.value)}
              placeholder="Write clear factual reason or clarification for the Academic Head to review..."
              className="w-full px-2.5 py-2 rounded-[4px] border border-slate-200 bg-white text-xs text-[#010440] focus:outline-none focus:border-[#3B4FBF]"
            />
          </label>
          <div className="flex flex-wrap items-center justify-end gap-2">
            <button
              type="button"
              disabled={busy}
              onClick={() => {
                setShowObjectionForm(false);
                setReplyText("");
                setLocalError(null);
              }}
              className="px-3 py-1.5 rounded-[4px] border border-slate-200 bg-white text-[#010440] text-xs font-semibold"
            >
              Cancel
            </button>
            <button
              type="button"
              disabled={busy}
              onClick={() => void handleObjectionSubmit()}
              className="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-[4px] bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile disabled:opacity-60"
            >
              <Send className="w-3.5 h-3.5" />
              {busy ? "Submitting..." : "Submit Objection"}
            </button>
          </div>
        </div>
      )}

      {/* Admin Objection Review Panel */}
      {mode === "admin" && canReviewObjections && n.reply_status === "OBJECTION_PENDING" && (
        <div className="p-3.5 rounded-md bg-white border border-amber-300 space-y-2.5">
          <label className="block space-y-1">
            <span className="text-xs font-bold text-[#010440] flex items-center gap-1.5">
              <MessageSquareWarning className="w-3.5 h-3.5 text-amber-700" />
              Academic Head Review Remarks ({wingCode} Wing) *
            </span>
            <textarea
              rows={3}
              autoFocus
              value={reviewNote}
              onChange={(e) => setReviewNote(e.target.value)}
              placeholder="Explain why this notice stands approved or is rejected & removed from profile & reports..."
              className="w-full px-2.5 py-2 rounded-[4px] border border-slate-200 bg-white text-xs text-[#010440] focus:outline-none focus:border-[#3B4FBF]"
            />
          </label>
          <div className="flex flex-wrap items-center justify-end gap-2">
            <button
              type="button"
              disabled={busy}
              onClick={() => void handleAhDecision("REJECT_NOTICE")}
              className="px-3 py-1.5 rounded-[4px] bg-rose-600 hover:bg-rose-700 text-white text-xs font-semibold btn-tactile disabled:opacity-60"
            >
              Reject Notice (Remove)
            </button>
            <button
              type="button"
              disabled={busy}
              onClick={() => void handleAhDecision("APPROVE_NOTICE")}
              className="px-3 py-1.5 rounded-[4px] bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile disabled:opacity-60"
            >
              Approve Notice (Keep)
            </button>
          </div>
        </div>
      )}

      {/* Drawer Footer Actions */}
      <div className="sticky bottom-0 -mx-4 sm:-mx-5 -mb-4 sm:-mb-5 px-4 sm:px-5 py-3 bg-white border-t border-slate-200 flex flex-wrap items-center justify-between gap-2">
        <div className="flex flex-wrap items-center gap-2">
          <button
            type="button"
            onClick={() => onDownloadPdf(n)}
            className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] border border-[#3B4FBF]/35 bg-[#EEF2FF] hover:bg-[#3B4FBF] hover:text-white text-[#010440] text-xs font-semibold btn-tactile"
          >
            <Download className="w-3.5 h-3.5" />
            Notice PDF
          </button>
          {mode === "admin" && onDownloadDprPdf && (
            <button
              type="button"
              onClick={() => onDownloadDprPdf(n)}
              className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-[#010440] text-xs font-semibold btn-tactile"
            >
              <Download className="w-3.5 h-3.5" />
              DPR Report PDF
            </button>
          )}
        </div>

        {mode === "teacher" && allowTeacherActions && n.is_reply_window_open && (
          <div className="flex flex-wrap items-center gap-2">
            {!showObjectionForm && (
              <button
                type="button"
                disabled={busy}
                onClick={() => {
                  setShowObjectionForm(true);
                  setLocalError(null);
                }}
                className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] border border-amber-300 bg-amber-50 hover:bg-amber-100 text-amber-950 text-xs font-semibold btn-tactile disabled:opacity-60"
              >
                <MessageSquareWarning className="w-3.5 h-3.5" />
                Raise Objection
              </button>
            )}
            {onAcknowledgeClick && (
              <button
                type="button"
                disabled={busy}
                onClick={() => onAcknowledgeClick(n)}
                className="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-[4px] bg-[#3B4FBF] hover:bg-[#010440] text-white border-0 text-xs font-semibold btn-tactile disabled:opacity-60"
              >
                <CheckCircle2 className="w-3.5 h-3.5" />
                Acknowledge
              </button>
            )}
          </div>
        )}
      </div>
    </div>
  );
}
