"use client";

import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import {
  ArrowLeft,
  ArrowRight,
  KeyRound,
  Lock,
  LogIn,
  Mail,
  Phone,
  ShieldCheck,
} from "lucide-react";
import type { ConfirmationResult } from "firebase/auth";
import { ApiError, apiRequest, getStoredUser, setAuthSession } from "@/lib/api";
import { startFirebasePhoneOtp } from "@/lib/firebaseClient";
import { defaultRouteForRole } from "@/lib/useAuthGuard";
import type { AuthUser, FirebasePublicConfig } from "@/lib/types";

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
  const [mode, setMode] = useState<"login" | "forgot">("login");
  const [resetMethod, setResetMethod] = useState<"email" | "phone">("email");

  // Sign-in state
  const [identifier, setIdentifier] = useState("rkr@pcp.edu");
  const [password, setPassword] = useState("Pcp@2026");
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [loginSuccessMsg, setLoginSuccessMsg] = useState<string | null>(null);

  // Email OTP Reset state (Brevo)
  const [emailInput, setEmailInput] = useState("");
  const [emailStep, setEmailStep] = useState<"request" | "verify">("request");
  const [emailOtp, setEmailOtp] = useState("");
  const [emailInfo, setEmailInfo] = useState<string | null>(null);

  // Mobile Phone OTP Reset state (Firebase)
  const [phoneInput, setPhoneInput] = useState("");
  const [phoneStep, setPhoneStep] = useState<"lookup" | "verify">("lookup");
  const [phoneOtp, setPhoneOtp] = useState("");
  const [phoneE164, setPhoneE164] = useState("");
  const [phoneConfirm, setPhoneConfirm] = useState<ConfirmationResult | null>(null);
  const [phoneInfo, setPhoneInfo] = useState<string | null>(null);

  // Shared new password fields
  const [newPassword, setNewPassword] = useState("");
  const [confirmPassword, setConfirmPassword] = useState("");
  const [resetBusy, setResetBusy] = useState(false);
  const [resetError, setResetError] = useState<string | null>(null);

  useEffect(() => {
    const existing = getStoredUser();
    if (existing) {
      router.replace(defaultRouteForRole(existing.role));
      return;
    }

    if (typeof window !== "undefined") {
      const params = new URLSearchParams(window.location.search);
      const otpFromEmail = params.get("reset_otp");
      const idFromEmail = params.get("identifier");
      if (otpFromEmail && idFromEmail) {
        Promise.resolve().then(() => {
          setMode("forgot");
          setResetMethod("email");
          setEmailInput(idFromEmail);
          setEmailOtp(otpFromEmail);
          setEmailStep("verify");
          setEmailInfo("OTP pre-filled from email link. Set your new password below.");
        });
      }
    }
  }, [router]);

  async function doLogin(idValue: string, passValue: string) {
    setSubmitting(true);
    setError(null);
    setLoginSuccessMsg(null);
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

  async function handleSendEmailOtp(e: React.FormEvent) {
    e.preventDefault();
    setResetBusy(true);
    setResetError(null);
    setEmailInfo(null);
    try {
      const res = await apiRequest<{
        success: boolean;
        message: string;
        data: {
          masked_email: string;
          delivery_provider: string;
          debug_otp: string | null;
        };
      }>("/auth/forgot-password/send-email-otp", {
        method: "POST",
        body: JSON.stringify({ identifier: emailInput.trim() }),
      });

      const debugNote = res.data?.debug_otp ? ` (Dev OTP: ${res.data.debug_otp})` : "";
      setEmailInfo(`${res.message}${debugNote}`);
      setEmailStep("verify");
    } catch (err) {
      setResetError(err instanceof Error ? err.message : "Failed to send email OTP.");
    } finally {
      setResetBusy(false);
    }
  }

  async function handleVerifyEmailReset(e: React.FormEvent) {
    e.preventDefault();
    setResetBusy(true);
    setResetError(null);
    try {
      const res = await apiRequest<{ success: boolean; message: string }>(
        "/auth/forgot-password/verify-email-reset",
        {
          method: "POST",
          body: JSON.stringify({
            identifier: emailInput.trim(),
            otp: emailOtp.trim(),
            password: newPassword,
            password_confirmation: confirmPassword,
          }),
        }
      );
      setLoginSuccessMsg(res.message);
      setIdentifier(emailInput.trim());
      setPassword("");
      setNewPassword("");
      setConfirmPassword("");
      setEmailOtp("");
      setEmailStep("request");
      setMode("login");
    } catch (err) {
      setResetError(err instanceof Error ? err.message : "OTP verification failed.");
    } finally {
      setResetBusy(false);
    }
  }

  async function handleStartPhoneOtp(e: React.FormEvent) {
    e.preventDefault();
    setResetBusy(true);
    setResetError(null);
    setPhoneInfo(null);
    try {
      const lookup = await apiRequest<{
        success: boolean;
        message: string;
        data: {
          e164_phone: string;
          masked_phone: string;
          firebase_phone_ready: boolean;
          firebase: FirebasePublicConfig;
        };
      }>("/auth/forgot-password/phone-lookup", {
        method: "POST",
        body: JSON.stringify({ phone: phoneInput.trim() }),
      });

      setPhoneE164(lookup.data.e164_phone);
      if (!lookup.data.firebase_phone_ready) {
        setResetError(
          `Registered number ${lookup.data.masked_phone} verified on server. Live SMS OTP bhejne ke liye server .env mein FIREBASE_WEB_API_KEY, FIREBASE_PROJECT_ID aur FIREBASE_APP_ID add karna hoga (ya abhi Email OTP tab se reset karein).`
        );
        return;
      }

      const confirm = await startFirebasePhoneOtp(
        lookup.data.e164_phone,
        "firebase-recaptcha-box",
        lookup.data.firebase
      );
      setPhoneConfirm(confirm);
      setPhoneInfo(`Firebase SMS OTP sent to ${lookup.data.masked_phone}.`);
      setPhoneStep("verify");
    } catch (err) {
      setResetError(err instanceof Error ? err.message : "Failed to start Firebase phone verification.");
    } finally {
      setResetBusy(false);
    }
  }

  async function handleVerifyFirebasePhoneReset(e: React.FormEvent) {
    e.preventDefault();
    if (!phoneConfirm) {
      setResetError("Please request SMS OTP first.");
      return;
    }
    setResetBusy(true);
    setResetError(null);
    try {
      const cred = await phoneConfirm.confirm(phoneOtp.trim());
      const firebaseIdToken = await cred.user.getIdToken();

      const res = await apiRequest<{ success: boolean; message: string }>(
        "/auth/forgot-password/firebase-phone-reset",
        {
          method: "POST",
          body: JSON.stringify({
            phone: phoneE164 || phoneInput.trim(),
            firebase_id_token: firebaseIdToken,
            password: newPassword,
            password_confirmation: confirmPassword,
          }),
        }
      );

      setLoginSuccessMsg(res.message);
      setIdentifier(phoneInput.trim());
      setPassword("");
      setNewPassword("");
      setConfirmPassword("");
      setPhoneOtp("");
      setPhoneConfirm(null);
      setPhoneStep("lookup");
      setMode("login");
    } catch (err) {
      setResetError(err instanceof Error ? err.message : "Firebase OTP verification failed.");
    } finally {
      setResetBusy(false);
    }
  }

  return (
    <div className="min-h-screen bg-[var(--surface-canvas)] flex items-center justify-center p-4 lg:p-8">
      <div id="firebase-recaptcha-box" />

      <div className="max-w-4xl w-full grid md:grid-cols-12 bg-white rounded-2xl border border-[#CCD3D9] overflow-hidden">
        <div className="md:col-span-5 bg-[#010440] text-white p-8 flex flex-col justify-between">
          <div>
            <div className="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-[#3B4FBF]/30 border border-[#4B71BF]/50 text-[#CCD3D9] font-mono text-xs font-bold">
              <ShieldCheck className="w-4 h-4 text-[#99A637]" />
              PCP ACADEMIC OPS
            </div>
            <h1 className="text-2xl font-bold mt-5 leading-snug heading-balance">
              Prince Eduhub Operations Platform
            </h1>
            <p className="text-xs text-[#CCD3D9]/85 mt-3 leading-relaxed">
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
                FCM Push Change-Audit & Brevo + Firebase Recovery
              </div>
              <div className="flex items-center gap-2.5">
                <span className="w-1.5 h-1.5 rounded-full bg-[#99A637]" />
                Campus-Scoped Floor Monitoring + 10m Edit Lock
              </div>
            </div>
          </div>

          <div className="pt-6 border-t border-white/10 text-[11px] text-[#CCD3D9]/70">
            Laravel API + MySQL / MariaDB + Next.js PWA
          </div>
        </div>

        <div className="md:col-span-7 p-7 lg:p-9">
          {mode === "login" ? (
            <>
              <h2 className="text-xl font-bold text-[#010440]">Sign in</h2>
              <p className="text-xs text-slate-500 mt-1">
                Enter Email, Faculty Code, or Mobile Number (e.g.{" "}
                <code className="font-mono text-[#3B4FBF]">rkr@pcp.edu</code> or{" "}
                <code className="font-mono text-[#3B4FBF]">RSZ</code>)
              </p>

              {loginSuccessMsg && (
                <div className="mt-4 p-3 rounded-xl bg-[#99A637]/15 border border-[#99A637] text-xs font-medium text-[#010440]">
                  {loginSuccessMsg}
                </div>
              )}

              <form onSubmit={handleSubmit} className="mt-5 space-y-4">
                <div>
                  <label className="block text-xs font-semibold text-[#010440] mb-1.5">
                    Email, Faculty Code, or Mobile
                  </label>
                  <input
                    type="text"
                    value={identifier}
                    onChange={(e) => setIdentifier(e.target.value)}
                    required
                    placeholder="rkr@pcp.edu, RSZ, or 98XXXXXXXX"
                    className="w-full px-3.5 py-2.5 text-sm border border-[#CCD3D9] rounded-xl bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
                  />
                </div>

                <div>
                  <div className="flex items-center justify-between mb-1.5">
                    <label className="block text-xs font-semibold text-[#010440]">
                      Password
                    </label>
                    <button
                      type="button"
                      onClick={() => {
                        setMode("forgot");
                        setResetError(null);
                      }}
                      className="text-xs font-semibold text-[#3B4FBF] hover:underline"
                    >
                      Forgot Password?
                    </button>
                  </div>
                  <div className="relative">
                    <input
                      type="password"
                      value={password}
                      onChange={(e) => setPassword(e.target.value)}
                      required
                      className="w-full px-3.5 py-2.5 text-sm border border-[#CCD3D9] rounded-xl bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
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
                  className="w-full inline-flex items-center justify-center gap-2 py-2.5 px-4 bg-[#3B4FBF] hover:bg-[#2d3fa6] text-white text-sm font-semibold rounded-xl btn-tactile disabled:opacity-60"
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
                      className="group text-left px-3 py-2.5 rounded-xl border border-[#CCD3D9] bg-white hover:border-[#3B4FBF] hover:bg-[#F6F8FA] btn-tactile"
                    >
                      <div className="flex items-center justify-between gap-2">
                        <span className="text-xs font-semibold text-[#010440] truncate flex items-center gap-1">
                          {acc.label}
                          <ArrowRight className="w-3 h-3 opacity-0 group-hover:opacity-100 transition-opacity duration-150 text-[#3B4FBF]" />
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
            </>
          ) : (
            <>
              <div className="flex items-center justify-between gap-2">
                <h2 className="text-xl font-bold text-[#010440] flex items-center gap-2">
                  <KeyRound className="w-5 h-5 text-[#3B4FBF]" />
                  Reset Password
                </h2>
                <button
                  type="button"
                  onClick={() => {
                    setMode("login");
                    setResetError(null);
                  }}
                  className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-[#CCD3D9] bg-white hover:bg-[#F6F8FA] text-xs font-semibold text-[#010440] btn-tactile"
                >
                  <ArrowLeft className="w-3.5 h-3.5" />
                  Back to Login
                </button>
              </div>
              <p className="text-xs text-slate-500 mt-1">
                Email OTP (Brevo) ya Mobile Number (Firebase Phone Auth) dono se password reset karein.
              </p>

              {/* Channel Switcher */}
              <div className="grid grid-cols-2 gap-2 mt-4">
                <button
                  type="button"
                  onClick={() => {
                    setResetMethod("email");
                    setResetError(null);
                  }}
                  className={`inline-flex items-center justify-center gap-1.5 py-2 px-3 rounded-xl text-xs font-semibold border btn-tactile ${
                    resetMethod === "email"
                      ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                      : "bg-white text-[#010440] border-[#CCD3D9] hover:bg-[#F6F8FA]"
                  }`}
                >
                  <Mail className="w-3.5 h-3.5" />
                  Via Email (Brevo OTP)
                </button>
                <button
                  type="button"
                  onClick={() => {
                    setResetMethod("phone");
                    setResetError(null);
                  }}
                  className={`inline-flex items-center justify-center gap-1.5 py-2 px-3 rounded-xl text-xs font-semibold border btn-tactile ${
                    resetMethod === "phone"
                      ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                      : "bg-white text-[#010440] border-[#CCD3D9] hover:bg-[#F6F8FA]"
                  }`}
                >
                  <Phone className="w-3.5 h-3.5" />
                  Via Mobile (Firebase)
                </button>
              </div>

              {resetError && (
                <div className="mt-4 p-3 rounded-xl bg-rose-50 border border-rose-200 text-xs font-medium text-rose-700">
                  {resetError}
                </div>
              )}

              {resetMethod === "email" ? (
                emailStep === "request" ? (
                  <form onSubmit={handleSendEmailOtp} className="mt-4 space-y-4">
                    <div>
                      <label className="block text-xs font-semibold text-[#010440] mb-1.5">
                        Registered Email or Faculty Code
                      </label>
                      <input
                        type="text"
                        required
                        value={emailInput}
                        onChange={(e) => setEmailInput(e.target.value)}
                        placeholder="rkr@pcp.edu or RSZ"
                        className="w-full px-3.5 py-2.5 text-sm border border-[#CCD3D9] rounded-xl bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
                      />
                    </div>
                    <button
                      type="submit"
                      disabled={resetBusy}
                      className="w-full py-2.5 px-4 bg-[#3B4FBF] hover:bg-[#2d3fa6] text-white text-sm font-semibold rounded-xl btn-tactile disabled:opacity-60"
                    >
                      {resetBusy ? "Sending Email OTP..." : "Send 6-Digit Email OTP"}
                    </button>
                  </form>
                ) : (
                  <form onSubmit={handleVerifyEmailReset} className="mt-4 space-y-3.5">
                    {emailInfo && (
                      <div className="p-3 rounded-xl bg-[#99A637]/15 border border-[#99A637] text-xs font-medium text-[#010440]">
                        {emailInfo}
                      </div>
                    )}
                    <div>
                      <label className="block text-xs font-semibold text-[#010440] mb-1">
                        6-Digit Email OTP
                      </label>
                      <input
                        type="text"
                        required
                        maxLength={6}
                        value={emailOtp}
                        onChange={(e) => setEmailOtp(e.target.value)}
                        placeholder="6-digit OTP"
                        className="w-full px-3.5 py-2 text-sm font-mono tracking-widest border border-[#CCD3D9] rounded-xl bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
                      />
                    </div>
                    <div>
                      <label className="block text-xs font-semibold text-[#010440] mb-1">
                        New Password
                      </label>
                      <input
                        type="password"
                        required
                        minLength={6}
                        value={newPassword}
                        onChange={(e) => setNewPassword(e.target.value)}
                        className="w-full px-3.5 py-2 text-sm border border-[#CCD3D9] rounded-xl bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
                      />
                    </div>
                    <div>
                      <label className="block text-xs font-semibold text-[#010440] mb-1">
                        Confirm Password
                      </label>
                      <input
                        type="password"
                        required
                        minLength={6}
                        value={confirmPassword}
                        onChange={(e) => setConfirmPassword(e.target.value)}
                        className="w-full px-3.5 py-2 text-sm border border-[#CCD3D9] rounded-xl bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
                      />
                    </div>
                    <div className="flex gap-2">
                      <button
                        type="button"
                        onClick={() => {
                          setEmailStep("request");
                          setResetError(null);
                        }}
                        className="px-4 py-2.5 rounded-xl border border-[#CCD3D9] bg-white hover:bg-[#F6F8FA] text-xs font-semibold text-[#010440] btn-tactile"
                      >
                        Change Email
                      </button>
                      <button
                        type="submit"
                        disabled={resetBusy}
                        className="flex-1 py-2.5 px-4 bg-[#3B4FBF] hover:bg-[#2d3fa6] text-white text-sm font-semibold rounded-xl btn-tactile disabled:opacity-60"
                      >
                        {resetBusy ? "Resetting..." : "Verify & Update Password"}
                      </button>
                    </div>
                  </form>
                )
              ) : phoneStep === "lookup" ? (
                <form onSubmit={handleStartPhoneOtp} className="mt-4 space-y-4">
                  <div>
                    <label className="block text-xs font-semibold text-[#010440] mb-1.5">
                      Registered Mobile Number or Faculty Code
                    </label>
                    <input
                      type="text"
                      required
                      value={phoneInput}
                      onChange={(e) => setPhoneInput(e.target.value)}
                      placeholder="10-digit mobile (e.g. 98290XXXXX) or RSZ"
                      className="w-full px-3.5 py-2.5 text-sm border border-[#CCD3D9] rounded-xl bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
                    />
                  </div>
                  <button
                    type="submit"
                    disabled={resetBusy}
                    className="w-full py-2.5 px-4 bg-[#3B4FBF] hover:bg-[#2d3fa6] text-white text-sm font-semibold rounded-xl btn-tactile disabled:opacity-60"
                  >
                    {resetBusy ? "Verifying Mobile..." : "Send Firebase SMS OTP"}
                  </button>
                </form>
              ) : (
                <form onSubmit={handleVerifyFirebasePhoneReset} className="mt-4 space-y-3.5">
                  {phoneInfo && (
                    <div className="p-3 rounded-xl bg-[#99A637]/15 border border-[#99A637] text-xs font-medium text-[#010440]">
                      {phoneInfo}
                    </div>
                  )}
                  <div>
                    <label className="block text-xs font-semibold text-[#010440] mb-1">
                      Firebase SMS OTP Code
                    </label>
                    <input
                      type="text"
                      required
                      maxLength={6}
                      value={phoneOtp}
                      onChange={(e) => setPhoneOtp(e.target.value)}
                      placeholder="6-digit SMS code"
                      className="w-full px-3.5 py-2 text-sm font-mono tracking-widest border border-[#CCD3D9] rounded-xl bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
                    />
                  </div>
                  <div>
                    <label className="block text-xs font-semibold text-[#010440] mb-1">
                      New Password
                    </label>
                    <input
                      type="password"
                      required
                      minLength={6}
                      value={newPassword}
                      onChange={(e) => setNewPassword(e.target.value)}
                      className="w-full px-3.5 py-2 text-sm border border-[#CCD3D9] rounded-xl bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
                    />
                  </div>
                  <div>
                    <label className="block text-xs font-semibold text-[#010440] mb-1">
                      Confirm Password
                    </label>
                    <input
                      type="password"
                      required
                      minLength={6}
                      value={confirmPassword}
                      onChange={(e) => setConfirmPassword(e.target.value)}
                      className="w-full px-3.5 py-2 text-sm border border-[#CCD3D9] rounded-xl bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
                    />
                  </div>
                  <div className="flex gap-2">
                    <button
                      type="button"
                      onClick={() => {
                        setPhoneStep("lookup");
                        setResetError(null);
                      }}
                      className="px-4 py-2.5 rounded-xl border border-[#CCD3D9] bg-white hover:bg-[#F6F8FA] text-xs font-semibold text-[#010440] btn-tactile"
                    >
                      Change Mobile
                    </button>
                    <button
                      type="submit"
                      disabled={resetBusy}
                      className="flex-1 py-2.5 px-4 bg-[#3B4FBF] hover:bg-[#2d3fa6] text-white text-sm font-semibold rounded-xl btn-tactile disabled:opacity-60"
                    >
                      {resetBusy ? "Verifying..." : "Verify Phone & Reset Password"}
                    </button>
                  </div>
                </form>
              )}
            </>
          )}
        </div>
      </div>
    </div>
  );
}
