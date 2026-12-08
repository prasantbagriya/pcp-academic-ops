"use client";

import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { ArrowRight, Lock, LogIn, ShieldCheck } from "lucide-react";
import { ApiError, apiRequest, getStoredUser, setAuthSession } from "@/lib/api";
import { defaultRouteForRole } from "@/lib/useAuthGuard";
import type { AuthUser } from "@/lib/types";

const QUICK_ACCOUNTS = [
  {
    label: "Academic Lead (RKR)",
    sub: "7 OCS Grids & Audits",
    identifier: "rkr@pcp.edu",
    badge: "ADMIN",
  },
  {
    label: "Pandey Ji (OCS Admin)",
    sub: "Timetable & Publish",
    identifier: "pandey@pcp.edu",
    badge: "ADMIN",
  },
  {
    label: "PaRC Floor Incharge",
    sub: "Live Campus Queue",
    identifier: "floor.parc@pcp.edu",
    badge: "FLOOR",
  },
  {
    label: "RSZ · EMP 9322",
    sub: "PaRC + PiRC Teacher",
    identifier: "RSZ",
    badge: "TEACHER",
  },
  {
    label: "MKPC · PiRC / Studio",
    sub: "Studio & DPR View",
    identifier: "MKPC",
    badge: "TEACHER",
  },
];

