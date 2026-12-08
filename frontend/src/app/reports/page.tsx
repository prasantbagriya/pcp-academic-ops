"use client";

import { AppShell } from "@/components/AppShell";
import { ReportsWorkspace } from "@/components/ReportsWorkspace";
import { useAuthGuard } from "@/lib/useAuthGuard";

export default function ReportsPage() {
  const { user, loading } = useAuthGuard();

  if (loading || !user) {
    return <div className="p-8 text-sm text-slate-500">Loading Visual &amp; Tabular Reports...</div>;
  }

  return (
    <AppShell
      user={user}
      title={
        user.role === "TEACHER"
          ? "My Reports — Tables, Charts & PDF"
          : user.role === "FLOOR_INCHARGE"
          ? "Campus Reports — Tables, Charts & PDF"
          : "All Reports — Consolidated, Individual & Visual Analytics"
      }
      subtitle={
        user.role === "TEACHER"
          ? "Personal daily/weekly attendance tables, visual compliance charts, EOD coverage & PDF export"
          : "Compare all faculty together or generate individual teacher tabular, visual & PDF reports"
      }
    >
      <div className="max-w-7xl mx-auto">
        <ReportsWorkspace user={user} />
      </div>
    </AppShell>
  );
}
