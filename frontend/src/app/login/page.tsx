"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import {
  ArrowLeft,
  ArrowRight,
  CalendarRange,
  CheckCircle2,
  ClipboardCheck,
  Eye,
  EyeOff,
  KeyRound,
  LogIn,
  Mail,
  Phone,
  ShieldCheck,
} from "lucide-react";
import type { ConfirmationResult } from "firebase/auth";
import {
  ApiError,
  apiRequest,
  getStoredToken,
  getStoredUser,
  navigateClientHref,
  setAuthSession,
} from "@/lib/api";
import {
  clearFirebaseRecaptcha,
  fetchClientConfig,
  initFirebaseClient,
  startFirebasePhoneOtp,
} from "@/lib/firebaseClient";
import { defaultRouteForUser } from "@/lib/useAuthGuard";
import type { AuthUser, FirebasePublicConfig } from "@/lib/types";

const ENABLE_DEMO_LOGIN = process.env.NEXT_PUBLIC_ENABLE_DEMO_LOGIN === "true";

function normalizeIndiaPhone(raw: string): string {
  const digits = raw.replace(/\D+/g, "");
  if (digits.length === 10) return `+91${digits}`;
  if (digits.length === 11 && digits.startsWith("0")) return `+91${digits.slice(1)}`;
  if (digits.length > 10 && digits.startsWith("91")) return `+${digits}`;
  if (raw.trim().startsWith("+")) return `+${digits}`;
  return `+${digits}`;
}

