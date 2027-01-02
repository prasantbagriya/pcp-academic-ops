"use client";

import { useEffect, useState } from "react";
import type { ConfirmationResult } from "firebase/auth";
import { AlertTriangle, KeyRound, ShieldAlert, Smartphone, X } from "lucide-react";
import { InfoHint } from "@/components/InfoHint";
import { apiRequest } from "@/lib/api";
import type { ActionOtpProof, ActionOtpSpec } from "@/lib/actionOtp";
import { clearFirebaseRecaptcha, startFirebasePhoneOtp } from "@/lib/firebaseClient";
import type { FirebasePublicConfig } from "@/lib/types";

type ConfirmTone = "danger" | "warning" | "primary";

export type { ActionOtpProof, ActionOtpSpec };

export function ConfirmActionModal({
  open,
  onCancel,
  onConfirm,
  title,
  description,
  details,
  safetyNote,
  confirmLabel = "Confirm",
  cancelLabel = "Cancel",
  tone = "danger",
  busy = false,
  otpVerification = null,
  requireConfirmCheckboxLabel,
  reasonLabel,
  reasonPlaceholder,
  reasonMinLength = 0,
}: {
  open: boolean;
  onCancel: () => void;
  onConfirm: (otpProof?: ActionOtpProof, reason?: string) => void | Promise<void>;
  title: string;
  description: string;
  details?: string;
  safetyNote?: string;
  confirmLabel?: string;
  cancelLabel?: string;
  tone?: ConfirmTone;
  busy?: boolean;
  otpVerification?: ActionOtpSpec | null;
  requireConfirmCheckboxLabel?: string;
  reasonLabel?: string;
  reasonPlaceholder?: string;
  reasonMinLength?: number;
}) {
  if (!open) return null;

  const instanceKey = [
    otpVerification?.actionType ?? "STD",
    otpVerification?.entityType ?? "NONE",
    otpVerification?.entityId ?? 0,
    title,
    details ?? "",
  ].join("|");

  return (
    <ConfirmActionModalInner
      key={instanceKey}
      onCancel={onCancel}
      onConfirm={onConfirm}
      title={title}
      description={description}
      details={details}
      safetyNote={safetyNote}
      confirmLabel={confirmLabel}
      cancelLabel={cancelLabel}
      tone={tone}
      busy={busy}
      otpVerification={otpVerification}
      requireConfirmCheckboxLabel={requireConfirmCheckboxLabel}
      reasonLabel={reasonLabel}
      reasonPlaceholder={reasonPlaceholder}
      reasonMinLength={reasonMinLength}
    />
  );
}

