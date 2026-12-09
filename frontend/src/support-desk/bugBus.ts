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

export function reportRuntimeBug(input: {
  title: string;
  details?: string;
  pageUrl?: string;
  technicalContext?: Record<string, unknown>;
}): void {
  if (typeof window === "undefined") return;
  const url = input.pageUrl || window.location.pathname + window.location.search;
  if (url.startsWith("/support-admin")) return;

  currentState = {
    ...currentState,
    bugActive: true,
    sourceType: "RUNTIME_BUG",
    bugInfo: {
      title: input.title.slice(0, 220),
      details: (input.details || "").slice(0, 4000),
      pageUrl: url.slice(0, 240),
      technicalContext: {
        ...(input.technicalContext || {}),
        userAgent: typeof navigator !== "undefined" ? navigator.userAgent : "",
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
    typeof window !== "undefined" ? window.location.pathname + window.location.search : "/profile";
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
