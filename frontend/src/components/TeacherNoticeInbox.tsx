"use client";

import { useCallback, useEffect, useState } from "react";
import {
  CheckCircle2,
  Clock,
  Download,
  FileText,
  MessageSquareWarning,
  Phone,
  Send,
  ShieldAlert,
  X,
} from "lucide-react";
import { LoadingState } from "@/components/LoadingState";
import { apiRequest, downloadFormalNoticePdf } from "@/lib/api";
import { SafeNoticeHtml } from "@/lib/noticeRenderer";
import type { TeacherNoticeItem } from "@/lib/types";

function validityBadgeStyle(status?: string): string {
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

export function TeacherNoticeInbox({
  externalNotices,
  loading: externalLoading = false,
  allowReplyActions = true,
  heading = "Official Notices, Replies & Academic Head Decisions",
  subtitle = "Acknowledge notices or submit an objection within the reply timeline. Notices without an objection stay Approved in profile & reports; AH-rejected notices are removed.",
  facultyCodeFallback = "FACULTY",
  onChanged,
}: {
  externalNotices?: TeacherNoticeItem[];
  loading?: boolean;
  allowReplyActions?: boolean;
  heading?: string;
  subtitle?: string;
  facultyCodeFallback?: string;
  onChanged?: () => Promise<void> | void;
}) {
  const isControlled = externalNotices !== undefined;
  const [internalNotices, setInternalNotices] = useState<TeacherNoticeItem[]>([]);
  const [internalLoading, setInternalLoading] = useState(!isControlled);
  const [banner, setBanner] = useState<{ type: "ok" | "err"; text: string } | null>(null);

  const [activeObjectionId, setActiveObjectionId] = useState<number | null>(null);
  const [replyText, setReplyText] = useState("");
  const [busyId, setBusyId] = useState<number | null>(null);

  const loadOwnNotices = useCallback(async () => {
    if (isControlled) return;
    setInternalLoading(true);
    try {
      const res = await apiRequest<{ success: boolean; data: TeacherNoticeItem[] }>("/teacher/notices");
      setInternalNotices(res.data || []);
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to load official notices.",
      });
    } finally {
      setInternalLoading(false);
    }
  }, [isControlled]);

  useEffect(() => {
    if (isControlled) return;
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) void loadOwnNotices();
    });
    return () => {
      cancelled = true;
    };
  }, [isControlled, loadOwnNotices]);

  const items = isControlled ? externalNotices : internalNotices;
  const busy = isControlled ? externalLoading : internalLoading;

  async function submitNoticeReply(noticeId: number, action: "ACKNOWLEDGE" | "OBJECTION") {
    if (action === "OBJECTION" && replyText.trim().length < 5) {
      setBanner({
        type: "err",
        text: "Please enter at least 5 characters explaining your objection.",
      });
      return;
    }

    setBusyId(noticeId);
    setBanner(null);
    try {
      const res = await apiRequest<{ success: boolean; message?: string; data?: TeacherNoticeItem }>(
        `/teacher/notices/${noticeId}/reply`,
        {
          method: "POST",
          body: JSON.stringify({
            action,
            reply_text: action === "OBJECTION" ? replyText.trim() : undefined,
          }),
        }
      );

      if (!isControlled && res.data) {
        setInternalNotices((prev) => prev.map((x) => (x.id === noticeId ? res.data! : x)));
      }
      setActiveObjectionId(null);
      setReplyText("");
      setBanner({
        type: "ok",
        text:
          res.message ||
          (action === "OBJECTION"
            ? "Objection submitted to Academic Head for review."
            : "Notice acknowledged and confirmed."),
      });
      if (onChanged) {
        await onChanged();
      }
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof Error ? err.message : "Unable to record notice response.",
      });
    } finally {
      setBusyId(null);
    }
  }

  async function handleDownloadPdf(n: TeacherNoticeItem) {
    setBanner(null);
    try {
      await downloadFormalNoticePdf(
        n.id,
        n.reference_no || n.faculty?.faculty_code || facultyCodeFallback
      );
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof Error ? err.message : "Unable to download Official Notice PDF.",
      });
    }
  }

  const pendingCount = items.filter((n) => n.is_reply_window_open).length;
  const objPendingCount = items.filter((n) => n.reply_status === "OBJECTION_PENDING").length;

  return (
    <div className="space-y-3">
      <div className="card-clean rounded-[4px] p-4 bg-white flex flex-wrap items-center justify-between gap-3">
        <div className="min-w-0">
          <div className="text-sm font-bold text-[#010440] flex items-center gap-2">
            <FileText className="w-4 h-4 text-[#3B4FBF] shrink-0" />
            <span>{heading}</span>
          </div>
          <p className="text-xs text-slate-500 mt-0.5">{subtitle}</p>
        </div>
        <div className="flex flex-wrap items-center gap-1.5 text-[11px] font-semibold">
          <span className="px-2.5 py-1 rounded-[4px] bg-[#F6F8FA] border border-slate-200 text-[#010440]">
            Total: {items.length}
          </span>
          {pendingCount > 0 && (
            <span className="px-2.5 py-1 rounded-[4px] bg-[#EEF2FF] border border-[#3B4FBF]/30 text-[#3B4FBF]">
              Open Window: {pendingCount}
            </span>
          )}
          {objPendingCount > 0 && (
            <span className="px-2.5 py-1 rounded-[4px] bg-amber-50 border border-amber-300 text-amber-950">
              Pending AH Review: {objPendingCount}
            </span>
          )}
        </div>
      </div>

      {banner && (
        <div
          className={`px-3.5 py-2.5 rounded-[4px] border text-xs font-semibold flex items-center justify-between gap-2 ${
            banner.type === "ok"
              ? "bg-[#99A637]/15 border-[#99A637] text-[#010440]"
              : "bg-rose-50 border-rose-200 text-rose-800"
          }`}
        >
          <span>{banner.text}</span>
          <button type="button" onClick={() => setBanner(null)}>
            <X className="w-3.5 h-3.5" />
          </button>
        </div>
      )}

      {busy && items.length === 0 ? (
        <LoadingState label="Loading your official notices..." compact />
      ) : items.length === 0 ? (
        <div className="card-clean rounded-[4px] p-8 text-center text-xs text-slate-500 bg-white">
          No official notices or disciplinary circulars have been issued to your profile yet.
        </div>
      ) : (
        <div className="space-y-3">
          {items.map((n) => {
            const wingCode = n.campus?.code || n.faculty?.home_campus?.code || "PCP";
            const isReplyingHere = activeObjectionId === n.id;

            return (
              <div key={n.id} className="card-clean rounded-[4px] p-4 bg-white space-y-2.5">
                <div className="flex flex-wrap items-center justify-between gap-2">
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
                    <span className="font-mono text-[11px] text-slate-500">{n.notice_date}</span>
                  </div>

                  <span
                    className={`px-2.5 py-0.5 rounded-[4px] border text-[10px] font-bold ${validityBadgeStyle(
                      n.final_validity_status
                    )}`}
                  >
                    {n.final_validity_label ||
                      (n.acknowledged_at ? "Approved (Acknowledged)" : "Issued")}
                  </span>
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
                          <strong>Reply / Objection Timeline:</strong> By{" "}
                          {n.effective_reply_deadline_slash}. If no objection is submitted within timeline, this notice stays Approved in your profile &amp; reports.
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
                        Your Objection / Reply
                        {n.reply_status === "OBJECTION_PENDING"
                          ? " (Pending Academic Head Decision)"
                          : ""}
                      </span>
                    </div>
                    <p className="mt-1 whitespace-pre-wrap">{n.teacher_reply_text}</p>
                  </div>
                )}

                {n.ah_review_note && (
                  <div
                    className={`px-3 py-2 rounded-[4px] border text-[11px] ${
                      n.reply_status === "NOTICE_REJECTED" || n.reply_status === "OBJECTION_APPROVED"
                        ? "bg-rose-50 border-rose-200 text-rose-900"
                        : "bg-[#99A637]/15 border-[#99A637] text-[#010440]"
                    }`}
                  >
                    <div className="font-bold flex items-center gap-1.5">
                      {n.reply_status === "NOTICE_REJECTED" || n.reply_status === "OBJECTION_APPROVED" ? (
                        <ShieldAlert className="w-3.5 h-3.5 text-rose-700" />
                      ) : (
                        <CheckCircle2 className="w-3.5 h-3.5 text-[#5D6B12]" />
                      )}
                      <span>
                        Academic Head Decision ({n.ah_reviewer_name || "Academic Head"}):{" "}
                        {n.reply_status === "NOTICE_REJECTED" || n.reply_status === "OBJECTION_APPROVED"
                          ? "NOTICE REJECTED & REMOVED"
                          : "NOTICE APPROVED — REMAINS IN PROFILE & REPORTS"}
                      </span>
                    </div>
                    <p className="mt-1 whitespace-pre-wrap">{n.ah_review_note}</p>
                  </div>
                )}

                {allowReplyActions && isReplyingHere && n.is_reply_window_open && (
                  <div className="p-3 rounded-[4px] bg-[#F6F8FA] border border-[#3B4FBF]/40 space-y-2">
                    <label className="block space-y-1">
                      <span className="text-[11px] font-bold text-[#010440]">
                        Explain Your Objection / Reply to Academic Head ({wingCode} Wing) *
                      </span>
                      <textarea
                        rows={3}
                        value={replyText}
                        onChange={(e) => setReplyText(e.target.value)}
                        placeholder="Write clear factual reason or clarification for the Academic Head to review..."
                        className="w-full px-2.5 py-2 rounded-[4px] border border-slate-200 bg-white text-xs text-[#010440]"
                      />
                    </label>
                    <div className="flex flex-wrap items-center justify-end gap-2">
                      <button
                        type="button"
                        onClick={() => {
                          setActiveObjectionId(null);
                          setReplyText("");
                        }}
                        className="px-3 py-1.5 rounded-[4px] border border-slate-200 bg-white text-[#010440] text-xs font-semibold"
                      >
                        Cancel
                      </button>
                      <button
                        type="button"
                        disabled={busyId === n.id}
                        onClick={() => void submitNoticeReply(n.id, "OBJECTION")}
                        className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile disabled:opacity-60"
                      >
                        <Send className="w-3.5 h-3.5" />
                        {busyId === n.id ? "Submitting..." : "Submit Objection to Academic Head"}
                      </button>
                    </div>
                  </div>
                )}

                <div className="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-slate-200/70 text-[11px] text-slate-600">
                  <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                    <span>
                      Signatory: <strong>{n.signatory_line || n.issuer_name || "Academic Head"}</strong>
                      {n.signatory_designation ? ` (${n.signatory_designation})` : ""}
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
                    <button
                      type="button"
                      onClick={() => void handleDownloadPdf(n)}
                      className="inline-flex items-center gap-1 px-2.5 py-1 rounded-[4px] border border-[#3B4FBF]/35 bg-[#EEF2FF] hover:bg-[#3B4FBF] hover:text-white text-[#010440] font-semibold btn-tactile"
                    >
                      <Download className="w-3 h-3" />
                      Notice PDF
                    </button>

                    {allowReplyActions && n.is_reply_window_open && (
                      <>
                        <button
                          type="button"
                          disabled={busyId === n.id}
                          onClick={() => {
                            setActiveObjectionId(isReplyingHere ? null : n.id);
                            setReplyText("");
                          }}
                          className="inline-flex items-center gap-1 px-2.5 py-1 rounded-[4px] border border-amber-300 bg-amber-50 hover:bg-amber-100 text-amber-950 font-semibold btn-tactile disabled:opacity-60"
                        >
                          <MessageSquareWarning className="w-3 h-3" />
                          {isReplyingHere ? "Hide Objection Form" : "Raise Objection / Reply"}
                        </button>
                        <button
                          type="button"
                          disabled={busyId === n.id}
                          onClick={() => void submitNoticeReply(n.id, "ACKNOWLEDGE")}
                          className="inline-flex items-center gap-1 px-2.5 py-1 rounded-[4px] bg-[#3B4FBF] hover:bg-[#010440] text-white border-0 font-semibold btn-tactile disabled:opacity-60"
                        >
                          <CheckCircle2 className="w-3 h-3" />
                          {busyId === n.id ? "Saving..." : "Acknowledge"}
                        </button>
                      </>
                    )}
                  </div>
                </div>
              </div>
            );
          })}
        </div>
      )}
    </div>
  );
}