function ConfirmActionModalInner({
  onCancel,
  onConfirm,
  title,
  description,
  details,
  safetyNote,
  confirmLabel,
  cancelLabel,
  tone,
  busy,
  otpVerification,
  requireConfirmCheckboxLabel,
  reasonLabel,
  reasonPlaceholder,
  reasonMinLength,
}: {
  onCancel: () => void;
  onConfirm: (otpProof?: ActionOtpProof, reason?: string) => void | Promise<void>;
  title: string;
  description: string;
  details?: string;
  safetyNote?: string;
  confirmLabel: string;
  cancelLabel: string;
  tone: ConfirmTone;
  busy: boolean;
  otpVerification: ActionOtpSpec | null;
  requireConfirmCheckboxLabel?: string;
  reasonLabel?: string;
  reasonPlaceholder?: string;
  reasonMinLength: number;
}) {
  const [sendingOtp, setSendingOtp] = useState(false);
  const [verifying, setVerifying] = useState(false);
  const [challengeId, setChallengeId] = useState<string | null>(null);
  const [challengeMode, setChallengeMode] = useState<"FIREBASE_PHONE" | "SERVER_OTP" | null>(null);
  const [maskedPhone, setMaskedPhone] = useState<string | null>(null);
  const [otpCode, setOtpCode] = useState("");
  const [otpInfo, setOtpInfo] = useState<string | null>(null);
  const [otpErr, setOtpErr] = useState<string | null>(null);
  const [firebaseConfirm, setFirebaseConfirm] = useState<ConfirmationResult | null>(null);
  const [confirmedCheck, setConfirmedCheck] = useState(false);
  const [reasonText, setReasonText] = useState("");

  const isBusy = busy || sendingOtp || verifying;

  useEffect(() => {
    const onKeyDown = (e: KeyboardEvent) => {
      if (e.key === "Escape" && !isBusy) {
        e.preventDefault();
        clearFirebaseRecaptcha();
        onCancel();
      }
    };
    window.addEventListener("keydown", onKeyDown);
    return () => {
      window.removeEventListener("keydown", onKeyDown);
      clearFirebaseRecaptcha();
    };
  }, [isBusy, onCancel]);

  async function handleRequestOtp() {
    if (!otpVerification || sendingOtp) return;
    setSendingOtp(true);
    setOtpErr(null);
    setOtpInfo(null);
    setOtpCode("");
    setFirebaseConfirm(null);

    try {
      const res = await apiRequest<{
        success: boolean;
        message: string;
        data: {
          challenge_id: string;
          mode: "FIREBASE_PHONE" | "SERVER_OTP";
          masked_phone: string;
          phone_e164?: string;
          firebase?: FirebasePublicConfig;
          debug_otp?: string | null;
        };
      }>("/admin/action-otp/challenge", {
        method: "POST",
        body: JSON.stringify({
          action_type: otpVerification.actionType,
          entity_type: otpVerification.entityType,
          entity_id: otpVerification.entityId,
        }),
      });

      const d = res.data;
      setChallengeId(d.challenge_id);
      setChallengeMode(d.mode);
      setMaskedPhone(d.masked_phone);

      if (d.mode === "FIREBASE_PHONE") {
        if (!d.phone_e164 || !d.firebase) {
          throw new Error("Mobile SMS OTP configuration incomplete on server.");
        }
        const confirmation = await startFirebasePhoneOtp(
          d.phone_e164,
          "confirm-action-otp-recaptcha",
          d.firebase
        );
        setFirebaseConfirm(confirmation);
        setOtpInfo(`6-digit SMS OTP sent to your registered mobile (${d.masked_phone}).`);
      } else {
        setOtpInfo(
          d.debug_otp
            ? `6-digit verification OTP sent to ${d.masked_phone}. (Test code: ${d.debug_otp})`
            : `6-digit verification OTP sent to ${d.masked_phone}.`
        );
      }
    } catch (err) {
      clearFirebaseRecaptcha();
      setChallengeId(null);
      setChallengeMode(null);
      setOtpErr(
        err instanceof Error
          ? err.message
          : "Unable to send SMS OTP to your registered mobile number."
      );
    } finally {
      setSendingOtp(false);
    }
  }

  async function handleConfirmClick() {
    if (!otpVerification) {
      await onConfirm(undefined, reasonText.trim());
      return;
    }

    if (!challengeId || !challengeMode) {
      setOtpErr("Send SMS OTP to your registered mobile number first.");
      return;
    }
    const cleanOtp = otpCode.trim();
    if (!/^\d{6}$/.test(cleanOtp)) {
      setOtpErr("Enter the exact 6-digit SMS OTP received on your mobile number.");
      return;
    }

    setVerifying(true);
    setOtpErr(null);

    try {
      let proof: ActionOtpProof;
      if (challengeMode === "FIREBASE_PHONE") {
        if (!firebaseConfirm) {
          throw new Error("Please request SMS OTP again.");
        }
        const cred = await firebaseConfirm.confirm(cleanOtp);
        const firebaseIdToken = await cred.user.getIdToken();
        clearFirebaseRecaptcha();
        proof = {
          otp_challenge_id: challengeId,
          firebase_id_token: firebaseIdToken,
        };
      } else {
        proof = {
          otp_challenge_id: challengeId,
          action_otp: cleanOtp,
        };
      }

      await onConfirm(proof, reasonText.trim());
    } catch (err) {
      setOtpErr(
        err instanceof Error
          ? err.message
          : "Invalid or expired OTP. Please verify the 6-digit SMS code and try again."
      );
    } finally {
      setVerifying(false);
    }
  }

  const confirmButtonClass =
    tone === "danger"
      ? "bg-red-600 text-white hover:bg-red-700"
      : tone === "warning"
        ? "bg-amber-600 text-white hover:bg-amber-700"
        : "bg-[#010440] text-white hover:bg-[#3B4FBF]";

  const toneBadgeClass =
    tone === "danger"
      ? "bg-red-50 text-red-700 border-red-200"
      : tone === "warning"
        ? "bg-amber-50 text-amber-800 border-amber-200"
        : "bg-indigo-50 text-[#010440] border-indigo-200";

  const checkboxSatisfied = !requireConfirmCheckboxLabel || confirmedCheck;
  const reasonSatisfied = reasonMinLength <= 0 || reasonText.trim().length >= reasonMinLength;
  const canSubmit = !otpVerification
    ? !isBusy && checkboxSatisfied && reasonSatisfied
    : !isBusy && checkboxSatisfied && reasonSatisfied && Boolean(challengeId) && /^\d{6}$/.test(otpCode.trim());

  return (
    <div
      className="fixed inset-0 z-[60] flex items-center justify-center p-4 bg-[#010440]/30 backdrop-blur-[2px]"
      onClick={() => {
        if (!isBusy) {
          clearFirebaseRecaptcha();
          onCancel();
        }
      }}
    >
      <div
        role="dialog"
        aria-modal="true"
        aria-labelledby="confirm-action-modal-title"
        className="w-full max-w-md popover-surface rounded-2xl overflow-hidden"
        onClick={(e) => e.stopPropagation()}
      >
        <div id="confirm-action-otp-recaptcha" />
        <div className="bg-white border-b border-[#CCD3D9]/55 px-5 py-4 flex items-center justify-between gap-3">
          <div className="flex items-center gap-2.5 min-w-0">
            <span
              className={`w-8 h-8 rounded-xl inline-flex items-center justify-center shrink-0 ${
                tone === "danger"
                  ? "bg-rose-50 text-rose-600"
                  : tone === "warning"
                    ? "bg-amber-50 text-amber-700"
                    : "bg-[#3B4FBF]/[0.09] text-[#3B4FBF]"
              }`}
            >
              <ShieldAlert className="w-4 h-4" strokeWidth={1.7} />
            </span>
            <h3 id="confirm-action-modal-title" className="text-[15px] font-semibold text-[#010440] truncate">
              {title}
            </h3>
          </div>
          <button
            type="button"
            onClick={() => {
              clearFirebaseRecaptcha();
              onCancel();
            }}
            disabled={isBusy}
            aria-label="Close confirmation"
            className="w-8 h-8 rounded-lg border-0 flex items-center justify-center text-slate-400 hover:text-[#010440] hover:bg-[#F1F4F7] transition-colors disabled:opacity-40"
          >
            <X className="w-4 h-4" strokeWidth={1.7} />
          </button>
        </div>

        <div className="p-5 space-y-3.5 bg-[#F6F8FA]/60">
          <div className="bg-white rounded-xl border-[0.5px] border-[#CCD3D9]/65 p-4 space-y-2.5">
            <p className="text-xs sm:text-[13px] font-medium text-[#010440] leading-relaxed text-pretty">
              {description}
            </p>
            {details && (
              <div className={`rounded-lg border-[0.5px] px-3 py-2 text-[11px] font-medium ${toneBadgeClass}`}>
                {details}
              </div>
            )}
            {safetyNote && (
              <div className="flex items-start gap-2 rounded-lg bg-[#F6F8FA] px-3 py-2 text-[11px] text-slate-600 leading-relaxed">
                <AlertTriangle className="w-3.5 h-3.5 shrink-0 text-[#99A637] mt-0.5" strokeWidth={1.6} />
                <span>{safetyNote}</span>
              </div>
            )}
          </div>

          {reasonLabel && (
            <div className="bg-white rounded-xl border-[0.5px] border-amber-300 p-3.5 space-y-1.5">
              <label className="block text-xs font-semibold text-[#010440]">
                {reasonLabel}
              </label>
              <textarea
                rows={2}
                value={reasonText}
                disabled={isBusy}
                onChange={(e) => setReasonText(e.target.value)}
                placeholder={reasonPlaceholder || "Enter reason..."}
                className="w-full px-3 py-2 text-xs rounded-lg border-[0.5px] border-[#CCD3D9] bg-[#F6F8FA] focus:bg-white focus:border-[#3B4FBF] outline-none text-[#010440]"
              />
              {reasonMinLength > 0 && reasonText.trim().length < reasonMinLength && (
                <div className="text-[10px] font-medium text-amber-800">
                  Minimum {reasonMinLength} characters required.
                </div>
              )}
            </div>
          )}

          {requireConfirmCheckboxLabel && (
            <label className="flex items-start gap-2.5 rounded-xl border-[0.5px] border-[#3B4FBF]/25 bg-white px-3.5 py-3 cursor-pointer hover:bg-[#3B4FBF]/[0.03] transition-colors select-none">
              <input
                type="checkbox"
                checked={confirmedCheck}
                disabled={isBusy}
                onChange={(e) => setConfirmedCheck(e.target.checked)}
                className="mt-0.5 h-4 w-4 accent-[#3B4FBF] shrink-0"
              />
              <span className="text-xs font-medium text-[#010440] leading-snug">
                {requireConfirmCheckboxLabel}
              </span>
            </label>
          )}

          {otpVerification && (
            <div className="bg-white rounded-xl border-[0.5px] border-[#3B4FBF]/25 p-4 space-y-2.5">
              <div className="flex items-center justify-between gap-2">
                <div className="inline-flex items-center gap-1.5 text-xs font-semibold text-[#010440]">
                  <Smartphone className="w-3.5 h-3.5 text-[#3B4FBF]" strokeWidth={1.7} />
                  Mobile OTP Required
                  <InfoHint
                    title="Security Check"
                    text={`A 6-digit SMS OTP is sent to your registered admin mobile number to confirm this ${otpVerification.actionType === "DELETE" ? "archive/remove" : "deactivation"}.`}
                  />
                </div>
                {maskedPhone && (
                  <span className="text-[10px] font-mono font-semibold px-2 py-0.5 rounded-full bg-[#3B4FBF]/[0.08] text-[#3B4FBF]">
                    {maskedPhone}
                  </span>
                )}
              </div>

              {!challengeId ? (
                <button
                  type="button"
                  onClick={() => void handleRequestOtp()}
                  disabled={isBusy}
                  className="w-full py-2.5 px-3 rounded-lg border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold inline-flex items-center justify-center gap-1.5 btn-tactile disabled:opacity-60"
                >
                  <KeyRound className="w-3.5 h-3.5" />
                  {sendingOtp ? "Sending SMS OTP..." : "Send OTP to My Registered Number"}
                </button>
              ) : (
                <div className="space-y-2">
                  <div className="flex items-center gap-2">
                    <input
                      type="text"
                      inputMode="numeric"
                      maxLength={6}
                      value={otpCode}
                      onChange={(e) => setOtpCode(e.target.value.replace(/\D+/g, "").slice(0, 6))}
                      placeholder="Enter 6-digit SMS OTP"
                      disabled={isBusy}
                      autoFocus
                      className="flex-1 px-3 py-2 text-xs font-mono font-bold tracking-[0.25em] border-[0.5px] border-[#CCD3D9] rounded-lg bg-white text-[#010440] focus:outline-none focus:border-[#3B4FBF] tabular-nums"
                    />
                    <button
                      type="button"
                      onClick={() => void handleRequestOtp()}
                      disabled={isBusy}
                      className="px-3 py-2 rounded-lg border-[0.5px] border-[#CCD3D9] bg-[#F6F8FA] hover:bg-[#F1F4F7] text-[11px] font-semibold text-[#010440] whitespace-nowrap btn-tactile disabled:opacity-50"
                    >
                      {sendingOtp ? "Sending..." : "Resend"}
                    </button>
                  </div>
                </div>
              )}

              {otpInfo && (
                <div className="rounded-lg border-[0.5px] border-emerald-200 bg-emerald-50/80 px-3 py-2 text-[11px] font-medium text-emerald-800">
                  {otpInfo}
                </div>
              )}
              {otpErr && (
                <div className="rounded-lg border-[0.5px] border-rose-200 bg-rose-50/80 px-3 py-2 text-[11px] font-semibold text-rose-800">
                  {otpErr}
                </div>
              )}
            </div>
          )}

          <div className="flex items-center justify-end gap-2 pt-1">
            <button
              type="button"
              onClick={() => {
                clearFirebaseRecaptcha();
                onCancel();
              }}
              disabled={isBusy}
              className="px-4 py-2 rounded-lg bg-white border-[0.5px] border-[#CCD3D9] text-xs font-medium text-slate-700 hover:bg-[#F1F4F7] btn-tactile disabled:opacity-50"
            >
              {cancelLabel}
            </button>
            <button
              type="button"
              onClick={() => void handleConfirmClick()}
              disabled={!canSubmit}
              className={`px-4 py-2 rounded-lg border-0 text-xs font-semibold btn-tactile disabled:opacity-50 ${confirmButtonClass}`}
            >
              {verifying || busy
                ? "Verifying..."
                : otpVerification
                  ? `Verify OTP & ${confirmLabel}`
                  : confirmLabel}
            </button>
          </div>
        </div>
      </div>
    </div>
  );
}
