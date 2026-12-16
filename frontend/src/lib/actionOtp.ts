export interface ActionOtpProof {
  otp_challenge_id: string;
  firebase_id_token?: string;
  action_otp?: string;
}

export type SensitiveActionType = "DEACTIVATE" | "DELETE";

export type SensitiveEntityType =
  | "USER"
  | "CAMPUS"
  | "DIVISION"
  | "BUILDING"
  | "ROOM"
  | "ROOM_TYPE"
  | "TASK_TYPE"
  | "BATCH";

export interface ActionOtpSpec {
  actionType: SensitiveActionType;
  entityType: SensitiveEntityType;
  entityId: number;
}

export function buildOtpHeaders(proof?: ActionOtpProof): Record<string, string> {
  if (!proof?.otp_challenge_id) return {};
  const headers: Record<string, string> = {
    "X-Action-Otp-Challenge": proof.otp_challenge_id,
  };
  if (proof.firebase_id_token) {
    headers["X-Action-Firebase-Token"] = proof.firebase_id_token;
  }
  if (proof.action_otp) {
    headers["X-Action-Otp"] = proof.action_otp;
  }
  return headers;
}

export function withOtpBody(
  body: Record<string, unknown>,
  proof?: ActionOtpProof
): Record<string, unknown> {
  if (!proof?.otp_challenge_id) return body;
  return {
    ...body,
    otp_challenge_id: proof.otp_challenge_id,
    ...(proof.firebase_id_token ? { firebase_id_token: proof.firebase_id_token } : {}),
    ...(proof.action_otp ? { action_otp: proof.action_otp } : {}),
  };
}
