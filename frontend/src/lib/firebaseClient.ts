import type { FirebaseApp } from "firebase/app";
import type { ConfirmationResult, RecaptchaVerifier } from "firebase/auth";
import { apiRequest, getStoredUser } from "./api";
import { isCapacitorNativeApp } from "./nativeBiometric";
import type { ClientConfigResponse, FirebasePublicConfig } from "./types";

const DEFAULT_VAPID_PUBLIC_KEY =
  "BIOYyGqXWdoidPPEydvXqye2nGmWPjdTycPouCut7PQPLqwD80jsJ9CQ7LMIJ-sa25IQWnSbmGgbqXzeutHETR0";
const DEFAULT_SENDER_ID = "1049460003770";

let cachedClientConfig: ClientConfigResponse | null = null;
let inFlightClientConfigPromise: Promise<ClientConfigResponse> | null = null;
let activeRecaptchaVerifier: RecaptchaVerifier | null = null;
let analyticsInitStarted = false;
let appCheckInitPromise: Promise<void> | null = null;

export async function fetchClientConfig(forceRefresh = false): Promise<ClientConfigResponse> {
  if (cachedClientConfig && !forceRefresh) return cachedClientConfig;
  if (inFlightClientConfigPromise && !forceRefresh) return inFlightClientConfigPromise;

  const promise = apiRequest<{ success: boolean; data: ClientConfigResponse }>(
    "/auth/client-config",
    {
      timeoutMs: 10000,
      skipAuthRedirect: true,
      skipBugReport: true,
    }
  )
    .then((res) => {
      cachedClientConfig = res.data;
      return res.data;
    })
    .finally(() => {
      if (inFlightClientConfigPromise === promise) {
        inFlightClientConfigPromise = null;
      }
    });

  inFlightClientConfigPromise = promise;
  return promise;
}

export function resolveFirebaseWebConfig(serverCfg?: FirebasePublicConfig | null, serverWebPushVapidKey?: string | null) {
  const apiKey = process.env.NEXT_PUBLIC_FIREBASE_API_KEY || serverCfg?.api_key || "";
  const authDomain =
    process.env.NEXT_PUBLIC_FIREBASE_AUTH_DOMAIN || serverCfg?.auth_domain || "";
  const projectId =
    process.env.NEXT_PUBLIC_FIREBASE_PROJECT_ID || serverCfg?.project_id || "";
  const storageBucket =
    process.env.NEXT_PUBLIC_FIREBASE_STORAGE_BUCKET || serverCfg?.storage_bucket || "";
  const appId = process.env.NEXT_PUBLIC_FIREBASE_APP_ID || serverCfg?.app_id || "";
  const measurementId =
    process.env.NEXT_PUBLIC_FIREBASE_MEASUREMENT_ID || serverCfg?.measurement_id || "";
  const appCheckSiteKey =
    process.env.NEXT_PUBLIC_FIREBASE_APP_CHECK_SITE_KEY ||
    serverCfg?.app_check_site_key ||
    "";
  const appCheckProvider =
    process.env.NEXT_PUBLIC_FIREBASE_APP_CHECK_PROVIDER ||
    serverCfg?.app_check_provider ||
    "recaptcha_v3";
  const messagingSenderId =
    process.env.NEXT_PUBLIC_FIREBASE_SENDER_ID ||
    serverCfg?.sender_id ||
    DEFAULT_SENDER_ID;
  const vapidKey =
    serverCfg?.vapid_public_key ||
    process.env.NEXT_PUBLIC_FIREBASE_VAPID_KEY ||
    DEFAULT_VAPID_PUBLIC_KEY;
  const webPushVapidKey =
    serverWebPushVapidKey ||
    vapidKey;

  return {
    apiKey,
    authDomain,
    projectId,
    storageBucket,
    appId,
    measurementId,
    appCheckSiteKey,
    appCheckProvider,
    messagingSenderId,
    vapidKey,
    webPushVapidKey,
    hasFullWebConfig: Boolean(apiKey && projectId && appId),
  };
}

function initFirebaseAnalyticsSafely(app: FirebaseApp, measurementId: string): void {
  if (analyticsInitStarted || typeof window === "undefined" || !measurementId) return;
  analyticsInitStarted = true;
  void import("firebase/analytics")
    .then(async ({ getAnalytics, isSupported }) => {
      if (await isSupported()) {
        getAnalytics(app);
      }
    })
    .catch(() => {
      // Analytics may be blocked by privacy extensions or unsupported browsers
    });
}

