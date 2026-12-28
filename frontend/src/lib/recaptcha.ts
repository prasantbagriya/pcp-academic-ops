import type { SupportCaptchaPublicConfig } from "./types";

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
      enterprise?: {
        ready: (cb: () => void) => void;
        execute: (siteKey: string, opts: { action: string }) => Promise<string>;
      };
    };
  }
}

export function loadCaptchaScript(cfg?: SupportCaptchaPublicConfig | null): void {
  if (typeof window === "undefined" || !cfg?.enabled || !cfg.site_key) return;

  if (cfg.provider === "recaptcha_enterprise") {
    if (window.grecaptcha?.enterprise) return;
    if (document.querySelector('script[data-pcp-captcha="recaptcha_enterprise"]')) return;
    const script = document.createElement("script");
    script.src = `https://www.google.com/recaptcha/enterprise.js?render=${encodeURIComponent(cfg.site_key)}`;
    script.async = true;
    script.defer = true;
    script.dataset.pcpCaptcha = "recaptcha_enterprise";
    document.head.appendChild(script);
    return;
  }

  if (cfg.provider === "recaptcha") {
    if (window.grecaptcha) return;
    if (document.querySelector('script[data-pcp-captcha="recaptcha"]')) return;
    const script = document.createElement("script");
    script.src = `https://www.google.com/recaptcha/api.js?render=${encodeURIComponent(cfg.site_key)}`;
    script.async = true;
    script.defer = true;
    script.dataset.pcpCaptcha = "recaptcha";
    document.head.appendChild(script);
  }
}

export async function executeCaptchaToken(
  cfg: SupportCaptchaPublicConfig | null | undefined,
  action: string,
  timeoutMs = 5000
): Promise<string> {
  if (typeof window === "undefined" || !cfg?.enabled || !cfg.site_key) return "";
  if (cfg.provider !== "recaptcha_enterprise" && cfg.provider !== "recaptcha") return "";

  const api =
    cfg.provider === "recaptcha_enterprise"
      ? window.grecaptcha?.enterprise
      : window.grecaptcha;

  if (!api) return "";

  return new Promise<string>((resolve) => {
    let settled = false;
    const finish = (tok: string) => {
      if (settled) return;
      settled = true;
      resolve(tok);
    };
    const timer = window.setTimeout(() => finish(""), timeoutMs);
    try {
      api.ready(() => {
        api
          .execute(cfg.site_key, { action })
          .then((tok) => {
            window.clearTimeout(timer);
            finish(tok || "");
          })
          .catch(() => {
            window.clearTimeout(timer);
            finish("");
          });
      });
    } catch {
      window.clearTimeout(timer);
      finish("");
    }
  });
}
