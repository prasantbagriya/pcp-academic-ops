"use client";

import { useEffect, useId, useState } from "react";
import { AlertTriangle, X } from "lucide-react";

export interface PromptConfirmDialogConfig {
  mode: "confirm" | "prompt";
  title: string;
  message: string;
  confirmLabel?: string;
  cancelLabel?: string;
  tone?: "warning" | "danger" | "primary";
  inputLabel?: string;
  inputPlaceholder?: string;
  defaultValue?: string;
  required?: boolean;
  minLength?: number;
  onConfirm: (value: string) => void | Promise<void>;
}

interface PromptConfirmDialogProps {
  config: PromptConfirmDialogConfig | null;
  onClose: () => void;
}

export function PromptConfirmDialog({ config, onClose }: PromptConfirmDialogProps) {
  if (!config) return null;
  return (
    <PromptConfirmDialogInner
      key={`${config.mode}:${config.title}:${config.message}`}
      config={config}
      onClose={onClose}
    />
  );
}

function PromptConfirmDialogInner({
  config,
  onClose,
}: {
  config: PromptConfirmDialogConfig;
  onClose: () => void;
}) {
  const titleId = useId();
  const inputId = useId();
  const [value, setValue] = useState(config.defaultValue ?? "");
  const [busy, setBusy] = useState(false);

  const minLen = config.required ? Math.max(1, config.minLength ?? 1) : 0;
  const trimmed = value.trim();
  const isInvalid = config.mode === "prompt" && config.required && trimmed.length < minLen;

  useEffect(() => {
    const onKeyDown = (e: KeyboardEvent) => {
      if (e.key === "Escape" && !busy) {
        onClose();
      }
    };
    window.addEventListener("keydown", onKeyDown);
    return () => window.removeEventListener("keydown", onKeyDown);
  }, [busy, onClose]);

  const tone = config.tone ?? "primary";
  const confirmClasses =
    tone === "danger"
      ? "bg-rose-600 hover:bg-rose-700 text-white"
      : tone === "warning"
        ? "bg-amber-600 hover:bg-amber-700 text-white"
        : "bg-[#3B4FBF] hover:bg-[#010440] text-white";

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault();
    if (isInvalid || busy) return;
    setBusy(true);
    try {
      await config.onConfirm(value);
      onClose();
    } finally {
      setBusy(false);
    }
  }

  return (
    <div
      className="fixed inset-0 z-[100] flex items-center justify-center bg-slate-950/50 p-4"
      onClick={() => {
        if (!busy) onClose();
      }}
    >
      <div
        role="dialog"
        aria-modal="true"
        aria-labelledby={titleId}
        className="w-full max-w-md rounded-[4px] bg-white border border-[#ccd3d9] shadow-xl overflow-hidden"
        onClick={(e) => e.stopPropagation()}
      >
        <div className="flex items-start justify-between gap-3 px-4 py-3 bg-[#F6F8FA] border-b border-[#ccd3d9]">
          <div className="flex items-center gap-2 min-w-0">
            <AlertTriangle
              className={`w-4 h-4 shrink-0 ${
                tone === "danger"
                  ? "text-rose-600"
                  : tone === "warning"
                    ? "text-amber-600"
                    : "text-[#3B4FBF]"
              }`}
            />
            <h2 id={titleId} className="text-sm font-bold text-[#010440] truncate">
              {config.title}
            </h2>
          </div>
          <button
            type="button"
            disabled={busy}
            onClick={onClose}
            aria-label="Close dialog"
            className="text-slate-500 hover:text-slate-800 disabled:opacity-50"
          >
            <X className="w-4 h-4" />
          </button>
        </div>

        <form onSubmit={(e) => void handleSubmit(e)} className="p-4 space-y-3">
          <p className="text-xs text-slate-700 whitespace-pre-line leading-relaxed">
            {config.message}
          </p>

          {config.mode === "prompt" && (
            <div className="space-y-1">
              {config.inputLabel && (
                <label htmlFor={inputId} className="block text-[11px] font-bold text-[#010440]">
                  {config.inputLabel}
                </label>
              )}
              <textarea
                id={inputId}
                autoFocus
                rows={3}
                value={value}
                onChange={(e) => setValue(e.target.value)}
                placeholder={config.inputPlaceholder ?? "Enter details..."}
                className="w-full rounded-[4px] border border-[#ccd3d9] px-2.5 py-2 text-xs text-[#010440] focus:outline-none focus:border-[#3B4FBF]"
                onKeyDown={(e) => {
                  if ((e.ctrlKey || e.metaKey) && e.key === "Enter" && !isInvalid && !busy) {
                    e.preventDefault();
                    void handleSubmit(e);
                  }
                }}
              />
              {config.required && trimmed.length > 0 && trimmed.length < minLen && (
                <p className="text-[11px] text-rose-700">
                  Please enter at least {minLen} characters.
                </p>
              )}
            </div>
          )}

          <div className="flex items-center justify-end gap-2 pt-1">
            <button
              type="button"
              disabled={busy}
              onClick={onClose}
              className="px-3 py-1.5 rounded-[4px] border border-[#ccd3d9] bg-white hover:bg-slate-50 text-xs font-semibold text-slate-700 disabled:opacity-50"
            >
              {config.cancelLabel ?? "Cancel"}
            </button>
            <button
              type="submit"
              autoFocus={config.mode === "confirm"}
              disabled={busy || isInvalid}
              className={`px-3.5 py-1.5 rounded-[4px] text-xs font-semibold disabled:opacity-50 ${confirmClasses}`}
            >
              {busy ? "Working..." : (config.confirmLabel ?? "Confirm")}
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}
