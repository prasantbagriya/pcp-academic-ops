"use client";

import { useEffect, useId } from "react";
import { X } from "lucide-react";

export function SideDrawer({
  open,
  onClose,
  title,
  subtitle,
  widthClass = "max-w-xl",
  zIndexClass = "z-50",
  disableEscape = false,
  children,
}: {
  open: boolean;
  onClose: () => void;
  title: string;
  subtitle?: string;
  widthClass?: string;
  zIndexClass?: string;
  disableEscape?: boolean;
  children: React.ReactNode;
}) {
  const titleId = useId();

  useEffect(() => {
    if (!open || disableEscape) return;
    function onKey(e: KeyboardEvent) {
      if (e.key === "Escape" && !e.defaultPrevented) onClose();
    }
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [open, disableEscape, onClose]);

  useEffect(() => {
    if (!open) return;
    const prevOverflow = document.body.style.overflow;
    document.body.style.overflow = "hidden";
    return () => {
      document.body.style.overflow = prevOverflow;
    };
  }, [open]);

  if (!open) return null;

  return (
    <div
      className={`fixed inset-0 ${zIndexClass} bg-[#010440]/30 backdrop-blur-[2px] flex justify-end`}
      onClick={onClose}
    >
      <div
        role="dialog"
        aria-modal="true"
        aria-labelledby={titleId}
        className={`bg-white h-full ${widthClass} w-full border-l border-[#CCD3D9]/65 shadow-[0_0_40px_rgba(1,4,64,0.08)] flex flex-col`}
        onClick={(e) => e.stopPropagation()}
      >
        <div className="px-5 sm:px-6 py-4 border-b border-[#CCD3D9]/55 bg-white flex items-start justify-between gap-3 shrink-0">
          <div className="min-w-0">
            <h2 id={titleId} className="text-[15px] font-semibold tracking-[-0.01em] text-[#010440] heading-balance truncate">
              {title}
            </h2>
            {subtitle && (
              <p className="text-xs text-slate-600 mt-0.5 text-pretty truncate">{subtitle}</p>
            )}
          </div>
          <button
            type="button"
            onClick={onClose}
            aria-label="Close drawer"
            className="w-8 h-8 inline-flex items-center justify-center rounded-lg border-0 bg-transparent hover:bg-[#F1F4F7] text-slate-600 hover:text-[#010440] btn-tactile shrink-0"
          >
            <X className="w-4 h-4" strokeWidth={1.75} />
          </button>
        </div>

        <div className="flex-1 overflow-y-auto ocs-scroll p-5 sm:p-6 bg-[#F6F8FA]">
          {children}
        </div>
      </div>
    </div>
  );
}
