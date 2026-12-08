"use client";

import { ShieldCheck } from "lucide-react";

export function LoadingState({
  label = "Loading workspace...",
  compact = false,
}: {
  label?: string;
  compact?: boolean;
}) {
  return (
    <div
      role="status"
      aria-live="polite"
      className={
        compact
          ? "card-clean rounded-md p-6 sm:p-8 bg-white flex flex-col items-center justify-center gap-3.5 text-center"
          : "min-h-[60vh] w-full flex flex-col items-center justify-center p-6 text-center"
      }
    >
      <div className="relative flex items-center justify-center w-11 h-11">
        <span className="absolute inset-0 rounded-full border-2 border-slate-200" />
        <span className="absolute inset-0 rounded-full border-2 border-transparent border-t-[#3B4FBF] border-r-[#99A637] animate-spin" />
        <span className="w-7 h-7 rounded-full bg-[#010440] text-white flex items-center justify-center">
          <ShieldCheck className="w-3.5 h-3.5 text-[#99A637]" />
        </span>
      </div>

      <div className="space-y-1">
        <div className="text-xs font-semibold text-[#010440] tracking-wide">{label}</div>
        <div className="flex items-center justify-center gap-1">
          <span className="w-1.5 h-1.5 rounded-full bg-[#3B4FBF] animate-pulse" />
          <span className="w-1.5 h-1.5 rounded-full bg-[#99A637] animate-pulse [animation-delay:150ms]" />
          <span className="w-1.5 h-1.5 rounded-full bg-[#010440] animate-pulse [animation-delay:300ms]" />
        </div>
      </div>

      {!compact && (
        <div className="w-full max-w-xs space-y-2 pt-1">
          <div className="h-2 rounded-full bg-slate-200/80 animate-pulse" />
          <div className="h-2 w-4/5 mx-auto rounded-full bg-slate-200/60 animate-pulse" />
        </div>
      )}
    </div>
  );
}
