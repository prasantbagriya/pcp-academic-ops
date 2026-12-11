self.addEventListener("install", () => {
  self.skipWaiting();
});

self.addEventListener("activate", (event) => {
  event.waitUntil(self.clients.claim());
});

function formatChangesBody(data, fallbackBody) {
  const reason = data?.reason || fallbackBody || "Aapka schedule update hua hai.";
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
    body: "Aapka schedule update ho gaya hai.",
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
        data: { url: data.url || raw.url || "/teacher" },
      };
    } catch {
      payload.body = event.data.text();
    }
  }

  event.waitUntil(
    self.registration.showNotification(payload.title, {
      body: payload.body,
      icon: "/icon.svg",
      badge: "/icon.svg",
      data: payload.data,
    })
  );
});

self.addEventListener("notificationclick", (event) => {
  event.notification.close();
  const rawUrl = (event.notification.data && event.notification.data.url) || "/";
  const targetUrl = typeof rawUrl === "string" && rawUrl.startsWith("/") && !rawUrl.startsWith("//") ? rawUrl : "/";
  event.waitUntil(
    self.clients.matchAll({ type: "window", includeUncontrolled: true }).then((clientList) => {
      for (const client of clientList) {
        if ("focus" in client && client.url.includes(self.registration.scope)) {
          return client.navigate(targetUrl).then(() => client.focus());
        }
      }
      return self.clients.openWindow(targetUrl);
    })
  );
});
