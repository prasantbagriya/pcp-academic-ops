"use client";

import React, { useEffect, useMemo, useRef, useState } from "react";
import { Check, ChevronDown, Search, X } from "lucide-react";

export interface FlatSelectOption {
  value: string;
  label: string;
  code?: string;
  sublabel?: string;
}

export function FlatSelect({
  value,
  onChange,
  options,
  placeholder = "Select...",
  searchPlaceholder = "Type to search...",
  disabled = false,
  searchable,
  allowCustom = false,
  clearable = false,
  required = false,
  emptyText = "No matching options",
  id,
}: {
  value: string;
  onChange: (value: string) => void;
  options: FlatSelectOption[];
  placeholder?: string;
  searchPlaceholder?: string;
  disabled?: boolean;
  searchable?: boolean;
  allowCustom?: boolean;
  clearable?: boolean;
  required?: boolean;
  emptyText?: string;
  id?: string;
}) {
  const [open, setOpen] = useState(false);
  const [query, setQuery] = useState("");
  const [activeIdx, setActiveIdx] = useState(0);
  const containerRef = useRef<HTMLDivElement>(null);
  const searchInputRef = useRef<HTMLInputElement>(null);

  const showSearch = searchable ?? (allowCustom || options.length > 6);

  const selectedOption = useMemo(
    () => options.find((opt) => opt.value === value) || null,
    [options, value]
  );

  const filtered = useMemo(() => {
    const q = query.trim().toLowerCase();
    if (!q) return options;
    return options.filter((opt) =>
      `${opt.label} ${opt.code || ""} ${opt.sublabel || ""} ${opt.value}`.toLowerCase().includes(q)
    );
  }, [options, query]);

  const trimmedQuery = query.trim();
  const canCreateCustom =
    allowCustom &&
    trimmedQuery !== "" &&
    !options.some((o) => o.value.toLowerCase() === trimmedQuery.toLowerCase());

  useEffect(() => {
    if (!open) return;
    function onDocClick(e: MouseEvent) {
      if (containerRef.current && !containerRef.current.contains(e.target as Node)) {
        setOpen(false);
        setQuery("");
      }
    }
    document.addEventListener("mousedown", onDocClick);
    return () => document.removeEventListener("mousedown", onDocClick);
  }, [open]);

  useEffect(() => {
    if (open && showSearch) {
      const t = window.setTimeout(() => {
        searchInputRef.current?.focus();
      }, 15);
      return () => window.clearTimeout(t);
    }
  }, [open, showSearch]);

  const selectValue = (nextVal: string) => {
    onChange(nextVal);
    setOpen(false);
    setQuery("");
    setActiveIdx(0);
  };

  const handleKeyDown = (e: React.KeyboardEvent) => {
    if (disabled) return;
    if (!open) {
      if (e.key === "ArrowDown" || e.key === "Enter" || e.key === " ") {
        e.preventDefault();
        setOpen(true);
        setActiveIdx(0);
      }
      return;
    }
    if (e.key === "Escape") {
      e.preventDefault();
      e.stopPropagation();
      setOpen(false);
      setQuery("");
      return;
    }
    const maxIdx = filtered.length + (canCreateCustom ? 1 : 0) - 1;
    if (e.key === "ArrowDown") {
      e.preventDefault();
      setActiveIdx((i) => (maxIdx >= 0 ? Math.min(maxIdx, i + 1) : 0));
    } else if (e.key === "ArrowUp") {
      e.preventDefault();
      setActiveIdx((i) => Math.max(0, i - 1));
    } else if (e.key === "Enter") {
      e.preventDefault();
      if (activeIdx < filtered.length && filtered[activeIdx]) {
        selectValue(filtered[activeIdx].value);
      } else if (canCreateCustom) {
        selectValue(trimmedQuery);
      }
    }
  };

  const displayText = selectedOption
    ? selectedOption.code
      ? `${selectedOption.code} — ${selectedOption.label}`
      : selectedOption.label
    : allowCustom && value
      ? value
      : "";

  return (
    <div ref={containerRef} className="relative w-full" onKeyDown={handleKeyDown}>
      {/* Hidden input keeps native HTML form validation consistent when required=true */}
      {required && (
        <input
          tabIndex={-1}
          aria-hidden="true"
          value={value}
          onChange={() => {}}
          required
          className="sr-only pointer-events-none"
        />
      )}

      <button
        id={id}
        type="button"
        disabled={disabled}
        aria-haspopup="listbox"
        aria-expanded={open}
        onClick={() => {
          if (disabled) return;
          setOpen((prev) => {
            if (!prev) {
              setQuery("");
              setActiveIdx(0);
            }
            return !prev;
          });
        }}
        className={`w-full px-3 py-2 border-[0.5px] rounded-lg bg-white text-left flex items-center justify-between gap-2 transition-colors text-xs min-h-[36px] ${
          disabled
            ? "border-[#CCD3D9]/55 bg-[#F6F8FA] text-slate-600 cursor-not-allowed"
            : open
              ? "border-[#3B4FBF] bg-white text-[#010440]"
              : "border-[#CCD3D9]/80 hover:border-[#3B4FBF]/45 text-[#010440]"
        }`}
      >
        <span
          className={`truncate font-medium min-w-0 ${
            displayText ? "text-[#010440]" : "text-slate-500"
          }`}
        >
          {selectedOption ? (
            <>
              {selectedOption.code ? (
                <span>
                  <span className="font-mono text-[#010440]">{selectedOption.code}</span>
                  {" — "}
                  {selectedOption.label}
                </span>
              ) : (
                selectedOption.label
              )}
              {selectedOption.sublabel ? (
                <span className="text-slate-600 font-normal"> · {selectedOption.sublabel}</span>
              ) : null}
            </>
          ) : (
            displayText || placeholder
          )}
        </span>

        <span className="flex items-center gap-1 shrink-0">
          {clearable && value && !disabled && (
            <span
              role="button"
              tabIndex={0}
              aria-label="Clear selection"
              onClick={(e) => {
                e.stopPropagation();
                selectValue("");
              }}
              onKeyDown={(e) => {
                if (e.key === "Enter" || e.key === " ") {
                  e.preventDefault();
                  e.stopPropagation();
                  selectValue("");
                }
              }}
              className="p-0.5 rounded-md hover:bg-slate-100 text-slate-500 hover:text-slate-700"
            >
              <X className="w-3 h-3" />
            </span>
          )}
          <ChevronDown
            className={`w-3.5 h-3.5 text-slate-600 transition-transform duration-150 ${
              open ? "rotate-180" : ""
            }`}
          />
        </span>
      </button>

      {open && !disabled && (
        <div
          role="listbox"
          className="absolute left-0 right-0 mt-1.5 z-40 rounded-xl popover-surface overflow-hidden"
        >
          {showSearch && (
            <div className="p-2 bg-[#F6F8FA] border-b border-[#CCD3D9]/50 flex items-center gap-1.5">
              <Search className="w-3.5 h-3.5 text-slate-500 shrink-0 ml-1" />
              <input
                ref={searchInputRef}
                type="text"
                value={query}
                onChange={(e) => {
                  setQuery(e.target.value);
                  setActiveIdx(0);
                }}
                placeholder={allowCustom ? "Search or type custom value..." : searchPlaceholder}
                className="w-full px-2.5 py-1.5 bg-white border-[0.5px] border-[#CCD3D9]/70 rounded-lg text-xs text-[#010440] placeholder:text-slate-500"
              />
              {query && (
                <button
                  type="button"
                  onClick={() => {
                    setQuery("");
                    setActiveIdx(0);
                    searchInputRef.current?.focus();
                  }}
                  className="p-1 text-slate-500 hover:text-slate-700 shrink-0"
                  aria-label="Clear search"
                >
                  <X className="w-3 h-3" />
                </button>
              )}
            </div>
          )}

          <div className="max-h-56 overflow-y-auto ocs-scroll divide-y divide-slate-100">
            {filtered.map((opt, idx) => {
              const isSelected = opt.value === value;
              const isActive = idx === activeIdx;
              return (
                <button
                  key={`${opt.value}-${idx}`}
                  type="button"
                  role="option"
                  aria-selected={isSelected}
                  onMouseEnter={() => setActiveIdx(idx)}
                  onClick={() => selectValue(opt.value)}
                  className={`w-full px-2.5 py-2 text-left flex items-center justify-between gap-2 text-xs transition-colors ${
                    isSelected
                      ? "bg-[#EEF1FA] text-[#010440]"
                      : isActive
                        ? "bg-[#F6F8FA] text-[#010440]"
                        : "bg-white text-[#010440] hover:bg-[#F6F8FA]"
                  }`}
                >
                  <div className="min-w-0 truncate">
                    <span className="font-medium text-[#010440]">
                      {opt.code ? (
                        <>
                          <span className="font-mono font-semibold text-[#3B4FBF]">{opt.code}</span>
                          {" — "}
                        </>
                      ) : null}
                      {opt.label}
                    </span>
                    {opt.sublabel && (
                      <div className="text-[11px] text-slate-600 truncate">{opt.sublabel}</div>
                    )}
                  </div>
                  {isSelected && <Check className="w-3.5 h-3.5 text-[#3B4FBF] shrink-0" />}
                </button>
              );
            })}

            {canCreateCustom && (
              <button
                type="button"
                role="option"
                aria-selected={false}
                onMouseEnter={() => setActiveIdx(filtered.length)}
                onClick={() => selectValue(trimmedQuery)}
                className={`w-full px-2.5 py-2 text-left text-xs font-semibold text-[#3B4FBF] ${
                  activeIdx === filtered.length ? "bg-[#EEF1FA]" : "bg-white hover:bg-[#F6F8FA]"
                }`}
              >
                Use custom: &ldquo;{trimmedQuery}&rdquo;
              </button>
            )}

            {filtered.length === 0 && !canCreateCustom && (
              <div className="px-3 py-4 text-center text-xs text-slate-500">{emptyText}</div>
            )}
          </div>
        </div>
      )}
    </div>
  );
}
