import type { AuthUser } from "./types";
import { reportRuntimeBug } from "@/support-desk/bugBus";

interface NativeDownloaderBridge {
  saveBase64File?: (base64Data: string, filename: string, mimeType: string) => void;
}

function getNativeDownloaderBridge(): NativeDownloaderBridge | null {
  if (typeof window === "undefined") return null;
  const bridge = (window as unknown as { PCPNativeDownloader?: NativeDownloaderBridge })
    .PCPNativeDownloader;
  return bridge && typeof bridge.saveBase64File === "function" ? bridge : null;
}

function inferDownloadMimeType(blob: Blob, filename: string): string {
  const rawType = (blob.type || "").split(";", 1)[0].trim().toLowerCase();
  if (rawType && rawType !== "application/octet-stream") {
    return rawType;
  }
  const lower = filename.toLowerCase();
  if (lower.endsWith(".pdf")) return "application/pdf";
  if (lower.endsWith(".xlsx")) {
    return "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet";
  }
  if (lower.endsWith(".csv")) return "text/csv";
  if (lower.endsWith(".txt")) return "text/plain";
  return rawType || "application/octet-stream";
}

const ENV_API_BASE = process.env.NEXT_PUBLIC_API_URL;
export const IS_STATIC_EXPORT = process.env.NEXT_PUBLIC_STATIC_EXPORT === "true";

export function getSafeHttpUrl(raw?: string | null): string | null {
  const trimmed = (raw ?? "").trim();
  if (!trimmed) return null;
  try {
    const parsed = new URL(trimmed);
    return parsed.protocol === "http:" || parsed.protocol === "https:"
      ? parsed.toString()
      : null;
  } catch {
    return null;
  }
}

export function navigateClientHref(
  href: string,
  router: { push: (url: string) => void },
  e?: {
    preventDefault: () => void;
    metaKey?: boolean;
    ctrlKey?: boolean;
    shiftKey?: boolean;
    altKey?: boolean;
    button?: number;
  }
): void {
  if (
    e &&
    (e.metaKey ||
      e.ctrlKey ||
      e.shiftKey ||
      e.altKey ||
      (typeof e.button === "number" && e.button !== 0))
  ) {
    return;
  }
  if (IS_STATIC_EXPORT && typeof window !== "undefined") {
    e?.preventDefault();
    window.location.assign(href);
    return;
  }
  if (!e) {
    router.push(href);
  }
}

const LEGACY_TOKEN_STORAGE_KEY = "pcp_ops_token";
const USER_STORAGE_KEY = "pcp_ops_user";
let inflightCsrfPromise: Promise<void> | null = null;

function getCookieValue(name: string): string | null {
  if (typeof document === "undefined") return null;
  const prefix = `${name}=`;
  for (const part of document.cookie.split(";")) {
    const trimmed = part.trim();
    if (trimmed.startsWith(prefix)) {
      return trimmed.slice(prefix.length);
    }
  }
  return null;
}

function getSanctumCsrfUrl(): string {
  const apiBase = getApiBaseUrl();
  const root = apiBase.replace(/\/api\/v1\/?$/i, "");
  return `${root}/sanctum/csrf-cookie`;
}

async function ensureCsrfCookie(forceRefresh = false): Promise<void> {
  if (typeof window === "undefined") return;
  if (!forceRefresh && getCookieValue("XSRF-TOKEN")) return;
  if (!inflightCsrfPromise) {
    inflightCsrfPromise = fetch(getSanctumCsrfUrl(), {
      method: "GET",
      credentials: "include",
      headers: { Accept: "application/json" },
    })
      .then(() => undefined)
      .catch(() => undefined)
      .finally(() => {
        inflightCsrfPromise = null;
      });
  }
  await inflightCsrfPromise;
}

function isMutatingMethod(method?: string): boolean {
  const upper = (method || "GET").toUpperCase();
  return !["GET", "HEAD", "OPTIONS"].includes(upper);
}

export class ApiError extends Error {
  status: number;
  data: unknown;

