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
      <div className="p-8 rounded-2xl border-[0.5px] border-[#CCD3D9]/60 bg-white text-center text-xs text-slate-600">
        {emptyText}
      </div>
    );
  }

  return (
    <div className="space-y-2">
      {items.map((n) => {
        const meta = n.payload || {};
        const changes = Array.isArray(meta.changes) ? meta.changes : [];
        const eventLabel = meta.event_label || n.event_type;
        const reason = meta.reason || n.body;
        const actorName = meta.actor_name;

        return (
          <div
            key={n.id}
            className="rounded-xl border-[0.5px] border-[#CCD3D9]/65 bg-white p-4 space-y-2"
          >
            <div className="flex flex-wrap items-center justify-between gap-2">
              <div className="flex flex-wrap items-center gap-1.5">
                <span
                  className={`px-2 py-0.5 rounded-full text-[10px] font-semibold ${
                    n.channel === "WHATSAPP"
                      ? "bg-[#99A637]/15 text-[#495113]"
                      : "bg-[#3B4FBF]/10 text-[#3B4FBF]"
                  }`}
                >
                  {n.channel}
                </span>
                <span className="px-2 py-0.5 rounded-full text-[10px] font-medium bg-[#F1F4F7] text-slate-700">
                  {eventLabel}
                </span>
                {n.faculty?.faculty_code && (
                  <span className="font-mono text-[11px] font-semibold text-[#3B4FBF]">
                    {n.faculty.faculty_code}
                  </span>
                )}
              </div>

              <div className="flex items-center gap-1.5 shrink-0">
                <span className="font-mono text-[10px] px-2 py-0.5 rounded-full bg-[#F6F8FA] text-slate-600">
                  {n.status}
                </span>
                {onDismiss && (
                  <button
                    type="button"
                    onClick={() => onDismiss(n.id)}
                    aria-label="Dismiss notification"
                    title="Dismiss notification"
                    className="w-6 h-6 inline-flex items-center justify-center rounded-md border-0 hover:bg-rose-50 text-slate-500 hover:text-rose-600 transition-colors"
                  >
                    <X className="w-3.5 h-3.5" />
                  </button>
                )}
              </div>
            </div>

            <div>
              <div className="text-[13px] font-semibold text-[#010440]">{n.title}</div>
              <div className="text-xs text-slate-700 mt-0.5 text-pretty">
                <span className="font-medium text-[#010440]">Why:</span> {reason}
              </div>
            </div>

            {changes.length > 0 && (
              <div className="rounded-lg bg-[#F6F8FA] p-2.5 space-y-1">
                <div className="text-[11px] font-medium text-slate-600">
                  Changes recorded
                </div>
                {changes.map((c, idx) => (
                  <div
                    key={`${n.id}-chg-${idx}`}
                    className="text-[11px] flex flex-wrap items-center gap-1.5 text-[#010440]"
                  >
                    <span className="font-medium">{c.field}:</span>
                    <span className="px-1.5 py-0.5 rounded-md bg-white text-slate-600 line-through">
                      {c.old}
                    </span>
                    <span className="text-[#4B71BF] font-semibold">→</span>
                    <span className="px-1.5 py-0.5 rounded-md bg-[#3B4FBF]/[0.08] text-[#010440] font-semibold">
                      {c.new}
                    </span>
                  </div>
                ))}
              </div>
            )}

            {!compact && (
              <div className="flex flex-wrap items-center justify-between gap-2 pt-1 text-[10px] text-slate-600">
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
