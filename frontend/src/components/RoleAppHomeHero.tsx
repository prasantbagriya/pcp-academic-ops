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
    "bg-[#F6F8FA] text-[#010440] border border-[#CCD3D9]/60 hover:bg-[#F1F4F7]",
  cobalt: "bg-[#3B4FBF] text-white border-0 hover:bg-[#010440]",
  olive: "bg-[#99A637]/20 text-[#3F460F] border border-[#99A637]/30 hover:bg-[#99A637]/30 font-semibold",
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
    <section className="card-clean rounded-2xl overflow-hidden bg-white">
      {/* Calm Identity Header */}
      <div className="bg-white px-4 py-4 sm:px-6 sm:py-5 flex flex-col lg:flex-row lg:items-center justify-between gap-4">
        <div className="flex items-start sm:items-center gap-3.5 min-w-0 flex-1">
          <div className="w-11 h-11 sm:w-12 sm:h-12 rounded-xl bg-[#3B4FBF]/[0.08] flex items-center justify-center font-mono text-sm font-semibold text-[#3B4FBF] shrink-0 overflow-hidden">
            {avatarUrl ? (
              // eslint-disable-next-line @next/next/no-img-element
              <img src={avatarUrl} alt={title} className="w-full h-full object-cover" />
            ) : (
              monogram
            )}
          </div>

          <div className="min-w-0 flex-1">
            <div className="flex flex-wrap items-center gap-1.5 text-[11px] font-medium">
              {eyebrow && <span className="text-[#3B4FBF] font-semibold">{eyebrow}</span>}
              {badges.map((b, idx) => (
                <span
                  key={`${b.label}-${idx}`}
                  className={`px-2 py-0.5 rounded-full font-mono text-[10px] font-medium leading-none ${
                    b.accent === "olive"
                      ? "bg-[#99A637]/15 text-[#495113]"
                      : b.accent === "cobalt"
                      ? "bg-[#3B4FBF]/[0.08] text-[#3B4FBF]"
                      : "bg-[#F1F4F7] text-slate-600"
                  }`}
                >
                  {b.label}
                </span>
              ))}
            </div>

            <h2 className="text-base sm:text-lg font-semibold tracking-[-0.015em] text-[#010440] heading-balance leading-snug line-clamp-2 break-words mt-0.5">
              {title}
            </h2>

            {subtitle && (
              <p className="text-xs text-slate-500 text-pretty line-clamp-2 sm:truncate mt-0.5">
                {subtitle}
              </p>
            )}
          </div>
        </div>

        {rightSlot && <div className="shrink-0 w-full lg:w-auto">{rightSlot}</div>}
      </div>

      {/* Seamless Hairline KPI Strip (zero nested boxed cards) */}
      {stats.length > 0 && (
        <div className="grid grid-cols-2 lg:grid-cols-4 border-t border-[#CCD3D9]/55 bg-[#F6F8FA]/50 divide-y lg:divide-y-0 divide-[#CCD3D9]/45 tabular-nums">
          {stats.map((s, idx) => (
            <div
              key={s.label}
              className={`px-4 py-3.5 sm:px-6 sm:py-4 min-w-0 ${
                idx % 2 === 1 ? "border-l border-[#CCD3D9]/45" : ""
              } ${idx >= 2 ? "lg:border-l lg:border-[#CCD3D9]/45" : ""}`}
            >
              <div className="flex items-center gap-1.5 min-w-0">
                <span
                  className={`w-1.5 h-1.5 rounded-full shrink-0 ${
                    STAT_DOT_CLASSES[s.tone || "default"]
                  }`}
                />
                <span className="text-[11.5px] font-medium text-slate-500 truncate">{s.label}</span>
              </div>
              <div className="text-lg font-semibold tracking-[-0.01em] text-[#010440] truncate mt-1">
                {s.value}
              </div>
              {s.sub && (
                <div className="text-[11px] text-slate-400 truncate mt-0.5">{s.sub}</div>
              )}
            </div>
          ))}
        </div>
      )}

      {/* Quiet Quick Action Strip */}
      {actions.length > 0 && (
        <div
          className={`px-4 py-3 sm:px-6 bg-white border-t border-[#CCD3D9]/50 gap-2 ${
            actions.length <= 3
              ? `grid ${
                  actions.length === 1
                    ? "grid-cols-1"
                    : actions.length === 2
                    ? "grid-cols-2"
                    : "grid-cols-3"
                } sm:flex sm:flex-wrap sm:items-center`
              : "flex flex-wrap items-center"
          }`}
        >
          {actions.map((act) => {
            const cls = `inline-flex items-center justify-center gap-1.5 px-3 min-h-[34px] py-1.5 rounded-lg text-xs font-medium whitespace-nowrap min-w-0 btn-tactile ${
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
                  <span className="truncate">{act.label}</span>
                </Link>
              );
            }

            return (
              <button key={act.label} type="button" onClick={act.onClick} className={cls}>
                {act.icon}
                <span className="truncate">{act.label}</span>
              </button>
            );
          })}
        </div>
      )}

      {footerNote && (
        <div className="px-4 py-2.5 sm:px-6 bg-[#F6F8FA]/70 border-t border-[#CCD3D9]/45 text-[11px] text-slate-600">
          {footerNote}
        </div>
      )}
    </section>
  );
}