function initFirebaseAppCheckSafely(
  app: FirebaseApp,
  siteKey: string,
  providerKind: string
): Promise<void> {
  if (typeof window === "undefined" || !siteKey) {
    return Promise.resolve();
  }
  if (appCheckInitPromise) {
    return appCheckInitPromise;
  }
  appCheckInitPromise = import("firebase/app-check")
    .then(({ initializeAppCheck, ReCaptchaEnterpriseProvider, ReCaptchaV3Provider }) => {
      const provider =
        providerKind === "enterprise"
          ? new ReCaptchaEnterpriseProvider(siteKey)
          : new ReCaptchaV3Provider(siteKey);
      initializeAppCheck(app, {
        provider,
        isTokenAutoRefreshEnabled: true,
      });
    })
    .catch(() => {
      // Allow a subsequent retry if lazy chunk loading fails transiently
      appCheckInitPromise = null;
    });
  return appCheckInitPromise;
}

async function getOrInitFirebaseApp(serverCfg?: FirebasePublicConfig | null): Promise<FirebaseApp | null> {
  const cfg = resolveFirebaseWebConfig(serverCfg);
  if (!cfg.hasFullWebConfig) return null;

  const { getApps, initializeApp } = await import("firebase/app");
  const app =
    getApps().length > 0
      ? getApps()[0]
      : initializeApp({
          apiKey: cfg.apiKey,
          authDomain: cfg.authDomain || `${cfg.projectId}.firebaseapp.com`,
          projectId: cfg.projectId,
          ...(cfg.storageBucket ? { storageBucket: cfg.storageBucket } : {}),
          messagingSenderId: cfg.messagingSenderId,
          appId: cfg.appId,
          ...(cfg.measurementId ? { measurementId: cfg.measurementId } : {}),
        });

  if (cfg.appCheckSiteKey) {
    await initFirebaseAppCheckSafely(app, cfg.appCheckSiteKey, cfg.appCheckProvider);
  }

  if (cfg.measurementId) {
    initFirebaseAnalyticsSafely(app, cfg.measurementId);
  }

  return app;
}

function isSameVapidKey(sub: PushSubscription, expected: Uint8Array<ArrayBuffer>): boolean {
  const existing = sub.options?.applicationServerKey;
  if (!existing) return true;
  const view = new Uint8Array(existing);
  if (view.length !== expected.length) return false;
  for (let i = 0; i < expected.length; i++) {
    if (view[i] !== expected[i]) return false;
  }
  return true;
}

async function isWebMessagingSupported(): Promise<boolean> {
  if (typeof window === "undefined" || isCapacitorNativeApp()) return false;
  try {
    const { isSupported } = await import("firebase/messaging");
    return await isSupported();
  } catch {
    return false;
  }
}

export function initFirebaseClient(serverCfg?: FirebasePublicConfig | null): void {
  void getOrInitFirebaseApp(serverCfg);
}

function urlBase64ToUint8Array(base64String: string): Uint8Array<ArrayBuffer> {
  const padding = "=".repeat((4 - (base64String.length % 4)) % 4);
  const base64 = (base64String + padding).replace(/-/g, "+").replace(/_/g, "/");
  const rawData = window.atob(base64);
  const buffer = new ArrayBuffer(rawData.length);
  const outputArray = new Uint8Array(buffer);
  for (let i = 0; i < rawData.length; i++) {
    outputArray[i] = rawData.charCodeAt(i);
  }
  return outputArray;
}

function isIosNonStandalone(): boolean {
  if (typeof window === "undefined" || typeof navigator === "undefined") return false;
  const ua = navigator.userAgent || "";
  const isIos = /iPad|iPhone|iPod/.test(ua) || (navigator.platform === "MacIntel" && navigator.maxTouchPoints > 1);
  if (!isIos) return false;
  const navWithStandalone = window.navigator as Navigator & { standalone?: boolean };
  const isStandalone =
    Boolean(navWithStandalone.standalone) ||
    window.matchMedia?.("(display-mode: standalone)")?.matches;
  return !isStandalone;
}

type CapacitorPushHandle = {
  remove: () => Promise<void>;
};

