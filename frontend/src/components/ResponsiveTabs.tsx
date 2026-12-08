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
        className={`flex flex-nowrap sm:flex-wrap overflow-x-auto ocs-scroll border-b border-[#CCD3D9]/60 bg-[#F6F8FA] px-2.5 sm:px-3 pt-2 gap-1 ${className}`}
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
              className={`shrink-0 whitespace-nowrap inline-flex items-center gap-1.5 px-3 sm:px-3.5 min-h-[40px] py-2 text-xs font-semibold rounded-t-lg border-b-2 btn-tactile ${
                active
                  ? "bg-white text-[#3B4FBF] border-[#3B4FBF]"
                  : "text-slate-600 border-transparent hover:text-[#010440]"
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

  return (
    <div
      role="tablist"
      className={`card-clean rounded-xl p-1.5 flex flex-nowrap sm:flex-wrap overflow-x-auto ocs-scroll gap-1.5 bg-white ${className}`}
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
            className={`shrink-0 whitespace-nowrap inline-flex items-center gap-1.5 px-3 min-h-[40px] py-2 rounded-lg text-xs font-semibold btn-tactile ${
              active
                ? "bg-[#3B4FBF] text-white"
                : "bg-white text-[#010440] hover:bg-[#F1F4F7]"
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
