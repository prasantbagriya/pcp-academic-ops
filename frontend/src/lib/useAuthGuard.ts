"use client";

import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { apiRequest, clearAuthSession, getStoredToken, getStoredUser } from "./api";
import type { AuthUser, UserRole } from "./types";

export function defaultRouteForRole(role: UserRole): string {
  if (role === "TEACHER") return "/teacher";
  if (role === "FLOOR_INCHARGE") return "/floor";
  return "/ocs";
}

export function useAuthGuard(allowedRoles?: UserRole[]) {
  const router = useRouter();
  const [user, setUser] = useState<AuthUser | null>(null);
  const [loading, setLoading] = useState(true);
  const allowedKey = allowedRoles ? allowedRoles.join(",") : "";

  useEffect(() => {
    let cancelled = false;
    const allowedSet = allowedKey ? allowedKey.split(",") : null;

    Promise.resolve().then(async () => {
      if (cancelled) return;

      const token = getStoredToken();
      if (!token) {
        router.replace("/login");
        setLoading(false);
        return;
      }

      const cached = getStoredUser();
      if (cached) {
        if (allowedSet && !allowedSet.includes(cached.role)) {
          router.replace(defaultRouteForRole(cached.role));
          setLoading(false);
          return;
        }
        setUser(cached);
      }

      try {
        const res = await apiRequest<{ success: boolean; data: { user: AuthUser } }>("/auth/me");
        if (cancelled) return;
        const fresh = res.data.user;
        window.localStorage.setItem("pcp_ops_user", JSON.stringify(fresh));
        if (allowedSet && !allowedSet.includes(fresh.role)) {
          router.replace(defaultRouteForRole(fresh.role));
          return;
        }
        setUser(fresh);
      } catch {
        if (cancelled) return;
        clearAuthSession();
        router.replace("/login");
      } finally {
        if (!cancelled) setLoading(false);
      }
    });

    return () => {
      cancelled = true;
    };
  }, [router, allowedKey]);

  return { user, loading };
}
