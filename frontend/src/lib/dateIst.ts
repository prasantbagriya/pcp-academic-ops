const IST_TIMEZONE = "Asia/Kolkata";

export function getTodayIstYmd(): string {
  try {
    return new Intl.DateTimeFormat("en-CA", {
      timeZone: IST_TIMEZONE,
      year: "numeric",
      month: "2-digit",
      day: "2-digit",
    }).format(new Date());
  } catch {
    return new Date().toISOString().slice(0, 10);
  }
}

export function getIstHour(): number {
  try {
    const parts = new Intl.DateTimeFormat("en-US", {
      timeZone: IST_TIMEZONE,
      hour: "numeric",
      hour12: false,
    }).formatToParts(new Date());
    const h = Number(parts.find((p) => p.type === "hour")?.value ?? 12);
    return Number.isNaN(h) ? 12 : h;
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
    }).formatToParts(new Date());
    const hh = parts.find((p) => p.type === "hour")?.value ?? "00";
    const mm = parts.find((p) => p.type === "minute")?.value ?? "00";
    return `${hh}:${mm}`;
  } catch {
    return "00:00";
  }
}
