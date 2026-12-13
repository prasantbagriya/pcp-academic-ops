import { getApps, initializeApp, type FirebaseApp } from "firebase/app";
import {
  getAuth,
  RecaptchaVerifier,
  signInWithPhoneNumber,
  type ConfirmationResult,
} from "firebase/auth";
import { getMessaging, getToken, deleteToken, onMessage } from "firebase/messaging";
import { apiRequest, getStoredUser } from "./api";
import type { ClientConfigResponse, FirebasePublicConfig } from "./types";

const DEFAULT_VAPID_PUBLIC_KEY =
  "BIOYyGqXWdoidPPEydvXqye2nGmWPjdTycPouCut7PQPLqwD80jsJ9CQ7LMIJ-sa25IQWnSbmGgbqXzeutHETR0";
const DEFAULT_SENDER_ID = "1049460003770";

let cachedClientConfig: ClientConfigResponse | null = null;
let activeRecaptchaVerifier: RecaptchaVerifier | null = null;
let analyticsInitStarted = false;

export async function fetchClientConfig(): Promise<ClientConfigResponse> {
  if (cachedClientConfig) return cachedClientConfig;
  const res = await apiRequest<{ success: boolean; data: ClientConfigResponse }>(
    "/auth/client-config"
  );
  cachedClientConfig = res.data;
  return res.data;
}

export function resolveFirebaseWebConfig(serverCfg?: FirebasePublicConfig | null) {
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
  const messagingSenderId =
    process.env.NEXT_PUBLIC_FIREBASE_SENDER_ID ||
    serverCfg?.sender_id ||
    DEFAULT_SENDER_ID;
  const vapidKey =
    process.env.NEXT_PUBLIC_FIREBASE_VAPID_KEY ||
    serverCfg?.vapid_public_key ||
    DEFAULT_VAPID_PUBLIC_KEY;

  return {
    apiKey,
    authDomain,
    projectId,
    storageBucket,
    appId,
    measurementId,
    messagingSenderId,
    vapidKey,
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

function getOrInitFirebaseApp(serverCfg?: FirebasePublicConfig | null): FirebaseApp | null {
  const cfg = resolveFirebaseWebConfig(serverCfg);
  if (!cfg.hasFullWebConfig) return null;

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

export function initFirebaseClient(serverCfg?: FirebasePublicConfig | null): void {
  getOrInitFirebaseApp(serverCfg);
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

export async function subscribeBrowserAndFcmPush(): Promise<{
  mode: "fcm" | "vapid" | "in_app";
  message: string;
}> {
  const clientCfg = await fetchClientConfig().catch(() => null);
  const resolved = resolveFirebaseWebConfig(clientCfg?.firebase);

  if (typeof Notification !== "undefined" && Notification.permission !== "granted") {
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

    // 1. Try Firebase Messaging token if full Firebase Web config is present
    const fbApp = getOrInitFirebaseApp(clientCfg?.firebase);
    if (fbApp) {
      try {
        const messaging = getMessaging(fbApp);
        const token = await getToken(messaging, {
          vapidKey: resolved.vapidKey,
          serviceWorkerRegistration: registration,
        });
        if (token) {
          fcmToken = token;
        }
      } catch {
        // Fallback to native PushManager VAPID below
      }
    }

    // 2. Native Web Push PushManager subscription with Web Push Certificate VAPID key
    if (!fcmToken && "pushManager" in registration) {
      try {
        const expectedAppKey = urlBase64ToUint8Array(resolved.vapidKey);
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
        endpoint = sub.endpoint;
        keys = {
          p256dh: subJson.keys?.p256dh,
          auth: subJson.keys?.auth,
        };
      } catch {
        // Browser may restrict PushManager on local HTTP or private mode; fall back cleanly
      }
    }
  }

  const uid = getStoredUser()?.id ?? "guest";
  const finalEndpoint =
    endpoint ||
    (fcmToken
      ? `https://fcm.googleapis.com/fcm/send/${fcmToken}`
      : `${window.location.origin}/push-device/in-app/${uid}`);

  await apiRequest("/push-subscriptions", {
    method: "POST",
    body: JSON.stringify({
      endpoint: finalEndpoint,
      fcm_token: fcmToken || null,
      keys: keys || { p256dh: resolved.vapidKey, auth: "vapid-registered" },
    }),
  });

  if (fcmToken) {
    return { mode: "fcm", message: "FCM v1 & VAPID push alerts enabled on this device." };
  }
  if (endpoint) {
    return { mode: "vapid", message: "Browser Web Push (VAPID) registered on this device." };
  }
  return { mode: "in_app", message: "In-app push & audit feed enabled on this device." };
}

export async function unsubscribeBrowserAndFcmPush(): Promise<void> {
  if (typeof window === "undefined") return;
  const uid = getStoredUser()?.id ?? "guest";
  let endpoint: string | null = null;
  let fcmToken: string | null = null;

  try {
    if (typeof Notification !== "undefined" && Notification.permission === "granted") {
      const clientCfg = await fetchClientConfig().catch(() => null);
      const fbApp = getOrInitFirebaseApp(clientCfg?.firebase);
      if (fbApp) {
        const messaging = getMessaging(fbApp);
        const tok = await getToken(messaging).catch(() => null);
        if (tok) {
          fcmToken = tok;
          await deleteToken(messaging).catch(() => {});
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
  let disposed = false;
  let unsubscribe = () => {};
  void fetchClientConfig()
    .then((cfg) => {
      if (disposed) return;
      const fbApp = getOrInitFirebaseApp(cfg.firebase);
      if (!fbApp) return;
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
  const fbApp = getOrInitFirebaseApp(serverCfg);
  if (!fbApp) {
    throw new Error(
      "Firebase mobile authentication is not enabled on the server yet. Please use Email OTP reset."
    );
  }
  clearFirebaseRecaptcha();
  if (typeof document !== "undefined") {
    const container = document.getElementById(recaptchaContainerId);
    if (container) container.innerHTML = "";
  }
  const auth = getAuth(fbApp);
  activeRecaptchaVerifier = new RecaptchaVerifier(auth, recaptchaContainerId, {
    size: "invisible",
  });
  return signInWithPhoneNumber(auth, e164Phone, activeRecaptchaVerifier);
}
