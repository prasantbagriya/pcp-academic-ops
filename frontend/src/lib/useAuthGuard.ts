"use client";

import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { ApiError, apiRequest, clearAuthSession, getStoredUser, hasStoredSession, navigateClientHref } from "./api";
import type { AuthUser, UserRole } from "./types";

const ROLE_DEFAULT_PERMS: Record<UserRole, string[]> = {
  ADMIN_HEAD: [
    "ocs_scheduler",
    "faculty_dpr",
    "building_incharge",
    "floor_manager",
    "teacher_portal",
    "resolutions_self",
    "resolutions_approval",
    "notices_self",
    "notices_dispatch",
    "reports_self",
    "reports_all_faculty",
    "audit_alerts",
    "profile_directory",
    "user_access_management",
    "qa_paper_manager",
    "ca_payroll_approval",
    "mail_inbox",
    "mailbox_management",
  ],
  ACADEMIC_HEAD: [
    "ocs_scheduler",
    "faculty_dpr",
    "building_incharge",
    "floor_manager",
    "teacher_portal",
    "resolutions_self",
    "resolutions_approval",
    "notices_self",
    "notices_dispatch",
    "reports_self",
    "reports_all_faculty",
    "audit_alerts",
    "profile_directory",
    "user_access_management",
    "qa_paper_manager",
    "mail_inbox",
  ],
  SCHEDULER: ["ocs_scheduler", "faculty_dpr", "reports_all_faculty", "reports_self", "mail_inbox"],
  QA_MANAGER: [
    "qa_paper_manager",
    "reports_all_faculty",
    "reports_self",
    "mail_inbox",
  ],
  BUILDING_INCHARGE: ["building_incharge", "floor_manager", "reports_self", "mail_inbox"],
  FLOOR_INCHARGE: ["floor_manager", "reports_self", "mail_inbox"],
  TEACHER: ["teacher_portal", "resolutions_self", "notices_self", "reports_self", "mail_inbox"],
  CA_ACCOUNTS: ["ca_payroll_approval", "mail_inbox"],
  PLATFORM_OWNER: ["support_owner_panel"],
};

export function userHasPermission(user: AuthUser | null | undefined, ...required: string[]): boolean {
  if (!user) return false;
  if (required.includes("support_owner_panel")) {
    return user.role === "PLATFORM_OWNER";
  }
  if (user.role === "PLATFORM_OWNER") return false;
  if (user.is_super_admin || user.role === "ADMIN_HEAD") return true;
  if (required.length === 0) return true;
  const granted = Array.isArray(user.permissions)
    ? user.permissions
    : ROLE_DEFAULT_PERMS[user.role] || [];
  return required.some((perm) => granted.includes(perm));
}

export function defaultRouteForRole(role: UserRole): string {
  if (role === "PLATFORM_OWNER") return "/support-admin";
  if (role === "QA_MANAGER") return "/qa";
  if (role === "CA_ACCOUNTS") return "/ca";
  if (role === "TEACHER") return "/teacher";
  if (role === "BUILDING_INCHARGE") return "/reports";
  if (role === "FLOOR_INCHARGE") return "/floor";
  return "/ocs";
}

export function defaultRouteForUser(user: AuthUser): string {
  if (user.role === "PLATFORM_OWNER" || userHasPermission(user, "support_owner_panel")) {
    return "/support-admin";
  }
  if (user.role === "QA_MANAGER") return "/qa";
  if (user.role === "CA_ACCOUNTS") return "/ca";
  if (userHasPermission(user, "ocs_scheduler")) return "/ocs";
  if (userHasPermission(user, "qa_paper_manager")) return "/qa";
  if (userHasPermission(user, "building_incharge")) return "/reports";
  if (userHasPermission(user, "floor_manager")) return "/floor";
  if (userHasPermission(user, "teacher_portal")) return "/teacher";
  if (userHasPermission(user, "ca_payroll_approval")) return "/ca";
  if (userHasPermission(user, "reports_self", "reports_all_faculty")) return "/reports";
  return "/profile";
}

