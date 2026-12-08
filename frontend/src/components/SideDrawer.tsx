"use client";

import { useEffect } from "react";
import { X } from "lucide-react";

export function SideDrawer({
  open,
  onClose,
  title,
  subtitle,
  widthClass = "max-w-xl",
  children,
}: {
  open: boolean;
  onClose: () => void;
  title: string;
  subtitle?: string;
  widthClass?: string;
  children: React.ReactNode;
}) {
  useEffect(() => {
    if (!open) return;
    function onKey(e: KeyboardEvent) {
      if (e.key === "Escape") onClose();
    }
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [open, onClose]);

  if (!open) return null;

  return (
    <div
      className="fixed inset-0 z-50 bg-[#010440]/40 flex justify-end"
      onClick={onClose}
    >
      <div
        role="dialog"
        aria-modal="true"
        className={`bg-white h-full ${widthClass} w-full border-l-2 border-[#CCD3D9] flex flex-col`}
        onClick={(e) => e.stopPropagation()}
      >
        <div className="px-4 sm:px-5 py-3.5 border-b border-[#CCD3D9] bg-[#F6F8FA] flex items-start justify-between gap-3 shrink-0">
          <div className="min-w-0">
            <h2 className="text-sm font-bold text-[#010440] truncate">{title}</h2>
            {subtitle && (
              <p className="text-[11px] text-[#4B71BF] mt-0.5 truncate">{subtitle}</p>
            )}
          </div>
          <button
            type="button"
            onClick={onClose}
            aria-label="Close drawer"
            className="p-1.5 rounded-[4px] border-2 border-[#CCD3D9] hover:border-[#3B4FBF] bg-white text-[#010440] btn-tactile shrink-0"
          >
            <X className="w-4 h-4" />
          </button>
        </div>

        <div className="flex-1 overflow-y-auto ocs-scroll p-4 sm:p-5 bg-[#F6F8FA]">
          {children}
        </div>
      </div>
    </div>
  );
}
