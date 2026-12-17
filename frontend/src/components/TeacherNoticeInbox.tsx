"use client";

import { useCallback, useEffect, useMemo, useState } from "react";
import { FileText, Search, X } from "lucide-react";
import { ConfirmActionModal } from "@/components/ConfirmActionModal";
import { LoadingState } from "@/components/LoadingState";
import { NoticeCompactCard, NoticeDetailDrawer } from "@/components/NoticeDetailDrawer";
import { apiRequest, downloadFormalNoticePdf } from "@/lib/api";
import type { TeacherNoticeItem } from "@/lib/types";

type TeacherFilter = "all" | "action" | "objection" | "approved" | "rejected";

function matchesTeacherFilter(n: TeacherNoticeItem, filter: TeacherFilter): boolean {
  if (filter === "all") return true;
  if (filter === "action") return Boolean(n.is_reply_window_open);
  if (filter === "objection") return n.reply_status === "OBJECTION_PENDING";
  if (filter === "rejected") {
    return (
      n.reply_status === "NOTICE_REJECTED" ||
      n.reply_status === "OBJECTION_APPROVED" ||
      n.final_validity_status === "REJECTED_REMOVED"
    );
  }
  return (
    n.reply_status === "NOTICE_APPROVED" ||
    n.reply_status === "OBJECTION_REJECTED" ||
    n.reply_status === "ACKNOWLEDGED" ||
    Boolean(n.acknowledged_at)
  );
}

