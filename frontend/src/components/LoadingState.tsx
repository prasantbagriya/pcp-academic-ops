"use client";

import { ShieldCheck } from "lucide-react";

export function LoadingState({
  label = "Loading workspace",
  compact = false,
}: {
  label?: string;
  compact?: boolean;
}) {
  const cleanLabel = label.replace(/\.{3}$/, "");
  return (
    <div
      role="status"
      aria-live="polite"
      className={
        compact
          ? "card-clean rounded-lg p-6 sm:p-8 bg-white flex flex-col items-center justify-center gap-3 text-center"
          : "min-h-[60vh] w-full flex flex-col items-center justify-center p-6 text-center"
      }
    >
      <div className="relative flex items-center justify-center w-10 h-10">
        <span className="absolute inset-0 rounded-full border-2 border-slate-200" />
        <span className="absolute inset-0 rounded-full border-2 border-transparent border-t-[#3B4FBF] animate-spin" />
        <span className="w-6 h-6 rounded-full bg-[#010440] text-white flex items-center justify-center">
          <ShieldCheck className="w-3.5 h-3.5 text-[#99A637]" strokeWidth={1.6} />
        </span>
      </div>

      <div className="text-xs font-medium text-[#010440]">{cleanLabel}</div>
    </div>
  );
}