type CapacitorPushPlugin = {
  checkPermissions: () => Promise<{ receive: "prompt" | "prompt-with-rationale" | "granted" | "denied" }>;
  requestPermissions: () => Promise<{ receive: "prompt" | "prompt-with-rationale" | "granted" | "denied" }>;
  register: () => Promise<void>;
  addListener: (
    eventName: "registration" | "registrationError",
    callback: (payload: { value?: string; error?: string }) => void
  ) => Promise<CapacitorPushHandle>;
};

function getNativePushPlugin(): CapacitorPushPlugin | null {
  if (typeof window === "undefined" || !isCapacitorNativeApp()) return null;
  const cap = (window as unknown as {
    Capacitor?: { Plugins?: { PushNotifications?: CapacitorPushPlugin } };
  }).Capacitor;
  const plugin = cap?.Plugins?.PushNotifications;
  return plugin && typeof plugin.register === "function" ? plugin : null;
}

async function registerNativeFcmToken(requestPermission: boolean): Promise<string | null> {
  const plugin = getNativePushPlugin();
  if (!plugin) return null;

  const perm = await plugin.checkPermissions();
  let receive = perm?.receive ?? "prompt";
  if (receive !== "granted") {
    if (!requestPermission) return null;
    const req = await plugin.requestPermissions();
    receive = req?.receive ?? "denied";
    if (receive !== "granted") {
      throw new Error("Notification permission was denied in app settings.");
    }
  }

  const token = await new Promise<string>((resolve, reject) => {
    let settled = false;
    const handles: CapacitorPushHandle[] = [];
    const cleanup = () => {
      for (const h of handles) {
        void h.remove().catch(() => {});
      }
    };
    const timer = window.setTimeout(() => {
      if (settled) return;
      settled = true;
      cleanup();
      reject(new Error("Timed out waiting for mobile push token."));
    }, 12000);

    void Promise.all([
      plugin.addListener("registration", (payload) => {
        if (settled) return;
        const val = typeof payload?.value === "string" ? payload.value.trim() : "";
        if (!val) return;
        settled = true;
        window.clearTimeout(timer);
        cleanup();
        resolve(val);
      }),
      plugin.addListener("registrationError", (payload) => {
        if (settled) return;
        settled = true;
        window.clearTimeout(timer);
        cleanup();
        reject(new Error(payload?.error || "Mobile push registration failed."));
      }),
    ])
      .then((added) => {
        handles.push(...added);
        return plugin.register();
      })
      .catch((err) => {
        if (settled) return;
        settled = true;
        window.clearTimeout(timer);
        cleanup();
        reject(err instanceof Error ? err : new Error("Mobile push registration failed."));
      });
  });

  await apiRequest("/push-subscriptions", {
    method: "POST",
    body: JSON.stringify({
      endpoint: `https://fcm.googleapis.com/fcm/send/${token}`,
      fcm_token: token,
      content_encoding: "fcm",
      keys: null,
    }),
  });
  return token;
}

export async function syncGrantedMobilePushSilently(): Promise<boolean> {
  if (typeof window === "undefined") {
    return false;
  }

  if (isCapacitorNativeApp()) {
    try {
      const token = await registerNativeFcmToken(false);
      return Boolean(token);
    } catch {
      return false;
    }
  }

  if (
    typeof Notification === "undefined" ||
    Notification.permission !== "granted" ||
    !("serviceWorker" in navigator)
  ) {
    return false;
  }

  try {
    const clientCfg = await fetchClientConfig(true);
    const resolved = resolveFirebaseWebConfig(clientCfg.firebase, clientCfg.web_push_vapid_public_key);
    const registration = await navigator.serviceWorker.register("/sw.js");
    await navigator.serviceWorker.ready;
    if (!("pushManager" in registration)) return false;

    const expectedAppKey = urlBase64ToUint8Array(resolved.webPushVapidKey);
    let sub = await registration.pushManager.getSubscription();
    if (sub && !isSameVapidKey(sub, expectedAppKey)) {
      await sub.unsubscribe().catch(() => {});
      sub = null;
    }
    if (!sub) {
      sub = await registration.pushManager.subscribe({
        userVisibleOnly: true,
        applicationServerKey: expectedAppKey,
      });
    }
    const subJson = sub.toJSON();
    if (!sub.endpoint || !subJson.keys?.p256dh || !subJson.keys?.auth) {
      return false;
    }

    await apiRequest("/push-subscriptions", {
      method: "POST",
      body: JSON.stringify({
        endpoint: sub.endpoint,
        content_encoding: "aes128gcm",
        keys: {
          p256dh: subJson.keys.p256dh,
          auth: subJson.keys.auth,
        },
      }),
    });
    return true;
  } catch {
    return false;
  }
}

