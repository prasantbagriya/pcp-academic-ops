const STATIC_CACHE = "pcp-ops-static-v4";
const OFFLINE_URL = "/offline.html";
const PRECACHE_URLS = [
  "/icon.svg",
  "/icon-192.png",
  "/icon-512.png",
  "/icon-maskable-512.png",
  "/manifest.json",
  OFFLINE_URL,
];

self.addEventListener("install", (event) => {
  event.waitUntil(
    caches.open(STATIC_CACHE).then((cache) => cache.addAll(PRECACHE_URLS).catch(() => {}))
  );
  self.skipWaiting();
});

self.addEventListener("activate", (event) => {
  event.waitUntil(
    caches
      .keys()
      .then((keys) =>
        Promise.all(keys.filter((k) => k !== STATIC_CACHE).map((k) => caches.delete(k)))
      )
      .then(() => self.clients.claim())
  );
});

self.addEventListener("fetch", (event) => {
  const req = event.request;
  if (req.method !== "GET") return;
  const url = new URL(req.url);
  if (url.origin !== self.location.origin) return;
  if (url.pathname.startsWith("/api/") || url.pathname.startsWith("/sanctum/")) return;

  if (req.mode === "navigate") {
    event.respondWith(
      fetch(req).catch(() =>
        caches.match(OFFLINE_URL).then(
          (fallback) =>
            fallback ||
            new Response("Offline — please reconnect to continue.", {
              status: 503,
              headers: { "Content-Type": "text/plain; charset=utf-8" },
            })
        )
      )
    );
    return;
  }

  if (url.pathname.startsWith("/_next/static/")) {
    event.respondWith(
      caches.match(req).then(
        (cached) =>
          cached ||
          fetch(req).then((res) => {
            if (res.ok) {
              const copy = res.clone();
              caches.open(STATIC_CACHE).then((cache) => cache.put(req, copy)).catch(() => {});
            }
            return res;
          })
      )
    );
  }
});

function formatChangesBody(data, fallbackBody) {
  const reason = data?.reason || fallbackBody || "Your schedule has been updated.";
  const actor = data?.actor_name ? ` (By: ${data.actor_name})` : "";
  let changes = [];
  if (Array.isArray(data?.changes)) {
    changes = data.changes;
  } else if (typeof data?.changes_json === "string") {
    try {
      const parsed = JSON.parse(data.changes_json);
      if (Array.isArray(parsed)) changes = parsed;
    } catch {
      changes = [];
    }
  }
  if (changes.length === 0) {
    return `${reason}${actor}`;
  }
  const diffLines = changes
    .slice(0, 3)
    .map((c) => `${c.field}: ${c.old} → ${c.new}`)
    .join(" | ");
  return `${reason}\n${diffLines}${actor}`;
}

self.addEventListener("push", (event) => {
  let payload = {
    title: "PCP Academic Ops Update",
    body: "Your schedule has been updated.",
    data: { url: "/teacher" },
  };

  if (event.data) {
    try {
      const raw = event.data.json();
      const notif = raw.notification || {};
      const data = raw.data || raw;
      payload = {
        title: notif.title || raw.title || data.title || payload.title,
        body: formatChangesBody(data, notif.body || raw.body),
        data: {
          url: data.url || raw.url || "/",
          event_type: data.event_type || raw.event_type || "pcp-ops-alert",
          broadcast_id: data.broadcast_id || raw.broadcast_id || null,
        },
      };
    } catch {
      payload.body = event.data.text();
    }
  }

  const notifTag = payload.data?.broadcast_id
    ? `pcp-broadcast-${payload.data.broadcast_id}`
    : payload.data?.event_type || "pcp-ops-alert";

  event.waitUntil(
    self.registration.showNotification(payload.title, {
      body: payload.body,
      icon: "/icon-192.png",
      badge: "/icon-192.png",
      tag: notifTag,
      renotify: true,
      vibrate: [180, 90, 180],
      data: payload.data,
    })
  );
});

self.addEventListener("pushsubscriptionchange", (event) => {
  event.waitUntil(
    self.clients.matchAll({ type: "window", includeUncontrolled: true }).then((clientList) => {
      for (const client of clientList) {
        client.postMessage({ type: "PCP_PUSH_SUBSCRIPTION_CHANGED" });
      }
    })
  );
});

self.addEventListener("notificationclick", (event) => {
  event.notification.close();
  const rawUrl = (event.notification.data && event.notification.data.url) || "/";
  const targetUrl = typeof rawUrl === "string" && rawUrl.startsWith("/") && !rawUrl.startsWith("//") && !rawUrl.startsWith("/\\") ? rawUrl : "/";
  event.waitUntil(
    self.clients.matchAll({ type: "window", includeUncontrolled: true }).then((clientList) => {
      for (const client of clientList) {
        if ("focus" in client && client.url.includes(self.registration.scope)) {
          if ("navigate" in client && typeof client.navigate === "function") {
            return client.navigate(targetUrl).then((navClient) => (navClient || client).focus());
          }
          return client.focus();
        }
      }
      return self.clients.openWindow(targetUrl);
    })
  );
});
