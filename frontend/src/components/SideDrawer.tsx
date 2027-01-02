"use client";

import { useEffect, useId, useRef } from "react";
import { X } from "lucide-react";

// Module-level stack so nested drawers handle Escape top-down and never unlock body scroll early.
const openDrawerStack: string[] = [];
let lockedScrollCount = 0;
let savedBodyOverflow = "";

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
  const drawerToken = useId();
  const closeBtnRef = useRef<HTMLButtonElement | null>(null);
  const previousFocusRef = useRef<HTMLElement | null>(null);

  useEffect(() => {
    if (!open) return;
    openDrawerStack.push(drawerToken);
    if (lockedScrollCount === 0) {
      savedBodyOverflow = document.body.style.overflow;
      document.body.style.overflow = "hidden";
    }
    lockedScrollCount += 1;

    previousFocusRef.current =
      document.activeElement instanceof HTMLElement ? document.activeElement : null;
    const focusTimer = window.setTimeout(() => {
      closeBtnRef.current?.focus();
    }, 0);

    return () => {
      window.clearTimeout(focusTimer);
      const idx = openDrawerStack.lastIndexOf(drawerToken);
      if (idx !== -1) openDrawerStack.splice(idx, 1);
      lockedScrollCount = Math.max(0, lockedScrollCount - 1);
      if (lockedScrollCount === 0) {
        document.body.style.overflow = savedBodyOverflow;
      }
      if (previousFocusRef.current && document.body.contains(previousFocusRef.current)) {
        previousFocusRef.current.focus();
      }
    };
  }, [open, drawerToken]);

  useEffect(() => {
    if (!open || disableEscape) return;
    function onKey(e: KeyboardEvent) {
      if (e.key !== "Escape" || e.defaultPrevented) return;
      if (openDrawerStack[openDrawerStack.length - 1] !== drawerToken) return;
      e.preventDefault();
      onClose();
    }
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [open, disableEscape, drawerToken, onClose]);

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
            ref={closeBtnRef}
            type="button"
            onClick={onClose}
            aria-label="Close drawer"
            className="w-9 h-9 inline-flex items-center justify-center rounded-lg border-0 bg-transparent hover:bg-[#F1F4F7] text-slate-600 hover:text-[#010440] btn-tactile shrink-0"
          >
            <X className="w-4 h-4" strokeWidth={1.75} aria-hidden="true" />
          </button>
        </div>

        <div className="flex-1 overflow-y-auto ocs-scroll p-5 sm:p-6 bg-[#F6F8FA]">
          {children}
        </div>
      </div>
    </div>
  );
}
