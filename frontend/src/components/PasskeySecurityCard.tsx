"use client";

import { useEffect, useState } from "react";
import { CheckCircle2, Fingerprint, Plus, ShieldCheck, Smartphone, Trash2 } from "lucide-react";
import { ConfirmActionModal } from "@/components/ConfirmActionModal";
import { ApiError } from "@/lib/api";
import {
  checkNativeBiometricAvailability,
  isMobileBiometricLockEnabled,
  markMobileBiometricUnlockedForSession,
  promptNativeBiometricUnlock,
  setMobileBiometricLockEnabled,
} from "@/lib/nativeBiometric";
import {
  detectDefaultDeviceName,
  isPlatformAuthenticatorAvailable,
  isWebAuthnCancelError,
  isWebAuthnSupported,
  listPasskeys,
  registerPasskey,
  removePasskey,
  type PasskeyItem,
} from "@/lib/webauthn";
import type { AuthUser } from "@/lib/types";

function formatPasskeyDate(iso: string | null): string {
  if (!iso) return "Never used";
  try {
    return new Date(iso).toLocaleString("en-IN", {
      day: "2-digit",
      month: "short",
      year: "numeric",
      hour: "2-digit",
      minute: "2-digit",
    });
  } catch {
    return iso;
  }
}

export function PasskeySecurityCard({ user }: { user: AuthUser }) {
  const [passkeys, setPasskeys] = useState<PasskeyItem[]>([]);
  const [loading, setLoading] = useState(true);
  const [serverEnabled, setServerEnabled] = useState(true);
  const [webAuthnReady, setWebAuthnReady] = useState(false);
  const [platformBio, setPlatformBio] = useState(false);
  const [deviceName, setDeviceName] = useState("");
  const [confirmPassword, setConfirmPassword] = useState("");
  const [loadError, setLoadError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState<{ type: "ok" | "err"; text: string } | null>(null);
  const [pendingDelete, setPendingDelete] = useState<PasskeyItem | null>(null);

  // Mobile Capacitor App Biometric Lock state
  const [nativeBioSupported, setNativeBioSupported] = useState(false);
  const [nativeBioAvailable, setNativeBioAvailable] = useState(false);
  const [nativeBioLabel, setNativeBioLabel] = useState("Biometric Unlock");
  const [nativeBioEnabled, setNativeBioEnabled] = useState(false);
  const [nativeBioBusy, setNativeBioBusy] = useState(false);

  useEffect(() => {
    let cancelled = false;
    void isPlatformAuthenticatorAvailable().then((hasPlatform) => {
      if (cancelled) return;
      setWebAuthnReady(isWebAuthnSupported());
      setDeviceName((prev) => prev || detectDefaultDeviceName());
      setPlatformBio(hasPlatform);
    });
    void listPasskeys()
      .then((data) => {
        if (cancelled) return;
        setServerEnabled(data.enabled);
        setPasskeys(data.passkeys || []);
        setLoadError(null);
      })
      .catch((err) => {
        if (cancelled) return;
        setLoadError(
          err instanceof ApiError || err instanceof Error
            ? err.message
            : "Could not load registered passkeys."
        );
      })
      .finally(() => {
        if (!cancelled) setLoading(false);
      });

    void checkNativeBiometricAvailability().then((status) => {
      if (cancelled) return;
      setNativeBioSupported(status.supported);
      setNativeBioAvailable(status.available);
      setNativeBioLabel(status.label);
      if (status.supported) {
        setNativeBioEnabled(isMobileBiometricLockEnabled(user.id));
      }
    });

    return () => {
      cancelled = true;
    };
  }, [user.id]);

  async function handleAddPasskey(e: React.FormEvent) {
    e.preventDefault();
    if (!confirmPassword) {
      setMsg({ type: "err", text: "Enter your current password to register a new passkey." });
      return;
    }
    setBusy(true);
    setMsg(null);
    try {
      const created = await registerPasskey(deviceName, confirmPassword);
      setPasskeys((prev) => [created, ...prev]);
      setConfirmPassword("");
      setMsg({
        type: "ok",
        text: `Passkey "${created.device_name}" registered. You can now sign in with your fingerprint, Face ID, or device PIN.`,
      });
    } catch (err) {
      if (isWebAuthnCancelError(err)) {
        setMsg({ type: "err", text: "Passkey setup was cancelled." });
      } else {
        setMsg({
          type: "err",
          text:
            err instanceof ApiError || err instanceof Error
              ? err.message
              : "Failed to register passkey.",
        });
      }
    } finally {
      setBusy(false);
    }
  }

  async function handleConfirmDelete() {
    if (!pendingDelete) return;
    const target = pendingDelete;
    setPendingDelete(null);
    setBusy(true);
    setMsg(null);
    try {
      await removePasskey(target.id);
      setPasskeys((prev) => prev.filter((p) => p.id !== target.id));
      setMsg({ type: "ok", text: `Passkey "${target.device_name}" removed.` });
    } catch (err) {
      setMsg({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to remove passkey.",
      });
    } finally {
      setBusy(false);
    }
  }

  async function handleToggleMobileLock() {
    setNativeBioBusy(true);
    setMsg(null);
    try {
      if (nativeBioEnabled) {
        setMobileBiometricLockEnabled(false);
        setNativeBioEnabled(false);
        setMsg({ type: "ok", text: "Mobile app biometric lock disabled." });
      } else {
        const verified = await promptNativeBiometricUnlock(
          `Confirm ${nativeBioLabel} to enable app lock`
        );
        if (verified) {
          setMobileBiometricLockEnabled(true, user.id);
          markMobileBiometricUnlockedForSession(user.id);
          setNativeBioEnabled(true);
          setMsg({
            type: "ok",
            text: `Mobile app lock enabled using ${nativeBioLabel}.`,
          });
        }
      }
    } catch {
      setMsg({
        type: "err",
        text: `${nativeBioLabel} verification failed or was cancelled.`,
      });
    } finally {
      setNativeBioBusy(false);
    }
  }

  return (
    <section className="card-clean rounded-xl p-4 sm:p-5 bg-white space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-2 pb-2 border-b border-slate-200/70">
        <div>
          <h3 className="text-sm font-bold text-[#010440] flex items-center gap-1.5">
            <Fingerprint className="w-4 h-4 text-[#3B4FBF]" />
            Biometric Login &amp; Passkeys
          </h3>
          <p className="text-[11px] text-slate-600 mt-0.5">
            Use Fingerprint, Face ID, or Windows Hello for fast, phishing-resistant sign-in.
          </p>
        </div>
        {passkeys.length > 0 && (
          <span className="px-2 py-0.5 rounded bg-[#99A637]/15 border border-[#99A637]/50 text-[10px] font-bold text-[#010440]">
            {passkeys.length} Active
          </span>
        )}
      </div>

      {msg && (
        <div
          className={`px-3 py-2 rounded-lg border text-xs font-semibold ${
            msg.type === "ok"
              ? "bg-[#99A637]/15 border-[#99A637] text-[#010440]"
              : "bg-rose-50 border-rose-200 text-rose-800"
          }`}
        >
          {msg.text}
        </div>
      )}

      {/* Mobile Native App Biometric Lock Toggle (Capacitor Android/iOS) */}
      {nativeBioSupported && (
        <div className="p-3 rounded-md bg-[#F6F8FA] border border-slate-200 flex flex-wrap items-center justify-between gap-3 text-xs">
          <div className="flex items-start gap-2.5 min-w-0 flex-1">
            <Smartphone className="w-4 h-4 text-[#3B4FBF] shrink-0 mt-0.5" />
            <div>
              <div className="font-semibold text-[#010440]">
                App Lock ({nativeBioLabel})
              </div>
              <div className="text-[11px] text-slate-600 mt-0.5">
                {nativeBioAvailable
                  ? "Require fingerprint, face unlock, or device PIN once per login session (won't re-ask while switching pages or tabs)."
                  : "Set up fingerprint, face unlock, or a screen lock in your phone settings first."}
              </div>
            </div>
          </div>
          <button
            type="button"
            disabled={nativeBioBusy || (!nativeBioAvailable && !nativeBioEnabled)}
            onClick={() => void handleToggleMobileLock()}
            className={`min-h-[36px] px-3.5 py-1.5 rounded-lg text-xs font-semibold border-0 btn-tactile disabled:opacity-50 ${
              nativeBioEnabled
                ? "bg-[#99A637] text-[#010440]"
                : "bg-[#3B4FBF] hover:bg-[#010440] text-white"
            }`}
          >
            {nativeBioBusy
              ? "Checking..."
              : nativeBioEnabled
              ? "Enabled — Turn Off"
              : "Enable App Lock"}
          </button>
        </div>
      )}

      {/* WebAuthn Passkeys Registration (hidden in Capacitor native app, which uses App Lock above) */}
      {nativeBioSupported ? (
        <div className="p-3 rounded-md bg-slate-50 border border-slate-200 text-xs text-slate-700">
          On the mobile app, use <strong>App Lock ({nativeBioLabel})</strong> above for quick fingerprint or face unlock. To register web passkeys, open the portal in Chrome, Edge, or Safari.
        </div>
      ) : !serverEnabled ? (
        <div className="p-3 rounded-md bg-slate-50 border border-slate-200 text-xs text-slate-700">
          Passkey sign-in is currently disabled by administrator.
        </div>
      ) : !webAuthnReady ? (
        <div className="p-3 rounded-md bg-amber-50 border border-amber-200 text-xs text-amber-900">
          This browser does not support WebAuthn passkeys. Open PCP Academic Ops in Chrome, Edge, or Safari over HTTPS to enable Fingerprint / Face ID login.
        </div>
      ) : (
        <form onSubmit={handleAddPasskey} className="grid grid-cols-1 sm:grid-cols-3 gap-2 text-xs">
          <input
            type="text"
            maxLength={120}
            value={deviceName}
            onChange={(e) => setDeviceName(e.target.value)}
            placeholder="Device name (e.g. My Android Phone)"
            aria-label="Passkey device name"
            className="px-3 py-2 border border-slate-200 rounded-lg bg-[#F6F8FA] focus:bg-white focus:border-[#3B4FBF] outline-none"
          />
          <input
            type="password"
            autoComplete="current-password"
            maxLength={128}
            value={confirmPassword}
            onChange={(e) => setConfirmPassword(e.target.value)}
            placeholder="Current password (required)"
            aria-label="Current password to register passkey"
            className="px-3 py-2 border border-slate-200 rounded-lg bg-[#F6F8FA] focus:bg-white focus:border-[#3B4FBF] outline-none"
          />
          <button
            type="submit"
            disabled={busy || !confirmPassword || Boolean(loadError)}
            className="inline-flex items-center justify-center gap-1.5 min-h-[38px] px-4 py-1.5 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile disabled:opacity-60 whitespace-nowrap"
          >
            <Plus className="w-3.5 h-3.5" />
            {busy ? "Waiting for device..." : "Add Passkey / Fingerprint"}
          </button>
        </form>
      )}

      {platformBio && serverEnabled && webAuthnReady && passkeys.length === 0 && !loading && (
        <div className="flex items-center gap-2 text-[11px] text-slate-600">
          <ShieldCheck className="w-3.5 h-3.5 text-[#3B4FBF] shrink-0" />
          This device supports built-in biometric verification. Tap &quot;Add Passkey / Fingerprint&quot; above to enable 1-tap login.
        </div>
      )}

      {/* Registered Passkeys List */}
      <div className="space-y-2">
        {loading ? (
          <div className="text-xs text-slate-600 py-2">Loading registered passkeys...</div>
        ) : loadError ? (
          <div className="p-3 rounded-md bg-rose-50 border border-rose-200 text-xs text-rose-800 flex items-center justify-between gap-2">
            <span>{loadError}</span>
            <button
              type="button"
              onClick={() => {
                setLoading(true);
                setLoadError(null);
                void listPasskeys()
                  .then((data) => {
                    setServerEnabled(data.enabled);
                    setPasskeys(data.passkeys || []);
                  })
                  .catch((err) =>
                    setLoadError(
                      err instanceof ApiError || err instanceof Error
                        ? err.message
                        : "Could not load registered passkeys."
                    )
                  )
                  .finally(() => setLoading(false));
              }}
              className="px-2 py-1 rounded border border-rose-300 bg-white text-[11px] font-semibold text-rose-800 whitespace-nowrap"
            >
              Retry
            </button>
          </div>
        ) : passkeys.length === 0 ? (
          <div className="p-3 rounded-md bg-[#F6F8FA] border border-dashed border-slate-300 text-xs text-slate-600 text-center">
            No passkeys registered yet. Your password login continues to work normally.
          </div>
        ) : (
          passkeys.map((pk) => (
            <div
              key={pk.id}
              className="p-3 rounded-md bg-[#F6F8FA] border border-slate-200 flex flex-wrap items-center justify-between gap-2 text-xs"
            >
              <div className="flex items-center gap-2.5 min-w-0">
                <span className="w-8 h-8 rounded-md bg-[#010440] text-[#99A637] inline-flex items-center justify-center shrink-0">
                  <CheckCircle2 className="w-4 h-4" />
                </span>
                <div className="min-w-0">
                  <div className="font-semibold text-[#010440] truncate">{pk.device_name}</div>
                  <div className="text-[11px] text-slate-600 mt-0.5">
                    {pk.algorithm} · Last used: {formatPasskeyDate(pk.last_used_at)}
                  </div>
                </div>
              </div>
              <button
                type="button"
                disabled={busy}
                onClick={() => setPendingDelete(pk)}
                className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-rose-200 bg-rose-50 hover:bg-rose-100 text-rose-800 text-[11px] font-semibold disabled:opacity-50"
              >
                <Trash2 className="w-3.5 h-3.5" />
                Remove
              </button>
            </div>
          ))
        )}
      </div>

      <ConfirmActionModal
        open={pendingDelete !== null}
        title="Remove Passkey"
        description={`Remove passkey "${pendingDelete?.device_name ?? ""}"? You will no longer be able to sign in with it unless you register it again.`}
        confirmLabel="Remove Passkey"
        tone="danger"
        onCancel={() => setPendingDelete(null)}
        onConfirm={() => void handleConfirmDelete()}
      />
    </section>
  );
}
