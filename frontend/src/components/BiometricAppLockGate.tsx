"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { Fingerprint, LogOut, ShieldCheck } from "lucide-react";
import { apiRequest, clearAuthSession, getStoredUser } from "@/lib/api";
import {
  checkNativeBiometricAvailability,
  getNativeBiometricPlugin,
  isMobileBiometricLockEnabled,
  isMobileBiometricUnlockedForSession,
  markMobileBiometricUnlockedForSession,
  promptNativeBiometricUnlock,
  setMobileBiometricLockEnabled,
} from "@/lib/nativeBiometric";

const OFFER_BIO_LOCK_KEY = "pcp_offer_bio_lock";

export function BiometricAppLockGate({ children }: { children: React.ReactNode }) {
  const [locked, setLocked] = useState(false);
  const [unlocking, setUnlocking] = useState(false);
  const [signingOut, setSigningOut] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [offerPrompt, setOfferPrompt] = useState<{ userId: number; label: string } | null>(null);
  const [offerBusy, setOfferBusy] = useState(false);
  const [offerError, setOfferError] = useState<string | null>(null);
  const promptingRef = useRef(false);
  const promptedOnceRef = useRef(false);

  const attemptUnlock = useCallback(async () => {
    if (promptingRef.current) return;
    promptingRef.current = true;
    setUnlocking(true);
    setError(null);
    try {
      const ok = await promptNativeBiometricUnlock("Confirm your identity to open PCP Academic Ops");
      if (ok) {
        const currentUser = getStoredUser();
        if (currentUser) {
          markMobileBiometricUnlockedForSession(currentUser.id);
        }
        setLocked(false);
      } else {
        setError("Biometric unlock is unavailable on this device.");
      }
    } catch {
      setError("Verification cancelled or failed. Tap Unlock to try again.");
    } finally {
      promptingRef.current = false;
      setUnlocking(false);
    }
  }, []);

  const handleSignOutFallback = useCallback(async () => {
    setSigningOut(true);
    try {
      await apiRequest("/auth/logout", {
        method: "POST",
        skipAuthRedirect: true,
        timeoutMs: 3000,
      });
    } catch {
      // ignore network errors on forced sign out
    } finally {
      clearAuthSession();
      setSigningOut(false);
      setLocked(false);
      if (typeof window !== "undefined") {
        window.location.replace("/login");
      }
    }
  }, []);

  useEffect(() => {
    const plugin = getNativeBiometricPlugin();
    if (!plugin) return;

    let cancelled = false;

    const shouldLockNow = (): boolean => {
      if (typeof window === "undefined") return false;
      if (window.location.pathname.startsWith("/login")) return false;
      const user = getStoredUser();
      if (!user) return false;
      if (!isMobileBiometricLockEnabled(user.id)) return false;
      // Only prompt once per login/app session — never re-lock on page/tab switches.
      return !isMobileBiometricUnlockedForSession(user.id);
    };

    if (shouldLockNow() && !promptedOnceRef.current) {
      promptedOnceRef.current = true;
      void Promise.resolve().then(() => {
        if (cancelled) return;
        setLocked(true);
        void attemptUnlock();
      });
    } else if (
      typeof window !== "undefined" &&
      !window.location.pathname.startsWith("/login")
    ) {
      try {
        if (window.sessionStorage.getItem(OFFER_BIO_LOCK_KEY) === "1") {
          const user = getStoredUser();
          if (user && !isMobileBiometricLockEnabled(user.id)) {
            void checkNativeBiometricAvailability().then((status) => {
              if (!cancelled && status.available) {
                setOfferPrompt({ userId: user.id, label: status.label });
              } else {
                try {
                  window.sessionStorage.removeItem(OFFER_BIO_LOCK_KEY);
                } catch {
                  // ignore storage errors
                }
              }
            });
          } else {
            window.sessionStorage.removeItem(OFFER_BIO_LOCK_KEY);
          }
        }
      } catch {
        // ignore storage errors
      }
    }

    return () => {
      cancelled = true;
    };
  }, [attemptUnlock]);

  const dismissOffer = useCallback(() => {
    try {
      window.sessionStorage.removeItem(OFFER_BIO_LOCK_KEY);
    } catch {
      // ignore storage errors
    }
    setOfferError(null);
    setOfferPrompt(null);
  }, []);

  const handleEnableFromOffer = useCallback(async () => {
    if (!offerPrompt) return;
    setOfferBusy(true);
    setOfferError(null);
    try {
      const ok = await promptNativeBiometricUnlock(
        `Confirm ${offerPrompt.label} to lock PCP Academic Ops`
      );
      if (ok) {
        setMobileBiometricLockEnabled(true, offerPrompt.userId);
        // Mark current login session unlocked so navigating to other pages/tabs won't re-prompt.
        markMobileBiometricUnlockedForSession(offerPrompt.userId);
        dismissOffer();
      } else {
        setOfferError("Biometric unlock is unavailable on this device.");
      }
    } catch {
      setOfferError("Verification cancelled or failed. You can also enable App Lock later in Profile.");
    } finally {
      setOfferBusy(false);
    }
  }, [offerPrompt, dismissOffer]);

  return (
    <>
      <div
        aria-hidden={locked ? true : undefined}
        inert={locked || undefined}
      >
        {children}
      </div>
      {offerPrompt && !locked && (
        <div
          role="dialog"
          aria-modal="true"
          aria-label="Enable fingerprint app lock"
          className="fixed inset-0 z-[9998] bg-[#010440]/25 backdrop-blur-[2px] flex items-end sm:items-center justify-center p-4"
        >
          <div className="max-w-sm w-full bg-white border-[0.5px] border-[#CCD3D9]/80 rounded-2xl p-5 shadow-[0_12px_36px_rgba(1,4,64,0.08)] space-y-4">
            <div className="flex items-start gap-3">
              <div className="w-11 h-11 rounded-xl bg-[#3B4FBF]/[0.09] border border-[#3B4FBF]/20 flex items-center justify-center shrink-0">
                <Fingerprint className="w-5 h-5 text-[#3B4FBF]" strokeWidth={1.75} />
              </div>
              <div className="min-w-0">
                <h2 className="text-base font-bold text-[#010440] tracking-tight">
                  Protect with {offerPrompt.label}
                </h2>
                <p className="text-xs text-slate-700 mt-1 leading-relaxed">
                  Stay signed in on this phone and unlock quickly using your{" "}
                  {offerPrompt.label.toLowerCase()} or device PIN whenever you reopen the app.
                </p>
              </div>
            </div>
            {offerError && (
              <div className="p-2.5 rounded-lg bg-rose-50 border border-rose-200 text-xs text-rose-700">
                {offerError}
              </div>
            )}
            <div className="flex items-center gap-2.5">
              <button
                type="button"
                disabled={offerBusy}
                onClick={dismissOffer}
                className="flex-1 py-2.5 px-3 rounded-xl bg-[#F6F8FA] hover:bg-[#F1F4F7] text-slate-700 border-[0.5px] border-[#CCD3D9]/80 text-xs font-semibold btn-tactile disabled:opacity-60"
              >
                Not Now
              </button>
              <button
                type="button"
                disabled={offerBusy}
                onClick={() => void handleEnableFromOffer()}
                className="flex-1 py-2.5 px-3 rounded-xl bg-[#3B4FBF] hover:bg-[#010440] text-white border-0 text-xs font-semibold btn-tactile disabled:opacity-60"
              >
                {offerBusy ? "Verifying..." : "Turn On Lock"}
              </button>
            </div>
          </div>
        </div>
      )}
      {locked && (
        <div
          role="dialog"
          aria-modal="true"
          aria-label="App biometric lock"
          className="fixed inset-0 z-[9999] bg-[#F6F8FA] text-[#010440] flex flex-col items-center justify-center p-5"
        >
          <div className="max-w-xs w-full bg-white border-[0.5px] border-[#CCD3D9]/80 rounded-2xl p-6 shadow-[0_12px_36px_rgba(1,4,64,0.06)] text-center space-y-5">
            <div className="mx-auto w-14 h-14 rounded-2xl bg-[#3B4FBF]/[0.09] border border-[#3B4FBF]/20 flex items-center justify-center">
              <ShieldCheck className="w-7 h-7 text-[#3B4FBF]" strokeWidth={1.7} />
            </div>
            <div>
              <h2 className="text-lg font-bold tracking-tight text-[#010440]">App Locked</h2>
              <p className="text-xs text-slate-600 mt-1 leading-relaxed">
                Verify your fingerprint, face unlock, or device PIN to continue.
              </p>
            </div>
            {error && (
              <div className="p-2.5 rounded-lg bg-rose-50 border border-rose-200 text-xs text-rose-700">
                {error}
              </div>
            )}
            <button
              type="button"
              disabled={unlocking || signingOut}
              onClick={() => void attemptUnlock()}
              className="w-full inline-flex items-center justify-center gap-2 py-3 px-4 rounded-xl bg-[#3B4FBF] hover:bg-[#010440] text-white text-sm font-semibold border-0 btn-tactile disabled:opacity-60"
            >
              <Fingerprint className="w-5 h-5" />
              {unlocking ? "Verifying..." : "Unlock with Biometric"}
            </button>
            <button
              type="button"
              disabled={signingOut}
              onClick={() => void handleSignOutFallback()}
              className="inline-flex items-center justify-center gap-1.5 text-xs font-medium text-slate-600 hover:text-[#010440] bg-transparent border-0 disabled:opacity-60"
            >
              <LogOut className="w-3.5 h-3.5" />
              {signingOut ? "Signing out..." : "Sign out & use password"}
            </button>
          </div>
        </div>
      )}
    </>
  );
}
