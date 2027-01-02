"use client";

import { useState } from "react";

export interface TrendSeriesDef {
  key: string;
  label: string;
  color: string;
}

export interface TrendDatum {
  label: string;
  [key: string]: string | number;
}

export interface DonutSegment {
  key: string;
  label: string;
  count: number;
  color: string;
}

export interface HorizontalBarItem {
  key: string;
  label: string;
  sublabel?: string;
  primary: number;
  secondary?: number;
  total: number;
  primaryLabel?: string;
  secondaryLabel?: string;
  primaryColor?: string;
  secondaryColor?: string;
  valueSuffix?: string;
}

function formatCompact(n: number): string {
  if (!Number.isFinite(n)) return "0";
  if (n >= 1000000) return `${(n / 1000000).toFixed(1)}M`;
  if (n >= 10000) return `${(n / 1000).toFixed(1)}k`;
  return n.toLocaleString("en-IN");
}

export function TrendBarChart({
  title,
  subtitle,
  data,
  series,
  stacked = false,
  emptyLabel = "No activity recorded in selected date range.",
}: {
  title: string;
  subtitle?: string;
  data: TrendDatum[];
  series: TrendSeriesDef[];
  stacked?: boolean;
  emptyLabel?: string;
}) {
  const [hoverIdx, setHoverIdx] = useState<number | null>(null);

  const width = 640;
  const height = 210;
  const padL = 40;
  const padR = 14;
  const padT = 18;
  const padB = 34;
  const innerW = width - padL - padR;
  const innerH = height - padT - padB;

  const totals = data.map((d) =>
    stacked
      ? series.reduce((acc, s) => acc + Math.max(0, Number(d[s.key] ?? 0)), 0)
      : Math.max(0, ...series.map((s) => Number(d[s.key] ?? 0)))
  );
  const rawMax = Math.max(0, ...totals);
  const yMax = rawMax === 0 ? 4 : Math.ceil(rawMax * 1.15);
  const hasAny = rawMax > 0 && data.length > 0;

  const ticks = [0, 0.25, 0.5, 0.75, 1].map((t) => Math.round(yMax * t));
  const step = data.length > 0 ? innerW / data.length : innerW;
  const barGroupW = Math.min(34, Math.max(6, step * 0.68));
  const labelEvery = data.length > 21 ? 5 : data.length > 14 ? 3 : data.length > 8 ? 2 : 1;

  const hovered = hoverIdx !== null && data[hoverIdx] ? data[hoverIdx] : null;

  return (
    <figure className="card-clean rounded-xl bg-white p-4 flex flex-col gap-3 min-w-0">
      <div className="flex flex-wrap items-start justify-between gap-2">
        <div className="min-w-0">
          <h3 className="text-xs sm:text-sm font-bold text-[#010440] heading-balance">
            {title}
          </h3>
          {subtitle && (
            <p className="text-[11px] text-slate-600 mt-0.5 text-pretty">{subtitle}</p>
          )}
        </div>
        <div className="flex flex-wrap items-center gap-3 text-[11px] text-slate-700 shrink-0">
          {series.map((s) => (
            <span key={s.key} className="inline-flex items-center gap-1.5 font-medium">
              <span
                aria-hidden="true"
                className="w-2.5 h-2.5 rounded-sm shrink-0"
                style={{ backgroundColor: s.color }}
              />
              {s.label}
            </span>
          ))}
        </div>
      </div>

      {!hasAny ? (
        <div className="h-[180px] rounded-lg bg-[#F6F8FA] border border-dashed border-[#CCD3D9] flex items-center justify-center text-xs text-slate-600 px-4 text-center">
          {emptyLabel}
        </div>
      ) : (
        <div className="relative w-full">
          {hovered && (
            <div
              role="status"
              className="pointer-events-none mb-2 flex flex-wrap items-center justify-between gap-2 rounded-lg bg-[#010440] text-white px-3 py-1.5 text-[11px] tabular-nums"
            >
              <span className="font-semibold">{hovered.label}</span>
              <span className="flex flex-wrap items-center gap-3">
                {series.map((s) => (
                  <span key={s.key} className="inline-flex items-center gap-1">
                    <span
                      aria-hidden="true"
                      className="w-2 h-2 rounded-full"
                      style={{ backgroundColor: s.color }}
                    />
                    {s.label}:{" "}
                    <strong>{Number(hovered[s.key] ?? 0).toLocaleString("en-IN")}</strong>
                  </span>
                ))}
              </span>
            </div>
          )}

          <svg
            viewBox={`0 0 ${width} ${height}`}
            role="img"
            aria-label={title}
            className="w-full h-auto block overflow-visible select-none"
            onMouseLeave={() => setHoverIdx(null)}
          >
            <title>{title}</title>

            {ticks.map((t, idx) => {
              const y = padT + innerH - (yMax > 0 ? (t / yMax) * innerH : 0);
              return (
                <g key={`${t}-${idx}`}>
                  <line
                    x1={padL}
                    x2={width - padR}
                    y1={y}
                    y2={y}
                    stroke={t === 0 ? "#94a3b8" : "#e2e8f0"}
                    strokeWidth={t === 0 ? 1 : 0.75}
                    strokeDasharray={t === 0 ? undefined : "3 3"}
                  />
                  <text
                    x={padL - 7}
                    y={y + 3.5}
                    textAnchor="end"
                    fill="#475569"
                    fontSize="10"
                    className="tabular-nums"
                  >
                    {formatCompact(t)}
                  </text>
                </g>
              );
            })}

            {data.map((d, i) => {
              const cx = padL + i * step + step / 2;
              const groupX = cx - barGroupW / 2;
              const isHover = hoverIdx === i;

              let yCursor = padT + innerH;
              const singleW = stacked ? barGroupW : Math.max(3, (barGroupW - (series.length - 1) * 2) / series.length);

              return (
                <g
                  key={`${d.label}-${i}`}
                  onMouseEnter={() => setHoverIdx(i)}
                  onFocus={() => setHoverIdx(i)}
                  tabIndex={0}
                  aria-label={`${d.label}: ${series.map((s) => `${s.label} ${Number(d[s.key] ?? 0)}`).join(", ")}`}
                  className="cursor-pointer outline-none"
                >
                  <rect
                    x={padL + i * step}
                    y={padT}
                    width={step}
                    height={innerH}
                    fill={isHover ? "rgba(59,79,191,0.08)" : "transparent"}
                    rx={4}
                  />
                  {stacked
                    ? series.map((s) => {
                        const val = Math.max(0, Number(d[s.key] ?? 0));
                        const h = yMax > 0 ? (val / yMax) * innerH : 0;
                        yCursor -= h;
                        return h > 0 ? (
                          <rect
                            key={s.key}
                            x={groupX}
                            y={yCursor}
                            width={barGroupW}
                            height={Math.max(1.5, h)}
                            fill={s.color}
                            rx={2}
                          />
                        ) : null;
                      })
                    : series.map((s, si) => {
                        const val = Math.max(0, Number(d[s.key] ?? 0));
                        const h = yMax > 0 ? (val / yMax) * innerH : 0;
                        const x = groupX + si * (singleW + 2);
                        const y = padT + innerH - h;
                        return h > 0 ? (
                          <rect
                            key={s.key}
                            x={x}
                            y={y}
                            width={singleW}
                            height={Math.max(1.5, h)}
                            fill={s.color}
                            rx={2}
                          />
                        ) : null;
                      })}

                  {(i % labelEvery === 0 || i === data.length - 1) && (
                    <text
                      x={cx}
                      y={height - 12}
                      textAnchor="middle"
                      fill={isHover ? "#010440" : "#475569"}
                      fontSize="10"
                      fontWeight={isHover ? 700 : 500}
                    >
                      {d.label}
                    </text>
                  )}
                </g>
              );
            })}
          </svg>
        </div>
      )}
    </figure>
  );
}

