const MOBILE_BIO_LOCK_KEY = "pcp_mobile_bio_lock_enabled";
const MOBILE_BIO_LOCK_USER_KEY = "pcp_mobile_bio_lock_user_id";
const MOBILE_BIO_UNLOCKED_USER_KEY = "pcp_mobile_bio_unlocked_user_id";

interface NativeBiometricPlugin {
  isAvailable(opts?: { useFallback?: boolean }): Promise<{
    isAvailable: boolean;
    biometryType?: number;
    deviceIsSecure?: boolean;
    strongBiometryIsAvailable?: boolean;
  }>;
  verifyIdentity(opts?: {
    reason?: string;
    title?: string;
    subtitle?: string;
    description?: string;
    negativeButtonText?: string;
    useFallback?: boolean;
    maxAttempts?: number;
  }): Promise<void>;
}

export type CapacitorListenerHandle = {
  remove: () => Promise<void> | void;
};

interface CapacitorBridge {
  isNativePlatform?: () => boolean;
  getPlatform?: () => string;
  Plugins?: {
    NativeBiometric?: NativeBiometricPlugin;
    App?: {
      addListener?: (
        event: string,
        cb: (state: { isActive: boolean }) => void
      ) => CapacitorListenerHandle | Promise<CapacitorListenerHandle>;
    };
  };
}

function getCapacitorBridge(): CapacitorBridge | null {
  if (typeof window === "undefined") return null;
  const cap = (window as unknown as { Capacitor?: CapacitorBridge }).Capacitor;
  if (!cap || typeof cap !== "object") return null;
  return cap;
}

export function getNativeBiometricPlugin(): NativeBiometricPlugin | null {
  const cap = getCapacitorBridge();
  if (!cap?.isNativePlatform?.()) return null;
  return cap.Plugins?.NativeBiometric ?? null;
}

export function isCapacitorNativeApp(): boolean {
  return Boolean(getCapacitorBridge()?.isNativePlatform?.());
}

export function getCapacitorAppPlugin() {
  const cap = getCapacitorBridge();
  if (!cap?.isNativePlatform?.()) return null;
  return cap.Plugins?.App ?? null;
}

export function getBiometryLabel(biometryType?: number): string {
  switch (biometryType) {
    case 1:
      return "Touch ID";
    case 2:
      return "Face ID";
    case 3:
      return "Fingerprint";
    case 4:
      return "Face Unlock";
    case 5:
      return "Iris Unlock";
    case 6:
      return "Fingerprint / Face Unlock";
    default:
      return "Biometric Unlock";
  }
}

export async function checkNativeBiometricAvailability(): Promise<{
  supported: boolean;
  available: boolean;
  label: string;
}> {
  const plugin = getNativeBiometricPlugin();
  if (!plugin) {
    return { supported: false, available: false, label: "Biometric Unlock" };
  }
  try {
    const res = await plugin.isAvailable({ useFallback: true });
    return {
      supported: true,
      available: Boolean(res?.isAvailable),
      label: getBiometryLabel(res?.biometryType),
    };
  } catch {
    return { supported: true, available: false, label: "Biometric Unlock" };
  }
}

export async function promptNativeBiometricUnlock(reason: string): Promise<boolean> {
  const plugin = getNativeBiometricPlugin();
  if (!plugin) return false;
  await plugin.verifyIdentity({
    reason,
    title: "Unlock PCP Academic Ops",
    subtitle: "Verify your fingerprint, face, or device PIN",
    negativeButtonText: "Cancel",
    useFallback: true,
    maxAttempts: 3,
  });
  return true;
}

export function isMobileBiometricLockEnabled(userId?: number): boolean {
  if (typeof window === "undefined") return false;
  try {
    if (window.localStorage.getItem(MOBILE_BIO_LOCK_KEY) !== "1") return false;
    if (userId !== undefined) {
      const savedId = window.localStorage.getItem(MOBILE_BIO_LOCK_USER_KEY);
      return savedId === String(userId);
    }
    return true;
  } catch {
    return false;
  }
}

export function setMobileBiometricLockEnabled(enabled: boolean, userId?: number): void {
  if (typeof window === "undefined") return;
  if (enabled && userId !== undefined) {
    try {
      window.localStorage.setItem(MOBILE_BIO_LOCK_KEY, "1");
      window.localStorage.setItem(MOBILE_BIO_LOCK_USER_KEY, String(userId));
    } catch {
      // ignore storage quota/privacy-mode errors
    }
  } else {
    clearMobileBiometricLock();
  }
}

export function clearMobileBiometricLock(): void {
  if (typeof window === "undefined") return;
  try {
    window.localStorage.removeItem(MOBILE_BIO_LOCK_KEY);
    window.localStorage.removeItem(MOBILE_BIO_LOCK_USER_KEY);
  } catch {
    // ignore storage errors
  }
  clearMobileBiometricUnlockedForSession();
}

export function isMobileBiometricUnlockedForSession(userId: number): boolean {
  if (typeof window === "undefined") return false;
  try {
    return window.sessionStorage.getItem(MOBILE_BIO_UNLOCKED_USER_KEY) === String(userId);
  } catch {
    return false;
  }
}

export function markMobileBiometricUnlockedForSession(userId: number): void {
  if (typeof window === "undefined") return;
  try {
    window.sessionStorage.setItem(MOBILE_BIO_UNLOCKED_USER_KEY, String(userId));
  } catch {
    // ignore storage errors
  }
}

export function clearMobileBiometricUnlockedForSession(): void {
  if (typeof window === "undefined") return;
  try {
    window.sessionStorage.removeItem(MOBILE_BIO_UNLOCKED_USER_KEY);
  } catch {
    // ignore storage errors
  }
}
