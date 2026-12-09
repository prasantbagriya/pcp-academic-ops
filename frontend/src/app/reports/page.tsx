"use client";

import { AppShell } from "@/components/AppShell";
import { LoadingState } from "@/components/LoadingState";
import { ReportsWorkspace } from "@/components/ReportsWorkspace";
import { userHasPermission, useAuthGuard } from "@/lib/useAuthGuard";

export default function ReportsPage() {
  const { user, loading } = useAuthGuard({
    permissions: ["building_incharge", "reports_self", "reports_all_faculty", "floor_manager"],
  });

  if (loading || !user) {
    return <LoadingState label="Loading Visual & Tabular Reports..." />;
  }

  const canAllFaculty = userHasPermission(user, "reports_all_faculty");

  return (
    <AppShell
      user={user}
      title={canAllFaculty ? "Reports & Visual Analytics" : "My Reports & Analytics"}
      subtitle={
        canAllFaculty
          ? "All-faculty consolidated & individual reports (Daily, Weekly, Monthly & Custom) with visual charts"
          : "Personal Daily, Weekly, Monthly & Custom visual and tabular reports"
      }
    >
      <div className="w-full">
        <ReportsWorkspace user={user} />
      </div>
    </AppShell>
  );
}
