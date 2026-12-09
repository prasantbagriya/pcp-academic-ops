"use client";

import { useEffect } from "react";
import { AlertTriangle, ShieldAlert, X } from "lucide-react";

type ConfirmTone = "danger" | "warning" | "primary";

export function ConfirmActionModal({
  open,
  onCancel,
  onConfirm,
  title,
  description,
  details,
  safetyNote,
  confirmLabel = "Confirm",
  cancelLabel = "Cancel",
  tone = "danger",
  busy = false,
}: {
  open: boolean;
  onCancel: () => void;
  onConfirm: () => void | Promise<void>;
  title: string;
  description: string;
  details?: string;
  safetyNote?: string;
  confirmLabel?: string;
  cancelLabel?: string;
  tone?: ConfirmTone;
  busy?: boolean;
}) {
  useEffect(() => {
    if (!open) return;
    const onKeyDown = (e: KeyboardEvent) => {
      if (e.key === "Escape" && !busy) {
        onCancel();
      }
    };
    window.addEventListener("keydown", onKeyDown);
    return () => window.removeEventListener("keydown", onKeyDown);
  }, [open, busy, onCancel]);

  if (!open) return null;

  const confirmButtonClass =
    tone === "danger"
      ? "bg-red-600 text-white hover:bg-red-700"
      : tone === "warning"
        ? "bg-amber-600 text-white hover:bg-amber-700"
        : "bg-[#010440] text-white hover:bg-[#3B4FBF]";

  const toneBadgeClass =
    tone === "danger"
      ? "bg-red-50 text-red-700 border-red-200"
      : tone === "warning"
        ? "bg-amber-50 text-amber-800 border-amber-200"
        : "bg-indigo-50 text-[#010440] border-indigo-200";

  return (
    <div
      className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-900/50 backdrop-blur-[1px]"
      onClick={() => {
        if (!busy) onCancel();
      }}
    >
      <div
        role="dialog"
        aria-modal="true"
        aria-labelledby="confirm-action-modal-title"
        className="w-full max-w-md bg-white card-clean rounded-md overflow-hidden shadow-xl"
        onClick={(e) => e.stopPropagation()}
      >
        <div className="bg-[#010440] text-white px-4 py-3 flex items-center justify-between gap-3">
          <div className="flex items-center gap-2 min-w-0">
            <ShieldAlert className="w-4 h-4 shrink-0 text-[#BAC4F2]" />
            <h3
              id="confirm-action-modal-title"
              className="text-sm font-bold truncate"
            >
              {title}
            </h3>
          </div>
          <button
            type="button"
            onClick={onCancel}
            disabled={busy}
            aria-label="Close confirmation"
            className="w-7 h-7 rounded-[4px] flex items-center justify-center text-white/80 hover:text-white hover:bg-white/10 transition-colors disabled:opacity-40"
          >
            <X className="w-4 h-4" />
          </button>
        </div>

        <div className="p-4 space-y-3 bg-[#F6F8FA]">
          <div className="bg-white rounded-[4px] border border-slate-200 p-3.5 space-y-2">
            <p className="text-xs sm:text-sm font-medium text-[#010440] leading-relaxed">
              {description}
            </p>
            {details && (
              <div
                className={`rounded-[4px] border px-2.5 py-1.5 text-[11px] font-medium ${toneBadgeClass}`}
              >
                {details}
              </div>
            )}
            {safetyNote && (
              <div className="flex items-start gap-2 rounded-[4px] border border-emerald-200 bg-emerald-50/70 px-2.5 py-2 text-[11px] text-emerald-900 leading-relaxed">
                <AlertTriangle className="w-3.5 h-3.5 shrink-0 text-emerald-700 mt-0.5" />
                <span>{safetyNote}</span>
              </div>
            )}
          </div>

          <div className="flex items-center justify-end gap-2 pt-1">
            <button
              type="button"
              onClick={onCancel}
              disabled={busy}
              className="px-3.5 py-1.5 rounded-[4px] bg-white border border-slate-300 text-xs font-semibold text-slate-700 hover:bg-slate-50 transition-colors btn-tactile disabled:opacity-50"
            >
              {cancelLabel}
            </button>
            <button
              type="button"
              onClick={onConfirm}
              disabled={busy}
              className={`px-4 py-1.5 rounded-[4px] text-xs font-semibold transition-colors btn-tactile disabled:opacity-60 ${confirmButtonClass}`}
            >
              {busy ? "Processing..." : confirmLabel}
            </button>
          </div>
        </div>
      </div>
    </div>
  );
}
