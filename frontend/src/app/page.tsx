"use client";

import { useEffect } from "react";
import { useRouter } from "next/navigation";
import { getStoredUser, navigateClientHref } from "@/lib/api";
import { defaultRouteForUser } from "@/lib/useAuthGuard";

export default function HomePage() {
  const router = useRouter();

  useEffect(() => {
    const user = getStoredUser();
    if (!user) {
      navigateClientHref("/login", router);
      return;
    }
    navigateClientHref(defaultRouteForUser(user), router);
  }, [router]);

  return (
    <div className="min-h-screen flex items-center justify-center bg-slate-50 text-sm text-slate-500">
      Loading PCP Academic Ops workspace...
    </div>
  );
}