const QUICK_ACCOUNTS = [
  {
    label: "Academic Lead (RKR)",
    sub: "OCS Grids & Audits",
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

function PortalCrest({ size = "md" }: { size?: "sm" | "md" }) {
  const [logoFailed, setLogoFailed] = useState(false);
  const dim = size === "sm" ? "w-7 h-7" : "w-9 h-9";
  const iconDim = size === "sm" ? "w-4 h-4" : "w-5 h-5";

  if (!logoFailed) {
    return (
      <span
        className={`${dim} rounded-md bg-white border border-slate-200 inline-flex items-center justify-center overflow-hidden shrink-0`}
      >
        {/* Auto-displays official logo once /pcp-logo.png is placed in public/ */}
        {/* eslint-disable-next-line @next/next/no-img-element */}
        <img
          src="/pcp-logo.png"
          alt="PCP Staff Portal"
          className="w-full h-full object-contain p-0.5"
          onError={() => setLogoFailed(true)}
        />
      </span>
    );
  }

  return (
    <span
      className={`${dim} rounded-md bg-[#010440] text-[#99A637] border border-[#010440]/20 inline-flex items-center justify-center shrink-0`}
    >
      <ShieldCheck className={iconDim} strokeWidth={1.7} />
    </span>
  );
}

export default function LoginPage() {
  const router = useRouter();
  const [mode, setMode] = useState<"login" | "otp_login" | "two_factor" | "forgot">("login");
  const [resetMethod, setResetMethod] = useState<"email" | "phone">("email");

  // Sign-in state (never pre-fill default credentials in production builds)
  const [identifier, setIdentifier] = useState("");
  const [password, setPassword] = useState("");
  const [showPassword, setShowPassword] = useState(false);
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [loginSuccessMsg, setLoginSuccessMsg] = useState<string | null>(null);

  // Passwordless Email OTP Login state
  const [loginOtpStep, setLoginOtpStep] = useState<"request" | "verify">("request");
  const [loginOtpCode, setLoginOtpCode] = useState("");
  const [loginOtpInfo, setLoginOtpInfo] = useState<string | null>(null);

  // Super Admin 2FA Challenge state
  const [twoFactorToken, setTwoFactorToken] = useState("");
  const [twoFactorOtp, setTwoFactorOtp] = useState("");
  const [twoFactorInfo, setTwoFactorInfo] = useState<string | null>(null);

  // Email OTP Reset state
  const [emailInput, setEmailInput] = useState("");
  const [emailStep, setEmailStep] = useState<"request" | "verify">("request");
  const [emailOtp, setEmailOtp] = useState("");
  const [emailInfo, setEmailInfo] = useState<string | null>(null);

  // Mobile SMS OTP Reset state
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
    const token = getStoredToken();
    const existing = getStoredUser();
    if (token && existing) {
      navigateClientHref(defaultRouteForUser(existing), router);
      return;
    }

    if (typeof window !== "undefined") {
      void fetchClientConfig()
        .then((cfg) => initFirebaseClient(cfg.firebase))
        .catch(() => {});

      const params = new URLSearchParams(window.location.search);
      const idFromEmail = params.get("identifier");
      if (idFromEmail) {
        Promise.resolve().then(() => {
          setMode("forgot");
          setResetMethod("email");
          setEmailInput(idFromEmail);
          setEmailStep("verify");
          setEmailInfo("Enter the 6-digit OTP from your email and choose a new password below.");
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
        message?: string;
        data: {
          token?: string;
          user?: AuthUser;
          requires_2fa?: boolean;
          challenge_token?: string;
          masked_email?: string;
          debug_otp?: string | null;
        };
      }>("/auth/login", {
        method: "POST",
        body: JSON.stringify({
          identifier: idValue.trim(),
          password: passValue,
          device_name: "pcp-web-pwa",
        }),
      });

      if (res.data.requires_2fa && res.data.challenge_token) {
        const debugNote = res.data.debug_otp ? ` (Dev OTP: ${res.data.debug_otp})` : "";
        setTwoFactorToken(res.data.challenge_token);
        setTwoFactorOtp("");
        setTwoFactorInfo(
          `${res.message || `Verification OTP sent to ${res.data.masked_email || "your email"}.`}${debugNote}`
        );
        setMode("two_factor");
        return;
      }

      if (res.data.token && res.data.user) {
        setAuthSession(res.data.token, res.data.user);
        navigateClientHref(defaultRouteForUser(res.data.user), router);
      }
    } catch (err) {
      if (err instanceof ApiError) {
        setError(err.message);
      } else {
        setError("Unable to reach the portal server right now. Please try again.");
      }
    } finally {
      setSubmitting(false);
    }
  }

  function handleSubmit(e: React.FormEvent) {
    e.preventDefault();
    void doLogin(identifier, password);
  }

  async function handleVerifyTwoFactor(e: React.FormEvent) {
    e.preventDefault();
    setSubmitting(true);
    setError(null);
    try {
      const res = await apiRequest<{
        success: boolean;
        data: { token: string; user: AuthUser };
      }>("/auth/login/verify-otp", {
        method: "POST",
        body: JSON.stringify({
          challenge_token: twoFactorToken,
          otp: twoFactorOtp.trim(),
          device_name: "pcp-web-pwa",
        }),
      });
      setAuthSession(res.data.token, res.data.user);
      navigateClientHref(defaultRouteForUser(res.data.user), router);
    } catch (err) {
      setError(err instanceof Error ? err.message : "Two-factor verification failed.");
    } finally {
      setSubmitting(false);
    }
  }

  async function handleSendLoginOtp(e: React.FormEvent) {
    e.preventDefault();
    setSubmitting(true);
    setError(null);
    setLoginOtpInfo(null);
    try {
      const res = await apiRequest<{
        success: boolean;
        message: string;
        data: { masked_email: string; debug_otp: string | null };
      }>("/auth/login-otp/send", {
        method: "POST",
        body: JSON.stringify({ identifier: identifier.trim() }),
      });
      const debugNote = res.data?.debug_otp ? ` (Dev OTP: ${res.data.debug_otp})` : "";
      setLoginOtpInfo(`${res.message}${debugNote}`);
      setLoginOtpStep("verify");
    } catch (err) {
      setError(err instanceof Error ? err.message : "Failed to send sign-in OTP.");
    } finally {
      setSubmitting(false);
    }
  }

  async function handleVerifyLoginOtp(e: React.FormEvent) {
    e.preventDefault();
    setSubmitting(true);
    setError(null);
    try {
      const res = await apiRequest<{
        success: boolean;
        data: { token: string; user: AuthUser };
      }>("/auth/login-otp/verify", {
        method: "POST",
        body: JSON.stringify({
          identifier: identifier.trim(),
          otp: loginOtpCode.trim(),
          device_name: "pcp-web-pwa",
        }),
      });
      setAuthSession(res.data.token, res.data.user);
      navigateClientHref(defaultRouteForUser(res.data.user), router);
    } catch (err) {
      setError(err instanceof Error ? err.message : "OTP sign-in verification failed.");
    } finally {
      setSubmitting(false);
    }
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
      setResetError(err instanceof Error ? err.message : "Failed to send Email OTP.");
    } finally {
      setResetBusy(false);
    }
  }

  async function handleVerifyEmailReset(e: React.FormEvent) {
    e.preventDefault();
    if (newPassword.length < 8) {
      setResetError("Password must be at least 8 characters long.");
      return;
    }
    if (newPassword !== confirmPassword) {
      setResetError("New password and confirm password do not match.");
      return;
    }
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
    const digits = phoneInput.replace(/\D+/g, "");
    if (digits.length < 10) {
      setResetError("Please enter your registered 10-digit mobile number.");
      return;
    }
    setResetBusy(true);
    setResetError(null);
    setPhoneInfo(null);
    try {
      const lookup = await apiRequest<{
        success: boolean;
        message: string;
        data: {
          masked_phone: string;
          firebase_phone_ready: boolean;
          firebase: FirebasePublicConfig;
        };
      }>("/auth/forgot-password/phone-lookup", {
        method: "POST",
        body: JSON.stringify({ phone: phoneInput.trim() }),
      });

      const targetE164 = normalizeIndiaPhone(phoneInput);
      setPhoneE164(targetE164);
      if (!lookup.data.firebase_phone_ready) {
        setResetError(
          `Registered number ${lookup.data.masked_phone} confirmed. Mobile SMS OTP is not active on server yet — please use Email OTP reset.`
        );
        return;
      }

      const confirm = await startFirebasePhoneOtp(
        targetE164,
        "firebase-recaptcha-box",
        lookup.data.firebase
      );
      setPhoneConfirm(confirm);
      setPhoneInfo(`Mobile SMS OTP sent to ${lookup.data.masked_phone}.`);
      setPhoneStep("verify");
    } catch (err) {
      setResetError(err instanceof Error ? err.message : "Failed to start mobile verification.");
    } finally {
      setResetBusy(false);
    }
  }

  async function handleVerifyPhoneReset(e: React.FormEvent) {
    e.preventDefault();
    if (!phoneConfirm) {
      setResetError("Please request SMS OTP first.");
      return;
    }
    if (newPassword.length < 8) {
      setResetError("Password must be at least 8 characters long.");
      return;
    }
    if (newPassword !== confirmPassword) {
      setResetError("New password and confirm password do not match.");
      return;
    }
    setResetBusy(true);
    setResetError(null);
    try {
      const cred = await phoneConfirm.confirm(phoneOtp.trim());
      const idToken = await cred.user.getIdToken();

      const res = await apiRequest<{ success: boolean; message: string }>(
        "/auth/forgot-password/firebase-phone-reset",
        {
          method: "POST",
          body: JSON.stringify({
            phone: phoneE164 || phoneInput.trim(),
            firebase_id_token: idToken,
            password: newPassword,
            password_confirmation: confirmPassword,
          }),
        }
      );

      clearFirebaseRecaptcha();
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
      setResetError(err instanceof Error ? err.message : "SMS OTP verification failed.");
    } finally {
      setResetBusy(false);
    }
  }

  return (
    <div className="min-h-screen bg-[var(--surface-canvas)] flex flex-col justify-center p-3 sm:p-6 lg:p-8">
      <div id="firebase-recaptcha-box" />

      <div className="max-w-4xl w-full mx-auto grid md:grid-cols-12 bg-white rounded-xl border border-slate-200 overflow-hidden">
        {/* Compact Mobile Top Header Strip */}
        <div className="md:hidden bg-[#010440] text-white px-4 py-3.5 flex items-center justify-between gap-2">
          <div className="flex items-center gap-2.5 min-w-0">
            <PortalCrest size="sm" />
            <div className="min-w-0">
              <div className="text-[11px] font-semibold text-[#CCD3D9] leading-tight">
                PCP Staff Portal
              </div>
              <h1 className="text-sm font-semibold text-white truncate">
                Prince Eduhub · Sikar
              </h1>
            </div>
          </div>
          <span className="px-2 py-0.5 rounded bg-[#99A637] text-[#010440] text-[10px] font-bold shrink-0">
            Academic Desk
          </span>
        </div>

        {/* Clean Desktop Left Brand Panel */}
        <div className="hidden md:flex md:col-span-5 bg-[#010440] text-white p-8 flex-col justify-between">
          <div>
            <div className="inline-flex items-center gap-2 px-2.5 py-1 rounded bg-[#3B4FBF]/30 border border-[#4B71BF]/40 text-white text-xs font-medium">
              <ShieldCheck className="w-3.5 h-3.5 text-[#99A637]" strokeWidth={1.6} />
              PCP Academic Ops
            </div>
            <h1 className="text-2xl font-semibold mt-6 leading-snug heading-balance">
              Academic Schedule &amp; Operations Portal
            </h1>
            <p className="text-xs text-[#CCD3D9]/90 mt-3 leading-relaxed">
              Track room arrivals, manage institutional timetables, daily DPR reports, and printable
              performance records in one workspace.
            </p>
            <div className="mt-8 space-y-3 text-xs text-[#CCD3D9]">
              <div className="flex items-center gap-2.5">
                <CalendarRange className="w-4 h-4 text-[#99A637] shrink-0" strokeWidth={1.6} />
                <span>OCS Timetable Matrix &amp; Clash Shield</span>
              </div>
              <div className="flex items-center gap-2.5">
                <CheckCircle2 className="w-4 h-4 text-[#4B71BF] shrink-0" strokeWidth={1.6} />
                <span>Live Floor Queue &amp; Duty Credit Accounting</span>
              </div>
              <div className="flex items-center gap-2.5">
                <ClipboardCheck className="w-4 h-4 text-[#99A637] shrink-0" strokeWidth={1.6} />
                <span>Daily Time Table cum DPR &amp; PDF Reports</span>
              </div>
            </div>
          </div>

          <div className="pt-6 border-t border-white/15 text-xs text-[#CCD3D9] flex items-center justify-between gap-2">
            <span>Prince Eduhub · Sikar</span>
            <span className="px-2 py-0.5 rounded bg-[#99A637] text-[#010440] text-[10px] font-bold tracking-wide">
              Academic Desk
            </span>
          </div>
        </div>

        <div className="md:col-span-7 p-5 sm:p-7 lg:p-9">
          {mode === "login" && (
            <>
              <div className="flex items-center gap-3 pb-4 mb-4 border-b border-slate-100">
                <PortalCrest />
                <div className="min-w-0">
                  <div className="text-sm font-bold text-[#010440] leading-tight">
                    PCP Staff Portal
                  </div>
                  <div className="text-[11px] text-slate-500">
                    Prince Eduhub · Sikar · Faculty &amp; Operations
                  </div>
                </div>
              </div>

              <div>
                <h2 className="text-lg sm:text-xl font-bold text-[#010440]">Sign in to account</h2>
                <p className="text-xs text-slate-500 mt-0.5">
                  Sign in with your email, faculty code, or registered mobile number.
                </p>
              </div>

              {loginSuccessMsg && (
                <div className="mt-4 p-3 rounded-lg bg-[#99A637]/15 border border-[#99A637]/60 text-xs font-medium text-[#010440]">
                  {loginSuccessMsg}
                </div>
              )}

              <form onSubmit={handleSubmit} className="mt-4 sm:mt-5 space-y-3.5">
                <div>
                  <label className="block text-xs font-semibold text-[#010440] mb-1">
                    Email, Faculty Code, or Mobile
                  </label>
                  <input
                    type="text"
                    value={identifier}
                    onChange={(e) => setIdentifier(e.target.value)}
                    required
                    placeholder="Enter email, faculty code, or 10-digit mobile"
                    className="w-full px-3 py-2 text-sm border border-slate-200 rounded-md bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
                  />
                </div>

                <div>
                  <div className="flex items-center justify-between mb-1">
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
                      type={showPassword ? "text" : "password"}
                      value={password}
                      onChange={(e) => setPassword(e.target.value)}
                      required
                      className="w-full px-3 py-2 pr-10 text-sm border border-slate-200 rounded-md bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
                    />
                    <button
                      type="button"
                      onClick={() => setShowPassword((prev) => !prev)}
                      aria-label={showPassword ? "Hide password" : "Show password"}
                      className="absolute right-2.5 top-2 p-1 text-slate-400 hover:text-[#3B4FBF]"
                    >
                      {showPassword ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                    </button>
                  </div>
                </div>

                {error && (
                  <div className="p-2.5 rounded-lg bg-rose-50 border border-rose-200 text-xs font-medium text-rose-700">
                    {error}
                  </div>
                )}

                <button
                  type="submit"
                  disabled={submitting}
                  className="w-full inline-flex items-center justify-center gap-2 py-2.5 px-4 bg-[#3B4FBF] hover:bg-[#010440] text-white border-0 text-sm font-semibold rounded-md btn-tactile disabled:opacity-60"
                >
                  <LogIn className="w-4 h-4" strokeWidth={1.6} />
                  {submitting ? "Signing in" : "Sign In"}
                </button>

                <button
                  type="button"
                  onClick={() => {
                    setError(null);
                    setLoginOtpInfo(null);
                    setLoginOtpStep("request");
                    setLoginOtpCode("");
                    setMode("otp_login");
                  }}
                  className="w-full inline-flex items-center justify-center gap-2 py-2 px-4 bg-white hover:bg-[#F6F8FA] text-[#010440] border border-slate-200 text-xs font-semibold rounded-md btn-tactile"
                >
                  <Mail className="w-3.5 h-3.5 text-[#3B4FBF]" strokeWidth={1.6} />
                  Sign in with OTP instead
                </button>
              </form>

              {ENABLE_DEMO_LOGIN && (
                <div className="mt-5 pt-4 border-t border-slate-200/70">
                  <div className="flex items-center justify-between mb-2.5">
                    <span className="text-xs font-medium text-slate-500">Quick demo access</span>
                    <span className="text-[11px] font-mono text-slate-400">Local Dev Only</span>
                  </div>

                  <div className="grid grid-cols-1 sm:grid-cols-2 gap-1.5">
                    {QUICK_ACCOUNTS.map((acc) => (
                      <button
                        key={acc.identifier}
                        type="button"
                        disabled={submitting}
                        onClick={() => {
                          setIdentifier(acc.identifier);
                          setPassword("");
                        }}
                        className="group text-left px-2.5 py-2 rounded-lg border border-slate-200 bg-white hover:border-[#3B4FBF]/45 hover:bg-[#F6F8FA] btn-tactile disabled:opacity-50"
                      >
                        <div className="flex items-center justify-between gap-2">
                          <span className="text-xs font-semibold text-[#010440] truncate flex items-center gap-1">
                            {acc.label}
                            <ArrowRight className="w-3 h-3 opacity-0 group-hover:opacity-100 transition-opacity duration-150 text-[#3B4FBF]" />
                          </span>
                          <span className="text-[10px] font-mono font-bold px-1.5 py-0.5 rounded bg-[#F6F8FA] border border-slate-200 text-[#4B71BF] shrink-0">
                            {acc.badge}
                          </span>
                        </div>
                        <div className="text-[11px] text-slate-500 truncate mt-0.5">{acc.sub}</div>
                      </button>
                    ))}
                  </div>
                </div>
              )}
            </>
          )}

          {mode === "otp_login" && (
            <>
              <div className="flex items-center justify-between gap-2">
                <h2 className="text-lg sm:text-xl font-bold text-[#010440] flex items-center gap-2">
                  <Mail className="w-5 h-5 text-[#3B4FBF]" />
                  Sign in with Email OTP
                </h2>
                <button
                  type="button"
                  onClick={() => {
                    setMode("login");
                    setError(null);
                  }}
                  className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white hover:bg-[#F6F8FA] text-xs font-semibold text-[#010440] btn-tactile"
                >
                  <ArrowLeft className="w-3.5 h-3.5" />
                  Back
                </button>
              </div>
              <p className="text-xs text-slate-500 mt-1">
                Receive a 6-digit one-time code on your registered email address to sign in without a password.
              </p>

              {error && (
                <div className="mt-4 p-3 rounded-md bg-rose-50 border border-rose-200 text-xs font-medium text-rose-700">
                  {error}
                </div>
              )}

              {loginOtpStep === "request" ? (
                <form onSubmit={handleSendLoginOtp} className="mt-4 space-y-4">
                  <div>
                    <label className="block text-xs font-semibold text-[#010440] mb-1.5">
                      Email, Faculty Code, or Registered Mobile
                    </label>
                    <input
                      type="text"
                      required
                      value={identifier}
                      onChange={(e) => setIdentifier(e.target.value)}
                      placeholder="Enter email, faculty code, or 10-digit mobile"
                      className="w-full px-3.5 py-2.5 text-sm border border-slate-200 rounded-md bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
                    />
                  </div>
                  <button
                    type="submit"
                    disabled={submitting}
                    className="w-full py-2.5 px-4 bg-[#3B4FBF] hover:bg-[#010440] text-white text-sm font-semibold rounded-md btn-tactile disabled:opacity-60"
                  >
                    {submitting ? "Sending OTP..." : "Send Sign-In OTP"}
                  </button>
                </form>
              ) : (
                <form onSubmit={handleVerifyLoginOtp} className="mt-4 space-y-3.5">
                  {loginOtpInfo && (
                    <div className="p-3 rounded-md bg-[#F6F8FA] border border-[#99A637] text-xs font-medium text-[#010440]">
                      {loginOtpInfo}
                    </div>
                  )}
                  <div>
                    <label className="block text-xs font-semibold text-[#010440] mb-1">
                      6-Digit Sign-In OTP
                    </label>
                    <input
                      type="text"
                      required
                      maxLength={6}
                      value={loginOtpCode}
                      onChange={(e) => setLoginOtpCode(e.target.value)}
                      placeholder="6-digit OTP"
                      className="w-full px-3.5 py-2 text-sm font-mono tracking-widest border border-slate-200 rounded-md bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
                    />
                  </div>
                  <div className="flex gap-2">
                    <button
                      type="button"
                      onClick={() => {
                        setLoginOtpStep("request");
                        setError(null);
                      }}
                      className="px-4 py-2.5 rounded-md border border-slate-200 bg-white hover:bg-[#F6F8FA] text-xs font-semibold text-[#010440] btn-tactile"
                    >
                      Resend / Change
                    </button>
                    <button
                      type="submit"
                      disabled={submitting}
                      className="flex-1 py-2.5 px-4 bg-[#3B4FBF] hover:bg-[#010440] text-white text-sm font-semibold rounded-md btn-tactile disabled:opacity-60"
                    >
                      {submitting ? "Verifying..." : "Verify & Sign In"}
                    </button>
                  </div>
                </form>
              )}
            </>
          )}

          {mode === "two_factor" && (
            <>
              <div className="flex items-center justify-between gap-2">
                <h2 className="text-lg sm:text-xl font-bold text-[#010440] flex items-center gap-2">
                  <ShieldCheck className="w-5 h-5 text-[#3B4FBF]" />
                  Two-Factor Verification
                </h2>
                <button
                  type="button"
                  onClick={() => {
                    setMode("login");
                    setTwoFactorToken("");
                    setError(null);
                  }}
                  className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white hover:bg-[#F6F8FA] text-xs font-semibold text-[#010440] btn-tactile"
                >
                  <ArrowLeft className="w-3.5 h-3.5" />
                  Back
                </button>
              </div>
              <form onSubmit={handleVerifyTwoFactor} className="mt-4 space-y-3.5">
                {twoFactorInfo && (
                  <div className="p-3 rounded-md bg-[#F6F8FA] border border-[#99A637] text-xs font-medium text-[#010440]">
                    {twoFactorInfo}
                  </div>
                )}
                {error && (
                  <div className="p-3 rounded-md bg-rose-50 border border-rose-200 text-xs font-medium text-rose-700">
                    {error}
                  </div>
                )}
                <div>
                  <label className="block text-xs font-semibold text-[#010440] mb-1">
                    6-Digit Verification Code
                  </label>
                  <input
                    type="text"
                    required
                    maxLength={6}
                    value={twoFactorOtp}
                    onChange={(e) => setTwoFactorOtp(e.target.value)}
                    placeholder="Enter 6-digit code"
                    className="w-full px-3.5 py-2 text-sm font-mono tracking-widest border border-slate-200 rounded-md bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
                  />
                </div>
                <button
                  type="submit"
                  disabled={submitting}
                  className="w-full py-2.5 px-4 bg-[#3B4FBF] hover:bg-[#010440] text-white text-sm font-semibold rounded-md btn-tactile disabled:opacity-60"
                >
                  {submitting ? "Verifying..." : "Verify & Continue"}
                </button>
              </form>
            </>
          )}

          {mode === "forgot" && (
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
                  className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white hover:bg-[#F6F8FA] text-xs font-semibold text-[#010440] btn-tactile"
                >
                  <ArrowLeft className="w-3.5 h-3.5" />
                  Back to Login
                </button>
              </div>
              <p className="text-xs text-slate-500 mt-1">
                Reset your password using either Email OTP or Mobile SMS OTP.
              </p>

              {/* Channel Switcher */}
              <div className="grid grid-cols-2 gap-2 mt-4">
                <button
                  type="button"
                  onClick={() => {
                    setResetMethod("email");
                    setResetError(null);
                    setNewPassword("");
                    setConfirmPassword("");
                  }}
                  className={`inline-flex items-center justify-center gap-1.5 py-2 px-3 rounded-md text-xs font-semibold border btn-tactile ${
                    resetMethod === "email"
                      ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                      : "bg-white text-[#010440] border-slate-200 hover:bg-[#F6F8FA]"
                  }`}
                >
                  <Mail className="w-3.5 h-3.5" strokeWidth={1.6} />
                  Email OTP
                </button>
                <button
                  type="button"
                  onClick={() => {
                    setResetMethod("phone");
                    setResetError(null);
                    setNewPassword("");
                    setConfirmPassword("");
                  }}
                  className={`inline-flex items-center justify-center gap-1.5 py-2 px-3 rounded-md text-xs font-semibold border btn-tactile ${
                    resetMethod === "phone"
                      ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                      : "bg-white text-[#010440] border-slate-200 hover:bg-[#F6F8FA]"
                  }`}
                >
                  <Phone className="w-3.5 h-3.5" strokeWidth={1.6} />
                  Mobile SMS OTP
                </button>
              </div>

              {resetError && (
                <div className="mt-4 p-3 rounded-md bg-rose-50 border border-rose-200 text-xs font-medium text-rose-700">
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
                        placeholder="Enter registered email or faculty code"
                        className="w-full px-3.5 py-2.5 text-sm border border-slate-200 rounded-md bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
                      />
                    </div>
                    <button
                      type="submit"
                      disabled={resetBusy}
                      className="w-full py-2.5 px-4 bg-[#3B4FBF] hover:bg-[#2d3fa6] text-white text-sm font-semibold rounded-md btn-tactile disabled:opacity-60"
                    >
                      {resetBusy ? "Sending Email OTP" : "Send 6-Digit Email OTP"}
                    </button>
                  </form>
                ) : (
                  <form onSubmit={handleVerifyEmailReset} className="mt-4 space-y-3.5">
                    {emailInfo && (
                      <div className="p-3 rounded-md bg-[#F6F8FA] border border-[#99A637] text-xs font-medium text-[#010440]">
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
                        className="w-full px-3.5 py-2 text-sm font-mono tracking-widest border border-slate-200 rounded-md bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
                      />
                    </div>
                    <div>
                      <label className="block text-xs font-semibold text-[#010440] mb-1">
                        New Password
                      </label>
                      <input
                        type="password"
                        required
                        minLength={8}
                        value={newPassword}
                        onChange={(e) => setNewPassword(e.target.value)}
                        className="w-full px-3.5 py-2 text-sm border border-slate-200 rounded-md bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
                      />
                    </div>
                    <div>
                      <label className="block text-xs font-semibold text-[#010440] mb-1">
                        Confirm Password
                      </label>
                      <input
                        type="password"
                        required
                        minLength={8}
                        value={confirmPassword}
                        onChange={(e) => setConfirmPassword(e.target.value)}
                        className="w-full px-3.5 py-2 text-sm border border-slate-200 rounded-md bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
                      />
                    </div>
                    <div className="flex gap-2">
                      <button
                        type="button"
                        onClick={() => {
                          setEmailStep("request");
                          setResetError(null);
                        }}
                        className="px-4 py-2.5 rounded-md border border-slate-200 bg-white hover:bg-[#F6F8FA] text-xs font-semibold text-[#010440] btn-tactile"
                      >
                        Change Email
                      </button>
                      <button
                        type="submit"
                        disabled={resetBusy}
                        className="flex-1 py-2.5 px-4 bg-[#3B4FBF] hover:bg-[#2d3fa6] text-white text-sm font-semibold rounded-md btn-tactile disabled:opacity-60"
                      >
                        {resetBusy ? "Resetting" : "Verify & Update Password"}
                      </button>
                    </div>
                  </form>
                )
              ) : phoneStep === "lookup" ? (
                <form onSubmit={handleStartPhoneOtp} className="mt-4 space-y-4">
                  <div>
                    <label className="block text-xs font-semibold text-[#010440] mb-1.5">
                      Registered 10-Digit Mobile Number
                    </label>
                    <input
                      type="tel"
                      required
                      value={phoneInput}
                      onChange={(e) => setPhoneInput(e.target.value)}
                      placeholder="10-digit mobile number"
                      className="w-full px-3.5 py-2.5 text-sm border border-slate-200 rounded-md bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
                    />
                  </div>
                  <button
                    type="submit"
                    disabled={resetBusy}
                    className="w-full py-2.5 px-4 bg-[#3B4FBF] hover:bg-[#2d3fa6] text-white text-sm font-semibold rounded-md btn-tactile disabled:opacity-60"
                  >
                    {resetBusy ? "Verifying Mobile" : "Send Mobile SMS OTP"}
                  </button>
                </form>
              ) : (
                <form onSubmit={handleVerifyPhoneReset} className="mt-4 space-y-3.5">
                  {phoneInfo && (
                    <div className="p-3 rounded-md bg-[#F6F8FA] border border-[#99A637] text-xs font-medium text-[#010440]">
                      {phoneInfo}
                    </div>
                  )}
                  <div>
                    <label className="block text-xs font-semibold text-[#010440] mb-1">
                      Mobile SMS OTP Code
                    </label>
                    <input
                      type="text"
                      required
                      maxLength={6}
                      value={phoneOtp}
                      onChange={(e) => setPhoneOtp(e.target.value)}
                      placeholder="6-digit SMS code"
                      className="w-full px-3.5 py-2 text-sm font-mono tracking-widest border border-slate-200 rounded-md bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
                    />
                  </div>
                  <div>
                    <label className="block text-xs font-semibold text-[#010440] mb-1">
                      New Password
                    </label>
                    <input
                      type="password"
                      required
                      minLength={8}
                      value={newPassword}
                      onChange={(e) => setNewPassword(e.target.value)}
                      className="w-full px-3.5 py-2 text-sm border border-slate-200 rounded-md bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
                    />
                  </div>
                  <div>
                    <label className="block text-xs font-semibold text-[#010440] mb-1">
                      Confirm Password
                    </label>
                    <input
                      type="password"
                      required
                      minLength={8}
                      value={confirmPassword}
                      onChange={(e) => setConfirmPassword(e.target.value)}
                      className="w-full px-3.5 py-2 text-sm border border-slate-200 rounded-md bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
                    />
                  </div>
                  <div className="flex gap-2">
                    <button
                      type="button"
                      onClick={() => {
                        clearFirebaseRecaptcha();
                        setPhoneConfirm(null);
                        setPhoneStep("lookup");
                        setResetError(null);
                      }}
                      className="px-4 py-2.5 rounded-md border border-slate-200 bg-white hover:bg-[#F6F8FA] text-xs font-semibold text-[#010440] btn-tactile"
                    >
                      Change Mobile
                    </button>
                    <button
                      type="submit"
                      disabled={resetBusy}
                      className="flex-1 py-2.5 px-4 bg-[#3B4FBF] hover:bg-[#2d3fa6] text-white text-sm font-semibold rounded-md btn-tactile disabled:opacity-60"
                    >
                      {resetBusy ? "Verifying" : "Verify & Reset Password"}
                    </button>
                  </div>
                </form>
              )}
            </>
          )}

          <div className="mt-5 pt-3 border-t border-slate-200/70 text-[11px] text-slate-500 text-center space-y-1.5">
            <div>Member Access Only — accounts must be added &amp; activated by Super Admin.</div>
            <div className="flex items-center justify-center gap-3 text-[11px] font-medium">
              <Link href="/privacy-policy" className="text-[#3B4FBF] hover:underline">
                Privacy Policy
              </Link>
              <span className="text-slate-300">·</span>
              <Link href="/terms-of-service" className="text-[#3B4FBF] hover:underline">
                Terms of Service
              </Link>
            </div>
          </div>
        </div>
      </div>
    </div>
  );
}
