"use client";

import { useCallback, useEffect, useMemo, useState } from "react";
import { FileText, Search, X } from "lucide-react";
import { ConfirmActionModal } from "@/components/ConfirmActionModal";
import { LoadingState } from "@/components/LoadingState";
import { NoticeCompactCard, NoticeDetailDrawer } from "@/components/NoticeDetailDrawer";
import { apiRequest, downloadStaffClNoticePdf, downloadStaffNoticePdf } from "@/lib/api";
import type { StaffNoticeItem, StaffPenaltySummary, TeacherNoticeItem } from "@/lib/types";

export function staffNoticeToDisplayItem(n: StaffNoticeItem): TeacherNoticeItem {
  return {
    id: n.id,
    faculty_id: n.recipient_user_id,
    template_id: n.template_id,
    notice_date: n.notice_date,
    week_start_date: n.week_start_date,
    reference_no: n.reference_no,
    category: n.category,
    custom_type_label: n.custom_type_label,
    severity: n.severity,
    title: n.title,
    salutation: n.salutation,
    message: n.message,
    body_html: n.body_html,
    structured_table_json: n.structured_table_json,
    action_required: n.action_required,
    reply_due_date: n.reply_due_date,
    cc_line: n.cc_line,
    signatory_line: n.signatory_line,
    signatory_designation: n.signatory_designation,
    contact_line: n.contact_line,
    ah_contact_name: n.ah_contact_name,
    ah_contact_phone: n.ah_contact_phone,
    campus_id: n.campus_id,
    email_status: n.email_status,
    push_status: n.push_status,
    acknowledged_at: n.acknowledged_at,
    reply_status: n.reply_status,
    teacher_reply_text: n.recipient_reply_text,
    teacher_replied_at: n.recipient_replied_at,
    ah_review_note: n.ah_review_note,
    ah_reviewed_at: n.ah_reviewed_at,
    ah_reviewer_name: n.ah_reviewer_name,
    effective_reply_deadline: n.effective_reply_deadline,
    effective_reply_deadline_slash: n.effective_reply_deadline_slash,
    is_reply_window_open: n.is_reply_window_open,
    is_deadline_expired: n.is_deadline_expired,
    final_validity_status: n.final_validity_status,
    final_validity_label: n.final_validity_label,
    issuer_name: n.issuer_name,
    created_at: n.created_at,
    campus: n.campus,
    faculty: {
      id: n.recipient_user_id,
      faculty_code: n.recipient_role.replace(/_/g, "-"),
      name: n.recipient?.name || n.recipient_role_label,
      department: n.recipient_role_label,
      subject: n.building?.code
        ? `${n.building.code}${n.recipient?.assigned_floor ? ` · ${n.recipient.assigned_floor}` : ""}`
        : n.recipient?.assigned_floor || null,
      home_campus: n.campus ? { id: n.campus.id, code: n.campus.code, name: n.campus.name } : null,
    },
  };
}

