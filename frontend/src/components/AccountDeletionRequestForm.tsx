"use client";

import Link from "next/link";
import { useEffect, useState } from "react";
import { AlertTriangle, CheckCircle2, LogIn, Trash2 } from "lucide-react";
import { ApiError, apiRequest, getStoredUser } from "@/lib/api";

interface DeletionRequestRow {
  id: number;
  status: string;
  reason: string | null;
  requested_via: string;
  requested_at: string;
  reviewed_at?: string | null;
  review_note?: string | null;
}

export function AccountDeletionRequestForm() {
  const [signedInUser, setSignedInUser] = useState<{ name: string; email: string } | null>(null);
  const [existing, setExisting] = useState<DeletionRequestRow | null>(null);
  const [loading, setLoading] = useState(true);
  const [reason, setReason] = useState("");
  const [submitting, setSubmitting] = useState(false);
  const [msg, setMsg] = useState<{ type: "ok" | "err"; text: string } | null>(null);

  useEffect(() => {
    const user = getStoredUser();
    if (!user) {
      Promise.resolve().then(() => setLoading(false));
      return;
    }

    let cancelled = false;
    Promise.resolve().then(() => {
      if (cancelled) return;
      setSignedInUser({ name: user.name, email: user.email });
    });

    apiRequest<{ success: boolean; data: DeletionRequestRow | null }>("/profile/deletion-request")
      .then((res) => {
        if (!cancelled) setExisting(res.data || null);
      })
      .catch((err) => {
        if (cancelled) return;
        if (err instanceof ApiError && err.status === 401) {
          setSignedInUser(null);
          return;
        }
        setMsg({
          type: "err",
          text:
            err instanceof Error
              ? err.message
              : "Could not check existing deletion request status.",
        });
      })
      .finally(() => {
        if (!cancelled) setLoading(false);
      });

    return () => {
      cancelled = true;
    };
  }, []);

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault();
    if (submitting) return;
    setSubmitting(true);
    setMsg(null);
    try {
      const res = await apiRequest<{
        success: boolean;
        message?: string;
        data: DeletionRequestRow;
      }>("/profile/deletion-request", {
        method: "POST",
        body: JSON.stringify({
          reason: reason.trim() || null,
          requested_via: "WEB_PORTAL",
        }),
      });
      setExisting(res.data);
      setReason("");
      setMsg({
        type: "ok",
        text:
          res.message ||
          "Deletion request submitted for Super Admin review.",
      });
    } catch (err) {
      setMsg({
        type: "err",
        text:
          err instanceof ApiError
            ? err.message
            : "Could not submit your request. Please try again or email admin@coachingsinsikar.com.",
      });
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <section className="bg-white border border-slate-200 rounded-[6px] p-5 sm:p-6 space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h2 className="text-base font-bold text-[#010440] flex items-center gap-2">
          <Trash2 className="w-4 h-4 text-rose-700" />
          Submit an Account Deletion Request
        </h2>
      </div>

      {msg && (
        <div
          className={`px-3.5 py-2.5 rounded-[4px] border text-xs font-semibold flex items-start gap-2 ${
            msg.type === "ok"
              ? "bg-[#99A637]/15 border-[#99A637] text-[#010440]"
              : "bg-rose-50 border-rose-200 text-rose-800"
          }`}
        >
          {msg.type === "ok" ? (
            <CheckCircle2 className="w-4 h-4 shrink-0 text-[#495113] mt-0.5" />
          ) : (
            <AlertTriangle className="w-4 h-4 shrink-0 text-rose-700 mt-0.5" />
          )}
          <span>{msg.text}</span>
        </div>
      )}

      {loading ? (
        <div className="text-xs text-slate-500">Checking sign-in status...</div>
      ) : !signedInUser ? (
        <div className="space-y-3 text-sm text-slate-700">
          <p>
            To submit a verified in-app account deletion request directly, please sign in with your
            registered mobile number and password first. If you cannot sign in, email{" "}
            <a
              href="mailto:admin@coachingsinsikar.com?subject=Account%20Deletion%20Request%20-%20PCP%20Academic%20Ops"
              className="font-semibold text-[#3B4FBF] hover:underline"
            >
              admin@coachingsinsikar.com
            </a>{" "}
            from your institutional email or include your registered mobile number and faculty code.
          </p>
          <Link
            href="/login"
            className="inline-flex items-center gap-1.5 px-4 py-2 rounded-[4px] bg-[#010440] hover:bg-[#3B4FBF] text-white text-xs font-semibold"
          >
            <LogIn className="w-3.5 h-3.5" />
            Sign In to Request Deletion
          </Link>
        </div>
      ) : existing && existing.status === "PENDING" ? (
        <div className="p-4 rounded-[4px] bg-amber-50 border border-amber-300 text-xs text-amber-950 space-y-1">
          <div className="font-bold">Deletion Request Pending Review (#{existing.id})</div>
          <div>
            Account: <strong>{signedInUser.name}</strong> ({signedInUser.email})
          </div>
          <div>Submitted: {existing.requested_at} via {existing.requested_via}</div>
          {existing.reason && <div>Reason: {existing.reason}</div>}
          <div className="text-[11px] text-amber-900 pt-1">
            Super Admin will review and revoke sign-in &amp; notification tokens while keeping required
            institutional audit logs preserved.
          </div>
        </div>
      ) : (
        <form onSubmit={handleSubmit} className="space-y-3 text-xs">
          <div className="p-3 rounded-[4px] bg-[#F6F8FA] border border-slate-200 text-slate-700">
            Signed in as <strong className="text-[#010440]">{signedInUser.name}</strong> ({signedInUser.email})
          </div>
          <label className="block space-y-1">
            <span className="font-semibold text-[#010440] block">
              Reason for account deletion / deactivation (optional)
            </span>
            <textarea
              rows={3}
              maxLength={1000}
              value={reason}
              onChange={(e) => setReason(e.target.value)}
              placeholder="e.g. Leaving institution / no longer require mobile access"
              className="w-full px-3 py-2 border border-slate-200 rounded-[4px] bg-white text-[#010440]"
            />
          </label>
          <button
            type="submit"
            disabled={submitting}
            className="inline-flex items-center gap-1.5 px-4 py-2 rounded-[4px] border-0 bg-rose-700 hover:bg-rose-800 text-white text-xs font-semibold disabled:opacity-60"
          >
            <Trash2 className="w-3.5 h-3.5" />
            {submitting ? "Submitting Request..." : "Request Account Deletion"}
          </button>
        </form>
      )}
    </section>
  );
}
