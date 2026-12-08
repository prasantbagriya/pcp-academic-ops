"use client";

import { AppShell } from "@/components/AppShell";
import { ReportsWorkspace } from "@/components/ReportsWorkspace";
import { userHasPermission, useAuthGuard } from "@/lib/useAuthGuard";

export default function ReportsPage() {
  const { user, loading } = useAuthGuard({
    permissions: ["reports_self", "reports_all_faculty", "floor_manager"],
  });

  if (loading || !user) {
    return <div className="p-8 text-sm text-slate-500">Loading Visual &amp; Tabular Reports...</div>;
  }

  const canAllFaculty = userHasPermission(user, "reports_all_faculty");

  return (
    <AppShell
      user={user}
      title={canAllFaculty ? "Reports & Visual Analytics" : "My Reports & Analytics"}
      subtitle={
        canAllFaculty
          ? "All-faculty consolidated & individual reports (Daily, Weekly, Monthly, Yearly & Custom) with visual charts"
          : "Personal Daily, Weekly, Monthly, Yearly & Custom visual and tabular reports"
      }
    >
      <div className="max-w-7xl mx-auto">
        <ReportsWorkspace user={user} />
      </div>
    </AppShell>
  );
}