export function StaffNoticeInbox({
  heading = "My Official Staff Notices & Memorandums",
  subtitle = "Read notices issued to your role, download A4 letterhead PDFs, acknowledge receipt, or raise an objection within the reply window.",
  currentUserId,
  onChanged,
}: {
  heading?: string;
  subtitle?: string;
  currentUserId?: number;
  onChanged?: () => Promise<void> | void;
}) {
  const [items, setItems] = useState<StaffNoticeItem[]>([]);
  const [penaltySummary, setPenaltySummary] = useState<StaffPenaltySummary | null>(null);
  const [busy, setBusy] = useState(true);
  const [banner, setBanner] = useState<{ type: "ok" | "err"; text: string } | null>(null);
  const [query, setQuery] = useState("");
  const [selectedId, setSelectedId] = useState<number | null>(null);
  const [openObjection, setOpenObjection] = useState(false);
  const [ackTargetId, setAckTargetId] = useState<number | null>(null);
  const [busyId, setBusyId] = useState<number | null>(null);

  const loadOwn = useCallback(async () => {
    setBusy(true);
    try {
      const [res, penRes] = await Promise.all([
        apiRequest<{ success: boolean; data: StaffNoticeItem[] }>("/staff/notices"),
        apiRequest<{ success: boolean; data: StaffPenaltySummary }>("/staff/penalty-summary").catch(() => null),
      ]);
      setItems(res.data || []);
      if (penRes?.data) setPenaltySummary(penRes.data);
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof Error ? err.message : "Failed to load official staff notices.",
      });
    } finally {
      setBusy(false);
    }
  }, []);

  useEffect(() => {
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) void loadOwn();
    });
    return () => {
      cancelled = true;
    };
  }, [loadOwn]);

  const displayItems = useMemo(() => items.map(staffNoticeToDisplayItem), [items]);
  const filtered = useMemo(() => {
    const q = query.trim().toLowerCase();
    if (!q) return displayItems;
    return displayItems.filter(
      (n) =>
        n.title.toLowerCase().includes(q) ||
        (n.reference_no || "").toLowerCase().includes(q) ||
        (n.custom_type_label || n.category || "").toLowerCase().includes(q)
    );
  }, [displayItems, query]);

  const selected = useMemo(
    () => (selectedId === null ? null : displayItems.find((x) => x.id === selectedId) || null),
    [displayItems, selectedId]
  );
  const ackTarget = useMemo(
    () => (ackTargetId === null ? null : displayItems.find((x) => x.id === ackTargetId) || null),
    [displayItems, ackTargetId]
  );

  async function submitReply(
    noticeId: number,
    action: "ACKNOWLEDGE" | "OBJECTION",
    replyText?: string
  ): Promise<boolean> {
    if (action === "OBJECTION" && (!replyText || replyText.trim().length < 5)) {
      setBanner({ type: "err", text: "Please enter at least 5 characters explaining your objection." });
      return false;
    }
    setBusyId(noticeId);
    setBanner(null);
    try {
      const res = await apiRequest<{ success: boolean; message?: string; data?: StaffNoticeItem }>(
        `/staff/notices/${noticeId}/reply`,
        {
          method: "POST",
          body: JSON.stringify({
            action,
            reply_text: action === "OBJECTION" ? replyText?.trim() : undefined,
          }),
        }
      );
      if (res.data) {
        setItems((prev) => prev.map((x) => (x.id === noticeId ? res.data! : x)));
      }
      if (action === "ACKNOWLEDGE") setAckTargetId(null);
      else setOpenObjection(false);
      setBanner({
        type: "ok",
        text: res.message || (action === "OBJECTION" ? "Objection submitted." : "Notice acknowledged."),
      });
      if (onChanged) await onChanged();
      return true;
    } catch (err) {
      setBanner({ type: "err", text: err instanceof Error ? err.message : "Unable to submit response." });
      return false;
    } finally {
      setBusyId(null);
    }
  }

  async function handlePdf(n: TeacherNoticeItem) {
    setBanner(null);
    try {
      await downloadStaffNoticePdf(n.id, n.reference_no || String(n.id));
    } catch (err) {
      setBanner({ type: "err", text: err instanceof Error ? err.message : "Unable to download PDF." });
    }
  }

  return (
    <div className="space-y-3">
      <div className="card-clean rounded-md p-3.5 sm:p-4 bg-white space-y-3">
        <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
          <div className="min-w-0">
            <h2 className="text-sm font-bold text-[#010440] flex items-center gap-2">
              <FileText className="w-4 h-4 text-[#3B4FBF] shrink-0" />
              <span>{heading}</span>
            </h2>
            <p className="text-xs text-slate-500 mt-0.5">{subtitle}</p>
          </div>
          {items.length > 0 && (
            <div className="relative w-full sm:w-56">
              <Search className="w-3.5 h-3.5 text-slate-400 absolute left-2.5 top-1/2 -translate-y-1/2 pointer-events-none" />
              <input
                type="search"
                value={query}
                onChange={(e) => setQuery(e.target.value)}
                placeholder="Search Ref No or title..."
                className="w-full pl-8 pr-2.5 py-1.5 text-xs border border-slate-200 rounded-[4px] bg-white"
              />
            </div>
          )}
        </div>
        {penaltySummary && (
          <div className="pt-2 border-t border-slate-100 flex flex-wrap items-center justify-between gap-2 text-[11px]">
            <span className="font-semibold text-[#010440]">
              Fault Points ({penaltySummary.billing_month}):{" "}
              <span className="font-mono">{penaltySummary.gross_points} pts</span> ·{" "}
              {penaltySummary.staff_cl_deduction_enabled ? (
                <span className="text-rose-700 font-bold">
                  Projected CL: {penaltySummary.projected_cl_deduction} CL
                </span>
              ) : (
                <span className="text-amber-800 font-semibold">
                  CL Deduction: OFF (Tracking Only · 0 CL)
                </span>
              )}
            </span>
            <button
              type="button"
              onClick={() => {
                const uid =
                  penaltySummary.recipient_user_id ??
                  currentUserId ??
                  items[0]?.recipient_user_id ??
                  penaltySummary.entries[0]?.recipient_user_id;
                if (uid) void downloadStaffClNoticePdf(uid, penaltySummary.billing_month, "SELF");
              }}
              disabled={
                !penaltySummary.recipient_user_id &&
                !currentUserId &&
                !items[0]?.recipient_user_id &&
                !penaltySummary.entries[0]?.recipient_user_id
              }
              className="text-[10px] font-semibold px-2.5 py-1.5 sm:py-0.5 rounded-[4px] border border-slate-200 bg-[#F6F8FA] hover:border-[#3B4FBF]/40 text-[#010440] disabled:opacity-45 min-h-[34px] sm:min-h-0"
            >
              CL Statement PDF
            </button>
          </div>
        )}
      </div>

      {banner && (
        <div
          role={banner.type === "err" ? "alert" : "status"}
          className={`px-3 py-2 rounded-[4px] border text-xs font-semibold flex items-center justify-between gap-2 ${
            banner.type === "ok"
              ? "bg-[#99A637]/15 border-[#99A637]/50 text-[#010440]"
              : "bg-rose-50 border-rose-200 text-rose-800"
          }`}
        >
          <span>{banner.text}</span>
          <button type="button" onClick={() => setBanner(null)} aria-label="Dismiss message">
            <X className="w-3.5 h-3.5" />
          </button>
        </div>
      )}

      {busy && items.length === 0 ? (
        <LoadingState label="Loading official notices..." compact />
      ) : filtered.length === 0 ? (
        <div className="card-clean rounded-md p-8 text-center text-xs text-slate-500 bg-white">
          {query.trim() ? "No notices match your search." : "No official notices issued to your account yet."}
        </div>
      ) : (
        <div className="space-y-2">
          {filtered.map((n) => (
            <NoticeCompactCard
              key={n.id}
              notice={n}
              mode="teacher"
              allowTeacherActions
              busy={busyId === n.id}
              onView={(item) => {
                setOpenObjection(false);
                setSelectedId(item.id);
              }}
              onDownloadPdf={(item) => void handlePdf(item)}
              onAcknowledgeClick={(item) => setAckTargetId(item.id)}
              onObjectionClick={(item) => {
                setOpenObjection(true);
                setSelectedId(item.id);
              }}
            />
          ))}
        </div>
      )}

      <NoticeDetailDrawer
        notice={selected}
        mode="teacher"
        allowTeacherActions
        initialShowObjectionForm={openObjection}
        busy={selected ? busyId === selected.id : false}
        onClose={() => {
          setSelectedId(null);
          setOpenObjection(false);
        }}
        onDownloadPdf={(item) => void handlePdf(item)}
        onAcknowledgeClick={(item) => setAckTargetId(item.id)}
        onSubmitObjection={(noticeId, text) => submitReply(noticeId, "OBJECTION", text)}
      />

      <ConfirmActionModal
        open={Boolean(ackTarget)}
        title="Confirm Notice Acknowledgement"
        description="Please review and confirm before accepting this official notice. Your acknowledgement will be recorded permanently."
        details={
          ackTarget ? `${ackTarget.reference_no || `#${ackTarget.id}`} · ${ackTarget.title} · ${ackTarget.notice_date}` : undefined
        }
        safetyNote="Once acknowledged, this notice remains Approved in your profile and you cannot submit an objection later."
        requireConfirmCheckboxLabel="I have read this notice and confirm my acknowledgement."
        confirmLabel="Confirm & Acknowledge"
        cancelLabel="Cancel"
        tone="primary"
        busy={ackTarget ? busyId === ackTarget.id : false}
        onCancel={() => {
          if (busyId === null) setAckTargetId(null);
        }}
        onConfirm={() => {
          if (ackTarget) void submitReply(ackTarget.id, "ACKNOWLEDGE");
        }}
      />
    </div>
  );
}
