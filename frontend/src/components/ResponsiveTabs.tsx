"use client";

import type { ReactNode } from "react";

export interface ResponsiveTabOption<T extends string> {
  id: T;
  label: string;
  icon?: ReactNode;
}

export function ResponsiveTabs<T extends string>({
  items,
  activeId,
  onChange,
  variant = "pill",
  className = "",
}: {
  items: Array<ResponsiveTabOption<T>>;
  activeId: T;
  onChange: (id: T) => void;
  variant?: "pill" | "underline";
  className?: string;
}) {
  if (variant === "underline") {
    return (
      <div
        role="tablist"
        className={`flex flex-nowrap overflow-x-auto ocs-scroll sm:flex-wrap items-center border-b border-[#CCD3D9]/60 bg-white px-2 sm:px-4 gap-1 ${className}`}
      >
        {items.map((item) => {
          const active = activeId === item.id;
          return (
            <button
              key={item.id}
              type="button"
              role="tab"
              aria-selected={active}
              onClick={() => onChange(item.id)}
              className={`relative inline-flex items-center justify-center gap-1.5 px-3 min-h-[40px] py-2 text-xs whitespace-nowrap shrink-0 border-0 transition-colors ${
                active
                  ? "text-[#010440] font-semibold"
                  : "text-slate-600 font-medium hover:text-[#010440]"
              }`}
            >
              {item.icon}
              <span>{item.label}</span>
              {active && (
                <span className="absolute bottom-0 left-2 right-2 h-[2px] rounded-full bg-[#3B4FBF]" />
              )}
            </button>
          );
        })}
      </div>
    );
  }

  return (
    <div
      role="tablist"
      className={`rounded-xl bg-[#EEF1F5] p-1 flex flex-nowrap overflow-x-auto ocs-scroll sm:flex-wrap items-center gap-1 border-[0.5px] border-[#CCD3D9]/50 w-full sm:w-fit max-w-full ${className}`}
    >
      {items.map((item) => {
        const active = activeId === item.id;
        return (
          <button
            key={item.id}
            type="button"
            role="tab"
            aria-selected={active}
            onClick={() => onChange(item.id)}
            className={`inline-flex items-center justify-center gap-1.5 px-3.5 min-h-[34px] py-1.5 rounded-lg text-xs whitespace-nowrap shrink-0 btn-tactile ${
              active
                ? "bg-white text-[#010440] font-semibold border border-[#CCD3D9]/65 shadow-[0_1px_2px_rgba(1,4,64,0.06)]"
                : "bg-transparent text-slate-700 font-medium border-0 hover:text-[#010440] hover:bg-white/60"
            }`}
          >
            {item.icon}
            <span>{item.label}</span>
          </button>
        );
      })}
    </div>
  );
}
