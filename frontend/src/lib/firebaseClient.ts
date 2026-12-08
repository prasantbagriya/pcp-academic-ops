import { getApps, initializeApp, type FirebaseApp } from "firebase/app";
import {
  getAuth,
  RecaptchaVerifier,
  signInWithPhoneNumber,
  type ConfirmationResult,
} from "firebase/auth";
import { getMessaging, getToken, onMessage } from "firebase/messaging";
import { apiRequest } from "./api";
import type { ClientConfigResponse, FirebasePublicConfig } from "./types";

const DEFAULT_VAPID_PUBLIC_KEY =
  "BHtIyujiPnevX63uqPqDVxUWXH8dcmdXQ89itZVMgjegS4yMzb1bLQnWI7pcSWdYIU-Nkm735_wN2yRzNKA7cdU";
const DEFAULT_SENDER_ID = "811192298061";

let cachedClientConfig: ClientConfigResponse | null = null;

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
  const appId = process.env.NEXT_PUBLIC_FIREBASE_APP_ID || serverCfg?.app_id || "";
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
    appId,
    messagingSenderId,
    vapidKey,
    hasFullWebConfig: Boolean(apiKey && projectId && appId),
  };
}

function getOrInitFirebaseApp(serverCfg?: FirebasePublicConfig | null): FirebaseApp | null {
  const cfg = resolveFirebaseWebConfig(serverCfg);
  if (!cfg.hasFullWebConfig) return null;

  if (getApps().length > 0) {
    return getApps()[0];
  }

  return initializeApp({
    apiKey: cfg.apiKey,
    authDomain: cfg.authDomain || `${cfg.projectId}.firebaseapp.com`,
    projectId: cfg.projectId,
    messagingSenderId: cfg.messagingSenderId,
    appId: cfg.appId,
  });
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
        let sub = await registration.pushManager.getSubscription();
        if (!sub) {
          sub = await registration.pushManager.subscribe({
            userVisibleOnly: true,
            applicationServerKey: urlBase64ToUint8Array(resolved.vapidKey),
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

  const finalEndpoint =
    endpoint ||
    (fcmToken
      ? `https://fcm.googleapis.com/fcm/send/${fcmToken}`
      : `${window.location.origin}/push-device/in-app`);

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

export function listenForegroundFcmMessages(
  onNotify: (title: string, body: string) => void
): () => void {
  let unsubscribe = () => {};
  void fetchClientConfig()
    .then((cfg) => {
      const fbApp = getOrInitFirebaseApp(cfg.firebase);
      if (!fbApp) return;
      const messaging = getMessaging(fbApp);
      unsubscribe = onMessage(messaging, (payload) => {
        const title = payload.notification?.title || payload.data?.title || "PCP Schedule Update";
        const reason = payload.data?.reason || payload.notification?.body || "Schedule updated.";
        onNotify(title, reason);
      });
    })
    .catch(() => {});

  return () => unsubscribe();
}

export async function startFirebasePhoneOtp(
  e164Phone: string,
  recaptchaContainerId: string,
  serverCfg?: FirebasePublicConfig | null
): Promise<ConfirmationResult> {
  const fbApp = getOrInitFirebaseApp(serverCfg);
  if (!fbApp) {
    throw new Error(
      "Firebase Web configuration (API Key, Project ID, App ID) is not yet configured on the server."
    );
  }
  const auth = getAuth(fbApp);
  const verifier = new RecaptchaVerifier(auth, recaptchaContainerId, {
    size: "invisible",
  });
  return signInWithPhoneNumber(auth, e164Phone, verifier);
}
