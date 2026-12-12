"use client";

import { useEffect, useRef, useState } from "react";
import { Info } from "lucide-react";

interface InfoHintProps {
  text: string;
  label?: string;
  align?: "left" | "right";
}

/**
 * Compact light-colored info icon that reveals detailed helper copy on hover or click/tap
 * without cluttering the main workspace.
 */
export function InfoHint({ text, label = "More info", align = "left" }: InfoHintProps) {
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
        aria-label={label}
        aria-expanded={open}
        className="p-0.5 rounded-full text-slate-400 hover:text-[#3B4FBF] hover:bg-slate-100 border-0 transition-colors inline-flex items-center justify-center"
      >
        <Info className="w-3.5 h-3.5" strokeWidth={1.75} />
      </button>

      {open && (
        <span
          role="tooltip"
          className={`pointer-events-none absolute top-full mt-1.5 w-64 sm:w-72 p-2.5 rounded-md bg-white border border-slate-200 text-[11px] font-normal text-slate-600 leading-relaxed z-40 ${
            align === "right" ? "right-0" : "left-0"
          }`}
        >
          {text}
        </span>
      )}
    </span>
  );
}