export async function subscribeBrowserAndFcmPush(): Promise<{
  mode: "fcm" | "vapid" | "in_app";
  message: string;
}> {
  if (isCapacitorNativeApp()) {
    const token = await registerNativeFcmToken(true);
    if (!token) {
      throw new Error("Native mobile push plugin is unavailable in this app build.");
    }
    return { mode: "fcm", message: "Mobile app push alerts enabled on this device." };
  }

  if (isIosNonStandalone()) {
    throw new Error(
      "On iPhone/iPad: first tap Share → Add to Home Screen, open the PCP Ops app icon, then tap Enable Device Push."
    );
  }

  if (typeof window !== "undefined" && !window.isSecureContext) {
    throw new Error("Mobile Web Push requires HTTPS. Open the HTTPS site URL to enable phone alerts.");
  }

  const clientCfg = await fetchClientConfig(true).catch(() => null);
  const resolved = resolveFirebaseWebConfig(clientCfg?.firebase, clientCfg?.web_push_vapid_public_key);

  if (typeof Notification === "undefined") {
    throw new Error("This browser does not support Web Push notifications. Install the PWA on Chrome/Safari.");
  }

  if (Notification.permission !== "granted") {
    const perm = await Notification.requestPermission();
    if (perm !== "granted") {
      throw new Error("Notification permission was denied in this browser.");
    }
  }

  let endpoint: string | undefined;
  let keys: { p256dh?: string; auth?: string } | undefined;
  let fcmToken: string | undefined;

  if ("serviceWorker" in navigator) {
    const registration = await navigator.serviceWorker.register("/sw.js");
    await navigator.serviceWorker.ready;

    // 1. Native RFC 8291 Web Push PushManager subscription (works on Android Chrome PWA, iOS 16.4+ Safari PWA & Desktop)
    if ("pushManager" in registration) {
      try {
        const expectedAppKey = urlBase64ToUint8Array(resolved.webPushVapidKey);
        let sub = await registration.pushManager.getSubscription();
        if (sub && !isSameVapidKey(sub, expectedAppKey)) {
          await sub.unsubscribe().catch(() => {});
          sub = null;
        }
        if (!sub) {
          sub = await registration.pushManager.subscribe({
            userVisibleOnly: true,
            applicationServerKey: expectedAppKey,
          });
        }
        const subJson = sub.toJSON();
        if (sub.endpoint && subJson.keys?.p256dh && subJson.keys?.auth) {
          endpoint = sub.endpoint;
          keys = {
            p256dh: subJson.keys.p256dh,
            auth: subJson.keys.auth,
          };
        }
      } catch {
        // Fallback below
      }
    }

    // 2. Also use Firebase Messaging ONLY when browser Web Push/FCM is supported and server FCM v1 is configured
    if (!endpoint && clientCfg?.fcm_v1_ready && (await isWebMessagingSupported())) {
      const fbApp = await getOrInitFirebaseApp(clientCfg?.firebase);
      if (fbApp) {
        try {
          const { getMessaging, getToken } = await import("firebase/messaging");
          const messaging = getMessaging(fbApp);
          const token = await getToken(messaging, {
            vapidKey: resolved.vapidKey,
            serviceWorkerRegistration: registration,
          });
          if (token) {
            fcmToken = token;
          }
        } catch {
          // Fallback below
        }
      }
    }
  }

  if (!endpoint && !fcmToken) {
    throw new Error(
      "Mobile push service unavailable in this browser session. Install as Home Screen PWA on Chrome/Safari HTTPS and retry."
    );
  }

  const finalEndpoint = endpoint || `https://fcm.googleapis.com/fcm/send/${fcmToken}`;

  await apiRequest("/push-subscriptions", {
    method: "POST",
    body: JSON.stringify({
      endpoint: finalEndpoint,
      fcm_token: fcmToken || null,
      content_encoding: fcmToken ? "fcm" : "aes128gcm",
      keys,
    }),
  });

  if (fcmToken) {
    return { mode: "fcm", message: "Mobile FCM push alerts enabled on this device." };
  }
  return { mode: "vapid", message: "Mobile PWA Web Push alerts enabled on this device." };
}