export function DonutRingChart({
  title,
  subtitle,
  segments,
  centerValue,
  centerLabel,
  emptyLabel = "No data yet.",
}: {
  title: string;
  subtitle?: string;
  segments: DonutSegment[];
  centerValue?: string;
  centerLabel?: string;
  emptyLabel?: string;
}) {
  const positive = segments.filter((s) => s.count > 0);
  const total = positive.reduce((acc, s) => acc + s.count, 0);
  const size = 148;
  const cx = size / 2;
  const cy = size / 2;
  const radius = 54;
  const stroke = 18;
  const circumference = 2 * Math.PI * radius;

  const arcMeta = positive.reduce<Array<DonutSegment & { dash: number; offset: number }>>(
    (acc, seg) => {
      const prev = acc.length > 0 ? acc[acc.length - 1] : null;
      const start = prev ? prev.offset + prev.dash : 0;
      const dash = total > 0 ? (seg.count / total) * circumference : 0;
      acc.push({ ...seg, dash, offset: start });
      return acc;
    },
    []
  );

  return (
    <figure className="card-clean rounded-xl bg-white p-4 flex flex-col gap-3 min-w-0">
      <div>
        <h3 className="text-xs sm:text-sm font-bold text-[#010440] heading-balance">
          {title}
        </h3>
        {subtitle && (
          <p className="text-[11px] text-slate-600 mt-0.5 text-pretty">{subtitle}</p>
        )}
      </div>

      {total === 0 ? (
        <div className="h-[148px] rounded-lg bg-[#F6F8FA] border border-dashed border-[#CCD3D9] flex items-center justify-center text-xs text-slate-600 px-3 text-center">
          {emptyLabel}
        </div>
      ) : (
        <div className="flex flex-col sm:flex-row items-center gap-4">
          <div className="relative shrink-0" style={{ width: size, height: size }}>
            <svg
              viewBox={`0 0 ${size} ${size}`}
              role="img"
              aria-label={title}
              className="w-full h-full -rotate-90"
            >
              <title>{title}</title>
              <circle
                cx={cx}
                cy={cy}
                r={radius}
                fill="none"
                stroke="#e2e8f0"
                strokeWidth={stroke}
              />
              {arcMeta.map((seg) => (
                <circle
                  key={seg.key}
                  cx={cx}
                  cy={cy}
                  r={radius}
                  fill="none"
                  stroke={seg.color}
                  strokeWidth={stroke}
                  strokeDasharray={`${Math.max(0, seg.dash - 1.5)} ${circumference}`}
                  strokeDashoffset={-seg.offset}
                  strokeLinecap="butt"
                >
                  <title>
                    {seg.label}: {seg.count.toLocaleString("en-IN")} (
                    {((seg.count / total) * 100).toFixed(1)}%)
                  </title>
                </circle>
              ))}
            </svg>
            <div className="absolute inset-0 flex flex-col items-center justify-center text-center pointer-events-none px-4">
              <span className="text-lg font-bold text-[#010440] tabular-nums leading-tight">
                {centerValue ?? total.toLocaleString("en-IN")}
              </span>
              {centerLabel && (
                <span className="text-[10px] font-semibold uppercase tracking-wide text-slate-600 mt-0.5 leading-tight">
                  {centerLabel}
                </span>
              )}
            </div>
          </div>

          <ul className="flex-1 w-full space-y-2 text-xs tabular-nums min-w-0">
            {segments.map((seg) => {
              const pct = total > 0 ? (seg.count / total) * 100 : 0;
              return (
                <li key={seg.key} className="flex items-center justify-between gap-2 min-w-0">
                  <span className="inline-flex items-center gap-2 min-w-0">
                    <span
                      aria-hidden="true"
                      className="w-2.5 h-2.5 rounded-sm shrink-0"
                      style={{ backgroundColor: seg.color }}
                    />
                    <span className="text-slate-700 font-medium truncate">{seg.label}</span>
                  </span>
                  <span className="font-bold text-[#010440] whitespace-nowrap shrink-0">
                    {seg.count.toLocaleString("en-IN")}{" "}
                    <span className="text-[10px] font-medium text-slate-600">
                      ({pct.toFixed(1)}%)
                    </span>
                  </span>
                </li>
              );
            })}
          </ul>
        </div>
      )}
    </figure>
  );
}

