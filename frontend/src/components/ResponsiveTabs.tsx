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
        className={`grid grid-cols-2 sm:flex sm:flex-wrap border-b-2 border-[#CCD3D9] bg-[#F6F8FA] p-1.5 sm:px-3 sm:pt-2 sm:pb-1.5 gap-1.5 ${className}`}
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
              className={`inline-flex items-center justify-center sm:justify-start gap-1.5 px-2.5 sm:px-3.5 min-h-[38px] py-1.5 text-xs font-semibold rounded-[4px] border-2 btn-tactile ${
                active
                  ? "bg-white text-[#3B4FBF] border-[#3B4FBF]"
                  : "bg-white/70 text-[#010440] border-[#CCD3D9] hover:border-[#3B4FBF] hover:bg-white"
              }`}
            >
              {item.icon}
              <span className="truncate">{item.label}</span>
            </button>
          );
        })}
      </div>
    );
  }

  return (
    <div
      role="tablist"
      className={`card-clean rounded-md p-1.5 grid grid-cols-2 sm:flex sm:flex-wrap gap-1.5 bg-white ${className}`}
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
            className={`inline-flex items-center justify-center sm:justify-start gap-1.5 px-2.5 sm:px-3 min-h-[38px] py-1.5 rounded-[4px] text-xs font-semibold border-2 btn-tactile ${
              active
                ? "bg-[#3B4FBF] text-white border-[#3B4FBF] hover:border-[#010440]"
                : "bg-[#F6F8FA] text-[#010440] border-[#CCD3D9] hover:border-[#3B4FBF] hover:bg-white"
            }`}
          >
            {item.icon}
            <span className="truncate">{item.label}</span>
          </button>
        );
      })}
    </div>
  );
}
