"use client";

import { useEffect, useRef, useState } from "react";
import { usePathname } from "next/navigation";
import {
  Bug,
  CheckCircle2,
  Headset,
  ImagePlus,
  MessageCircle,
  PhoneCall,
  Send,
  Trash2,
  X,
} from "lucide-react";
import { SideDrawer } from "@/components/SideDrawer";
import { apiRequest, getStoredUser } from "@/lib/api";
import {
  closeSupportDrawer,
  dismissRuntimeBug,
  openBugReportDrawer,
  reportRuntimeBug,
  subscribeSupportDesk,
  type SupportDeskState,
} from "./bugBus";

interface SubmittedResult {
  ticketCode: string;
  summary: string;
  ownerName: string;
  ownerPhone: string;
  whatsappNumber: string;
}

interface SupportCaptchaConfig {
  enabled: boolean;
  required?: boolean;
  provider: "turnstile" | "recaptcha" | "";
  site_key: string;
  action?: string;
}

declare global {
  interface Window {
    turnstile?: {
      render: (
        el: HTMLElement,
        opts: {
          sitekey: string;
          action?: string;
          callback: (token: string) => void;
          "expired-callback"?: () => void;
        }
      ) => string;
      remove?: (id: string) => void;
    };
    grecaptcha?: {
      ready: (cb: () => void) => void;
      execute: (siteKey: string, opts: { action: string }) => Promise<string>;
    };
  }
}