export function HorizontalBarChart({
  title,
  subtitle,
  items,
  legendPrimary,
  legendSecondary,
  emptyLabel = "No breakdown rows available.",
}: {
  title: string;
  subtitle?: string;
  items: HorizontalBarItem[];
  legendPrimary?: { label: string; color: string };
  legendSecondary?: { label: string; color: string };
  emptyLabel?: string;
}) {
  const maxTotal = Math.max(1, ...items.map((it) => it.total));

  return (
    <figure className="card-clean rounded-xl bg-white p-4 flex flex-col gap-3 min-w-0">
      <div className="flex flex-wrap items-start justify-between gap-2">
        <div className="min-w-0">
          <h3 className="text-xs sm:text-sm font-bold text-[#010440] heading-balance">
            {title}
          </h3>
          {subtitle && (
            <p className="text-[11px] text-slate-600 mt-0.5 text-pretty">{subtitle}</p>
          )}
        </div>
        {(legendPrimary || legendSecondary) && (
          <div className="flex flex-wrap items-center gap-3 text-[11px] text-slate-700 shrink-0">
            {legendPrimary && (
              <span className="inline-flex items-center gap-1.5 font-medium">
                <span
                  aria-hidden="true"
                  className="w-2.5 h-2.5 rounded-sm shrink-0"
                  style={{ backgroundColor: legendPrimary.color }}
                />
                {legendPrimary.label}
              </span>
            )}
            {legendSecondary && (
              <span className="inline-flex items-center gap-1.5 font-medium">
                <span
                  aria-hidden="true"
                  className="w-2.5 h-2.5 rounded-sm shrink-0"
                  style={{ backgroundColor: legendSecondary.color }}
                />
                {legendSecondary.label}
              </span>
            )}
          </div>
        )}
      </div>

      {items.length === 0 ? (
        <div className="py-8 rounded-lg bg-[#F6F8FA] border border-dashed border-[#CCD3D9] flex items-center justify-center text-xs text-slate-600 px-3 text-center">
          {emptyLabel}
        </div>
      ) : (
        <div className="space-y-2.5 tabular-nums">
          {items.map((it) => {
            const pColor = it.primaryColor ?? legendPrimary?.color ?? "#3B4FBF";
            const sColor = it.secondaryColor ?? legendSecondary?.color ?? "#e11d48";
            const denom = legendSecondary ? Math.max(1, it.total) : maxTotal;
            const pPct = Math.min(100, Math.max(0, (it.primary / denom) * 100));
            const sVal = Math.max(0, it.secondary ?? 0);
            const sPct = legendSecondary ? Math.min(100 - pPct, Math.max(0, (sVal / denom) * 100)) : 0;

            return (
              <div key={it.key} className="space-y-1">
                <div className="flex items-center justify-between gap-2 text-xs">
                  <div className="min-w-0">
                    <span className="font-semibold text-[#010440] truncate block">
                      {it.label}
                    </span>
                    {it.sublabel && (
                      <span className="text-[10px] text-slate-600 truncate block">
                        {it.sublabel}
                      </span>
                    )}
                  </div>
                  <span className="text-[11px] font-bold text-[#010440] whitespace-nowrap shrink-0">
                    {legendSecondary
                      ? `${it.primary.toLocaleString("en-IN")} / ${it.total.toLocaleString("en-IN")}${it.valueSuffix ?? ""}`
                      : `${it.primary.toLocaleString("en-IN")}${it.valueSuffix ?? ""}`}
                  </span>
                </div>
                <div
                  className="h-2.5 w-full rounded-full bg-[#EEF1F5] overflow-hidden flex"
                  role="img"
                  aria-label={`${it.label}: ${it.primaryLabel ?? "Primary"} ${it.primary}${legendSecondary ? `, ${it.secondaryLabel ?? "Secondary"} ${sVal}` : ""}`}
                >
                  {pPct > 0 && (
                    <div
                      className="h-full"
                      style={{ width: `${pPct}%`, backgroundColor: pColor }}
                      title={`${it.primaryLabel ?? legendPrimary?.label ?? "Value"}: ${it.primary}`}
                    />
                  )}
                  {sPct > 0 && (
                    <div
                      className="h-full"
                      style={{ width: `${sPct}%`, backgroundColor: sColor }}
                      title={`${it.secondaryLabel ?? legendSecondary?.label ?? "Other"}: ${sVal}`}
                    />
                  )}
                </div>
              </div>
            );
          })}
        </div>
      )}
    </figure>
  );
}

export function CoverageMiniBar({
  pct,
  color = "#3B4FBF",
  label,
}: {
  pct: number;
  color?: string;
  label?: string;
}) {
  const safe = Number.isFinite(pct) ? Math.min(100, Math.max(0, pct)) : 0;
  return (
    <div className="inline-flex items-center gap-2 tabular-nums min-w-[96px]">
      <div
        className="w-14 h-2 rounded-full bg-[#E6ECF2] overflow-hidden shrink-0"
        role="progressbar"
        aria-valuenow={Math.round(safe)}
        aria-valuemin={0}
        aria-valuemax={100}
        aria-label={label ?? `${safe.toFixed(1)}%`}
      >
        <div
          className="h-full rounded-full"
          style={{ width: `${safe}%`, backgroundColor: color }}
        />
      </div>
      <span className="text-[11px] font-semibold text-[#010440] w-10 text-right">
        {safe.toFixed(1)}%
      </span>
    </div>
  );
}
