"use client";

import { ChevronLeft, ChevronRight } from "lucide-react";

export function PaginationFooter({
  page,
  lastPage,
  total,
  perPage,
  itemLabel = "records",
  busy = false,
  onPageChange,
}: {
  page: number;
  lastPage: number;
  total: number;
  perPage: number;
  itemLabel?: string;
  busy?: boolean;
  onPageChange: (nextPage: number) => void;
}) {
  if (total <= 0) return null;

  const start = (page - 1) * perPage + 1;
  const end = Math.min(total, page * perPage);

  return (
    <div className="px-4 py-2.5 border-t border-slate-200 bg-[#F6F8FA] flex flex-col sm:flex-row sm:items-center justify-between gap-2 text-xs">
      <div className="text-slate-600 font-medium tabular-nums">
        Showing{" "}
        <span className="font-bold text-[#010440]">
          {start}–{end}
        </span>{" "}
        of <span className="font-bold text-[#010440]">{total}</span> {itemLabel}
      </div>

      <div className="flex items-center gap-1.5 self-end sm:self-auto">
        <button
          type="button"
          onClick={() => onPageChange(Math.max(1, page - 1))}
          disabled={busy || page <= 1}
          className="inline-flex items-center gap-1 px-2.5 py-1 rounded-[4px] bg-white border border-slate-300 text-xs font-semibold text-[#010440] hover:border-[#3B4FBF]/45 transition-colors btn-tactile disabled:opacity-40"
        >
          <ChevronLeft className="w-3.5 h-3.5" />
          Prev
        </button>

        <span className="px-2.5 py-1 rounded-[4px] bg-white border border-slate-200 text-xs font-bold text-[#010440] tabular-nums">
          Page {page} / {lastPage}
        </span>

        <button
          type="button"
          onClick={() => onPageChange(Math.min(lastPage, page + 1))}
          disabled={busy || page >= lastPage}
          className="inline-flex items-center gap-1 px-2.5 py-1 rounded-[4px] bg-white border border-slate-300 text-xs font-semibold text-[#010440] hover:border-[#3B4FBF]/45 transition-colors btn-tactile disabled:opacity-40"
        >
          Next
          <ChevronRight className="w-3.5 h-3.5" />
        </button>
      </div>
    </div>
  );
}
