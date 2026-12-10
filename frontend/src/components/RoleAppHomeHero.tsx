"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import { IS_STATIC_EXPORT, navigateClientHref } from "@/lib/api";

export interface HeroStatTile {
  label: string;
  value: string;
  sub?: string;
  tone?: "default" | "cobalt" | "olive" | "amber" | "rose";
}

export interface HeroActionItem {
  label: string;
  icon: React.ReactNode;
  href?: string;
  onClick?: () => void;
  active?: boolean;
  tone?: "default" | "cobalt" | "olive" | "navy";
}

export function getInitialsMonogram(name?: string | null, code?: string | null): string {
  const cleanedCode = (code || "").trim().toUpperCase();
  if (cleanedCode.length >= 2 && cleanedCode.length <= 5) {
    return cleanedCode;
  }
  const parts = (name || "")
    .replace(/^(Mr\.|Mrs\.|Ms\.|Dr\.)\s+/i, "")
    .trim()
    .split(/\s+/)
    .filter(Boolean);
  if (parts.length === 0) return "PCP";
  if (parts.length === 1) return parts[0].slice(0, 3).toUpperCase();
  return `${parts[0][0] || ""}${parts[1][0] || ""}`.toUpperCase();
}

const STAT_DOT_CLASSES: Record<NonNullable<HeroStatTile["tone"]>, string> = {
  default: "bg-slate-300",
  cobalt: "bg-[#3B4FBF]",
  olive: "bg-[#99A637]",
  amber: "bg-amber-500",
  rose: "bg-rose-600",
};

const ACTION_TONE_CLASSES: Record<NonNullable<HeroActionItem["tone"]>, string> = {
  default:
    "bg-[#F6F8FA] text-[#010440] border border-slate-200 hover:bg-white hover:border-[#3B4FBF]/45",
  cobalt: "bg-[#3B4FBF] text-white border-0 hover:bg-[#010440]",
  olive: "bg-[#99A637] text-[#010440] border-0 hover:bg-[#88942e] font-semibold",
  navy: "bg-[#010440] text-white border-0 hover:bg-[#3B4FBF]",
};

export function RoleAppHomeHero({
  monogram,
  avatarUrl,
  eyebrow,
  title,
  subtitle,
  badges = [],
  rightSlot,
  stats = [],
  actions = [],
  footerNote,
}: {
  monogram: string;
  avatarUrl?: string | null;
  eyebrow: string;
  title: string;
  subtitle?: string | null;
  badges?: Array<{ label: string; accent?: "olive" | "cobalt" | "dark" }>;
  rightSlot?: React.ReactNode;
  stats?: HeroStatTile[];
  actions?: HeroActionItem[];
  footerNote?: React.ReactNode;
}) {
  const router = useRouter();

  return (
    <section className="card-clean rounded-lg overflow-hidden bg-white">
      {/* Unified Mobile/Desktop App Home Banner */}
      <div className="bg-[#010440] text-white px-3.5 py-3.5 sm:px-5 sm:py-4 flex flex-col lg:flex-row lg:items-center justify-between gap-3">
        <div className="flex items-start sm:items-center gap-3 min-w-0 flex-1">
          <div className="w-11 h-11 sm:w-12 sm:h-12 rounded-lg bg-[#3B4FBF] border border-white/20 flex items-center justify-center font-mono text-sm font-semibold text-white shrink-0 overflow-hidden">
            {avatarUrl ? (
              // eslint-disable-next-line @next/next/no-img-element
              <img src={avatarUrl} alt={title} className="w-full h-full object-cover" />
            ) : (
              monogram
            )}
          </div>

          <div className="min-w-0 flex-1">
            <div className="flex flex-wrap items-center gap-1.5 text-[11px] font-medium">
              <span className="text-[#99A637]">{eyebrow}</span>
              {badges.map((b, idx) => (
                <span
                  key={`${b.label}-${idx}`}
                  className={`px-1.5 py-0.5 rounded font-mono text-[10px] font-semibold leading-none ${
                    b.accent === "olive"
                      ? "bg-[#99A637] text-[#010440]"
                      : b.accent === "cobalt"
                      ? "bg-[#3B4FBF] text-white"
                      : "bg-white/15 text-[#CCD3D9]"
                  }`}
                >
                  {b.label}
                </span>
              ))}
            </div>

            <h2 className="text-base sm:text-lg font-semibold text-white leading-snug line-clamp-2 break-words mt-0.5">
              {title}
            </h2>

            {subtitle && (
              <p className="text-[11px] sm:text-xs text-[#CCD3D9] line-clamp-2 sm:truncate mt-0.5">
                {subtitle}
              </p>
            )}
          </div>
        </div>

        {rightSlot && <div className="shrink-0 w-full lg:w-auto">{rightSlot}</div>}
      </div>

      {/* App KPI Grid */}
      {stats.length > 0 && (
        <div className="p-3 sm:p-4 grid grid-cols-2 lg:grid-cols-4 gap-2 sm:gap-2.5 bg-[#F6F8FA] border-b border-slate-200/80 tabular-nums">
          {stats.map((s) => (
            <div
              key={s.label}
              className="rounded-md px-3 py-2.5 bg-white border border-slate-200 min-w-0"
            >
              <div className="flex items-center gap-1.5 min-w-0">
                <span
                  className={`w-1.5 h-1.5 rounded-full shrink-0 ${
                    STAT_DOT_CLASSES[s.tone || "default"]
                  }`}
                />
                <span className="text-xs font-medium text-slate-500 truncate">{s.label}</span>
              </div>
              <div className="text-base font-semibold text-[#010440] truncate mt-1">
                {s.value}
              </div>
              {s.sub && (
                <div className="text-[11px] text-slate-500 truncate mt-0.5">{s.sub}</div>
              )}
            </div>
          ))}
        </div>
      )}

      {/* Single-Line Scrollable Quick Action Strip */}
      {actions.length > 0 && (
        <div className="px-3 py-2.5 sm:px-4 bg-white flex flex-nowrap overflow-x-auto no-scrollbar sm:flex-wrap items-center gap-1.5 border-b border-slate-200/60">
          {actions.map((act) => {
            const cls = `inline-flex items-center justify-center gap-1.5 px-2.5 sm:px-3 py-1.5 rounded-md text-xs font-medium whitespace-nowrap shrink-0 btn-tactile ${
              act.active ? ACTION_TONE_CLASSES.cobalt : ACTION_TONE_CLASSES[act.tone || "default"]
            }`;

            if (act.href) {
              return (
                <Link
                  key={act.label}
                  href={act.href}
                  prefetch={!IS_STATIC_EXPORT}
                  onClick={(e) => navigateClientHref(act.href!, router, e)}
                  className={cls}
                >
                  {act.icon}
                  <span>{act.label}</span>
                </Link>
              );
            }

            return (
              <button key={act.label} type="button" onClick={act.onClick} className={cls}>
                {act.icon}
                <span>{act.label}</span>
              </button>
            );
          })}
        </div>
      )}

      {footerNote && (
        <div className="px-3 py-2 sm:px-4 bg-[#F6F8FA] text-[11px] text-[#010440]">
          {footerNote}
        </div>
      )}
    </section>
  );
}
