"use client";

import { useEffect, useRef, useState } from "react";
import { Info } from "lucide-react";

interface InfoHintProps {
  text: string;
  title?: string;
  label?: string;
  align?: "left" | "right";
}

/**
 * Compact info icon that reveals a clean structured notice box on hover, focus, or click/tap
 * without cluttering the workspace with inline explanation text.
 */
export function InfoHint({
  text,
  title = "Quick Info",
  label = "More info",
  align = "left",
}: InfoHintProps) {
  const [open, setOpen] = useState(false);
  const wrapRef = useRef<HTMLSpanElement | null>(null);

  useEffect(() => {
    if (!open) return;
    const handleOutside = (e: MouseEvent) => {
      if (wrapRef.current && !wrapRef.current.contains(e.target as Node)) {
        setOpen(false);
      }
    };
    const handleEsc = (e: KeyboardEvent) => {
      if (e.key === "Escape") setOpen(false);
    };
    document.addEventListener("mousedown", handleOutside);
    document.addEventListener("keydown", handleEsc);
    return () => {
      document.removeEventListener("mousedown", handleOutside);
      document.removeEventListener("keydown", handleEsc);
    };
  }, [open]);

  return (
    <span
      ref={wrapRef}
      onMouseEnter={() => setOpen(true)}
      onMouseLeave={() => setOpen(false)}
      className="relative inline-flex items-center align-middle"
    >
      <button
        type="button"
        onClick={(e) => {
          e.stopPropagation();
          setOpen((v) => !v);
        }}
        onFocus={() => setOpen(true)}
        onBlur={() => setOpen(false)}
        aria-label={label}
        aria-expanded={open}
        className="p-0.5 rounded-full text-slate-400 hover:text-[#3B4FBF] hover:bg-slate-100 focus:text-[#3B4FBF] focus:outline-none border-0 transition-colors inline-flex items-center justify-center"
      >
        <Info className="w-3.5 h-3.5" strokeWidth={1.85} />
      </button>

      {open && (
        <span
          role="tooltip"
          className={`pointer-events-none fixed sm:absolute left-4 right-4 sm:left-auto sm:right-auto bottom-4 sm:bottom-auto sm:top-full sm:mt-1.5 sm:w-72 rounded-md bg-white border border-slate-300 shadow-xl overflow-hidden text-left z-50 ${
            align === "right" ? "sm:right-0" : "sm:left-0"
          }`}
        >
          <span className="block px-2.5 py-1.5 bg-[#010440] text-white text-[10px] font-bold uppercase tracking-wide">
            {title}
          </span>
          <span className="block px-2.5 py-2 text-[11px] font-normal text-slate-700 leading-relaxed normal-case tracking-normal">
            {text}
          </span>
        </span>
      )}
    </span>
  );
}
