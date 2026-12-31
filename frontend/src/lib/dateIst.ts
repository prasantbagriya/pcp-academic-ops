const IST_TIMEZONE = "Asia/Kolkata";
const IST_OFFSET_MS = 330 * 60 * 1000;
const MS_PER_DAY = 24 * 60 * 60 * 1000;

export function getTodayIstYmd(): string {
  try {
    const parts = new Intl.DateTimeFormat("en-US", {
      timeZone: IST_TIMEZONE,
      year: "numeric",
      month: "2-digit",
      day: "2-digit",
    }).formatToParts(new Date());
    const y = parts.find((p) => p.type === "year")?.value;
    const m = parts.find((p) => p.type === "month")?.value;
    const d = parts.find((p) => p.type === "day")?.value;
    if (y && m && d) {
      return `${y}-${m}-${d}`;
    }
  } catch {
    // Fall back to fixed +05:30 IST offset calculation below.
  }
  return new Date(Date.now() + IST_OFFSET_MS).toISOString().slice(0, 10);
}

export function getMsUntilNextIstMidnight(nowMs = Date.now()): number {
  const istMs = nowMs + IST_OFFSET_MS;
  const msIntoDay = ((istMs % MS_PER_DAY) + MS_PER_DAY) % MS_PER_DAY;
  return MS_PER_DAY - msIntoDay + 500;
}

export function getIstHour(): number {
  try {
    const parts = new Intl.DateTimeFormat("en-US", {
      timeZone: IST_TIMEZONE,
      hour: "numeric",
      hour12: false,
      hourCycle: "h23",
    }).formatToParts(new Date());
    const h = Number(parts.find((p) => p.type === "hour")?.value ?? 12);
    if (Number.isNaN(h)) return 12;
    return h === 24 ? 0 : h;
  } catch {
    return 12;
  }
}

export function getIstGreeting(prefix = "Welcome"): string {
  const h = getIstHour();
  if (h < 12) return "Good Morning";
  if (h < 17) return "Good Afternoon";
  return prefix === "Welcome" ? "Good Evening" : prefix;
}

export function shiftDateYmd(baseYmd: string, deltaDays: number): string {
  const [y, m, d] = baseYmd.split("-").map(Number);
  if (!y || !m || !d) return baseYmd;
  const dt = new Date(Date.UTC(y, m - 1, d + deltaDays));
  return dt.toISOString().slice(0, 10);
}

export function clampMaxDateYmd(value: string, maxYmd: string): string {
  if (!value) return maxYmd;
  return value > maxYmd ? maxYmd : value;
}

export function formatShortIstDate(ymd: string): string {
  const [y, m, d] = ymd.split("-").map(Number);
  if (!y || !m || !d) return ymd;
  try {
    return new Intl.DateTimeFormat("en-IN", {
      timeZone: "UTC",
      weekday: "short",
      day: "2-digit",
      month: "short",
      year: "numeric",
    }).format(new Date(Date.UTC(y, m - 1, d)));
  } catch {
    return ymd;
  }
}

export function getCurrentIstHhmm(): string {
  try {
    const parts = new Intl.DateTimeFormat("en-GB", {
      timeZone: IST_TIMEZONE,
      hour: "2-digit",
      minute: "2-digit",
      hour12: false,
      hourCycle: "h23",
    }).formatToParts(new Date());
    const rawHh = parts.find((p) => p.type === "hour")?.value ?? "00";
    const hh = rawHh === "24" ? "00" : rawHh;
    const mm = parts.find((p) => p.type === "minute")?.value ?? "00";
    return `${hh}:${mm}`;
  } catch {
    return "00:00";
  }
}

export function isSlotStartedIst(scheduleDate?: string | null, startTime?: string | null): boolean {
  if (!scheduleDate || !startTime) return false;
  const dateYmd = scheduleDate.slice(0, 10);
  const hhmm = startTime.slice(0, 5);
  if (!/^\d{4}-\d{2}-\d{2}$/.test(dateYmd) || !/^\d{2}:\d{2}$/.test(hhmm)) return false;
  const today = getTodayIstYmd();
  if (dateYmd < today) return true;
  if (dateYmd > today) return false;
  return getCurrentIstHhmm() >= hhmm;
}