export async function unsubscribeBrowserAndFcmPush(): Promise<void> {
  if (typeof window === "undefined") return;
  const uid = getStoredUser()?.id ?? "guest";
  let endpoint: string | null = null;
  let fcmToken: string | null = null;

  try {
    if (
      typeof Notification !== "undefined" &&
      Notification.permission === "granted" &&
      (await isWebMessagingSupported())
    ) {
      const clientCfg = await fetchClientConfig().catch(() => null);
      if (clientCfg?.fcm_v1_ready) {
        const fbApp = await getOrInitFirebaseApp(clientCfg.firebase);
        if (fbApp) {
          const { getMessaging, getToken, deleteToken } = await import("firebase/messaging");
          const messaging = getMessaging(fbApp);
          const tok = await getToken(messaging).catch(() => null);
          if (tok) {
            fcmToken = tok;
            await deleteToken(messaging).catch(() => {});
          }
        }
      }
    }
    if ("serviceWorker" in navigator) {
      const reg = await navigator.serviceWorker.getRegistration();
      if (reg && "pushManager" in reg) {
        const sub = await reg.pushManager.getSubscription();
        if (sub) {
          endpoint = sub.endpoint;
          await sub.unsubscribe().catch(() => {});
        }
      }
    }
  } catch {
    // non-fatal during logout
  }

  await apiRequest("/push-subscriptions", {
    method: "DELETE",
    body: JSON.stringify({
      endpoint: endpoint || (fcmToken ? null : `${window.location.origin}/push-device/in-app/${uid}`),
      fcm_token: fcmToken,
    }),
  }).catch(() => {});
}

export function listenForegroundFcmMessages(
  onNotify: (title: string, body: string) => void
): () => void {
  if (typeof window === "undefined" || isCapacitorNativeApp()) {
    return () => {};
  }
  let disposed = false;
  let unsubscribe = () => {};
  void fetchClientConfig()
    .then(async (cfg) => {
      if (disposed || !cfg.fcm_v1_ready) return;
      if (!(await isWebMessagingSupported()) || disposed) return;
      const fbApp = await getOrInitFirebaseApp(cfg.firebase);
      if (!fbApp || disposed) return;
      const { getMessaging, onMessage } = await import("firebase/messaging");
      if (disposed) return;
      const messaging = getMessaging(fbApp);
      const stop = onMessage(messaging, (payload) => {
        const title = payload.notification?.title || payload.data?.title || "PCP Schedule Update";
        const reason = payload.data?.reason || payload.notification?.body || "Schedule updated.";
        onNotify(title, reason);
      });
      if (disposed) {
        stop();
      } else {
        unsubscribe = stop;
      }
    })
    .catch(() => {});

  return () => {
    disposed = true;
    unsubscribe();
  };
}

export function clearFirebaseRecaptcha(): void {
  if (activeRecaptchaVerifier) {
    try {
      activeRecaptchaVerifier.clear();
    } catch {
      // ignore stale DOM clear
    }
    activeRecaptchaVerifier = null;
  }
}

export async function startFirebasePhoneOtp(
  e164Phone: string,
  recaptchaContainerId: string,
  serverCfg?: FirebasePublicConfig | null
): Promise<ConfirmationResult> {
  const fbApp = await getOrInitFirebaseApp(serverCfg);
  if (!fbApp) {
    throw new Error(
      "Firebase mobile authentication is not enabled on the server yet. Please contact Super Admin."
    );
  }
  clearFirebaseRecaptcha();
  if (typeof document !== "undefined") {
    const container = document.getElementById(recaptchaContainerId);
    if (container) container.innerHTML = "";
  }
  const { getAuth, RecaptchaVerifier, signInWithPhoneNumber } = await import("firebase/auth");
  const auth = getAuth(fbApp);
  activeRecaptchaVerifier = new RecaptchaVerifier(auth, recaptchaContainerId, {
    size: "invisible",
  });
  return signInWithPhoneNumber(auth, e164Phone, activeRecaptchaVerifier);
}
