export interface TaskColorPreset {
  hex: string;
  label: string;
  border: string;
}

export const TASK_COLOR_PRESETS: TaskColorPreset[] = [
  { hex: "#E0E7FF", label: "Soft Indigo (Class)", border: "#818CF8" },
  { hex: "#ECF2C8", label: "Soft Olive (Recording)", border: "#99A637" },
  { hex: "#DDF4FF", label: "Soft Sky (SMTP)", border: "#38BDF8" },
  { hex: "#EFE4FF", label: "Soft Lavender (AJC)", border: "#A855F7" },
  { hex: "#DCFCE7", label: "Soft Mint (TPF)", border: "#22C55E" },
  { hex: "#CCFBF1", label: "Soft Teal (DC)", border: "#14B8A6" },
  { hex: "#E2E8F0", label: "Soft Slate (SMDP)", border: "#64748B" },
  { hex: "#E8EEF7", label: "Soft Powder", border: "#60A5FA" },
  { hex: "#F5E1FF", label: "Soft Lilac", border: "#C084FC" },
  { hex: "#D1FAE5", label: "Soft Emerald", border: "#34D399" },
  { hex: "#ECEFF3", label: "Soft Stone", border: "#94A3B8" },
  { hex: "#F1F5F9", label: "Calm Mist", border: "#CBD5E1" },
];

export const DEFAULT_TASK_COLOR_BY_CODE: Record<string, string> = {
  OFFLINE_CLASS: "#E0E7FF",
  VIDEO_RECORDING: "#ECF2C8",
  SMTP: "#DDF4FF",
  AJC: "#EFE4FF",
  TPF: "#DCFCE7",
  DOUBT_CLEARING: "#CCFBF1",
  SMDP: "#E2E8F0",
  OTHER_DUTY: "#E8EEF7",
  SELF_REPORTING: "#E0F2FE",
  TRANSIT: "#ECEFF3",
  LUNCH_BREAK: "#F1F5F9",
};

const BORDER_BY_PRESET_HEX: Record<string, string> = {
  "#E0E7FF": "#818CF8",
  "#ECF2C8": "#99A637",
  "#DDF4FF": "#38BDF8",
  "#EFE4FF": "#A855F7",
  "#DCFCE7": "#22C55E",
  "#CCFBF1": "#14B8A6",
  "#E2E8F0": "#64748B",
  "#E8EEF7": "#60A5FA",
  "#E0F2FE": "#38BDF8",
  "#F5E1FF": "#C084FC",
  "#D1FAE5": "#34D399",
  "#ECEFF3": "#94A3B8",
  "#F1F5F9": "#94A3B8",
};

function parseHexRgb(hex: string): [number, number, number] | null {
  const clean = hex.trim().toUpperCase();
  if (!/^#[0-9A-F]{6}$/.test(clean)) return null;
  return [
    parseInt(clean.slice(1, 3), 16),
    parseInt(clean.slice(3, 5), 16),
    parseInt(clean.slice(5, 7), 16),
  ];
}

function rgbToHex(r: number, g: number, b: number): string {
  const clamp = (v: number) => Math.max(0, Math.min(255, Math.round(v)));
  return `#${[clamp(r), clamp(g), clamp(b)]
    .map((x) => x.toString(16).padStart(2, "0"))
    .join("")
    .toUpperCase()}`;
}

function mixHex(hexA: string, hexB: string, weightB: number): string {
  const a = parseHexRgb(hexA);
  const b = parseHexRgb(hexB);
  if (!a || !b) return hexA;
  const w = Math.max(0, Math.min(1, weightB));
  return rgbToHex(
    a[0] * (1 - w) + b[0] * w,
    a[1] * (1 - w) + b[1] * w,
    a[2] * (1 - w) + b[2] * w
  );
}

function relativeLuminance([r, g, b]: [number, number, number]): number {
  return (0.299 * r + 0.587 * g + 0.114 * b) / 255;
}

export interface TaskColorTokens {
  hex: string;
  cardBg: string;
  cardBorder: string;
  badgeBg: string;
  badgeBorder: string;
  swatchBg: string;
  swatchBorder: string;
  barBg: string;
  barBorder: string;
}

export function resolveTaskColorTokens(
  taskCode: string,
  customColor?: string | null
): TaskColorTokens {
  const upperCode = (taskCode || "OFFLINE_CLASS").trim().toUpperCase();
  const rawHex =
    (customColor && parseHexRgb(customColor) ? customColor.trim().toUpperCase() : null) ||
    DEFAULT_TASK_COLOR_BY_CODE[upperCode] ||
    "#E0E7FF";

  const rgb = parseHexRgb(rawHex) || [224, 231, 255];
  // Guarantee card background always stays soft & light so dark navy text #010440 stays crisp.
  const cardBg =
    relativeLuminance(rgb) < 0.78 ? mixHex(rawHex, "#FFFFFF", 0.82) : rawHex;
  const knownBorder = BORDER_BY_PRESET_HEX[cardBg] || BORDER_BY_PRESET_HEX[rawHex];
  const cardBorder = knownBorder || mixHex(cardBg, "#334155", 0.34);

  return {
    hex: rawHex,
    cardBg,
    cardBorder,
    badgeBg: cardBg,
    badgeBorder: cardBorder,
    swatchBg: cardBg,
    swatchBorder: cardBorder,
    barBg: mixHex(cardBg, cardBorder, 0.45),
    barBorder: mixHex(cardBorder, "#010440", 0.25),
  };
}
