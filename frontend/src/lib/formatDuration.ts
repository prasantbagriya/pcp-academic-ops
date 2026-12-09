/**
 * Format duration strictly in minutes ("45m") whenever magnitude is under 60 minutes (< 1 hour),
 * and cleanly in hours ("1.5h") when >= 60 minutes.
 */
export function formatDurationMinutes(minutes: number | null | undefined): string {
  if (minutes === null || minutes === undefined || Number.isNaN(minutes)) {
    return "0m";
  }
  const mins = Math.round(minutes);
  if (mins === 0) return "0m";
  if (Math.abs(mins) < 60) return `${mins}m`;
  const hrs = Number((mins / 60).toFixed(2));
  return `${hrs}h`;
}

export function formatDurationHours(hours: number | null | undefined): string {
  if (hours === null || hours === undefined || Number.isNaN(hours)) {
    return "0m";
  }
  return formatDurationMinutes(Math.round(hours * 60));
}

/**
 * Compute late arrival delta between HH:MM(:SS) scheduled start and actual in-time.
 * Positive values under 1 hour display strictly in minutes (e.g. "+12m late").
 */
export function formatLateArrival(
  scheduledStart: string | null | undefined,
  actualIn: string | null | undefined
): { lateMinutes: number; label: string } {
  if (!scheduledStart || !actualIn) {
    return { lateMinutes: 0, label: "—" };
  }
  const toMins = (t: string): number | null => {
    const [h, m] = t.split(":").map(Number);
    if (Number.isNaN(h) || Number.isNaN(m)) return null;
    return h * 60 + m;
  };
  const s = toMins(scheduledStart);
  const a = toMins(actualIn);
  if (s === null || a === null) return { lateMinutes: 0, label: "—" };
  const diff = a - s;
  if (diff <= 0) return { lateMinutes: 0, label: "On Time" };
  return { lateMinutes: diff, label: `+${formatDurationMinutes(diff)} late` };
}