export function FloatingSupportWidget() {
  const pathname = usePathname() || "";
  const [state, setState] = useState<SupportDeskState>({
    bugActive: false,
    drawerOpen: false,
    sourceType: "RUNTIME_BUG",
    bugInfo: null,
  });

  const [title, setTitle] = useState("");
  const [message, setMessage] = useState("");
  const [guestName, setGuestName] = useState("");
  const [guestPhone, setGuestPhone] = useState("");
  const [honeypot, setHoneypot] = useState("");
  const [captchaCfg, setCaptchaCfg] = useState<SupportCaptchaConfig>({
    enabled: false,
    provider: "",
    site_key: "",
  });
  const [captchaToken, setCaptchaToken] = useState("");
  const captchaContainerRef = useRef<HTMLDivElement | null>(null);
  const turnstileWidgetIdRef = useRef<string | null>(null);
  const captchaLoadedRef = useRef(false);
  const [screenshotFile, setScreenshotFile] = useState<File | null>(null);
  const [screenshotPreview, setScreenshotPreview] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const [submitErr, setSubmitErr] = useState<string | null>(null);
  const [submitted, setSubmitted] = useState<SubmittedResult | null>(null);
  const fileInputRef = useRef<HTMLInputElement | null>(null);
  const wasOpenRef = useRef(false);

  useEffect(() => {
    const unsub = subscribeSupportDesk((next) => {
      setState(next);
      if (next.drawerOpen && !wasOpenRef.current) {
        setSubmitted(null);
        setSubmitErr(null);
        setTitle(
          next.sourceType === "PROFILE_ENQUIRY"
            ? ""
            : next.bugInfo?.title || "Technical Issue Encountered"
        );
      } else if (next.bugInfo && !next.drawerOpen) {
        setTitle((prev) => prev || next.bugInfo?.title || "");
      }
      wasOpenRef.current = next.drawerOpen;
    });
    return unsub;
  }, []);

  // Global window error & unhandled promise rejection interceptor (reveals widget ONLY on real runtime errors)
  useEffect(() => {
    function onWindowError(ev: ErrorEvent) {
      if (window.location.pathname.startsWith("/support-admin")) return;
      reportRuntimeBug({
        title: ev.message || "Unexpected application error",
        details: `${ev.filename || ""}:${ev.lineno || ""}:${ev.colno || ""}\n${
          ev.error instanceof Error ? ev.error.stack || "" : ""
        }`,
        technicalContext: {
          kind: "window.error",
          filename: ev.filename,
          lineno: ev.lineno,
          colno: ev.colno,
        },
      });
    }

    function onUnhandledRejection(ev: PromiseRejectionEvent) {
      if (window.location.pathname.startsWith("/support-admin")) return;
      const reason = ev.reason;
      // Do not surface expected 401/403/409/422 validation ApiErrors as technical bugs
      if (
        reason &&
        typeof reason === "object" &&
        "status" in reason &&
        typeof (reason as { status?: number }).status === "number" &&
        (reason as { status: number }).status < 500
      ) {
        return;
      }
      const msg = reason instanceof Error ? reason.message : String(reason || "Async failure");
      reportRuntimeBug({
        title: msg || "Unhandled application failure",
        details: reason instanceof Error ? reason.stack || msg : msg,
        technicalContext: { kind: "unhandledrejection" },
      });
    }

    window.addEventListener("error", onWindowError);
    window.addEventListener("unhandledrejection", onUnhandledRejection);
    return () => {
      window.removeEventListener("error", onWindowError);
      window.removeEventListener("unhandledrejection", onUnhandledRejection);
    };
  }, []);

  useEffect(() => {
    const loggedIn = Boolean(getStoredUser());
    if (!state.drawerOpen || loggedIn || captchaLoadedRef.current) return;
    captchaLoadedRef.current = true;
    apiRequest<{ data?: { support_captcha?: SupportCaptchaConfig } }>("/auth/client-config", {
      timeoutMs: 8000,
      skipAuthRedirect: true,
      skipBugReport: true,
    })
      .then((res) => {
        const cfg = res?.data?.support_captcha;
        if (cfg?.enabled && cfg.site_key && (cfg.provider === "turnstile" || cfg.provider === "recaptcha")) {
          setCaptchaCfg(cfg);
        }
      })
      .catch(() => {
        // Allow retry on transient error if drawer is reopened.
        captchaLoadedRef.current = false;
      });
  }, [state.drawerOpen]);

  useEffect(() => {
    if (!state.drawerOpen || !captchaCfg.enabled || !captchaCfg.site_key) return;
    if (captchaCfg.provider === "turnstile") {
      const renderWidget = () => {
        if (!captchaContainerRef.current || !window.turnstile) return;
        if (turnstileWidgetIdRef.current && window.turnstile.remove) {
          window.turnstile.remove(turnstileWidgetIdRef.current);
        }
        turnstileWidgetIdRef.current = window.turnstile.render(captchaContainerRef.current, {
          sitekey: captchaCfg.site_key,
          action: captchaCfg.action || "support_ticket",
          callback: (token) => setCaptchaToken(token),
          "expired-callback": () => setCaptchaToken(""),
        });
      };
      if (window.turnstile) {
        renderWidget();
        return;
      }
      const script = document.createElement("script");
      script.src = "https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit";
      script.async = true;
      script.defer = true;
      script.onload = renderWidget;
      document.head.appendChild(script);
    } else if (captchaCfg.provider === "recaptcha" && !window.grecaptcha) {
      const script = document.createElement("script");
      script.src = `https://www.google.com/recaptcha/api.js?render=${encodeURIComponent(captchaCfg.site_key)}`;
      script.async = true;
      script.defer = true;
      document.head.appendChild(script);
    }
  }, [state.drawerOpen, captchaCfg]);

  if (pathname.startsWith("/support-admin")) {
    return null;
  }

  // Strictly hidden until a bug happens or opened via Profile Support Icon
  if (!state.bugActive && !state.drawerOpen) {
    return null;
  }

  const storedUser = getStoredUser();
  const hasSession = Boolean(storedUser);

  function attachScreenshot(file: File | null) {
    if (!file) {
      setScreenshotFile(null);
      setScreenshotPreview(null);
      return;
    }
    const allowedMimes = ["image/png", "image/jpeg", "image/jpg", "image/webp"];
    if (!allowedMimes.includes(file.type.toLowerCase())) {
      setSubmitErr("Please attach a valid screenshot (PNG, JPG, WebP only).");
      return;
    }
    const maxMb = hasSession ? 5 : 2;
    if (file.size > maxMb * 1024 * 1024) {
      setSubmitErr(`Screenshot must be ${maxMb} MB or smaller.`);
      return;
    }
    setSubmitErr(null);
    setScreenshotFile(file);
    const reader = new FileReader();
    reader.onload = () => {
      if (typeof reader.result === "string") {
        setScreenshotPreview(reader.result);
      }
    };
    reader.readAsDataURL(file);
  }

  function handlePaste(e: React.ClipboardEvent) {
    const items = e.clipboardData?.items;
    if (!items) return;
    for (const item of items) {
      if (item.type.startsWith("image/")) {
        const blob = item.getAsFile();
        if (blob) {
          attachScreenshot(blob);
          e.preventDefault();
          break;
        }
      }
    }
  }

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault();
    if (!title.trim()) {
      setSubmitErr("Please enter a short issue title.");
      return;
    }
    setSubmitting(true);
    setSubmitErr(null);

    try {
      const form = new FormData();
      form.append("source_type", state.sourceType);
      form.append("error_title", title.trim());
      if (message.trim()) form.append("user_message", message.trim());
      if (state.bugInfo?.details) form.append("error_details", state.bugInfo.details);
      form.append(
        "page_url",
        state.bugInfo?.pageUrl || (typeof window !== "undefined" ? window.location.pathname : "/")
      );
      if (state.bugInfo?.technicalContext) {
        form.append("technical_context", JSON.stringify(state.bugInfo.technicalContext));
      }
      if (!hasSession) {
        if (guestName.trim()) form.append("reporter_name", guestName.trim());
        if (guestPhone.trim()) form.append("reporter_phone", guestPhone.trim());
        if (honeypot) form.append("website", honeypot);
        if (captchaCfg.enabled && captchaCfg.provider === "recaptcha" && window.grecaptcha) {
          const recaptchaToken = await new Promise<string>((resolve) => {
            window.grecaptcha!.ready(() => {
              window.grecaptcha!.execute(captchaCfg.site_key, { action: captchaCfg.action || "support_ticket" })
                .then(resolve)
                .catch(() => resolve(""));
            });
          });
          if (recaptchaToken) form.append("captcha_token", recaptchaToken);
        } else if (captchaCfg.enabled && captchaToken) {
          form.append("captcha_token", captchaToken);
        }
      }
      if (screenshotFile) {
        form.append("screenshot", screenshotFile);
      }

      const endpoint = hasSession ? "/support-desk/tickets" : "/support-desk/public-tickets";
      const json = await apiRequest<{
        data?: {
          ticket?: { ticket_code?: string };
          owner_contact?: { name: string; phone: string; whatsapp_number: string };
        };
      }>(endpoint, {
        method: "POST",
        body: form,
        isFormData: true,
        timeoutMs: 25000,
        skipAuthRedirect: true,
      });

      const ticketCode = json?.data?.ticket?.ticket_code || "BUG-SAVED";
      const contact = json?.data?.owner_contact || {
        name: "Technical Support Owner",
        phone: "",
        whatsapp_number: "",
      };

      setSubmitted({
        ticketCode,
        summary: title.trim(),
        ownerName: contact.name,
        ownerPhone: contact.phone,
        whatsappNumber: contact.whatsapp_number,
      });
      setTitle("");
      setMessage("");
      setScreenshotFile(null);
      setScreenshotPreview(null);
      setCaptchaToken("");
      if (captchaCfg.provider === "turnstile" && turnstileWidgetIdRef.current && window.turnstile?.remove) {
        try {
          window.turnstile.remove(turnstileWidgetIdRef.current);
          turnstileWidgetIdRef.current = null;
        } catch {
          // ignore widget cleanup errors
        }
      }
    } catch (err) {
      setSubmitErr(err instanceof Error ? err.message : "Could not submit ticket.");
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <>
      {/* Right-Side Floating Trigger (Strictly visible ONLY when a bug occurred) */}
      {state.bugActive && !state.drawerOpen && (
        <div className="no-print fixed right-3 bottom-20 sm:bottom-6 z-50 flex items-center gap-1">
          <button
            type="button"
            onClick={openBugReportDrawer}
            className="inline-flex items-center gap-2 px-3 py-2 rounded-[4px] bg-[#010440] text-white border border-[#3B4FBF] hover:border-[#3B4FBF]/45 text-xs font-bold btn-tactile"
          >
            <Bug className="w-3.5 h-3.5 text-rose-400" />
            <span>Report Bug</span>
          </button>
          <button
            type="button"
            onClick={dismissRuntimeBug}
            aria-label="Dismiss bug alert"
            className="p-2 rounded-[4px] bg-white text-[#010440] border border-slate-200 hover:border-[#3B4FBF]/45 btn-tactile"
          >
            <X className="w-3.5 h-3.5" />
          </button>
        </div>
      )}

      {/* Support & Screenshot Submission Drawer */}
      <SideDrawer
        open={state.drawerOpen}
        onClose={() => {
          closeSupportDrawer();
          if (submitted) dismissRuntimeBug();
        }}
        title={
          state.sourceType === "PROFILE_ENQUIRY"
            ? "Technical Support & Enquiry"
            : "Report Technical Bug"
        }
        subtitle={
          submitted
            ? `Ticket ${submitted.ticketCode} recorded`
            : "Attach screenshot & submit — direct Call/WhatsApp support unlocks right after submission"
        }
        widthClass="max-w-lg"
      >
        {submitted ? (
          <div className="card-clean rounded-[4px] p-4 bg-white space-y-4 text-xs">
            <div className="p-3 rounded-[4px] bg-[#99A637]/15 border border-[#99A637] text-[#010440] flex items-start gap-2.5">
              <CheckCircle2 className="w-4 h-4 text-[#495113] shrink-0 mt-0.5" />
              <div className="space-y-0.5">
                <div className="font-bold">
                  Submitted Successfully — Ticket{" "}
                  <span className="font-mono text-[#3B4FBF]">{submitted.ticketCode}</span>
                </div>
                <div className="text-slate-600">
                  Your screenshot &amp; report have been delivered directly to the Technical Owner.
                </div>
              </div>
            </div>

            <div className="p-3.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200 space-y-3">
              <div className="flex items-center gap-2">
                <div className="w-9 h-9 rounded-[4px] bg-[#010440] text-white flex items-center justify-center shrink-0">
                  <Headset className="w-4 h-4 text-[#99A637]" />
                </div>
                <div>
                  <div className="font-bold text-sm text-[#010440]">{submitted.ownerName}</div>
                  <div className="text-[11px] text-slate-600 font-mono">
                    {submitted.ownerPhone
                      ? `Direct Support: +91 ${submitted.ownerPhone}`
                      : "Support ticket logged successfully."}
                  </div>
                </div>
              </div>

              {(submitted.ownerPhone || submitted.whatsappNumber) && (
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
                  {submitted.ownerPhone && (
                    <a
                      href={`tel:+91${submitted.ownerPhone}`}
                      className="inline-flex items-center justify-center gap-2 px-3 py-2.5 rounded-[4px] bg-[#010440] hover:bg-[#3B4FBF] !text-white text-xs font-bold btn-tactile"
                    >
                      <PhoneCall className="w-3.5 h-3.5" />
                      Call {submitted.ownerPhone}
                    </a>
                  )}
                  {submitted.whatsappNumber && (
                    <a
                      href={`https://wa.me/${submitted.whatsappNumber}?text=${encodeURIComponent(
                        `Hi ${submitted.ownerName}, I submitted Ticket ${submitted.ticketCode} (${submitted.summary})${
                          storedUser ? ` — ${storedUser.name} (${storedUser.role})` : ""
                        }.`
                      )}`}
                      target="_blank"
                      rel="noopener noreferrer"
                      className="inline-flex items-center justify-center gap-2 px-3 py-2.5 rounded-[4px] bg-[#99A637] hover:bg-[#7d882b] !text-[#010440] text-xs font-bold btn-tactile"
                    >
                      <MessageCircle className="w-3.5 h-3.5" />
                      WhatsApp Support
                    </a>
                  )}
                </div>
              )}
            </div>

            <button
              type="button"
              onClick={dismissRuntimeBug}
              className="w-full py-2 rounded-[4px] border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-[#010440] font-semibold btn-tactile"
            >
              Done &amp; Close
            </button>
          </div>
        ) : (
          <form onSubmit={handleSubmit} onPaste={handlePaste} className="space-y-3.5 text-xs">
            {submitErr && (
              <div role="alert" className="p-2.5 rounded-[4px] bg-rose-50 border border-rose-200 text-rose-800 font-semibold">
                {submitErr}
              </div>
            )}

            {state.sourceType === "RUNTIME_BUG" && state.bugInfo && (
              <div className="p-3 rounded-[4px] bg-rose-50/70 border border-rose-200 space-y-1">
                <div className="text-[10px] font-bold uppercase text-rose-800">
                  Auto-Captured Error · {state.bugInfo.pageUrl}
                </div>
                <div className="font-mono text-[11px] text-[#010440] break-words">
                  {state.bugInfo.title}
                </div>
              </div>
            )}

            {!hasSession && (
              <>
                <input
                  type="text"
                  name="website"
                  tabIndex={-1}
                  autoComplete="off"
                  aria-hidden="true"
                  value={honeypot}
                  onChange={(e) => setHoneypot(e.target.value)}
                  className="sr-only"
                />
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                  <label className="space-y-1">
                    <span className="font-semibold text-[#010440] block">Your Name</span>
                    <input
                      type="text"
                      value={guestName}
                      onChange={(e) => setGuestName(e.target.value)}
                      placeholder="Optional"
                      className="w-full px-3 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white"
                    />
                  </label>
                  <label className="space-y-1">
                    <span className="font-semibold text-[#010440] block">Mobile Number</span>
                    <input
                      type="text"
                      value={guestPhone}
                      onChange={(e) => setGuestPhone(e.target.value)}
                      placeholder="Optional"
                      className="w-full px-3 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white"
                    />
                  </label>
                </div>
                {captchaCfg.enabled && captchaCfg.provider === "turnstile" && (
                  <div ref={captchaContainerRef} className="pt-1" />
                )}
              </>
            )}

            <label className="block space-y-1">
              <span className="font-semibold text-[#010440] block">
                {state.sourceType === "PROFILE_ENQUIRY" ? "Enquiry Subject *" : "Issue Title *"}
              </span>
              <input
                type="text"
                required
                value={title}
                onChange={(e) => setTitle(e.target.value)}
                placeholder={
                  state.sourceType === "PROFILE_ENQUIRY"
                    ? "e.g., Need help with timetable / report / login"
                    : "Brief summary of error"
                }
                className="w-full px-3 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white"
              />
            </label>

            <label className="block space-y-1">
              <span className="font-semibold text-[#010440] block">Details / Steps</span>
              <textarea
                rows={4}
                value={message}
                onChange={(e) => setMessage(e.target.value)}
                placeholder="Explain what you clicked or need help with (you can also press Ctrl+V to paste a screenshot)..."
                className="w-full px-3 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-[4px] bg-white"
              />
            </label>

            <div className="space-y-1.5">
              <span className="font-semibold text-[#010440] block">
                Screenshot Image (Upload or Ctrl+V Paste)
              </span>
              <div className="flex flex-wrap items-center gap-2">
                <input
                  ref={fileInputRef}
                  type="file"
                  accept="image/png,image/jpeg,image/webp"
                  onChange={(e) => attachScreenshot(e.target.files?.[0] || null)}
                  className="hidden"
                />
                <button
                  type="button"
                  onClick={() => fileInputRef.current?.click()}
                  className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200 hover:border-[#3B4FBF]/45 text-[#010440] font-semibold btn-tactile"
                >
                  <ImagePlus className="w-3.5 h-3.5 text-[#3B4FBF]" />
                  {screenshotFile ? "Change Screenshot" : "Attach Screenshot"}
                </button>
                {screenshotFile && (
                  <button
                    type="button"
                    onClick={() => attachScreenshot(null)}
                    className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-[4px] border border-rose-200 hover:border-rose-400 text-rose-700 font-semibold btn-tactile"
                  >
                    <Trash2 className="w-3 h-3" />
                    Remove
                  </button>
                )}
              </div>
              {screenshotPreview && (
                <div className="p-2 rounded-[4px] border border-slate-200 bg-[#F6F8FA]">
                  {/* eslint-disable-next-line @next/next/no-img-element */}
                  <img
                    src={screenshotPreview}
                    alt="Attached bug screenshot"
                    className="max-h-44 rounded-[4px] object-contain mx-auto"
                  />
                </div>
              )}
            </div>

            <div className="pt-2 flex items-center justify-end gap-2">
              <button
                type="button"
                onClick={closeSupportDrawer}
                className="px-4 py-2 rounded-[4px] border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-[#010440] font-semibold btn-tactile"
              >
                Cancel
              </button>
              <button
                type="submit"
                disabled={submitting}
                className="inline-flex items-center gap-1.5 px-4 py-2 rounded-[4px] bg-[#010440] hover:bg-[#3B4FBF] !text-white border-0 font-bold btn-tactile disabled:opacity-60"
              >
                <Send className="w-3.5 h-3.5" />
                {submitting ? "Submitting..." : "Submit Report"}
              </button>
            </div>
          </form>
        )}
      </SideDrawer>
    </>
  );
}
