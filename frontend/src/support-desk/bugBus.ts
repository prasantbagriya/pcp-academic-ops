"use client";

export type SupportSourceType = "RUNTIME_BUG" | "PROFILE_ENQUIRY";

export interface CapturedBugInfo {
  title: string;
  details: string;
  pageUrl: string;
  technicalContext: Record<string, unknown>;
  capturedAt: string;
}

export interface SupportDeskState {
  bugActive: boolean;
  drawerOpen: boolean;
  sourceType: SupportSourceType;
  bugInfo: CapturedBugInfo | null;
}

type Listener = (state: SupportDeskState) => void;

let currentState: SupportDeskState = {
  bugActive: false,
  drawerOpen: false,
  sourceType: "RUNTIME_BUG",
  bugInfo: null,
};

const listeners = new Set<Listener>();

function emit() {
  for (const listener of listeners) {
    listener({ ...currentState });
  }
}

export function subscribeSupportDesk(listener: Listener): () => void {
  listeners.add(listener);
  listener({ ...currentState });
  return () => {
    listeners.delete(listener);
  };
}

const ALLOWED_CONTEXT_KEYS = new Set([
  "kind",
  "source",
  "status",
  "endpoint",
  "filename",
  "lineno",
  "colno",
  "userAgent",
  "viewport",
]);

function stripQueryAndHash(raw: string): string {
  return raw.split(/[?#]/, 1)[0] || "";
}

function buildSafeContext(raw?: Record<string, unknown>): Record<string, unknown> {
  const safe: Record<string, unknown> = {};
  if (raw) {
    for (const [key, value] of Object.entries(raw)) {
      if (!ALLOWED_CONTEXT_KEYS.has(key)) continue;
      if (typeof value === "number" || typeof value === "boolean") {
        safe[key] = value;
      } else if (typeof value === "string") {
        safe[key] =
          key === "endpoint" || key === "filename"
            ? stripQueryAndHash(value).slice(0, 240)
            : value.slice(0, 300);
      }
    }
  }
  return safe;
}

export function reportRuntimeBug(input: {
  title: string;
  details?: string;
  pageUrl?: string;
  technicalContext?: Record<string, unknown>;
}): void {
  if (typeof window === "undefined") return;
  const url = stripQueryAndHash(input.pageUrl || window.location.pathname);
  if (url.startsWith("/support-admin")) return;

  currentState = {
    ...currentState,
    bugActive: true,
    sourceType: "RUNTIME_BUG",
    bugInfo: {
      title: stripQueryAndHash(input.title).slice(0, 220),
      details: (input.details || "").slice(0, 4000),
      pageUrl: url.slice(0, 240),
      technicalContext: {
        ...buildSafeContext(input.technicalContext),
        userAgent: typeof navigator !== "undefined" ? navigator.userAgent.slice(0, 240) : "",
        viewport:
          typeof window !== "undefined" ? `${window.innerWidth}x${window.innerHeight}` : "",
      },
      capturedAt: new Date().toISOString(),
    },
  };
  emit();
}

export function openBugReportDrawer(): void {
  currentState = {
    ...currentState,
    drawerOpen: true,
    sourceType: "RUNTIME_BUG",
  };
  emit();
}

export function openProfileSupportEnquiry(): void {
  const url =
    typeof window !== "undefined" ? stripQueryAndHash(window.location.pathname) : "/profile";
  currentState = {
    ...currentState,
    drawerOpen: true,
    sourceType: "PROFILE_ENQUIRY",
    bugInfo: {
      title: "Profile Help / Technical Enquiry",
      details: "",
      pageUrl: url.slice(0, 240),
      technicalContext: {
        source: "PROFILE_ICON",
        viewport:
          typeof window !== "undefined" ? `${window.innerWidth}x${window.innerHeight}` : "",
      },
      capturedAt: new Date().toISOString(),
    },
  };
  emit();
}

export function closeSupportDrawer(): void {
  currentState = {
    ...currentState,
    drawerOpen: false,
  };
  emit();
}

export function dismissRuntimeBug(): void {
  currentState = {
    bugActive: false,
    drawerOpen: false,
    sourceType: "RUNTIME_BUG",
    bugInfo: null,
  };
  emit();
}
