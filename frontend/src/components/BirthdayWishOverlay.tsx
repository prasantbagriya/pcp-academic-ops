"use client";

import React, { useEffect, useState } from "react";
import { Cake } from "lucide-react";
import { getTodayIstYmd } from "@/lib/dateIst";
import type { AuthUser } from "@/lib/types";

const BUBBLES: Array<{
  left: string;
  size: string;
  color: string;
  delay: string;
}> = [
  { left: "8%", size: "w-10 h-10", color: "bg-[#3B4FBF]/30 border-[#3B4FBF]/50", delay: "0ms" },
  { left: "18%", size: "w-7 h-7", color: "bg-[#99A637]/35 border-[#99A637]/60", delay: "120ms" },
  { left: "29%", size: "w-12 h-12", color: "bg-amber-300/35 border-amber-400/60", delay: "60ms" },
  { left: "41%", size: "w-8 h-8", color: "bg-rose-300/35 border-rose-400/55", delay: "200ms" },
  { left: "53%", size: "w-11 h-11", color: "bg-[#3B4FBF]/25 border-[#3B4FBF]/45", delay: "40ms" },
  { left: "64%", size: "w-9 h-9", color: "bg-[#99A637]/30 border-[#99A637]/55", delay: "160ms" },
  { left: "75%", size: "w-12 h-12", color: "bg-amber-300/35 border-amber-400/60", delay: "100ms" },
  { left: "86%", size: "w-8 h-8", color: "bg-rose-300/30 border-rose-400/50", delay: "220ms" },
  { left: "23%", size: "w-6 h-6", color: "bg-[#010440]/15 border-[#010440]/30", delay: "260ms" },
  { left: "69%", size: "w-7 h-7", color: "bg-[#4B71BF]/25 border-[#4B71BF]/45", delay: "180ms" },
];

export function BirthdayWishOverlay({ user }: { user: AuthUser }) {
  const [visible, setVisible] = useState(false);

  useEffect(() => {
    if (!user.is_birthday_today) return;
    const todayIst = getTodayIstYmd();
    const storageKey = `pcp_bday_seen_${user.id}_${todayIst}`;
    try {
      if (window.sessionStorage.getItem(storageKey) === "1") {
        return;
      }
      window.sessionStorage.setItem(storageKey, "1");
    } catch {
      // Ignore storage access errors in private browsing.
    }

    const showTimer = window.setTimeout(() => setVisible(true), 0);
    const hideTimer = window.setTimeout(() => setVisible(false), 3000);
    return () => {
      window.clearTimeout(showTimer);
      window.clearTimeout(hideTimer);
    };
  }, [user.id, user.is_birthday_today]);

  if (!visible || !user.is_birthday_today) {
    return null;
  }

  return (
    <div
      role="status"
      aria-live="polite"
      onClick={() => setVisible(false)}
      className="fixed inset-0 z-[120] pointer-events-auto flex items-center justify-center overflow-hidden bg-[#010440]/10 cursor-pointer no-print"
    >
      {BUBBLES.map((b, idx) => (
        <span
          key={`bday-bubble-${idx}`}
          style={{ left: b.left, bottom: "-3rem", animationDelay: b.delay }}
          className={`birthday-bubble pointer-events-none absolute rounded-full border ${b.size} ${b.color}`}
        />
      ))}

      <div className="birthday-wish-card relative mx-4 max-w-sm w-full card-clean rounded-md border border-[#99A637] bg-white px-5 py-4 text-center space-y-2">
        <div className="mx-auto w-10 h-10 rounded-full bg-[#99A637]/15 border border-[#99A637]/50 flex items-center justify-center text-[#010440]">
          <Cake className="w-5 h-5" strokeWidth={1.7} />
        </div>
        <div className="text-[10px] font-bold uppercase tracking-wider text-[#4B71BF]">
          PCP Academic Ops · {user.birth_day_label || "Today"}
        </div>
        <h3 className="text-base font-bold text-[#010440]">
          Happy Birthday, {user.name}!
        </h3>
        <p className="text-xs text-slate-600">
          Wishing you a wonderful year ahead filled with health, success, and joy.
        </p>
      </div>
    </div>
  );
}
