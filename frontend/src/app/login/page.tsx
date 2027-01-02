"use client";

import { useEffect, useRef, useState, useSyncExternalStore } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import {
  ArrowLeft,
  CalendarRange,
  CheckCircle2,
  ClipboardCheck,
  Eye,
  EyeOff,
  Fingerprint,
  KeyRound,
  LogIn,
  Phone,
  ShieldCheck,
} from "lucide-react";
import type { ConfirmationResult } from "firebase/auth";
import {
  ApiError,
  apiRequest,
  clearAuthSession,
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
import { executeCaptchaToken, loadCaptchaScript } from "@/lib/recaptcha";
import { defaultRouteForUser } from "@/lib/useAuthGuard";
import {
  isCapacitorNativeApp,
  markMobileBiometricUnlockedForSession,
} from "@/lib/nativeBiometric";
import {
  authenticateWithPasskey,
  isWebAuthnCancelError,
  isWebAuthnSupported,
} from "@/lib/webauthn";
import type { AuthUser, FirebasePublicConfig, SupportCaptchaPublicConfig } from "@/lib/types";

const noopSubscribe = () => () => {};

function normalizeIndiaPhone(raw: string): string {
  const digits = raw.replace(/\D+/g, "");
  if (digits.length === 10) return `+91${digits}`;
  if (digits.length === 11 && digits.startsWith("0")) return `+91${digits.slice(1)}`;
  if (digits.length > 10 && digits.startsWith("91")) return `+${digits}`;
  if (raw.trim().startsWith("+")) return `+${digits}`;
  return `+${digits}`;
}

function sanitizePhoneInput(raw: string): string {
  return raw.replace(/[^\d+\s-]/g, "");
}

function PortalCrest({ size = "md" }: { size?: "sm" | "md" }) {
  const dim = size === "sm" ? "w-7 h-7" : "w-9 h-9";
  const iconDim = size === "sm" ? "w-4 h-4" : "w-5 h-5";

  return (
    <span
      className={`${dim} rounded-xl bg-[#010440] text-[#99A637] inline-flex items-center justify-center shrink-0`}
      aria-hidden="true"
    >
      <ShieldCheck className={iconDim} strokeWidth={1.7} />
    </span>
  );
}

export default function LoginPage() {
  const router = useRouter();
  const [mode, setMode] = useState<"login" | "two_factor" | "forgot">("login");

  // Sign-in state (mobile number only; never pre-fill credentials in production builds)
  const [mobile, setMobile] = useState("");
  const [password, setPassword] = useState("");
  const [showPassword, setShowPassword] = useState(false);
  const [rememberMe, setRememberMe] = useState(true);
  const isNativeApp = useSyncExternalStore(
    noopSubscribe,
    () => isCapacitorNativeApp(),
    () => false
  );
  const hydrated = useSyncExternalStore(
    noopSubscribe,
    () => true,
    () => false
  );
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [loginSuccessMsg, setLoginSuccessMsg] = useState<string | null>(null);
  const [passkeySupported, setPasskeySupported] = useState(false);
  const [passkeyBusy, setPasskeyBusy] = useState(false);
  const [webauthnReady, setWebauthnReady] = useState(true);
  const mobileInputRef = useRef<HTMLInputElement | null>(null);
  const passwordInputRef = useRef<HTMLInputElement | null>(null);

  // Super Admin 2FA Challenge state
  const [twoFactorToken, setTwoFactorToken] = useState("");
  const [twoFactorOtp, setTwoFactorOtp] = useState("");
  const [twoFactorInfo, setTwoFactorInfo] = useState<string | null>(null);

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
  const [captchaCfg, setCaptchaCfg] = useState<SupportCaptchaPublicConfig | null>(null);
  const [turnstileToken, setTurnstileToken] = useState("");
  const turnstileRef = useRef<HTMLDivElement | null>(null);
  const turnstileWidgetIdRef = useRef<string | null>(null);

  useEffect(() => {
    if (
      !captchaCfg?.enabled ||
      !captchaCfg.auth_enabled ||
      captchaCfg.provider !== "turnstile" ||
      (mode !== "login" && !(mode === "forgot" && phoneStep === "lookup"))
    ) {
      return;
    }
    const action = mode === "forgot" ? "phone_lookup" : "login";
    const renderWidget = () => {
      if (!turnstileRef.current || !window.turnstile) return;
      if (turnstileWidgetIdRef.current && window.turnstile.remove) {
        window.turnstile.remove(turnstileWidgetIdRef.current);
      }
      setTurnstileToken("");
      turnstileWidgetIdRef.current = window.turnstile.render(turnstileRef.current, {
        sitekey: captchaCfg.site_key,
        action,
        callback: (tok) => setTurnstileToken(tok),
        "expired-callback": () => setTurnstileToken(""),
      });
    };
    if (window.turnstile) {
      renderWidget();
      return;
    }
    const existing = document.querySelector<HTMLScriptElement>(
      'script[data-pcp-captcha="turnstile"]'
    );
    if (existing) {
      existing.addEventListener("load", renderWidget, { once: true });
      return;
    }
    const script = document.createElement("script");
    script.src = "https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit";
    script.async = true;
    script.defer = true;
    script.dataset.pcpCaptcha = "turnstile";
    script.onload = renderWidget;
    script.onerror = () => {
      setTurnstileToken("");
      setError("Unable to load security verification widget. Please check your connection and reload.");
    };
    document.head.appendChild(script);
  }, [captchaCfg, mode, phoneStep]);

  useEffect(() => {
    const loadClientConfig = () => {
      if (typeof window === "undefined") return;
      void fetchClientConfig()
        .then((cfg) => {
          setPasskeySupported(isWebAuthnSupported());
          // Skip eager Web App Check / reCAPTCHA & gtag injection inside native Capacitor WebView
          // (Firebase initializes lazily only when Phone SMS OTP is actually requested).
          if (!isCapacitorNativeApp()) {
            initFirebaseClient(cfg.firebase);
          }
          if (typeof (cfg as { webauthn_ready?: boolean }).webauthn_ready === "boolean") {
            setWebauthnReady(Boolean((cfg as { webauthn_ready?: boolean }).webauthn_ready));
          }
          if (cfg.support_captcha?.enabled && cfg.support_captcha.auth_enabled) {
            setCaptchaCfg(cfg.support_captcha);
            loadCaptchaScript(cfg.support_captcha);
          }
        })
        .catch(() => {});
    };

    const existing = getStoredUser();
    if (existing) {
      let cancelled = false;
      apiRequest<{ success: boolean; data: { user: AuthUser } }>("/auth/me", {
        skipAuthRedirect: true,
      })
        .then((res) => {
          if (cancelled) return;
          setAuthSession(res.data.user);
          navigateClientHref(defaultRouteForUser(res.data.user), router);
        })
        .catch((err: unknown) => {
          if (!cancelled) {
            const status =
              typeof err === "object" && err !== null && "status" in err
                ? Number((err as { status?: unknown }).status)
                : 0;
            if (status === 401 || status === 403) {
              clearAuthSession();
            }
            loadClientConfig();
          }
        });
      return () => {
        cancelled = true;
      };
    }

    loadClientConfig();
  }, [router]);

  async function doLogin(mobileValue: string, passValue: string) {
    if (submitting || passkeyBusy) return;
    const cleaned = mobileValue.trim();
    const digits = cleaned.replace(/\D+/g, "");
    if (/[a-zA-Z@]/.test(cleaned) || digits.length < 10) {
      setError("Please enter your registered 10-digit mobile number.");
      return;
    }
    if (!passValue) {
      setError("Please enter your password.");
      return;
    }

    setSubmitting(true);
    setError(null);
    setLoginSuccessMsg(null);
    try {
      const captchaToken =
        captchaCfg?.enabled && captchaCfg.auth_enabled
          ? captchaCfg.provider === "turnstile"
            ? turnstileToken
            : await executeCaptchaToken(captchaCfg, "login")
          : "";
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
          identifier: cleaned,
          password: passValue,
          device_name: isNativeApp ? "pcp-mobile-app" : "pcp-web-pwa",
          remember_me: rememberMe,
          ...(captchaToken ? { captcha_token: captchaToken } : {}),
        }),
      });

      if (res.data.requires_2fa && res.data.challenge_token) {
        const debugNote = res.data.debug_otp ? ` (Dev OTP: ${res.data.debug_otp})` : "";
        setTwoFactorToken(res.data.challenge_token);
        setTwoFactorOtp("");
        setTwoFactorInfo(
          `${res.message || "Verification OTP sent to your registered contact."}${debugNote}`
        );
        setMode("two_factor");
        return;
      }

      if (res.data.user) {
        markMobileBiometricUnlockedForSession(res.data.user.id);
        if (isNativeApp) {
          try {
            window.sessionStorage.setItem("pcp_offer_bio_lock", "1");
          } catch {
            // ignore storage errors
          }
        }
        setAuthSession(res.data.user);
        navigateClientHref(defaultRouteForUser(res.data.user), router);
      }
    } catch (err) {
      if (captchaCfg?.provider === "turnstile" && window.turnstile && turnstileWidgetIdRef.current) {
        try {
          window.turnstile.reset?.(turnstileWidgetIdRef.current);
        } catch {
          // ignore reset errors
        }
        setTurnstileToken("");
      }
      if (err instanceof ApiError) {
        setError(err.message);
      } else {
        setError("Unable to reach the portal server right now. Please try again.");
      }
    } finally {
      setSubmitting(false);
    }
  }

  function submitCurrentLogin() {
    const resolvedMobile = mobileInputRef.current ? mobileInputRef.current.value : mobile;
    const resolvedPass = passwordInputRef.current ? passwordInputRef.current.value : password;
    if (resolvedMobile !== mobile) setMobile(sanitizePhoneInput(resolvedMobile));
    if (resolvedPass !== password) setPassword(resolvedPass);
    void doLogin(sanitizePhoneInput(resolvedMobile), resolvedPass);
  }

  async function handlePasskeyLogin() {
    setPasskeyBusy(true);
    setError(null);
    setLoginSuccessMsg(null);
    try {
      const data = await authenticateWithPasskey();
      if (data.requires_2fa && data.challenge_token) {
        const debugNote = data.debug_otp ? ` (Dev OTP: ${data.debug_otp})` : "";
        setTwoFactorToken(data.challenge_token);
        setTwoFactorOtp("");
        setTwoFactorInfo(
          `Verification OTP sent to ${data.masked_email || "your registered email"}.${debugNote}`
        );
        setMode("two_factor");
        return;
      }
      if (!data.user) {
        setError("Passkey sign-in failed. Please sign in with your password.");
        return;
      }
      markMobileBiometricUnlockedForSession(data.user.id);
      setAuthSession(data.user);
      navigateClientHref(defaultRouteForUser(data.user), router);
    } catch (err) {
      if (isWebAuthnCancelError(err)) {
        setError(null);
      } else if (err instanceof ApiError || err instanceof Error) {
        setError(err.message);
      } else {
        setError("Passkey sign-in failed. Please sign in with your password.");
      }
    } finally {
      setPasskeyBusy(false);
    }
  }

  async function verifyTwoFactorOtp() {
    if (submitting) return;
    const code = twoFactorOtp.trim();
    if (!code) {
      setError("Please enter the 6-digit verification code.");
      return;
    }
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
          otp: code,
          device_name: isNativeApp ? "pcp-mobile-app" : "pcp-web-pwa",
          remember_me: rememberMe,
        }),
      });
      markMobileBiometricUnlockedForSession(res.data.user.id);
      if (isNativeApp) {
        try {
          window.sessionStorage.setItem("pcp_offer_bio_lock", "1");
        } catch {
          // ignore storage errors
        }
      }
      setAuthSession(res.data.user);
      navigateClientHref(defaultRouteForUser(res.data.user), router);
    } catch (err) {
      setError(err instanceof Error ? err.message : "Two-factor verification failed.");
    } finally {
      setSubmitting(false);
    }
  }

  async function startPhoneOtpFlow() {
    if (resetBusy) return;
    const cleaned = phoneInput.trim();
    const digits = cleaned.replace(/\D+/g, "");
    if (/[a-zA-Z@]/.test(cleaned) || digits.length < 10) {
      setResetError("Please enter your registered 10-digit mobile number.");
      return;
    }
    setResetBusy(true);
    setResetError(null);
    setPhoneInfo(null);
    try {
      const captchaToken =
        captchaCfg?.enabled && captchaCfg.auth_enabled
          ? captchaCfg.provider === "turnstile"
            ? turnstileToken
            : await executeCaptchaToken(captchaCfg, "phone_lookup")
          : "";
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
        body: JSON.stringify({
          phone: cleaned,
          ...(captchaToken ? { captcha_token: captchaToken } : {}),
        }),
      });

      const targetE164 = normalizeIndiaPhone(cleaned);
      setPhoneE164(targetE164);
      if (!lookup.data.firebase_phone_ready) {
        setResetError(
          "Mobile SMS OTP is not active on server yet — please contact Super Admin."
        );
        return;
      }

      const confirm = await startFirebasePhoneOtp(
        targetE164,
        "firebase-recaptcha-box",
        lookup.data.firebase
      );
      setPhoneConfirm(confirm);
      setPhoneInfo(`If an active account is linked to ${lookup.data.masked_phone}, a mobile SMS OTP has been sent.`);
      setPhoneStep("verify");
    } catch (err) {
      if (captchaCfg?.provider === "turnstile" && window.turnstile && turnstileWidgetIdRef.current) {
        try {
          window.turnstile.reset?.(turnstileWidgetIdRef.current);
        } catch {
          // ignore reset errors
        }
        setTurnstileToken("");
      }
      setResetError(err instanceof Error ? err.message : "Failed to start mobile verification.");
    } finally {
      setResetBusy(false);
    }
  }

  async function verifyPhoneResetFlow() {
    if (resetBusy) return;
    if (!phoneConfirm) {
      setResetError("Please request SMS OTP first.");
      return;
    }
    if (!phoneOtp.trim()) {
      setResetError("Please enter the 6-digit SMS OTP code.");
      return;
    }
    if (newPassword.length < 12) {
      setResetError("Password must be at least 12 characters long.");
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
      setMobile(phoneInput.trim());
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
    <div className="min-h-[100dvh] bg-[var(--surface-canvas)] flex flex-col p-3 sm:p-6 lg:p-8">
      <div id="firebase-recaptcha-box" />

      <div className="flex-1 flex flex-col justify-center">
        <div className="max-w-4xl w-full mx-auto grid md:grid-cols-12 bg-white rounded-2xl border-[0.5px] border-[#CCD3D9]/75 shadow-[0_12px_36px_rgba(1,4,64,0.05)] overflow-hidden">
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
              Timetables, room tracking, daily records, and printable reports in one place.
            </p>
            <div className="mt-8 space-y-3 text-xs text-[#CCD3D9]">
              <div className="flex items-center gap-2.5">
                <CalendarRange className="w-4 h-4 text-[#99A637] shrink-0" strokeWidth={1.6} />
                <span>Timetable Grid &amp; Clash Check</span>
              </div>
              <div className="flex items-center gap-2.5">
                <CheckCircle2 className="w-4 h-4 text-[#4B71BF] shrink-0" strokeWidth={1.6} />
                <span>Live Floor Queue &amp; Duty Credit</span>
              </div>
              <div className="flex items-center gap-2.5">
                <ClipboardCheck className="w-4 h-4 text-[#99A637] shrink-0" strokeWidth={1.6} />
                <span>Daily Record &amp; PDF Reports</span>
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

        <div className="md:col-span-7 px-6 py-8 sm:p-7 lg:p-9">
          {mode === "login" && (
            <>
              <div className="hidden md:flex items-center gap-3 pb-4 mb-4 border-b border-[#CCD3D9]/45">
                <PortalCrest />
                <div className="min-w-0">
                  <div className="text-[15px] sm:text-sm font-bold text-[#010440] leading-tight">
                    PCP Staff Portal
                  </div>
                  <div className="text-xs sm:text-[11px] text-slate-600">
                    Prince Eduhub · Sikar · Faculty &amp; Operations
                  </div>
                </div>
              </div>

              <div>
                <h2 className="text-xl sm:text-xl font-bold text-[#010440]">Sign in to account</h2>
                <p className="text-[13px] sm:text-xs text-slate-600 mt-1">
                  Sign in with your registered 10-digit mobile number and password.
                </p>
              </div>

              {loginSuccessMsg && (
                <div className="mt-4 p-3 rounded-lg bg-[#99A637]/15 border border-[#99A637]/60 text-xs font-medium text-[#010440]">
                  {loginSuccessMsg}
                </div>
              )}

              <div role="form" aria-label="Sign in" className="mt-6 sm:mt-5 space-y-5 sm:space-y-4">
                <div>
                  <label htmlFor="login-mobile" className="block text-[13px] sm:text-xs font-semibold text-[#010440] mb-1.5 sm:mb-1">
                    Registered Mobile Number
                  </label>
                  <div className="relative">
                    <Phone
                      className="w-4 h-4 text-slate-500 absolute left-3.5 sm:left-3 top-1/2 -translate-y-1/2 pointer-events-none"
                      strokeWidth={1.6}
                    />
                    <input
                      ref={mobileInputRef}
                      id="login-mobile"
                      type="tel"
                      inputMode="numeric"
                      autoComplete="tel"
                      maxLength={16}
                      value={mobile}
                      onChange={(e) => setMobile(sanitizePhoneInput(e.target.value))}
                      onKeyDown={(e) => {
                        if (e.key === "Enter") {
                          e.preventDefault();
                          if (hydrated) submitCurrentLogin();
                        }
                      }}
                      required
                      placeholder="Enter 10-digit mobile number"
                      className="w-full pl-10 sm:pl-9 pr-3.5 sm:pr-3 py-3 sm:py-2.5 text-base sm:text-sm border-[0.5px] border-[#CCD3D9]/80 rounded-xl bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
                    />
                  </div>
                </div>

                <div>
                  <div className="flex items-center justify-between mb-1.5 sm:mb-1">
                    <label htmlFor="login-password" className="block text-[13px] sm:text-xs font-semibold text-[#010440]">
                      Password
                    </label>
                    <button
                      type="button"
                      onClick={() => {
                        setMode("forgot");
                        setPhoneStep("lookup");
                        setPhoneInput((prev) => prev || mobile);
                        setResetError(null);
                      }}
                      className="text-[13px] sm:text-xs font-medium text-[#3B4FBF] hover:underline"
                    >
                      Forgot Password?
                    </button>
                  </div>
                  <div className="relative">
                    <input
                      ref={passwordInputRef}
                      id="login-password"
                      type={showPassword ? "text" : "password"}
                      autoComplete="current-password"
                      value={password}
                      onChange={(e) => setPassword(e.target.value)}
                      onKeyDown={(e) => {
                        if (e.key === "Enter") {
                          e.preventDefault();
                          if (hydrated) submitCurrentLogin();
                        }
                      }}
                      required
                      className="w-full px-3.5 sm:px-3 py-3 sm:py-2.5 pr-11 sm:pr-10 text-base sm:text-sm border-[0.5px] border-[#CCD3D9]/80 rounded-xl bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
                    />
                    <button
                      type="button"
                      onClick={() => setShowPassword((prev) => !prev)}
                      aria-label={showPassword ? "Hide password" : "Show password"}
                      className="absolute right-2.5 top-1/2 -translate-y-1/2 p-1.5 sm:p-1 text-slate-500 hover:text-[#3B4FBF]"
                    >
                      {showPassword ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                    </button>
                  </div>
                </div>

                {captchaCfg?.enabled && captchaCfg.auth_enabled && captchaCfg.provider === "turnstile" && (
                  <div ref={turnstileRef} className="flex justify-center" />
                )}

                {error && (
                  <div role="alert" className="p-3 sm:p-2.5 rounded-xl bg-rose-50 border-[0.5px] border-rose-200 text-xs font-medium text-rose-700">
                    {error}
                  </div>
                )}

                <label
                  htmlFor="login-remember-me"
                  className="flex items-start gap-2.5 cursor-pointer select-none pt-0.5"
                >
                  <input
                    id="login-remember-me"
                    type="checkbox"
                    checked={rememberMe}
                    onChange={(e) => setRememberMe(e.target.checked)}
                    className="mt-0.5 w-4 h-4 rounded border-[#CCD3D9] text-[#3B4FBF] accent-[#3B4FBF] shrink-0"
                  />
                  <span className="text-xs text-slate-700 leading-snug">
                    <span className="font-semibold text-[#010440]">
                      Keep me signed in on this device
                    </span>
                    <span className="block text-[11px] text-slate-600 mt-0.5">
                      For Teacher &amp; Floor staff — sign in once and protect access with Fingerprint / Face App Lock.
                    </span>
                  </span>
                </label>

                <button
                  type="button"
                  disabled={!hydrated || submitting || passkeyBusy}
                  onClick={() => submitCurrentLogin()}
                  className="w-full inline-flex items-center justify-center gap-2 py-3 sm:py-2.5 px-4 bg-[#3B4FBF] hover:bg-[#010440] text-white border-0 text-[15px] sm:text-sm font-semibold rounded-xl btn-tactile disabled:opacity-60"
                >
                  <LogIn className="w-4 h-4" strokeWidth={1.6} />
                  {submitting ? "Signing in" : "Sign In"}
                </button>

                {!isNativeApp && passkeySupported && webauthnReady && (
                  <>
                    <div className="relative py-1">
                      <div className="absolute inset-0 flex items-center" aria-hidden="true">
                        <div className="w-full border-t border-[#CCD3D9]/55" />
                      </div>
                      <div className="relative flex justify-center">
                        <span className="bg-white px-2.5 text-[10px] font-medium uppercase tracking-wider text-slate-500">
                          Or
                        </span>
                      </div>
                    </div>

                    <button
                      type="button"
                      disabled={submitting || passkeyBusy}
                      onClick={() => void handlePasskeyLogin()}
                      className="w-full inline-flex items-center justify-center gap-2 py-3 sm:py-2.5 px-4 bg-[#F6F8FA] hover:bg-[#3B4FBF]/[0.06] text-[#010440] border-[0.5px] border-[#CCD3D9]/80 hover:border-[#3B4FBF]/40 text-sm font-medium rounded-xl btn-tactile disabled:opacity-60"
                    >
                      <Fingerprint className="w-4 h-4 text-[#3B4FBF]" strokeWidth={1.7} />
                      {passkeyBusy ? "Waiting for fingerprint / Face ID..." : "Sign in with Fingerprint / Passkey"}
                    </button>
                  </>
                )}
              </div>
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
              <div role="form" aria-label="Two-factor verification" className="mt-4 space-y-3.5">
                {twoFactorInfo && (
                  <div className="p-3 rounded-md bg-[#F6F8FA] border border-[#99A637] text-xs font-medium text-[#010440]">
                    {twoFactorInfo}
                  </div>
                )}
                {error && (
                  <div role="alert" className="p-3 rounded-md bg-rose-50 border border-rose-200 text-xs font-medium text-rose-700">
                    {error}
                  </div>
                )}
                <div>
                  <label htmlFor="login-2fa-otp" className="block text-xs font-semibold text-[#010440] mb-1">
                    6-Digit Verification Code
                  </label>
                  <input
                    id="login-2fa-otp"
                    type="text"
                    inputMode="numeric"
                    autoComplete="one-time-code"
                    required
                    maxLength={6}
                    value={twoFactorOtp}
                    onChange={(e) => setTwoFactorOtp(e.target.value)}
                    onKeyDown={(e) => {
                      if (e.key === "Enter") {
                        e.preventDefault();
                        if (hydrated) void verifyTwoFactorOtp();
                      }
                    }}
                    placeholder="Enter 6-digit code"
                    className="w-full px-3.5 py-2 text-sm font-mono tracking-widest border border-slate-200 rounded-md bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
                  />
                </div>
                <button
                  type="button"
                  disabled={!hydrated || submitting}
                  onClick={() => void verifyTwoFactorOtp()}
                  className="w-full py-2.5 px-4 bg-[#3B4FBF] hover:bg-[#010440] text-white text-sm font-semibold rounded-md btn-tactile disabled:opacity-60"
                >
                  {submitting ? "Verifying..." : "Verify & Continue"}
                </button>
              </div>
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
                    clearFirebaseRecaptcha();
                    setPhoneConfirm(null);
                    setPhoneStep("lookup");
                    setMode("login");
                    setResetError(null);
                  }}
                  className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white hover:bg-[#F6F8FA] text-xs font-semibold text-[#010440] btn-tactile"
                >
                  <ArrowLeft className="w-3.5 h-3.5" />
                  Back to Login
                </button>
              </div>
              <p className="text-xs text-slate-600 mt-1">
                Verify your registered 10-digit mobile number with SMS OTP to set a new password.
              </p>

              {resetError && (
                <div role="alert" className="mt-4 p-3 rounded-md bg-rose-50 border border-rose-200 text-xs font-medium text-rose-700">
                  {resetError}
                </div>
              )}

              {phoneStep === "lookup" ? (
                <div role="form" aria-label="Request password reset OTP" className="mt-4 space-y-4">
                  <div>
                    <label htmlFor="forgot-mobile" className="block text-xs font-semibold text-[#010440] mb-1.5">
                      Registered 10-Digit Mobile Number
                    </label>
                    <div className="relative">
                      <Phone
                        className="w-4 h-4 text-slate-500 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none"
                        strokeWidth={1.6}
                      />
                      <input
                        id="forgot-mobile"
                        type="tel"
                        inputMode="numeric"
                        autoComplete="tel"
                        maxLength={16}
                        required
                        value={phoneInput}
                        onChange={(e) => setPhoneInput(sanitizePhoneInput(e.target.value))}
                        onKeyDown={(e) => {
                          if (e.key === "Enter") {
                            e.preventDefault();
                            if (hydrated) void startPhoneOtpFlow();
                          }
                        }}
                        placeholder="10-digit mobile number"
                        className="w-full pl-9 pr-3.5 py-2.5 text-sm border border-slate-200 rounded-md bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
                      />
                    </div>
                  </div>
                  {captchaCfg?.enabled && captchaCfg.auth_enabled && captchaCfg.provider === "turnstile" && (
                    <div ref={turnstileRef} className="flex justify-center" />
                  )}
                  <button
                    type="button"
                    disabled={!hydrated || resetBusy}
                    onClick={() => void startPhoneOtpFlow()}
                    className="w-full py-2.5 px-4 bg-[#3B4FBF] hover:bg-[#2d3fa6] text-white text-sm font-semibold rounded-md btn-tactile disabled:opacity-60"
                  >
                    {resetBusy ? "Verifying Mobile" : "Send Mobile SMS OTP"}
                  </button>
                </div>
              ) : (
                <div role="form" aria-label="Verify OTP and reset password" className="mt-4 space-y-3.5">
                  {phoneInfo && (
                    <div className="p-3 rounded-md bg-[#F6F8FA] border border-[#99A637] text-xs font-medium text-[#010440]">
                      {phoneInfo}
                    </div>
                  )}
                  <div>
                    <label htmlFor="forgot-sms-otp" className="block text-xs font-semibold text-[#010440] mb-1">
                      Mobile SMS OTP Code
                    </label>
                    <input
                      id="forgot-sms-otp"
                      type="text"
                      inputMode="numeric"
                      autoComplete="one-time-code"
                      required
                      maxLength={6}
                      value={phoneOtp}
                      onChange={(e) => setPhoneOtp(e.target.value)}
                      placeholder="6-digit SMS code"
                      className="w-full px-3.5 py-2 text-sm font-mono tracking-widest border border-slate-200 rounded-md bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
                    />
                  </div>
                  <div>
                    <label htmlFor="forgot-new-password" className="block text-xs font-semibold text-[#010440] mb-1">
                      New Password (min 12 chars)
                    </label>
                    <input
                      id="forgot-new-password"
                      type="password"
                      autoComplete="new-password"
                      required
                      minLength={12}
                      value={newPassword}
                      onChange={(e) => setNewPassword(e.target.value)}
                      className="w-full px-3.5 py-2 text-sm border border-slate-200 rounded-md bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
                    />
                  </div>
                  <div>
                    <label htmlFor="forgot-confirm-password" className="block text-xs font-semibold text-[#010440] mb-1">
                      Confirm Password
                    </label>
                    <input
                      id="forgot-confirm-password"
                      type="password"
                      autoComplete="new-password"
                      required
                      minLength={12}
                      value={confirmPassword}
                      onChange={(e) => setConfirmPassword(e.target.value)}
                      onKeyDown={(e) => {
                        if (e.key === "Enter") {
                          e.preventDefault();
                          if (hydrated) void verifyPhoneResetFlow();
                        }
                      }}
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
                      type="button"
                      disabled={!hydrated || resetBusy}
                      onClick={() => void verifyPhoneResetFlow()}
                      className="flex-1 py-2.5 px-4 bg-[#3B4FBF] hover:bg-[#2d3fa6] text-white text-sm font-semibold rounded-md btn-tactile disabled:opacity-60"
                    >
                      {resetBusy ? "Verifying" : "Verify & Reset Password"}
                    </button>
                  </div>
                </div>
              )}
            </>
          )}

        </div>
      </div>
      </div>

      <footer className="pt-4 pb-1 sm:pt-5 text-center">
        <div className="flex flex-wrap items-center justify-center gap-x-2.5 sm:gap-x-3 gap-y-1.5 text-[11px] font-medium text-slate-600">
          <Link href="/privacy-policy" prefetch={false} className="text-[#3B4FBF] hover:underline whitespace-nowrap">
            Privacy Policy
          </Link>
          <span className="text-slate-500" aria-hidden="true">·</span>
          <Link href="/terms-of-service" prefetch={false} className="text-[#3B4FBF] hover:underline whitespace-nowrap">
            Terms of Service
          </Link>
          <span className="text-slate-500" aria-hidden="true">·</span>
          <Link href="/support" prefetch={false} className="text-[#3B4FBF] hover:underline whitespace-nowrap">
            Support
          </Link>
          <span className="text-slate-500" aria-hidden="true">·</span>
          <Link href="/delete-account" prefetch={false} className="text-[#3B4FBF] hover:underline whitespace-nowrap">
            Delete Account
          </Link>
        </div>
      </footer>
    </div>
  );
}