export function TeacherNoticeInbox({
  externalNotices,
  loading: externalLoading = false,
  allowReplyActions = true,
  heading = "Official Notices, Replies & Academic Head Decisions",
  subtitle = "Click any notice to read the full letter, download PDF, acknowledge via confirmation popup, or raise an objection within the reply timeline.",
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

  const [filter, setFilter] = useState<TeacherFilter>("all");
  const [query, setQuery] = useState("");
  const [selectedNoticeId, setSelectedNoticeId] = useState<number | null>(null);
  const [openObjectionInDrawer, setOpenObjectionInDrawer] = useState(false);
  const [ackTargetId, setAckTargetId] = useState<number | null>(null);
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

  const items = useMemo(
    () => (isControlled ? externalNotices : internalNotices),
    [isControlled, externalNotices, internalNotices]
  );
  const busy = isControlled ? externalLoading : internalLoading;

  const selectedNotice = useMemo(
    () => (selectedNoticeId === null ? null : items.find((x) => x.id === selectedNoticeId) || null),
    [items, selectedNoticeId]
  );
  const ackTarget = useMemo(
    () => (ackTargetId === null ? null : items.find((x) => x.id === ackTargetId) || null),
    [items, ackTargetId]
  );

  const counts = useMemo(() => {
    return {
      all: items.length,
      action: items.filter((n) => matchesTeacherFilter(n, "action")).length,
      objection: items.filter((n) => matchesTeacherFilter(n, "objection")).length,
      approved: items.filter((n) => matchesTeacherFilter(n, "approved")).length,
      rejected: items.filter((n) => matchesTeacherFilter(n, "rejected")).length,
    };
  }, [items]);

  const filteredItems = useMemo(() => {
    const q = query.trim().toLowerCase();
    return items.filter((n) => {
      if (!matchesTeacherFilter(n, filter)) return false;
      if (!q) return true;
      return (
        n.title.toLowerCase().includes(q) ||
        (n.reference_no || "").toLowerCase().includes(q) ||
        (n.custom_type_label || n.category || "").toLowerCase().includes(q) ||
        (n.notice_date || "").toLowerCase().includes(q)
      );
    });
  }, [items, filter, query]);

  async function submitNoticeReply(
    noticeId: number,
    action: "ACKNOWLEDGE" | "OBJECTION",
    objectionText?: string
  ): Promise<boolean> {
    if (action === "OBJECTION" && (!objectionText || objectionText.trim().length < 5)) {
      setBanner({
        type: "err",
        text: "Please enter at least 5 characters explaining your objection.",
      });
      return false;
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
            reply_text: action === "OBJECTION" ? objectionText?.trim() : undefined,
          }),
        }
      );

      if (!isControlled && res.data) {
        setInternalNotices((prev) => prev.map((x) => (x.id === noticeId ? res.data! : x)));
      }
      if (action === "ACKNOWLEDGE") {
        setAckTargetId(null);
      } else {
        setOpenObjectionInDrawer(false);
      }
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
      return true;
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof Error ? err.message : "Unable to record notice response.",
      });
      return false;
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

  const ackDetails = ackTarget
    ? [
        ackTarget.reference_no || `Notice #${ackTarget.id}`,
        ackTarget.title,
        `Date: ${ackTarget.notice_date}`,
        (ackTarget.fault_total_points ?? 0) > 0
          ? `Linked Fault: +${ackTarget.fault_total_points} pt (${
              ackTarget.fault_rule_name || ackTarget.fault_rule_code || "Discipline Fault"
            })`
          : null,
      ]
        .filter(Boolean)
        .join(" · ")
    : undefined;

  return (
    <div className="space-y-3">
      {/* Compact Header & Summary Counts */}
      <div className="card-clean rounded-md p-3.5 sm:p-4 bg-white space-y-3 overflow-hidden min-w-0">
        <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-2.5 min-w-0">
          <div className="min-w-0 flex-1">
            <div className="text-sm font-bold text-[#010440] flex items-center gap-2">
              <FileText className="w-4 h-4 text-[#3B4FBF] shrink-0" />
              <span className="truncate">{heading}</span>
            </div>
            <p className="text-xs text-slate-500 mt-0.5">{subtitle}</p>
          </div>
          <div className="flex flex-nowrap items-center gap-1.5 text-[11px] font-semibold max-w-full overflow-x-auto ocs-scroll shrink-0">
            <span className="px-2.5 py-1 rounded-[4px] bg-[#F6F8FA] border border-slate-200 text-[#010440] whitespace-nowrap shrink-0">
              Total: {counts.all}
            </span>
            {counts.action > 0 && (
              <span className="px-2.5 py-1 rounded-[4px] bg-[#EEF2FF] border border-[#3B4FBF]/30 text-[#3B4FBF] whitespace-nowrap shrink-0">
                Open: {counts.action}
              </span>
            )}
            {counts.objection > 0 && (
              <span className="px-2.5 py-1 rounded-[4px] bg-amber-50 border border-amber-300 text-amber-950 whitespace-nowrap shrink-0">
                Pending AH: {counts.objection}
              </span>
            )}
          </div>
        </div>

        {/* Filter Chips & Search — single clean scrollable row inside card */}
        {items.length > 0 && (
          <div className="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-2 pt-2 border-t border-slate-100 min-w-0">
            <div className="flex flex-nowrap items-center gap-1.5 w-full lg:w-auto max-w-full overflow-x-auto ocs-scroll pb-0.5 min-w-0">
              {(
                [
                  { id: "all", label: `All (${counts.all})` },
                  { id: "action", label: `Action Needed (${counts.action})` },
                  { id: "objection", label: `Pending Review (${counts.objection})` },
                  { id: "approved", label: `Approved (${counts.approved})` },
                  ...(counts.rejected > 0
                    ? [{ id: "rejected" as const, label: `Removed (${counts.rejected})` }]
                    : []),
                ] as Array<{ id: TeacherFilter; label: string }>
              ).map((chip) => (
                <button
                  key={chip.id}
                  type="button"
                  onClick={() => setFilter(chip.id)}
                  className={`px-2 py-1 sm:px-2.5 rounded-[4px] text-[10.5px] sm:text-[11px] font-semibold border transition-colors whitespace-nowrap shrink-0 btn-tactile ${
                    filter === chip.id
                      ? "bg-[#010440] text-white border-[#010440]"
                      : chip.id === "action" && counts.action > 0
                        ? "bg-[#EEF2FF] text-[#3B4FBF] border-[#3B4FBF]/35"
                        : "bg-white text-[#010440] border-slate-200 hover:border-[#3B4FBF]/40"
                  }`}
                >
                  {chip.label}
                </button>
              ))}
            </div>

            {items.length >= 4 && (
              <div className="relative w-full lg:w-52 shrink-0">
                <Search className="w-3.5 h-3.5 text-slate-400 absolute left-2.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                <input
                  type="search"
                  value={query}
                  onChange={(e) => setQuery(e.target.value)}
                  placeholder="Search Ref No or title..."
                  className="w-full pl-8 pr-2.5 py-1.5 text-xs border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white text-[#010440] focus:outline-none"
                />
              </div>
            )}
          </div>
        )}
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
          <button type="button" aria-label="Dismiss message" onClick={() => setBanner(null)}>
            <X className="w-3.5 h-3.5" />
          </button>
        </div>
      )}

      {busy && items.length === 0 ? (
        <LoadingState label="Loading your official notices..." compact />
      ) : items.length === 0 ? (
        <div className="card-clean rounded-md p-8 text-center text-xs text-slate-500 bg-white">
          No official notices or disciplinary circulars have been issued to your profile yet.
        </div>
      ) : filteredItems.length === 0 ? (
        <div className="card-clean rounded-md p-6 text-center text-xs text-slate-500 bg-white">
          No notices match the selected filter.
        </div>
      ) : (
        <div className="space-y-2">
          {filteredItems.map((n) => (
            <NoticeCompactCard
              key={n.id}
              notice={n}
              mode="teacher"
              allowTeacherActions={allowReplyActions}
              busy={busyId === n.id}
              onView={(item) => {
                setOpenObjectionInDrawer(false);
                setSelectedNoticeId(item.id);
              }}
              onDownloadPdf={(item) => void handleDownloadPdf(item)}
              onAcknowledgeClick={(item) => setAckTargetId(item.id)}
              onObjectionClick={(item) => {
                setOpenObjectionInDrawer(true);
                setSelectedNoticeId(item.id);
              }}
            />
          ))}
        </div>
      )}

      {/* Full Notice Details Slide-Over Drawer */}
      <NoticeDetailDrawer
        notice={selectedNotice}
        mode="teacher"
        allowTeacherActions={allowReplyActions}
        initialShowObjectionForm={openObjectionInDrawer}
        busy={selectedNotice ? busyId === selectedNotice.id : false}
        disableEscape={Boolean(ackTarget)}
        onClose={() => {
          setSelectedNoticeId(null);
          setOpenObjectionInDrawer(false);
        }}
        onDownloadPdf={(item) => void handleDownloadPdf(item)}
        onAcknowledgeClick={(item) => setAckTargetId(item.id)}
        onSubmitObjection={(noticeId, text) => submitNoticeReply(noticeId, "OBJECTION", text)}
      />

      {/* Second-Approval Confirmation Popup for Teacher Acknowledge */}
      <ConfirmActionModal
        open={Boolean(ackTarget)}
        onCancel={() => {
          if (busyId === null) setAckTargetId(null);
        }}
        onConfirm={async () => {
          if (!ackTarget) return;
          await submitNoticeReply(ackTarget.id, "ACKNOWLEDGE");
        }}
        title="Confirm Notice Acknowledgement"
        description="Please review and confirm before accepting this official notice. Your acknowledgement will be recorded permanently."
        details={ackDetails}
        safetyNote="Once acknowledged, this notice remains Approved in your profile & reports and you cannot submit an objection later."
        requireConfirmCheckboxLabel="I have read this notice and confirm my acknowledgement."
        confirmLabel="Confirm & Acknowledge"
        cancelLabel="Cancel"
        tone="primary"
        busy={ackTarget ? busyId === ackTarget.id : false}
      />
    </div>
  );
}
