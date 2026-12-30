import { apiRequest } from "@/lib/api";
import type { AuthUser } from "@/lib/types";

export interface PasskeyItem {
  id: number;
  device_name: string;
  algorithm: string;
  transports: string[];
  last_used_at: string | null;
  created_at: string | null;
}

interface RawCreationOptions {
  rp: PublicKeyCredentialRpEntity;
  user: {
    id: string;
    name: string;
    displayName: string;
  };
  challenge: string;
  pubKeyCredParams: PublicKeyCredentialParameters[];
  timeout?: number;
  attestation?: AttestationConveyancePreference;
  excludeCredentials?: Array<{
    type: PublicKeyCredentialType;
    id: string;
    transports?: AuthenticatorTransport[];
  }>;
  authenticatorSelection?: AuthenticatorSelectionCriteria;
}

interface RawRequestOptions {
  challenge: string;
  rpId?: string;
  timeout?: number;
  userVerification?: UserVerificationRequirement;
  allowCredentials?: Array<{
    type: PublicKeyCredentialType;
    id: string;
    transports?: AuthenticatorTransport[];
  }>;
}

export function isWebAuthnSupported(): boolean {
  return (
    typeof window !== "undefined" &&
    typeof window.PublicKeyCredential !== "undefined" &&
    typeof navigator !== "undefined" &&
    typeof navigator.credentials?.create === "function" &&
    typeof navigator.credentials?.get === "function"
  );
}

export async function isPlatformAuthenticatorAvailable(): Promise<boolean> {
  if (!isWebAuthnSupported()) return false;
  try {
    if (typeof window.PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable === "function") {
      return await window.PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable();
    }
  } catch {
    // ignore browser capability errors
  }
  return false;
}

function base64UrlToUint8Array(b64u: string): Uint8Array<ArrayBuffer> {
  const clean = b64u.trim().replace(/-/g, "+").replace(/_/g, "/");
  const padded = clean + "=".repeat((4 - (clean.length % 4)) % 4);
  const binary = window.atob(padded);
  const buf = new ArrayBuffer(binary.length);
  const bytes = new Uint8Array(buf);
  for (let i = 0; i < binary.length; i++) {
    bytes[i] = binary.charCodeAt(i);
  }
  return bytes;
}

function bufferToBase64Url(buf: ArrayBuffer | ArrayBufferView): string {
  const bytes =
    buf instanceof ArrayBuffer
      ? new Uint8Array(buf)
      : new Uint8Array(buf.buffer, buf.byteOffset, buf.byteLength);
  let binary = "";
  for (let i = 0; i < bytes.byteLength; i++) {
    binary += String.fromCharCode(bytes[i]);
  }
  return window.btoa(binary).replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/g, "");
}

export function detectDefaultDeviceName(): string {
  if (typeof navigator === "undefined") return "My Device";
  const ua = navigator.userAgent || "";
  if (/iPhone/i.test(ua)) return "iPhone (Face ID / Touch ID)";
  if (/iPad/i.test(ua)) return "iPad (Face ID / Touch ID)";
  if (/Android/i.test(ua)) return "Android Phone (Fingerprint / Face)";
  if (/Windows/i.test(ua)) return "Windows PC (Windows Hello)";
  if (/Macintosh|Mac OS X/i.test(ua)) return "Mac (Touch ID)";
  if (/Linux/i.test(ua)) return "Linux Device";
  return "My Device";
}

export async function listPasskeys(): Promise<{ enabled: boolean; passkeys: PasskeyItem[] }> {
  const res = await apiRequest<{
    success: boolean;
    data: { enabled: boolean; passkeys: PasskeyItem[] };
  }>("/auth/passkeys");
  return res.data;
}

