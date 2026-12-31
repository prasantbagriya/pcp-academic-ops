"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { Fingerprint, LogOut, ShieldCheck } from "lucide-react";
import { apiRequest, clearAuthSession, getStoredUser } from "@/lib/api";
import {
  getCapacitorAppPlugin,
  getNativeBiometricPlugin,
  isMobileBiometricLockEnabled,
  promptNativeBiometricUnlock,
  type CapacitorListenerHandle,
} from "@/lib/nativeBiometric";

const RELOCK_BACKGROUND_MS = 15_000;

export function BiometricAppLockGate({ children }: { children: React.ReactNode }) {
  const [locked, setLocked] = useState(false);
  const [unlocking, setUnlocking] = useState(false);
  const [signingOut, setSigningOut] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const backgroundedAtRef = useRef<number | null>(null);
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
        backgroundedAtRef.current = null;
        setLocked(false);
      } else {
        setError("Biometric unlock is unavailable on this device.");
      }
    } catch {
      setError("Verification cancelled or failed. Tap Unlock to try again.");
    } finally {
      backgroundedAtRef.current = null;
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

    const shouldLockNow = (): boolean => {
      if (typeof window === "undefined") return false;
      if (window.location.pathname.startsWith("/login")) return false;
      const user = getStoredUser();
      if (!user) return false;
      return isMobileBiometricLockEnabled(user.id);
    };

    if (shouldLockNow() && !promptedOnceRef.current) {
      promptedOnceRef.current = true;
      setLocked(true);
      void attemptUnlock();
    }

    const handleBackground = () => {
      if (promptingRef.current) return;
      backgroundedAtRef.current = Date.now();
    };

    const handleForeground = () => {
      if (promptingRef.current) {
        backgroundedAtRef.current = null;
        return;
      }
      const hiddenAt = backgroundedAtRef.current;
      backgroundedAtRef.current = null;
      if (hiddenAt && Date.now() - hiddenAt >= RELOCK_BACKGROUND_MS && shouldLockNow()) {
        setLocked(true);
        void attemptUnlock();
      }
    };

    const onVisibility = () => {
      if (document.visibilityState === "hidden") {
        handleBackground();
      } else {
        handleForeground();
      }
    };

    document.addEventListener("visibilitychange", onVisibility);

    let cancelled = false;
    let removeCapListener: (() => void) | null = null;
    try {
      const capApp = getCapacitorAppPlugin();
      if (typeof capApp?.addListener === "function") {
        // Capacitor's injected window.Capacitor.Plugins.App.addListener returns
        // { remove } synchronously (unlike the Promise-wrapped @capacitor/app import).
        const attachCleanup = (handle: CapacitorListenerHandle | null | undefined) => {
          if (!handle || typeof handle.remove !== "function") return;
          const cleanup = () => {
            try {
              void Promise.resolve(handle.remove()).catch(() => {});
            } catch {
              // ignore bridge teardown errors
            }
          };
          if (cancelled) {
            cleanup();
          } else {
            removeCapListener = cleanup;
          }
        };
        const handleOrPromise = capApp.addListener("appStateChange", (state) => {
          if (!state?.isActive) {
            handleBackground();
          } else {
            handleForeground();
          }
        });
        if (
          handleOrPromise &&
          typeof (handleOrPromise as Promise<CapacitorListenerHandle>).then === "function"
        ) {
          void (handleOrPromise as Promise<CapacitorListenerHandle>)
            .then(attachCleanup)
            .catch(() => {});
        } else {
          attachCleanup(handleOrPromise as CapacitorListenerHandle);
        }
      }
    } catch {
      // Never let a native bridge listener error crash the root layout
    }

    return () => {
      cancelled = true;
      document.removeEventListener("visibilitychange", onVisibility);
      removeCapListener?.();
    };
  }, [attemptUnlock]);

  return (
    <>
      <div
        aria-hidden={locked ? true : undefined}
        inert={locked || undefined}
      >
        {children}
      </div>
      {locked && (
        <div
          role="dialog"
          aria-modal="true"
          aria-label="App biometric lock"
          className="fixed inset-0 z-[9999] bg-[#010440] text-white flex flex-col items-center justify-center p-6"
        >
          <div className="max-w-xs w-full text-center space-y-5">
            <div className="mx-auto w-16 h-16 rounded-2xl bg-white/10 border border-white/20 flex items-center justify-center">
              <ShieldCheck className="w-8 h-8 text-[#99A637]" strokeWidth={1.7} />
            </div>
            <div>
              <h2 className="text-xl font-bold tracking-tight">PCP Academic Ops</h2>
              <p className="text-xs text-[#CCD3D9] mt-1">
                Verify your fingerprint, face, or device PIN to unlock.
              </p>
            </div>
            {error && (
              <div className="p-2.5 rounded-md bg-rose-500/20 border border-rose-300/40 text-xs text-rose-100">
                {error}
              </div>
            )}
            <button
              type="button"
              disabled={unlocking || signingOut}
              onClick={() => void attemptUnlock()}
              className="w-full inline-flex items-center justify-center gap-2 py-3 px-4 rounded-lg bg-[#99A637] hover:bg-[#8a962f] text-[#010440] text-sm font-bold border-0 disabled:opacity-60"
            >
              <Fingerprint className="w-5 h-5" />
              {unlocking ? "Verifying..." : "Unlock with Biometric"}
            </button>
            <button
              type="button"
              disabled={signingOut}
              onClick={() => void handleSignOutFallback()}
              className="inline-flex items-center justify-center gap-1.5 text-xs font-medium text-[#CCD3D9] hover:text-white bg-transparent border-0 disabled:opacity-60"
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
