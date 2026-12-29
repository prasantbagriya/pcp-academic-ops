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
      reset?: (id?: string) => void;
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

const scriptLoadPromises = new Map<string, Promise<boolean>>();

export function loadCaptchaScript(cfg?: SupportCaptchaPublicConfig | null): Promise<boolean> {
  if (typeof window === "undefined" || !cfg?.enabled || !cfg.site_key) {
    return Promise.resolve(false);
  }

  if (cfg.provider === "recaptcha_enterprise") {
    if (window.grecaptcha?.enterprise) return Promise.resolve(true);
    const cacheKey = `recaptcha_enterprise:${cfg.site_key}`;
    const existingPromise = scriptLoadPromises.get(cacheKey);
    if (existingPromise) return existingPromise;

    const existingScript = document.querySelector<HTMLScriptElement>(
      'script[data-pcp-captcha="recaptcha_enterprise"]'
    );
    const p = new Promise<boolean>((resolve) => {
      const done = (ok: boolean) => {
        if (!ok) scriptLoadPromises.delete(cacheKey);
        resolve(ok);
      };
      if (existingScript) {
        if (window.grecaptcha?.enterprise) {
          done(true);
          return;
        }
        existingScript.addEventListener("load", () => done(Boolean(window.grecaptcha?.enterprise)), { once: true });
        existingScript.addEventListener("error", () => done(false), { once: true });
        return;
      }
      const script = document.createElement("script");
      script.src = `https://www.google.com/recaptcha/enterprise.js?render=${encodeURIComponent(cfg.site_key)}`;
      script.async = true;
      script.defer = true;
      script.dataset.pcpCaptcha = "recaptcha_enterprise";
      script.onload = () => done(Boolean(window.grecaptcha?.enterprise));
      script.onerror = () => done(false);
      document.head.appendChild(script);
    });
    scriptLoadPromises.set(cacheKey, p);
    return p;
  }

  if (cfg.provider === "recaptcha") {
    if (window.grecaptcha) return Promise.resolve(true);
    const cacheKey = `recaptcha:${cfg.site_key}`;
    const existingPromise = scriptLoadPromises.get(cacheKey);
    if (existingPromise) return existingPromise;

    const existingScript = document.querySelector<HTMLScriptElement>(
      'script[data-pcp-captcha="recaptcha"]'
    );
    const p = new Promise<boolean>((resolve) => {
      const done = (ok: boolean) => {
        if (!ok) scriptLoadPromises.delete(cacheKey);
        resolve(ok);
      };
      if (existingScript) {
        if (window.grecaptcha) {
          done(true);
          return;
        }
        existingScript.addEventListener("load", () => done(Boolean(window.grecaptcha)), { once: true });
        existingScript.addEventListener("error", () => done(false), { once: true });
        return;
      }
      const script = document.createElement("script");
      script.src = `https://www.google.com/recaptcha/api.js?render=${encodeURIComponent(cfg.site_key)}`;
      script.async = true;
      script.defer = true;
      script.dataset.pcpCaptcha = "recaptcha";
      script.onload = () => done(Boolean(window.grecaptcha));
      script.onerror = () => done(false);
      document.head.appendChild(script);
    });
    scriptLoadPromises.set(cacheKey, p);
    return p;
  }

  return Promise.resolve(false);
}

export async function executeCaptchaToken(
  cfg: SupportCaptchaPublicConfig | null | undefined,
  action: string,
  timeoutMs = 5000
): Promise<string> {
  if (typeof window === "undefined" || !cfg?.enabled || !cfg.site_key) return "";
  if (cfg.provider !== "recaptcha_enterprise" && cfg.provider !== "recaptcha") return "";

  const start = Date.now();
  let api =
    cfg.provider === "recaptcha_enterprise"
      ? window.grecaptcha?.enterprise
      : window.grecaptcha;

  if (!api) {
    // Wait for script load up to remaining timeout budget so fast submits on slow networks succeed.
    await Promise.race([
      loadCaptchaScript(cfg),
      new Promise<boolean>((resolve) => window.setTimeout(() => resolve(false), timeoutMs)),
    ]);
    api =
      cfg.provider === "recaptcha_enterprise"
        ? window.grecaptcha?.enterprise
        : window.grecaptcha;
  }

  if (!api) return "";

  const remainingMs = Math.max(500, timeoutMs - (Date.now() - start));

  return new Promise<string>((resolve) => {
    let settled = false;
    const finish = (tok: string) => {
      if (settled) return;
      settled = true;
      resolve(tok);
    };
    const timer = window.setTimeout(() => finish(""), remainingMs);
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