export async function registerPasskey(deviceName?: string, currentPassword = ""): Promise<PasskeyItem> {
  if (!isWebAuthnSupported()) {
    throw new Error("Passkeys / biometric login is not supported in this browser.");
  }

  const label = (deviceName || detectDefaultDeviceName()).trim().slice(0, 120) || "My Device";
  const optRes = await apiRequest<{
    success: boolean;
    data: { challenge_id: string; options: RawCreationOptions };
  }>("/auth/passkeys/register/options", {
    method: "POST",
    body: JSON.stringify({ device_name: label, current_password: currentPassword }),
  });

  const raw = optRes.data.options;
  const publicKey: PublicKeyCredentialCreationOptions = {
    rp: raw.rp,
    user: {
      id: base64UrlToUint8Array(raw.user.id),
      name: raw.user.name,
      displayName: raw.user.displayName,
    },
    challenge: base64UrlToUint8Array(raw.challenge),
    pubKeyCredParams: raw.pubKeyCredParams,
    timeout: raw.timeout ?? 60000,
    attestation: raw.attestation ?? "none",
    excludeCredentials: (raw.excludeCredentials || []).map((c) => ({
      type: c.type,
      id: base64UrlToUint8Array(c.id),
      transports: c.transports,
    })),
    authenticatorSelection: raw.authenticatorSelection ?? {
      residentKey: "preferred",
      userVerification: "required",
    },
  };

  const created = (await navigator.credentials.create({ publicKey })) as PublicKeyCredential | null;
  if (!created) {
    throw new Error("Passkey setup was cancelled.");
  }

  const response = created.response as AuthenticatorAttestationResponse;
  const transports =
    typeof response.getTransports === "function" ? response.getTransports() : [];

  const verifyRes = await apiRequest<{
    success: boolean;
    message?: string;
    data: { passkey: PasskeyItem };
  }>("/auth/passkeys/register/verify", {
    method: "POST",
    body: JSON.stringify({
      challenge_id: optRes.data.challenge_id,
      device_name: label,
      credential: {
        id: created.id,
        rawId: bufferToBase64Url(created.rawId),
        type: created.type,
        response: {
          clientDataJSON: bufferToBase64Url(response.clientDataJSON),
          attestationObject: bufferToBase64Url(response.attestationObject),
          transports,
        },
      },
    }),
  });

  return verifyRes.data.passkey;
}

export async function removePasskey(id: number): Promise<void> {
  await apiRequest<{ success: boolean; message?: string }>(`/auth/passkeys/${id}`, {
    method: "DELETE",
  });
}

export async function authenticateWithPasskey(): Promise<{
  user?: AuthUser;
  auth_mode?: string;
  requires_2fa?: boolean;
  challenge_token?: string;
  masked_email?: string;
  debug_otp?: string | null;
}> {
  if (!isWebAuthnSupported()) {
    throw new Error("Passkeys / biometric login is not supported in this browser.");
  }

  const optRes = await apiRequest<{
    success: boolean;
    data: { challenge_id: string; options: RawRequestOptions };
  }>("/auth/passkeys/login/options", {
    method: "POST",
    body: JSON.stringify({}),
  });

  const raw = optRes.data.options;
  const publicKey: PublicKeyCredentialRequestOptions = {
    challenge: base64UrlToUint8Array(raw.challenge),
    rpId: raw.rpId,
    timeout: raw.timeout ?? 60000,
    userVerification: raw.userVerification ?? "required",
    allowCredentials: (raw.allowCredentials || []).map((c) => ({
      type: c.type,
      id: base64UrlToUint8Array(c.id),
      transports: c.transports,
    })),
  };

  const asserted = (await navigator.credentials.get({ publicKey })) as PublicKeyCredential | null;
  if (!asserted) {
    throw new Error("Biometric verification was cancelled.");
  }

  const response = asserted.response as AuthenticatorAssertionResponse;
  const verifyRes = await apiRequest<{
    success: boolean;
    data: {
      user?: AuthUser;
      auth_mode?: string;
      requires_2fa?: boolean;
      challenge_token?: string;
      masked_email?: string;
      debug_otp?: string | null;
    };
  }>("/auth/passkeys/login/verify", {
    method: "POST",
    body: JSON.stringify({
      challenge_id: optRes.data.challenge_id,
      device_name: "pcp-web-passkey",
      credential: {
        id: asserted.id,
        rawId: bufferToBase64Url(asserted.rawId),
        type: asserted.type,
        response: {
          clientDataJSON: bufferToBase64Url(response.clientDataJSON),
          authenticatorData: bufferToBase64Url(response.authenticatorData),
          signature: bufferToBase64Url(response.signature),
          userHandle: response.userHandle ? bufferToBase64Url(response.userHandle) : null,
        },
      },
    }),
  });

  return verifyRes.data;
}

export function isWebAuthnCancelError(err: unknown): boolean {
  if (!err || typeof err !== "object") return false;
  const name = "name" in err ? String((err as { name?: unknown }).name) : "";
  return name === "NotAllowedError" || name === "AbortError";
}
