"use client";

import { useState } from "react";
import { useRouter } from "next/navigation";
import { KeyRound, LogOut } from "lucide-react";
import { apiRequest, clearAuthSession, navigateClientHref, updateStoredUser } from "@/lib/api";
import type { AuthUser } from "@/lib/types";

export function ForcePasswordChangeModal({ user }: { user: AuthUser }) {
  const router = useRouter();
  const [completed, setCompleted] = useState(false);
  const [currentPassword, setCurrentPassword] = useState("");
  const [newPassword, setNewPassword] = useState("");
  const [confirmPassword, setConfirmPassword] = useState("");
  const [saving, setSaving] = useState(false);
  const [loggingOut, setLoggingOut] = useState(false);
  const [err, setErr] = useState<string | null>(null);

  if (!user.must_change_password || completed) {
    return null;
  }

  async function handleSignOut() {
    if (loggingOut) return;
    setLoggingOut(true);
    try {
      await apiRequest("/auth/logout", { method: "POST" });
    } catch {
      // ignore offline logout
    } finally {
      clearAuthSession();
      navigateClientHref("/login", router);
    }
  }

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault();
    if (newPassword.length < 12) {
      setErr("New password must be at least 12 characters.");
      return;
    }
    if (newPassword !== confirmPassword) {
      setErr("New password and confirm password do not match.");
      return;
    }
    setSaving(true);
    setErr(null);
    try {
      const res = await apiRequest<{
        success: boolean;
        data: { user: AuthUser };
      }>("/auth/change-password", {
        method: "POST",
        body: JSON.stringify({
          current_password: currentPassword,
          password: newPassword,
          password_confirmation: confirmPassword,
        }),
      });
      if (res.data.user) {
        updateStoredUser(res.data.user);
      }
      setCompleted(true);
    } catch (error) {
      setErr(error instanceof Error ? error.message : "Failed to update password.");
    } finally {
      setSaving(false);
    }
  }

  return (
    <div className="fixed inset-0 z-[100] bg-[#010440]/35 backdrop-blur-[2px] flex items-center justify-center p-4">
      <div
        role="dialog"
        aria-modal="true"
        aria-labelledby="force-pw-title"
        className="popover-surface rounded-2xl max-w-md w-full overflow-hidden"
      >
        <div className="bg-white border-b border-[#CCD3D9]/55 px-5 py-4 flex items-center gap-3">
          <div className="w-9 h-9 rounded-xl bg-[#3B4FBF]/[0.09] flex items-center justify-center shrink-0">
            <KeyRound className="w-4 h-4 text-[#3B4FBF]" />
          </div>
          <div>
            <h2 id="force-pw-title" className="text-[15px] font-semibold text-[#010440]">Change Temporary Password</h2>
            <p className="text-xs text-slate-500">
              First-login security step required to continue.
            </p>
          </div>
        </div>
        <form onSubmit={handleSubmit} className="p-5 space-y-3.5 text-xs">
          <div>
            <label htmlFor="force-pw-current" className="block font-semibold text-[#010440] mb-1">Current Password</label>
            <input
              id="force-pw-current"
              type="password"
              autoComplete="current-password"
              required
              value={currentPassword}
              onChange={(e) => setCurrentPassword(e.target.value)}
              className="w-full px-3 py-2 text-sm border border-slate-200 rounded-md bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
            />
          </div>
          <div>
            <label htmlFor="force-pw-new" className="block font-semibold text-[#010440] mb-1">New Password (min 12 chars)</label>
            <input
              id="force-pw-new"
              type="password"
              autoComplete="new-password"
              required
              minLength={12}
              value={newPassword}
              onChange={(e) => setNewPassword(e.target.value)}
              className="w-full px-3 py-2 text-sm border border-slate-200 rounded-md bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
            />
          </div>
          <div>
            <label htmlFor="force-pw-confirm" className="block font-semibold text-[#010440] mb-1">Confirm New Password</label>
            <input
              id="force-pw-confirm"
              type="password"
              autoComplete="new-password"
              required
              minLength={12}
              value={confirmPassword}
              onChange={(e) => setConfirmPassword(e.target.value)}
              className="w-full px-3 py-2 text-sm border border-slate-200 rounded-md bg-[#F6F8FA] focus:bg-white focus:outline-none focus:border-[#3B4FBF]"
            />
          </div>
          {err && (
            <div role="alert" className="p-2.5 rounded-md bg-rose-50 border border-rose-200 text-rose-700 font-medium">
              {err}
            </div>
          )}
          <div className="space-y-2">
            <button
              type="submit"
              disabled={saving || loggingOut}
              className="w-full py-2.5 px-4 bg-[#3B4FBF] hover:bg-[#010440] text-white text-sm font-semibold rounded-md btn-tactile disabled:opacity-60"
            >
              {saving ? "Updating Password..." : "Update Password & Continue"}
            </button>
            <button
              type="button"
              disabled={saving || loggingOut}
              onClick={() => void handleSignOut()}
              className="w-full py-2 px-4 border border-slate-200 bg-white hover:bg-[#F6F8FA] text-[#010440] text-xs font-semibold rounded-md btn-tactile inline-flex items-center justify-center gap-1.5 disabled:opacity-60"
            >
              <LogOut className="w-3.5 h-3.5 text-slate-500" />
              {loggingOut ? "Signing out..." : "Sign Out / Switch Account"}
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}
