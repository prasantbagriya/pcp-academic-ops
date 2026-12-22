import type { Metadata } from "next";
import { LegalDocumentLayout, type LegalSection } from "@/components/LegalDocumentLayout";

export const metadata: Metadata = {
  title: "Support — PCP Academic Ops",
  description:
    "Official support and troubleshooting guide for PCP Academic Ops (scheduler.coachingsinsikar.com & scheduler.app), Prince Eduhub, Sikar.",
};

const SUPPORT_SECTIONS: LegalSection[] = [
  {
    id: "contact",
    title: "Contact Institutional Support",
    paragraphs: [
      "PCP Academic Ops is managed internally for Prince Eduhub, Sikar faculty, floor incharges, building managers, schedulers, and academic heads.",
    ],
    bullets: [
      "Email Support: admin@coachingsinsikar.com (respond within 1–2 business days).",
      "In-App Support Widget: Signed-in members can open Profile -> Security & Support -> Open Support to submit bugs or attach screenshots directly to the technical desk.",
      "Campus Coordinator / Super Admin: Contact your assigned wing's Academic Head or Super Admin for account activation, mobile number updates, or permission changes.",
    ],
  },
  {
    id: "login-help",
    title: "Sign-In & Password Reset Help",
    paragraphs: [
      "Public self-registration is disabled. Accounts must be created and activated by an authorized Super Admin before signing in.",
    ],
    bullets: [
      "Sign in using your registered 10-digit mobile number and password at https://scheduler.coachingsinsikar.com/login.",
      "If you forgot your password, click 'Forgot Password' on the sign-in screen to verify your registered mobile number via SMS OTP (Firebase Authentication).",
      "If SMS OTP fails or your account is locked after 5 failed attempts, wait 15 minutes or contact Super Admin to update your registered number or reset access.",
    ],
  },
  {
    id: "notifications",
    title: "Push Notifications & App Permissions",
    paragraphs: [
      "PCP Academic Ops requests only Notification permission (optional) to alert faculty and staff about published schedules, emergency classroom shifts, and official notices. No camera, microphone, or GPS location permissions are requested.",
      "You can disable push alerts anytime from your device or browser notification settings, or by logging out of the app.",
    ],
  },
  {
    id: "privacy-deletion",
    title: "Privacy, Terms & Account Deletion",
    paragraphs: [
      "Review our full Privacy Policy at https://scheduler.coachingsinsikar.com/privacy-policy, Terms of Service at https://scheduler.coachingsinsikar.com/terms-of-service, and submit account deletion/deactivation requests at https://scheduler.coachingsinsikar.com/delete-account.",
    ],
  },
];

export default function SupportPage() {
  return (
    <LegalDocumentLayout
      activePage="support"
      title="Technical Support & Help Center"
      subtitle="Official support URL for PCP Academic Ops web and mobile applications (scheduler.coachingsinsikar.com & scheduler.app)."
      lastUpdated="December 22, 2026"
      sections={SUPPORT_SECTIONS}
    />
  );
}