function isAuthorizedUser(
  user: AuthUser,
  allowedRoles: string[] | null,
  requiredPerms: string[] | null,
  superAdminOnly = false
): boolean {
  if (superAdminOnly) {
    return (
      user.role !== "PLATFORM_OWNER" &&
      Boolean(user.is_super_admin || user.role === "ADMIN_HEAD")
    );
  }
  if (requiredPerms && requiredPerms.length > 0) {
    return userHasPermission(user, ...requiredPerms);
  }
  if (allowedRoles && allowedRoles.length > 0) {
    if (allowedRoles.includes("PLATFORM_OWNER")) {
      return user.role === "PLATFORM_OWNER";
    }
    if (user.role === "PLATFORM_OWNER") return false;
    return Boolean(user.is_super_admin) || allowedRoles.includes(user.role);
  }
  if (user.role === "PLATFORM_OWNER") return false;
  return true;
}

export function useAuthGuard(
  allowedOrOptions?:
    | UserRole[]
    | {
        roles?: UserRole[];
        permissions?: string[];
        superAdminOnly?: boolean;
      }
) {
  const router = useRouter();
  const [user, setUser] = useState<AuthUser | null>(null);
  const [loading, setLoading] = useState(true);

  const rolesList = Array.isArray(allowedOrOptions)
    ? allowedOrOptions
    : allowedOrOptions?.roles;
  const permsList = Array.isArray(allowedOrOptions)
    ? undefined
    : allowedOrOptions?.permissions;
  const superAdminOnly =
    !Array.isArray(allowedOrOptions) && Boolean(allowedOrOptions?.superAdminOnly);

  const allowedKey = rolesList ? rolesList.join(",") : "";
  const permsKey = permsList ? permsList.join(",") : "";

  useEffect(() => {
    let cancelled = false;
    const allowedSet = allowedKey ? allowedKey.split(",") : null;
    const permSet = permsKey ? permsKey.split(",") : null;

    Promise.resolve().then(async () => {
      if (cancelled) return;

      const hasSession = hasStoredSession();
      if (!hasSession) {
        navigateClientHref("/login", router);
        setLoading(false);
        return;
      }

      const cached = getStoredUser();
      const cachedJson = cached ? JSON.stringify(cached) : null;
      if (cached) {
        if (!isAuthorizedUser(cached, allowedSet, permSet, superAdminOnly)) {
          navigateClientHref(defaultRouteForUser(cached), router);
          setLoading(false);
          return;
        }
        setUser(cached);
      }

      try {
        const res = await apiRequest<{ success: boolean; data: { user: AuthUser } }>("/auth/me");
        if (cancelled) return;
        const fresh = res.data.user;
        const freshJson = JSON.stringify(fresh);
        if (freshJson !== cachedJson) {
          try {
            window.localStorage.setItem("pcp_ops_user", freshJson);
          } catch {
            // ignore storage quota/privacy-mode errors
          }
        }
        if (!isAuthorizedUser(fresh, allowedSet, permSet, superAdminOnly)) {
          navigateClientHref(defaultRouteForUser(fresh), router);
          return;
        }
        if (freshJson !== cachedJson) {
          setUser(fresh);
        }
      } catch (err) {
        if (cancelled) return;
        if (err instanceof ApiError && (err.status === 401 || err.status === 403)) {
          clearAuthSession();
          navigateClientHref("/login", router);
        } else if (!cached) {
          clearAuthSession();
          navigateClientHref("/login", router);
        }
      } finally {
        if (!cancelled) setLoading(false);
      }
    });

    const handleUserUpdated = (evt: Event) => {
      const updated = (evt as CustomEvent<AuthUser>).detail ?? getStoredUser();
      if (updated && !cancelled) {
        setUser(updated);
      }
    };
    const handleStorage = (evt: StorageEvent) => {
      if (cancelled || (evt.key !== "pcp_ops_user" && evt.key !== null)) return;
      if (!evt.newValue) {
        setUser(null);
        navigateClientHref("/login", router);
        return;
      }
      try {
        const nextUser = JSON.parse(evt.newValue) as AuthUser;
        if (!isAuthorizedUser(nextUser, allowedSet, permSet, superAdminOnly)) {
          setUser(null);
          navigateClientHref(defaultRouteForUser(nextUser), router);
          return;
        }
        setUser(nextUser);
      } catch {
        clearAuthSession();
        setUser(null);
        navigateClientHref("/login", router);
      }
    };
    window.addEventListener("pcp:user-updated", handleUserUpdated);
    window.addEventListener("storage", handleStorage);

    return () => {
      cancelled = true;
      window.removeEventListener("pcp:user-updated", handleUserUpdated);
      window.removeEventListener("storage", handleStorage);
    };
  }, [router, allowedKey, permsKey, superAdminOnly]);

  return { user, loading };
}
