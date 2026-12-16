"use client";

const MUTE_KEY = "pcp_notif_sound_muted_v1";

export function isNotificationSoundMuted(): boolean {
  if (typeof window === "undefined") return false;
  try {
    return window.localStorage.getItem(MUTE_KEY) === "1";
  } catch {
    return false;
  }
}

export function setNotificationSoundMuted(muted: boolean): void {
  if (typeof window === "undefined") return;
  try {
    window.localStorage.setItem(MUTE_KEY, muted ? "1" : "0");
  } catch {
    // ignore storage errors
  }
}

/**
 * Play a gentle two-note synthesized doorbell chime via Web Audio API (no external MP3 asset).
 */
export function playNotificationChime(force = false): boolean {
  if (typeof window === "undefined") return false;
  if (!force && isNotificationSoundMuted()) return false;

  try {
    const AudioCtx =
      window.AudioContext ||
      (window as unknown as { webkitAudioContext?: typeof AudioContext }).webkitAudioContext;
    if (!AudioCtx) return false;

    const ctx = new AudioCtx();
    const now = ctx.currentTime;

    const playTone = (freq: number, startOffset: number, duration: number, gainPeak: number) => {
      const osc = ctx.createOscillator();
      const gain = ctx.createGain();
      osc.type = "sine";
      osc.frequency.setValueAtTime(freq, now + startOffset);
      gain.gain.setValueAtTime(0.0001, now + startOffset);
      gain.gain.exponentialRampToValueAtTime(gainPeak, now + startOffset + 0.02);
      gain.gain.exponentialRampToValueAtTime(0.0001, now + startOffset + duration);
      osc.connect(gain);
      gain.connect(ctx.destination);
      osc.start(now + startOffset);
      osc.stop(now + startOffset + duration + 0.02);
    };

    // Soft doorbell chord: E5 -> G#5 -> B5 shimmer
    playTone(659.25, 0, 0.36, 0.14);
    playTone(830.61, 0.14, 0.42, 0.12);
    playTone(987.77, 0.28, 0.48, 0.09);

    window.setTimeout(() => {
      void ctx.close().catch(() => {});
    }, 950);

    return true;
  } catch {
    return false;
  }
}