  constructor(message: string, status: number, data?: unknown) {
    super(message);
    this.status = status;
    this.data = data;
  }
}

export function getApiBaseUrl(): string {
  const isLocalHost =
    typeof window !== "undefined" &&
    ["localhost", "127.0.0.1"].includes(window.location.hostname);

  if (typeof window !== "undefined" && !isLocalHost) {
    if (
      ENV_API_BASE &&
      !/^https?:\/\/(localhost|127\.0\.0\.1)(:\d+)?(\/|$)/i.test(ENV_API_BASE)
    ) {
      return ENV_API_BASE;
    }
    return "/api/v1";
  }
  if (ENV_API_BASE) {
    return ENV_API_BASE;
  }
  return "http://127.0.0.1:8010/api/v1";
}

export function getStoredToken(): string | null {
  return null;
}

export function hasStoredSession(): boolean {
  return Boolean(getStoredUser());
}

export function getStoredUser(): AuthUser | null {
  if (typeof window === "undefined") return null;
  const raw = window.localStorage.getItem(USER_STORAGE_KEY);
  if (!raw) return null;
  try {
    return JSON.parse(raw) as AuthUser;
  } catch {
    return null;
  }
}

export function setAuthSession(user: AuthUser): void {
  if (typeof window === "undefined") return;
  try {
    window.localStorage.removeItem(LEGACY_TOKEN_STORAGE_KEY);
    window.localStorage.setItem(USER_STORAGE_KEY, JSON.stringify(user));
  } catch {
    // ignore storage quota/privacy-mode errors
  }
  window.dispatchEvent(new CustomEvent("pcp:user-updated", { detail: user }));
}

export function updateStoredUser(partialOrFull: AuthUser | Partial<AuthUser>): void {
  if (typeof window === "undefined") return;
  const current = getStoredUser();
  const next = (current ? { ...current, ...partialOrFull } : partialOrFull) as AuthUser;
  try {
    window.localStorage.setItem(USER_STORAGE_KEY, JSON.stringify(next));
  } catch {
    // ignore storage quota/privacy-mode errors
  }
  window.dispatchEvent(new CustomEvent("pcp:user-updated", { detail: next }));
}

export function clearAuthSession(): void {
  if (typeof window === "undefined") return;
  try {
    window.localStorage.removeItem(LEGACY_TOKEN_STORAGE_KEY);
    window.localStorage.removeItem(USER_STORAGE_KEY);
    window.localStorage.removeItem("pcp_mobile_bio_lock_enabled");
    window.localStorage.removeItem("pcp_mobile_bio_lock_user_id");
  } catch {
    // ignore storage errors
  }
  try {
    window.sessionStorage.removeItem("pcp_mobile_bio_unlocked_user_id");
    window.sessionStorage.removeItem("pcp_offer_bio_lock");
  } catch {
    // ignore storage errors
  }
}

export function triggerBlobDownload(blob: Blob, filename: string, revokeMs = 1500): void {
  if (typeof window === "undefined") return;
  const mimeType = inferDownloadMimeType(blob, filename);
  const nativeDownloader = getNativeDownloaderBridge();
  if (nativeDownloader?.saveBase64File) {
    const reader = new FileReader();
    reader.onloadend = () => {
      try {
        const result = typeof reader.result === "string" ? reader.result : "";
        const commaIdx = result.indexOf(",");
        const base64Data = commaIdx >= 0 ? result.slice(commaIdx + 1) : "";
        if (!base64Data) {
          throw new Error("Empty file payload");
        }
        nativeDownloader.saveBase64File?.(base64Data, filename, mimeType);
      } catch {
        const url = URL.createObjectURL(blob);
        const a = document.createElement("a");
        a.href = url;
        a.download = filename;
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(() => URL.revokeObjectURL(url), revokeMs);
      }
    };
    reader.readAsDataURL(blob);
    return;
  }

  const cap = (window as unknown as { Capacitor?: { isNativePlatform?: () => boolean } }).Capacitor;
  if (cap?.isNativePlatform?.() && typeof File !== "undefined" && typeof navigator !== "undefined") {
    try {
      const file = new File([blob], filename, { type: mimeType });
      if (navigator.canShare?.({ files: [file] }) && typeof navigator.share === "function") {
        void navigator.share({ files: [file], title: filename }).catch(() => {});
        return;
      }
    } catch {
      // fall through to anchor download
    }
  }

  const url = URL.createObjectURL(blob);
  const a = document.createElement("a");
  a.href = url;
  a.download = filename;
  document.body.appendChild(a);
  a.click();
  a.remove();
  setTimeout(() => URL.revokeObjectURL(url), revokeMs);
}