export default function LoginPage() {
  const router = useRouter();
  const [identifier, setIdentifier] = useState("rkr@pcp.edu");
  const [password, setPassword] = useState("Pcp@2026");
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    const existing = getStoredUser();
    if (existing) {
      router.replace(defaultRouteForRole(existing.role));
    }
  }, [router]);

  async function doLogin(idValue: string, passValue: string) {
    setSubmitting(true);
    setError(null);
    try {
      const res = await apiRequest<{
        success: boolean;
        data: { token: string; user: AuthUser };
      }>("/auth/login", {
        method: "POST",
        body: JSON.stringify({
          identifier: idValue.trim(),
          password: passValue,
          device_name: "pcp-web-pwa",
        }),
      });
      setAuthSession(res.data.token, res.data.user);
      router.replace(defaultRouteForRole(res.data.user.role));
    } catch (err) {
      if (err instanceof ApiError) {
        setError(err.message);
      } else {
        setError("Unable to reach Laravel API server.");
      }
    } finally {
      setSubmitting(false);
    }
  }

  function handleSubmit(e: React.FormEvent) {
    e.preventDefault();
    void doLogin(identifier, password);
  }

  return (
    <div className="min-h-screen bg-[var(--surface-canvas)] flex items-center justify-center p-4 lg:p-8">
      <div className="max-w-4xl w-full grid md:grid-cols-12 bg-white rounded-2xl border border-[#CCD3D9] shadow-sm overflow-hidden">
        <div className="md:col-span-5 bg-[#010440] text-white p-8 flex flex-col justify-between">
          <div>
            <div className="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-[#3B4FBF]/30 border border-[#4B71BF]/50 text-[#CCD3D9] font-mono text-xs font-bold">
              <ShieldCheck className="w-4 h-4 text-[#99A637]" />
              PCP ACADEMIC OPS
            </div>
            <h1 className="text-2xl font-bold mt-5 leading-snug heading-balance">
              Prince Eduhub Operations Platform
            </h1>
            <p className="text-xs text-[#CCD3D9]/80 mt-3 leading-relaxed">
              Unified workspace for 7 OCS Matrix Grids, Faculty DPR timelines, Floor Incharge
              monitoring, and Academic Audits.
            </p>
            <div className="mt-7 space-y-2.5 text-xs text-[#CCD3D9]">
              <div className="flex items-center gap-2.5">
                <span className="w-1.5 h-1.5 rounded-full bg-[#99A637]" />
                Single Human Identity (emp_code) Clash Shield
              </div>
              <div className="flex items-center gap-2.5">
                <span className="w-1.5 h-1.5 rounded-full bg-[#4B71BF]" />
                Live OCS-to-DPR Sync & Dual Push / WhatsApp Alerts
              </div>
              <div className="flex items-center gap-2.5">
                <span className="w-1.5 h-1.5 rounded-full bg-[#99A637]" />
                Campus-Scoped Floor Monitoring + 10m Edit Lock
              </div>
            </div>
          </div>

          <div className="pt-6 border-t border-white/10 text-[11px] text-[#CCD3D9]/60">
            Laravel API + MariaDB 11.4 + Next.js PWA
          </div>
        </div>

        <div className="md:col-span-7 p-7 lg:p-9">
          <h2 className="text-xl font-bold text-[#010440]">Sign in</h2>
          <p className="text-xs text-slate-500 mt-1">
            Enter Email or Faculty Code (e.g.{" "}
            <code className="font-mono text-[#3B4FBF]">rkr@pcp.edu</code> or{" "}
            <code className="font-mono text-[#3B4FBF]">RSZ</code>)
          </p>

          <form onSubmit={handleSubmit} className="mt-6 space-y-4">
            <div>
              <label className="block text-xs font-semibold text-[#010440] mb-1.5">
                Email or Faculty Code
              </label>
              <input
                type="text"
                value={identifier}
                onChange={(e) => setIdentifier(e.target.value)}
                required
                placeholder="rkr@pcp.edu or RSZ"
                className="w-full px-3.5 py-2.5 text-sm border border-[#CCD3D9] rounded-xl bg-[#F6F8FA] focus:bg-white focus:outline-none focus:ring-2 focus:ring-[#3B4FBF]/20 focus:border-[#3B4FBF]"
              />
            </div>

            <div>
              <label className="block text-xs font-semibold text-[#010440] mb-1.5">
                Password
              </label>
              <div className="relative">
                <input
                  type="password"
                  value={password}
                  onChange={(e) => setPassword(e.target.value)}
                  required
                  className="w-full px-3.5 py-2.5 text-sm border border-[#CCD3D9] rounded-xl bg-[#F6F8FA] focus:bg-white focus:outline-none focus:ring-2 focus:ring-[#3B4FBF]/20 focus:border-[#3B4FBF]"
                />
                <Lock className="w-4 h-4 text-[#4B71BF] absolute right-3.5 top-3" />
              </div>
            </div>

            {error && (
              <div className="p-3 rounded-xl bg-rose-50 border border-rose-200 text-xs font-medium text-rose-700">
                {error}
              </div>
            )}

            <button
              type="submit"
              disabled={submitting}
              className="w-full inline-flex items-center justify-center gap-2 py-2.5 px-4 bg-[#3B4FBF] hover:bg-[#010440] text-white text-sm font-semibold rounded-xl btn-tactile disabled:opacity-60"
            >
              <LogIn className="w-4 h-4" />
              {submitting ? "Signing in..." : "Sign In"}
            </button>
          </form>

          <div className="mt-7 pt-5 border-t border-[#CCD3D9]/60">
            <div className="flex items-center justify-between mb-3">
              <span className="text-[11px] font-semibold uppercase tracking-wider text-slate-500">
                Quick Demo Access
              </span>
              <span className="text-[11px] font-mono text-slate-400">Pass: Pcp@2026</span>
            </div>

            <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
              {QUICK_ACCOUNTS.map((acc) => (
                <button
                  key={acc.identifier}
                  type="button"
                  onClick={() => {
                    setIdentifier(acc.identifier);
                    setPassword("Pcp@2026");
                    void doLogin(acc.identifier, "Pcp@2026");
                  }}
                  className="group text-left px-3 py-2.5 rounded-xl border border-[#CCD3D9] hover:border-[#3B4FBF] hover:bg-[#3B4FBF]/5 btn-tactile"
                >
                  <div className="flex items-center justify-between gap-2">
                    <span className="text-xs font-semibold text-[#010440] truncate flex items-center gap-1">
                      {acc.label}
                      <ArrowRight className="w-3 h-3 opacity-0 -translate-x-1 group-hover:opacity-100 group-hover:translate-x-0 transition-[opacity,transform] duration-150 text-[#3B4FBF]" />
                    </span>
                    <span className="text-[10px] font-mono font-bold px-1.5 py-0.5 rounded bg-[#F6F8FA] border border-[#CCD3D9] text-[#4B71BF]">
                      {acc.badge}
                    </span>
                  </div>
                  <div className="text-[11px] text-slate-500 truncate mt-0.5">{acc.sub}</div>
                </button>
              ))}
            </div>
          </div>
        </div>
      </div>
    </div>
  );
}
