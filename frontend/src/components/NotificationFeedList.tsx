"use client";

import { X } from "lucide-react";
import type { NotificationLogItem } from "@/lib/types";

export function NotificationFeedList({
  items,
  emptyText = "No notifications recorded yet.",
  compact = false,
  onDismiss,
}: {
  items: NotificationLogItem[];
  emptyText?: string;
  compact?: boolean;
  onDismiss?: (id: number) => void;
}) {
  if (items.length === 0) {
    return (
      <div className="p-6 rounded-xl border border-slate-200 bg-[#F6F8FA] text-center text-xs text-slate-500">
        {emptyText}
      </div>
    );
  }

  return (
    <div className="space-y-2.5">
      {items.map((n) => {
        const meta = n.payload || {};
        const changes = Array.isArray(meta.changes) ? meta.changes : [];
        const eventLabel = meta.event_label || n.event_type;
        const reason = meta.reason || n.body;
        const actorName = meta.actor_name;

        return (
          <div
            key={n.id}
            className="rounded-xl border border-slate-200 bg-white p-3.5 space-y-2"
          >
            <div className="flex flex-wrap items-center justify-between gap-2">
              <div className="flex flex-wrap items-center gap-1.5">
                <span
                  className={`px-2 py-0.5 rounded text-[10px] font-bold ${
                    n.channel === "WHATSAPP"
                      ? "bg-[#99A637]/20 text-[#010440]"
                      : "bg-[#3B4FBF] text-white"
                  }`}
                >
                  {n.channel}
                </span>
                <span className="px-2 py-0.5 rounded text-[10px] font-semibold bg-[#F1F4F7] border border-slate-200 text-[#010440]">
                  {eventLabel}
                </span>
                {n.faculty?.faculty_code && (
                  <span className="font-mono text-[11px] font-bold text-[#3B4FBF]">
                    {n.faculty.faculty_code}
                  </span>
                )}
              </div>

              <div className="flex items-center gap-1.5 shrink-0">
                <span className="font-mono text-[10px] px-2 py-0.5 rounded bg-[#F6F8FA] border border-slate-200 text-slate-600">
                  {n.status}
                </span>
                {onDismiss && (
                  <button
                    type="button"
                    onClick={() => onDismiss(n.id)}
                    aria-label="Dismiss notification"
                    title="Dismiss notification"
                    className="p-1 rounded border border-slate-200 hover:border-rose-300 bg-white text-slate-400 hover:text-rose-600 transition-colors"
                  >
                    <X className="w-3 h-3" />
                  </button>
                )}
              </div>
            </div>

            <div>
              <div className="text-xs font-semibold text-[#010440]">{n.title}</div>
              <div className="text-xs text-slate-600 mt-0.5">
                <span className="font-semibold text-[#010440]">Why:</span> {reason}
              </div>
            </div>

            {changes.length > 0 && (
              <div className="rounded-md bg-[#F6F8FA] border border-slate-200/70 p-2.5 space-y-1">
                <div className="text-xs font-medium text-slate-600">
                  Changes recorded
                </div>
                {changes.map((c, idx) => (
                  <div
                    key={`${n.id}-chg-${idx}`}
                    className="text-[11px] flex flex-wrap items-center gap-1.5 text-[#010440]"
                  >
                    <span className="font-semibold">{c.field}:</span>
                    <span className="px-1.5 py-0.5 rounded bg-white border border-slate-200 text-slate-500 line-through">
                      {c.old}
                    </span>
                    <span className="text-[#4B71BF] font-bold">→</span>
                    <span className="px-1.5 py-0.5 rounded bg-white border border-[#3B4FBF]/40 text-[#010440] font-semibold">
                      {c.new}
                    </span>
                  </div>
                ))}
              </div>
            )}

            {!compact && (
              <div className="flex flex-wrap items-center justify-between gap-2 pt-1 text-[10px] text-slate-500">
                <span>
                  {actorName ? `Changed by: ${actorName}` : "Automated Update"} · To:{" "}
                  <span className="font-mono">{n.recipient}</span>
                </span>
                <span className="font-mono tabular-nums">
                  {n.sent_at ? new Date(n.sent_at).toLocaleString() : ""}
                </span>
              </div>
            )}
          </div>
        );
      })}
    </div>
  );
}