function handleUnauthorizedResponse(path: string): void {
  if (typeof window === "undefined") return;
  clearAuthSession();
  if (!path.startsWith("/auth/login") && !window.location.pathname.startsWith("/login")) {
    window.location.replace("/login");
  }
}

export async function apiRequest<T>(
  path: string,
  options: RequestInit & {
    isFormData?: boolean;
    timeoutMs?: number;
    skipAuthRedirect?: boolean;
    skipBugReport?: boolean;
  } = {}
): Promise<T> {
  const mutating = isMutatingMethod(options.method);
  if (mutating) {
    await ensureCsrfCookie();
  }

  const buildHeaders = (): Headers => {
    const headers = new Headers(options.headers);
    headers.set("Accept", "application/json");
    if (!options.isFormData && options.body && !headers.has("Content-Type")) {
      headers.set("Content-Type", "application/json");
    }
    const xsrf = getCookieValue("XSRF-TOKEN");
    if (xsrf && !headers.has("X-XSRF-TOKEN")) {
      try {
        headers.set("X-XSRF-TOKEN", decodeURIComponent(xsrf));
      } catch {
        headers.set("X-XSRF-TOKEN", xsrf);
      }
    }
    return headers;
  };

  const controller = new AbortController();
  const timeoutMs = options.timeoutMs ?? 25000;
  const timeoutId = setTimeout(() => controller.abort(), timeoutMs);
  const callerSignal = options.signal;
  const onCallerAbort = () => controller.abort(callerSignal?.reason);
  if (callerSignal) {
    if (callerSignal.aborted) {
      controller.abort(callerSignal.reason);
    } else {
      callerSignal.addEventListener("abort", onCallerAbort, { once: true });
    }
  }
  const {
    isFormData: _isFormData,
    timeoutMs: _timeoutMs,
    skipAuthRedirect,
    skipBugReport,
    signal: _callerSignal,
    ...fetchOptions
  } = options;
  void _isFormData;
  void _timeoutMs;
  void _callerSignal;

  let res: Response;
  try {
    res = await fetch(`${getApiBaseUrl()}${path}`, {
      ...fetchOptions,
      credentials: "include",
      headers: buildHeaders(),
      signal: controller.signal,
    });
    if (res.status === 419 && mutating) {
      await ensureCsrfCookie(true);
      res = await fetch(`${getApiBaseUrl()}${path}`, {
        ...fetchOptions,
        credentials: "include",
        headers: buildHeaders(),
        signal: controller.signal,
      });
    }
  } catch (err) {
    const isCallerAbort = Boolean(callerSignal?.aborted);
    const isAbort = err instanceof DOMException && err.name === "AbortError";
    if (isCallerAbort) {
      throw err;
    }
    const safePath = path.split(/[?#]/, 1)[0] || path;
    if (!skipBugReport && !safePath.startsWith("/support-desk")) {
      reportRuntimeBug({
        title: isAbort ? `Request Timeout on ${safePath}` : `Network Error on ${safePath}`,
        details: err instanceof Error ? err.stack || err.message : String(err),
        technicalContext: { kind: isAbort ? "timeout" : "network", endpoint: safePath },
      });
    }
    throw isAbort ? new Error("Request timed out. Please check your connection and try again.") : err;
  } finally {
    clearTimeout(timeoutId);
    if (callerSignal) {
      callerSignal.removeEventListener("abort", onCallerAbort);
    }
  }

  const json = await res.json().catch(() => ({}));
  if (!res.ok) {
    if (res.status === 401 && !skipAuthRedirect) {
      handleUnauthorizedResponse(path);
    }
    const safePath = path.split(/[?#]/, 1)[0] || path;
    if (res.status >= 500 && !skipBugReport && !safePath.startsWith("/support-desk")) {
      reportRuntimeBug({
        title: `Server Error (${res.status}) on ${safePath}`,
        details: json?.message || `HTTP ${res.status}`,
        technicalContext: { kind: "api_5xx", status: res.status, endpoint: safePath },
      });
    }
    throw new ApiError(
      json?.message || `Request failed (${res.status})`,
      res.status,
      json
    );
  }

  return json as T;
}

export async function downloadAuthorizedFile(
  pathWithQuery: string,
  fallbackFilename: string,
  init: { method?: string; body?: BodyInit | null; headers?: HeadersInit; timeoutMs?: number } = {}
): Promise<void> {
  const method = init.method ?? "GET";
  const mutating = isMutatingMethod(method);
  if (mutating) {
    await ensureCsrfCookie();
  }

  const buildHeaders = (): Headers => {
    const headers = new Headers(init.headers);
    const xsrf = getCookieValue("XSRF-TOKEN");
    if (xsrf && !headers.has("X-XSRF-TOKEN")) {
      try {
        headers.set("X-XSRF-TOKEN", decodeURIComponent(xsrf));
      } catch {
        headers.set("X-XSRF-TOKEN", xsrf);
      }
    }
    return headers;
  };

  const controller = new AbortController();
  const timeoutId = setTimeout(() => controller.abort(), init.timeoutMs ?? 45000);
  const safePath = pathWithQuery.split(/[?#]/, 1)[0] || pathWithQuery;

  let res: Response;
  try {
    res = await fetch(`${getApiBaseUrl()}${pathWithQuery}`, {
      method,
      body: init.body,
      credentials: "include",
      headers: buildHeaders(),
      signal: controller.signal,
    });
    if (res.status === 419 && mutating) {
      await ensureCsrfCookie(true);
      res = await fetch(`${getApiBaseUrl()}${pathWithQuery}`, {
        method,
        body: init.body,
        credentials: "include",
        headers: buildHeaders(),
        signal: controller.signal,
      });
    }
  } catch (err) {
    const isAbort = err instanceof DOMException && err.name === "AbortError";
    if (!safePath.startsWith("/support-desk")) {
      reportRuntimeBug({
        title: isAbort ? `Download Timeout on ${safePath}` : `Download Network Error on ${safePath}`,
        details: err instanceof Error ? err.stack || err.message : String(err),
        technicalContext: { kind: isAbort ? "timeout" : "network", endpoint: safePath },
      });
    }
    throw isAbort ? new Error("Download timed out. Please check your connection and try again.") : err;
  } finally {
    clearTimeout(timeoutId);
  }

  if (!res.ok) {
    if (res.status === 401) {
      handleUnauthorizedResponse(pathWithQuery);
    }
    const errJson = await res.json().catch(() => null);
    if (res.status >= 500 && !safePath.startsWith("/support-desk")) {
      reportRuntimeBug({
        title: `Download Server Error (${res.status}) on ${safePath}`,
        details: errJson?.message || `HTTP ${res.status}`,
        technicalContext: { kind: "api_5xx", status: res.status, endpoint: safePath },
      });
    }
    throw new ApiError(errJson?.message || `Download failed (${res.status})`, res.status, errJson);
  }

  const disposition = res.headers.get("content-disposition") || "";
  let resolvedFilename = fallbackFilename;
  const utf8Match = disposition.match(/filename\*\s*=\s*UTF-8''([^;\r\n]+)/i);
  const asciiMatch = disposition.match(/filename\s*=\s*"?([^";\r\n]+)"?/i);
  const rawCdName = utf8Match?.[1]
    ? (() => {
        try {
          return decodeURIComponent(utf8Match[1].trim());
        } catch {
          return "";
        }
      })()
    : asciiMatch?.[1]?.trim() || "";
  if (rawCdName) {
    const cleanName = rawCdName.replace(/^.*[\\/]/, "").replace(/[^\w.\- ()]/g, "_").trim();
    if (cleanName) {
      resolvedFilename = cleanName.slice(0, 140);
    }
  }

  triggerBlobDownload(await res.blob(), resolvedFilename);
}

export async function downloadExcelExport(
  date: string,
  dateFrom?: string,
  dateTo?: string,
  params: {
    scope?: string;
    facultyId?: number;
    campusId?: number;
    buildingId?: number;
    buildingInchargeUserId?: number;
  } = {}
): Promise<void> {
  const qs = new URLSearchParams({ date });
  if (dateFrom) qs.set("date_from", dateFrom);
  if (dateTo) qs.set("date_to", dateTo);
  if (params.scope) qs.set("scope", params.scope);
  if (params.facultyId) qs.set("faculty_id", String(params.facultyId));
  if (params.campusId) qs.set("campus_id", String(params.campusId));
  if (params.buildingId) qs.set("building_id", String(params.buildingId));
  if (params.buildingInchargeUserId) {
    qs.set("building_incharge_user_id", String(params.buildingInchargeUserId));
  }
  const tag = dateFrom && dateTo && dateFrom !== dateTo ? `${dateFrom}_to_${dateTo}` : date;
  return downloadAuthorizedFile(
    `/exports/daily-excel?${qs.toString()}`,
    `PCP_Unified_Audit_${tag}.xlsx`
  );
}

export async function downloadTeacherReportPdf(
  date: string,
  facultyCode = "REPORT",
  facultyId?: number,
  dateFrom?: string,
  dateTo?: string,
  layout: "full" | "timetable_daily" | "timetable_weekly" = "full"
): Promise<void> {
  const qs = new URLSearchParams({ date });
  if (dateFrom) qs.set("date_from", dateFrom);
  if (dateTo) qs.set("date_to", dateTo);
  if (layout && layout !== "full") qs.set("layout", layout);
  const basePath = facultyId ? `/faculty/${facultyId}/report-pdf` : "/teacher/report-pdf";
  const tag = dateFrom && dateTo && dateFrom !== dateTo ? `${dateFrom}_to_${dateTo}` : date;
  const prefix =
    layout === "timetable_daily"
      ? "PCP_Timetable_Daily"
      : layout === "timetable_weekly"
      ? "PCP_Timetable_Weekly"
      : "PCP_Report";
  return downloadAuthorizedFile(`${basePath}?${qs.toString()}`, `${prefix}_${facultyCode}_${tag}.pdf`);
}

export async function downloadOcsMasterPdf(params: {
  date: string;
  divisionId?: string;
  campusId?: string;
  buildingCode?: string;
  floorLabel?: string;
}): Promise<void> {
  const qs = new URLSearchParams({ date: params.date, mode: "full" });
  if (params.divisionId && params.divisionId !== "ALL") {
    qs.set("division_id", params.divisionId);
  } else {
    qs.set("division_id", "ALL");
    qs.set("all", "1");
  }
  if (params.campusId && params.campusId !== "ALL") qs.set("campus_id", params.campusId);
  if (params.buildingCode && params.buildingCode !== "ALL") qs.set("building_code", params.buildingCode);
  if (params.floorLabel && params.floorLabel !== "ALL") qs.set("floor_label", params.floorLabel);
  return downloadAuthorizedFile(`/ocs/master-pdf?${qs.toString()}`, `PCP_OCS_Master_Sheet_${params.date}.pdf`);
}

export async function downloadOcsMasterExcel(params: {
  date: string;
  divisionId?: string;
  campusId?: string;
  buildingCode?: string;
  floorLabel?: string;
}): Promise<void> {
  const qs = new URLSearchParams({ date: params.date, mode: "full" });
  if (params.divisionId && params.divisionId !== "ALL") {
    qs.set("division_id", params.divisionId);
  } else {
    qs.set("division_id", "ALL");
    qs.set("all", "1");
  }
  if (params.campusId && params.campusId !== "ALL") qs.set("campus_id", params.campusId);
  if (params.buildingCode && params.buildingCode !== "ALL") qs.set("building_code", params.buildingCode);
  if (params.floorLabel && params.floorLabel !== "ALL") qs.set("floor_label", params.floorLabel);
  return downloadAuthorizedFile(`/ocs/export-excel?${qs.toString()}`, `PCP_OCS_Master_${params.date}.xlsx`);
}

export async function downloadReportCsv(
  reportType:
    | "all_faculty"
    | "daily"
    | "weekly"
    | "monthly"
    | "yearly"
    | "subject_summary"
    | "batch_summary"
    | "batch_planned_vs_taken"
    | "daily_dpr_compliance"
    | "penalty_cl_ledger"
    | "dsp_weekly_pace"
    | "dsp_topic_drift"
    | "dsp_teacher_pace"
    | "holiday_register"
    | "holiday_leave_summary"
    | "sunday_duty_log"
    | "scheduler_submissions"
    | "scheduler_wing_summary"
    | "room_utilization"
    | "room_breaks"
    | "punctuality_proxy"
    | "wing_breaks"
    | "late_flags"
    | "eod"
    | "staff_leaves"
    | "governance",
  params: {
    scope?: string;
    facultyId?: number;
    campusId?: number;
    dateFrom?: string;
    dateTo?: string;
    batchDisplay?: string;
    complianceDate?: string;
    bucket?: string;
  } = {}
): Promise<void> {
  const qs = new URLSearchParams({ report_type: reportType });
  if (params.scope) qs.set("scope", params.scope);
  if (params.facultyId) qs.set("faculty_id", String(params.facultyId));
  if (params.campusId) qs.set("campus_id", String(params.campusId));
  if (params.dateFrom) qs.set("date_from", params.dateFrom);
  if (params.dateTo) qs.set("date_to", params.dateTo);
  if (params.batchDisplay) qs.set("batch_display", params.batchDisplay);
  if (params.complianceDate) qs.set("compliance_date", params.complianceDate);
  if (params.bucket) qs.set("bucket", params.bucket);
  return downloadAuthorizedFile(`/reports/export-csv?${qs.toString()}`, `PCP_Report_${reportType}.csv`);
}

export async function downloadMasterReportPdf(
  params: { scope?: string; facultyId?: number; campusId?: number; dateFrom?: string; dateTo?: string } = {}
): Promise<void> {
  const qs = new URLSearchParams();
  if (params.scope) qs.set("scope", params.scope);
  if (params.facultyId) qs.set("faculty_id", String(params.facultyId));
  if (params.campusId) qs.set("campus_id", String(params.campusId));
  if (params.dateFrom) qs.set("date_from", params.dateFrom);
  if (params.dateTo) qs.set("date_to", params.dateTo);
  return downloadAuthorizedFile(`/reports/master-pdf?${qs.toString()}`, `PCP_Master_Operations_Report.pdf`);
}

export async function downloadClNoticePdf(ledgerId: number, facultyCode?: string, billingMonth?: string): Promise<void> {
  const safeCode = (facultyCode || "faculty").replace(/[^A-Za-z0-9_-]/g, "");
  return downloadAuthorizedFile(
    `/ca/ledgers/${ledgerId}/notice-pdf`,
    `PCP_CL_Notice_${safeCode}_${billingMonth || "month"}.pdf`
  );
}

export async function downloadTeacherClNoticePdf(month: string): Promise<void> {
  const qs = new URLSearchParams({ month });
  return downloadAuthorizedFile(
    `/teacher/penalty-notice-pdf?${qs.toString()}`,
    `PCP_CL_Notice_${month}.pdf`
  );
}

export async function downloadFormalNoticePdf(noticeId: number, tag = "NOTICE"): Promise<void> {
  const safeTag = tag.replace(/[^A-Za-z0-9_-]/g, "_");
  return downloadAuthorizedFile(`/notices/${noticeId}/pdf`, `PCP_Notice_${safeTag}.pdf`);
}

export async function downloadStaffNoticePdf(noticeId: number, tag = "STAFF_NOTICE"): Promise<void> {
  const safeTag = tag.replace(/[^A-Za-z0-9_-]/g, "_");
  return downloadAuthorizedFile(`/staff/notices/${noticeId}/pdf`, `PCP_Staff_Notice_${safeTag}.pdf`);
}

export async function downloadStaffClNoticePdf(
  userId: number,
  billingMonth: string,
  tag = "STAFF"
): Promise<void> {
  const safeTag = tag.replace(/[^A-Za-z0-9_-]/g, "_");
  return downloadAuthorizedFile(
    `/staff/penalty-notice/${userId}/pdf?billing_month=${encodeURIComponent(billingMonth)}`,
    `PCP_Staff_CL_Statement_${safeTag}_${billingMonth}.pdf`
  );
}

export async function previewStaffNoticePdf(
  payload: Record<string, unknown>,
  fallbackFilename = "PCP_Staff_Notice_Preview.pdf"
): Promise<void> {
  return downloadAuthorizedFile("/admin/staff-notices/preview-pdf", fallbackFilename, {
    method: "POST",
    headers: {
      "Content-Type": "application/json",
      Accept: "application/pdf, application/json",
    },
    body: JSON.stringify(payload),
    timeoutMs: 45000,
  });
}

export async function importDocxNoticeTemplate(
  file: File,
  saveAsTemplate = false,
  targetRole?: string
): Promise<{
  success: boolean;
  message: string;
  data: {
    parsed: {
      name: string;
      category: string;
      custom_type_label: string | null;
      severity: "INFO" | "WARNING" | "URGENT";
      reference_prefix: string;
      reference_no: string | null;
      default_subject: string;
      default_salutation: string;
      body_html: string;
      structured_table_json: { columns: string[]; rows: string[][] } | null;
      default_action_note: string | null;
      default_cc: string | null;
      default_signatory: string;
      default_designation: string;
      default_contact_line: string;
    };
    template: import("./types").NoticeTemplateItem | null;
  };
}> {
  const fd = new FormData();
  fd.append("file", file);
  fd.append("save_as_template", saveAsTemplate ? "1" : "0");
  if (targetRole) {
    fd.append("target_role", targetRole);
  }

  return apiRequest("/admin/notice-templates/import-docx", {
    method: "POST",
    body: fd,
    isFormData: true,
    timeoutMs: 45000,
  });
}

export async function previewFormalNoticePdf(
  payload: Record<string, unknown>,
  fallbackFilename = "PCP_Notice_Preview.pdf"
): Promise<void> {
  return downloadAuthorizedFile("/admin/notices/preview-pdf", fallbackFilename, {
    method: "POST",
    headers: {
      "Content-Type": "application/json",
      Accept: "application/pdf, application/json",
    },
    body: JSON.stringify(payload),
    timeoutMs: 45000,
  });
}

export async function downloadCaSummaryPdf(params: {
  billingMonth: string;
  campusId?: number;
  caStatus?: string;
  includeReasons?: boolean;
  includeCarry?: boolean;
  includeRemarks?: boolean;
  title?: string;
}): Promise<void> {
  const qs = new URLSearchParams({ billing_month: params.billingMonth });
  if (params.campusId) qs.set("campus_id", String(params.campusId));
  if (params.caStatus && params.caStatus !== "ALL") qs.set("ca_status", params.caStatus);
  if (params.includeReasons !== undefined) qs.set("include_reasons", params.includeReasons ? "1" : "0");
  if (params.includeCarry !== undefined) qs.set("include_carry", params.includeCarry ? "1" : "0");
  if (params.includeRemarks !== undefined) qs.set("include_remarks", params.includeRemarks ? "1" : "0");
  if (params.title) qs.set("title", params.title);
  return downloadAuthorizedFile(`/ca/summary-pdf?${qs.toString()}`, `PCP_CA_CL_Statement_${params.billingMonth}.pdf`);
}

export async function downloadCaSummaryCsv(params: {
  billingMonth: string;
  campusId?: number;
  caStatus?: string;
  includeReasons?: boolean;
  includeCarry?: boolean;
}): Promise<void> {
  const qs = new URLSearchParams({ billing_month: params.billingMonth });
  if (params.campusId) qs.set("campus_id", String(params.campusId));
  if (params.caStatus && params.caStatus !== "ALL") qs.set("ca_status", params.caStatus);
  if (params.includeReasons !== undefined) qs.set("include_reasons", params.includeReasons ? "1" : "0");
  if (params.includeCarry !== undefined) qs.set("include_carry", params.includeCarry ? "1" : "0");
  return downloadAuthorizedFile(`/ca/export-csv?${qs.toString()}`, `PCP_CA_CL_Statement_${params.billingMonth}.csv`);
}

export interface FloorOversightQueryParams {
  campusId?: number;
  buildingId?: number;
  floorUserId?: number;
  buildingInchargeUserId?: number;
  dateFrom?: string;
  dateTo?: string;
  date?: string;
}

function buildOversightSearchParams(params: FloorOversightQueryParams): URLSearchParams {
  const qs = new URLSearchParams();
  if (params.campusId) qs.set("campus_id", String(params.campusId));
  if (params.buildingId) qs.set("building_id", String(params.buildingId));
  if (params.floorUserId) qs.set("floor_user_id", String(params.floorUserId));
  if (params.buildingInchargeUserId) {
    qs.set("building_incharge_user_id", String(params.buildingInchargeUserId));
  }
  if (params.dateFrom) qs.set("date_from", params.dateFrom);
  if (params.dateTo) qs.set("date_to", params.dateTo);
  if (params.date) qs.set("date", params.date);
  return qs;
}

export async function downloadFloorBuildingPdf(params: FloorOversightQueryParams = {}): Promise<void> {
  const qs = buildOversightSearchParams(params);
  const tag =
    params.dateFrom && params.dateTo ? `${params.dateFrom}_to_${params.dateTo}` : params.date || "week";
  return downloadAuthorizedFile(
    `/reports/floor-building-pdf?${qs.toString()}`,
    `PCP_Floor_Building_Oversight_${tag}.pdf`
  );
}

export type FloorOversightCsvSubType =
  | "floor_incharges"
  | "building_incharges"
  | "building_summary"
  | "daily_rows"
  | "floor_logs"
  | "room_delays"
  | "floor_defaults"
  | "floor_warnings";

export async function downloadFloorBuildingCsv(
  subType: FloorOversightCsvSubType,
  params: FloorOversightQueryParams = {}
): Promise<void> {
  const qs = buildOversightSearchParams(params);
  qs.set("sub_type", subType);
  return downloadAuthorizedFile(
    `/reports/floor-building-csv?${qs.toString()}`,
    `PCP_Floor_Oversight_${subType}.csv`
  );
}

export async function downloadQuestionPaperCsv(params: {
  dateFrom?: string;
  dateTo?: string;
  campusId?: number;
  facultyId?: number;
} = {}): Promise<void> {
  const qs = new URLSearchParams();
  if (params.dateFrom) qs.set("date_from", params.dateFrom);
  if (params.dateTo) qs.set("date_to", params.dateTo);
  if (params.campusId) qs.set("campus_id", String(params.campusId));
  if (params.facultyId) qs.set("faculty_id", String(params.facultyId));
  const tag =
    params.dateFrom && params.dateTo ? `${params.dateFrom}_to_${params.dateTo}` : "register";
  return downloadAuthorizedFile(
    `/question-papers/export-csv?${qs.toString()}`,
    `PCP_Question_Papers_${tag}.csv`
  );
}
