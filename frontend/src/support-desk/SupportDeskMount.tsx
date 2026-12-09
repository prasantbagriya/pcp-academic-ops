"use client";

import React from "react";
import { reportRuntimeBug } from "./bugBus";
import { FloatingSupportWidget } from "./FloatingSupportWidget";

class SupportErrorBoundary extends React.Component<
  { children: React.ReactNode },
  { hasError: boolean; message: string }
> {
  constructor(props: { children: React.ReactNode }) {
    super(props);
    this.state = { hasError: false, message: "" };
  }

  static getDerivedStateFromError(error: Error) {
    return { hasError: true, message: error?.message || "UI Render Failure" };
  }

  componentDidCatch(error: Error, info: React.ErrorInfo) {
    reportRuntimeBug({
      title: `Render Error: ${error.message}`,
      details: `${error.stack || ""}\n${info.componentStack || ""}`,
      technicalContext: { kind: "react.ErrorBoundary" },
    });
  }

  render() {
    if (this.state.hasError) {
      return (
        <div className="min-h-screen bg-[#F6F8FA] flex items-center justify-center p-6">
          <div className="card-clean rounded-md max-w-md w-full p-5 bg-white space-y-3 text-xs">
            <div className="font-bold text-sm text-[#010440]">
              A technical rendering issue occurred
            </div>
            <div className="p-2.5 rounded-[4px] bg-rose-50 border border-rose-200 font-mono text-rose-800">
              {this.state.message}
            </div>
            <p className="text-slate-600">
              Use the floating <strong>Report Bug</strong> widget on the bottom-right to attach a
              screenshot and notify technical support.
            </p>
            <button
              type="button"
              onClick={() => window.location.reload()}
              className="px-4 py-2 rounded-[4px] bg-[#010440] text-white font-semibold border-0 btn-tactile"
            >
              Reload Page
            </button>
          </div>
        </div>
      );
    }

    return this.props.children;
  }
}

export function SupportDeskMount({ children }: { children: React.ReactNode }) {
  return (
    <SupportErrorBoundary>
      {children}
      <FloatingSupportWidget />
    </SupportErrorBoundary>
  );
}
