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
        className={`w-full px-2.5 py-2 border rounded-[4px] bg-white text-left flex items-center justify-between gap-2 transition-colors text-xs ${
          disabled
            ? "border-slate-200 bg-[#F6F8FA] text-slate-600 cursor-not-allowed"
            : open
              ? "border-[#3B4FBF] bg-white text-[#010440]"
              : "border-slate-200 hover:border-[#3B4FBF]/55 text-[#010440]"
        }`}
      >
        <span className={`truncate flex items-center gap-1.5 min-w-0 ${displayText ? "text-[#010440]" : "text-slate-400"}`}>
          {selectedOption?.code ? (
            <>
              <span className="px-1.5 py-0.5 rounded-[3px] bg-[#EEF1FA] text-[#3B4FBF] font-mono text-[10px] font-bold shrink-0">
                {selectedOption.code}
              </span>
              <span className="truncate font-medium">{selectedOption.label}</span>
              {selectedOption.sublabel && (
                <span className="text-[10px] text-slate-500 truncate hidden sm:inline">
                  · {selectedOption.sublabel}
                </span>
              )}
            </>
          ) : (
            <span className="truncate font-medium">{displayText || placeholder}</span>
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
                  e.stopPropagation();
                  selectValue("");
                }
              }}
              className="p-0.5 rounded-[3px] hover:bg-slate-100 text-slate-400 hover:text-slate-700"
            >
              <X className="w-3 h-3" />
            </span>
          )}
          <ChevronDown
            className={`w-3.5 h-3.5 text-[#4B71BF] transition-transform duration-150 ${
              open ? "rotate-180" : ""
            }`}
          />
        </span>
      </button>

      {open && !disabled && (
        <div
          role="listbox"
          className="absolute left-0 right-0 mt-1 z-40 rounded-[4px] border border-slate-200 bg-white overflow-hidden"
        >
          {showSearch && (
            <div className="p-1.5 bg-[#F6F8FA] border-b border-slate-200 flex items-center gap-1.5">
              <Search className="w-3.5 h-3.5 text-[#4B71BF] shrink-0 ml-1" />
              <input
                ref={searchInputRef}
                type="text"
                value={query}
                onChange={(e) => {
                  setQuery(e.target.value);
                  setActiveIdx(0);
                }}
                placeholder={allowCustom ? "Search or type custom value..." : searchPlaceholder}
                className="w-full px-1.5 py-1 bg-white border border-slate-200 rounded-[3px] text-[11px] text-[#010440] placeholder:text-slate-400"
              />
              {query && (
                <button
                  type="button"
                  onClick={() => {
                    setQuery("");
                    setActiveIdx(0);
                    searchInputRef.current?.focus();
                  }}
                  className="p-1 text-slate-400 hover:text-slate-700 shrink-0"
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
                  className={`w-full px-2.5 py-2 text-left flex items-center justify-between gap-2 text-[11px] transition-colors ${
                    isSelected
                      ? "bg-[#EEF1FA] text-[#010440]"
                      : isActive
                        ? "bg-[#F6F8FA] text-[#010440]"
                        : "bg-white text-[#010440] hover:bg-[#F6F8FA]"
                  }`}
                >
                  <div className="min-w-0 flex items-center gap-2">
                    {opt.code && (
                      <span className="px-1.5 py-0.5 rounded-[3px] bg-[#010440]/5 border border-slate-200 font-mono text-[10px] font-bold text-[#010440] shrink-0">
                        {opt.code}
                      </span>
                    )}
                    <div className="min-w-0">
                      <div className="font-semibold truncate">{opt.label}</div>
                      {opt.sublabel && (
                        <div className="text-[10px] text-slate-500 truncate">{opt.sublabel}</div>
                      )}
                    </div>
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
                className={`w-full px-2.5 py-2 text-left text-[11px] font-semibold text-[#3B4FBF] ${
                  activeIdx === filtered.length ? "bg-[#EEF1FA]" : "bg-white hover:bg-[#F6F8FA]"
                }`}
              >
                Use custom: &ldquo;{trimmedQuery}&rdquo;
              </button>
            )}

            {filtered.length === 0 && !canCreateCustom && (
              <div className="px-3 py-4 text-center text-[11px] text-slate-400">{emptyText}</div>
            )}
          </div>
        </div>
      )}
    </div>
  );
}
